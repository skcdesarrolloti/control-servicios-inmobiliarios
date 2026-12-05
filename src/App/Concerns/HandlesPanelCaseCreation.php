<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\PublicTickets\PublicTicketsService;

trait HandlesPanelCaseCreation
{
  private function panelCaseService(): PublicTicketsService
  {
    $this->verifyCsrf();
    if (!Auth::isLoggedIn() || !$this->canAccessDashboardTab('metricas')) {
      $this->jsonFail('No tienes permiso para crear casos desde este panel.');
    }
    return new PublicTicketsService($this->db, ['app_secret' => SCM_APP_SECRET]);
  }

  public function ajax_handler_panel_case_options(): void
  {
    $this->jsonOk($this->panelCaseService()->panelCaseOptions());
  }

  public function ajax_handler_panel_case_read(): void
  {
    $this->verifyCsrf();
    try {
      $this->jsonOk(['case' => $this->panelCaseReadPayload((int) ($_POST['case_id'] ?? 0))]);
    } catch (\InvalidArgumentException $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  private function panelCaseReadPayload(int $id): array
  {
    if (!Auth::isLoggedIn()) throw new \InvalidArgumentException('Inicia sesión para consultar el caso.');
    $ticket = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ?', [$id]);
    if (!$ticket && $id > 0) {
      // Enlaces anteriores con el número lógico del caso (id_ticket) en vez del _ID.
      $ticket = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `id_ticket` = ? ORDER BY `_ID` DESC LIMIT 1', [(string) $id]);
    }
    $copies = array_column(\SCM\Support\InternalNotificationRecipients::contactsForAction($this->db, 'nuevo_caso_panel'), 'employee_id');
    $isCopy = ($ticket['medio'] ?? '') === 'Panel administrativo' && in_array((string) Auth::employeeId(), $copies, true);
    if (!$ticket || (!$this->canAccessDashboardTab('metricas') && (string) ($ticket['id_empleado'] ?? '') !== (string) Auth::employeeId() && !$isCopy)) {
      throw new \InvalidArgumentException('No tienes permiso para consultar este caso.');
    }
    $case = $this->adminDueNativeTicketCasePayload($id, $this->adminDueStatusBucket($ticket));
    if ($case === []) throw new \InvalidArgumentException('No se pudo cargar el detalle del caso.');
    return $case;
  }

  public function ajax_handler_panel_case_search(): void
  {
    $service = $this->panelCaseService();
    try {
      $query = trim((string) ($_POST['query'] ?? ''));
      $by = (string) ($_POST['by'] ?? '');
      if ($by === 'inmueble_registrado') $this->jsonOk($service->searchPanelProperties($query));
      $this->jsonOk($by === 'copropiedad'
        ? ['communities' => $service->searchPanelCopropiedades($query)]
        : ['contracts' => $service->searchPanelContracts($query, $by)]);
    } catch (\InvalidArgumentException $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_panel_case_analyze(): void
  {
    $service = $this->panelCaseService();
    try {
      if (!\SCM\Support\PanelCaseAi::availability()['enabled']) {
        throw new \InvalidArgumentException(\SCM\Support\PanelCaseAi::availability()['message']);
      }
      $id = $_POST['contract_id'] ?? '';
      $communityId = $_POST['copropiedad_id'] ?? '';
      $text = $_POST['source_text'] ?? '';
      $scope = (string) ($_POST['case_scope'] ?? '');
      $valid = static fn($value): bool => is_scalar($value) && ((string) $value === '' || ctype_digit((string) $value));
      $noContract = (string) $id === '' && (string) $communityId === '' && in_array($scope, ['inmueble', 'propietario', 'manual'], true);
      if (!$valid($id) || !$valid($communityId) || ((string) $id === '' && (string) $communityId === '' && !$noContract) || !is_string($text)) {
        throw new \InvalidArgumentException('Selecciona el contrato, la copropiedad o el inmueble y revisa el contenido para analizar.');
      }
      if ((string) $id !== '') {
        $contract = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_contratos_arrendamiento') . '` WHERE `_ID` = ? LIMIT 1', [(int) $id]);
        if (!$contract) throw new \InvalidArgumentException('Selecciona un contrato existente antes de analizar.');
      } elseif ($noContract) {
        // Inmueble sin contrato: el asistente recibe el código web (si está registrado) y la dirección.
        $property = $scope === 'inmueble' ? $service->panelCaseProperties()->property((int) ($_POST['property_id'] ?? 0)) : null;
        if ($scope === 'inmueble' && !$property) throw new \InvalidArgumentException('Selecciona un inmueble registrado antes de analizar.');
        $address = $property ? trim((string) ($property['direccion'] ?? '')) : mb_substr(trim(strip_tags((string) ($_POST['direccion_manual'] ?? ''))), 0, 200);
        $contract = ['_ID' => '', 'contrato' => 'Sin contrato', 'inmueble' => $property ? 'Código web ' . trim((string) ($property['codigo'] ?? '')) : 'No registrado', 'direccion' => $address];
      } else {
        // Caso general de la copropiedad: el asistente recibe su nombre y dirección como contexto.
        $community = $service->panelCopropiedad((int) $communityId);
        if (!$community) throw new \InvalidArgumentException('Selecciona una copropiedad existente antes de analizar.');
        $contract = ['_ID' => '', 'contrato' => 'Sin contrato · copropiedad ' . trim((string) ($community['copropiedad'] ?? '')), 'inmueble' => '', 'direccion' => trim((string) ($community['direccion'] ?? ''))];
      }
      $ai = new \SCM\Support\PanelCaseAi();
      $images = $ai->images(is_array($_FILES['ai_images'] ?? null) ? $_FILES['ai_images'] : []);
      $options = $service->panelCaseOptions();
      // Validate before consuming quota or calling the provider. Never accept remote image URLs.
      $ai->requestPayload($text, $images, $contract, $options);
      $limiter = new \SCM\Support\FileRateLimiter(SCM_STORAGE_PATH . '/data/rate-limits');
      if (!$limiter->consume('panel-case-ai:employee:' . Auth::employeeId(), 6, 300)
        || !$limiter->consume('panel-case-ai:global', 60, 3600)) {
        throw new \InvalidArgumentException('Se alcanzó el límite de análisis. Espera unos minutos o completa el caso manualmente.');
      }
      $draft = $ai->analyze($text, $images, $contract, $options);
    } catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->jsonFail($e->getMessage());
    }
    $this->jsonOk(['draft' => $draft, 'contract_id' => (string) $contract['_ID'], 'copropiedad_id' => (string) ($_POST['copropiedad_id'] ?? '')]);
  }

  /**
   * "Crear nuevo caso" con tema Recibo de inmuebles: se crea como el recibo de Contratos (aviso previo de revisión antes de la desocupación y notificaciones).
   * @return array<string,mixed>
   */
  private function createPanelReceiptCase(PublicTicketsService $service): array
  {
    $options = $service->panelCaseOptions();
    $theme = trim((string) ($_POST['tema_ayuda'] ?? ''));
    $title = trim(strip_tags((string) wp_unslash($_POST['asunto'] ?? '')));
    $description = trim(strip_tags((string) wp_unslash($_POST['descripcion'] ?? '')));
    $employeeId = trim((string) ($_POST['id_empleado'] ?? ''));
    if (!in_array($theme, $options['themes'], true)) {
      throw new \InvalidArgumentException('Selecciona un tema válido.');
    }
    if ($title === '' || mb_strlen($title) > 200 || $description === '' || mb_strlen($description) > 10000) {
      throw new \InvalidArgumentException('Completa el título (máximo 200 caracteres) y la descripción (máximo 10.000).');
    }
    if (!in_array($employeeId, array_map('strval', array_column($options['employees'], 'employee_id')), true)) {
      throw new \InvalidArgumentException('Selecciona un responsable activo de los cargos habilitados en Configuración.');
    }
    $department = trim((string) ($_POST['departamento'] ?? ''));
    $documentTitles = array_map('strval', (array) ($_FILES['archivos']['name'] ?? []));
    $result = $this->createManualReceiptCase([
      'contract_pk' => trim((string) ($_POST['contract_id'] ?? '')),
      'id_empleado' => $employeeId,
      'asunto' => $title,
      'descripcion' => $description,
      'departamento' => in_array($department, $options['departments'], true) ? $department : '',
      'fecha_entrega_recibo' => trim((string) ($_POST['fecha_entrega_recibo'] ?? '')),
      'notify_tenant' => in_array('arrendatario', array_map('strval', (array) ($_POST['notify_roles'] ?? [])), true),
    ], $this->handleImageUploads('imagenes', 10), $this->handleDocumentUploads('archivos', $documentTitles, 10));
    if (($result['ok'] ?? '0') !== '1') {
      throw new \RuntimeException((string) ($result['message'] ?? 'No se pudo crear el recibo.'));
    }
    return [
      'ticket_id' => (int) $result['ticket_id'],
      'queued' => (int) ($result['emails_queued'] ?? 0),
      'whatsapp_queued' => (int) ($result['whatsapp_queued'] ?? 0),
      'notification_details' => array_values((array) ($result['whatsapp_details'] ?? [])),
      'message' => (string) $result['message'] . ' Se generó el aviso previo de revisión antes de la desocupación del inmueble.',
    ];
  }

  /** Vincular inmueble/contrato a un caso: permiso propio, sin depender de la pestaña de Métricas. */
  private function panelCaseLinkService(): PublicTicketsService
  {
    $this->verifyCsrf();
    if (!Auth::isLoggedIn()) $this->jsonFail('Inicia sesión para continuar.');
    $this->requireDashboardAction('case_link_property', 'Tu cargo no tiene permiso para vincular inmuebles o contratos a los casos.');
    return new PublicTicketsService($this->db, ['app_secret' => SCM_APP_SECRET]);
  }

  public function ajax_handler_panel_case_link_state(): void
  {
    $service = $this->panelCaseLinkService();
    try {
      $this->jsonOk(['state' => $service->panelCaseProperties()->linkState((int) ($_POST['ticket_pk'] ?? 0))]);
    } catch (\InvalidArgumentException $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_panel_case_link_search(): void
  {
    $service = $this->panelCaseLinkService();
    try {
      $query = trim((string) ($_POST['query'] ?? ''));
      $by = (string) ($_POST['by'] ?? '');
      if ($by === 'inmueble_registrado') $this->jsonOk($service->searchPanelProperties($query));
      if (!in_array($by, ['contrato', 'inmueble', 'propietario', 'documento'], true)) throw new \InvalidArgumentException('Selecciona el tipo de búsqueda.');
      $this->jsonOk(['contracts' => $service->searchPanelContracts($query, $by)]);
    } catch (\InvalidArgumentException $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_panel_case_link(): void
  {
    $service = $this->panelCaseLinkService();
    $employees = array_column(\SCM\Support\FuncionarioOptions::activeFuncionarios($this->db, new \SCM\Support\SchemaInspector($this->db), 'employee', true), null, 'employee_id');
    $actor = $employees[(string) Auth::employeeId()] ?? null;
    if (!$actor) $this->jsonFail('Tu usuario debe ser un funcionario activo para vincular datos al caso.');
    try {
      $ticketPk = (int) ($_POST['ticket_pk'] ?? 0);
      $result = $service->panelCaseProperties()->link($ticketPk, (string) ($_POST['mode'] ?? ''), (int) ($_POST['target_id'] ?? 0), $actor);
    } catch (\InvalidArgumentException $e) {
      $this->jsonFail($e->getMessage());
    } catch (\PDOException $e) {
      error_log('[panel_case_link] ' . $e->getMessage());
      $this->jsonFail('No se pudo vincular. Intenta nuevamente.');
    }
    $this->clearDashboardPerformanceCache('dashboard-metrics-v2');
    $this->jsonOk($result + ['ticket_pk' => $ticketPk]);
  }

  public function ajax_handler_panel_case_create(): void
  {
    $service = $this->panelCaseService();
    // Persist a receipt under a lock so double clicks and network retries return the same case.
    $requestId = (string) ($_POST['request_id'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/D', $requestId)) $this->jsonFail('Identificador de solicitud inválido. Abre nuevamente el formulario.');
    $directory = SCM_STORAGE_PATH . '/data/panel-case-receipts';
    if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) $this->jsonFail('No se pudo iniciar la creación del caso.');
    $receipt = fopen($directory . '/' . hash('sha256', Auth::employeeId() . ':' . $requestId) . '.json', 'c+');
    if (!$receipt || !flock($receipt, LOCK_EX)) $this->jsonFail('No se pudo bloquear la solicitud. Intenta nuevamente.');
    try {
      $saved = json_decode((string) stream_get_contents($receipt), true);
      if (is_array($saved) && !empty($saved['ticket_id'])) {
        $result = $saved;
      } else {
        $result = $this->isReceiptTopic((string) ($_POST['tema_ayuda'] ?? ''))
          ? $this->createPanelReceiptCase($service)
          : $service->createPanelTicket($_POST);
        rewind($receipt);
        ftruncate($receipt, 0);
        fwrite($receipt, (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        fflush($receipt);
      }
    } catch (\PDOException $e) {
      error_log('[panel_case_create] ' . $e->getMessage());
      $error = 'No se pudo guardar el caso. Intenta nuevamente.';
    } catch (\InvalidArgumentException | \RuntimeException $e) {
      $error = $e->getMessage();
    } finally {
      flock($receipt, LOCK_UN);
      fclose($receipt);
    }
    if (isset($error)) $this->jsonFail($error);
    $this->clearDashboardPerformanceCache('dashboard-metrics-v2');
    if (function_exists('apcu_delete')) apcu_delete('scm_dashboard_metrics_v2_' . md5((string) SCM_ROOT));
    $this->jsonOk($result);
  }
}
