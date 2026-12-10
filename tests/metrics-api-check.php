<?php

declare(strict_types=1);

// API de Métricas con fuentes falsas: autenticación, periodos y resúmenes; no toca la base real.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require dirname(__DIR__) . '/vendor/autoload.php';

use SCM\Modules\Metrics\MetricsApi;

$check = static function (bool $condition, string $message): void {
  if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
  echo "PASS: {$message}\n";
};

$token = str_repeat('a', 40);
$auth = ['authorization' => 'Bearer ' . $token];
$today = new DateTimeImmutable('2026-03-15', new DateTimeZone('America/Bogota'));
$budgetCalls = [];
$sources = [
  'casos' => static fn(): array => [
    'columns' => ['estado', 'estado_administrativo', 'tema', 'departamento', 'funcionario', 'fecha', 'cerrado'],
    'dictionaries' => ['estado' => ['Nuevo', 'Cerrado', 'En proceso'], 'estado_administrativo' => [''], 'tema' => ['Reparaciones', 'Contable'], 'departamento' => ['Mantenimiento']],
    'rows' => [
      [0, 0, 0, 0, '10', '2026-03-02', null],
      [1, 0, 0, 0, '10', '2026-02-10', '2026-03-05'],
      [2, 0, 1, 0, '20', '2026-01-02', null],
      [1, 0, 1, 0, '20', '2026-03-10', '2026-03-12'],
    ],
    'funcionarios' => ['10' => ['name' => 'Ana', 'active' => true], '20' => ['name' => 'Luis', 'active' => true]],
  ],
  'cotizaciones' => static fn(): array => [
    'columns' => ['id', 'ticket', 'contrato', 'inmueble', 'direccion', 'destinatario', 'categoria', 'estado', 'enviada', 'fecha', 'respuesta', 'total', 'admin', 'tipo'],
    'rows' => [
      [1, 'T1', 'C1', 'I1', '', '', 'Correctiva', 'Aprobada', true, '2026-02-20', '2026-03-03', 1000000, 100000, 'correctiva'],
      [2, 'T2', 'C2', 'I2', '', '', 'Correctiva', 'Esperando respuesta', false, '2026-03-04', null, 500000, 50000, 'correctiva'],
    ],
  ],
  'contratos' => static fn(): array => [
    'columns' => ['id', 'contrato', 'estado', 'ingreso', 'egreso', 'fin', 'canon', 'tipo', 'destinacion', 'gestion', 'funcionario', 'direccion', 'arrendatario', 'inmueble', 'admin', 'meses', 'dias_gracia', 'dias_gracia_fuente', 'estado_simi', 'obs_simi', 'derechos', 'tasa_admin'],
    'rows' => [
      [1, '873', 'entregado', '2026-03-01', null, null, 2000000, 'Apartamento', 'Vivienda', '', '10', 'Torres de San José C 32', 'Ricardo José Vásquez', '10680', 220000, 12, 0, 'contrato', 'Correcto', '', 20.0, 10.0],
      [2, 'B', 'recibido', '2025-01-01', '2026-03-08', null, 1500000, 'Local', 'Comercio', '', '10', '', 'Otra Persona', '', 0, null, null, '', '', '', null, null],
      [3, 'C', 'por_recibir', '2025-06-01', null, null, 1000000, 'Casa', 'Vivienda', '', '20', '', '', '', 0, null, null, '', '', '', null, null],
    ],
    'funcionarios' => ['10' => 'Ana'],
  ],
  'costo' => static fn(string $scope): array => [
    'income_source' => $scope === 'entrega_recibo' ? 'contratos' : 'cotizaciones',
    'income_columns' => ['id', 'ticket', 'contrato', 'inmueble', 'tipo', 'fecha', 'total', 'admin'],
    'income' => [[1, 'T1', 'C1', 'I1', 'correctiva', '2026-03-03', 1000000, 100000]],
    'contract_columns' => ['id', 'contrato', 'inmueble', 'entrega', 'canon', 'tasa', 'derechos'],
    'contracts' => [[1, 'A', 'I1', '2026-03-01', 2000000, 10.0, 5.0]],
    'expense_columns' => ['id', 'ticket', 'inmueble', 'categoria', 'funcionario', 'fecha', 'servicio', 'transporte', 'total', 'estado'],
    'expense' => [[9, 'T1', 'I1', 'Correctiva', 'X', '2026-03-04', 30000, 10000, 40000, 'pagado']],
    'excluded' => ['count' => 0, 'value' => 0], 'undated' => [], 'expense_note' => 'Gastos de prueba.',
  ],
  'mantenimiento' => static fn(string $report, int $fromTs, int $toTs, string $to): array => ['fuente' => $report, 'to' => $to],
  'funcionarios' => static fn(): array => [['id' => '10', 'name' => 'Ana', 'id_cargo' => '3']],
  'presupuesto' => static function (string $id, string $cargo, int $year, int $month, string $cut) use (&$budgetCalls): array {
    $budgetCalls[] = [$id, $cargo, $year, $month, $cut];
    return ['activities' => [], 'cumplimiento' => []];
  },
];

