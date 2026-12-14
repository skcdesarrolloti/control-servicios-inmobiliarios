<?php

declare(strict_types=1);

// Firma del inventario y del acta de entrega por eSignatures, acta de entrega nativa y los hooks portados
// (puntos PPH, meses del contrato, reporte de la entrega) sobre SQLite en memoria. La API de eSignatures es falsa.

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
use SCM\Modules\DeliverySignature\DeliverySignatureDocuments;
use SCM\Modules\DeliverySignature\DeliverySignatureWebhook;
use SCM\Support\ESignatures;

$assert = static function (bool $ok, string $message): void {
  if (!$ok) { throw new RuntimeException($message); }
};
$byKey = static function (array $fields): array {
  $out = [];
  foreach ($fields as $field) {
    $out[$field['placeholder_key']] = $field['replace_with_text'] ?? $field['replace_with_markdown'] ?? null;
  }
  return $out;
};

// 1. Documento del inventario: escrito en tablas por espacio y linderos (sin imágenes), enlace a la vista del panel, fecha con hora y "No aplica".
$inventory = [
  '_ID' => 31, 'fecha' => '1790000000', 'fecha_entrega' => '1791000000', 'contrato' => '859', 'inmueble' => '10670', 'categoria_inventario' => 'Amoblado', 'tipo_inventario' => 'Nuevo',
  'tipo_de_inmueble' => 'Apartamento', 'direccion' => 'K 22A 29A 108', 'arrendatario' => 'Pedro Pérez', 'cedula_arrendatario' => '123', 'correo_arrendatario' => 'pedro@example.test',
  'celular_arrendatario' => '3001234567', 'tiene_delegado' => 'No', 'delegado' => 'No debe salir', 'tiene_parqueadero' => 'Si', 'tipo_parqueadero' => 'Privado', 'parqueaderos' => '1', 'numero_parqueadero' => '14',
  'tiene_deposito' => 'No', 'depositos' => '3', 'observaciones' => "Pintura nueva\nPiso brillado", 'luz' => '1187772', 'agua' => '', 'gas' => '',
  'acuerdos_precontractuales_pro' => 'Pintar | antes', 'fecha_linderos' => '1792126800',
  'inmueble_lin' => serialize(['item-0' => ['norte_inmueble' => 'Pasillo', 'sur_inmueble' => 'Apto 5B', 'oriente_inmueble' => '', 'occidente_inmueble' => '', 'cenit_inmueble' => 'Apto 6A', 'nadir_inmueble' => '']]),
  'sala' => serialize(['item-0' => ['descripcion_sala' => 'Paredes', 'cantidad_sala' => 'Todo el espacio', 'tipo_de_material_sala' => 'Estuco | pintura', 'estado_sala' => 'Bueno', 'observaciones_sala' => "Ninguna\nlimpias"]]),
  'sala_muebles' => serialize(['item-0' => ['descripcion_sala_muebles' => 'Sofá', 'cantidad_sala_muebles' => '1', 'estado_sala_muebles' => 'Regular', 'observaciones_sala_muebles' => 'Mancha']]),
];
$fields = $byKey(DeliverySignatureDocuments::inventory($inventory, ['link' => 'https://panel.test/inventario.php?numero=31&sig=x', 'registro' => ''], ['barrio' => 'Manga', 'destinacion' => 'Vivienda', 'tipo_de_inmueble' => 'Casa']));
$datos = (string) $fields['datos'];
$assert(str_contains($datos, '| **Barrio** | Manga |') && str_contains($datos, '| **Destinación** | Vivienda |') && str_contains($datos, '| **Tipo de inmueble** | Apartamento |') && str_contains($datos, '| **Categoría** | Amoblado |'), 'Datos con barrio y destinación del contrato; el tipo del registro manda: ' . $datos);
$assert(str_contains($datos, '| **# Parqueadero** | 14 |') && str_contains($datos, '| **Depósito** | No |') && !str_contains($datos, 'Delegado') && !str_contains($datos, 'No debe salir') && !str_contains($datos, 'No aplica') && str_contains($datos, '| **Arrendador** | SKC SuCasa Inmobiliaria |'), 'Sin delegado no salen sus filas ni filas "No aplica".');
$assert($fields['servicios'] === "| Servicio | NIC / póliza / contrato | Medidor |\n| --- | --- | --- |\n| **Energía** | 1187772 | - |", 'Solo los servicios con datos: ' . $fields['servicios']);
$assert($fields['acuerdos'] === "| Acuerdos con | Acuerdo |\n| --- | --- |\n| **Propietario** | Pintar / antes |" && DeliverySignatureDocuments::agreementsTable([]) === 'Ninguno', 'Solo los acuerdos escritos.');
$assert($fields['fecha'] === DeliverySignatureDocuments::longDate('1791000000') && str_ends_with($fields['fecha'], 'p. m.'), 'La fecha del inventario es la de entrega, en letras y con hora: ' . $fields['fecha']);
$assert(!isset($fields['link-pagina']) && str_starts_with((string) $fields['link'], 'https://panel.test/inventario.php'), 'El enlace lleva a la vista pública del panel.');
$table = (string) $fields['tabla_inventario'];
$assert(str_contains($table, '| Elemento | Cantidad | Material | Estado | Observaciones |') && str_contains($table, '| Paredes | Todo el espacio | Estuco / pintura | Bueno | Ninguna · limpias |'), 'La tabla del inventario va escrita, sin barras ni saltos dentro de las celdas: ' . $table);
$assert(str_contains($table, '*Muebles y enseres*') && str_contains($table, '| Sofá | 1 | Regular | Mancha |'), 'Los muebles van en su propia tabla.');
$assert(str_contains((string) $fields['linderos'], '| **Norte** | Pasillo |') && str_contains((string) $fields['linderos'], 'Fecha de toma de linderos') && !str_contains((string) $fields['linderos'], 'Oriente'), 'Linderos con lo diligenciado.');
$assert(DeliverySignatureDocuments::inventoryTables(['tipo_de_inmueble' => 'Apartamento']) === 'No aplica', 'Inventario vacío: No aplica.');

