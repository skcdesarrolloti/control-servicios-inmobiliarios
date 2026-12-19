<?php

declare(strict_types=1);

// Plan de desocupaciones, avisos, informe y popups: datos sintéticos, sin base de datos ni envíos reales.
require dirname(__DIR__) . '/vendor/autoload.php';
date_default_timezone_set('America/Bogota');
if (!defined('SCM_APP_SECRET')) define('SCM_APP_SECRET', 'synthetic-vacate-secret');
if (!defined('SCM_BASE_URL')) define('SCM_BASE_URL', 'https://panel.example.test/public');

use SCM\Core\Database;
use SCM\Modules\ContractMovements\ContractVacateNotices;
use SCM\Modules\ContractMovements\ContractVacatePlan;
use SCM\Modules\ContractMovements\VacateReportDocument;
use SCM\Modules\ContractMovements\VacateReportService;

$check = static function (bool $condition, string $message): void {
  if (!$condition) throw new RuntimeException($message);
  echo 'PASS: ' . $message . PHP_EOL;
};
$ts = static fn(string $date): string => (string) (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('America/Bogota')))->getTimestamp();
$byId = static function (array $entries): array {
  $out = [];
  foreach ($entries as $entry) $out[$entry['id_contrato']] = $entry;
  return $out;
};

