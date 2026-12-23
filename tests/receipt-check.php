<?php

declare(strict_types=1);

// Recibo nativo (docs/recibo-inmueble-nativo.md) sobre SQLite en memoria: revisión antes de la desocupación con su acta,
// acta de recibo, cobros (doble por amoblado, máximo 2), estados del caso y del contrato, ficha del inmueble, envío a
// firma y vistas. Los mensajes y el PDF son falsos: no se envía nada.

require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');
date_default_timezone_set('America/Bogota');
foreach (['SCM_BASE_URL' => 'https://panel.test', 'SCM_APP_SECRET' => str_repeat('k', 40), 'SCM_UPLOAD_MAX_BYTES' => 10485760, 'SCM_VERSION' => 'test', 'SCM_UPLOAD_PATH' => sys_get_temp_dir() . '/scm-receipt-test'] as $name => $value) {
  if (!defined($name)) define($name, $value);
}
if (!function_exists('esc_html')) { function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); } }
if (!function_exists('esc_attr')) { function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); } }

use SCM\Modules\DeliveryReview\DeliveryReviewForm;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Modules\Inventory\InventorySchema;
use SCM\Modules\ReceiptReview\ReceiptPublicView;
use SCM\Modules\ReceiptReview\ReceiptReviewData;
use SCM\Support\HistoryLinkMap;
use SCM\Support\ReceiptLinks;

$assert = static function (bool $ok, string $message): void {
  if (!$ok) { throw new RuntimeException($message); }
};

final class ReceiptMysqlishPdo extends PDO
{
  public static function rewrite(string $query): string
  {
    if (str_contains($query, 'information_schema.TABLES')) return "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1";
    if (preg_match('/^DESCRIBE `([^`]+)`$/', trim($query), $m)) return "SELECT name FROM pragma_table_info('" . $m[1] . "')";
    return $query;
  }
  public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare(self::rewrite($query), $options); }
  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
  {
    return $fetchMode === null ? parent::query(self::rewrite($query)) : parent::query(self::rewrite($query), $fetchMode, ...$fetchModeArgs);
  }
}

$pdo = new ReceiptMysqlishPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sign = 'estado_firma fecha_envio_firma fecha_firma pdf_firmado firmante_nombre firmante_documento firmante_correo firmante_celular firmante_rol enviado_por huella_firma';
$people = 'arrendatario cedula_arrendatario correo_arrendatario celular_arrendatario tiene_delegado delegado cedula_delegado correo_delegado celular_delegado propietario correo_propietario celular_propietario id_propietario id_arrendatario';
$base = '_ID cct_status cct_author_id cct_created cct_modified fecha arrendador creador email_creador celular_creador id_empleado coordinador email_coordinador celular_coordinador sucursal id_ticket id_inmueble id_contrato id_inventario contrato inmueble direccion tipo_de_inmueble tipo_negocio destinacion categoria registro_fotografico observaciones luz agua gas tiene_parqueadero tipo_parqueadero parqueaderos numero_parqueadero tiene_deposito depositos ' . $people;
$sectionCols = [];
$obsCols = [];
foreach (InventorySchema::sections() as $key => $section) {
  array_push($sectionCols, $key, $section['furniture']);
  array_push($obsCols, ReceiptReviewData::obsColumn($key), ReceiptReviewData::obsColumn($key, true));
}
$inventoryCols = '_ID cct_status cct_modified id_ticket id_contrato contrato inmueble direccion tipo_de_inmueble tipo_inventario categoria_inventario cantidad_pisos cantidad_habitaciones cantidad_banos tipos_espacios registro_fotografico ' . implode(' ', $sectionCols) . ' ' . $sign . ' se_envio';
$tables = [
  'jet_cct_tickets' => '_ID cct_modified id_ticket tema_ayuda estado estado_administrativo id_contrato contrato id_inmueble inmueble id_sucursal reportes tuvo_reporte fecha_actualizacion fecha id_revision_recibo id_acta_revision_desocupacion estado_rev_recibo estado_acta_desocupacion resultado_revision_recibo id_acta_recibo estado_acta_recibo id_arrendatario id_empleado departamento',
  'jet_cct_contratos_arrendamiento' => '_ID cct_modified contrato estado tipo id_inmueble inmueble direccion propietario correo_propietario celular_propietario arrendatario documento_arrendatario correo_arrendatario celular_arrendatario tiene_delegado delegado documento_delegado correo_delegado celular_delegado sucursal registro_fotografico id_inventario servicios_publicos luz medidor_luz lectura_inicial_luz lectura_final_luz agua medidor_agua lectura_inicial_agua lectura_final_agua gas medidor_gas lectura_inicial_gas lectura_final_gas tiene_parqueadero tipo_parqueadero parqueaderos numero_parqueadero tiene_deposito depositos tipo_inmueble id_arrendatario id_revision_recibo id_acta_revision_desocupacion id_acta_recibo fecha_recibo aseguradora',
  'jet_cct_inventario' => $inventoryCols,
  'jet_cct_revision_recibo' => $base . ' habitaciones banos detalle_espacios resultado_revision ' . implode(' ', $sectionCols) . ' ' . implode(' ', $obsCols),
  'jet_cct_actas_revision_desocupacion' => $base . ' id_revision detalle_espacios ' . implode(' ', $obsCols) . ' ' . $sign,
  'jet_cct_actas_de_recibo' => $base . ' fecha_recibo id_revision_recibo id_acta_revision es_cesion medidor_luz lectura_inicial_luz lectura_final_luz medidor_agua lectura_inicial_agua lectura_final_agua medidor_gas lectura_inicial_gas lectura_final_gas recibido_con_aseguradora aseguradora acta_manual ' . $sign,
  'jet_cct_sucursales' => '_ID nombre_contractual celular_contractual correo_contractual',
  'jet_cct_confi_sistema' => '_ID funcion valor',
  'jet_cct_historial_del_ticket' => '_ID cct_status cct_author_id cct_created cct_modified id_ticket fecha nombre correo celular respuesta id_revision_recibo id_acta_revision id_acta_recibo id_empleado',
  'jet_cct_historial_del_inmueble' => '_ID cct_status cct_author_id cct_created cct_modified id_empleado id_inmueble fecha tipo_reporte observacion funcionario id_ticket',
  'jet_cct_reportes_administrativos' => '_ID cct_status cct_author_id cct_created cct_modified id_ticket id_empleado creador fecha categoria descripcion valor transporte valor_mantenimiento valor_revision contrato id_contrato id_revision_recibo id_acta_recibo fue_pagado id_revision_correctiva',
  'jet_cct_revision_correctiva' => '_ID id_ticket id_empleado',
  'jet_cct_cotizacion_mantenimiento' => '_ID id_ticket',
  'jet_cct_funcionarios' => '_ID id_empleado nombre correo celular rol gestion id_cargo',
  'jet_rel_863' => '_ID created rel_id parent_rel parent_object_id child_object_id',
  'jet_cct_inmuebles' => '_ID codigo estado cct_modified id_contrato_arrendamiento id_ticket',
  'postmeta' => 'meta_id post_id meta_key meta_value',
  'posts' => 'ID post_type',
];
foreach ($tables as $name => $columns) {
  $cols = array_map(static fn(string $col): string => in_array($col, ['_ID', 'meta_id', 'ID'], true) ? "`{$col}` INTEGER PRIMARY KEY AUTOINCREMENT" : "`{$col}` TEXT", array_values(array_unique(explode(' ', $columns))));
  $pdo->exec('CREATE TABLE `wp_' . $name . '` (' . implode(', ', $cols) . ')');
}
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, estado_administrativo, id_contrato, contrato, id_inmueble, inmueble, id_sucursal, reportes, id_arrendatario) VALUES (950, '950', 'Recibo de inmuebles', 'Nuevo', 'Nuevo', '800', '700', '150900', '10700', '1', '0', '668')");
$pdo->exec("INSERT INTO wp_jet_cct_contratos_arrendamiento (_ID, contrato, estado, tipo, id_inmueble, inmueble, direccion, propietario, correo_propietario, arrendatario, documento_arrendatario, correo_arrendatario, celular_arrendatario, tiene_delegado, sucursal, registro_fotografico, id_inventario, servicios_publicos, agua, medidor_agua, lectura_inicial_agua, tiene_parqueadero, tiene_deposito, tipo_inmueble, id_arrendatario) VALUES (800, '700', 'Entregado', 'Nuevo', '150900', '10700', 'Calle 10 # 5-20', 'Olga Dueña', 'olga@example.test', 'Ana Inquilina', '1047387746', 'ana@example.test', '3001234567', 'No', '1', 'https://drive.google.com/drive/folders/entrega', '40', '" . serialize(['Agua']) . "', '685157', '99-7781', '120', 'No', 'No', 'Apartamento', '668')");
$sala = InventorySchema::rowsToStored([['d' => 'Puerta', 'c' => '1', 'm' => 'Madera', 'e' => 'Bueno', 'o' => ''], ['d' => 'Ventana', 'c' => '2', 'm' => 'Aluminio', 'e' => 'Regular', 'o' => 'Vidrio rayado']], 'sala');
$salaFurniture = InventorySchema::rowsToStored([['d' => 'Sofá', 'c' => '1', 'e' => 'Bueno', 'o' => '']], 'sala_muebles', false);
$electrical = InventorySchema::rowsToStored([['d' => 'Tomas', 'c' => '6', 'm' => 'Plástico', 'e' => 'Bueno', 'o' => ''], ['d' => 'Lámpara', 'c' => '1', 'm' => 'LED', 'e' => 'Bueno', 'o' => '', 'src' => 'sala']], 'electricos');
$balcon = InventorySchema::rowsToStored([['d' => 'Baranda', 'c' => '1', 'm' => 'Hierro', 'e' => 'Bueno', 'o' => '']], 'balcon');
$stmt = $pdo->prepare("INSERT INTO wp_jet_cct_inventario (_ID, cct_status, id_ticket, id_contrato, contrato, inmueble, direccion, tipo_de_inmueble, tipo_inventario, categoria_inventario, cantidad_pisos, cantidad_habitaciones, sala, sala_muebles, elementos_electricos, balcon) VALUES (40, 'publish', '500', '800', '700', '10700', 'Calle 10 # 5-20', 'Apartamento', 'Nuevo', 'Amoblado', '1', '2', ?, ?, ?, ?)");
$stmt->execute([$sala, $salaFurniture, $electrical, $balcon]);
$pdo->exec("INSERT INTO wp_jet_cct_sucursales (_ID, nombre_contractual, celular_contractual, correo_contractual) VALUES (1, 'Coordinador Contractual', '3145965047', 'contractual@example.test')");
$pdo->exec("INSERT INTO wp_jet_cct_funcionarios (_ID, id_empleado, nombre, correo, celular) VALUES (7, '2706', 'Funcionario QA', 'qa@example.invalid', '3001112233')");
foreach (['salario' => '1300000', 'dias_trabajo' => '30', 'porcentaje_smlmv_entre_rec' => '1.31', 'valor_transporte' => '4000', 'acta_hasta_pronto' => 'https://example.test/hasta-pronto.png'] as $key => $value) {
  $pdo->prepare('INSERT INTO wp_jet_cct_confi_sistema (funcion, valor) VALUES (?, ?)')->execute([$key, $value]);
}
$pdo->exec("INSERT INTO wp_posts (ID, post_type) VALUES (150900, 'inmuebles')");
foreach (['recibos' => '1', 'arrendatario' => 'Ana Inquilina', 'contrato' => '700', 'id_arrendatario' => '668'] as $key => $value) {
  $pdo->prepare('INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (150900, ?, ?)')->execute([$key, $value]);
}
$pdo->exec("INSERT INTO wp_jet_rel_863 (rel_id, parent_object_id, child_object_id) VALUES ('863', '668', '150900')");
$pdo->exec("INSERT INTO wp_jet_cct_inmuebles (_ID, codigo, estado) VALUES (70, '150900', 'Arrendado'), (71, '150901', 'Arrendado'), (72, '150902', 'Vendido')");
$pdo->exec("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (150900, 'estado', 'Arrendado')");

