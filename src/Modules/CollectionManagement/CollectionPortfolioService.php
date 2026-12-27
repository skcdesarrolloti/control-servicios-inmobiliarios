<?php

declare(strict_types=1);

namespace SCM\Modules\CollectionManagement;

use SCM\Core\Auth;
use SCM\Core\Database;
use SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService;
use SCM\Modules\CanonInsuranceAudit\SpreadsheetReader;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SchemaInspector;
use SCM\Support\SmsQueue;

final class CollectionPortfolioService
{
  private const IMPORT_VERSION = 'auxiliar-1380-v2';
  private const MONEY_TOLERANCE = 0.005;
  private const MAX_AUXILIARY_ROWS = 50000;

  private Database $db;
  private SpreadsheetReader $reader;
  private SchemaInspector $schema;

  public function __construct(Database $db, ?SpreadsheetReader $reader = null)
  {
    $this->db = $db;
    $this->reader = $reader ?? new SpreadsheetReader();
    $this->schema = new SchemaInspector($db);
  }

  public function migrateSchema(): void
  {
    $this->ensureSchema();
  }

  /** @param array<string,mixed> $file @return array<string,mixed> */
  public function import(array $file): array
  {
    $this->ensureSchema();
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
      throw new \RuntimeException($this->uploadErrorMessage($error));
    }
    $path = (string) ($file['tmp_name'] ?? '');
    $name = basename(trim((string) ($file['name'] ?? 'auxiliar-1380.xls')));
    $size = (int) ($file['size'] ?? 0);
    $maxBytes = defined('SCM_UPLOAD_MAX_BYTES') ? (int) SCM_UPLOAD_MAX_BYTES : 10485760;
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($path === '' || !is_readable($path) || $size <= 0 || $size > $maxBytes) {
      throw new \RuntimeException('El archivo está vacío, no se puede leer o supera el límite permitido.');
    }
    if (!in_array($extension, ['xls', 'xlsx'], true)) {
      throw new \RuntimeException('Formato no soportado. Sube el auxiliar 1380 en .xls o .xlsx.');
    }

    $fileHash = hash_file('sha256', $path);
    if (!is_string($fileHash)) {
      throw new \RuntimeException('No se pudo verificar el archivo subido.');
    }
    $sourceHash = hash('sha256', self::IMPORT_VERSION . '|' . $fileHash);
    $existing = (int) ($this->db->getVar(
      "SELECT `id` FROM `{$this->importsTable()}` WHERE `source_hash` = ? LIMIT 1",
      [$sourceHash]
    ) ?? 0);
    if ($existing > 0) {
      return ['duplicate' => true, 'import_id' => $existing] + $this->dashboard();
    }

    // El auxiliar 1380 completo supera el límite general de hojas de cálculo.
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');
    $rows = $this->reader->read($path, $name, self::MAX_AUXILIARY_ROWS);
    $parsed = $this->parseAuxiliary($rows);
    $accounts = (array) ($parsed['accounts'] ?? []);
    if ($accounts === []) {
      throw new \RuntimeException('No se encontraron cuentas con inmueble, NIT y saldo en el auxiliar.');
    }

    $contracts = $this->activeContracts();
    $now = date('Y-m-d H:i:s');
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $this->db->insert($this->importsTable(), [
        'source_filename' => mb_substr($name, 0, 255, 'UTF-8'),
        'source_hash' => $sourceHash,
        'source_date' => trim((string) ($parsed['source_date'] ?? '')) ?: null,
        'total_rows' => count($rows),
        'total_accounts' => count($accounts),
        'active_contracts' => count($contracts),
        'matched_contracts' => 0,
        'debtors' => 0,
        'current_accounts' => 0,
        'unmatched_contracts' => 0,
        'unmatched_accounts' => 0,
        'total_balance' => 0,
        'uploaded_by_id' => Auth::userId(),
        'uploaded_by_name' => mb_substr(Auth::user(), 0, 190, 'UTF-8'),
        'uploaded_at' => $now,
      ]);
      $importId = (int) $this->db->lastInsertId();
      $this->db->pdo()->exec("UPDATE `{$this->portfolioTable()}` SET `is_current` = 0");

      $accountsByProperty = [];
      foreach ($accounts as $key => $account) {
        $property = (string) ($account['property_code'] ?? '');
        if ($property !== '') {
          $accountsByProperty[$property][$key] = $account;
        }
      }

      // Reserva primero los cruces exactos. De este modo, el cruce auxiliar
      // por inmueble no puede tomar una cuenta que corresponde a otro
      // contrato activo por inmueble + documento.
      $reservedExactAccounts = [];
      foreach ($contracts as $contract) {
        $document = $this->digits($contract['documento_arrendatario'] ?? '');
        foreach ($this->contractPropertyCandidates($contract) as $property) {
          $candidateKey = $property . '|' . $document;
          if ($document !== '' && isset($accounts[$candidateKey])) {
            $reservedExactAccounts[$candidateKey] = true;
            break;
          }
        }
      }

      $usedAccounts = [];
      $stats = [
        'matched_contracts' => 0,
        'debtors' => 0,
        'current_accounts' => 0,
        'unmatched_contracts' => 0,
        'unmatched_accounts' => 0,
        'total_balance' => 0.0,
      ];

      foreach ($contracts as $contract) {
        $contractId = (int) ($contract['_ID'] ?? 0);
        if ($contractId <= 0) {
          continue;
        }
        $document = $this->digits($contract['documento_arrendatario'] ?? '');
        $propertyCandidates = $this->contractPropertyCandidates($contract);
        $accountKey = '';
        $matchStatus = 'sin_archivo';
        foreach ($propertyCandidates as $property) {
          $candidateKey = $property . '|' . $document;
          if ($document !== '' && isset($accounts[$candidateKey]) && !isset($usedAccounts[$candidateKey])) {
            $accountKey = $candidateKey;
            $matchStatus = 'exacto';
            break;
          }
        }
        if ($accountKey === '') {
          foreach ($propertyCandidates as $property) {
            $propertyAccounts = $accountsByProperty[$property] ?? [];
            if (count($propertyAccounts) === 1) {
              $fallbackKey = (string) array_key_first($propertyAccounts);
              if (isset($usedAccounts[$fallbackKey]) || isset($reservedExactAccounts[$fallbackKey])) {
                continue;
              }
              $accountKey = $fallbackKey;
              $matchStatus = 'solo_inmueble';
              break;
            }
          }
        }

        $account = $accountKey !== '' ? (array) ($accounts[$accountKey] ?? []) : [];
        if ($accountKey !== '') {
          $usedAccounts[$accountKey] = true;
          $stats['matched_contracts']++;
        } else {
          $stats['unmatched_contracts']++;
        }
        $balance = $account !== [] ? (float) ($account['balance'] ?? 0.0) : null;
        $status = $balance === null
          ? 'sin_dato'
          : ($balance > self::MONEY_TOLERANCE
            ? 'deuda'
            : ($balance < -self::MONEY_TOLERANCE ? 'saldo_favor' : 'al_dia'));
        if ($status === 'deuda') {
          $stats['debtors']++;
          $stats['total_balance'] += (float) $balance;
        } elseif (in_array($status, ['al_dia', 'saldo_favor'], true)) {
          $stats['current_accounts']++;
        }

        $this->upsertPortfolio('contract:' . $contractId, [
          'last_import_id' => $importId,
          'contract_id' => $contractId,
          'contract_number' => trim((string) ($contract['contrato'] ?? $contract['contrato_arrendamiento'] ?? $contractId)),
          'property_code' => trim((string) ($account['property_code'] ?? ($propertyCandidates[0] ?? ''))),
          'tenant_id' => (int) preg_replace('/\D+/', '', (string) ($contract['id_arrendatario'] ?? '0')),
          'tenant_document' => $document !== '' ? $document : (string) ($account['tenant_document'] ?? ''),
          'tenant_name' => trim((string) ($contract['arrendatario'] ?? '')),
          'tenant_email' => trim((string) ($contract['correo_arrendatario'] ?? '')),
          'tenant_phone' => trim((string) ($contract['celular_arrendatario'] ?? '')),
          'landlord_id' => (int) preg_replace('/\D+/', '', (string) ($contract['id_propietario'] ?? '0')),
          'landlord_name' => trim((string) ($contract['propietario'] ?? '')),
          'landlord_email' => trim((string) ($contract['correo_propietario'] ?? '')),
          'landlord_phone' => trim((string) ($contract['celular_propietario'] ?? '')),
          'property_address' => trim((string) ($contract['direccion'] ?? '')),
          'balance' => $balance,
          'status' => $status,
          'match_status' => $matchStatus,
          'source_detail' => (string) ($account['source_detail'] ?? ''),
          'source_date' => trim((string) ($account['last_date'] ?? ($parsed['source_date'] ?? ''))) ?: null,
          'is_current' => 1,
          'last_imported_at' => $now,
        ], $importId);
      }

      foreach ($accounts as $accountKey => $account) {
        if (isset($usedAccounts[$accountKey])) {
          continue;
        }
        $stats['unmatched_accounts']++;
        $balance = (float) ($account['balance'] ?? 0.0);
        $status = abs($balance) > self::MONEY_TOLERANCE ? 'sin_contrato' : 'sin_contrato';
        $this->upsertPortfolio('source:' . hash('sha256', $accountKey), [
          'last_import_id' => $importId,
          'contract_id' => null,
          'contract_number' => '',
          'property_code' => (string) ($account['property_code'] ?? ''),
          'tenant_id' => null,
          'tenant_document' => (string) ($account['tenant_document'] ?? ''),
          'tenant_name' => '',
          'tenant_email' => '',
          'tenant_phone' => '',
          'landlord_id' => null,
          'landlord_name' => '',
          'landlord_email' => '',
          'landlord_phone' => '',
          'property_address' => '',
          'balance' => $balance,
          'status' => $status,
          'match_status' => 'sin_contrato',
          'source_detail' => (string) ($account['source_detail'] ?? ''),
          'source_date' => trim((string) ($account['last_date'] ?? ($parsed['source_date'] ?? ''))) ?: null,
          'is_current' => 1,
          'last_imported_at' => $now,
        ], $importId);
      }