$contracts = [
  10 => ['_ID' => 10, 'contrato' => '688', 'estado' => 'Entregado', 'fin_contrato' => $ts('2026-12-10'), 'propiedad_horizontal' => 'Si', 'copropiedad' => 'Conjunto Alto Faro', 'arrendatario' => 'Ana', 'direccion' => 'CL 1', 'inmueble' => '501', 'valor_canon' => '1.000.000'],
  11 => ['_ID' => 11, 'contrato' => '700', 'estado' => 'Entregado', 'fin_contrato' => $ts('2027-05-30'), 'propiedad_horizontal' => 'No', 'valor_canon' => '2.000.000'],
  12 => ['_ID' => 12, 'contrato' => '701', 'estado' => 'Por recibir', 'fin_contrato' => $ts('2026-12-20'), 'propiedad_horizontal' => '', 'id_copropiedad' => '33', 'copropiedad' => ''],
  13 => ['_ID' => 13, 'contrato' => '702', 'estado' => 'Recibido', 'fin_contrato' => $ts('2027-06-01'), 'fecha_recibo' => $ts('2026-12-05'), 'valor_canon' => '900.000'],
  14 => ['_ID' => 14, 'contrato' => '703', 'estado' => 'Entregado', 'fin_contrato' => $ts('2026-12-28')],
  15 => ['_ID' => 15, 'contrato' => '704', 'estado' => 'Entregado', 'fin_contrato' => $ts('2026-12-15')],
  16 => ['_ID' => 16, 'contrato' => '705', 'estado' => 'Entregado', 'fin_contrato' => $ts('2026-10-25')],
];
$letters = [
  // Carta de no prórroga contestada y sin recibo: sale en el mes de su fecha de terminación.
  ['_ID' => 900, 'id_ticket' => '10830', 'id_contrato' => '10', 'contrato' => '688', 'tema_ayuda' => 'No prorroga de contrato', 'estado' => 'Cerrado', 'estado_administrativo' => 'Finalizado', 'fecha_terminacion_contrato' => $ts('2026-12-10'), 'cct_created' => '2026-09-30 10:00:00'],
  // Sin contestar: aún no anuncia una salida.
  ['_ID' => 901, 'id_ticket' => '11600', 'id_contrato' => '11', 'contrato' => '700', 'tema_ayuda' => 'Terminacion de contrato', 'estado' => 'Nuevo', 'estado_administrativo' => 'Nuevo', 'fecha_terminacion_contrato' => '', 'cct_created' => '2026-12-02 10:00:00'],
  // Contestada sin fecha en el caso: usa el fin del contrato. Llega por el número de contrato.
  ['_ID' => 902, 'id_ticket' => '11469', 'id_contrato' => '', 'contrato' => '703', 'tema_ayuda' => 'Terminación de contrato', 'estado' => 'Cerrado', 'estado_administrativo' => 'Finalizado', 'cct_created' => '2026-11-20 10:00:00', 'solicitud_estado' => 'Dentro de término'],
  // Anulada: nunca cuenta.
  ['_ID' => 903, 'id_ticket' => '11700', 'id_contrato' => '15', 'contrato' => '704', 'tema_ayuda' => 'No prorroga de contrato', 'estado' => 'Anulado', 'estado_administrativo' => 'Finalizado', 'fecha_terminacion_contrato' => $ts('2026-12-15'), 'cct_created' => '2026-11-20 10:00:00'],
  // Contestada, pero luego hubo recibo con otra fecha: manda el recibo.
  ['_ID' => 904, 'id_ticket' => '11800', 'id_contrato' => '12', 'contrato' => '701', 'tema_ayuda' => 'No prorroga de contrato', 'estado' => 'Cerrado', 'estado_administrativo' => 'Finalizado', 'fecha_terminacion_contrato' => $ts('2026-12-20'), 'cct_created' => '2026-12-12 10:00:00'],
];
$receipts = [
  ['_ID' => 950, 'id_ticket' => '11677', 'id_contrato' => '12', 'contrato' => '701', 'estado' => 'Nuevo', 'estado_administrativo' => 'Nuevo', 'fecha_terminacion_contrato' => $ts('2026-12-18'), 'cct_created' => '2026-12-01 09:00:00'],
  // Recibo cerrado de un contrato que sigue entregado: no anuncia salida.
  ['_ID' => 951, 'id_ticket' => '11097', 'id_contrato' => '11', 'contrato' => '700', 'estado' => 'Cerrado', 'estado_administrativo' => 'Finalizado', 'fecha_terminacion_contrato' => $ts('2026-10-31'), 'cct_created' => '2026-10-22 09:00:00'],
  // Recibo cerrado de un contrato recibido: explica su origen.
  ['_ID' => 952, 'id_ticket' => '11336', 'id_contrato' => '13', 'contrato' => '702', 'estado' => 'Cerrado', 'estado_administrativo' => 'Recibido', 'fecha_terminacion_contrato' => $ts('2026-12-05'), 'cct_created' => '2026-11-09 09:00:00'],
  // Recibo abierto de un mes anterior sin recibir: pendiente atrasado.
  ['_ID' => 953, 'id_ticket' => '11312', 'id_contrato' => '16', 'contrato' => '705', 'estado' => 'Nuevo', 'estado_administrativo' => 'Nuevo', 'fecha_terminacion_contrato' => $ts('2026-11-30'), 'cct_created' => '2026-11-05 09:00:00'],
];
$notices = [
  // Aviso de multa de tres cánones, más reciente que la carta: imprevisto y manda su fecha.
  ['id' => 1, 'contract_id' => 11, 'contrato' => '700', 'vacate_date' => '2026-12-22', 'reason' => 'indemnizacion', 'note' => 'Paga 3 cánones', 'created_by_name' => 'Cartera', 'created_at' => strtotime('2026-12-10 08:00:00')],
  // Aviso antes del recibo del contrato 12: el recibo es más reciente y manda.
  ['id' => 2, 'contract_id' => 12, 'contrato' => '701', 'vacate_date' => '2026-12-31', 'reason' => 'fin_contrato', 'note' => '', 'created_by_name' => 'Cartera', 'created_at' => strtotime('2026-11-15 08:00:00')],
];

$entries = $byId(ContractVacatePlan::merge($contracts, $receipts, $letters, $notices));
$check(isset($entries['10']) && $entries['10']['fin'] === '2026-12-10' && $entries['10']['origen'] === 'no_prorroga' && $entries['10']['origen_label'] === 'Carta de no prórroga respondida #10830', 'una carta contestada sin recibo sale en el mes en que termina');
$check($entries['10']['copropiedad'] === 'Conjunto Alto Faro' && $entries['12']['copropiedad'] === 'Copropiedad', 'propiedad horizontal o id de copropiedad marcan el inmueble');
$check(isset($entries['14']) && $entries['14']['fin'] === '2026-12-28' && str_contains($entries['14']['fuentes'][0]['detalle'], 'dentro de término'), 'una carta sin fecha en el caso usa el fin del contrato y se cruza por número de contrato');
$check(!isset($entries['15']), 'una carta anulada no cuenta');
$check($entries['11']['fin'] === '2026-12-22' && $entries['11']['origen'] === 'aviso' && $entries['11']['imprevisto'] && str_contains($entries['11']['imprevisto_motivo'], 'indemnización'), 'el aviso de multa manda la fecha y es imprevisto (la carta sin contestar y el recibo cerrado no cuentan)');
$check($entries['12']['fin'] === '2026-12-18' && $entries['12']['origen'] === 'recibo' && $entries['12']['caso'] === '11677' && count($entries['12']['fuentes']) === 3, 'entre aviso, recibo y carta manda el aviso o recibo más reciente, y las demás quedan como apoyo');
$check($entries['13']['abierto'] === false && $entries['13']['recibo'] === '2026-12-05', 'un contrato recibido queda cerrado con su fecha de recibo');

