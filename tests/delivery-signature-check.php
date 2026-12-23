<?php

declare(strict_types=1);

// Firma propia del inventario y del acta de entrega (enlace personal, código, nombre y documento), acta de entrega nativa
// y los hooks portados (puntos PPH, meses del contrato, reporte de la entrega) sobre SQLite en memoria. Los mensajes y
// el PDF son falsos: no se envía nada.

require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');
date_default_timezone_set('America/Bogota'); // como bootstrap/app.php
foreach (['SCM_BASE_URL' => 'https://panel.test', 'SCM_APP_SECRET' => str_repeat('k', 40), 'SCM_UPLOAD_MAX_BYTES' => 10485760, 'SCM_VERSION' => 'test', 'SCM_UPLOAD_PATH' => sys_get_temp_dir() . '/scm-sign-test'] as $name => $value) {
  if (!defined($name)) define($name, $value);
}
if (!function_exists('esc_html')) { function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('esc_attr')) { function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); } }

use SCM\Modules\DeliveryAct\ClubPphPoints;
use SCM\Modules\DeliveryAct\ContractMonths;
use SCM\Modules\DeliveryAct\DeliveryActInput;
use SCM\Modules\DeliveryAct\DeliveryDate;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Support\InAppBrowser;

$assert = static function (bool $ok, string $message): void {
  if (!$ok) { throw new RuntimeException($message); }
};

// 1. Quien firma y lo que se firma.
$inventory = [
  '_ID' => 31, 'fecha' => '1790000000', 'contrato' => '859', 'inmueble' => '10670', 'arrendatario' => 'Pedro Pérez', 'cedula_arrendatario' => '123', 'correo_arrendatario' => 'pedro@example.test',
  'celular_arrendatario' => '3001234567', 'tiene_delegado' => 'No', 'delegado' => 'No debe salir',
];
$receiver = DeliverySignature::receiver($inventory);
$assert($receiver['nombre'] === 'Pedro Pérez' && $receiver['documento'] === '123' && $receiver['rol'] === DeliverySignature::ROLE_TENANT, 'Firma el arrendatario si no hay delegado.');
$assert(DeliverySignature::receiver(['tiene_delegado' => 'Si', 'delegado' => 'Ana', 'correo_delegado' => 'ana@example.test'] + $inventory)['rol'] === DeliverySignature::ROLE_DELEGATE, 'Con delegado firma el delegado.');
$assert(DeliverySignature::receiver(['firmante_nombre' => 'Editado', 'firmante_correo' => 'e@example.test'] + $inventory)['nombre'] === 'Editado', 'El firmante cambiado manda.');
foreach ([['firmante_nombre' => 'X', 'firmante_documento' => '12345'], ['firmante_nombre' => 'X', 'firmante_correo' => 'x@example.test'], ['firmante_nombre' => 'X', 'firmante_documento' => '12345', 'firmante_correo' => 'malo']] as $bad) {
  try {
    DeliverySignature::receiverFromInput($bad);
    $assert(false, 'Firmante inválido: ' . json_encode($bad));
  } catch (DomainException) {
  }
}
$assert(DeliverySignature::recordHash($inventory) === DeliverySignature::recordHash($inventory + ['estado_firma' => 'Enviado', 'cct_modified' => 'x', 'id_empleado' => '9']) && DeliverySignature::recordHash($inventory) !== DeliverySignature::recordHash(['inmueble' => '99'] + $inventory), 'La huella ignora el estado de la firma y la auditoría, no el contenido.');
$signer = ['nombre' => 'Pedro Pérez', 'documento' => 'C.C. 1.234.567', 'rol' => DeliverySignature::ROLE_TENANT];
$assert(DeliverySignature::signature(['accepted' => '1', 'signature_name' => ' pedro   pérez ', 'document' => '1234567'], $signer)['document'] === '1234567', 'Nombre sin distinguir mayúsculas y documento sin puntos ni tipo.');
foreach ([['accepted' => '', 'signature_name' => 'Pedro Pérez', 'document' => '1234567'], ['accepted' => '1', 'signature_name' => 'Pedro', 'document' => '1234567'], ['accepted' => '1', 'signature_name' => 'Pedro Pérez', 'document' => '7654321']] as $bad) {
  try {
    DeliverySignature::signature($bad, $signer);
    $assert(false, 'Firma inválida: ' . json_encode($bad));
  } catch (DomainException) {
  }
}

