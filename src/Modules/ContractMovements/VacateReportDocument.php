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

  public const STYLESHEET = '/public/assets/css/vacate-report.css';

  /** Ruta del CSS del documento (pantalla, impresión compacta y PDF). */
  public static function stylesheetPath(): string
  {
    return dirname(__DIR__, 3) . self::STYLESHEET;
  }

  /** Estilos del documento (pantalla e impresión compacta), desde assets/css/vacate-report.css. */
  public static function styles(): string
  {
    return (string) file_get_contents(self::stylesheetPath());
  }
}
