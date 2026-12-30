<?php

declare(strict_types=1);

namespace SCM\Modules\RentIncrease;

use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Modules\Contracts\ContractRenewalService;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\FuncionarioOptions;
use SCM\Support\InternalEmailCopies;
use SCM\Support\InternalNotificationRecipients;
use SCM\Support\SchemaInspector;
use SCM\Support\SmsQueue;
use SCM\Support\StoredFileService;

final class RentIncreaseService
{
  private Database $db;
  private SchemaInspector $schema;

  public function __construct(Database $db)
  {
    $this->db = $db;
    $this->schema = new SchemaInspector($db);
  }

  /** @param array<string,mixed> $filters @return array{rows:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int} */
  public function activeContracts(array $filters): array
  {
    $payload = $this->contracts($filters, 'contracts');
    $missing = $this->missingRenewalData($payload['rows']);
    foreach ($payload['rows'] as &$row) {
      $row['_missing_renewal'] = $missing[(int) ($row['_ID'] ?? 0)] ?? [];
    }
    unset($row);
    return $payload;
  }

  /**
   * Qué falta en Contratos por terminar para poder generar la carta: la fecha fin y la probabilidad de renovación
   * registrada para esa misma fecha fin (si la fecha cambia, la probabilidad se vuelve a registrar; 0 % es válido).
   * @param array<int,array<string,mixed>> $contracts
   * @return array<int,list<string>> por _ID; lista vacía si está completo
   */
  public function missingRenewalData(array $contracts): array
  {
    $ends = [];
    foreach ($contracts as $contract) {
      $value = trim((string) ($contract['fin_contrato'] ?? ''));
      $end = is_numeric($value) ? (int) ((float) $value > 9999999999 ? (float) $value / 1000 : $value) : (int) strtotime($value);
      $ends[(int) ($contract['_ID'] ?? 0)] = max(0, $end);
    }
    $registered = [];
    $table = (new ContractRenewalService($this->db))->table();
    if ($ends !== [] && $this->schema->tableExists($table)) {
      $marks = implode(',', array_fill(0, count($ends), '?'));
      foreach ($this->db->getResults("SELECT contract_id, end_ts FROM `{$table}` WHERE probability IS NOT NULL AND contract_id IN ({$marks})", array_keys($ends)) as $row) {
        $registered[(int) $row['contract_id']] = (int) $row['end_ts'];
      }
    }
    $missing = [];
    foreach ($ends as $id => $end) {
      $missing[$id] = $end <= 0
        ? ['la fecha fin', 'la probabilidad de renovación']
        : (($registered[$id] ?? 0) === $end ? [] : ['la probabilidad de renovación']);
    }
    return $missing;
  }

  /** @param array<string,mixed> $filters @return array{rows:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int} */
  public function letters(array $filters, string $type): array
  {
    $type = $type === 'administracion' ? 'administracion' : 'canon';
    return $this->letterRows($filters, $type);
  }

  /** @param array<string,mixed> $input @return array<string,mixed> */
  public function createLetter(array $input): array
  {
    $type = $this->sanitizeType((string) ($input['type'] ?? ''));
    $contractId = (int) ($input['contract_id'] ?? 0);
    if ($contractId <= 0) {
      throw new \InvalidArgumentException('Selecciona un contrato valido.');
    }
    $contract = $this->contractById($contractId);
    if (!is_array($contract)) {
      throw new \RuntimeException('Contrato no encontrado.');
    }
    if (strtolower(trim((string) ($contract['estado'] ?? ''))) !== 'entregado') {
      throw new \RuntimeException('Solo se pueden crear cartas para contratos activos/entregados.');
    }
    $missing = $this->missingRenewalData([$contract])[$contractId] ?? [];
    if ($missing !== []) {
      throw new \DomainException('No se puede crear la carta de aumento: falta ' . implode(' y ', $missing) . ' en Contratos por terminar. Diligencia esa información e inténtalo de nuevo.');
    }

    $fechaTs = $this->parseDate((string) ($input['fecha'] ?? date('Y-m-d')));
    if ($fechaTs <= 0) {
      throw new \InvalidArgumentException('La fecha de la carta es obligatoria.');
    }

    $amountField = $type === 'canon' ? 'canon' : 'administracion';
    $amount = $this->money((string) ($input[$amountField] ?? ''));
    if ($amount <= 0) {
      throw new \InvalidArgumentException('El nuevo valor debe ser mayor a cero.');
    }

    $context = $this->context($contract, $input, $type, $fechaTs, $amount);
    $document = (new RentIncreasePdfGenerator())->generate($type, $context);
    $letterId = 0;
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      $letterId = $this->insertLetter($type, $context, $document);
      $this->updateContract($contractId, $type, $fechaTs, $letterId, (string) $document['url'], $context);
      $this->insertPropertyHistory($type, $context);
      $this->insertContractHistory($type, $context);
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      if (is_file((string) $document['path'])) {
        @unlink((string) $document['path']);
      }
      throw $exception;
    }

