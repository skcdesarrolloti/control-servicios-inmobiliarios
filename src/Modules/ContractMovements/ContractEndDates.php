<?php

declare(strict_types=1);

namespace SCM\Modules\ContractMovements;

use DateTimeImmutable;
use DateTimeZone;
use SCM\Core\Database;
use SCM\Modules\CanonInsuranceAudit\SpreadsheetReader;
use SCM\Support\SchemaInspector;

/**
 * Actualiza la fecha fin de contratos renovados (prorrogados) que siguen vigentes, uno a uno o con un Excel.
 *
 * Desocupaciones › Por terminar ubica cada contrato sin aviso de salida en el mes de su `fin_contrato`; si se renovó y
 * nadie actualizó la fecha, sale como "Vencido sin aviso". Aquí se corrige: solo contratos Entregado o Por recibir y
 * sin salida confirmada (recibo abierto, carta contestada o aviso), porque en esos la fecha que manda es la de la salida.
 * Cada cambio deja constancia en el historial del contrato y del inmueble con la fecha anterior y la nueva.
 */
final class ContractEndDates
{
  public const MAX_IMPORT_ROWS = 2000;
  private const ACTIVE = ['entregado', 'por recibir'];
  private const REPORT_TYPE = 'Actualización de fecha fin';

  private Database $db;
  private SchemaInspector $schema;

  public function __construct(Database $db, ?SchemaInspector $schema = null)
  {
    $this->db = $db;
    $this->schema = $schema ?? new SchemaInspector($db);
  }

