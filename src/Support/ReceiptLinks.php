<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Vistas del recibo de inmueble (docs/recibo-inmueble-nativo.md): la revisión antes de la desocupación (informe), su acta
 * (la que firma el arrendatario) y el acta de recibo. Con sesión del panel abren con el número; sin sesión exigen el
 * enlace firmado con vencimiento (expires + sig HMAC), como las demás vistas públicas: el número solo no basta.
 */
final class ReceiptLinks
{
  public const REVIEW = 'revision-recibo';
  public const REVIEW_ACT = 'acta-revision-desocupacion';
  public const ACT = 'acta-recibo';
  private const PAGES = [self::REVIEW => 'revision-recibo.php', self::REVIEW_ACT => 'acta-revision-desocupacion.php', self::ACT => 'acta-recibo.php'];
  /** Van en correos y anexos del contrato: duran cinco años, como los del inventario y el acta de entrega. */
  private const TTL = 1825 * 86400;

  public static function url(string $kind, int $id): string
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') . '/' : '';
    return $base . (self::PAGES[$kind] ?? self::PAGES[self::REVIEW]) . '?numero=' . $id;
  }

  public static function signed(string $kind, int $id, ?int $expires = null): string
  {
    $expires = $expires && $expires > time() ? $expires : time() + self::TTL;
    return self::url($kind, $id) . '&expires=' . $expires . '&sig=' . self::signature($kind, $id, $expires);
  }

  public static function valid(string $kind, int $id, int $expires, string $signature): bool
  {
    if ($id <= 0 || $expires <= time() || trim($signature) === '' || !isset(self::PAGES[$kind])) {
      return false;
    }
    return hash_equals(self::signature($kind, $id, $expires), trim($signature));
  }

  private static function signature(string $kind, int $id, int $expires): string
  {
    return hash_hmac('sha256', $kind . '|' . $id . '|' . $expires, (string) SCM_APP_SECRET);
  }
}
