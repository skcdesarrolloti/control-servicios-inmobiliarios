<?php

declare(strict_types=1);

// Página, API y sesion.php de mentira para tests/session-guard-ui-check.cjs (scm-session.js con SessionController real).
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/vendor/autoload.php';
session_start();
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, rol TEXT, id_cargo TEXT, activo TEXT, user_others_apss TEXT, pass_others_apss TEXT)');
$db = new \SCM\Core\Database($pdo);
foreach ([[7, 'Kellys'], [8, 'Jocabeth']] as [$id, $name]) {
  $db->insert('wp_jet_cct_funcionarios', ['_ID' => $id, 'id_empleado' => (string) ($id * 100), 'nombre' => $name, 'rol' => '', 'id_cargo' => '9', 'activo' => 'Si', 'user_others_apss' => strtolower($name), 'pass_others_apss' => password_hash('clave-de-prueba', PASSWORD_BCRYPT, ['cost' => 4])]);
}
$auth = new \SCM\Core\Auth($db);
$csrf = new \SCM\Core\Csrf('fixture');
$do = (string) ($_GET['do'] ?? 'page');
$json = static function (int $status, array $body): never { http_response_code($status); header('Content-Type: application/json'); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; };
if ($do === 'login') { $auth->attempt((string) ($_GET['user'] ?? 'kellys'), 'clave-de-prueba'); $json(200, []); }
if ($do === 'close') { $_SESSION = []; $json(200, []); }
if ($do === 'sesion') {
  $login = new \SCM\Core\StaffLogin($auth, new \SCM\Support\FileRateLimiter(sys_get_temp_dir() . '/scm-sesion-' . session_id()), '127.0.0.1');
  [$status, $body] = (new \SCM\Http\Controller\SessionController($csrf, $login))->handle($_SERVER['REQUEST_METHOD'], $_GET, $_POST);
  $json($status, $body);
}
if ($do === 'api') {
  if (!\SCM\Core\Auth::isLoggedIn()) $json(401, ['success' => false, 'data' => ['message' => 'Tu sesión se cerró.']]);
  if (!$csrf->verify('scm_nonce', (string) ($_POST['nonce'] ?? $_SERVER['HTTP_X_SCM_NONCE'] ?? ''), false)) { header('X-SCM-Auth: csrf-expired'); $json(403, ['success' => false, 'data' => ['message' => 'Verificación de seguridad fallida.']]); }
  $json(200, ['success' => true, 'data' => ['nota' => $_POST['nota'] ?? '', 'archivo' => isset($_FILES['foto']) ? $_FILES['foto']['size'] : 0, 'user' => \SCM\Core\Auth::user()]]);
}
if (!\SCM\Core\Auth::isLoggedIn()) $auth->attempt('kellys', 'clave-de-prueba');
$tags = str_replace('/public/sesion.php', '/tests/session-guard-ui-fixture.php', \SCM\Views\SessionGuardView::tags('/public'));
?><!doctype html><html lang="es"><head><meta charset="utf-8"><title>Sesión</title><script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script></head><body><?php echo $tags; ?>
<form id="f"><textarea name="nota"></textarea><input type="file" name="foto"><button>Guardar</button></form><pre id="out"></pre>
<?php if (isset($_GET['frame'])): ?><iframe id="frame" src="?" style="width:100%;height:300px"></iframe><?php endif; ?>
<script>
var nonce = <?php echo json_encode($csrf->token('scm_nonce')); ?>;
document.getElementById("f").addEventListener("submit", function (event) {
  event.preventDefault();
  var body = new FormData(event.target); body.set("nonce", nonce);
  fetch("/public/api.php", { method: "POST", body: body }).then(function (r) { return r.json(); }).then(function (j) { document.getElementById("out").textContent += JSON.stringify(j) + "\n"; });
});
window.calendar = function () { return fetch("/public/calendar-api.php?action=x", { method: "POST", headers: { "X-SCM-Nonce": nonce, "Content-Type": "application/json" }, body: "{}" }).then(function (r) { return r.json(); }); };
</script></body></html>
