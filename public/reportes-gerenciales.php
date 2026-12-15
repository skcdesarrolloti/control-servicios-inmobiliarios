<?php

declare(strict_types=1);

/**
 * Reportes gerenciales: firma el enlace con el funcionario de la sesión en el momento del clic y redirige al tablero.
 * Reportes muestra lo que ve su cargo (Configuración › Visibilidad por cargo, allá). Requiere el permiso de pestaña
 * `reportes_gerenciales` (Permisos › Métricas), el mismo que muestra el enlace en el menú de usuario.
 * Copia de `control-servicios-comerciales/public/reportes-gerenciales.php`, con los permisos de este panel.
 */
require_once dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\Auth;
use SCM\Support\ReportesGerencialesLink;

if (!Auth::isLoggedIn()) {
  header('Location: ' . SCM_BASE_URL . '/login.php');
  exit;
}

$app = new \SCM\App\SuCasaControlServiciosInmobiliarios($scmDb);
if (!$app->userCanAccessTab('reportes_gerenciales')) {
  http_response_code(403);
  header('Content-Type: text/plain; charset=utf-8');
  exit('Su cargo no tiene permiso para abrir los Reportes gerenciales.');
}

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Location: ' . ReportesGerencialesLink::signed(ReportesGerencialesLink::reportsUrl(), Auth::employeeId()));
exit;
