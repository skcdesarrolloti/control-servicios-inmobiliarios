<?php

declare(strict_types=1);

// Actualizar la fecha fin de contratos renovados: lectura de fechas y del Excel, sin base de datos.
require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('America/Bogota');

use SCM\Modules\ContractMovements\ContractEndDates;

$check = static function (bool $condition, string $message): void {
  if (!$condition) throw new RuntimeException($message);
  echo 'PASS: ' . $message . PHP_EOL;
};

$dates = ['2027-01-31' => '2027-01-31', '31/01/2027' => '2027-01-31', '1/3/2027' => '2027-03-01', '31-01-2027' => '2027-01-31', '2027-01-31 00:00:00' => '2027-01-31', '46418' => '2027-01-31', '46418.0' => '2027-01-31'];
foreach ($dates as $raw => $expected) {
  $check(ContractEndDates::parseDate($raw) === $expected, 'fecha leída: ' . $raw);
}
foreach (['', '31/02/2027', '2027/13/01', 'mañana', '12/2027', '01/01/1999'] as $bad) {
  $check(ContractEndDates::parseDate($bad) === null, 'fecha no válida rechazada: "' . $bad . '"');
}
$check(ContractEndDates::timestamp('2025-06-06') === 1749186000, 'se guarda como la medianoche de Colombia, igual que JetEngine');

$check(ContractEndDates::columns(['Contrato', 'Inmueble', 'Dirección', 'Arrendatario', 'Fin actual', 'Nueva fecha fin']) === [0, 5], 'la plantilla: contrato y nueva fecha fin');
$check(ContractEndDates::columns(['N°', 'CONTRATO', 'Fecha Fin']) === [1, 2], 'títulos sin importar mayúsculas ni tildes');
try {
  ContractEndDates::columns(['Inmueble', 'Fecha']);
  $check(false, 'sin columna Contrato debe fallar');
} catch (DomainException $error) {
  $check(str_contains($error->getMessage(), 'Contrato'), 'sin las columnas pedidas explica el formato');
}

$dir = sys_get_temp_dir() . '/scm-end-dates-' . bin2hex(random_bytes(4));
mkdir($dir);
// El .xls que exporta el panel es una tabla HTML: Excel lo abre y lo vuelve a guardar igual.
file_put_contents($dir . '/plantilla.xls', "\xEF\xBB\xBF" . '<html><head><meta charset="UTF-8"></head><body><table><thead><tr><th>Contrato</th><th>Fin actual</th><th>Nueva fecha fin</th></tr></thead><tbody><tr><td>387</td><td>13/01/2024</td><td>13/01/2027</td></tr><tr><td>652</td><td>30/04/2026</td><td></td></tr></tbody></table></body></html>');
$html = ContractEndDates::sheetRows($dir . '/plantilla.xls', 'plantilla.xls');
$check($html === [['Contrato', 'Fin actual', 'Nueva fecha fin'], ['387', '13/01/2024', '13/01/2027'], ['652', '30/04/2026', '']], 'lee el .xls en HTML que descarga el panel');
file_put_contents($dir . '/fechas.csv', "Contrato;Nueva fecha fin\r\n387;13/01/2027\r\n\r\n" . mb_convert_encoding("Peña;01/02/2027", 'Windows-1252', 'UTF-8') . "\r\n");
$csv = ContractEndDates::sheetRows($dir . '/fechas.csv', 'fechas.csv');
$check($csv === [['Contrato', 'Nueva fecha fin'], ['387', '13/01/2027'], ['Peña', '01/02/2027']], 'lee CSV con punto y coma y acentos de Excel en Windows');
try {
  ContractEndDates::sheetRows($dir . '/fechas.csv', 'fechas.pdf');
  $check(false, 'un formato no soportado debe fallar');
} catch (Throwable $error) {
  $check(str_contains($error->getMessage(), 'Formato no soportado'), 'otros formatos se rechazan');
}
array_map('unlink', glob($dir . '/*') ?: []);
rmdir($dir);

$message = ContractEndDates::historyMessage('387', '2024-01-13', '2027-01-13', 'Prórroga automática');
$check($message === 'Fecha fin del contrato #387 actualizada de 13/01/2024 a 13/01/2027 (contrato renovado). Motivo: Prórroga automática', 'el historial guarda la fecha anterior, la nueva y el motivo');
$check(str_contains(ContractEndDates::historyMessage('9', '', '2027-01-13', ''), 'de sin fecha a 13/01/2027 (contrato renovado).'), 'sin fecha anterior lo dice');

echo "Contract end dates checks passed.\n";
