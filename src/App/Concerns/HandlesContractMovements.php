<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\ContractMovements\ContractEndDates;
use SCM\Modules\ContractMovements\ContractMovementsReport;
use SCM\Modules\ContractMovements\ContractSimiAudit;
use SCM\Modules\ContractMovements\ContractVacatePlan;
use SCM\Modules\ContractMovements\VacateReportDocument;
use SCM\Modules\ContractMovements\VacateReportService;

trait HandlesContractMovements
{
  /**
   * Grupos de los popups de desocupación del mes en curso en Colombia: "Contratos por desocupar" (recibos, cartas
   * contestadas y avisos) y "Bloquear en copropiedad" (los de propiedad horizontal que salen en 30 días).
   * @param list<string> $keys alertas activas del cargo
   * @return list<array<string,mixed>>
   */
  private function contractMoveOutAlertGroups(array $keys): array
  {
    $plan = new ContractVacatePlan($this->db);
    $entries = $plan->entries();
    $today = ContractVacatePlan::today();
    // Por terminar es una parte de Desocupaciones (Cartera o Métricas); 'metricas_por_terminar' es el permiso anterior.
    $canOpen = $this->canAccessDashboardTab('cartera_desocupaciones') || $this->canAccessDashboardTab('metricas_desocupaciones')
      || $this->canAccessDashboardTab('metricas_por_terminar');
    $groups = [];
    if (in_array('contratos_por_desocupar', $keys, true)) {
      $groups = ContractVacatePlan::moveOutAlertGroups($entries, $plan->contracts(), $today, $canOpen);
    }
    if (in_array('copropiedad_por_salir', $keys, true)) {
      $groups = array_merge($groups, ContractVacatePlan::copropiedadAlertGroups($entries, $today, $canOpen));
    }
    return $groups;
  }

