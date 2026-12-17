<?php

declare(strict_types=1);

// Casos de entrega de PRUEBA para practicar y explicar el proceso (revisión, inventario, firma y acta de entrega).
//
//   php bin/entregas-prueba.php crear              crea 2 juegos completos (ver abajo)
//   php bin/entregas-prueba.php ver                muestra lo creado y lo que el proceso ya generó
//   php bin/entregas-prueba.php borrar             muestra lo que se borraría (no borra)
//   php bin/entregas-prueba.php borrar --confirmar borra todo lo de las pruebas
//
// Cada juego: inmueble de prueba (ficha de WordPress en BORRADOR, no se publica, y su registro en Inmuebles), caso del
// cliente (Arriendo, de Royner Guardo), estudio de aseguradora aprobado, contrato "Por entregar" y caso de "Entrega de
// inmuebles" (de Libia Correa Rivera). Todo lleva "PRUEBA". Los contactos de propietario y arrendatario son los de Royner
// en Funcionarios: ahí llegan los enlaces de firma, los códigos y el aviso al propietario.
//
// Lo creado queda en storage/data/entregas-prueba.json. "borrar" elimina esos registros y lo que el proceso les generó:
// revisiones antes de la ocupación, inventarios, actas de entrega, reportes administrativos (cobros), historiales del caso
// y del inmueble, despublicaciones, firmas (wp_scm_delivery_signatures) y borradores. No toca nada que no sea de las pruebas.
// No borra los correos ya enviados de la cola ni las fotos subidas a la carpeta de archivos.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\App;
use SCM\Support\SchemaInspector;

const TEST_TENANT_EMPLOYEE = '1';   // Royner Guardo: casos del cliente y contactos de prueba
const TEST_DELIVERY_EMPLOYEE = '89'; // Libia Correa Rivera: casos de entrega
const TEST_CASES = 2;

$db = App::db();
$schema = new SchemaInspector($db);
$manifestPath = SCM_STORAGE_PATH . '/data/entregas-prueba.json';
$action = $argv[1] ?? '';
$confirm = in_array('--confirmar', $argv, true);
$out = static function (string $line): void { echo $line, "\n"; };

$manifest = is_file($manifestPath) ? (json_decode((string) file_get_contents($manifestPath), true) ?: []) : [];
$t = static fn(string $name): string => $db->table($name);
$insert = static function (string $table, array $data) use ($db, $schema): int {
  $row = $schema->filterTableData($db->table($table), $data);
  if (!$db->insert($db->table($table), $row)) {
    throw new RuntimeException('No se pudo crear el registro en ' . $table . '.');
  }
  return (int) $db->lastInsertId();
};
$employee = static function (string $id) use ($db, $t): array {
  $row = $db->getRow('SELECT * FROM `' . $t('jet_cct_funcionarios') . '` WHERE `id_empleado` = ? LIMIT 1', [$id]);
  if (!$row) {
    throw new RuntimeException('No existe el funcionario con id_empleado ' . $id . '.');
  }
  return ['id' => (string) $row['id_empleado'], 'name' => trim((string) $row['nombre']), 'email' => trim((string) $row['correo']), 'phone' => trim((string) $row['celular'])];
};

