<?php
declare(strict_types=1);
// Flujo del inventario contra SQLite en memoria: creación, dos inmuebles por contrato, cobro, edición y eliminación.
// Sin base de datos real ni escrituras externas.
require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');
require_once dirname(__DIR__) . '/src/Core/Helpers.php';
define('SCM_APP_SECRET', 'synthetic-only');
define('SCM_BASE_URL', 'https://panel.example');

use SCM\Modules\Inventory\InventoryBilling;
use SCM\Modules\Inventory\InventoryInput;
use SCM\Modules\Inventory\InventorySchema;
use SCM\Modules\Inventory\InventorySuggestions;
use SCM\Modules\Inventory\InventoryDraftStore;

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
final class JsonDone extends RuntimeException { public function __construct(public array $data) { parent::__construct('json'); } }

// Tarifa -------------------------------------------------------------------
$config = ['salario' => '1750905', 'dias_trabajo' => '30', 'porcentaje_smlmv_entre_rec' => '1.31', 'valor_transporte' => '4000'];
$assert(InventoryBilling::fee($config) === 76456, 'La tarifa no coincide con la actual.');
$assert(InventoryBilling::fee(['salario' => '2000000'] + $config) === 87333, 'La tarifa debe seguir al salario.');
$assert(InventoryBilling::fee(['porcentaje_smlmv_entre_rec' => '131'] + $config) === 76456, 'El porcentaje escrito como 131 también vale.');
$assert(InventoryBilling::amounts($config, 'Amoblado', 3, true) === ['base' => 76456, 'servicio' => 152912, 'transporte' => 8000, 'total' => 160912, 'doble' => true, 'motivos' => ['amoblado', '2 pisos o más']], 'Amoblado y varios pisos duplica una sola vez.');
$assert(InventoryBilling::amounts($config, 'No amoblado', 1, false)['total'] === 76456, 'Sin transporte.');

// Esquema SQLite con las columnas reales que usa el flujo --------------------
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$inventoryColumns = ['cct_status','cct_author_id','cct_created','cct_modified','fecha','fecha_entrega','arrendador','se_envio','incluir_anexos','id_reporte_administrativo','reporte_realizado','creador','email_creador','celular_creador','id_empleado','coordinador','email_coordinador','celular_coordinador','sucursal','id_ticket','id_inmueble','id_contrato','id_revision_entrega','id_propietario','id_arrendatario','propietario','correo_propietario','celular_propietario','id_estudio_aseguradora','numero_solicitud','tipo_inventario','categoria_inventario','contrato','inmueble','direccion','tipo_de_inmueble','tipo_negocio','destinacion','registro_fotografico','arrendatario','cedula_arrendatario','correo_arrendatario','celular_arrendatario','tiene_parqueadero','tipo_parqueadero','parqueaderos','numero_parqueadero','tiene_deposito','depositos','tiene_delegado','delegado','cedula_delegado','correo_delegado','celular_delegado','fecha_linderos','conjunto_lin','torre_lin','inmueble_lin','parqueadero_lin','deposito_lin','cantidad_pisos','cantidad_habitaciones','cantidad_banos','observaciones','servicios_publicos','luz','agua','gas','medidor_luz','medidor_agua','medidor_gas','acuerdos_precontractuales'];
foreach (InventorySchema::sections() as $key => $section) {
  array_push($inventoryColumns, $key, $section['furniture']);
  if ($section['floor'] !== '') array_push($inventoryColumns, $section['floor'], $section['details']);
}
$inventoryColumns = array_values(array_unique(array_merge($inventoryColumns, array_values(InventorySchema::agreements()))));
$tables = [
  'wp_jet_cct_inventario' => $inventoryColumns,
  'wp_jet_cct_contratos_arrendamiento' => ['id_inventario','direccion','arrendatario','documento_arrendatario','correo_arrendatario','celular_arrendatario','tiene_delegado','delegado','documento_delegado','correo_delegado','celular_delegado','luz','agua','gas','medidor_luz','medidor_agua','medidor_gas','registro_fotografico','servicios_publicos','tiene_parqueadero','tipo_parqueadero','parqueaderos','numero_parqueadero','tiene_deposito','depositos','fecha_linderos','conjunto_lin','torre_lin','inmueble_lin','parqueadero_lin','deposito_lin','acuerdos_precontractuales','contrato','inmueble','id_inmueble','id_propietario','propietario'],
  'wp_jet_cct_tickets' => ['tema_ayuda','id_inventario','estado_inventario','estado_administrativo','fecha_actualizacion','nombre_empleado','correo_empleado','celular_empleado','reportes','tuvo_reporte','id_contrato','id_inmueble','id_revision_entrega','fecha'],
  'wp_jet_cct_reportes_administrativos' => ['cct_status','cct_author_id','cct_created','cct_modified','id_ticket','id_empleado','creador','fecha','fecha_revision','fecha_ticket','fue_pagado','exportado','categoria','descripcion','valor','transporte','valor_mantenimiento','valor_revision','sucursal','contrato','inmueble','arrendatario','id_contrato','id_inmueble','id_rev_entrega','id_estudio_aseguradora','numero_solicitud'],
  'wp_jet_cct_historial_del_ticket' => ['cct_status','cct_author_id','cct_created','cct_modified','id_ticket','fecha','id_empleado','nombre','correo','celular','respuesta','id_inventario'],
  'wp_jet_cct_historial_del_inmueble' => ['cct_status','cct_author_id','cct_created','cct_modified','id_ticket','fecha','id_empleado','id_inmueble','tipo_reporte','observacion','funcionario'],
  'wp_jet_cct_confi_sistema' => ['funcion','valor'],
  'wp_jet_cct_actas_de_entrega' => ['cct_status','id_inventario'],
];
foreach ($tables as $name => $columns) {
  $pdo->exec("CREATE TABLE `$name` (_ID INTEGER PRIMARY KEY AUTOINCREMENT, " . implode(', ', array_map(static fn(string $c): string => "`$c` TEXT", $columns)) . ')');
}
$db = new \SCM\Core\Database($pdo);
foreach ($config as $name => $value) $db->insert('wp_jet_cct_confi_sistema', ['funcion' => $name, 'valor' => $value]);
$db->insert('wp_jet_cct_contratos_arrendamiento', ['contrato' => '900', 'inmueble' => '77', 'id_inmueble' => '500', 'id_propietario' => '3', 'arrendatario' => 'Arrendatario']);
$db->insert('wp_jet_cct_tickets', ['id_contrato' => '1', 'id_inmueble' => '500', 'id_revision_entrega' => '44', 'fecha' => '1700000000', 'estado_administrativo' => 'Inspeccionado']);

$inspector = new \SCM\Support\SchemaInspector($db);
$columnsCache = [];
foreach ($tables as $name => $columns) $columnsCache[$name] = array_merge(['_ID'], $columns);
(new ReflectionProperty($inspector, 'tableExistsCache'))->setValue($inspector, array_fill_keys(array_keys($tables), true));
(new ReflectionProperty($inspector, 'tableColumnsCache'))->setValue($inspector, $columnsCache);

