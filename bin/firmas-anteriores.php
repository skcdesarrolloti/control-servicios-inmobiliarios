<?php

declare(strict_types=1);

// Marca como firmados los inventarios y actas que ya se firmaron en el proceso anterior (antes de la firma propia del
// panel), para que no salgan como "No enviado" ni se puedan volver a enviar a firma.
//
//   php bin/firmas-anteriores.php             muestra lo que se marcaría y lo que se corregiría (no cambia nada)
//   php bin/firmas-anteriores.php --aplicar   marca estado_firma = Firmado y guarda la lista en storage/data
//   php bin/firmas-anteriores.php --corregir  deja en "No enviado" lo marcado antes sin su acta siguiente (abajo)
//
// Qué se marca (solo registros publicados, sin estado de firma y sin envío en la firma propia):
// - Inventarios "Nuevo" enviados (se_envio = Si) que ya tienen acta de entrega (del caso o del contrato): el acta de
//   entrega se hacía después de firmar el inventario. Los inventarios "Anterior" no se tocan.
// - Actas de entrega hechas con el formulario anterior de WordPress (antes del acta nativa, ACTA_NATIVA_DESDE): ese
//   formulario las enviaba al crearlas. Las creadas en el panel se envían a firma desde el panel.
// - Actas de revisión antes de la desocupación (antes del recibo nativo, RECIBO_NATIVO_DESDE) cuyo caso ya tiene acta de
//   recibo, y actas de recibo de ese mismo formulario: se firmaban en eSignatures. Ver docs/recibo-inmueble-nativo.md.
//
// Sin su acta siguiente (inventario sin acta de entrega, acta de revisión sin acta de recibo) el proceso no terminó y no
// hay constancia de la firma: se puede enviar a firma desde el panel. --corregir pone "No enviado" a los que se marcaron
// así antes de esta regla (estado_firma = Firmado sin envío propio), para que se puedan enviar.
//
// Los marcados quedan como "Firmado (proceso anterior)": no tienen PDF firmado ni certificado en el panel, y no se
// editan ni eliminan. Ver docs/firma-inventario-acta-entrega.md.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\App;
use SCM\Modules\DeliverySignature\DeliverySignature;

const ACTA_NATIVA_DESDE = '2026-12-13 00:00:00';
const RECIBO_NATIVO_DESDE = '2026-12-18 00:00:00';

$db = App::db();
$pdo = $db->pdo();
$apply = in_array('--aplicar', $argv, true);
$fix = in_array('--corregir', $argv, true);
$signatures = DeliverySignature::fromRuntime($db);
$signatures->ensureSchema();
$sig = $signatures->table();
$inventories = $db->table('jet_cct_inventario');
$acts = $db->table('jet_cct_actas_de_entrega');
$reviewActs = $db->table('jet_cct_actas_revision_desocupacion');
$receiptActs = $db->table('jet_cct_actas_de_recibo');
$noOwnSending = "NOT EXISTS (SELECT 1 FROM `{$sig}` s WHERE s.`doc` = ? AND s.`record_id` = t.`_ID` AND s.`status` IN ('pendiente', 'firmado'))";
$unsigned = "COALESCE(t.`estado_firma`, '') = '' AND {$noOwnSending}";
// El acta siguiente: el inventario tiene acta de entrega; el acta de revisión, acta de recibo en su caso.
$hasDeliveryAct = "EXISTS (SELECT 1 FROM `{$acts}` a WHERE a.`cct_status` = 'publish' AND ((COALESCE(t.`id_ticket`, '') <> '' AND a.`id_ticket` = t.`id_ticket`) OR (COALESCE(t.`id_contrato`, '') <> '' AND a.`id_contrato` = t.`id_contrato`)))";
$hasReceiptAct = "EXISTS (SELECT 1 FROM `{$receiptActs}` a WHERE a.`cct_status` = 'publish' AND COALESCE(t.`id_ticket`, '') <> '' AND a.`id_ticket` = t.`id_ticket`)";

$targets = [
  'inventario' => [$inventories, $pdo->prepare("SELECT t.`_ID` FROM `{$inventories}` t WHERE t.`cct_status` = 'publish' AND COALESCE(t.`tipo_inventario`, '') <> 'Anterior' AND t.`se_envio` = 'Si' AND {$hasDeliveryAct} AND {$unsigned} ORDER BY t.`_ID`")],
  'acta' => [$acts, $pdo->prepare("SELECT t.`_ID` FROM `{$acts}` t WHERE t.`cct_status` = 'publish' AND t.`cct_created` < ? AND {$unsigned} ORDER BY t.`_ID`")],
  'acta_revision' => [$reviewActs, $pdo->prepare("SELECT t.`_ID` FROM `{$reviewActs}` t WHERE t.`cct_status` = 'publish' AND t.`cct_created` < ? AND {$hasReceiptAct} AND {$unsigned} ORDER BY t.`_ID`")],
  'acta_recibo' => [$receiptActs, $pdo->prepare("SELECT t.`_ID` FROM `{$receiptActs}` t WHERE t.`cct_status` = 'publish' AND t.`cct_created` < ? AND {$unsigned} ORDER BY t.`_ID`")],
];
$targets['inventario'][1]->execute(['inventario']);
$targets['acta'][1]->execute([ACTA_NATIVA_DESDE, 'acta']);
$targets['acta_revision'][1]->execute([RECIBO_NATIVO_DESDE, 'acta_revision']);
$targets['acta_recibo'][1]->execute([RECIBO_NATIVO_DESDE, 'acta_recibo']);