if ($action === 'crear') {
  if (!empty($manifest['casos'])) {
    $out('Ya hay casos de prueba creados (' . $manifestPath . '). Bórralos primero con: php bin/entregas-prueba.php borrar --confirmar');
    exit(1);
  }
  $royner = $employee(TEST_TENANT_EMPLOYEE);
  $libia = $employee(TEST_DELIVERY_EMPLOYEE);
  $now = time();
  $sql = date('Y-m-d H:i:s', $now);
  $gmt = gmdate('Y-m-d H:i:s', $now);
  $services = serialize(['Agua', 'Gas', 'Energia']);
  $created = [];
  $pdo = $db->pdo();
  $pdo->beginTransaction();
  try {
    for ($n = 1; $n <= TEST_CASES; $n++) {
      $code = (string) (99900 + $n);
      $address = 'CALLE DE PRUEBA ' . $n . ' # 10-0' . $n . ' APTO 10' . $n . ' EDIFICIO PRUEBA';
      $owner = 'PROPIETARIO PRUEBA ' . $n;
      $tenant = 'ARRENDATARIO PRUEBA ' . $n;
      $tenantDoc = '100000000' . $n;
      $common = ['cct_status' => 'publish', 'cct_created' => $sql, 'cct_modified' => $sql];

      // Ficha del inmueble en WordPress: borrador, nunca se publica.
      $postId = $insert('posts', [
        'post_author' => 1, 'post_date' => $sql, 'post_date_gmt' => $gmt, 'post_content' => '', 'post_title' => 'PRUEBA - Inmueble de entrega ' . $n,
        'post_excerpt' => '', 'post_status' => 'draft', 'comment_status' => 'closed', 'ping_status' => 'closed', 'post_password' => '',
        'post_name' => 'prueba-inmueble-entrega-' . $n . '-' . $now, 'to_ping' => '', 'pinged' => '', 'post_modified' => $sql, 'post_modified_gmt' => $gmt,
        'post_content_filtered' => '', 'post_parent' => 0, 'guid' => '', 'menu_order' => 0, 'post_type' => 'inmuebles', 'post_mime_type' => '', 'comment_count' => 0,
      ]);
      $propertyId = $insert('jet_cct_inmuebles', $common + [
        'cct_author_id' => $royner['id'], 'funcionario' => $royner['name'], 'id_funcionario' => $royner['id'], 'propietario' => $owner, 'codigo' => (string) $postId,
        'estado' => 'En proceso de cierre', 'tipo_inmueble' => 'Apartamento', 'tipo_negocio' => 'Arriendo', 'destinacion' => 'Vivienda', 'precio_arriendo' => '3000000',
        'precio_admin' => '300000', 'area_construida' => '80', 'area_privada' => '80', 'parqueadero' => 'Si', 'deposito' => 'No', 'banos' => '2', 'habitaciones' => '3',
        'parqueaderos' => '1', 'estrato' => '4', 'amoblado' => 'No', 'barrio' => 'Manga', 'ciudad' => 'Cartagena', 'direccion' => $address, 'direccion_fisica' => $address,
        'servicios_publicos' => $services, 'pertenece_copropiedad' => 'No', 'procedencia' => 'Referido', 'tipo_captacion' => 'Nueva',
      ]);
      $clientTicket = $insert('jet_cct_tickets', $common + [
        'cct_author_id' => $royner['id'], 'id_creador' => $royner['id'], 'nombre_empleado' => $royner['name'], 'correo_empleado' => $royner['email'], 'celular_empleado' => $royner['phone'],
        'asunto' => 'PRUEBA - Cliente para arriendo: apartamento de prueba ' . $n, 'descripcion' => '<p>Caso de prueba para practicar el proceso de entrega. Se borra con bin/entregas-prueba.php.</p>',
        'fecha_actualizacion' => $now, 'empleado' => $royner['name'], 'prioridad' => 'Prioridad comercial', 'tema_ayuda' => 'Arriendo', 'departamento' => 'Servicio al cliente',
        'estado' => 'En proceso', 'estado_comercial' => 'Aprobado', 'medio' => 'Referido', 'tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda', 'uso' => 'Habitar',
        'solicitante' => $tenant, 'correo_solicitante' => $royner['email'], 'celular_solicitante' => $royner['phone'], 'fecha' => $now, 'sucursal' => '1', 'id_empleado' => $royner['id'],
        'tuvo_seguimiento' => 'No', 'tuvo_reporte' => 'No', 'barrio' => 'Manga', 'celular_wsp' => $royner['phone'], 'indicativo' => '+57', 'creador_por' => 'Funcionario',
      ]);
      $studyId = $insert('jet_cct_estudios_aseguradoras', $common + [
        'cct_author_id' => $royner['id'], 'fecha' => $now, 'estado' => 'Aprobado', 'id_empleado' => $royner['id'], 'creador' => $royner['name'], 'aseguradora' => 'El libertador',
        'valor' => '3000000', 'id_ticket' => (string) $clientTicket, 'num_solicitud' => 'PRUEBA-' . $n, 'cliente' => $tenant, 'correo_cliente' => $royner['email'],
        'celular_cliente' => $royner['phone'], 'sucursal' => '1', 'email_creador' => $royner['email'], 'celular_creador' => $royner['phone'], 'fecha_respuesta' => $now,
        'ubicacion_llaves' => 'INMOBILIARIA', 'persona_llaves' => $royner['name'], 'contacto_llaves' => $royner['phone'], 'id_inmueble' => (string) $postId,
        'id_inmueble_data' => (string) $propertyId, 'fecha_posible_entrega' => $now + 2 * 86400, 'estado_contrato' => 'Por entregar', 'medio' => 'Referido',
      ]);
      $contractId = $insert('jet_cct_contratos_arrendamiento', $common + [
        'cct_author_id' => $royner['id'], 'tipo' => 'Nuevo', 'estado' => 'Por entregar', 'contrato' => $code, 'direccion' => $address, 'id_inmueble' => (string) $postId,
        'propietario' => $owner, 'celular_propietario' => $royner['phone'], 'correo_propietario' => $royner['email'], 'arrendatario' => $tenant, 'celular_arrendatario' => $royner['phone'],
        'correo_arrendatario' => $royner['email'], 'documento_arrendatario' => $tenantDoc, 'inmueble' => $code, 'sucursal' => '1', 'servicios_publicos' => $services,
        'tiene_parqueadero' => 'Si', 'parqueaderos' => '1', 'tipo_parqueadero' => 'Privado', 'tiene_deposito' => 'No', 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Manga',
        'id_ticket_cliente' => (string) $clientTicket, 'medio' => 'Referido', 'id_inmueble_data' => (string) $propertyId, 'id_estudio_aseguradora' => (string) $studyId,
        'numero_solicitud' => 'PRUEBA-' . $n, 'aseguradora' => 'El libertador', 'estrato' => '4', 'valor_canon' => '3000000',
      ]);
      $deliveryTicket = $insert('jet_cct_tickets', $common + [
        'cct_author_id' => $royner['id'], 'id_contrato' => (string) $contractId, 'id_inmueble' => (string) $postId, 'contrato' => $code, 'nombre_empleado' => $libia['name'],
        'correo_empleado' => $libia['email'], 'celular_empleado' => $libia['phone'], 'asunto' => 'PRUEBA - REVISION ANTES DE LA OCUPACION ' . $n,
        'descripcion' => '<p>Caso de prueba para practicar el proceso de entrega: revisión antes de la ocupación, inventario, firma y acta de entrega. Se borra con bin/entregas-prueba.php.</p>',
        'empleado' => $libia['name'], 'prioridad' => 'Prioridad urgente', 'tema_ayuda' => 'Entrega de inmuebles', 'departamento' => 'Servicio al propietario', 'estado' => 'Nuevo',
        'direccion' => $address, 'solicitante' => $owner, 'correo_solicitante' => $royner['email'], 'celular_solicitante' => $royner['phone'], 'fecha' => $now, 'inmueble' => $code,
        'sucursal' => '1', 'id_empleado' => $libia['id'], 'estado_administrativo' => 'Nuevo', 'estado_rev_entrega' => 'No', 'estado_inventario' => 'No', 'estado_acta_entrega' => 'No',
        'tuvo_seguimiento' => 'No', 'tuvo_reporte' => 'No', 'reportes' => '0', 'barrio' => 'Manga', 'propietario' => $owner, 'correo_propietario' => $royner['email'],
        'celular_propietario' => $royner['phone'], 'consultor_entrega' => $royner['name'], 'consultor_entrega_celular' => $royner['phone'], 'consultor_entrega_correo' => $royner['email'],
        'ubicacion_llaves' => 'INMOBILIARIA', 'persona_llaves' => $royner['name'], 'contacto_llaves' => $royner['phone'], 'id_inmueble_data' => (string) $propertyId,
        'id_estudio_aseguradora' => (string) $studyId, 'numero_solicitud' => 'PRUEBA-' . $n, 'fecha_posible_entrega' => $now + 2 * 86400, 'creador_por' => 'Funcionario',
      ]);
      // Vínculos que se conocen después de crear cada registro.
      $db->update($t('jet_cct_estudios_aseguradoras'), $schema->filterTableData($t('jet_cct_estudios_aseguradoras'), ['id_ticket_entrega' => (string) $deliveryTicket, 'id_contrato_mandato_arrendamiento' => (string) $contractId]), ['_ID' => $studyId]);
      $db->update($t('jet_cct_contratos_arrendamiento'), $schema->filterTableData($t('jet_cct_contratos_arrendamiento'), ['id_ticket_entrega' => (string) $deliveryTicket]), ['_ID' => $contractId]);
      $db->update($t('jet_cct_inmuebles'), $schema->filterTableData($t('jet_cct_inmuebles'), ['id_ticket' => (string) $deliveryTicket, 'id_estudio_aseguradora' => (string) $studyId, 'id_contrato_arrendamiento' => (string) $contractId]), ['_ID' => $propertyId]);
      $created[] = ['caso_entrega' => $deliveryTicket, 'caso_cliente' => $clientTicket, 'contrato' => $contractId, 'estudio' => $studyId, 'inmueble' => $propertyId, 'post' => $postId, 'codigo' => $code];
    }
    $pdo->commit();
  } catch (Throwable $error) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    $out('No se creó nada: ' . $error->getMessage());
    exit(1);
  }
  if (!is_dir(dirname($manifestPath))) {
    mkdir(dirname($manifestPath), 0775, true);
  }
  file_put_contents($manifestPath, json_encode(['creado' => date('Y-m-d H:i:s'), 'casos' => $created], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
  foreach ($created as $i => $case) {
    $out(sprintf('Juego %d: caso de entrega #%d (Libia) · caso cliente #%d (Royner) · contrato #%d (%s) · estudio #%d · inmueble #%d (ficha WP %d, borrador)',
      $i + 1, $case['caso_entrega'], $case['caso_cliente'], $case['contrato'], $case['codigo'], $case['estudio'], $case['inmueble'], $case['post']));
  }
  $out('Listo. Para borrarlos: php bin/entregas-prueba.php borrar --confirmar');
  exit(0);
}

if ($action !== 'ver' && $action !== 'borrar') {
  $out('Uso: php bin/entregas-prueba.php crear | ver | borrar [--confirmar]');
  exit(1);
}
if (empty($manifest['casos'])) {
  // Sin el archivo (otro equipo o el servidor): se reconocen por la marca que dejó "crear" en el caso de entrega.
  $cases = [];
  foreach ($db->getResults('SELECT * FROM `' . $t('jet_cct_tickets') . "` WHERE `tema_ayuda` = 'Entrega de inmuebles' AND `asunto` LIKE 'PRUEBA - %' AND `descripcion` LIKE '%bin/entregas-prueba.php%'") as $ticket) {
    $contract = $db->getRow('SELECT * FROM `' . $t('jet_cct_contratos_arrendamiento') . '` WHERE `_ID` = ? LIMIT 1', [(int) $ticket['id_contrato']]) ?: [];
    $client = (int) ($contract['id_ticket_cliente'] ?? 0);
    $clientOk = $client > 0 && (int) $db->getVar('SELECT COUNT(*) FROM `' . $t('jet_cct_tickets') . "` WHERE `_ID` = ? AND `asunto` LIKE 'PRUEBA - %'", [$client]) > 0;
    $post = (int) ($ticket['id_inmueble'] ?? 0);
    $postOk = $post > 0 && (int) $db->getVar('SELECT COUNT(*) FROM `' . $t('posts') . "` WHERE `ID` = ? AND `post_status` = 'draft' AND `post_title` LIKE 'PRUEBA - %'", [$post]) > 0;
    // Cada registro se borra solo si también lleva su marca de prueba.
    $contractOk = str_starts_with((string) ($contract['propietario'] ?? ''), 'PROPIETARIO PRUEBA');
    $study = (int) ($ticket['id_estudio_aseguradora'] ?? 0);
    $studyOk = $study > 0 && (int) $db->getVar('SELECT COUNT(*) FROM `' . $t('jet_cct_estudios_aseguradoras') . "` WHERE `_ID` = ? AND `cliente` LIKE 'ARRENDATARIO PRUEBA%'", [$study]) > 0;
    $property = (int) ($ticket['id_inmueble_data'] ?? 0);
    $propertyOk = $property > 0 && (int) $db->getVar('SELECT COUNT(*) FROM `' . $t('jet_cct_inmuebles') . "` WHERE `_ID` = ? AND `propietario` LIKE 'PROPIETARIO PRUEBA%'", [$property]) > 0;
    $cases[] = ['caso_entrega' => (int) $ticket['_ID'], 'caso_cliente' => $clientOk ? $client : 0, 'contrato' => $contractOk ? (int) $contract['_ID'] : 0,
      'estudio' => $studyOk ? $study : 0, 'inmueble' => $propertyOk ? $property : 0, 'post' => $postOk ? $post : 0, 'codigo' => (string) ($contract['contrato'] ?? '')];
  }
  if ($cases === []) {
    $out('No hay casos de prueba (ni en ' . $manifestPath . ' ni marcados como PRUEBA en la base de datos).');
    exit(0);
  }
  $manifest = ['creado' => 'sin archivo: encontrados por la marca PRUEBA', 'casos' => $cases];
}

$ids = static fn(string $key): array => array_values(array_filter(array_map(static fn(array $case): int => (int) ($case[$key] ?? 0), $manifest['casos'])));
$deliveryTickets = $ids('caso_entrega');
$tickets = array_merge($deliveryTickets, $ids('caso_cliente'));
$contracts = $ids('contrato');
$posts = $ids('post');
$in = static fn(array $values): string => implode(',', array_fill(0, max(1, count($values)), '?'));
$str = static fn(array $values): array => array_map('strval', $values ?: [0]);
$targets = [];
$add = static function (string $table, string $where, array $args, string $key = '_ID') use (&$targets, $db, $schema): void {
  $name = $db->table($table);
  if (!$schema->tableExists($name)) {
    return;
  }
  $found = array_map('intval', $db->getCol("SELECT `{$key}` FROM `{$name}` WHERE {$where}", $args));
  $targets[] = ['table' => $table, 'key' => $key, 'ids' => $found];
};

// Lo que generó el proceso (antes que los registros base, para encontrarlo por sus vínculos).
$inventoryIds = $schema->tableExists($t('jet_cct_inventario')) ? array_map('intval', $db->getCol('SELECT `_ID` FROM `' . $t('jet_cct_inventario') . '` WHERE `id_ticket` IN (' . $in($tickets) . ') OR `id_contrato` IN (' . $in($contracts) . ')', array_merge($str($tickets), $str($contracts)))) : [];
$actIds = $schema->tableExists($t('jet_cct_actas_de_entrega')) ? array_map('intval', $db->getCol('SELECT `_ID` FROM `' . $t('jet_cct_actas_de_entrega') . '` WHERE `id_ticket` IN (' . $in($tickets) . ') OR `id_contrato` IN (' . $in($contracts) . ')', array_merge($str($tickets), $str($contracts)))) : [];
$add('jet_cct_revision_entrega', '`id_ticket` IN (' . $in($tickets) . ') OR `id_contrato` IN (' . $in($contracts) . ')', array_merge($str($tickets), $str($contracts)));
$targets[] = ['table' => 'jet_cct_inventario', 'key' => '_ID', 'ids' => $inventoryIds];
$targets[] = ['table' => 'jet_cct_actas_de_entrega', 'key' => '_ID', 'ids' => $actIds];
$add('jet_cct_reportes_administrativos', '`id_ticket` IN (' . $in($tickets) . ')', $str($tickets));
$add('jet_cct_historial_del_ticket', '`id_ticket` IN (' . $in($tickets) . ')', $str($tickets));
$add('jet_cct_historial_del_inmueble', '`id_inmueble` IN (' . $in($posts) . ') OR `id_ticket` IN (' . $in($tickets) . ')', array_merge($str($posts), $str($tickets)));
$add('jet_cct_despublicaciones', '`id_inmueble` IN (' . $in($posts) . ')', $str($posts));
$add('scm_delivery_signatures', '`ticket_id` IN (' . $in($tickets) . ")" . ($inventoryIds ? " OR (`doc` = 'inventario' AND `record_id` IN (" . $in($inventoryIds) . '))' : '') . ($actIds ? " OR (`doc` = 'acta' AND `record_id` IN (" . $in($actIds) . '))' : ''), array_merge($str($tickets), $inventoryIds, $actIds), 'id');
$draftPattern = '(^|[^0-9])(' . implode('|', $deliveryTickets ?: [0]) . ')([^0-9]|$)';
$add('scm_form_drafts', "`formulario` IN ('inventario', 'inventario_respaldo', 'revision_entrega', 'acta_entrega') AND `clave` REGEXP ?", [$draftPattern], 'id');
$add('postmeta', '`post_id` IN (' . $in($posts) . ')', $str($posts), 'meta_id');
// Registros base.
$targets[] = ['table' => 'jet_cct_tickets', 'key' => '_ID', 'ids' => $tickets];
$targets[] = ['table' => 'jet_cct_contratos_arrendamiento', 'key' => '_ID', 'ids' => $contracts];
$targets[] = ['table' => 'jet_cct_estudios_aseguradoras', 'key' => '_ID', 'ids' => $ids('estudio')];
$targets[] = ['table' => 'jet_cct_inmuebles', 'key' => '_ID', 'ids' => $ids('inmueble')];
$targets[] = ['table' => 'posts', 'key' => 'ID', 'ids' => $posts];

$out('Casos de prueba creados el ' . ($manifest['creado'] ?? '?') . ':');
foreach ($manifest['casos'] as $i => $case) {
  $out(sprintf('  Juego %d: caso de entrega #%d · caso cliente #%d · contrato #%d · estudio #%d · inmueble #%d · ficha WP %d',
    $i + 1, $case['caso_entrega'], $case['caso_cliente'], $case['contrato'], $case['estudio'], $case['inmueble'], $case['post']));
}
$out(($action === 'borrar' && $confirm ? 'Se borra' : 'Se borraría') . ':');
foreach ($targets as $target) {
  if ($target['ids'] !== []) {
    $out(sprintf('  %-34s %3d registro(s): %s', $target['table'], count($target['ids']), implode(', ', array_slice($target['ids'], 0, 12)) . (count($target['ids']) > 12 ? '…' : '')));
  }
}
if ($action === 'ver' || !$confirm) {
  if ($action === 'borrar') {
    $out('No se borró nada. Para borrar: php bin/entregas-prueba.php borrar --confirmar');
  }
  exit(0);
}

$pdo = $db->pdo();
$pdo->beginTransaction();
try {
  foreach ($targets as $target) {
    if ($target['ids'] === []) {
      continue;
    }
    $table = $t($target['table']);
    if (!$schema->tableExists($table)) {
      continue;
    }
    $pdo->prepare("DELETE FROM `{$table}` WHERE `{$target['key']}` IN (" . $in($target['ids']) . ')')->execute($target['ids']);
  }
  $pdo->commit();
} catch (Throwable $error) {
  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
  $out('No se borró nada: ' . $error->getMessage());
  exit(1);
}
rename($manifestPath, $manifestPath . '.borrado-' . date('Ymd-His'));
$out('Listo: se borraron los casos de prueba y lo que el proceso generó. Los correos ya enviados quedan en la cola y las fotos subidas en la carpeta de archivos.');