$app = new class($db, $inspector) {
  use \SCM\App\Concerns\HandlesInventoryActions;
  use \SCM\App\Concerns\HandlesDeliverySignatures;
  public array $meta = [];
  public function __construct(public \SCM\Core\Database $db, private \SCM\Support\SchemaInspector $inspector) {}
  private function inventorySchema(): \SCM\Support\SchemaInspector { return $this->inspector; }
  private function correctiveReviewTicket(int $id): array { return $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=?', [$id]) ?? []; }
  private function correctiveReviewContract(array $t): array { return $this->db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID=1') ?? []; }
  private function correctiveReviewProperty(array $t, array $c): array { return []; }
  private function correctiveReviewValidateContext(array $t, array $c, array $p): void {}
  private function correctiveReviewFirstText(array $v): string { foreach ($v as $x) { if (trim((string) $x) !== '') return trim((string) $x); } return ''; }
  private function correctiveReviewDigits($v): string { return preg_replace('/\D/', '', (string) $v) ?? ''; }
  private function correctiveReviewSplitIds(string $r): array { return array_values(array_filter(array_map('trim', explode(',', $r)))); }
  private function ticketCompletionActor(): array { return ['name' => 'Funcionario', 'email' => 'f@example.invalid', 'phone' => '300', 'employee_id' => '89']; }
  private function preventiveReviewBranch(array $t, array $c): array { return ['nombre_contractual' => 'Coordinadora']; }
  private function deliveryReviewSetPostMeta(int $id, string $key, $value): void { $this->meta[$id][$key] = $value; }
  private function format_cop_currency($v): string { return '$' . number_format((float) $v, 0, ',', '.'); }
  private function verifyCsrf(): void {}
  private function canAccessDashboardTab(string $tab): bool { return true; }
  private function jsonOk(array $data): never { throw new JsonDone($data); }
  private function jsonFail(string $message): never { throw new DomainException($message); }
  public static function inventoryPublicUrl(int $id): string { return 'inventario.php?numero=' . $id; }
  public array $notified = [];
  private function correctiveReviewInternalEmailRecipients(string $event): array { $this->notified[] = $event; return []; }
  public function duplicate(): array { try { $this->ajax_handler_inventory_duplicate(); } catch (JsonDone $done) { return $done->data; } throw new RuntimeException('Sin respuesta.'); }
  public function create(int $ticket): array { return $this->inventoryCreate($ticket); }
  public function update(int $ticket, int $id): array { return $this->inventoryUpdate($ticket, $id); }
  public function remove(int $ticket, int $id): array { return $this->inventoryDelete($ticket, $id); }
  public function state(array $row): array { return $this->inventoryState($row); }
};

$payload = static fn(array $over = [], array $sections = ['sala' => ['rows' => [['d' => 'Puertas', 'c' => '2', 'm' => 'Madera', 'e' => 'Bueno', 'o' => '']]]], array $furniture = []): string => json_encode([
  'data' => $over + ['tipo_inventario' => 'Nuevo', 'categoria_inventario' => 'No amoblado', 'contrato' => '900', 'inmueble' => '77', 'direccion' => 'Calle 1', 'registro_fotografico' => 'https://drive.google.com/x', 'arrendatario' => 'Arrendatario', 'correo_arrendatario' => 'a@example.invalid', 'celular_arrendatario' => '300', 'tiene_parqueadero' => 'No', 'tiene_deposito' => 'No', 'tiene_delegado' => 'No', 'fecha_linderos' => '2026-10-02', 'cantidad_pisos' => '1', 'cantidad_habitaciones' => '1', 'cantidad_banos' => '1', 'servicios' => ['Agua'], 'agua' => '111', 'acuerdos' => [], 'con_transporte' => 'Si'],
  'boundaries' => ['inmueble_lin' => [['norte' => 'Pasillo']]], 'sections' => $sections, 'furniture' => $furniture,
]);
$report = static fn(int $id) => $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID=?', [$id]);
$inv = static fn(int $id) => $db->getRow('SELECT * FROM wp_jet_cct_inventario WHERE _ID=?', [$id]);
$ticket = static fn() => $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=1');
$contract = static fn() => $db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID=1');

// Primer inventario: principal, con reporte de tarifa normal. Tipo de negocio y destinación no se toman del formulario.
$_POST = ['payload' => $payload(['tipo_negocio' => 'Inventado', 'destinacion' => 'Inventada'])];
$first = $app->create(1);
$assert(str_contains($first['message'], '$84.456'), 'Mensaje de cobro: ' . $first['message']);
$a = $inv(1);
$assert($a['cct_author_id'] === '89' && $a['id_empleado'] === '89', 'El autor debe ser el id real del funcionario.');
$assert($a['fecha_entrega'] !== null && $a['se_envio'] === 'No' && $a['incluir_anexos'] === 'Si', 'Valores iniciales incorrectos.');
$assert($a['tipo_negocio'] !== 'Inventado' && $a['destinacion'] !== 'Inventada', 'Tipo de negocio y destinación vienen del inmueble o del contrato, no del formulario.');
$db->update('wp_jet_cct_inventario', ['tipo_negocio' => 'Arriendo', 'destinacion' => 'Comercio'], ['_ID' => 1]);
$assert($contract()['id_inventario'] === '1' && $ticket()['id_inventario'] === '1', 'El principal se vincula al contrato y al caso.');
$assert($ticket()['estado_administrativo'] === 'En ejecucion', 'Debe usar el estado vigente, no "En ejecucion por …".');
$assert(unserialize($a['sala'])['item-0']['descripcion_sala'] === 'Puertas', 'Fila guardada con claves de JetForm.');
$assert($app->meta[500]['id_inventario'] === '1', 'Actualiza la ficha del inmueble.');
$r = $report(1);
$assert($r['categoria'] === InventoryBilling::REPORT_CATEGORY && (int) $r['valor'] === 84456 && (int) $r['transporte'] === 8000 && (int) $r['valor_revision'] === 76456 && (int) $r['valor_mantenimiento'] === 76456 && $r['id_rev_entrega'] === '44' && $r['id_empleado'] === '89' && $r['fue_pagado'] === 'No', 'Reporte incorrecto.');
$assert($ticket()['reportes'] === '1' && $ticket()['tuvo_reporte'] === 'Si', 'Contador del caso.');
$assert((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket') === 1 && (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble') === 1, 'Historiales al crear.');

// Segundo inmueble del contrato: no pisa al principal, cobra doble si es amoblado.
$_POST = ['payload' => $payload(['categoria_inventario' => 'Amoblado', 'inmueble' => '88', 'direccion' => 'Calle 2'], ['sala' => ['rows' => [['d' => 'Pisos', 'e' => 'Bueno']]]], ['sala' => [['d' => 'Sofá "grande"', 'c' => '1', 'e' => 'Bueno']]])];
$second = $app->create(1);
$assert($contract()['id_inventario'] === '1' && $ticket()['id_inventario'] === '1' && $contract()['direccion'] === 'Calle 1', 'El adicional no modifica al principal.');
$assert((int) $report(2)['valor'] === 160912 && (int) $report(2)['valor_revision'] === 152912, 'El amoblado cobra doble.');
$assert($inv(2)['id_inmueble'] === '', 'El adicional no toma el inmueble del contrato: ' . var_export($inv(2)['id_inmueble'], true));
$assert(unserialize($inv(2)['sala_muebles'])['item-0']['descripcion_sala_muebles'] === 'Sofá "grande"', 'Muebles del adicional: ' . var_export($inv(2)['sala_muebles'], true));
$assert(!isset(unserialize($inv(2)['sala_muebles'])['item-0']['tipo_de_material_sala_muebles']), 'Muebles sin material.');

// Tercer inventario: el caso ya tiene 2 reportes.
$_POST = ['payload' => $payload(['inmueble' => '99'])];
$third = $app->create(1);
$assert(str_contains($third['message'], 'No se generó reporte') && (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_administrativos') === 2 && ($inv(3)['id_reporte_administrativo'] ?? '') === '', 'Máximo 2 reportes por caso.');

// Tipo Anterior: sin reporte ni historial.
$historyBefore = (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket');
$_POST = ['payload' => $payload(['tipo_inventario' => 'Anterior', 'inmueble' => '100'])];
$anterior = $app->create(1);
$assert(!str_contains($anterior['message'], 'Reporte') && (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket') === $historyBefore, 'Anterior no cobra ni deja historial.');

// Edición: 2 pisos recalcula con el salario vigente; una versión vieja se rechaza.
$db->update('wp_jet_cct_confi_sistema', ['valor' => '2000000'], ['funcion' => 'salario']);
$_POST = ['payload' => $payload(['cantidad_pisos' => '2']), 'version' => 'vieja'];
try { $app->update(1, 1); $assert(false, 'Debe rechazar versión vieja.'); } catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'Otro funcionario'), $e->getMessage()); }
$_POST = ['payload' => $payload(['cantidad_pisos' => '2', 'tipo_negocio' => 'Venta', 'destinacion' => 'Vivienda']), 'version' => (string) $inv(1)['cct_modified']];
$edited = $app->update(1, 1);
$assert($inv(1)['tipo_negocio'] === 'Arriendo' && $inv(1)['destinacion'] === 'Comercio', 'Editar el inventario no cambia tipo de negocio ni destinación.');
$assert((int) $report(1)['valor'] === 87333 * 2 + 8000, 'Recalcula con salario vigente y doble por pisos: ' . $report(1)['valor']);
$assert(str_contains($edited['message'], 'recalculado'), $edited['message']);
$assert($contract()['id_inventario'] === '1', 'Editar no cambia el vínculo.');

// Un reporte exportado no se recalcula ni se borra.
$db->update('wp_jet_cct_reportes_administrativos', ['exportado' => 'Si'], ['_ID' => 2]);
$_POST = ['payload' => $payload(['categoria_inventario' => 'No amoblado', 'inmueble' => '88', 'direccion' => 'Calle 2'], ['sala' => ['rows' => [['d' => 'Pisos', 'e' => 'Bueno']]]]), 'version' => (string) $inv(2)['cct_modified']];
$notes = $app->update(1, 2);
$assert(str_contains($notes['message'], 'ya fue exportado') && (int) $report(2)['valor'] === 160912, 'Reporte exportado intacto.');

// Con acta de entrega: no se elimina (el acta, su PDF y sus correos lo enlazan).
$db->insert('wp_jet_cct_actas_de_entrega', ['cct_status' => 'publish', 'id_inventario' => '1']);
try { $app->remove(1, 1); $assert(false, 'Con acta no se elimina.'); } catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'ya está en el acta de entrega'), $e->getMessage()); }
$db->pdo()->exec('DELETE FROM wp_jet_cct_actas_de_entrega');

// Firmado: no se edita ni se elimina.
$db->pdo()->exec('ALTER TABLE wp_jet_cct_inventario ADD COLUMN estado_firma TEXT');
$db->pdo()->exec('ALTER TABLE wp_jet_cct_inventario ADD COLUMN id_esignatures TEXT');
$db->update('wp_jet_cct_inventario', ['estado_firma' => 'Firmado'], ['_ID' => 1]);
$_POST = ['payload' => $payload(['cantidad_pisos' => '2']), 'version' => (string) $inv(1)['cct_modified']];
try { $app->update(1, 1); $assert(false, 'Firmado no se edita.'); } catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'ya fue firmado'), $e->getMessage()); }
try { $app->remove(1, 1); $assert(false, 'Firmado no se elimina.'); } catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'no se puede eliminar'), $e->getMessage()); }
// Enviado a firma: al eliminarlo se anula el envío (el enlace de quien firma deja de servir).
$db->update('wp_jet_cct_inventario', ['estado_firma' => 'Enviado'], ['_ID' => 1]);
$db->pdo()->exec('CREATE TABLE wp_scm_delivery_signatures (id INTEGER PRIMARY KEY AUTOINCREMENT, doc TEXT, record_id INTEGER, ticket_id INTEGER, status TEXT, signer_name TEXT, signer_document TEXT, signer_email TEXT, signer_phone TEXT, signer_role TEXT, channels TEXT, payload_json TEXT, payload_hash TEXT, token_nonce TEXT, expires_at INTEGER, otp_json TEXT, delivery_json TEXT, signed_at INTEGER, signed_json TEXT, signed_pdf BLOB, pdf_hash TEXT, pdf_hmac TEXT, voided_at INTEGER, void_note TEXT, voided_by_name TEXT, created_by_id TEXT, created_by_name TEXT, created_at INTEGER, updated_at INTEGER)');
$db->insert('wp_scm_delivery_signatures', ['doc' => 'inventario', 'record_id' => 1, 'ticket_id' => 1, 'status' => 'pendiente', 'payload_json' => '{}', 'payload_hash' => hash('sha256', '{}'), 'token_nonce' => str_repeat('a', 64), 'expires_at' => time() + 3600, 'created_at' => time(), 'updated_at' => time()]);
$tableCache = new ReflectionProperty($inspector, 'tableExistsCache');
$tableCache->setValue($inspector, ['wp_scm_delivery_signatures' => true] + $tableCache->getValue($inspector));
(new ReflectionProperty($app, 'deliverySignatureServiceInstance'))->setValue($app, new \SCM\Modules\DeliverySignature\DeliverySignature($db, 'secreto-qa', 'https://panel.test', static fn(): int => 1, static fn(): string => '%PDF', $inspector));