// Fecha y hora de Colombia.
$ts = DeliveryDate::parse('2026-12-13T15:45');
$assert($ts === (new DateTimeImmutable('2026-12-13 20:45:00', new DateTimeZone('UTC')))->getTimestamp(), 'La hora se toma como hora de Colombia (UTC-5).');
$assert(DeliveryDate::long($ts) === '13 de diciembre de 2026, 3:45 p. m.' && DeliveryDate::short($ts) === '13/12/2026 3:45 p. m.' && DeliveryDate::input($ts) === '2026-12-13T15:45', 'Fecha y hora en letras, corta y para el formulario.');
$legacy = (string) (new DateTimeImmutable('2026-12-13 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
$assert(DeliveryDate::long($legacy) === '13 de diciembre de 2026' && DeliveryDate::input($legacy) === '2026-12-13T12:00', 'Las actas de WordPress (solo el día) no se corren al día anterior.');
$assert(DeliveryDate::long('1795842000') === '28 de noviembre de 2026' && DeliveryDate::input('1795842000') === '2026-11-28T12:00', 'Las actas de WordPress guardadas a medianoche de Colombia tampoco muestran hora.');
$assert(DeliveryDate::parse('2026-02-30T10:00') === null && DeliveryDate::parse('2026-12-13') === null && DeliveryDate::long('') === '', 'Fecha inválida o sin hora.');

// 3. Puntos PPH y meses del contrato (fórmulas del hook).
$params = ['meses_contrato' => '12', 'derechos_inmobiliarios' => '100', 'tasa_administracion' => '10', 'factor_seguridad' => '20', 'valor_punto' => '1000', 'porcentaje_plata' => '1.1', 'porcentaje_oro' => '1.2', 'porcentaje_platino' => '1.5', 'limite_bronce' => '100', 'limite_plata' => '200', 'limite_oro' => '300', 'tasa_fondo_solidario' => '10'];
// factor = 12/12 · 1 · (10/10) = 1; intermediación = 1.000.000 × 10% = 100.000; −20% = 80.000; /1000 = 80 puntos.
$bronze = ClubPphPoints::compute(50, $params, 1000000, 12, 100, 10);
$assert($bronze['membresia'] === 'Bronce' && $bronze['puntos'] === 80 && $bronze['total'] === 130 && abs($bronze['fondo'] - 8.0) < 0.001, 'Puntos Bronce: ' . json_encode($bronze));
$gold = ClubPphPoints::compute(250, $params, 1000000, 6, 100, 10);
$assert($gold['membresia'] === 'Oro' && $gold['puntos'] === 48, 'Oro: ⌈⌈40⌉ × 1.2⌉ = 48: ' . json_encode($gold));
$assert(ClubPphPoints::compute(300, $params, 1000000, 12, 100, 10)['membresia'] === 'Platino', 'Desde el límite oro es Platino.');
$months = ContractMonths::fromDelivery((string) (new DateTimeImmutable('2026-11-30 12:00', new DateTimeZone('America/Bogota')))->getTimestamp());
$assert($months === ['mes_revision_servicios' => 3, 'mes_preventiva' => 11], 'Meses: +3 meses y +1 año (como el hook, con DateTime::modify): ' . json_encode($months));
$assert(ContractMonths::fromDelivery('2026-05-11') === ['mes_revision_servicios' => 8, 'mes_preventiva' => 5] && ContractMonths::fromDelivery('') === null, 'Meses desde fecha escrita.');

// 4. Formulario del acta: validaciones.
$actPost = [
  'fecha_entrega' => '2026-12-12T09:30', 'tiene_parqueadero' => 'Si', 'tipo_parqueadero' => 'Privado', 'parqueaderos' => '1', 'numero_parqueadero' => '14', 'tiene_deposito' => 'No', 'depositos' => 'no se guarda',
  'arrendatario' => 'Pedro Pérez', 'cedula_arrendatario' => '1234567', 'correo_arrendatario' => 'PEDRO@example.test', 'celular_arrendatario' => '3001234567', 'tiene_delegado' => 'No',
  'servicios' => ['Energia', 'Gas', 'Otro'], 'luz' => '1187772', 'medidor_luz' => 'M1-4455', 'lectura_inicial_luz' => '32516', 'fecha_corte_luz' => '2026-12-20', 'gas' => 'G1-889', 'medidor_gas' => 'MG-7781', 'lectura_inicial_gas' => '1450', 'agua' => 'no se guarda',
  'acuerdos' => ['Propietario'], 'acuerdos_precontractuales_pro' => 'Pintar', 'acuerdos_precontractuales_arre' => 'no se guarda', 'con_transporte' => 'Si',
];
$parsed = DeliveryActInput::parse($actPost, ['parking' => ['Privado', 'Comunal']]);
$c = $parsed['columns'];
$assert($c['correo_arrendatario'] === 'pedro@example.test' && $c['depositos'] === '' && $c['agua'] === '' && $c['acuerdos_precontractuales_arre'] === '' && $parsed['with_transport'], 'El acta guarda solo lo que aplica.');
try {
  DeliveryActInput::parse(['luz' => 'XX'] + $actPost, ['parking' => ['Privado', 'Comunal']]);
  $assert(false, 'NIC de relleno.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'El NIC de energía no es un dato válido') && str_contains($error->getMessage(), 'desmárcalo'), $error->getMessage());
}
$assert(unserialize($c['servicios_publicos']) === ['Energia', 'Gas'] && $c['observaciones'] === 'Ninguna' && date('Y-m-d H:i', (int) $c['fecha_entrega']) === '2026-12-12 09:30', 'Servicios, observaciones y fecha.');
foreach ([['medidor_gas' => ''], ['luz' => '0'], ['luz' => 'xx'], ['medidor_luz' => 'xxx'], ['medidor_luz' => ''], ['gas' => 'No aplica'], ['lectura_inicial_luz' => '0'], ['lectura_inicial_luz' => ''], ['lectura_inicial_gas' => 'x'], ['tipo_parqueadero' => 'Inventado'], ['correo_arrendatario' => 'malo'], ['tiene_delegado' => 'Si'], ['fecha_entrega' => '12/12/2026'], ['fecha_entrega' => '2026-12-12'], ['acuerdos_precontractuales_pro' => '']] as $bad) {
  try {
    DeliveryActInput::parse($bad + $actPost, ['parking' => ['Privado', 'Comunal']]);
    $assert(false, 'Debe fallar: ' . json_encode($bad));
  } catch (DomainException) {
  }
}


// 5. Acta nativa sobre SQLite: crear (cierra el caso, cobro, PPH, meses, despublicación) y webhook.
final class SignMysqlishPdo extends PDO
{
  public static function rewrite(string $query): string
  {
    if (str_contains($query, 'information_schema.TABLES')) {
      return "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1";
    }
    if (preg_match('/^DESCRIBE `([^`]+)`$/', trim($query), $m)) {
      return "SELECT name FROM pragma_table_info('" . $m[1] . "')";
    }
    return $query;
  }
  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    return parent::prepare(self::rewrite($query), $options);
  }
  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
  {
    return $fetchMode === null ? parent::query(self::rewrite($query)) : parent::query(self::rewrite($query), $fetchMode, ...$fetchModeArgs);
  }
}
$pdo = new SignMysqlishPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sign = 'id_esignatures estado_firma fecha_envio_firma fecha_firma pdf_firmado firmante_nombre firmante_documento firmante_correo firmante_celular firmante_rol enviado_por huella_firma se_envio';
$tables = [
  'jet_cct_tickets' => '_ID cct_modified id_ticket tema_ayuda estado estado_administrativo estado_acta_entrega estado_comercial id_acta_entrega id_inventario id_revision_entrega reportes tuvo_reporte fecha_actualizacion id_contrato contrato id_inmueble inmueble id_inmueble_data id_sucursal propietario arrendatario direccion fecha id_ticket_cliente id_estudio_aseguradora numero_solicitud',
  'jet_cct_contratos_arrendamiento' => '_ID contrato estado id_inmueble id_inmueble_data inmueble direccion propietario arrendatario correo_propietario celular_propietario documento_arrendatario correo_arrendatario celular_arrendatario tiene_delegado delegado documento_delegado correo_delegado celular_delegado sucursal registro_fotografico id_inventario id_acta_entrega fecha_entrega luz medidor_luz lectura_inicial_luz agua medidor_agua lectura_inicial_agua gas medidor_gas lectura_inicial_gas servicios_publicos tiene_parqueadero tipo_parqueadero parqueaderos numero_parqueadero tiene_deposito depositos acuerdos_precontractuales acuerdos_precontractuales_pro acuerdos_precontractuales_inm acuerdos_precontractuales_arre acuerdos_precontractuales_ext acuerdos_precontractuales_co tipo_inmueble gestion_inmueble destinacion_inmueble id_pph bandera tarjeta_pph nombre_pph valor_canon meses_contrato derechos_inmobiliarios tasa_administracion mes_revision_servicios mes_preventiva id_estudio_aseguradora id_ticket_cliente',
  'jet_cct_actas_de_entrega' => '_ID cct_status cct_author_id cct_created cct_modified fecha fecha_entrega arrendador creador email_creador celular_creador id_empleado coordinador email_coordinador celular_coordinador sucursal id_ticket id_inmueble id_contrato contrato inmueble direccion tipo_de_inmueble tipo_negocio destinacion id_inventario id_revision_entrega id_revision registro_fotografico id_propietario id_arrendatario propietario correo_propietario celular_propietario arrendatario cedula_arrendatario correo_arrendatario celular_arrendatario tiene_delegado delegado cedula_delegado correo_delegado celular_delegado observaciones luz medidor_luz lectura_inicial_luz fecha_corte_luz agua medidor_agua lectura_inicial_agua fecha_corte_agua gas medidor_gas lectura_inicial_gas fecha_corte_gas tiene_parqueadero tipo_parqueadero parqueaderos numero_parqueadero tiene_deposito depositos acuerdos_precontractuales acuerdos_precontractuales_pro acuerdos_precontractuales_inm acuerdos_precontractuales_arre acuerdos_precontractuales_ext acuerdos_precontractuales_co transporte id_reporte_administrativo ' . $sign,
  'jet_cct_inventario' => '_ID cct_status cct_modified fecha_entrega id_ticket id_contrato contrato inmueble direccion observaciones tipo_de_inmueble registro_fotografico ' . $sign,
  'jet_cct_inmuebles' => '_ID estado cct_modified',
  'jet_cct_sucursales' => '_ID nombre_contractual celular_contractual correo_contractual',
  'jet_cct_confi_sistema' => '_ID funcion valor',
  'jet_cct_historial_del_ticket' => '_ID cct_status cct_author_id cct_created cct_modified id_ticket fecha nombre correo celular respuesta id_acta_entrega id_inventario id_empleado',
  'jet_cct_historial_del_inmueble' => '_ID cct_status cct_author_id cct_created cct_modified id_empleado id_inmueble fecha tipo_reporte observacion funcionario id_ticket',
  'jet_cct_despublicaciones' => '_ID cct_status cct_author_id cct_created cct_modified id_empleado id_inmueble fecha empleado actualizaciones id_empleado_dueno tipo_publicacion categoria_publicacion destinacion_publicacion observacion_despublicacion estado',
  'jet_cct_estudios_aseguradoras' => '_ID estado_contrato cct_modified',
  'jet_cct_reportes_administrativos' => '_ID cct_status cct_author_id cct_created cct_modified id_ticket id_empleado creador fecha categoria descripcion valor transporte valor_mantenimiento contrato id_contrato id_acta_entrega fue_pagado',
  'jet_cct_club_pph' => '_ID total_puntos tarjeta_bienvenida nombre membresia fecha_actividad puntos_fondo',
  'jet_cct_puntos_pph' => '_ID meses_contrato derechos_inmobiliarios tasa_administracion tasa_fondo_solidario fondo_pph factor_seguridad valor_punto porcentaje_plata porcentaje_oro porcentaje_platino limite_bronce limite_plata limite_oro',
  'jet_cct_historial_puntos_pph' => '_ID cct_status cct_author_id cct_created cct_modified fecha tipo_punto cantidad efectivo id_pph tarjeta_pph nombre id_ticket id_inmueble id_contrato',
  'jet_cct_historial_fondos_pph' => '_ID cct_status cct_author_id cct_created cct_modified fecha tipo_punto cantidad fondo nombre id_pph tarjeta_pph',
  'jet_cct_funcionarios' => '_ID id_empleado nombre correo celular rol gestion id_cargo',
  'postmeta' => 'meta_id post_id meta_key meta_value',
  'posts' => 'ID post_type',
];
foreach ($tables as $name => $columns) {
  $cols = array_map(static fn(string $col): string => in_array($col, ['_ID', 'meta_id', 'ID'], true) ? "`{$col}` INTEGER PRIMARY KEY AUTOINCREMENT" : "`{$col}` TEXT", explode(' ', $columns));
  $pdo->exec('CREATE TABLE `wp_' . $name . '` (' . implode(', ', $cols) . ')');
}
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, estado_administrativo, id_contrato, contrato, id_inmueble, inmueble, id_inmueble_data, id_sucursal, reportes, id_inventario, id_revision_entrega, id_ticket_cliente, id_estudio_aseguradora, numero_solicitud) VALUES (900, '900', 'Entrega de inmuebles', 'En proceso', 'En ejecucion', '796', '859', '150851', '10670', '55', '1', '1', '31', '12', '', '77', 'A-1')");
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, estado) VALUES (901, '901', 'Nuevo')");
$pdo->exec("INSERT INTO wp_jet_cct_contratos_arrendamiento (_ID, contrato, estado, id_inmueble, id_inmueble_data, inmueble, direccion, propietario, correo_propietario, arrendatario, documento_arrendatario, correo_arrendatario, celular_arrendatario, sucursal, registro_fotografico, id_inventario, tipo_inmueble, id_pph, bandera, valor_canon, meses_contrato, derechos_inmobiliarios, tasa_administracion, tiene_parqueadero, tipo_parqueadero, lectura_inicial_luz, id_ticket_cliente) VALUES (796, '859', 'Firmado', '150851', '55', '10670', 'K 22A 29A 108', 'Eliana', 'eliana@example.test', 'Pedro Pérez', '123', 'pedro@example.test', '3001234567', '1', 'https://drive.google.com/drive/folders/contrato-796', '31', 'Apartamento', '40', 'No', '1000000', '12', '100', '10', 'Si', 'Privado', '32516', '901')");
$pdo->exec("INSERT INTO wp_jet_cct_inventario (_ID, cct_status, id_ticket, id_contrato, contrato, inmueble, direccion, observaciones, tipo_de_inmueble, registro_fotografico) VALUES (31, 'publish', '900', '796', '859', '10670', 'K 22A 29A 108', 'Inventario sin novedades', 'Apartamento', 'No asignado')");
$pdo->exec("INSERT INTO wp_jet_cct_inmuebles (_ID, estado) VALUES (55, 'Publicado')");
$pdo->exec("INSERT INTO wp_jet_cct_estudios_aseguradoras (_ID, estado_contrato) VALUES (77, 'Aprobado')");
$pdo->exec("INSERT INTO wp_jet_cct_sucursales (_ID, nombre_contractual, celular_contractual, correo_contractual) VALUES (1, 'Coordinador Contractual', '3145965047', 'contractual@example.test')");
$pdo->exec("INSERT INTO wp_jet_cct_funcionarios (_ID, id_empleado, nombre, correo, celular) VALUES (7, '2706', 'Funcionario QA', 'qa@example.invalid', '3001112233')");
foreach (['salario' => '1300000', 'dias_trabajo' => '30', 'porcentaje_smlmv_entre_rec' => '1.31', 'valor_transporte' => '4000'] as $key => $value) {
  $pdo->prepare('INSERT INTO wp_jet_cct_confi_sistema (funcion, valor) VALUES (?, ?)')->execute([$key, $value]);
}
$pdo->exec("INSERT INTO wp_jet_cct_club_pph (_ID, total_puntos, tarjeta_bienvenida, nombre) VALUES (40, '50', '555', 'Referidor PPH')");
$pdo->exec("INSERT INTO wp_jet_cct_club_pph (_ID, total_puntos, puntos_fondo) VALUES (703, '0', '10')");
$stmt = $pdo->prepare('INSERT INTO wp_jet_cct_puntos_pph (_ID, ' . implode(', ', array_keys($params)) . ', fondo_pph) VALUES (1, ' . implode(', ', array_fill(0, count($params), '?')) . ", '100')");
$stmt->execute(array_values($params));
$pdo->exec("INSERT INTO wp_posts (ID, post_type) VALUES (150851, 'inmuebles')");
foreach (['entregas' => '2', 'actualizaciones' => '5', 'id_empleado' => '99', 'estado' => 'Publicado'] as $key => $value) {
  $pdo->prepare('INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (150851, ?, ?)')->execute([$key, $value]);
}

