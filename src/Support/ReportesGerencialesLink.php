<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Enlace firmado a Reportes gerenciales: dice quién entra (id_empleado) para que Reportes muestre lo que ve su cargo.
 * Copia de `control-servicios-comerciales/src/Support/ReportesGerencialesLink.php` (mantener ambas iguales) y el mismo
 * formato que verifica Reportes (`reportes/backend/AccesoFirma.php`): base64url(json) . "." . base64url(hmac_sha256).
 * Vence en 10 minutos, por eso se firma al hacer clic (`public/reportes-gerenciales.php`) y no al pintar la página.
 * El secreto es REPORTES_ENLACE_SECRET (.env), el mismo de Reportes; sin él el enlace va sin firma y Reportes se ve
 * como antes.
 */
final class ReportesGerencialesLink
{
  public const TTL = 600;

  /** Tablero de Reportes gerenciales (el mismo que abre el panel comercial). */
  public const REPORTS_URL = 'https://reportes-gerenciales-skc.netlify.app/dashboard/informe-anual';

  public static function secret(): string
  {
    $value = trim((string) (getenv('REPORTES_ENLACE_SECRET') ?: ($_ENV['REPORTES_ENLACE_SECRET'] ?? '')));
    return strlen($value) >= 32 ? $value : '';
  }

  /** Dirección del tablero con el año en curso (Bogotá). */
  public static function reportsUrl(?int $now = null): string
  {
    $year = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new \DateTimeZone('America/Bogota'))->format('Y');
    return self::REPORTS_URL . '?' . http_build_query(['anio' => $year]);
  }

  public static function token(string $employeeId, string $secret, ?int $now = null): string
  {
    $payload = ['t' => 'enlace', 'id' => $employeeId, 'exp' => ($now ?? time()) + self::TTL, 'n' => bin2hex(random_bytes(6))];
    $body = self::b64((string) json_encode($payload, JSON_UNESCAPED_UNICODE));
    return $body . '.' . self::b64(hash_hmac('sha256', $body, $secret, true));
  }

  /** La dirección de Reportes con el parámetro `acceso`; sin secreto o sin funcionario, la dirección tal cual. */
  public static function signed(string $url, string $employeeId, ?string $secret = null, ?int $now = null): string
  {
    $secret ??= self::secret();
    $employeeId = trim($employeeId);
    if ($secret === '' || $employeeId === '' || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $employeeId) !== 1) {
      return $url;
    }
    return $url . (str_contains($url, '?') ? '&' : '?') . 'acceso=' . rawurlencode(self::token($employeeId, $secret, $now));
  }

  private static function b64(string $text): string
  {
    return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
  }
}