// Eliminar el principal: pasa a papelera, promueve otro y borra su reporte pendiente.
$removed = $app->remove(1, 1);
$assert($inv(1)['cct_status'] === 'trash' && $contract()['id_inventario'] === '4' && $ticket()['id_inventario'] === '4' && $report(1) === null, 'Eliminación incorrecta.');
$assert(str_contains($removed['message'], 'eliminó su reporte'), $removed['message']);
$assert(str_contains($removed['message'], 'Se anuló su envío a firma') && $db->getVar("SELECT status FROM wp_scm_delivery_signatures WHERE record_id = 1") === 'anulado', 'Eliminar un inventario enviado a firma anula el envío.');
$deletedExported = $app->remove(1, 2);
$assert($report(2) !== null && str_contains($deletedExported['message'], 'se conserva'), 'El exportado se conserva.');
try { $app->remove(1, 1); $assert(false, 'Ya eliminado.'); } catch (DomainException) {}

// Validaciones de entrada.
$bad = static function (array $data, string $needle) use ($payload, $assert): void {
  $input = json_decode($payload($data), true);
  try { InventoryInput::parse($input, ['types' => ['Nuevo', 'Anterior'], 'categories' => ['No amoblado', 'Amoblado']], true); $assert(false, 'Debía fallar: ' . $needle); }
  catch (DomainException $e) { $assert(str_contains($e->getMessage(), $needle), $e->getMessage()); }
};
$bad(['tipo_inventario' => 'Otro'], 'tipo de inventario');
$bad(['registro_fotografico' => 'no-url'], 'registro fotográfico');
// Estado obligatorio: ya no se supone "Bueno"; dice qué elemento y en qué espacio.
try { InventoryInput::parse(json_decode($payload([], ['sala' => ['rows' => [['d' => 'Ventanas', 'c' => '2']]]]), true), ['types' => ['Nuevo', 'Anterior'], 'categories' => ['No amoblado', 'Amoblado']], true); $assert(false, 'Debía exigir el estado'); }
catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'el estado de «Ventanas» en Sala'), $e->getMessage()); }
// "No asignado" vale (inventarios hechos antes de asignar el contrato) y no reemplaza el enlace del contrato.
$parsedNotAssigned = InventoryInput::parse(json_decode($payload(['registro_fotografico' => ' no asignado ']), true), ['types' => ['Nuevo', 'Anterior'], 'categories' => ['No amoblado', 'Amoblado']], true);
$assert($parsedNotAssigned['columns']['registro_fotografico'] === 'No asignado', 'El inventario acepta «No asignado» como registro fotográfico.');
$bad(['tiene_parqueadero' => 'Si'], 'tipo de parqueadero');
$bad(['tiene_delegado' => 'Si'], 'nombre del delegado');
$bad(['servicios' => ['Gas'], 'gas' => ''], 'gas');
$input = json_decode($payload(['cantidad_habitaciones' => '1']), true);
$input['sections']['habitacion_dos'] = ['rows' => [['d' => 'Puerta', 'e' => 'Bueno']]];
$input['sections']['sala']['rows'][0]['o'] = '<b>x</b>';
$parsed = InventoryInput::parse($input, ['types' => ['Nuevo'], 'categories' => ['No amoblado']], true);
$assert($parsed['columns']['habitacion_dos'] === '', 'Una habitación fuera de la cantidad no se guarda.');
$assert(unserialize($parsed['columns']['sala'])['item-0']['observaciones_sala'] === 'x', 'Limpia etiquetas.');
$assert($parsed['columns']['observaciones'] === 'Ninguna', 'Observaciones vacías se guardan como Ninguna.');

