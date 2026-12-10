<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\App;
use SCM\Modules\Metrics\CaseMetricsReport;
use SCM\Modules\Metrics\QuoteLedgerReconciliation;
use SCM\Modules\Metrics\QuoteMetricsReport;

trait HandlesMetricsPanels
{
  public function ajax_handler_case_metrics(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_casos')) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    try {
      $snapshot = (new CaseMetricsReport($this->db))->snapshot();
      $today = (new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota')))->format('Y-m-d');
      $snapshot['compliance_html'] = \SCM\Modules\Metrics\EmployeeBudgetView::casesCard(\SCM\Modules\Metrics\EmployeeBudgetReport::remote()->caseSummary($today), true);
      $this->jsonOk($snapshot);
    } catch (\Throwable $exception) {
      error_log('[case-metrics] ' . $exception->getMessage());
      $this->jsonFail('No se pudieron cargar las métricas de casos.');
    }
  }

  /** Métricas de revisiones de servicios públicos y de revisión preventiva (HTML listo para el panel). */
  public function ajax_handler_maintenance_metrics(): void
  {
    $this->verifyCsrf();
    $report = sanitize_key((string) ($_POST['report'] ?? ''));
    if ($report === \SCM\Modules\Metrics\EmployeeBudgetView::REPORT) {
      $this->respondEmployeeBudget();
      return;
    }
    if ($report === \SCM\Modules\Metrics\EmployeeBudgetView::TEAM_REPORT) {
      $this->respondTeamBudget();
      return;
    }
    // Cada informe tiene su propio permiso (Métricas › Revisión preventiva, Servicios públicos, Crecimiento).
    $reportTab = ['preventiva' => 'metricas_preventivas', 'servicios' => 'metricas_servicios_publicos', 'crecimiento' => 'metricas_crecimiento'][$report] ?? '';
    if ($reportTab === '' || !$this->canAccessDashboardTab($reportTab)) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    if (!isset(\SCM\Modules\Metrics\MaintenanceMetricsView::REPORTS[$report])) {
      $this->jsonFail('Métrica no válida.');
    }
    try {
      [$fromTs, $toTs, $from, $to] = (new \SCM\Modules\Metrics\MaintenanceMetricsReport($this->db))->periodFromInput(wp_unslash($_POST));
      $data = $this->maintenanceMetricsData($report, $fromTs, $toTs, $to);
      $this->jsonOk(['html' => (new \SCM\Modules\Metrics\MaintenanceMetricsView())->render($report, $data, $from, $to), 'from' => $from, 'to' => $to]);
    } catch (\Throwable $exception) {
      error_log('[maintenance-metrics] ' . $exception->getMessage());
      $this->jsonFail('No se pudieron cargar las métricas.');
    }
  }

  /**
   * Datos de Revisión preventiva (`preventiva`), Servicios públicos (`servicios`) o Crecimiento (`crecimiento`).
   * Los comparten el panel y la API de métricas (public/metrics-api.php) para que den las mismas cifras.
   * @return array<string,mixed>
   */
  public function maintenanceMetricsData(string $report, int $fromTs, int $toTs, string $to): array
  {
    $metrics = new \SCM\Modules\Metrics\MaintenanceMetricsReport($this->db);
    if ($report === 'crecimiento') {
      return $metrics->growth($fromTs, $toTs);
    }
    if ($report === 'servicios') {
      $payload = $this->get_pending_controller()->buildServiciosPublicosPayload([]);
      return $metrics->publicServices($fromTs, $toTs, (array) ($payload['items'] ?? []), (array) ($payload['configuration_items'] ?? []))
        + $this->reviewCompliance($to);
    }
    $payload = $this->get_pending_controller()->buildPreventivasPayload([]);
    $settings = $this->adminDueCalendarSettings();
    $until = strtotime('+20 years') ?: PHP_INT_MAX;
    $types = ['ticket_preventiva_sin_cita' => 'sin_cita', 'preventiva_cita_sin_realizar' => 'cita_sin_realizar', 'preventiva_sin_enviar' => 'sin_enviar'];
    $queues = array_fill_keys(array_values($types), ['total' => 0, 'overdue' => 0]);
    $events = array_merge($this->adminDuePreventivaTicketItems($settings, 0, $until), $this->adminDuePreventivaItems($settings, 0, $until));
    foreach ($events as $event) {
      $key = $types[(string) ($event['tipo_vencimiento'] ?? '')] ?? '';
      if ($key === '') continue;
      $queues[$key]['total']++;
      if (strtolower((string) ($event['estado'] ?? '')) === 'vencido') $queues[$key]['overdue']++;
    }
    return $metrics->preventive($fromTs, $toTs, (array) ($payload['items'] ?? []), $queues) + $this->reviewCompliance($to);
  }

