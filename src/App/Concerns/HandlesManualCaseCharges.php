<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\AdministrativeReports\AdministrativeReportsService;
use SCM\Modules\Inventory\InventoryBilling;
use SCM\Support\FuncionarioOptions;
use SCM\Support\SchemaInspector;

/**
 * Cobro manual desde los casos de entrega y de recibo (Acciones del caso › Complementarias): un reporte administrativo
 * para lo que no generó cobro solo. El servicio a mano solo se cobra en dos casos: lo recibido con la aseguradora y la
 * revisión correctiva sin cotización; en los demás es solo transporte. Usa el permiso admin_report_manage («crear reportes desde un caso»).
 *
 * Cuenta para el máximo de 2 reportes por caso, igual que los del inventario, la revisión y las actas: con 2 ya no deja
 * crear otro. El valor del servicio sugerido es la tarifa del caso (doble si es amoblado, de 2 pisos o más o de más de 3
 * habitaciones) y el transporte el configurado; ambos se pueden cambiar. Ver docs/cobro-manual-entrega-recibo.md.
 *
 * En entrega y recibo cobra solo transporte (el que quedó en 0 en un reporte o el de una visita), a nombre del funcionario
 * que fue: hasta 2 por caso, sin sumar al contador. Lo recibido con la aseguradora también deja cobrar servicio, hasta el
 * máximo de 2 reportes y aunque el caso esté cerrado.
 *
 * En los casos de mantenimiento y de preventiva cobra solo el transporte de una visita que no atendieron, a nombre del funcionario que
 * fue; el máximo son 2 de esos reportes por caso (el cobro de la cotización no cuenta). Si el caso tiene revisión
 * correctiva y no lleva cotización, también cobra una vez el servicio, ligado a esa revisión.
 */
trait HandlesManualCaseCharges
{
  private static int $manualChargeMaxReports = 2;
  private static string $manualChargeServiceDone = 'El servicio de este caso ya se cobró o cambió su cobro: cierra esta ventana y abre otra vez el Cobro manual.';

