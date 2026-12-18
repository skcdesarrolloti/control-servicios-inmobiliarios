<?php

declare(strict_types=1);

namespace SCM\Modules\ReceiptReview;

use SCM\Modules\DeliveryReview\DeliveryReviewForm;
use SCM\Modules\Inventory\InventorySchema;

/**
 * Espacios de la revisión antes de la desocupación (revisión de recibo): las filas del inventario del contrato con su
 * estado inicial, el estado final que encuentra el funcionario y las observaciones encontradas de cada espacio (y de sus
 * muebles si es amoblado). Reemplaza los repeaters del JetForm "Añadir revision de recibo".
 *
 * Se guarda de dos formas: `detalle_espacios` (JSON con todos los espacios, también los que el CCT anterior no tenía, como
 * balcón, terraza o la habitación 7) y las columnas de siempre (repeaters con `estado_X_final` y
 * `observaciones_encontradas_X`), para lo que aún las lee.
 */
final class ReceiptReviewData
{
  public const NONE = 'Ninguna';
  public const GLOSSARY_RESULT = 648;
  /** Clave de observaciones_encontradas_X cuando no es igual a la del espacio (como en el JetForm). */
  private const OBS_KEYS = ['elementos_principales' => 'principales', 'elementos_electricos' => 'electricos', 'cocina_o_cafeteria' => 'cocina'];

  public static function obsColumn(string $key, bool $furniture = false): string
  {
    return 'observaciones_encontradas_' . (self::OBS_KEYS[$key] ?? $key) . ($furniture ? '_muebles' : '');
  }

  /**
   * Espacios del inventario que tienen filas, en el orden del tipo de inmueble.
   * @param array<string,mixed> $inventory
   * @return list<array{key:string,title:string,rows:list<array<string,string>>,furniture:list<array<string,string>>}>
   */
  public static function spaces(array $inventory): array
  {
    $profile = InventorySchema::profile((string) ($inventory['tipo_de_inmueble'] ?? ''));
    $floors = InventorySchema::floors($inventory['cantidad_pisos'] ?? 1);
    $types = json_decode((string) ($inventory['tipos_espacios'] ?? ''), true);
    $out = [];
    foreach (self::orderedKeys($profile) as $key) {
      $section = InventorySchema::sections()[$key];
      $rows = InventorySchema::rowsFromStored($inventory[$key] ?? '', $section['suffix']);
      if ($key === InventorySchema::ELECTRICAL) {
        // Los eléctricos copiados de otros espacios ya salen en su espacio.
        $rows = array_values(array_filter($rows, static fn(array $row): bool => ($row['src'] ?? '') === ''));
      }
      $furniture = InventorySchema::rowsFromStored($inventory[$section['furniture']] ?? '', $section['furniture_suffix']);
      if ($rows === [] && $furniture === []) {
        continue;
      }
      $floor = $section['floor'] !== '' ? trim((string) ($inventory[$section['floor']] ?? '')) : '';
      $out[] = [
        'key' => $key,
        'title' => InventorySchema::sectionTitle($key, $profile, is_array($types) ? $types : [], $floor, $floors),
        'rows' => array_map(static fn(array $row): array => array_intersect_key($row, array_flip(['d', 'c', 'm', 'e', 'o'])), $rows),
        'furniture' => array_map(static fn(array $row): array => array_intersect_key($row, array_flip(['d', 'c', 'e', 'o'])), $furniture),
      ];
    }
    return $out;
  }

  /**
   * Estado final y observaciones encontradas que llegan del formulario (espacios[clave][f][i], [obs], [mf][i], [mobs]).
   * Sin observación queda "Ninguna", como el checkbox del JetForm.
   *
   * @param array<string,mixed> $input @param list<array<string,mixed>> $spaces @param list<string> $states
   * @return list<array<string,mixed>>
   */
  public static function parse(array $input, array $spaces, array $states, bool $furnished): array
  {
    $raw = is_array($input['espacios'] ?? null) ? $input['espacios'] : [];
    $text = static fn(mixed $value, int $max): string => mb_substr(trim((string) preg_replace('/[^\P{C}\n\t]/u', '', is_scalar($value) ? (string) $value : '')), 0, $max, 'UTF-8');
    $final = static function (mixed $value) use ($states, $text): string {
      $value = $text($value, 40);
      return in_array($value, $states, true) ? $value : '';
    };
    $detail = [];
    foreach ($spaces as $space) {
      $in = is_array($raw[$space['key']] ?? null) ? $raw[$space['key']] : [];
      $finals = is_array($in['f'] ?? null) ? $in['f'] : [];
      $furnitureFinals = is_array($in['mf'] ?? null) ? $in['mf'] : [];
      $rows = [];
      foreach ($space['rows'] as $i => $row) {
        $rows[] = $row + ['f' => $final($finals[$i] ?? '')];
      }
      $furniture = [];
      foreach ($furnished ? $space['furniture'] : [] as $i => $row) {
        $furniture[] = $row + ['f' => $final($furnitureFinals[$i] ?? '')];
      }
      $detail[] = [
        'key' => $space['key'], 'title' => $space['title'], 'rows' => $rows,
        'obs' => $text($in['obs'] ?? '', 2000) ?: self::NONE,
        'furniture' => $furniture,
        'obs_furniture' => $furniture !== [] ? ($text($in['mobs'] ?? '', 2000) ?: self::NONE) : '',
      ];
    }
    return $detail;
  }

