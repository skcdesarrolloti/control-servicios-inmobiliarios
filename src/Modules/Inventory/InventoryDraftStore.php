<?php

declare(strict_types=1);

namespace SCM\Modules\Inventory;

use SCM\Core\Database;

/**
 * Autoguardado del formulario en servidor, en la tabla compartida `scm_form_drafts` (la misma del panel comercial,
 * que guarda ahí el ingreso del inmueble y el mandato). Una fila por formulario, clave y funcionario:
 * formulario `inventario`, clave `<caso>:<inventario>` (0 si es nuevo) e `id_empleado` real del funcionario.
 * Guardar reemplaza la fila; la copia de respaldo va en otra fila (`inventario_respaldo`) y se renueva cada media hora.
 * `datos` guarda {revision, hash, payload}: la revisión detecta cuándo otro dispositivo guardó después.
 * Los borradores de más de EXPIRY_DAYS días se borran (la limpieza del panel comercial usa el mismo plazo).
 */
final class InventoryDraftStore
{
  public const FORM = 'inventario';
  public const BACKUP_FORM = 'inventario_respaldo';
  public const MAX_BYTES = 3145728;
  public const EXPIRY_DAYS = 30;
  /** Antes de sobrescribir, el respaldo se renueva solo si tiene más de este tiempo. */
  private const BACKUP_SECONDS = 1800;

  private bool $ready = false;

  public function __construct(private Database $db)
  {
  }

  private function table(): string
  {
    return $this->db->table('scm_form_drafts');
  }

