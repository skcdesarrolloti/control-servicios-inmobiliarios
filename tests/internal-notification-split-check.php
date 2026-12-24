<?php
declare(strict_types=1);
// Notificaciones internas separadas por documento (enviado a firma / firmado) y documentos del crédito aprobado.
// Todas las escrituras van a tablas temporales de la conexión (sombras); los mensajes al firmante son falsos y la cola
// temporal no la procesa ningún worker: no se envía nada.
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/bootstrap/app.php';
set_exception_handler(static function (Throwable $e): void { fwrite(STDERR, $e->getMessage() . PHP_EOL); exit(1); });

use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Modules\OwnerCredits\OwnerCreditService;
use SCM\Support\InternalNotificationRecipients;

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
  if (!$ok) throw new RuntimeException('FAIL: ' . $label);
  $checks++;
  echo 'PASS: ' . $label . PHP_EOL;
};

// 1. Herencia de los eventos anteriores mientras no se guarde la configuración nueva.
$legacy = ['entrega_documento_firmado' => ['6', '10'], 'recibo_documento_firmado' => ['11'], 'credito_propietario_solicitado' => ['6', '7'], 'credito_propietario_libre_inversion' => ['7', '9'], 'credito_propietario_pagare_firmado' => ['11']];
$resolved = InternalNotificationRecipients::withLegacyFallbacks($legacy);
$check($resolved['inventario_firmado'] === ['6', '10'] && $resolved['acta_entrega_firmada'] === ['6', '10'], 'Inventario y acta de entrega firmados heredan la lista anterior de entregas');
$check($resolved['acta_revision_firmada'] === ['11'] && $resolved['acta_recibo_firmada'] === ['11'], 'Actas de revisión y de recibo firmadas heredan la lista anterior de recibos');
$check($resolved['credito_propietario_documentos'] === ['6', '7', '9', '11'], 'Documentos del crédito arrancan con las listas de créditos y la del pagaré (sin repetir)');
$check($resolved['credito_propietario_contrato_termina'] === ['6', '7', '9'], 'Contrato que termina con crédito vigente arranca con las listas de solicitud y decisión');
$check(!isset($resolved['inventario_enviado_firma']), 'Los avisos de envío a firma son nuevos: arrancan vacíos');
$saved = InternalNotificationRecipients::withLegacyFallbacks(['acta_revision_firmada' => [], 'recibo_documento_firmado' => ['11']]);
$check($saved['acta_revision_firmada'] === [], 'Una lista nueva guardada (aunque vacía) ya no hereda');

// 2. El catálogo tiene un evento por documento y momento, y ya no los combinados.
$app = (new ReflectionClass(SCM\App\SuCasaControlServiciosInmobiliarios::class))->newInstanceWithoutConstructor();
$catalog = (new ReflectionMethod($app, 'internalNotificationActionCatalog'))->invoke($app);
$keys = [];
foreach ($catalog as $group) foreach (array_keys($group['items']) as $key) $keys[$key] = true;
foreach (DeliverySignature::DOCS as $doc => $definition) {
  $check(isset($keys[$definition['sent_event']], $keys[$definition['signed_event']]), $doc . ': enviado a firma y firmado se configuran por separado');
}
$check(isset($keys[OwnerCreditService::EVENT_CONTRACT_EXIT]), 'Catálogo con el contrato que termina con crédito vigente');
$check(isset($keys[OwnerCreditService::EVENT_DOCUMENTS]) && !isset($keys['entrega_documento_firmado']) && !isset($keys['recibo_documento_firmado']), 'Catálogo con documentos del crédito y sin los eventos combinados');
$check(array_key_first($catalog['recibos']['items']) === 'contrato_recibo_automatico', 'Recibos empieza por la creación del caso, en el orden del proceso');

