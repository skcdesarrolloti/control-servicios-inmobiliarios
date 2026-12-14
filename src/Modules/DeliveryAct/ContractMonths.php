<?php

declare(strict_types=1);

namespace SCM\Modules\DeliveryAct;

/**
 * Meses de las revisiones del contrato desde la fecha de entrega. Copia del hook de JetForm "crear-meses-contratos":
 * revisión de servicios públicos = mes de la entrega + 3 meses; revisión preventiva = mes de la entrega + 1 año.
 */
final class ContractMonths
{
  /** @return array{mes_revision_servicios:int,mes_preventiva:int}|null */
  public static function fromDelivery(mixed $deliveryDate, string $timezone = 'America/Bogota'): ?array
  {
    $raw = trim(is_scalar($deliveryDate) ? (string) $deliveryDate : '');
    if ($raw === '') {
      return null;
    }
    try {
      $zone = new \DateTimeZone($timezone);
      if (is_numeric($raw)) {
        $timestamp = (int) $raw;
        if ($timestamp > 9999999999) {
          $timestamp = intdiv($timestamp, 1000);
        }
        $date = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
      } else {
        $date = new \DateTimeImmutable($raw, $zone);
      }
    } catch (\Exception) {
      return null;
    }
    return [
      'mes_revision_servicios' => (int) $date->modify('+3 months')->format('n'),
      'mes_preventiva' => (int) $date->modify('+1 year')->format('n'),
    ];
  }
}
