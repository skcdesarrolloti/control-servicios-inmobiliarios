<?php

declare(strict_types=1);

namespace SCM\Modules\DeliverySignature;

use SCM\Modules\DeliveryReview\DeliveryReviewForm;
use SCM\Modules\Inventory\InventorySchema;

/**
 * Campos {{…}} de las plantillas de eSignatures del inventario y del acta de entrega. El inventario va escrito en el
 * documento (tablas en Markdown por espacio y los linderos), sin imágenes. Un campo vacío sale como "No aplica".
 */
final class DeliverySignatureDocuments
{
  public const NOT_APPLICABLE = 'No aplica';

  /**
   * @param array<string,mixed> $row inventario
   * @param array{link:string,registro:string} $links
   * @return list<array<string,string>>
   */
  public static function inventory(array $row, array $links): array
  {
    $t = static fn(string $key): string => self::text($row[$key] ?? '');
    $values = [
      'fecha' => self::longDate($row['fecha_entrega'] ?? '', $row['fecha'] ?? ''),
      'contrato' => $t('contrato'),
      'inmueble' => $t('inmueble'),
      'categoria' => $t('categoria_inventario'),
      'tipo' => $t('tipo_inventario'),
      'tipo_de_inmueble' => self::propertyType($row),
      'direccion' => $t('direccion'),
      'propietario' => $t('propietario'),
      'observaciones' => self::multiline($row['observaciones'] ?? ''),
      'link' => $links['link'],
      'link-pagina' => $links['link'],
      'link-registro' => $links['registro'],
      'cantidad_pisos' => (string) InventorySchema::floors($row['cantidad_pisos'] ?? 1),
    ] + self::partyValues($row) + self::serviceValues($row) + self::agreementValues($row);
    $values['correo_arrendatario'] = $values['arrendatario-email'];
    $values['celular_arrendatario'] = $values['celular-arrendatario'];
    $fields = self::textFields($values);
    $fields[] = ['placeholder_key' => 'linderos', 'replace_with_markdown' => self::boundaries($row)];
    $fields[] = ['placeholder_key' => 'tabla_inventario', 'replace_with_markdown' => self::inventoryTables($row)];
    return $fields;
  }

  /**
   * @param array<string,mixed> $row acta de entrega
   * @param array{inventario:string,registro:string} $links
   * @return list<array<string,string>>
   */
  public static function act(array $row, array $links): array
  {
    $t = static fn(string $key): string => self::text($row[$key] ?? '');
    $values = [
      'fecha-entrega' => self::longDate($row['fecha_entrega'] ?? '', $row['fecha'] ?? ''),
      'fecha' => self::longDate($row['fecha_entrega'] ?? '', $row['fecha'] ?? ''),
      'tipo_de_inmueble_texto' => self::propertyType($row),
      'contrato' => $t('contrato'),
      'inmueble' => $t('inmueble'),
      'direccion' => $t('direccion'),
      'propietario' => $t('propietario'),
      'observaciones' => self::multiline($row['observaciones'] ?? ''),
      'link-registro' => $links['registro'],
      'link-inventario' => $links['inventario'],
    ] + self::partyValues($row) + self::serviceValues($row) + self::agreementValues($row);
    foreach (['luz', 'agua', 'gas'] as $service) {
      $values['lectura_inicial_' . $service] = $t('lectura_inicial_' . $service);
      $values['fecha_corte_' . $service] = self::shortDate($row['fecha_corte_' . $service] ?? '');
    }
    return self::textFields($values);
  }

  /** Arrendatario, delegado, parqueadero y depósito. @param array<string,mixed> $row @return array<string,string> */
  private static function partyValues(array $row): array
  {
    $t = static fn(string $key): string => self::text($row[$key] ?? '');
    $values = [
      'tiene_deposito' => $t('tiene_deposito'),
      'depositos' => $t('depositos'),
      'tiene_parqueadero' => $t('tiene_parqueadero'),
      'parqueadero_2' => $t('parqueaderos'),
      'tipo_parqueadero' => $t('tipo_parqueadero'),
      'numero_parqueadero' => $t('numero_parqueadero'),
      'arrendatario' => $t('arrendatario'),
      'cedula-arrendatario' => $t('cedula_arrendatario'),
      'arrendatario-email' => $t('correo_arrendatario'),
      'celular-arrendatario' => $t('celular_arrendatario'),
      'tiene_delegado' => $t('tiene_delegado'),
      'delegado' => $t('delegado'),
      'cedula_delegado' => $t('cedula_delegado'),
      'correo_delegado' => $t('correo_delegado'),
      'celular_delegado' => $t('celular_delegado'),
    ];
    $only = [
      'tiene_deposito' => ['depositos'],
      'tiene_parqueadero' => ['parqueadero_2', 'tipo_parqueadero', 'numero_parqueadero'],
      'tiene_delegado' => ['delegado', 'cedula_delegado', 'correo_delegado', 'celular_delegado'],
    ];
    foreach ($only as $question => $keys) {
      if (strcasecmp($values[$question], 'Si') !== 0) {
        foreach ($keys as $key) {
          $values[$key] = '';
        }
      }
    }
    return $values;
  }