$early = $byId(ContractVacatePlan::merge([20 => ['_ID' => 20, 'contrato' => '800', 'estado' => 'Entregado', 'fin_contrato' => $ts('2027-04-16')]], [['_ID' => 960, 'id_ticket' => '1', 'id_contrato' => '20', 'contrato' => '800', 'estado' => 'Nuevo', 'fecha_terminacion_contrato' => $ts('2026-12-12'), 'cct_created' => '2026-12-11 08:00:00']], [], []));
$check($early['20']['imprevisto'] && str_contains($early['20']['imprevisto_motivo'], 'antes del fin del contrato (16/04/2027)'), 'salir más de 15 días antes del fin del contrato es imprevisto');
$onTime = $byId(ContractVacatePlan::merge([21 => ['_ID' => 21, 'contrato' => '801', 'estado' => 'Entregado', 'fin_contrato' => $ts('2026-12-20')]], [['_ID' => 961, 'id_ticket' => '2', 'id_contrato' => '21', 'contrato' => '801', 'estado' => 'Nuevo', 'fecha_terminacion_contrato' => $ts('2026-12-08'), 'cct_created' => '2026-12-01 08:00:00']], [], []));
$check(!$onTime['21']['imprevisto'], 'salir hasta 15 días antes del fin no es imprevisto');

$today = new DateTimeImmutable('2026-12-16', new DateTimeZone('America/Bogota'));
$list = ContractVacatePlan::merge($contracts, $receipts, $letters, $notices);
$report = ContractVacatePlan::monthReport($list, $contracts, 2026, 12, $today);
$check(array_column($report['realizadas'], 'contrato') === ['702'] && $report['realizadas'][0]['origen_label'] === 'Caso de recibo #11336' && $report['realizadas'][0]['imprevisto'], 'realizadas: recibidos del mes con su origen; el que sale meses antes del fin es imprevisto');
$check(array_column($report['pendientes'], 'contrato') === ['688', '701', '700', '703'], 'pendientes: los del mes sin recibir, en orden de fecha');
$check($report['pendientes'][0]['vencida'] === true && $report['pendientes'][3]['vencida'] === false, 'la fecha ya pasada se marca vencida');
$check(array_column($report['atrasadas'], 'contrato') === ['705'], 'atrasadas: debían salir en los 90 días anteriores y siguen sin recibir');
$check(array_column($report['imprevistos'], 'contrato') === ['702', '700'] && $report['imprevistos'][0]['situacion'] === 'Realizada' && $report['imprevistos'][1]['situacion'] === 'Pendiente', 'imprevistos: realizadas y pendientes no planeadas');
$check($report['totales']['con_copropiedad'] === 2 && $report['totales']['canon_realizadas'] === 900000 && $report['periodo'] === 'diciembre de 2026', 'totales del mes');
$check($report['proximas'] === [] && $report['totales']['proximas'] === 0, 'sin salidas confirmadas después del mes no hay próximas');

