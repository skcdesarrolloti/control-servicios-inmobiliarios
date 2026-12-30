<?php

declare(strict_types=1);

namespace SCM\Support;

use DateTimeImmutable;
use DateTimeZone;
use SCM\Core\Database;

/**
 * Pendientes que nadie reclama y se olvidan: cartas de aumento sin enviar, inventarios y actas sin firma, hojas de cierre
 * sin responder, contratos con la fecha fin vencida y pagarés sin firmar. Solo lee; cada método devuelve grupos listos
 * para los popups de Inicio y el Resumen del día (docs/popups-y-avisos.md).
 *
 * A quién le sale cada uno lo decide AlertAudience: a quien lo hace, a quien supervisa y a dirección en totales.
 */
final class PendingAlerts
{
  /** La carta se avisa desde un mes antes del aniversario del contrato y hasta dos meses después. */
  public const LETTER_DAYS_BEFORE = 30;
  public const LETTER_DAYS_AFTER = 60;
  /** Una carta cuenta para este aniversario si se hizo hasta cuatro meses antes. */
  private const LETTER_VALID_DAYS = 120;
  private const FIRST_YEAR_DAYS = 330;
  /** Documentos más viejos son históricos: se firmaron en papel o en el sistema anterior. */
  public const SIGNATURE_DAYS = 120;
  private const DAY = 86400;

  /** `ends` = al recibirse el inmueble ya no hace falta la firma. */
  private const DOCUMENTS = [
    'inventarios_entrega' => ['table' => 'jet_cct_inventario', 'doc' => 'inventario', 'label' => 'Inventarios sin firma', 'one' => 'Inventario', 'icon' => 'inventory_2', 'ends' => true],
    'actas_entrega' => ['table' => 'jet_cct_actas_de_entrega', 'doc' => 'acta', 'label' => 'Actas de entrega sin firma', 'one' => 'Acta de entrega', 'icon' => 'key', 'ends' => true],
    'actas_revision_desocupacion' => ['table' => 'jet_cct_actas_revision_desocupacion', 'doc' => 'acta_revision', 'label' => 'Actas de revisión sin firma', 'one' => 'Acta de revisión', 'icon' => 'fact_check', 'ends' => true],
    'actas_recibo' => ['table' => 'jet_cct_actas_de_recibo', 'doc' => 'acta_recibo', 'label' => 'Actas de recibo sin firma', 'one' => 'Acta de recibo', 'icon' => 'assignment_return', 'ends' => false],
  ];
  /** Pestañas cuyo permiso deja ver alguna firma pendiente. */
  public const SIGNATURE_TABS = ['inventarios_entrega', 'actas_entrega', 'actas_revision_desocupacion', 'actas_recibo', 'actas_satisfaccion'];

  private SchemaInspector $schema;

  public function __construct(private Database $db, private AlertAudience $audience, private ?int $now = null)
  {
    $this->schema = new SchemaInspector($db);
  }

  /**
   * @param array<string,array<string,mixed>> $exits contratos que ya se van (ContractVacatePlan::byContract)
   * @param callable(array<int,array<string,mixed>>):array<int,list<string>> $missing qué dato falta para la carta
   * @return list<array<string,mixed>>
   */
  public function rentLetters(array $exits, callable $missing, bool $createsLetters): array
  {
    // La carta la hace quien puede generarla, no quien figura en el contrato.
    if ($this->audience->does() && !$createsLetters) return [];
    $table = $this->db->table('jet_cct_cartas_aumento');
    $last = [];
    foreach ($this->db->getResults("SELECT `id_contrato`, `fecha`, `cct_created` FROM `{$table}` WHERE LOWER(TRIM(COALESCE(`tipo_carta`, ''))) = 'aumento de canon' AND COALESCE(`cct_status`, 'publish') = 'publish'") as $letter) {
      $id = (int) trim((string) ($letter['id_contrato'] ?? ''));
      $last[$id] = max($last[$id] ?? 0, self::timestamp($letter['fecha'] ?? 0) ?: self::timestamp($letter['cct_created'] ?? ''));
    }
    $pending = self::pendingLetters($this->activeContracts(), $last, $exits, $this->now());
    if ($pending === []) return [];
    return self::letterGroups($pending, $missing($pending), $this->audience->directs() ? [] : self::allIds($pending));
  }

