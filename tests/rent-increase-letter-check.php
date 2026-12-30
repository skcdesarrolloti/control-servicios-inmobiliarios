<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\App;
use SCM\Modules\RentIncrease\RentIncreasePdfGenerator;
use SCM\Modules\RentIncrease\RentIncreaseService;
use SCM\Modules\RentIncrease\RentIncreaseView;

$assert = static function (bool $condition, string $message): void {
  if (!$condition) {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
  }
  echo "OK: {$message}\n";
};

$service = new RentIncreaseService(App::db());
$method = new ReflectionMethod($service, 'moneyToSpanish');
$method->setAccessible(true);

$letters = (string) $method->invoke($service, 14620525.0);
$assert(
  $letters === 'CATORCE MILLONES SEISCIENTOS VEINTE MIL QUINIENTOS VEINTICINCO PESOS',
  'rent increase amount is written in legal Spanish words'
);

$context = [
  'fecha_ts' => strtotime('2026-09-17'),
  'ciudad' => 'Cartagena de Indias',
  'arrendatario' => 'Arrendatario de prueba',
  'contrato' => 'PRUEBA-840',
  'inmueble' => '10661',
  'id_inmueble' => '19344',
  'direccion' => 'Dirección de prueba',
  'representante_legal' => 'Representante Legal',
  'contractual' => 'Julian Maturana Ortega',
  'correo_contractual' => 'sucasa.inmobiliaria@hotmail.com',
  'celular_contractual' => '3145965047',
  'incremento' => '8.1%',
  'canon' => 14620525,
  'canon_letras' => $letters,
];

$document = (new RentIncreasePdfGenerator())->generate('canon', $context);
$content = (string) file_get_contents((string) $document['path']);
@unlink((string) $document['path']);

$amountPosition = strpos($content, 'CATORCE');
$numericPosition = strpos($content, '$' . chr(160) . '14.620.525');
$assert($amountPosition !== false && str_contains($content, 'MILLONES') && str_contains($content, 'SEISCIENTOS') && $numericPosition !== false && $amountPosition < $numericPosition, 'generated PDF stores amount words before numeric pesos across wrapped lines');
$assert(str_contains($content, '$' . chr(160) . '14.620.525'), 'generated PDF keeps numeric pesos together');
$renderedText = (new \Smalot\PdfParser\Parser())->parseContent($content)->getText();
$compactText = preg_replace('/\s+/u', '', mb_strtolower($renderedText, 'UTF-8')) ?: '';
$assert(str_contains($compactText, 'cláusulacuarta'), 'generated PDF uses clause-fourth canon text');

$assert(str_contains($compactText, 'inmueble:19344') && !str_contains($compactText, '10661'), 'generated PDF shows the current property code, not the legacy number');

$view = new RentIncreaseView();
$moneyMethod = new ReflectionMethod($view, 'money');
$moneyMethod->setAccessible(true);
$assert((string) $moneyMethod->invoke($view, '500.000') === '$500.000', 'table formats Colombian thousands as pesos');
$assert((string) $moneyMethod->invoke($view, '1.250.000') === '$1.250.000', 'table keeps million values in pesos');
$assert((string) $moneyMethod->invoke($view, 'No aplica') === 'No aplica', 'table keeps non-money administration values readable');

$tableHtml = $view->renderTable([[
  'contrato' => 'TEST-1',
  'inmueble' => '100',
  'valor_canon' => '1.048.400',
  'valor_administracion' => '251.600',
  'direccion' => 'Direccion',
  'propietario' => 'Propietario',
  'arrendatario' => 'Arrendatario',
]], 'contracts');
$assert(!str_contains($tableHtml, '<small>-</small>'), 'table hides empty increment date dash below money values');

$normalizeUrl = new ReflectionMethod($service, 'normalizeStoredFileUrl');
$normalizeUrl->setAccessible(true);
$normalizedUrl = (string) $normalizeUrl->invoke($service, 'https://sucasainmobiliaria.com.co/file.php?n=abc_123.pdf&s=firma');
$assert(
  str_starts_with($normalizedUrl, rtrim((string) SCM_BASE_URL, '/') . '/file.php?n=abc_123.pdf&s=firma'),
  'stored file URLs are rebuilt against the app base URL'
);

$physicalUploadPath = '/home/u350704768/domains/sucasainmobiliaria.com.co/public_html/wp-content/uploads/jet-form-builder/572f60a71fb8edf421a6f0f4d5d93fbf/3d268d1ef2c2d2b47e0a97194edf7116/2026/08/Carta-de-aumento-de-canon-CULTURA-CARIBE-SAS.pdf';
$normalizedUploadUrl = (string) $normalizeUrl->invoke($service, $physicalUploadPath);
$assert(
  $normalizedUploadUrl === 'https://sucasainmobiliaria.com.co/wp-content/uploads/jet-form-builder/572f60a71fb8edf421a6f0f4d5d93fbf/3d268d1ef2c2d2b47e0a97194edf7116/2026/08/Carta-de-aumento-de-canon-CULTURA-CARIBE-SAS.pdf',
  'server upload paths are converted to public WordPress upload URLs'
);

$historyMethod = new ReflectionMethod($service, 'historyObservation');
$historyMethod->setAccessible(true);
$assert(
  (string) $historyMethod->invoke($service, 'canon', ['canon_anterior' => 1200000.0, 'canon' => 1261200.0, 'incremento' => '5,1%']) === 'Carta de aumento de canon: $1.200.000 → $1.261.200 (5,1 %).',
  'history records previous and new canon with the increment'
);
$assert(
  str_contains((string) $historyMethod->invoke($service, 'administracion', ['administracion_anterior' => 160000.0, 'administracion' => 195000.0, 'vigencia_ts' => strtotime('2026-11-01')]), '$160.000 → $195.000, vigente desde 01/11/2026'),
  'history records previous and new administration with its validity date'
);

$updateSource = (string) file_get_contents(dirname(__DIR__) . '/src/Modules/RentIncrease/RentIncreaseService.php');
preg_match('/private function updateContract\(.*?\n  \}/s', $updateSource, $updateMatch);
$assert(
  isset($updateMatch[0]) && !str_contains($updateMatch[0], "'valor_canon'") && !str_contains($updateMatch[0], "'valor_administracion'"),
  'creating a letter keeps the contract canon and administration values'
);
