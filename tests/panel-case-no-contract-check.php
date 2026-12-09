<?php
declare(strict_types=1);

// Casos de inmueble sin contrato (inmueble registrado, propietario con dirección a mano o todo a mano) y vincular después
// inmueble/contrato. Usa tablas temporales de la conexión: no crea registros ni mensajes reales.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';
set_exception_handler(static function (Throwable $e): void { fwrite(STDERR, $e->getMessage() . PHP_EOL); exit(1); });
$db = SCM\Core\App::db();
$sharedRoot = getenv('SHARED_NOTIFICATIONS_PATH') ?: dirname(__DIR__, 2) . '/shared-notifications';
$config = require $sharedRoot . '/config.php';
$queueTable = $config['queue']['queue_table'];
$tables = ['jet_cct_tickets', 'jet_cct_contratos_arrendamiento', 'jet_cct_funcionarios', 'jet_cct_historial_del_ticket', 'jet_cct_historial_del_inmueble', 'jet_cct_propietarios', 'jet_cct_arrendatarios', 'jet_cct_copropiedades', 'jet_cct_inmuebles', 'jet_cct_revision_correctiva', 'jet_cct_cotizacion_mantenimiento', 'jet_cct_ordenes', 'jet_cct_actas_de_satisfaccion', 'jet_cct_revision_preventiva'];
foreach (array_merge(array_map(fn($name) => $db->table($name), $tables), [$queueTable, $config['queue']['attempts_table']]) as $table) {
  if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) throw new RuntimeException('Invalid fixture table');
  $sql = $db->getRow('SHOW CREATE TABLE `' . $table . '`')['Create Table'] ?? '';
  if (!str_starts_with($sql, 'CREATE TABLE `' . $table . '`')) throw new RuntimeException('Missing fixture schema');
  $db->pdo()->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $sql));
}
(new ReflectionProperty(SCM\Core\Settings::class, 'data'))->setValue(SCM\Core\App::settings(), [
  SCM\Support\FuncionarioOptions::PANEL_CARGO_IDS_SETTING_KEY => ['3'],
  'dashboard_tab_permissions' => ['999' => ['mis_tickets']],
]);
foreach ([[901, '9001', 'Creador', 'creator@example.invalid'], [902, '9002', 'Responsable', 'assignee@example.invalid']] as [$pk, $employee, $name, $email]) {
  $db->insert($db->table('jet_cct_funcionarios'), ['_ID' => $pk, 'id_empleado' => $employee, 'nombre' => $name, 'correo' => $email, 'celular' => '3001112201', 'activo' => 'Si', 'id_cargo' => $employee === '9002' ? '3' : '999']);
}
$db->insert($db->table('jet_cct_propietarios'), ['_ID' => 71, 'cct_status' => 'publish', 'nombre' => 'Ana Pérez Dueña', 'documento' => '1.045.678.901', 'correo' => 'ana@example.invalid', 'celular' => '3001112250', 'indicativo' => '57']);
$db->insert($db->table('jet_cct_propietarios'), ['_ID' => 72, 'cct_status' => 'publish', 'nombre' => 'Luis Sin Inmueble', 'documento' => '73001002', 'correo' => 'luis@example.invalid', 'celular' => '3001112260']);
// 501: registrado sin contrato. 502: con contrato 851. 503: sin propietario en la ficha.
$db->insert($db->table('jet_cct_inmuebles'), ['_ID' => 501, 'cct_status' => 'publish', 'codigo' => '777001', 'estado' => 'En borrador', 'direccion' => 'Calle 10 # 5-20 Apto 301', 'barrio' => 'Manga', 'ciudad' => 'Cartagena', 'id_propietario' => '71', 'tipo_inmueble' => 'Apartamento']);
$db->insert($db->table('jet_cct_inmuebles'), ['_ID' => 502, 'cct_status' => 'publish', 'codigo' => '777002', 'estado' => 'Arrendado', 'direccion' => 'Carrera 3 # 8-10', 'barrio' => 'Centro', 'id_propietario' => '71']);
$db->insert($db->table('jet_cct_inmuebles'), ['_ID' => 503, 'cct_status' => 'publish', 'codigo' => '777003', 'estado' => 'Publico', 'direccion' => 'Avenida 1 # 2-3', 'id_propietario' => '']);
$db->insert($db->table('jet_cct_contratos_arrendamiento'), ['_ID' => 851, 'contrato' => 'QA851', 'inmueble' => 'SIMI851', 'id_inmueble' => '777002', 'id_inmueble_data' => '502', 'direccion' => 'Carrera 3 # 8-10', 'barrio' => 'Centro', 'sucursal' => '1', 'estado' => 'Entregado', 'id_propietario' => '71', 'propietario' => 'Ana Pérez Dueña', 'correo_propietario' => 'ana@example.invalid', 'celular_propietario' => '3001112250', 'id_arrendatario' => '81', 'arrendatario' => 'Inquilino QA', 'correo_arrendatario' => 'inquilino@example.invalid', 'celular_arrendatario' => '3001112270']);
$db->insert($db->table('jet_cct_contratos_arrendamiento'), ['_ID' => 852, 'contrato' => 'QA852', 'inmueble' => 'SIMI852', 'id_inmueble' => '777001', 'id_inmueble_data' => '501', 'direccion' => 'Calle 10 # 5-20 Apto 301', 'sucursal' => '2', 'estado' => 'Por entregar', 'id_propietario' => '71', 'propietario' => 'Ana Pérez Dueña', 'correo_propietario' => '', 'celular_propietario' => '', 'arrendatario' => 'Nuevo Inquilino', 'correo_arrendatario' => 'nuevo@example.invalid', 'celular_arrendatario' => '3001112280']);
$_SESSION['scm_logged_in'] = true;
$_SESSION['scm_employee_id'] = '9001';
$_SESSION['scm_user_id'] = 901;
$_SESSION['scm_last_activity'] = time();
$_FILES = [];
$service = new SCM\Modules\PublicTickets\PublicTicketsService($db, ['app_secret' => SCM_APP_SECRET]);
$properties = $service->panelCaseProperties();
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void { if (!$ok) throw new RuntimeException('FAIL: ' . $label); $checks++; echo 'PASS: ' . $label . PHP_EOL; };
$ticket = static fn(int $id): array => $db->getRow('SELECT * FROM `' . $db->table('jet_cct_tickets') . '` WHERE `_ID` = ?', [$id]);
$count = static fn(string $name): int => (int) $db->getVar('SELECT COUNT(*) FROM `' . $db->table($name) . '`');

