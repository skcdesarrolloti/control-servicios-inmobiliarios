<?php

declare(strict_types=1);

namespace SCM\Modules\ContractMovements;

use DateTimeImmutable;
use DateTimeZone;
use SCM\Core\Database;
use SCM\Support\SchemaInspector;

/**
 * Ocupaciones y desocupaciones de contratos de arrendamiento.
 *
 * Devuelve en una sola respuesta todos los contratos que alguna vez se
 * entregaron, con fechas ya normalizadas a Colombia. El panel filtra, agrupa y
 * compara en el navegador, así cambiar de vista o de filtro no consulta de nuevo.
 *
 * - Ocupación: contrato entregado (Entregado, Por recibir o Recibido) en su
 *   fecha de entrega o, si falta, en el inicio del contrato. Se cuentan también
 *   los ya recibidos porque su ocupación ocurrió igual.
 * - Desocupación: contrato Recibido en su fecha de recibo o, si falta, en el
 *   fin del contrato.
 * - Por desocupar: contrato Por recibir con su fin de contrato previsto.
 * - Por terminar: todo contrato Entregado o Por recibir en su fecha de salida: la del plan de desocupaciones
 *   (ContractVacatePlan: recibos, cartas contestadas y avisos) o, sin plan, su fin de contrato.
 * - Aumentos: cartas de aumento de canon y administración (ContractIncreases).
 * - Pendientes por entrega: contratos Por entregar en la fecha en que se espera entregar el inmueble
 *   (pendingDeliveries). No cuentan como ocupación: los desistidos y los por entregar nunca ocuparon el inmueble.
 */
final class ContractMovementsReport
{
  public const COLUMNS = [
    'id',
    'contrato',
    'estado',
    'ingreso',
    'egreso',
    'fin',
    'canon',
    'tipo',
    'destinacion',
    'gestion',
    'funcionario',
    'direccion',
    'arrendatario',
    'inmueble',
    'entrega',
    'inicio',
    'recibo',
    'admin',
    'meses',
    'dias_gracia',
    'dias_gracia_fuente',
    'estado_simi',
    'obs_simi',
    'derechos',
    'tasa_admin',
    'copropiedad',
  ];

  private const STATES = [
    'entregado' => 'entregado',
    'por recibir' => 'por_recibir',
    'recibido' => 'recibido',
  ];

  /** Fechas anteriores son datos basura (p. ej. 1970) y se tratan como faltantes. */
  private const MIN_VALID_TS = 631152000; // 1990-01-01

  private Database $db;
  private DateTimeZone $timezone;

  public function __construct(Database $db)
  {
    $this->db = $db;
    $this->timezone = new DateTimeZone('America/Bogota');
  }

  /**
   * @return array{columns:list<string>,rows:list<list<int|string|null>>,funcionarios:array<string,string>,simi_enabled:bool,generated_at:int}
   */
  public function snapshot(): array
  {
    [$out, $names, $simiEnabled, $schema] = $this->contractRows();
    $deliveries = $this->pendingDeliveries($schema);
    $missingNames = array_values(array_diff(array_unique(array_filter(array_column($deliveries, 'funcionario'))), array_keys($names)));
    if ($missingNames !== []) {
      $names += $this->employeeNames($missingNames);
    }
    return [
      'columns' => self::COLUMNS,
      'rows' => $out,
      // Ocupaciones › Pendientes por entrega.
      'deliveries' => $deliveries,
      // Contratos por terminar: recibos, cartas contestadas y avisos de desocupación unidos por contrato.
      'vacates' => (new ContractVacatePlan($this->db))->entries(),
      'increases' => (new ContractIncreases($this->db))->all(),
      'funcionarios' => $names,
      'simi_enabled' => $simiEnabled,
      'correctable' => ContractSimiAudit::correctableKeys($this->db, $schema),
      'generated_at' => time(),
    ];
  }

