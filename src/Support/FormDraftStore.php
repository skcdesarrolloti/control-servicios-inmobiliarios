<?php

declare(strict_types=1);

namespace SCM\Support;

use SCM\Core\Database;

/**
 * Borradores de formularios del panel en la tabla compartida `scm_form_drafts` (la misma del panel comercial, que guarda
 * ahí el ingreso del inmueble y el mandato). Una fila por formulario, clave y funcionario (`id_empleado` real), así que
 * lo escrito se recupera en cualquier equipo. Las fotos y archivos no viajan: se quedan en el navegador donde se tomaron.
 *
 * El navegador manda la clave con la que guarda su copia local; el formulario sale del prefijo de esa clave y solo se
 * aceptan los conocidos. Vencen a los 30 días, el mismo plazo de la limpieza del panel comercial.
 */
final class FormDraftStore
{
  public const DAYS = 30;
  public const MAX_BYTES = 2097152;

  /** Prefijo de la clave local → formulario en `scm_form_drafts`. */
  private const FORMS = [
    'acta:' => 'acta',
    'scm:revision-correctiva-draft:' => 'revision_correctiva',
    'scm:revision-preventiva-draft:' => 'revision_preventiva',
    'scm:revision-entrega-draft:' => 'revision_entrega',
    'scm:maintenance_quote_draft:' => 'cotizacion_mantenimiento',
    'scm:borrador:' => 'hoja_cierre',
    'crear-caso:' => 'crear_caso',
  ];

  public function __construct(private Database $db)
  {
  }

  /** Crea la tabla con la misma definición que CommercialFormDrafts::install() del panel comercial; si existe, no la toca. */
  public static function install(Database $db): void
  {
    $mysql = $db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $key = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $db->pdo()->exec('CREATE TABLE IF NOT EXISTS `' . $db->table('scm_form_drafts') . "` (id {$key}, formulario VARCHAR(40) NOT NULL, clave VARCHAR(120) NOT NULL, id_empleado VARCHAR(40) NOT NULL, datos {$text} NOT NULL, updated_at VARCHAR(19) NOT NULL"
      . ($mysql ? ', UNIQUE KEY scm_form_drafts_owner (formulario, clave, id_empleado), KEY scm_form_drafts_updated (updated_at)) DEFAULT CHARSET=utf8mb4' : ', UNIQUE (formulario, clave, id_empleado))'));
  }

  /** @return array{0:string,1:string} formulario y clave */
  public static function locate(string $localKey): array
  {
    $localKey = trim($localKey);
    if ($localKey === '' || strlen($localKey) > 500) {
      throw new \DomainException('Clave de borrador inválida.');
    }
    foreach (self::FORMS as $prefix => $form) {
      if (str_starts_with($localKey, $prefix)) {
        $key = substr($localKey, strlen($prefix));
        // La clave local trae caracteres libres (correo, texto del formulario): si no es corta y simple, se resume.
        return [$form, preg_match('/^[A-Za-z0-9:_-]{1,120}$/D', $key) === 1 ? $key : 'h:' . hash('sha256', $key)];
      }
    }
    throw new \DomainException('Formulario de borrador desconocido.');
  }

  private function table(): string
  {
    return $this->db->table('scm_form_drafts');
  }

  private static function employee(string $employee): string
  {
    $employee = trim($employee);
    if ($employee === '' || strlen($employee) > 40) {
      throw new \DomainException('No se pudo identificar al funcionario para guardar el borrador.');
    }
    return $employee;
  }

  /** @return array{datos:mixed,updated_at:string}|null */
  public function load(string $localKey, string $employee): ?array
  {
    [$form, $key] = self::locate($localKey);
    $employee = self::employee($employee);
    self::install($this->db);
    $row = $this->db->getRow('SELECT datos, updated_at FROM `' . $this->table() . '` WHERE formulario = ? AND clave = ? AND id_empleado = ? LIMIT 1', [$form, $key, $employee]);
    if (!$row || (string) $row['updated_at'] < date('Y-m-d H:i:s', time() - self::DAYS * 86400)) {
      return null;
    }
    $data = json_decode((string) $row['datos'], true);
    return $data === null ? null : ['datos' => $data, 'updated_at' => (string) $row['updated_at']];
  }

  /** @return string Fecha y hora del guardado. */
  public function save(string $localKey, string $employee, mixed $data): string
  {
    [$form, $key] = self::locate($localKey);
    $employee = self::employee($employee);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || !is_array($data)) {
      throw new \DomainException('El borrador no es válido.');
    }
    if (strlen($json) > self::MAX_BYTES) {
      throw new \DomainException('El borrador es demasiado grande para guardarlo en el servidor.');
    }
    self::install($this->db);
    $now = date('Y-m-d H:i:s');
    $id = $this->db->getVar('SELECT id FROM `' . $this->table() . '` WHERE formulario = ? AND clave = ? AND id_empleado = ? LIMIT 1', [$form, $key, $employee]);
    if ($id !== null) {
      $this->db->update($this->table(), ['datos' => $json, 'updated_at' => $now], ['id' => (int) $id]);
    } else {
      $this->db->insert($this->table(), ['formulario' => $form, 'clave' => $key, 'id_empleado' => $employee, 'datos' => $json, 'updated_at' => $now]);
    }
    if (random_int(1, 50) === 1) {
      $this->purge();
    }
    return $now;
  }

  public function delete(string $localKey, string $employee): void
  {
    [$form, $key] = self::locate($localKey);
    $employee = self::employee($employee);
    self::install($this->db);
    $this->db->delete($this->table(), ['formulario' => $form, 'clave' => $key, 'id_empleado' => $employee]);
  }

  /** Borra los borradores vencidos de los formularios de este panel (los del comercial los limpia ese panel). */
  public function purge(): int
  {
    self::install($this->db);
    $forms = array_values(array_unique(self::FORMS));
    $statement = $this->db->pdo()->prepare('DELETE FROM `' . $this->table() . '` WHERE formulario IN (' . implode(',', array_fill(0, count($forms), '?')) . ') AND updated_at < ?');
    $statement->execute([...$forms, date('Y-m-d H:i:s', time() - self::DAYS * 86400)]);
    return $statement->rowCount();
  }
}
