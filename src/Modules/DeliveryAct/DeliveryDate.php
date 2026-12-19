<?php

declare(strict_types=1);

namespace SCM\Modules\DeliveryAct;

/**
 * Fecha y hora de entrega en hora de Colombia. Se guarda como timestamp Unix real (igual que el resto del panel) en el
 * acta, el inventario y el contrato. Las actas del formulario de WordPress guardaban solo el día (medianoche UTC): esas
 * se leen como fecha sin hora para no correrse al día anterior.
 */
final class DeliveryDate
{
  public const TIMEZONE = 'America/Bogota';

  /** "2026-12-13T15:45" (campo datetime-local) o "2026-12-13 15:45" → timestamp; null si no es válida. */
  public static function parse(string $value, string $timezone = self::TIMEZONE): ?int
  {
    $value = trim($value);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::\d{2})?$/', $value, $m) !== 1) {
      return null;
    }
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $m[1] . ' ' . $m[2], new \DateTimeZone($timezone));
    if ($date === false || $date->format('Y-m-d H:i') !== $m[1] . ' ' . $m[2]) {
      return null;
    }
    $time = $date->getTimestamp();
    // Las 7:00 p. m. de Colombia caen en medianoche UTC y la medianoche de Colombia parece «solo el día»: así guardaban
    // la fecha sin hora los formularios de WordPress (ver stored()). Un segundo de más evita leerlas como fecha sin hora
    // (antes, un recibo a las 7:00 p. m. se mostraba como el día siguiente); la hora visible no cambia.
    if ($time % 86400 === 0 || $date->format('H:i') === '00:00') $time++;
    return $time;
  }

  /** @return array{0:\DateTimeImmutable,1:bool}|null fecha en hora de Colombia y si trae hora. */
  public static function stored(mixed $value, string $timezone = self::TIMEZONE): ?array
  {
    $text = trim(is_scalar($value) ? (string) $value : '');
    if ($text === '' || $text === '0') {
      return null;
    }
    $zone = new \DateTimeZone($timezone);
    if (ctype_digit($text)) {
      $time = (int) $text;
      $time = $time > 100000000000 ? intdiv($time, 1000) : $time;
      if ($time <= 0) {
        return null;
      }
      if ($time % 86400 === 0) {
        // Solo el día, guardado por WordPress a medianoche UTC.
        return [new \DateTimeImmutable(gmdate('Y-m-d', $time) . ' 00:00:00', $zone), false];
      }
      $date = (new \DateTimeImmutable('@' . $time))->setTimezone($zone);
      // El formulario de WordPress también guardaba solo el día a medianoche de Colombia: sin hora.
      return [$date, $date->format('H:i:s') !== '00:00:00'];
    }
    try {
      $date = new \DateTimeImmutable($text, $zone);
    } catch (\Exception) {
      return null;
    }
    return [$date, preg_match('/\d{1,2}:\d{2}/', $text) === 1];
  }

  /** Valor para un campo datetime-local; sin fecha guardada, la hora actual. */
  public static function input(mixed $value, string $timezone = self::TIMEZONE): string
  {
    $stored = self::stored($value, $timezone);
    if ($stored === null) {
      return (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('Y-m-d\TH:i');
    }
    return $stored[1] ? $stored[0]->format('Y-m-d\TH:i') : $stored[0]->format('Y-m-d\T12:00');
  }

  /** "13 de diciembre de 2026, 3:45 p. m." (sin la hora si no se guardó). */
  public static function long(mixed $value, string $timezone = self::TIMEZONE): string
  {
    $stored = self::stored($value, $timezone);
    if ($stored === null) {
      return '';
    }
    [$date, $hasTime] = $stored;
    $months = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $text = $date->format('j') . ' de ' . $months[(int) $date->format('n') - 1] . ' de ' . $date->format('Y');
    return $hasTime ? $text . ', ' . self::hour($date) : $text;
  }

  /** "13/12/2026 3:45 p. m." */
  public static function short(mixed $value, string $timezone = self::TIMEZONE): string
  {
    $stored = self::stored($value, $timezone);
    if ($stored === null) {
      return '';
    }
    return $stored[0]->format('d/m/Y') . ($stored[1] ? ' ' . self::hour($stored[0]) : '');
  }

  private static function hour(\DateTimeImmutable $date): string
  {
    return $date->format('g:i') . ($date->format('A') === 'AM' ? ' a. m.' : ' p. m.');
  }
}