// 3. Envío a firma y firma sobre tablas temporales.
$db = SCM\Core\App::db();
$package = getenv('SHARED_NOTIFICATIONS_PATH') ?: dirname(__DIR__, 2) . '/shared-notifications';
require_once $package . '/autoload.php';
$config = require $package . '/config.php';
$queue = $config['queue']['queue_table'];
$attempts = $config['queue']['attempts_table'];
$names = ['jet_cct_funcionarios', 'jet_cct_confi_sistema', 'jet_cct_actas_de_entrega', 'jet_cct_actas_revision_desocupacion', 'jet_cct_actas_de_recibo', 'jet_cct_historial_del_ticket', 'scm_delivery_signatures'];
foreach (array_merge(array_map([$db, 'table'], $names), [$queue, $attempts]) as $table) {
  if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) throw new RuntimeException('Tabla inválida');
  $ddl = $db->getRow('SHOW CREATE TABLE `' . $table . '`')['Create Table'];
  $db->pdo()->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', preg_replace('/ENGINE=MyISAM/i', 'ENGINE=InnoDB', $ddl)));
  $check((int) $db->getVar('SELECT COUNT(*) FROM `' . $table . '`') === 0, 'Sombra temporal vacía: ' . $table);
}
foreach ([[901, '97001', 'Contabilidad QA', 'conta@example.invalid'], [902, '97002', 'Recibos QA', 'recibos@example.invalid']] as [$pk, $id, $name, $email]) {
  $db->insert($db->table('jet_cct_funcionarios'), ['_ID' => $pk, 'id_empleado' => $id, 'nombre' => $name, 'correo' => $email, 'activo' => 'Si', 'id_cargo' => '3']);
}
$settings = ['acta_entrega_enviada_firma' => [901], 'recibo_documento_firmado' => [902]];
$db->insert($db->table('jet_cct_confi_sistema'), ['funcion' => SCM\Core\Settings::FUNCTION_KEY, 'valor' => json_encode(['internal_admin_notifications' => $settings, SCM\Support\FuncionarioOptions::PANEL_CARGO_IDS_SETTING_KEY => ['3']])]);
SCM\Core\App::settings()->refresh();
$record = ['_ID' => 880001, 'contrato' => '859', 'inmueble' => '10670', 'registro_fotografico' => 'https://drive.google.com/x', 'arrendatario' => 'Pedro Pérez', 'cedula_arrendatario' => '123456', 'correo_arrendatario' => 'pedro@example.invalid'];
$db->insert($db->table('jet_cct_actas_de_entrega'), $record);
$db->insert($db->table('jet_cct_actas_revision_desocupacion'), ['_ID' => 880002] + array_diff_key($record, ['_ID' => 1]));
$fake = [];
$service = new DeliverySignature($db, str_repeat('k', 40), 'https://panel.test', static function (string $channel, string $to, array $message) use (&$fake): int {
  $fake[] = $channel . ':' . $to;
  return 1;
});
$receiver = DeliverySignature::receiver($record);
$jobs = static fn(string $event): array => array_values(array_filter($db->getResults('SELECT * FROM `' . $queue . '` ORDER BY id'), static fn(array $row): bool => (json_decode((string) $row['meta_json'], true)['event'] ?? '') === $event));
$service->send('acta', $record, ['_ID' => 77, 'id_ticket' => 'QA77'], $receiver, ['email'], ['name' => 'Funcionario QA']);
$sentJobs = $jobs('acta_entrega_enviada_firma');
$check(count($sentJobs) === 1 && $sentJobs[0]['destination'] === 'conta@example.invalid' && str_contains((string) $sentJobs[0]['subject'], 'Acta de entrega #880001 enviada a firma') && str_contains((string) $sentJobs[0]['message_html'], 'Pedro Pérez'), 'Enviar el acta de entrega avisa a su lista con el firmante');
$check($fake === ['email:pedro@example.invalid'], 'El firmante recibe solo su enlace');
$service->send('acta', $db->getRow('SELECT * FROM `' . $db->table('jet_cct_actas_de_entrega') . '` WHERE _ID = 880001'), ['_ID' => 77], $receiver, ['email'], ['name' => 'Funcionario QA']);
$sentJobs = $jobs('acta_entrega_enviada_firma');
$check(count($sentJobs) === 2 && str_contains((string) $sentJobs[1]['subject'], 'reenviada a firma'), 'El reenvío también avisa y dice que es un reenvío');
$service->send('acta_revision', ['_ID' => 880002] + $record, ['_ID' => 78], $receiver, ['email'], ['name' => 'Funcionario QA']);
$check($jobs('acta_revision_enviada_firma') === [], 'Sin funcionarios en «Acta de revisión enviada a firma» no sale aviso');
$row = $service->current('acta_revision', 880002);
$db->update($service->table(), ['status' => 'firmado', 'signed_at' => time(), 'signed_json' => json_encode(['name' => 'Pedro Pérez'])], ['id' => (int) $row['id']]);
(new ReflectionMethod($service, 'notifySigned'))->invoke($service, $service->find((int) $row['id']));
$signedJobs = $jobs('acta_revision_firmada');
$check(count($signedJobs) === 1 && $signedJobs[0]['destination'] === 'recibos@example.invalid' && str_contains((string) $signedJobs[0]['subject'], 'Acta de revisión antes de la desocupación #880002 firmada'), 'La firma del acta de revisión avisa a su lista (heredada) y dice «firmada»');
$check($jobs('acta_entrega_firmada') === [] && $jobs('recibo_documento_firmado') === [], 'Ya no sale el aviso combinado');
// Varios funcionarios: un solo correo, a quien lo envió a firma, con copia a los configurados (antes salía uno por
// funcionario y cada uno con copia a todos: cada quien lo recibía repetido).
$settings += ["acta_recibo_firmada" => [901, 902]];
$db->update($db->table("jet_cct_confi_sistema"), ["valor" => json_encode(["internal_admin_notifications" => $settings, SCM\Support\FuncionarioOptions::PANEL_CARGO_IDS_SETTING_KEY => ["3"]])], ["funcion" => SCM\Core\Settings::FUNCTION_KEY]);
SCM\Core\App::settings()->refresh();
$db->insert($db->table("jet_cct_actas_de_recibo"), ["_ID" => 880003] + array_diff_key($record, ["_ID" => 1]));
$service->send("acta_recibo", ["_ID" => 880003] + $record, ["_ID" => 79], $receiver, ["email"], ["name" => "Envía QA", "email" => "envia@example.invalid"]);
$row = $service->current("acta_recibo", 880003);
$db->update($service->table(), ["status" => "firmado", "signed_at" => time(), "signed_json" => json_encode(["name" => "Pedro Pérez"])], ["id" => (int) $row["id"]]);
(new ReflectionMethod($service, "notifySigned"))->invoke($service, $service->find((int) $row["id"]));
$signedJobs = $jobs("acta_recibo_firmada");
$cc = json_decode((string) $signedJobs[0]["payload_json"], true)["cc"] ?? [];
sort($cc);
$check(count($signedJobs) === 1 && $signedJobs[0]["destination"] === "envia@example.invalid" && $cc === ["conta@example.invalid", "recibos@example.invalid"] && str_contains((string) $signedJobs[0]["message_html"], "Apreciado equipo"), "Con varios funcionarios sale un solo correo (a quien lo envió, con copia a los demás): " . count($signedJobs) . " " . json_encode($cc));

// 4. La respuesta del crédito usa la lista de documentos, no la del tipo de crédito.
$source = (string) file_get_contents(dirname(__DIR__) . '/src/Modules/OwnerCredits/OwnerCreditService.php');
$check(str_contains($source, '$staffEvent = self::EVENT_DOCUMENTS;'), 'La respuesta con documentos va a «Documentos del crédito aprobado»');
$promissory = (string) file_get_contents(dirname(__DIR__) . '/src/Modules/OwnerCredits/OwnerCreditPromissoryService.php');
$check(str_contains($promissory, "'payload' => \$attachments !== [] ? ['attachments' => \$attachments] : []"), 'El aviso de pagaré firmado lleva el PDF adjunto');

echo $checks . ' checks passed. No se envió nada: cola y documentos en tablas temporales.' . PHP_EOL;
