<?php

declare(strict_types=1);

namespace SCM\Modules\ContractMovements;

/**
 * Documento del informe de desocupaciones: el mismo HTML se ve en el panel (vista previa), en el enlace firmado
 * que se envía a gerencia y al imprimir. Sin sucursal; quien lo hizo va al final como "Realizado por".
 */
final class VacateReportDocument
{
  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function money(int $value): string
  {
    return '$ ' . number_format($value, 0, ',', '.');
  }

  /**
   * Informe completo. Sin $report['id'] es una vista previa (aún no guardada).
   * @param array<string,mixed> $report id, body, data, created_by_name, created_by_cargo, created_at
   */
  public static function render(array $report, string $logoUrl = ''): string
  {
    $data = (array) ($report['data'] ?? []);
    $body = trim((string) ($report['body'] ?? ''));
    $id = (int) ($report['id'] ?? 0);
    $created = (int) ($report['created_at'] ?? 0);
    $signature = implode(' - ', array_filter([trim((string) ($report['created_by_name'] ?? '')), trim((string) ($report['created_by_cargo'] ?? ''))]));
    return '<article class="vr-doc">'
      . '<header class="vr-head">' . ($logoUrl !== '' ? '<img class="vr-logo" src="' . self::e($logoUrl) . '" alt="SKC SuCasa Inmobiliaria">' : '')
      . '<div><p class="vr-kicker">SKC SuCasa Inmobiliaria · Actividades de cartera</p><h1>Informe de desocupaciones · ' . self::e($data['periodo'] ?? '') . '</h1>'
      . '<p class="vr-meta">' . ($id > 0 ? 'Informe #' . $id . ' · generado el ' . date('d/m/Y H:i', $created) : 'Vista previa · las cifras se guardan al generar el informe') . '</p></div></header>'
      . self::kpis($data)
      // El análisis va antes de las tablas: es lo primero que lee gerencia.
      . ($body !== '' ? '<section class="vr-section vr-body"><h2>Informe del funcionario</h2><div class="vr-text">' . nl2br(self::e($body)) . '</div></section>' : '')
      . self::tables($data)
      . ($signature !== '' ? '<footer class="vr-sign"><span>Realizado por</span><strong>' . self::e($signature) . '</strong>' . ($created > 0 ? '<small>' . date('d/m/Y', $created) . '</small>' : '') . '</footer>' : '')
      . '</article>';
  }

  /** KPIs y tablas: realizadas, pendientes con fecha, imprevistos y atrasadas. @param array<string,mixed> $data */
  public static function sections(array $data): string
  {
    return self::kpis($data) . self::tables($data);
  }

  /** @param array<string,mixed> $data */
  private static function kpis(array $data): string
  {
    $t = (array) ($data['totales'] ?? []);
    return '<div class="vr-kpis">'
      . self::kpi('Desocupaciones realizadas', (int) ($t['realizadas'] ?? 0), self::money((int) ($t['canon_realizadas'] ?? 0)) . ' de canon', 'done')
      . self::kpi('Pendientes por desocupar', (int) ($t['pendientes'] ?? 0), self::money((int) ($t['canon_pendientes'] ?? 0)) . ' de canon', 'pending')
      . self::kpi('Imprevistos', (int) ($t['imprevistos'] ?? 0), 'Multa, permiso o salida anticipada', 'unplanned')
      . self::kpi('Pendientes en copropiedad', (int) ($t['con_copropiedad'] ?? 0), 'Bloquear en el programa contable', 'coprop')
      . '</div>';
  }

  /** @param array<string,mixed> $data */
  private static function tables(array $data): string
  {
    $html = self::table('Desocupaciones realizadas', 'Contratos marcados como recibidos con fecha de recibo en el mes.', (array) ($data['realizadas'] ?? []), 'Fecha de recibo', false);
    $html .= self::table('Contratos pendientes por desocupar', 'Salida prevista en el mes por caso de recibo, carta de terminación o no prórroga contestada o aviso de desocupación.', (array) ($data['pendientes'] ?? []), 'Fecha prevista', true);
    $html .= self::table('Imprevistos del mes', 'Salidas que no estaban planeadas al fin del contrato: multa de tres cánones, permiso del propietario, mutuo acuerdo o salida anticipada.', (array) ($data['imprevistos'] ?? []), 'Fecha', false, true);
    if (!empty($data['atrasadas'])) {
      $html .= self::table('Pendientes de meses anteriores', 'Debían salir en los 90 días anteriores y el contrato aún no figura como recibido.', (array) $data['atrasadas'], 'Fecha prevista', true);
    }
    return $html;
  }

