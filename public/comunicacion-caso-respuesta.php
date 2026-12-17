<?php
declare(strict_types=1);
// Respuesta del destinatario desde el enlace firmado de public/comunicacion-caso.php. Sin sesión: exige la misma firma.
require dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\App;
use SCM\Modules\LegalCases\LegalCaseService;
use SCM\Modules\LegalCases\LegalCommunicationService;
use SCM\Modules\LegalCases\LegalDeliveryGateway;
use SCM\Modules\LegalCases\LegalPublicReplyService;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
session_write_close();

$respond = static function (int $status, array $data): void {
  http_response_code($status);
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $respond(405, ['ok' => false, 'message' => 'Método no permitido.']);
$id = (int) ($_POST['numero'] ?? 0);
if (!LegalCommunicationService::validLink($id, (int) ($_POST['expires'] ?? 0), is_string($_POST['sig'] ?? null) ? $_POST['sig'] : '')) {
  $respond(403, ['ok' => false, 'message' => 'El enlace no es válido o venció. Solicita uno nuevo a SKC SuCasa Inmobiliaria.']);
}
try {
  $db = App::db();
  (new LegalPublicReplyService($db, new LegalCaseService($db, App::settings()), new LegalDeliveryGateway($db)))->reply($id, (string) ($_POST['respuesta'] ?? ''));
  $respond(200, ['ok' => true, 'message' => 'Recibimos tu respuesta. Quedó registrada y el funcionario a cargo fue notificado.']);
} catch (DomainException $error) {
  $respond(422, ['ok' => false, 'message' => $error->getMessage()]);
} catch (Throwable $error) {
  error_log('[legal-public-reply] #' . $id . ': ' . $error->getMessage());
  $respond(500, ['ok' => false, 'message' => 'No fue posible registrar tu respuesta. Intenta nuevamente.']);
}