$db = new \SCM\Core\Database($pdo, 'wp_');
\SCM\Core\App::init($db, new \SCM\Core\Auth($db), new \SCM\Core\Csrf(SCM_APP_SECRET), new \SCM\Core\Settings($db, true));
$_SESSION = ['scm_logged_in' => true, 'scm_user' => 'Funcionario QA', 'scm_user_id' => 7, 'scm_employee_id' => '2706', 'scm_last_activity' => time()];
$app = new \SCM\App\SuCasaControlServiciosInmobiliarios($db);
$call = static fn(string $method, ...$args) => (new ReflectionMethod($app, $method))->invoke($app, ...$args);
$pdo->exec('CREATE TABLE wp_scm_delivery_signatures (id INTEGER PRIMARY KEY AUTOINCREMENT, doc TEXT, record_id INTEGER, ticket_id INTEGER, status TEXT, signer_name TEXT, signer_document TEXT, signer_email TEXT, signer_phone TEXT, signer_role TEXT, channels TEXT, payload_json TEXT, payload_hash TEXT, token_nonce TEXT, expires_at INTEGER, otp_json TEXT, delivery_json TEXT, signed_at INTEGER, signed_json TEXT, signed_pdf BLOB, pdf_hash TEXT, pdf_hmac TEXT, voided_at INTEGER, void_note TEXT, voided_by_name TEXT, created_by_id TEXT, created_by_name TEXT, created_at INTEGER, updated_at INTEGER)');
$sent = [];
$signService = new DeliverySignature($db, SCM_APP_SECRET, SCM_BASE_URL, static function (string $channel, string $to, array $message) use (&$sent): int {
  $sent[] = ['channel' => $channel, 'to' => $to] + $message;
  return 1;
}, static fn(array $row, array $payload): string => '%PDF-falso ' . $payload['number']);
(new ReflectionProperty($app, 'deliverySignatureServiceInstance'))->setValue($app, $signService);

// 1. Espacios del inventario: los eléctricos copiados de otro espacio no se repiten; el balcón (que el CCT anterior no
// tenía) también sale.
$context = $call('receiptContext', 950);
$assert((int) $context['inventory']['_ID'] === 40, 'Toma el inventario del contrato.');
$spaces = ReceiptReviewData::spaces($context['inventory']);
$keys = array_column($spaces, 'key');
$assert(in_array('balcon', $keys, true) && in_array('sala', $keys, true) && in_array('elementos_electricos', $keys, true), 'Espacios con filas: ' . json_encode($keys));
$electricalRows = $spaces[array_search('elementos_electricos', $keys, true)]['rows'];
$assert(count($electricalRows) === 1 && $electricalRows[0]['d'] === 'Tomas', 'Sin la copia de la lámpara de la sala.');

// 2. Formulario: con inventario sale la revisión con el estado final de cada elemento; amoblado: paso de muebles.
$form = $call('renderReceiptReviewPanel', $context, 'new', 0);
$assert(str_contains($form, 'data-receipt-review-form') && str_contains($form, 'name="espacios[sala][f][1]"') && str_contains($form, 'data-prev-step="muebles"') && str_contains($form, 'name="espacios[sala][mf][0]"') && str_contains($form, 'data-receipt-same'), 'Formulario de la revisión con estado final, muebles y «Todo igual».');
$assert(str_contains($form, 'value="Ana Inquilina"') && str_contains($form, 'name="con_transporte"'), 'Trae al arrendatario y pide el transporte.');
$assert(str_contains($form, 'type="radio" name="espacios[sala][f][1]" value="Malo" required') && str_contains($form, 'data-receipt-initial="Regular"') && !str_contains($form, 'scm-receipt-table') && str_contains($form, 'scm-svc-look'), 'Cada elemento es una fila con su estado final en botones (no tabla con lista).');
$assert(str_contains($form, 'required data-service-rule="id"'), 'Los números de los servicios de la revisión se validan en el navegador.');
$assert(!str_contains($form, 'name="fecha"') && str_contains($form, 'se registran solas al guardar'), 'Al crear la revisión, la fecha y hora no se piden: se toman al guardar.');

