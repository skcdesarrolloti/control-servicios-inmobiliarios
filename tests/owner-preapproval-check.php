<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use SCM\Modules\Tools\OwnerNetIncomeSimulator;
use SCM\Modules\Tools\OwnerPreapprovalPdf;
use SCM\Modules\Tools\OwnerPreapprovalService;

$check = static function (bool $condition, string $message): void {
  if (!$condition) {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
  }
  echo "OK: {$message}\n";
};

// Tarifas como las filas de jet_cct_confi_sistema.
$rates = OwnerNetIncomeSimulator::rates(['iva' => '19', 'tasa_administracion_arriendo' => '10', 'tasa_libertador_seguro' => '2,5', 'tasa_libertador_servicios' => '1', 'tasa_prestamo_garantias_servicios' => '2', 'tasa_berkley' => '3', 'gasto_expedicion_berkley' => '$50.000']);
$check($rates['comision'] === 10.0 && $rates['aseguradoras']['El Libertador']['seguro'] === 2.5 && $rates['berkley']['expedicion'] === 50000.0, 'rates are read from the system rows');

$sim = OwnerNetIncomeSimulator::simulate(['canon' => 2000000, 'administracion' => 200000, 'modalidad' => 'defecto', 'aseguradora' => 'El Libertador', 'garantia' => true, 'servicios' => true, 'valor_asegurado' => 3000000, 'cuotas' => 1], $rates);
// Comisión 10 % de 2.200.000 = 220.000 + IVA 19 % = 261.800; garantía 2,5 % de 2.200.000 = 55.000; servicios 1 % de 3.000.000.
$check($sim['comision'] === 261800.0 && $sim['garantia'] === 55000.0 && $sim['seguro'] === 30000.0 && $sim['intereses'] === 0.0, 'commission and guarantee are charged on canon + administration');
$financed = OwnerNetIncomeSimulator::simulate(['canon' => 2000000, 'modalidad' => 'defecto', 'aseguradora' => 'El Libertador', 'servicios' => true, 'valor_asegurado' => 3000000, 'cuotas' => 6], $rates);
$check($financed['cuotas'] === 6 && $financed['intereses'] > 0, 'from 5 installments the services insurance is financed');

// El cálculo del PDF no usa la base de datos cuando las tarifas ya están cargadas.
$service = (new ReflectionClass(OwnerPreapprovalService::class))->newInstanceWithoutConstructor();
$property = new ReflectionProperty(OwnerPreapprovalService::class, 'rates');
$property->setAccessible(true);
$property->setValue($service, $rates);
$settings = new ReflectionProperty(OwnerPreapprovalService::class, 'settings');
$settings->setAccessible(true);
$settings->setValue($service, null);
$estimate = null;
try {
  $estimate = $service->estimate(['owner' => ['name' => 'Ana', 'document' => '111', 'phone' => '3000000000', 'email' => 'ana@example.invalid'],
    'sources' => [['calc' => 'sim', 'canon' => 2000000, 'administracion' => 200000, 'modalidad' => 'defecto', 'aseguradora' => 'El Libertador', 'garantia' => true, 'servicios' => true, 'valor_asegurado' => 3000000, 'cuotas' => 1, 'duracion' => 12]]]);
} catch (\Throwable $error) {
  // Sin App configurada, settings() usa los valores por defecto del liquidador.
  fwrite(STDERR, $error->getMessage() . "\n");
}
$expectedNet = 2000000 - 261800 - 55000 - 30000 / 12;
$check(is_array($estimate) && abs($estimate['net'] - $expectedNet) < 0.01 && abs($estimate['amount'] - $expectedNet * $estimate['income_months']) < 0.01, 'net income = canon − commission − guarantee − insurance / 12, credit = net × policy months');
$check($estimate['term'] === 12 - $estimate['term_margin_months'], 'the term is the contract duration minus the margin');
// La póliza en 1 pago se descuenta completa en el mes 1; los demás meses reciben el neto sin póliza y el promedio es el neto.
$months = array_column($estimate['months'], 'neto');
$check(abs($months[0] - (2000000 - 261800 - 55000 - 30000)) < 0.01 && abs($months[1] - (2000000 - 261800 - 55000)) < 0.01 && abs(array_sum($months) / 12 - $expectedNet) < 0.01, 'the policy is discounted only in the month of its single payment');
$pending = $service->estimate(['owner' => ['name' => 'Ana', 'document' => '111', 'phone' => '3000000000', 'email' => 'ana@example.invalid'],
  'sources' => [['calc' => 'sim', 'canon' => 2000000, 'modalidad' => 'defecto', 'aseguradora' => 'El Libertador', 'servicios' => true, 'valor_asegurado' => 3000000, 'cuotas' => 3, 'cuotas_pagadas' => 1]]]);
