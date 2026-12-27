<?php

declare(strict_types=1);

namespace SCM\Support;

use SCM\Core\Database;

/**
 * Qué inmueble es y qué registros son suyos. Copia igual en el otro panel (control-servicios-comerciales y
 * control-servicios-inmobiliarios): un cambio va en los dos.
 *
 * Un inmueble tiene dos números: el código (`codigo`, el que ve la gente) y el interno de su fila (`_ID`). El código de uno
 * puede ser el interno de otro (12237 es el código de un apartamento y la fila del 74273), así que nunca se buscan juntos:
 * manda el código, y el interno solo se usa si nadie tiene ese código.
 *
 * En los demás registros, `id_inmueble` es el código e `id_inmueble_data` el interno. `inmueble` quedó con números de un
 * sistema anterior (en los contratos nunca coincide con el suyo): solo sirve, como código, en lo que no tiene id_inmueble.
 */
final class PropertyIdentity
{
  /** Columnas que guardan el código cuando el registro no trae id_inmueble. */
  private const CODE_COLUMNS = ['codigo', 'codigo_inmueble', 'id_inmueble_web', 'inmueble'];

  /**
   * Fila del inmueble. $toSave: para cambiarlo; ahí el número interno solo vale si esa fila no tiene código, para que
   * nunca se guarde sobre un inmueble distinto del pedido.
   * @return array<string,mixed>|null
   */
  public static function find(Database $db, mixed $code, string $columns = '*', bool $toSave = false, string $suffix = ''): ?array
  {
    $code = trim((string) $code);
    if ($code === '' || $code === '0') return null;
    $table = $db->table('jet_cct_inmuebles');
    $row = $db->getRow("SELECT {$columns} FROM `{$table}` WHERE `codigo` = ? ORDER BY `_ID` LIMIT 1{$suffix}", [$code]);
    if (is_array($row) && $row !== []) return $row;
    if (!ctype_digit($code)) return null;
    $row = $db->getRow("SELECT {$columns} FROM `{$table}` WHERE `_ID` = ?" . ($toSave ? " AND TRIM(COALESCE(`codigo`, '')) IN ('', '0')" : '') . " LIMIT 1{$suffix}", [(int) $code]);
    return is_array($row) && $row !== [] ? $row : null;
  }

  /**
   * Condición de los registros de ese inmueble en una tabla que lo cita.
   * @param callable(string):bool $has ¿la tabla tiene esa columna?
   * @return array{0:string,1:list<string>}|null SQL y argumentos; null si la tabla no cita inmuebles.
   */
  public static function ownRows(callable $has, string $code, string $internalId): ?array
  {
    $code = trim($code);
    $internalId = trim($internalId);
    $where = [];
    $args = [];
    if ($code !== '' && $has('id_inmueble')) {
      $where[] = self::column('id_inmueble') . ' = ?';
      $args[] = $code;
    }
    $rest = [];
    $restArgs = [];
    if ($internalId !== '' && $has('id_inmueble_data')) {
      $rest[] = self::column('id_inmueble_data') . ' = ?';
      $restArgs[] = $internalId;
    }
    foreach ($code !== '' ? self::CODE_COLUMNS : [] as $column) {
      if (!$has($column)) continue;
      $rest[] = self::column($column) . ' = ?';
      $restArgs[] = $code;
    }
    if ($rest !== []) {
      $where[] = ($has('id_inmueble') ? self::column('id_inmueble') . " IN ('', '0') AND " : '') . '(' . implode(' OR ', $rest) . ')';
      array_push($args, ...$restArgs);
    }
    return $where === [] ? null : ['((' . implode(') OR (', $where) . '))', $args];
  }

  /**
   * Los que se contradicen: por el número interno son de este inmueble y por el código, de otro. No son suyos hasta que
   * alguien lo confirme; se muestran aparte y no se suman.
   * @param callable(string):bool $has
   * @return array{0:string,1:list<string>}|null
   */
  public static function conflictingRows(callable $has, string $code, string $internalId): ?array
  {
    if (trim($code) === '' || trim($internalId) === '' || !$has('id_inmueble') || !$has('id_inmueble_data')) return null;
    $own = self::column('id_inmueble');
    // El historial a veces guarda el código también en id_inmueble_data: ahí no hay contradicción.
    return ['(' . self::column('id_inmueble_data') . " = ? AND {$own} NOT IN ('', '0', ?) AND {$own} <> " . self::column('id_inmueble_data') . ')', [trim($internalId), trim($code)]];
  }

  private static function column(string $name): string
  {
    return "CAST(TRIM(COALESCE(`{$name}`, '')) AS CHAR)";
  }
}
