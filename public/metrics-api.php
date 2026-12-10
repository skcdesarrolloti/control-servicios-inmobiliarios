<?php

declare(strict_types=1);

// API de solo lectura de Métricas para otras aplicaciones. Token en METRICS_API_TOKENS. Ver docs/api-metricas.md.
ob_start();
require_once dirname(__DIR__) . '/bootstrap/app.php';
ob_end_clean();

use SCM\Modules\Metrics\EmployeeBudgetReport;
use SCM\Modules\Metrics\MetricsApi;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
session_write_close();
set_time_limit(120);
ini_set('memory_limit', '512M');

// Apache a veces solo entrega Authorization como REDIRECT_HTTP_AUTHORIZATION.
$headers = [
  'authorization' => (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''),
  'x-api-key' => (string) ($_SERVER['HTTP_X_API_KEY'] ?? ''),
];
$app = new \SCM\App\SuCasaControlServiciosInmobiliarios($scmDb);
$api = new MetricsApi((string) ($scmConfig['metrics_api_tokens'] ?? ''), [
  'casos' => static fn(): array => (new \SCM\Modules\Metrics\CaseMetricsReport($scmDb))->snapshot(),
  'cotizaciones' => static fn(): array => (new \SCM\Modules\Metrics\QuoteMetricsReport($scmDb, \SCM\Core\App::settings()))->snapshot(),
  'contratos' => static fn(): array => (new \SCM\Modules\ContractMovements\ContractMovementsReport($scmDb))->snapshot(),
  'costo' => static fn(string $scope): array => (new \SCM\Modules\Metrics\MaintenanceCostBenefitReport($scmDb))->snapshot($scope),
  'mantenimiento' => static fn(string $report, int $fromTs, int $toTs, string $to): array => $app->maintenanceMetricsData($report, $fromTs, $toTs, $to),
  'funcionarios' => static fn(): array => \SCM\Support\FuncionarioOptions::panelFuncionarios($scmDb),
  'presupuesto' => static function (string $id, string $cargo, int $year, int $month, string $cut): array {
    $remote = EmployeeBudgetReport::remote();
    return $remote->build($id, $year, $month) + ['cumplimiento' => $remote->compliance($id, $cargo, $year, $month, $cut)];
  },
]);

try {
  $result = $api->handle((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $_GET, $headers);
} catch (\Throwable $exception) {
  $reference = bin2hex(random_bytes(6));
  error_log(sprintf('[metrics-api:%s] reporte=%s %s in %s:%d', $reference, preg_replace('/[^a-z_]/', '', (string) ($_GET['reporte'] ?? '')), $exception->getMessage(), $exception->getFile(), $exception->getLine()));
  $result = ['status' => 500, 'body' => ['success' => false, 'message' => 'No se pudo generar el reporte. Referencia: ' . $reference, 'data' => ['error_code' => 'metrics_api_failed', 'error_id' => $reference]]];
}
http_response_code($result['status']);
if ($result['status'] === 401) header('WWW-Authenticate: Bearer');
echo json_encode($result['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
