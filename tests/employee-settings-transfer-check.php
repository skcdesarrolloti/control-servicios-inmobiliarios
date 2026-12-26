<?php

declare(strict_types=1);

// Copiar ajustes entre funcionarios: qué se lista, copiar, reemplazar y sus límites. SQLite en memoria: no toca la base real.
require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');
require_once dirname(__DIR__) . '/src/Core/Helpers.php';

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Support\EmployeeSettingsTransfer;

$assert = static function (bool $condition, string $message): void {
  if (!$condition) { fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL); exit(1); }
  echo 'PASS: ' . $message . PHP_EOL;
};
$fails = static function (callable $run): string {
  try { $run(); } catch (\InvalidArgumentException $error) { return $error->getMessage(); }
  return '';
};

// SQLite no tiene DESCRIBE ni information_schema: se traducen para SchemaInspector.
$pdo = new class('sqlite::memory:') extends PDO {
  public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
  {
    $statement = $this->prepare($query);
    $statement->execute();
    return $statement;
  }

  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    if (preg_match('/^DESCRIBE `([^`]+)`/', $query, $m)) $query = "SELECT name FROM pragma_table_info('{$m[1]}')";
    return parent::prepare($query, $options);
  }
};
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'fixture');
$pdo->exec("ATTACH ':memory:' AS information_schema");
$pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
foreach (['wp_jet_cct_funcionarios', 'wp_jet_cct_cargos', 'categorias_calendario'] as $table) $pdo->exec("INSERT INTO information_schema.TABLES VALUES ('fixture', '{$table}')");
$pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY, funcion TEXT, valor TEXT, departamento TEXT, cct_status TEXT, cct_author_id INTEGER, cct_created TEXT, cct_modified TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, id_cargo TEXT, activo TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_cargos (_ID INTEGER PRIMARY KEY, nombre_cargo TEXT)');
$pdo->exec('CREATE TABLE categorias_calendario (id INTEGER PRIMARY KEY, nombre TEXT, color TEXT, descripcion TEXT, roles_notificar TEXT)');
$db = new Database($pdo);
$db->insert('wp_jet_cct_cargos', ['_ID' => 3, 'nombre_cargo' => 'Asistente']);
$db->insert('wp_jet_cct_cargos', ['_ID' => 40, 'nombre_cargo' => 'Externo']);
// El _ID y el id_empleado son distintos a propósito: cada ajuste guarda uno u otro.
foreach ([[10, '501', 'Ana', '3', 'No'], [20, '502', 'Beto', '3', 'Si'], [30, '503', 'Carla', '40', 'Si'], [40, '504', 'Sin ajustes', '3', 'No'], [50, '10', 'Diego', '3', 'Si']] as [$id, $employee, $name, $cargo, $active]) {
  $db->insert('wp_jet_cct_funcionarios', ['_ID' => $id, 'id_empleado' => $employee, 'nombre' => $name, 'correo' => $name . '@example.test', 'celular' => $id === 30 ? '' : '300', 'id_cargo' => $cargo, 'activo' => $active]);
}
$db->insert('categorias_calendario', ['id' => 1, 'nombre' => 'Citas', 'roles_notificar' => '501,503']);
$db->insert('categorias_calendario', ['id' => 2, 'nombre' => 'Otra', 'roles_notificar' => '503']);

$settings = new Settings($db);
$reset = static function () use ($settings, $db): void {
  $settings->set('internal_admin_notifications', ['gestion_cobro' => ['10', '50'], 'nuevo_caso_panel' => ['10'], 'entrega_documento_firmado' => ['10'], 'fuera_del_catalogo' => ['10']]);
  $settings->set('scm_public_pqrs_notif_responsable', ['501', '10']);
  $settings->set('scm_public_pqrs_corresponsables', ['Contable y tributaria' => ['default' => ['501', '502'], 'propietario' => ['503', '501']], 'Lista simple' => ['501']]);
  $settings->set('contract_receipt_automation', ['enabled' => true, 'contract_id' => 525, 'employee_id' => '501', 'coordinator_id' => '503']);
  $settings->set('ajeno', ['se' => 'conserva']);
  $db->update('categorias_calendario', ['roles_notificar' => '501,503'], ['id' => 1]);
};
$reset();
$catalog = ['x' => ['label' => 'Grupo', 'items' => ['gestion_cobro' => ['label' => 'Cobro'], 'nuevo_caso_panel' => ['label' => 'Caso nuevo'], 'inventario_firmado' => ['label' => 'Inventario']]]];
$service = new EmployeeSettingsTransfer($db, $settings, $catalog, true);
$actor = ['id' => '502', 'nombre' => 'Quien copia'];
$state = static fn(array $plan): array => array_column($plan['items'], 'estado', 'clave');
$roles = static fn(int $id): string => (string) $db->getVar('SELECT roles_notificar FROM categorias_calendario WHERE id = ?', [$id]);

$people = array_column($service->people(), null, 'nombre');
$assert($people['Ana']['ajustes'] === 9 && $people['Ana']['activo'] === false && !isset($people['Sin ajustes']), 'un inactivo sale solo si todavía tiene ajustes');
$assert($people['Diego']['ajustes'] === 2, 'el _ID de uno no se confunde con el id_empleado de otro');

