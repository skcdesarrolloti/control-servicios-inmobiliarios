<?php

declare(strict_types=1);

// Borradores de formularios del panel en el servidor (tabla compartida scm_form_drafts). Lo usa
// assets/js/server-drafts.js junto a la copia local del navegador. Solo con sesión del panel y desde la misma app:
// cada funcionario lee, guarda y borra únicamente los suyos.

ob_start();
require dirname(__DIR__) . '/bootstrap/app.php';
ob_end_clean();

use SCM\Core\App;
use SCM\Core\Auth;
use SCM\Support\FormDraftStore;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');

$respond = static function (int $status, array $body): never {
  http_response_code($status);
  echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  $respond(405, ['success' => false, 'data' => ['message' => 'Método no permitido.']]);
}
if (!Auth::isLoggedIn()) {
  header('X-SCM-Auth: required');
  $respond(401, ['success' => false, 'data' => ['message' => 'Sin sesión: el borrador queda solo en este navegador.', 'code' => 'AUTH_REQUIRED']]);
}
// Un encabezado propio no se puede enviar desde otro sitio sin permiso CORS, y se rechaza un Origin distinto.
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$host = (string) ($_SERVER['HTTP_HOST'] ?? '');
if (($_SERVER['HTTP_X_SCM_DRAFT'] ?? '') !== '1' || ($origin !== '' && strcasecmp((string) parse_url($origin, PHP_URL_HOST) . ((int) parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : ''), $host) !== 0)) {
  $respond(403, ['success' => false, 'data' => ['message' => 'Solicitud no permitida.']]);
}

$raw = (string) file_get_contents('php://input', false, null, 0, FormDraftStore::MAX_BYTES + 65536);
$input = json_decode($raw, true);
if (!is_array($input)) {
  $respond(400, ['success' => false, 'data' => ['message' => 'Solicitud inválida.']]);
}

try {
  $db = App::db();
  $store = new FormDraftStore($db);
  $employee = Auth::employeeId() ?: (string) Auth::userId();
  $key = (string) ($input['key'] ?? '');
  $operation = (string) ($input['operation'] ?? 'get');
  if ($operation === 'save') {
    $respond(200, ['success' => true, 'data' => ['updated_at' => $store->save($key, $employee, $input['data'] ?? null)]]);
  }
  if ($operation === 'delete') {
    $store->delete($key, $employee);
    $respond(200, ['success' => true, 'data' => ['status' => 'deleted']]);
  }
  $draft = $store->load($key, $employee);
  $respond(200, ['success' => true, 'data' => ['draft' => $draft['datos'] ?? null, 'updated_at' => $draft['updated_at'] ?? '']]);
} catch (\DomainException $error) {
  $respond(400, ['success' => false, 'data' => ['message' => $error->getMessage()]]);
} catch (\Throwable $error) {
  error_log('[borrador] ' . $error->getMessage());
  $respond(500, ['success' => false, 'data' => ['message' => 'No se pudo guardar el borrador en el servidor.']]);
}
