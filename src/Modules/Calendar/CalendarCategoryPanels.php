<?php

declare(strict_types=1);

namespace SCM\Modules\Calendar;

use SCM\Core\Database;

/**
 * A qué panel pertenece cada categoría del calendario: comercial, inmobiliario o ambos (hay eventos que sirven a los dos).
 * Se guarda en la fila compartida `calendario_categorias_panel` de wp_jet_cct_confi_sistema como {"id": "comercial"}.
 * Copia de control-servicios-comerciales src/Commercial/Calendar/CalendarCategoryPanels.php: mantener las dos iguales.
 * Una categoría sin valor es de los dos; este panel ofrece las de inmobiliario y ambos.
 */
final class CalendarCategoryPanels
{
  public const SETTING = 'calendario_categorias_panel';
  public const PANELS = ['comercial', 'inmobiliario', 'ambos'];

  /** @return array<string,string> id => panel, solo las marcadas. */
  public static function load(Database $db): array
  {
    $table = $db->table('jet_cct_confi_sistema');
    try {
      $raw = $db->getVar('SELECT `valor` FROM `' . $table . '` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1', [self::SETTING]);
    } catch (\Throwable $exception) {
      return [];
    }
    $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $map = [];
    foreach (is_array($decoded) ? $decoded : [] as $id => $panel) {
      if (ctype_digit((string) $id) && in_array($panel, self::PANELS, true)) {
        $map[(string) $id] = $panel;
      }
    }
    return $map;
  }

  /** @param array<string,string> $map */
  public static function panel(array $map, int $id): string
  {
    return array_key_exists((string) $id, $map) ? $map[(string) $id] : 'ambos';
  }

  /** @param array<string,string> $map */
  public static function usableHere(array $map, int $id): bool
  {
    return self::panel($map, $id) !== 'comercial';
  }

  /**
   * Categorías que este panel ofrece al crear: las visibles (vacío = todas) sin las marcadas solo para el comercial.
   * Sin ninguna marcada como comercial se devuelve la lista tal cual (vacío sigue siendo "todas").
   * @param array<int,string> $visible
   * @return array<int,string>
   */
  public static function offeredHere(Database $db, array $visible): array
  {
    $commercial = array_keys(array_filter(self::load($db), static fn(string $panel): bool => $panel === 'comercial'));
    if ($commercial === []) {
      return $visible;
    }
    $ids = $visible !== [] ? $visible : array_map('strval', $db->getCol('SELECT `id` FROM `' . CalendarStore::CATEGORIES . '` ORDER BY `id` ASC'));
    return array_values(array_diff($ids, array_map('strval', $commercial)));
  }

  public static function clean(mixed $panel, string $default = 'ambos'): string
  {
    return in_array($panel, self::PANELS, true) ? (string) $panel : $default;
  }

  /** Actualiza la fila más reciente o la crea. @param array<string,string> $map */
  public static function save(Database $db, array $map): void
  {
    $table = $db->table('jet_cct_confi_sistema');
    $now = date('Y-m-d H:i:s');
    $value = (string) json_encode((object) $map);
    // Solo las columnas que tiene la tabla (las fechas de JetEngine pueden faltar en bases de prueba).
    try {
      $columns = array_flip(array_map(static fn(array $column): string => (string) ($column['name'] ?? $column['Field'] ?? ''), $db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? $db->getResults('PRAGMA table_info(`' . $table . '`)')
        : $db->getResults('SHOW COLUMNS FROM `' . $table . '`')));
    } catch (\Throwable $exception) {
      $columns = [];
    }
    $only = static fn(array $data): array => $columns === [] ? $data : array_intersect_key($data, $columns);
    $id = (int) ($db->getVar('SELECT `_ID` FROM `' . $table . '` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1', [self::SETTING]) ?? 0);
    if ($id > 0) {
      $db->update($table, $only(['valor' => $value, 'cct_modified' => $now]), ['_ID' => $id]);
      return;
    }
    $db->insert($table, $only(['funcion' => self::SETTING, 'valor' => $value, 'cct_status' => 'publish', 'cct_created' => $now, 'cct_modified' => $now]));
  }
}
