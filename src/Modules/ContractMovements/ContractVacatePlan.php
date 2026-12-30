<?php

declare(strict_types=1);

namespace SCM\Modules\ContractMovements;

use DateTimeImmutable;
use DateTimeZone;
use SCM\Core\Database;
use SCM\Modules\Contracts\ContractRequestReopenService;
use SCM\Support\SchemaInspector;

/**
 * Plan de desocupaciones: una fila por contrato que se va a desocupar, con la fecha prevista y de dónde sale.
 *
 * Fuentes (de la más reciente a la más antigua decide la fecha):
 * - Aviso de desocupación registrado en Contratos de arrendamiento (ContractVacateNotices).
 * - Caso de Recibo de inmuebles abierto (la fecha de terminación que registra contractual).
 * - Carta de terminación o de no prórroga ya contestada (Guardian, solicitud web o caso del panel): su
 *   fecha de terminación o, si no la tiene, el fin del contrato. Así sale en el mes en que termina aunque
 *   todavía nadie haya creado el recibo.
 * El aviso y el recibo valen más que la carta porque son posteriores a ella; entre aviso y recibo, el más nuevo.
 *
 * Imprevisto: lo que no se planeó al fin del contrato. Aviso con motivo no previsto (multa de 3 cánones,
 * permiso del propietario, mutuo acuerdo...) o salida más de 15 días antes del fin del contrato.
 */
final class ContractVacatePlan
{
  public const EARLY_EXIT_DAYS = 15;
  public const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
  private const LETTER_TOPICS = [
    'terminacion de contrato' => 'terminacion', 'terminación de contrato' => 'terminacion',
    'no prorroga de contrato' => 'no_prorroga', 'no prórroga de contrato' => 'no_prorroga',
  ];
  private const SOURCE_LABELS = [
    'aviso' => 'Aviso de desocupación',
    'recibo' => 'Caso de recibo',
    'terminacion' => 'Carta de terminación respondida',
    'no_prorroga' => 'Carta de no prórroga respondida',
  ];

  /** @var array<int,array<string,mixed>>|null */
  private ?array $contracts = null;

  public function __construct(private Database $db) {}

  /** @return list<array<string,mixed>> Contratos con desocupación prevista (abiertos y ya recibidos). */
  public function entries(): array
  {
    return self::merge($this->contracts(), $this->receipts(), $this->letters(), (new ContractVacateNotices($this->db))->active());
  }

  /** @return array<string,array<string,mixed>> Plan indexado por _ID del contrato. */
  public function byContract(): array
  {
    $out = [];
    foreach ($this->entries() as $entry) {
      $out[(string) $entry['id_contrato']] = $entry;
    }
    return $out;
  }

  /** @return array<string,mixed> Realizadas, pendientes e imprevistos del mes (hora Colombia). */
  public function month(int $year, int $month, ?DateTimeImmutable $today = null): array
  {
    $report = self::monthReport($this->entries(), $this->contracts(), $year, $month, $today ?? self::today());
    return self::withMovements($report, (new ContractMovementsReport($this->db))->monthDetail($year, $month), $this->contracts());
  }

  /**
   * Informe de cartera: suma las ocupaciones del mes y reemplaza las desocupaciones realizadas por el detalle completo
   * de Cartera › Ocupaciones / Desocupaciones (mismas columnas), conservando origen, copropiedad e imprevisto del plan.
   * @param array<string,mixed> $report monthReport()
   * @param array{ocupaciones:list<array<string,mixed>>,desocupaciones:list<array<string,mixed>>,simi_enabled?:bool} $detail
   * @param array<int,array<string,mixed>> $contracts
   * @return array<string,mixed>
   */
  public static function withMovements(array $report, array $detail, array $contracts): array
  {
    $plan = [];
    foreach ((array) $report['realizadas'] as $item) {
      $plan[(string) $item['id_contrato']] = $item;
    }
    $coprop = static fn(array $row): string => self::copropiedad($contracts[(int) ($row['id'] ?? 0)] ?? []);
    $report['ocupaciones'] = array_map(static fn(array $row): array => $row + ['copropiedad' => $coprop($row)], $detail['ocupaciones']);
    $report['realizadas'] = array_map(static function (array $row) use ($plan, $coprop): array {
      $fromPlan = $plan[(string) $row['id']] ?? [];
      return $row + [
        'id_contrato' => (string) $row['id'],
        'copropiedad' => $coprop($row),
        'origen_label' => (string) ($fromPlan['origen_label'] ?? 'Recibido sin aviso previo'),
        'motivo' => (string) ($fromPlan['motivo'] ?? ''),
        'imprevisto' => !empty($fromPlan['imprevisto']),
        'imprevisto_motivo' => (string) ($fromPlan['imprevisto_motivo'] ?? ''),
      ];
    }, $detail['desocupaciones']);
    $report['simi_enabled'] = (bool) ($detail['simi_enabled'] ?? false);
    $report['resumen_ocupaciones'] = self::summary($report['ocupaciones']);
    $report['resumen_realizadas'] = self::summary($report['realizadas']);
    $report['totales']['ocupaciones'] = count($report['ocupaciones']);
    $report['totales']['canon_ocupaciones'] = $report['resumen_ocupaciones']['canon'];
    $report['totales']['realizadas'] = count($report['realizadas']);
    $report['totales']['canon_realizadas'] = $report['resumen_realizadas']['canon'];
    return $report;
  }

