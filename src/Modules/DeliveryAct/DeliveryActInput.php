<?php

declare(strict_types=1);

namespace SCM\Modules\DeliveryAct;

use SCM\Modules\Inventory\InventorySchema;

/**
 * Datos del formulario nativo del acta de entrega (copia del JetForm "Añadir acta de entrega"), validados y con las
 * mismas columnas del CCT actas_de_entrega.
 */
final class DeliveryActInput
{
  public const SERVICES = ['Energia' => 'luz', 'Agua' => 'agua', 'Gas' => 'gas'];

  /**
   * @param array<string,mixed> $post
   * @param array{parking:list<string>} $options
   * @param int|null $deliveredAt al crear, la hora en que se guarda el acta (cuando termina el proceso): no se pide.
   * @return array{columns:array<string,string>,with_transport:bool,services:list<string>,delivery:int}
   */
  public static function parse(array $post, array $options, string $timezone = 'America/Bogota', ?int $deliveredAt = null): array
  {
    $text = static function (string $key, int $max = 250) use ($post): string {
      $value = $post[$key] ?? '';
      $value = is_scalar($value) ? (string) $value : '';
      return mb_substr(trim((string) preg_replace('/[ \t]+/u', ' ', str_replace("\0", '', $value))), 0, $max);
    };
    $long = static function (string $key) use ($post): string {
      $value = $post[$key] ?? '';
      return mb_substr(trim(str_replace("\0", '', is_scalar($value) ? (string) $value : '')), 0, 5000);
    };
    $missing = static function (string $label): never {
      throw new \DomainException('Falta: ' . $label . '.');
    };
    $yesNo = static function (string $key, string $label) use ($text, $missing): string {
      $value = $text($key);
      if (!in_array($value, ['Si', 'No'], true)) {
        $missing($label);
      }
      return $value;
    };

    // Fecha y hora de la entrega en hora de Colombia: al crear, la de guardar el acta; al editar, el campo datetime-local.
    $delivery = $deliveredAt ?? DeliveryDate::parse($text('fecha_entrega', 20), $timezone);
    if ($delivery === null) {
      $missing('fecha y hora de entrega');
    }

    $columns = ['fecha_entrega' => (string) $delivery];
    $columns['tiene_parqueadero'] = $yesNo('tiene_parqueadero', '¿tiene parqueadero?');
    $parking = $columns['tiene_parqueadero'] === 'Si';
    $columns['tipo_parqueadero'] = $parking ? $text('tipo_parqueadero', 80) : '';
    if ($parking && $columns['tipo_parqueadero'] === '') $missing('tipo de parqueadero');
    if ($parking && ($options['parking'] ?? []) !== [] && !in_array($columns['tipo_parqueadero'], $options['parking'], true)) {
      throw new \DomainException('El tipo de parqueadero no es válido.');
    }
    $columns['parqueaderos'] = $parking ? $text('parqueaderos', 80) : '';
    if ($parking && $columns['parqueaderos'] === '') $missing('parqueaderos');
    $columns['numero_parqueadero'] = $parking ? $text('numero_parqueadero', 80) : '';
    if ($parking && $columns['numero_parqueadero'] === '') $missing('número de parqueadero');
    $columns['tiene_deposito'] = $yesNo('tiene_deposito', '¿tiene depósito?');
    $columns['depositos'] = $columns['tiene_deposito'] === 'Si' ? $text('depositos', 80) : '';
    if ($columns['tiene_deposito'] === 'Si' && $columns['depositos'] === '') $missing('depósitos');

    foreach (['arrendatario' => 'nombre del arrendatario', 'cedula_arrendatario' => 'documento del arrendatario', 'correo_arrendatario' => 'correo del arrendatario', 'celular_arrendatario' => 'celular del arrendatario'] as $key => $label) {
      $columns[$key] = $text($key, 150);
      if ($columns[$key] === '') $missing($label);
    }
    $columns['correo_arrendatario'] = mb_strtolower($columns['correo_arrendatario'], 'UTF-8');
    if (filter_var($columns['correo_arrendatario'], FILTER_VALIDATE_EMAIL) === false) {
      throw new \DomainException('El correo del arrendatario no es válido.');
    }
    $columns['tiene_delegado'] = $yesNo('tiene_delegado', '¿tiene delegado?');
    $delegate = $columns['tiene_delegado'] === 'Si';
    foreach (['delegado' => 'nombre del delegado', 'cedula_delegado' => 'documento del delegado', 'correo_delegado' => 'correo del delegado', 'celular_delegado' => 'celular del delegado'] as $key => $label) {
      $columns[$key] = $delegate ? $text($key, 150) : '';
      if ($delegate && $columns[$key] === '') $missing($label);
    }
    if ($delegate) {
      $columns['correo_delegado'] = mb_strtolower($columns['correo_delegado'], 'UTF-8');
      if (filter_var($columns['correo_delegado'], FILTER_VALIDATE_EMAIL) === false) {
        throw new \DomainException('El correo del delegado no es válido.');
      }
    }

    $columns['observaciones'] = $long('observaciones') ?: 'Ninguna';

    $services = self::list($post['servicios'] ?? [], array_keys(self::SERVICES));
    $columns['servicios_publicos'] = serialize($services);
    $labels = ['luz' => 'energía', 'agua' => 'agua', 'gas' => 'gas'];
    foreach (self::SERVICES as $service => $key) {
      $active = in_array($service, $services, true);
      $columns[$key] = $active ? $text($key, 100) : '';
      $columns['medidor_' . $key] = $active ? $text('medidor_' . $key, 100) : '';
      $columns['lectura_inicial_' . $key] = $active ? $text('lectura_inicial_' . $key, 50) : '';
      $cut = $active ? $text('fecha_corte_' . $key, 10) : '';
      $columns['fecha_corte_' . $key] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $cut) === 1 ? $cut : '';
      if (!$active) continue;
      // Servicio marcado: número, medidor y lectura inicial reales (no 0, x, xx, «no aplica»…).
      $number = ['luz' => 'El NIC de energía', 'agua' => 'La póliza de agua', 'gas' => 'El contrato de gas'][$key];
      foreach ([ServiceData::identifierError($number, $columns[$key]), ServiceData::identifierError('El medidor de ' . $labels[$key], $columns['medidor_' . $key]), ServiceData::readingError('La lectura inicial de ' . $labels[$key], $columns['lectura_inicial_' . $key])] as $error) {
        if ($error !== '') throw new \DomainException($error);
      }
    }

    $agreements = self::list($post['acuerdos'] ?? [], array_keys(InventorySchema::agreements()));
    $columns['acuerdos_precontractuales'] = serialize($agreements);
    foreach (InventorySchema::agreements() as $label => $column) {
      $columns[$column] = in_array($label, $agreements, true) ? $long($column) : '';
      if (in_array($label, $agreements, true) && $columns[$column] === '') {
        throw new \DomainException('Marcaste «Acuerdos con ' . mb_strtolower($label, 'UTF-8') . '» pero no escribiste cuáles: escríbelos o quita la marca.');
      }
    }

    return ['columns' => $columns, 'with_transport' => $text('con_transporte') === 'Si', 'services' => $services, 'delivery' => $delivery];
  }

  /** @param list<string> $allowed @return list<string> */
  private static function list(mixed $raw, array $allowed): array
  {
    $values = is_array($raw) ? array_map(static fn($item): string => trim(is_scalar($item) ? (string) $item : ''), $raw) : [];
    return array_values(array_intersect($allowed, $values));
  }
}