  /** PDF de Métricas › Documentación API externas: todos los apartados o solo `apartado`. */
  public function ajax_handler_metrics_api_docs_pdf(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_api_docs')) {
      $this->jsonFail('No tienes permiso para ver la documentación de la API.');
    }
    $group = sanitize_key((string) ($_POST['apartado'] ?? ''));
    $group = isset(\SCM\Modules\Metrics\MetricsApiDocsView::GROUPS[$group]) ? $group : null;
    $html = \SCM\Modules\Metrics\MetricsApiDocsView::documentHtml(rtrim((string) SCM_BASE_URL, '/') . '/metrics-api.php', $group, (string) \SCM\Core\Auth::user());
    $root = dirname(__DIR__, 3);
    $bytes = \SCM\Support\HtmlPdfRenderer::render($html, 'Documentación API externas', [
      'stylesheets' => [$root . '/public/assets/css/api-docs-document.css'], 'external_fonts' => false,
      'body_class' => 'apd-page', 'wrapper_class' => 'apd-root', 'container_class' => 'apd-container', 'allow_fallback' => false,
    ]);
    if ($bytes === null) {
      $this->jsonFail('No se pudo generar el PDF. Verifica el servicio de PDF e intenta nuevamente.');
    }
    if (ob_get_level() > 0) ob_end_clean();
    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="documentacion-api-' . ($group ?? 'completa') . '.pdf"');
    header('Content-Length: ' . (string) strlen($bytes));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $bytes;
    exit;
  }

  /** Cumplimiento del mes en que termina el periodo. @return array{stats:?array,statsYear:int,statsMonth:int} */
  private function reviewCompliance(string $to): array
  {
    $year = (int) substr($to, 0, 4);
    $month = (int) substr($to, 5, 2);
    return ['stats' => \SCM\Modules\Metrics\EmployeeBudgetReport::remote()->reviewStats($year, $month), 'statsYear' => $year, 'statsMonth' => $month];
  }

  /** Siempre lee al funcionario de la sesión: el id no llega desde el navegador. */
  private function respondEmployeeBudget(): void
  {
    if (!$this->canAccessDashboardTab('mis_presupuestos')) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    $this->sendEmployeeBudget(\SCM\Core\Auth::employeeId(), \SCM\Core\Auth::userCargo(), '', 'No se pudo cargar tu información desde Reportes.');
  }

  /** El id llega del navegador: solo se atiende si es uno de los funcionarios configurados en filtros. */
  private function respondTeamBudget(): void
  {
    if (!$this->canAccessDashboardTab('presupuestos_funcionarios')) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    $employeeId = trim(sanitize_text_field(wp_unslash((string) ($_POST['funcionario'] ?? ''))));
    if ($employeeId === '') {
      $this->jsonOk(['html' => \SCM\Modules\Metrics\EmployeeBudgetView::employeePrompt()]);
      return;
    }
    foreach (\SCM\Support\FuncionarioOptions::panelFuncionarios($this->db) as $employee) {
      if ((string) $employee['id'] === $employeeId) {
        $this->sendEmployeeBudget($employeeId, (string) $employee['id_cargo'], (string) $employee['name'], 'No se pudo cargar la información del funcionario desde Reportes.');
        return;
      }
    }
    $this->jsonFail('El funcionario no está configurado en los filtros.');
  }

  /** @param string $employeeName vacío cuando el funcionario consulta lo suyo */
  private function sendEmployeeBudget(string $employeeId, string $cargoId, string $employeeName, string $failure): void
  {
    $today = new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota'));
    $currentYear = (int) $today->format('Y');
    $year = max($currentYear - 1, min($currentYear, (int) ($_POST['year'] ?? $currentYear)));
    $lastMonth = $year === $currentYear ? (int) $today->format('n') : 12;
    $month = max(1, min($lastMonth, (int) ($_POST['month'] ?? $lastMonth)));
    try {
      $remote = \SCM\Modules\Metrics\EmployeeBudgetReport::remote();
      $report = $remote->build($employeeId, $year, $month);
      $lastDay = $today->setDate($year, $month, 1)->modify('last day of this month');
      $cutDate = ($lastDay > $today ? $today : $lastDay)->format('Y-m-d');
      $report['compliance'] = $remote->compliance($employeeId, $cargoId, $year, $month, $cutDate);
      $vista = (string) ($_POST['vista'] ?? 'mes') === 'acumulado' ? 'acumulado' : 'mes';
      $this->jsonOk(['html' => (new \SCM\Modules\Metrics\EmployeeBudgetView())->render($report, $vista, $employeeName)]);
    } catch (\Throwable $exception) {
      error_log('[employee-budget] ' . $exception->getMessage());
      $this->jsonFail($failure);
    }
  }

  public function ajax_handler_quote_metrics(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_cotizaciones')) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    try {
      $snapshot = (new QuoteMetricsReport($this->db, App::settings()))->snapshot();
      $snapshot['can_edit_response'] = $this->canUseDashboardAction('quote_respond');
      $snapshot['can_edit_quote'] = $this->canUseDashboardAction('quote_edit');
      $this->jsonOk($snapshot);
    } catch (\Throwable $exception) {
      error_log('[quote-metrics] ' . $exception->getMessage());
      $this->jsonFail('No se pudieron cargar las cotizaciones.');
    }
  }

  public function ajax_handler_maintenance_cost_benefit(): void
  {
    $this->verifyCsrf();
    $scope = sanitize_key((string) ($_POST['scope'] ?? ''));
    $config = \SCM\Modules\Metrics\MaintenanceCostBenefitReport::SCOPES[$scope] ?? null;
    if ($config === null || !$this->canAccessDashboardTab($config['tab'])) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    try {
      $this->jsonOk((new \SCM\Modules\Metrics\MaintenanceCostBenefitReport($this->db))->snapshot($scope));
    } catch (\Throwable $exception) {
      error_log('[maintenance-cost-benefit] ' . $exception->getMessage());
      $this->jsonFail('No se pudo cargar el costo-beneficio.');
    }
  }

  public function ajax_handler_quote_response_date(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_cotizaciones') || !$this->canUseDashboardAction('quote_respond')) {
      $this->jsonFail('No tienes permiso para completar fechas de respuesta.');
    }
    $decoded = json_decode(wp_unslash((string) ($_POST['changes'] ?? '[]')), true);
    $changes = [];
    foreach (is_array($decoded) ? $decoded : [] as $change) {
      if (is_array($change)) {
        $changes[] = ['id' => (int) ($change['id'] ?? 0), 'date' => trim((string) ($change['date'] ?? ''))];
      }
    }
    try {
      $this->jsonOk((new QuoteMetricsReport($this->db, App::settings()))->setResponseDates(
        $changes,
        $this->current_employee_id(),
        (string) ($_POST['overwrite'] ?? '') === '1'
      ));
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      $this->jsonFail($exception->getMessage());
    } catch (\Throwable $exception) {
      error_log('[quote-response-date] ' . $exception->getMessage());
      $this->jsonFail('No se pudieron guardar las fechas de respuesta.');
    }
  }

  /**
   * Conciliación por inmueble: corrige la fecha de respuesta, el valor total y/o la administración
   * de una cotización. Solo se envían los campos que cambiaron; cada uno exige su permiso.
   */
  public function ajax_handler_quote_ledger_update(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_cotizaciones')) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    $id = (int) ($_POST['cotizacion_id'] ?? 0);
    $text = static function (string $key): ?string {
      $value = trim(sanitize_text_field(wp_unslash((string) ($_POST[$key] ?? ''))));
      return $value === '' ? null : $value;
    };
    $money = static function (string $key): ?int {
      $raw = preg_replace('/\D+/', '', (string) ($_POST[$key] ?? '')) ?? '';
      return $raw === '' ? null : (int) $raw;
    };
    $state = $text('estado');
    $created = $text('fecha_creacion');
    $response = $text('fecha_respuesta');
    $total = $money('total');
    $admin = $money('administracion');
    if ($state === null && $created === null && $response === null && $total === null && $admin === null) {
      $this->jsonFail('No hay cambios para guardar.');
    }
    if (($state !== null || $response !== null) && !$this->canUseDashboardAction('quote_respond')) {
      $this->jsonFail('No tienes permiso para cambiar el estado o la fecha de respuesta.');
    }
    if (($created !== null || $total !== null || $admin !== null) && !$this->canUseDashboardAction('quote_edit')) {
      $this->jsonFail('No tienes permiso para editar cotizaciones.');
    }
    $actor = $this->current_employee_id();
    $report = new QuoteMetricsReport($this->db, App::settings());
    try {
      $result = ['id' => $id];
      if ($state !== null || $created !== null || $response !== null) {
        $result = $report->updateStatusAndDates($id, $state, $created, $response, $actor) + $result;
      }
      if ($total !== null || $admin !== null) {
        $result += $report->updateValues($id, $total, $admin, $actor);
      }
      $this->jsonOk($result);
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      $this->jsonFail($exception->getMessage());
    } catch (\Throwable $exception) {
      error_log('[quote-ledger-update] ' . $exception->getMessage());
      $this->jsonFail('No se pudo guardar la cotización.');
    }
  }

  public function ajax_handler_quote_assign_property(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_cotizaciones') || !$this->canUseDashboardAction('quote_edit')) {
      $this->jsonFail('No tienes permiso para editar cotizaciones.');
    }
    $decoded = json_decode(wp_unslash((string) ($_POST['ids'] ?? '[]')), true);
    try {
      $this->jsonOk((new QuoteMetricsReport($this->db, App::settings()))->assignCaseProperty(
        array_map('intval', is_array($decoded) ? $decoded : []),
        $this->current_employee_id()
      ));
    } catch (\InvalidArgumentException | \RuntimeException $exception) {
      $this->jsonFail($exception->getMessage());
    } catch (\Throwable $exception) {
      error_log('[quote-assign-property] ' . $exception->getMessage());
      $this->jsonFail('No se pudo asignar el inmueble.');
    }
  }

  public function ajax_handler_quote_ledger(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('metricas_cotizaciones')) {
      $this->jsonFail('No tienes permiso para ver métricas.');
    }
    $file = $_FILES['auxiliar'] ?? null;
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
      $this->jsonFail('Sube el auxiliar contable (.xls o .xlsx).');
    }
    if ((int) ($file['size'] ?? 0) > 5 * 1024 * 1024) {
      $this->jsonFail('El auxiliar supera 5 MB.');
    }
    try {
      $report = new QuoteMetricsReport($this->db, App::settings());
      $snapshot = $report->snapshot();
      $quotes = array_map(static fn(array $row): array => array_combine($snapshot['columns'], $row), $snapshot['rows']);
      $reconciliation = new QuoteLedgerReconciliation();
      $entries = $reconciliation->parse((string) $file['tmp_name'], (string) ($file['name'] ?? ''));
      $this->jsonOk($reconciliation->reconcile($entries, $quotes));
    } catch (\RuntimeException $exception) {
      $this->jsonFail($exception->getMessage());
    } catch (\Throwable $exception) {
      error_log('[quote-ledger] ' . $exception->getMessage());
      $this->jsonFail('No se pudo conciliar el auxiliar.');
    }
  }
}