  /**
   * Los mismos KPI de la vista de Cartera: total, canon promedio y vivienda / comercio con su canon promedio.
   * @param list<array<string,mixed>> $rows
   * @return array{total:int,canon:int,promedio:int,vivienda:int,promedio_vivienda:int,comercio:int,promedio_comercio:int}
   */
  private static function summary(array $rows): array
  {
    $of = static fn(string $use): array => array_values(array_filter($rows, static fn(array $row): bool => ($row['destinacion'] ?? '') === $use));
    $avg = static fn(array $list): int => $list === [] ? 0 : (int) round(array_sum(array_map(static fn(array $row): int => (int) ($row['canon'] ?? 0), $list)) / count($list));
    $canon = array_sum(array_map(static fn(array $row): int => (int) ($row['canon'] ?? 0), $rows));
    return [
      'total' => count($rows), 'canon' => $canon, 'promedio' => $avg($rows),
      'vivienda' => count($of('Vivienda')), 'promedio_vivienda' => $avg($of('Vivienda')),
      'comercio' => count($of('Comercio')), 'promedio_comercio' => $avg($of('Comercio')),
    ];
  }

  /** @return array<int,array<string,mixed>> */
  public function contracts(): array
  {
    if ($this->contracts !== null) {
      return $this->contracts;
    }
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $schema = new SchemaInspector($this->db);
    $wanted = ['_ID', 'contrato', 'estado', 'inmueble', 'direccion', 'arrendatario', 'propietario', 'fin_contrato', 'fecha_recibo',
      'valor_canon', 'valor_administracion', 'tipo_inmueble', 'destinacion_inmueble', 'id_empleado', 'propiedad_horizontal', 'copropiedad', 'id_copropiedad'];
    $select = [];
    foreach ($wanted as $column) {
      if ($schema->columnExists($table, $column)) {
        $select[] = "`{$column}`";
      }
    }
    $rows = $this->db->getResults('SELECT ' . implode(', ', $select) . " FROM `{$table}` WHERE LOWER(TRIM(COALESCE(`estado`, ''))) IN ('entregado', 'por recibir', 'recibido')");
    $out = [];
    foreach ($rows as $row) {
      $out[(int) $row['_ID']] = $row;
    }
    return $this->contracts = $out;
  }

  /** @return list<array<string,mixed>> */
  private function receipts(): array
  {
    $table = $this->db->table('jet_cct_tickets');
    if (!(new SchemaInspector($this->db))->columnExists($table, 'fecha_terminacion_contrato')) {
      return [];
    }
    return $this->db->getResults(
      "SELECT `_ID`, `id_ticket`, `id_contrato`, `contrato`, `estado`, `estado_administrativo`, `fecha_terminacion_contrato`, `cct_created`
       FROM `{$table}`
       WHERE LOWER(TRIM(COALESCE(`tema_ayuda`, ''))) IN ('recibo de inmuebles', 'recibo de inmueble')
         AND LOWER(TRIM(COALESCE(`estado`, ''))) NOT IN ('anulado', 'anulada')
         AND `fecha_terminacion_contrato` > 0"
    );
  }