$api = new MetricsApi($token . ', corto', $sources, $today);

$check((new MetricsApi('', $sources, $today))->handle('GET', [], $auth)['status'] === 503, 'sin tokens configurados la API no responde datos');
$check($api->handle('GET', ['reporte' => 'casos'], [])['status'] === 401, 'sin token responde 401');
$check($api->handle('GET', ['reporte' => 'casos'], ['authorization' => 'Bearer corto'])['status'] === 401, 'los tokens de menos de 32 caracteres se ignoran');
$check($api->handle('GET', ['reporte' => 'casos'], ['x-api-key' => $token])['status'] === 200, 'acepta el token en X-Api-Key');
$check($api->handle('POST', ['reporte' => 'casos'], $auth)['status'] === 405, 'solo lectura: POST responde 405');
$check($api->handle('GET', ['reporte' => 'nada'], $auth)['status'] === 404, 'reporte desconocido responde 404');
$check(count($api->handle('GET', [], $auth)['body']['data']['reportes']) === count(MetricsApi::REPORTS), 'sin reporte devuelve el índice');

$period = $api->period([]);
$check($period['desde'] === '2026-03-01' && $period['hasta'] === '2026-03-15', 'por defecto: mes en curso hasta hoy');
$period = $api->period(['anio' => '2026']);
$check($period['desde'] === '2026-01-01' && $period['hasta'] === '2026-03-15', 'el año en curso se corta en hoy');
$period = $api->period(['desde' => '2025-11', 'hasta' => '2026-01']);
$check($period['desde'] === '2025-11-01' && $period['hasta'] === '2026-01-31', 'desde/hasta en YYYY-MM cubren meses completos');
$check($api->handle('GET', ['reporte' => 'casos', 'mes' => '2026-13'], $auth)['status'] === 400, 'mes inválido responde 400');

$cases = $api->handle('GET', ['reporte' => 'casos', 'detalle' => '1'], $auth)['body']['data'];
$check($cases['resumen']['creados'] === 2 && $cases['resumen']['cerrados_en_periodo'] === 2, 'casos: creados y cerrados del periodo');
$check($cases['resumen']['abiertos_hoy'] === 2 && $cases['resumen']['abiertos_mas_30_dias'] === 1, 'casos: abiertos hoy y con más de 30 días sin importar el periodo');
$check($cases['resumen']['creados_por_estado']['nuevo'] === 1 && $cases['resumen']['creados_por_estado']['cerrado'] === 1, 'casos: creados por estado');
$check($cases['por_funcionario'][0]['nombre'] === 'Ana' && count($cases['detalle']) === 2, 'casos: por funcionario y detalle');
$filtered = $api->handle('GET', ['reporte' => 'casos', 'funcionario' => '20'], $auth)['body']['data'];
$check($filtered['resumen']['creados'] === 1 && $filtered['resumen']['abiertos_hoy'] === 1 && !isset($filtered['detalle']), 'casos: filtro por funcionario y sin detalle por defecto');

$quotes = $api->handle('GET', ['reporte' => 'cotizaciones'], $auth)['body']['data']['resumen'];
$check($quotes['creadas']['cantidad'] === 1 && $quotes['sin_enviar']['valor_total'] === 500000, 'cotizaciones: creadas y sin enviar por fecha de la cotización');
$check($quotes['aprobadas']['cantidad'] === 1 && $quotes['aprobadas']['administracion_ganada'] === 100000, 'cotizaciones: aprobadas por fecha de respuesta');