  /**
   * Contratos entregados cuyo aniversario está en la ventana y aún no tienen carta de canon para él.
   * @param list<array<string,mixed>> $contracts @param array<int,int> $lastLetters _ID => fecha @param array<string,array<string,mixed>> $exits
   * @return list<array<string,mixed>>
   */
  public static function pendingLetters(array $contracts, array $lastLetters, array $exits, int $now): array
  {
    $today = self::day($now);
    $out = [];
    foreach ($contracts as $contract) {
      $id = (int) ($contract['_ID'] ?? 0);
      $end = self::timestamp($contract['fin_contrato'] ?? '');
      if ($end <= 0 || self::leaves($exits, $id)) continue;
      $anniversary = self::anniversary($end, $today);
      if ($anniversary === null) continue;
      $start = self::timestamp($contract['inicio_contrato'] ?? '') ?: self::timestamp($contract['fecha_entrega'] ?? '');
      if ($start > 0 && $anniversary - $start < self::FIRST_YEAR_DAYS * self::DAY) continue;
      if (($lastLetters[$id] ?? 0) >= $anniversary - self::LETTER_VALID_DAYS * self::DAY) continue;
      $out[] = $contract + ['_anniversary' => $anniversary, '_days' => (int) round(($today - $anniversary) / self::DAY)];
    }
    usort($out, static fn(array $a, array $b): int => $a['_anniversary'] <=> $b['_anniversary']);
    return $out;
  }