$check($pending['sources'][0]['poliza_meses'] === 2 && $pending['sources'][0]['poliza_total'] === 20000.0 && $pending['months'][1]['poliza'] === 10000.0 && $pending['months'][2]['poliza'] === 0.0, 'a mandate policy already being paid only discounts the installments left');

$failed = '';
try {
  $service->estimate(['owner' => ['name' => 'Ana', 'document' => '111', 'phone' => '300', 'email' => 'no-es-correo'], 'sources' => [['canon' => 1000000]]]);
} catch (\InvalidArgumentException $error) {
  $failed = $error->getMessage();
}
$check(str_contains($failed, 'correo'), 'an invalid owner email is rejected');

$html = OwnerPreapprovalPdf::html($estimate, ['name' => 'Royner Guardo', 'cargo' => 'Asistente de Desarrollo TI']);
$check(str_contains($html, 'Crédito preaprobado estimado') && str_contains($html, 'SKC SuCasa Inmobiliaria') && str_contains($html, 'Royner Guardo'), 'the PDF names the credit, the company and who signs');
$check(str_contains($html, 'Se paga en 1 pago: se descuenta completo en el mes 1.') && str_contains($html, 'Lo que recibe mes a mes</h3>') && substr_count($html, '<tr class="is-policy">') === 1 && str_contains(OwnerPreapprovalPdf::html($pending, []), 'Le faltan 2 de 3 cuotas de $10.000: se descuentan en los meses 1 y 2.'), 'the PDF shows the policy months and what the owner receives month by month');

$check(str_contains($html, '<th>Mes</th><th>Canon</th><th>Comisión</th><th>Garantía</th><th>Cuota de la póliza</th><th>Recibe</th>') && str_contains($html, '<td class="is-money is-deduction">− $261.800</td><td class="is-money is-deduction">− $55.000</td><td class="is-money is-deduction">− $30.000</td>'), 'the month by month table breaks down each deduction');

// Tope de plazo del liquidador, condiciones pendientes y vigencia de los contratos registrados.
$owner = ['name' => 'Ana', 'document' => '111', 'phone' => '3000000000', 'email' => 'ana@example.invalid'];
$base = ['calc' => 'sim', 'canon' => 2000000, 'modalidad' => 'defecto', 'aseguradora' => 'El Libertador', 'garantia' => true, 'servicios' => true, 'valor_asegurado' => 3000000, 'cuotas' => 1];
$of = static fn(array $source, array $more = []): array => $service->estimate(['owner' => $owner, 'sources' => [$source + $base]] + $more);
$long = $of(['duracion' => 24]);
$check($long['term'] === 10 && $long['pending'] === [] && str_contains(OwnerPreapprovalPdf::html($long, []), 'con un máximo de 10 cuotas'), 'a long contract never offers more installments than the credit policy');
$check($of(['duracion' => 8, 'contrato' => true, 'poliza_pagada' => true])['pending'] === [] && $of(['duracion' => 8])['pending'] === ['Inmueble 1: el contrato debe durar mínimo 12 meses.'], 'the 12 month minimum is for new contracts, not for what is left of an active one');
$expired = $of(['duracion' => 0, 'contrato' => true]);
$check($expired['term'] === null && str_contains($expired['pending'][0], 'fecha fin del contrato'), 'an expired end date does not assume a term');
$bare = $service->estimate(['owner' => $owner, 'active_credits' => true, 'sources' => [['servicios' => false, 'garantia' => false, 'duracion' => 12] + $base]]);
$bareHtml = OwnerPreapprovalPdf::html($bare, []);
$check(str_contains($bareHtml, 'no tiene póliza de servicios públicos; no tiene garantía inmobiliaria.') && str_contains($bareHtml, 'Crédito estimado hasta') && !str_contains($bareHtml, 'Crédito preaprobado hasta') && str_contains($bareHtml, OwnerPreapprovalService::ACTIVE_CREDITS), 'the PDF says what is missing instead of calling it preapproved');

echo "Owner preapproval checks passed.\n";
