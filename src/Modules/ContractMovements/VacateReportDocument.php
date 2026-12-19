<?php

declare(strict_types=1);

namespace SCM\Modules\ContractMovements;

/**
 * Documento del informe de cartera (ocupaciones y desocupaciones): el mismo HTML se ve en el panel (vista previa), en el enlace firmado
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
      . '<div><p class="vr-kicker">SKC SuCasa Inmobiliaria · Actividades de cartera</p><h1>Informe de cartera · ' . self::e($data['periodo'] ?? '') . '</h1><p class="vr-sub">Ocupaciones y desocupaciones</p>'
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
    return '<div class="vr-kpis' . (isset($t['ocupaciones']) ? ' is-five' : '') . '">'
      . (isset($t['ocupaciones']) ? self::kpi('Ocupaciones', (int) $t['ocupaciones'], self::money((int) ($t['canon_ocupaciones'] ?? 0)) . ' de canon', 'occupied') : '')
      . self::kpi('Desocupaciones realizadas', (int) ($t['realizadas'] ?? 0), self::money((int) ($t['canon_realizadas'] ?? 0)) . ' de canon', 'done')
      . self::kpi('Pendientes por desocupar', (int) ($t['pendientes'] ?? 0), self::money((int) ($t['canon_pendientes'] ?? 0)) . ' de canon', 'pending')
      . self::kpi('Imprevistos', (int) ($t['imprevistos'] ?? 0), 'Multa, permiso o salida anticipada', 'unplanned')
      . self::kpi('Pendientes en copropiedad', (int) ($t['con_copropiedad'] ?? 0), 'Bloquear en el programa contable', 'coprop')
      . '</div>';
  }

  /** @param array<string,mixed> $data */
  private static function tables(array $data): string
  {
    $html = '';
    // Informes generados antes de incluir ocupaciones guardaron la tabla corta de realizadas: se muestran como se enviaron.
    if (isset($data['ocupaciones'])) {
      $html .= self::movementTable('Ocupaciones del mes', 'Contratos entregados al arrendatario según su fecha de entrega (o el inicio del contrato si no la tiene), como en Actividades de cartera › Ocupaciones.', (array) $data['ocupaciones'], (array) ($data['resumen_ocupaciones'] ?? []), false);
      $html .= self::movementTable('Desocupaciones realizadas', 'Contratos recibidos según su fecha de recibo (o el fin del contrato si no la tiene), como en Actividades de cartera › Desocupaciones.', (array) ($data['realizadas'] ?? []), (array) ($data['resumen_realizadas'] ?? []), true);
    } else {
      $html .= self::table('Desocupaciones realizadas', 'Contratos marcados como recibidos con fecha de recibo en el mes.', (array) ($data['realizadas'] ?? []), 'Fecha de recibo', false);
    }
    $html .= self::table('Contratos pendientes por desocupar', 'Salida prevista en el mes por caso de recibo, carta de terminación o no prórroga contestada o aviso de desocupación.', (array) ($data['pendientes'] ?? []), 'Fecha prevista', true);
    $html .= self::table('Imprevistos del mes', 'Salidas que no estaban planeadas al fin del contrato: multa de tres cánones, permiso del propietario, mutuo acuerdo o salida anticipada.', (array) ($data['imprevistos'] ?? []), 'Fecha', false, true);
    // Informes generados antes de esta sección no la tienen.
    if (isset($data['proximas'])) {
      $html .= self::table('Próximas salidas confirmadas', 'Salidas de los meses siguientes, también del año que viene, por caso de recibo, carta contestada o aviso de desocupación: tenerlas en cuenta para pagos y facturación.', (array) $data['proximas'], 'Fecha prevista', true, false, true);
    }
    if (!empty($data['atrasadas'])) {
      $html .= self::table('Pendientes de meses anteriores', 'Debían salir en los 90 días anteriores y el contrato aún no figura como recibido.', (array) $data['atrasadas'], 'Fecha prevista', true);
    }
    return $html;
  }

  /**
   * Tabla completa de Cartera › Ocupaciones o Desocupaciones, con el resumen de vivienda y comercio y los totales.
   * @param list<array<string,mixed>> $rows
   * @param array<string,int> $sum
   */
  private static function movementTable(string $title, string $hint, array $rows, array $sum, bool $isDesoc): string
  {
    $html = '<section class="vr-section"><h2>' . self::e($title) . ' <em>' . count($rows) . '</em></h2><p class="vr-hint">' . self::e($hint) . '</p>';
    if ($rows === []) {
      return $html . '<p class="vr-empty">Sin registros en el periodo.</p></section>';
    }
    $html .= '<div class="vr-mini">'
      . '<span>Canon promedio <b>' . self::money((int) ($sum['promedio'] ?? 0)) . '</b></span>'
      . '<span>Vivienda <b>' . (int) ($sum['vivienda'] ?? 0) . '</b>' . ((int) ($sum['vivienda'] ?? 0) > 0 ? ' · prom. ' . self::money((int) ($sum['promedio_vivienda'] ?? 0)) : '') . '</span>'
      . '<span>Comercio <b>' . (int) ($sum['comercio'] ?? 0) . '</b>' . ((int) ($sum['comercio'] ?? 0) > 0 ? ' · prom. ' . self::money((int) ($sum['promedio_comercio'] ?? 0)) : '') . '</span></div>';
    $dash = '<span class="vr-muted">—</span>';
    $pct = static fn($value): string => $value === null || $value === '' ? $dash : self::e(rtrim(rtrim(number_format((float) $value, 1, ',', '.'), '0'), ',') . '%');
    $states = ['entregado' => 'Entregado', 'por_recibir' => 'Por recibir', 'recibido' => 'Recibido'];
    $html .= '<div class="vr-table-wrap"><table class="vr-table is-detail"><thead><tr>'
      . ($isDesoc ? '<th>Fecha recibo</th><th>Fin contrato</th>' : '<th>Fecha entrega</th>')
      . '<th>Contrato</th><th>Inmueble</th><th>Dirección</th><th>Arrendatario</th><th>Tipo</th><th>Destinación</th><th>Funcionario</th>'
      . '<th class="is-num">Duración</th>' . ($isDesoc ? '<th class="is-num">Permanencia</th>' : '<th class="is-num">Días de gracia</th>')
      . '<th class="is-num">% Derechos</th><th class="is-num">% Admin.</th><th class="is-num">Canon</th><th class="is-num">Administración</th><th class="is-num">Total</th>'
      . ($isDesoc ? '' : '<th>Estado actual</th>') . '<th>Estado SIMI</th><th>Observaciones SIMI</th></tr></thead><tbody>';
    $canon = 0;
    $admin = 0;
    foreach ($rows as $row) {
      $canon += (int) ($row['canon'] ?? 0);
      $admin += (int) ($row['admin'] ?? 0);
      $coprop = trim((string) ($row['copropiedad'] ?? ''));
      $date = self::e(ContractVacatePlan::dmy((string) ($row['fecha'] ?? ''))) . (!empty($row['fecha_respaldo']) ? '<small>' . ($isDesoc ? 'fin del contrato' : 'inicio del contrato') . '</small>' : '');
      $grace = $row['dias_gracia'] ?? null;
      $graceCell = $grace === null ? '<span class="vr-muted">Sin dato</span>' : self::e((int) $grace === 1 ? '1 día' : (int) $grace . ' días')
        . (($row['dias_gracia_fuente'] ?? '') !== '' && $row['dias_gracia_fuente'] !== 'contrato' ? '<small>' . ($row['dias_gracia_fuente'] === 'cierre' ? 'hoja de cierre' : 'mandato') . '</small>' : '');
      $html .= '<tr' . ($coprop !== '' ? ' class="is-coprop"' : '') . '><td>' . $date . '</td>'
        . ($isDesoc ? '<td>' . (($row['fin'] ?? null) ? self::e(ContractVacatePlan::dmy((string) $row['fin'])) : $dash) . '</td>' : '')
        . '<td>#' . self::e($row['contrato'] ?? '') . ($isDesoc && ($row['origen_label'] ?? '') !== '' ? '<small>' . self::e($row['origen_label']) . '</small>' : '') . (!empty($row['imprevisto']) ? '<small class="vr-unplanned">Imprevisto</small>' : '') . '</td>'
        . '<td>' . self::e($row['inmueble'] ?? '') . '</td>'
        . '<td>' . self::e($row['direccion'] ?? '') . ($coprop !== '' ? '<small class="vr-coprop">Copropiedad · ' . self::e($coprop) . '</small>' : '') . '</td>'
        . '<td>' . self::e($row['arrendatario'] ?? '') . '</td>'
        . '<td>' . (($row['tipo'] ?? '') !== '' ? self::e($row['tipo']) : $dash) . '</td>'
        . '<td>' . (($row['destinacion'] ?? '') !== '' ? self::e($row['destinacion']) : $dash) . '</td>'
        . '<td>' . (($row['funcionario_nombre'] ?? '') !== '' ? self::e($row['funcionario_nombre']) : $dash) . '</td>'
        . '<td class="is-num">' . (($row['meses'] ?? null) ? self::e((int) $row['meses'] . ' meses') : $dash) . '</td>'
        . ($isDesoc ? '<td class="is-num">' . (($row['permanencia'] ?? null) === null ? $dash : self::e((int) $row['permanencia'] . ' meses')) . '</td>' : '<td class="is-num">' . $graceCell . '</td>')
        . '<td class="is-num">' . $pct($row['derechos'] ?? null) . '</td><td class="is-num">' . $pct($row['tasa_admin'] ?? null) . '</td>'
        . '<td class="is-num">' . self::e(self::money((int) ($row['canon'] ?? 0))) . '</td>'
        . '<td class="is-num">' . ((int) ($row['admin'] ?? 0) > 0 ? self::e(self::money((int) $row['admin'])) : '<span class="vr-muted">No aplica</span>') . '</td>'
        . '<td class="is-num is-total">' . self::e(self::money((int) ($row['canon'] ?? 0) + (int) ($row['admin'] ?? 0))) . '</td>'
        . ($isDesoc ? '' : '<td>' . self::e($states[(string) ($row['estado'] ?? '')] ?? (string) ($row['estado'] ?? '')) . '</td>')
        . '<td>' . (($row['estado_simi'] ?? '') !== '' ? self::e($row['estado_simi']) : '<span class="vr-muted">Sin auditar</span>') . '</td>'
        . '<td>' . (($row['obs_simi'] ?? '') !== '' ? self::e($row['obs_simi']) : $dash) . '</td></tr>';
    }
    $html .= '</tbody><tfoot><tr><td colspan="' . ($isDesoc ? 13 : 12) . '">Total · ' . count($rows) . (count($rows) === 1 ? ' contrato' : ' contratos') . '</td>'
      . '<td class="is-num">' . self::money($canon) . '</td><td class="is-num">' . self::money($admin) . '</td><td class="is-num is-total">' . self::money($canon + $admin) . '</td>'
      . ($isDesoc ? '' : '<td></td>') . '<td></td><td></td></tr></tfoot></table></div>';
    return $html . '</section>';
  }

  private static function kpi(string $label, int $value, string $note, string $tone): string
  {
    return '<div class="vr-kpi is-' . $tone . '"><span>' . self::e($label) . '</span><strong>' . $value . '</strong><small>' . self::e($note) . '</small></div>';
  }

  /** @param list<array<string,mixed>> $rows */
  private static function table(string $title, string $hint, array $rows, string $dateLabel, bool $showOrigin, bool $unplanned = false, bool $byMonth = false): string
  {
    $columns = 4 + ($unplanned ? 2 : ($showOrigin ? 1 : 0));
    $month = null;
    $html = '<section class="vr-section"><h2>' . self::e($title) . ' <em>' . count($rows) . '</em></h2><p class="vr-hint">' . self::e($hint) . '</p>';
    if ($rows === []) {
      return $html . '<p class="vr-empty">Sin registros en el periodo.</p></section>';
    }
    $html .= '<div class="vr-table-wrap"><table class="vr-table"><thead><tr><th>' . self::e($dateLabel) . '</th>' . ($unplanned ? '<th>Situación</th>' : '') . '<th>Contrato</th><th>Inmueble y dirección</th><th>Arrendatario</th>'
      . ($unplanned ? '<th>Motivo</th>' : ($showOrigin ? '<th>Origen</th>' : '')) . '<th class="is-num">Canon</th></tr></thead><tbody>';
    foreach ($rows as $row) {
      // Por mes: una franja con el mes, sus contratos y su canon antes de las filas de ese mes.
      $key = substr((string) ($row['fecha'] ?? ''), 0, 7);
      if ($byMonth && $key !== $month) {
        $month = $key;
        $inMonth = array_values(array_filter($rows, static fn(array $item): bool => substr((string) ($item['fecha'] ?? ''), 0, 7) === $key));
        $label = strlen($key) === 7 ? ContractVacatePlan::MONTHS[(int) substr($key, 5, 2) - 1] . ' de ' . substr($key, 0, 4) : 'Sin fecha';
        $html .= '<tr class="vr-month"><td colspan="' . $columns . '">' . self::e(ucfirst($label)) . ' · ' . count($inMonth) . (count($inMonth) === 1 ? ' contrato' : ' contratos') . '</td><td class="is-num">'
          . self::e(self::money(array_sum(array_map(static fn(array $item): int => (int) ($item['canon'] ?? 0), $inMonth)))) . '</td></tr>';
      }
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
