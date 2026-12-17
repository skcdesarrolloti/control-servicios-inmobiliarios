<?php

declare(strict_types=1);

// Marca como firmados los inventarios y actas de entrega que ya se enviaron en el proceso anterior (antes de la firma
// propia del panel), para que no salgan como "No enviado" ni se puedan volver a enviar a firma.
//
//   php bin/firmas-anteriores.php            muestra lo que se marcaría (no cambia nada)
//   php bin/firmas-anteriores.php --aplicar  marca estado_firma = Firmado y guarda la lista en storage/data
//
// Qué se marca (solo registros publicados, sin estado de firma y sin envío en la firma propia):
// - Inventarios "Nuevo" enviados (se_envio = Si). Los inventarios "Anterior" no se tocan.
// - Actas de entrega hechas con el formulario anterior de WordPress (antes del acta nativa, ACTA_NATIVA_DESDE): ese
//   formulario las enviaba al crearlas. Las creadas en el panel se envían a firma desde el panel.
//
// Quedan como "Firmado (proceso anterior)": no tienen PDF firmado ni certificado en el panel, y no se editan ni eliminan.
// Ver docs/firma-inventario-acta-entrega.md.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\App;
use SCM\Modules\DeliverySignature\DeliverySignature;

const ACTA_NATIVA_DESDE = '2026-12-13 00:00:00';

$db = App::db();
$pdo = $db->pdo();
$apply = in_array('--aplicar', $argv, true);
$signatures = DeliverySignature::fromRuntime($db);
$signatures->ensureSchema();
$sig = $signatures->table();
$inventories = $db->table('jet_cct_inventario');
$acts = $db->table('jet_cct_actas_de_entrega');
$unsigned = "COALESCE(t.`estado_firma`, '') = '' AND NOT EXISTS (SELECT 1 FROM `{$sig}` s WHERE s.`doc` = ? AND s.`record_id` = t.`_ID` AND s.`status` IN ('pendiente', 'firmado'))";

$targets = [
  'inventario' => [$inventories, $pdo->prepare("SELECT t.`_ID` FROM `{$inventories}` t WHERE t.`cct_status` = 'publish' AND COALESCE(t.`tipo_inventario`, '') <> 'Anterior' AND t.`se_envio` = 'Si' AND {$unsigned} ORDER BY t.`_ID`")],
  'acta' => [$acts, $pdo->prepare("SELECT t.`_ID` FROM `{$acts}` t WHERE t.`cct_status` = 'publish' AND t.`cct_created` < ? AND {$unsigned} ORDER BY t.`_ID`")],
];
$targets['inventario'][1]->execute(['inventario']);
$targets['acta'][1]->execute([ACTA_NATIVA_DESDE, 'acta']);

$found = [];
foreach ($targets as $doc => [$table, $statement]) {
  $found[$doc] = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
  $ids = $found[$doc];
  echo ($doc === 'acta' ? 'Actas de entrega' : 'Inventarios') . ' a marcar como firmados: ' . count($ids)
    . ($ids !== [] ? ' (#' . min($ids) . ' a #' . max($ids) . ')' : '') . "\n";
}
$skipped = (int) $pdo->query("SELECT COUNT(*) FROM `{$inventories}` WHERE `cct_status` = 'publish' AND `tipo_inventario` = 'Anterior'")->fetchColumn();
echo "Inventarios Anterior (no se tocan): {$skipped}\n";

if (!$apply) {
  echo "Nada cambió. Para marcarlos: php bin/firmas-anteriores.php --aplicar\n";
  exit(0);
}

$now = date('Y-m-d H:i:s');
$pdo->beginTransaction();
try {
  foreach ($targets as $doc => [$table]) {
    $update = $pdo->prepare("UPDATE `{$table}` SET `estado_firma` = ? WHERE `_ID` = ? AND COALESCE(`estado_firma`, '') = ''");
    foreach ($found[$doc] as $id) {
      $update->execute([DeliverySignature::SIGNED, $id]);
    }
  }
  $pdo->commit();
} catch (Throwable $error) {
  $pdo->rollBack();
  fwrite(STDERR, 'No se marcó nada: ' . $error->getMessage() . "\n");
  exit(1);
}
$log = SCM_STORAGE_PATH . '/data/firmas-anteriores-' . date('Ymd-His') . '.json';
@file_put_contents($log, json_encode(['fecha' => $now, 'estado_firma' => DeliverySignature::SIGNED] + $found, JSON_PRETTY_PRINT));
echo 'Listo: ' . count($found['inventario']) . ' inventarios y ' . count($found['acta']) . " actas quedaron como firmados (proceso anterior).\n";
echo "Lista de lo marcado: {$log}\n";