  /**
   * Ocupaciones y desocupaciones de un mes con las mismas columnas del detalle de Cartera (informe de cartera).
   * Ocupación: fecha de entrega o inicio del contrato. Desocupación: contrato recibido en su fecha de recibo o fin.
   * @return array{ocupaciones:list<array<string,mixed>>,desocupaciones:list<array<string,mixed>>,simi_enabled:bool}
   */
  public function monthDetail(int $year, int $month): array
  {
    [$rows, $names, $simiEnabled] = $this->contractRows();
    $prefix = sprintf('%04d-%02d', $year, $month);
    $out = ['ocupaciones' => [], 'desocupaciones' => [], 'simi_enabled' => $simiEnabled];
    foreach ($rows as $values) {
      $row = array_combine(self::COLUMNS, $values);
      $row['funcionario_nombre'] = $row['funcionario'] !== '' ? ($names[$row['funcionario']] ?? 'Funcionario ' . $row['funcionario']) : '';
      if ($row['ingreso'] !== null && str_starts_with($row['ingreso'], $prefix)) {
        $out['ocupaciones'][] = $row + ['fecha' => $row['ingreso'], 'fecha_respaldo' => $row['entrega'] === null];
      }
      if ($row['estado'] === 'recibido' && $row['egreso'] !== null && str_starts_with($row['egreso'], $prefix)) {
        $stay = null;
        if ($row['ingreso'] !== null) {
          $stay = max(0, (int) round((strtotime($row['egreso']) - strtotime($row['ingreso'])) / (30.4375 * 86400)));
        }
        $out['desocupaciones'][] = $row + ['fecha' => $row['egreso'], 'fecha_respaldo' => $row['recibo'] === null, 'permanencia' => $stay];
      }
    }
    foreach (['ocupaciones', 'desocupaciones'] as $key) {
      usort($out[$key], static fn(array $a, array $b): int => [$a['fecha'], $a['contrato']] <=> [$b['fecha'], $b['contrato']]);
    }
    return $out;
  }

  /** @return array{0:list<list<int|string|null>>,1:array<string,string>,2:bool,3:SchemaInspector} */
  private function contractRows(): array
  {
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $closings = $this->db->table('jet_cct_cierres');
    $mandates = $this->db->table('jet_cct_contrato_mandato');
    // La auditoría SIMI usa campos que se crean desde JetEngine; mientras no existan se omiten.
    $simiEnabled = ContractSimiAudit::columnsExist($this->db, new SchemaInspector($this->db));
    $schema = new SchemaInspector($this->db);
    $simiSelect = $simiEnabled ? ', c.`estado_simi`, c.`observaciones_estado_simi`' : '';
    // Copropiedad: para resaltar los inmuebles que hay que bloquear en el programa contable antes de la salida.
    foreach (['propiedad_horizontal', 'copropiedad', 'id_copropiedad'] as $copropColumn) {
      if ($schema->columnExists($table, $copropColumn)) {
        $simiSelect .= ', c.`' . $copropColumn . '`';
      }
    }
    foreach (['derechos_inmobiliarios', 'tasa_administracion'] as $percentColumn) {
      if ($schema->columnExists($table, $percentColumn)) {
        $simiSelect .= ', c.`' . $percentColumn . '`';
      }
    }
    // Los días de gracia casi nunca se copian al contrato: se completan desde la hoja de cierre o el mandato.
    $rows = $this->db->getResults(
      "SELECT c.`_ID`, c.`contrato`, c.`estado`, c.`fecha_entrega`, c.`inicio_contrato`, c.`fecha_recibo`, c.`fin_contrato`,
              c.`valor_canon`, c.`valor_administracion`, c.`meses_contrato`, c.`dias_gracia`,
              c.`tipo_inmueble`, c.`destinacion_inmueble`, c.`gestion_inmueble`, c.`id_empleado`,
              c.`direccion`, c.`arrendatario`, c.`inmueble`,
              h.`dias_gracia` AS dias_gracia_cierre, m.`dias_gracia` AS dias_gracia_mandato{$simiSelect}
       FROM `{$table}` c
       LEFT JOIN `{$closings}` h ON h.`_ID` = c.`id_cierre`
       LEFT JOIN `{$mandates}` m ON m.`_ID` = c.`id_contrato_mandato`
       WHERE LOWER(TRIM(COALESCE(c.`estado`, ''))) IN ('entregado', 'por recibir', 'recibido')
       ORDER BY c.`_ID` ASC"
    );

    $out = [];
    $employeeIds = [];
    foreach ($rows as $row) {
      $mapped = $this->mapRow($row);
      if ($mapped === null) {
        continue;
      }
      $out[] = $mapped;
      if ($mapped[10] !== '') {
        $employeeIds[$mapped[10]] = true;
      }
    }

    return [$out, $this->employeeNames(array_keys($employeeIds)), $simiEnabled, $schema];
  }

