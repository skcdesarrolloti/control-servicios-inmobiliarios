<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\Inventory\InventoryBilling;
use SCM\Support\SchemaInspector;

/**
 * Cobro manual desde los casos de entrega y de recibo (Acciones del caso › Complementarias): un reporte administrativo
 * de servicio y transporte, solo servicio o solo transporte, para lo que no generó cobro solo (una visita adicional, un
 * recibo hecho por fuera del panel…). Usa el permiso admin_report_manage («crear reportes desde un caso»).
 *
 * Cuenta para el máximo de 2 reportes por caso, igual que los del inventario, la revisión y las actas: con 2 ya no deja
 * crear otro. El valor del servicio sugerido es la tarifa del caso (doble si es amoblado, de 2 pisos o más o de más de 3
 * habitaciones) y el transporte el configurado; ambos se pueden cambiar. Ver docs/cobro-manual-entrega-recibo.md.
 */
trait HandlesManualCaseCharges
{
  private static int $manualChargeMaxReports = 2;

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
      $allowed = $context['kind'] === 'recibo' ? $this->canAccessReceipt($ticketId) : $this->canAccessDeliveryReview($ticketId);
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

  /** Caso de entrega o de recibo con su contrato, inmueble e inventario. @return array<string,mixed> */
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
    } else {
      throw new \DomainException('El cobro manual es para los casos de entrega o de recibo de inmuebles.');
    }
    $reportsTable = $this->db->table('jet_cct_reportes_administrativos');
    $reports = $this->table_exists($reportsTable)
      ? $this->db->getResults("SELECT `_ID`, `categoria`, `valor`, `transporte`, `descripcion`, `fecha`, `cct_created`, `creador` FROM `{$reportsTable}` WHERE `id_ticket` = ? AND COALESCE(`cct_status`, 'publish') = 'publish' ORDER BY `_ID` ASC", [(string) $ticketId])
      : [];
    return $context + ['kind' => $kind, 'reports' => $reports, 'report_count' => (int) ($context['ticket']['reportes'] ?? 0), 'closed' => $this->adminDueStatusBucket($ticket) === 'cerrados'];
  }

  /** Tipos de reporte del cobro según el caso (los mismos de sus formularios). @return list<string> */
  private static function manualChargeCategories(string $kind): array
  {
    return $kind === 'recibo' ? ['Recibo', 'Revision antes de la desocupacion'] : ['Entrega', 'Revision antes de la ocupacion'];
  }

  /** @param array<string,mixed> $context */
  private function renderManualChargePanel(array $context, bool $created): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $money = fn(int $value): string => $this->format_cop_currency($value);
    $count = (int) $context['report_count'];
    $list = '';
    foreach ($context['reports'] as $report) {
      $date = (int) ($report['fecha'] ?? 0) > 0 ? date('d/m/Y', (int) $report['fecha']) : substr((string) ($report['cct_created'] ?? ''), 0, 10);
      $list .= '<li><strong>Reporte #' . $h($report['_ID']) . ' · ' . $h(trim((string) $report['categoria']) ?: '-') . '</strong><span>'
        . $h($money((int) ($report['valor'] ?? 0))) . ((int) ($report['transporte'] ?? 0) > 0 ? ' (transporte ' . $h($money((int) $report['transporte'])) . ')' : '')
        . ' · ' . $h($date) . ($report['creador'] ? ' · ' . $h($report['creador']) : '') . '</span></li>';
    }
    $existing = '<div class="scm-svc-look"><fieldset class="scm-prev-block"><legend>Reportes del caso (' . $count . ' de ' . self::$manualChargeMaxReports . ')</legend>'
      . ($list !== '' ? '<ul class="scm-charge-reports">' . $list . '</ul>' : '<p class="scm-prev-muted">Este caso aún no tiene reportes administrativos.</p>') . '</fieldset></div>';
    $wrap = static fn(string $inner, bool $message = false): string => '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act">' . $inner . ($message ? '<span data-corrective-review-message aria-live="polite"></span>' : '') . '</div>';
    if (!empty($context['closed'])) {
      return $wrap(($created ? '' : '<p class="scm-prev-warning">El caso está cerrado: ya no se puede crear un cobro manual.</p>') . $existing, true);
    }
    if ($count >= self::$manualChargeMaxReports) {
      return $wrap(($created ? '' : '<p class="scm-prev-warning">Este caso ya tiene ' . $count . ' reportes administrativos, el máximo por caso: no se puede crear otro cobro.</p>') . $existing, true);
    }
    $amounts = $this->deliveryActAmounts(['inventory' => $context['inventory'] ?? [], 'property' => $context['property'] ?? []], false);
    $transport = InventoryBilling::transport($this->inventoryConfig());
    $categories = '';
    foreach (self::manualChargeCategories((string) $context['kind']) as $i => $category) {
      $categories .= '<option value="' . $h($category) . '"' . ($i === 0 ? ' selected' : '') . '>' . $h($category) . '</option>';
    }
    $choice = static fn(string $value, string $label, bool $checked): string => '<label><input type="radio" name="cobro" value="' . $value . '" required' . ($checked ? ' checked' : '') . '><span>' . $label . '</span></label>';
    $field = static fn(string $name, string $label, int $value, string $when): string => '<label class="scm-delivery-field" data-charge-when="' . $when . '"><span>' . $h($label) . '</span><input type="text" inputmode="numeric" name="' . $name . '" data-charge-money value="' . $h(number_format($value, 0, ',', '.')) . '"></label>';
    $ticket = $context['ticket'];
    $transportOnly = $context['kind'] === 'entrega';
    $form = '<form class="scm-svc-look scm-charge-form" data-manual-charge-form autocomplete="off" novalidate>'
      . '<input type="hidden" name="ticket_pk" value="' . $h((string) ($ticket['_ID'] ?? '')) . '">'
      . '<h3>Cobro manual del caso #' . $h(trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) ($ticket['_ID'] ?? '')) . '</h3>'
      . '<p class="scm-inv-hint">Crea un reporte administrativo para cobrar lo que el caso no cobró solo. Cuenta para el máximo de ' . self::$manualChargeMaxReports . ' reportes por caso (este lleva ' . $count . ').</p>'
      . ($transportOnly
        // Entrega: el cobro manual es solo de transporte (el servicio lo cobran el inventario, la revisión y el acta).
        ? '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>Cobro de transporte</legend><input type="hidden" name="cobro" value="transporte">'
          . '<p class="scm-prev-muted">En los casos de entrega el cobro manual es solo de transporte.</p>'
          . '<div class="scm-delivery-grid">' . $field('transporte', 'Valor del transporte', $transport, 'transporte') . '</div>'
          . '<p class="scm-prev-muted">Transporte configurado: ' . $h($money($transport)) . '. Puedes cambiarlo.</p>'
          . '<p class="scm-charge-total">Total del reporte: <strong data-charge-total>' . $h($money($transport)) . '</strong></p></fieldset>'
        : '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>¿Qué se cobra? *</legend><div class="scm-prev-choice" role="radiogroup" aria-label="Qué se cobra">'
          . $choice('servicio_transporte', 'Servicio y transporte', true) . $choice('servicio', 'Solo servicio', false) . $choice('transporte', 'Solo transporte', false) . '</div>'
          . '<div class="scm-delivery-grid">'
          . $field('servicio', 'Valor del servicio', $amounts['servicio'], 'servicio')
          . $field('transporte', 'Valor del transporte', $transport, 'transporte') . '</div>'
          . '<p class="scm-prev-muted">Tarifa sugerida: ' . $h($money($amounts['servicio'])) . ($amounts['doble'] ? ' (doble: ' . $h(implode(', ', $amounts['motivos'])) . ')' : '') . ' · transporte ' . $h($money($transport)) . '. Puedes cambiarlos.</p>'
          . '<p class="scm-charge-total">Total del reporte: <strong data-charge-total>' . $h($money($amounts['servicio'] + $transport)) . '</strong></p></fieldset>')
      . '<div class="scm-delivery-grid"><label class="scm-delivery-field"><span>Tipo de reporte *</span><select name="categoria" required>' . $categories . '</select></label></div>'
      . '<div class="scm-delivery-obs"><label class="scm-prev-observation"><span>Evidencia escrita: qué se hizo y por qué el cobro es manual *</span><textarea name="descripcion" rows="3" maxlength="2000" required placeholder="Ej.: visita adicional para recibir llaves; el recibo se hizo con la aseguradora."></textarea></label></div>'
      . '<div class="scm-acta-actions"><button type="submit" class="scm-acta-button">Crear reporte de cobro</button><span data-corrective-review-message aria-live="polite"></span></div></form>';
    return $wrap($form . $existing);
  }

  /** @param array<string,mixed> $context @return array{message:string,report_id:string} */
  private function manualChargeCreate(array $context): array
  {
    if (!empty($context['closed'])) {
      throw new \DomainException('El caso está cerrado: ya no se puede crear un cobro manual.');
    }
    $mode = (string) ($_POST['cobro'] ?? '');
    if (!in_array($mode, ['servicio_transporte', 'servicio', 'transporte'], true)) {
      throw new \DomainException('Elige qué se cobra: servicio y transporte, solo servicio o solo transporte.');
    }
    if ($context['kind'] === 'entrega' && $mode !== 'transporte') {
      throw new \DomainException('En los casos de entrega el cobro manual es solo de transporte.');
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
    $evidence = mb_substr(trim(str_replace("\0", '', (string) ($_POST['descripcion'] ?? ''))), 0, 2000, 'UTF-8');
    if ($evidence === '') throw new \DomainException('Escribe la evidencia: qué se hizo y por qué el cobro es manual.');

    $schema = new SchemaInspector($this->db);
    $ticket = $context['ticket'];
    $ticketId = (int) $ticket['_ID'];
    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $what = self::caseChargeWhat($mode);
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      $reportId = $this->caseChargeReport($schema, $context, $category, 'cobro manual de ' . $what . '. ' . $evidence, $service, $transport, [], $actor, $employeeId, $now, true);
      $history = $this->db->table('jet_cct_historial_del_ticket');
      if ($schema->tableExists($history)) {
        $this->db->insert($history, $schema->filterTableData($history, [
          'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'fecha' => $now,
          'id_ticket' => (string) $ticketId, 'id_empleado' => $employeeId,
          'nombre' => (string) ($actor['name'] ?? Auth::user()), 'correo' => (string) ($actor['email'] ?? ''), 'celular' => (string) ($actor['phone'] ?? ''),
          'respuesta' => '<p>Cobro manual: reporte administrativo #' . $reportId . ' (' . htmlspecialchars($category, ENT_QUOTES, 'UTF-8') . ') por '
            . htmlspecialchars($this->format_cop_currency($service + $transport), ENT_QUOTES, 'UTF-8') . ' (' . $what . ').<br>' . nl2br(htmlspecialchars($evidence, ENT_QUOTES, 'UTF-8')) . '</p>',
        ]));
      }
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      if ($error instanceof \DomainException) throw $error;
      error_log('[cobro-manual] caso #' . $ticketId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible crear el reporte de cobro.');
    }
    return ['message' => 'Reporte administrativo #' . $reportId . ' creado por ' . $this->format_cop_currency($service + $transport) . ' (' . $what . ').', 'report_id' => (string) $reportId];
  }

  private static function caseChargeWhat(string $mode): string
  {
    return $mode === 'servicio_transporte' ? 'servicio y transporte' : ($mode === 'servicio' ? 'servicio' : 'transporte');
  }

  /**
   * Reporte administrativo de un caso de entrega o de recibo, dentro de la transacción de quien llama, y suma 1 al
   * contador del caso (máximo 2). Con el caso en el máximo: $failOnMax lanza el error; si no, devuelve 0 y no cobra.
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
    if ($reports >= self::$manualChargeMaxReports) {
      if ($failOnMax) throw new \DomainException('Este caso ya tiene ' . $reports . ' reportes administrativos, el máximo por caso: no se puede crear otro cobro.');
      return 0;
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
    if ($update = $schema->filterTableData($tickets, ['reportes' => (string) ($reports + 1), 'tuvo_reporte' => 'Si', 'fecha_actualizacion' => $now, 'cct_modified' => $nowSql])) {
      $this->db->update($tickets, $update, ['_ID' => $ticketId]);
    }
    return $reportId;
  }
}
