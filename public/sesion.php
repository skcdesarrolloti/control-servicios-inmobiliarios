<?php

declare(strict_types=1);

// Sesión del panel para scm-session.js: GET dice si sigue abierta; POST entra de nuevo sin recargar la página.
ob_start();
require_once dirname(__DIR__) . '/bootstrap/app.php';
ob_end_clean();

$login = new \SCM\Core\StaffLogin($scmAuth, new \SCM\Support\FileRateLimiter(SCM_STORAGE_PATH . '/data/rate-limits'), (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
[$status, $body] = (new \SCM\Http\Controller\SessionController($scmCsrf, $login))->handle((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $_GET, $_POST);
http_response_code($status);
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