  /**
   * Pendientes por entrega: contratos Por entregar en la fecha en que se espera entregar el inmueble: la de entrega si
   * ya se programó, si no la posible entrega de la hoja de cierre y si no el inicio del contrato. Mientras el contrato
   * no se crea dice "No asignado": arrendatario, dirección, canon, tipo y funcionario se toman de su hoja de cierre.
   * @return list<array<string,mixed>>
   */
  public function pendingDeliveries(?SchemaInspector $schema = null): array
  {
    $schema ??= new SchemaInspector($this->db);
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $closings = $this->db->table('jet_cct_cierres');
    $extra = '';
    foreach (['propiedad_horizontal', 'copropiedad', 'id_copropiedad'] as $copropColumn) {
      if ($schema->columnExists($table, $copropColumn)) {
        $extra .= ', c.`' . $copropColumn . '`';
      }
    }
    foreach (['fecha_posible_entrega', 'arrendatario', 'direccion', 'id_empleado', 'valor_canon', 'tipo_inmueble', 'destinacion_inmueble'] as $field) {
      $extra .= $schema->columnExists($closings, $field) ? ', h.`' . $field . '` AS cierre_' . $field : ', NULL AS cierre_' . $field;
    }
    $rows = $this->db->getResults(
      "SELECT c.`_ID`, c.`contrato`, c.`inmueble`, c.`direccion`, c.`arrendatario`, c.`id_empleado`, c.`valor_canon`, c.`valor_administracion`,
              c.`tipo_inmueble`, c.`destinacion_inmueble`, c.`fecha_entrega`, c.`inicio_contrato`, c.`id_cierre`, c.`cct_created`{$extra}
       FROM `{$table}` c
       LEFT JOIN `{$closings}` h ON h.`_ID` = c.`id_cierre`
       WHERE LOWER(TRIM(COALESCE(c.`estado`, ''))) = 'por entregar'
       ORDER BY c.`_ID` ASC"
    );
    return array_map(fn(array $row): array => $this->mapDelivery($row), $rows);
  }