  /** @return list<array<string,mixed>> Cartas contestadas, con el término de la solicitud de terminación cuando existe. */
  private function letters(): array
  {
    $table = $this->db->table('jet_cct_tickets');
    $schema = new SchemaInspector($this->db);
    $endColumn = $schema->columnExists($table, 'fecha_terminacion_contrato') ? ', `fecha_terminacion_contrato`' : '';
    $rows = $this->db->getResults(
      "SELECT `_ID`, `id_ticket`, `id_contrato`, `contrato`, `tema_ayuda`, `estado`, `estado_administrativo`, `cct_created`{$endColumn}
       FROM `{$table}`
       WHERE LOWER(TRIM(COALESCE(`tema_ayuda`, ''))) IN ('terminacion de contrato', 'terminación de contrato', 'no prorroga de contrato', 'no prórroga de contrato')"
    );
    $requests = $this->db->table('jet_cct_solicitudes_terminacion_contrato');
    $terms = [];
    if ($schema->tableExists($requests)) {
      foreach ($this->db->getResults("SELECT `id_ticket`, `estado` FROM `{$requests}`") as $request) {
        $terms[trim((string) ($request['id_ticket'] ?? ''))] = (string) ($request['estado'] ?? '');
      }
    }
    foreach ($rows as &$row) {
      $row['solicitud_estado'] = $terms[trim((string) ($row['id_ticket'] ?? ''))] ?? ($terms[(string) ($row['_ID'] ?? '')] ?? '');
    }
    unset($row);
    return $rows;
  }