  /**
   * Columnas de la revisión: los repeaters del JetForm (con estado_X_final) y las observaciones encontradas.
   * @param list<array<string,mixed>> $detail @return array<string,string>
   */
  public static function reviewColumns(array $detail): array
  {
    $sections = InventorySchema::sections();
    $columns = [];
    foreach ($detail as $space) {
      $section = $sections[$space['key']] ?? null;
      if ($section === null) {
        continue;
      }
      $suffix = $section['suffix'];
      $stored = [];
      foreach ($space['rows'] as $row) {
        $stored[] = [
          'descripcion_' . $suffix => (string) $row['d'], 'cantidad_' . $suffix => (string) $row['c'], 'tipo_de_material_' . $suffix => (string) ($row['m'] ?? ''),
          'estado_' . $suffix => (string) $row['e'], 'observaciones_' . $suffix => (string) $row['o'], 'estado_' . $suffix . '_final' => (string) $row['f'],
        ];
      }
      if ($stored !== []) {
        $columns[$space['key']] = DeliveryReviewForm::storeRows($stored);
      }
      $furnitureSuffix = $section['furniture_suffix'];
      $base = preg_replace('/_muebles$/', '', $furnitureSuffix);
      $furniture = [];
      foreach ($space['furniture'] as $row) {
        $furniture[] = [
          'descripcion_' . $furnitureSuffix => (string) $row['d'], 'cantidad_' . $furnitureSuffix => (string) $row['c'], 'estado_' . $furnitureSuffix => (string) $row['e'],
          'observaciones_' . $furnitureSuffix => (string) $row['o'], 'estado_' . $base . '_final_muebles' => (string) $row['f'],
        ];
      }
      if ($furniture !== []) {
        $columns[$section['furniture']] = DeliveryReviewForm::storeRows($furniture);
      }
    }
    return $columns + self::actColumns($detail);
  }

  /** Observaciones encontradas por espacio: lo que va en el acta. @param list<array<string,mixed>> $detail @return array<string,string> */
  public static function actColumns(array $detail): array
  {
    $columns = [];
    foreach ($detail as $space) {
      $columns[self::obsColumn($space['key'])] = (string) $space['obs'];
      if ($space['furniture'] !== []) {
        $columns[self::obsColumn($space['key'], true)] = (string) $space['obs_furniture'];
      }
    }
    return $columns;
  }

  /** @param list<array<string,mixed>> $detail */
  public static function encode(array $detail): string
  {
    return (string) json_encode(['version' => 1, 'espacios' => $detail], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }

  /**
   * Espacios guardados: el JSON o, en las revisiones del formulario de WordPress, sus columnas.
   * @param array<string,mixed> $record @return list<array<string,mixed>>
   */
  public static function fromRecord(array $record): array
  {
    $json = json_decode((string) ($record['detalle_espacios'] ?? ''), true);
    if (is_array($json) && is_array($json['espacios'] ?? null)) {
      return $json['espacios'];
    }
    $profile = InventorySchema::profile((string) ($record['tipo_de_inmueble'] ?? ''));
    $text = static fn(mixed $value): string => is_scalar($value) ? trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    $out = [];
    foreach (self::orderedKeys($profile) as $key) {
      $section = InventorySchema::sections()[$key];
      $suffix = $section['suffix'];
      $rows = [];
      foreach (DeliveryReviewForm::rows($record[$key] ?? '') as $row) {
        $item = ['d' => $text($row['descripcion_' . $suffix] ?? ''), 'c' => $text($row['cantidad_' . $suffix] ?? ''), 'm' => $text($row['tipo_de_material_' . $suffix] ?? ''), 'e' => $text($row['estado_' . $suffix] ?? ''), 'o' => $text($row['observaciones_' . $suffix] ?? ''), 'f' => $text($row['estado_' . $suffix . '_final'] ?? '')];
        if ($item['d'] . $item['c'] . $item['e'] !== '') $rows[] = $item;
      }
      $furnitureSuffix = $section['furniture_suffix'];
      $base = preg_replace('/_muebles$/', '', $furnitureSuffix);
      $furniture = [];
      foreach (DeliveryReviewForm::rows($record[$section['furniture']] ?? '') as $row) {
        $item = ['d' => $text($row['descripcion_' . $furnitureSuffix] ?? ''), 'c' => $text($row['cantidad_' . $furnitureSuffix] ?? ''), 'e' => $text($row['estado_' . $furnitureSuffix] ?? ''), 'o' => $text($row['observaciones_' . $furnitureSuffix] ?? ''), 'f' => $text($row['estado_' . $base . '_final_muebles'] ?? '')];
        if ($item['d'] . $item['c'] !== '') $furniture[] = $item;
      }
      $obs = $text($record[self::obsColumn($key)] ?? '');
      $obsFurniture = $text($record[self::obsColumn($key, true)] ?? '');
      if ($rows === [] && $furniture === [] && $obs === '' && $obsFurniture === '') {
        continue;
      }
      $out[] = ['key' => $key, 'title' => InventorySchema::sectionLabel($key, $profile), 'rows' => $rows, 'obs' => $obs, 'furniture' => $furniture, 'obs_furniture' => $obsFurniture];
    }
    return $out;
  }

  public static function isNone(string $value): bool
  {
    return $value === '' || preg_match('/^(ninguna?|n\/a|no aplica|sin observaci[oó]n(es)?)\.?$/iu', trim($value)) === 1;
  }

  /** Orden del tipo de inmueble y, al final, cualquier otro espacio. @return list<string> */
  private static function orderedKeys(array $profile): array
  {
    $keys = InventorySchema::orderedKeys($profile, InventorySchema::MAX_ROOMS, InventorySchema::MAX_ROOMS);
    foreach (array_keys(InventorySchema::sections()) as $key) {
      if (!in_array($key, $keys, true)) $keys[] = $key;
    }
    return $keys;
  }
}
