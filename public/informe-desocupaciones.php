<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\App;
use SCM\Core\Auth;
use SCM\Modules\ContractMovements\VacateReportDocument;
use SCM\Modules\ContractMovements\VacateReportService;

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: default-src 'none'; style-src 'self' https://fonts.googleapis.com 'unsafe-inline'; font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; script-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
header('X-Robots-Tag: noindex, nofollow');

$escape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$reportId = (int) ($_GET['numero'] ?? 0);
$expires = (int) ($_GET['expires'] ?? 0);
$signature = is_string($_GET['sig'] ?? null) ? trim($_GET['sig']) : '';
$title = 'Informe de desocupaciones';
$content = '<article class="vr-doc"><h1>No disponible</h1><p>No fue posible cargar el informe.</p></article>';
$status = 500;

try {
  // Sin sesión del panel solo abre con el enlace firmado y vigente: el número solo no basta.
  if (!Auth::isLoggedIn() && !VacateReportService::signatureValid($reportId, $expires, $signature)) {
    $status = 403;
    $content = '<article class="vr-doc"><h1>Enlace no válido o vencido</h1><p role="alert">Solicita a cartera un nuevo enlace para consultar este informe.</p></article>';
  } else {
    $report = (new VacateReportService(App::db()))->get($reportId);
    if ($report === null) {
      $status = 404;
      $content = '<article class="vr-doc"><h1>Informe no encontrado</h1><p>Verifica el enlace recibido.</p></article>';
    } else {
      $status = 200;
      $title = 'Informe de desocupaciones · ' . (string) ($report['data']['periodo'] ?? '');
      $logo = (defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '') . '/assets/img/cropped-ISOLOGO-WEB.png';
      $content = VacateReportDocument::render($report, $logo);
    }
  }
} catch (Throwable $error) {
  error_log('[informe-desocupaciones] #' . $reportId . ': ' . $error->getMessage());
}

http_response_code($status);
session_write_close();
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?php echo $escape($title); ?> · SKC SuCasa Inmobiliaria</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/vacate-report.css?v=<?php echo $escape((string) @filemtime(VacateReportDocument::stylesheetPath())); ?>">
  <style>
    body{margin:0;padding:24px 12px;background:#eef2f7;font-family:Poppins,system-ui,sans-serif}
    .vr-actions{max-width:1100px;margin:0 auto 12px;display:flex;justify-content:flex-end}
    .vr-actions button{display:inline-flex;align-items:center;gap:6px;padding:9px 16px;border:0;border-radius:10px;background:#0f1e36;color:#fff;font:600 13px Poppins,system-ui,sans-serif;cursor:pointer}
    .vr-actions button:hover{background:#1E3C76}

  </style>
</head>
<body>
  <?php if ($status === 200): ?>
    <div class="vr-actions"><button type="button" onclick="window.print()">Imprimir o guardar PDF</button></div>
  <?php endif; ?>
  <?php echo $content; ?>
</body>
</html>