  /**
   * @param array<int,array<string,mixed>> $contracts
   * @param list<array<string,mixed>> $receipts
   * @param list<array<string,mixed>> $letters
   * @param list<array<string,mixed>> $notices
   * @return list<array<string,mixed>>
   */
  public static function merge(array $contracts, array $receipts, array $letters, array $notices): array
  {
    $codes = [];
    foreach ($contracts as $id => $contract) {
      $code = trim((string) ($contract['contrato'] ?? ''));
      if ($code !== '' && !isset($codes[$code])) {
        $codes[$code] = (int) $id;
      }
    }
    $resolve = static function (array $row) use ($contracts, $codes): int {
      $id = (int) trim((string) ($row['id_contrato'] ?? $row['contract_id'] ?? ''));
      if ($id > 0 && isset($contracts[$id])) {
        return $id;
      }
      return $codes[trim((string) ($row['contrato'] ?? ''))] ?? 0;
    };
    $created = static function ($value): int {
      $raw = trim((string) ($value ?? ''));
      if ($raw === '') return 0;
      return ctype_digit($raw) ? (int) $raw : (int) (strtotime($raw) ?: 0);
    };

    /** @var array<int,list<array<string,mixed>>> $sources */
    $sources = [];
    foreach ($notices as $notice) {
      $id = $resolve($notice);
      $date = trim((string) ($notice['vacate_date'] ?? ''));
      if ($id <= 0 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) continue;
      $reason = (string) ($notice['reason'] ?? '');
      $sources[$id][] = [
        'tipo' => 'aviso', 'fecha' => $date, 'ref' => (string) ($notice['id'] ?? ''), 'creado' => (int) ($notice['created_at'] ?? 0),
        'motivo' => $reason, 'detalle' => ContractVacateNotices::reasonLabel($reason), 'nota' => trim((string) ($notice['note'] ?? '')),
        'por' => trim((string) ($notice['created_by_name'] ?? '')),
      ];
    }
    foreach ($receipts as $receipt) {
      $id = $resolve($receipt);
      $date = ContractMovementsReport::isoDate($receipt['fecha_terminacion_contrato'] ?? null);
      if ($id <= 0 || $date === null) continue;
      $state = mb_strtolower(trim((string) ($receipt['estado'] ?? '')), 'UTF-8');
      // Un recibo cerrado ya no anuncia una salida futura; solo explica de dónde salió un contrato ya recibido.
      $closed = in_array($state, ContractReceiptCases::CLOSED_STATES, true);
      if ($closed && mb_strtolower(trim((string) ($contracts[$id]['estado'] ?? '')), 'UTF-8') !== 'recibido') continue;
      $sources[$id][] = [
        'tipo' => 'recibo', 'fecha' => $date, 'ref' => trim((string) ($receipt['id_ticket'] ?? '')) ?: (string) ($receipt['_ID'] ?? ''),
        'creado' => $created($receipt['cct_created'] ?? '') ?: (int) ($receipt['_ID'] ?? 0), 'detalle' => $closed ? 'Caso de recibo cerrado' : 'Caso de recibo abierto',
      ];
    }
    foreach ($letters as $letter) {
      $kind = self::LETTER_TOPICS[mb_strtolower(trim((string) ($letter['tema_ayuda'] ?? '')), 'UTF-8')] ?? '';
      if ($kind === '' || !ContractRequestReopenService::answered($letter, true)) continue;
      $id = $resolve($letter);
      if ($id <= 0) continue;
      $date = ContractMovementsReport::isoDate($letter['fecha_terminacion_contrato'] ?? null)
        ?? ContractMovementsReport::isoDate($contracts[$id]['fin_contrato'] ?? null);
      if ($date === null) continue;
      $term = mb_strtolower((string) ($letter['solicitud_estado'] ?? ''), 'UTF-8');
      $sources[$id][] = [
        'tipo' => $kind, 'fecha' => $date, 'ref' => trim((string) ($letter['id_ticket'] ?? '')) ?: (string) ($letter['_ID'] ?? ''),
        'creado' => $created($letter['cct_created'] ?? ''),
        'detalle' => str_contains($term, 'fuera') ? 'Contestada fuera de término' : (str_contains($term, 'dentro') ? 'Contestada dentro de término' : 'Contestada'),
      ];
    }

    $out = [];
    foreach ($sources as $id => $list) {
      $contract = $contracts[$id] ?? [];
      usort($list, static fn(array $a, array $b): int => $b['creado'] <=> $a['creado']);
      $strong = array_values(array_filter($list, static fn(array $s): bool => in_array($s['tipo'], ['aviso', 'recibo'], true)));
      $chosen = $strong[0] ?? $list[0];
      $state = mb_strtolower(trim((string) ($contract['estado'] ?? '')), 'UTF-8');
      $received = $state === 'recibido';
      $fin = ContractMovementsReport::isoDate($contract['fin_contrato'] ?? null);
      $unplanned = self::unplannedReason($chosen, $chosen['fecha'], $fin);
      $receipt = array_values(array_filter($list, static fn(array $s): bool => $s['tipo'] === 'recibo'))[0] ?? null;
      $out[] = [
        'id_contrato' => (string) $id,
        'contrato' => trim((string) ($contract['contrato'] ?? '')),
        'inmueble' => trim((string) ($contract['inmueble'] ?? '')),
        'direccion' => self::text($contract['direccion'] ?? ''),
        'arrendatario' => self::text($contract['arrendatario'] ?? ''),
        'estado_contrato' => $state === 'por recibir' ? 'por_recibir' : $state,
        'fin' => $chosen['fecha'],
        'fin_contrato' => $fin,
        'recibo' => $received ? (ContractMovementsReport::isoDate($contract['fecha_recibo'] ?? null) ?? $fin) : null,
        'abierto' => !$received,
        'caso' => $receipt['ref'] ?? '',
        'origen' => $chosen['tipo'],
        'origen_label' => self::SOURCE_LABELS[$chosen['tipo']] . ($chosen['tipo'] !== 'aviso' && $chosen['ref'] !== '' ? ' #' . $chosen['ref'] : ''),
        'motivo' => $chosen['tipo'] === 'aviso' ? $chosen['detalle'] : '',
        'fuentes' => array_map(static fn(array $s): array => [
          'tipo' => $s['tipo'], 'fecha' => $s['fecha'], 'ref' => $s['ref'],
          'label' => self::SOURCE_LABELS[$s['tipo']] . ($s['tipo'] !== 'aviso' && $s['ref'] !== '' ? ' #' . $s['ref'] : ''),
          'detalle' => $s['detalle'] . (($s['nota'] ?? '') !== '' ? ' · ' . $s['nota'] : '') . (($s['por'] ?? '') !== '' ? ' · ' . $s['por'] : ''),
        ], $list),
        'imprevisto' => $unplanned !== '',
        'imprevisto_motivo' => $unplanned,
        'copropiedad' => self::copropiedad($contract),
      ];
    }
    usort($out, static fn(array $a, array $b): int => [$a['fin'], $a['contrato']] <=> [$b['fin'], $b['contrato']]);
    return $out;
  }

  /** @param array<string,mixed> $source */
  private static function unplannedReason(array $source, string $date, ?string $fin): string
  {
    if ($source['tipo'] === 'aviso' && !ContractVacateNotices::isPlanned((string) ($source['motivo'] ?? ''))) {
      return (string) $source['detalle'];
    }
    return self::earlyExit($date, $fin);
  }