  private static function kpi(string $label, int $value, string $note, string $tone): string
  {
    return '<div class="vr-kpi is-' . $tone . '"><span>' . self::e($label) . '</span><strong>' . $value . '</strong><small>' . self::e($note) . '</small></div>';
  }

  /** @param list<array<string,mixed>> $rows */
  private static function table(string $title, string $hint, array $rows, string $dateLabel, bool $showOrigin, bool $unplanned = false): string
  {
    $html = '<section class="vr-section"><h2>' . self::e($title) . ' <em>' . count($rows) . '</em></h2><p class="vr-hint">' . self::e($hint) . '</p>';
    if ($rows === []) {
      return $html . '<p class="vr-empty">Sin registros en el periodo.</p></section>';
    }
    $html .= '<div class="vr-table-wrap"><table class="vr-table"><thead><tr><th>' . self::e($dateLabel) . '</th>' . ($unplanned ? '<th>Situación</th>' : '') . '<th>Contrato</th><th>Inmueble y dirección</th><th>Arrendatario</th>'
      . ($unplanned ? '<th>Motivo</th>' : ($showOrigin ? '<th>Origen</th>' : '')) . '<th class="is-num">Canon</th></tr></thead><tbody>';
    foreach ($rows as $row) {
      $coprop = trim((string) ($row['copropiedad'] ?? ''));
      $html .= '<tr' . ($coprop !== '' ? ' class="is-coprop"' : '') . '><td>' . self::e(ContractVacatePlan::dmy((string) ($row['fecha'] ?? ''))) . (!empty($row['vencida']) ? '<small class="is-bad">Fecha vencida</small>' : '') . '</td>'
        . ($unplanned ? '<td>' . self::e($row['situacion'] ?? '') . '</td>' : '')
        . '<td>#' . self::e($row['contrato'] ?? '') . '</td>'
        . '<td>' . self::e(trim(($row['inmueble'] ?? '') !== '' ? 'Inmueble ' . $row['inmueble'] : '')) . '<small>' . self::e($row['direccion'] ?? '') . '</small>' . ($coprop !== '' ? '<small class="vr-coprop">Copropiedad · ' . self::e($coprop) . '</small>' : '') . '</td>'
        . '<td>' . self::e($row['arrendatario'] ?? '') . '</td>'
        . ($unplanned ? '<td>' . self::e($row['imprevisto_motivo'] ?? '') . '</td>' : ($showOrigin ? '<td>' . self::e($row['origen_label'] ?? '') . (($row['motivo'] ?? '') !== '' ? '<small>' . self::e($row['motivo']) . '</small>' : '') . (!empty($row['imprevisto']) ? '<small class="vr-unplanned">Imprevisto</small>' : '') . '</td>' : ''))
        . '<td class="is-num">' . self::e(self::money((int) ($row['canon'] ?? 0))) . '</td></tr>';
    }
    return $html . '</tbody></table></div></section>';
  }

