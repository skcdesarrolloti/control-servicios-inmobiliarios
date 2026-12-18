<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\App;
use SCM\Core\Auth;
use SCM\App\SuCasaControlServiciosInmobiliarios;
use SCM\Modules\DeliveryAct\DeliveryActPublicView;

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
// El registro fotográfico (Drive) se abre en otra pestaña; el inventario, en esta misma.
header("Content-Security-Policy: default-src 'none'; style-src 'self' https://fonts.googleapis.com 'unsafe-inline'; font-src 'self' https://fonts.gstatic.com; img-src 'self' https: data:; script-src 'self' 'unsafe-inline'; frame-src https://drive.google.com; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
header('X-Robots-Tag: noindex, nofollow');

$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$actId = (int) ($_GET['numero'] ?? $_GET['id'] ?? 0);
$expires = (int) ($_GET['expires'] ?? 0);
$signature = is_string($_GET['sig'] ?? null) ? trim($_GET['sig']) : '';
$result = [
  'title' => 'Acta de entrega',
  'content' => '<article class="scm-corrective-public-card scm-corrective-public-error"><h1>No disponible</h1><p>No fue posible cargar el acta de entrega.</p></article>',
  'status' => 500,
];

// Con sesión, el inventario abre directo; sin sesión, con su propio enlace firmado.
$view = new DeliveryActPublicView(App::db(), static fn(int $inventoryId): string => Auth::isLoggedIn()
  ? SuCasaControlServiciosInmobiliarios::inventoryPublicUrl($inventoryId)
  : SuCasaControlServiciosInmobiliarios::signedInventoryPublicUrl($inventoryId));

try {
  // Sin sesión del panel solo abre con el enlace firmado y vigente: el número solo no basta.
  if (!Auth::isLoggedIn() && !SuCasaControlServiciosInmobiliarios::deliveryActPublicSignatureValid($actId, $expires, $signature)) {
    $result = [
      'title' => 'Enlace no válido',
      'content' => '<article class="scm-corrective-public-card scm-corrective-public-error"><h1>Enlace no válido o vencido</h1><p role="alert">Solicita a la inmobiliaria un nuevo enlace para consultar esta acta de entrega.</p></article>',
      'status' => 403,
    ];
    http_response_code(403);
  } else {
    $result = $view->render($actId);
    http_response_code((int) ($result['status'] ?? 200));
  }
} catch (Throwable $error) {
  http_response_code(500);
  error_log('[acta-entrega-publica] Error acta #' . $actId . ': ' . $error->getMessage());
}

// Hoja tipo documento, como la página de firma y el acta de satisfacción (DeliverySignature::publicSheet).
$content = (int) ($result['status'] ?? 500) === 200
  ? '<div class="scm-acta scm-acta-print"><button type="button" class="scm-acta-button scm-acta-secondary" data-scm-print>Imprimir</button></div>'
    . \SCM\Modules\DeliverySignature\DeliverySignature::fromRuntime(App::db())->publicSheet('acta', $actId, (string) ($result['content'] ?? ''))
  : '<main class="scm-acta scm-acta-document">' . (string) ($result['content'] ?? '') . '</main>';
$version = $escape(SCM_VERSION);

session_write_close();
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= $escape((string) ($result['title'] ?? 'Acta de entrega')) ?> · SKC SuCasa Inmobiliaria</title>
  <link rel="icon" href="<?= $escape(system_image('portal_favicon_url', SCM_DEFAULT_PORTAL_FAVICON_URL)) ?>" sizes="32x32">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap">
  <link rel="stylesheet" href="assets/css/corrective-review-public.css?v=<?= $version ?>">
  <link rel="stylesheet" href="assets/css/preventive-review.css?v=<?= $version ?>">
  <link rel="stylesheet" href="assets/css/delivery-review.css?v=<?= $version ?>">
  <link rel="stylesheet" href="assets/css/inventory-public.css?v=<?= $version ?>">
  <link rel="stylesheet" href="assets/css/ticket-completion.css?v=<?= $version ?>">
  <link rel="stylesheet" href="assets/css/ticket-completion-document.css?v=<?= $version ?>">
  <link rel="stylesheet" href="assets/css/delivery-signature.css?v=<?= $version ?>">
  <script src="assets/js/corrective-review-public.js?v=<?= $version ?>" defer></script>
  <script src="assets/js/delivery-review-public.js?v=<?= $version ?>" defer></script>
</head>
<body class="scm-acta-page scm-delivery-signature-page"><?= $content ?></body>
</html>