// Fecha y hora de Colombia.
$ts = DeliveryDate::parse('2026-12-13T15:45');
$assert($ts === (new DateTimeImmutable('2026-12-13 20:45:00', new DateTimeZone('UTC')))->getTimestamp(), 'La hora se toma como hora de Colombia (UTC-5).');
$assert(DeliveryDate::long($ts) === '13 de diciembre de 2026, 3:45 p. m.' && DeliveryDate::short($ts) === '13/12/2026 3:45 p. m.' && DeliveryDate::input($ts) === '2026-12-13T15:45', 'Fecha y hora en letras, corta y para el formulario.');
$legacy = (string) (new DateTimeImmutable('2026-12-13 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
$assert(DeliveryDate::long($legacy) === '13 de diciembre de 2026' && DeliveryDate::input($legacy) === '2026-12-13T12:00', 'Las actas de WordPress (solo el día) no se corren al día anterior.');
$assert(DeliveryDate::long('1795842000') === '28 de noviembre de 2026' && DeliveryDate::input('1795842000') === '2026-11-28T12:00', 'Las actas de WordPress guardadas a medianoche de Colombia tampoco muestran hora.');
$assert(DeliveryDate::parse('2026-02-30T10:00') === null && DeliveryDate::parse('2026-12-13') === null && DeliveryDate::long('') === '', 'Fecha inválida o sin hora.');
$assert($fields['categoria'] === 'Amoblado' && $fields['tipo'] === 'Nuevo' && $fields['cedula-arrendatario'] === '123' && $fields['correo_arrendatario'] === 'pedro@example.test', 'Campos de la plantilla del inventario.');
$assert($fields['delegado'] === 'No aplica' && $fields['depositos'] === 'No aplica' && $fields['numero_parqueadero'] === '14', 'Sin delegado ni depósito sus datos salen "No aplica".');
$assert($fields['link-registro'] === 'No aplica' && $fields['agua'] === 'No aplica', 'Campos vacíos salen "No aplica".');
$assert($fields['observaciones'] === 'Pintura nueva · Piso brillado', 'Texto largo en una línea.');

// 2. Servicio de firma contra una API falsa.
$calls = [];
$contracts = ['old-sent' => ['status' => 'sent', 'signers' => [['id' => 's1', 'signing_order' => 1, 'email' => 'pedro@example.test', 'mobile' => '+573001234567'], ['id' => 's2', 'signing_order' => 2]]], 'old-signed' => ['status' => 'signed']];
$failOwner = false;
$http = static function (string $method, string $path, ?array $body) use (&$calls, &$contracts, &$failOwner): array {
  $calls[] = [$method, $path, $body];
  if ($method === 'GET' && str_starts_with($path, 'templates/')) {
    return ['data' => ['markdown' => "| Fecha | {{fecha}} |\n{{link}}\n{{tabla_inventario}}\n{{linderos}}\n{{arrendatario}}"]];
  }
  if ($method === 'GET' && preg_match('#^contracts/([^/]+)$#', $path, $m)) {
    return ['data' => ['contract' => ($contracts[$m[1]] ?? []) + ['id' => $m[1]]]];
  }
  if ($method === 'POST' && $path === 'contracts') {
    if ($failOwner && isset($body['assigned_user_email'])) {
      throw new RuntimeException('assigned_user_email not found');
    }
    return ['data' => ['contract' => ['id' => 'new-' . count($calls)]]];
  }
  return ['data' => []];
};
$service = new DeliverySignature(new ESignatures('token', true, $http), ['inventario' => 'tpl-inv', 'acta' => 'tpl-acta']);
$receiver = DeliverySignature::receiver($inventory);
$assert($receiver['nombre'] === 'Pedro Pérez' && $receiver['rol'] === DeliverySignature::ROLE_TENANT, 'Firma el arrendatario si no hay delegado.');
$assert(DeliverySignature::receiver(['tiene_delegado' => 'Si', 'delegado' => 'Ana', 'correo_delegado' => 'ana@example.test'] + $inventory)['rol'] === DeliverySignature::ROLE_DELEGATE, 'Con delegado firma el delegado.');
$assert(DeliverySignature::receiver(['firmante_nombre' => 'Editado', 'firmante_correo' => 'e@example.test'] + $inventory)['nombre'] === 'Editado', 'El firmante editado manda.');
$sender = ['name' => 'Funcionario QA', 'email' => 'qa@example.test', 'phone' => '3001112233'];
$docFields = DeliverySignatureDocuments::inventory($inventory, ['link' => 'x', 'registro' => '']);
$new = $service->send('inventario', 31, '10670', $docFields, $receiver, $sender, '');
$post = array_values(array_filter($calls, static fn(array $c): bool => $c[0] === 'POST' && $c[1] === 'contracts'))[0][2];
$assert($new !== '' && $post['template_id'] === 'tpl-inv' && $post['metadata'] === 'inventario:31' && $post['test'] === 'yes', 'Contrato nuevo con plantilla, metadata y modo prueba.');
$assert($post['title'] === 'INVENTARIO #31 DEL INMUEBLE #10670', 'Título del contrato.');
$assert(array_column($post['placeholder_fields'], 'placeholder_key') === ['fecha', 'link', 'arrendatario', 'linderos', 'tabla_inventario'], 'Solo se envían los campos que tiene la plantilla.');
$assert($post['signers'][0]['signing_order'] === 1 && $post['signers'][0]['auto_sign'] === 'no' && $post['signers'][0]['name'] === 'Pedro Pérez - 123' && $post['signers'][0]['mobile'] === '+573001234567', 'Primero firma quien recibe.');
$assert($post['signers'][1]['signing_order'] === 2 && $post['signers'][1]['auto_sign'] === 'yes' && $post['signers'][1]['email'] === 'qa@example.test' && $post['assigned_user_email'] === 'qa@example.test', 'Después el funcionario que lo envía, con firma automática y como dueño.');

$calls = [];
$service->send('inventario', 31, '10670', $docFields, $receiver, $sender, 'old-sent');
$assert(end($calls)[1] === 'contracts/old-sent/withdraw', 'Al reenviar se anula el contrato anterior después de crear el nuevo.');
try {
  $service->send('inventario', 31, '10670', $docFields, $receiver, $sender, 'old-signed');
  $assert(false, 'Un documento firmado no se reenvía.');
} catch (DomainException) {
}
$calls = [];
$failOwner = true;
$service->send('inventario', 31, '10670', $docFields, $receiver, $sender, '');
$assert(count(array_filter($calls, static fn(array $c): bool => $c[1] === 'contracts')) === 2 && !isset(end($calls)[2]['assigned_user_email']), 'Si el funcionario no es usuario de eSignatures se envía sin dueño.');
$failOwner = false;
try {
  DeliverySignature::signers($receiver, ['name' => 'Sin correo']);
  $assert(false, 'Sin correo del funcionario no se envía.');
} catch (DomainException) {
}

$calls = [];
$resent = $service->updateReceiver('old-sent', ['nombre' => 'Pedro Pérez', 'documento' => '123', 'correo' => 'nuevo@example.test', 'celular' => '3001234567', 'rol' => DeliverySignature::ROLE_TENANT]);
$assert($resent && $calls[1][1] === 'contracts/old-sent/signers/s1' && $calls[1][2]['email'] === 'nuevo@example.test' && $calls[2][1] === 'contracts/old-sent/signers/s1/send_contract', 'Editar firmante cambia el mismo contrato y reenvía el enlace si cambió el correo.');
$calls = [];
$assert(!$service->updateReceiver('old-sent', ['nombre' => 'Pedro P.', 'documento' => '', 'correo' => 'pedro@example.test', 'celular' => '3001234567', 'rol' => DeliverySignature::ROLE_TENANT]) && count($calls) === 2, 'Solo el nombre: no se reenvía.');
try {
  DeliverySignature::receiverFromInput(['firmante_nombre' => 'X']);
  $assert(false, 'Quien firma necesita correo o celular.');
} catch (DomainException) {
}
$assert(ESignatures::mobile('573001234567') === '+573001234567' && ESignatures::mobile('300 123 4567') === '+573001234567' && ESignatures::mobile('+1 305 555 0101') === '+13055550101', 'Celular internacional.');
$assert(DeliverySignature::fingerprint($docFields) === DeliverySignature::fingerprint(DeliverySignatureDocuments::inventory($inventory, ['link' => 'x', 'registro' => ''])), 'La huella es estable.');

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
  'arrendatario' => 'Pedro Pérez', 'cedula_arrendatario' => '123', 'correo_arrendatario' => 'PEDRO@example.test', 'celular_arrendatario' => '3001234567', 'tiene_delegado' => 'No',
  'servicios' => ['Energia', 'Gas', 'Otro'], 'luz' => '1187772', 'medidor_luz' => 'M1', 'lectura_inicial_luz' => '32516', 'fecha_corte_luz' => '2026-12-20', 'gas' => 'G1', 'medidor_gas' => 'MG', 'agua' => 'no se guarda',
  'acuerdos' => ['Propietario'], 'acuerdos_precontractuales_pro' => 'Pintar', 'acuerdos_precontractuales_arre' => 'no se guarda', 'con_transporte' => 'Si',
];
$parsed = DeliveryActInput::parse($actPost, ['parking' => ['Privado', 'Comunal']]);
$c = $parsed['columns'];
$assert($c['correo_arrendatario'] === 'pedro@example.test' && $c['depositos'] === '' && $c['agua'] === '' && $c['acuerdos_precontractuales_arre'] === '' && $parsed['with_transport'], 'El acta guarda solo lo que aplica.');
$assert(unserialize($c['servicios_publicos']) === ['Energia', 'Gas'] && $c['observaciones'] === 'Ninguna' && date('Y-m-d H:i', (int) $c['fecha_entrega']) === '2026-12-12 09:30', 'Servicios, observaciones y fecha.');
foreach ([['medidor_gas' => ''], ['tipo_parqueadero' => 'Inventado'], ['correo_arrendatario' => 'malo'], ['tiene_delegado' => 'Si'], ['fecha_entrega' => '12/12/2026'], ['fecha_entrega' => '2026-12-12'], ['acuerdos_precontractuales_pro' => '']] as $bad) {
  try {
    DeliveryActInput::parse($bad + $actPost, ['parking' => ['Privado', 'Comunal']]);
    $assert(false, 'Debe fallar: ' . json_encode($bad));
  } catch (DomainException) {
  }
}
$actFields = $byKey(DeliverySignatureDocuments::act($c + ['contrato' => '859', 'inmueble' => '10670', 'tipo_de_inmueble' => 'Apartamento', 'id_inventario' => '31'], ['inventario' => 'https://panel.test/inv', 'registro' => '']));
$assert($actFields['fecha-entrega'] === DeliverySignatureDocuments::longDate($c['fecha_entrega']) && $actFields['tipo_de_inmueble_texto'] === 'Apartamento' && $actFields['arrendatario-email'] === 'pedro@example.test', 'Campos del acta con los nombres de la plantilla.');
$assert(str_contains((string) $actFields['datos'], '| **Fecha y hora de entrega** | 12 de diciembre de 2026, 9:30 a. m. |') && !str_contains((string) $actFields['datos'], 'Categoría'), 'Datos del acta con la hora: ' . $actFields['datos']);
$assert(str_contains((string) $actFields['servicios'], '| **Energía** | 1187772 | M1 | 32516 | 20/12/2026 |') && str_contains((string) $actFields['servicios'], '| **Gas** | G1 | MG | - | - |') && !str_contains((string) $actFields['servicios'], 'Agua'), 'Servicios del acta: ' . $actFields['servicios']);
$assert($actFields['fecha_corte_luz'] === '20/12/2026' && $actFields['lectura_inicial_luz'] === '32516' && $actFields['link-inventario'] === 'https://panel.test/inv' && $actFields['fecha_corte_agua'] === 'No aplica', 'Servicios y enlaces del acta.');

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
$sign = 'id_esignatures estado_firma fecha_envio_firma fecha_firma pdf_firmado firmante_nombre firmante_documento firmante_correo firmante_celular firmante_rol enviado_por huella_firma';
$tables = [
  'jet_cct_tickets' => '_ID cct_modified id_ticket tema_ayuda estado estado_administrativo estado_acta_entrega estado_comercial id_acta_entrega id_inventario id_revision_entrega reportes tuvo_reporte fecha_actualizacion id_contrato contrato id_inmueble inmueble id_inmueble_data id_sucursal propietario arrendatario direccion fecha id_ticket_cliente id_estudio_aseguradora numero_solicitud',
  'jet_cct_contratos_arrendamiento' => '_ID contrato estado id_inmueble id_inmueble_data inmueble direccion propietario arrendatario correo_propietario celular_propietario documento_arrendatario correo_arrendatario celular_arrendatario tiene_delegado delegado documento_delegado correo_delegado celular_delegado sucursal registro_fotografico id_inventario id_acta_entrega fecha_entrega luz medidor_luz lectura_inicial_luz agua medidor_agua lectura_inicial_agua gas medidor_gas lectura_inicial_gas servicios_publicos tiene_parqueadero tipo_parqueadero parqueaderos numero_parqueadero tiene_deposito depositos acuerdos_precontractuales acuerdos_precontractuales_pro acuerdos_precontractuales_inm acuerdos_precontractuales_arre acuerdos_precontractuales_ext acuerdos_precontractuales_co tipo_inmueble gestion_inmueble destinacion_inmueble id_pph bandera tarjeta_pph nombre_pph valor_canon meses_contrato derechos_inmobiliarios tasa_administracion mes_revision_servicios mes_preventiva id_estudio_aseguradora',
  'jet_cct_actas_de_entrega' => '_ID cct_status cct_author_id cct_created cct_modified fecha fecha_entrega arrendador creador email_creador celular_creador id_empleado coordinador email_coordinador celular_coordinador sucursal id_ticket id_inmueble id_contrato contrato inmueble direccion tipo_de_inmueble tipo_negocio destinacion id_inventario id_revision_entrega id_revision registro_fotografico id_propietario id_arrendatario propietario correo_propietario celular_propietario arrendatario cedula_arrendatario correo_arrendatario celular_arrendatario tiene_delegado delegado cedula_delegado correo_delegado celular_delegado observaciones luz medidor_luz lectura_inicial_luz fecha_corte_luz agua medidor_agua lectura_inicial_agua fecha_corte_agua gas medidor_gas lectura_inicial_gas fecha_corte_gas tiene_parqueadero tipo_parqueadero parqueaderos numero_parqueadero tiene_deposito depositos acuerdos_precontractuales acuerdos_precontractuales_pro acuerdos_precontractuales_inm acuerdos_precontractuales_arre acuerdos_precontractuales_ext acuerdos_precontractuales_co transporte id_reporte_administrativo ' . $sign,
  'jet_cct_inventario' => '_ID cct_status cct_modified fecha_entrega id_ticket id_contrato inmueble direccion observaciones tipo_de_inmueble registro_fotografico ' . $sign,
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
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, tema_ayuda, estado, estado_administrativo, id_contrato, contrato, id_inmueble, inmueble, id_inmueble_data, id_sucursal, reportes, id_inventario, id_revision_entrega, id_ticket_cliente, id_estudio_aseguradora, numero_solicitud) VALUES (900, '900', 'Entrega de inmuebles', 'En proceso', 'En ejecucion', '796', '859', '150851', '10670', '55', '1', '1', '31', '12', '901', '77', 'A-1')");
$pdo->exec("INSERT INTO wp_jet_cct_tickets (_ID, id_ticket, estado) VALUES (901, '901', 'Nuevo')");
$pdo->exec("INSERT INTO wp_jet_cct_contratos_arrendamiento (_ID, contrato, estado, id_inmueble, id_inmueble_data, inmueble, direccion, propietario, correo_propietario, arrendatario, documento_arrendatario, correo_arrendatario, celular_arrendatario, sucursal, id_inventario, tipo_inmueble, id_pph, bandera, valor_canon, meses_contrato, derechos_inmobiliarios, tasa_administracion, tiene_parqueadero, tipo_parqueadero, lectura_inicial_luz) VALUES (796, '859', 'Firmado', '150851', '55', '10670', 'K 22A 29A 108', 'Eliana', 'eliana@example.test', 'Pedro Pérez', '123', 'pedro@example.test', '3001234567', '1', '31', 'Apartamento', '40', 'No', '1000000', '12', '100', '10', 'Si', 'Privado', '32516')");
$pdo->exec("INSERT INTO wp_jet_cct_inventario (_ID, cct_status, id_ticket, id_contrato, inmueble, direccion, observaciones, tipo_de_inmueble) VALUES (31, 'publish', '900', '796', '10670', 'K 22A 29A 108', 'Inventario sin novedades', 'Apartamento')");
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

$context = $call('deliveryActContext', 900);
$form = $call('renderDeliveryActPanel', $context, 'new', 0);
$assert(str_contains($form, 'data-delivery-act-form') && str_contains($form, 'value="Pedro Pérez"') && str_contains($form, 'Inventario sin novedades') && str_contains($form, 'value="32516"'), 'El formulario trae arrendatario, observaciones del inventario y lecturas del contrato.');
$assert(str_contains($form, 'name="con_transporte"'), 'Con menos de 2 reportes pide el transporte.');

$_POST = $actPost;
$result = $call('deliveryActCreate', $context);
$act = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$ticket = $db->getRow('SELECT * FROM wp_jet_cct_tickets WHERE _ID = 900');
$contract = $db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 796');
$assert(is_array($act) && $act['id_inventario'] === '31' && $act['cct_author_id'] === '2706' && $act['arrendador'] === 'SKC SuCasa Inmobiliaria' && $act['id_revision_entrega'] === '12', 'El acta guarda sus vínculos y el id_empleado real.');
$assert($ticket['estado'] === 'Cerrado' && $ticket['estado_administrativo'] === 'Entregado' && $ticket['estado_acta_entrega'] === 'Si' && $ticket['id_acta_entrega'] === (string) $act['_ID'] && $ticket['reportes'] === '2', 'El caso queda cerrado como Entregado con su reporte contado.');
$assert($db->getVar("SELECT estado FROM wp_jet_cct_tickets WHERE _ID = 901") === 'Cerrado' && $db->getVar("SELECT estado_comercial FROM wp_jet_cct_tickets WHERE _ID = 901") === 'Entregado', 'El caso del cliente queda Entregado.');
$assert($contract['estado'] === 'Entregado' && $contract['id_acta_entrega'] === (string) $act['_ID'] && $contract['numero_parqueadero'] === '14' && $contract['documento_arrendatario'] === '123', 'El contrato queda Entregado con los datos del acta.');
$assert($act['fecha_entrega'] === (string) DeliveryDate::parse('2026-12-12T09:30') && $contract['fecha_entrega'] === $act['fecha_entrega'] && $db->getVar('SELECT fecha_entrega FROM wp_jet_cct_inventario WHERE _ID = 31') === $act['fecha_entrega'], 'Acta, contrato e inventario guardan la misma fecha y hora de entrega.');
$assert(str_contains($form, 'type="datetime-local" name="fecha_entrega"'), 'La fecha de entrega se pide con hora.');
$assert($contract['mes_revision_servicios'] === '3' && $contract['mes_preventiva'] === '12', 'Meses del contrato desde la entrega (12/12/2026): ' . $contract['mes_revision_servicios'] . '/' . $contract['mes_preventiva']);
$assert($contract['bandera'] === 'Si' && $contract['tarjeta_pph'] === '555' && $contract['nombre_pph'] === 'Referidor PPH', 'El contrato queda con la bandera del PPH.');
$assert($db->getVar('SELECT total_puntos FROM wp_jet_cct_club_pph WHERE _ID = 40') === '130' && $db->getVar('SELECT membresia FROM wp_jet_cct_club_pph WHERE _ID = 40') === 'Bronce', 'Puntos del PPH.');
$assert((float) $db->getVar('SELECT fondo_pph FROM wp_jet_cct_puntos_pph WHERE _ID = 1') === 108.0 && (float) $db->getVar('SELECT puntos_fondo FROM wp_jet_cct_club_pph WHERE _ID = 703') === 18.0, 'El fondo PPH y el fundador suman el fondo.');
$assert((int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_puntos_pph') === 1 && (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_fondos_pph') === 1, 'Historiales del PPH.');
$report = $db->getRow('SELECT * FROM wp_jet_cct_reportes_administrativos LIMIT 1');
$assert($report['categoria'] === 'Entrega' && $report['valor'] === (string) (56767 + 8000) && $report['transporte'] === '8000' && str_contains($report['descripcion'], 'asegurable #A-1') && $report['id_acta_entrega'] === (string) $act['_ID'], 'Reporte de la entrega: ' . json_encode($report));
$assert($db->getVar('SELECT estado FROM wp_jet_cct_inmuebles WHERE _ID = 55') === 'Arrendado' && $db->getVar('SELECT estado_contrato FROM wp_jet_cct_estudios_aseguradoras WHERE _ID = 77') === 'Entregado', 'Inmueble arrendado y estudio entregado.');
$unpublish = $db->getRow('SELECT * FROM wp_jet_cct_despublicaciones LIMIT 1');
$assert($unpublish['estado'] === 'Arrendado' && $unpublish['actualizaciones'] === '6' && $unpublish['id_empleado_dueno'] === '99', 'Despublicación.');
$meta = static fn(string $key) => $db->getVar("SELECT meta_value FROM wp_postmeta WHERE post_id = 150851 AND meta_key = ?", [$key]);
$assert($meta('entregas') === '3' && $meta('estado') === 'Arrendado' && $meta('id_acta_entrega') === (string) $act['_ID'], 'Ficha del inmueble en WordPress.');
$assert((int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket WHERE id_ticket = '900'") === 1 && (int) $db->getVar("SELECT COUNT(*) FROM wp_jet_cct_historial_del_inmueble WHERE tipo_reporte = 'Entregado'") === 1, 'Historial del caso y del inmueble.');
try {
  $call('deliveryActCreate', $call('deliveryActContext', 900));
  $assert(false, 'No se crea una segunda acta para el mismo contrato.');
} catch (DomainException) {
}
$list = $call('renderDeliveryActPanel', $call('deliveryActContext', 900), 'list', 0);
$assert(str_contains($list, 'Firma: No enviado') && str_contains($list, 'data-esign-open="send"'), 'El listado ofrece Enviar a firma.');

// Enviar a firma sin las columnas creadas: mensaje claro. Con columnas (las del test): estado Enviado y huella.
$actRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$signForm = $call('renderDeliverySignatureForm', 'acta', $actRow, 'send');
$assert(str_contains($signForm, 'value="Pedro Pérez"') && str_contains($signForm, 'Firma automática: <strong>Funcionario QA</strong>'), 'Formulario de firma con el arrendatario y el funcionario.');
$db->update('wp_jet_cct_actas_de_entrega', ['id_esignatures' => 'c-1', 'estado_firma' => DeliverySignature::SENT, 'huella_firma' => DeliverySignature::fingerprint($call('deliverySignatureFields', 'acta', $actRow))], ['_ID' => (int) $actRow['_ID']]);
$actRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$status = $call('deliverySignatureStatus', 'acta', $actRow);
$assert($status['sent'] && !$status['changed'], 'Recién enviada no está cambiada.');
$_POST = ['observaciones' => 'Llave adicional entregada', 'fecha_entrega' => '2026-12-12T16:10'] + $actPost;
$call('deliveryActUpdate', $call('deliveryActContext', 900), (int) $actRow['_ID']);
$actRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$assert($db->getVar('SELECT fecha_entrega FROM wp_jet_cct_inventario WHERE _ID = 31') === (string) DeliveryDate::parse('2026-12-12T16:10') && str_contains($call('renderDeliveryActPanel', $call('deliveryActContext', 900), 'list', 0), '12 de diciembre de 2026, 4:10 p. m.'), 'Editar la hora la cambia también en el inventario y se ve en el listado.');
$assert($call('deliverySignatureStatus', 'acta', $actRow)['changed'], 'Editar el acta después de enviarla pide reenviarla.');
$list = $call('renderDeliveryActPanel', $call('deliveryActContext', 900), 'list', 0);
$assert(str_contains($list, 'data-esign-open="signer"') && str_contains($list, 'data-esign-open="resend"') && str_contains($list, 'Se editó después de enviarlo a firma'), 'Enviada: Editar firmante y Reenviar, con aviso de cambios.');

// Webhook: firmado guarda el PDF; un contrato que no es el vigente no cambia nada.
$webhookApi = new ESignatures('token', false, static function (string $method, string $path) {
  return ['data' => ['contract' => ['id' => 'c-1', 'status' => 'signed', 'metadata' => 'acta:1', 'contract_pdf_url' => 'https://esignatures.test/c-1.pdf']]];
});
$webhook = new DeliverySignatureWebhook($db, $webhookApi, static fn(string $url): string => 'https://panel.test/file.php?n=firmado.pdf');
$assert(str_contains($webhook->process(['status' => 'contract-signed', 'data' => ['contract' => ['id' => 'c-1']]]), 'Firmado'), 'El aviso de firma deja el acta firmada.');
$actRow = $db->getRow('SELECT * FROM wp_jet_cct_actas_de_entrega LIMIT 1');
$assert($actRow['estado_firma'] === 'Firmado' && $actRow['pdf_firmado'] === 'https://panel.test/file.php?n=firmado.pdf', 'PDF firmado guardado.');
$assert(str_contains($webhook->process(['status' => 'contract-signed', 'data' => ['contract' => ['id' => 'otro']]]), 'no es el vigente'), 'Un contrato viejo no cambia nada.');
$assert(str_contains($webhook->process(['status' => 'contract-viewed', 'data' => ['contract' => ['id' => 'c-1']]]), 'Ignorado'), 'Otros avisos se ignoran.');
$list = $call('renderDeliveryActPanel', $call('deliveryActContext', 900), 'list', 0);
$assert(str_contains($list, 'Firma: Firmado') && str_contains($list, 'Ver PDF firmado') && !str_contains($list, 'data-esign-open'), 'Firmada: solo ver el PDF.');
$assert(!str_contains($list, 'data-delivery-act-edit-btn') && str_contains($list, 'acta-entrega.php?numero=' . $actRow['_ID']) && str_contains($list, 'data-scm-copy-link'), 'Firmada: sin Editar; Ver abre la vista nativa y se puede copiar el vínculo firmado.');
try {
  $call('deliveryActUpdate', $call('deliveryActContext', 900), (int) $actRow['_ID']);
  $assert(false, 'Un acta firmada no se edita.');
} catch (DomainException $error) {
  $assert(str_contains($error->getMessage(), 'ya fue firmada'), $error->getMessage());
}

// Vista nativa del acta (reemplaza acta-de-entrega de WordPress).
$actView = new \SCM\Modules\DeliveryAct\DeliveryActPublicView($db, static fn(int $id): string => 'https://panel.test/inventario.php?numero=' . $id . '&sig=x');
$actHtml = (string) $actView->render((int) $actRow['_ID'])['content'];
foreach (['Acta de entrega #' . $actRow['_ID'], '12 de diciembre de 2026, 4:10 p. m.', 'Pedro Pérez', 'Llave adicional entregada', 'Lectura inicial', '32516', 'Firmada electrónicamente', 'inventario.php?numero=31', 'data-scm-print', 'Acta de entrega realizada por SKC SuCasa Inmobiliaria', 'Quien recibe'] as $needle) {
  $assert(str_contains($actHtml, $needle), 'Falta en la vista del acta: ' . $needle);
}
$db->update('wp_jet_cct_actas_de_entrega', ['sucursal' => 'SUCURSAL-OCULTA'], ['_ID' => (int) $actRow['_ID']]);
$assert(!str_contains((string) $actView->render((int) $actRow['_ID'])['content'], 'SUCURSAL-OCULTA'), 'La vista del acta no muestra la sucursal.');
$assert(!str_contains($actHtml, 'Fecha de corte</span><strong>-'), 'Sin fecha de corte no sale la fila.');
$assert($actView->render(99999)['status'] === 404 && $actView->render(0)['status'] === 400, 'Acta inexistente o número inválido.');
$signedActUrl = \SCM\App\SuCasaControlServiciosInmobiliarios::signedDeliveryActPublicUrl(7);
parse_str((string) parse_url($signedActUrl, PHP_URL_QUERY), $actQuery);
$assert(str_contains($signedActUrl, 'acta-entrega.php?numero=7') && \SCM\App\SuCasaControlServiciosInmobiliarios::deliveryActPublicSignatureValid(7, (int) $actQuery['expires'], (string) $actQuery['sig']) && !\SCM\App\SuCasaControlServiciosInmobiliarios::deliveryActPublicSignatureValid(8, (int) $actQuery['expires'], (string) $actQuery['sig']), 'Enlace firmado del acta, que no sirve para otro número.');

// Webhook: la anulación de un inventario que se eliminó en el panel no pide reenviarlo.
$db->update('wp_jet_cct_inventario', ['id_esignatures' => 'c-inv', 'estado_firma' => DeliverySignature::WITHDRAWN, 'cct_status' => 'trash'], ['_ID' => 31]);
$withdrawnApi = new ESignatures('token', false, static fn(string $method, string $path): array => ['data' => ['contract' => ['id' => 'c-inv', 'status' => 'withdrawn', 'metadata' => 'inventario:31']]]);
$historyBefore = (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket');
$assert(str_contains((new DeliverySignatureWebhook($db, $withdrawnApi, static fn(string $url): string => ''))->process(['status' => 'contract-withdrawn', 'data' => ['contract' => ['id' => 'c-inv']]]), 'eliminado en el panel') && (int) $db->getVar('SELECT COUNT(*) FROM wp_jet_cct_historial_del_ticket') === $historyBefore, 'Inventario eliminado: la anulación no deja historial de reenviar.');
$assert(ESignatures::validSignature('{"a":1}', hash_hmac('sha256', '{"a":1}', 'tok'), 'tok') && !ESignatures::validSignature('{"a":1}', 'x', 'tok'), 'Firma del aviso.');

echo "delivery-signature-check: OK\n";