  /** Estilos del documento (pantalla e impresión compacta). */
  public static function styles(): string
  {
    return <<<'CSS'
.vr-doc{--navy:#0f1e36;--muted:#64748b;--line:#e2e8f0;font-family:Poppins,system-ui,-apple-system,"Segoe UI",sans-serif;color:#0b1c30;max-width:1100px;margin:0 auto;background:#fff;border:1px solid var(--line);border-radius:18px;padding:28px;box-sizing:border-box}
.vr-head{display:flex;align-items:center;gap:18px;padding-bottom:16px;border-bottom:3px solid #F8CF4A;margin-bottom:18px}
.vr-logo{width:64px;height:64px;object-fit:contain}
.vr-kicker{margin:0;font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--muted)}
.vr-head h1{margin:4px 0 2px;font-size:22px;color:var(--navy)}
.vr-meta{margin:0;font-size:12px;color:var(--muted)}
.vr-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:18px}
.vr-kpi{border:1px solid var(--line);border-left:4px solid #cbd5e1;border-radius:12px;padding:10px 12px;display:flex;flex-direction:column;gap:2px}
.vr-kpi span{font-size:11.5px;font-weight:600;color:var(--muted)}.vr-kpi strong{font-size:24px;color:var(--navy)}.vr-kpi small{font-size:11px;color:var(--muted)}
.vr-kpi.is-done{border-left-color:#be123c}.vr-kpi.is-pending{border-left-color:#0f1e36}.vr-kpi.is-unplanned{border-left-color:#6d28d9}.vr-kpi.is-coprop{border-left-color:#d97706;background:#fffbeb}
.vr-section{margin-top:18px}
.vr-section h2,.vr-hint{break-after:avoid;page-break-after:avoid}
.vr-body{break-inside:avoid;page-break-inside:avoid}
.vr-section h2{margin:0;font-size:15px;color:var(--navy)}.vr-section h2 em{font-style:normal;display:inline-block;min-width:22px;padding:1px 8px;margin-left:6px;border-radius:99px;background:#eef2ff;font-size:12px;text-align:center}
.vr-hint{margin:2px 0 8px;font-size:11.5px;color:var(--muted)}.vr-empty{margin:0;padding:10px 12px;border-radius:10px;background:#f8fafc;font-size:12px;color:var(--muted)}
.vr-table-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:12px}
.vr-table{width:100%;border-collapse:collapse;font-size:12px}.vr-table th{background:var(--navy);color:#fff;text-align:left;padding:7px 9px;font-weight:600;white-space:nowrap}
.vr-table td{padding:7px 9px;border-top:1px solid var(--line);vertical-align:top}.vr-table td small{display:block;font-size:10.5px;color:var(--muted)}
.vr-table .is-num{text-align:right;white-space:nowrap}.vr-table tr{break-inside:avoid;page-break-inside:avoid}
.vr-table tr.is-coprop td{background:#fef3c7}.vr-table small.vr-coprop{color:#b45309;font-weight:700}.vr-table small.vr-unplanned{color:#6d28d9;font-weight:700}.vr-table small.is-bad{color:#be123c;font-weight:600}
.vr-body .vr-text{padding:12px 14px;border:1px solid var(--line);border-radius:12px;background:#f8fafc;font-size:13px;line-height:1.65}
.vr-sign{margin-top:26px;padding-top:12px;border-top:1px dashed #cbd5e1;display:flex;flex-direction:column;align-items:flex-end;gap:2px;break-inside:avoid;page-break-inside:avoid}
.vr-sign span{font-size:11px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted)}.vr-sign strong{font-size:14px;color:var(--navy)}.vr-sign small{font-size:11px;color:var(--muted)}
@media (max-width:760px){.vr-doc{padding:16px;border-radius:12px}.vr-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.vr-head h1{font-size:18px}}
@media print{
  @page{size:letter landscape;margin:10mm}
  body{background:#fff!important}
  .vr-actions{display:none!important}
  .vr-doc{border:0;padding:0;max-width:none;border-radius:0}
  .vr-head{padding-bottom:8px;margin-bottom:10px}.vr-logo{width:44px;height:44px}.vr-head h1{font-size:17px}
  .vr-kpis{gap:6px;margin-bottom:10px}.vr-kpi{padding:6px 8px}.vr-kpi strong{font-size:17px}
  .vr-section{margin-top:10px}.vr-table{font-size:10px}.vr-table th,.vr-table td{padding:4px 6px}
  .vr-table-wrap{overflow:visible;border-radius:0}
  .vr-table th,.vr-kpi.is-coprop,.vr-table tr.is-coprop td{-webkit-print-color-adjust:exact;print-color-adjust:exact}
  .vr-body .vr-text{font-size:11px;padding:8px 10px}
}
CSS;
  }
}