// Búsqueda: código web, dirección, propietario (nombre y documento con puntos) y contratos del inmueble.
$byCode = $service->searchPanelProperties('777001');
$check(($byCode['properties'][0]['_ID'] ?? '') === '501' && ($byCode['properties'][0]['owner']['nombre'] ?? '') === 'Ana Pérez Dueña', 'finds the property by web code with its owner record');
$check(array_map('strval', array_column($byCode['properties'][0]['contracts'], '_ID')) === ['852'], 'property lists the contracts that point to it');
$check(array_column($service->searchPanelProperties('Carrera 3')['properties'], '_ID') === ['502'], 'finds the property by address');
$byOwner = $service->searchPanelProperties('1045678901');
$check(array_values(array_diff(array_column($byOwner['properties'], '_ID'), [])) == ['502', '501'] && ($byOwner['owners'][0]['_ID'] ?? '') === '71', 'finds every property of the owner by document without dots');
$noProperty = $service->searchPanelProperties('Luis Sin');
$check($noProperty['properties'] === [] && ($noProperty['owners'][0]['_ID'] ?? '') === '72', 'an owner without registered properties is still offered');
$byWords = $service->searchPanelProperties('dueña ANA');
$check(array_column($byWords['properties'], '_ID') === ['502', '501'] && ($byWords['owners'][0]['_ID'] ?? '') === '71', 'name search matches every word in any order');
$check(array_map('strval', array_column($service->searchPanelContracts('dueña ana', 'propietario'), '_ID')) === ['852', '851'],'contract search by owner name also matches words in any order');
try { $service->searchPanelProperties('a'); $check(false, 'short query'); } catch (InvalidArgumentException) { $check(true, 'rejects a query shorter than 2 characters'); }

// Creación sin contrato.
$base = ['asunto' => 'Reparar tubería antes del contrato', 'descripcion' => 'Fuga en el baño', 'tema_ayuda' => 'Reparaciones necesarias', 'departamento' => 'Servicio al propietario', 'id_empleado' => '9002', 'has_attachments' => 'No'];
foreach ([
  [['case_scope' => 'inmueble', 'property_id' => 999], 'unknown property'],
  [['case_scope' => 'inmueble', 'property_id' => 501, 'notify_roles' => ['arrendatario']], 'tenant notice without contract'],
  [['case_scope' => 'inmueble', 'property_id' => 501, 'notify_roles' => ['copropiedad']], 'community notice without community'],
  [['case_scope' => 'inmueble', 'property_id' => 503], 'property without owner record and no manual owner'],
  [['case_scope' => 'propietario', 'owner_id' => 72], 'owner without address'],
  [['case_scope' => 'manual', 'direccion_manual' => 'Calle 1 # 2-3', 'owner_nombre' => 'X', 'owner_correo' => 'no-es-correo'], 'manual owner with invalid email'],
  [['case_scope' => 'manual', 'direccion_manual' => 'Calle 1 # 2-3', 'owner_nombre' => 'Sin Contacto', 'notify_roles' => ['propietario']], 'owner notice without email and phone'],
  [['case_scope' => 'otro'], 'unknown scope'],
] as [$invalid, $label]) {
  try { $service->createPanelTicket(array_merge($base, $invalid)); $check(false, 'reject ' . $label); }
  catch (InvalidArgumentException) { $check(true, 'rejects ' . $label . ' before writing'); }
}
$check($count('jet_cct_tickets') === 0, 'rejected cases write nothing');

