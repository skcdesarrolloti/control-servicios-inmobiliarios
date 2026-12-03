<?php

declare(strict_types=1);

/** php tests/ticket-completion-multi-quote-check.php
 * Una acta por cotización: varias actas vigentes en un caso y cierre solo con la última.
 * Usa tablas TEMPORARY de la conexión; no crea casos, cobros ni notificaciones reales.
 */
use SCM\Core\Database;
use SCM\Modules\TicketCompletion\CompletionRepository as Repository;
use SCM\Modules\TicketCompletion\CompletionService as Service;
use SCM\Modules\TicketCompletion\CompletionView as View;
use SCM\Support\SchemaInspector;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require dirname(__DIR__) . '/bootstrap/app.php';
set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, $error->getMessage() . "\n" . $error->getTraceAsString() . "\n"); exit(1); });
$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
  if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
  $checks++;
  echo 'PASS: ' . $label . PHP_EOL;
};
$rejects = static function (callable $fn, string $label) use ($assert): void {
  try { $fn(); } catch (DomainException) { $assert(true, $label); return; }
  $assert(false, $label);
};

$prefix = 'scmqa_' . bin2hex(random_bytes(5)) . '_';
$db = new Database(\SCM\Core\App::db()->pdo(), $prefix);
$tables = ['jet_cct_tickets', 'jet_cct_actas_de_satisfaccion', 'jet_cct_reportes_administrativos', 'jet_cct_historial_del_ticket', 'jet_cct_historial_del_inmueble', 'jet_cct_confi_sistema', 'jet_cct_copropiedades', 'jet_cct_cotizacion_mantenimiento'];
foreach ($tables as $name) {
  $db->pdo()->exec('CREATE TEMPORARY TABLE `' . $db->table($name) . '` LIKE `' . \SCM\Core\App::db()->table($name) . '`');
}
$repo = new Repository($db);
$db->pdo()->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $repo->schemaSql()));
$tables[] = 'scm_ticket_completion_acts';
$exists = $columns = [];
foreach ($tables as $name) {
  $table = $db->table($name);
  $exists[$table] = true;
  $columns[$table] = $db->getCol('DESCRIBE `' . $table . '`');
}
foreach (['tableExistsCache' => $exists, 'tableColumnsCache' => $columns] as $property => $value) {
  (new ReflectionProperty(SchemaInspector::class, $property))->setValue($repo->schema, $value);
}

$notifications = [];
$service = new Service($repo, str_repeat('test-secret-', 4), 'http://127.0.0.1:8097', static function ($to, $subject, $html, $options) use (&$notifications): int {
  $notifications[] = compact('to', 'subject', 'html', 'options'); return 1;
});
$actor = ['user_id' => 1, 'employee_id' => '200', 'name' => 'Funcionario Prueba', 'cargo' => 'Coordinador QA', 'email' => 'actor@example.invalid', 'phone' => '3001234567'];
$input = ['signer_role' => 'propietario', 'signer_name' => 'Ana Pérez', 'executor' => 'inmobiliaria', 'items' => [['damage' => 'Fuga en tubería de cocina', 'solution' => 'Se reemplazó el tramo y se verificó presión.']], 'observations' => 'Sin filtración en la prueba final.', 'confirm' => '1', 'source_flow' => 'approved_quote'];
$ticketTable = $db->table('jet_cct_tickets');
$quoteTable = $db->table('jet_cct_cotizacion_mantenimiento');
$seedTicket = static function (int $id) use ($db, $repo, $ticketTable): void {
  $db->insert($ticketTable, $repo->schema->filterTableData($ticketTable, ['_ID' => $id, 'id_ticket' => (string) (9000 + $id), 'estado' => 'En proceso', 'estado_administrativo' => 'En ejecucion', 'id_acta_satisfaccion' => '', 'estado_acta_satisfaccion' => 'No', 'propietario' => 'Ana Pérez', 'correo_propietario' => 'ana@example.invalid', 'arrendatario' => 'Juan Prueba', 'correo_arrendatario' => 'juan@example.invalid', 'inmueble' => '1234', 'contrato' => '555', 'direccion' => 'Calle 1 # 2-3']));
};
$seedQuote = static function (int $id, int $ticketId, string $category, string $state = 'Aprobada') use ($db, $repo, $quoteTable): void {
  $db->insert($quoteTable, $repo->schema->filterTableData($quoteTable, ['_ID' => $id, 'id_ticket' => (string) $ticketId, 'estado' => $state, 'categoria_cotizacion' => $category, 'motivo' => '']));
};
$sign = static function (int $actId) use ($service, $repo, &$notifications): array {
  $act = $repo->act($actId);
  $token = $service->token($act);
  $service->requestCode($actId, $token, 'email');
  $code = end($notifications)['options']['otp_code'];
  return $service->sign($actId, $token, ['signature_name' => 'Ana Pérez', 'accepted' => '1', 'consent_version' => '3', 'otp_code' => $code, 'document_hash' => $act['payload_hash']], '127.0.0.1', 'QA');
};
$ticket = static fn(int $id): array => $repo->ticket($id);
$quote = static fn(int $id): array => (array) $db->getRow("SELECT * FROM `{$quoteTable}` WHERE `_ID` = ?", [$id]);

