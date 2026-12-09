<?php

declare(strict_types=1);

// Borradores del panel en la tabla compartida scm_form_drafts (la del panel comercial): formulario por prefijo de la
// clave local, un dueño por id_empleado, sin pisar filas del panel comercial y limpieza solo de lo propio.
require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');

use SCM\Support\FormDraftStore;

$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
  if (!$ok) {
    fwrite(STDERR, "FAIL: {$label}\n");
    exit(1);
  }
  $checks++;
};

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = new \SCM\Core\Database($pdo);
$store = new FormDraftStore($db);

$assert(FormDraftStore::locate('scm:revision-entrega-draft:7:10841:create:new') === ['revision_entrega', '7:10841:create:new'], 'Revisión antes de la ocupación.');
$assert(FormDraftStore::locate('acta:7:10841:cotizacion:570:new')[0] === 'acta', 'Actas.');
$assert(FormDraftStore::locate('scm:maintenance_quote_draft:7:10841:new')[0] === 'cotizacion_mantenimiento', 'Cotización de mantenimiento.');
$assert(FormDraftStore::locate('scm:revision-correctiva-draft:1')[0] === 'revision_correctiva' && FormDraftStore::locate('scm:revision-preventiva-draft:1')[0] === 'revision_preventiva', 'Correctiva y preventiva.');
[$form, $key] = FormDraftStore::locate('scm:borrador:hoja cierre/12?x=ñ');
$assert($form === 'hoja_cierre' && preg_match('/^h:[a-f0-9]{64}$/', $key) === 1, 'Una clave con caracteres libres se resume.');
$assert(FormDraftStore::locate('crear-caso:' . str_repeat('a', 64))[0] === 'crear_caso', 'Crear caso.');
foreach (['inmueble:1', 'otro:1', ''] as $bad) {
  try {
    FormDraftStore::locate($bad);
    $assert(false, 'Rechaza formularios ajenos: ' . $bad);
  } catch (\DomainException) {
    $checks++;
  }
}

// Fila del panel comercial en la misma tabla: no se toca.
FormDraftStore::install($db);
$db->insert('wp_scm_form_drafts', ['formulario' => 'inmueble', 'clave' => '10841', 'id_empleado' => '77', 'datos' => '{"a":1}', 'updated_at' => '2020-01-01 00:00:00']);

$local = 'scm:revision-entrega-draft:7:10841:create:new';
$store->save($local, '77', ['savedAt' => 1, 'outside' => [['name' => 'piso', 'value' => '2']]]);
$store->save($local, '77', ['savedAt' => 2, 'outside' => [['name' => 'piso', 'value' => '3']]]);
$assert((int) $db->getVar("SELECT COUNT(*) FROM wp_scm_form_drafts WHERE formulario = 'revision_entrega'") === 1, 'Una fila por formulario, clave y funcionario.');
$assert($store->load($local, '77')['datos']['outside'][0]['value'] === '3', 'Lee lo último guardado.');
$assert($store->load($local, '78') === null, 'Cada funcionario solo ve lo suyo.');
try {
  $store->save($local, '77', ['x' => str_repeat('a', FormDraftStore::MAX_BYTES)]);
  $assert(false, 'Rechaza borradores enormes.');
} catch (\DomainException) {
  $checks++;
}
try {
  $store->save($local, '', ['x' => 1]);
  $assert(false, 'Exige funcionario.');
} catch (\DomainException) {
  $checks++;
}

$db->update('wp_scm_form_drafts', ['updated_at' => '2020-01-01 00:00:00'], ['formulario' => 'revision_entrega']);
$assert($store->load($local, '77') === null, 'Un borrador vencido no se ofrece.');
$assert($store->purge() === 1, 'La limpieza borra solo lo vencido de este panel.');
$assert((int) $db->getVar("SELECT COUNT(*) FROM wp_scm_form_drafts WHERE formulario = 'inmueble'") === 1, 'El borrador del panel comercial sigue ahí.');

$store->save($local, '77', ['savedAt' => 3]);
$store->delete($local, '77');
$assert($store->load($local, '77') === null, 'Borrar quita el borrador.');

echo "Form draft store checks passed ({$checks}): forms by key prefix, hashed keys, owner isolation, size, expiry, purge only own forms, delete.\n";
