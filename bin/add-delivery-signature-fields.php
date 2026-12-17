<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

// Campos de la firma del inventario y del acta de entrega (docs/firma-inventario-acta-entrega.md). id_esignatures quedó de la
// primera versión (eSignatures) y ya no se usa: la firma vive en la tabla privada wp_scm_delivery_signatures.
// Ver docs/cct-agregar-columnas.md.
//
// Uso: php bin/add-delivery-signature-fields.php                                   (solo muestra lo que haría)
//      php bin/add-delivery-signature-fields.php --pestana-acta=<pestaña> --aplicar (lo hace)
// La pestaña del inventario es complementarios_tab (se cambia con --pestana-inventario=…). Si una pestaña no existe,
// el mensaje lista las del CCT.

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

$fields = [
  'id_esignatures' => ['Contrato en eSignatures'],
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
  'inventario' => [$option('pestana-inventario', 'complementarios_tab') => $fields],
  // El acta guarda además el transporte cobrado y su reporte administrativo.
  'actas_de_entrega' => [$option('pestana-acta', CctFieldInstaller::NO_TAB) => $fields + [
    'transporte' => ['Transporte'],
    'id_reporte_administrativo' => ['Reporte administrativo'],
    'medidor_agua' => ['Medidor de agua'],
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
  echo "\nSolo se mostró el plan. Para hacerlo: php bin/add-delivery-signature-fields.php --pestana-acta=<pestaña> --aplicar\n";
}
exit($failed ? 1 : 0);
