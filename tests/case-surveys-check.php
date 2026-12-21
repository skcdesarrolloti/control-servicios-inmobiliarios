<?php

declare(strict_types=1);

// Encuesta de atención de los casos: a quién se le pregunta, prueba y activación, envío único, respuesta, revisión y nota.
// SQLite en memoria y envíos simulados: no toca la base real ni manda nada.
require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');
require_once dirname(__DIR__) . '/src/Core/Helpers.php';
define('SCM_APP_SECRET', 'secreto-de-prueba-de-al-menos-32-caracteres');
define('SCM_BASE_URL', 'https://panel.test/public');

use SCM\Core\Database;
use SCM\Modules\CaseSurveys\CaseSurveys;
use SCM\Modules\CaseSurveys\CaseSurveysView;
use SCM\Surveys\SurveyAccess;
use SCM\Surveys\SurveyEngine;
use SCM\Surveys\SurveySettings;

$assert = static function (bool $condition, string $message): void {
  if (!$condition) {
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
  }
  echo 'PASS: ' . $message . PHP_EOL;
};

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema (_ID INTEGER PRIMARY KEY, funcion TEXT, valor TEXT, cct_status TEXT, cct_author_id INTEGER, cct_created TEXT, cct_modified TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, activo TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY, id_ticket TEXT, asunto TEXT, tema_ayuda TEXT, estado TEXT, estado_administrativo TEXT, estado_comercial TEXT, id_empleado TEXT, creador_por TEXT, id_contrato TEXT, fecha_actualizacion INTEGER, solicitante TEXT, correo_solicitante TEXT, celular_solicitante TEXT, indicativo TEXT, propietario TEXT, correo_propietario TEXT, celular_propietario TEXT, indicativo_propietario TEXT, arrendatario TEXT, correo_arrendatario TEXT, celular_arrendatario TEXT, indicativo_arrendatario TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_contratos_arrendamiento (_ID INTEGER PRIMARY KEY, propietario TEXT, correo_propietario TEXT, celular_propietario TEXT, arrendatario TEXT, correo_arrendatario TEXT, celular_arrendatario TEXT)');
foreach (['propietarios', 'arrendatarios', 'copropiedades', 'clientes'] as $table) $pdo->exec("CREATE TABLE wp_jet_cct_{$table} (_ID INTEGER PRIMARY KEY, correo TEXT, bloqueo_email INTEGER DEFAULT 0, bloqueo_whatsapp INTEGER DEFAULT 0)");
$pdo->exec("CREATE TABLE wp_scm_surveys (id INTEGER PRIMARY KEY, panel TEXT, momento TEXT, id_registro INTEGER, numero TEXT DEFAULT '', audiencia TEXT, persona TEXT DEFAULT '', id_empleado TEXT DEFAULT '', fecha INTEGER, estado TEXT, interno TEXT, preguntas TEXT DEFAULT '[]', enviada_en INTEGER DEFAULT 0, vence INTEGER DEFAULT 0, respondida_en INTEGER DEFAULT 0, nota INTEGER DEFAULT 0, respuesta TEXT, comentario TEXT DEFAULT '', contraste TEXT, revisar INTEGER DEFAULT 0, conclusion TEXT DEFAULT '', conclusion_nota TEXT DEFAULT '', conclusion_por TEXT DEFAULT '', conclusion_en INTEGER DEFAULT 0)");
$db = new Database($pdo);
foreach ([['1', 'Quien Prueba', 'prueba@example.test'], ['7', 'Ana Caso', 'ana@example.test'], ['8', 'Luis Caso', 'luis@example.test']] as [$id, $name, $email]) $db->insert('wp_jet_cct_funcionarios', ['id_empleado' => $id, 'nombre' => $name, 'correo' => $email, 'activo' => 'Si']);

$mails = $whatsapps = [];
$surveys = new CaseSurveys($db,
  static function ($to, string $subject, string $html) use (&$mails): bool { $mails[] = [$to, $subject, $html]; return true; },
  static function (string $phone, string $name, array $values, string $reference) use (&$whatsapps): bool { $whatsapps[] = [$phone, $values, $reference]; return true; });
$engine = new SurveyEngine($db, 'inmobiliario');
// Lunes 21 de diciembre de 2026, 9:00 a. m. en Bogotá.
$now = (new DateTimeImmutable('2026-12-21 09:00:00', new DateTimeZone('America/Bogota')))->getTimestamp();
$phone = 3000000000;
$case = static function (int $id, array $data) use ($db, &$phone, $now): void {
  $phone++;
  $db->insert('wp_jet_cct_tickets', $data + ['_ID' => $id, 'id_ticket' => (string) (10000 + $id), 'asunto' => 'Gotera', 'tema_ayuda' => 'Reparaciones necesarias', 'estado' => 'Cerrado', 'estado_administrativo' => 'Finalizado', 'id_empleado' => '1', 'creador_por' => 'Arrendatario',
    'fecha_actualizacion' => $now + 60, 'solicitante' => 'Persona ' . $id, 'correo_solicitante' => 'persona' . $id . '@example.test', 'celular_solicitante' => (string) $phone, 'propietario' => 'Dueña ' . $id, 'correo_propietario' => 'duena' . $id . '@example.test', 'arrendatario' => 'Inquilino ' . $id, 'correo_arrendatario' => 'inquilino' . $id . '@example.test']);
};
$configure = static fn(string $mode, string $employee = '1'): SurveySettings => SurveySettings::save($db, 'inmobiliario', ['modo' => $mode, 'prueba' => $employee, 'minimo' => 1, 'momentos' => ['caso' => ['activo' => true]]], '1', $now);

// A quién se le pregunta.
$who = static function (array $ticket) use ($surveys): string {
  $contact = $surveys->contact($ticket + ['solicitante' => 'S', 'correo_solicitante' => 's@example.test', 'arrendatario' => 'A', 'correo_arrendatario' => 'a@example.test', 'propietario' => 'P', 'correo_propietario' => 'p@example.test']);
  return $contact === null ? '' : $contact['audiencia'] . ':' . $contact['correo'];
};
$assert($who(['creador_por' => 'Propietario']) === 'propietario:s@example.test' && $who(['creador_por' => 'Copropiedad']) === 'copropiedad:s@example.test' && $who(['creador_por' => 'Cliente']) === 'tercero:s@example.test', 'se le pregunta a quien pidió el caso');
$assert($who(['creador_por' => 'Funcionario', 'tema_ayuda' => 'Reparaciones locativas']) === 'arrendatario:a@example.test' && $who(['creador_por' => 'Funcionario', 'tema_ayuda' => 'Contable y tributaria']) === 'propietario:p@example.test', 'si lo creó un funcionario, al arrendatario o al propietario según el tema');
$assert($who(['creador_por' => 'Funcionario', 'tema_ayuda' => 'Procesos juridicos']) === '' && $who(['creador_por' => 'Funcionario', 'tema_ayuda' => 'Reparaciones antes de la entrega']) === '' && $who([]) === '', 'si no se sabe a quién se atendió, no se pregunta');
$assert($surveys->contact(['creador_por' => 'Propietario', 'solicitante' => 'S', 'celular_solicitante' => '123']) === null, 'sin correo ni celular válidos no hay a quién preguntarle');

// Prueba: nace con el funcionario 1 y solo cuenta lo que se cierra desde que arranca.
$case(1, ['fecha_actualizacion' => $now - 3600]);
$assert($surveys->run($now) === ['listas' => 0, 'enviadas' => 0] && SurveySettings::load($db, 'inmobiliario')->isTrial() && SurveySettings::load($db, 'inmobiliario')->since() === $now, 'nace en prueba y no encuesta lo que ya estaba cerrado');
$case(2, []);
$case(3, ['id_empleado' => '7']);
$case(4, ['estado_administrativo' => '', 'estado_comercial' => 'Cerrado']);
$case(5, ['estado_administrativo' => 'Desistido']);
$case(6, ['estado' => 'En proceso']);
$assert($surveys->run($now + 120) === ['listas' => 1, 'enviadas' => 0], 'solo el caso del funcionario de prueba: ni otra persona, ni una tarea comercial, ni uno desistido, ni un caso abierto');
$assert($surveys->run($now + 900) === ['listas' => 0, 'enviadas' => 1] && count($mails) === 1 && count($whatsapps) === 1, 'se envía una vez, por correo y WhatsApp, a los 10 minutos');
$assert($surveys->run($now + 1800) === ['listas' => 0, 'enviadas' => 0], 'un caso se encuesta una sola vez');
$assert($mails[0][0] === 'persona2@example.test' && str_contains($mails[0][2], '/encuesta.php?e=1.') && !str_contains($mails[0][2], 'Quien Prueba') && $whatsapps[0][1] === ['Persona 2', '10002'], 'lleva su enlace y el número del caso, sin nombrar a quien atendió');
$assert(SurveyAccess::verify(str_replace((string) ($now + 900 + SurveyEngine::VALID_SECONDS), '0000000001', $whatsapps[0][2])) === 0, 'el enlace no se puede alterar');

// Respuesta, aviso y revisión.
$assert($engine->answer(1, ['nota' => '2', 'respuesta' => 'no', 'resuelto' => 'parte', 'comentario' => 'Tardaron mucho'], $now + 2000)['revisar'] === true, 'una mala nota pasa a revisión');
$surveys->warn(['id' => 1, 'numero' => '10002', 'id_empleado' => '7']);
$assert($mails[1][0] === ['prueba@example.test'] && !str_contains($mails[1][2], 'Tardaron'), 'en prueba el aviso le llega solo a esa persona y no dice qué respondieron');
$html = CaseSurveysView::render($engine->listing([], '1', $now + 2100), null);
$assert(str_contains($html, 'Caso #10002') && str_contains($html, 'Tardaron mucho') && str_contains($html, 'En prueba.') && !str_contains($html, 'encuesta.php'), 'el panel muestra la respuesta, nunca el enlace');

// Activa para todos.
$configure('activa');
$assert($engine->listing([], '1', $now + 2200)['rows'] === [], 'activa, quien atendió no ve la respuesta');
try {
  $engine->review(1, 'corroborada', 'Me reviso yo', '1', $now + 2300);
  $assert(false, 'quien atendió no se revisa');
} catch (InvalidArgumentException) {
  $assert(true, 'quien atendió no se revisa');
}
$engine->review(1, 'corroborada', 'Se demoró el proveedor', '8', $now + 2300);
$assert($engine->listing([], '8', $now + 2400)['counts']['por_revisar'] === 0, 'otra persona concluye la revisión');
$case(7, ['id_empleado' => '7', 'correo_solicitante' => 'persona2@example.test', 'celular_solicitante' => '+57 ' . 3000000002]);
$case(8, ['id_empleado' => '7', 'correo_solicitante' => 'luis@example.test']);
$db->insert('wp_jet_cct_arrendatarios', ['correo' => 'persona9@example.test', 'bloqueo_email' => 1, 'bloqueo_whatsapp' => 1]);
$case(9, ['id_empleado' => '7']);
$assert($surveys->run($now + 120)['listas'] === 3, 'activa, entran los casos de todos menos el que pidió un funcionario');
$sent = count($mails);
$surveys->run($now + 900);
$assert(array_column(array_slice($mails, $sent), 0) === ['persona3@example.test'], 'no a la misma persona dos veces en la semana ni a quien bloqueó los avisos');

$scores = $engine->scores(90, '', $now + 3000);
$assert($scores['general']['respondidas'] === 1 && $scores['funcionarios'][0]['nombre'] === 'Quien Prueba' && $scores['funcionarios'][0]['nota'] === 2.0 && $scores['funcionarios'][0]['resuelto'] === 0, 'la nota va a quien atendió');
$assert(str_contains(CaseSurveysView::render($engine->listing([], '8', $now), $scores), '2,0'), 'la calificación se ve en el panel');

// Mi calificación: solo promedios, y solo a quien se le está calificando.
$own = $engine->own('1', $now + 3000);
$assert($own['activa'] && $own['periodos'][1]['nota'] === 2.0 && $own['periodos'][1]['respondidas'] === 1 && !str_contains((string) json_encode($own), 'Tardaron'), 'cada quien ve su promedio, nunca los comentarios');
$assert($engine->own('', $now)['activa'] === false, 'sin saber quién es, no se muestra nada');

// Entregas y recibos: a las dos partes, con los datos del contrato. Un momento nuevo no se enciende solo.
$assert(!SurveySettings::load($db, 'inmobiliario')->asksAt('entrega'), 'en un panel ya configurado, lo nuevo queda apagado hasta marcarlo');
SurveySettings::save($db, 'inmobiliario', ['modo' => 'activa', 'prueba' => '1', 'minimo' => 1, 'momentos' => ['caso' => ['activo' => true], 'entrega' => ['activo' => true], 'recibo' => ['activo' => false]]], '1', $now);
$db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => 77, 'propietario' => 'Dueña Contrato', 'correo_propietario' => 'duena@contrato.test', 'arrendatario' => 'Inquilino Contrato', 'correo_arrendatario' => 'inquilino@contrato.test', 'celular_arrendatario' => '3119990000']);
$case(20, ['estado_administrativo' => 'Entregado', 'creador_por' => 'Funcionario', 'id_contrato' => '77', 'tema_ayuda' => 'Entrega de inmuebles']);
$case(21, ['estado_administrativo' => 'Recibido', 'creador_por' => 'Funcionario', 'id_contrato' => '77']);
$sent = count($mails);
$assert($surveys->run($now + 120)['listas'] === 2 && $surveys->run($now + 900)['enviadas'] === 2, 'la entrega pregunta al propietario y al arrendatario; el recibo, desmarcado, no');
$assert(array_column(array_slice($mails, $sent), 0) === ['duena@contrato.test', 'inquilino@contrato.test'] && str_contains($mails[$sent][2], 'la entrega del inmueble'), 'con los contactos del contrato y diciendo que es por la entrega');
$assert(end($whatsapps)[1] === ['Inquilino Contrato', '10020 (entrega del inmueble)'], 'el WhatsApp también lo dice');
$delivery = $db->getRow("SELECT * FROM wp_scm_surveys WHERE momento = 'entrega' LIMIT 1") ?? [];
$assert(array_keys(SurveyEngine::questionsOf($delivery)) === ['nota', 'respuesta', 'claridad'], 'la entrega pregunta si se explicó el proceso');