$byProperty = $service->createPanelTicket(array_merge($base, ['case_scope' => 'inmueble', 'property_id' => 501, 'notify_roles' => ['propietario']]));
$row = $ticket((int) $byProperty['ticket_id']);
$check($row['id_inmueble'] === '777001' && $row['id_inmueble_data'] === '501' && $row['direccion'] === 'Calle 10 # 5-20 Apto 301' && $row['barrio'] === 'Manga', 'property case stores the web code, property id and address');
$check($row['id_propietario'] === '71' && $row['propietario'] === 'Ana Pérez Dueña' && $row['correo_propietario'] === 'ana@example.invalid' && $row['celular_propietario'] === '3001112250', 'property case takes the owner from the record');
$check(trim((string) $row['id_contrato']) === '' && trim((string) $row['contrato']) === '' && trim((string) $row['arrendatario']) === '', 'property case has no contract nor tenant');
$check(($row['estado_administrativo'] ?? '') === 'Nuevo', 'administrative state is initialised as in any panel case');
$history = $db->getRow('SELECT * FROM `' . $db->table('jet_cct_historial_del_inmueble') . '` WHERE `id_ticket` = ?', [(string) $byProperty['ticket_id']]);
$check(($history['id_inmueble'] ?? '') === '777001' && ($history['id_inmueble_data'] ?? '') === '501' && (string) ($history['cct_author_id'] ?? '') === '9001', 'property case writes the property history with the real employee id');
$queue = $db->getResults('SELECT * FROM `' . $queueTable . '` ORDER BY id');
$ownerMail = array_values(array_filter($queue, fn($r) => $r['channel'] === 'email' && $r['destination'] === 'ana@example.invalid'))[0] ?? null;
$check($ownerMail !== null && str_contains((string) $ownerMail['message_html'], 'Sin contrato'), 'owner from the record is emailed and the message states there is no contract');
$assigneeMail = array_values(array_filter($queue, fn($r) => $r['channel'] === 'email' && $r['destination'] === 'assignee@example.invalid'))[0] ?? null;
$check($assigneeMail !== null && str_contains((string) $assigneeMail['message_html'], 'Código web 777001'), 'assignee email shows the web code');

$noOwnerRecord = $service->createPanelTicket(array_merge($base, ['case_scope' => 'inmueble', 'property_id' => 503, 'owner_nombre' => 'Dueño Manual', 'owner_correo' => 'manual@example.invalid', 'owner_celular' => '300 111 2290']));
$row = $ticket((int) $noOwnerRecord['ticket_id']);
$check($row['id_inmueble_data'] === '503' && $row['propietario'] === 'Dueño Manual' && $row['celular_propietario'] === '3001112290' && trim((string) $row['id_propietario']) === '', 'property without owner record keeps the manual owner without a record id');

$byOwnerCase = $service->createPanelTicket(array_merge($base, ['case_scope' => 'propietario', 'owner_id' => 72, 'direccion_manual' => 'Calle Nueva # 9-99', 'barrio_manual' => 'Crespo']));
$row = $ticket((int) $byOwnerCase['ticket_id']);
$check($row['id_propietario'] === '72' && $row['propietario'] === 'Luis Sin Inmueble' && $row['direccion'] === 'Calle Nueva # 9-99' && $row['barrio'] === 'Crespo' && trim((string) $row['id_inmueble_data']) === '', 'owner case stores the owner record and the typed address');
$check($db->getRow('SELECT 1 FROM `' . $db->table('jet_cct_historial_del_inmueble') . '` WHERE `id_ticket` = ?', [(string) $byOwnerCase['ticket_id']]) === null, 'owner case without property writes no property history');

$manual = $service->createPanelTicket(array_merge($base, ['case_scope' => 'manual', 'direccion_manual' => 'Calle 10 # 5-20 Apto 301', 'owner_nombre' => 'Escrito A Mano', 'owner_correo' => 'mano@example.invalid', 'owner_celular' => '3001112299', 'notify_roles' => ['propietario']]));
$manualId = (int) $manual['ticket_id'];
$row = $ticket($manualId);
$check($row['propietario'] === 'Escrito A Mano' && trim((string) $row['id_propietario']) === '' && $row['direccion'] === 'Calle 10 # 5-20 Apto 301', 'manual case stores the typed owner without a record id');