// Marcados antes como firmados (Firmado sin envío propio) que no tienen su acta siguiente.
$wrong = [
  'inventario' => [$inventories, $pdo->prepare("SELECT t.`_ID` FROM `{$inventories}` t WHERE t.`estado_firma` = ? AND NOT {$hasDeliveryAct} AND {$noOwnSending} ORDER BY t.`_ID`")],
  'acta_revision' => [$reviewActs, $pdo->prepare("SELECT t.`_ID` FROM `{$reviewActs}` t WHERE t.`estado_firma` = ? AND NOT {$hasReceiptAct} AND {$noOwnSending} ORDER BY t.`_ID`")],
];
$wrong['inventario'][1]->execute([DeliverySignature::SIGNED, 'inventario']);
$wrong['acta_revision'][1]->execute([DeliverySignature::SIGNED, 'acta_revision']);

$names = ['inventario' => 'Inventarios', 'acta' => 'Actas de entrega', 'acta_revision' => 'Actas de revisión antes de la desocupación', 'acta_recibo' => 'Actas de recibo'];
$range = static fn(array $ids): string => $ids !== [] ? ' (#' . min($ids) . ' a #' . max($ids) . ')' : '';
$found = [];
foreach ($targets as $doc => [$table, $statement]) {
  $found[$doc] = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
  echo $names[$doc] . ' a marcar como firmados: ' . count($found[$doc]) . $range($found[$doc]) . "\n";
}
$toFix = [];
foreach ($wrong as $doc => [$table, $statement]) {
  $toFix[$doc] = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
  echo $names[$doc] . ' marcados sin su acta siguiente (a dejar en «No enviado»): ' . count($toFix[$doc]) . ($toFix[$doc] !== [] ? ': #' . implode(', #', $toFix[$doc]) : '') . "\n";
}
$skipped = (int) $pdo->query("SELECT COUNT(*) FROM `{$inventories}` WHERE `cct_status` = 'publish' AND `tipo_inventario` = 'Anterior'")->fetchColumn();
echo "Inventarios Anterior (no se tocan): {$skipped}\n";

if (!$apply && !$fix) {
  echo "Nada cambió. Para marcarlos: php bin/firmas-anteriores.php --aplicar · para corregir: --corregir\n";
  exit(0);
}

$now = date('Y-m-d H:i:s');
$pdo->beginTransaction();
try {
  if ($apply) {
    foreach ($targets as $doc => [$table]) {
      $update = $pdo->prepare("UPDATE `{$table}` SET `estado_firma` = ? WHERE `_ID` = ? AND COALESCE(`estado_firma`, '') = ''");
      foreach ($found[$doc] as $id) $update->execute([DeliverySignature::SIGNED, $id]);
    }
  }
  if ($fix) {
    // "No enviado" explícito: un inventario con se_envio = Si sin estado de firma contaría como enviado.
    foreach ($wrong as $doc => [$table]) {
      $update = $pdo->prepare("UPDATE `{$table}` SET `estado_firma` = ? WHERE `_ID` = ? AND `estado_firma` = ?");
      foreach ($toFix[$doc] as $id) $update->execute([DeliverySignature::NOT_SENT, $id, DeliverySignature::SIGNED]);
    }
  }
  $pdo->commit();
} catch (Throwable $error) {
  $pdo->rollBack();
  fwrite(STDERR, 'No se cambió nada: ' . $error->getMessage() . "\n");
  exit(1);
}
$log = SCM_STORAGE_PATH . '/data/firmas-anteriores-' . date('Ymd-His') . '.json';
@file_put_contents($log, json_encode(['fecha' => $now]
  + ($apply ? ['estado_firma' => DeliverySignature::SIGNED] + $found : [])
  + ($fix ? ['corregidos_a_no_enviado' => $toFix] : []), JSON_PRETTY_PRINT));
if ($apply) {
  echo 'Marcados: ' . count($found['inventario']) . ' inventarios, ' . count($found['acta']) . ' actas de entrega, ' . count($found['acta_revision']) . ' actas de revisión y ' . count($found['acta_recibo']) . " actas de recibo quedaron como firmados (proceso anterior).\n";
}
if ($fix) {
  echo 'Corregidos: ' . count($toFix['inventario']) . ' inventarios y ' . count($toFix['acta_revision']) . " actas de revisión quedaron en «No enviado»: se pueden enviar a firma.\n";
}
echo "Lista: {$log}\n";
