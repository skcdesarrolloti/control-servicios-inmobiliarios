<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Enlace del registro fotográfico de la revisión antes de la ocupación y del inventario: el enlace de la carpeta de Drive o
 * "No asignado", que es lo que traen los contratos que aún no se asignan (hay revisiones e inventarios que se hacen antes).
 * Solo un enlace real reemplaza el del contrato.
 */
final class PhotoRecordLink
{
  public const NOT_ASSIGNED = 'No asignado';

  /** "no asignado", "No Asignada"… quedan como "No asignado"; lo demás, sin espacios a los lados. */
  public static function normalize(string $value): string
  {
    $value = trim($value);
    return preg_match('/^no\s*asignad[oa]$/iu', $value) === 1 ? self::NOT_ASSIGNED : $value;
  }

  public static function isUrl(string $value): bool
  {
    $value = trim($value);
    return preg_match('#^https?://#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false;
  }

  /** ¿Es un valor aceptado? Un enlace válido o "No asignado". */
  public static function isValid(string $value): bool
  {
    $value = self::normalize($value);
    return $value === self::NOT_ASSIGNED || self::isUrl($value);
  }
}