  /** El aniversario del fin del contrato que cae en la ventana de aviso; null si no hay. */
  private static function anniversary(int $end, int $today): ?int
  {
    $zone = new DateTimeZone('America/Bogota');
    $endDate = (new DateTimeImmutable('@' . $end))->setTimezone($zone);
    $year = (int) (new DateTimeImmutable('@' . $today))->setTimezone($zone)->format('Y');
    foreach ([$year - 1, $year, $year + 1] as $candidate) {
      $month = (int) $endDate->format('n');
      $lastDay = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $candidate, $month), $zone))->format('t');
      $date = (new DateTimeImmutable(sprintf('%04d-%02d-%02d', $candidate, $month, min((int) $endDate->format('j'), $lastDay)), $zone))->getTimestamp();
      $days = (int) round(($date - $today) / self::DAY);
      if ($days <= self::LETTER_DAYS_BEFORE && $days >= -self::LETTER_DAYS_AFTER) return $date;
    }
    return null;
  }

  /**
   * @param list<array<string,mixed>> $pending @param array<int,list<string>> $missing @param list<int> $visible _ID que ve la persona
   * @return list<array<string,mixed>>
   */
  public static function letterGroups(array $pending, array $missing, array $visible): array
  {
    $blocked = count(array_filter($pending, static fn(array $row): bool => ($missing[(int) $row['_ID']] ?? []) !== []));
    $total = count($pending);
    $popup = [
      'popup' => 'Cartas de aumento sin enviar',
      'popup_note' => $total . ($total === 1 ? ' contrato' : ' contratos') . ' sin la carta de aumento de canon de este año.'
        . ($blocked > 0 ? ' ' . ($blocked === $total ? 'Antes de generarlas falta un dato' : 'En ' . $blocked . ' falta un dato') . ' en Contratos por terminar.' : ''),
      'popup_action' => ['label' => 'Ir a Cartas de aumento', 'tab' => 'cartas_aumento'],
      'show_all' => true,
    ];
    $groups = [];
    foreach ([
      ['cartas_aumento_vencidas', 'Ya cumplieron el año', 'El aumento debía avisarse antes', 'mark_email_unread', 'danger', static fn(array $row): bool => $row['_days'] >= 0],
      ['cartas_aumento_proximas', 'Cumplen en los próximos 30 días', 'A tiempo para enviar la carta', 'outgoing_mail', 'warn', static fn(array $row): bool => $row['_days'] < 0],
    ] as [$key, $label, $hint, $icon, $tone, $test]) {
      $items = array_values(array_filter($pending, $test));
      if ($items === []) continue;
      $groups[] = ['key' => $key, 'label' => $label, 'hint' => $hint, 'icon' => $icon, 'tone' => $tone, 'count' => count($items),
        'rows' => array_map(static function (array $row) use ($missing): array {
          $code = self::text($row['contrato'] ?? '') ?: (string) $row['_ID'];
          $lack = $missing[(int) $row['_ID']] ?? [];
          $end = self::timestamp($row['fin_contrato'] ?? '');
          return [
            'date' => self::date((int) $row['_anniversary']),
            'title' => 'Contrato #' . $code . ' · ' . (self::text($row['arrendatario'] ?? '') ?: 'Sin arrendatario'),
            'meta' => implode(' · ', array_filter([$lack !== [] ? 'Falta ' . implode(' y ', $lack) : '', self::place($row)])),
            'badge' => self::when((int) $row['_days'], 'Cumple'),
          ] + ($lack !== [] && $end > 0
            ? ['action' => ['type' => 'url', 'id' => self::endingUrl($end)], 'button' => 'Completar dato']
            : ['action' => ['type' => 'url', 'id' => 'index.php?tab=cartas_aumento&carta_contrato=' . rawurlencode($code)], 'button' => 'Generar carta']);
        }, self::only($items, $visible))] + $popup;
    }
    return $groups;
  }

  /**
   * Contratos entregados con la fecha fin vencida o sin fecha: sin ella no salen en Por terminar ni se les hace la carta.
   * @param array<string,array<string,mixed>> $exits @return list<array<string,mixed>>
   */
  public function staleContracts(array $exits, bool $updatesDates): array
  {
    if ($this->audience->does() && !$updatesDates) return [];
    $stale = self::expiredContracts($this->activeContracts(), $exits, $this->now());
    if ($stale === []) return [];
    $visible = $updatesDates || $this->audience->supervises() ? self::allIds($stale) : [];
    $total = count($stale);
    $groups = [];
    foreach ([
      ['contratos_fecha_vencida', 'Fecha fin vencida', 'Se prorrogaron y no se actualizó', 'event_busy', 'danger', static fn(array $row): bool => $row['_days'] !== null],
      ['contratos_sin_fecha', 'Sin fecha fin', 'No avisan cuándo terminan', 'edit_calendar', 'warn', static fn(array $row): bool => $row['_days'] === null],
    ] as [$key, $label, $hint, $icon, $tone, $test]) {
      $items = array_values(array_filter($stale, $test));
      if ($items === []) continue;
      $groups[] = ['key' => $key, 'label' => $label, 'hint' => $hint, 'icon' => $icon, 'tone' => $tone, 'count' => count($items),
        'popup' => 'Contratos por poner al día',
        'popup_note' => $total . ($total === 1 ? ' contrato entregado' : ' contratos entregados') . ' con la fecha fin vencida o vacía y sin aviso de salida. Si se prorrogó, actualiza la fecha.',
        'popup_action' => $updatesDates ? ['label' => 'Actualizar fechas fin', 'tab' => 'herramienta_fechas_fin'] : ['label' => 'Ver contratos por terminar', 'tab' => 'contracts_ending'],
        'rows' => array_map(static function (array $row): array {
          $end = self::timestamp($row['fin_contrato'] ?? '');
          return [
            'date' => $end > 0 ? self::date($end) : 'Sin fecha',
            'title' => 'Contrato #' . (self::text($row['contrato'] ?? '') ?: (string) $row['_ID']) . ' · ' . (self::text($row['arrendatario'] ?? '') ?: 'Sin arrendatario'),
            'meta' => self::place($row),
            'badge' => $row['_days'] === null ? 'Falta la fecha' : self::when((int) $row['_days'], 'Vence'),
          ] + ($end > 0 ? ['action' => ['type' => 'url', 'id' => self::endingUrl($end)], 'button' => 'Ver contrato'] : []);
        }, self::only($items, $visible))];
    }
    return $groups;
  }

  /** @param list<array<string,mixed>> $contracts @param array<string,array<string,mixed>> $exits @return list<array<string,mixed>> */
  public static function expiredContracts(array $contracts, array $exits, int $now): array
  {
    $today = self::day($now);
    $out = [];
    foreach ($contracts as $contract) {
      if (self::leaves($exits, (int) ($contract['_ID'] ?? 0))) continue;
      $end = self::timestamp($contract['fin_contrato'] ?? '');
      if ($end > 0 && self::day($end) >= $today) continue;
      $out[] = $contract + ['_days' => $end > 0 ? (int) round(($today - self::day($end)) / self::DAY) : null];
    }
    usort($out, static fn(array $a, array $b): int => (int) ($b['_days'] ?? -1) <=> (int) ($a['_days'] ?? -1));
    return $out;
  }

  /**
   * Inventarios y actas sin firma: lo que no se ha enviado y lo enviado que nadie ha firmado.
   * A quien lo hizo le salen todos los suyos; a quien supervisa, los que ya llevan $supervisorDays días.
   * @param list<string> $documents qué documentos revisar @param list<string> $tabs pestañas que ve el cargo @return list<array<string,mixed>>
   */
  public function signatures(array $documents, array $tabs, bool $canOpenCase, int $supervisorDays): array
  {
    [$links, $sent] = $this->signatureLinks();
    $groups = [];
    $add = function (string $tab, array $config, array $found, array $expires) use (&$groups, $tabs, $canOpenCase, $supervisorDays): void {
      $found = $this->audience->does() ? $this->mine($found) : self::waiting($found, $supervisorDays, $this->now());
      if ($found === []) return;
      $group = self::signatureGroup($tab, $config, $found, $expires, $this->audience->directs() ? [] : self::allIds($found), $canOpenCase, $this->now());
      if (!in_array($tab, $tabs, true)) unset($group['open_tab']);
      $groups[] = $group;
    };
    foreach (self::DOCUMENTS as $tab => $config) {
      if (!in_array($tab, $documents, true)) continue;
      $dates = $sent[$config['doc']] ?? [];
      $found = array_map(static fn(array $row): array => $row + ['_sent' => $dates[(int) $row['_ID']] ?? 0], $this->unsignedDocuments($config));
      $add($tab, $config, $found, $links[$config['doc']] ?? []);
    }
    if (in_array('actas_satisfaccion', $documents, true) && ($acts = $this->unsignedCompletionActs()) !== []) {
      $config = ['label' => 'Actas de satisfacción sin firma', 'one' => 'Acta de satisfacción', 'icon' => 'thumb_up'];
      $add('actas_satisfaccion', $config, $acts, array_column($acts, 'expires_at', '_ID'));
    }
    $total = array_sum(array_column($groups, 'count'));
    return array_map(static fn(array $group): array => $group + [
      'popup' => 'Firmas pendientes',
      'popup_note' => $total . ($total === 1 ? ' documento' : ' documentos') . ' de los últimos ' . self::SIGNATURE_DAYS . ' días sin firma: falta enviarlos o que los firmen.',
    ], $groups);
  }

  /**
   * Documentos que ya le salen a quien supervisa: los enviados cuentan desde el envío y los demás desde que se hicieron.
   * @param list<array<string,mixed>> $documents @return list<array<string,mixed>>
   */
  public static function waiting(array $documents, int $days, int $now): array
  {
    return array_values(array_filter($documents, static function (array $row) use ($days, $now): bool {
      $since = self::text($row['estado_firma'] ?? '') === 'Enviado' ? (int) ($row['_sent'] ?? 0) : 0;
      if ($since <= 0) $since = self::timestamp($row['cct_created'] ?? '') ?: self::timestamp($row['fecha'] ?? '');
      return $since <= 0 || self::day($now) - self::day($since) >= $days * self::DAY;
    }));
  }

  /**
   * @param array<string,mixed> $config @param list<array<string,mixed>> $documents @param array<int,int> $links _ID => vencimiento del enlace
   * @param list<int> $visible @return array<string,mixed>
   */
  public static function signatureGroup(string $tab, array $config, array $documents, array $links, array $visible, bool $canOpenCase, int $now): array
  {
    $state = static fn(array $row): string => self::text($row['estado_firma'] ?? '') ?: 'No enviado';
    $sent = count(array_filter($documents, static fn(array $row): bool => $state($row) === 'Enviado'));
    $unsent = count($documents) - $sent;
    return [
      'key' => 'firma_' . $tab, 'label' => $config['label'], 'icon' => $config['icon'], 'tone' => 'warn', 'count' => count($documents),
      'hint' => implode(' · ', array_filter([$unsent > 0 ? $unsent . ' sin enviar' : '', $sent > 0 ? $sent . ' por firmar' : ''])),
      'open_tab' => $tab,
      'rows' => array_map(static function (array $row) use ($config, $links, $canOpenCase, $now, $state): array {
        $id = (int) $row['_ID'];
        $ticket = (int) ($row['id_ticket'] ?? 0);
        $created = self::timestamp($row['cct_created'] ?? '') ?: self::timestamp($row['fecha'] ?? '');
        $days = $created > 0 ? max(0, (int) floor((self::day($now) - self::day($created)) / self::DAY)) : 0;
        $status = match ($state($row)) {
          'Enviado' => isset($links[$id]) && $links[$id] < $now ? 'Enlace vencido' : 'Enviado, sin firmar',
          'Anulado' => 'Firma anulada',
          default => 'Sin enviar a firma',
        };
        return [
          'date' => $created > 0 ? self::date($created) : '-',
          'title' => $config['one'] . ' #' . $id . ' · ' . (self::text($row['firmante_nombre'] ?? '') ?: self::text($row['arrendatario'] ?? '') ?: self::text($row['direccion'] ?? '')),
          'meta' => implode(' · ', array_filter([self::place($row), self::text($row['creador'] ?? '') !== '' ? 'Hizo ' . self::text($row['creador']) : ''])),
          'badge' => $status . ($days > 0 ? ' · ' . $days . ($days === 1 ? ' día' : ' días') : ' · hoy'),
        ] + ($canOpenCase && $ticket > 0 ? ['action' => ['type' => 'case', 'id' => $ticket], 'button' => 'Ver caso'] : []);
      }, self::only($documents, $visible)),
    ];
  }

  /** Hojas de cierre: a quien revisa, las que esperan la revisión; a quien responde, las ya revisadas. @return list<array<string,mixed>> */
  public function closingSheets(bool $reviews, bool $responds): array
  {
    $table = $this->db->table('jet_cct_cierres');
    $rows = $this->db->getResults(
      "SELECT `_ID`, `estado`, `fecha`, `cct_created`, `direccion`, `arrendatario`, `id_inmueble`, `creador` FROM `{$table}`
       WHERE COALESCE(`cct_status`, 'publish') = 'publish' AND TRIM(COALESCE(`estado`, '')) IN (?, ?) ORDER BY `_ID` ASC",
      [\SCM\Modules\ClosingSheets\ClosingSheetService::STATUS_NEW, \SCM\Modules\ClosingSheets\ClosingSheetWorkflow::STATUS_REVIEWED]
    );
    $groups = [];
    foreach ([
      [\SCM\Modules\ClosingSheets\ClosingSheetService::STATUS_NEW, 'cierres_por_revisar', 'Por revisar servicios', 'Antes de la ocupación', 'bolt', $reviews],
      [\SCM\Modules\ClosingSheets\ClosingSheetWorkflow::STATUS_REVIEWED, 'cierres_por_responder', 'Por aprobar o no aprobar', 'Ya tienen la revisión', 'handshake', $responds],
    ] as [$status, $key, $label, $hint, $icon, $does]) {
      if ($this->audience->does() && !$does) continue;
      $items = array_values(array_filter($rows, static fn(array $row): bool => self::text($row['estado'] ?? '') === $status));
      if ($items === []) continue;
      $now = $this->now();
      $groups[] = ['key' => $key, 'label' => $label, 'hint' => $hint, 'icon' => $icon, 'tone' => 'warn', 'count' => count($items),
        'popup' => 'Hojas de cierre',
        'popup_action' => ['label' => 'Ir a Hojas de cierre', 'tab' => 'hojas_cierre'],
        'rows' => array_map(static function (array $row) use ($now): array {
          $created = self::timestamp($row['cct_created'] ?? '') ?: self::timestamp($row['fecha'] ?? '');
          $property = self::text($row['id_inmueble'] ?? '');
          return ['date' => $created > 0 ? self::date($created) : '-', 'title' => 'Hoja #' . (int) $row['_ID'] . ' · ' . (self::text($row['arrendatario'] ?? '') ?: 'Sin arrendatario'),
            'meta' => implode(' · ', array_filter([$property !== '' ? 'Inmueble ' . $property : '', self::text($row['direccion'] ?? ''), self::text($row['creador'] ?? '')])),
            'badge' => $created > 0 ? self::when((int) round((self::day($now) - self::day($created)) / self::DAY), 'Creada') : 'Pendiente'];
        }, $does || $this->audience->supervises() ? $items : [])];
    }
    $total = array_sum(array_column($groups, 'count'));
    return array_map(static fn(array $group): array => $group + ['popup_note' => $total . ' hoja(s) de cierre esperan revisión o respuesta; sin ella el negocio no avanza.'], $groups);
  }

  /** Pagarés enviados al propietario y sin firmar. @return list<array<string,mixed>> */
  public function promissoryNotes(): array
  {
    $table = $this->db->table('scm_owner_credit_promissory');
    if (!$this->schema->tableExists($table)) return [];
    $now = $this->now();
    $rows = $this->db->getResults("SELECT `id`, `owner_name`, `credit_id`, `expires_at`, `created_at` FROM `{$table}` WHERE `status` = 'pendiente' ORDER BY `created_at` ASC");
    if ($rows === []) return [];
    return [['key' => 'pagares_sin_firmar', 'label' => 'Pagarés sin firmar', 'hint' => 'Enviados al propietario', 'icon' => 'signature', 'tone' => 'warn', 'count' => count($rows),
      'popup' => 'Créditos a propietarios', 'popup_action' => ['label' => 'Ir a Créditos', 'tab' => 'credito_propietario'],
      'rows' => array_map(static fn(array $row): array => [
        'date' => self::date((int) $row['created_at']),
        'title' => 'Pagaré #' . (int) $row['id'] . ' · ' . self::text($row['owner_name'] ?? ''),
        'meta' => (int) $row['credit_id'] > 0 ? 'Crédito #' . (int) $row['credit_id'] : 'Sin crédito enlazado',
        'badge' => (int) $row['expires_at'] < $now ? 'Enlace vencido' : 'Espera la firma',
      ], $rows)]];
  }

  /** @return list<array<string,mixed>> */
  private function activeContracts(): array
  {
    if ($this->contracts !== null) return $this->contracts;
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    return $this->contracts = $this->db->getResults(
      "SELECT `_ID`, `contrato`, `inmueble`, `direccion`, `arrendatario`, `inicio_contrato`, `fecha_entrega`, `fin_contrato`, `id_empleado` FROM `{$table}`
       WHERE LOWER(TRIM(COALESCE(`estado`, ''))) = 'entregado' AND COALESCE(`cct_status`, 'publish') = 'publish'"
    );
  }

  /** @var list<array<string,mixed>>|null */
  private ?array $contracts = null;

  /** @param array<string,mixed> $config @return list<array<string,mixed>> */
  private function unsignedDocuments(array $config): array
  {
    $table = $this->db->table($config['table']);
    if (!$this->schema->columnExists($table, 'estado_firma')) return [];
    $where = ["COALESCE(t.`cct_status`, 'publish') = 'publish'", "TRIM(COALESCE(t.`estado_firma`, '')) <> 'Firmado'", 't.`cct_created` >= ?'];
    // Desistido: la entrega o el recibo no se hizo.
    $where[] = "LOWER(TRIM(COALESCE(k.`estado_administrativo`, ''))) <> 'desistido'";
    if ($config['ends']) $where[] = "LOWER(TRIM(COALESCE(c.`estado`, ''))) NOT IN ('recibido', 'desistido')";
    if ($config['doc'] === 'inventario') $where[] = "TRIM(COALESCE(t.`tipo_inventario`, '')) <> 'Anterior'";
    if ($this->schema->columnExists($table, 'recibido_con_aseguradora')) $where[] = "LOWER(TRIM(COALESCE(t.`recibido_con_aseguradora`, ''))) <> 'si'";
    $signer = $this->schema->columnExists($table, 'firmante_nombre') ? 't.`firmante_nombre`' : "'' AS `firmante_nombre`";
    return $this->db->getResults(
      "SELECT t.`_ID`, t.`estado_firma`, {$signer}, t.`fecha`, t.`cct_created`, t.`cct_author_id`, t.`id_ticket`, t.`creador`,
              COALESCE(NULLIF(t.`contrato`, ''), c.`contrato`) AS `contrato`, COALESCE(NULLIF(t.`inmueble`, ''), c.`inmueble`) AS `inmueble`,
              t.`direccion`, COALESCE(NULLIF(t.`arrendatario`, ''), c.`arrendatario`) AS `arrendatario`, k.`id_empleado` AS `caso_empleado`
       FROM `{$table}` t
       LEFT JOIN `{$this->db->table('jet_cct_contratos_arrendamiento')}` c ON c.`_ID` = t.`id_contrato`
       LEFT JOIN `{$this->db->table('jet_cct_tickets')}` k ON k.`_ID` = t.`id_ticket`
       WHERE " . implode(' AND ', $where) . ' ORDER BY t.`cct_created` ASC',
      [date('Y-m-d H:i:s', $this->now() - self::SIGNATURE_DAYS * self::DAY)]
    );
  }

  /** @return list<array<string,mixed>> */
  private function unsignedCompletionActs(): array
  {
    $table = $this->db->table('scm_ticket_completion_acts');
    if (!$this->schema->tableExists($table)) return [];
    return $this->db->getResults(
      "SELECT a.`id` AS `_ID`, 'Enviado' AS `estado_firma`, '' AS `firmante_nombre`, a.`created_at` AS `cct_created`, a.`expires_at`, a.`ticket_pk` AS `id_ticket`,
              k.`id_inmueble` AS `inmueble`, k.`direccion`, k.`asunto` AS `arrendatario`, k.`id_empleado` AS `caso_empleado`
       FROM `{$table}` a LEFT JOIN `{$this->db->table('jet_cct_tickets')}` k ON k.`_ID` = a.`ticket_pk`
       WHERE a.`status` = 'pending' ORDER BY a.`created_at` ASC"
    );
  }

  /** Enlace de firma vigente por documento. @return array{0:array<string,array<int,int>>,1:array<string,array<int,int>>} vencimiento y fecha de envío */
  private function signatureLinks(): array
  {
    $table = $this->db->table('scm_delivery_signatures');
    if (!$this->schema->tableExists($table)) return [[], []];
    $links = $sent = [];
    foreach ($this->db->getResults("SELECT `doc`, `record_id`, `expires_at`, `created_at` FROM `{$table}` WHERE `status` = 'pendiente' ORDER BY `id` ASC") as $row) {
      $links[(string) $row['doc']][(int) $row['record_id']] = (int) $row['expires_at'];
      $sent[(string) $row['doc']][(int) $row['record_id']] = self::timestamp($row['created_at']);
    }
    return [$links, $sent];
  }

  /**
   * Documentos de la persona: los que hizo; si quien lo hizo ya no trabaja aquí o no se sabe, quien lleva el caso.
   * @param list<array<string,mixed>> $documents @return list<array<string,mixed>>
   */
  private function mine(array $documents): array
  {
    return $this->audience->rows('firma', array_map(function (array $row): array {
      $people = array_filter([self::text($row['cct_author_id'] ?? ''), self::text($row['caso_empleado'] ?? '')], fn(string $id): bool => $this->audience->isActive($id));
      return $row + ['responsable_actual' => (string) reset($people)];
    }, $documents));
  }

  /** @param list<array<string,mixed>> $items @return list<int> */
  private static function allIds(array $items): array
  {
    return array_map(static fn(array $row): int => (int) $row['_ID'], $items);
  }

  /** @param list<array<string,mixed>> $items @param list<int> $visible @return list<array<string,mixed>> */
  private static function only(array $items, array $visible): array
  {
    return array_values(array_filter($items, static fn(array $row): bool => in_array((int) $row['_ID'], $visible, true)));
  }

  /** @param array<string,array<string,mixed>> $exits */
  private static function leaves(array $exits, int $contractId): bool
  {
    return !empty($exits[(string) $contractId]['abierto']);
  }

  private static function endingUrl(int $end): string
  {
    $date = (new DateTimeImmutable('@' . $end))->setTimezone(new DateTimeZone('America/Bogota'));
    return 'index.php?tab=contracts_ending&ending_year=' . $date->format('Y') . '&ending_month=' . $date->format('n');
  }

  /** @param array<string,mixed> $row */
  private static function place(array $row): string
  {
    $property = self::text($row['inmueble'] ?? '');
    if (strcasecmp($property, 'No asignado') === 0) $property = '';
    return implode(' · ', array_filter([$property !== '' ? 'Inmueble ' . $property : '', self::text($row['direccion'] ?? '')]));
  }

  private static function when(int $days, string $verb): string
  {
    if ($days === 0) return $verb . ' hoy';
    $label = abs($days) . (abs($days) === 1 ? ' día' : ' días');
    return $days > 0 ? 'Hace ' . $label : $verb . ' en ' . $label;
  }

  private function now(): int
  {
    return $this->now ?? time();
  }

  private static function day(int $timestamp): int
  {
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('America/Bogota'))->setTime(0, 0)->getTimestamp();
  }

  private static function date(int $timestamp): string
  {
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y');
  }

  /** Los CCT guardan segundos, milisegundos o fecha escrita. @param mixed $value */
  private static function timestamp($value): int
  {
    $value = trim((string) $value);
    if ($value === '' || str_starts_with($value, '0000')) return 0;
    if (is_numeric($value)) return max(0, (int) ((float) $value > 9999999999 ? (float) $value / 1000 : (float) $value));
    return max(0, (int) strtotime($value));
  }

  /** @param mixed $value */
  private static function text($value): string
  {
    return trim((string) $value);
  }
}