// Próximas: salidas confirmadas de los meses siguientes, también del año que viene (para no pagar lo que ya sale).
$later = $contracts + [
  17 => ['_ID' => 17, 'contrato' => '706', 'estado' => 'Entregado', 'fin_contrato' => $ts('2027-01-31'), 'arrendatario' => 'Luis', 'direccion' => 'CL 7', 'inmueble' => '507', 'valor_canon' => '1.500.000', 'propiedad_horizontal' => 'Si', 'copropiedad' => 'Edificio Sol'],
  18 => ['_ID' => 18, 'contrato' => '707', 'estado' => 'Entregado', 'fin_contrato' => $ts('2027-03-15'), 'valor_canon' => '800.000'],
  19 => ['_ID' => 19, 'contrato' => '708', 'estado' => 'Entregado', 'fin_contrato' => $ts('2027-02-28'), 'valor_canon' => '700.000'],
];
$laterNotices = array_merge($notices, [
  ['id' => 3, 'contract_id' => 17, 'contrato' => '706', 'vacate_date' => '2027-01-20', 'reason' => 'fin_contrato', 'note' => '', 'created_by_name' => 'Cartera', 'created_at' => strtotime('2026-12-12 08:00:00')],
  ['id' => 4, 'contract_id' => 18, 'contrato' => '707', 'vacate_date' => '2027-03-15', 'reason' => 'fin_contrato', 'note' => '', 'created_by_name' => 'Cartera', 'created_at' => strtotime('2026-12-12 08:00:00')],
]);
$laterReport = ContractVacatePlan::monthReport(ContractVacatePlan::merge($later, $receipts, $letters, $laterNotices), $later, 2026, 12, $today);
$check(array_column($laterReport['proximas'], 'contrato') === ['706', '707'] && $laterReport['proximas'][0]['fecha'] === '2027-01-20', 'próximas: salidas confirmadas de enero y marzo de 2027 en el informe de diciembre; sin aviso (708) no entra');
$check($laterReport['totales']['proximas'] === 2 && $laterReport['totales']['canon_proximas'] === 2300000 && array_column($laterReport['pendientes'], 'contrato') === ['688', '701', '700', '703'], 'las próximas no se mezclan con las pendientes del mes y suman su canon');
$laterHtml = VacateReportDocument::sections($laterReport);
$check(str_contains($laterHtml, 'Próximas salidas confirmadas') && str_contains($laterHtml, 'Enero de 2027 · 1 contrato') && str_contains($laterHtml, 'Marzo de 2027 · 1 contrato'), 'el informe las lista mes a mes, con la cantidad y el canon de cada mes');
$check(!str_contains(VacateReportDocument::sections(array_diff_key($laterReport, ['proximas' => true])), 'Próximas salidas confirmadas'), 'los informes guardados antes de esta sección se ven como se enviaron');

$popup = ContractVacatePlan::moveOutAlertGroups($list, $contracts, $today);
$check(count($popup) === 2 && $popup[0]['count'] === 4 && $popup[1]['label'] === 'Ya recibidos este mes' && $popup[0]['popup_action'] === null, 'el popup del mes lista por recibir y recibidos; sin permiso no hay botón a la vista');
$check(str_contains($popup[0]['rows'][0]['meta'], 'Carta de no prórroga respondida #10830'), 'el popup dice de dónde sale cada contrato');
$check(ContractVacatePlan::moveOutAlertGroups([], [], $today) === [], 'sin pendientes no hay popup');
$coprop = ContractVacatePlan::copropiedadAlertGroups($list, $today, true);
$check(count($coprop) === 1 && $coprop[0]['count'] === 2 && $coprop[0]['popup'] === 'Bloquear en copropiedad · inmuebles por salir' && $coprop[0]['show_all'] === true, 'el popup grande de copropiedad lista los de propiedad horizontal por salir');
$check($coprop[0]['rows'][0]['title'] === 'Contrato #688 · Conjunto Alto Faro' && $coprop[0]['rows'][0]['badge'] === 'Debía salir hace 6 días' && $coprop[0]['popup_action']['tab'] === 'metricas_por_terminar', 'cada fila trae copropiedad y días');
$check(ContractVacatePlan::copropiedadAlertGroups($list, new DateTimeImmutable('2027-03-01', new DateTimeZone('America/Bogota'))) === [], 'fuera de la ventana de 30 días no hay popup de copropiedad');