$copy = $state($service->preview('10', '20', 'copiar'));
$assert($copy['aviso:gestion_cobro'] === 'disponible' && $copy['aviso:inventario_firmado'] === 'disponible' && $copy['tema:default|Contable y tributaria'] === 'ya' && $copy['recibo:employee_id'] === 'no_aplica', 'al copiar se ve lo disponible, lo que ya tiene y lo que admite una sola persona');
$external = $service->preview('10', '30', 'copiar');
$assert($state($external)['aviso:gestion_cobro'] === 'no_aplica' && $state($external)['aviso:nuevo_caso_panel'] === 'disponible' && count($external['advertencias']) === 2, 'un cargo que no es operativo solo recibe los avisos que aceptan a cualquiera, y se advierte el cargo y el celular');

$result = $service->apply('10', '20', 'copiar', array_keys($copy), $actor, 1000);
$assert($result['aplicados'] === 7 && $settings->get('internal_admin_notifications')['gestion_cobro'] === ['10', '50', '20'], 'copiar agrega al nuevo y conserva al anterior');
$assert($settings->get('internal_admin_notifications')['inventario_firmado'] === ['10', '20'] && $settings->get('internal_admin_notifications')['entrega_documento_firmado'] === ['10'] && $settings->get('internal_admin_notifications')['fuera_del_catalogo'] === ['10'], 'un evento heredado queda escrito y lo que está fuera del catálogo no cambia');
$assert($settings->get('scm_public_pqrs_corresponsables') === ['Contable y tributaria' => ['default' => ['501', '502'], 'propietario' => ['503', '501', '502']], 'Lista simple' => ['501', '502']] && $roles(1) === '501,503,502' && $roles(2) === '503', 'Guardian y calendario usan el id_empleado');
$assert($settings->get('contract_receipt_automation')['employee_id'] === '501' && $settings->get('ajeno') === ['se' => 'conserva'], 'copiar no cambia al responsable único ni otros ajustes');
$assert($fails(static fn() => $service->apply('10', '20', 'copiar', array_keys($copy), $actor, 1001)) !== '' && count($service->history()) === 1, 'repetir la copia no guarda nada');

$reset();
$service->apply('10', '20', 'reemplazar', ['aviso:gestion_cobro', 'tema:default|Contable y tributaria', 'tema:propietario|Contable y tributaria', 'recibo:employee_id', 'calendario:1', 'calendario:2', 'inventado:x'], $actor, 2000);
$assert($settings->get('internal_admin_notifications')['gestion_cobro'] === ['20', '50'] && $settings->get('internal_admin_notifications')['nuevo_caso_panel'] === ['10'], 'reemplazar conserva el puesto y solo toca lo elegido');
$assert($settings->get('scm_public_pqrs_corresponsables')['Contable y tributaria'] === ['default' => ['502'], 'propietario' => ['503', '502']], 'si el nuevo ya estaba, hereda el primer puesto sin repetirse');
$assert($settings->get('contract_receipt_automation') === ['enabled' => true, 'contract_id' => 525, 'employee_id' => '502', 'coordinator_id' => '503'] && $roles(1) === '502,503' && $roles(2) === '503', 'reemplaza al responsable del recibo y no toca categorías donde no estaba');
$last = $service->history()[0];
$assert($last['modo'] === 'reemplazar' && $last['por'] === 'Quien copia' && $last['origen'] === 'Ana' && $last['destino'] === 'Beto' && count($last['ajustes']) === 5, 'queda registro de quién, cuándo y qué');

$assert($fails(static fn() => $service->preview('20', '10', 'copiar')) !== '' && $fails(static fn() => $service->preview('20', '20', 'copiar')) !== '' && $fails(static fn() => $service->preview('10', '20', 'otro')) !== '' && $fails(static fn() => $service->apply('10', '20', 'copiar', [], $actor, 1)) !== '', 'rechaza destino inactivo, la misma persona, un modo desconocido y no elegir nada');
$limited = new EmployeeSettingsTransfer($db, $settings, $catalog, false);
$assert(!array_filter(array_keys($state($limited->preview('30', '20', 'copiar'))), static fn(string $key): bool => str_starts_with($key, 'calendario:')), 'sin permiso del calendario no se listan sus categorías');

$reset();
$pdo->exec("CREATE TRIGGER falla BEFORE UPDATE ON wp_jet_cct_confi_sistema WHEN NEW.valor LIKE '%employee_settings_transfer_history%' AND NEW.valor LIKE '%\"fecha\":3000%' BEGIN SELECT RAISE(ABORT, 'falla'); END");
$before = json_encode($settings->all());
try { $service->apply('10', '20', 'reemplazar', ['aviso:gestion_cobro', 'calendario:1'], $actor, 3000); $failed = false; } catch (\PDOException | \RuntimeException $error) { $failed = true; }
$assert($failed && json_encode($settings->all()) === $before && $roles(1) === '501,503', 'si algo falla no queda nada a medias');