// Inventario antiguo → formulario: filas numéricas y cantidad deducida.
$legacy = $app->state(['habitacion_tres' => serialize([0 => ['descripcion_habitacion_tres' => 'Puerta', 'cantidad_habitacion_tres' => '1', 'tipo_de_material_habitacion_tres' => 'Madera', 'estado_habitacion_tres' => 'Bueno', 'observaciones_habitacion_tres' => 'Ninguna']]), 'cantidad_habitaciones' => '1']);
$assert($legacy['data']['cantidad_habitaciones'] === '3' && $legacy['sections']['habitacion_tres']['rows'][0]['m'] === 'Madera', 'Inventario antiguo mal cargado.');

// Sugerencias aprendidas.
$learned = InventorySuggestions::aggregate([
  ['habitacion_principal' => serialize([['descripcion_habitacion_principal' => 'puerta', 'cantidad_habitacion_principal' => '1', 'tipo_de_material_habitacion_principal' => 'Madera']]), 'sala' => serialize([['descripcion_sala' => 'Pisos', 'tipo_de_material_sala' => 'Cerámica', 'cantidad_sala' => 'Todo el inmueble']])],
  ['habitacion_dos' => serialize([['descripcion_habitacion_dos' => 'Puerta', 'cantidad_habitacion_dos' => '1', 'tipo_de_material_habitacion_dos' => 'Madera']]), 'sala' => serialize([['descripcion_sala' => 'Pisos', 'tipo_de_material_sala' => 'Cerámica', 'cantidad_sala' => 'Todo el inmueble']])],
], InventorySchema::sections());
$assert($learned['habitacion']['items'] === ['Puerta'] && $learned['habitacion']['materials']['Puerta'] === ['Madera'], 'Habitaciones comparten sugerencias.');
$assert($learned['sala']['quantities']['Pisos'] === 'Todo el inmueble', 'Cantidad más usada.');
$learnedNotes = InventorySuggestions::aggregate([
  ['sala' => serialize([['descripcion_sala' => 'Puerta', 'observaciones_sala' => 'con tope'], ['descripcion_sala' => 'Pisos', 'observaciones_sala' => 'Ninguna']])],
  ['sala' => serialize([['descripcion_sala' => 'Puerta', 'observaciones_sala' => 'Con tope'], ['descripcion_sala' => 'Pisos', 'observaciones_sala' => 'N/A']])],
  ['sala' => serialize([['descripcion_sala' => 'Puerta', 'observaciones_sala' => 'Rayones leves']])],
], InventorySchema::sections());
$assert($learnedNotes['sala']['observations']['Puerta'] === ['Con tope'], 'Observaciones repetidas por elemento; las de un solo uso no se sugieren.');
$assert(!isset($learnedNotes['sala']['observations']['Pisos']), 'No sugiere "Ninguna" ni "N/A".');
$learnedSimilar = InventorySuggestions::aggregate(array_map(static fn(string $note): array => ['sala' => serialize([['descripcion_sala' => 'Sanitario', 'observaciones_sala' => $note]])],
  ['Funcionando y probado', 'Funcionando y probado', 'Funcionando y probado', 'Funcionando y porbado', 'Funcionando y porbado', 'Con 1 rejilla', 'Con 1 rejilla', 'Con 2 rejillas', 'Con 2 rejillas']), InventorySchema::sections());