// Vincular después: registros del flujo con datos vacíos y con datos propios.
$db->insert($db->table('jet_cct_revision_correctiva'), ['_ID' => 1, 'id_ticket' => $manualId, 'direccion' => 'Dirección de la revisión', 'id_inmueble' => '', 'contrato' => '']);
$db->insert($db->table('jet_cct_cotizacion_mantenimiento'), ['_ID' => 1, 'id_ticket' => $manualId, 'id_inmueble' => '', 'id_contrato' => '', 'contrato' => '', 'sucursal' => '']);
$db->insert($db->table('jet_cct_actas_de_satisfaccion'), ['_ID' => 1, 'id_ticket' => 99999, 'id_inmueble' => '']);
$actor = ['name' => 'Creador', 'email' => 'creator@example.invalid', 'phone' => '3001112201', 'employee_id' => '9001'];
$state = $properties->linkState($manualId);
$check(!$state['has_contract'] && !$state['has_property'], 'link state reports a case without property nor contract');
$properties->link((int) $byOwnerCase['ticket_id'], 'contrato', 851, $actor);
$row = $ticket((int) $byOwnerCase['ticket_id']);
$check($row['id_contrato'] === '851' && $row['id_inmueble_data'] === '502' && $row['arrendatario'] === 'Inquilino QA', 'a case without property accepts linking a contract directly');

$linked = $properties->link($manualId, 'inmueble', 501, $actor);
$row = $ticket($manualId);
$check($row['id_inmueble'] === '777001' && $row['id_inmueble_data'] === '501' && $row['id_propietario'] === '71' && $row['propietario'] === 'Ana Pérez Dueña', 'linking the property fills the case with the property and its owner record');
$review = $db->getRow('SELECT * FROM `' . $db->table('jet_cct_revision_correctiva') . '` WHERE `_ID` = 1');
$check($review['id_inmueble'] === '777001' && $review['direccion'] === 'Dirección de la revisión' && $review['id_propietario'] === '71', 'child records only fill their empty columns');
$check(trim((string) $db->getVar('SELECT `id_inmueble` FROM `' . $db->table('jet_cct_actas_de_satisfaccion') . '` WHERE `_ID` = 1')) === '', 'records of other cases are untouched');
$check(str_contains($linked['message'], '777001') && ($linked['updated']['jet_cct_revision_correctiva'] ?? 0) === 1, 'link result explains what was linked and completed');
$historyRow = $db->getRow('SELECT * FROM `' . $db->table('jet_cct_historial_del_ticket') . '` WHERE `id_ticket` = ? ORDER BY `_ID` DESC LIMIT 1', [$manualId]);
$check(str_contains((string) ($historyRow['respuesta'] ?? ''), 'Se vinculó el inmueble código web 777001') && (string) ($historyRow['cct_author_id'] ?? '') === '9001', 'case history records the link with the real employee id');
$check($db->getRow('SELECT 1 FROM `' . $db->table('jet_cct_historial_del_inmueble') . '` WHERE `id_ticket` = ? AND `id_inmueble_data` = ?', [(string) $manualId, '501']) !== null, 'property history records the link');
try { $properties->link($manualId, 'inmueble', 502, $actor); $check(false, 'second property'); } catch (InvalidArgumentException) { $check(true, 'a case with property cannot link another property'); }
try { $properties->link($manualId, 'contrato', 851, $actor); $check(false, 'contract of another property'); } catch (InvalidArgumentException $e) { $check(str_contains($e->getMessage(), 'otro inmueble'), 'rejects a contract of another property'); }

$properties->link($manualId, 'contrato', 852, $actor);
$row = $ticket($manualId);
$check($row['id_contrato'] === '852' && $row['contrato'] === 'QA852' && $row['inmueble'] === 'SIMI852' && $row['sucursal'] === '2', 'linking the contract fills contract, SIMI and branch');
$check($row['arrendatario'] === 'Nuevo Inquilino' && $row['correo_arrendatario'] === 'nuevo@example.invalid' && $row['correo_propietario'] === 'ana@example.invalid', 'tenant comes from the contract and empty contract contacts keep the case values');
$quote = $db->getRow('SELECT * FROM `' . $db->table('jet_cct_cotizacion_mantenimiento') . '` WHERE `_ID` = 1');
$check($quote['id_contrato'] === '852' && $quote['contrato'] === 'QA852' && $quote['sucursal'] === '2' && $quote['id_inmueble'] === '777001', 'existing quotes get the contract data they lacked');
try { $properties->link($manualId, 'contrato', 851, $actor); $check(false, 'second contract'); } catch (InvalidArgumentException) { $check(true, 'a case with contract cannot link another contract'); }
$check($properties->linkState($manualId)['has_contract'] === true, 'link state reports the contract');
echo $checks . ' checks passed' . PHP_EOL;