      $this->db->update($this->importsTable(), [
        'matched_contracts' => $stats['matched_contracts'],
        'debtors' => $stats['debtors'],
        'current_accounts' => $stats['current_accounts'],
        'unmatched_contracts' => $stats['unmatched_contracts'],
        'unmatched_accounts' => $stats['unmatched_accounts'],
        'total_balance' => round($stats['total_balance'], 2),
      ], ['id' => $importId]);
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }

    return ['duplicate' => false, 'import_id' => $importId] + $this->dashboard();
  }

  /** @param array<string,mixed> $filters @return array<string,mixed> */
  public function dashboard(array $filters = []): array
  {
    $this->ensureSchema();
    $latest = $this->db->getRow("SELECT * FROM `{$this->importsTable()}` ORDER BY `id` DESC LIMIT 1");
    $status = trim((string) ($filters['status'] ?? ''));
    $stage = trim((string) ($filters['stage'] ?? ''));
    $movement = trim((string) ($filters['movement'] ?? ''));
    $search = trim((string) ($filters['search'] ?? ''));
    if (!in_array($status, ['', 'deuda', 'al_dia', 'saldo_favor', 'sin_dato', 'sin_contrato'], true)) {
      $status = '';
    }
    if (!in_array($stage, ['', 'normal', 'prejuridico', 'siniestro'], true)) {
      $stage = '';
    }
    if (!in_array($movement, ['', 'paid_latest'], true)) {
      $movement = '';
    }
    $where = ['`is_current` = 1'];
    $args = [];
    if ($status !== '') {
      $where[] = '`status` = ?';
      $args[] = $status;
    }
    if ($stage !== '') {
      $where[] = '`collection_stage` = ?';
      $args[] = $stage;
    }
    if ($movement === 'paid_latest') {
      $latestImportId = is_array($latest) ? (int) ($latest['id'] ?? 0) : 0;
      if ($latestImportId > 0) {
        $where[] = '`id` IN (SELECT `portfolio_id` FROM `' . $this->eventsTable() . '` WHERE `import_id` = ? AND `event_type` = ?)';
        $args[] = $latestImportId;
        $args[] = 'payment_received';
      } else {
        $where[] = '1 = 0';
      }
    }
    if ($search !== '') {
      $like = '%' . $this->db->escapeLike($search) . '%';
      $where[] = '(`tenant_name` LIKE ? OR `tenant_document` LIKE ? OR `contract_number` LIKE ? OR `property_code` LIKE ? OR `property_address` LIKE ?)';
      array_push($args, $like, $like, $like, $like, $like);
    }
    $whereSql = implode(' AND ', $where);
    $all = !empty($filters['all']);
    $page = max(1, (int) ($filters['page'] ?? 1));
    $perPage = $all
      ? max(1, min(500, (int) ($filters['limit'] ?? $filters['per_page'] ?? 500)))
      : max(20, min(100, (int) ($filters['per_page'] ?? 40)));
    $total = (int) ($this->db->getVar("SELECT COUNT(*) FROM `{$this->portfolioTable()}` WHERE {$whereSql}", $args) ?? 0);
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = $all ? 1 : min($page, $totalPages);
    $offset = ($page - 1) * $perPage;
    $rows = $this->db->getResults(
      "SELECT * FROM `{$this->portfolioTable()}` WHERE {$whereSql}
        ORDER BY CASE `status` WHEN 'deuda' THEN 0 WHEN 'sin_contrato' THEN 1 WHEN 'sin_dato' THEN 2 WHEN 'saldo_favor' THEN 3 ELSE 4 END,
          ABS(COALESCE(`balance`, 0)) DESC, `tenant_name` ASC, `id` ASC
        LIMIT {$perPage} OFFSET {$offset}",
      $args
    );

    $summary = [
      'total' => 0,
      'debtors' => 0,
      'current' => 0,
      'credits' => 0,
      'without_data' => 0,
      'unmatched' => 0,
      'prejuridical' => 0,
      'claims' => 0,
      'paid' => 0,
      'balance' => 0.0,
    ];
    $summaryRows = $this->db->getResults(
      "SELECT `status`, `collection_stage`, COUNT(*) AS total, SUM(COALESCE(`balance`, 0)) AS balance
         FROM `{$this->portfolioTable()}` WHERE `is_current` = 1 GROUP BY `status`, `collection_stage`"
    );
    foreach ($summaryRows as $row) {
      $count = (int) ($row['total'] ?? 0);
      $rowStatus = (string) ($row['status'] ?? '');
      $rowStage = (string) ($row['collection_stage'] ?? 'normal');
      $summary['total'] += $count;
      if ($rowStatus === 'deuda') {
        $summary['debtors'] += $count;
        $summary['balance'] += (float) ($row['balance'] ?? 0);
      } elseif ($rowStatus === 'al_dia') {
        $summary['current'] += $count;
      } elseif ($rowStatus === 'saldo_favor') {
        $summary['credits'] += $count;
      } elseif ($rowStatus === 'sin_dato') {
        $summary['without_data'] += $count;
      } elseif ($rowStatus === 'sin_contrato') {
        $summary['unmatched'] += $count;
      }
      if ($rowStage === 'prejuridico') {
        $summary['prejuridical'] += $count;
      } elseif ($rowStage === 'siniestro') {
        $summary['claims'] += $count;
      }
    }
    if (is_array($latest)) {
      $summary['paid'] = (int) ($this->db->getVar(
        "SELECT COUNT(*) FROM `{$this->eventsTable()}` WHERE `import_id` = ? AND `event_type` = 'payment_received'",
        [(int) ($latest['id'] ?? 0)]
      ) ?? 0);
    }

    return [
      'latest_import' => $latest,
      'summary' => $summary,
      'rows' => $rows,
      'filters' => ['status' => $status, 'stage' => $stage, 'movement' => $movement, 'search' => $search],
      'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages],
    ];
  }

  /** @return array<string,array<string,mixed>> */
  public function reportDrilldowns(int $limit = 700): array
  {
    $this->ensureSchema();
    $limit = max(50, min(1000, $limit));
    $latest = $this->db->getRow("SELECT * FROM `{$this->importsTable()}` ORDER BY `id` DESC LIMIT 1");
    $latestImportId = is_array($latest) ? (int) ($latest['id'] ?? 0) : 0;

    $groups = [
      'cartera_pendiente' => [
        'title' => 'Cartera pendiente',
        'subtitle' => 'Contratos con saldo positivo en el último auxiliar.',
        'rows' => $this->reportRows(['`status` = ?'], ['deuda'], $limit),
      ],
      'no_al_dia' => [
        'title' => 'Contratos no al día',
        'subtitle' => 'Saldo positivo pendiente.',
        'rows' => $this->reportRows(['`status` = ?'], ['deuda'], $limit),
      ],
      'al_dia' => [
        'title' => 'Contratos al día',
        'subtitle' => 'Saldo exacto en cero.',
        'rows' => $this->reportRows(['`status` = ?'], ['al_dia'], $limit),
      ],
      'saldo_favor' => [
        'title' => 'Saldo a favor',
        'subtitle' => 'Contratos con saldo negativo en la 1380.',
        'rows' => $this->reportRows(['`status` = ?'], ['saldo_favor'], $limit),
      ],
      'sin_cruce' => [
        'title' => 'Sin cruce',
        'subtitle' => 'Registros que requieren verificación contra contratos o datos 1380.',
        'rows' => $this->reportRows(['`status` IN (?, ?)'], ['sin_dato', 'sin_contrato'], $limit),
      ],
      'aviso_prejuridico' => [
        'title' => 'Aviso prejurídico',
        'subtitle' => 'Contratos con carta prejurídica enviada desde gestión de cobro.',
        'rows' => $this->reportRows(
          ['(`last_action_type` = ? OR `id` IN (SELECT `portfolio_id` FROM `' . $this->eventsTable() . '` WHERE `event_type` = ?))'],
          ['carta_prejuridico_enviada', 'letter_sent_prejuridico'],
          $limit
        ),
      ],
      'aviso_siniestro' => [
        'title' => 'Aviso siniestro',
        'subtitle' => 'Contratos con aviso preventivo de siniestro enviado o registrado.',
        'rows' => $this->reportRows(
          ['(`last_action_type` = ? OR `id` IN (SELECT `portfolio_id` FROM `' . $this->eventsTable() . '` WHERE `event_type` = ?))'],
          ['siniestro_notificado', 'siniestro_notificado'],
          $limit
        ),
      ],
      'cuentas_cruzadas' => [
        'title' => 'Cuentas cruzadas',
        'subtitle' => 'Registros identificados con estado de saldo válido.',
        'rows' => $this->reportRows(['`status` IN (?, ?, ?)'], ['deuda', 'al_dia', 'saldo_favor'], $limit),
      ],
      'al_dia_o_favor' => [
        'title' => 'Al día o a favor',
        'subtitle' => 'Contratos sin deuda según la última foto de cartera.',
        'rows' => $this->reportRows(['`status` IN (?, ?)'], ['al_dia', 'saldo_favor'], $limit),
      ],
      'etapa_normal' => [
        'title' => 'Cobro normal',
        'subtitle' => 'Contratos con deuda que siguen en etapa normal.',
        'rows' => $this->reportRows(['`status` = ?', '`collection_stage` = ?'], ['deuda', 'normal'], $limit),
      ],
      'etapa_prejuridico' => [
        'title' => 'Prejurídico',
        'subtitle' => 'Contratos clasificados en etapa prejurídica.',
        'rows' => $this->reportRows(['`collection_stage` = ?'], ['prejuridico'], $limit),
      ],
      'etapa_siniestro' => [
        'title' => 'Siniestrados',
        'subtitle' => 'Contratos marcados como siniestro.',
        'rows' => $this->reportRows(['`collection_stage` = ?'], ['siniestro'], $limit),
      ],
      'pagaron_ultimo_cargue' => [
        'title' => 'Pagaron en el último cargue',
        'subtitle' => 'Contratos que dejaron de tener saldo positivo frente al cargue anterior.',
        'rows' => $latestImportId > 0 ? $this->reportRows(
          ['`id` IN (SELECT `portfolio_id` FROM `' . $this->eventsTable() . '` WHERE `import_id` = ? AND `event_type` = ?)'],
          [$latestImportId, 'payment_received'],
          $limit
        ) : [],
      ],
    ];

    foreach ($groups as $key => $group) {
      $groups[$key]['count'] = count((array) ($group['rows'] ?? []));
      $groups[$key]['truncated'] = false;
    }

    return $groups;
  }

  /**
   * @param string[] $where
   * @param array<int,mixed> $args
   * @return array<int,array<string,mixed>>
   */
  private function reportRows(array $where, array $args, int $limit): array
  {
    array_unshift($where, '`is_current` = 1');
    $whereSql = implode(' AND ', $where);
    return $this->db->getResults(
      "SELECT `id`, `contract_id`, `tenant_id`, `tenant_name`, `tenant_document`, `tenant_email`, `tenant_phone`,
          `contract_number`, `property_code`, `property_address`, `landlord_name`, `balance`, `previous_balance`,
          `status`, `collection_stage`, `last_action_type`, `last_action_at`, `source_date`, `updated_at`
        FROM `{$this->portfolioTable()}`
        WHERE {$whereSql}
        ORDER BY CASE `status` WHEN 'deuda' THEN 0 WHEN 'sin_contrato' THEN 1 WHEN 'sin_dato' THEN 2 WHEN 'saldo_favor' THEN 3 ELSE 4 END,
          ABS(COALESCE(`balance`, 0)) DESC, `tenant_name` ASC, `id` ASC
        LIMIT {$limit}",
      $args
    );
  }

  /** @param array<string,mixed> $filters @return array<string,mixed> */
  public function contractsDashboard(array $filters = []): array
  {
    $this->ensureSchema();
    $contracts = $this->activeContracts();
    $contractIds = array_values(array_filter(array_map(static fn(array $row): int => (int) ($row['_ID'] ?? 0), $contracts), static fn(int $id): bool => $id > 0));
    $portfolioByContract = [];
    foreach (array_chunk($contractIds, 500) as $chunk) {
      $placeholders = implode(',', array_fill(0, count($chunk), '?'));
      $rows = $this->db->getResults(
        "SELECT * FROM `{$this->portfolioTable()}` WHERE `is_current` = 1 AND `contract_id` IN ({$placeholders}) ORDER BY `id` DESC",
        $chunk
      );
      foreach ($rows as $row) {
        $contractId = (int) ($row['contract_id'] ?? 0);
        if ($contractId > 0 && !isset($portfolioByContract[$contractId])) {
          $portfolioByContract[$contractId] = $row;
        }
      }
    }

    $status = trim((string) ($filters['status'] ?? ''));
    $stage = trim((string) ($filters['stage'] ?? ''));
    $search = trim((string) ($filters['search'] ?? ''));
    if (!in_array($status, ['', 'deuda', 'al_dia', 'saldo_favor', 'sin_dato'], true)) {
      $status = '';
    }
    if (!in_array($stage, ['', 'normal', 'prejuridico', 'siniestro'], true)) {
      $stage = '';
    }
    $listToken = $this->contractListToken((string) ($filters['list'] ?? ''));
    $listInfo = null;
    $listContracts = null;
    if ($listToken !== '') {
      $stored = $this->loadContractList($listToken);
      if ($stored === null) {
        $listInfo = ['token' => $listToken, 'expired' => true];
        $listContracts = [];
      } else {
        $listContracts = array_fill_keys(array_map('intval', (array) ($stored['contract_ids'] ?? [])), true);
        $listInfo = ['token' => $listToken, 'expired' => false] + array_diff_key($stored, ['contract_ids' => true]);
      }
    }

    $rows = [];
    foreach ($contracts as $contract) {
      $contractId = (int) ($contract['_ID'] ?? 0);
      if ($contractId <= 0) {
        continue;
      }
      if ($listContracts !== null && !isset($listContracts[$contractId])) {
        continue;
      }
      $portfolio = is_array($portfolioByContract[$contractId] ?? null) ? $portfolioByContract[$contractId] : [];
      $contractNumber = trim((string) ($contract['contrato'] ?? $contract['contrato_arrendamiento'] ?? $contractId));
      $propertyCandidates = $this->contractPropertyCandidates($contract);
      $rowStatus = $portfolio !== [] ? (string) ($portfolio['status'] ?? 'sin_dato') : 'sin_dato';
      $rowStage = $portfolio !== []
        ? (string) ($portfolio['collection_stage'] ?? 'normal')
        : (strtolower(trim((string) ($contract['esta_sinestrado'] ?? ''))) === 'si' ? 'siniestro' : 'normal');

      $row = [
        'id' => (int) ($portfolio['id'] ?? 0),
        'contract_id' => $contractId,
        'contract_number' => $contractNumber !== '' ? $contractNumber : (string) $contractId,
        'property_code' => trim((string) ($portfolio['property_code'] ?? ($propertyCandidates[0] ?? ''))),
        'property_address' => trim((string) ($portfolio['property_address'] ?? ($contract['direccion'] ?? ''))),
        'tenant_id' => (int) preg_replace('/\D+/', '', (string) ($contract['id_arrendatario'] ?? '0')),
        'tenant_document' => trim((string) ($portfolio['tenant_document'] ?? $this->digits($contract['documento_arrendatario'] ?? ''))),
        'tenant_name' => trim((string) ($portfolio['tenant_name'] ?? ($contract['arrendatario'] ?? ''))),
        'tenant_email' => trim((string) ($portfolio['tenant_email'] ?? ($contract['correo_arrendatario'] ?? ''))),
        'tenant_phone' => trim((string) ($portfolio['tenant_phone'] ?? ($contract['celular_arrendatario'] ?? ''))),
        'landlord_name' => trim((string) ($portfolio['landlord_name'] ?? ($contract['propietario'] ?? ''))),
        'balance' => array_key_exists('balance', $portfolio) ? $portfolio['balance'] : null,
        'previous_balance' => array_key_exists('previous_balance', $portfolio) ? $portfolio['previous_balance'] : null,
        'status' => $rowStatus,
        'match_status' => (string) ($portfolio['match_status'] ?? 'sin_archivo'),
        'collection_stage' => $rowStage,
        'last_action_type' => (string) ($portfolio['last_action_type'] ?? ''),
        'last_action_at' => $portfolio['last_action_at'] ?? null,
      ];

      if ($status !== '' && $rowStatus !== $status) {
        continue;
      }
      if ($stage !== '' && $rowStage !== $stage) {
        continue;
      }
      if ($search !== '') {
        $haystack = mb_strtolower(implode(' ', [
          $row['tenant_name'],
          $row['tenant_document'],
          $row['contract_number'],
          $row['property_code'],
          $row['property_address'],
          $row['tenant_email'],
          $row['tenant_phone'],
          $row['landlord_name'],
        ]), 'UTF-8');
        if (!str_contains($haystack, mb_strtolower($search, 'UTF-8'))) {
          continue;
        }
      }
      $rows[] = $row;
    }

    usort($rows, static function (array $a, array $b): int {
      $stageRank = ['siniestro' => 0, 'prejuridico' => 1, 'normal' => 2];
      $statusRank = ['deuda' => 0, 'sin_dato' => 1, 'saldo_favor' => 2, 'al_dia' => 3];
      $stageCompare = ($stageRank[(string) ($a['collection_stage'] ?? '')] ?? 9) <=> ($stageRank[(string) ($b['collection_stage'] ?? '')] ?? 9);
      if ($stageCompare !== 0) {
        return $stageCompare;
      }
      $statusCompare = ($statusRank[(string) ($a['status'] ?? '')] ?? 9) <=> ($statusRank[(string) ($b['status'] ?? '')] ?? 9);
      if ($statusCompare !== 0) {
        return $statusCompare;
      }
      return strnatcasecmp((string) ($a['tenant_name'] ?? ''), (string) ($b['tenant_name'] ?? ''));
    });

    $all = !empty($filters['all']);
    $page = max(1, (int) ($filters['page'] ?? 1));
    $perPage = $all
      ? max(1, min(500, (int) ($filters['limit'] ?? $filters['per_page'] ?? 500)))
      : max(20, min(100, (int) ($filters['per_page'] ?? 60)));
    $total = count($rows);
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = $all ? 1 : min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    return [
      'rows' => array_slice($rows, $offset, $perPage),
      'filters' => ['status' => $status, 'stage' => $stage, 'search' => $search, 'list' => $listToken],
      'list' => $listInfo,
      'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages],
    ];
  }

  /**
   * Lee un Excel externo (facturación, listados de SIMI, etc.), cruza cada fila
   * por documento y código de inmueble con los contratos activos y guarda el
   * resultado como lista temporal para filtrar y seleccionar en lote.
   *
   * @param array<string,mixed> $file
   * @return array<string,mixed>
   */
  public function buildContractListFromFile(array $file): array
  {
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
      throw new \RuntimeException($this->uploadErrorMessage($error));
    }
    $path = (string) ($file['tmp_name'] ?? '');
    $name = basename(trim((string) ($file['name'] ?? 'listado.xls')));
    $size = (int) ($file['size'] ?? 0);
    $maxBytes = defined('SCM_UPLOAD_MAX_BYTES') ? (int) SCM_UPLOAD_MAX_BYTES : 10485760;
    if ($path === '' || !is_readable($path) || $size <= 0 || $size > $maxBytes) {
      throw new \RuntimeException('El archivo está vacío, no se puede leer o supera el límite permitido.');
    }
    if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['xls', 'xlsx'], true)) {
      throw new \RuntimeException('Formato no soportado. Sube el listado en .xls o .xlsx.');
    }

    $rows = $this->reader->read($path, $name, SpreadsheetReader::MAX_ROWS);
    $entries = $this->parseContractListRows($rows);
    if ($entries === []) {
      throw new \RuntimeException('No se encontraron filas con cédula/NIT o código de inmueble en el archivo.');
    }

    $result = $this->matchContractListEntries($entries, $this->activeContracts());
    $token = bin2hex(random_bytes(8));
    $payload = [
      'file_name' => $name,
      'entries' => count($entries),
      'matched_entries' => (int) $result['matched_entries'],
      'contracts' => count($result['contract_ids']),
      'unmatched' => array_slice($result['unmatched'], 0, 200),
      'unmatched_count' => count($result['unmatched']),
      'created_at' => date('Y-m-d H:i:s'),
      'contract_ids' => $result['contract_ids'],
    ];
    $this->storeContractList($token, $payload);

    return ['token' => $token] + array_diff_key($payload, ['contract_ids' => true]);
  }

  /**
   * @param array<int,array<int,mixed>> $rows
   * @return array<int,array{document:string,property:string,name:string}>
   */
  public function parseContractListRows(array $rows): array
  {
    $columns = null;
    $headerIndex = -1;
    foreach (array_slice($rows, 0, 15, true) as $index => $row) {
      $map = ['document' => -1, 'property' => -1, 'name' => -1, 'voided' => -1];
      foreach (array_values((array) $row) as $position => $cell) {
        $key = $this->headerKey($cell);
        if ($key === '') {
          continue;
        }
        if ($map['document'] < 0 && in_array($key, ['cedula', 'documento', 'nit', 'cc', 'identificacion', 'nitcedula', 'cedulanit', 'documentoarrendatario', 'numerodocumento', 'nodocumento', 'nrodocumento'], true)) {
          $map['document'] = $position;
        } elseif ($map['property'] < 0 && in_array($key, ['noinm', 'inmueble', 'codinmueble', 'codigoinmueble', 'idinmueble', 'nroinmueble', 'numeroinmueble', 'codigo', 'codigosimi', 'inmueblesimi'], true)) {
          $map['property'] = $position;
        } elseif ($map['name'] < 0 && in_array($key, ['nomcedula', 'nombre', 'nombres', 'arrendatario', 'tercero', 'nombretercero', 'cliente', 'razonsocial'], true)) {
          $map['name'] = $position;
        } elseif ($map['voided'] < 0 && in_array($key, ['anulada', 'anulado'], true)) {
          $map['voided'] = $position;
        }
      }
      if ($map['document'] >= 0 || $map['property'] >= 0) {
        $columns = $map;
        $headerIndex = (int) $index;
        break;
      }
    }
    if ($columns === null) {
      throw new \RuntimeException('No se encontró una columna de cédula/NIT ni de inmueble (ej. "Cedula" o "NoInm") en las primeras filas del archivo.');
    }

    $entries = [];
    foreach ($rows as $index => $row) {
      if ((int) $index <= $headerIndex) {
        continue;
      }
      $row = array_values((array) $row);
      if ($columns['voided'] >= 0 && in_array($this->headerKey($row[$columns['voided']] ?? ''), ['true', 'si', '1', 'verdadero'], true)) {
        continue;
      }
      $document = $columns['document'] >= 0 ? $this->digits($row[$columns['document']] ?? '') : '';
      $property = $columns['property'] >= 0 ? $this->digits($row[$columns['property']] ?? '') : '';
      if ($document === '' && $property === '') {
        continue;
      }
      $key = $document . '|' . $property;
      if (isset($entries[$key])) {
        continue;
      }
      $entries[$key] = [
        'document' => $document,
        'property' => $property,
        'name' => $columns['name'] >= 0 ? trim(preg_replace('/\s+/', ' ', (string) ($row[$columns['name']] ?? '')) ?? '') : '',
      ];
    }
    return array_values($entries);
  }

  /**
   * Cruza por documento del arrendatario; si el documento tiene varios
   * contratos usa el inmueble para precisar, y si no aparece el documento
   * recurre al código de inmueble.
   *
   * @param array<int,array{document:string,property:string,name:string}> $entries
   * @param array<int,array<string,mixed>> $contracts
   * @return array{contract_ids:int[],matched_entries:int,unmatched:array<int,array<string,string>>}
   */
  public function matchContractListEntries(array $entries, array $contracts): array
  {
    $byDocument = [];
    $byProperty = [];
    foreach ($contracts as $contract) {
      $contractId = (int) ($contract['_ID'] ?? 0);
      if ($contractId <= 0) {
        continue;
      }
      $rawDocument = trim((string) ($contract['documento_arrendatario'] ?? ''));
      $document = $this->digits($rawDocument);
      if ($document !== '') {
        $byDocument[$document][$contractId] = true;
        // NIT guardado con dígito de verificación (900378212-1).
        if (preg_match('/^\s*[\d.\s]+-\s*\d\s*$/', $rawDocument)) {
          $byDocument[substr($document, 0, -1)][$contractId] = true;
        }
      }
      foreach ($this->contractPropertyCandidates($contract) as $property) {
        $byProperty[$property][$contractId] = true;
      }
    }

    $selected = [];
    $matchedEntries = 0;
    $unmatched = [];
    foreach ($entries as $entry) {
      $documentMatches = $entry['document'] !== '' ? array_keys($byDocument[$entry['document']] ?? []) : [];
      $propertyMatches = $entry['property'] !== '' ? array_keys($byProperty[$entry['property']] ?? []) : [];
      if ($documentMatches !== []) {
        $both = array_values(array_intersect($documentMatches, $propertyMatches));
        $matches = $both !== [] ? $both : $documentMatches;
      } else {
        $matches = $propertyMatches;
      }
      if ($matches === []) {
        $unmatched[] = $entry;
        continue;
      }
      $matchedEntries++;
      foreach ($matches as $contractId) {
        $selected[(int) $contractId] = true;
      }
    }

    return ['contract_ids' => array_keys($selected), 'matched_entries' => $matchedEntries, 'unmatched' => $unmatched];
  }

  private function contractListToken(string $token): string
  {
    $token = strtolower(trim($token));
    return preg_match('/^[a-f0-9]{16}$/', $token) ? $token : '';
  }

  /** @param array<string,mixed> $payload */
  private function storeContractList(string $token, array $payload): void
  {
    $this->ensureContractListSchema();
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json)) {
      throw new \RuntimeException('No se pudo guardar la lista temporal de contratos.');
    }
    $this->db->pdo()
      ->prepare("DELETE FROM `{$this->contractListsTable()}` WHERE `expires_at` < ?")
      ->execute([date('Y-m-d H:i:s')]);
    $this->db->insert($this->contractListsTable(), [
      'token' => $token,
      'payload' => $json,
      'created_by_id' => Auth::userId(),
      'created_at' => date('Y-m-d H:i:s'),
      'expires_at' => date('Y-m-d H:i:s', time() + 12 * 3600),
    ]);
  }

  /** @return array<string,mixed>|null */
  private function loadContractList(string $token): ?array
  {
    $this->ensureContractListSchema();
    $json = $this->db->getVar(
      "SELECT `payload` FROM `{$this->contractListsTable()}` WHERE `token` = ? AND `expires_at` >= ? LIMIT 1",
      [$token, date('Y-m-d H:i:s')]
    );
    $payload = is_string($json) ? json_decode($json, true) : null;
    return is_array($payload) ? $payload : null;
  }

  private function ensureContractListSchema(): void
  {
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->contractListsTable()}` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `token` CHAR(16) NOT NULL,
      `payload` LONGTEXT NOT NULL,
      `created_by_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
      `created_at` DATETIME NOT NULL,
      `expires_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uniq_token` (`token`),
      KEY `idx_expires_at` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  }

  /** @return array<string,mixed> */
  public function item(int $portfolioId): array
  {
    $this->ensureSchema();
    $row = $this->db->getRow("SELECT * FROM `{$this->portfolioTable()}` WHERE `id` = ? LIMIT 1", [$portfolioId]);
    if (!is_array($row)) {
      throw new \RuntimeException('Registro de cartera no encontrado.');
    }
    $row['codeudores'] = $this->codeudoresForItem($row);
    return $row;
  }

  /** @return array<string,mixed> */
  public function timeline(int $portfolioId = 0, int $contractId = 0, string $propertyCode = ''): array
  {
    $this->ensureSchema();
    $propertyCode = $this->digits($propertyCode);
    $item = [];

    if ($portfolioId > 0) {
      $item = $this->item($portfolioId);
      $contractId = (int) ($item['contract_id'] ?? $contractId);
      $propertyCode = $this->digits($item['property_code'] ?? $propertyCode);
    } elseif ($contractId > 0) {
      $current = $this->db->getRow(
        "SELECT * FROM `{$this->portfolioTable()}` WHERE `is_current` = 1 AND `contract_id` = ? ORDER BY `id` DESC LIMIT 1",
        [$contractId]
      );
      if (is_array($current)) {
        $item = $current;
        $portfolioId = (int) ($item['id'] ?? 0);
        $propertyCode = $this->digits($item['property_code'] ?? $propertyCode);
      } else {
        $item = $this->timelineItemFromContract($contractId, $propertyCode);
        $propertyCode = $this->digits($item['property_code'] ?? $propertyCode);
      }
    }

    if ($item === []) {
      throw new \RuntimeException('Selecciona un contrato o registro de cartera válido.');
    }

    $items = [];
    $counts = ['events' => 0, 'managements' => 0, 'property_history' => 0, 'total' => 0];
    $currentDate = (string) (($item['last_action_at'] ?? '') ?: ($item['updated_at'] ?? '') ?: ($item['last_imported_at'] ?? ''));
    if ($currentDate !== '') {
      $items[] = $this->timelineEntry(
        'snapshot',
        'Estado actual de cartera',
        $currentDate,
        'Saldo: ' . $this->timelineMoney($item['balance'] ?? null) . '. Estado: ' . $this->portfolioStatusLabel((string) ($item['status'] ?? 'sin_dato')) . '. Etapa: ' . $this->portfolioStageLabel((string) ($item['collection_stage'] ?? 'normal')) . '.',
        (string) ($item['stage_changed_by'] ?? ''),
        'Foto de cartera',
        '',
        $item['balance'] ?? null,
        $item['previous_balance'] ?? null
      );
    }

    if ($portfolioId > 0) {
      $rows = $this->db->getResults(
        "SELECT `id`, `event_type`, `previous_balance`, `balance`, `notes`, `document_url`, `created_by_name`, `created_at`
           FROM `{$this->eventsTable()}`
          WHERE `portfolio_id` = ?
          ORDER BY `created_at` DESC, `id` DESC
          LIMIT 80",
        [$portfolioId]
      );
      foreach ($rows as $row) {
        $counts['events']++;
        $items[] = $this->timelineEntry(
          'event',
          $this->portfolioEventLabel((string) ($row['event_type'] ?? '')),
          (string) ($row['created_at'] ?? ''),
          (string) ($row['notes'] ?? ''),
          (string) ($row['created_by_name'] ?? ''),
          'Movimiento de cartera',
          (string) ($row['document_url'] ?? ''),
          $row['balance'] ?? null,
          $row['previous_balance'] ?? null
        );
      }
    }

    foreach ($this->timelineManagementRows($contractId) as $row) {
      $counts['managements']++;
      $type = trim((string) ($row['tipo_gestion'] ?? ''));
      $items[] = $this->timelineEntry(
        'management',
        'Gestión registrada' . ($type !== '' ? ' · ' . $this->managementTypeLabel($type) : ''),
        $this->timelineDate($row['fecha_raw'] ?? '', $row['created_at'] ?? ''),
        (string) ($row['observacion'] ?? ''),
        trim((string) (($row['realizado_por'] ?? '') ?: ($row['cargo'] ?? ''))),
        'Gestiones de cobro'
      );
    }

    foreach ($this->timelinePropertyHistoryRows($propertyCode) as $row) {
      $counts['property_history']++;
      $type = trim((string) ($row['tipo_reporte'] ?? ''));
      $items[] = $this->timelineEntry(
        'property',
        'Historial del inmueble' . ($type !== '' ? ' · ' . $type : ''),
        $this->timelineDate($row['fecha_raw'] ?? '', $row['created_at'] ?? ''),
        (string) ($row['observacion'] ?? ''),
        trim((string) (($row['funcionario'] ?? '') ?: ($row['realizado_por'] ?? ''))),
        'Historial del inmueble'
      );
    }

    usort($items, static function (array $a, array $b): int {
      $dateCompare = ((int) ($b['timestamp'] ?? 0)) <=> ((int) ($a['timestamp'] ?? 0));
      return $dateCompare !== 0 ? $dateCompare : strcmp((string) ($b['source'] ?? ''), (string) ($a['source'] ?? ''));
    });
    $items = array_slice($items, 0, 140);
    $counts['total'] = count($items);

    return [
      'portfolio' => [
        'id' => $portfolioId,
        'contract_id' => $contractId,
        'tenant_id' => (int) ($item['tenant_id'] ?? 0),
        'tenant_name' => (string) (($item['tenant_name'] ?? '') ?: 'Sin nombre en plataforma'),
        'tenant_document' => (string) (($item['tenant_document'] ?? '') ?: '-'),
        'contract_number' => (string) (($item['contract_number'] ?? '') ?: ($contractId > 0 ? (string) $contractId : '-')),
        'property_code' => (string) (($item['property_code'] ?? '') ?: ($propertyCode !== '' ? $propertyCode : '-')),
        'property_address' => (string) (($item['property_address'] ?? '') ?: 'Sin dirección'),
        'balance' => $item['balance'] ?? null,
        'balance_label' => $this->timelineMoney($item['balance'] ?? null),
        'status' => (string) ($item['status'] ?? 'sin_dato'),
        'status_label' => $this->portfolioStatusLabel((string) ($item['status'] ?? 'sin_dato')),
        'stage' => (string) ($item['collection_stage'] ?? 'normal'),
        'stage_label' => $this->portfolioStageLabel((string) ($item['collection_stage'] ?? 'normal')),
        'last_action_label' => $this->portfolioActionLabel((string) ($item['last_action_type'] ?? '')),
        'last_action_at' => (string) ($item['last_action_at'] ?? ''),
      ],
      'items' => $items,
      'counts' => $counts,
    ];
  }

  /** @return array<string,mixed> */
  public function updateStage(int $portfolioId, string $stage, string $note = ''): array
  {
    $item = $this->item($portfolioId);
    if ($stage !== 'normal' && (string) ($item['status'] ?? '') !== 'deuda') {
      throw new \RuntimeException('Solo se puede escalar un contrato que tenga saldo pendiente en el último auxiliar.');
    }
    if (!in_array($stage, ['normal', 'prejuridico', 'siniestro'], true)) {
      throw new \RuntimeException('Estado de cobranza no válido.');
    }
    $previousStage = (string) ($item['collection_stage'] ?? 'normal');
    $now = date('Y-m-d H:i:s');
    $contractId = (int) ($item['contract_id'] ?? 0);
    $employeeId = Auth::employeeId() ?: (string) Auth::userId();
    $stageHistoryCreated = false;
    if ($stage === 'siniestro' && $previousStage !== 'siniestro') {
      if ($contractId <= 0) {
        throw new \RuntimeException('Este registro no tiene contrato vinculado para registrar el siniestro.');
      }
      $stageHistoryCreated = $this->insertSiniestroPropertyHistory($item, Auth::user(), $employeeId, time(), $now, trim($note));
      if (!$stageHistoryCreated) {
        throw new \RuntimeException('No se pudo registrar el siniestro en el historial del inmueble.');
      }
    }
    $this->db->update($this->portfolioTable(), [
      'collection_stage' => $stage,
      'stage_changed_at' => $now,
      'stage_changed_by' => mb_substr(Auth::user(), 0, 190, 'UTF-8'),
      'last_action_type' => 'estado_' . $stage,
      'last_action_at' => $now,
      'notes' => mb_substr(trim($note), 0, 2000, 'UTF-8'),
      'updated_at' => $now,
    ], ['id' => $portfolioId]);
    if ($contractId > 0 && $this->schema->columnExists($this->contractsTable(), 'esta_sinestrado')) {
      $this->db->update($this->contractsTable(), [
        'esta_sinestrado' => $stage === 'siniestro' ? 'Si' : 'No',
        'cct_modified' => $now,
      ], ['_ID' => $contractId]);
    }
    $this->addEvent($portfolioId, null, 'stage_changed', $item['balance'] ?? null, $item['balance'] ?? null, $note !== '' ? $note : 'Estado actualizado a ' . $stage);
    $updated = $this->item($portfolioId);
    $updated['_previous_stage'] = $previousStage;
    $updated['_stage_history_created'] = $stageHistoryCreated;
    return $updated;
  }

  /** @return array<string,mixed> */
  public function setManualBalance(int $portfolioId, mixed $rawBalance, string $note = ''): array
  {
    $item = $this->item($portfolioId);
    $contractId = (int) ($item['contract_id'] ?? 0);
    if ($contractId <= 0) {
      throw new \RuntimeException('Solo puedes anexar saldo a registros vinculados a un contrato de arrendamiento.');
    }

    $oldBalance = $item['balance'] !== null ? (float) $item['balance'] : null;
    $oldStatus = (string) ($item['status'] ?? '');
    $balance = round($this->money($rawBalance), 2);
    $status = $this->statusFromBalance($balance);
    $now = date('Y-m-d H:i:s');
    $note = trim($note);

    $payload = [
      'previous_balance' => $oldBalance,
      'balance' => $balance,
      'status' => $status,
      'match_status' => 'manual',
      'source_detail' => 'Saldo anexado manualmente',
      'source_date' => date('Y-m-d'),
      'last_imported_at' => $now,
      'is_current' => 1,
      'last_action_type' => 'saldo_manual',
      'last_action_at' => $now,
      'notes' => mb_substr($note !== '' ? $note : 'Saldo anexado manualmente para control de cartera.', 0, 2000, 'UTF-8'),
      'updated_at' => $now,
    ];

    if ($oldStatus === 'deuda' && in_array($status, ['al_dia', 'saldo_favor'], true)) {
      $payload['paid_at'] = $now;
      $payload['collection_stage'] = 'normal';
      if ($this->schema->columnExists($this->contractsTable(), 'esta_sinestrado')) {
        $this->db->update($this->contractsTable(), ['esta_sinestrado' => 'No', 'cct_modified' => $now], ['_ID' => $contractId]);
      }
    } elseif ($status === 'deuda' && $oldStatus !== 'deuda') {
      $payload['paid_at'] = null;
    }

    $this->db->update($this->portfolioTable(), $payload, ['id' => $portfolioId]);
    $this->addEvent(
      $portfolioId,
      null,
      'manual_balance',
      $oldBalance,
      $balance,
      $note !== '' ? $note : 'Saldo anexado manualmente.'
    );

    return $this->item($portfolioId);
  }

  /** @return array{imports:int,portfolio:int,events:int} */
  public function resetImportedData(): array
  {
    $this->ensureSchema();
    $counts = [
      'imports' => (int) ($this->db->getVar("SELECT COUNT(*) FROM `{$this->importsTable()}`") ?? 0),
      'portfolio' => (int) ($this->db->getVar("SELECT COUNT(*) FROM `{$this->portfolioTable()}`") ?? 0),
      'events' => (int) ($this->db->getVar("SELECT COUNT(*) FROM `{$this->eventsTable()}`") ?? 0),
    ];

    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec("DELETE FROM `{$this->eventsTable()}`");
      $pdo->exec("DELETE FROM `{$this->portfolioTable()}`");
      $pdo->exec("DELETE FROM `{$this->importsTable()}`");
      $pdo->commit();
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }

    return $counts;
  }

  public function recordManagement(int $portfolioId, int $created, string $observation, string $actionType = 'gestion_cobro'): void
  {
    if ($portfolioId <= 0 || $created <= 0) {
      return;
    }
    $actionType = in_array($actionType, ['gestion_cobro', 'recordatorio_fecha_cobro', 'notificacion_fecha_pago', 'siniestro_notificado'], true) ? $actionType : 'gestion_cobro';
    $eventType = $actionType === 'siniestro_notificado' ? 'siniestro_notificado' : 'collection_management';
    $now = date('Y-m-d H:i:s');
    $this->db->update($this->portfolioTable(), [
      'last_action_type' => $actionType,
      'last_action_at' => $now,
      'notes' => mb_substr(trim($observation), 0, 2000, 'UTF-8'),
      'updated_at' => $now,
    ], ['id' => $portfolioId]);
    $this->addEvent($portfolioId, null, $eventType, null, null, trim($observation));
  }

  /** @return array{url:string,path:string,filename:string,title:string} */
  public function previewLetter(int $portfolioId, string $letterType): array
  {
    $item = $this->letterItem($portfolioId, $letterType);
    $sender = (new AdministrativeNotificationsService($this->db))->senderProfile();
    return (new CollectionLetterPdfGenerator())->generate($item, $letterType, $sender);
  }

  /** @return array<string,mixed> */
  public function generateLetter(int $portfolioId, string $letterType, bool $sendEmail): array
  {
    $item = $this->letterItem($portfolioId, $letterType);
    $adminService = new AdministrativeNotificationsService($this->db);
    $sender = $adminService->senderProfile();
    $generator = new CollectionLetterPdfGenerator();
    $document = $generator->generate($item, $letterType, $sender);
    $tenantId = (int) ($item['tenant_id'] ?? 0);
    $contractId = (int) ($item['contract_id'] ?? 0);
    if ($tenantId <= 0 || $contractId <= 0) {
      throw new \RuntimeException('Este registro no tiene arrendatario y contrato vinculados para registrar el cobro prejurídico.');
    }
    $recipients = $sendEmail && filter_var(trim((string) ($item['tenant_email'] ?? '')), FILTER_VALIDATE_EMAIL) !== false
      ? [trim((string) $item['tenant_email'])]
      : [];
    $managementObservation = $recipients !== []
      ? 'Carta de cobro prejurídico generada y enviada por correo al arrendatario.'
      : ($sendEmail
        ? 'Carta de cobro prejurídico generada. No se envió: el arrendatario no tiene un correo válido.'
        : 'Carta de cobro prejurídico generada desde gestión de cartera.');
    $management = $adminService->registerCollectionManagement([$tenantId], [
      'tipo_gestion_cobro' => 'Canon',
      'observacion' => $managementObservation,
      'volver_llamar' => 'No',
      'siguiente_fecha' => '',
      'siguiente_hora' => '',
      'otro_horario_cobro' => '',
      'tipo_reporte_inmueble' => 'Cobro prejuridico',
      'contract_ids' => [$contractId],
    ]);
    $managementCreated = (int) ($management['created'] ?? 0);
    if ($managementCreated <= 0) {
      throw new \RuntimeException('No se pudo registrar el cobro prejurídico en el historial del inmueble.');
    }
    $managementIds = $this->managementIdsFromResult($management);
    $now = date('Y-m-d H:i:s');
    $stage = 'prejuridico';
    $this->db->update($this->portfolioTable(), [
      'collection_stage' => $stage,
      'stage_changed_at' => $now,
      'stage_changed_by' => mb_substr(Auth::user(), 0, 190, 'UTF-8'),
      // Pasa a «enviada» solo si el correo queda en la cola.
      'last_action_type' => 'carta_' . $letterType . '_generada',
      'last_action_at' => $now,
      'updated_at' => $now,
    ], ['id' => $portfolioId]);
    $queued = 0;
    if ($sendEmail) {
      if ($recipients !== []) {
        $subject = 'Gestión prejurídica de cobro - contrato de arrendamiento';
        $content = '<p>Cordial saludo.</p><p>Adjuntamos mediante enlace seguro la carta relacionada con el contrato <strong>'
          . htmlspecialchars((string) ($item['contract_number'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
          . '</strong> y el inmueble <strong>' . htmlspecialchars((string) ($item['property_code'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
          . '</strong>.</p><p>Usa el bot&oacute;n <strong>Ver carta prejur&iacute;dica en PDF</strong> para consultar el documento.</p><p>Atentamente,<br>'
          . htmlspecialchars((string) $sender['signature_line'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
          . '<div style="margin-top:24px;padding:18px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">'
          . '<p style="margin:0 0 10px;">🤖 ¿Dudas, quejas o inconvenientes? Escríbele a nuestro <strong>Bot Guardián</strong> desde el botón de abajo.</p>'
          . '<p style="margin:0;">🌐 Recuerda que puedes ingresar a tu <strong>menú personal en nuestra página web</strong> para consultar información y gestionar tus servicios.</p>'
          . '</div>';
        $html = EmailTemplate::render($subject, $content, [
          'buttons' => [
            ['url' => (string) $document['url'], 'label' => 'Ver carta prejurídica en PDF'],
            ['url' => 'https://sucasainmobiliaria.com.co/guardian/', 'label' => 'Hablar con Guardián'],
            ['url' => 'https://sucasainmobiliaria.com.co/arrendatario', 'label' => 'Ir a mi menú'],
          ],
        ]);
        $queued = (new EmailQueue($this->db))->enqueue($recipients, $subject, $html, [
          'source_module' => AdministrativeNotificationsService::SOURCE_MODULE,
          'destination_name' => (string) ($item['tenant_name'] ?? ''),
          'dedupe_key' => 'collection-letter:' . $portfolioId . ':' . $letterType . ':' . date('YmdHi'),
          'internal_action'=>'cobro_prejuridico',
          'meta' => array_merge([
            'source_submodule' => 'collection-management',
            'portfolio_id' => $portfolioId,
            'letter_type' => $letterType,
            'document_url' => $document['url'],
            'template_name' => 'scm_email_cobro_prejuridico_v1',
          ], $this->collectionManagementQueueMeta($managementIds)),
        ]);
      }
    }
    $eventNotes = 'Carta generada';
    if ($queued > 0) {
      $eventNotes = 'Correos encolados: ' . $queued;
      $this->db->update($this->portfolioTable(), ['last_action_type' => 'carta_' . $letterType . '_enviada'], ['id' => $portfolioId]);
    } elseif ($sendEmail) {
      $eventNotes = $recipients === []
        ? 'Carta generada, sin enviar: el arrendatario no tiene un correo válido.'
        : 'Carta generada, sin enviar: el correo no entró a la cola.';
    }
    $this->addEvent(
      $portfolioId,
      null,
      $queued > 0 ? 'letter_sent_' . $letterType : 'letter_generated_' . $letterType,
      $item['balance'] ?? null,
      $item['balance'] ?? null,
      $eventNotes,
      (string) $document['url']
    );
    return $document + [
      'queued' => $queued,
      'email_queued' => $queued,
      'recipients' => count($recipients),
      'stage' => $stage,
      'management_created' => $managementCreated,
      'management_history' => (int) ($management['history'] ?? 0),
      'management_properties' => (int) ($management['properties'] ?? 0),
      'management_ids' => $managementIds,
      'management_id' => (int) ($managementIds[0] ?? 0),
      'managements' => (array) ($management['managements'] ?? []),
    ];
  }

  /** @return array<string,mixed> */
  public function sendSiniestroNotification(int $portfolioId): array
  {
    $item = $this->item($portfolioId);
    if ((int) ($item['contract_id'] ?? 0) <= 0) {
      throw new \RuntimeException('Primero debes vincular esta cuenta con un contrato de arrendamiento.');
    }
    if ((string) ($item['status'] ?? '') !== 'deuda') {
      throw new \RuntimeException('Solo se puede notificar siniestro cuando el contrato registra saldo pendiente.');
    }

    $tenantId = (int) ($item['tenant_id'] ?? 0);
    $contractId = (int) ($item['contract_id'] ?? 0);
    if ($tenantId <= 0) {
      throw new \RuntimeException('Este registro no tiene arrendatario vinculado para registrar la gestión de siniestro.');
    }

    if (!$this->hasSiniestroContact($item)) {
      throw new \RuntimeException('El aviso no se envió ni se registró: ni el arrendatario ni sus codeudores tienen un correo o celular válido. Actualiza el contacto e inténtalo de nuevo.');
    }

    $adminService = new AdministrativeNotificationsService($this->db);
    $sender = $adminService->senderProfile();
    $observation = 'Aviso previo de posible siniestro enviado por WhatsApp y email. Se informó al arrendatario que el incumplimiento puede dar lugar al reporte ante la aseguradora.';
    $management = $adminService->registerCollectionManagement([$tenantId], [
      'tipo_gestion_cobro' => 'Canon',
      'observacion' => $observation,
      'volver_llamar' => 'No',
      'siguiente_fecha' => '',
      'siguiente_hora' => '',
      'otro_horario_cobro' => '',
      'contract_ids' => [$contractId],
    ]);
    $created = (int) ($management['created'] ?? 0);
    if ($created <= 0) {
      throw new \RuntimeException('No se pudo registrar la gestión de cobro del aviso de siniestro.');
    }
    $managementIds = $this->managementIdsFromResult($management);

    $emailQueued = $this->enqueueSiniestroEmails($item, $sender, $portfolioId, $managementIds);
    $whatsapp = $this->enqueueSiniestroWhatsApp($item, $sender, $portfolioId, '', $managementIds);
    $notes = $observation . ' Correos encolados: ' . $emailQueued . '. WhatsApp encolados: ' . $whatsapp['queued'];
    if ($whatsapp['failed'] > 0) {
      $notes .= '. WhatsApp fallidos: ' . $whatsapp['failed'];
    }
    $notified = $emailQueued + $whatsapp['queued'] > 0;
    $this->recordManagement($portfolioId, $created, $notified ? $notes : 'Aviso de siniestro sin enviar: ningún mensaje entró a la cola. ' . $notes, $notified ? 'siniestro_notificado' : 'gestion_cobro');

    return [
      'stage' => (string) ($item['collection_stage'] ?? 'normal'),
      'email_queued' => $emailQueued,
      'queued' => $emailQueued,
      'whatsapp_queued' => $whatsapp['queued'],
      'whatsapp_failed' => $whatsapp['failed'],
      'whatsapp_recipients' => $whatsapp['recipients'],
      'recipients' => $emailQueued + $whatsapp['recipients'],
      'management_created' => $created,
      'management_history' => (int) ($management['history'] ?? 0),
      'management_properties' => (int) ($management['properties'] ?? 0),
      'management_ids' => $managementIds,
      'management_id' => (int) ($managementIds[0] ?? 0),
      'managements' => (array) ($management['managements'] ?? []),
    ];
  }

  /** Si hay a quién escribirle: un correo o un celular válido del arrendatario o de un codeudor. @param array<string,mixed> $item */
  private function hasSiniestroContact(array $item): bool
  {
    $emails = [(string) ($item['tenant_email'] ?? '')];
    $phones = [(string) ($item['tenant_phone'] ?? '')];
    foreach ((array) ($item['codeudores'] ?? []) as $codeudor) {
      if (!is_array($codeudor)) continue;
      $emails[] = (string) ($codeudor['correo'] ?? '');
      $phones[] = (string) ($codeudor['celular'] ?? '');
    }
    foreach ($emails as $email) {
      if (filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false) return true;
    }
    foreach ($phones as $phone) {
      if (strlen((string) preg_replace('/\D+/', '', $phone)) >= 7) return true;
    }
    return false;
  }

  /** @param array<string,mixed> $result @return int[] */
  private function managementIdsFromResult(array $result): array
  {
    $ids = [];
    foreach ((array) ($result['managements'] ?? []) as $management) {
      if (!is_array($management)) {
        continue;
      }
      $id = (int) ($management['id'] ?? 0);
      if ($id > 0) {
        $ids[$id] = $id;
      }
    }
    return array_values($ids);
  }

  /** @param int[] $managementIds @return array<string,mixed> */
  private function collectionManagementQueueMeta(array $managementIds): array
  {
    $managementIds = array_values(array_unique(array_filter(array_map('intval', $managementIds), static fn(int $id): bool => $id > 0)));
    if ($managementIds === []) {
      return [];
    }
    return [
      'collection_management_ids' => $managementIds,
      'collection_management_lookup' => '|' . implode('|', $managementIds) . '|',
    ];
  }

  /**
   * @param array<string,mixed> $item
   * @param array<string,mixed> $sender
   * @param int[] $managementIds
   */
  private function enqueueSiniestroEmails(array $item, array $sender, int $portfolioId, array $managementIds = []): int
  {
    // One email per person: a shared envelope labelled every codeudor with the tenant's name.
    $recipients = [];
    $addRecipient = static function (string $email, string $name, string $role, string $fallback) use (&$recipients): void {
      $email = trim($email);
      $key = strtolower($email);
      if ($email === '' || isset($recipients[$key]) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return;
      }
      $recipients[$key] = ['email' => $email, 'name' => trim($name) !== '' ? trim($name) : $fallback, 'role' => $role];
    };
    $addRecipient((string) ($item['tenant_email'] ?? ''), (string) ($item['tenant_name'] ?? ''), 'Arrendatario', 'Arrendatario');
    foreach ((array) ($item['codeudores'] ?? []) as $codeudor) {
      if (is_array($codeudor)) {
        $addRecipient((string) ($codeudor['correo'] ?? ''), (string) ($codeudor['nombre'] ?? ''), 'Codeudor', 'Codeudor');
      }
    }
    if ($recipients === []) {
      return 0;
    }

    $signature = trim((string) ($sender['signature_line'] ?? '')) ?: Auth::user();
    $queued = 0;
    foreach ($recipients as $recipient) {
      $queued += $this->enqueueSiniestroEmail($recipient, $item, $signature, $portfolioId, $managementIds);
    }
    return $queued;
  }

  /**
   * @param array{email:string,name:string,role:string} $recipient
   * @param array<string,mixed> $item
   * @param int[] $managementIds
   */
  private function enqueueSiniestroEmail(array $recipient, array $item, string $signature, int $portfolioId, array $managementIds): int
  {
    $isCodeudor = $recipient['role'] === 'Codeudor';
    $contractLine = $isCodeudor
      ? '<p>Le escribimos en calidad de <strong>codeudor(a)</strong> del contrato de arrendamiento <strong>' . htmlspecialchars((string) ($item['contract_number'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>, cuyo arrendatario es <strong>' . htmlspecialchars((string) ($item['tenant_name'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>.</p>'
      : '';
    $html = '<p><strong>Estimado(a) ' . htmlspecialchars($recipient['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong>, reciba un cordial saludo.</p>'
      . $contractLine
      . '<p>Le recordamos que el incumplimiento en el pago del canon de arrendamiento dentro del plazo establecido constituye una falta a las obligaciones contractuales y puede dar lugar al reporte ante la aseguradora, conforme al contrato de arrendamiento vigente.</p>'
      . '<p>Una vez activado el proceso con la aseguradora, se puede generar un recargo adicional del <strong>50%</strong> sobre el valor del canon adeudado, además de los costos y gestiones asociados al trámite.</p>'
      . '<p><strong>Para evitar mayores consecuencias económicas y administrativas, le solicitamos realizar el pago de manera inmediata.</strong></p>'
      . '<p style="margin-top:24px;">Atentamente,<br><strong>' . htmlspecialchars($signature, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong></p>'
      . '<div style="margin-top:24px;padding:18px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">'
      . '<p style="margin:0 0 10px;">🤖 ¿Dudas, quejas o inconvenientes? Escríbele a nuestro <strong>Bot Guardián</strong> desde el botón de abajo.</p>'
      . '<p style="margin:0 0 14px;">🌐 Recuerda que puedes ingresar a tu <strong>menú personal en nuestra página web</strong> para consultar información y gestionar tus servicios.</p>'
      . '</div>';
    $html = EmailTemplate::render('Aviso de siniestro por mora en contrato de arrendamiento', $html, [
      'buttons' => [
        ['url' => 'https://sucasainmobiliaria.com.co/guardian/', 'label' => 'Hablar con Guardián'],
        ['url' => 'https://sucasainmobiliaria.com.co/arrendatario', 'label' => 'Ir a mi menú'],
      ],
    ]);

    return (new EmailQueue($this->db))->enqueue([$recipient['email']], 'Aviso de siniestro por mora en contrato de arrendamiento', $html, [
      'source_module' => AdministrativeNotificationsService::SOURCE_MODULE,
      'destination_name' => $recipient['name'],
      'dedupe_key' => 'collection-siniestro-notification:' . $portfolioId . ':' . date('YmdHi'),
      'internal_action' => 'contrato_siniestro',
      'meta' => array_merge([
        'source_submodule' => 'collection-management',
        'portfolio_id' => $portfolioId,
        'letter_type' => 'siniestro',
        'recipient_role' => strtolower($recipient['role']),
        'template_name' => 'scm_email_aviso_siniestro_v1',
        'admin_notifications' => ['rol_persona' => $recipient['role']],
      ], $this->collectionManagementQueueMeta($managementIds)),
    ]);
  }

  /**
   * @param array<string,mixed> $item
   * @param array<string,mixed> $sender
   * @param int[] $managementIds
   * @return array{queued:int,failed:int,recipients:int}
   */
  private function enqueueSiniestroWhatsApp(array $item, array $sender, int $portfolioId, string $documentUrl, array $managementIds = []): array
  {
    $signature = trim((string) ($sender['signature_line'] ?? ''));
    if ($signature === '') {
      $signature = Auth::user();
    }

    $recipients = [];
    $seen = [];
    $addRecipient = static function (string $phone, string $name, string $role) use (&$recipients, &$seen): void {
      $phone = trim($phone);
      if ($phone === '') {
        return;
      }
      $key = preg_replace('/\D+/', '', $phone);
      $key = is_string($key) && $key !== '' ? $key : $phone;
      if (isset($seen[$key])) {
        return;
      }
      $seen[$key] = true;
      $recipients[] = [
        'phone' => $phone,
        'name' => mb_substr(trim($name) !== '' ? trim($name) : 'Arrendatario', 0, 190, 'UTF-8'),
        'role' => $role,
      ];
    };

    $addRecipient(
      (string) ($item['tenant_phone'] ?? ''),
      (string) ($item['tenant_name'] ?? 'Arrendatario'),
      'arrendatario'
    );
    foreach ((array) ($item['codeudores'] ?? []) as $codeudor) {
      if (!is_array($codeudor)) {
        continue;
      }
      $addRecipient(
        (string) ($codeudor['celular'] ?? ''),
        (string) ($codeudor['nombre'] ?? 'Codeudor'),
        'codeudor'
      );
    }

    $queue = new SmsQueue($this->db);
    $managementMeta = $this->collectionManagementQueueMeta($managementIds);
    $queued = 0;
    $failed = 0;
    foreach ($recipients as $recipient) {
      $ok = $queue->enqueue(
        (string) $recipient['phone'],
        (string) $recipient['name'],
        'Aviso de siniestro por mora en contrato de arrendamiento.',
        [
          'source_module' => AdministrativeNotificationsService::SOURCE_MODULE,
          'source_submodule' => 'collection-management',
          'campaign_tag' => 'collection_siniestro_whatsapp',
          'categoria_mensaje' => 'informacion',
          'portfolio_id' => $portfolioId,
          'letter_type' => 'siniestro',
          'document_url' => $documentUrl,
          'recipient_role' => (string) $recipient['role'],
          'admin_notifications' => ['rol_persona' => ucfirst((string) $recipient['role'])],
          'dedupe_key' => 'collection-letter-whatsapp:' . $portfolioId . ':siniestro:' . date('YmdHi'),
          'template_name' => 'scm_aviso_siniestro_v2',
          'template_language' => 'es_CO',
          'template_components' => [[
            'type' => 'body',
            'parameters' => [
              ['type' => 'text', 'text' => (string) $recipient['name']],
              ['type' => 'text', 'text' => $signature],
            ],
          ]],
          'priority' => 100,
          'max_attempts' => 3,
        ] + $managementMeta
      );
      if ($ok) {
        $queued++;
      } else {
        $failed++;
      }
    }

    return ['queued' => $queued, 'failed' => $failed, 'recipients' => count($recipients)];
  }

  /** @return array<string,mixed> */
  private function letterItem(int $portfolioId, string $letterType): array
  {
    if ($letterType !== 'prejuridico') {
      throw new \RuntimeException('La carta PDF solo está disponible para prejurídico. Siniestro se maneja como notificación.');
    }
    $item = $this->item($portfolioId);
    if ((int) ($item['contract_id'] ?? 0) <= 0) {
      throw new \RuntimeException('Primero debes vincular esta cuenta con un contrato de arrendamiento.');
    }
    if ((string) ($item['status'] ?? '') !== 'deuda') {
      throw new \RuntimeException('El contrato no registra saldo pendiente en el último auxiliar.');
    }
    return $item;
  }

  /** @param array<int,array<int,mixed>> $rows @return array{accounts:array<string,array<string,mixed>>,source_date:string} */
  private function parseAuxiliary(array $rows): array
  {
    if ($rows === []) {
      return ['accounts' => [], 'source_date' => ''];
    }
    $headers = array_map(fn($value): string => $this->headerKey($value), array_values((array) ($rows[0] ?? [])));
    $indices = [];
    foreach ($headers as $index => $header) {
      $indices[$header] = $index;
    }
    foreach (['nit', 'fecha', 'detalle', 'saldocontable', 'noinm'] as $required) {
      if (!array_key_exists($required, $indices)) {
        throw new \RuntimeException('El auxiliar no contiene la columna requerida: ' . $required . '.');
      }
    }
    $accounts = [];
    $currentProperty = '';
    $currentDocument = '';
    $sourceDate = '';
    foreach (array_slice($rows, 1) as $rowIndex => $row) {
      $row = array_values((array) $row);
      $joined = trim(implode(' ', array_map('strval', array_slice($row, 0, 3))));
      $isGroup = false;
      if (preg_match('/No\.?\s*Inm\s*:\s*([0-9]+)/i', $joined, $match) === 1) {
        $currentProperty = $this->digits($match[1]);
        $currentDocument = '';
        $isGroup = true;
      }
      if (preg_match('/Nit\s*:\s*([0-9.\-]+)/i', $joined, $match) === 1) {
        $currentDocument = $this->digits($match[1]);
        $isGroup = true;
      }
      // Los subtotales y el total general no son movimientos de una cuenta.
      // En la 1380 no tienen fecha y pueden traer un saldo redondeado o "$".
      $rawDate = trim((string) ($row[$indices['fecha']] ?? ''));
      $transaction = isset($indices['notransaccion']) ? trim((string) ($row[$indices['notransaccion']] ?? '')) : '';
      if ($isGroup || ($rawDate === '' && $transaction === '')) {
        continue;
      }
      $property = $this->digits($row[$indices['noinm']] ?? '') ?: $currentProperty;
      $document = $this->digits($row[$indices['nit']] ?? '') ?: $currentDocument;
      $rawBalance = $row[$indices['saldocontable']] ?? '';
      $date = $this->spreadsheetDate($rawDate);
      if ($property === '' || $document === '' || $date === '' || preg_match('/\d/', (string) $rawBalance) !== 1) {
        throw new \RuntimeException('El movimiento de la fila ' . ($rowIndex + 2) . ' no contiene inmueble, NIT, fecha y saldo válidos. Revisa el auxiliar antes de cargarlo.');
      }
      if ($date !== '' && ($sourceDate === '' || strcmp($date, $sourceDate) > 0)) {
        $sourceDate = $date;
      }
      $key = $property . '|' . $document;
      $detail = trim((string) ($row[$indices['detalle']] ?? ''));
      $accounts[$key] = [
        'property_code' => $property,
        'tenant_document' => $document,
        'balance' => $this->money($rawBalance),
        'last_date' => $date !== '' ? $date : (string) ($accounts[$key]['last_date'] ?? ''),
        'source_detail' => $detail !== '' ? mb_substr($detail, 0, 500, 'UTF-8') : (string) ($accounts[$key]['source_detail'] ?? ''),
      ];
    }
    return ['accounts' => $accounts, 'source_date' => $sourceDate];
  }

  /** @return array<int,array<string,mixed>> */
  private function activeContracts(): array
  {
    $table = $this->contractsTable();
    if (!$this->schema->tableExists($table)) {
      throw new \RuntimeException('La tabla de contratos de arrendamiento no está disponible.');
    }
    $columns = ['_ID'];
    foreach ([
      'estado', 'contrato', 'contrato_arrendamiento', 'inmueble', 'id_inmueble', 'id_inmueble_data', 'direccion',
      'id_arrendatario', 'documento_arrendatario', 'arrendatario', 'correo_arrendatario', 'celular_arrendatario',
      'id_propietario', 'propietario', 'correo_propietario', 'celular_propietario', 'esta_sinestrado',
      'aseguradora', 'id_estudio_aseguradora', 'numero_solicitud'
    ] as $column) {
      if ($this->schema->columnExists($table, $column)) {
        $columns[] = $column;
      }
    }
    return $this->db->getResults(
      'SELECT `' . implode('`, `', array_values(array_unique($columns))) . "` FROM `{$table}` WHERE LOWER(TRIM(COALESCE(`estado`, ''))) = 'entregado' ORDER BY `_ID` DESC"
    );
  }

  /** @param array<string,mixed> $contract @return string[] */
  private function contractPropertyCandidates(array $contract): array
  {
    $property = $this->digits($contract['inmueble'] ?? '');
    return $property !== '' ? [$property] : [];
  }

  /** @param array<string,mixed> $data */
  private function upsertPortfolio(string $accountKey, array $data, int $importId): void
  {
    $existing = $this->db->getRow("SELECT * FROM `{$this->portfolioTable()}` WHERE `account_key` = ? LIMIT 1", [$accountKey]);
    $now = date('Y-m-d H:i:s');
    $oldBalance = is_array($existing) && $existing['balance'] !== null ? (float) $existing['balance'] : null;
    $oldStatus = is_array($existing) ? (string) ($existing['status'] ?? '') : '';
    $newBalance = $data['balance'] !== null ? (float) $data['balance'] : null;
    $newStatus = (string) ($data['status'] ?? 'sin_dato');
    $payload = $data + ['account_key' => $accountKey];
    $payload['previous_balance'] = $oldBalance;
    $payload['updated_at'] = $now;
    if (!is_array($existing)) {
      $payload['collection_stage'] = 'normal';
      $payload['created_at'] = $now;
      $payload['paid_at'] = null;
      $this->db->insert($this->portfolioTable(), $payload);
      $portfolioId = (int) $this->db->lastInsertId();
      $this->addEvent($portfolioId, $importId, $newStatus === 'deuda' ? 'debt_detected' : 'imported', null, $newBalance, 'Cuenta incorporada desde el auxiliar 1380.');
      return;
    }

    $portfolioId = (int) ($existing['id'] ?? 0);
    if ($oldStatus === 'deuda' && in_array($newStatus, ['al_dia', 'saldo_favor'], true)) {
      $payload['paid_at'] = $now;
      $payload['collection_stage'] = 'normal';
      $payload['last_action_type'] = 'pago_detectado';
      $payload['last_action_at'] = $now;
      if ((int) ($existing['contract_id'] ?? 0) > 0 && $this->schema->columnExists($this->contractsTable(), 'esta_sinestrado')) {
        $this->db->update($this->contractsTable(), ['esta_sinestrado' => 'No', 'cct_modified' => $now], ['_ID' => (int) $existing['contract_id']]);
      }
      $this->addEvent($portfolioId, $importId, 'payment_received', $oldBalance, $newBalance, 'El nuevo auxiliar ya no reporta saldo positivo pendiente.');
    } elseif ($newStatus === 'deuda' && $oldStatus !== 'deuda') {
      $payload['paid_at'] = null;
      $this->addEvent($portfolioId, $importId, 'debt_detected', $oldBalance, $newBalance, 'El nuevo auxiliar reporta saldo pendiente.');
    } elseif ($oldBalance !== $newBalance || $oldStatus !== $newStatus) {
      $this->addEvent($portfolioId, $importId, 'balance_updated', $oldBalance, $newBalance, 'Saldo actualizado con el nuevo auxiliar.');
    }
    $this->db->update($this->portfolioTable(), $payload, ['id' => $portfolioId]);
  }

  /** @return array<int,array<string,string>> */
  private function codeudoresForItem(array $item): array
  {
    $contractId = (int) ($item['contract_id'] ?? 0);
    if ($contractId <= 0) {
      return [];
    }
    $table = $this->db->table('jet_cct_codeudores');
    if (!$this->schema->tableExists($table) || !$this->schema->columnExists($table, 'id_contrato')) {
      return [];
    }
    $select = ['_ID', 'id_contrato'];
    foreach (['nombre', 'documento', 'correo', 'celular', 'direccion'] as $column) {
      if ($this->schema->columnExists($table, $column)) {
        $select[] = $column;
      }
    }
    $rows = $this->db->getResults(
      'SELECT `' . implode('`, `', $select) . "` FROM `{$table}` WHERE CAST(`id_contrato` AS UNSIGNED) = ? ORDER BY `_ID` ASC",
      [$contractId]
    );
    return array_map(static fn(array $row): array => [
      'nombre' => trim((string) ($row['nombre'] ?? '')),
      'documento' => trim((string) ($row['documento'] ?? '')),
      'correo' => trim((string) ($row['correo'] ?? '')),
      'celular' => trim((string) ($row['celular'] ?? '')),
      'direccion' => trim((string) ($row['direccion'] ?? '')),
    ], $rows);
  }

  /** @param array<string,mixed> $item */
  private function insertSiniestroPropertyHistory(array $item, string $employeeName, string $employeeId, int $nowTs, string $nowMysql, string $note = ''): bool
  {
    $table = $this->db->table('jet_cct_historial_del_inmueble');
    if (!$this->schema->tableExists($table)) {
      return false;
    }

    $propertyIds = $this->siniestroPropertyHistoryIds($item);
    if ($propertyIds['id_inmueble'] === '' && $propertyIds['id_inmueble_data'] === '') {
      return false;
    }

    $contract = trim((string) ($item['contract_number'] ?? ''));
    $insurer = $this->siniestroInsurerName($item);
    $detail = 'El contrato ' . ($contract !== '' ? $contract : 'seleccionado') . ' ha sido siniestrado en la aseguradora' . ($insurer !== '' ? ' ' . $insurer : '') . '.';

    $payload = [
      'cct_status' => 'publish',
      'cct_author_id' => $employeeId,
      'cct_created' => $nowMysql,
      'cct_modified' => $nowMysql,
      'id_inmueble' => $propertyIds['id_inmueble'],
      'id_inmueble_data' => $propertyIds['id_inmueble_data'],
      'id_empleado' => $employeeId,
      'fecha' => $nowTs,
      'tipo_reporte' => 'Siniestro',
      'tipo_de_reporte_his' => 'Siniestro',
      'observacion' => $detail,
      'observacion_his' => $detail,
      'funcionario' => $employeeName,
      'reporte_realizado_por_his' => $employeeName,
    ];
    $payload = $this->schema->filterTableData($table, $payload);
    return $payload !== [] && $this->db->insert($table, $payload);
  }

  /** @return array<string,mixed> */
  private function timelineItemFromContract(int $contractId, string $propertyCode = ''): array
  {
    foreach ($this->activeContracts() as $contract) {
      if ((int) ($contract['_ID'] ?? 0) !== $contractId) {
        continue;
      }
      $property = $this->digits($contract['inmueble'] ?? '') ?: $propertyCode;
      $stage = strtolower(trim((string) ($contract['esta_sinestrado'] ?? ''))) === 'si' ? 'siniestro' : 'normal';
      return [
        'id' => 0,
        'contract_id' => $contractId,
        'contract_number' => trim((string) ($contract['contrato'] ?? $contract['contrato_arrendamiento'] ?? $contractId)),
        'property_code' => $property,
        'property_address' => trim((string) ($contract['direccion'] ?? '')),
        'tenant_id' => (int) preg_replace('/\D+/', '', (string) ($contract['id_arrendatario'] ?? '0')),
        'tenant_document' => $this->digits($contract['documento_arrendatario'] ?? ''),
        'tenant_name' => trim((string) ($contract['arrendatario'] ?? '')),
        'tenant_email' => trim((string) ($contract['correo_arrendatario'] ?? '')),
        'tenant_phone' => trim((string) ($contract['celular_arrendatario'] ?? '')),
        'landlord_name' => trim((string) ($contract['propietario'] ?? '')),
        'balance' => null,
        'previous_balance' => null,
        'status' => 'sin_dato',
        'collection_stage' => $stage,
        'last_action_type' => '',
        'last_action_at' => '',
        'updated_at' => '',
        'last_imported_at' => '',
      ];
    }
    throw new \RuntimeException('Contrato de arrendamiento no encontrado o no está activo.');
  }

  /** @return array<int,array<string,mixed>> */
  private function timelineManagementRows(int $contractId): array
  {
    if ($contractId <= 0) {
      return [];
    }
    $table = $this->db->table('jet_cct_gestiones_cobro');
    if (!$this->schema->tableExists($table)) {
      return [];
    }
    $contractColumn = $this->timelineDetect($table, ['id_contrato', 'contract_id', 'contrato']);
    if ($contractColumn === '') {
      return [];
    }
    $select = [
      $this->timelineSelect($table, ['_ID', 'id'], 'id'),
      $this->timelineSelect($table, ['fecha', 'fecha_gestion_cobro', 'cct_created', 'created_at'], 'fecha_raw'),
      $this->timelineSelect($table, ['cct_created', 'created_at'], 'created_at'),
      $this->timelineSelect($table, ['tipo_gestion', 'tipo_gestion_cobro'], 'tipo_gestion'),
      $this->timelineSelect($table, ['observacion', 'observaciones', 'detalle'], 'observacion'),
      $this->timelineSelect($table, ['realizado_por', 'funcionario', 'empleado'], 'realizado_por'),
      $this->timelineSelect($table, ['cargo'], 'cargo'),
    ];
    $idColumn = $this->timelineDetect($table, ['_ID', 'id']) ?: $contractColumn;
    $dateColumn = $this->timelineDetect($table, ['fecha', 'fecha_gestion_cobro', 'cct_created', 'created_at']);
    $order = $dateColumn !== '' ? "`{$dateColumn}` DESC, `{$idColumn}` DESC" : "`{$idColumn}` DESC";
    return $this->db->getResults(
      'SELECT ' . implode(', ', $select) . " FROM `{$table}` WHERE CAST(`{$contractColumn}` AS UNSIGNED) = ? ORDER BY {$order} LIMIT 80",
      [$contractId]
    );
  }

  /** @return array<int,array<string,mixed>> */
  private function timelinePropertyHistoryRows(string $propertyCode): array
  {
    $propertyCode = $this->digits($propertyCode);
    if ($propertyCode === '') {
      return [];
    }
    $table = $this->db->table('jet_cct_historial_del_inmueble');
    if (!$this->schema->tableExists($table)) {
      return [];
    }
    $propertyColumns = array_values(array_filter([
      $this->schema->columnExists($table, 'id_inmueble') ? 'id_inmueble' : '',
      $this->schema->columnExists($table, 'id_inmueble_data') ? 'id_inmueble_data' : '',
    ]));
    if ($propertyColumns === []) {
      return [];
    }
    $select = [
      $this->timelineSelect($table, ['_ID', 'id'], 'id'),
      $this->timelineSelect($table, ['fecha', 'cct_created', 'created_at'], 'fecha_raw'),
      $this->timelineSelect($table, ['cct_created', 'created_at'], 'created_at'),
      $this->timelineSelect($table, ['tipo_reporte', 'tipo_de_reporte_his'], 'tipo_reporte'),
      $this->timelineSelect($table, ['observacion', 'observacion_his', 'respuesta', 'descripcion'], 'observacion'),
      $this->timelineSelect($table, ['funcionario', 'reporte_realizado_por_his', 'realizado_por'], 'funcionario'),
      $this->timelineSelect($table, ['reporte_realizado_por_his', 'realizado_por'], 'realizado_por'),
    ];
    $where = [];
    $args = [];
    foreach ($propertyColumns as $column) {
      $where[] = "TRIM(COALESCE(`{$column}`, '')) = ?";
      $args[] = $propertyCode;
    }
    $textFilters = [];
    foreach (['tipo_reporte', 'tipo_de_reporte_his', 'observacion', 'observacion_his', 'respuesta', 'descripcion'] as $column) {
      if ($this->schema->columnExists($table, $column)) {
        $textFilters[] = "LOWER(COALESCE(`{$column}`, '')) REGEXP 'cobro|cartera|prejur|siniestro|mora|arrendamiento'";
      }
    }
    $idColumn = $this->timelineDetect($table, ['_ID', 'id']) ?: $propertyColumns[0];
    $dateColumn = $this->timelineDetect($table, ['fecha', 'cct_created', 'created_at']);
    $order = $dateColumn !== '' ? "`{$dateColumn}` DESC, `{$idColumn}` DESC" : "`{$idColumn}` DESC";
    $filterSql = $textFilters !== [] ? ' AND (' . implode(' OR ', $textFilters) . ')' : '';
    return $this->db->getResults(
      'SELECT ' . implode(', ', $select) . " FROM `{$table}` WHERE (" . implode(' OR ', $where) . "){$filterSql} ORDER BY {$order} LIMIT 80",
      $args
    );
  }

  /** @param string[] $candidates */
  private function timelineDetect(string $table, array $candidates): string
  {
    foreach ($candidates as $candidate) {
      if ($this->schema->columnExists($table, $candidate)) {
        return $candidate;
      }
    }
    return '';
  }

  /** @param string[] $candidates */
  private function timelineSelect(string $table, array $candidates, string $alias): string
  {
    $column = $this->timelineDetect($table, $candidates);
    return $column !== '' ? "COALESCE(`{$column}`, '') AS `{$alias}`" : "'' AS `{$alias}`";
  }

  /** @return array<string,mixed> */
  private function timelineEntry(
    string $source,
    string $label,
    string $date,
    string $note = '',
    string $actor = '',
    string $sourceLabel = '',
    string $documentUrl = '',
    mixed $balance = null,
    mixed $previousBalance = null
  ): array {
    $date = $this->timelineDate($date);
    $note = trim(wp_strip_all_tags($note));
    return [
      'source' => $source,
      'source_label' => $sourceLabel !== '' ? $sourceLabel : ucfirst($source),
      'label' => $label !== '' ? $label : 'Movimiento de cartera',
      'date' => $date,
      'timestamp' => $date !== '' ? (int) (strtotime($date) ?: 0) : 0,
      'note' => $note,
      'actor' => trim(wp_strip_all_tags($actor)),
      'document_url' => trim($documentUrl),
      'balance_label' => $this->timelineMoney($balance),
      'previous_balance_label' => $this->timelineMoney($previousBalance),
    ];
  }

  private function timelineDate(mixed $value, mixed $fallback = ''): string
  {
    foreach ([$value, $fallback] as $candidate) {
      $text = trim((string) $candidate);
      if ($text === '' || $text === '0000-00-00' || $text === '0000-00-00 00:00:00') {
        continue;
      }
      if (ctype_digit($text)) {
        $timestamp = (int) $text;
        if ($timestamp > 0) {
          return date('Y-m-d H:i:s', $timestamp);
        }
      }
      $timestamp = strtotime($text);
      if ($timestamp !== false && $timestamp > 0) {
        return date('Y-m-d H:i:s', $timestamp);
      }
    }
    return '';
  }

  private function timelineMoney(mixed $value): string
  {
    if ($value === null || $value === '') {
      return 'Sin dato';
    }
    return '$' . number_format((float) $value, 0, ',', '.');
  }

  private function portfolioStatusLabel(string $status): string
  {
    return match ($status) {
      'deuda' => 'Con deuda',
      'al_dia' => 'Al día',
      'saldo_favor' => 'Saldo a favor',
      'sin_contrato' => 'Sin cruce',
      default => 'Sin dato 1380',
    };
  }

  private function portfolioStageLabel(string $stage): string
  {
    return match ($stage) {
      'prejuridico' => 'Prejurídico',
      'siniestro' => 'Siniestro',
      default => 'Cobro normal',
    };
  }

  private function portfolioActionLabel(string $action): string
  {
    return match ($action) {
      'saldo_manual' => 'Saldo manual',
      'pago_detectado' => 'Pago detectado',
      'gestion_cobro' => 'Gestión registrada',
      'notificacion_fecha_pago', 'recordatorio_fecha_cobro' => 'Notificación fecha de pago',
      'siniestro_notificado' => 'Aviso siniestro',
      'carta_prejuridico_enviada' => 'Aviso prejurídico',
      'carta_prejuridico_generada' => 'Carta prejurídica generada',
      'estado_normal' => 'Etapa normal',
      'estado_prejuridico' => 'Etapa prejurídica',
      'estado_siniestro' => 'Etapa siniestro',
      default => $action !== '' ? $action : 'Sin acciones',
    };
  }

  private function portfolioEventLabel(string $eventType): string
  {
    return match ($eventType) {
      'debt_detected' => 'Deuda detectada',
      'payment_received' => 'Pago detectado',
      'balance_updated' => 'Saldo actualizado',
      'manual_balance' => 'Saldo anexado manualmente',
      'stage_changed' => 'Cambio de etapa',
      'collection_management' => 'Gestión registrada',
      'siniestro_notificado' => 'Aviso siniestro registrado',
      'letter_sent_prejuridico' => 'Aviso prejurídico enviado',
      'letter_generated_prejuridico' => 'Carta prejurídica generada',
      'imported' => 'Cuenta incorporada',
      default => $eventType !== '' ? str_replace('_', ' ', $eventType) : 'Movimiento de cartera',
    };
  }

  private function managementTypeLabel(string $type): string
  {
    $normalized = strtolower(strtr(trim($type), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']));
    if (str_contains($normalized, 'servicio')) {
      return 'Servicios públicos';
    }
    if (str_contains($normalized, 'admin')) {
      return 'Administración';
    }
    if (str_contains($normalized, 'canon')) {
      return 'Canon';
    }
    return trim($type) !== '' ? trim($type) : 'Sin tipo';
  }

  /** @param array<string,mixed> $item @return array{id_inmueble:string,id_inmueble_data:string} */
  private function siniestroPropertyHistoryIds(array $item): array
  {
    $fallback = trim((string) ($item['property_code'] ?? ''));
    $out = ['id_inmueble' => '', 'id_inmueble_data' => ''];

    $contractId = (int) ($item['contract_id'] ?? 0);
    $contractTable = $this->contractsTable();
    if ($contractId > 0 && $this->schema->tableExists($contractTable)) {
      $select = ['_ID'];
      foreach (['id_inmueble', 'id_inmueble_data', 'inmueble'] as $column) {
        if ($this->schema->columnExists($contractTable, $column)) {
          $select[] = $column;
        }
      }
      if (count($select) > 1) {
        $contract = $this->db->getRow(
          'SELECT `' . implode('`, `', array_values(array_unique($select))) . "` FROM `{$contractTable}` WHERE `_ID` = ? LIMIT 1",
          [$contractId]
        );
        if (is_array($contract)) {
          $out['id_inmueble'] = trim((string) ($contract['id_inmueble'] ?? ''));
          $out['id_inmueble_data'] = trim((string) ($contract['id_inmueble_data'] ?? ''));
          $visibleCode = trim((string) ($contract['inmueble'] ?? ''));
          if ($out['id_inmueble_data'] === '') {
            $out['id_inmueble_data'] = $visibleCode;
          }
          if ($fallback === '') {
            $fallback = $visibleCode;
          }
        }
      }
    }

    if ($out['id_inmueble'] === '') {
      $out['id_inmueble'] = $fallback;
    }
    if ($out['id_inmueble_data'] === '') {
      $out['id_inmueble_data'] = $fallback !== '' ? $fallback : $out['id_inmueble'];
    }

    return $out;
  }

  /** @param array<string,mixed> $item */
  private function siniestroInsurerName(array $item): string
  {
    $candidate = $this->insurerDisplayName((string) ($item['aseguradora'] ?? ''));
    if ($candidate !== '') {
      return $candidate;
    }

    $contractId = (int) ($item['contract_id'] ?? 0);
    $contractTable = $this->contractsTable();
    if ($contractId <= 0 || !$this->schema->tableExists($contractTable)) {
      return '';
    }

    $select = ['_ID'];
    foreach (['aseguradora', 'id_estudio_aseguradora', 'numero_solicitud'] as $column) {
      if ($this->schema->columnExists($contractTable, $column)) {
        $select[] = $column;
      }
    }
    if (count($select) === 1) {
      return '';
    }

    $contract = $this->db->getRow(
      'SELECT `' . implode('`, `', array_values(array_unique($select))) . "` FROM `{$contractTable}` WHERE `_ID` = ? LIMIT 1",
      [$contractId]
    );
    if (!is_array($contract)) {
      return '';
    }

    $candidate = $this->insurerDisplayName((string) ($contract['aseguradora'] ?? ''));
    if ($candidate !== '') {
      return $candidate;
    }

    return $this->insurerNameFromStudy(
      trim((string) ($contract['id_estudio_aseguradora'] ?? '')),
      trim((string) ($contract['numero_solicitud'] ?? ''))
    );
  }

  private function insurerNameFromStudy(string $studyId, string $requestNumber): string
  {
    $table = $this->db->table('jet_cct_estudios_aseguradoras');
    if (!$this->schema->tableExists($table) || !$this->schema->columnExists($table, 'aseguradora')) {
      return '';
    }

    $where = [];
    $args = [];
    if ($studyId !== '' && $this->schema->columnExists($table, '_ID')) {
      $where[] = 'CAST(`_ID` AS CHAR) = ?';
      $args[] = $studyId;
    }
    if ($requestNumber !== '' && $this->schema->columnExists($table, 'numero_solicitud')) {
      $where[] = 'TRIM(COALESCE(`numero_solicitud`, \'\')) = ?';
      $args[] = $requestNumber;
    }
    if ($where === []) {
      return '';
    }

    $orderColumn = $this->schema->columnExists($table, '_ID') ? '`_ID` DESC' : '`aseguradora` ASC';
    $value = $this->db->getVar(
      "SELECT `aseguradora` FROM `{$table}` WHERE " . implode(' OR ', $where) . " ORDER BY {$orderColumn} LIMIT 1",
      $args
    );
    return $this->insurerDisplayName((string) ($value ?? ''));
  }

  private function insurerDisplayName(string $value): string
  {
    $value = trim(wp_strip_all_tags($value));
    if ($value === '') {
      return '';
    }
    $normalized = strtolower(strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']));
    if (str_contains($normalized, 'libertador')) {
      return 'El Libertador';
    }
    if (str_contains($normalized, 'unifianza')) {
      return 'Unifianza';
    }
    if (str_contains($normalized, 'fianza')) {
      return 'Fianza Bogotá';
    }
    return str_replace('_', ' ', $value);
  }

  private function addEvent(int $portfolioId, ?int $importId, string $eventType, mixed $previousBalance, mixed $balance, string $notes, string $documentUrl = ''): void
  {
    $this->db->insert($this->eventsTable(), [
      'portfolio_id' => $portfolioId,
      'import_id' => $importId,
      'event_type' => mb_substr($eventType, 0, 80, 'UTF-8'),
      'previous_balance' => $previousBalance,
      'balance' => $balance,
      'notes' => mb_substr(trim($notes), 0, 2000, 'UTF-8'),
      'document_url' => $documentUrl,
      'created_by_id' => Auth::userId(),
      'created_by_name' => mb_substr(Auth::user(), 0, 190, 'UTF-8'),
      'created_at' => date('Y-m-d H:i:s'),
    ]);
  }

  private function headerKey(mixed $value): string
  {
    $text = mb_strtolower(trim((string) $value), 'UTF-8');
    $text = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
    return preg_replace('/[^a-z0-9]+/', '', $text) ?: '';
  }

  private function digits(mixed $value): string
  {
    return preg_replace('/\D+/', '', trim((string) $value)) ?: '';
  }

  private function money(mixed $value): float
  {
    // Las celdas numéricas XLSX ya tienen separador decimal, sin formato local.
    if (is_int($value) || is_float($value)) {
      return (float) $value;
    }
    $text = trim((string) $value);
    if ($text === '' || preg_match('/\d/', $text) !== 1) {
      return 0.0;
    }
    $negative = str_contains($text, '(') && str_contains($text, ')');
    $text = preg_replace('/[^0-9,\.\-]/', '', $text) ?: '0';
    $lastComma = strrpos($text, ',');
    $lastDot = strrpos($text, '.');
    if ($lastComma !== false && $lastDot !== false) {
      if ($lastComma > $lastDot) {
        $text = str_replace('.', '', $text);
        $text = str_replace(',', '.', $text);
      } else {
        $text = str_replace(',', '', $text);
      }
    } elseif ($lastComma !== false) {
      $decimals = strlen($text) - $lastComma - 1;
      $text = in_array($decimals, [1, 2], true) ? str_replace(',', '.', $text) : str_replace(',', '', $text);
    } elseif ($lastDot !== false) {
      $decimals = strlen($text) - $lastDot - 1;
      if (!in_array($decimals, [1, 2], true)) {
        $text = str_replace('.', '', $text);
      }
    }
    $number = is_numeric($text) ? (float) $text : 0.0;
    return $negative ? -abs($number) : $number;
  }

  private function statusFromBalance(float $balance): string
  {
    if ($balance > self::MONEY_TOLERANCE) {
      return 'deuda';
    }
    if ($balance < -self::MONEY_TOLERANCE) {
      return 'saldo_favor';
    }
    return 'al_dia';
  }

  private function spreadsheetDate(string $value): string
  {
    $value = trim($value);
    if ($value === '') {
      return '';
    }
    foreach (['d/m/Y', 'Y-m-d', 'd-m-Y', 'Y-m-d H:i:s'] as $format) {
      $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
      if ($date instanceof \DateTimeImmutable && \DateTimeImmutable::getLastErrors() === false) {
        return $date->format('Y-m-d');
      }
    }
    return '';
  }

  private function ensureSchema(): void
  {
    $charset = 'utf8mb4';
    $collation = 'utf8mb4_unicode_ci';
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->importsTable()}` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `source_filename` VARCHAR(255) NOT NULL,
      `source_hash` CHAR(64) NOT NULL,
      `source_date` DATE NULL,
      `total_rows` INT UNSIGNED NOT NULL DEFAULT 0,
      `total_accounts` INT UNSIGNED NOT NULL DEFAULT 0,
      `active_contracts` INT UNSIGNED NOT NULL DEFAULT 0,
      `matched_contracts` INT UNSIGNED NOT NULL DEFAULT 0,
      `debtors` INT UNSIGNED NOT NULL DEFAULT 0,
      `current_accounts` INT UNSIGNED NOT NULL DEFAULT 0,
      `unmatched_contracts` INT UNSIGNED NOT NULL DEFAULT 0,
      `unmatched_accounts` INT UNSIGNED NOT NULL DEFAULT 0,
      `total_balance` DECIMAL(18,2) NOT NULL DEFAULT 0,
      `uploaded_by_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
      `uploaded_by_name` VARCHAR(190) NOT NULL DEFAULT '',
      `uploaded_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uniq_source_hash` (`source_hash`),
      KEY `idx_uploaded_at` (`uploaded_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}");

    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->portfolioTable()}` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `account_key` VARCHAR(100) NOT NULL,
      `last_import_id` BIGINT UNSIGNED NULL,
      `contract_id` BIGINT UNSIGNED NULL,
      `contract_number` VARCHAR(120) NOT NULL DEFAULT '',
      `property_code` VARCHAR(80) NOT NULL DEFAULT '',
      `tenant_id` BIGINT UNSIGNED NULL,
      `tenant_document` VARCHAR(80) NOT NULL DEFAULT '',
      `tenant_name` VARCHAR(255) NOT NULL DEFAULT '',
      `tenant_email` VARCHAR(255) NOT NULL DEFAULT '',
      `tenant_phone` VARCHAR(80) NOT NULL DEFAULT '',
      `landlord_id` BIGINT UNSIGNED NULL,
      `landlord_name` VARCHAR(255) NOT NULL DEFAULT '',
      `landlord_email` VARCHAR(255) NOT NULL DEFAULT '',
      `landlord_phone` VARCHAR(80) NOT NULL DEFAULT '',
      `property_address` VARCHAR(500) NOT NULL DEFAULT '',
      `balance` DECIMAL(18,2) NULL,
      `previous_balance` DECIMAL(18,2) NULL,
      `status` VARCHAR(30) NOT NULL DEFAULT 'sin_dato',
      `match_status` VARCHAR(30) NOT NULL DEFAULT 'sin_archivo',
      `collection_stage` VARCHAR(30) NOT NULL DEFAULT 'normal',
      `source_detail` VARCHAR(500) NOT NULL DEFAULT '',
      `source_date` DATE NULL,
      `paid_at` DATETIME NULL,
      `stage_changed_at` DATETIME NULL,
      `stage_changed_by` VARCHAR(190) NOT NULL DEFAULT '',
      `last_action_type` VARCHAR(80) NOT NULL DEFAULT '',
      `last_action_at` DATETIME NULL,
      `notes` TEXT NULL,
      `is_current` TINYINT(1) NOT NULL DEFAULT 1,
      `last_imported_at` DATETIME NOT NULL,
      `created_at` DATETIME NOT NULL,
      `updated_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uniq_account_key` (`account_key`),
      KEY `idx_current_status` (`is_current`, `status`),
      KEY `idx_stage` (`collection_stage`),
      KEY `idx_contract` (`contract_id`),
      KEY `idx_property_document` (`property_code`, `tenant_document`)
    ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}");

    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->eventsTable()}` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `portfolio_id` BIGINT UNSIGNED NOT NULL,
      `import_id` BIGINT UNSIGNED NULL,
      `event_type` VARCHAR(80) NOT NULL,
      `previous_balance` DECIMAL(18,2) NULL,
      `balance` DECIMAL(18,2) NULL,
      `notes` TEXT NULL,
      `document_url` TEXT NULL,
      `created_by_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
      `created_by_name` VARCHAR(190) NOT NULL DEFAULT '',
      `created_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      KEY `idx_portfolio_created` (`portfolio_id`, `created_at`),
      KEY `idx_import_event` (`import_id`, `event_type`)
    ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}");
  }

  private function uploadErrorMessage(int $error): string
  {
    return match ($error) {
      UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'El auxiliar de cartera supera el tamaño máximo permitido.',
      UPLOAD_ERR_PARTIAL => 'El auxiliar de cartera se subió parcialmente. Intenta cargarlo de nuevo.',
      UPLOAD_ERR_NO_FILE => 'No se recibió el archivo del auxiliar de cartera.',
      UPLOAD_ERR_NO_TMP_DIR => 'El servidor no tiene disponible la carpeta temporal para recibir el archivo.',
      UPLOAD_ERR_CANT_WRITE => 'El servidor no pudo guardar temporalmente el auxiliar de cartera.',
      UPLOAD_ERR_EXTENSION => 'Una extensión del servidor detuvo la carga del auxiliar de cartera.',
      default => 'No se pudo subir el auxiliar de cartera.',
    };
  }

  private function importsTable(): string { return $this->db->table('scm_collection_imports'); }
  private function portfolioTable(): string { return $this->db->table('scm_collection_portfolio'); }
  private function eventsTable(): string { return $this->db->table('scm_collection_events'); }
  private function contractListsTable(): string { return $this->db->table('scm_collection_contract_lists'); }
  private function contractsTable(): string { return $this->db->table('jet_cct_contratos_arrendamiento'); }
}