  private static function earlyExit(?string $date, ?string $fin): string
  {
    if ($date === null || $fin === null) return '';
    $days = (int) round((strtotime($fin . ' 00:00:00 UTC') - strtotime($date . ' 00:00:00 UTC')) / 86400);
    return $days > self::EARLY_EXIT_DAYS ? 'Sale ' . $days . ' días antes del fin del contrato (' . self::dmy($fin) . ')' : '';
  }

  /**
   * @param list<array<string,mixed>> $entries
   * @param array<int,array<string,mixed>> $contracts
   * @return array<string,mixed>
   */
  public static function monthReport(array $entries, array $contracts, int $year, int $month, DateTimeImmutable $today): array
  {
    $from = sprintf('%04d-%02d-01', $year, $month);
    $to = (new DateTimeImmutable($from))->format('Y-m-t');
    $lateFrom = (new DateTimeImmutable($from))->modify('-90 days')->format('Y-m-d');
    $todayIso = $today->format('Y-m-d');
    $byContract = [];
    foreach ($entries as $entry) {
      $byContract[(string) $entry['id_contrato']] = $entry;
    }

    $row = static function (array $contract, array $entry = []): array {
      return [
        'id_contrato' => (string) ($contract['_ID'] ?? $entry['id_contrato'] ?? ''),
        'contrato' => trim((string) ($contract['contrato'] ?? $entry['contrato'] ?? '')),
        'inmueble' => trim((string) ($contract['inmueble'] ?? $entry['inmueble'] ?? '')),
        'direccion' => self::text($contract['direccion'] ?? $entry['direccion'] ?? ''),
        'arrendatario' => self::text($contract['arrendatario'] ?? $entry['arrendatario'] ?? ''),
        'propietario' => self::text($contract['propietario'] ?? ''),
        'destinacion' => self::text($contract['destinacion_inmueble'] ?? ''),
        'canon' => ContractMovementsReport::parseMoney($contract['valor_canon'] ?? null),
        'admin' => ContractMovementsReport::parseMoney($contract['valor_administracion'] ?? null),
        'copropiedad' => self::copropiedad($contract),
        'origen_label' => (string) ($entry['origen_label'] ?? ''),
        'motivo' => (string) ($entry['motivo'] ?? ''),
      ];
    };

    $done = [];
    foreach ($contracts as $id => $contract) {
      if (mb_strtolower(trim((string) ($contract['estado'] ?? '')), 'UTF-8') !== 'recibido') continue;
      $fin = ContractMovementsReport::isoDate($contract['fin_contrato'] ?? null);
      $date = ContractMovementsReport::isoDate($contract['fecha_recibo'] ?? null) ?? $fin;
      if ($date === null || $date < $from || $date > $to) continue;
      $entry = $byContract[(string) $id] ?? [];
      $unplanned = ($entry['origen'] ?? '') === 'aviso' && !empty($entry['imprevisto']) ? (string) $entry['imprevisto_motivo'] : self::earlyExit($date, $fin);
      $done[] = array_replace($row($contract, $entry), ['fecha' => $date, 'imprevisto' => $unplanned !== '', 'imprevisto_motivo' => $unplanned, 'origen_label' => (string) ($entry['origen_label'] ?? 'Recibido sin aviso previo')]);
    }
    $pending = [];
    $late = [];
    // Próximas: salidas confirmadas de los meses siguientes (también del año que viene), para no pagar ni facturar
    // lo que ya se sabe que sale aunque el informe sea del mes anterior.
    $upcoming = [];
    foreach ($entries as $entry) {
      if (empty($entry['abierto'])) continue;
      $contract = $contracts[(int) $entry['id_contrato']] ?? [];
      $item = $row($contract, $entry) + ['fecha' => $entry['fin'], 'vencida' => $entry['fin'] < $todayIso, 'imprevisto' => !empty($entry['imprevisto']), 'imprevisto_motivo' => (string) $entry['imprevisto_motivo']];
      if ($entry['fin'] >= $from && $entry['fin'] <= $to) {
        $pending[] = $item;
      } elseif ($entry['fin'] > $to) {
        $upcoming[] = $item;
      } elseif ($entry['fin'] < $from && $entry['fin'] >= $lateFrom) {
        $late[] = $item;
      }
    }
    $byDate = static fn(array $a, array $b): int => [$a['fecha'], $a['contrato']] <=> [$b['fecha'], $b['contrato']];
    usort($done, $byDate);
    usort($pending, $byDate);
    usort($late, $byDate);
    usort($upcoming, $byDate);
    $unplanned = array_values(array_merge(
      array_map(static fn(array $item): array => $item + ['situacion' => 'Realizada'], array_filter($done, static fn(array $item): bool => $item['imprevisto'])),
      array_map(static fn(array $item): array => $item + ['situacion' => 'Pendiente'], array_filter($pending, static fn(array $item): bool => $item['imprevisto']))
    ));
    usort($unplanned, $byDate);
    $sum = static fn(array $list, string $key): int => array_sum(array_map(static fn(array $item): int => (int) $item[$key], $list));
    return [
      'year' => $year,
      'month' => $month,
      'periodo' => self::MONTHS[$month - 1] . ' de ' . $year,
      'realizadas' => $done,
      'pendientes' => $pending,
      'atrasadas' => $late,
      'proximas' => $upcoming,
      'imprevistos' => $unplanned,
      'totales' => [
        'realizadas' => count($done),
        'pendientes' => count($pending),
        'atrasadas' => count($late),
        'proximas' => count($upcoming),
        'imprevistos' => count($unplanned),
        'con_copropiedad' => count(array_filter($pending, static fn(array $item): bool => $item['copropiedad'] !== '')),
        'canon_realizadas' => $sum($done, 'canon'),
        'canon_pendientes' => $sum($pending, 'canon'),
        'canon_proximas' => $sum($upcoming, 'canon'),
      ],
    ];
  }