    $queued = $this->queueNotifications($type, $context, $letterId, $document);
    return [
      'ok' => true,
      'message' => 'Carta de aumento creada y notificaciones encoladas.',
      'letter_id' => $letterId,
      'letter_url' => (string) $document['url'],
      'queued' => $queued,
    ];
  }

  /** @param array<string,mixed> $filters @return array{rows:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int} */
  private function contracts(array $filters, string $scope): array
  {
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    if (!$this->schema->tableExists($table)) {
      return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 30, 'total_pages' => 1];
    }

    $page = max(1, (int) ($filters['page'] ?? 1));
    $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 30)));
    $where = ["LOWER(TRIM(COALESCE(`estado`, ''))) = 'entregado'"];
    $args = [];

    foreach ([
      'contrato' => ['contrato'],
      'inmueble' => ['inmueble', 'id_inmueble'],
      'propietario' => ['propietario', 'id_propietario'],
      'arrendatario' => ['arrendatario', 'id_arrendatario'],
    ] as $key => $columns) {
      $value = trim((string) ($filters[$key] ?? ''));
      if ($value === '') {
        continue;
      }
      $parts = [];
      foreach ($columns as $column) {
        if ($this->schema->columnExists($table, $column)) {
          $parts[] = "COALESCE(`{$column}`, '') LIKE ?";
          $args[] = '%' . $this->db->escapeLike($value) . '%';
        }
      }
      if ($parts !== []) {
        $where[] = '(' . implode(' OR ', $parts) . ')';
      }
    }

    foreach ([
      'canon_from' => ['fecha_incremento_canon', '>='],
      'canon_to' => ['fecha_incremento_canon', '<='],
      'admin_from' => ['fecha_incremento_admin', '>='],
      'admin_to' => ['fecha_incremento_admin', '<='],
    ] as $key => [$column, $op]) {
      $ts = $this->parseDate((string) ($filters[$key] ?? ''));
      if ($ts > 0 && $this->schema->columnExists($table, $column)) {
        $where[] = "CAST(COALESCE(`{$column}`, 0) AS UNSIGNED) {$op} ?";
        $args[] = $ts;
      }
    }

    $month = max(0, min(12, (int) ($filters['month'] ?? 0)));
    if ($month > 0 && $this->schema->columnExists($table, 'fin_contrato')) {
      $where[] = "MONTH(FROM_UNIXTIME(CAST(COALESCE(`fin_contrato`, 0) AS UNSIGNED))) = ?";
      $args[] = $month;
    }

    if ($scope === 'canon') {
      $where[] = $this->schema->columnExists($table, 'id_carta_aumento_canon') ? "TRIM(COALESCE(`id_carta_aumento_canon`, '')) <> ''" : '0=1';
    } elseif ($scope === 'administracion') {
      $where[] = $this->schema->columnExists($table, 'id_carta_aumento_admin') ? "TRIM(COALESCE(`id_carta_aumento_admin`, '')) <> ''" : '0=1';
    }

    $whereSql = implode(' AND ', $where);
    $total = (int) $this->db->getVar("SELECT COUNT(1) FROM `{$table}` WHERE {$whereSql}", $args);
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = max(0, ($page - 1) * $perPage);

    $columns = ['_ID', 'contrato', 'inmueble', 'id_inmueble', 'direccion', 'propietario', 'arrendatario', 'correo_propietario', 'correo_arrendatario', 'celular_propietario', 'celular_arrendatario', 'valor_canon', 'valor_administracion', 'inicio_contrato', 'fin_contrato', 'fecha_incremento_canon', 'porcentaje_incremento_canon', 'id_carta_aumento_canon', 'carta_aumento_canon', 'fecha_incremento_admin', 'porcentaje_incremento_admin', 'id_carta_aumento_admin', 'carta_aumento_admin', 'sucursal', 'id_sucursal'];
    $select = [];
    foreach ($columns as $column) {
      if ($this->schema->columnExists($table, $column)) {
        $select[] = "`{$column}`";
      }
    }
    $select = $select !== [] ? $select : ['`_ID`'];
    $rows = $this->db->getResults(
      "SELECT " . implode(', ', $select) . " FROM `{$table}` WHERE {$whereSql} ORDER BY `_ID` DESC LIMIT ? OFFSET ?",
      array_merge($args, [$perPage, $offset])
    );
    if (in_array($scope, ['canon', 'administracion'], true)) {
      $rows = $this->hydrateLetterUrls($rows, $scope);
    }

    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'total_pages' => $totalPages];
  }

  /** @param array<string,mixed> $filters @return array{rows:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int} */
  private function letterRows(array $filters, string $type): array
  {
    $table = $this->db->table('jet_cct_cartas_aumento');
    if (!$this->schema->tableExists($table)) {
      return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 20, 'total_pages' => 1];
    }

    $page = max(1, (int) ($filters['page'] ?? 1));
    $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 20)));
    $where = [];
    $args = [];
    $join = '';
    $contractTable = $this->db->table('jet_cct_contratos_arrendamiento');
    $canJoinContract = $this->schema->columnExists($table, 'id_contrato')
      && $this->schema->tableExists($contractTable)
      && $this->schema->columnExists($contractTable, '_ID');

    if ($canJoinContract) {
      $join = " LEFT JOIN `{$contractTable}` c ON CAST(c.`_ID` AS CHAR) = TRIM(COALESCE(l.`id_contrato`, ''))";
    }

    if ($this->schema->columnExists($table, 'tipo_carta')) {
      if ($type === 'canon') {
        $where[] = "LOWER(TRIM(COALESCE(l.`tipo_carta`, ''))) = ?";
        $args[] = 'aumento de canon';
      } else {
        $where[] = "LOWER(TRIM(COALESCE(l.`tipo_carta`, ''))) IN (?, ?)";
        $args[] = 'aumento de administracion';
        $args[] = 'aumento de administración';
      }
    }

    foreach ([
      'contrato' => ['contrato'],
      'inmueble' => ['inmueble', 'id_inmueble'],
      'propietario' => ['propietario', 'id_propietario'],
      'arrendatario' => ['arrendatario', 'id_arrendatario'],
    ] as $key => $columns) {
      $value = trim((string) ($filters[$key] ?? ''));
      if ($value === '') {
        continue;
      }
      $parts = [];
      foreach ($columns as $column) {
        if ($this->schema->columnExists($table, $column)) {
          $parts[] = "COALESCE(l.`{$column}`, '') LIKE ?";
          $args[] = '%' . $this->db->escapeLike($value) . '%';
        }
        if ($canJoinContract && $this->schema->columnExists($contractTable, $column)) {
          $parts[] = "COALESCE(c.`{$column}`, '') LIKE ?";
          $args[] = '%' . $this->db->escapeLike($value) . '%';
        }
      }
      if ($parts !== []) {
        $where[] = '(' . implode(' OR ', $parts) . ')';
      }
    }

    $dateColumn = $this->schema->columnExists($table, 'fecha')
      ? 'fecha'
      : ($this->schema->columnExists($table, 'cct_created') ? 'cct_created' : '');
    foreach ($type === 'canon' ? ['canon_from' => '>=', 'canon_to' => '<='] : ['admin_from' => '>=', 'admin_to' => '<='] as $key => $op) {
      $ts = $this->parseDate((string) ($filters[$key] ?? ''));
      if ($ts <= 0 || $dateColumn === '') {
        continue;
      }
      if ($dateColumn === 'fecha') {
        $where[] = "CAST(COALESCE(l.`fecha`, 0) AS UNSIGNED) {$op} ?";
        $args[] = $ts;
      } else {
        $where[] = "DATE(l.`cct_created`) {$op} ?";
        $args[] = date('Y-m-d', $ts);
      }
    }

    $month = max(0, min(12, (int) ($filters['month'] ?? 0)));
    if ($month > 0 && $canJoinContract && $this->schema->columnExists($contractTable, 'fin_contrato')) {
      $where[] = "MONTH(FROM_UNIXTIME(CAST(COALESCE(c.`fin_contrato`, 0) AS UNSIGNED))) = ?";
      $args[] = $month;
    }

    $whereSql = $where !== [] ? implode(' AND ', $where) : '1=1';
    $total = (int) $this->db->getVar("SELECT COUNT(1) FROM `{$table}` l{$join} WHERE {$whereSql}", $args);
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = max(0, ($page - 1) * $perPage);
    $order = $this->schema->columnExists($table, 'fecha')
      ? "CAST(COALESCE(l.`fecha`, 0) AS UNSIGNED) DESC, l.`_ID` DESC"
      : ($this->schema->columnExists($table, 'cct_created') ? "l.`cct_created` DESC, l.`_ID` DESC" : "l.`_ID` DESC");

    $letters = $this->db->getResults(
      "SELECT l.* FROM `{$table}` l{$join} WHERE {$whereSql} ORDER BY {$order} LIMIT ? OFFSET ?",
      array_merge($args, [$perPage, $offset])
    );
    $rows = [];
    $deliveries = (new RentIncreaseDeliveries($this->db))->forLetters(array_column($letters, '_ID'), $type);
    foreach ($letters as $letter) {
      $contract = null;
      $contractId = (int) ($letter['id_contrato'] ?? 0);
      if ($contractId > 0) {
        $contract = $this->contractById($contractId);
      }
      $rows[] = $this->letterRowForTable((array) $letter, $contract, $type)
        + ['_deliveries' => RentIncreaseDeliveries::summary($deliveries[(int) ($letter['_ID'] ?? 0)] ?? [], (array) $letter), '_creador' => trim((string) ($letter['creador'] ?? ''))];
    }

    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'total_pages' => $totalPages];
  }

  /** @param array<string,mixed> $letter @param array<string,mixed>|null $contract @return array<string,mixed> */
  private function letterRowForTable(array $letter, ?array $contract, string $type): array
  {
    $contract = $contract ?? [];
    $letterId = (int) ($letter['_ID'] ?? 0);
    $url = $this->normalizeStoredFileUrl((string) ($letter['carta_pdf'] ?? ''));
    $date = $letter['fecha'] ?? ($letter['cct_created'] ?? null);
    $row = [
      '_ID' => $contract['_ID'] ?? ($letter['id_contrato'] ?? $letterId),
      'contrato' => $this->firstNonEmpty([$letter['contrato'] ?? '', $contract['contrato'] ?? '', $letter['id_contrato'] ?? '', $letterId]),
      'inmueble' => $this->firstNonEmpty([$letter['inmueble'] ?? '', $contract['inmueble'] ?? '', $letter['id_inmueble'] ?? '', $contract['id_inmueble'] ?? '']),
      'id_inmueble' => $this->firstNonEmpty([$letter['id_inmueble'] ?? '', $contract['id_inmueble'] ?? '', $letter['inmueble'] ?? '', $contract['inmueble'] ?? '']),
      'direccion' => $this->firstNonEmpty([$letter['direccion'] ?? '', $contract['direccion'] ?? '']),
      'propietario' => $this->firstNonEmpty([$letter['propietario'] ?? '', $contract['propietario'] ?? '']),
      'arrendatario' => $this->firstNonEmpty([$letter['arrendatario'] ?? '', $contract['arrendatario'] ?? '']),
      'valor_canon' => $this->firstNonEmpty([$letter['canon'] ?? '', $letter['valor_canon'] ?? '', $contract['valor_canon'] ?? '']),
      'valor_administracion' => $this->firstNonEmpty([$letter['administracion'] ?? '', $letter['valor_administracion'] ?? '', $contract['valor_administracion'] ?? '']),
      'inicio_contrato' => $contract['inicio_contrato'] ?? '',
      'fin_contrato' => $contract['fin_contrato'] ?? '',
      'id_carta_aumento_canon' => '',
      'carta_aumento_canon' => '',
      'fecha_incremento_canon' => null,
      'id_carta_aumento_admin' => '',
      'carta_aumento_admin' => '',
      'fecha_incremento_admin' => null,
    ];

    if ($type === 'canon') {
      $row['id_carta_aumento_canon'] = $letterId;
      $row['carta_aumento_canon'] = $url;
      $row['fecha_incremento_canon'] = $date;
    } else {
      $row['id_carta_aumento_admin'] = $letterId;
      $row['carta_aumento_admin'] = $url;
      $row['fecha_incremento_admin'] = $date;
    }
    return $row;
  }

  /** @param array<int,array<string,mixed>> $rows @return array<int,array<string,mixed>> */
  private function hydrateLetterUrls(array $rows, string $scope): array
  {
    $idField = $scope === 'canon' ? 'id_carta_aumento_canon' : 'id_carta_aumento_admin';
    $urlField = $scope === 'canon' ? 'carta_aumento_canon' : 'carta_aumento_admin';
    foreach ($rows as &$row) {
      $letterId = (int) ($row[$idField] ?? 0);
      $fromLetter = $letterId > 0 ? $this->letterPdfUrl($letterId) : '';
      $fromContract = $this->normalizeStoredFileUrl((string) ($row[$urlField] ?? ''));
      $row[$urlField] = $fromLetter !== '' ? $fromLetter : $fromContract;
    }
    unset($row);
    return $rows;
  }

  private function letterPdfUrl(int $letterId): string
  {
    $table = $this->db->table('jet_cct_cartas_aumento');
    if ($letterId <= 0 || !$this->schema->tableExists($table) || !$this->schema->columnExists($table, 'carta_pdf')) {
      return '';
    }
    $url = (string) $this->db->getVar("SELECT `carta_pdf` FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$letterId]);
    return $this->normalizeStoredFileUrl($url);
  }

  private function normalizeStoredFileUrl(string $url): string
  {
    $url = trim(html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
    if ($url === '') {
      return '';
    }
    $uploadUrl = $this->publicUploadUrlFromStoredPath($url);
    if ($uploadUrl !== '') {
      return $uploadUrl;
    }
    $query = [];
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    $rawQuery = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
    if ($rawQuery !== '') {
      parse_str($rawQuery, $query);
    } elseif (str_starts_with($url, 'file.php?')) {
      parse_str(substr($url, strlen('file.php?')), $query);
      $path = '/file.php';
    }
    $name = basename((string) ($query['n'] ?? ''));
    $signature = trim((string) ($query['s'] ?? ''));
    if ($name !== '' && $signature !== '' && (str_ends_with(strtolower($path), '/file.php') || str_starts_with($url, 'file.php?'))) {
      return rtrim((string) SCM_BASE_URL, '/') . '/file.php?n=' . rawurlencode($name) . '&s=' . rawurlencode($signature);
    }
    return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
  }

  private function publicUploadUrlFromStoredPath(string $value): string
  {
    $path = str_replace('\\', '/', trim($value));
    if ($path === '' || preg_match('#^https?://#i', $path) === 1) {
      return '';
    }
    $domain = '';
    if (preg_match('#/domains/([^/]+)/public_html/(wp-content/uploads/.+)$#i', $path, $matches) === 1) {
      $domain = trim((string) $matches[1]);
      $relative = (string) $matches[2];
    } else {
      $pos = stripos($path, '/wp-content/uploads/');
      if ($pos === false) {
        return '';
      }
      $relative = ltrim(substr($path, $pos), '/');
    }
    $origin = $domain !== '' ? 'https://' . $domain : $this->appOrigin();
    return rtrim($origin, '/') . '/' . $this->encodeUrlPath($relative);
  }

  private function appOrigin(): string
  {
    $base = defined('SCM_BASE_URL') ? (string) SCM_BASE_URL : 'https://sucasainmobiliaria.com.co';
    $parts = parse_url($base);
    $scheme = (string) ($parts['scheme'] ?? 'https');
    $host = (string) ($parts['host'] ?? 'sucasainmobiliaria.com.co');
    return $scheme . '://' . $host;
  }

  private function encodeUrlPath(string $path): string
  {
    $segments = array_map(static function (string $segment): string {
      return rawurlencode(rawurldecode($segment));
    }, explode('/', ltrim($path, '/')));
    return implode('/', $segments);
  }

  /** @return array<string,mixed>|null */
  private function contractById(int $id): ?array
  {
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    return $this->schema->tableExists($table) ? $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$id]) : null;
  }

  /** @param array<string,mixed> $contract @param array<string,mixed> $input @return array<string,mixed> */
  private function context(array $contract, array $input, string $type, int $fechaTs, float $amount): array
  {
    $branch = $this->branch((string) ($contract['id_sucursal'] ?? $contract['sucursal'] ?? ''));
    $employee = $this->currentEmployee();
    $contractualCoordinator = $this->contractualCoordinator();
    $legalRepresentative = $this->generalManagerRepresentative();
    $ctx = array_merge($contract, [
      'canon_anterior' => $this->money((string) ($contract['valor_canon'] ?? '0')),
      'administracion_anterior' => $this->money((string) ($contract['valor_administracion'] ?? '0')),
      'fecha_ts' => $fechaTs,
      'fecha' => date('Y-m-d', $fechaTs),
      'tipo_carta' => $type === 'canon' ? 'Aumento de canon' : 'Aumento de administracion',
      'id_empleado' => (string) ($employee['id_empleado'] ?? Auth::employeeId() ?: Auth::userId()),
      'creador' => (string) ($employee['nombre'] ?? Auth::user()),
      'contractual' => $this->firstNonEmpty([$contractualCoordinator['nombre'] ?? '', $branch['nombre_contractual'] ?? '', $branch['nombre'] ?? '', 'Coordinador Contractual, Mantenimiento y Servicios Públicos']),
      'cargo_contractual' => $this->firstNonEmpty([$contractualCoordinator['cargo'] ?? '', 'Coordinador Contractual, Mantenimiento y Servicios Públicos']),
      'correo_contractual' => $this->firstNonEmpty([$contractualCoordinator['correo'] ?? '', $branch['correo_contractual'] ?? '', $branch['correo'] ?? '']),
      'celular_contractual' => $this->firstNonEmpty([$contractualCoordinator['celular'] ?? '', $branch['celular_contractual'] ?? '', $branch['telefono'] ?? '']),
      'representante_legal' => $this->firstNonEmpty([$legalRepresentative['nombre'] ?? '', $branch['representante_legal'] ?? '', 'Representante legal']),
      'correo_representante_legal' => $this->firstNonEmpty([$legalRepresentative['correo'] ?? '', $branch['correo_legal'] ?? '', $branch['correo_representante_legal'] ?? '']),
      'celular_representante_legal' => $this->firstNonEmpty([$legalRepresentative['celular'] ?? '', $branch['celular_legal'] ?? '', $branch['celular_representante_legal'] ?? '']),
      'cargo_representante_legal' => $this->firstNonEmpty([$legalRepresentative['cargo'] ?? '', 'Gerente General']),
      'firma_representante_legal' => (string) ($legalRepresentative['firma'] ?? ''),
      'firma_representante_legal_path' => (string) ($legalRepresentative['firma_path'] ?? ''),
      'ciudad' => trim((string) ($input['ciudad'] ?? $branch['ciudad'] ?? 'Cartagena de Indias')),
      'incremento' => trim((string) ($input['incremento'] ?? '')),
      'canon' => $type === 'canon' ? $amount : $this->money((string) ($contract['valor_canon'] ?? '0')),
      'canon_letras' => $this->moneyToSpanish($type === 'canon' ? $amount : $this->money((string) ($contract['valor_canon'] ?? '0'))),
      'administracion' => $type === 'administracion' ? $amount : $this->money((string) ($contract['valor_administracion'] ?? '0')),
      'administracion_letras' => $this->moneyToSpanish($type === 'administracion' ? $amount : $this->money((string) ($contract['valor_administracion'] ?? '0'))),
      'vigencia_ts' => $this->parseDate((string) ($input['vigencia_aumento'] ?? $input['fecha'] ?? '')) ?: $fechaTs,
      'texto_retroactivos' => $this->retroactiveText($input),
    ]);
    return $ctx;
  }

  /** @param array<string,mixed> $context @param array<string,string> $document */
  private function insertLetter(string $type, array $context, array $document): int
  {
    $table = $this->db->table('jet_cct_cartas_aumento');
    if (!$this->schema->tableExists($table)) {
      throw new \RuntimeException('No existe la tabla de cartas de aumento.');
    }
    $payload = [
      'cct_status' => 'publish',
      'cct_author_id' => (string) ($context['id_empleado'] ?? ''),
      'cct_created' => date('Y-m-d H:i:s'),
      'cct_modified' => date('Y-m-d H:i:s'),
      'fecha' => (int) ($context['fecha_ts'] ?? time()),
      'id_empleado' => (string) ($context['id_empleado'] ?? ''),
      'contractual' => (string) ($context['contractual'] ?? ''),
      'celular_contractual' => (string) ($context['celular_contractual'] ?? ''),
      'correo_contractual' => (string) ($context['correo_contractual'] ?? ''),
      'representante_legal' => (string) ($context['representante_legal'] ?? ''),
      'representante_legal_celular' => (string) ($context['celular_representante_legal'] ?? ''),
      'representante_legal_correo' => (string) ($context['correo_representante_legal'] ?? ''),
      'representante_legal_cargo' => (string) ($context['cargo_representante_legal'] ?? ''),
      'representante_legal_firma' => (string) ($context['firma_representante_legal'] ?? ''),
      'arrendatario' => (string) ($context['arrendatario'] ?? ''),
      'arrendatario_correo' => (string) ($context['correo_arrendatario'] ?? ''),
      'arrendatario_celular' => (string) ($context['celular_arrendatario'] ?? ''),
      'propietario' => (string) ($context['propietario'] ?? ''),
      'propietario_correo' => (string) ($context['correo_propietario'] ?? ''),
      'propietario_celular' => (string) ($context['celular_propietario'] ?? ''),
      'creador' => (string) ($context['creador'] ?? ''),
      'contrato' => (string) ($context['contrato'] ?? ''),
      'inmueble' => (string) ($context['inmueble'] ?? ''),
      'direccion' => (string) ($context['direccion'] ?? ''),
      'incremento' => (string) ($context['incremento'] ?? ''),
      'canon' => (string) ($context['canon'] ?? ''),
      'canon_letras' => (string) ($context['canon_letras'] ?? ''),
      'canon_anterior' => (string) ($context['canon_anterior'] ?? ''),
      'administracion' => (string) ($context['administracion'] ?? ''),
      'administracion_anterior' => (string) ($context['administracion_anterior'] ?? ''),
      'administracion__letras' => (string) ($context['administracion_letras'] ?? ''),
      'vigencia_administracion' => (int) ($context['vigencia_ts'] ?? 0),
      'texto_retroactivos' => (string) ($context['texto_retroactivos'] ?? ''),
      'carta_pdf' => (string) ($document['url'] ?? ''),
      'id_contrato' => (string) ($context['_ID'] ?? ''),
      'id_inmueble' => (string) ($context['id_inmueble'] ?? ''),
      'id_inmueble_data' => (string) ($context['id_inmueble_data'] ?? ''),
      'sucursal' => (string) ($context['id_sucursal'] ?? $context['sucursal'] ?? ''),
      'tipo_carta' => $type === 'canon' ? 'Aumento de canon' : 'Aumento de administracion',
    ];
    $payload = $this->schema->filterTableData($table, $payload);
    if ($payload === []) {
      throw new \RuntimeException('No hay campos compatibles para guardar la carta de aumento.');
    }
    $this->db->insert($table, $payload);
    return (int) $this->db->lastInsertId();
  }

  /**
   * Enlaza la carta al contrato. `valor_canon` y `valor_administracion` no se tocan: son los valores
   * oficiales que se auditan contra SIMI; el valor anterior y el nuevo quedan en la carta y en los historiales.
   * @param array<string,mixed> $context
   */
  private function updateContract(int $contractId, string $type, int $fechaTs, int $letterId, string $url, array $context): void
  {
    $data = $type === 'canon'
      ? ['id_carta_aumento_canon' => $letterId, 'carta_aumento_canon' => $url, 'fecha_incremento_canon' => $fechaTs, 'porcentaje_incremento_canon' => (string) ($context['incremento'] ?? '')]
      : ['id_carta_aumento_admin' => $letterId, 'carta_aumento_admin' => $url, 'fecha_incremento_admin' => $fechaTs, 'porcentaje_incremento_admin' => (string) ($context['incremento'] ?? '')];
    $data['cct_modified'] = date('Y-m-d H:i:s');
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $data = $this->schema->filterTableData($table, $data);
    if ($data !== []) {
      $this->db->update($table, $data, ['_ID' => $contractId]);
    }
  }

  /** @param array<string,mixed> $context */
  private function insertPropertyHistory(string $type, array $context): void
  {
    $table = $this->db->table('jet_cct_historial_del_inmueble');
    if (!$this->schema->tableExists($table)) {
      return;
    }
    $payload = [
      'cct_status' => 'publish',
      'cct_author_id' => (string) ($context['id_empleado'] ?? ''),
      'id_inmueble' => (string) ($context['id_inmueble'] ?? ''),
      'id_inmueble_data' => (string) ($context['id_inmueble_data'] ?? ''),
      'id_empleado' => (string) ($context['id_empleado'] ?? ''),
      'nombre_empleado' => (string) ($context['creador'] ?? ''),
      'funcionario' => (string) ($context['contractual'] ?? ''),
      'fecha' => (int) ($context['fecha_ts'] ?? time()),
      'tipo_reporte' => $type === 'canon' ? 'Aumento de canon' : 'Aumento de administracion',
      'observacion' => $this->historyObservation($type, $context),
    ];
    $payload = $this->schema->filterTableData($table, $payload);
    if ($payload !== []) {
      $this->db->insert($table, $payload);
    }
  }

  /** @param array<string,mixed> $context */
  private function insertContractHistory(string $type, array $context): void
  {
    $table = $this->db->table('jet_cct_historial_contrato_arrendamiento');
    if (!$this->schema->tableExists($table)) {
      return;
    }
    $now = date('Y-m-d H:i:s');
    $payload = $this->schema->filterTableData($table, [
      'cct_status' => 'publish',
      'cct_author_id' => (string) ($context['id_empleado'] ?? ''),
      'cct_created' => $now,
      'cct_modified' => $now,
      'id_empleado' => (string) ($context['id_empleado'] ?? ''),
      'funcionario' => (string) ($context['creador'] ?? ''),
      'id_contrato' => (string) ($context['_ID'] ?? ''),
      'contrato' => (string) ($context['contrato'] ?? ''),
      'inmueble' => (string) ($context['inmueble'] ?? ''),
      'id_inmueble' => (string) ($context['id_inmueble'] ?? ''),
      'id_inmueble_data' => (string) ($context['id_inmueble_data'] ?? ''),
      'fecha' => (int) ($context['fecha_ts'] ?? time()),
      'tipo_reporte' => $type === 'canon' ? 'Aumento de canon' : 'Aumento de administracion',
      'observacion' => $this->historyObservation($type, $context),
    ]);
    if ($payload !== []) {
      $this->db->insert($table, $payload);
    }
  }

  /** Ej.: "Carta de aumento de canon: $1.200.000 → $1.261.200 (5,1 %), vigente desde 01/11/2026." @param array<string,mixed> $context */
  private function historyObservation(string $type, array $context): string
  {
    $label = $type === 'canon' ? 'canon' : 'administración';
    $previous = (float) ($context[$type === 'canon' ? 'canon_anterior' : 'administracion_anterior'] ?? 0);
    $next = (float) ($context[$type === 'canon' ? 'canon' : 'administracion'] ?? 0);
    $money = static fn(float $value): string => '$' . number_format($value, 0, ',', '.');
    $text = 'Carta de aumento de ' . $label . ': ' . ($previous > 0 ? $money($previous) . ' → ' : 'nuevo valor ') . $money($next);
    $percent = trim((string) ($context['incremento'] ?? ''));
    if ($percent !== '') {
      $text .= ' (' . rtrim($percent, '% ') . ' %)';
    }
    $vigencia = (int) ($context['vigencia_ts'] ?? 0);
    if ($type === 'administracion' && $vigencia > 0) {
      $text .= ', vigente desde ' . date('d/m/Y', $vigencia);
    }
    $retroactive = trim((string) ($context['texto_retroactivos'] ?? ''));
    return $text . '.' . ($retroactive !== '' ? ' ' . $retroactive : '');
  }

  /** @param array<string,mixed> $context @param array<string,string> $document @return array{email:int,whatsapp:int,internal:int} */
  private function queueNotifications(string $type, array $context, int $letterId, array $document): array
  {
    $subject = $type === 'canon'
      ? 'Notificación de aumento de canon del contrato #' . (string) ($context['contrato'] ?? '')
      : 'Notificación de aumento de la cuota de administración del contrato #' . (string) ($context['contrato'] ?? '');
    $letterUrl = (string) ($document['url'] ?? '');
    $attachments = [[
      'path' => (string) ($document['path'] ?? ''),
      'name' => (string) ($document['attachment_name'] ?? 'carta-aumento.pdf'),
    ]];
    $emailQueue = new EmailQueue($this->db);
    $emailQueued = 0;
    $internalAction = $type === 'canon' ? 'carta_aumento_canon' : 'carta_aumento_administracion';
    $copies = $this->staffCopies($internalAction);
    $internalQueued = 0;
    $emailRecipients = [
      ['email' => (string) ($context['correo_arrendatario'] ?? ''), 'name' => (string) ($context['arrendatario'] ?? ''), 'role' => 'arrendatario'],
      ['email' => (string) ($context['correo_propietario'] ?? ''), 'name' => (string) ($context['propietario'] ?? ''), 'role' => 'propietario'],
    ];
    foreach (InternalEmailCopies::recipients($emailRecipients,$copies) as $recipient) {
      if (!filter_var(trim($recipient['email']), FILTER_VALIDATE_EMAIL)) {
        continue;
      }
      $html = EmailTemplate::render($subject, $this->emailBody($type, $context, $recipient['name'], $recipient['role']), [
        'buttons' => [['url' => $letterUrl, 'label' => 'Ver carta de aumento']],
      ]);
      // La copia interna va en un solo correo: la carta es la misma para arrendatario y propietario.
      $cc = $internalQueued > 0 ? [] : $copies;
      $sent = $emailQueue->enqueue($recipient['email'], $subject, $html, [
        'source_module' => 'cartas_aumento_arrendamiento',
        'internal_action'=>$internalAction, 'internal_cc'=>$cc,
        'destination_name' => $recipient['name'],
        'dedupe_key' => 'carta_aumento_' . $type . '_' . $letterId,
        'payload' => ['attachments' => $attachments, 'reply_to' => (string) ($context['correo_contractual'] ?? '')],
        'meta' => ['letter_id' => $letterId, 'contract_id' => (int) ($context['_ID'] ?? 0), 'recipient_role' => $recipient['role'], 'letter_url' => $letterUrl],
      ]);
      $emailQueued += $sent;
      if ($sent > 0) $internalQueued = max($internalQueued, count($cc));
    }

    $whatsappQueued = 0;
    $sms = new SmsQueue($this->db);
    foreach ([
      ['phone' => (string) ($context['celular_arrendatario'] ?? ''), 'name' => (string) ($context['arrendatario'] ?? 'Arrendatario'), 'role' => 'arrendatario'],
      ['phone' => (string) ($context['celular_propietario'] ?? ''), 'name' => (string) ($context['propietario'] ?? 'Propietario'), 'role' => 'propietario'],
    ] as $recipient) {
      $message = $this->whatsappMessage($type, $context, $letterUrl);
      $ok = $sms->enqueue($recipient['phone'], $recipient['name'], $message, [
        'source_module' => 'cartas_aumento_arrendamiento',
        'dedupe_key' => 'carta_aumento_whatsapp_' . $type . '_' . $letterId,
        'template_name' => 'scm_carta_aumento_arrendamiento_v1',
        'template_language' => 'es_CO',
        'template_components' => [
          [
            'type' => 'header',
            'parameters' => [[
              'type' => 'document',
              'document' => [
                'link' => $letterUrl,
                'filename' => (string) ($document['attachment_name'] ?? 'carta-aumento.pdf'),
              ],
            ]],
          ],
          [
            'type' => 'body',
            'parameters' => [
              ['type' => 'text', 'text' => $this->waText($recipient['name'])],
              ['type' => 'text', 'text' => $this->waText($type === 'canon' ? 'canon de arrendamiento' : 'cuota de administración')],
              ['type' => 'text', 'text' => $this->waText((string) ($context['contrato'] ?? '-'))],
              ['type' => 'text', 'text' => $this->waText((string) ($context['id_inmueble'] ?? $context['inmueble'] ?? '-'))],
              ['type' => 'text', 'text' => $this->waText((string) ($context['direccion'] ?? '-'))],
              ['type' => 'text', 'text' => $this->waText($this->signatureLine($context))],
            ],
          ],
        ],
        'letter_id' => $letterId,
        'recipient_role' => $recipient['role'],
        'contract_id' => (int) ($context['_ID'] ?? 0),
        'letter_url' => $letterUrl,
        'document_url' => $letterUrl,
        'document_filename' => (string) ($document['attachment_name'] ?? 'carta-aumento.pdf'),
      ]);
      $whatsappQueued += $ok ? 1 : 0;
    }

    return ['email' => $emailQueued, 'whatsapp' => $whatsappQueued, 'internal' => $internalQueued];
  }

  /** Funcionarios con copia: los marcados en Notificaciones internas y quien genera la carta, cada uno una sola vez. @return list<string> */
  private function staffCopies(string $action): array
  {
    $contacts = InternalNotificationRecipients::contactsForAction($this->db, $action);
    $userId = (int) Auth::userId();
    $creator = $userId > 0
      ? array_values(array_filter(FuncionarioOptions::panelFuncionarios($this->db, $this->schema, 'primary', []), static fn(array $person): bool => (int) ($person['id'] ?? 0) === $userId))
      : [];
    return self::copyEmails($contacts, $creator[0] ?? null);
  }

  /** Se compara por funcionario y por correo: estar marcado y ser quien la hace no duplica la copia. @param array<int,array<string,mixed>> $contacts @param array<string,mixed>|null $creator @return list<string> */
  private static function copyEmails(array $contacts, ?array $creator): array
  {
    if ($creator !== null && !in_array((string) ($creator['id'] ?? ''), array_map(static fn(array $person): string => (string) ($person['id'] ?? ''), $contacts), true)) $contacts[] = $creator;
    return InternalEmailCopies::emails(array_column($contacts, 'email'));
  }

  private function emailBody(string $type, array $context, string $name, string $role): string
  {
    $name = trim($name) !== '' ? $name : 'Usuario';
    $kind = $type === 'canon' ? 'canon de arrendamiento' : 'cuota de administración';
    $contract = (string) ($context['contrato'] ?? '');
    $property = (string) ($context['id_inmueble'] ?? $context['inmueble'] ?? '');
    $address = (string) ($context['direccion'] ?? '');
    $text = $role === 'propietario'
      ? 'Le informamos que el ajuste fue registrado y notificado al arrendatario.'
      : 'Nos permitimos informarle que se registró el aumento correspondiente.';
    return '<p style="margin:0 0 16px;font-weight:600;">Apreciado(a) ' . EmailTemplate::e($name) . ':</p>'
      . '<p style="margin:0 0 14px;line-height:1.65;">' . EmailTemplate::e($text) . ' Contrato <b>#' . EmailTemplate::e($contract) . '</b>, inmueble <b>#' . EmailTemplate::e($property) . '</b>, ubicado en <b>' . EmailTemplate::e($address) . '</b>.</p>'
      . '<p style="margin:0 0 14px;line-height:1.65;">La carta de aumento de ' . EmailTemplate::e($kind) . ' está disponible para consulta y se adjunta al correo cuando el transportador compartido lo soporte.</p>'
      . '<p style="margin:0;line-height:1.65;">Cordialmente: <b>' . EmailTemplate::e($this->signatureLine($context)) . '</b>.</p>';
  }

  /** @param array<string,mixed> $context */
  private function whatsappMessage(string $type, array $context, string $letterUrl): string
  {
    $kind = $type === 'canon' ? 'canon de arrendamiento' : 'cuota de administración';
    return 'Se registró la carta de aumento de ' . $kind . ' del contrato #' . (string) ($context['contrato'] ?? '') . ', inmueble #' . (string) ($context['id_inmueble'] ?? $context['inmueble'] ?? '') . ', dirección ' . (string) ($context['direccion'] ?? '') . '. Consulte la carta aquí: ' . $letterUrl;
  }

  /** @param array<string,mixed> $context */
  private function signatureLine(array $context): string
  {
    $name = trim((string) ($context['contractual'] ?? 'Coordinador Contractual'));
    $cargo = trim((string) ($context['cargo_contractual'] ?? 'Coordinador Contractual, Mantenimiento y Servicios Públicos'));
    $phone = trim((string) ($context['celular_contractual'] ?? ''));
    return implode(' - ', array_filter([$name, $cargo, $phone !== '' ? 'Cel. ' . $phone : ''], static fn(string $part): bool => $part !== ''));
  }

  private function waText(string $text): string
  {
    $text = preg_replace('/[\r\n\t]+/u', ' | ', html_entity_decode($text, ENT_QUOTES, 'UTF-8')) ?? $text;
    $text = preg_replace('/ {2,}/u', ' ', $text) ?? $text;
    return mb_substr(trim($text, " \t\n\r\0\x0B|"), 0, 1024, 'UTF-8');
  }

  /** @return array<string,mixed> */
  private function branch(string $id): array
  {
    $table = $this->db->table('jet_cct_sucursales');
    if ($id === '' || !$this->schema->tableExists($table)) {
      return [];
    }
    $where = [];
    $args = [];
    foreach (['_ID', 'id_sucursal'] as $column) {
      if ($this->schema->columnExists($table, $column)) {
        $where[] = "CAST(`{$column}` AS CHAR) = ?";
        $args[] = $id;
      }
    }
    return $where !== [] ? ($this->db->getRow("SELECT * FROM `{$table}` WHERE (" . implode(' OR ', $where) . ") LIMIT 1", $args) ?: []) : [];
  }

  /** @return array<string,mixed> */
  private function currentEmployee(): array
  {
    $table = $this->db->table('jet_cct_funcionarios');
    $userId = (int) Auth::userId();
    $employeeId = Auth::employeeId();
    if ($userId <= 0 || !$this->schema->tableExists($table)) {
      return ['id_empleado' => $employeeId !== '' ? $employeeId : (string) $userId, 'nombre' => Auth::user()];
    }
    return $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$userId]) ?: ['id_empleado' => $employeeId !== '' ? $employeeId : (string) $userId, 'nombre' => Auth::user()];
  }

  /** @return array{nombre:string,correo:string,celular:string,cargo:string,firma:string,firma_path:string}|array{} */
  private function contractualCoordinator(): array
  {
    return $this->employeeByCargo(
      ["LOWER(TRIM(COALESCE(c.`nombre_cargo`, ''))) LIKE '%contractual%'"],
      "CASE WHEN LOWER(TRIM(COALESCE(c.`nombre_cargo`, ''))) LIKE '%coordinador%' OR LOWER(TRIM(COALESCE(c.`nombre_cargo`, ''))) LIKE '%cordinador%' THEN 0 ELSE 1 END, f.`_ID` ASC"
    );
  }

  /** @return array{nombre:string,correo:string,celular:string,cargo:string,firma:string,firma_path:string}|array{} */
  private function generalManagerRepresentative(): array
  {
    return $this->employeeByCargo([
      "(LOWER(TRIM(COALESCE(c.`nombre_cargo`, ''))) LIKE '%gerente%' OR LOWER(TRIM(COALESCE(c.`nombre_cargo`, ''))) LIKE '%gerencia%')",
      "LOWER(TRIM(COALESCE(c.`nombre_cargo`, ''))) LIKE '%general%'",
    ], 'f.`_ID` ASC');
  }

  /**
   * @param string[] $cargoWhere
   * @return array{nombre:string,correo:string,celular:string,cargo:string,firma:string,firma_path:string}|array{}
   */
  private function employeeByCargo(array $cargoWhere, string $orderBy): array
  {
    $table = $this->db->table('jet_cct_funcionarios');
    $cargoTable = $this->db->table('jet_cct_cargos');
    if (!$this->schema->tableExists($table)) {
      return [];
    }
    $nameColumn = $this->schema->detectFirstExistingColumn($table, ['nombre', 'empleado', 'nombre_empleado', 'nombre_funcionario']);
    $emailColumn = $this->schema->detectFirstExistingColumn($table, ['correo', 'correo_dian', 'email']);
    $phoneColumn = $this->schema->detectFirstExistingColumn($table, ['celular', 'telefono', 'phone']);
    $signatureColumn = $this->schema->detectFirstExistingColumn($table, [
      'firma',
      'firma_imagen',
      'imagen_firma',
      'firma_digital',
      'firma_representante_legal',
      'firma_funcionario',
      'imagen_firma_funcionario',
    ]);
    $cargoColumn = $this->schema->columnExists($table, 'id_cargo') ? 'id_cargo' : '';
    $activeColumn = $this->schema->detectFirstExistingColumn($table, ['activo', 'cct_status']);
    $hasCargoNames = $cargoColumn !== ''
      && $this->schema->tableExists($cargoTable)
      && $this->schema->columnExists($cargoTable, '_ID')
      && $this->schema->columnExists($cargoTable, 'nombre_cargo');
    if (!$hasCargoNames) {
      return [];
    }

    $select = [
      $nameColumn !== '' ? "TRIM(COALESCE(f.`{$nameColumn}`, '')) AS nombre" : "'' AS nombre",
      $emailColumn !== '' ? "TRIM(COALESCE(f.`{$emailColumn}`, '')) AS correo" : "'' AS correo",
      $phoneColumn !== '' ? "TRIM(COALESCE(f.`{$phoneColumn}`, '')) AS celular" : "'' AS celular",
      $signatureColumn !== '' ? "TRIM(COALESCE(f.`{$signatureColumn}`, '')) AS firma" : "'' AS firma",
      "TRIM(COALESCE(c.`nombre_cargo`, '')) AS cargo",
    ];
    $where = array_values(array_filter(array_map('trim', $cargoWhere)));
    if ($where === []) {
      return [];
    }
    if ($activeColumn !== '') {
      if ($activeColumn === 'cct_status') {
        $where[] = "LOWER(TRIM(COALESCE(f.`{$activeColumn}`, 'publish'))) IN ('publish', 'published', 'si', 'sí', '1', 'true', 'activo', 'active')";
      } else {
        $where[] = "LOWER(TRIM(COALESCE(f.`{$activeColumn}`, 'si'))) IN ('si', 'sí', '1', 'true', 'activo', 'active', 'publish', 'published')";
      }
    }
    $row = $this->db->getRow(
      'SELECT ' . implode(', ', $select)
        . " FROM `{$table}` f"
        . " INNER JOIN `{$cargoTable}` c ON TRIM(COALESCE(f.`{$cargoColumn}`, '')) = CAST(c.`_ID` AS CHAR)"
        . ' WHERE ' . implode(' AND ', $where)
        . ' ORDER BY ' . $orderBy . ' LIMIT 1'
    );
    if (!is_array($row) || trim((string) ($row['nombre'] ?? '')) === '') {
      return [];
    }
    $signature = trim((string) ($row['firma'] ?? ''));
    return [
      'nombre' => trim((string) ($row['nombre'] ?? '')),
      'correo' => trim((string) ($row['correo'] ?? '')),
      'celular' => trim((string) ($row['celular'] ?? '')),
      'cargo' => trim((string) ($row['cargo'] ?? 'Gerente General')),
      'firma' => $signature,
      'firma_path' => $this->localFilePath($signature),
    ];
  }

  private function localFilePath(string $value): string
  {
    $value = trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
    if ($value === '') {
      return '';
    }
    if (is_file($value)) {
      return $value;
    }
    $urlPath = trim((string) (parse_url($value, PHP_URL_PATH) ?? ''));
    if ($urlPath !== '') {
      foreach ($this->wordpressUploadPathCandidates($urlPath) as $candidate) {
        if (is_file($candidate)) {
          return $candidate;
        }
      }
    }
    $query = [];
    $urlQuery = (string) (parse_url($value, PHP_URL_QUERY) ?? '');
    if ($urlQuery !== '') {
      parse_str($urlQuery, $query);
      $name = basename((string) ($query['n'] ?? ''));
      if ($name !== '') {
        $path = StoredFileService::fromRuntime()->pathFor($name);
        if (is_string($path) && $path !== '') {
          return $path;
        }
      }
    }
    $basename = basename((string) (parse_url($value, PHP_URL_PATH) ?? $value));
    if ($basename !== '') {
      $path = StoredFileService::fromRuntime()->pathFor($basename);
      if (is_string($path) && $path !== '') {
        return $path;
      }
      $uploadPath = rtrim((string) SCM_UPLOAD_PATH, '/\\') . '/' . $basename;
      if (is_file($uploadPath)) {
        return $uploadPath;
      }
    }
    return '';
  }

  /** @return string[] */
  private function wordpressUploadPathCandidates(string $urlPath): array
  {
    $path = '/' . ltrim(str_replace('\\', '/', $urlPath), '/');
    $pos = stripos($path, '/wp-content/uploads/');
    if ($pos === false) {
      return [];
    }
    $relative = ltrim(substr($path, $pos), '/');
    $uploadRelative = ltrim(substr($path, $pos + strlen('/wp-content/uploads/')), '/');
    $roots = array_values(array_unique(array_filter([
      dirname((string) SCM_ROOT),
      dirname((string) SCM_ROOT, 2),
      (string) SCM_ROOT,
      trim((string) getenv('SCM_WORDPRESS_ROOT')),
      trim((string) getenv('WP_ROOT')),
    ])));
    $candidates = [];
    foreach ($roots as $root) {
      $root = rtrim($root, '/\\');
      $candidates[] = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
      $candidates[] = $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $uploadRelative);
    }
    return array_values(array_unique($candidates));
  }

  private function sanitizeType(string $type): string
  {
    $type = strtolower(trim($type));
    if (!in_array($type, ['canon', 'administracion'], true)) {
      throw new \InvalidArgumentException('Tipo de carta no valido.');
    }
    return $type;
  }

  private function parseDate(string $value): int
  {
    $value = trim($value);
    if ($value === '') {
      return 0;
    }
    if (ctype_digit($value)) {
      return (int) $value;
    }
    $ts = strtotime($value);
    return $ts === false ? 0 : (int) $ts;
  }

  private function money(string $value): float
  {
    $value = preg_replace('/[^\d,.\-]/', '', trim($value)) ?? '';
    if ($value === '') {
      return 0.0;
    }
    if (strpos($value, ',') !== false && strpos($value, '.') !== false) {
      $value = str_replace('.', '', $value);
      $value = str_replace(',', '.', $value);
    } elseif (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $value) === 1) {
      $value = str_replace('.', '', $value);
    } elseif (strpos($value, ',') !== false) {
      $value = str_replace(',', '.', $value);
    }
    return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
  }

  private function retroactiveText(array $input): string
  {
    $has = strtolower(trim((string) ($input['tiene_retroactivos'] ?? '')));
    if (!in_array($has, ['si', 'sí', '1', 'yes'], true)) {
      return '';
    }
    $value = $this->money((string) ($input['retroactivo_administracion'] ?? ''));
    $from = $this->parseDate((string) ($input['mes_inicio'] ?? ''));
    $to = $this->parseDate((string) ($input['mes_final'] ?? ''));
    $parts = ['Adicionalmente, se registra retroactivo de administración por $' . number_format($value, 0, ',', '.')];
    if ($from > 0 || $to > 0) {
      $parts[] = 'correspondiente al periodo ' . ($from > 0 ? date('d/m/Y', $from) : '-') . ' a ' . ($to > 0 ? date('d/m/Y', $to) : '-');
    }
    return implode(' ', $parts) . '.';
  }

  private function moneyToSpanish(float $amount): string
  {
    $value = (int) round($amount);
    if ($value <= 0) {
      return 'CERO PESOS';
    }
    $unit = $value === 1 ? 'PESO' : 'PESOS';
    return $this->apocopateOne($this->numberToSpanish($value)) . ' ' . $unit;
  }

  private function numberToSpanish(int $value): string
  {
    if ($value <= 0) {
      return 'CERO';
    }
    if ($value < 1000) {
      return $this->underThousandToSpanish($value);
    }

    $parts = [];
    $billions = intdiv($value, 1000000000);
    $value %= 1000000000;
    if ($billions > 0) {
      $parts[] = $billions === 1 ? 'MIL MILLONES' : $this->apocopateOne($this->numberToSpanish($billions)) . ' MIL MILLONES';
    }

    $millions = intdiv($value, 1000000);
    $value %= 1000000;
    if ($millions > 0) {
      $parts[] = $millions === 1 ? 'UN MILLÓN' : $this->apocopateOne($this->numberToSpanish($millions)) . ' MILLONES';
    }

    $thousands = intdiv($value, 1000);
    $value %= 1000;
    if ($thousands > 0) {
      $parts[] = $thousands === 1 ? 'MIL' : $this->apocopateOne($this->underThousandToSpanish($thousands)) . ' MIL';
    }

    if ($value > 0) {
      $parts[] = $this->underThousandToSpanish($value);
    }

    return implode(' ', $parts);
  }

  private function underThousandToSpanish(int $value): string
  {
    $units = [
      0 => '',
      1 => 'UNO',
      2 => 'DOS',
      3 => 'TRES',
      4 => 'CUATRO',
      5 => 'CINCO',
      6 => 'SEIS',
      7 => 'SIETE',
      8 => 'OCHO',
      9 => 'NUEVE',
      10 => 'DIEZ',
      11 => 'ONCE',
      12 => 'DOCE',
      13 => 'TRECE',
      14 => 'CATORCE',
      15 => 'QUINCE',
      16 => 'DIECISÉIS',
      17 => 'DIECISIETE',
      18 => 'DIECIOCHO',
      19 => 'DIECINUEVE',
      20 => 'VEINTE',
      21 => 'VEINTIUNO',
      22 => 'VEINTIDÓS',
      23 => 'VEINTITRÉS',
      24 => 'VEINTICUATRO',
      25 => 'VEINTICINCO',
      26 => 'VEINTISÉIS',
      27 => 'VEINTISIETE',
      28 => 'VEINTIOCHO',
      29 => 'VEINTINUEVE',
    ];
    if ($value < 30) {
      return $units[$value];
    }

    $hundreds = [
      1 => 'CIENTO',
      2 => 'DOSCIENTOS',
      3 => 'TRESCIENTOS',
      4 => 'CUATROCIENTOS',
      5 => 'QUINIENTOS',
      6 => 'SEISCIENTOS',
      7 => 'SETECIENTOS',
      8 => 'OCHOCIENTOS',
      9 => 'NOVECIENTOS',
    ];
    if ($value === 100) {
      return 'CIEN';
    }
    if ($value >= 100) {
      $hundred = intdiv($value, 100);
      $rest = $value % 100;
      return trim($hundreds[$hundred] . ($rest > 0 ? ' ' . $this->underThousandToSpanish($rest) : ''));
    }

    $tens = [
      3 => 'TREINTA',
      4 => 'CUARENTA',
      5 => 'CINCUENTA',
      6 => 'SESENTA',
      7 => 'SETENTA',
      8 => 'OCHENTA',
      9 => 'NOVENTA',
    ];
    $ten = intdiv($value, 10);
    $unit = $value % 10;
    return $tens[$ten] . ($unit > 0 ? ' Y ' . $units[$unit] : '');
  }

  private function apocopateOne(string $text): string
  {
    $text = trim($text);
    $text = preg_replace('/VEINTIUNO$/u', 'VEINTIÚN', $text) ?? $text;
    $text = preg_replace('/ Y UNO$/u', ' Y UN', $text) ?? $text;
    $text = preg_replace('/ UNO$/u', ' UN', $text) ?? $text;
    return $text === 'UNO' ? 'UN' : $text;
  }

  /** @param array<int,mixed> $values */
  private function firstNonEmpty(array $values): string
  {
    foreach ($values as $value) {
      $value = trim((string) $value);
      if ($value !== '') {
        return $value;
      }
    }
    return '';
  }
}
