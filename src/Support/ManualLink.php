<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Enlace al Manual Digital SKC (guía de uso de los paneles) en la guía de la pestaña actual.
 *
 * El manual recibe ?app=inmobiliario&tab=…&subtab=… y abre la guía de esa pantalla. Con ACTA_AUTOLOGIN_SECRET el enlace
 * lleva id_empleado y el token de ActaAutologin, así el funcionario entra al manual sin escribir la contraseña.
 * Copia igual en control-servicios-comerciales src/Support/ManualLink.php: mantener las dos alineadas.
 */
final class ManualLink
{
  public static function url(string $baseUrl, string $app, string $tab = '', string $subtab = '', string $employeeId = '', string $secret = ''): string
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
    $secret = trim($secret);
    if ($employeeId !== '' && strlen($secret) >= 32) {
      $query['id_empleado'] = $employeeId;
      $query['token'] = ActaAutologin::tokenFor($secret, $employeeId);
    }
    return $baseUrl . '/index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
  }
}