  /** Misma definición que CommercialFormDrafts::install() del panel comercial: si ya existe, no se toca. */
  private function ensure(): void
  {
    if ($this->ready) return;
    $mysql = $this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $this->table() . "` (id {$key}, formulario VARCHAR(40) NOT NULL, clave VARCHAR(120) NOT NULL, id_empleado VARCHAR(40) NOT NULL, datos {$text} NOT NULL, updated_at VARCHAR(19) NOT NULL"
      . ($mysql ? ', UNIQUE KEY scm_form_drafts_owner (formulario, clave, id_empleado), KEY scm_form_drafts_updated (updated_at)) DEFAULT CHARSET=utf8mb4' : ', UNIQUE (formulario, clave, id_empleado))'));
    $this->ready = true;
  }

  private static function key(int $ticketId, int $inventoryId): string
  {
    return $ticketId . ':' . $inventoryId;
  }

  private static function employee(string $employee): string
  {
    $employee = trim($employee);
    if ($employee === '' || strlen($employee) > 40) {
      throw new \DomainException('No se pudo identificar al funcionario para guardar el borrador.');
    }
    return $employee;
  }

  private static function expired(string $updatedAt): bool
  {
    return $updatedAt < date('Y-m-d H:i:s', time() - self::EXPIRY_DAYS * 86400);
  }

  /** @return array{id:int,revision:int,hash:string,payload:mixed,updated_at:string}|null */
  private function row(string $form, string $employee, int $ticketId, int $inventoryId): ?array
  {
    $row = $this->db->getRow('SELECT id, datos, updated_at FROM `' . $this->table() . '` WHERE formulario = ? AND clave = ? AND id_empleado = ? LIMIT 1', [$form, self::key($ticketId, $inventoryId), $employee]);
    if (!$row) return null;
    $data = json_decode((string) $row['datos'], true);
    return [
      'id' => (int) $row['id'],
      'revision' => (int) ($data['revision'] ?? 0),
      'hash' => (string) ($data['hash'] ?? ''),
      'payload' => $data['payload'] ?? null,
      'updated_at' => (string) $row['updated_at'],
    ];
  }

  /** @return array{revision:int,updated_at:int,payload:array<string,mixed>}|null */
  public function get(string $employee, int $ticketId, int $inventoryId, string $legacyUser = ''): ?array
  {
    $employee = self::employee($employee);
    $this->ensure();
    $row = $this->row(self::FORM, $employee, $ticketId, $inventoryId);
    if (!$row && $legacyUser !== '') {
      $row = $this->importLegacy($legacyUser, $employee, $ticketId, $inventoryId);
    }
    if (!$row) return null;
    if (self::expired($row['updated_at'])) {
      $this->delete($employee, $ticketId, $inventoryId);
      return null;
    }
    return is_array($row['payload']) ? ['revision' => $row['revision'], 'updated_at' => (int) strtotime($row['updated_at']), 'payload' => $row['payload']] : null;
  }

  /**
   * Guarda si el borrador no cambió desde la revisión que tiene el navegador; si otro dispositivo guardó después,
   * responde conflicto y no escribe.
   *
   * @return array{status:'saved'|'unchanged'|'conflict',revision:int,updated_at:int}
   */
  public function save(string $employee, int $ticketId, int $inventoryId, string $json, int $baseRevision): array
  {
    $employee = self::employee($employee);
    $payload = strlen($json) > self::MAX_BYTES ? null : json_decode($json, true);
    if (!is_array($payload)) {
      throw new \DomainException('El borrador no es válido o es demasiado grande.');
    }
    $this->ensure();
    $now = date('Y-m-d H:i:s');
    $hash = hash('sha256', $json);
    $current = $this->row(self::FORM, $employee, $ticketId, $inventoryId);
    if ($current && self::expired($current['updated_at'])) {
      $this->delete($employee, $ticketId, $inventoryId);
      $current = null;
    }
    if (!$current) {
      $this->write(self::FORM, $employee, $ticketId, $inventoryId, 1, $hash, $payload, $now);
      if (random_int(1, 50) === 1) $this->purgeExpired();
      return ['status' => 'saved', 'revision' => 1, 'updated_at' => (int) strtotime($now)];
    }
    $revision = $current['revision'];
    if ($baseRevision !== $revision) {
      return ['status' => 'conflict', 'revision' => $revision, 'updated_at' => (int) strtotime($current['updated_at'])];
    }
    if (hash_equals($current['hash'], $hash)) {
      return ['status' => 'unchanged', 'revision' => $revision, 'updated_at' => (int) strtotime($current['updated_at'])];
    }
    $backup = $this->row(self::BACKUP_FORM, $employee, $ticketId, $inventoryId);
    if (!$backup || strtotime($backup['updated_at']) < time() - self::BACKUP_SECONDS) {
      $this->write(self::BACKUP_FORM, $employee, $ticketId, $inventoryId, $revision, $current['hash'], $current['payload'], $now, $backup['id'] ?? 0);
    }
    $this->write(self::FORM, $employee, $ticketId, $inventoryId, $revision + 1, $hash, $payload, $now, $current['id']);
    return ['status' => 'saved', 'revision' => $revision + 1, 'updated_at' => (int) strtotime($now)];
  }

  public function delete(string $employee, int $ticketId, int $inventoryId): void
  {
    $employee = self::employee($employee);
    $this->ensure();
    foreach ([self::FORM, self::BACKUP_FORM] as $form) {
      $this->db->delete($this->table(), ['formulario' => $form, 'clave' => self::key($ticketId, $inventoryId), 'id_empleado' => $employee]);
    }
  }

  /** Borra los borradores de inventario vencidos (los del panel comercial los limpia ese panel). */
  public function purgeExpired(): int
  {
    $this->ensure();
    $stmt = $this->db->pdo()->prepare('DELETE FROM `' . $this->table() . '` WHERE formulario IN (?, ?) AND updated_at < ?');
    $stmt->execute([self::FORM, self::BACKUP_FORM, date('Y-m-d H:i:s', time() - self::EXPIRY_DAYS * 86400)]);
    return $stmt->rowCount();
  }

  private function write(string $form, string $employee, int $ticketId, int $inventoryId, int $revision, string $hash, mixed $payload, string $now, int $id = 0): void
  {
    $datos = json_encode(['revision' => $revision, 'hash' => $hash, 'payload' => $payload], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($datos === false) {
      throw new \DomainException('No se pudo guardar el borrador.');
    }
    if ($id > 0) {
      $this->db->update($this->table(), ['datos' => $datos, 'updated_at' => $now], ['id' => $id]);
      return;
    }
    $this->db->insert($this->table(), ['formulario' => $form, 'clave' => self::key($ticketId, $inventoryId), 'id_empleado' => $employee, 'datos' => $datos, 'updated_at' => $now]);
  }

  /**
   * Borradores que quedaron en la tabla anterior (`scm_inventory_drafts`, comprimidos y por hash del usuario de sesión):
   * se pasan a la tabla compartida la primera vez que se abren y se quitan de la anterior.
   *
   * @return array{id:int,revision:int,hash:string,payload:mixed,updated_at:string}|null
   */
  private function importLegacy(string $legacyUser, string $employee, int $ticketId, int $inventoryId): ?array
  {
    $legacy = $this->db->table('scm_inventory_drafts');
    try {
      $old = $this->db->getRow("SELECT `id`, `revision`, `payload_hash`, `payload`, `updated_at` FROM `{$legacy}` WHERE `user_key` = ? AND `ticket_id` = ? AND `inventory_id` = ? LIMIT 1", [$legacyUser, $ticketId, $inventoryId]);
    } catch (\Throwable) {
      return null; // La tabla anterior ya no existe.
    }
    if (!$old) return null;
    $payload = json_decode((string) @gzinflate((string) $old['payload']), true);
    $this->db->delete($legacy, ['id' => (int) $old['id']]);
    $updatedAt = date('Y-m-d H:i:s', (int) $old['updated_at']);
    if (!is_array($payload) || self::expired($updatedAt)) return null;
    $this->write(self::FORM, $employee, $ticketId, $inventoryId, (int) $old['revision'], (string) $old['payload_hash'], $payload, $updatedAt);
    return $this->row(self::FORM, $employee, $ticketId, $inventoryId);
  }
}
