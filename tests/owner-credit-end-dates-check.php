<?php

declare(strict_types=1);

// Fechas fin de los contratos en el liquidador: qué contrato hay que revisar y cuál se puede actualizar. Sin base de datos.
require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('America/Bogota');

use SCM\Modules\OwnerCredits\OwnerCreditEndDates;

$check = static function (bool $condition, string $message): void {
  if (!$condition) throw new RuntimeException($message);
  echo 'PASS: ' . $message . PHP_EOL;
};
$today = (int) strtotime('2026-12-23 10:00:00');
$contract = static fn(int $id, string $end, string $estado = 'Entregado'): array => ['id' => $id, 'contrato' => (string) $id, 'inmueble' => 'I' . $id, 'estado' => $estado, 'end_ts' => $end === '' ? 0 : (int) strtotime($end), 'main' => $id === 1];
$rows = OwnerCreditEndDates::rows([
  $contract(1, '2026-12-22'), $contract(2, '2027-01-30'), $contract(3, '2027-12-01'), $contract(4, ''), $contract(5, '2026-10-01'), $contract(6, '2027-12-01', 'Por entregar'), $contract(7, '2026-12-23'), $contract(8, '2027-12-01'),
], ['5' => ['abierto' => true, 'fin' => '2026-10-01', 'origen_label' => 'Desocupación'], '8' => ['abierto' => false, 'fin' => '2025-01-01']], $today);
$check(array_column($rows, 'state') === ['vencida', 'proxima', 'ok', 'sin_fecha', 'salida', 'ok', 'proxima', 'ok'], 'each contract gets its state; a closed exit does not count and the end day itself is not expired');
$check(array_column($rows, 'review') === [true, true, false, true, true, false, true, false], 'only what needs a look is counted');
$check(array_column($rows, 'editable') === [true, true, true, true, false, false, true, true], 'a confirmed exit or a contract not delivered cannot be extended');
$check(str_contains($rows[4]['detail'], '01/10/2026') && str_contains($rows[4]['detail'], 'Desocupación'), 'the exit says its date and origin');

$list = OwnerCreditEndDates::contractsOf(['credit' => ['property' => '10'], 'contract' => ['id' => 1, 'code' => '817', 'estado' => 'Entregado', 'fin_ts' => 5, 'fin_saved_ts' => 3],
  'evaluation' => ['other_contracts' => [['id' => 2, 'contrato' => '818', 'inmueble' => '11', 'estado' => 'Entregado', 'end_ts' => 9]]]]);
$check(array_column($list, 'contrato') === ['817', '818'] && $list[0]['end_ts'] === 3 && $list[0]['main'] && !$list[1]['main'], 'the main contract uses the saved date, followed by the other contracts');

$root = dirname(__DIR__) . '/src/App/Concerns/';
$handler = (string) file_get_contents($root . 'HandlesContractMovements.php');
$handler = substr($handler, (int) strpos($handler, 'function ajax_handler_contract_end_date'), 1400);
$check(strpos($handler, "requireDashboardAction('contract_end_date_update'") < strpos($handler, "\$mode === 'list'") && str_contains($handler, "requireDashboardAction('contract_end_date_update'"), 'every screen needs the same permission before reading or saving');
echo "Owner credit end dates checks passed.\n";