  /**
   * "2027-01-31", "31/01/2027", "31-01-2027", "2027-01-31 00:00:00" o número de serie de Excel → Y-m-d; null si no es fecha.
   * @param mixed $value
   */
  public static function parseDate($value): ?string
  {
    $raw = trim((string) ($value ?? ''));
    if ($raw === '') {
      return null;
    }
    $y = $m = $d = 0;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$/', $raw, $match) === 1) {
      [$y, $m, $d] = [(int) $match[1], (int) $match[2], (int) $match[3]];
    } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $raw, $match) === 1) {
      [$d, $m, $y] = [(int) $match[1], (int) $match[2], (int) $match[3]];
    } elseif (preg_match('/^\d{5}(?:\.\d+)?$/', $raw) === 1) {
      // Serie de Excel: días desde el 30/12/1899.
      $date = (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))->modify('+' . (int) $raw . ' days');
      [$y, $m, $d] = [(int) $date->format('Y'), (int) $date->format('n'), (int) $date->format('j')];
    } else {
      return null;
    }
    if ($y < 2000 || $y > 2100 || !checkdate($m, $d, $y)) {
      return null;
    }
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
  }

  /** Y-m-d → timestamp de la medianoche en Colombia, como guarda JetEngine las fechas del contrato. */
  public static function timestamp(string $date): int
  {
    return (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('America/Bogota')))->getTimestamp();
  }

  /** Un contrato que termina en estos días sale en "Terminan en 60 días" de la herramienta. */
  public const SOON_DAYS = 60;

  /**
   * Contratos vigentes con su situación, para Herramientas › Actualizar fechas fin.
   * @return array{rows:list<array<string,string>>}
   */
  public function review(): array
  {
    $plan = new ContractVacatePlan($this->db);
    return ['rows' => self::reviewRows($plan->contracts(), $plan->byContract(), ContractVacatePlan::today())];
  }

  /**
   * Primero lo que hay que revisar (vencidas y sin fecha), luego lo que termina pronto. Con salida confirmada no se
   * actualiza: manda la fecha de la salida (problem()).
   * @param array<int,array<string,mixed>> $contracts
   * @param array<string,array<string,mixed>> $exits ContractVacatePlan::byContract()
   * @return list<array<string,string>>
   */
  public static function reviewRows(array $contracts, array $exits, DateTimeImmutable $today): array
  {
    $now = $today->format('Y-m-d');
    $soon = $today->modify('+' . self::SOON_DAYS . ' days')->format('Y-m-d');
    $text = static fn($value): string => trim(preg_replace('/\s+/u', ' ', (string) ($value ?? '')) ?? '');
    $order = ['vencida' => 0, 'sin_fecha' => 1, 'proxima' => 2, 'salida' => 3, 'ok' => 4];
    $rows = [];
    foreach ($contracts as $contract) {
      if (!in_array(mb_strtolower($text($contract['estado'] ?? ''), 'UTF-8'), self::ACTIVE, true)) {
        continue;
      }
      $id = (string) $contract['_ID'];
      $end = ContractMovementsReport::isoDate($contract['fin_contrato'] ?? null) ?? '';
      $exit = !empty($exits[$id]['abierto']) ? $exits[$id] : null;
      $rows[] = [
        'id_contrato' => $id, 'contrato' => $text($contract['contrato'] ?? ''), 'estado' => $text($contract['estado'] ?? ''), 'inmueble' => $text($contract['inmueble'] ?? ''),
        'direccion' => $text($contract['direccion'] ?? ''), 'arrendatario' => $text($contract['arrendatario'] ?? ''), 'propietario' => $text($contract['propietario'] ?? ''), 'fin_contrato' => $end,
        'salida' => (string) ($exit['fin'] ?? ''), 'salida_origen' => (string) ($exit['origen_label'] ?? ''),
        'situacion' => match (true) {
          $exit !== null => 'salida',
          $end === '' => 'sin_fecha',
          $end < $now => 'vencida',
          $end <= $soon => 'proxima',
          default => 'ok',
        },
      ];
    }
    usort($rows, static fn(array $a, array $b): int => [$order[$a['situacion']], $a['fin_contrato'], (int) $a['id_contrato']] <=> [$order[$b['situacion']], $b['fin_contrato'], (int) $b['id_contrato']]);
    return $rows;
  }

  /**
   * Una fecha nueva para un contrato.
   * @param array{id_empleado:string,name:string} $actor
   * @return array{contract_id:int,contrato:string,anterior:string,nueva:string}
   */
  public function update(int $contractId, string $newDate, string $reason, array $actor): array
  {
    $date = self::parseDate($newDate);
    if ($contractId <= 0) {
      throw new \InvalidArgumentException('Contrato no válido.');
    }
    if ($date === null) {
      throw new \InvalidArgumentException('Escribe la nueva fecha fin (día, mes y año).');
    }
    $reason = self::cleanReason($reason);
    $result = $this->apply([['id' => $contractId, 'fecha' => $date]], $reason, $actor);
    if ($result['errors'] !== []) {
      throw new \DomainException($result['errors'][0]['motivo']);
    }
    return $result['updated'][0];
  }

  /**
   * Lee el Excel (.xlsx, .xls, .csv o el .xls que exporta el panel) y valida cada fila sin guardar nada.
   * Columnas: "Contrato" y "Nueva fecha fin" (también "Fecha fin" o "Fin").
   * @return array{rows:list<array<string,mixed>>,ok:int,skipped:int}
   */
  public function preview(string $path, string $originalName): array
  {
    return $this->check(self::sheetRows($path, $originalName));
  }

  /**
   * Valida y guarda las filas listas de un Excel ya revisado en la vista previa.
   * @param list<array{contrato:string,fecha:string}> $rows
   * @param array{id_empleado:string,name:string} $actor
   * @return array{updated:list<array<string,mixed>>,errors:list<array<string,mixed>>}
   */
  public function import(array $rows, string $reason, array $actor): array
  {
    $checked = $this->check(array_merge([['Contrato', 'Nueva fecha fin']], array_map(static fn(array $row): array => [(string) ($row['contrato'] ?? ''), (string) ($row['fecha'] ?? '')], $rows)));
    $ready = array_values(array_filter($checked['rows'], static fn(array $row): bool => $row['estado'] === 'ok'));
    if ($ready === []) {
      throw new \DomainException('No hay contratos listos para actualizar.');
    }
    return $this->apply(array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'fecha' => (string) $row['nueva']], $ready), self::cleanReason($reason), $actor);
  }

  /**
   * @param list<list<mixed>> $sheet primera fila con los títulos
   * @return array{rows:list<array<string,mixed>>,ok:int,skipped:int}
   */
  public function check(array $sheet): array
  {
    [$contractCol, $dateCol] = self::columns($sheet[0] ?? []);
    $wanted = [];
    $seen = [];
    foreach (array_slice($sheet, 1) as $index => $line) {
      $code = trim(preg_replace('/\.0+$/', '', (string) ($line[$contractCol] ?? '')) ?? '');
      $rawDate = trim((string) ($line[$dateCol] ?? ''));
      if ($code === '' && $rawDate === '') {
        continue;
      }
      $wanted[] = ['fila' => $index + 2, 'contrato' => $code, 'fecha_texto' => $rawDate, 'nueva' => self::parseDate($rawDate)];
    }
    if (count($wanted) > self::MAX_IMPORT_ROWS) {
      throw new \DomainException('El archivo supera el límite de ' . self::MAX_IMPORT_ROWS . ' contratos.');
    }
    $contracts = $this->contractsByCode(array_values(array_unique(array_filter(array_column($wanted, 'contrato')))));
    $exits = $this->openExits();
    $rows = [];
    foreach ($wanted as $item) {
      $contract = $contracts[$item['contrato']] ?? null;
      $row = $item + ['id' => 0, 'inmueble' => '', 'arrendatario' => '', 'anterior' => '', 'estado' => 'skip', 'motivo' => ''];
      if ($item['contrato'] === '') {
        $row['motivo'] = 'Falta el número de contrato.';
      } elseif ($contract === null) {
        $row['motivo'] = 'No hay un contrato Entregado o Por recibir con ese número.';
      } else {
        $row['id'] = (int) $contract['_ID'];
        $row['inmueble'] = trim((string) ($contract['inmueble'] ?? ''));
        $row['arrendatario'] = trim(preg_replace('/\s+/u', ' ', (string) ($contract['arrendatario'] ?? '')) ?? '');
        $row['anterior'] = ContractMovementsReport::isoDate($contract['fin_contrato'] ?? null) ?? '';
        $row['motivo'] = $this->problem($contract, $item['nueva'], $exits, $item['fecha_texto']);
        if (isset($seen[$item['contrato']])) {
          $row['motivo'] = 'El contrato está repetido en el archivo (fila ' . $seen[$item['contrato']] . ').';
        }
        $seen[$item['contrato']] = $item['fila'];
      }
      if ($row['motivo'] === '') {
        $row['estado'] = 'ok';
      }
      $rows[] = $row;
    }
    $ok = count(array_filter($rows, static fn(array $row): bool => $row['estado'] === 'ok'));
    return ['rows' => $rows, 'ok' => $ok, 'skipped' => count($rows) - $ok];
  }

  /**
   * @param list<array{id:int,fecha:string}> $changes
   * @param array{id_empleado:string,name:string} $actor
   * @return array{updated:list<array<string,mixed>>,errors:list<array<string,mixed>>}
   */
  private function apply(array $changes, string $reason, array $actor): array
  {
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $exits = $this->openExits();
    $updated = [];
    $errors = [];
    $pdo = $this->db->pdo();
    if ($pdo->inTransaction()) {
      throw new \RuntimeException('Ya existe una operación en curso.');
    }
    $pdo->beginTransaction();
    try {
      foreach ($changes as $change) {
        $contract = $this->db->getRow(
          "SELECT `_ID`, `contrato`, `estado`, `inmueble`, `id_inmueble`, `id_inmueble_data`, `arrendatario`, `inicio_contrato`, `fin_contrato` FROM `{$table}` WHERE `_ID` = ? LIMIT 1 FOR UPDATE",
          [$change['id']]
        );
        $problem = $contract ? $this->problem($contract, $change['fecha'], $exits) : 'El contrato ya no existe.';
        if ($problem !== '') {
          $errors[] = ['contract_id' => $change['id'], 'contrato' => (string) ($contract['contrato'] ?? ''), 'motivo' => $problem];
          continue;
        }
        $before = ContractMovementsReport::isoDate($contract['fin_contrato'] ?? null) ?? '';
        $now = time();
        $nowSql = date('Y-m-d H:i:s', $now);
        $this->db->update($table, $this->schema->filterTableData($table, ['fin_contrato' => self::timestamp($change['fecha']), 'cct_modified' => $nowSql]), ['_ID' => (int) $contract['_ID']]);
        $message = self::historyMessage(trim((string) $contract['contrato']), $before, $change['fecha'], $reason);
        $this->recordHistory($contract, $message, $actor, $now, $nowSql);
        $updated[] = ['contract_id' => (int) $contract['_ID'], 'contrato' => trim((string) $contract['contrato']), 'anterior' => $before, 'nueva' => $change['fecha']];
      }
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $error;
    }
    return ['updated' => $updated, 'errors' => $errors];
  }

  public static function historyMessage(string $contract, string $before, string $after, string $reason): string
  {
    return 'Fecha fin del contrato #' . $contract . ' actualizada de ' . ($before !== '' ? ContractVacatePlan::dmy($before) : 'sin fecha') . ' a ' . ContractVacatePlan::dmy($after)
      . ' (contrato renovado).' . ($reason !== '' ? ' Motivo: ' . $reason : '');
  }

  /**
   * Por qué no se puede actualizar (vacío si se puede).
   * @param array<string,mixed> $contract
   * @param array<string,array<string,mixed>> $exits salidas confirmadas abiertas por id de contrato
   */
  private function problem(array $contract, ?string $date, array $exits, string $rawDate = ''): string
  {
    if (!in_array(mb_strtolower(trim((string) ($contract['estado'] ?? '')), 'UTF-8'), self::ACTIVE, true)) {
      return 'El contrato no está vigente (' . trim((string) ($contract['estado'] ?? '')) . ').';
    }
    if ($date === null) {
      return $rawDate === '' ? 'Falta la nueva fecha fin.' : 'La fecha "' . $rawDate . '" no es válida: usa día/mes/año.';
    }
    $exit = $exits[(string) ($contract['_ID'] ?? '')] ?? null;
    if ($exit !== null) {
      return 'Tiene salida confirmada el ' . ContractVacatePlan::dmy((string) $exit['fin']) . ' (' . $exit['origen_label'] . '): no se renovó.';
    }
    $start = ContractMovementsReport::isoDate($contract['inicio_contrato'] ?? null);
    if ($start !== null && $date <= $start) {
      return 'La fecha fin debe ser posterior al inicio del contrato (' . ContractVacatePlan::dmy($start) . ').';
    }
    $before = ContractMovementsReport::isoDate($contract['fin_contrato'] ?? null);
    if ($before !== null && $date === $before) {
      return 'Ya tiene esa fecha fin.';
    }
    if ($before !== null && $date < $before) {
      return 'La nueva fecha es anterior a la actual (' . ContractVacatePlan::dmy($before) . '): una renovación la extiende.';
    }
    return '';
  }

  /** @return array<string,array<string,mixed>> */
  private function openExits(): array
  {
    $out = [];
    foreach ((new ContractVacatePlan($this->db))->entries() as $entry) {
      if (!empty($entry['abierto'])) {
        $out[(string) $entry['id_contrato']] = $entry;
      }
    }
    return $out;
  }

  /**
   * Contratos vigentes por número; si hay varios con el mismo número se usa el más reciente.
   * @param list<string> $codes
   * @return array<string,array<string,mixed>>
   */
  private function contractsByCode(array $codes): array
  {
    if ($codes === []) {
      return [];
    }
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $out = [];
    foreach (array_chunk($codes, 500) as $chunk) {
      $placeholders = implode(',', array_fill(0, count($chunk), '?'));
      $rows = $this->db->getResults(
        "SELECT `_ID`, `contrato`, `estado`, `inmueble`, `arrendatario`, `inicio_contrato`, `fin_contrato` FROM `{$table}`
         WHERE TRIM(`contrato`) IN ({$placeholders}) AND LOWER(TRIM(COALESCE(`estado`, ''))) IN ('entregado', 'por recibir') ORDER BY `_ID` ASC",
        $chunk
      );
      foreach ($rows as $row) {
        $out[trim((string) $row['contrato'])] = $row;
      }
    }
    return $out;
  }

  /**
   * Columnas del Excel: "Contrato" y la fecha ("Nueva fecha fin", "Fecha fin", "Fin"...). Sin títulos reconocibles,
   * la primera columna es el contrato y la última la fecha.
   * @param list<mixed> $header
   * @return array{0:int,1:int}
   */
  public static function columns(array $header): array
  {
    $fold = static fn($value): string => trim(strtr(mb_strtolower(trim((string) $value), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']));
    $titles = array_map($fold, array_values($header));
    $contract = array_search('contrato', $titles, true);
    $date = false;
    foreach (['nueva fecha fin', 'nueva fecha', 'fecha fin nueva', 'fecha fin', 'fin del contrato', 'fin contrato', 'fin'] as $name) {
      $date = array_search($name, $titles, true);
      if ($date !== false) {
        break;
      }
    }
    if ($contract === false || $date === false) {
      throw new \DomainException('El archivo debe tener las columnas "Contrato" y "Nueva fecha fin" en la primera fila. Descarga la plantilla para usar el formato.');
    }
    return [(int) $contract, (int) $date];
  }

  /**
   * Filas del archivo: .xlsx y .xls con el lector de Excel; .csv; y el .xls que exporta el panel (una tabla HTML).
   * @return list<list<mixed>>
   */
  public static function sheetRows(string $path, string $originalName): array
  {
    if ($path === '' || !is_readable($path)) {
      throw new \RuntimeException('El archivo temporal no se puede leer.');
    }
    $head = (string) file_get_contents($path, false, null, 0, 512);
    $head = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? $head);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if ($head !== '' && $head[0] === '<') {
      return self::htmlRows((string) file_get_contents($path));
    }
    if ($extension === 'csv') {
      return self::csvRows($path);
    }
    return array_map('array_values', (new SpreadsheetReader())->read($path, $originalName, self::MAX_IMPORT_ROWS + 1));
  }

  /** @return list<list<string>> */
  private static function htmlRows(string $html): array
  {
    $dom = new \DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $rows = [];
    foreach ($dom->getElementsByTagName('tr') as $tr) {
      $cells = [];
      foreach ($tr->childNodes as $cell) {
        if ($cell instanceof \DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
          $cells[] = trim($cell->textContent);
        }
      }
      if ($cells !== []) {
        $rows[] = $cells;
      }
      if (count($rows) > self::MAX_IMPORT_ROWS + 1) {
        break;
      }
    }
    return $rows;
  }

  /** @return list<list<string>> */
  private static function csvRows(string $path): array
  {
    $text = (string) file_get_contents($path);
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
    if (!mb_check_encoding($text, 'UTF-8')) {
      $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
    $delimiter = substr_count((string) ($lines[0] ?? ''), ';') > substr_count((string) ($lines[0] ?? ''), ',') ? ';' : ',';
    $rows = [];
    foreach ($lines as $line) {
      if (trim($line) === '') {
        continue;
      }
      $rows[] = str_getcsv($line, $delimiter, '"', '\\');
      if (count($rows) > self::MAX_IMPORT_ROWS + 1) {
        break;
      }
    }
    return $rows;
  }

  private static function cleanReason(string $reason): string
  {
    $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
    return mb_substr($reason, 0, 300, 'UTF-8');
  }

  /**
   * @param array<string,mixed> $contract
   * @param array{id_empleado:string,name:string} $actor
   */
  private function recordHistory(array $contract, string $message, array $actor, int $now, string $nowSql): void
  {
    $employeeId = trim((string) ($actor['id_empleado'] ?? ''));
    $name = trim((string) ($actor['name'] ?? ''));
    $contractHistory = $this->db->table('jet_cct_historial_contrato_arrendamiento');
    if ($this->schema->tableExists($contractHistory)) {
      $payload = $this->schema->filterTableData($contractHistory, [
        'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql,
        'id_empleado' => $employeeId, 'funcionario' => $name, 'id_contrato' => (string) ($contract['_ID'] ?? ''),
        'contrato' => trim((string) ($contract['contrato'] ?? '')), 'inmueble' => trim((string) ($contract['inmueble'] ?? '')),
        'id_inmueble' => trim((string) ($contract['id_inmueble'] ?? '')), 'id_inmueble_data' => trim((string) ($contract['id_inmueble_data'] ?? '')),
        'fecha' => $now, 'tipo_reporte' => self::REPORT_TYPE, 'observacion' => $message,
      ]);
      if ($payload !== []) {
        $this->db->insert($contractHistory, $payload);
      }
    }
    $propertyHistory = $this->db->table('jet_cct_historial_del_inmueble');
    if ($this->schema->tableExists($propertyHistory)) {
      $payload = $this->schema->filterTableData($propertyHistory, [
        'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql,
        'id_empleado' => $employeeId, 'nombre_empleado' => $name, 'funcionario' => $name,
        'id_inmueble' => trim((string) ($contract['id_inmueble'] ?? '')), 'id_inmueble_data' => trim((string) ($contract['id_inmueble_data'] ?? '')),
        'fecha' => $now, 'tipo_de_reporte_his' => self::REPORT_TYPE, 'tipo_reporte' => self::REPORT_TYPE,
        'observacion_his' => $message, 'observacion' => $message,
      ]);
      if ($payload !== []) {
        $this->db->insert($propertyHistory, $payload);
      }
    }
  }
}