  /**
   * Popup "Contratos por desocupar": lo que falta por recibir del mes y lo que ya se recibió.
   * @param list<array<string,mixed>> $entries
   * @param array<int,array<string,mixed>> $contracts
   * @return list<array<string,mixed>>
   */
  public static function moveOutAlertGroups(array $entries, array $contracts, DateTimeImmutable $today, bool $canOpenView = false): array
  {
    $report = self::monthReport($entries, $contracts, (int) $today->format('Y'), (int) $today->format('n'), $today);
    // A fin de mes, lo que sale a comienzos del siguiente también se debe preparar.
    $monthEnd = $today->format('Y-m-t');
    $limit = $today->modify('+30 days')->format('Y-m-d');
    $report['siguientes'] = array_values(array_map(
      static fn(array $entry): array => ['fecha' => $entry['fin']] + $entry,
      array_filter($entries, static fn(array $entry): bool => !empty($entry['abierto']) && $entry['fin'] > $monthEnd && $entry['fin'] <= $limit)
    ));
    usort($report['siguientes'], static fn(array $a, array $b): int => $a['fecha'] <=> $b['fecha']);
    if ($report['pendientes'] === [] && $report['siguientes'] === []) {
      return []; // Sin nada por recibir no hay nada que recordar: lo ya recibido solo acompaña a lo pendiente.
    }
    $count = count($report['pendientes']) + count($report['realizadas']);
    $note = $count . ($count === 1 ? ' contrato' : ' contratos') . ' con desocupación en ' . $report['periodo'] . ($report['siguientes'] !== [] ? ' y ' . count($report['siguientes']) . ' más en los próximos 30 días' : '') . '.';
    $groups = [];
    foreach ([
      ['pendientes', 'contratos_por_recibir', 'Por recibir este mes', 'Recibo, carta respondida o aviso de desocupación', 'logout'],
      ['siguientes', 'contratos_proximos', 'Salen en los próximos 30 días', 'Después de este mes, con salida confirmada', 'event_upcoming'],
      ['realizadas', 'contratos_recibidos', 'Ya recibidos este mes', 'Contrato marcado como recibido', 'task_alt'],
    ] as [$list, $key, $label, $hint, $icon]) {
      if ($report[$list] === []) continue;
      $groups[] = [
        'key' => $key, 'label' => $label, 'hint' => $hint, 'icon' => $icon, 'count' => count($report[$list]),
        // Lo ya recibido se muestra pero no suma como pendiente.
        'done' => $list === 'realizadas', 'tone' => $list === 'realizadas' ? 'info' : ($list === 'siguientes' ? 'warn' : 'danger'),
        'popup' => 'Contratos por desocupar', 'popup_note' => $note, 'show_all' => true,
        'popup_action' => $canOpenView ? ['label' => 'Ver contratos por terminar', 'tab' => 'metricas_por_terminar'] : null,
        'rows' => array_map(static fn(array $item): array => [
          'date' => self::dmy($item['fecha']),
          'title' => 'Contrato #' . $item['contrato'] . ($item['arrendatario'] !== '' ? ' · ' . $item['arrendatario'] : ''),
          'meta' => implode(' · ', array_filter([$item['origen_label'], $item['inmueble'] !== '' ? 'Inmueble ' . $item['inmueble'] : '', $item['direccion']])),
          'badge' => $list === 'realizadas' ? 'Recibido' : self::daysLabel($item['fecha'], $today),
        ], $report[$list]),
      ];
    }
    return $groups;
  }

