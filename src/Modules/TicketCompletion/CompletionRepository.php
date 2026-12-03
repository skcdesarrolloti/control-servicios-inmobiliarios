<?php

declare(strict_types=1);

namespace SCM\Modules\TicketCompletion;

use SCM\Core\Database;
use SCM\Support\SchemaInspector;

final class CompletionRepository
{
  public readonly SchemaInspector $schema;

  public function __construct(public readonly Database $db, ?SchemaInspector $schema = null)
  {
    $this->schema = $schema ?? new SchemaInspector($db);
  }

  public function table(): string
  {
    return $this->db->table('scm_ticket_completion_acts');
  }

  public function schemaSql(): string
  {
    return 'CREATE TABLE IF NOT EXISTS `' . $this->table() . '` (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
      ticket_pk BIGINT UNSIGNED NOT NULL,
      legacy_act_id BIGINT UNSIGNED NULL,
      active_slot TINYINT UNSIGNED DEFAULT 1,
      status VARCHAR(16) NOT NULL DEFAULT \'pending\',
      payload_json MEDIUMTEXT NOT NULL,
      payload_hash CHAR(64) NOT NULL,
      token_nonce CHAR(64) NOT NULL,
      expires_at BIGINT NOT NULL,
      created_at BIGINT NOT NULL,
      signed_at BIGINT NULL,
      signed_json TEXT NULL,
      otp_json TEXT NULL,
      delivery_json TEXT NULL,
      signed_pdf MEDIUMBLOB NULL,
      pdf_hash CHAR(64) NULL,
      pdf_hmac CHAR(64) NULL,
      report_id BIGINT UNSIGNED NULL,
      invitation_queued_at BIGINT NULL,
      cancelled_at BIGINT NULL,
      cancellation_reason TEXT NULL,
      UNIQUE KEY one_active_act (ticket_pk, active_slot),
      UNIQUE KEY one_legacy_act (legacy_act_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
  }

  public function requireSchema(): void
  {
    $required = [
      $this->table() => ['payload_json', 'payload_hash', 'token_nonce', 'active_slot', 'report_id', 'otp_json', 'delivery_json', 'signed_pdf', 'pdf_hash', 'pdf_hmac'],
      $this->db->table('jet_cct_tickets') => ['_ID', 'estado', 'estado_administrativo', 'id_acta_satisfaccion', 'estado_acta_satisfaccion'],
      $this->db->table('jet_cct_actas_de_satisfaccion') => ['_ID', 'id_ticket', 'observaciones'],
      $this->db->table('jet_cct_reportes_administrativos') => ['_ID', 'id_ticket', 'descripcion', 'valor', 'exportado', 'fue_pagado'],
      $this->db->table('jet_cct_historial_del_ticket') => ['_ID', 'id_ticket', 'respuesta'],
    ];
    foreach ($required as $table => $columns) {
      if (array_diff($columns, $this->schema->getTableColumns($table))) {
        throw new \DomainException('El módulo de actas requiere preparar su esquema. Ejecuta bin/migrate-ticket-completion.php.');
      }
    }
    $engines = $this->db->getCol('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(',', array_fill(0, count($required), '?')) . ')', array_keys($required));
    foreach ($engines as $engine) {
      if (strcasecmp((string) $engine, 'InnoDB') !== 0) {
        throw new \DomainException('Las tablas del acta deben usar InnoDB para guardar firma, cierre y reporte de forma atómica.');
      }
    }
  }

  /** CLI-only additive migration; never alter historical payloads or signatures. */
  public function migrate(): void
  {
    $this->db->pdo()->exec($this->schemaSql());
    $columns = $this->db->getCol('DESCRIBE `' . $this->table() . '`');
    foreach (['otp_json' => 'TEXT', 'delivery_json' => 'TEXT', 'signed_pdf' => 'MEDIUMBLOB', 'pdf_hash' => 'CHAR(64)', 'pdf_hmac' => 'CHAR(64)'] as $name => $type) {
      if (!in_array($name, $columns, true)) {
        $this->db->pdo()->exec('ALTER TABLE `' . $this->table() . '` ADD COLUMN `' . $name . '` ' . $type . ' NULL');
      }
    }
  }

  public function ticket(int $id, bool $lock = false): array
  {
    $row = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE _ID = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    if (!$row) {
      throw new \DomainException('Caso no encontrado.');
    }
    return $row;
  }

  public function act(int $id): array
  {
    $row = $id > 0 ? $this->db->getRow('SELECT * FROM `' . $this->table() . '` WHERE id = ?', [$id]) : null;
    if (!$row) {
      throw new \DomainException('Acta no disponible.');
    }
    return $row;
  }

  /** Acta vigente principal del caso: la pendiente de firma si la hay; si no, la firmada más reciente. */
  public function active(int $ticketId): ?array
  {
    return $this->activeActs($ticketId)[0] ?? null;
  }

  /**
   * Actas vigentes del caso (pendientes o firmadas). Un caso con varias cotizaciones tiene una por cotización,
   * cada una con su propio `active_slot` (1, 2, 3…); NULL significa anulada, archivada o reemplazada.
   *
   * @return array<int,array<string,mixed>>
   */
  public function activeActs(int $ticketId): array
  {
    // A current read is needed inside transactions that may have started before another act was committed.
    return $this->db->getResults('SELECT * FROM `' . $this->table() . "` WHERE ticket_pk = ? AND active_slot IS NOT NULL ORDER BY CASE status WHEN 'pending' THEN 0 ELSE 1 END, id DESC" . ($this->db->pdo()->inTransaction() ? ' FOR UPDATE' : ''), [$ticketId]);
  }

  /**
   * Cotizaciones del caso que siguen en curso (sin desaprobar y sin trabajo finalizado), sin contar `$excludeQuoteIds`.
   * Solo aplica cuando el caso tiene cotizaciones adicionales: sin ellas el acta cierra el caso como siempre.
   *
   * @return string[]
   */
  public function quotesInCourse(array $ticket, string $excludeQuoteIds): array
  {
    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (!$this->schema->tableExists($table) || array_diff(['_ID', 'id_ticket', 'estado', 'categoria_cotizacion'], $this->schema->getTableColumns($table))) {
      return [];
    }
    $ticketKeys = array_values(array_unique(array_filter([
      trim((string) ($ticket['_ID'] ?? '')),
      trim((string) ($ticket['id_ticket'] ?? '')),
    ], static fn(string $value): bool => $value !== '')));
    if ($ticketKeys === []) {
      return [];
    }
    // Trabajo finalizado = la cotización ya tiene su acta firmada (`id_acta_satisfaccion`, que se retira si el acta se reabre).
    $workState = $this->schema->columnExists($table, 'estado_trabajo') ? '`estado_trabajo`' : "''";
    $actRef = $this->schema->columnExists($table, 'id_acta_satisfaccion') ? '`id_acta_satisfaccion`' : "''";
    $rows = $this->db->getResults(
      "SELECT `_ID`, `categoria_cotizacion`, {$workState} AS estado_trabajo, {$actRef} AS id_acta_satisfaccion FROM `{$table}` WHERE TRIM(COALESCE(`id_ticket`, '')) IN (" . implode(',', array_fill(0, count($ticketKeys), '?')) . ") AND LOWER(TRIM(COALESCE(`estado`, ''))) NOT IN ('desaprobada','eliminada','anulada') ORDER BY `_ID`",
      $ticketKeys
    );
    $hasAdditional = false;
    $open = [];
    $excluded = $this->numericIds($excludeQuoteIds);
    foreach ($rows as $row) {
      $hasAdditional = $hasAdditional || strcasecmp(trim((string) $row['categoria_cotizacion']), 'Adicional') === 0;
      $id = (string) (int) $row['_ID'];
      $finished = strcasecmp(trim((string) $row['estado_trabajo']), 'Trabajo finalizado') === 0 || $this->numericIds((string) $row['id_acta_satisfaccion']) !== [];
      if (!in_array($id, $excluded, true) && !$finished) {
        $open[] = $id;
      }
    }
    return $hasAdditional ? $open : [];
  }

  public function history(int $ticketId): array
  {
    return $this->db->getResults('SELECT * FROM `' . $this->table() . '` WHERE ticket_pk = ? ORDER BY CASE WHEN active_slot IS NOT NULL THEN 0 ELSE 1 END, id DESC', [$ticketId]);
  }

  public function insertLegacy(string $table, array $data): int
  {
    $table = $this->db->table($table);
    $data = $this->schema->filterTableData($table, $data);
    if (!$data || !$this->db->insert($table, $data)) {
      throw new \RuntimeException('No se pudo guardar el registro del acta.');
    }
    return (int) $this->db->lastInsertId();
  }

  public function updateTicket(int $id, array $data): void
  {
    $table = $this->db->table('jet_cct_tickets');
    $data['fecha_actualizacion'] = time();
    $data['cct_modified'] = date('Y-m-d H:i:s');
    $this->db->update($table, $this->schema->filterTableData($table, $data), ['_ID' => $id]);
  }

  /** Keep only real legacy acts when restoring an older ticket snapshot. */
  public function survivingLegacyActIds(string $ids): string
  {
    $values = $this->numericIds($ids);
    if (!$values) return '';
    $table = $this->db->table('jet_cct_actas_de_satisfaccion');
    $found = $this->db->getCol('SELECT `_ID` FROM `' . $table . '` WHERE `_ID` IN (' . implode(',', array_fill(0, count($values), '?')) . ')', $values);
    return implode(',', array_values(array_intersect($values, array_map('strval', $found))));
  }

  /** Remove this exact legacy ID, preserving links to other acts and quote approval. */
  public function unlinkDeletedLegacyAct(int $legacyId): void
  {
    if ($legacyId <= 0) return;
    foreach (['jet_cct_tickets', 'jet_cct_cotizacion_mantenimiento'] as $name) {
      $table = $this->db->table($name);
      if (!$this->schema->tableExists($table) || !$this->schema->columnExists($table, 'id_acta_satisfaccion')) continue;
      $rows = $this->db->getResults("SELECT * FROM `{$table}` WHERE FIND_IN_SET(?, REPLACE(COALESCE(`id_acta_satisfaccion`, ''), ' ', '')) > 0 FOR UPDATE", [(string) $legacyId]);
      foreach ($rows as $row) {
        $remaining = array_values(array_diff($this->numericIds((string) $row['id_acta_satisfaccion']), [(string) $legacyId]));
        $update = ['id_acta_satisfaccion' => implode(',', $remaining)];
        if (!$remaining) {
          $update += ['estado_acta_satisfaccion' => 'No', 'estado_acta_cotizacion_mantenimiento' => 'No', 'final_trabajo' => ''];
          if ($name === 'jet_cct_cotizacion_mantenimiento' && ($row['estado_trabajo'] ?? '') === 'Trabajo finalizado') $update['estado_trabajo'] = '';
        }
        $update += ['fecha_actualizacion' => time(), 'cct_modified' => date('Y-m-d H:i:s')];
        $this->db->update($table, $this->schema->filterTableData($table, $update), ['_ID' => (int) $row['_ID']]);
      }
    }
  }

  /** A replacement act or corrective review can still use these same photos. */
  public function unreferencedActPhotos(array $photos): array
  {
    return array_values(array_filter($photos, function (array $photo): bool {
      $name = (string) ($photo['name'] ?? '');
      if ($name === '' || basename($name) !== $name) return false;
      $needle = '%' . $this->db->escapeLike($name) . '%';
      foreach (['scm_ticket_completion_acts'=>['payload_json'], 'jet_cct_actas_de_satisfaccion'=>['registro_fotografico'], 'jet_cct_revision_correctiva'=>['evaluacion_de_danos','registro_foto_dano'], 'jet_cct_revision_preventiva'=>['evaluacion_de_danos']] as $tableName=>$columns) {
        $table = $this->db->table($tableName);
        if (!$this->schema->tableExists($table)) continue;
        foreach ($columns as $column) {
          if ($this->schema->columnExists($table, $column) && $this->db->getVar("SELECT 1 FROM `{$table}` WHERE `{$column}` LIKE ? LIMIT 1", [$needle])) return false;
        }
      }
      return true;
    }));
  }

  /**
   * La firma de esta acta confirma que la solucion se ejecuto sin aprobar la
   * cotizacion de mantenimiento. Actualiza todas las cotizaciones vinculadas
   * dentro de la misma transaccion que cierra el ticket.
   *
   * @return string[] Identificadores de las cotizaciones encontradas.
   */
  public function disapproveMaintenanceQuotes(array $ticket, int $actId, int $signedAt): array
  {
    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (!$this->schema->tableExists($table)) {
      return [];
    }

    $idColumn = $this->schema->detectFirstExistingColumn($table, ['_ID', 'id_cotizacion_mantenimiento', 'id_cotizacion', 'id']);
    if ($idColumn === '') {
      return [];
    }

    $quoteIds = $this->numericIds((string) ($ticket['id_cotizacion_mantenimiento'] ?? $ticket['id_cotizacion'] ?? ''));
    $rows = $quoteIds === [] ? [] : $this->lockedQuotesByIds($table, $idColumn, $quoteIds);

    // Some historical tickets did not persist the quote ID on the ticket. In
    // that case use the quote's ticket relation, preferring the public ticket
    // number because that is the convention used by the maintenance module.
    if ($rows === [] && $this->schema->columnExists($table, 'id_ticket')) {
      $logicalTicket = trim((string) ($ticket['id_ticket'] ?? ''));
      if ($logicalTicket !== '') {
        $rows = $this->db->getResults("SELECT * FROM `{$table}` WHERE `id_ticket` = ? FOR UPDATE", [$logicalTicket]);
      }
      if ($rows === [] && (int) ($ticket['_ID'] ?? 0) > 0 && $logicalTicket !== (string) $ticket['_ID']) {
        $rows = $this->db->getResults("SELECT * FROM `{$table}` WHERE `id_ticket` = ? FOR UPDATE", [(int) $ticket['_ID']]);
      }
    }

    if ($rows === []) {
      return [];
    }

    $update = $this->schema->filterTableData($table, [
      'estado' => 'Desaprobada',
      'estado_cotizacion_mantenimiento' => 'Desaprobada',
      'estado_respuesta_cotizacion_mantenimiento' => 'Desaprobada',
      'estado_respuesta' => 'Desaprobada',
      'respuesta' => 'Desaprobada',
      // Preserve the existing business value (including its historical spelling)
      // because filters and notification templates already depend on it.
      'motivo' => 'Ejecucción por cuenta propia',
      'observacion_respuesta' => 'Cotización desaprobada automáticamente al firmarse el acta de satisfacción #' . $actId . '. La solución se realizó sin aprobar esta cotización.',
      'fecha_respuesta' => $signedAt,
      'fecha_respuesta_cotizacion_mantenimiento' => $signedAt,
      'tuvo_seguimiento' => 'Si',
      'fecha_seguimiento' => $signedAt,
      'fecha_actualizacion' => $signedAt,
      'cct_modified' => date('Y-m-d H:i:s', $signedAt),
    ]);

    $updatedIds = [];
    foreach ($rows as $row) {
      $quoteId = trim((string) ($row[$idColumn] ?? ''));
      if ($quoteId === '' || isset($updatedIds[$quoteId])) {
        continue;
      }
      $this->db->update($table, $update, [$idColumn => $quoteId]);
      $updatedIds[$quoteId] = true;
    }
    return array_keys($updatedIds);
  }

  /**
   * La firma de un acta originada en una cotización ya aprobada confirma el
   * trabajo realizado. No cambia el estado/aprobación de la cotización: solo
   * registra el trabajo finalizado y la vincula al acta legacy firmada.
   *
   * @return string[] Identificadores de las cotizaciones encontradas.
   */
  public function finalizeApprovedMaintenanceQuotes(array $ticket, string $quoteId, int $legacyActId, int $signedAt): array
  {
    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (!$this->schema->tableExists($table)) {
      return [];
    }

    $idColumn = $this->schema->detectFirstExistingColumn($table, ['_ID', 'id_cotizacion_mantenimiento', 'id_cotizacion', 'id']);
    if ($idColumn === '') {
      return [];
    }

    $quoteIds = $this->numericIds($quoteId);
    if ($quoteIds === []) {
      $quoteIds = $this->numericIds((string) ($ticket['id_cotizacion_mantenimiento'] ?? $ticket['id_cotizacion'] ?? ''));
    }
    $rows = $quoteIds === [] ? [] : $this->lockedQuotesByIds($table, $idColumn, $quoteIds);

    if ($rows === [] && $this->schema->columnExists($table, 'id_ticket')) {
      $logicalTicket = trim((string) ($ticket['id_ticket'] ?? ''));
      if ($logicalTicket !== '') {
        $rows = $this->db->getResults("SELECT * FROM `{$table}` WHERE `id_ticket` = ? FOR UPDATE", [$logicalTicket]);
      }
      if ($rows === [] && (int) ($ticket['_ID'] ?? 0) > 0 && $logicalTicket !== (string) $ticket['_ID']) {
        $rows = $this->db->getResults("SELECT * FROM `{$table}` WHERE `id_ticket` = ? FOR UPDATE", [(int) $ticket['_ID']]);
      }
    }

    if ($rows === []) {
      return [];
    }

    $update = $this->schema->filterTableData($table, [
      'estado_trabajo' => 'Trabajo finalizado',
      'id_acta_satisfaccion' => $legacyActId,
      'final_trabajo' => $signedAt,
      'fecha_actualizacion' => $signedAt,
      'cct_modified' => date('Y-m-d H:i:s', $signedAt),
    ]);

    $updatedIds = [];
    foreach ($rows as $row) {
      $rowId = trim((string) ($row[$idColumn] ?? ''));
      if ($rowId === '' || isset($updatedIds[$rowId])) {
        continue;
      }
      $this->db->update($table, $update, [$idColumn => $rowId]);
      $updatedIds[$rowId] = true;
    }
    return array_keys($updatedIds);
  }

  public function isApprovedMaintenanceQuoteForTicket(array $ticket, string $quoteId): bool
  {
    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (!$this->schema->tableExists($table)) {
      return false;
    }

    $idColumn = $this->schema->detectFirstExistingColumn($table, ['_ID', 'id_cotizacion_mantenimiento', 'id_cotizacion', 'id']);
    if ($idColumn === '') {
      return false;
    }

    $ids = $this->numericIds($quoteId);
    if ($ids === []) {
      return false;
    }
    $rows = $this->lockedQuotesByIds($table, $idColumn, $ids);
    if ($rows === []) {
      return false;
    }

    $ticketKeys = array_values(array_unique(array_filter([
      trim((string) ($ticket['_ID'] ?? '')),
      trim((string) ($ticket['id_ticket'] ?? '')),
    ], static fn(string $value): bool => $value !== '')));
    foreach ($rows as $row) {
      $rowTicket = trim((string) ($row['id_ticket'] ?? ''));
      if ($rowTicket !== '' && $ticketKeys !== [] && !in_array($rowTicket, $ticketKeys, true)) {
        continue;
      }
      foreach (['estado', 'estado_cotizacion_mantenimiento', 'estado_respuesta_cotizacion_mantenimiento', 'estado_respuesta', 'respuesta'] as $column) {
        $value = mb_strtolower(trim((string) ($row[$column] ?? '')), 'UTF-8');
        if (in_array($value, ['aprobada', 'aprobado', 'finalizado'], true)) {
          return true;
        }
      }
    }
    return false;
  }

  /** @return string[] */
  private function numericIds(string $value): array
  {
    preg_match_all('/\d+/', $value, $matches);
    return array_values(array_unique(array_filter($matches[0] ?? [], static fn(string $id): bool => (int) $id > 0)));
  }

  /** @param string[] $ids */
  private function lockedQuotesByIds(string $table, string $idColumn, array $ids): array
  {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    return $this->db->getResults("SELECT * FROM `{$table}` WHERE `{$idColumn}` IN ({$placeholders}) FOR UPDATE", $ids);
  }

  public function audit(int $ticketId, string $message, string $name, string $employeeId): void
  {
    $this->insertLegacy('jet_cct_historial_del_ticket', [
      'cct_status' => 'publish', 'id_ticket' => $ticketId, 'fecha' => time(),
      'nombre' => $name, 'respuesta' => $message, 'id_empleado' => $employeeId,
      'cct_author_id' => $employeeId, 'fue_editada' => 'No',
      'cct_created' => date('Y-m-d H:i:s'), 'cct_modified' => date('Y-m-d H:i:s'),
    ]);
  }

  /** Shared by public signing and authenticated ticket actions, including legacy closure paths. */
  public static function locked(Database $db, int $ticketId, callable $callback): mixed
  {
    $key = 'scm-acta-' . substr(hash('sha256', $db->prefix() . ':' . $ticketId), 0, 45);
    if ((int) $db->getVar('SELECT GET_LOCK(?, 10)', [$key]) !== 1) {
      throw new \DomainException('El caso está siendo actualizado. Intenta nuevamente.');
    }
    try {
      return $callback();
    } finally {
      $db->getVar('SELECT RELEASE_LOCK(?)', [$key]);
    }
  }

  public function transaction(int $ticketId, callable $callback): mixed
  {
    return self::locked($this->db, $ticketId, function () use ($ticketId, $callback) {
      $pdo = $this->db->pdo();
      $pdo->beginTransaction();
      try {
        $ticket = $this->ticket($ticketId, true);
        $result = $callback($ticket);
        $pdo->commit();
        return $result;
      } catch (\Throwable $error) {
        if ($pdo->inTransaction()) {
          $pdo->rollBack();
        }
        throw $error;
      }
    });
  }

  public static function workflowError(Database $db, SchemaInspector $schema, int $ticketId, bool $close, string $adminState = '__keep__', bool $allowReopen = false, bool $confirmedPendingClose = false): string
  {
    $repo = new self($db, $schema);
    if (!$schema->tableExists($repo->table())) {
      return '';
    }
    $acts = $repo->activeActs($ticketId);
    if ($acts === []) {
      return '';
    }
    $statuses = array_column($acts, 'status');
    // Con acta pendiente se puede cambiar el estado administrativo; cerrar el caso exige confirmación.
    // En ambos casos el acta sigue vigente y, si el destinatario firma, el caso se cierra con ella.
    if (in_array('pending', $statuses, true) && $close && !$confirmedPendingClose) {
      return 'Este caso tiene un acta pendiente de firma. Solo se cerrará cuando firme el destinatario. Para cambiar el proceso, anula primero el acta.';
    }
    if (!$allowReopen && in_array('signed', $statuses, true) && strcasecmp((string) $repo->ticket($ticketId)['estado'], 'Cerrado') === 0) {
      return 'El caso ya fue cerrado con un acta firmada. Actívalo expresamente antes de registrar nuevas respuestas.';
    }
    return '';
  }

  /** Acta pendiente que un cierre manual confirmado debe dejar vigente, o null. */
  public static function pendingActForClose(Database $db, SchemaInspector $schema, int $ticketId): ?array
  {
    $repo = new self($db, $schema);
    if (!$schema->tableExists($repo->table())) {
      return null;
    }
    $act = $repo->active($ticketId);
    return $act && $act['status'] === 'pending' ? $act : null;
  }
}
