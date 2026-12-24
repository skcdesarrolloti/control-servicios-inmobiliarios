<?php

declare(strict_types=1);

// HTML real de Herramientas › Simulador de ingreso neto para tests/net-income-ui-check.cjs, sin base de datos.
require dirname(__DIR__) . '/vendor/autoload.php';

use SCM\Modules\Tools\OwnerNetIncomeSimulator;
use SCM\Modules\Tools\OwnerPreapprovalService;
use SCM\Modules\Tools\OwnerPreapprovalView;

$service = (new ReflectionClass(OwnerPreapprovalService::class))->newInstanceWithoutConstructor();
$rates = OwnerNetIncomeSimulator::rates(['iva' => '19', 'tasa_administracion_arriendo' => '10', 'tasa_libertador_seguro' => '2,5', 'tasa_libertador_servicios' => '1', 'tasa_prestamo_garantias_servicios' => '2']);
(new ReflectionProperty($service, 'rates'))->setValue($service, $rates);
(new ReflectionProperty($service, 'settings'))->setValue($service, null);
echo json_encode(['html' => OwnerPreapprovalView::render($service)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
