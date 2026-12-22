<?php

declare(strict_types=1);

// Sesión cerrada con el panel abierto: entrar de nuevo sin recargar (public/sesion.php, SessionController, scm-session.js).
require dirname(__DIR__) . '/vendor/autoload.php';

use SCM\Core\Auth;
use SCM\Core\Csrf;
use SCM\Core\Database;
use SCM\Core\StaffLogin;
use SCM\Http\Controller\SessionController;
use SCM\Support\FileRateLimiter;

$check = static function (bool $condition, string $message): void {
  if (!$condition) throw new RuntimeException($message);
};

ini_set('session.use_cookies', '0');
session_cache_limiter('');
session_start();
$_SESSION = [];
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, rol TEXT, id_cargo TEXT, activo TEXT, user_others_apss TEXT, pass_others_apss TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_cargos (_ID INTEGER PRIMARY KEY, nombre_cargo TEXT)');
$db = new Database($pdo);
foreach ([[7, '1508', 'Libia', 'libia'], [8, '5', 'Julian', 'julian']] as [$id, $employee, $name, $user]) {
  $db->insert('wp_jet_cct_funcionarios', ['_ID' => $id, 'id_empleado' => $employee, 'nombre' => $name, 'rol' => '', 'id_cargo' => '9', 'activo' => 'Si', 'user_others_apss' => $user, 'pass_others_apss' => password_hash('clave-de-prueba', PASSWORD_BCRYPT, ['cost' => 4])]);
}
$limits = sys_get_temp_dir() . '/scm-sesion-' . bin2hex(random_bytes(4));
$csrf = new Csrf(str_repeat('s', 40));
$controller = new SessionController($csrf, new StaffLogin(new Auth($db), new FileRateLimiter($limits), '127.0.0.1'));
$enter = static function (string $user, string $pass, string $owner = '7') use ($controller): array {
  [, $body] = $controller->handle('GET', [], []);
  return $controller->handle('POST', [], ['username' => $user, 'password' => $pass, 'persona' => $owner, '_csrf_token' => $body['data']['csrf'] ?? '']);
};

try {
  [$status, $body] = $controller->handle('GET', ['persona' => '7'], []);
  $check($status === 200 && !$body['data']['abierta'] && !isset($body['data']['tokens']), 'Con la sesión cerrada no se entregan tokens.');
  $check($controller->handle('POST', [], ['username' => 'libia', 'password' => 'clave-de-prueba', 'persona' => '7'])[0] === 422 && !Auth::isLoggedIn(), 'Sin token del formulario no entra.');

  [$status, $body] = $enter('libia', 'clave-de-prueba');
  $token = $body['data']['tokens']['panel'] ?? '';
  $check($status === 200 && $csrf->verify('scm_nonce', $token, false), 'La misma persona entra y recibe un token que sirve.');
  $tab = $csrf->token('scm_nonce');
  for ($i = 0; $i < 60; $i++) $body = $controller->handle('GET', ['persona' => '7'], [])[1];
  $check($body['data']['tokens']['panel'] === $tab && $csrf->verify('scm_nonce', $token, false), 'Preguntar por la sesión no gasta los tokens de las otras pestañas.');

  [$status, $body] = $enter('julian', 'clave-de-prueba');
  $check($status === 409 && !isset($body['data']['tokens']) && str_contains($body['data']['message'], 'Entraste como Julian'), 'Otra persona no recibe los tokens de la página.');
  $check(!$csrf->verify('scm_nonce', $token, false), 'Las pestañas que dejó abiertas la anterior no guardan a nombre de la nueva.');
  $check($enter('libia', 'clave-de-prueba')[0] === 200, 'Su dueña puede entrar encima.');

  $_SESSION = [];
  for ($i = 0; $i < 10; $i++) $check($enter('libia', 'mala')[0] === 422, 'Contraseña incorrecta.');
  $check($enter('libia', 'clave-de-prueba')[0] === 429, 'Los intentos se limitan como en el login.');
} finally {
  foreach (glob($limits . '/*') ?: [] as $file) unlink($file);
  if (is_dir($limits)) rmdir($limits);
}

$root = dirname(__DIR__);
foreach (['src/App/Concerns/RendersDashboard.php', 'src/Views/ReviewPageView.php', 'src/Views/QuotePageView.php', 'src/Modules/ClosingSheets/ClosingSheetPageView.php', 'src/Modules/ClosingSheets/ClosingSheetFlowView.php', 'public/crear-acta.php'] as $page) {
  $check(str_contains((string) file_get_contents($root . '/' . $page), 'SessionGuardView::tags('), $page . ' debe incluir el aviso de sesión cerrada.');
}
$_SESSION = [];
$check(\SCM\Views\SessionGuardView::tags('/public') === '', 'Las páginas públicas sin sesión no lo llevan.');

echo "Session guard checks passed.\n";