  /** NIC/póliza/contrato y medidor de cada servicio. @param array<string,mixed> $row @return array<string,string> */
  private static function serviceValues(array $row): array
  {
    $values = [];
    foreach (['luz', 'agua', 'gas'] as $service) {
      $values[$service] = self::text($row[$service] ?? '');
      $values['medidor_' . $service] = self::text($row['medidor_' . $service] ?? '');
    }
    return $values;
  }

  /** @param array<string,mixed> $row @return array<string,string> */
  private static function agreementValues(array $row): array
  {
    $values = [];
    foreach (InventorySchema::agreements() as $column) {
      $values[$column] = self::multiline($row[$column] ?? '');
    }
    return $values;
  }

  /** @param array<string,string> $values @return list<array<string,string>> */
  private static function textFields(array $values): array
  {
    $fields = [];
    foreach ($values as $key => $value) {
      $fields[] = ['placeholder_key' => (string) $key, 'replace_with_text' => $value !== '' ? $value : self::NOT_APPLICABLE];
    }
    return $fields;
  }

  /** {{linderos}}: una tabla por conjunto, torre, inmueble, parqueadero y depósito con datos. @param array<string,mixed> $row */
  public static function boundaries(array $row): string
  {
    $labels = ['norte' => 'Norte', 'sur' => 'Sur', 'oriente' => 'Oriente', 'occidente' => 'Occidente', 'cenit' => 'Cenit', 'nadir' => 'Nadir'];
    $md = [];
    $date = self::shortDate($row['fecha_linderos'] ?? '');
    if ($date !== '') {
      $md[] = '**Fecha de toma de linderos:** ' . $date;
      $md[] = '';
    }
    $tables = 0;
    foreach (InventorySchema::boundaries() as $column => $group) {
      foreach (DeliveryReviewForm::rows($row[$column] ?? '') as $index => $item) {
        $lines = [];
        foreach ($group['sides'] as $side) {
          $value = self::cell($item[$side . '_' . $group['suffix']] ?? '');
          if ($value !== '') {
            $lines[] = '| **' . $labels[$side] . '** | ' . $value . ' |';
          }
        }
        if ($lines === []) {
          continue;
        }
        $number = self::cell($item['num_parqueadero'] ?? '');
        $name = $group['multiple'] ? $group['label'] . ' ' . ($number !== '' ? '#' . $number : (string) ($index + 1)) : $group['label'];
        $md[] = '| ' . $name . ' | Lindero |';
        $md[] = '| --- | --- |';
        array_push($md, ...$lines);
        $md[] = '';
        $tables++;
      }
    }
    return $tables === 0 ? self::NOT_APPLICABLE : rtrim(implode("\n", $md));
  }

