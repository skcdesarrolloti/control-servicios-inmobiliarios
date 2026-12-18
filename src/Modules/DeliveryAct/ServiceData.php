<?php

declare(strict_types=1);

namespace SCM\Modules\DeliveryAct;

/**
 * Datos de los servicios públicos marcados en el acta de entrega, el acta de recibo y la revisión antes de la
 * desocupación: deben ser los reales. No se acepta relleno como 0, 00, x, xx, xxx, «-», «N/A», «no aplica» o «no tiene»
 * (si el inmueble no tiene el servicio, se desmarca). Ver docs/firma-inventario-acta-entrega.md y docs/recibo-inmueble-nativo.md.
 */
final class ServiceData
{
  /** Palabras que no son un dato (se comparan sin espacios, tildes ni signos y en mayúscula). */
  private const NO_DATA = ['NA', 'NOAPLICA', 'NOTIENE', 'NOHAY', 'SINDATO', 'SINDATOS', 'SININFORMACION', 'SININFO', 'NINGUNO', 'NINGUNA', 'PENDIENTE', 'SD', 'SN', 'NOSE', 'NOSABE', 'NULL', 'NONE', 'NADA', 'NR', 'NOREGISTRA', 'OTRO'];

  /** Letras y números en mayúscula, sin tildes, espacios ni signos. */
  private static function compact(string $value): string
  {
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    return strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $ascii === false ? $value : $ascii));
  }

  /** ¿Relleno en vez de un dato? Vacío, solo ceros o equis (0, 00, x, xx, 0x…), un mismo carácter repetido o «no aplica». */
  public static function isFiller(string $value): bool
  {
    $clean = self::compact($value);
    return $clean === ''
      || preg_match('/^[0X]+$/', $clean) === 1
      || preg_match('/^(.)\1+$/', $clean) === 1
      || in_array($clean, self::NO_DATA, true);
  }

  /** NIC, póliza, número de contrato o medidor: dato real de al menos 3 letras o números. Devuelve el error o ''. */
  public static function identifierError(string $label, string $value): string
  {
    if (trim($value) === '') return 'Falta ' . $label . '.';
    if (self::isFiller($value) || strlen(self::compact($value)) < 3) {
      return $label . ' no es un dato válido («' . mb_substr(trim($value), 0, 20, 'UTF-8') . '»): escribe el dato real, no 0, x, xx, xxx ni «no aplica». Si el inmueble no tiene el servicio, desmárcalo.';
    }
    return '';
  }

  /** Lectura del medidor: un número mayor que 0 (con decimales si los tiene). Devuelve el error o ''. */
  public static function readingError(string $label, string $value): string
  {
    $value = trim($value);
    if ($value === '') return 'Falta ' . $label . '.';
    // Solo números (con puntos o comas de miles o decimales) y no todo en cero.
    $digits = (string) preg_replace('/[ .,]/', '', $value);
    if ($digits === '' || !ctype_digit($digits) || ltrim($digits, '0') === '') {
      return $label . ' no es válida («' . mb_substr($value, 0, 20, 'UTF-8') . '»): escribe la lectura real del medidor, un número mayor que 0. Si el inmueble no tiene el servicio, desmárcalo.';
    }
    return '';
  }
}