$learnedFurniture = InventorySuggestions::aggregate([], InventorySchema::sections(), [
  ['cocina_o_cafeteria_muebles' => serialize([['descripcion_cocina_o_cafeteria_muebles' => "En el mueble de arriba hay:
1 - Nevera M/Mabe de 2 puertas C/dispensador
2 - Ollas grandes con tapa
1 - Licuadora marca Samurai"]])],
  ['cocina_o_cafeteria_muebles' => serialize([['descripcion_cocina_o_cafeteria_muebles' => "1 - Nevera de 2 puertas gris
1 - Olla azul
4 - Juego de 3 vasos"]])],
]);
$assert($learnedFurniture['cocina_o_cafeteria']['furniture'] === ['Nevera', 'Olla'], 'Muebles aprendidos de las listas, sin marca, color ni encabezados: ' . json_encode($learnedFurniture['cocina_o_cafeteria']['furniture']));
$assert($learned['sala']['furniture'] === [], 'Sin inventarios amoblados no hay muebles sugeridos.');
$assert($learnedSimilar['sala']['observations']['Sanitario'] === ['Funcionando y probado', 'Con 1 rejilla', 'Con 2 rejillas'], 'Une variantes con errores pero no cantidades distintas.');

// Borrador: una fila, conflicto entre dispositivos y sin escritura si no cambió.
// Tabla compartida con el panel comercial (scm_form_drafts): la crea igual si no existe.
$store = new InventoryDraftStore($db);
$large = json_encode(['state' => array_fill(0, 2000, ['descripcion' => 'Puerta', 'material' => 'Madera', 'estado' => 'Bueno'])]);
$one = $store->save('77', 1, 0, $large, 0);
$assert($one['status'] === 'saved' && $one['revision'] === 1, 'Primer guardado.');
$assert($store->save('77', 1, 0, $large, 1)['status'] === 'unchanged', 'Sin cambios no escribe.');
$assert($store->save('77', 1, 0, json_encode(['otro' => 1]), 99)['status'] === 'conflict', 'Detecta otro dispositivo.');
$two = $store->save('77', 1, 0, json_encode(['otro' => 2]), 1);
$assert($two['status'] === 'saved' && $two['revision'] === 2, 'Segundo guardado.');
$assert((int) $db->getVar("SELECT COUNT(*) FROM wp_scm_form_drafts WHERE formulario = 'inventario'") === 1, 'Siempre una sola fila de borrador.');
$assert($db->getVar("SELECT clave FROM wp_scm_form_drafts WHERE formulario = 'inventario'") === '1:0' && $db->getVar("SELECT id_empleado FROM wp_scm_form_drafts WHERE formulario = 'inventario'") === '77', 'Clave caso:inventario y id_empleado como en el panel comercial.');
$assert(json_decode((string) $db->getVar("SELECT datos FROM wp_scm_form_drafts WHERE formulario = 'inventario_respaldo'"), true)['revision'] === 1, 'El respaldo conserva la versión anterior.');
$assert($store->get('77', 1, 0)['payload'] === ['otro' => 2], 'Lectura del borrador.');
$assert($store->get('78', 1, 0) === null, 'Cada funcionario ve solo lo suyo.');
$store->delete('77', 1, 0);
$assert($store->get('77', 1, 0) === null && (int) $db->getVar('SELECT COUNT(*) FROM wp_scm_form_drafts') === 0, 'Borrado, con su respaldo.');
// Borrador que quedó en la tabla anterior: se trae una vez a la compartida.
$pdo->exec('CREATE TABLE wp_scm_inventory_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_key TEXT, ticket_id INTEGER, inventory_id INTEGER, revision INTEGER DEFAULT 1, payload_hash TEXT, payload BLOB, backup_payload BLOB, backup_at INTEGER DEFAULT 0, updated_at INTEGER)');
$db->insert('wp_scm_inventory_drafts', ['user_key' => 'viejo', 'ticket_id' => 5, 'inventory_id' => 0, 'revision' => 4, 'payload_hash' => 'h', 'payload' => gzdeflate('{"antes":1}'), 'updated_at' => time()]);
$legacyDraft = $store->get('77', 5, 0, 'viejo');
$assert($legacyDraft['payload'] === ['antes' => 1] && $legacyDraft['revision'] === 4, 'Trae el borrador de la tabla anterior.');
$assert((int) $db->getVar('SELECT COUNT(*) FROM wp_scm_inventory_drafts') === 0 && $store->save('77', 5, 0, '{"antes":2}', 4)['status'] === 'saved', 'Lo quita de la tabla anterior y sigue con su revisión.');
$store->delete('77', 5, 0);
$store->purgeExpired();

// Duplicador: vista previa sin escribir, copia y contrato destino.
$db->insert('wp_jet_cct_contratos_arrendamiento', ['contrato' => '901', 'inmueble' => '500', 'id_inmueble' => '600', 'arrendatario' => 'Nuevo Arrendatario', 'documento_arrendatario' => '123', 'direccion' => 'Destino', 'servicios_publicos' => serialize(['Agua'])]);
$db->insert('wp_jet_cct_tickets', ['id_contrato' => '2', 'estado_administrativo' => 'Nuevo']);
$dupApp = new class($db, $inspector) {
  use \SCM\App\Concerns\HandlesInventoryActions;
  public function __construct(public \SCM\Core\Database $db, private \SCM\Support\SchemaInspector $inspector) {}
  private function inventorySchema(): \SCM\Support\SchemaInspector { return $this->inspector; }
  private function correctiveReviewTicket(int $id): array { return $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=?', [$id]) ?? []; }
  private function correctiveReviewContract(array $t): array { return $this->db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID=?', [(int) $t['id_contrato']]) ?? []; }
  private function correctiveReviewProperty(array $t, array $c): array { return []; }
  private function correctiveReviewFirstText(array $v): string { foreach ($v as $x) { if (trim((string) $x) !== '') return trim((string) $x); } return ''; }
  private function correctiveReviewDigits($v): string { return preg_replace('/\D/', '', (string) $v) ?? ''; }
  private function ticketCompletionActor(): array { return ['name' => 'Funcionario', 'email' => 'f@example.invalid', 'phone' => '300', 'employee_id' => '89']; }
  private function verifyCsrf(): void {}
  private function canAccessDashboardTab(string $tab): bool { return true; }
  private function jsonOk(array $data): never { throw new JsonDone($data); }
  private function jsonFail(string $message): never { throw new DomainException($message); }
  public static function inventoryPublicUrl(int $id): string { return 'inventario.php?numero=' . $id; }
  public function duplicate(): array { try { $this->ajax_handler_inventory_duplicate(); } catch (JsonDone $done) { return $done->data; } throw new RuntimeException('Sin respuesta.'); }
};
$before = (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inventario');
$_POST = ['inventario_id' => '4', 'ticket_pk' => '2', 'operation' => 'preview'];
$preview = $dupApp->duplicate();
$assert(str_contains($preview['html'], 'Nuevo Arrendatario') && str_contains($preview['html'], 'principal') && (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_inventario') === $before, 'La vista previa no escribe.');
$_POST['operation'] = 'execute';
$copied = $dupApp->duplicate();
$new = $inv((int) $copied['id']);
$assert($new['arrendatario'] === 'Nuevo Arrendatario' && $new['cedula_arrendatario'] === '123' && $new['direccion'] === 'Destino' && $new['id_contrato'] === '2' && $new['id_ticket'] === '2' && $new['tipo_inventario'] === 'Nuevo' && $new['se_envio'] === 'Si', 'Datos del contrato destino.');
$assert($new['sala'] === $inv(4)['sala'] && $new['cct_author_id'] === '89' && ($new['id_reporte_administrativo'] ?? '') === '', 'Copia los elementos, con el autor real y sin reporte.');
$targetTicket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=2');
$assert($targetTicket['id_inventario'] === (string) $copied['id'] && $targetTicket['estado_administrativo'] === 'En ejecucion', 'Vincula el caso con el estado vigente.');
$second = $dupApp->duplicate();
$assert(str_contains($second['message'], 'adicional') && $db->getRow('SELECT id_inventario FROM wp_jet_cct_contratos_arrendamiento WHERE _ID=2')['id_inventario'] === (string) $copied['id'], 'Una segunda copia no reemplaza al principal.');

// Recibo: inventario Anterior solo si el contrato no tiene; sin cobro, sin anexos y sin cambiar el estado del caso.
$db->insert('wp_jet_cct_contratos_arrendamiento', ['contrato' => '902', 'inmueble' => '88', 'id_inmueble' => '700', 'arrendatario' => 'Saliente']);
$db->insert('wp_jet_cct_tickets', ['tema_ayuda' => 'Recibo de inmuebles', 'id_contrato' => '3', 'id_inmueble' => '700', 'estado_administrativo' => 'Nuevo']);
$db->insert('wp_jet_cct_tickets', ['tema_ayuda' => 'Recibo de inmueble', 'id_contrato' => '1', 'estado_administrativo' => 'Nuevo']);
$receiptApp = new class($db, $inspector) {
  use \SCM\App\Concerns\HandlesInventoryActions;
  use \SCM\App\Concerns\HandlesDeliverySignatures;
  public array $meta = [];
  public function __construct(public \SCM\Core\Database $db, private \SCM\Support\SchemaInspector $inspector) {}
  private function inventorySchema(): \SCM\Support\SchemaInspector { return $this->inspector; }
  private function correctiveReviewTicket(int $id): array { return $this->db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=?', [$id]) ?? []; }
  private function correctiveReviewContract(array $t): array { return $this->db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID=?', [(int) $t['id_contrato']]) ?? []; }
  private function correctiveReviewProperty(array $t, array $c): array { return []; }
  private function correctiveReviewValidateContext(array $t, array $c, array $p): void {}
  private function correctiveReviewFirstText(array $v): string { foreach ($v as $x) { if (trim((string) $x) !== '') return trim((string) $x); } return ''; }
  private function correctiveReviewDigits($v): string { return preg_replace('/\D/', '', (string) $v) ?? ''; }
  private function correctiveReviewSplitIds(string $r): array { return array_values(array_filter(array_map('trim', explode(',', $r)))); }
  private function ticketCompletionActor(): array { return ['name' => 'Funcionario', 'email' => 'f@example.invalid', 'phone' => '300', 'employee_id' => '89']; }
  private function preventiveReviewBranch(array $t, array $c): array { return []; }
  private function deliveryReviewSetPostMeta(int $id, string $key, $value): void { $this->meta[$id][$key] = $value; }
  private function format_cop_currency($v): string { return '$' . $v; }
  public function create(int $ticket): array { return $this->inventoryCreate($ticket); }
  public function update(int $ticket, int $id): array { return $this->inventoryUpdate($ticket, $id); }
  public function guard(int $ticket, string $operation, int $id = 0): void { $this->inventoryGuardReceipt($this->inventoryContext($ticket), $operation, $id); }
};
$reportsBefore = (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_administrativos');
$historyBefore = (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket');
$receiptApp->guard(3, 'new');
$_POST = ['payload' => $payload(['contrato' => '902', 'inmueble' => '88'])];
$receipt = $receiptApp->create(3);
$r = $inv((int) $receipt['review_id']);
$receiptTicket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID=3');
$assert($r['tipo_inventario'] === 'Anterior' && $r['incluir_anexos'] === 'No' && $r['se_envio'] === 'No' && ($r['id_reporte_administrativo'] ?? '') === '', 'El de recibo es Anterior, fuera de anexos y sin reporte.');
$assert((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_administrativos') === $reportsBefore && !str_contains($receipt['message'], 'Reporte'), 'El de recibo no cobra.');
$assert($db->getRow('SELECT id_inventario FROM wp_jet_cct_contratos_arrendamiento WHERE _ID=3')['id_inventario'] === $receipt['review_id'] && $receiptTicket['id_inventario'] === $receipt['review_id'], 'Queda vinculado al contrato y al caso.');
$assert($receiptTicket['estado_administrativo'] === 'Nuevo', 'No cambia el estado administrativo del recibo.');
$assert((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket') === $historyBefore + 1, 'Deja trazabilidad en el caso.');
try { $receiptApp->guard(3, 'create'); $assert(false, 'Solo uno por contrato en recibo.'); } catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'ya tiene inventario'), $e->getMessage()); }
$receiptApp->guard(3, 'edit', (int) $receipt['review_id']);
$_POST = ['payload' => $payload(['contrato' => '902', 'inmueble' => '88']), 'version' => $r['cct_modified']];
$receiptApp->update(3, (int) $receipt['review_id']);
$assert($inv((int) $receipt['review_id'])['tipo_inventario'] === 'Anterior', 'Al editar sigue siendo Anterior.');
try { $receiptApp->guard(4, 'new'); $assert(false, 'Contrato con inventario: no se crea desde recibo.'); } catch (DomainException) {}
try { $receiptApp->guard(4, 'edit', 4); $assert(false, 'El de la entrega no se edita desde recibo.'); } catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'caso de entrega'), $e->getMessage()); }
$receiptApp->guard(1, 'new');

// Dictado: lo que devuelve la IA se limpia y se ajusta al catálogo.
$voiceRows = \SCM\Modules\Inventory\InventoryVoiceAssistant::parseRows("<think>pensando [1]</think>```json\n[{\"d\":\"griferia\",\"c\":2,\"m\":\"Cromo\",\"e\":\"REGULAR\",\"o\":\"\"},{\"d\":\"\"},{\"d\":\"<b>Mesón</b>\",\"e\":\"Excelente\",\"o\":\"Rayón\"}]\n```", ['Griferia', 'Puerta'], false);
$assert(count($voiceRows) === 2 && $voiceRows[0] === ['d' => 'Griferia', 'c' => '2', 'm' => 'Cromo', 'e' => 'Regular', 'o' => 'Ninguna'], 'Normaliza la fila: ' . json_encode($voiceRows, JSON_UNESCAPED_UNICODE));
$assert($voiceRows[1]['d'] === 'Mesón' && $voiceRows[1]['e'] === 'Bueno' && $voiceRows[1]['o'] === 'Rayón', 'Limpia etiquetas y estados desconocidos.');
$assert(\SCM\Modules\Inventory\InventoryVoiceAssistant::parseRows('[{"d":"Sofá","m":"Cuero"}]', [], true)[0]['m'] === '', 'Muebles sin material.');
try { \SCM\Modules\Inventory\InventoryVoiceAssistant::parseRows('no es json', [], false); $assert(false, 'Debe rechazar texto sin filas.'); } catch (DomainException) {}

// Pisos, tipos y eléctricos copiados desde las secciones.
$input = json_decode($payload(['tipo_de_inmueble' => 'Casa', 'cantidad_pisos' => '2', 'cantidad_habitaciones' => '2', 'tipos' => ['habitacion_principal' => 'Principal', 'habitacion_dos' => 'Inventado']], [
  'sala' => ['rows' => [['d' => 'Tomas', 'c' => '4', 'p' => '2', 'e' => 'Bueno'], ['d' => 'Pisos', 'c' => 'Todo el inmueble', 'p' => '9', 'e' => 'Bueno']]],
  'habitacion_dos' => ['floor' => '2', 'rows' => [['d' => 'Interruptores', 'c' => '1', 'e' => 'Bueno']]],
  'elementos_electricos' => ['rows' => [['d' => 'Contador luz', 'c' => '1', 'e' => 'Bueno'], ['d' => 'Copia vieja', 'c' => '1', 'src' => 'sala', 'e' => 'Bueno']]],
]), true);
$parsed = InventoryInput::parse($input, ['types' => ['Nuevo'], 'categories' => ['No amoblado'], 'electrical' => ['Tomas', 'Interruptores', 'Contador luz']], true);
$electric = InventorySchema::rowsFromStored($parsed['columns']['elementos_electricos'], 'electricos');
$assert(array_column($electric, 'd') === ['Contador luz', 'Copia vieja', 'Tomas (Sala, comedor y hall)', 'Interruptores (Habitación 2 · Secundaria · Piso 2)'], 'Eléctricos: ' . json_encode(array_column($electric, 'd'), JSON_UNESCAPED_UNICODE));
$assert($electric[1]['src'] === '' && $electric[2]['src'] === 'sala' && $electric[2]['c'] === '4', 'Solo las copias quedan marcadas con su origen.');
$sala = InventorySchema::rowsFromStored($parsed['columns']['sala'], 'sala');
$assert($sala[0]['p'] === '2' && $sala[1]['p'] === '2', 'El piso de cada fila queda dentro de la cantidad de pisos.');
$assert($parsed['columns']['piso_habitacion_dos'] === '2' && json_decode($parsed['columns']['tipos_espacios'], true) === ['habitacion_principal' => 'Principal', 'habitacion_dos' => 'Secundaria', 'bano_principal' => 'Principal'], 'Tipos y pisos: ' . $parsed['columns']['tipos_espacios']);
$reloaded = $app->state($parsed['columns'] + ['cantidad_pisos' => '2']);
$assert(array_column($reloaded['sections']['elementos_electricos']['rows'], 'd') === ['Contador luz', 'Copia vieja'], 'Al editar, las copias se recalculan y no se duplican.');
$assert($reloaded['data']['habitacion_pisos'] === [1, 1] && $reloaded['data']['tipos']['habitacion_dos'] === 'Secundaria', 'Habitaciones por piso al editar.');
$single = InventoryInput::parse(json_decode($payload(['tipo_de_inmueble' => 'Local', 'cantidad_habitaciones' => '3'], ['habitacion_principal' => ['rows' => [['d' => 'Puerta', 'e' => 'Bueno']]], 'sala' => ['rows' => [['d' => 'Pisos', 'p' => '3', 'e' => 'Bueno']]]]), true), ['types' => ['Nuevo'], 'categories' => ['No amoblado']], true);
$assert($single['columns']['cantidad_habitaciones'] === '' && $single['columns']['habitacion_principal'] === '', 'Un local no guarda habitaciones.');
$assert(InventorySchema::rowsFromStored($single['columns']['sala'], 'sala')[0]['p'] === '', 'Con un piso las filas no llevan piso.');

// Cobro doble: amoblado, 2 pisos o más o más de 3 habitaciones; con varias condiciones, una sola vez.
$billingConfig = ['salario' => '1300000', 'dias_trabajo' => '30', 'porcentaje_smlmv_entre_rec' => '1.31', 'valor_transporte' => '4000'];
$base = InventoryBilling::fee($billingConfig);
$assert(InventoryBilling::amounts($billingConfig, 'No amoblado', 1, false, 3)['servicio'] === $base, '3 habitaciones: normal.');
$assert(InventoryBilling::amounts($billingConfig, 'No amoblado', 1, false, 4)['servicio'] === $base * 2, '4 habitaciones: doble.');
$assert(InventoryBilling::amounts($billingConfig, 'Amoblado', 2, true, 6)['total'] === $base * 2 + 8000, 'Amoblado, 2 pisos y 6 habitaciones: doble una sola vez, más transporte.');

// Listado de Proceso de entrega.
$list = new class($db, $inspector) {
  use \SCM\App\Concerns\HandlesInventoryActions;
  public array $out = [];
  public function __construct(public \SCM\Core\Database $db, private \SCM\Support\SchemaInspector $inspector) {}
  private function inventorySchema(): \SCM\Support\SchemaInspector { return $this->inspector; }
  private function verifyCsrf(): void {}
  private function canAccessDashboardTab(string $tab): bool { return $tab !== 'revisiones_ocupacion'; }
  private function canUseDashboardAction(string $action): bool { return true; }
  private function jsonOk(array $data): void { $this->out = $data; }
  private function jsonFail(string $message): never { throw new DomainException($message); }
  public static function inventoryPublicUrl(int $id): string { return 'inventario.php?numero=' . $id; }
  public static function signedInventoryPublicUrl(int $id): string { return 'inventario.php?numero=' . $id . '&expires=1&sig=firma'; }
  public static function signedDeliveryReviewPublicUrl(int $id): string { return 'revision-entrega.php?numero=' . $id . '&expires=1&sig=firma'; }
  public static function deliveryReviewPublicUrl(int $id): string { return 'revision-entrega.php?numero=' . $id; }
};
$_POST = ['kind' => 'inventarios', 'tipo' => 'Nuevo', 'q' => 'Calle', 'page' => '1'];
$list->ajax_handler_delivery_process_list();
$assert($list->out['total'] === 1 && str_contains($list->out['html'], 'inventario.php?numero=') && str_contains($list->out['html'], 'data-delivery-process-edit'), 'Listado de inventarios: ' . json_encode($list->out['total']));
$_POST = ['kind' => 'inventarios', 'contrato' => '#nada', 'page' => '1'];
$list->ajax_handler_delivery_process_list();
$assert($list->out['total'] === 0 && str_contains($list->out['html'], 'No hay registros'), 'Filtro por contrato sin resultados.');
$withContract = (int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_inventario WHERE contrato = '900' AND COALESCE(cct_status, 'publish') = 'publish'");
$_POST = ['kind' => 'inventarios', 'contrato' => '#900', 'inmueble' => '77', 'per_page' => '50', 'page' => '1'];
$list->ajax_handler_delivery_process_list();
$assert($withContract > 0 && $list->out['total'] === $withContract && str_contains($list->out['html'], 'data-edit-kind="inventario"') && str_contains($list->out['html'], '>SIMI ') && str_contains($list->out['html'], 'data-scm-copy-link="inventario.php?numero=') && str_contains($list->out['html'], 'sig=firma'), 'Filtro por contrato e inmueble SIMI: ' . json_encode([$withContract, $list->out['total']]));
$_POST = ['kind' => 'revisiones'];
try { $list->ajax_handler_delivery_process_list(); $assert(false, 'Debe validar el permiso de la pestaña.'); } catch (DomainException) {}
$assert(str_contains(\SCM\Modules\Inventory\DeliveryProcessView::shell('inventarios', 'x'), 'data-delivery-process="inventarios"'), 'Contenedor del listado.');
$shell = \SCM\Modules\Inventory\DeliveryProcessView::shell('revisiones', 'x');
$assert(str_contains($shell, 'name="contrato"') && str_contains($shell, 'name="inmueble"') && str_contains($shell, 'name="propietario"') && str_contains($shell, 'name="arrendatario"') && !str_contains($shell, 'name="tipo"'), 'Filtros del listado de revisiones.');
$actsShell = \SCM\Modules\Inventory\DeliveryProcessView::shell('actas', 'x');
$assert(str_contains($actsShell, 'data-delivery-process="actas"') && str_contains($actsShell, 'Actas de entrega') && str_contains($actsShell, 'name="firma"') && !str_contains($actsShell, 'name="tipo"'), 'Contenedor y filtros del listado de actas de entrega.');
$actsHtml = \SCM\Modules\Inventory\DeliveryProcessView::acts([
  ['_ID' => 440, 'id_ticket' => '11743', 'contrato' => '872', 'inmueble' => '10311', 'propietario' => 'Dueña', 'arrendatario' => 'Inquilino', 'fecha_entrega' => '1795842000', 'estado_firma' => 'Firmado', 'firmante_nombre' => 'LINEY MENDOZA'],
  ['_ID' => 441, 'id_ticket' => '11744', 'contrato' => '873', 'fecha_entrega' => '', 'estado_firma' => ''],
], ['manage' => true], 1, 1, 2, static fn(int $id): string => 'acta-entrega.php?numero=' . $id, static fn(int $id): string => 'acta-entrega.php?numero=' . $id . '&sig=firma');
$assert(str_contains($actsHtml, 'acta-entrega.php?numero=440') && str_contains($actsHtml, 'data-edit-kind="acta"') && str_contains($actsHtml, 'Gestionar') && str_contains($actsHtml, 'Firma: Firmado') && str_contains($actsHtml, 'LINEY MENDOZA') && str_contains($actsHtml, '28 de noviembre de 2026') && str_contains($actsHtml, 'Firma: No enviado') && str_contains($actsHtml, 'Sin fecha de entrega'), 'Listado de actas: entrega, firma y Gestionar.');
$reviewHtml = \SCM\Modules\Inventory\DeliveryProcessView::reviews([['_ID' => 9, 'id_ticket' => '5', 'contrato' => 'No asignado', 'c_contrato' => '853', 'inmueble' => '10', 'destinatario' => 'Dueño', 'c_arrendatario' => 'Inquilino', 'tip_inm' => 'Casa']], ['manage' => true], 1, 1, 1, static fn(int $id): string => 'r.php?numero=' . $id);
$assert(str_contains($reviewHtml, 'data-edit-kind="entrega"') && str_contains($reviewHtml, 'Contrato #853') && str_contains($reviewHtml, 'Inquilino') && !str_contains($reviewHtml, 'No asignado'), 'Revisiones: editar, contrato e inquilino del contrato.');
$assert(!str_contains(\SCM\Modules\Inventory\DeliveryProcessView::reviews([['_ID' => 9, 'id_ticket' => '5']], ['manage' => false], 1, 1, 1, static fn(int $id): string => ''), 'data-delivery-process-edit'), 'Sin permiso no se muestra Editar.');

// Anexos: el inventario adicional va con enlace firmado, después del principal.
$annexes = \SCM\Modules\LeaseContracts\LeaseAnnexesDocument::annexes(['id_inventario' => '4', '_inventarios_adicionales' => [7]], 'propietario', 0);
$labels = array_column($annexes, 'label');
$position = array_search('Inventario del inmueble 2', $labels, true);
$assert($position !== false && $labels[$position - 1] === 'Inventario del inmueble', 'Orden de los anexos: ' . implode(', ', $labels));
$assert(str_contains($annexes[$position]['url'], 'inventario.php?numero=7&expires=') && str_contains($annexes[$position]['url'], '&sig='), 'El adicional va firmado.');

$assert(array_values(array_unique($app->notified)) === ["inventario_creado"], "Solo avisa al registrar (editar y eliminar quedan en el historial): " . json_encode($app->notified));
// «+ Otros» del inventario: al guardar, lo nuevo que sigue en el inventario se agrega al glosario del espacio, bien escrito.
$salaGlossary = (int) InventorySchema::sections()['sala']['glossary'];
$db->pdo()->exec('CREATE TABLE IF NOT EXISTS wp_jet_post_types (id INTEGER PRIMARY KEY, slug TEXT, status TEXT, labels TEXT, args TEXT, meta_fields TEXT)');
$db->pdo()->prepare("INSERT OR REPLACE INTO wp_jet_post_types (id, status, meta_fields) VALUES (?, 'glossary', ?)")->execute([$salaGlossary, serialize([['value' => 'Puertas', 'label' => 'Puertas', 'is_checked' => false]])]);
$_POST = ['payload' => json_encode(['sections' => ['sala' => ['rows' => [['d' => 'Lampara de techo'], ['d' => 'Puertas']]]], 'nuevos' => ['sala' => ['lamPARA de TECHO', 'Quitada antes de guardar'], 'no_existe' => ['X']]])];
(new ReflectionMethod($app, 'inventoryLearnOptions'))->invoke($app);
$salaItems = array_column(unserialize((string) $db->getVar('SELECT meta_fields FROM wp_jet_post_types WHERE id = ?', [$salaGlossary])), 'value');
$assert($salaItems === ['Puertas', 'Lampara de techo'], 'Glosario del espacio con lo escrito en Otros que sigue en el inventario, bien escrito: ' . json_encode($salaItems));

// Copiar un inventario anterior del mismo inmueble (por id_inmueble o, sin él, por el código SIMI), también los viejos.
$oldWeb = $db->insert('wp_jet_cct_inventario', ['cct_status' => 'publish', 'cct_created' => '2023-09-16 10:00:00', 'id_inmueble' => '500', 'inmueble' => '77', 'contrato' => '408', 'tipo_inventario' => 'Nuevo', 'categoria_inventario' => 'Amoblado', 'tipo_de_inmueble' => 'Apartamento', 'cantidad_pisos' => '2', 'cantidad_habitaciones' => '2', 'tiene_parqueadero' => 'Si', 'tipo_parqueadero' => 'Comunal', 'inmueble_lin' => serialize([0 => ['norte_inmueble' => 'Calle 5']]), 'habitacion_tres' => serialize([0 => ['descripcion_habitacion_tres' => 'Puerta', 'cantidad_habitacion_tres' => '1', 'tipo_de_material_habitacion_tres' => 'Madera', 'estado_habitacion_tres' => 'Bueno', 'observaciones_habitacion_tres' => 'Ninguna']])]) ? (int) $db->lastInsertId() : 0;
$oldSimi = $db->insert('wp_jet_cct_inventario', ['cct_status' => 'publish', 'cct_created' => '2024-01-10 10:00:00', 'id_inmueble' => '', 'inmueble' => '77', 'contrato' => 'No asignado', 'tipo_inventario' => 'Anterior']) ? (int) $db->lastInsertId() : 0;
$other = $db->insert('wp_jet_cct_inventario', ['cct_status' => 'publish', 'id_inmueble' => '999', 'inmueble' => '12']) ? (int) $db->lastInsertId() : 0;
$previousOptions = (new ReflectionMethod($app, 'inventoryPreviousOptions'))->invoke($app, (new ReflectionMethod($app, 'inventoryContext'))->invoke($app, 1));
$assert(isset($previousOptions[$oldWeb], $previousOptions[$oldSimi]) && !isset($previousOptions[$other]) && str_contains($previousOptions[$oldWeb], '16/09/2023 · Nuevo · Amoblado · contrato #408') && !str_contains($previousOptions[$oldSimi], 'contrato'), 'Lista los anteriores del inmueble (código web o SIMI), no los de otro: ' . json_encode($previousOptions));
$copied = (new ReflectionMethod($app, 'inventoryPreviousState'))->invoke($app, 1, $oldWeb);
$assert($copied['data']['tipo_de_inmueble'] === 'Apartamento' && $copied['data']['categoria_inventario'] === 'Amoblado' && $copied['data']['cantidad_pisos'] === '2' && $copied['data']['cantidad_habitaciones'] === '3' && $copied['data']['tipo_parqueadero'] === 'Comunal' && $copied['sections']['habitacion_tres']['rows'][0]['m'] === 'Madera' && $copied['boundaries']['inmueble_lin'][0]['norte'] === 'Calle 5' && !isset($copied['data']['arrendatario']), 'Copia el inventario completo sin las partes del contrato anterior: ' . json_encode($copied['data']));
try {
  (new ReflectionMethod($app, 'inventoryPreviousState'))->invoke($app, 1, $other);
  $assert(false, 'No copia el inventario de otro inmueble.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'no se puede usar'), $error->getMessage());
}
echo "Inventory flow checks passed: fee, principal, second property, report cap, Anterior, edit, exported report, delete, validation, legacy, suggestions, drafts, notifications, copy previous.\n";