// Avisos: validaciones antes de tocar la base de datos.
$notice = new ContractVacateNotices(new Database(new PDO('sqlite::memory:')));
$actor = ['employee_id' => '1047', 'name' => 'Cartera'];
$error = static function (callable $fn): string {
  try { $fn(); } catch (DomainException $e) { return $e->getMessage(); }
  return '';
};
$future = (new DateTimeImmutable('+20 days', new DateTimeZone('America/Bogota')))->format('Y-m-d');
$check(str_contains($error(fn() => $notice->create(['_ID' => 1, 'estado' => 'Recibido'], $future, 'fin_contrato', '', $actor)), 'Entregados o Por recibir'), 'solo se avisa la desocupación de contratos vigentes');
$check(str_contains($error(fn() => $notice->create(['_ID' => 1, 'estado' => 'Entregado'], '2026-13-40', 'fin_contrato', '', $actor)), 'fecha prevista'), 'la fecha debe ser válida');
$check(str_contains($error(fn() => $notice->create(['_ID' => 1, 'estado' => 'Entregado'], '2020-01-01', 'fin_contrato', '', $actor)), 'últimos 60 días'), 'la fecha no puede ser muy antigua');
$check(str_contains($error(fn() => $notice->create(['_ID' => 1, 'estado' => 'Entregado'], $future, 'inventado', '', $actor)), 'motivo'), 'el motivo debe ser de la lista');
$check(str_contains($error(fn() => $notice->create(['_ID' => 1, 'estado' => 'Entregado'], $future, 'otro', '', $actor)), 'observación'), 'el motivo Otro exige observación');
$check(ContractVacateNotices::isPlanned('fin_contrato') && !ContractVacateNotices::isPlanned('permiso_propietario') && !ContractVacateNotices::isPlanned('indemnizacion'), 'solo el fin de contrato es salida planeada');