  /**
   * @param array<string,mixed> $row
   * @return array<string,mixed>
   */
  public function mapDelivery(array $row): array
  {
    $assigned = function ($value): string {
      $text = $this->text($value);
      return preg_match('/^no asignad[oa]$/i', $text) === 1 ? '' : $text;
    };
    $employee = static function ($value): string {
      $id = trim((string) ($value ?? ''));
      return preg_match('/^\d+$/', $id) === 1 ? $id : '';
    };
    $date = null;
    $source = '';
    foreach ([
      'Fecha de entrega' => $row['fecha_entrega'] ?? null,
      'Posible entrega (hoja de cierre)' => $row['cierre_fecha_posible_entrega'] ?? null,
      'Inicio del contrato' => $row['inicio_contrato'] ?? null,
    ] as $label => $value) {
      $date = $this->date($value);
      if ($date !== null) {
        $source = $label;
        break;
      }
    }
    $canon = self::parseMoney($row['valor_canon'] ?? null);
    $created = substr(trim((string) ($row['cct_created'] ?? '')), 0, 10);
    $closing = trim((string) ($row['id_cierre'] ?? ''));
    return [
      'id' => (int) ($row['_ID'] ?? 0),
      'contrato' => $assigned($row['contrato'] ?? ''),
      'inmueble' => $assigned($row['inmueble'] ?? ''),
      'direccion' => $assigned($row['direccion'] ?? '') ?: $assigned($row['cierre_direccion'] ?? ''),
      'arrendatario' => $assigned($row['arrendatario'] ?? '') ?: $assigned($row['cierre_arrendatario'] ?? ''),
      'funcionario' => $employee($row['id_empleado'] ?? '') ?: $employee($row['cierre_id_empleado'] ?? ''),
      'tipo' => $this->category($row['tipo_inmueble'] ?? '') ?: $this->category($row['cierre_tipo_inmueble'] ?? ''),
      'destinacion' => $this->category($row['destinacion_inmueble'] ?? '') ?: $this->category($row['cierre_destinacion_inmueble'] ?? ''),
      'canon' => $canon > 0 ? $canon : self::parseMoney($row['cierre_valor_canon'] ?? null),
      'admin' => self::parseMoney($row['valor_administracion'] ?? null),
      'fecha' => $date,
      'fuente' => $source,
      'cierre' => preg_match('/^\d+$/', $closing) === 1 ? $closing : '',
      'creado' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $created) === 1 ? $created : '',
      'copropiedad' => ContractVacatePlan::copropiedad($row),
    ];
  }

  /**
   * @param array<string,mixed> $row
   * @return list<int|string|null>|null
   */
  public function mapRow(array $row): ?array
  {
    $state = self::STATES[mb_strtolower(trim((string) ($row['estado'] ?? '')), 'UTF-8')] ?? null;
    if ($state === null) {
      return null;
    }

    $ingreso = $this->date($row['fecha_entrega'] ?? null) ?? $this->date($row['inicio_contrato'] ?? null);
    $egreso = $state === 'recibido'
      ? ($this->date($row['fecha_recibo'] ?? null) ?? $this->date($row['fin_contrato'] ?? null))
      : null;
    $fin = $this->date($row['fin_contrato'] ?? null);
    $grace = null;
    $graceSource = '';
    foreach (['contrato' => 'dias_gracia', 'cierre' => 'dias_gracia_cierre', 'mandato' => 'dias_gracia_mandato'] as $source => $field) {
      $grace = self::parseGraceDays($row[$field] ?? null);
      if ($grace !== null) {
        $graceSource = $source;
        break;
      }
    }
    $months = (int) preg_replace('/\D/', '', (string) ($row['meses_contrato'] ?? ''));
    // El código visible del inmueble es la columna `inmueble`; los `id_inmueble*` son referencias internas.
    $inmueble = trim((string) ($row['inmueble'] ?? ''));

    return [
      (int) ($row['_ID'] ?? 0),
      $this->text($row['contrato'] ?? ''),
      $state,
      $ingreso,
      $egreso,
      $fin,
      self::parseMoney($row['valor_canon'] ?? null),
      $this->category($row['tipo_inmueble'] ?? ''),
      $this->category($row['destinacion_inmueble'] ?? ''),
      $this->category($row['gestion_inmueble'] ?? ''),
      preg_match('/^\d+$/', trim((string) ($row['id_empleado'] ?? ''))) === 1 ? trim((string) $row['id_empleado']) : '',
      $this->text($row['direccion'] ?? ''),
      $this->text($row['arrendatario'] ?? ''),
      $inmueble,
      $this->date($row['fecha_entrega'] ?? null),
      $this->date($row['inicio_contrato'] ?? null),
      $this->date($row['fecha_recibo'] ?? null),
      self::parseMoney($row['valor_administracion'] ?? null),
      $months >= 1 && $months <= 120 ? $months : null,
      $grace,
      $graceSource,
      ContractSimiAudit::normalizeState($row['estado_simi'] ?? ''),
      trim((string) ($row['observaciones_estado_simi'] ?? '')),
      ContractSimiAudit::parsePercent($row['derechos_inmobiliarios'] ?? null),
      ContractSimiAudit::parsePercent($row['tasa_administracion'] ?? null),
      ContractVacatePlan::copropiedad($row),
    ];
  }

  /** "15", "7 dias", "1 mes" → días; "0", "NO", "N/a" → 0; vacío o ilegible → null. */
  public static function parseGraceDays($value): ?int
  {
    $raw = mb_strtolower(trim((string) ($value ?? '')), 'UTF-8');
    if ($raw === '') {
      return null;
    }
    if (in_array($raw, ['no', 'n/a', 'na', 'no aplica', 'ninguno', 'sin'], true)) {
      return 0;
    }
    if (preg_match('/^(\d+)\s*(d[ií]as?|dias?)?$/u', $raw, $match) === 1) {
      return (int) $match[1];
    }
    if (preg_match('/^(\d+)\s*mes(es)?$/u', $raw, $match) === 1) {
      return (int) $match[1] * 30;
    }
    return null;
  }

  /** Convierte "$ 1.250.000", "1250000" o "1,250,000.50" en pesos enteros. */
  public static function parseMoney($value): int
  {
    $raw = trim((string) ($value ?? ''));
    if ($raw === '') {
      return 0;
    }
    $normalized = preg_replace('/[^0-9,.\-]/', '', str_ireplace('COP', '', $raw)) ?? '';
    if ($normalized === '' || in_array($normalized, ['-', '.', ','], true)) {
      return 0;
    }
    $lastDot = strrpos($normalized, '.');
    $lastComma = strrpos($normalized, ',');
    if ($lastDot !== false && $lastComma !== false) {
      $decimal = $lastComma > $lastDot ? ',' : '.';
      $thousands = $decimal === ',' ? '.' : ',';
      $normalized = str_replace([$thousands, $decimal], ['', '.'], $normalized);
    } elseif ($lastDot !== false || $lastComma !== false) {
      $separator = $lastDot !== false ? '.' : ',';
      $parts = explode($separator, $normalized);
      $normalized = count($parts) > 2 || strlen((string) end($parts)) === 3
        ? implode('', $parts)
        : implode('.', $parts);
    }
    if (!is_numeric($normalized)) {
      return 0;
    }
    return max(0, (int) round((float) $normalized));
  }

  private function date($value): ?string
  {
    return self::isoDate($value);
  }

  /** Fecha CCT (segundos o milisegundos) en Y-m-d de Colombia; null si falta o es basura. */
  public static function isoDate($value): ?string
  {
    $raw = trim((string) ($value ?? ''));
    if ($raw === '' || preg_match('/^\d+$/', $raw) !== 1) {
      return null;
    }
    $ts = (int) $raw;
    if ($ts > 9999999999) {
      $ts = intdiv($ts, 1000);
    }
    if ($ts < self::MIN_VALID_TS) {
      return null;
    }
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d');
  }

  private function text($value): string
  {
    return trim(preg_replace('/\s+/u', ' ', (string) ($value ?? '')) ?? '');
  }

  private function category($value): string
  {
    $text = $this->text($value);
    if ($text === '' || preg_match('/^(a:0:\{\}|\d+|n\/?a|null|sin dato|-)$/i', $text) === 1) {
      return '';
    }
    return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8');
  }

  /**
   * @param list<string> $ids
   * @return array<string,string>
   */
  private function employeeNames(array $ids): array
  {
    if ($ids === []) {
      return [];
    }
    $table = $this->db->table('jet_cct_funcionarios');
    $schema = new SchemaInspector($this->db);
    if (!$schema->tableExists($table) || !$schema->columnExists($table, 'id_empleado')) {
      return [];
    }
    $nameColumn = $schema->detectFirstExistingColumn($table, ['nombre', 'empleado', 'nombre_empleado', 'nombre_funcionario']);
    if ($nameColumn === '') {
      return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rows = $this->db->getResults(
      "SELECT TRIM(`id_empleado`) AS id, TRIM(`{$nameColumn}`) AS name FROM `{$table}` WHERE TRIM(`id_empleado`) IN ({$placeholders})",
      $ids
    );
    $names = [];
    foreach ($rows as $row) {
      $id = (string) ($row['id'] ?? '');
      $name = $this->text($row['name'] ?? '');
      if ($id !== '' && $name !== '' && !isset($names[$id])) {
        $names[$id] = $name;
      }
    }
    return $names;
  }
}
