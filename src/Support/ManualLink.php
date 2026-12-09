<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Enlace al Manual Digital SKC (guía de uso de los paneles) en la guía de la pestaña actual.
 *
 * El manual recibe ?app=…&tab=…&subtab=… y abre la guía de esa pantalla. Con MANUAL_TOKEN (el mismo valor en el .env
 * de los dos paneles y del manual) el enlace lleva id_empleado, nombre, exp y firma =
 * HMAC-SHA256("manual|<id_empleado>|<nombre>|<exp>", MANUAL_TOKEN), así el funcionario entra al manual sin contraseña
 * aunque el manual no se conecte a la base de datos.
 * Copia igual en control-servicios-comerciales y control-servicios-inmobiliarios src/Support/ManualLink.php.
 */
final class ManualLink
{
  /** El enlace se arma al cargar la página: sirve por 12 horas. */
  private const TTL = 43200;

  public static function url(string $baseUrl, string $app, string $tab = '', string $subtab = '', string $employeeId = '', string $token = '', string $employeeName = '', ?int $now = null): string
  {
    // MANUAL_URL puede venir con /index.php al final: se quita para no armar …/index.php/index.php.
    $baseUrl = rtrim((string) preg_replace('#/index\.php$#i', '', rtrim(trim($baseUrl), '/')), '/');
    if ($baseUrl === '') {
      return '';
    }
    $query = ['app' => $app];
    if (preg_match('/^[a-z0-9_]{1,60}$/D', $tab) === 1) {
      $query['tab'] = $tab;
      if (preg_match('/^[a-z0-9_]{1,60}$/D', $subtab) === 1) {
        $query['subtab'] = $subtab;
      }
    }
    $employeeId = trim($employeeId);
    $token = trim($token);
    if ($employeeId !== '' && strlen($token) >= 16) {
      $name = mb_substr(trim($employeeName), 0, 120);
      $exp = (string) (($now ?? time()) + self::TTL);
      $query['id_empleado'] = $employeeId;
      $query['nombre'] = $name;
      $query['exp'] = $exp;
      $query['firma'] = self::sign($token, $employeeId, $name, $exp);
    }
    return $baseUrl . '/index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
  }

  /** Misma firma que Auth::signLink del manual. */
  public static function sign(string $token, string $employeeId, string $name, string $exp): string
  {
    return hash_hmac('sha256', 'manual|' . trim($employeeId) . '|' . trim($name) . '|' . trim($exp), trim($token));
  }
}