$db = new \SCM\Core\Database($pdo, 'wp_');
\SCM\Core\App::init($db, new \SCM\Core\Auth($db), new \SCM\Core\Csrf(SCM_APP_SECRET), new \SCM\Core\Settings($db, true));
$_SESSION = ['scm_logged_in' => true, 'scm_user' => 'Funcionario QA', 'scm_user_id' => 7, 'scm_employee_id' => '2706', 'scm_last_activity' => time()];
$app = new \SCM\App\SuCasaControlServiciosInmobiliarios($db);
$call = static function (string $method, ...$args) use ($app) {
  return (new ReflectionMethod($app, $method))->invoke($app, ...$args);
};
// 6. Firma propia: servicio con mensajes y PDF falsos.
$pdo->exec('CREATE TABLE wp_scm_delivery_signatures (id INTEGER PRIMARY KEY AUTOINCREMENT, doc TEXT, record_id INTEGER, ticket_id INTEGER, status TEXT, signer_name TEXT, signer_document TEXT, signer_email TEXT, signer_phone TEXT, signer_role TEXT, channels TEXT, payload_json TEXT, payload_hash TEXT, token_nonce TEXT, expires_at INTEGER, otp_json TEXT, delivery_json TEXT, signed_at INTEGER, signed_json TEXT, signed_pdf BLOB, pdf_hash TEXT, pdf_hmac TEXT, voided_at INTEGER, void_note TEXT, voided_by_name TEXT, created_by_id TEXT, created_by_name TEXT, created_at INTEGER, updated_at INTEGER)');
$sent = [];
$signService = new DeliverySignature($db, SCM_APP_SECRET, SCM_BASE_URL, static function (string $channel, string $to, array $message) use (&$sent): int {
  $sent[] = ['channel' => $channel, 'to' => $to] + $message;
  return 1;
}, static fn(array $row, array $payload): string => '%PDF-falso ' . $payload['number']);
(new ReflectionProperty($app, 'deliverySignatureServiceInstance'))->setValue($app, $signService);
$lastUrl = static function () use (&$sent): array {
  $url = (string) end($sent)['url'];
  parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
  return ['url' => $url, 'id' => (int) $query['id'], 'token' => (string) $query['token']];
};