// Enlace firmado del informe y documento.
$url = VacateReportService::signedUrl(7);
parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
$check(str_starts_with($url, 'https://panel.example.test/public/informe-desocupaciones.php?numero=7&expires=') && VacateReportService::signatureValid(7, (int) $query['expires'], (string) $query['sig']), 'el enlace del informe va firmado');
$check(!VacateReportService::signatureValid(8, (int) $query['expires'], (string) $query['sig']) && !VacateReportService::signatureValid(7, time() - 10, VacateReportService::signature(7, time() - 10)), 'cambiar el número o usar un enlace vencido no abre el informe');
$html = VacateReportDocument::render(['id' => 7, 'body' => "Análisis del mes\n<script>x</script>", 'data' => $report, 'created_by_name' => 'Royner Guardo', 'created_by_cargo' => 'Cartera', 'created_at' => time()]);
$check(str_contains($html, 'Desocupaciones realizadas') && str_contains($html, 'Contratos pendientes por desocupar') && str_contains($html, 'Imprevistos del mes') && str_contains($html, 'Pendientes de meses anteriores'), 'el informe trae las cuatro secciones');
$check(str_contains($html, '<footer class="vr-sign"><span>Realizado por</span><strong>Royner Guardo - Cartera</strong>') && strrpos($html, 'Realizado por') > strrpos($html, 'Informe del funcionario'), 'quien lo hizo va al final como Realizado por');
$check(!str_contains($html, '<script>') && !preg_match('/sucursal/i', $html) && str_contains($html, 'SKC SuCasa Inmobiliaria') && str_contains($html, 'class="is-coprop"'), 'escapa el texto, no muestra sucursal y marca la copropiedad');
$check(VacateReportService::pdfName(['id' => 7, 'data' => ['periodo' => 'diciembre de 2026']]) === 'Informe-cartera-diciembre-2026.pdf', 'el PDF adjunto se nombra con el periodo');
$service = file_get_contents(dirname(__DIR__) . '/src/Modules/ContractMovements/VacateReportService.php');
$check(str_contains($service, "'payload' => ['attachments' => [['path' => \$pdf['path'], 'name' => \$pdf['name']]]]") && str_contains($service, "['type' => 'header', 'parameters' => [['type' => 'document', 'document' => ['link' => \$pdf['url'], 'filename' => \$pdf['name']]]]]"), 'el PDF va adjunto en el correo y como documento del WhatsApp');
$template = json_decode((string) file_get_contents(dirname(__DIR__) . '/docs/whatsapp-informe-cartera-template.json'), true);
$check($template['components'][0]['type'] === 'HEADER' && $template['components'][0]['format'] === 'DOCUMENT' && substr_count($template['components'][1]['text'], '{{') === 7 && $template['name'] === 'scm_informe_cartera_v1' && VacateReportService::WHATSAPP_TEMPLATE === 'scm_informe_cartera_v1', 'la plantilla scm_informe_cartera_v1 lleva el PDF en el encabezado y las siete variables del cuerpo');
$bodyStart = strpos($service, "['type' => 'body', 'parameters' => [");
$bodyParams = $bodyStart === false ? '' : substr($service, $bodyStart, strpos($service, "['type' => 'button'", $bodyStart) - $bodyStart);
$check(substr_count($bodyParams, "['type' => 'text', 'text' =>") === 7, 'el WhatsApp envía las siete variables del cuerpo');
// Informe de cartera: ocupaciones y desocupaciones con la tabla completa de Cartera.
$cols = ['id', 'contrato', 'estado', 'ingreso', 'egreso', 'fin', 'canon', 'tipo', 'destinacion', 'gestion', 'funcionario', 'direccion', 'arrendatario', 'inmueble', 'entrega', 'inicio', 'recibo', 'admin', 'meses', 'dias_gracia', 'dias_gracia_fuente', 'estado_simi', 'obs_simi', 'derechos', 'tasa_admin'];
$move = static fn(array $values): array => array_combine($cols, $values) + ['funcionario_nombre' => 'Ana Funcionaria'];
$detail = [
  'ocupaciones' => [
    $move([10, '688', 'entregado', '2026-12-02', null, '2027-12-01', 1500000, 'Apartamento', 'Vivienda', '', '7', 'CL 1', 'Ana', '501', null, '2026-12-02', null, 200000, 12, 15, 'mandato', 'Correcto', '', 10, 8.5]) + ['fecha' => '2026-12-02', 'fecha_respaldo' => true],
    $move([30, '900', 'entregado', '2026-12-09', null, '2027-12-08', 3000000, 'Local', 'Comercio', '', '7', 'CR 2', 'Tienda SAS', '510', '2026-12-09', '2026-12-09', null, 0, 12, null, '', '', '', null, null]) + ['fecha' => '2026-12-09', 'fecha_respaldo' => false],
  ],
  'desocupaciones' => [
    $move([13, '702', 'recibido', '2025-06-01', '2026-12-05', '2027-06-01', 900000, 'Casa', 'Vivienda', '', '7', 'KR 9', 'Luis', '502', '2025-06-01', '2025-06-01', '2026-12-05', 0, 24, null, '', 'Incorrecto', 'Canon distinto', null, null]) + ['fecha' => '2026-12-05', 'fecha_respaldo' => false, 'permanencia' => 18],
  ],
  'simi_enabled' => true,
];
$full = ContractVacatePlan::withMovements($report, $detail, $contracts);
$check($full['totales']['ocupaciones'] === 2 && $full['totales']['canon_ocupaciones'] === 4500000 && $full['resumen_ocupaciones']['vivienda'] === 1 && $full['resumen_ocupaciones']['comercio'] === 1 && $full['resumen_ocupaciones']['promedio'] === 2250000, 'ocupaciones del mes con el resumen de vivienda y comercio de Cartera');
$check($full['ocupaciones'][0]['copropiedad'] === 'Conjunto Alto Faro' && $full['realizadas'][0]['origen_label'] === 'Caso de recibo #11336' && $full['realizadas'][0]['imprevisto'] && $full['realizadas'][0]['permanencia'] === 18, 'las desocupaciones conservan origen, imprevisto y copropiedad del plan');
$fullHtml = VacateReportDocument::render(['id' => 8, 'body' => 'Análisis', 'data' => $full]);
$check(str_contains($fullHtml, 'Informe de cartera · diciembre de 2026') && str_contains($fullHtml, 'Ocupaciones del mes') && str_contains($fullHtml, '<th>Fecha entrega</th>') && str_contains($fullHtml, '<th class="is-num">Días de gracia</th>') && str_contains($fullHtml, '<th>Estado actual</th>') && str_contains($fullHtml, '<th class="is-num">Permanencia</th>'), 'el informe trae las tablas completas de ocupaciones y desocupaciones');
$check(str_contains($fullHtml, 'inicio del contrato') && str_contains($fullHtml, '15 días<small>mandato</small>') && str_contains($fullHtml, '8,5%') && str_contains($fullHtml, 'Canon distinto') && str_contains($fullHtml, 'Total · 2 contratos') && str_contains($fullHtml, '$ 4.700.000'), 'las filas muestran fecha de respaldo, días de gracia, porcentajes, SIMI y totales');
$css = VacateReportDocument::styles();
$check(str_contains($css, "url(\"../fonts/noto-sans.ttf\")"), 'el PDF usa la fuente local, sin depender de internet');
$check(str_contains($css, '@media print') && str_contains($css, '@page') && str_contains($css, 'page-break-inside:avoid') && str_contains($css, '.vr-actions{display:none!important}'), 'la impresión es compacta, oculta acciones y no corta filas ni la firma');

echo 'Contract vacate plan checks passed.' . PHP_EOL;