// Apagada y fuera de horario.
$configure('apagada');
$case(10, []);
$assert($surveys->run($now + 120) === ['listas' => 0, 'enviadas' => 0], 'apagada no hace nada');
$at = static fn(string $time): bool => CaseSurveys::isWorkingTime((new DateTimeImmutable($time, new DateTimeZone('America/Bogota')))->getTimestamp());
$assert($at('2026-12-21 08:00') && !$at('2026-12-21 13:00') && $at('2026-12-21 17:59') && $at('2026-12-19 11:00') && !$at('2026-12-19 15:00') && !$at('2026-12-20 10:00') && !$at('2026-12-25 10:00'), 'solo en horario laboral, sin domingos ni festivos');

$form = CaseSurveysView::settingsForm(SurveySettings::load($db, 'inmobiliario')->view($db));
$assert(str_contains($form, 'value="apagada" checked') && str_contains($form, 'data-survey-moment="caso"') && !str_contains($form, 'data-survey-moment="cierre"'), 'la configuración es la de este panel');

// Cableado: ruta, permisos, menú, Configuración, worker y módulo compartido.
$root = dirname(__DIR__);
$read = static fn(string $path): string => str_replace("\r\n", "\n", (string) file_get_contents($root . '/' . $path));
$app = $read('src/App/SuCasaControlServiciosInmobiliarios.php');
$assert(str_contains($read('src/Http/Api/AuthenticatedActionRouter.php'), "'scm_encuestas_atencion' => 'ajax_handler_case_surveys'") && str_contains($app, 'HandlesCaseSurveys;'), 'rutas AJAX registradas');
$assert(preg_match("/SENSITIVE_DEFAULT_ACTIONS = \[[^\]]*'survey_configure'/", $app) === 1 && str_contains($app, "'encuestas_atencion' => 'Encuestas de atención'"), 'pestaña y acción en los permisos; configurar es sensible');
$assert(str_contains($read('includes/header.php'), "'data-survey-settings'") && str_contains($read('public/assets/js/admin-dashboard-runtime.js'), 'survey_configure: "[data-survey-settings]"') && str_contains($read('public/assets/js/admin-config-groups.js'), '"survey-settings"'), 'entrada en Configuración, oculta sin permiso');
$assert(str_contains($read('bin/queue-worker.php'), 'CaseSurveys($scmDb))->run(time())'), 'la envía el worker de la cola');
$other = dirname($root) . '/control-servicios-comerciales';
foreach (is_dir($other . '/src/Surveys') ? array_merge(glob($root . '/src/Surveys/*.php') ?: [], [$root . '/public/assets/css/public-survey.css']) : [] as $file) {
  $relative = substr($file, strlen($root) + 1);
  $assert($read($relative) === str_replace("\r\n", "\n", (string) file_get_contents($other . '/' . $relative)), basename($file) . ' es igual en el panel comercial');
}