// Caso 1: cotización inicial aprobada + cotización adicional aprobada.
$seedTicket(1);
$seedQuote(7001, 1, 'Inicial');
$seedQuote(7002, 1, 'Adicional');
$assert($repo->quotesInCourse($ticket(1), '7001') === ['7002'] && $repo->quotesInCourse($ticket(1), '7002') === ['7001'], 'each quote sees the other one in course');

$first = $service->create(1, $input + ['source_cotizacion_id' => '7001'], $actor);
$second = $service->create(1, $input + ['source_cotizacion_id' => '7002'], $actor);
$active = $repo->activeActs(1);
$slots = array_map('intval', array_column($active, 'active_slot'));
sort($slots);
$assert(count($active) === 2 && $slots === [1, 2], 'a case holds one active act per quote, each in its own slot');
$rejects(static fn() => $service->create(1, $input + ['source_cotizacion_id' => '7001'], $actor), 'a quote cannot have two active acts');
$rejects(static fn() => $service->create(1, array_replace($input, ['source_flow' => 'ticket_solution', 'executor' => 'propietario']), $actor), 'the case solution act cannot coexist with quote acts');

$panelSecondQuote = (new View())->panel($service->context(1, ['flow' => 'approved_quote', 'quote_id' => '7002']), $service, 0, false);
$assert(str_contains($panelSecondQuote, 'Esta cotización ya tiene un acta sin firmar'), 'form reports the act of the quote being managed');
$assert($service->closesCase($repo->act($first['act_id'])) === false, 'signing the first act will not close the case');

$signedFirst = $sign($first['act_id']);
$afterFirst = $ticket(1);
$assert($signedFirst['status'] === 'signed' && $afterFirst['estado'] === 'En proceso' && $afterFirst['estado_administrativo'] === 'En ejecucion' && (string) $afterFirst['id_acta_satisfaccion'] === '', 'first signature keeps the case open and untouched');
$assert((int) $quote(7001)['id_acta_satisfaccion'] === (int) $signedFirst['legacy_act_id'] && (string) $quote(7002)['id_acta_satisfaccion'] === '' && $repo->quotesInCourse($ticket(1), '7002') === [], 'only the signed quote is marked as finished work');
$assert(json_decode((string) $signedFirst['signed_json'], true)['case_closed'] === false && $service->closesCase($repo->act($first['act_id'])) === false, 'signature evidence records that the case stayed open');
$assert(str_contains((string) $db->getVar('SELECT respuesta FROM `' . $db->table('jet_cct_historial_del_ticket') . '` ORDER BY _ID DESC LIMIT 1'), 'El caso sigue abierto: quedan en curso las cotizaciones #7002'), 'case history explains why it stays open');
$assert(Repository::workflowError($db, $repo->schema, 1, false) === '', 'the open case still accepts responses after a partial signature');

// Archivar el acta pendiente no devuelve el caso a un estado anterior mientras haya otra vigente.
$assert($service->closesCase($repo->act($second['act_id'])) === true, 'the last pending act will close the case');
$signedSecond = $sign($second['act_id']);
$afterSecond = $ticket(1);
$assert($afterSecond['estado'] === 'Cerrado' && $afterSecond['estado_administrativo'] === 'Finalizado' && (int) $afterSecond['id_acta_satisfaccion'] === (int) $signedSecond['legacy_act_id'], 'the last signature closes the case');
$assert(json_decode((string) $signedSecond['signed_json'], true)['case_closed'] === true && (int) $quote(7002)['id_acta_satisfaccion'] === (int) $signedSecond['legacy_act_id'], 'last signature records the closing and finishes its quote');

// Caso 2: la adicional aún no tiene respuesta; firmar la inicial tampoco cierra el caso.
$seedTicket(2);
$seedQuote(7101, 2, 'Inicial');
$seedQuote(7102, 2, 'Adicional', '');
$only = $service->create(2, $input + ['source_cotizacion_id' => '7101'], $actor);
$rejects(static fn() => $service->create(2, $input + ['source_cotizacion_id' => '7102'], $actor), 'an unapproved additional quote cannot get an act');
$sign($only['act_id']);
$assert($ticket(2)['estado'] === 'En proceso', 'an additional quote awaiting response keeps the case open');

// Caso 3: sin cotización adicional todo sigue como antes, aunque existan otras cotizaciones antiguas sin desaprobar.
$seedTicket(3);
$seedQuote(7201, 3, 'Inicial');
$seedQuote(7202, 3, 'Nota');
$legacy = $service->create(3, $input + ['source_cotizacion_id' => '7201'], $actor);
$assert($service->closesCase($repo->act($legacy['act_id'])) === true, 'cases without additional quotes keep closing with their act');
$rejectedArchive = $service->create(3, $input + ['source_cotizacion_id' => '7202'], $actor);
$service->archive($rejectedArchive['act_id'], 'QA retira el acta de la nota', $actor);
$assert($ticket(3)['estado_administrativo'] === 'En ejecucion' && count($repo->activeActs(3)) === 1, 'archiving one act leaves the case state while another act is active');
$sign($legacy['act_id']);
$assert($ticket(3)['estado'] === 'Cerrado', 'single-quote flow still closes the case on signature');

echo $checks . " checks passed; temporary tables only, no real messages sent.\n";
