<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Campos del recibo nativo (docs/recibo-inmueble-nativo.md): el detalle de los espacios de la revisión antes de la
// desocupación y de su acta (todos los espacios del inventario, también los que el CCT no tenía), el resultado de la
// revisión, la firma propia del acta de la revisión y del acta de recibo, si el recibo es por cesión y el recibo con la
// aseguradora (acta manual: aseguradora y archivos del acta en físico).
// Ver docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-receipt-fields.php            (solo muestra lo que haría)
//      php bin/add-receipt-fields.php --aplicar  (lo hace)
// Las pestañas se cambian con --pestana-revision=…, --pestana-acta-revision=… y --pestana-acta=…; si una no existe, el
// mensaje lista las del CCT.

use SCM\Support\CctFieldInstaller;

$apply = in_array('--aplicar', $argv, true);
$option = static function (string $name, string $default) use ($argv): string {
  foreach ($argv as $arg) {
    if (str_starts_with($arg, '--' . $name . '=')) {
      return trim(substr($arg, strlen($name) + 3));
    }
  }
  return $default;
};

$signature = [
  'estado_firma' => ['Estado de la firma'],
  'fecha_envio_firma' => ['Fecha de envío a firma', 'fecha'],
  'fecha_firma' => ['Fecha de firma', 'fecha'],
  'pdf_firmado' => ['PDF firmado'],
  'firmante_nombre' => ['Firmante'],
  'firmante_documento' => ['Documento del firmante'],
  'firmante_correo' => ['Correo del firmante'],
  'firmante_celular' => ['Celular del firmante'],
  'firmante_rol' => ['Rol del firmante'],
  'enviado_por' => ['Enviado a firma por'],
  'huella_firma' => ['Huella del contenido enviado a firma'],
];
$plan = [
  'revision_recibo' => [$option('pestana-revision', CctFieldInstaller::NO_TAB) => [
    'detalle_espacios' => ['Detalle de los espacios', 'textarea_largo'],
    'resultado_revision' => ['Resultado de la revisión'],
  ]],
  'actas_revision_desocupacion' => [$option('pestana-acta-revision', CctFieldInstaller::NO_TAB) => $signature + [
    'detalle_espacios' => ['Detalle de los espacios', 'textarea_largo'],
  ]],
  'actas_de_recibo' => [$option('pestana-acta', CctFieldInstaller::NO_TAB) => $signature + [
    'es_cesion' => ['¿Es cesión?'],
    // Recibo con la aseguradora (acta manual en físico): docs/recibo-inmueble-nativo.md.
    'recibido_con_aseguradora' => ['¿Recibido con la aseguradora?'],
    'aseguradora' => ['Aseguradora'],
    'acta_manual' => ['Acta manual (fotos o PDF)', 'textarea_largo'],
  ]],
];

$installer = new CctFieldInstaller(\SCM\Core\App::db(), dirname(__DIR__) . '/storage/data/cct-backups');
$failed = false;
foreach ($plan as $slug => $groups) {
  try {
    echo implode("\n", $installer->run($slug, $groups, $apply)['lines']), "\n";
  } catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $failed = true;
  }
}
if (!$apply) {
  echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-receipt-fields.php --aplicar\n";
}
exit($failed ? 1 : 0);
