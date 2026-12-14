<?php

declare(strict_types=1);

namespace SCM\Modules\DeliverySignature;

use SCM\Modules\DeliveryAct\DeliveryDate;
use SCM\Modules\Inventory\InventorySchema;

/**
 * Campos {{…}} de las plantillas de eSignatures del inventario y del acta de entrega. El documento no lleva el
 * inventario escrito: enlaza la vista pública del panel (enlace firmado). Un campo vacío sale como "No aplica".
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
      'link-registro' => $links['registro'],
      'cantidad_pisos' => (string) InventorySchema::floors($row['cantidad_pisos'] ?? 1),
    ] + self::partyValues($row) + self::serviceValues($row) + self::agreementValues($row);
    $values['correo_arrendatario'] = $values['arrendatario-email'];
    $values['celular_arrendatario'] = $values['celular-arrendatario'];
    $fields = self::textFields($values);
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

  /** 13 de diciembre de 2026, 3:45 p. m. (hora de Colombia; sin hora si solo se guardó el día). */
  public static function longDate(mixed $value, mixed $fallback = ''): string
  {
    return DeliveryDate::long($value) ?: DeliveryDate::long($fallback);
  }

  /** 13/12/2026 (fechas de corte: solo el día). */
  public static function shortDate(mixed $value): string
  {
    $stored = DeliveryDate::stored($value);
    return $stored === null ? '' : $stored[0]->format('d/m/Y');
  }
}