$context = $call('deliveryActContext', 900);
$form = $call('renderDeliveryActPanel', $context, 'new', 0);
if (getenv('DELIVERY_EMIT_FORM')) file_put_contents((string) getenv('DELIVERY_EMIT_FORM'), $form); // HTML del formulario para revisarlo en el navegador.
$assert(str_contains($form, 'data-delivery-act-form') && str_contains($form, 'value="Pedro Pérez"') && str_contains($form, 'Inventario sin novedades') && str_contains($form, 'value="32516"'), 'El formulario trae arrendatario, observaciones del inventario y lecturas del contrato.');
$assert(str_contains($form, 'name="con_transporte"'), 'Con menos de 2 reportes pide el transporte.');
// Acuerdos marcados en el contrato sin texto no se marcan en el acta: marcados y vacíos no la dejarían guardar.
$emptyAgreements = $context;
$emptyAgreements['contract']['acuerdos_precontractuales'] = serialize(['Propietario', 'Arrendatario']);
$emptyAgreements['contract']['acuerdos_precontractuales_pro'] = '';
$emptyAgreements['contract']['acuerdos_precontractuales_arre'] = 'Pintar la fachada';
$agreementsForm = $call('renderDeliveryActPanel', $emptyAgreements, 'new', 0);
$assert(!str_contains($agreementsForm, 'value="Propietario" checked') && str_contains($agreementsForm, 'value="Arrendatario" checked'), 'Acuerdos con propietario sin texto no salen marcados; los escritos sí.');
try {
  DeliveryActInput::parse(['acuerdos' => ['Propietario'], 'acuerdos_precontractuales_pro' => ''] + $actPost, ['parking' => []]);
  $assert(false, 'Acuerdo marcado sin texto.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'no escribiste cuáles'), $error->getMessage());
}
$assert(!DeliverySignature::wasSent(['se_envio' => 'Si', 'estado_firma' => DeliverySignature::NOT_SENT]), 'Un inventario corregido a No enviado no cuenta como enviado aunque se_envio diga Si.');

// Regla: sin inventario enviado a firma no se crea el acta (ni sale el formulario).
$assert(!DeliverySignature::wasSent([]) && DeliverySignature::wasSent(['se_envio' => 'Si']) && !DeliverySignature::wasSent(['se_envio' => 'Si', 'estado_firma' => DeliverySignature::WITHDRAWN]) && DeliverySignature::wasSent(['estado_firma' => DeliverySignature::SIGNED]), 'Enviado: pendiente, firmado o el envío del formulario anterior; anulado no cuenta.');
$blocked = $call('renderDeliveryActPanel', $context, 'list', 0);
$assert(str_contains($blocked, 'Primero envía a firma el inventario') && !str_contains($blocked, 'data-delivery-act-new'), 'Sin inventario enviado el acta no se ofrece.');
$_POST = $actPost;
try {
  $call('deliveryActCreate', $context);
  $assert(false, 'Sin inventario enviado no se crea el acta.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'Primero envía a firma el inventario'), $error->getMessage());
}
$db->update('wp_jet_cct_inventario', ['estado_firma' => DeliverySignature::SENT], ['_ID' => 31]);
$assert(str_contains($call('renderDeliveryActPanel', $context, 'list', 0), 'data-delivery-act-new'), 'Con el inventario enviado sí se ofrece.');
$_POST = $actPost;
$before = time();
$result = $call('deliveryActCreate', $context);
$after = time();
$act = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$ticket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 900');
$contract = $db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 796');
$assert(is_array($act) && $act['id_inventario'] === '31' && $act['cct_author_id'] === '2706' && $act['arrendador'] === 'SKC SuCasa Inmobiliaria' && $act['id_revision_entrega'] === '12', 'El acta guarda sus vínculos y el id_empleado real.');
$assert($ticket['estado'] === 'Cerrado' && $ticket['estado_administrativo'] === 'Entregado' && $ticket['estado_acta_entrega'] === 'Si' && $ticket['id_acta_entrega'] === (string) $act['_ID'] && $ticket['reportes'] === '2', 'El caso queda cerrado como Entregado con su reporte contado.');
$assert($db->getVar("SELECT estado FROM wp_jet_cct_tickets WHERE _ID = 901") === 'Cerrado' && $db->getVar("SELECT estado_comercial FROM wp_jet_cct_tickets WHERE _ID = 901") === 'Entregado', 'El caso del cliente queda Entregado.');
$assert($contract['estado'] === 'Entregado' && $contract['id_acta_entrega'] === (string) $act['_ID'] && $contract['numero_parqueadero'] === '14' && $contract['documento_arrendatario'] === '1234567', 'El contrato queda Entregado con los datos del acta.');
$assert((int) $act['fecha_entrega'] >= $before && (int) $act['fecha_entrega'] <= $after && $contract['fecha_entrega'] === $act['fecha_entrega'] && $db->getVar('SELECT fecha_entrega FROM wp_jet_cct_inventario WHERE _ID = 31') === $act['fecha_entrega'], 'Acta, contrato e inventario guardan la misma fecha y hora de entrega: la de guardar el acta (cuando termina el proceso), no la escrita.');
$assert(!str_contains($form, 'name="fecha_entrega"') && str_contains($form, 'se registran solas al guardar el acta'), 'Al crear, la fecha y hora de entrega no se piden: se toman al guardar.');
$expectedMonths = ContractMonths::fromDelivery((string) $act['fecha_entrega']);
$assert($contract['mes_revision_servicios'] === (string) $expectedMonths['mes_revision_servicios'] && $contract['mes_preventiva'] === (string) $expectedMonths['mes_preventiva'], 'Meses del contrato desde la entrega: ' . $contract['mes_revision_servicios'] . '/' . $contract['mes_preventiva']);
$assert($contract['bandera'] === 'Si' && $contract['tarjeta_pph'] === '555' && $contract['nombre_pph'] === 'Referidor PPH', 'El contrato queda con la bandera del PPH.');
$assert($db->getVar('SELECT total_puntos FROM wp_jet_cct_club_pph WHERE _ID = 40') === '130' && $db->getVar('SELECT membresia FROM wp_jet_cct_club_pph WHERE _ID = 40') === 'Bronce', 'Puntos del PPH.');
$assert((float) $db->getVar('SELECT fondo_pph FROM wp_jet_cct_puntos_pph WHERE _ID = 1') === 108.0 && (float) $db->getVar('SELECT puntos_fondo FROM wp_jet_cct_club_pph WHERE _ID = 703') === 18.0, 'El fondo PPH y el fundador suman el fondo.');
$assert((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_puntos_pph') === 1 && (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_fondos_pph') === 1, 'Historiales del PPH.');
$report = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos LIMIT 1');
$assert($report['categoria'] === 'Entrega' && $report['valor'] === (string) (56767 + 8000) && $report['transporte'] === '8000' && str_contains($report['descripcion'], 'asegurable #A-1') && $report['id_acta_entrega'] === (string) $act['_ID'], 'Reporte de la entrega: ' . json_encode($report));
// Cobro doble de la entrega con las reglas del inventario: amoblado, 2 pisos o más, más de 3 habitaciones (una sola vez).
$amountsFor = static fn(array $inventory, array $property = []): array => $call('deliveryActAmounts', ['inventory' => $inventory, 'property' => $property], false);
$assert($amountsFor(['cantidad_habitaciones' => '3'])['servicio'] === 56767 && !$amountsFor(['cantidad_habitaciones' => '3'])['doble'], '3 habitaciones: cobro normal.');
$assert($amountsFor(['cantidad_habitaciones' => '4'])['servicio'] === 56767 * 2 && $amountsFor(['cantidad_habitaciones' => '4'])['motivos'] === ['4 habitaciones o más'], 'Más de 3 habitaciones: doble.');
$assert($amountsFor(['categoria_inventario' => 'Amoblado', 'cantidad_pisos' => '2', 'cantidad_habitaciones' => '5'])['servicio'] === 56767 * 2 && count($amountsFor(['categoria_inventario' => 'Amoblado', 'cantidad_pisos' => '2', 'cantidad_habitaciones' => '5'])['motivos']) === 3, 'Varias condiciones: se duplica una sola vez.');
$assert($amountsFor([], ['habitaciones' => '4'])['doble'] && $amountsFor([], ['amoblado' => 'Si'])['motivos'] === ['amoblado'], 'Sin datos en el inventario toma las habitaciones y el amoblado del inmueble.');
// Inventarios anteriores al panel: sin cantidad de pisos y a veces con la cantidad de habitaciones incompleta.
$roomRows = static fn(string $key): string => \SCM\Modules\Inventory\InventorySchema::rowsToStored([['d' => 'Puerta', 'c' => '1', 'm' => 'Madera', 'e' => 'Bueno', 'o' => '']], $key);
$oldRooms = [];
foreach (array_slice(array_keys(array_filter(\SCM\Modules\Inventory\InventorySchema::sections(), static fn(array $s): bool => $s['group'] === 'habitacion')), 0, 4) as $key) $oldRooms[$key] = $roomRows($key);
$assert($amountsFor($oldRooms + ['cantidad_habitaciones' => '3'])['motivos'] === ['4 habitaciones o más'] && $amountsFor($oldRooms)['doble'], 'Cuenta las habitaciones con elementos.');
$assert($amountsFor(['cantidad_habitaciones' => '3'], ['habitaciones' => '4'])['doble'] && !$amountsFor(['cantidad_habitaciones' => '3'], ['habitaciones' => '3'])['doble'], 'Toma la mayor cantidad entre el inventario y el inmueble.');
$twoRooms = array_slice($oldRooms, 0, 2, true);
$roomKeys = array_keys($twoRooms);
$assert($amountsFor($twoRooms + ['piso_' . $roomKeys[0] => '1', 'piso_' . $roomKeys[1] => '2do'])['motivos'] === ['2 pisos o más'], 'Habitaciones en pisos distintos: 2 pisos.');
$assert(!$amountsFor($twoRooms + ['piso_' . $roomKeys[0] => '5', 'piso_' . $roomKeys[1] => '5'])['doble'] && !$amountsFor($twoRooms + ['piso_' . $roomKeys[0] => '1'])['doble'], 'Un apartamento en el piso 5, o sin piso escrito, es de 1 piso.');
$assert(!preg_match('/name="con_transporte"[^>]*checked/', $form) && str_contains($form, 'name="con_transporte" value="No" required'), 'El acta pide responder el transporte.');
$assert($db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE _ID = 55') === 'Arrendado' && $db->getVar('SELECT estado_contrato FROM wp_jet_cct_estudios_aseguradoras WHERE _ID = 77') === 'Entregado', 'Inmueble arrendado y estudio entregado.');
$unpublish = $db->getRow('SELECT * FROM wp_jet_cct_despublicaciones LIMIT 1');
$assert($unpublish['estado'] === 'Arrendado' && $unpublish['actualizaciones'] === '6' && $unpublish['id_empleado_dueno'] === '99', 'Despublicación.');
$meta = static fn(string $key) => $db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 150851 AND meta_key = ?", [$key]);
$assert($meta('entregas') === '3' && $meta('estado') === 'Arrendado' && $meta('id_acta_entrega') === (string) $act['_ID'], 'Ficha del inmueble en WordPress.');
$assert((int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '900'") === 2 && (int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble WHERE tipo_reporte = 'Entregado'") === 1, 'Historial del caso (entrega y envío a firma) y del inmueble.');
// Al crear el acta se envía de una vez a firma al arrendatario del acta, por correo y WhatsApp.
$assert(str_contains($result['message'], 'Enviado a firma: le llega a Pedro Pérez por correo y WhatsApp') && $act['estado_firma'] === DeliverySignature::SENT && $act['firmante_documento'] === '1234567' && count($sent) === 2 && $sent[0]['to'] === 'pedro@example.test' && $sent[1]['channel'] === 'whatsapp', 'El acta se envía a firma al crearla: ' . $result['message']);
$assert(str_contains((string) $db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '900' ORDER BY _ID DESC LIMIT 1"), 'Se envió el acta de entrega #' . $act['_ID'] . ' a firma a Pedro Pérez'), 'Historial del envío automático.');
// El resto prueba el envío manual: se deja el acta como recién creada sin enviar.
$pdo->exec('DELETE FROM wp_scm_delivery_signatures');
$db->update('wp_jet_cct_actas_de_entrega', ['estado_firma' => '', 'firmante_nombre' => '', 'firmante_documento' => '', 'firmante_correo' => '', 'firmante_celular' => '', 'firmante_rol' => '', 'enviado_por' => '', 'huella_firma' => '', 'fecha_envio_firma' => ''], ['_ID' => (int) $act['_ID']]);
$sent = [];
$autoFail = $call('deliveryActSendToSign', ['_ID' => 99, 'arrendatario' => 'Sin Documento', 'cedula_arrendatario' => '12', 'correo_arrendatario' => 'sd@example.test'], ['_ID' => 900]);
$assert(str_contains($autoFail, 'No se envió a firma') && str_contains($autoFail, 'documento') && $sent === [], 'Sin documento válido el acta queda guardada y se avisa que se envíe a mano: ' . $autoFail);
try {
  $call('deliveryActCreate', $call('deliveryActContext', 900));
  $assert(false, 'No se crea una segunda acta para el mismo contrato.');
} catch (DomainException) {
}
$list = $call('renderDeliveryActPanel', $call('deliveryActContext', 900), 'list', 0);
$assert(str_contains($list, 'Firma: No enviado') && str_contains($list, 'data-esign-open="send"'), 'El listado ofrece Enviar a firma.');

$actRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$actId = (int) $actRow['_ID'];
$ticketRow = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 900');
$signForm = $call('renderDeliverySignatureForm', 'acta', $actRow, 'send');
$assert(str_contains($signForm, 'value="Pedro Pérez"') && str_contains($signForm, 'name="firmante_documento" value="1234567"') && str_contains($signForm, 'value="email" checked') && str_contains($signForm, 'Lo envía: <strong>Funcionario QA</strong>'), 'Formulario de firma con el arrendatario, su documento, el canal y quien lo envía.');
// El arrendatario se muestra siempre, aunque firme el delegado; el formulario lleva los datos de ambos para cambiar de firmante.
$delegateForm = $call('renderDeliverySignatureForm', 'acta', ['tiene_delegado' => 'Si', 'delegado' => 'Carla Delegada', 'cedula_delegado' => '7654321', 'correo_delegado' => 'carla@example.test', 'celular_delegado' => '3009998888'] + $actRow, 'resend');
$assert(str_contains($delegateForm, 'class="scm-esign-tenant"') && str_contains($delegateForm, '<dd>Pedro Pérez</dd>') && str_contains($delegateForm, '<dd>1234567</dd>') && str_contains($delegateForm, 'name="firmante_nombre" value="Carla Delegada"') && str_contains($delegateForm, 'data-esign-tenant="{&quot;nombre&quot;:&quot;Pedro Pérez&quot;') && str_contains($delegateForm, 'data-esign-delegate="{&quot;nombre&quot;:&quot;Carla Delegada&quot;'), 'Con delegado firmante se ven igual los datos del arrendatario.');
$assert(DeliverySignature::delegate(['tiene_delegado' => 'No', 'delegado' => 'X'])['nombre'] === '', 'Sin «tiene delegado» no hay delegado.');
if (getenv('DELIVERY_EMIT_SIGN_FORM')) file_put_contents((string) getenv('DELIVERY_EMIT_SIGN_FORM'), $delegateForm);
try {
  $_POST = ['firmante_nombre' => 'Pedro Pérez', 'firmante_documento' => '', 'firmante_correo' => 'pedro@example.test', 'canales' => ['email']];
  $call('deliverySignatureSend', 'acta', $actRow, $ticketRow);
  $assert(false, 'Sin documento no se envía.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'documento'), $error->getMessage());
}
$_POST = ['firmante_nombre' => 'Pedro Pérez', 'firmante_documento' => '123.456', 'firmante_correo' => 'pedro@example.test', 'firmante_celular' => '3001234567', 'firmante_rol' => DeliverySignature::ROLE_TENANT, 'canales' => ['email', 'whatsapp']];
$result = $call('deliverySignatureSend', 'acta', $actRow, $ticketRow);
$first = $lastUrl();
$assert(str_contains($result['message'], 'Enviado a firma') && count($sent) === 2 && $sent[0]['channel'] === 'email' && $sent[0]['event'] === 'invitation' && $sent[1]['channel'] === 'whatsapp' && $sent[1]['doc_label'] === 'Acta de entrega No. ' . $actId && str_starts_with($first['url'], 'https://panel.test/entrega-firma.php?id='), 'Sale por correo y por WhatsApp (plantilla fija), con el enlace personal: ' . $result['message']);
$assert(DeliverySignature::WHATSAPP_INVITATION_TEMPLATE === 'scm_entrega_firma_v1' && DeliverySignature::WHATSAPP_SIGNED_TEMPLATE === 'scm_entrega_firmada_v1', 'Nombres fijos de las plantillas.');
foreach (['docs/whatsapp-entrega-firma-template.json', 'docs/whatsapp-entrega-firmada-template.json'] as $templateFile) {
  $definition = json_decode((string) file_get_contents(dirname(__DIR__) . '/' . $templateFile), true, 512, JSON_THROW_ON_ERROR);
  $body = mb_strtolower((string) $definition['components'][0]['text'], 'UTF-8');
  preg_match_all('/\{\{\d+\}\}/', $body, $vars);
  $assert($definition['category'] === 'UTILITY' && count(array_unique($vars[0])) === 4 && !preg_match('/código|codigo|verific|documento de identidad|número de documento|contraseña|inicio de sesión/u', $body), 'La plantilla ' . $templateFile . ' es de Utilidad, con 4 variables y sin palabras de autenticación.');
}
$actRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$assert($actRow['estado_firma'] === DeliverySignature::SENT && $actRow['firmante_documento'] === '123.456' && $actRow['enviado_por'] === 'Funcionario QA', 'El acta queda Enviada con su firmante.');
$assert(str_contains((string) $db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_acta_entrega = ? ORDER BY _ID DESC LIMIT 1", [(string) $actId]), 'Se envió el acta de entrega #' . $actId . ' a firma a Pedro Pérez'), 'Historial del envío.');
$status = $call('deliverySignatureStatus', 'acta', $actRow);
$assert($status['sent'] && !$status['changed'], 'Recién enviada no está cambiada.');
$_POST = ['observaciones' => 'Llave adicional entregada', 'fecha_entrega' => '2026-12-12T16:10'] + $actPost;
$editResult = $call('deliveryActUpdate', $call('deliveryActContext', 900), $actId);
$actRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$assert($db->getVar('SELECT fecha_entrega FROM wp_jet_cct_inventario WHERE _ID = 31') === (string) DeliveryDate::parse('2026-12-12T16:10') && str_contains($call('renderDeliveryActPanel', $call('deliveryActContext', 900), 'list', 0), '12 de diciembre de 2026, 4:10 p. m.'), 'Editar la hora la cambia también en el inventario y se ve en el listado.');
// Editar un acta que espera firma le reenvía sola la versión nueva: nadie firma una copia vieja.
$assert(str_contains($editResult['message'], 'se reenvió la versión nueva') && !$call('deliverySignatureStatus', 'acta', $actRow)['changed'] && $lastUrl()['id'] !== $first['id'], 'Editar el acta enviada la reenvía con los cambios: ' . $editResult['message']);
try { $signService->publicRow($first['id'], $first['token']); $assert(false, 'Tras editar, el enlace anterior ya no sirve.'); } catch (DomainException $error) { $assert(str_contains($error->getMessage(), 'ya no está vigente'), $error->getMessage()); }
$beforeResend = $lastUrl();
$list = $call('renderDeliveryActPanel', $call('deliveryActContext', 900), 'list', 0);
$assert(str_contains($list, 'Pendiente de firma') && str_contains($list, 'data-esign-open="resend"') && str_contains($list, 'data-esign-void') && !str_contains($list, 'Se editó después de enviarlo a firma'), 'Enviada: reenviar y anular, sin aviso de cambios (ya se reenvió).');

// Reenviar: enlace nuevo con el contenido actual; el anterior deja de servir.
$_POST = ['firmante_nombre' => 'Pedro Pérez', 'firmante_documento' => '123.456', 'firmante_correo' => 'pedro@example.test', 'firmante_rol' => DeliverySignature::ROLE_TENANT, 'canales' => ['email']];
$result = $call('deliverySignatureSend', 'acta', $actRow, $ticketRow);
$link = $lastUrl();
$assert(str_contains($result['message'], 'Reenviado') && $link['id'] !== $first['id'] && $link['id'] !== $beforeResend['id'] && !$call('deliverySignatureStatus', 'acta', $actRow)['changed'], 'Reenviada con el contenido actual.');
try {
  $signService->publicRow($first['id'], $first['token']);
  $assert(false, 'El enlace anterior ya no sirve.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'ya no está vigente'), $error->getMessage());
}
try {
  $signService->publicRow($link['id'], str_repeat('a', 64));
  $assert(false, 'Un token falso no abre.');
} catch (DomainException) {
}
$signRow = $signService->publicRow($link['id'], $link['token']);
$payload = $signService->payloadOf($signRow);
$page = $signService->document($signRow, $payload, '<form data-acta-sign-form></form>', static fn(int $id): string => 'https://panel.test/inventario.php?numero=' . $id);
$assert(str_contains($page, 'Acta de entrega #' . $actId) && str_contains($page, 'Llave adicional entregada') && str_contains($page, 'data-acta-sign-form') && !str_contains($page, 'PISTA DE AUDITORÍA') && !str_contains($page, 'data-scm-print'), 'La página de firma muestra la copia enviada y el formulario.');
$assert($signService->verificationChannels($signRow) === ['email' => 'Correo: pe***@example.test'], 'El código solo va al contacto guardado (WhatsApp necesita la plantilla de código).');

// Código y firma.
try {
  $signService->sign($link['id'], $link['token'], ['accepted' => '1', 'signature_name' => 'Pedro Pérez', 'document' => '123456', 'otp_code' => '000000', 'document_hash' => $signRow['payload_hash']], '127.0.0.1', 'QA');
  $assert(false, 'Sin código vigente no firma.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'vigente'), $error->getMessage());
}
$code = $signService->requestCode($link['id'], $link['token'], 'email');
$otp = end($sent);
$assert($code['queued'] && $otp['event'] === 'otp' && preg_match('/^\d{6}$/', (string) $otp['code']) === 1, 'Código enviado al correo.');
try {
  $signService->sign($link['id'], $link['token'], ['accepted' => '1', 'signature_name' => 'Otro Nombre', 'document' => '123456', 'otp_code' => $otp['code'], 'document_hash' => $signRow['payload_hash']], '127.0.0.1', 'QA');
  $assert(false, 'Con otro nombre no firma.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'exactamente'), $error->getMessage());
}
try {
  $signService->sign($link['id'], $link['token'], ['accepted' => '1', 'signature_name' => 'Pedro Pérez', 'document' => '123456', 'otp_code' => $otp['code'] === '111111' ? '222222' : '111111', 'document_hash' => $signRow['payload_hash']], '127.0.0.1', 'QA');
  $assert(false, 'Con otro código no firma.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'Código incorrecto'), $error->getMessage());
}
$signed = $signService->sign($link['id'], $link['token'], ['accepted' => '1', 'signature_name' => 'pedro pérez', 'document' => '123456', 'otp_code' => $otp['code'], 'document_hash' => $signRow['payload_hash']], '127.0.0.1', 'QA');
$assert($signed['status'] === 'firmado' && $signService->pdf($signed) === '%PDF-falso Acta de entrega #' . $actId, 'Firmada con su PDF verificado.');
$copy = end($sent);
$assert($copy['event'] === 'signed' && str_ends_with((string) $copy['url'], '&format=pdf') && $copy['to'] === 'pedro@example.test', 'Le llega su copia firmada.');
$actRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$assert($actRow['estado_firma'] === DeliverySignature::SIGNED && (int) $actRow['fecha_firma'] > 0 && str_contains((string) $actRow['pdf_firmado'], 'entrega-firma.php?id=' . $link['id'] . '&format=pdf'), 'El acta queda Firmada con el enlace a su PDF.');
$assert(str_contains((string) $db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE nombre = 'Firma electrónica' ORDER BY _ID DESC LIMIT 1"), 'firmado electrónicamente por pedro pérez (documento 123456)'), 'Historial de la firma.');
$certificate = $signService->document($signed, $payload);
$assert(str_contains($certificate, 'PISTA DE AUDITORÍA') && str_contains($certificate, 'Documento enviado para firma por Funcionario QA') && str_contains($certificate, 'IP: 127.0.0.1') && str_contains($certificate, 'Huella del documento'), 'Certificado de la firma con su auditoría.');
$assert(str_contains($certificate, 'Código <strong>' . $otp['code'] . '</strong> enviado por correo electrónico a pedro@example.test') && str_contains($certificate, 'Código ' . $otp['code'] . ' validado') && str_contains($certificate, 'PISTA DE AUDITORÍA (hora de Colombia)') && (json_decode((string) $signed['signed_json'], true)['verification']['code'] ?? '') === $otp['code'], 'El código usado queda en la evidencia y en la auditoría, con el contacto y la hora de Colombia.');
$assert($signService->sign($link['id'], $link['token'], [], '127.0.0.1', 'QA')['status'] === 'firmado', 'Firmar de nuevo no cambia nada.');
$tampered = ['signed_pdf' => '%PDF-otro'] + $signed;
try {
  $signService->pdf($tampered);
  $assert(false, 'Un PDF alterado no se entrega.');
} catch (DomainException) {
}
$list = $call('renderDeliveryActPanel', $call('deliveryActContext', 900), 'list', 0);
$assert(str_contains($list, 'Firma: Firmado') && str_contains($list, 'Ver PDF firmado') && !str_contains($list, 'data-esign-open') && !str_contains($list, 'data-esign-void'), 'Firmada: solo ver el PDF.');
$assert(!str_contains($list, 'data-delivery-act-edit-btn') && str_contains($list, 'acta-entrega.php?numero=' . $actId) && str_contains($list, 'data-scm-copy-link'), 'Firmada: sin Editar; Ver abre la vista nativa y se puede copiar el vínculo firmado.');
try {
  $call('deliveryActUpdate', $call('deliveryActContext', 900), $actId);
  $assert(false, 'Un acta firmada no se edita.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'ya fue firmada'), $error->getMessage());
}
try {
  $_POST = ['firmante_nombre' => 'Pedro Pérez', 'firmante_documento' => '123456', 'firmante_correo' => 'pedro@example.test', 'canales' => ['email']];
  $call('deliverySignatureSend', 'acta', $actRow, $ticketRow);
  $assert(false, 'Un acta firmada no se reenvía.');
} catch (DomainException) {
}

// Inventario: enviar y anular el envío; el enlace deja de servir.
$inventoryRow = $db->getRow('SELECT * FROM wp_jet_cct_inventario WHERE _ID = 31');
$_POST = ['firmante_nombre' => 'Pedro Pérez', 'firmante_documento' => '123456', 'firmante_correo' => 'pedro@example.test', 'canales' => ['email']];
$assert($inventoryRow['registro_fotografico'] === 'No asignado' && !str_contains($call('renderDeliverySignatureBlock', 'inventario', $inventoryRow), 'falta asignar'), 'Lo que el contrato ya tiene asignado no bloquea el envío.');
$call('deliverySignatureSend', 'inventario', $inventoryRow, $ticketRow);
$inventoryLink = $lastUrl();
$assert($db->getVar('SELECT registro_fotografico FROM wp_jet_cct_inventario WHERE _ID = 31') === 'https://drive.google.com/drive/folders/contrato-796' && str_contains((string) $db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_inventario = '31' ORDER BY _ID DESC LIMIT 1"), 'se tomaron del contrato: registro fotográfico'), 'Al enviarlo, el registro fotográfico en «No asignado» se toma del contrato.');
$inventoryRow = $db->getRow('SELECT * FROM wp_jet_cct_inventario WHERE _ID = 31');
$assert($db->getVar('SELECT se_envio FROM wp_jet_cct_inventario WHERE _ID = 31') === 'Si', 'El inventario queda marcado como enviado.');
try {
  $_POST = ['motivo' => 'x'];
  $call('deliverySignatureVoid', 'inventario', $inventoryRow, $ticketRow);
  $assert(false, 'Anular pide motivo.');
} catch (DomainException) {
}
$_POST = ['motivo' => 'Se cambió el arrendatario'];
$call('deliverySignatureVoid', 'inventario', $inventoryRow, $ticketRow);
$assert($db->getVar('SELECT estado_firma FROM wp_jet_cct_inventario WHERE _ID = 31') === DeliverySignature::WITHDRAWN && $call('deliverySignatureStatus', 'inventario', $db->getRow('SELECT * FROM wp_jet_cct_inventario WHERE _ID = 31'))['state'] === DeliverySignature::WITHDRAWN, 'Envío anulado.');
try {
  $signService->publicRow($inventoryLink['id'], $inventoryLink['token']);
  $assert(false, 'El enlace anulado ya no sirve.');
} catch (DomainException) {
}
// Vista nativa del acta (reemplaza acta-de-entrega de WordPress).
$actView = new \SCM\Modules\DeliveryAct\DeliveryActPublicView($db, static fn(int $id): string => 'https://panel.test/inventario.php?numero=' . $id . '&sig=x');
$actHtml = (string) $actView->render((int) $actRow['_ID'])['content'];
foreach (['Acta de entrega #' . $actRow['_ID'], '12 de diciembre de 2026, 4:10 p. m.', 'Pedro Pérez', 'Llave adicional entregada', 'Lectura inicial', '32516', 'Firmada electrónicamente', 'inventario.php?numero=31', 'Acta de entrega realizada por SKC SuCasa Inmobiliaria', 'Quien recibe'] as $needle) {
  $assert(str_contains($actHtml, $needle), 'Falta en la vista del acta: ' . $needle);
}
$assert(!str_contains($actHtml, 'data-scm-print'), 'La vista del acta no repite el botón Imprimir: lo pone la página.');
$db->update('wp_jet_cct_actas_de_entrega', ['sucursal' => 'SUCURSAL-OCULTA'], ['_ID' => (int) $actRow['_ID']]);
$assert(!str_contains((string) $actView->render((int) $actRow['_ID'])['content'], 'SUCURSAL-OCULTA'), 'La vista del acta no muestra la sucursal.');
$assert(!str_contains($actHtml, 'Fecha de corte</span><strong>-'), 'Sin fecha de corte no sale la fila.');
$assert($actView->render(99999)['status'] === 404 && $actView->render(0)['status'] === 400, 'Acta inexistente o número inválido.');
$signedActUrl = \SCM\App\SuCasaControlServiciosInmobiliarios::signedDeliveryActPublicUrl(7);
parse_str((string) parse_url($signedActUrl, PHP_URL_QUERY), $actQuery);
$assert(str_contains($signedActUrl, 'acta-entrega.php?numero=7') && \SCM\App\SuCasaControlServiciosInmobiliarios::deliveryActPublicSignatureValid(7, (int) $actQuery['expires'], (string) $actQuery['sig']) && !\SCM\App\SuCasaControlServiciosInmobiliarios::deliveryActPublicSignatureValid(8, (int) $actQuery['expires'], (string) $actQuery['sig']), 'Enlace firmado del acta, que no sirve para otro número.');

// Firmado en el proceso anterior (bin/firmas-anteriores.php): estado_firma = Firmado sin envío propio.
$legacyAct = ['_ID' => 5000, 'estado_firma' => DeliverySignature::SIGNED, 'arrendatario' => 'Antes', 'cedula_arrendatario' => '9876543', 'correo_arrendatario' => 'antes@example.test'];
$legacyStatus = $call('deliverySignatureStatus', 'acta', $legacyAct);
$assert($legacyStatus['legacy'] && $legacyStatus['signed'] && $legacyStatus['state'] === DeliverySignature::SIGNED && $legacyStatus['row'] === null, 'Lo firmado en el proceso anterior cuenta como firmado.');
$legacyBlock = $call('renderDeliverySignatureBlock', 'acta', $legacyAct);
$assert(str_contains($legacyBlock, 'Firma: Firmado (proceso anterior)') && !str_contains($legacyBlock, 'data-esign-open') && !str_contains($legacyBlock, 'Ver PDF firmado'), 'Firmado antes: sin enviar ni PDF del panel.');
$assert($call('deliverySignatureLocked', $legacyAct) && DeliverySignature::wasSent($legacyAct), 'Firmado antes: no se edita ni elimina y habilita el acta.');
try {
  $signService->send('acta', $legacyAct, ['_ID' => 900], ['nombre' => 'Antes', 'documento' => '9876543', 'correo' => 'antes@example.test', 'celular' => '', 'rol' => DeliverySignature::ROLE_TENANT], ['email'], ['name' => 'QA']);
  $assert(false, 'Lo firmado antes no se vuelve a enviar.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'proceso anterior'), $error->getMessage());
}
$assert(!$call('deliverySignatureStatus', 'acta', ['_ID' => 5001])['legacy'], 'Sin estado no es firmado antes.');

// Enlace abierto dentro de WhatsApp: se avisa y se ofrece abrirlo en el navegador del teléfono.
$androidWhatsApp = 'Mozilla/5.0 (Linux; Android 14; SM-A546E; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0 Mobile Safari/537.36 WhatsApp/2.24';
$iphoneApp = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148';
$assert(InAppBrowser::detect($androidWhatsApp) === 'whatsapp' && InAppBrowser::detect($iphoneApp) === 'app' && InAppBrowser::detect('Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1') === '' && InAppBrowser::detect('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36') === '', 'Detecta el navegador interno de WhatsApp y de otras apps, no Chrome ni Safari.');
$link = 'https://panel.test/entrega-firma.php?id=2&token=abc';
$assert(str_starts_with(InAppBrowser::externalUrl($link, $androidWhatsApp), 'intent://panel.test/entrega-firma.php?id=2&token=abc#Intent;scheme=https;package=com.android.chrome;') && InAppBrowser::externalUrl($link, $iphoneApp) === 'x-safari-https://panel.test/entrega-firma.php?id=2&token=abc' && InAppBrowser::externalUrl($link, 'Mozilla/5.0 (Windows NT 10.0)') === $link, 'Abrir en Chrome (Android) o Safari (iPhone).');
$banner = InAppBrowser::banner($link, $androidWhatsApp);
$assert(str_contains($banner, 'class="scm-inapp"') && str_contains($banner, 'dentro de WhatsApp') && str_contains($banner, 'href="intent://panel.test/') && InAppBrowser::banner($link, 'Mozilla/5.0 (Windows NT 10.0)') === '', 'Aviso con «Abrir en el navegador» solo dentro de la app.');
$otpAt = 1797000000; // 3:20 p. m. en Colombia
$otpText = InAppBrowser::otpStatus(json_encode(['queued' => true, 'channel' => 'whatsapp', 'last_request' => $otpAt, 'expires_at' => $otpAt + 600]), $otpAt + 60);
$assert(str_contains($otpText, 'Ya te enviamos un código por WhatsApp') && str_contains($otpText, 'vence a las') && InAppBrowser::otpStatus(json_encode(['queued' => true, 'expires_at' => $otpAt]), $otpAt + 1) === '' && InAppBrowser::otpStatus(null) === '', 'Al volver a abrir el enlace se dice que el código ya se envió (solo si sigue vigente): ' . $otpText);

// Contrato, inmueble SIMI y registro fotográfico en «No asignado»: no se envía a firma (ni se completa sin contrato).
$unassigned = ['_ID' => 5002, 'contrato' => 'No asignado', 'inmueble' => '10670', 'registro_fotografico' => 'No asignado', 'arrendatario' => 'Pedro Pérez'];
$assert(DeliverySignature::missingAssignment($unassigned) === ['el contrato', 'el registro fotográfico'] && DeliverySignature::missingAssignment(['contrato' => '859', 'inmueble' => ' no asignada ', 'registro_fotografico' => 'asignar']) === ['el inmueble SIMI', 'el registro fotográfico'] && DeliverySignature::missingAssignment(['contrato' => '859', 'inmueble' => '10670', 'registro_fotografico' => 'https://drive.google.com/x']) === [], 'Detecta lo que está en «No asignado» o vacío.');
$unassignedBlock = $call('renderDeliverySignatureBlock', 'inventario', $unassigned);
$assert(str_contains($unassignedBlock, 'data-esign-open="send" data-esign-id="5002" disabled') && str_contains($unassignedBlock, 'falta asignar el contrato y el registro fotográfico'), 'El botón Enviar a firma queda desactivado con el aviso de lo que falta.');
foreach (['deliverySignatureSend' => [$unassigned, $ticketRow], 'deliverySignatureOperation' => ['sign_form', $unassigned, $ticketRow]] as $method => $args) {
  try {
    $_POST = ['firmante_nombre' => 'Pedro Pérez', 'firmante_documento' => '123456', 'firmante_correo' => 'pedro@example.test', 'canales' => ['email']];
    $call($method, 'inventario', ...$args);
    $assert(false, $method . ': con «No asignado» no se envía a firma.');
  } catch (DomainException $error) {
    $assert(str_contains($error->getMessage(), 'Inventario #5002 no se puede enviar a firma: falta asignar el contrato y el registro fotográfico'), $error->getMessage());
  }
}
try {
  $signService->send('acta', $unassigned, $ticketRow, DeliverySignature::receiver(['arrendatario' => 'Pedro Pérez', 'cedula_arrendatario' => '123456', 'correo_arrendatario' => 'pedro@example.test']), ['email'], ['name' => 'QA']);
  $assert(false, 'El servicio tampoco envía con «No asignado».');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'Acta de entrega #5002 no se puede enviar a firma'), $error->getMessage());
}
// Hoja tipo documento (como el acta de satisfacción): encabezado, contenido, firma y huella dentro de la misma hoja.
$assert(str_contains($page, 'class="scm-acta-receipt scm-delivery-doc"') && str_contains($page, 'ACTA DE ENTREGA #' . $actId) && str_contains($page, 'Pendiente de firma de Pedro Pérez') && str_contains($page, 'NIT 900623242-4'), 'Documento de firma con la hoja del acta de satisfacción.');

// Vista pública (acta-entrega.php / inventario.php) en la misma hoja: estado y certificado de la firma propia.
$publicSheet = $signService->publicSheet('acta', $actId, '<p>Contenido del acta</p>');
$assert(str_contains($publicSheet, 'class="scm-acta-receipt scm-delivery-doc"') && str_contains($publicSheet, 'ACTA DE ENTREGA #' . $actId) && str_contains($publicSheet, 'Firmado electrónicamente por') && str_contains($publicSheet, 'PISTA DE AUDITORÍA') && str_contains($publicSheet, 'Contenido del acta'), 'La vista pública del acta firmada sale en la hoja con su certificado.');
$plainSheet = $signService->publicSheet('inventario', 999, '<p>x</p>');
$assert(str_contains($plainSheet, 'INVENTARIO DEL INMUEBLE #999') && !str_contains($plainSheet, 'scm-acta-receipt-state') && !str_contains($plainSheet, 'PISTA DE AUDITORÍA'), 'Sin envío a firma: la hoja sin estado ni certificado.');

// Firma el delegado escrito al enviar: queda como delegado del documento y del contrato que apunta a él (antes de la copia).
$base = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = ?', [$actId]);
$clone = ['_ID' => 7001, 'estado_firma' => '', 'firmante_nombre' => '', 'firmante_rol' => '', 'tiene_delegado' => 'Si', 'delegado' => 'Armando Viejo', 'cedula_delegado' => '111', 'correo_delegado' => 'viejo@example.test', 'celular_delegado' => '3000000000', 'id_contrato' => '796'] + $base;
$db->insert('wp_jet_cct_actas_de_entrega', $clone);
$pdo->exec("UPDATE wp_jet_cct_contratos_arrendamiento SET id_acta_entrega = '7001' WHERE _ID = 796");
$_POST = ['firmante_nombre' => 'Carlos Nuevo', 'firmante_documento' => '1004281924', 'firmante_correo' => 'carlos@example.test', 'firmante_celular' => '3003501106', 'firmante_rol' => DeliverySignature::ROLE_DELEGATE, 'canales' => ['email']];
$call('deliverySignatureSend', 'acta', $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001'), $ticketRow);
$cloneRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001');
$contractRow = $db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 796');
$assert($cloneRow['delegado'] === 'Carlos Nuevo' && $cloneRow['cedula_delegado'] === '1004281924' && $cloneRow['correo_delegado'] === 'carlos@example.test' && $cloneRow['celular_delegado'] === '3003501106' && $cloneRow['tiene_delegado'] === 'Si', 'El delegado escrito al reenviar queda en el acta.');
$assert($contractRow['delegado'] === 'Carlos Nuevo' && $contractRow['documento_delegado'] === '1004281924' && $contractRow['celular_delegado'] === '3003501106', 'Y en el contrato que apunta a esa acta.');
$assert(!$call('deliverySignatureStatus', 'acta', $cloneRow)['changed'], 'La copia que se firma ya lleva el delegado nuevo (no queda como editada).');
$assert(str_contains((string) $db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_acta_entrega = '7001' ORDER BY _ID DESC LIMIT 1"), 'Se actualizaron los datos del delegado en el acta de entrega #7001 y en el contrato'), 'Historial del cambio de delegado.');
// Editar el delegado del acta después de enviarla: el reenvío ofrece el delegado del acta, no el firmante anterior.
$pdo->exec("UPDATE wp_jet_cct_actas_de_entrega SET delegado = 'Carla Editada', cedula_delegado = '222333' WHERE _ID = 7001");
$receiver = DeliverySignature::receiver($db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001'));
$assert($receiver['nombre'] === 'Carla Editada' && $receiver['documento'] === '222333' && $receiver['rol'] === DeliverySignature::ROLE_DELEGATE, 'Tras editar el acta se ofrece el delegado del acta.');
$pdo->exec("UPDATE wp_jet_cct_actas_de_entrega SET tiene_delegado = 'No' WHERE _ID = 7001");
$assert(DeliverySignature::receiver($db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001'))['rol'] === DeliverySignature::ROLE_TENANT, 'Si ya no tiene delegado, se ofrece el arrendatario.');
// Si el contrato apunta a otra acta, no se toca; firmar como arrendatario no cambia el delegado.
$pdo->exec("UPDATE wp_jet_cct_contratos_arrendamiento SET id_acta_entrega = '1' WHERE _ID = 796");
$_POST['firmante_nombre'] = 'Otro Delegado';
$call('deliverySignatureSend', 'acta', $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001'), $ticketRow);
$assert($db->getVar('SELECT delegado FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001') === 'Otro Delegado' && $db->getVar('SELECT delegado FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 796') === 'Carlos Nuevo', 'Contrato de otra acta: no se toca.');
$_POST = ['firmante_nombre' => 'Pedro Pérez', 'firmante_documento' => '123456', 'firmante_correo' => 'pedro@example.test', 'firmante_rol' => DeliverySignature::ROLE_TENANT, 'canales' => ['email']];
$call('deliverySignatureSend', 'acta', $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001'), $ticketRow);
$assert($db->getVar('SELECT delegado FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001') === 'Otro Delegado', 'Firma el arrendatario: el delegado no cambia.');

// Aviso al consultor de entrega del caso: correo y WhatsApp con el inmueble, el arrendatario y el enlace del acta.
$consultantTicket = ['_ID' => 900, 'consultor_entrega' => 'Mónica Acuña', 'consultor_entrega_correo' => 'Monica@Example.test', 'consultor_entrega_celular' => '310 754 5514'];
$staffActor = ['name' => 'Funcionario QA', 'email' => 'qa@example.test', 'phone' => '3000000001', 'cargo' => 'Coordinador'];
$notice = $call('deliveryActConsultantMessage', $actId, $actRow, $consultantTicket, $staffActor);
$assert(is_array($notice) && $notice['email'] === 'monica@example.test' && $notice['phone'] === '310 754 5514' && str_contains($notice['subject'], 'Inmueble #' . $actRow['inmueble'] . ' entregado') && str_contains($notice['html'], 'Eres el consultor de entrega') && str_contains($notice['html'], 'Ver acta de entrega') && str_contains($notice['whatsapp'], 'ya fue entregado al arrendatario ' . $actRow['arrendatario']) && str_contains($notice['whatsapp'], 'acta-entrega.php') && !str_contains($notice['whatsapp'], "\n"), 'Aviso al consultor con el inmueble, el arrendatario y el enlace del acta.');
$assert($call('deliveryActConsultantMessage', $actId, $actRow, ['consultor_entrega' => 'Mónica', 'consultor_entrega_correo' => 'qa@example.test'], $staffActor) === null, 'Si el consultor registró el acta, no se le avisa.');
$assert($call('deliveryActConsultantMessage', $actId, $actRow, ['consultor_entrega' => '', 'consultor_entrega_correo' => 'x@example.test'], $staffActor) === null && $call('deliveryActConsultantMessage', $actId, $actRow, ['consultor_entrega' => 'Sin datos', 'consultor_entrega_correo' => 'no-es-correo', 'consultor_entrega_celular' => '123'], $staffActor) === null, 'Sin consultor o sin correo ni celular válidos, no hay aviso.');
$assert($call('deliveryActConsultantNotice', $actId, $actRow, ['consultor_entrega' => 'Mónica', 'consultor_entrega_correo' => 'qa@example.test'], $staffActor) === ['email' => 0, 'whatsapp' => 0], 'Sin aviso no se encola nada.');
// Las 7:00 p. m. de Colombia son medianoche UTC: no se leen como «solo el día» (antes salía el día siguiente sin hora).
$seven = DeliveryDate::parse('2026-12-18T19:00');
$assert(DeliveryDate::long($seven) === '18 de diciembre de 2026, 7:00 p. m.' && DeliveryDate::input($seven) === '2026-12-18T19:00' && DeliveryDate::long(DeliveryDate::parse('2026-12-18T00:00')) === '18 de diciembre de 2026, 12:00 a. m.', 'Hora de entrega a las 7:00 p. m. y a medianoche: ' . DeliveryDate::long($seven));
// La fecha de entrega y la revisión que el proceso copia al inventario no cuentan como «editado después de enviarlo».
$sentCopy = ['_ID' => '5', 'tipo_inventario' => 'Nuevo', 'fecha_entrega' => '100', 'id_revision_entrega' => ''];
$payloadCopy = ['record' => DeliverySignature::documentRecord($sentCopy) + ['_ID' => '5']];
$assert(DeliverySignature::sameContent('inventario', $payloadCopy, ['fecha_entrega' => '200', 'id_revision_entrega' => '9'] + $sentCopy) && !DeliverySignature::sameContent('inventario', $payloadCopy, ['tipo_inventario' => 'Anterior'] + $sentCopy) && !DeliverySignature::sameContent('acta', $payloadCopy, ['fecha_entrega' => '200'] + $sentCopy), 'Inventario: la fecha y la revisión copiadas no lo marcan como editado; en el acta la fecha sí cuenta.');
// Reenvío tras editar: manda lo editado, no el firmante del envío anterior.
$sentTenant = ['arrendatario' => 'Pedro', 'cedula_arrendatario' => '123', 'correo_arrendatario' => 'viejo@x.co', 'celular_arrendatario' => '3001112222', 'tiene_delegado' => 'No', 'delegado' => ''];
$typed = ['firmante_nombre' => 'Pedro', 'firmante_documento' => '123', 'firmante_correo' => 'tecleado@x.co', 'firmante_celular' => '3001112222', 'firmante_rol' => DeliverySignature::ROLE_TENANT];
$assert(DeliverySignature::receiverAfterEdit(['correo_arrendatario' => 'nuevo@x.co'] + $typed + $sentTenant, $sentTenant)['correo'] === 'nuevo@x.co', 'Se corrigió el correo del arrendatario: el reenvío va al correo nuevo.');
$assert(DeliverySignature::receiverAfterEdit(['observaciones' => 'x'] + $typed + $sentTenant, $sentTenant)['correo'] === 'tecleado@x.co', 'Sin tocar el correo, se conserva el escrito al enviar.');
$withDelegate = ['tiene_delegado' => 'Si', 'delegado' => 'Ana Delegada', 'cedula_delegado' => '999', 'correo_delegado' => 'ana@x.co', 'celular_delegado' => '3009990000'];
$afterAdd = DeliverySignature::receiverAfterEdit($withDelegate + $typed + $sentTenant, $sentTenant);
$assert($afterAdd['nombre'] === 'Ana Delegada' && $afterAdd['rol'] === DeliverySignature::ROLE_DELEGATE, 'Se agregó un delegado al editar: el reenvío le llega al delegado.');
$assert(DeliverySignature::receiverAfterEdit(['observaciones' => 'x'] + $withDelegate + $typed + $sentTenant, $withDelegate + $sentTenant)['rol'] === DeliverySignature::ROLE_TENANT, 'Si se eligió al arrendatario teniendo ya ese delegado, sigue el arrendatario.');
$assert(DeliverySignature::receiverAfterEdit(['delegado' => 'Beto'] + $withDelegate + ['firmante_nombre' => 'Ana Delegada', 'firmante_rol' => DeliverySignature::ROLE_DELEGATE] + $sentTenant, $withDelegate + $sentTenant)['nombre'] === 'Beto', 'Se cambió el delegado: le llega al nuevo.');
$assert(DeliverySignature::receiverAfterEdit(['firmante_nombre' => 'Ana Delegada', 'firmante_rol' => DeliverySignature::ROLE_DELEGATE] + $sentTenant, $withDelegate + $sentTenant)['rol'] === DeliverySignature::ROLE_TENANT, 'Se quitó el delegado: le llega al arrendatario.');
// De punta a punta: enviada al arrendatario, se edita el acta agregando un delegado y después se le quita y se corrige el correo.
$pdo->exec("UPDATE wp_jet_cct_actas_de_entrega SET id_ticket = '900', cct_status = 'publish', tiene_delegado = 'No' WHERE _ID = 7001");
$_POST = ['firmante_nombre' => 'Pedro Pérez', 'firmante_documento' => '1234567', 'firmante_correo' => 'pedro@example.test', 'firmante_rol' => DeliverySignature::ROLE_TENANT, 'canales' => ['email']];
$call('deliverySignatureSend', 'acta', $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001'), $ticketRow);
$_POST = ['tiene_delegado' => 'Si', 'delegado' => 'Daniela Delegada', 'cedula_delegado' => '5556667', 'correo_delegado' => 'daniela@example.test', 'celular_delegado' => '3014445555', 'fecha_entrega' => '2026-12-12T16:10'] + $actPost;
$editDelegate = $call('deliveryActUpdate', $call('deliveryActContext', 900), 7001);
$edited = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001');
$assert(str_contains($editDelegate['message'], 'se reenvió la versión nueva') && $edited['firmante_nombre'] === 'Daniela Delegada' && $edited['firmante_rol'] === DeliverySignature::ROLE_DELEGATE && $edited['firmante_correo'] === 'daniela@example.test' && in_array('daniela@example.test', array_column($sent, 'to'), true), 'Se agregó el delegado al editar el acta enviada: el reenvío le llega a él. ' . $editDelegate['message']);
$_POST = ['tiene_delegado' => 'No', 'correo_arrendatario' => 'pedro.nuevo@example.test', 'fecha_entrega' => '2026-12-12T16:10'] + $actPost;
$call('deliveryActUpdate', $call('deliveryActContext', 900), 7001);
$edited = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega WHERE _ID = 7001');
$assert($edited['firmante_rol'] === DeliverySignature::ROLE_TENANT && $edited['firmante_correo'] === 'pedro.nuevo@example.test', 'Se quitó el delegado y se corrigió el correo: el reenvío va al arrendatario, al correo nuevo.');
$resendForm = $call('renderDeliverySignatureForm', 'acta', ['tiene_delegado' => 'Si'] + array_intersect_key($withDelegate, array_flip(['delegado', 'cedula_delegado', 'correo_delegado', 'celular_delegado'])) + $edited, 'resend');
$assert(str_contains($resendForm, 'name="firmante_nombre" value="Ana Delegada"'), 'El formulario de reenvío también ofrece al delegado agregado después.');
echo "delivery-signature-check: OK\n";
