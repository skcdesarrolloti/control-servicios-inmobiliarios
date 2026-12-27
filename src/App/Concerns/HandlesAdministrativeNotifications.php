<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService;
use SCM\Modules\AdministrativeNotifications\CommunityRecordsService;

trait HandlesAdministrativeNotifications
{
  private function get_admin_notifications_service(): AdministrativeNotificationsService
  {
    return new AdministrativeNotificationsService($this->db);
  }

  public function ajax_handler_admin_notifications_panel(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para usar Notificaciones.');
    }

    try {
      $this->jsonOk(['html' => $this->render_admin_notifications_panel()]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_recipients(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para usar Notificaciones.');
    }

    $type = $this->sanitize_admin_notification_type((string) ($_POST['type'] ?? 'propietarios'));
    $query = trim(sanitize_text_field(wp_unslash((string) ($_POST['q'] ?? ''))));
    $fieldFilters = $this->admin_notification_field_filters($_POST);
    $contractStatus = $this->sanitize_admin_notification_contract_status((string) ($_POST['contract_status'] ?? ''));
    $inmuebleSimi = trim(sanitize_text_field(wp_unslash((string) ($_POST['inmueble_simi'] ?? ''))));
    $contractNumber = trim(sanitize_text_field(wp_unslash((string) ($_POST['contract_number'] ?? ''))));
    $page = max(1, (int) ($_POST['page'] ?? 1));

    try {
      $result = $this->get_admin_notifications_service()->search($type, $query, $page, 20, $contractStatus, $inmuebleSimi, $contractNumber, $fieldFilters);
      $this->jsonOk([
        'html' => $this->render_admin_notification_recipient_rows($result['rows']),
        'pagination' => $this->render_admin_notification_pagination($result),
        'total' => (int) ($result['total'] ?? 0),
        'page' => (int) ($result['page'] ?? 1),
        'pages' => (int) ($result['pages'] ?? 1),
        'type_label' => (string) ($result['type_label'] ?? ''),
      ]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_filtered_ids(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para usar Notificaciones.');
    }

    $type = $this->sanitize_admin_notification_type((string) ($_POST['type'] ?? 'propietarios'));
    $query = trim(sanitize_text_field(wp_unslash((string) ($_POST['q'] ?? ''))));
    $fieldFilters = $this->admin_notification_field_filters($_POST);
    $contractStatus = $this->sanitize_admin_notification_contract_status((string) ($_POST['contract_status'] ?? ''));
    $inmuebleSimi = trim(sanitize_text_field(wp_unslash((string) ($_POST['inmueble_simi'] ?? ''))));
    $contractNumber = trim(sanitize_text_field(wp_unslash((string) ($_POST['contract_number'] ?? ''))));

    try {
      $this->jsonOk($this->get_admin_notifications_service()->recipientSummariesForFilter($type, $query, 5000, $contractStatus, $inmuebleSimi, $contractNumber, $fieldFilters));
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_community_get(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para gestionar copropiedades.');
    }

    try {
      $service = new CommunityRecordsService($this->db);
      $id = max(0, (int) ($_POST['id'] ?? 0));
      $this->jsonOk([
        'record' => $id > 0 ? $service->find($id) : null,
        'options' => $service->options(),
      ]);
    } catch (\DomainException $e) {
      $this->jsonFail($e->getMessage());
    } catch (\Throwable $e) {
      error_log('[copropiedades] ' . $e->getMessage());
      $this->jsonFail('No se pudo cargar la copropiedad.');
    }
  }

  public function ajax_handler_admin_notifications_community_save(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('notifications_community_edit', 'Tu cargo no tiene permiso para editar comunidades.');
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para gestionar copropiedades.');
    }

    $fields = ['copropiedad', 'nit', 'administrador', 'contacto', 'indicativo', 'correo', 'barrio', 'direccion', 'tipo_cuenta', 'numero_cuenta', 'banco'];
    $input = [];
    foreach ($fields as $field) {
      $input[$field] = sanitize_text_field(wp_unslash((string) ($_POST[$field] ?? '')));
    }

    try {
      $this->jsonOk((new CommunityRecordsService($this->db))->save($input, max(0, (int) ($_POST['id'] ?? 0))));
    } catch (\DomainException $e) {
      $this->jsonFail($e->getMessage());
    } catch (\Throwable $e) {
      error_log('[copropiedades] ' . $e->getMessage());
      $this->jsonFail('No se pudo guardar la copropiedad. Inténtalo nuevamente.');
    }
  }

  public function ajax_handler_admin_notifications_community_contracts(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para gestionar copropiedades.');
    }

    $id = max(0, (int) ($_POST['id'] ?? 0));
    $query = trim(sanitize_text_field(wp_unslash((string) ($_POST['q'] ?? ''))));
    try {
      $service = new CommunityRecordsService($this->db);
      $this->jsonOk([
        'linked' => $id > 0 ? $service->linkedContracts($id) : [],
        'detected' => $id > 0 ? $service->detectedContracts($id) : [],
        'results' => $query !== '' ? $service->searchContracts($query) : [],
      ]);
    } catch (\DomainException $e) {
      $this->jsonFail($e->getMessage());
    } catch (\Throwable $e) {
      error_log('[copropiedades] ' . $e->getMessage());
      $this->jsonFail('No se pudieron consultar los contratos.');
    }
  }

  public function ajax_handler_admin_notifications_community_catalog_add(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('notifications_community_edit', 'Tu cargo no tiene permiso para editar el catálogo de comunidades.');
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para gestionar copropiedades.');
    }

    $catalog = sanitize_key((string) ($_POST['catalog'] ?? ''));
    $input = [];
    foreach (['banco', 'barrio', 'ciudad', 'departamento', 'pais', 'latitud', 'longitud', 'codigo_postal'] as $field) {
      $input[$field] = sanitize_text_field(wp_unslash((string) ($_POST[$field] ?? '')));
    }
    try {
      $service = new CommunityRecordsService($this->db);
      if ($catalog === 'bancos') {
        $this->jsonOk($service->addBank($input));
      } elseif ($catalog === 'barrios') {
        $this->jsonOk($service->addNeighborhood($input));
      } else {
        $this->jsonFail('Catálogo no válido.');
      }
    } catch (\DomainException $e) {
      $this->jsonFail($e->getMessage());
    } catch (\Throwable $e) {
      error_log('[copropiedades] ' . $e->getMessage());
      $this->jsonFail('No se pudo agregar al catálogo. Inténtalo nuevamente.');
    }
  }

  public function ajax_handler_admin_notifications_community_link(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('notifications_community_edit', 'Tu cargo no tiene permiso para vincular contratos a comunidades.');
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para gestionar copropiedades.');
    }

    $id = max(0, (int) ($_POST['id'] ?? 0));
    $contractId = max(0, (int) ($_POST['contract_id'] ?? 0));
    if ($id <= 0 || $contractId <= 0) {
      $this->jsonFail('Selecciona la copropiedad y el contrato a vincular.');
    }
    try {
      $service = new CommunityRecordsService($this->db);
      $result = (string) ($_POST['mode'] ?? '') === 'unlink'
        ? $service->unlinkContract($id, $contractId)
        : $service->linkContract($id, $contractId);
      $this->jsonOk($result + ['linked_contracts' => $service->linkedContracts($id), 'detected_contracts' => $service->detectedContracts($id)]);
    } catch (\DomainException $e) {
      $this->jsonFail($e->getMessage());
    } catch (\Throwable $e) {
      error_log('[copropiedades] ' . $e->getMessage());
      $this->jsonFail('No se pudo vincular el inmueble. Inténtalo nuevamente.');
    }
  }