  /** Informe de cartera: ocupaciones y desocupaciones del mes, vista previa, informes generados y funcionarios para el envío. */
  public function ajax_handler_vacate_report_data(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('cartera_informe_desocupaciones')) {
      $this->jsonFail('No tienes permiso para el informe de cartera.');
    }
    $year = max(2000, min(2100, (int) ($_POST['year'] ?? date('Y'))));
    $month = max(1, min(12, (int) ($_POST['month'] ?? date('n'))));
    try {
      $data = (new ContractVacatePlan($this->db))->month($year, $month);
      $service = new VacateReportService($this->db);
      $this->jsonOk([
        'data' => $data,
        'preview_html' => VacateReportDocument::render(['data' => $data]),
        'history' => $service->recent(),
        'staff' => VacateReportService::staff($this->db),
      ]);
    } catch (\Throwable $exception) {
      error_log('[vacate-report-data] ' . $exception->getMessage());
      $this->jsonFail('No se pudo consultar el informe de cartera.');
    }
  }

  public function ajax_handler_vacate_report_save(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('cartera_informe_desocupaciones')) {
      $this->jsonFail('No tienes permiso para generar el informe de cartera.');
    }
    $service = new VacateReportService($this->db);
    try {
      $report = $service->create(
        (int) ($_POST['year'] ?? 0),
        (int) ($_POST['month'] ?? 0),
        strip_tags(wp_unslash((string) ($_POST['body'] ?? ''))),
        $this->lease_contract_sender()
      );
    } catch (\DomainException $exception) {
      $this->jsonFail($exception->getMessage());
    } catch (\Throwable $exception) {
      error_log('[vacate-report-save] ' . $exception->getMessage());
      $this->jsonFail('No se pudo generar el informe.');
    }
    $history = $service->recent();
    $saved = array_values(array_filter($history, static fn(array $item): bool => (int) $item['id'] === (int) $report['id']))[0] ?? [];
    $pdfUrl = (string) ($saved['pdf_url'] ?? '');
    $this->jsonOk([
      'message' => 'Informe #' . $report['id'] . ' generado' . ($pdfUrl !== '' ? ' con su PDF.' : '. El PDF se generará al enviarlo (el servicio de PDF no respondió).'),
      'report' => ['id' => $report['id'], 'periodo' => $report['data']['periodo'] ?? '', 'url' => VacateReportService::panelUrl((int) $report['id']), 'pdf_url' => $pdfUrl],
      'history' => $history,
    ]);
  }

  public function ajax_handler_vacate_report_send(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('cartera_informe_desocupaciones')) {
      $this->jsonFail('No tienes permiso para enviar el informe de cartera.');
    }
    $service = new VacateReportService($this->db);
    $recipients = array_values(array_filter(array_map('intval', (array) ($_POST['recipients'] ?? [])), static fn(int $id): bool => $id > 0));
    $channels = array_values(array_filter(array_map('strval', (array) ($_POST['channels'] ?? []))));
    try {
      $result = $service->send((int) ($_POST['report_id'] ?? 0), $recipients, $channels, $this->lease_contract_sender());
    } catch (\DomainException $exception) {
      $this->jsonFail($exception->getMessage());
    } catch (\Throwable $exception) {
      error_log('[vacate-report-send] ' . $exception->getMessage());
      $this->jsonFail('No se pudo enviar el informe.');
    }
    if ($result['email'] + $result['whatsapp'] === 0) {
      $this->jsonFail('No se encoló ningún envío.' . ($result['skipped'] ? ' Revisa: ' . implode(', ', $result['skipped']) . '.' : ''));
    }
    $this->jsonOk([
      'message' => 'Informe enviado. Correos en cola: ' . $result['email'] . ' · WhatsApp en cola: ' . $result['whatsapp'] . '.'
        . ($result['skipped'] ? ' Sin enviar: ' . implode(', ', $result['skipped']) . '.' : ''),
      'history' => $service->recent(),
    ]);
  }

  public function ajax_handler_contract_movements(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_contratos')) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    try {
      $this->jsonOk((new ContractMovementsReport($this->db))->snapshot());
    } catch (\Throwable $exception) {
      error_log('[contract-movements] ' . $exception->getMessage());
      $this->jsonFail('No se pudieron cargar las ocupaciones y desocupaciones.');
    }
  }

  /**
   * Desocupaciones › Por terminar: actualizar la fecha fin de contratos renovados. Modos: `update` (un contrato),
   * `preview` (lee el Excel y valida sin guardar) e `import` (guarda las filas listas de la vista previa).
   */
  public function ajax_handler_contract_end_date(): void
  {
    $this->verifyCsrf();
    $mode = is_string($_POST['mode'] ?? null) ? $_POST['mode'] : '';
    // Uno a uno también desde el liquidador de créditos; el Excel, solo desde Por terminar.
    if (!$this->canAccessDashboardTab('metricas_contratos') && !($mode === 'update' && $this->canViewOwnerCredits())) {
      $this->jsonFail('No tienes permiso para ver los contratos por terminar.');
    }
    $this->requireDashboardAction('contract_end_date_update', 'Tu cargo no tiene permiso para actualizar la fecha fin de los contratos.');
    $service = new ContractEndDates($this->db);
    try {
      if ($mode === 'preview') {
        $file = is_array($_FILES['file'] ?? null) ? $_FILES['file'] : [];
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int) ($file['size'] ?? 0) <= 0) {
          throw new \DomainException('Selecciona el archivo de Excel con los contratos.');
        }
        if ((int) $file['size'] > 5 * 1024 * 1024) {
          throw new \DomainException('El archivo pesa más de 5 MB.');
        }
        $name = (string) ($file['name'] ?? '');
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['xlsx', 'xls', 'csv'], true)) {
          throw new \DomainException('Sube un archivo .xlsx, .xls o .csv.');
        }
        $this->jsonOk($service->preview((string) ($file['tmp_name'] ?? ''), $name));
      }
      // Quien actualiza queda en el historial con su id_empleado real, no con el _ID de la sesión.
      $employeeId = $this->current_employee_id();
      if ($employeeId === '') {
        $this->jsonFail('Tu usuario no tiene un id de funcionario asociado.');
      }
      $actor = ['id_empleado' => $employeeId, 'name' => Auth::user()];
      $reason = is_string($_POST['motivo'] ?? null) ? $_POST['motivo'] : '';
      if ($mode === 'update') {
        $result = $service->update((int) ($_POST['contract_id'] ?? 0), is_string($_POST['fecha'] ?? null) ? $_POST['fecha'] : '', $reason, $actor);
        $this->jsonOk($result + ['message' => 'Fecha fin del contrato #' . $result['contrato'] . ' actualizada al ' . ContractVacatePlan::dmy($result['nueva']) . '; quedó en el historial del contrato y del inmueble.']);
      }
      if ($mode === 'import') {
        $rows = json_decode(is_string($_POST['rows'] ?? null) ? $_POST['rows'] : '[]', true);
        if (!is_array($rows) || $rows === []) {
          throw new \DomainException('No hay contratos para actualizar.');
        }
        $rows = array_values(array_filter(array_map(static fn($row): array => is_array($row) ? ['contrato' => (string) ($row['contrato'] ?? ''), 'fecha' => (string) ($row['fecha'] ?? '')] : [], $rows)));
        $result = $service->import($rows, $reason, $actor);
        $this->jsonOk($result + ['message' => count($result['updated']) . ' contrato(s) actualizado(s)' . ($result['errors'] !== [] ? '; ' . count($result['errors']) . ' no se pudieron actualizar' : '') . '. Cada cambio quedó en el historial del contrato y del inmueble.']);
      }
      $this->jsonFail('Acción no válida.');
    } catch (\InvalidArgumentException | \DomainException $exception) {
      $this->jsonFail($exception->getMessage());
    } catch (\Throwable $exception) {
      error_log('[contract-end-date] ' . $exception->getMessage());
      $this->jsonFail('No se pudo actualizar la fecha fin.');
    }
  }

  public function ajax_handler_contract_simi_audit(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_contratos')) {
      $this->jsonFail('No tienes permiso para auditar contratos.');
    }
    // Quien audita queda en el historial con su id_empleado real, no con el _ID de la sesión.
    $employeeId = $this->current_employee_id();
    if ($employeeId === '') {
      $this->jsonFail('Tu usuario no tiene un id de funcionario asociado.');
    }
    try {
      $result = (new ContractSimiAudit($this->db))->save(
        (int) ($_POST['contract_id'] ?? 0),
        is_string($_POST['estado_simi'] ?? null) ? $_POST['estado_simi'] : '',
        is_string($_POST['observaciones_estado_simi'] ?? null) ? $_POST['observaciones_estado_simi'] : '',
        ['id_empleado' => $employeeId, 'name' => Auth::user()],
        is_array($_POST['corrections'] ?? null) ? array_filter($_POST['corrections'], 'is_string') : []
      );
      $this->jsonOk($result + ['message' => $result['changed'] ? 'Auditoría guardada y registrada en el historial del inmueble y del contrato.' : 'No hubo cambios en la auditoría.']);
    } catch (\InvalidArgumentException | \DomainException $exception) {
      $this->jsonFail($exception->getMessage());
    } catch (\Throwable $exception) {
      error_log('[contract-simi-audit] ' . $exception->getMessage());
      $this->jsonFail('No se pudo guardar la auditoría del contrato.');
    }
  }
}