$contracts = $api->handle('GET', ['reporte' => 'contratos'], $auth)['body']['data'];
$check($contracts['resumen']['ocupaciones']['cantidad'] === 1 && $contracts['resumen']['desocupaciones']['canon'] === 1500000, 'contratos: ocupaciones y desocupaciones');
$check($contracts['resumen']['inventario_arrendado_al_cierre'] === 2 && $contracts['resumen']['por_desocupar_hoy'] === 1, 'contratos: inventario y por desocupar');

$contracts = $api->handle('GET', ['reporte' => 'contratos', 'detalle' => '1', 'arrendatario' => 'vasquez'], $auth)['body']['data'];
$row = $contracts['detalle'][0] ?? [];
$check(count($contracts['detalle']) === 1 && $row['contrato'] === '873', 'contratos: arrendatario sin tildes ni mayúsculas');
$check($row['total'] === 2220000 && $row['duracion_meses'] === 12 && $row['dias_gracia'] === 0 && $row['porcentaje_derechos'] === 20.0 && $row['porcentaje_administracion'] === 10.0 && $row['estado_simi'] === 'Correcto', 'contratos: detalle con las columnas del panel');
$check(count($api->handle('GET', ['reporte' => 'contratos', 'detalle' => '1', 'inmueble' => 'san jose'], $auth)['body']['data']['detalle']) === 1, 'contratos: inmueble busca también en la dirección');
$check(count($api->handle('GET', ['reporte' => 'contratos', 'detalle' => '1', 'contrato' => '87'], $auth)['body']['data']['detalle']) === 1, 'contratos: número de contrato parcial');
$byState = $api->handle('GET', ['reporte' => 'contratos', 'estado' => 'Por recibir'], $auth)['body']['data']['resumen'];
$check($byState['ocupaciones']['cantidad'] === 0 && $byState['desocupaciones']['cantidad'] === 1 && $byState['inventario_arrendado_al_cierre'] === 2, 'contratos: el estado solo filtra ocupaciones, como en el panel');
$bySimi = $api->handle('GET', ['reporte' => 'contratos', 'auditoria_simi' => 'pendiente'], $auth)['body']['data']['resumen'];
$check($bySimi['ocupaciones']['cantidad'] === 0 && $bySimi['desocupaciones']['cantidad'] === 1, 'contratos: auditoría SIMI pendiente');
$check($api->handle('GET', ['reporte' => 'contratos', 'estado' => 'vendido'], $auth)['status'] === 400, 'contratos: estado desconocido responde 400');

$cost = $api->handle('GET', ['reporte' => 'costo_entrega_recibo'], $auth)['body']['data']['resumen'];
$check($cost['comision'] === 200000 && $cost['derechos'] === 100000 && $cost['beneficio_neto'] === 260000, 'costo entrega y recibo: comisión + derechos menos gastos');
$cost = $api->handle('GET', ['reporte' => 'costo_beneficio_mantenimiento'], $auth)['body']['data']['resumen'];
$check($cost['ingresos'] === 100000 && $cost['relacion_ingreso_gasto'] === 2.5, 'costo-beneficio: administración ganada frente a gastos');

$check($api->handle('GET', ['reporte' => 'revision_preventiva'], $auth)['body']['data']['fuente'] === 'preventiva', 'revisión preventiva usa la misma fuente del panel');

$check($api->handle('GET', ['reporte' => 'presupuesto'], $auth)['status'] === 400, 'presupuesto exige funcionario');
$check($api->handle('GET', ['reporte' => 'presupuesto', 'funcionario' => '99'], $auth)['status'] === 404, 'presupuesto solo de funcionarios del panel');
$budget = $api->handle('GET', ['reporte' => 'presupuesto', 'funcionario' => '10', 'mes' => '2'], $auth);
$check($budget['status'] === 200 && $budgetCalls[0] === ['10', '3', 2026, 2, '2026-02-28'], 'presupuesto: consulta Reportes con el cargo y la fecha de corte del mes');

echo "OK\n";
