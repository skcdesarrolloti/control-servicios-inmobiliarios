<?php

declare(strict_types=1);

// Aviso de eSignatures del inventario y del acta de entrega. eSignatures tiene un solo webhook por cuenta (el del panel
// comercial, dashboard-comercial/public/esignatures-webhook.php), que reenvía aquí los contratos que no son mandatos.
// Ver src/Modules/DeliverySignature/DeliverySignatureWebhook.php y docs/firma-inventario-acta-esignatures.md.
ob_start();
require_once dirname(__DIR__) . '/bootstrap/app.php';
ob_end_clean();
session_write_close();

$respond = static function (int $status, string $message): void {
  http_response_code($status);
  header('Content-Type: text/plain; charset=UTF-8');
  header('Cache-Control: no-store');
  header('X-Robots-Tag: noindex, nofollow');
  echo $message;
  exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  $respond(405, 'Método no permitido');
}
$api = \SCM\Support\ESignatures::fromConfig($scmConfig);
if ($api === null) {
  $respond(503, 'Firma digital sin configurar');
}
$body = (string) file_get_contents('php://input', false, null, 0, 262144);
$notice = json_decode($body, true);
if (!is_array($notice)) {
  $respond(400, 'Aviso inválido');
}
// Como en el panel comercial, la firma del aviso solo se registra si no coincide: lo que importa se consulta a la API.
if (!\SCM\Support\ESignatures::validSignature($body, (string) ($_SERVER['HTTP_X_SIGNATURE_SHA256'] ?? ''), (string) ($scmConfig['esignatures_token'] ?? ''))) {
  error_log('[firma-entrega:webhook] Aviso con firma X-Signature-SHA256 que no coincide.');
}
try {
  $webhook = new \SCM\Modules\DeliverySignature\DeliverySignatureWebhook(\SCM\Core\App::db(), $api, \SCM\Modules\DeliverySignature\DeliverySignatureWebhook::downloader(\SCM\Support\StoredFileService::fromRuntime()));
  $respond(200, $webhook->process($notice));
} catch (\Throwable $error) {
  error_log('[firma-entrega:webhook] ' . $error->getMessage());
  $respond(500, 'No se pudo procesar el aviso');
}