  /**
   * Popup grande de copropiedad: inmuebles en propiedad horizontal que salen en los próximos 30 días (o ya debían
   * salir este mes) para bloquear la salida en el programa contable. Es solo un aviso: no registra nada.
   * @param list<array<string,mixed>> $entries
   * @return list<array<string,mixed>>
   */
  public static function copropiedadAlertGroups(array $entries, DateTimeImmutable $today, bool $canOpenView = false): array
  {
    $from = $today->format('Y-m-01');
    $to = $today->modify('+30 days')->format('Y-m-d');
    $items = array_values(array_filter($entries, static fn(array $entry): bool => !empty($entry['abierto']) && $entry['copropiedad'] !== '' && $entry['fin'] >= $from && $entry['fin'] <= $to));
    if ($items === []) {
      return [];
    }
    return [[
      'key' => 'copropiedad_por_salir', 'label' => 'Inmuebles en copropiedad por salir', 'hint' => 'Bloquear la salida en el programa contable', 'icon' => 'apartment',
      'count' => count($items), 'show_all' => true,
      'popup' => 'Bloquear en copropiedad · inmuebles por salir',
      'popup_note' => 'Estos inmuebles están en propiedad horizontal y se desocupan pronto. Recuerda hacer el bloqueo en el programa contable antes de la salida.',
      'popup_action' => $canOpenView ? ['label' => 'Ver contratos por terminar', 'tab' => 'metricas_por_terminar'] : null,
      'rows' => array_map(static fn(array $entry): array => [
        'date' => self::dmy($entry['fin']),
        'title' => 'Contrato #' . $entry['contrato'] . ' · ' . $entry['copropiedad'],
        'meta' => implode(' · ', array_filter([$entry['arrendatario'], $entry['inmueble'] !== '' ? 'Inmueble ' . $entry['inmueble'] : '', $entry['direccion'], $entry['origen_label']])),
        'badge' => self::daysLabel($entry['fin'], $today),
      ], $items),
    ]];
  }

  /** @param array<string,mixed> $contract Nombre de la copropiedad si el inmueble está en propiedad horizontal. */
  public static function copropiedad(array $contract): string
  {
    $name = self::text($contract['copropiedad'] ?? '');
    $horizontal = mb_strtolower(trim((string) ($contract['propiedad_horizontal'] ?? '')), 'UTF-8');
    if ($horizontal === 'si' || $horizontal === 'sí' || (int) ($contract['id_copropiedad'] ?? 0) > 0) {
      return $name !== '' ? $name : 'Copropiedad';
    }
    return '';
  }

  public static function today(): DateTimeImmutable
  {
    return new DateTimeImmutable('today', new DateTimeZone('America/Bogota'));
  }

  private static function daysLabel(string $date, DateTimeImmutable $today): string
  {
    $days = (int) round((strtotime($date . ' 00:00:00 UTC') - strtotime($today->format('Y-m-d') . ' 00:00:00 UTC')) / 86400);
    return $days === 0 ? 'Sale hoy' : ($days > 0 ? 'Faltan ' . $days . ($days === 1 ? ' día' : ' días') : 'Debía salir hace ' . abs($days) . (abs($days) === 1 ? ' día' : ' días'));
  }

  public static function dmy(?string $date): string
  {
    return $date !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1 ? $m[3] . '/' . $m[2] . '/' . $m[1] : '';
  }

  private static function text($value): string
  {
    return trim((string) preg_replace('/\s+/u', ' ', (string) ($value ?? '')));
  }
}