  public function ajax_handler_case_manual_charge(): void
  {
    $this->verifyCsrf();
    if (!$this->canUseDashboardAction('admin_report_manage')) {
      $this->jsonFail('Tu cargo no tiene permiso para crear reportes administrativos desde un caso.');
    }
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    $operation = trim((string) ($_POST['operation'] ?? 'read'));
    try {
      $context = $this->manualChargeContext($ticketId);
      $allowed = match ($context['kind']) {
        'recibo' => $this->canAccessReceipt($ticketId),
        'mantenimiento' => $this->canAccessCorrectiveReview($ticketId),
        default => $this->canAccessDeliveryReview($ticketId),
      };
      if (!$allowed) {
        http_response_code(403);
        $this->jsonFail('No tienes permiso para gestionar el cobro de este caso.');
      }
      $result = [];
      if ($operation === 'create') {
        $result = $this->manualChargeCreate($context);
        $context = $this->manualChargeContext($ticketId);
      } elseif ($operation !== 'read') {
        throw new \DomainException('Operación del cobro manual no válida.');
      }
      $this->jsonOk($result + ['html' => $this->renderManualChargePanel($context, $result !== [])]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  /** Caso de entrega, de recibo o de mantenimiento con su contrato e inmueble. @return array<string,mixed> */
  private function manualChargeContext(int $ticketId): array
  {
    $ticket = $this->correctiveReviewTicket($ticketId);
    if (!$ticket) {
      throw new \DomainException('No se encontró el caso seleccionado.');
    }
    $topic = mb_strtolower(trim((string) ($ticket['tema_ayuda'] ?? '')), 'UTF-8');
    if ($this->isReceiptTopic($topic)) {
      $kind = 'recibo';
      $context = $this->receiptContext($ticketId);
    } elseif (str_starts_with($topic, 'entrega de inmueble')) {
      $kind = 'entrega';
      $context = $this->deliveryActContext($ticketId);
    } elseif (($preventive = $this->caseIsPreventive($ticket)) || $this->caseIsMaintenance($ticket)) {
      $kind = 'mantenimiento';
      $context = ['preventive' => $preventive] + $this->correctiveReviewContext($ticketId);
      $context['service_review'] = $this->unquotedServiceReview($ticketId, $context['reviews']);
    } else {
      throw new \DomainException('El cobro manual es para los casos de mantenimiento, de preventiva, de entrega o de recibo de inmuebles.');
    }
    $reports = $this->manualChargeReports($ticketId);
    $state = $kind === 'mantenimiento' ? '' : $this->manualChargeCaseState($context, $reports);
    $missing = $state === 'transporte' ? AdministrativeReportsService::reportsWithoutTransport($reports)[0] : [];
    $closed = $this->adminDueStatusBucket($ticket) === 'cerrados';
    $visits = $this->visitReportCount($ticketId);
    $count = $kind === 'mantenimiento' ? $visits : (int) ($context['ticket']['reportes'] ?? 0);
    // Entrega y recibo: el servicio a mano solo se cobra en lo recibido con la aseguradora; lo demás es el transporte de una visita.
    $onlyTransport = $kind !== 'mantenimiento' && ($state !== 'aseguradora' || $count >= self::$manualChargeMaxReports);
    return $context + ['charge_state' => $state, 'only_transport' => $onlyTransport, 'missing_transport' => $missing, 'kind' => $kind, 'reports' => $reports, 'report_count' => $count, 'visit_count' => $visits, 'closed' => $closed];
  }

  /** Reportes administrativos publicados del caso. @return list<array<string,mixed>> */
  private function manualChargeReports(int $ticketId): array
  {
    $table = $this->db->table('jet_cct_reportes_administrativos');
    return $this->table_exists($table)
      ? $this->db->getResults("SELECT * FROM `{$table}` WHERE `id_ticket` = ? AND COALESCE(`cct_status`, 'publish') = 'publish' ORDER BY `_ID` ASC", [(string) $ticketId])
      : [];
  }

  /** @param array<string,mixed> $context @param list<array<string,mixed>> $reports */
  private function manualChargeCaseState(array $context, array $reports): string
  {
    $insurer = array_filter((array) ($context['acts'] ?? []), static fn(array $act): bool => AdministrativeReportsService::isYes($act['recibido_con_aseguradora'] ?? '')) !== [];
    return AdministrativeReportsService::manualChargeState($reports, $insurer, self::$manualChargeMaxReports);
  }

  /** Tipos de reporte del cobro según el caso (los mismos de sus formularios). @return list<string> */
  private static function manualChargeCategories(string $kind): array
  {
    return match ($kind) {
      'recibo' => ['Recibo', 'Revision antes de la desocupacion'],
      // Los tipos que el costo-beneficio de mantenimiento cuenta como gasto.
      'mantenimiento' => ['Revision correctiva', 'Revision preventiva'],
      default => ['Entrega', 'Revision antes de la ocupacion'],
    };
  }

  /** Reportes de solo transporte del caso: el máximo de mantenimiento no cuenta el cobro de la cotización. */
  private function visitReportCount(int $ticketId): int
  {
    $table = $this->db->table('jet_cct_reportes_administrativos');
    if (!$this->table_exists($table)) return 0;
    return (int) $this->db->getVar("SELECT COUNT(*) FROM `{$table}` WHERE `id_ticket` = ? AND COALESCE(`cct_status`, 'publish') = 'publish' AND " . AdministrativeReportsService::transportOnlySql(), [(string) $ticketId]);
  }

  /**
   * Revisión correctiva cuyo servicio se puede cobrar a mano: el caso no tiene cotización (que lo cobra sola) ni otro
   * reporte con servicio. Vacío si no aplica.
   * @param array<int,array<string,mixed>> $reviews @return array<string,mixed>
   */
  private function unquotedServiceReview(int $ticketId, array $reviews): array
  {
    $table = $this->db->table('jet_cct_reportes_administrativos');
    if (!$reviews || !$this->table_exists($table) || $this->caseHasMaintenanceQuote($ticketId)) return [];
    $charged = (int) $this->db->getVar("SELECT COUNT(*) FROM `{$table}` WHERE `id_ticket` = ? AND COALESCE(`cct_status`, 'publish') = 'publish' AND (COALESCE(`valor`, 0) + 0) > 0 AND NOT " . AdministrativeReportsService::transportOnlySql(), [(string) $ticketId]);
    if ($charged > 0) return [];
    usort($reviews, static fn(array $a, array $b): int => (int) ($b['_ID'] ?? 0) <=> (int) ($a['_ID'] ?? 0));
    return $reviews[0];
  }

  /** Funcionarios activos que pudieron hacer la visita: id_empleado => nombre. @return array<int|string,string> */
  private function manualChargeStaff(): array
  {
    $staff = [];
    foreach (FuncionarioOptions::activeFuncionarios($this->db, new SchemaInspector($this->db)) as $row) {
      $id = trim((string) ($row['employee_id'] ?? ''));
      $name = trim((string) ($row['name'] ?? ''));
      if ($id !== '' && $name !== '') $staff[$id] = $name;
    }
    return $staff;
  }

  /** @param array<string,mixed> $context */
  private function renderManualChargePanel(array $context, bool $created): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $money = fn(int $value): string => $this->format_cop_currency($value);
    $count = (int) $context['report_count'];
    $visit = $context['kind'] === 'mantenimiento';
    $serviceReview = (array) ($context['service_review'] ?? []);
    $missing = (array) ($context['missing_transport'] ?? []); // reporte con servicio y transporte 0
    $extra = !empty($context['only_transport']); // entrega y recibo: solo el transporte de una visita
    $visits = (int) ($context['visit_count'] ?? 0);
    $full = ($extra ? $visits : $count) >= self::$manualChargeMaxReports;
    $list = '';
    foreach ($context['reports'] as $report) {
      $date = (int) ($report['fecha'] ?? 0) > 0 ? date('d/m/Y', (int) $report['fecha']) : substr((string) ($report['cct_created'] ?? ''), 0, 10);
      $list .= '<li><strong>Reporte #' . $h($report['_ID']) . ' · ' . $h(AdministrativeReportsService::typeLabel($report) ?: '-') . '</strong><span>'
        . $h($money((int) ($report['valor'] ?? 0))) . ((int) ($report['transporte'] ?? 0) > 0 ? ' (transporte ' . $h($money((int) $report['transporte'])) . ')' : '')
        . ' · ' . $h($date) . ($report['creador'] ? ' · ' . $h($report['creador']) : '') . '</span></li>';
    }
    $existing = '<div class="scm-svc-look"><fieldset class="scm-prev-block"><legend>Reportes del caso (' . ($visit || $extra ? 'transporte por visita: ' : '') . ($extra ? $visits : $count) . ' de ' . self::$manualChargeMaxReports . ')</legend>'
      . ($list !== '' ? '<ul class="scm-charge-reports">' . $list . '</ul>' : '<p class="scm-prev-muted">Este caso aún no tiene reportes administrativos.</p>') . '</fieldset></div>';
    $wrap = static fn(string $inner, bool $message = false): string => '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act">' . $inner . ($message ? '<span data-corrective-review-message aria-live="polite"></span>' : '') . '</div>';
    if ($full && !$serviceReview && !$missing) {
      return $wrap(($created ? '' : '<p class="scm-prev-warning">Este caso ya tiene ' . ($extra ? $visits : $count) . ' reportes ' . ($visit || $extra ? 'de transporte por visita' : 'administrativos') . ', el máximo por caso: no se puede crear otro cobro.</p>') . $existing, true);
    }
    $amounts = $this->deliveryActAmounts($context, false);
    // La tarifa de mantenimiento es la misma que cobra la cotización.
    if ($serviceReview) $amounts = ['servicio' => $this->adminReportsService()->suggestedValues()['servicio'], 'doble' => false];
    $transport = InventoryBilling::transport($this->inventoryConfig());
    // El tipo propuesto es el primero, salvo en los casos de preventiva.
    $selectedCategory = !empty($context['preventive']) && !$serviceReview ? 'Revision preventiva' : self::manualChargeCategories((string) $context['kind'])[0];
    if (in_array(trim((string) ($missing['categoria'] ?? '')), self::manualChargeCategories((string) $context['kind']), true)) $selectedCategory = trim((string) $missing['categoria']);
    $categories = '';
    foreach (self::manualChargeCategories((string) $context['kind']) as $category) {
      $categories .= '<option value="' . $h($category) . '"' . ($category === $selectedCategory ? ' selected' : '') . '>' . $h($category) . '</option>';
    }
    $choice = static fn(string $value, string $label, bool $checked): string => '<label><input type="radio" name="cobro" value="' . $value . '" required' . ($checked ? ' checked' : '') . '><span>' . $label . '</span></label>';
    $field = static fn(string $name, string $label, int $value, string $when): string => '<label class="scm-delivery-field" data-charge-when="' . $when . '"><span>' . $h($label) . '</span><input type="text" inputmode="numeric" name="' . $name . '" data-charge-money value="' . $h(number_format($value, 0, ',', '.')) . '"></label>';
    $ticket = $context['ticket'];
    $transportOnly = $extra || ($context['kind'] !== 'recibo' && !$serviceReview);
    $staffField = '';
    if ($visit || $extra) {
      // Propone a quien hizo la revisión sin cotización, al del reporte (el que quedó sin transporte o el último) o al asignado al caso.
      $lastReport = $extra && $context['reports'] ? $context['reports'][array_key_last($context['reports'])] : [];
      $assigned = trim((string) ($serviceReview['id_empleado'] ?? $missing['id_empleado'] ?? $lastReport['id_empleado'] ?? '')) ?: trim((string) ($ticket['id_empleado'] ?? ''));
      $options = '<option value="">Selecciona el funcionario</option>';
      foreach ($this->manualChargeStaff() as $id => $name) {
        $options .= '<option value="' . $h($id) . '"' . ((string) $id === $assigned ? ' selected' : '') . '>' . $h($name) . '</option>';
      }
      $staffField = '<label class="scm-delivery-field"><span>Funcionario que hizo la ' . ($serviceReview ? 'revisión o la ' : '') . 'visita *</span><select name="funcionario_visita" required>' . $options . '</select></label>';
    }
    $form = '<form class="scm-svc-look scm-charge-form" data-manual-charge-form autocomplete="off" novalidate>'
      . '<input type="hidden" name="ticket_pk" value="' . $h((string) ($ticket['_ID'] ?? '')) . '">'
      . '<h3>Cobro manual del caso #' . $h(trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) ($ticket['_ID'] ?? '')) . '</h3>'
      . (!empty($context['closed']) ? '<p class="scm-inv-hint">El caso está cerrado: el cobro se registra y el caso sigue cerrado.</p>' : '')
      . ($serviceReview ? '<p class="scm-inv-hint">El caso tiene la revisión correctiva #' . $h($serviceReview['_ID'] ?? '') . ' y no tiene cotización: si no la va a llevar (por ejemplo, le corresponde a administración), cobra aquí el servicio. Se cobra una sola vez.</p>' : '')
      . ($missing ? '<input type="hidden" name="reporte_sin_transporte" value="' . $h($missing['_ID']) . '">' : '')
      . ($extra ? '<input type="hidden" name="transportes_cobrados" value="' . $visits . '">' : '')
      . '<p class="scm-inv-hint">' . ($missing ? 'El servicio ya se cobró en el reporte #' . $h($missing['_ID']) . ', pero con transporte $0. Aquí se cobra solo ese transporte, a nombre del funcionario que hizo la visita.' : ($extra
        ? 'Aquí se cobra solo el transporte de una visita, a nombre del funcionario que fue. Máximo ' . self::$manualChargeMaxReports . ' por caso (este lleva ' . $visits . '); los reportes con servicio no cuentan. El servicio a mano solo se cobra en lo recibido con la aseguradora.' : ($visit
        ? ($serviceReview ? 'Solo transporte: para' : 'Para') . ' cuando el funcionario fue al inmueble y no lo atendieron: el reporte de transporte queda a su nombre. Máximo ' . self::$manualChargeMaxReports . ' por caso (este lleva ' . $count . '); el cobro de la cotización no cuenta.'
        : 'Se recibió con la aseguradora: cobra aquí el servicio y el transporte que falten. Cuenta para el máximo de ' . self::$manualChargeMaxReports . ' reportes por caso (este lleva ' . $count . ').'))) . '</p>'
      . ($transportOnly
        // Entrega y mantenimiento: solo transporte (el servicio lo cobran el inventario, la revisión, el acta o la cotización).
        ? '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>Cobro de transporte</legend><input type="hidden" name="cobro" value="transporte">'
          . ($extra ? '' : '<p class="scm-prev-muted">En los casos de ' . $h(!empty($context['preventive']) ? 'preventiva' : $context['kind']) . ' el cobro manual es solo de transporte.</p>')
          . '<div class="scm-delivery-grid">' . $field('transporte', 'Valor del transporte', $transport, 'transporte') . '</div>'
          . '<p class="scm-prev-muted">Transporte configurado: ' . $h($money($transport)) . '. Puedes cambiarlo.</p>'
          . '<p class="scm-charge-total">Total del reporte: <strong data-charge-total>' . $h($money($transport)) . '</strong></p></fieldset>'
        : '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>¿Qué se cobra? *</legend><div class="scm-prev-choice" role="radiogroup" aria-label="Qué se cobra">'
          . $choice('servicio_transporte', 'Servicio y transporte', true) . $choice('servicio', 'Solo servicio', false) . ($full ? '' : $choice('transporte', 'Solo transporte' . ($visit ? ' (visita no atendida)' : ''), false)) . '</div>'
          . '<div class="scm-delivery-grid">'
          . $field('servicio', 'Valor del servicio', $amounts['servicio'], 'servicio')
          . $field('transporte', 'Valor del transporte', $transport, 'transporte') . '</div>'
          . '<p class="scm-prev-muted">Tarifa sugerida: ' . $h($money($amounts['servicio'])) . ($amounts['doble'] ? ' (doble: ' . $h(implode(', ', $amounts['motivos'])) . ')' : '') . ' · transporte ' . $h($money($transport)) . '. Puedes cambiarlos.</p>'
          . '<p class="scm-charge-total">Total del reporte: <strong data-charge-total>' . $h($money($amounts['servicio'] + $transport)) . '</strong></p></fieldset>')
      . '<div class="scm-delivery-grid">' . $staffField . '<label class="scm-delivery-field"><span>Tipo de reporte *</span><select name="categoria" required>' . $categories . '</select></label></div>'
      . '<div class="scm-delivery-obs"><label class="scm-prev-observation"><span>Evidencia escrita: qué se hizo y por qué el cobro es manual *</span><textarea name="descripcion" rows="3" maxlength="2000" required placeholder="' . ($serviceReview ? 'Ej.: se hizo la revisión correctiva; la reparación le corresponde a administración, por eso no lleva cotización.' : ($missing ? 'Ej.: el funcionario fue al inmueble y el reporte quedó sin el transporte.' : ($visit || $extra ? 'Ej.: visita del 22/12 a las 10:00 a. m.; nadie abrió y el arrendatario no contestó.' : 'Ej.: visita adicional para recibir llaves; el recibo se hizo con la aseguradora.'))) . '"></textarea></label></div>'
      . '<div class="scm-acta-actions"><button type="submit" class="scm-acta-button">Crear reporte de cobro</button><span data-corrective-review-message aria-live="polite"></span></div></form>';
    return $wrap($form . $existing);
  }

  /** @param array<string,mixed> $context @return array{message:string,report_id:string} */
  private function manualChargeCreate(array $context): array
  {
    $mode = (string) ($_POST['cobro'] ?? '');
    if (!in_array($mode, ['servicio_transporte', 'servicio', 'transporte'], true)) {
      throw new \DomainException('Elige qué se cobra: servicio y transporte, solo servicio o solo transporte.');
    }
    $serviceReview = $mode !== 'transporte' ? (array) ($context['service_review'] ?? []) : [];
    $missing = (array) ($context['missing_transport'] ?? []);
    $extra = !empty($context['only_transport']);
    if ($extra && $mode !== 'transporte') {
      throw new \DomainException('En este caso solo se puede cobrar transporte: el servicio a mano se cobra en lo recibido con la aseguradora o en una correctiva sin cotización.');
    }
    // El formulario dice de qué reporte es el transporte y cuántos había: enviarlo dos veces no cobra dos.
    $sent = static fn(string $key): int => is_numeric($_POST[$key] ?? null) ? (int) $_POST[$key] : -1;
    if ($extra && ($sent('transportes_cobrados') !== (int) $context['visit_count'] || ($missing && $sent('reporte_sin_transporte') !== (int) $missing['_ID']))) {
      throw new \DomainException(self::$manualChargeServiceDone);
    }
    if ($context['kind'] === 'mantenimiento' && $mode !== 'transporte' && !$serviceReview) {
      throw new \DomainException('El servicio solo se cobra a mano si el caso tiene revisión correctiva y no tiene cotización ni otro cobro del servicio.');
    }
    $digits = static fn(string $key): int => (int) preg_replace('/\D+/', '', is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : '');
    $service = $mode === 'transporte' ? 0 : $digits('servicio');
    $transport = $mode === 'servicio' ? 0 : $digits('transporte');
    if ($mode !== 'transporte' && $service <= 0) throw new \DomainException('Escribe el valor del servicio.');
    if ($mode !== 'servicio' && $transport <= 0) throw new \DomainException('Escribe el valor del transporte.');
    $category = trim((string) ($_POST['categoria'] ?? ''));
    if (!in_array($category, self::manualChargeCategories((string) $context['kind']), true)) {
      throw new \DomainException('Elige el tipo de reporte de la lista.');
    }
    if ($serviceReview && $category !== 'Revision correctiva') {
      throw new \DomainException('El servicio sin cotización es de la revisión correctiva: elige el tipo «Revision correctiva».');
    }
    $evidence = mb_substr(trim(str_replace("\0", '', (string) ($_POST['descripcion'] ?? ''))), 0, 2000, 'UTF-8');
    if ($evidence === '') throw new \DomainException('Escribe la evidencia: qué se hizo y por qué el cobro es manual.');
    // Mantenimiento y transporte de una visita: el reporte (y su pago) es del funcionario que fue, no de quien lo registra.
    $visitor = [];
    $visitorName = '';
    if ($context['kind'] === 'mantenimiento' || $extra) {
      $visitorId = trim(is_scalar($_POST['funcionario_visita'] ?? null) ? (string) $_POST['funcionario_visita'] : '');
      $visitorName = $this->manualChargeStaff()[$visitorId] ?? '';
      if ($visitorName === '') throw new \DomainException('Elige el funcionario que hizo la ' . ($serviceReview ? 'revisión' : 'visita') . '.');
      $visitor = ['id_empleado' => $visitorId, 'creador' => $visitorName, 'nombre_empleado' => $visitorName];
      if ($serviceReview) $visitor['id_revision_correctiva'] = (string) $serviceReview['_ID'];
    }

    $schema = new SchemaInspector($this->db);
    $ticket = $context['ticket'];
    $ticketId = (int) $ticket['_ID'];
    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $what = self::caseChargeWhat($mode) . ($serviceReview ? ' sin cotización, revisión correctiva #' . (int) $serviceReview['_ID'] : '') . ($missing ? ' que faltó en el reporte #' . (int) $missing['_ID'] : '');
    $description = 'cobro manual de ' . $what . '. ' . $evidence;
    $type = AdministrativeReportsService::typeLabel(['categoria' => $category, 'descripcion' => $description, 'valor' => $service + $transport, 'transporte' => $transport]);
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      $reportId = $this->caseChargeReport($schema, $context, $category, $description, $service, $transport, $visitor, $actor, $employeeId, $now, true);
      $history = $this->db->table('jet_cct_historial_del_ticket');
      if ($schema->tableExists($history)) {
        $this->db->insert($history, $schema->filterTableData($history, [
          'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'fecha' => $now,
          'id_ticket' => (string) $ticketId, 'id_empleado' => $employeeId,
          'nombre' => (string) ($actor['name'] ?? Auth::user()), 'correo' => (string) ($actor['email'] ?? ''), 'celular' => (string) ($actor['phone'] ?? ''),
          'respuesta' => '<p>Cobro manual: reporte administrativo #' . $reportId . ' (' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . ') por '
            . htmlspecialchars($this->format_cop_currency($service + $transport), ENT_QUOTES, 'UTF-8') . ' (' . $what . ')' . ($visitorName !== '' ? ' a nombre de ' . htmlspecialchars($visitorName, ENT_QUOTES, 'UTF-8') : '') . '.<br>' . nl2br(htmlspecialchars($evidence, ENT_QUOTES, 'UTF-8')) . '</p>',
        ]));
      }
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      if ($error instanceof \DomainException) throw $error;
      error_log('[cobro-manual] caso #' . $ticketId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible crear el reporte de cobro.');
    }
    return ['message' => 'Reporte administrativo #' . $reportId . ' (' . $type . ') creado por ' . $this->format_cop_currency($service + $transport) . ' (' . $what . ')' . ($visitorName !== '' ? ' a nombre de ' . $visitorName : '') . '.', 'report_id' => (string) $reportId];
  }

  private static function caseChargeWhat(string $mode): string
  {
    return $mode === 'servicio_transporte' ? 'servicio y transporte' : ($mode === 'servicio' ? 'servicio' : 'transporte');
  }

  /**
   * Reporte administrativo de un caso de entrega, de recibo o de mantenimiento, dentro de la transacción de quien llama, y
   * suma 1 al contador del caso (máximo 2; en mantenimiento, 2 de solo transporte y un servicio sin cotización). $links: columnas del reporte que
   * mandan sobre las de aquí. Con el caso en el máximo: $failOnMax lanza el error; si no, devuelve 0 y no cobra.
   * @param array<string,mixed> $context @param array<string,string> $links @param array<string,mixed> $actor
   */
  private function caseChargeReport(SchemaInspector $schema, array $context, string $category, string $description, int $service, int $transport, array $links, array $actor, string $employeeId, int $now, bool $failOnMax): int
  {
    $table = $this->db->table('jet_cct_reportes_administrativos');
    $tickets = $this->db->table('jet_cct_tickets');
    if (!$schema->tableExists($table)) throw new \DomainException('No existe la tabla de reportes administrativos.');
    $ticket = $context['ticket'];
    $contract = $context['contract'];
    $ticketId = (int) $ticket['_ID'];
    $first = fn(array $values): string => $this->correctiveReviewFirstText($values);
    $nowSql = date('Y-m-d H:i:s', $now);
    // El contador se lee dentro de la transacción: dos cobros a la vez no pasan del máximo.
    $reports = (int) $this->db->getVar("SELECT COALESCE(`reportes`, 0) FROM `{$tickets}` WHERE `_ID` = ? LIMIT 1", [$ticketId]);
    $visit = ($context['kind'] ?? '') === 'mantenimiento';
    $extra = $failOnMax && !empty($context['only_transport']) && $service === 0; // entrega y recibo: solo el transporte de una visita
    $used = $visit || $extra ? $this->visitReportCount($ticketId) : $reports;
    // Cobro manual ($failOnMax): el estado se revisa otra vez aquí por si algo se cobró mientras el formulario estaba abierto.
    $rows = $failOnMax && !$visit ? $this->manualChargeReports($ticketId) : [];
    $state = $rows ? $this->manualChargeCaseState($context, $rows) : '';
    $missingId = (int) ($context['missing_transport']['_ID'] ?? 0);
    $missing = $extra && $missingId > 0 && $state === 'transporte' && (int) AdministrativeReportsService::reportsWithoutTransport($rows)[0]['_ID'] === $missingId;
    if ($visit && $service > 0) {
      // El servicio sin cotización se cobra una vez y no gasta el máximo de visitas.
      if (!$this->unquotedServiceReview($ticketId, (array) ($context['reviews'] ?? []))) {
        throw new \DomainException('El caso ya tiene cotización u otro cobro del servicio: no se puede cobrar otra vez.');
      }
    } elseif (!$missing && $used >= self::$manualChargeMaxReports) {
      if ($failOnMax) throw new \DomainException('Este caso ya tiene ' . $used . ' reportes ' . ($visit || $extra ? 'de transporte por visita' : 'administrativos') . ', el máximo por caso: no se puede crear otro cobro.');
      return 0;
    }
    // Algo se cobró con el formulario abierto: el servicio, el transporte que faltaba u otra visita.
    if ($extra ? ($used !== (int) $context['visit_count'] || ($missingId > 0) !== $missing) : in_array($state, ['cobrado', 'transporte'], true)) {
      throw new \DomainException(self::$manualChargeServiceDone);
    }
    $contractNumber = $first([$contract['contrato'] ?? '', $ticket['contrato'] ?? '']);
    $this->db->insert($table, $schema->filterTableData($table, $links + [
      'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql,
      'id_ticket' => (string) $ticketId, 'id_empleado' => $employeeId, 'creador' => (string) ($actor['name'] ?? Auth::user()), 'nombre_empleado' => (string) ($actor['name'] ?? Auth::user()),
      'fecha' => $now, 'fecha_revision' => $now, 'fecha_ticket' => trim((string) ($ticket['fecha'] ?? '')), 'fue_pagado' => 'No', 'exportado' => 'No', 'estado' => 'Pendiente',
      'categoria' => $category,
      'descripcion' => 'Contrato #' . ($contractNumber !== '' ? $contractNumber : 'No asignado') . ': ' . $description,
      'valor' => (string) ($service + $transport), 'transporte' => (string) $transport, 'valor_revision' => (string) $service, 'valor_mantenimiento' => (string) $service,
      'sucursal' => $first([$ticket['id_sucursal'] ?? '', $contract['sucursal'] ?? '']), 'contrato' => $contractNumber,
      'inmueble' => $first([$contract['inmueble'] ?? '', $ticket['inmueble'] ?? '']), 'arrendatario' => $first([$contract['arrendatario'] ?? '', $ticket['arrendatario'] ?? '']),
      'id_contrato' => $this->correctiveReviewDigits($first([$contract['_ID'] ?? '', $ticket['id_contrato'] ?? ''])),
      'id_inmueble' => $this->correctiveReviewDigits($first([$ticket['id_inmueble'] ?? '', $contract['id_inmueble'] ?? ''])),
      'id_estudio_aseguradora' => $first([$ticket['id_estudio_aseguradora'] ?? '', $contract['id_estudio_aseguradora'] ?? '']),
    ]));
    $reportId = (int) $this->db->lastInsertId();
    // Con el caso cerrado no se toca fecha_actualizacion: es la fecha de cierre para la encuesta de atención (CaseSurveys).
    $touch = empty($context['closed']) ? ['fecha_actualizacion' => $now] : [];
    // El transporte de una visita no suma al contador: gastaría el cobro del acta que aún falta.
    if ($update = $schema->filterTableData($tickets, ['reportes' => (string) ($reports + ($extra ? 0 : 1)), 'tuvo_reporte' => 'Si', 'cct_modified' => $nowSql] + $touch)) {
      $this->db->update($tickets, $update, ['_ID' => $ticketId]);
    }
    return $reportId;
  }
}