  public function ajax_handler_admin_notifications_stats(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para consultar Notificaciones.');
    }

    try {
      $this->jsonOk(['stats' => $this->get_admin_notifications_service()->stats()]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_send(): void
  {
    try {
      $this->verifyCsrf();
    $this->requireDashboardAction('notifications_send', 'Tu cargo no tiene permiso para enviar notificaciones.');
      if (!$this->canAccessDashboardTab('notificaciones')) {
        $this->jsonFail('No tienes permiso para usar Notificaciones.');
      }

      $service = $this->get_admin_notifications_service();
      $type = $this->sanitize_admin_notification_type((string) ($_POST['type'] ?? 'propietarios'));
      $query = trim(sanitize_text_field(wp_unslash((string) ($_POST['q'] ?? ''))));
      $fieldFilters = $this->admin_notification_field_filters($_POST);
      $contractStatus = $this->sanitize_admin_notification_contract_status((string) ($_POST['contract_status'] ?? ''));
      $inmuebleSimi = trim(sanitize_text_field(wp_unslash((string) ($_POST['inmueble_simi'] ?? ''))));
      $contractNumber = trim(sanitize_text_field(wp_unslash((string) ($_POST['contract_number'] ?? ''))));
      $allFiltered = (string) ($_POST['all_filtered'] ?? '') === '1';
      $rawChannels = $_POST['channels'] ?? [];
      $rawIds = $_POST['ids'] ?? [];

      $channels = array_map(
        static fn($value): string => sanitize_key((string) $value),
        is_array($rawChannels) ? $rawChannels : [$rawChannels]
      );
      $ids = $allFiltered
        ? $service->idsForFilter($type, $query, 5000, $contractStatus, $inmuebleSimi, $contractNumber, $fieldFilters)
        : array_map('intval', is_array($rawIds) ? $rawIds : [$rawIds]);

      $subject = trim(sanitize_text_field(wp_unslash((string) ($_POST['subject'] ?? ''))));
      $message = trim(wp_kses_post(wp_unslash((string) ($_POST['message'] ?? ''))));
      $whatsappTemplate = sanitize_key((string) ($_POST['whatsapp_template'] ?? ''));
      $emailTemplate = sanitize_key((string) ($_POST['email_template'] ?? ''));
      $testOptions = [
        'enabled' => (string) ($_POST['test_mode'] ?? '') === '1',
        'email' => trim(sanitize_email(wp_unslash((string) ($_POST['test_email'] ?? '')))),
        'phone' => trim(sanitize_text_field(wp_unslash((string) ($_POST['test_phone'] ?? '')))),
      ];
      $rawImportPayload = $_POST['import_payload'] ?? '';
      $importPayloadRaw = is_array($rawImportPayload)
        ? ''
        : trim((string) $rawImportPayload);
      $importPayload = [];
      if ($importPayloadRaw !== '') {
        $decoded = json_decode($importPayloadRaw, true);
        if (!is_array($decoded)) {
          $decoded = json_decode(trim((string) wp_unslash($importPayloadRaw)), true);
        }
        if (is_array($decoded)) {
          $importPayload = $decoded;
        }
      }

      $emailCopyOptions = [
        'enabled' => (string) ($_POST['email_copy_enabled'] ?? '') === '1',
        'employee_ids' => $_POST['email_copy_employee_ids'] ?? [],
        'additional_emails' => wp_unslash($_POST['additional_emails'] ?? ''),
      ];
      $result = $service->enqueue($type, $ids, $channels, $subject, $message, $whatsappTemplate, $emailTemplate, $importPayload, AdministrativeNotificationsService::SMS_MAX, $testOptions, false, $emailCopyOptions);
      $queued = (int) ($result['queued'] ?? 0);
      $invalid = (int) ($result['invalid'] ?? 0);
      $failed = (int) ($result['failed'] ?? 0);
      $filtered = (int) ($result['filtered'] ?? 0);
      $messageText = $queued > 0
        ? sprintf('Se encolaron %d notificaciones.%s%s%s', $queued, $invalid > 0 ? " {$invalid} sin contacto valido." : '', $filtered > 0 ? " {$filtered} bloqueadas por preferencia." : '', $failed > 0 ? " {$failed} fallaron." : '')
        : 'No se pudo encolar ninguna notificacion. Revisa contactos y canales.';
      if (!empty($result['test_mode'])) {
        $messageText = 'MODO PRUEBA: ' . $messageText;
      }
      $this->jsonOk($result + ['message' => $messageText]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_import(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('notifications_import', 'Tu cargo no tiene permiso para importar bases de notificaciones.');
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para usar Notificaciones.');
    }

    $type = $this->sanitize_admin_notification_type((string) ($_POST['type'] ?? 'propietarios_activos'));
    $file = is_array($_FILES['file'] ?? null) ? $_FILES['file'] : [];

    try {
      $service = $this->get_admin_notifications_service();
      $result = $service->importRecipientsFromFile($type, $file);
      $matched = (int) ($result['matched'] ?? 0);
      $unmatched = (int) ($result['unmatched'] ?? 0);
      $duplicates = (int) ($result['duplicates'] ?? 0);
      $ambiguous = (int) ($result['ambiguous'] ?? 0);
      $usable = (int) ($result['usable_rows'] ?? 0);
      $suggestion = $matched === 0 ? $this->admin_notification_import_type_suggestion($service, $type, $file) : [];
      if ($matched > 0) {
        $message = sprintf('Excel importado: %d destinatarios encontrados de %d filas utiles.%s%s%s', $matched, $usable, $unmatched > 0 ? " {$unmatched} filas sin coincidencia." : '', $ambiguous > 0 ? " {$ambiguous} filas con coincidencia multiple sin marcar." : '', $duplicates > 0 ? " {$duplicates} duplicados omitidos." : '');
      } elseif ($suggestion !== []) {
        $message = sprintf(
          'No se marcaron destinatarios en %s. Este Excel coincide con %s (%d destinatarios). Cambia a esa pestana y vuelve a importar.',
          (string) ($result['type_label'] ?? $type),
          (string) ($suggestion['type_label'] ?? $suggestion['type'] ?? ''),
          (int) ($suggestion['matched'] ?? 0)
        );
      } elseif ($ambiguous > 0) {
        $message = sprintf('Excel importado: no se marco ningun destinatario porque %d filas tienen coincidencia multiple. Descarga el cruce y revisalas.', $ambiguous);
      } else {
        $message = 'No se encontraron destinatarios con ese Excel. Revisa columnas contrato, inmueble_simi o cedula.';
      }
      $this->jsonOk([
        'html' => $this->render_admin_notification_recipient_rows((array) ($result['rows'] ?? [])),
        'payload' => (array) ($result['payload'] ?? []),
        'report_rows' => (array) ($result['report_rows'] ?? []),
        'matched' => $matched,
        'unmatched' => $unmatched,
        'ambiguous' => $ambiguous,
        'duplicates' => $duplicates,
        'usable_rows' => $usable,
        'type_label' => (string) ($result['type_label'] ?? ''),
        'suggested_type' => (string) ($suggestion['type'] ?? ''),
        'suggested_type_label' => (string) ($suggestion['type_label'] ?? ''),
        'suggested_matched' => (int) ($suggestion['matched'] ?? 0),
        'message' => $message,
      ]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_payment_receipts_import(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('notifications_import', 'Tu cargo no tiene permiso para importar recibos de pago.');
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para usar Notificaciones.');
    }

    $type = $this->sanitize_admin_notification_type((string) ($_POST['type'] ?? 'copropiedades_activas'));
    $files = is_array($_FILES['receipts'] ?? null) ? $_FILES['receipts'] : [];

    try {
      $result = $this->get_admin_notifications_service()->analyzeCopropiedadPaymentReceipts($type, $files);
      $parts = [];
      foreach (['found' => 'con copropiedad', 'ambiguous' => 'con varias opciones', 'unmatched' => 'sin coincidencia', 'duplicates' => 'repetidos', 'already_sent' => 'ya enviados antes'] as $key => $label) {
        if ((int) ($result[$key] ?? 0) > 0) {
          $parts[] = (int) $result[$key] . ' ' . $label;
        }
      }
      $result['message'] = sprintf('%d PDF analizados: %s. Revisa y confirma.', (int) ($result['total'] ?? 0), $parts !== [] ? implode(', ', $parts) : 'sin datos');
      $this->jsonOk($result);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_payment_receipts_confirm(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('notifications_import', 'Tu cargo no tiene permiso para confirmar recibos de pago.');
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para usar Notificaciones.');
    }

    $type = $this->sanitize_admin_notification_type((string) ($_POST['type'] ?? 'copropiedades_activas'));
    $rows = json_decode((string) wp_unslash((string) ($_POST['rows'] ?? '')), true);
    if (!is_array($rows) || $rows === []) {
      $this->jsonFail('No hay comprobantes para confirmar.');
    }

    try {
      $result = $this->get_admin_notifications_service()->confirmCopropiedadPaymentReceipts($type, array_slice($rows, 0, 200));
      $matched = (int) ($result['matched'] ?? 0);
      $filesMatched = (int) ($result['files_matched'] ?? 0);
      $skipped = (int) ($result['unmatched'] ?? 0);
      $message = $matched > 0
        ? sprintf('Comprobantes listos: %d copropiedad(es) marcadas con %d PDF.%s', $matched, $filesMatched, $skipped > 0 ? " {$skipped} PDF no se incluyeron." : '')
        : 'Ningún PDF quedó asociado a una copropiedad. Revisa la tabla de revisión.';

      $this->jsonOk([
        'html' => $this->render_admin_notification_recipient_rows((array) ($result['rows'] ?? [])),
        'payload' => (array) ($result['payload'] ?? []),
        'report_rows' => (array) ($result['report_rows'] ?? []),
        'matched' => $matched,
        'files_matched' => $filesMatched,
        'unmatched' => $skipped,
        'type_label' => (string) ($result['type_label'] ?? ''),
        'message' => $message,
      ]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_queue(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para consultar la cola de Notificaciones.');
    }

    try {
      $service = $this->get_admin_notifications_service();
      $filters = $this->admin_notification_queue_filters();
      $this->jsonOk((string) ($_POST['view'] ?? '') === 'batches'
        ? $service->notificationQueueBatches($filters)
        : $service->notificationQueue($filters));
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_queue_export(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para exportar la cola de Notificaciones.');
    }

    try {
      $this->jsonOk($this->get_admin_notifications_service()->notificationQueueExport($this->admin_notification_queue_filters(), 5000));
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  /** @return array<string,mixed> */
  private function admin_notification_queue_filters(): array
  {
    return [
      'date_from' => trim(sanitize_text_field(wp_unslash((string) ($_POST['date_from'] ?? '')))),
      'date_to' => trim(sanitize_text_field(wp_unslash((string) ($_POST['date_to'] ?? '')))),
      'status' => sanitize_key((string) ($_POST['status'] ?? '')),
      'channel' => sanitize_key((string) ($_POST['channel'] ?? '')),
      'type' => sanitize_key((string) ($_POST['type'] ?? '')),
      'template' => trim(sanitize_text_field(wp_unslash((string) ($_POST['template'] ?? '')))),
      'q' => trim(sanitize_text_field(wp_unslash((string) ($_POST['q'] ?? '')))),
      'employee' => sanitize_key((string) ($_POST['employee'] ?? '')),
      'page' => max(1, (int) ($_POST['page'] ?? 1)),
      'per_page' => max(10, min(100, (int) ($_POST['per_page'] ?? 25))),
    ];
  }

  public function ajax_handler_admin_notifications_queue_message(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para ver los mensajes de la cola de Notificaciones.');
    }
    try {
      $this->jsonOk($this->get_admin_notifications_service()->queueMessageDetail(max(0, (int) ($_POST['queue_id'] ?? 0))));
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_queue_delete(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('notifications_queue_delete', 'Tu cargo no tiene permiso para eliminar mensajes de la cola.');
    if (!$this->canAccessDashboardTab('notificaciones')) {
      $this->jsonFail('No tienes permiso para eliminar registros de la cola de Notificaciones.');
    }

    $idsRaw = $_POST['ids'] ?? [];
    if (!is_array($idsRaw)) {
      $idsRaw = [];
    }
    $ids = array_values(array_filter(array_map('intval', $idsRaw), static fn(int $id): bool => $id > 0));
    $id = max(0, (int) ($_POST['id'] ?? 0));
    if ($ids === [] && $id > 0) {
      $ids = [$id];
    }
    try {
      $result = $this->get_admin_notifications_service()->deleteFailedQueueNotifications($ids);
      $deleted = (int) ($result['deleted'] ?? 0);
      $this->jsonOk([
        'deleted' => $deleted,
        'ids' => $ids,
        'message' => $deleted === 1 ? 'Registro fallido eliminado.' : $deleted . ' registros fallidos eliminados.',
      ]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  /** @param array<string,mixed> $file @return array{type:string,type_label:string,matched:int}|array{} */
  private function admin_notification_import_type_suggestion(AdministrativeNotificationsService $service, string $currentType, array $file): array
  {
    foreach (['arrendatarios_activos', 'propietarios_activos', 'copropiedades_activas'] as $candidateType) {
      if ($candidateType === $currentType) {
        continue;
      }
      try {
        $candidate = $service->importRecipientsFromFile($candidateType, $file);
      } catch (\Throwable $e) {
        continue;
      }
      $matched = (int) ($candidate['matched'] ?? 0);
      if ($matched > 0) {
        return [
          'type' => $candidateType,
          'type_label' => (string) ($candidate['type_label'] ?? $candidateType),
          'matched' => $matched,
        ];
      }
    }
    return [];
  }

  public function ajax_handler_admin_notifications_collection(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('collection_action', 'Tu cargo no tiene permiso para registrar gestiones de cobro.');
    if (!$this->canAccessDashboardTab('gestiones_cobro')) {
      $this->jsonFail('No tienes permiso para registrar gestiones de cobro.');
    }

    $service = $this->get_admin_notifications_service();
    $type = $this->sanitize_admin_notification_type((string) ($_POST['type'] ?? 'arrendatarios_activos'));
    if ($type !== 'arrendatarios_activos') {
      $this->jsonFail('La gestion de cobro solo aplica para Arrendatarios activos.');
    }

    $query = trim(sanitize_text_field(wp_unslash((string) ($_POST['q'] ?? ''))));
    $fieldFilters = $this->admin_notification_field_filters($_POST);
    $contractStatus = $this->sanitize_admin_notification_contract_status((string) ($_POST['contract_status'] ?? ''));
    $inmuebleSimi = trim(sanitize_text_field(wp_unslash((string) ($_POST['inmueble_simi'] ?? ''))));
    $contractNumber = trim(sanitize_text_field(wp_unslash((string) ($_POST['contract_number'] ?? ''))));
    $allFiltered = false;
    $rawIds = $_POST['ids'] ?? [];
    $ids = $allFiltered
      ? $service->idsForFilter($type, $query, 5000, $contractStatus, $inmuebleSimi, $contractNumber, $fieldFilters)
      : array_map('intval', is_array($rawIds) ? $rawIds : [$rawIds]);

    $payload = [
      'tipo_gestion_cobro' => sanitize_text_field(wp_unslash((string) ($_POST['tipo_gestion_cobro'] ?? 'Canon'))),
      'observacion' => trim(wp_kses_post(wp_unslash((string) ($_POST['observacion'] ?? '')))),
      'volver_llamar' => sanitize_text_field(wp_unslash((string) ($_POST['volver_llamar'] ?? 'No'))),
      'siguiente_fecha' => sanitize_text_field(wp_unslash((string) ($_POST['siguiente_fecha'] ?? ''))),
      'siguiente_hora' => sanitize_text_field(wp_unslash((string) ($_POST['siguiente_hora'] ?? ''))),
      'otro_horario_cobro' => trim(sanitize_text_field(wp_unslash((string) ($_POST['otro_horario_cobro'] ?? '')))),
      'contract_ids' => array_map('intval', is_array($_POST['contract_ids'] ?? null) ? (array) $_POST['contract_ids'] : [$_POST['contract_ids'] ?? 0]),
    ];
    $rawChannels = $_POST['notify_channels'] ?? [];
    $notifyChannels = array_map(
      static fn($value): string => sanitize_key((string) $value),
      is_array($rawChannels) ? $rawChannels : [$rawChannels]
    );
    $notifyChannels = array_values(array_unique(array_filter($notifyChannels, static fn(string $channel): bool => in_array($channel, ['email', 'sms', 'whatsapp'], true))));
    $rawCodeudorKeys = $_POST['notify_codeudor_keys'] ?? [];
    $notifyCodeudorKeys = array_values(array_unique(array_filter(array_map(static function ($value): string {
      $value = trim(sanitize_text_field(wp_unslash((string) $value)));
      return mb_substr($value, 0, 240, 'UTF-8');
    }, is_array($rawCodeudorKeys) ? $rawCodeudorKeys : [$rawCodeudorKeys]), static fn(string $value): bool => $value !== '')));
    $notifyCodeudores = $notifyCodeudorKeys !== [];
    $queuedDetail = $service->collectionNotificationMessage($payload);
    $queuedSmsDetail = $service->collectionSmsNotificationMessage($payload);

    try {
      $result = $service->registerCollectionManagement($ids, $payload);
      $created = (int) ($result['created'] ?? 0);
      $skipped = (int) ($result['skipped'] ?? 0);
      $portfolioId = max(0, (int) ($_POST['portfolio_id'] ?? 0));
      if ($portfolioId > 0 && $created > 0) {
        (new \SCM\Modules\CollectionManagement\CollectionPortfolioService($this->db))
          ->recordManagement($portfolioId, $created, (string) ($payload['observacion'] ?? ''));
      }
      $notifyResult = ['queued' => 0, 'failed' => 0, 'invalid' => 0, 'filtered' => 0];
      $codeudorNotifyResult = ['queued' => 0, 'failed' => 0, 'invalid' => 0, 'filtered' => 0, 'selected' => 0];
      $internalNotifyResult = ['queued' => 0, 'failed' => 0, 'invalid' => 0, 'filtered' => 0, 'selected' => 0];
      $notifyError = '';
      if ($created > 0 && $notifyChannels !== []) {
        try {
          $notifyIds = array_map('intval', (array) ($result['recipient_ids'] ?? $ids));
          $notificationMeta = $this->collection_management_notification_meta((array) ($result['managements'] ?? []));
          $nonSmsChannels = array_values(array_filter($notifyChannels, static fn(string $channel): bool => $channel !== 'sms'));
          if ($nonSmsChannels !== []) {
            $notifyResult = $this->merge_admin_notification_results($notifyResult, $service->enqueue(
              $type,
              $notifyIds,
              $nonSmsChannels,
              'Gestion de cobro de contrato de arrendamiento',
              $queuedDetail,
              'scm_arrendatario_gestion_cobro_v1',
              'scm_email_arrendatario_gestion_cobro_v1',
              $notificationMeta,
              AdministrativeNotificationsService::COLLECTION_SMS_MAX
            ));
          }
          if (in_array('sms', $notifyChannels, true)) {
            $notifyResult = $this->merge_admin_notification_results($notifyResult, $service->enqueue(
              $type,
              $notifyIds,
              ['sms'],
              'Gestion de cobro de contrato de arrendamiento',
              $queuedSmsDetail,
              '',
              '',
              $notificationMeta,
              AdministrativeNotificationsService::COLLECTION_SMS_MAX
            ));
          }
          if ($notifyCodeudores) {
            if ($nonSmsChannels !== []) {
              $codeudorNotifyResult = $this->merge_admin_notification_results($codeudorNotifyResult, $service->enqueueCollectionCodeudores(
                (array) ($result['managements'] ?? []),
                $nonSmsChannels,
                'Gestion de cobro de contrato de arrendamiento',
                $queuedDetail,
                'scm_arrendatario_gestion_cobro_v1',
                'scm_email_arrendatario_gestion_cobro_v1',
                AdministrativeNotificationsService::COLLECTION_SMS_MAX,
                $notifyCodeudorKeys
              ));
            }
            if (in_array('sms', $notifyChannels, true)) {
              $codeudorNotifyResult = $this->merge_admin_notification_results($codeudorNotifyResult, $service->enqueueCollectionCodeudores(
                (array) ($result['managements'] ?? []),
                ['sms'],
                'Gestion de cobro de contrato de arrendamiento',
                $queuedSmsDetail,
                '',
                '',
                AdministrativeNotificationsService::COLLECTION_SMS_MAX,
                $notifyCodeudorKeys
              ));
            }
          }
        } catch (\Throwable $notifyException) {
          $notifyError = $notifyException->getMessage();
        }
      }
      $internalNotifyError = '';
      if ($created > 0 && empty($notifyResult['email_queued']) && empty($codeudorNotifyResult['email_queued'])) {
        $internalIds = $this->internalNotificationRecipientsForAction('gestion_cobro');
        if ($internalIds !== []) {
          try {
            $internalMessage = $this->collection_management_internal_notification_message((array) ($result['managements'] ?? []), $payload, $queuedDetail, $created, $skipped);
            $internalNotifyResult = $service->enqueueConfigured(
              'funcionarios',
              $internalIds,
              ['email'],
              'Nueva gestion de cobro registrada',
              $internalMessage,
              '',
              AdministrativeNotificationsService::DEFAULT_EMAIL_TEMPLATE,
              $this->collection_management_notification_meta_for_recipients((array) ($result['managements'] ?? []), $internalIds),
              AdministrativeNotificationsService::SMS_MAX
            );
          } catch (\Throwable $internalException) {
            $internalNotifyError = $internalException->getMessage();
          }
        }
      }
      $queued = (int) ($notifyResult['queued'] ?? 0) + (int) ($codeudorNotifyResult['queued'] ?? 0);
      $internalQueued = (int) ($internalNotifyResult['queued'] ?? 0);
      $codeudoresSelected = (int) ($codeudorNotifyResult['selected'] ?? 0);
      $message = $created > 0
        ? sprintf('Se registraron %d gestiones de cobro.%s%s%s%s%s', $created, $skipped > 0 ? " {$skipped} contratos omitidos." : '', $queued > 0 ? " {$queued} notificaciones encoladas." : '', $codeudoresSelected > 0 ? " Incluye {$codeudoresSelected} codeudor(es)." : '', $internalQueued > 0 ? " {$internalQueued} aviso(s) interno(s)." : '', ($notifyError !== '' || $internalNotifyError !== '') ? ' No se pudo encolar todo: ' . trim($notifyError . ' ' . $internalNotifyError) : '')
        : 'No se registro ninguna gestion de cobro. Revisa que los arrendatarios tengan contratos activos.';
      $this->jsonOk($result + [
        'message' => $message,
        'notifications' => $notifyResult,
        'codeudor_notifications' => $codeudorNotifyResult,
        'internal_notifications' => $internalNotifyResult,
        'notification_error' => $notifyError,
        'internal_notification_error' => $internalNotifyError,
        'queued_channels' => $notifyChannels,
        'queued_detail' => $queuedDetail,
      ]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_collection_options(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('gestiones_cobro')) {
      $this->jsonFail('No tienes permiso para consultar contratos de gestión de cobro.');
    }

    $rawIds = $_POST['ids'] ?? [];
    $ids = array_values(array_unique(array_filter(array_map(
      'intval',
      is_array($rawIds) ? $rawIds : [$rawIds]
    ), static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
      $this->jsonFail('Selecciona al menos un arrendatario activo.');
    }
    if (count($ids) > 100) {
      $this->jsonFail('Selecciona máximo 100 arrendatarios por gestión.');
    }

    try {
      $contracts = $this->get_admin_notifications_service()
        ->collectionContractOptionsForRecipientIds($ids);
      $this->jsonOk([
        'contracts' => $contracts,
        'contract_count' => count($contracts),
        'codeudor_count' => array_sum(array_map(
          static fn(array $contract): int => count((array) ($contract['codeudores'] ?? [])),
          $contracts
        )),
      ]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_collection_queue(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('gestiones_cobro')) {
      $this->jsonFail('No tienes permiso para ver las notificaciones de gestiones de cobro.');
    }

    $managementId = max(0, (int) ($_POST['management_id'] ?? 0));
    try {
      $result = $this->get_admin_notifications_service()->collectionManagementQueue($managementId);
      $this->jsonOk([
        'html' => $this->render_collection_management_queue_rows((array) ($result['rows'] ?? [])),
        'stats' => (array) ($result['stats'] ?? []),
        'management_id' => (int) ($result['management_id'] ?? $managementId),
      ]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  public function ajax_handler_admin_notifications_collection_log(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('gestiones_cobro')) {
      $this->jsonFail('No tienes permiso para ver las gestiones de cobro.');
    }

    try {
      $this->jsonOk([
        'html' => $this->render_collection_management_panel($_POST),
      ]);
    } catch (\Throwable $e) {
      $this->jsonFail($e->getMessage());
    }
  }

  /** @param array<string,mixed> $base @param array<string,mixed> $extra @return array<string,mixed> */
  private function merge_admin_notification_results(array $base, array $extra): array
  {
    foreach (['queued', 'failed', 'invalid', 'filtered', 'email_queued'] as $key) {
      $base[$key] = (int) ($base[$key] ?? 0) + (int) ($extra[$key] ?? 0);
    }
    $base['selected'] = max((int) ($base['selected'] ?? 0), (int) ($extra['selected'] ?? 0));
    $channels = [];
    foreach (array_merge((array) ($base['channels'] ?? []), (array) ($extra['channels'] ?? [])) as $channel) {
      $channel = trim((string) $channel);
      if ($channel !== '') {
        $channels[$channel] = $channel;
      }
    }
    $base['channels'] = array_values($channels);
    if (!empty($extra['type'])) {
      $base['type'] = $extra['type'];
    }
    return $base;
  }

  /** @param array<int,array<string,mixed>> $managements @param array<string,mixed> $payload */
  private function collection_management_internal_notification_message(array $managements, array $payload, string $queuedDetail, int $created, int $skipped): string
  {
    $typeLabel = trim((string) ($payload['tipo_gestion_cobro'] ?? ''));
    $observation = trim(html_entity_decode(strip_tags((string) ($payload['observacion'] ?? '')), ENT_QUOTES, 'UTF-8'));
    $sender = trim(Auth::user());
    if ($sender === '') {
      $sender = 'Funcionario';
    }

    $lines = [
      'Se registraron ' . $created . ' gestión(es) de cobro desde el módulo Gestiones de cobro.',
      'Realizado por: ' . $sender . '.',
    ];
    if ($typeLabel !== '') {
      $lines[] = 'Tipo de gestión: ' . $typeLabel . '.';
    }
    if ($queuedDetail !== '') {
      $lines[] = 'Detalle notificado al cliente: ' . $queuedDetail;
    } elseif ($observation !== '') {
      $lines[] = 'Observación: ' . $observation;
    }
    if ($skipped > 0) {
      $lines[] = 'Contratos omitidos: ' . $skipped . '.';
    }

    $summary = [];
    foreach (array_slice($managements, 0, 8) as $management) {
      if (!is_array($management)) {
        continue;
      }
      $contract = trim((string) ($management['contract_number'] ?? ''));
      $property = trim((string) ($management['property'] ?? ''));
      $piece = trim(($contract !== '' ? 'Contrato ' . $contract : '') . ($property !== '' ? ' · Inmueble ' . $property : ''));
      if ($piece !== '') {
        $summary[] = $piece;
      }
    }
    if ($summary !== []) {
      $lines[] = 'Registros: ' . implode('; ', $summary) . (count($managements) > count($summary) ? '; y más.' : '.');
    }

    return implode("\n\n", $lines);
  }

  /** @param array<int,array<string,mixed>> $managements @return array<int,array<string,mixed>> */
  private function collection_management_notification_meta(array $managements): array
  {
    $out = [];
    foreach ($managements as $management) {
      if (!is_array($management)) {
        continue;
      }
      $recipientId = (int) ($management['recipient_id'] ?? 0);
      $managementId = (int) ($management['id'] ?? 0);
      if ($recipientId <= 0 || $managementId <= 0) {
        continue;
      }
      if (!isset($out[$recipientId])) {
        $out[$recipientId] = [
          '__notification_meta' => [
            'collection_management' => [
              'managements' => [],
            ],
          ],
        ];
      }
      $out[$recipientId]['__notification_meta']['collection_management']['managements'][] = [
        'id' => $managementId,
        'contract_id' => (int) ($management['contract_id'] ?? 0),
        'contract_number' => (string) ($management['contract_number'] ?? ''),
        'property' => (string) ($management['property'] ?? ''),
        'type' => (string) ($management['type'] ?? ''),
      ];
    }
    return $out;
  }

  /** @param array<int,array<string,mixed>> $managements @param int[] $recipientIds @return array<int,array<string,mixed>> */
  private function collection_management_notification_meta_for_recipients(array $managements, array $recipientIds): array
  {
    $cleanManagements = [];
    foreach ($managements as $management) {
      if (!is_array($management)) {
        continue;
      }
      $managementId = (int) ($management['id'] ?? 0);
      if ($managementId <= 0) {
        continue;
      }
      $cleanManagements[] = [
        'id' => $managementId,
        'contract_id' => (int) ($management['contract_id'] ?? 0),
        'contract_number' => (string) ($management['contract_number'] ?? ''),
        'property' => (string) ($management['property'] ?? ''),
        'type' => (string) ($management['type'] ?? ''),
      ];
    }
    if ($cleanManagements === []) {
      return [];
    }

    $out = [];
    foreach (array_values(array_unique(array_filter(array_map('intval', $recipientIds), static fn(int $id): bool => $id > 0))) as $recipientId) {
      $out[$recipientId] = [
        '__notification_meta' => [
          'collection_management' => [
            'managements' => $cleanManagements,
          ],
        ],
      ];
    }
    return $out;
  }

  /** @param array<int,array<string,mixed>> $rows */
  private function render_collection_management_queue_rows(array $rows): string
  {
    if ($rows === []) {
      return '<div class="scm-admin-notif-empty"><strong>Sin notificaciones relacionadas</strong><span>Esta gesti&oacute;n no tiene mensajes en cola. Si es una gesti&oacute;n anterior a esta mejora, puede no tener trazabilidad en meta_json.</span></div>';
    }

    $html = '<div class="scm-collection-queue-list">';
    foreach ($rows as $row) {
      $channel = strtolower(trim((string) ($row['channel'] ?? '')));
      $status = strtolower(trim((string) ($row['status'] ?? '')));
      $html .= '<article class="scm-collection-queue-item scm-collection-queue-item--' . esc_attr($status !== '' ? $status : 'unknown') . '">';
      $html .= '<div class="scm-collection-queue-main">';
      $html .= '<span class="scm-collection-queue-channel scm-collection-queue-channel--' . esc_attr($channel !== '' ? $channel : 'default') . '">' . esc_html((string) ($row['channel_label'] ?? $channel ?: 'Canal')) . '</span>';
      $html .= '<div>';
      $html .= '<strong>' . esc_html((string) (($row['destination_name'] ?? '') ?: 'Destinatario')) . '</strong>';
      $html .= '<small>' . esc_html((string) (($row['destination'] ?? '') ?: 'Sin destino')) . '</small>';
      $html .= '</div>';
      $role = trim((string) ($row['recipient_role_label'] ?? ''));
      if ($role !== '') {
        $html .= '<span class="scm-collection-queue-role">' . esc_html($role) . '</span>';
      }
      $html .= '</div>';
      $html .= '<div class="scm-collection-queue-meta">';
      $html .= '<span class="scm-collection-queue-status scm-collection-queue-status--' . esc_attr($status !== '' ? $status : 'unknown') . '">' . esc_html((string) ($row['status_label'] ?? $status ?: 'Sin estado')) . '</span>';
      $html .= '<small>Intentos: ' . esc_html((string) ((int) ($row['attempts'] ?? 0))) . '</small>';
      $html .= '<small>Creada: ' . esc_html((string) ($row['created_at'] ?? '')) . '</small>';
      $html .= '</div>';
      $subject = trim((string) ($row['subject'] ?? ''));
      if ($subject !== '') {
        $html .= '<p class="scm-collection-queue-subject">' . esc_html($subject) . '</p>';
      }
      $message = trim((string) ($row['message_text'] ?? ''));
      if ($message !== '') {
        $html .= '<pre class="scm-collection-queue-message">' . esc_html($message) . '</pre>';
      }
      $error = trim((string) ($row['last_error'] ?? ''));
      if ($error !== '') {
        $html .= '<p class="scm-collection-queue-error">' . esc_html($error) . '</p>';
      }
      $html .= '</article>';
    }
    $html .= '</div>';
    return $html;
  }

  private function sanitize_admin_notification_type(string $type): string
  {
    $type = sanitize_key($type);
    return array_key_exists($type, $this->get_admin_notifications_service()->types())
      ? $type
      : 'propietarios_activos';
  }

  private function sanitize_admin_notification_contract_status(string $status): string
  {
    $status = sanitize_key($status);
    return in_array($status, ['activos', 'no_activos'], true) ? $status : '';
  }

  /**
   * @param array<string,mixed> $input
   * @return array{name:string,email:string,phone:string,document:string}
   */
  private function admin_notification_field_filters(array $input): array
  {
    return [
      'name' => trim(sanitize_text_field(wp_unslash((string) ($input['nombre'] ?? $input['name'] ?? '')))),
      'email' => trim(sanitize_text_field(wp_unslash((string) ($input['correo'] ?? $input['email'] ?? '')))),
      'phone' => trim(sanitize_text_field(wp_unslash((string) ($input['celular'] ?? $input['phone'] ?? '')))),
      'document' => trim(sanitize_text_field(wp_unslash((string) ($input['documento'] ?? $input['document'] ?? '')))),
    ];
  }

  /** @param array<int,array<string,mixed>> $rows */
  private function render_admin_notification_recipient_rows(array $rows): string
  {
    if ($rows === []) {
      return '<div class="scm-admin-notif-empty"><strong>No hay destinatarios.</strong><span>Prueba con otro tipo o cambia la busqueda.</span></div>';
    }

    $html = '';
    foreach ($rows as $row) {
      $id = (int) ($row['_ID'] ?? 0);
      if ($id <= 0) {
        continue;
      }
      $name = trim((string) ($row['nombre'] ?? 'Sin nombre'));
      $typeLabel = trim((string) ($row['tipo_label'] ?? 'Destinatario'));
      $actorType = trim((string) ($row['tipo_actor'] ?? ''));
      $email = trim((string) ($row['correo'] ?? ''));
      $document = trim((string) ($row['documento'] ?? ''));
      $phone = trim((string) ($row['celular_normalizado'] ?? ($row['celular'] ?? '')));
      $rawPhone = trim((string) ($row['celular'] ?? ''));
      $contractLabel = trim((string) ($row['contrato_arrendamiento_estado'] ?? ''));
      $contractSummary = trim((string) ($row['contratos_arrendamiento_resumen'] ?? ''));
      $importMeta = is_array($row['_scm_import_meta'] ?? null) ? $row['_scm_import_meta'] : [];
      $contractClass = match ($contractLabel) {
        'Activo' => 'is-active-contract',
        'No activo' => 'is-inactive-contract',
        'Sin contrato' => 'is-empty-contract',
        default => '',
      };

      $html .= '<div class="scm-admin-notif-recipient" data-admin-notif-recipient-row data-admin-notif-recipient-id="' . esc_attr((string) $id) . '" data-admin-notif-recipient-name="' . esc_attr($name) . '" data-admin-notif-recipient-type="' . esc_attr($typeLabel) . '" data-admin-notif-recipient-document="' . esc_attr($document) . '" data-admin-notif-recipient-email="' . esc_attr($email) . '" data-admin-notif-recipient-phone="' . esc_attr($phone !== '' ? $phone : $rawPhone) . '" data-admin-notif-recipient-contract="' . esc_attr($contractSummary) . '">';
      $html .= '<input type="checkbox" value="' . esc_attr((string) $id) . '" data-admin-notif-recipient aria-label="Seleccionar ' . esc_attr($name) . '">';
      $html .= '<span class="scm-admin-notif-avatar" aria-hidden="true">' . esc_html(mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8')) . '</span>';
      $html .= '<span class="scm-admin-notif-person">';
      $html .= '<strong>' . esc_html($name) . '</strong>';
      $html .= '<small>' . esc_html($typeLabel) . ' · ID ' . esc_html((string) $id) . ' · ' . esc_html($document !== '' ? 'Doc/NIT: ' . $document : 'Sin documento') . '</small>';
      if ($contractLabel !== '') {
        $html .= '<span class="scm-admin-notif-contract-badge ' . esc_attr($contractClass) . '">' . esc_html($contractLabel) . '</span>';
      }
      if ($contractSummary !== '') {
        $html .= '<span class="scm-admin-notif-contract-summary">' . esc_html($contractSummary) . '</span>';
      }
      if ($importMeta !== []) {
        $importBits = [];
        foreach ([
          'contrato_excel' => 'Contrato',
          'inmueble_simi_excel' => 'Inmueble',
          'canon_excel' => 'Canon',
          'mes_excel' => 'Periodo',
        ] as $key => $label) {
          $value = trim((string) ($importMeta[$key] ?? ''));
          if ($value !== '' && $value !== 'Sin canon en Excel') {
            $importBits[] = $label . ': ' . $value;
          }
        }
        if ($importBits !== []) {
          $html .= '<span class="scm-admin-notif-import-summary">' . esc_html('Excel · ' . implode(' · ', $importBits)) . '</span>';
        }
      }
      $html .= '</span>';
      $html .= '<span class="scm-admin-notif-contact">';
      $html .= '<span class="' . ($email !== '' ? 'is-ready' : 'is-missing') . '"><span class="material-symbols-outlined" aria-hidden="true">mail</span><span class="sr-only">Email: </span>' . esc_html($email !== '' ? $email : 'Sin correo') . '</span>';
      $html .= '<span class="' . ($phone !== '' ? 'is-ready' : 'is-missing') . '"><span class="material-symbols-outlined" aria-hidden="true">smartphone</span><span class="sr-only">Celular: </span>' . esc_html($phone !== '' ? $phone : ($rawPhone !== '' ? $rawPhone : 'Sin numero')) . '</span>';
      $html .= '</span>';
      $html .= '<span class="scm-admin-notif-row-actions" aria-label="Acciones rapidas de contacto">';
      if (str_starts_with($actorType, 'copropiedades_')) {
        $html .= '<button type="button" class="scm-admin-notif-row-action scm-admin-notif-row-action--edit" data-admin-notif-community-edit="' . esc_attr((string) $id) . '" title="Editar ' . esc_attr($name) . '"><span class="material-symbols-outlined" aria-hidden="true">edit</span>Editar</button>';
      }
      $html .= '<button type="button" class="scm-admin-notif-row-action scm-admin-notif-row-action--email" data-admin-notif-single-channel="email" data-admin-notif-single-id="' . esc_attr((string) $id) . '" title="Enviar Email a ' . esc_attr($name) . '"><span class="material-symbols-outlined" aria-hidden="true">mail</span>Email</button>';
      $html .= '<button type="button" class="scm-admin-notif-row-action scm-admin-notif-row-action--sms" data-admin-notif-single-channel="sms" data-admin-notif-single-id="' . esc_attr((string) $id) . '" title="Enviar SMS a ' . esc_attr($name) . '"><span class="material-symbols-outlined" aria-hidden="true">sms</span>SMS</button>';
      $html .= '<button type="button" class="scm-admin-notif-row-action scm-admin-notif-row-action--whatsapp" data-admin-notif-single-channel="whatsapp" data-admin-notif-single-id="' . esc_attr((string) $id) . '" title="Enviar WhatsApp a ' . esc_attr($name) . '"><span class="material-symbols-outlined" aria-hidden="true">chat</span>WhatsApp</button>';
      $html .= '<button type="button" class="scm-admin-notif-row-action scm-admin-notif-row-action--all" data-admin-notif-single-all-channels data-admin-notif-single-id="' . esc_attr((string) $id) . '" title="Enviar por todos los canales a ' . esc_attr($name) . '"><span class="material-symbols-outlined" aria-hidden="true">send</span>Todos</button>';
      $html .= '</span>';
      $html .= '</div>';
    }

    return $html !== '' ? $html : '<div class="scm-admin-notif-empty"><strong>No hay destinatarios validos.</strong></div>';
  }

  /** @param array{page:int,pages:int,total:int,per_page:int} $result */
  private function render_admin_notification_pagination(array $result): string
  {
    $page = max(1, (int) ($result['page'] ?? 1));
    $pages = max(1, (int) ($result['pages'] ?? 1));
    $total = max(0, (int) ($result['total'] ?? 0));
    if ($pages <= 1) {
      return '<span class="scm-admin-notif-page-info">Total: ' . esc_html((string) $total) . '</span>';
    }

    $nav = static fn(int $target, string $label, bool $disabled): string => '<button type="button" class="scm-admin-notif-page-nav" data-admin-notif-page="' . esc_attr((string) $target) . '"' . ($disabled ? ' disabled' : '') . '>' . esc_html($label) . '</button>';

    // Current page with two neighbours on each side, plus first/last and gaps.
    $start = max(1, $page - 2);
    $end = min($pages, $page + 2);
    $items = [];
    if ($start > 1) {
      $items[] = 1;
      if ($start > 2) {
        $items[] = 'gap';
      }
    }
    for ($i = $start; $i <= $end; $i++) {
      $items[] = $i;
    }
    if ($end < $pages) {
      if ($end < $pages - 1) {
        $items[] = 'gap';
      }
      $items[] = $pages;
    }
    $numbers = '';
    foreach ($items as $item) {
      if ($item === 'gap') {
        $numbers .= '<span class="scm-admin-notif-page-gap">...</span>';
        continue;
      }
      $isActive = $item === $page;
      $numbers .= '<button type="button" class="scm-admin-notif-page-number' . ($isActive ? ' is-active' : '') . '" data-admin-notif-page="' . esc_attr((string) $item) . '"' . ($isActive ? ' aria-current="page"' : '') . '>' . esc_html((string) $item) . '</button>';
    }

    $html = '<div class="scm-admin-notif-pagination-summary"><strong>P&aacute;gina ' . esc_html((string) $page) . ' de ' . esc_html((string) $pages) . '</strong><span>' . esc_html((string) $total) . ' registro(s)</span></div>';
    $html .= '<div class="scm-admin-notif-pagination-actions">';
    $html .= $nav(1, 'Primera', $page <= 1);
    $html .= $nav(max(1, $page - 1), 'Anterior', $page <= 1);
    $html .= '<div class="scm-admin-notif-page-numbers">' . $numbers . '</div>';
    $html .= $nav(min($pages, $page + 1), 'Siguiente', $page >= $pages);
    $html .= $nav($pages, 'Última', $page >= $pages);
    $html .= '</div>';
    return $html;
  }
}