$reviewPost = [
  'fecha' => '2026-12-17T10:30', 'registro_fotografico' => 'https://drive.google.com/drive/folders/recibo',
  'tiene_parqueadero' => 'No', 'tiene_deposito' => 'No', 'tiene_delegado' => 'No',
  'arrendatario' => 'Ana Inquilina', 'cedula_arrendatario' => '1047387746', 'correo_arrendatario' => 'ana@example.test', 'celular_arrendatario' => '3001234567',
  'servicios_publicos' => ['Agua'], 'agua' => '685157', 'resultado_revision' => 'Requiere intervencion', 'observaciones' => '', 'con_transporte' => 'Si',
  'espacios' => [
    'sala' => ['f' => ['Bueno', 'Malo'], 'obs' => 'Ventana rota', 'mf' => ['Regular'], 'mobs' => 'Sofá manchado'],
    'elementos_electricos' => ['f' => ['Bueno'], 'obs' => ''],
    'balcon' => ['f' => ['Bueno'], 'obs' => ''],
  ],
];
try {
  $_POST = array_replace_recursive($reviewPost, ['espacios' => ['sala' => ['f' => ['Bueno', '']]]]);
  $call('receiptReviewCreate', $context);
  $assert(false, 'Sin el estado final de todos los elementos no se guarda.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'Falta el estado final de «Ventana»'), $error->getMessage());
}

// 3. Revisión: revisión + acta, contrato Por recibir, caso en ejecución, cobro doble (amoblado) y envío a firma.
try {
  $_POST = ['agua' => 'xx'] + $reviewPost;
  $call('receiptReviewCreate', $context);
  $assert(false, 'La revisión no acepta la póliza de relleno.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'La póliza de agua no es un dato válido'), $error->getMessage());
}
$_POST = $reviewPost;
$before = time();
$result = $call('receiptReviewCreate', $context);
$after = time();
$review = $db->getRow('SELECT * FROM wp_jet_cct_revision_recibo LIMIT 1');
$act = $db->getRow('SELECT * FROM wp_jet_cct_actas_revision_desocupacion LIMIT 1');
$assert($review !== null && $act !== null && $act['id_revision'] === (string) $review['_ID'], 'Crea la revisión y su acta: ' . $result['message']);
$assert(str_contains((string) $review['sala'], 'estado_sala_final') && str_contains((string) $review['sala_muebles'], 'estado_sala_final_muebles') && $review['observaciones_encontradas_sala'] === 'Ventana rota' && $review['observaciones_encontradas_balcon'] === 'Ninguna', 'Columnas del JetForm con el estado final y lo encontrado.');
$assert((int) $review['fecha'] >= $before && (int) $review['fecha'] <= $after, 'La revisión guarda la hora en que se guarda (cuando termina), no la escrita.');
$detail = json_decode((string) $review['detalle_espacios'], true);
$assert(count($detail['espacios']) === 3 && $detail['espacios'][array_search('sala', array_column($detail['espacios'], 'key'), true)]['rows'][1]['f'] === 'Malo', 'Detalle completo en JSON.');
$assert($act['observaciones_encontradas_sala'] === 'Ventana rota' && $act['observaciones_encontradas_sala_muebles'] === 'Sofá manchado' && $review['resultado_revision'] === 'Requiere intervencion' && $review['observaciones'] === 'Ninguna', 'El acta lleva lo encontrado.');
$contract = $db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 800');
$ticket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 950');
$assert($contract['estado'] === 'Por recibir' && $contract['id_revision_recibo'] === (string) $review['_ID'] && $contract['registro_fotografico'] === 'https://drive.google.com/drive/folders/recibo', 'Contrato Por recibir con la revisión.');
$assert($ticket['estado'] === 'En proceso' && $ticket['estado_administrativo'] === 'En ejecucion' && $ticket['id_revision_recibo'] === (string) $review['_ID'] && $ticket['id_acta_revision_desocupacion'] === (string) $act['_ID'] && $ticket['resultado_revision_recibo'] === 'Requiere intervencion' && $ticket['reportes'] === '1', 'Caso en ejecución con la revisión y un reporte.');
$report = $db->getRow("SELECT * FROM wp_jet_cct_reportes_administrativos WHERE categoria = 'Revision antes de la desocupacion'");
$fee = \SCM\Modules\Inventory\InventoryBilling::fee(['salario' => '1300000', 'dias_trabajo' => '30', 'porcentaje_smlmv_entre_rec' => '1.31']);
$assert($report !== null && (int) $report['valor'] === $fee * 2 + 8000 && (int) $report['transporte'] === 8000 && str_contains($report['descripcion'], 'Cobro doble: amoblado') && $report['id_revision_recibo'] === (string) $review['_ID'], 'Reporte de la revisión, doble por amoblado: ' . json_encode($report));
$reviewActRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_revision_desocupacion LIMIT 1');
$assert($reviewActRow['estado_firma'] === DeliverySignature::SENT && count($sent) === 2 && $sent[0]['doc_label'] === 'Acta de revisión antes de la desocupación No. ' . $act['_ID'] && str_contains($result['message'], 'Enviado a firma: le llega a Ana Inquilina'), 'El acta de la revisión se envía a firma al arrendatario: ' . $result['message']);
$assert(str_contains((string) $db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_revision_recibo = ?", [(string) $review['_ID']]), 'revisión antes de la desocupación #' . $review['_ID']) && (int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble WHERE tipo_reporte = 'Revision de recibo'") === 1, 'Historial del caso y del inmueble.');
try {
  $_POST = $reviewPost;
  $call('receiptReviewCreate', $call('receiptContext', 950));
  $assert(false, 'Solo una revisión por caso.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'ya tiene la revisión'), $error->getMessage());
}

// 4. Vistas: informe con estado inicial y final; acta con lo encontrado; firma con la aceptación del recibo.
$view = new ReceiptPublicView();
$reviewHtml = $view->review($review);
$assert(!str_contains($reviewHtml, 'scm-corrective-public-grid"><div class="scm-corrective-public-grid') && str_contains($reviewHtml, '<h3>Agua</h3><div class="scm-corrective-public-grid"><div><span>Póliza</span>'), 'Cada servicio es una sola tabla (sin grilla dentro de otra, que la dejaba angosta).');
$assert(str_contains($reviewHtml, 'Estado final') && str_contains($reviewHtml, 'Ventana rota') && str_contains($reviewHtml, 'Baranda') && str_contains($reviewHtml, 'Ver inventario inicial') && str_contains($reviewHtml, 'Requiere intervencion'), 'Informe de la revisión.');
$actHtml = $view->reviewAct($reviewActRow);
$assert(str_contains($actHtml, 'Sofá manchado') && str_contains($actHtml, 'Ver revisión antes de la desocupación') && str_contains($actHtml, 'Quien entrega (arrendatario)'), 'Acta de la revisión con lo encontrado, la revisión y quien entrega.');
$assert(DeliverySignature::consent('acta_revision') === DeliverySignature::CONSENT_RECEIPT && DeliverySignature::consent('acta') === DeliverySignature::CONSENT && DeliverySignature::DOCS['acta_recibo']['process'] === 'recibo', 'La aceptación del recibo habla de quien entrega el inmueble.');
$doc = $signService->document($signService->current('acta_revision', (int) $act['_ID']), $signService->payloadOf($signService->current('acta_revision', (int) $act['_ID'])));
$assert(str_contains($doc, 'ACTA DE REVISIÓN ANTES DE LA DESOCUPACIÓN #' . $act['_ID']) && str_contains($doc, 'Ventana rota'), 'Página de firma del acta de la revisión en la hoja.');

// 5. Acta de recibo: sale con la revisión; cierra el caso como Recibido, contrato Recibido/Ex, inmueble sin arrendatario.
$context = $call('receiptContext', 950);
$actForm = $call('renderReceiptActPanel', $context, 'new', 0);
$assert(str_contains($actForm, 'data-receipt-act-form') && str_contains($actForm, 'name="fecha_recibo"') && str_contains($actForm, 'name="lectura_final_agua"') && str_contains($actForm, 'value="120"'), 'Formulario del acta con la hora y las lecturas.');
$assert(strpos($actForm, 'name="fecha_recibo"') > strpos($actForm, 'name="observaciones"') && str_contains($actForm, 'data-receipt-now'), 'La fecha y hora de recibo va al final y trae la hora actual.');
$_POST = [
  'fecha_recibo' => '2026-12-18T15:45', 'tiene_parqueadero' => 'No', 'tiene_deposito' => 'No', 'tiene_delegado' => 'No',
  'arrendatario' => 'Ana Inquilina', 'cedula_arrendatario' => '1047387746', 'correo_arrendatario' => 'ana@example.test', 'celular_arrendatario' => '3001234567',
  'servicios_publicos' => ['Agua'], 'agua' => '685157', 'medidor_agua' => '99-7781', 'lectura_inicial_agua' => '120', 'lectura_final_agua' => '', 'con_transporte' => 'No',
];
try {
  $call('receiptActCreate', $context);
  $assert(false, 'Sin la lectura final no se guarda.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'lectura final de agua'), $error->getMessage());
}
// Datos de relleno en los servicios marcados (0, x, xx…) no se aceptan.
foreach ([['lectura_final_agua' => '0'], ['lectura_final_agua' => 'xx'], ['medidor_agua' => 'x'], ['agua' => '000'], ['lectura_inicial_agua' => 'N/A']] as $bad) {
  $keep = $_POST;
  $_POST = $bad + ['lectura_final_agua' => '187'] + $_POST;
  try {
    $call('receiptActCreate', $context);
    $assert(false, 'Debe rechazar relleno: ' . json_encode($bad));
  } catch (DomainException $error) {
    $assert(str_contains($error->getMessage(), 'válid'), $error->getMessage());
  }
  $_POST = $keep;
}
$_POST['lectura_final_agua'] = '187';
$sent = [];
$actResult = $call('receiptActCreate', $context);
$receipt = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_recibo LIMIT 1');
$assert($receipt['fecha_recibo'] === (string) \SCM\Modules\DeliveryAct\DeliveryDate::parse('2026-12-18T15:45') && $receipt['id_revision_recibo'] === (string) $review['_ID'] && $receipt['id_acta_revision'] === (string) $act['_ID'] && $receipt['es_cesion'] === 'No', 'Acta con hora de recibo y sus vínculos: ' . $actResult['message']);
$ticket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 950');
$contract = $db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 800');
// Editar el acta: la tabla no tiene «servicios_publicos»; los servicios con datos salen marcados (antes salían todos
// desmarcados y guardar borraba sus datos).
$editForm = $call('renderReceiptActPanel', $call('receiptContext', 950), 'edit', (int) $receipt['_ID']);
$assert(preg_match('/value="Agua" checked/', $editForm) === 1 && !preg_match('/value="Gas" checked/', $editForm) && !str_contains($editForm, 'es_cesion'), 'Al editar, Agua sigue marcada y no se pregunta por cesión.');
// Caso cerrado o que no es de recibo: no se registran revisión ni acta nuevas.
foreach ([['estado' => 'Cerrado'], ['tema_ayuda' => 'Entrega de inmuebles']] as $change) {
  $closed = $call('receiptContext', 950);
  $closed['reviews'] = [];
  $closed['ticket'] = $change + $closed['ticket'];
  try {
    $call('receiptReviewCreate', $closed);
    $assert(false, 'Caso cerrado o de otro tema: no se crea la revisión.');
  } catch (DomainException $error) {
    $assert(str_contains($error->getMessage(), isset($change['estado']) ? 'ya está cerrado' : 'no es de recibo'), $error->getMessage());
  }
}
$assert($ticket['estado'] === 'Cerrado' && $ticket['estado_administrativo'] === 'Recibido' && $ticket['id_acta_recibo'] === (string) $receipt['_ID'] && $ticket['reportes'] === '2', 'Caso cerrado como Recibido con el segundo reporte.');
// Recibido sin cesión: vuelve a promoción, «Por publicar» en el panel comercial (CCT y post), con su historial.
$postMeta = static fn(int $post, string $key) => $db->getVar('SELECT meta_value FROM wp_postmeta WHERE post_id = ? AND meta_key = ? ORDER BY meta_id DESC LIMIT 1', [$post, $key]);
$assert($db->getVar("SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo = '150900'") === 'Por publicar' && $postMeta(150900, 'estado') === 'Por publicar' && $postMeta(150900, 'por-publicar-origen') === 'Recibido' && str_contains($actResult['message'], 'quedó Por publicar'), 'El inmueble recibido queda Por publicar: ' . $actResult['message']);
$assert(str_contains((string) $db->getVar("SELECT observacion FROM wp_jet_cct_historial_del_inmueble WHERE id_inmueble = '150900' AND tipo_reporte = 'Por publicar'"), 'quedó por publicar'), 'Queda en el historial del inmueble.');
$assert($call('receiptBackToPromotion', new \SCM\Support\SchemaInspector($db), $context, 150902, '', time()) === false && $db->getVar("SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo = '150902'") === 'Vendido', 'Un inmueble vendido no vuelve a promoción.');
$assert($contract['estado'] === 'Recibido' && $contract['tipo'] === 'Ex' && $contract['lectura_final_agua'] === '187' && $contract['fecha_recibo'] === $receipt['fecha_recibo'], 'Contrato Recibido/Ex con la lectura final.');
$meta = static fn(string $key) => $db->getVar('SELECT meta_value FROM wp_postmeta WHERE post_id = 150900 AND meta_key = ? ORDER BY meta_id DESC LIMIT 1', [$key]);
$assert($meta('recibos') === '2' && $meta('arrendatario') === '' && $meta('contrato') === '' && $meta('id_acta_recibo') === (string) $receipt['_ID'], 'Ficha del inmueble: suma el recibo y queda sin arrendatario.');
$assert((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_rel_863') === 0, 'Se desconecta la relación del arrendatario con el inmueble.');
$receiptReport = $db->getRow("SELECT * FROM wp_jet_cct_reportes_administrativos WHERE categoria = 'Recibo'");
$assert($receiptReport !== null && (int) $receiptReport['valor'] === $fee * 2 && $receiptReport['id_acta_recibo'] === (string) $receipt['_ID'], 'Reporte del recibo, doble y sin transporte.');
$assert(DeliverySignature::SENT === $db->getVar('SELECT estado_firma FROM wp_jet_cct_actas_de_recibo LIMIT 1') && $sent !== [] && $sent[0]['doc_label'] === 'Acta de recibo No. ' . $receipt['_ID'], 'El acta de recibo se envía a firma.');
$receiptHtml = $view->act($receipt);
$assert(str_contains($receiptHtml, 'Lectura final') && str_contains($receiptHtml, '187') && str_contains($receiptHtml, 'Ver acta de revisión antes de la desocupación') && str_contains($receiptHtml, 'Fecha y hora de recibo'), 'Vista del acta de recibo.');

// 6. Máximo 2 reportes por caso y enlaces firmados de las vistas.
$assert((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_reportes_administrativos') === 2, 'Solo dos reportes en el caso.');
$link = ReceiptLinks::signed(ReceiptLinks::ACT, 5);
parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
$assert(str_starts_with($link, 'https://panel.test/acta-recibo.php?numero=5&') && ReceiptLinks::valid(ReceiptLinks::ACT, 5, (int) $query['expires'], (string) $query['sig']) && !ReceiptLinks::valid(ReceiptLinks::REVIEW, 5, (int) $query['expires'], (string) $query['sig']), 'Enlaces firmados por documento.');
$assert(str_contains(HistoryLinkMap::url(HistoryLinkMap::idButtons()['id_acta_recibo'], '5'), '/acta-recibo.php?numero=5&expires='), 'El historial abre las vistas nativas del recibo.');

// 7. Actividades administrativas › Proceso de recibo: los tres listados.
$shell = \SCM\Modules\Inventory\DeliveryProcessView::shell('actas_recibo', 'x');
$assert(str_contains($shell, 'data-delivery-process="actas_recibo"') && str_contains($shell, 'Proceso de recibo') && str_contains($shell, 'Actas de recibo') && str_contains($shell, 'name="firma"'), 'Contenedor del listado de actas de recibo con filtro de firma.');
$assert(!str_contains(\SCM\Modules\Inventory\DeliveryProcessView::shell('revisiones_recibo', 'x'), 'name="firma"'), 'Las revisiones no tienen firma.');
$listed = \SCM\Modules\Inventory\DeliveryProcessView::receipt('actas_recibo', [$receipt + ['c_contrato' => '700']], ['manage' => true], 1, 1, 1);
$assert(str_contains($listed, 'acta-recibo.php?numero=' . $receipt['_ID']) && str_contains($listed, 'data-edit-kind="acta_recibo"') && str_contains($listed, 'Firma: Pendiente') && str_contains($listed, '18 de diciembre de 2026'), 'Listado de actas de recibo: ver, gestionar, firma y fecha de recibo.');
$listedReviews = \SCM\Modules\Inventory\DeliveryProcessView::receipt('revisiones_recibo', [$review], ['manage' => false], 1, 1, 1);
$assert(str_contains($listedReviews, 'revision-recibo.php?numero=' . $review['_ID']) && str_contains($listedReviews, 'Requiere intervencion') && !str_contains($listedReviews, 'data-delivery-process-edit'), 'Listado de revisiones: resultado y sin Gestionar sin permiso.');
$listedActs = \SCM\Modules\Inventory\DeliveryProcessView::receipt('actas_revision', [$reviewActRow], ['manage' => true], 1, 1, 1);
$assert(str_contains($listedActs, 'acta-revision-desocupacion.php?numero=' . $act['_ID']) && str_contains($listedActs, 'data-edit-kind="recibo_revision"') && str_contains($listedActs, 'Revisión #' . $review['_ID']), 'Listado de actas de revisión.');
// Los enlaces de las vistas abren en otra pestaña (no se pierde el documento que se ve).
$assert(str_contains($view->act($receipt), 'target="_blank" rel="noopener">Ver revisión antes de la desocupación'), 'Enlaces en otra pestaña.');
// 8. Recibo con la aseguradora (acta manual): sin revisión, cierra el caso, contrato Recibido/Ex, cobro y archivos.
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, estado_administrativo, id_contrato, contrato, id_inmueble, inmueble, id_sucursal, reportes, id_arrendatario) VALUES (951, '951', 'Recibo de inmuebles', 'Nuevo', 'Nuevo', '801', '701', '150901', '10701', '1', '1', '669')");
$pdo->exec("INSERT INTO wp_jet_cct_contratos_arrendamiento (_ID, contrato, estado, tipo, id_inmueble, inmueble, direccion, propietario, correo_propietario, arrendatario, documento_arrendatario, correo_arrendatario, celular_arrendatario, tiene_delegado, sucursal, registro_fotografico, aseguradora, id_arrendatario) VALUES (801, '701', 'Entregado', 'Nuevo', '150901', '10701', 'Carrera 5 # 1-2', 'Pedro Dueño', 'pedro@example.test', 'Luis Moroso', '123456789', 'luis@example.test', '3009998877', 'No', '1', 'https://drive.google.com/drive/folders/aseg', 'El Libertador', '669')");
$pdo->exec("INSERT INTO wp_posts (ID, post_type) VALUES (150901, 'inmuebles')");
$pdo->exec("INSERT INTO wp_jet_rel_863 (rel_id, parent_object_id, child_object_id) VALUES ('863', '669', '150901')");
$insurerContext = $call('receiptContext', 951);
$insurerPanel = $call('renderReceiptInsurerPanel', $insurerContext);
$assert(str_contains($insurerPanel, 'data-receipt-insurer-form') && str_contains($insurerPanel, 'value="El Libertador"') && str_contains($insurerPanel, 'data-insurer-files hidden') && str_contains($insurerPanel, 'name="cobro" value="transporte"') && strpos($insurerPanel, 'name="fecha_recibo"') > strpos($insurerPanel, 'name="observaciones"'), 'Formulario del recibo con la aseguradora: aseguradora del contrato, archivos sin input nativo, cobro y fecha al final.');
(new ReflectionProperty($app, 'receiptInsurerFileStore'))->setValue($app, static fn(): array => [
  ['name' => 'a1.pdf', 'url' => 'https://panel.test/file.php?n=a1.pdf&s=1', 'mime' => 'application/pdf', 'title' => 'acta.pdf'],
  ['name' => 'a2.jpg', 'url' => 'https://panel.test/file.php?n=a2.jpg&s=2', 'mime' => 'image/jpeg', 'title' => 'foto.jpg'],
]);
$_POST = ['fecha_recibo' => '2026-12-18T10:00', 'aseguradora' => 'El Libertador', 'cobro' => 'transporte', 'observaciones' => ''];
$insurerResult = $call('receiptInsurerCreate', $insurerContext);
$insurerAct = $db->getRow("SELECT * FROM wp_jet_cct_actas_de_recibo WHERE id_ticket = '951'");
$assert(is_array($insurerAct) && $insurerAct['recibido_con_aseguradora'] === 'Si' && $insurerAct['aseguradora'] === 'El Libertador' && $insurerAct['estado_firma'] === DeliverySignature::SIGNED && count(json_decode((string) $insurerAct['acta_manual'], true)) === 2 && $insurerAct['es_cesion'] === 'No' && $insurerAct['arrendatario'] === 'Luis Moroso', 'Acta de recibo con la aseguradora, firmada en físico, con sus archivos: ' . $insurerResult['message']);
$insurerTicket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 951');
$insurerContract = $db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 801');
$assert($insurerTicket['estado'] === 'Cerrado' && $insurerTicket['estado_administrativo'] === 'Recibido' && $insurerTicket['id_acta_recibo'] === (string) $insurerAct['_ID'] && $insurerTicket['reportes'] === '2', 'El caso queda cerrado como Recibido con el cobro contado.');
$assert($insurerContract['estado'] === 'Recibido' && $insurerContract['tipo'] === 'Ex' && $insurerContract['fecha_recibo'] === (string) \SCM\Modules\DeliveryAct\DeliveryDate::parse('2026-12-18T10:00'), 'El contrato queda Recibido / Ex con la fecha de recibo.');
$assert((int) $db->getVar("SELECT COUNT(*) FROM wp_jet_rel_863 WHERE parent_object_id = '669' AND child_object_id = '150901'") === 0, 'El inmueble queda sin el arrendatario (no es cesión).');
$assert($db->getVar("SELECT estado FROM wp_jet_cct_inmuebles WHERE codigo = '150901'") === 'Por publicar' && str_contains($insurerResult['message'], 'quedó Por publicar'), 'Recibido con la aseguradora: también queda Por publicar.');
$insurerReport = $db->getRow("SELECT * FROM wp_jet_cct_reportes_administrativos WHERE id_ticket = '951'");
$assert($insurerReport !== null && $insurerReport['categoria'] === 'Recibo' && (int) $insurerReport['valor'] === 8000 && (int) $insurerReport['transporte'] === 8000 && (int) $insurerReport['valor_revision'] === 0 && $insurerReport['id_acta_recibo'] === (string) $insurerAct['_ID'] && str_contains($insurerReport['descripcion'], 'aseguradora El Libertador'), 'Solo transporte: reporte Recibo por el transporte: ' . json_encode($insurerReport));
$insurerView = $view->act($insurerAct);
$assert(str_contains($insurerView, 'Acta manual firmada con la aseguradora') && str_contains($insurerView, 'data-receipt-pdf="https://panel.test/file.php?n=a1.pdf&amp;s=1"') && str_contains($insurerView, '<img src="https://panel.test/file.php?n=a2.jpg&amp;s=2"') && str_contains($insurerView, 'Recibido con la aseguradora'), 'La vista del acta muestra el acta manual (PDF y foto en la página) y quién recibió.');
$assert(str_contains($call('renderDeliverySignatureBlock', 'acta_recibo', $insurerAct), 'Firmada en físico (acta manual con la aseguradora)'), 'El caso dice que se firmó en físico.');
$assert(str_contains(\SCM\Modules\Inventory\DeliveryProcessView::receipt('actas_recibo', [$insurerAct + ['c_contrato' => '701']], ['manage' => true], 1, 1, 1), 'Acta manual con la aseguradora'), 'El listado de actas de recibo la marca como acta manual.');
try {
  $call('receiptInsurerCreate', $call('receiptContext', 951));
  $assert(false, 'No registra dos recibos.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'ya tiene el acta de recibo'), $error->getMessage());
}

// El transporte se responde siempre: sin respuesta no se guarda (antes venía en «No» y el reporte salía con transporte 0).
$assert(!preg_match('/name="con_transporte"[^>]*checked/', $form) && preg_match('/name="con_transporte" value="No" required/', $form) === 1, 'El transporte no viene marcado y es obligatorio.');
unset($_POST['con_transporte']);
foreach ([['reportes' => '1'], ['reportes' => '2']] as $ticketState) {
  try {
    $call('requireTransportChoice', $ticketState, 2);
    $assert($ticketState['reportes'] === '2', 'Pide el transporte si el documento genera cobro.');
  } catch (DomainException $error) {
    $assert($ticketState['reportes'] === '1' && str_contains($error->getMessage(), 'transporte'), $error->getMessage());
  }
}

// 9. Cobro manual en casos de entrega y de recibo: con el servicio cobrado, el caso cerrado o 2 reportes, solo transporte.
$rejects = static function (array $context, array $post, string $label) use ($call, $assert): void {
  $_POST = $post;
  try {
    $call('manualChargeCreate', $context);
  } catch (DomainException) {
    return;
  }
  $assert(false, $label);
};
$pdo->exec("INSERT INTO wp_jet_cct_funcionarios (_ID, id_empleado, nombre, correo, celular) VALUES (9, '3200', 'Técnico Recibo', 'recibo@example.invalid', '3002223355')");
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, estado_administrativo, id_contrato, reportes) VALUES (940, '940', 'Recibo de inmuebles', 'Cerrado', 'Recibido', '801', '0'), (941, '941', 'Recibo de inmuebles', 'En proceso', 'En proceso', '801', '1'), (942, '942', 'Entrega de inmuebles', 'En proceso', 'En proceso', '801', '1'), (943, '943', 'Recibo de inmuebles', 'En proceso', 'En proceso', '801', '1')");
$visitPost = ['cobro' => 'transporte', 'transporte' => '8000', 'categoria' => 'Recibo', 'descripcion' => 'Otra visita', 'funcionario_visita' => '3200', 'transportes_cobrados' => '0'];
$closedCase = $call('manualChargeContext', 940);
$closedPanel = $call('renderManualChargePanel', $closedCase, false);
$assert($closedCase['closed'] === true && $closedCase['only_transport'] === true && str_contains($closedPanel, 'El caso está cerrado') && str_contains($closedPanel, '<input type="hidden" name="cobro" value="transporte">') && !str_contains($closedPanel, 'name="servicio"'), 'Con el caso cerrado ofrece solo transporte.');
$rejects($closedCase, ['cobro' => 'servicio', 'servicio' => '56767'] + $visitPost, 'Con el caso cerrado no cobra servicio.');
// Con el servicio ya cobrado con su transporte (abierto o cerrado, con 1 o 2 reportes): hasta 2 transportes de otras visitas.
$pdo->exec("INSERT INTO wp_jet_cct_reportes_administrativos (cct_status, id_ticket, id_empleado, categoria, valor, transporte, valor_revision) VALUES ('publish', '941', '3200', 'Revision antes de la desocupacion', '64767', '8000', '56767'), ('publish', '942', '3200', 'Revision antes de la ocupacion', '64767', '8000', '56767'), ('publish', '943', '3200', 'Recibo', '8000', '8000', '0')");
$pdo->exec("UPDATE wp_jet_cct_tickets SET estado = 'Cerrado', estado_administrativo = 'Recibido', reportes = '2' WHERE _ID = 941");
foreach ([941 => 'Recibo', 942 => 'Entrega'] as $chargedId => $category) {
  $chargedPost = ['categoria' => $category] + $visitPost;
  $before = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$chargedId]);
  $charged = $call('manualChargeContext', $chargedId);
  $chargedPanel = $call('renderManualChargePanel', $charged, false);
  $assert($charged['charge_state'] === 'cobrado' && str_contains($chargedPanel, 'name="transportes_cobrados" value="0"') && !str_contains($chargedPanel, 'name="servicio"') && str_contains($chargedPanel, '<option value="3200" selected>'), 'Servicio cobrado: ofrece solo transporte (' . $category . ').');
  $rejects($charged, ['cobro' => 'servicio_transporte', 'servicio' => '56767'] + $chargedPost, 'No cobra otra vez el servicio.');
  $rejects($charged, ['funcionario_visita' => ''] + $chargedPost, 'Pide el funcionario de la visita.');
  // Formulario abierto antes de cobrarse el servicio.
  $rejects(['charge_state' => '', 'only_transport' => false] + $charged, $chargedPost, 'Formulario viejo.');
  $_POST = $chargedPost;
  $visitRow = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID = ?', [(int) $call('manualChargeCreate', $charged)['report_id']]);
  $assert((int) $visitRow['valor'] === 8000 && (int) $visitRow['transporte'] === 8000 && (int) $visitRow['valor_revision'] === 0 && $visitRow['id_empleado'] === '3200' && $visitRow['categoria'] === $category, 'Transporte de otra visita: ' . json_encode($visitRow));
  $rejects($charged, $chargedPost, 'El mismo envío dos veces no cobra dos.');
  $again = $call('manualChargeContext', $chargedId);
  $rejects($again, $chargedPost, 'Ni con el caso recargado.');
  $_POST = ['transportes_cobrados' => '1'] + $chargedPost;
  $call('manualChargeCreate', $again);
  $capped = $call('manualChargeContext', $chargedId);
  $assert(str_contains($call('renderManualChargePanel', $capped, false), 'el máximo por caso') && !str_contains($call('renderManualChargePanel', $capped, false), 'data-manual-charge-form'), 'Máximo 2 transportes a mano por caso.');
  $rejects($capped, ['transportes_cobrados' => '2'] + $chargedPost, 'Bloquea el tercer transporte.');
  $after = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = ?', [$chargedId]);
  $assert($after['reportes'] === $before['reportes'] && $after['estado'] === $before['estado'] && $after['estado_administrativo'] === $before['estado_administrativo'], 'El caso no cambia ni gasta el máximo.');
}
$assert(str_contains($call('renderManualChargePanel', $call('manualChargeContext', 943), false), 'data-manual-charge-form'), 'Con solo el transporte cobrado sí se ofrece.');
// Servicio cobrado con transporte 0 en la revisión y el acta, caso cerrado y 2 reportes: ofrece solo cada transporte.
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, estado_administrativo, id_contrato, reportes, fecha_actualizacion) VALUES (944, '944', 'Recibo de inmuebles', 'Cerrado', 'Recibido', '801', '2', '1700000000')");
$pdo->exec("INSERT INTO wp_jet_cct_reportes_administrativos (_ID, cct_status, id_ticket, id_empleado, categoria, valor, transporte, valor_revision) VALUES (9001, 'publish', '944', '3200', 'Revision antes de la desocupacion', '56767', '0', '56767'), (9002, 'publish', '944', '3200', 'Recibo', '56767', '0', '56767')");
$first = $call('manualChargeContext', 944);
$missingPanel = $call('renderManualChargePanel', $first, false);
$assert($first['charge_state'] === 'transporte' && str_contains($missingPanel, 'name="reporte_sin_transporte" value="9001"') && str_contains($missingPanel, '<input type="hidden" name="cobro" value="transporte">') && !str_contains($missingPanel, 'name="servicio"') && str_contains($missingPanel, '<option value="3200" selected>') && str_contains($missingPanel, '<option value="Revision antes de la desocupacion" selected>'), 'Ofrece solo el transporte que faltó.');
$missingPost = ['cobro' => 'transporte', 'transporte' => '8.000', 'categoria' => 'Revision antes de la desocupacion', 'descripcion' => 'Fue al inmueble', 'funcionario_visita' => '3200', 'transportes_cobrados' => '0', 'reporte_sin_transporte' => '9001'];
$rejects($first, ['cobro' => 'servicio_transporte', 'servicio' => '56767'] + $missingPost, 'No cobra otra vez el servicio.');
$rejects($first, ['funcionario_visita' => ''] + $missingPost, 'Pide el funcionario de la visita.');
$_POST = $missingPost;
$missingRow = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID = ?', [(int) $call('manualChargeCreate', $first)['report_id']]);
$assert((int) $missingRow['valor'] === 8000 && (int) $missingRow['transporte'] === 8000 && (int) $missingRow['valor_revision'] === 0 && $missingRow['id_empleado'] === '3200' && $missingRow['cct_author_id'] === '2706' && str_contains($missingRow['descripcion'], 'transporte que faltó en el reporte #9001'), 'Transporte a nombre de quien hizo la visita: ' . json_encode($missingRow));
$second = $call('manualChargeContext', 944);
$rejects($first, $missingPost, 'El mismo envío dos veces no cobra dos.');
$rejects($second, $missingPost, 'Ni con el caso recargado.');
$assert((int) $second['missing_transport']['_ID'] === 9002, 'Queda el transporte del acta.');
$_POST = ['reporte_sin_transporte' => '9002', 'transportes_cobrados' => '1', 'categoria' => 'Recibo'] + $missingPost;
$call('manualChargeCreate', $second);
$covered = $call('manualChargeContext', 944);
$assert($covered['charge_state'] === 'cobrado' && !str_contains($call('renderManualChargePanel', $covered, false), 'data-manual-charge-form'), 'Con los dos transportes ya no se ofrece.');
$coveredTicket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 944');
$assert($coveredTicket['estado'] === 'Cerrado' && $coveredTicket['estado_administrativo'] === 'Recibido' && $coveredTicket['reportes'] === '2' && $coveredTicket['fecha_actualizacion'] === '1700000000', 'El caso no cambia: ' . json_encode($coveredTicket));
// Recibido con la aseguradora: se ofrece aunque el caso esté cerrado (y con servicio cobrado), hasta 2 reportes.
$insurerCase = $call('manualChargeContext', 951);
$assert($insurerCase['closed'] === true && $insurerCase['charge_state'] === 'aseguradora' && $insurerCase['only_transport'] === true && !str_contains($call('renderManualChargePanel', $insurerCase, false), 'name="servicio"'), 'Aseguradora con 2 reportes: solo transporte.');
$assert(str_contains($call('renderManualChargePanel', ['report_count' => 1, 'only_transport' => false] + $insurerCase, false), 'name="servicio"'), 'Aseguradora, caso cerrado y 1 reporte: ofrece el cobro.');
$pdo->exec("UPDATE wp_jet_cct_tickets SET estado = 'En proceso', estado_administrativo = 'En proceso' WHERE _ID = 951");
$capped = $call('manualChargeContext', 951);
$assert($capped['kind'] === 'recibo' && !str_contains($call('renderManualChargePanel', $capped, false), 'name="servicio"'), 'Con 2 reportes no ofrece el servicio.');
$pdo->exec("UPDATE wp_jet_cct_tickets SET reportes = '1' WHERE _ID = 951");
$chargeContext = $call('manualChargeContext', 951);
$chargePanel = $call('renderManualChargePanel', $chargeContext, false);
$assert(str_contains($chargePanel, 'data-manual-charge-form') && str_contains($chargePanel, '<option value="Recibo" selected>') && str_contains($chargePanel, 'Reportes del caso (1 de 2)') && str_contains($chargePanel, 'name="cobro" value="servicio_transporte" required checked'), 'Formulario del cobro manual con los tipos del recibo y los reportes del caso.');
$_POST = ['cobro' => 'servicio_transporte', 'servicio' => '50.000', 'transporte' => '8.000', 'categoria' => 'Entrega', 'descripcion' => 'Visita adicional'];
try {
  $call('manualChargeCreate', $chargeContext);
  $assert(false, 'Tipo de reporte de otro proceso.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'tipo de reporte'), $error->getMessage());
}
$_POST['categoria'] = 'Recibo';
$charge = $call('manualChargeCreate', $chargeContext);
$chargeRow = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID = ?', [(int) $charge['report_id']]);
$assert((int) $chargeRow['valor'] === 58000 && (int) $chargeRow['transporte'] === 8000 && (int) $chargeRow['valor_revision'] === 50000 && str_contains($chargeRow['descripcion'], 'cobro manual de servicio y transporte. Visita adicional') && $db->getVar('SELECT reportes FROM wp_jet_cct_tickets WHERE _ID = 951') === '2', 'Cobro manual de servicio y transporte, contado en el caso: ' . json_encode($chargeRow));
$assert(str_contains((string) $db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '951' ORDER BY _ID DESC LIMIT 1"), 'Cobro manual: reporte administrativo #' . $charge['report_id']), 'Queda en el historial del caso.');
try {
  $call('manualChargeCreate', $call('manualChargeContext', 951));
  $assert(false, 'Bloquea el tercer reporte con servicio.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'solo se puede cobrar transporte'), $error->getMessage());
}
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, id_contrato, reportes) VALUES (952, '952', 'Entrega de inmuebles', 'Nuevo', '801', '0'), (953, '953', 'Solicitud de documentos', 'Nuevo', '801', '0'), (954, '954', 'Reparaciones necesarias', 'Nuevo', '801', '3')");
$delivery = $call('manualChargeContext', 952);
$deliveryPanel = $call('renderManualChargePanel', $delivery, false);
$assert($delivery['kind'] === 'entrega' && str_contains($deliveryPanel, '<option value="Entrega" selected>') && str_contains($deliveryPanel, '<input type="hidden" name="cobro" value="transporte">') && !str_contains($deliveryPanel, 'value="servicio_transporte"') && !str_contains($deliveryPanel, 'name="servicio"'), 'En entrega el cobro manual es solo de transporte (tipos Entrega y Revisión antes de la ocupación).');
$_POST = ['cobro' => 'servicio_transporte', 'servicio' => '50000', 'transporte' => '8000', 'categoria' => 'Entrega', 'descripcion' => 'Intento con servicio'];
try {
  $call('manualChargeCreate', $delivery);
  $assert(false, 'En entrega no se cobra servicio a mano.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'solo se puede cobrar transporte'), $error->getMessage());
}
$_POST = ['cobro' => 'transporte', 'servicio' => '', 'transporte' => '8000', 'categoria' => 'Entrega', 'descripcion' => 'Segunda visita', 'funcionario_visita' => '3200', 'transportes_cobrados' => '0'];
$deliveryCharge = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID = ?', [(int) $call('manualChargeCreate', $delivery)['report_id']]);
$assert((int) $deliveryCharge['valor'] === 8000 && (int) $deliveryCharge['valor_revision'] === 0, 'Solo transporte en un caso de entrega.');
// Recibo abierto, sin cobros y sin aseguradora: el servicio a mano no se cobra. El tipo se ve con «transporte» o «manual».
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, id_contrato, reportes) VALUES (960, '960', 'Recibo de inmuebles', 'Nuevo', '801', '0')");
$openReceipt = $call('manualChargeContext', 960);
$assert($openReceipt['charge_state'] === '' && $openReceipt['only_transport'] === true && !str_contains($call('renderManualChargePanel', $openReceipt, false), 'name="servicio"'), 'Recibo sin aseguradora: solo transporte.');
$rejects($openReceipt, ['cobro' => 'servicio_transporte', 'servicio' => '56767'] + $visitPost, 'Recibo sin aseguradora: no cobra servicio a mano.');
$_POST = $visitPost;
$openCharge = $call('manualChargeCreate', $openReceipt);
$openRow = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID = ?', [(int) $openCharge['report_id']]);
$assert($openRow['categoria'] === 'Recibo' && str_contains($openRow['descripcion'], 'cobro manual de transporte') && str_contains($openCharge['message'], '(Recibo transporte)') && str_contains($call('renderManualChargePanel', $call('manualChargeContext', 960), false), '· Recibo transporte</strong>'), 'Se guarda el tipo elegido y se ve «Recibo transporte».');
$typeLabel = \SCM\Modules\AdministrativeReports\AdministrativeReportsService::typeLabel(...);
$assert($typeLabel($chargeRow) === 'Recibo manual', 'El servicio de lo recibido con la aseguradora se ve «Recibo manual»: ' . $typeLabel($chargeRow));
try {
  $call('manualChargeContext', 953);
  $assert(false, 'Solo mantenimiento, entrega y recibo.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'entrega o de recibo'), $error->getMessage());
}

// 10. Mantenimiento: solo el transporte de una visita que no atendieron, a nombre del funcionario que fue. El cobro de la
// cotización y el contador del caso no gastan el máximo de 2.
$pdo->exec("INSERT INTO wp_jet_cct_funcionarios (_ID, id_empleado, nombre, correo, celular) VALUES (8, '3100', 'Técnico Visita', 'tecnico@example.invalid', '3002223344')");
$pdo->exec("UPDATE wp_jet_cct_tickets SET id_empleado = '3100', estado_administrativo = 'Nuevo' WHERE _ID = 954");
$pdo->exec("INSERT INTO wp_jet_cct_reportes_administrativos (cct_status, id_ticket, categoria, valor, transporte) VALUES ('publish', '954', 'Revision correctiva', '38933', '8000')");
$maintenance = $call('manualChargeContext', 954);
$maintenancePanel = $call('renderManualChargePanel', $maintenance, false);
$assert($maintenance['kind'] === 'mantenimiento' && $maintenance['report_count'] === 0 && str_contains($maintenancePanel, 'transporte por visita: 0 de 2') && str_contains($maintenancePanel, '<input type="hidden" name="cobro" value="transporte">') && !str_contains($maintenancePanel, 'name="servicio"') && str_contains($maintenancePanel, '<option value="3100" selected>Técnico Visita</option>') && str_contains($maintenancePanel, '<option value="Revision correctiva" selected>'), 'Formulario de mantenimiento: solo transporte y el funcionario del caso.');
$visitPost = ['cobro' => 'transporte', 'transporte' => '8.000', 'categoria' => 'Revision correctiva', 'descripcion' => 'Nadie abrió', 'funcionario_visita' => '3100'];
foreach ([['cobro' => 'servicio_transporte', 'servicio' => '50000'], ['funcionario_visita' => ''], ['funcionario_visita' => '99999'], ['descripcion' => ''], ['transporte' => '0']] as $bad) {
  $_POST = array_replace($visitPost, $bad);
  try {
    $call('manualChargeCreate', $maintenance);
  } catch (DomainException) {
    continue;
  }
  $assert(false, 'Debe rechazar: ' . json_encode($bad));
}
$_POST = $visitPost;
$visit = $call('manualChargeCreate', $maintenance);
$visitRow = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID = ?', [(int) $visit['report_id']]);
$assert((int) $visitRow['valor'] === 8000 && (int) $visitRow['transporte'] === 8000 && (int) $visitRow['valor_revision'] === 0 && $visitRow['id_empleado'] === '3100' && $visitRow['creador'] === 'Técnico Visita' && $visitRow['cct_author_id'] === '2706' && $visitRow['fue_pagado'] === 'No', 'El transporte queda a nombre de quien fue y la autoría de quien lo registra: ' . json_encode($visitRow));
$visitTicket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 954');
$assert($visitTicket['estado'] === 'Nuevo' && $visitTicket['estado_administrativo'] === 'Nuevo' && $visitTicket['reportes'] === '4', 'No cambia el estado del caso.');
$assert(str_contains((string) $db->getVar("SELECT respuesta FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '954' ORDER BY _ID DESC LIMIT 1"), 'a nombre de Técnico Visita'), 'El historial dice quién fue.');
$call('manualChargeCreate', $call('manualChargeContext', 954));
$full = $call('manualChargeContext', 954);
$assert($full['report_count'] === 2 && !str_contains($call('renderManualChargePanel', $full, false), 'data-manual-charge-form'), 'Con 2 visitas no ofrece otra.');
try {
  $call('manualChargeCreate', $full);
  $assert(false, 'Bloquea la tercera visita.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), '2 reportes de transporte por visita'), $error->getMessage());
}

// Preventiva: el mismo cobro, con su tipo propuesto; no se toma como el cobro de la revisión preventiva.
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, id_contrato, reportes, id_empleado) VALUES (955, '955', 'Revisión preventiva', 'Nuevo', '801', '0', '3100')");
$preventive = $call('manualChargeContext', 955);
$preventivePanel = $call('renderManualChargePanel', $preventive, false);
$assert(str_contains($preventivePanel, '<option value="Revision preventiva" selected>') && substr_count($preventivePanel, 'value="Revision correctiva" selected') === 0 && str_contains($preventivePanel, 'casos de preventiva el cobro') && str_contains($preventivePanel, 'name="funcionario_visita"'), 'Formulario de preventiva.');
$_POST = array_replace($visitPost, ['categoria' => 'Revision preventiva']);
$preventiveRow = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID = ?', [(int) $call('manualChargeCreate', $preventive)['report_id']]);
$assert((int) $preventiveRow['valor'] === 8000 && $preventiveRow['categoria'] === 'Revision preventiva' && $preventiveRow['id_empleado'] === '3100', 'Transporte de la visita preventiva: ' . json_encode($preventiveRow));

// Correctiva sin cotización (le corresponde a administración): el servicio se cobra una vez, ligado a la revisión, aunque
// ya estén las 2 visitas.
$pdo->exec("INSERT INTO wp_jet_cct_confi_sistema (funcion, valor) VALUES ('porcentaje_smlmv_co_pre', '53')");
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, estado_administrativo, id_contrato, reportes, id_empleado) VALUES (956, '956', 'Reparaciones necesarias', 'En proceso', 'Inspeccionado', '801', '0', '2706'), (957, '957', 'Reparaciones necesarias', 'En proceso', 'Inspeccionado', '801', '0', '2706')");
$pdo->exec("INSERT INTO wp_jet_cct_revision_correctiva (_ID, id_ticket, id_empleado) VALUES (60, '956', '2706'), (61, '956', '3100'), (62, '957', '3100')");
$unquoted = $call('manualChargeContext', 956);
$unquotedPanel = $call('renderManualChargePanel', $unquoted, false);
$assert(str_contains($unquotedPanel, 'revisión correctiva #61') && str_contains($unquotedPanel, 'value="servicio_transporte" required checked') && str_contains($unquotedPanel, 'name="servicio" data-charge-money value="22.967"') && str_contains($unquotedPanel, '<option value="3100" selected>') && str_contains($unquotedPanel, 'Solo transporte (visita no atendida)'), 'Ofrece el servicio sin cotización con la tarifa y quien hizo la revisión.');
$_POST = $visitPost;
$call('manualChargeCreate', $unquoted);
$call('manualChargeCreate', $call('manualChargeContext', 956));
$unquoted = $call('manualChargeContext', 956);
$assert(!str_contains($call('renderManualChargePanel', $unquoted, false), 'name="cobro" value="transporte"') && str_contains($call('renderManualChargePanel', $unquoted, false), 'name="cobro" value="servicio"'), 'Con 2 visitas queda solo el servicio.');
$servicePost = array_replace($visitPost, ['cobro' => 'servicio_transporte', 'servicio' => '22.967', 'descripcion' => 'Le corresponde a administración']);
$_POST = array_replace($servicePost, ['categoria' => 'Revision preventiva']);
try {
  $call('manualChargeCreate', $unquoted);
  $assert(false, 'El servicio es de la correctiva.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'Revision correctiva'), $error->getMessage());
}
$_POST = $servicePost;
$serviceRow = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos WHERE _ID = ?', [(int) $call('manualChargeCreate', $unquoted)['report_id']]);
$assert((int) $serviceRow['valor'] === 30967 && (int) $serviceRow['valor_revision'] === 22967 && (int) $serviceRow['transporte'] === 8000 && $serviceRow['id_revision_correctiva'] === '61' && $serviceRow['id_empleado'] === '3100' && str_contains($serviceRow['descripcion'], 'cobro manual de servicio y transporte sin cotización'), 'Servicio ligado a la revisión: ' . json_encode($serviceRow, JSON_UNESCAPED_UNICODE));
$assert($db->getVar('SELECT estado_administrativo FROM wp_jet_cct_tickets WHERE _ID = 956') === 'Inspeccionado', 'No cambia el estado administrativo.');
// Ni con el formulario viejo abierto (otra pestaña) ni recargando se cobra dos veces.
foreach ([$unquoted, $call('manualChargeContext', 956)] as $again) {
  try {
    $call('manualChargeCreate', $again);
  } catch (DomainException $error) {
    $assert(str_contains($error->getMessage(), 'cobro del servicio'), $error->getMessage());
    continue;
  }
  $assert(false, 'El servicio se cobró dos veces.');
}
$pdo->exec("INSERT INTO wp_jet_cct_cotizacion_mantenimiento (id_ticket) VALUES ('957')");
$quoted = $call('manualChargeContext', 957);
$assert($quoted['service_review'] === [] && !str_contains($call('renderManualChargePanel', $quoted, false), 'name="servicio"'), 'Con cotización no ofrece el servicio.');

// Mantenimiento cerrado: también se cobra; sigue cerrado y conserva su fecha de actualización (la usa la encuesta de atención).
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, estado_administrativo, id_contrato, reportes, id_empleado, fecha_actualizacion) VALUES (958, '958', 'Reparaciones necesarias', 'Cerrado', 'Finalizado', '801', '0', '3100', '1700000000')");
$pdo->exec("INSERT INTO wp_jet_cct_revision_correctiva (_ID, id_ticket, id_empleado) VALUES (63, '958', '3100')");
$closedMaintenance = $call('manualChargeContext', 958);
$closedPanel = $call('renderManualChargePanel', $closedMaintenance, false);
$assert($closedMaintenance['closed'] === true && str_contains($closedPanel, 'data-manual-charge-form') && str_contains($closedPanel, 'el caso sigue cerrado') && str_contains($closedPanel, 'name="servicio"'), 'Mantenimiento cerrado: ofrece el cobro.');
$_POST = $servicePost;
$call('manualChargeCreate', $closedMaintenance);
$_POST = $visitPost;
$call('manualChargeCreate', $call('manualChargeContext', 958));
$closedTicket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 958');
$assert($closedTicket['estado'] === 'Cerrado' && $closedTicket['estado_administrativo'] === 'Finalizado' && (string) $closedTicket['fecha_actualizacion'] === '1700000000' && $closedTicket['reportes'] === '2', 'Sigue cerrado y con su fecha: ' . json_encode($closedTicket));
$assert((int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_reportes_administrativos WHERE id_ticket = '958'") === 2, 'Servicio y transporte del caso cerrado.');

// WhatsApp interno: firma Nombre - Cargo - Cel. (sin indicativo ni correo).
$sig = (new ReflectionMethod($app, 'internalWhatsAppSignature'))->invoke(null, ['name' => 'Royner Guardo', 'cargo' => 'Asistente de Desarrollo TI', 'phone' => '+57 301 523 2054', 'email' => 'x@example.test']);
$assert($sig === 'Royner Guardo - Asistente de Desarrollo TI - Cel. 3015232054', 'Firma del WhatsApp interno: ' . $sig);
$assert((new ReflectionMethod($app, 'internalWhatsAppSignature'))->invoke(null, ['name' => 'Ana', 'cargo' => 'Funcionario', 'phone' => '']) === 'Ana', 'Sin cargo ni celular, solo el nombre.');

// Para tests/receipt-form-check.cjs: el HTML de los dos formularios.
if (getenv('RECEIPT_EMIT_FORMS') === '1') {
  ob_start();
  echo json_encode(['review' => $form, 'act' => $actForm, 'insurer' => $insurerPanel, 'charge' => $chargePanel, 'missing' => $missingPanel, 'visit' => $maintenancePanel, 'unquoted' => $unquotedPanel], JSON_UNESCAPED_UNICODE);
  exit;
}
echo "receipt-check: OK\n";