  /**
   * {{tabla_inventario}}: cada espacio con su tabla de elementos y, si es amoblado, la de muebles y enseres.
   * Mismo orden y títulos que el documento del panel (InventoryPublicView).
   * @param array<string,mixed> $row
   */
  public static function inventoryTables(array $row): string
  {
    $profile = InventorySchema::profile(self::propertyType($row));
    $floors = InventorySchema::floors($row['cantidad_pisos'] ?? 1);
    $types = json_decode((string) ($row['tipos_espacios'] ?? ''), true);
    $sections = InventorySchema::sections();
    $keys = InventorySchema::orderedKeys($profile, InventorySchema::MAX_ROOMS, InventorySchema::MAX_ROOMS);
    foreach (array_keys($sections) as $key) {
      if (!in_array($key, $keys, true)) {
        $keys[] = $key;
      }
    }
    $md = [];
    foreach ($keys as $key) {
      $section = $sections[$key];
      $items = InventorySchema::rowsFromStored($row[$key] ?? '', $section['suffix']);
      $furniture = InventorySchema::rowsFromStored($row[$section['furniture']] ?? '', $section['furniture_suffix']);
      if ($items === [] && $furniture === []) {
        continue;
      }
      $floor = $section['floor'] !== '' ? self::text($row[$section['floor']] ?? '') : '';
      $details = $section['details'] !== '' ? self::text($row[$section['details']] ?? '') : '';
      $md[] = '**' . self::cell(InventorySchema::sectionTitle($key, $profile, is_array($types) ? $types : [], $floor, $floors)) . '**';
      $md[] = '';
      if ($details !== '') {
        $md[] = self::cell($details);
        $md[] = '';
      }
      if ($items !== []) {
        $byFloor = $floors > 1 && $section['group'] === 'general' && array_filter(array_column($items, 'p')) !== [];
        array_push($md, ...self::itemsTable($items, true, $byFloor));
        $md[] = '';
      }
      if ($furniture !== []) {
        $md[] = '*Muebles y enseres*';
        $md[] = '';
        array_push($md, ...self::itemsTable($furniture, false, false));
        $md[] = '';
      }
    }
    return $md === [] ? self::NOT_APPLICABLE : rtrim(implode("\n", $md));
  }

  /** @param list<array<string,string>> $items @return list<string> */
  private static function itemsTable(array $items, bool $material, bool $byFloor): array
  {
    $head = array_merge($byFloor ? ['Piso'] : [], ['Elemento', 'Cantidad'], $material ? ['Material'] : [], ['Estado', 'Observaciones']);
    $lines = ['| ' . implode(' | ', $head) . ' |', '|' . str_repeat(' --- |', count($head))];
    foreach ($items as $item) {
      $cells = array_merge($byFloor ? [$item['p'] ?? ''] : [], [$item['d'] ?? '', $item['c'] ?? ''], $material ? [$item['m'] ?? ''] : [], [$item['e'] ?? '', $item['o'] ?? '']);
      $lines[] = '| ' . implode(' | ', array_map(static fn($cell): string => self::cell($cell) !== '' ? self::cell($cell) : '-', $cells)) . ' |';
    }
    return $lines;
  }

  /** @param array<string,mixed> $row */
  public static function propertyType(array $row): string
  {
    // Algunos registros antiguos guardaron el tipo serializado (a:1:{i:0;i:106;}); no es un dato legible.
    foreach (['tipo_de_inmueble', 'tipo_inmueble'] as $key) {
      $type = self::text($row[$key] ?? '');
      if ($type !== '' && !str_starts_with($type, 'a:')) {
        return $type;
      }
    }
    return '';
  }

  /** Celda de tabla Markdown: sin barras ni saltos de línea. */
  private static function cell(mixed $value): string
  {
    $text = is_scalar($value) ? (string) $value : '';
    $text = (string) preg_replace('/\s*\R\s*/u', ' · ', trim($text));
    return trim(str_replace('|', '/', (string) preg_replace('/[ \t]+/u', ' ', $text)));
  }

  private static function text(mixed $value): string
  {
    return trim((string) preg_replace('/\s+/u', ' ', is_scalar($value) ? (string) $value : ''));
  }

  /** Texto largo en una línea (los campos de texto de eSignatures no llevan saltos). */
  private static function multiline(mixed $value): string
  {
    $text = trim(is_scalar($value) ? (string) $value : '');
    return trim((string) preg_replace('/[ \t]+/u', ' ', (string) preg_replace('/\s*\R+\s*/u', ' · ', $text)));
  }

  private static function timestamp(mixed $value): int
  {
    $text = trim(is_scalar($value) ? (string) $value : '');
    if ($text === '' || $text === '0') {
      return 0;
    }
    if (ctype_digit($text)) {
      $number = (int) $text;
      return $number > 100000000000 ? intdiv($number, 1000) : $number;
    }
    $time = strtotime($text);
    return $time === false ? 0 : $time;
  }

  /** 13 de diciembre de 2026. */
  public static function longDate(mixed $value, mixed $fallback = ''): string
  {
    $time = self::timestamp($value) ?: self::timestamp($fallback);
    if ($time <= 0) {
      return '';
    }
    $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return date('j', $time) . ' de ' . $months[(int) date('n', $time) - 1] . ' de ' . date('Y', $time);
  }

  public static function shortDate(mixed $value): string
  {
    $time = self::timestamp($value);
    return $time > 0 ? date('d/m/Y', $time) : '';
  }
}
