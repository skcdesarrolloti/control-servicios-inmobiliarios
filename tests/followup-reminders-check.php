<?php

declare(strict_types=1);

// Recordatorios por falta de respuesta: reglas del motor, orígenes y respuesta desde el enlace, con SQLite y cola simulada.
require dirname(__DIR__) . '/vendor/autoload.php';

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Modules\FollowupReminders\FollowupReminderService;
use SCM\Modules\FollowupReminders\FollowupReminderSource;
use SCM\Modules\FollowupReminders\Sources\LegalCommunicationFollowupSource;
use SCM\Modules\FollowupReminders\Sources\PreventiveNoAccessFollowupSource;
use SCM\Modules\FollowupReminders\Sources\QuoteFollowupSource;
use SCM\Modules\LegalCases\LegalCaseService;
use SCM\Modules\LegalCases\LegalCommunicationService;
use SCM\Modules\LegalCases\LegalDeliveryGateway;
use SCM\Modules\LegalCases\LegalPublicReplyService;

define('SCM_APP_SECRET', 'secreto-de-prueba');
define('SCM_BASE_URL', 'https://sucasainmobiliaria.com.co/panel');

$check = static function (bool $condition, string $message): void {
  if (!$condition) {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
  }
  echo "OK: {$message}\n";
};
$fails = static function (callable $work, string $expected) use ($check): void {
  try {
    $work();
  } catch (\DomainException $error) {
    $check(str_contains($error->getMessage(), $expected), 'Rechaza: ' . $expected);
    return;
  }
  $check(false, 'Debió rechazar: ' . $expected);
};

/** SQLite con el DDL de MySQL traducido (igual que tests/legal-case-flow-check.php). */
final class FollowupTestPdo extends PDO
{
  public function __construct()
  {
    parent::__construct('sqlite::memory:');
    $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  }

  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    if (str_contains($query, 'information_schema.TABLES')) $query = "SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1";
    if (preg_match('/^DESCRIBE `([^`]+)`/', $query, $m)) $query = "SELECT name AS Field FROM pragma_table_info('{$m[1]}')";
    return parent::prepare($query, $options);
  }

  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
  {
    $stmt = $this->prepare($query);
    $stmt->execute();
    if ($fetchMode !== null) $stmt->setFetchMode($fetchMode, ...$fetchModeArgs);
    return $stmt;
  }

  public function exec(string $statement): int|false
  {
    if ($this->inTransaction() && preg_match('/^\s*(CREATE|ALTER|DROP)\s/i', $statement) === 1) throw new RuntimeException('DDL inside a transaction');
    if (str_contains($statement, 'ENGINE=InnoDB')) {
      $statement = str_replace(['BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY', ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'], ['INTEGER PRIMARY KEY AUTOINCREMENT', ''], $statement);
      $statement = (string) preg_replace('/,\s*UNIQUE KEY \w+ \((\w+)\)/', ', UNIQUE ($1)', $statement);
      $statement = (string) preg_replace('/,\s*KEY \w+ \(\w+\)/', '', $statement);
    }
    return parent::exec($statement);
  }
}

final class FollowupFakeGateway extends LegalDeliveryGateway
{
  public array $emails = [];
  public array $whatsapp = [];
  public function ready(): bool { return true; }
  public function email(string $to, string $subject, string $html, array $options): bool { $this->emails[] = compact('to', 'subject', 'html', 'options'); return true; }
  public function whatsapp(string $phone, string $name, string $message, array $meta): bool { $this->whatsapp[] = compact('phone', 'name', 'message', 'meta'); return true; }
  public function lookup(string $dedupePrefix): ?array { return null; }
}

/** Origen controlable para probar el motor sin tablas del panel. */
final class FakeSource implements FollowupReminderSource
{
  public ?array $done = null;
  public array $records = [];
  public function name(): string { return 'cotizacion'; }
  public function check(array $reminder): ?array { return $this->done; }
  public function link(array $reminder): string { return 'https://sucasainmobiliaria.com.co/panel/cotizacion-mantenimiento.php?numero=7&expires=1&sig=x'; }
  public function record(array $reminder, string $text): void { $this->records[] = $text; }
}

$pdo = new FollowupTestPdo();
$db = new Database($pdo, 'wp_');
$pdo->exec('CREATE TABLE wp_jet_cct_confi_sistema(_ID INTEGER PRIMARY KEY, funcion TEXT, valor TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_funcionarios(_ID INTEGER PRIMARY KEY, id_empleado TEXT, nombre TEXT, correo TEXT, celular TEXT, id_cargo TEXT, activo TEXT)');
$pdo->exec("INSERT INTO wp_jet_cct_funcionarios VALUES (7, '5007', 'Ana Contractual', 'ana@example.com', '3001112222', '7', 'Si')");
$pdo->exec('CREATE TABLE wp_jet_cct_contratos_arrendamiento(_ID INTEGER PRIMARY KEY, contrato TEXT, inmueble TEXT, direccion TEXT, propietario TEXT, id_propietario TEXT, correo_propietario TEXT, celular_propietario TEXT, indicativo_propietario TEXT, arrendatario TEXT, id_arrendatario TEXT, correo_arrendatario TEXT, celular_arrendatario TEXT, indicativo_arrendatario TEXT, id_contrato_mandato TEXT)');
$pdo->exec("INSERT INTO wp_jet_cct_contratos_arrendamiento VALUES (9, 'C-100', '401', 'Calle 1 # 2-3', 'Pedro Dueño', '', 'pedro@example.com', '3101234567', '57', 'Laura Inquilina', '', 'laura@example.com', '3117654321', '57', '')");
$pdo->exec('CREATE TABLE wp_jet_cct_tickets(_ID INTEGER PRIMARY KEY, id_ticket TEXT, estado TEXT, estado_administrativo TEXT, id_revision_preventiva TEXT, id_cotizacion_mantenimiento TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_cotizacion_mantenimiento(_ID INTEGER PRIMARY KEY, id_ticket TEXT, estado TEXT, estado_respuesta_cotizacion_mantenimiento TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_historial_del_ticket(_ID INTEGER PRIMARY KEY, cct_status TEXT, cct_author_id TEXT, cct_created TEXT, cct_modified TEXT, id_ticket TEXT, fecha INTEGER, nombre TEXT, respuesta TEXT, id_empleado TEXT, fue_editada TEXT)');

$actor = ['id' => '5007', 'name' => 'Ana Contractual', 'email' => 'ana@example.com', 'phone' => '3001112222', 'cargo' => 'Contractual'];
$bogota = new DateTimeZone('America/Bogota');

// --- Días hábiles: sin domingos ni festivos (8 de diciembre).
$check(FollowupReminderService::addBusinessDays('2026-12-04', 3) === '2026-12-09', 'Suma días hábiles saltando domingo y el festivo del 8 de diciembre.');
$check(FollowupReminderService::addBusinessDays('2026-12-24', 1) === '2026-12-26', 'Salta Navidad.');
$check(FollowupReminderService::dateLabel('2026-12-09') === '9 de diciembre de 2026', 'Fecha en palabras.');

// --- Programar
$service = new FollowupReminderService($db);
$service->ensureSchema();
$service->ensureSchema();
$input = [
  'source' => 'cotizacion', 'source_key' => 'cotizacion:7', 'reference' => 'caso #55', 'subject' => 'la cotización de mantenimiento #7',
  'person' => ['name' => 'Pedro Dueño', 'email' => 'PEDRO@example.com', 'phone' => '+573101234567'], 'channels' => ['email', 'whatsapp'],
  'cc' => [['id' => '5007', 'name' => 'Ana', 'email' => 'ana@example.com'], ['id' => 'x', 'name' => 'Malo', 'email' => 'no-es-correo'], ['id' => '5007', 'name' => 'Ana', 'email' => 'ANA@example.com']],
  'interval_days' => 3, 'max_count' => 2, 'base_date' => '2026-12-04', 'context' => ['quote_id' => 7, 'ticket_pk' => 55], 'sender' => $actor,
];
$fails(static fn() => $service->schedule(['interval_days' => 0] + $input, $actor, '2026-12-04'), 'intervalo');
$fails(static fn() => $service->schedule(['max_count' => 11] + $input, $actor, '2026-12-04'), 'cantidad');
$fails(static fn() => $service->schedule(['person' => ['name' => 'X', 'email' => 'malo', 'phone' => '']] + $input, $actor, '2026-12-04'), 'no tiene correo ni celular');
$fails(static fn() => $service->schedule(['source' => 'otro'] + $input, $actor, '2026-12-04'), 'pendiente');
$id = $service->schedule($input, $actor, '2026-12-04');
$row = $service->find($id);
$check($row['next_date'] === '2026-12-09' && $row['email'] === 'pedro@example.com' && $row['status'] === 'activo', 'Programa el primero a 3 días hábiles del envío original.');
$check(count(json_decode($row['cc_json'], true)) === 1, 'Deja una sola copia válida por correo.');
$again = $service->schedule(['interval_days' => 5] + $input, $actor, '2026-12-04');
$check($again === $id && (int) $service->find($id)['interval_days'] === 5 && (int) $db->getVar('SELECT COUNT(*) FROM wp_scm_followup_reminders') === 1, 'Reprogramar actualiza el activo en vez de duplicarlo.');
$service->schedule($input, $actor, '2026-12-04');
$late = $service->schedule(['source_key' => 'cotizacion:8', 'base_date' => '2026-11-02'] + $input, $actor, '2026-12-04');
$check($service->find($late)['next_date'] === '2026-12-04', 'Si la fecha ya pasó, sale en la siguiente ejecución.');
$service->stop($late, 'Prueba', $actor);
$fails(static fn() => $service->stop($late, 'Otra vez', $actor), 'ya no está activo');

// --- Cron
$gateway = new FollowupFakeGateway($db);
$source = new FakeSource();
$at = static fn(string $when): DateTimeImmutable => new DateTimeImmutable($when, $bogota);
$check($service->process($at('2026-12-09 08:30'), ['cotizacion' => $source], $gateway)['sent'] === 0, 'Antes de las 9:00 no envía.');
$check($service->process($at('2026-12-13 10:00'), ['cotizacion' => $source], $gateway)['sent'] === 0, 'El domingo no envía.');
$check($service->process($at('2026-12-07 10:00'), ['cotizacion' => $source], $gateway)['sent'] === 0, 'Antes de su fecha no envía.');
$result = $service->process($at('2026-12-09 10:00'), ['cotizacion' => $source], $gateway);
$check($result['sent'] === 1 && count($gateway->emails) === 1 && count($gateway->whatsapp) === 1, 'En su fecha envía correo y WhatsApp.');
$mail = $gateway->emails[0];
$check($mail['to'] === 'pedro@example.com' && $mail['options']['internal_cc'] === ['ana@example.com'] && $mail['options']['payload']['reply_to'] === 'ana@example.com', 'El correo va a quien debe responder, con copia a los funcionarios y respuesta al remitente.');
$check(str_contains($mail['subject'], 'la cotización de mantenimiento #7') && str_contains(html_entity_decode($mail['html'], ENT_QUOTES, 'UTF-8'), 'Recordatorio 1 de 2'), 'El correo dice qué está pendiente y qué recordatorio es.');
$params = array_column($gateway->whatsapp[0]['meta']['template_components'][0]['parameters'], 'text');
$check($gateway->whatsapp[0]['meta']['template_name'] === 'scm_recordatorio_respuesta_v1' && $params[2] === '4 de diciembre de 2026' && $params[3] === 'Ana Contractual - Contractual - Cel. 3001112222', 'WhatsApp con la plantilla, la fecha del original y la firma Nombre - Cargo - Cel.');
$check($gateway->whatsapp[0]['meta']['template_components'][1]['parameters'][0]['text'] === 'panel/cotizacion-mantenimiento.php?numero=7&expires=1&sig=x', 'El botón lleva solo la ruta del enlace.');
$row = $service->find($id);
$check((int) $row['sent_count'] === 1 && $row['next_date'] === '2026-12-12', 'Programa el siguiente a N días hábiles.');
$check(count($source->records) === 1 && str_contains($source->records[0], 'Recordatorio automático 1 de 2'), 'Deja traza en el historial del origen.');
$check($service->process($at('2026-12-09 15:00'), ['cotizacion' => $source], $gateway)['sent'] === 0, 'No repite el mismo día.');
$check(($gateway->emails[0]['options']['dedupe_key'] ?? '') === 'followup:' . $id . ':1:email', 'Cada envío lleva su dedupe_key.');

$result = $service->process($at('2026-12-12 10:00'), ['cotizacion' => $source], $gateway);
$row = $service->find($id);
$check($result['exhausted'] === 1 && $row['status'] === 'agotado' && $row['next_date'] === '', 'El último recordatorio lo deja "Sin respuesta".');
$lastMail = $gateway->emails[count($gateway->emails) - 1];
$check($lastMail['to'] === 'ana@example.com' && str_contains($lastMail['subject'], 'Sin respuesta tras 2 recordatorios'), 'Avisa a quien lo programó que se agotaron.');
$check($service->process($at('2026-12-17 10:00'), ['cotizacion' => $source], $gateway)['sent'] === 0, 'Agotado no vuelve a enviar.');

$second = $service->schedule(['source_key' => 'cotizacion:9'] + $input, $actor, '2026-12-04');
$source->done = ['status' => 'respondido', 'reason' => 'La cotización quedó aprobada.'];
$before = count($gateway->emails);
$result = $service->process($at('2026-12-09 10:00'), ['cotizacion' => $source], $gateway);
$check($result['closed'] === 1 && count($gateway->emails) === $before && $service->find($second)['status'] === 'respondido', 'Si ya respondió, lo cierra sin enviar.');
$log = $service->forKey('cotizacion', 'cotizacion:9')[0]['log'];
$check(array_column($log, 'action') === ['programado', 'respondido'], 'La bitácora registra programación y cierre.');

// --- Orígenes reales
$pdo->exec("INSERT INTO wp_jet_cct_tickets VALUES (55, '1055', 'En proceso', 'En espera de respuesta', '', '7')");
$pdo->exec("INSERT INTO wp_jet_cct_cotizacion_mantenimiento VALUES (7, '55', 'Esperando respuesta', 'Esperando respuesta')");
$quote = new QuoteFollowupSource($db);
$fake = ['context_json' => json_encode(['quote_id' => 7, 'ticket_pk' => 55]), 'sender_id' => '5007', 'sender_name' => 'Ana Contractual'];
$check($quote->check($fake) === null, 'Cotización esperando respuesta: sigue.');
$check(QuoteFollowupSource::parseKey('cotizacion:7') === 7 && QuoteFollowupSource::parseKey('cotizacion:7x') === null, 'Valida la clave de la cotización.');
$pdo->exec("UPDATE wp_jet_cct_cotizacion_mantenimiento SET estado = 'Aprobada' WHERE _ID = 7");
$check(($quote->check($fake)['status'] ?? '') === 'respondido', 'Cotización aprobada: respondido.');
$pdo->exec("UPDATE wp_jet_cct_cotizacion_mantenimiento SET estado = 'Anulada' WHERE _ID = 7");
$check(($quote->check($fake)['status'] ?? '') === 'cerrado', 'Cotización anulada: cerrado.');
$quote->record($fake, 'Recordatorio automático 1 de 3.');
$history = $db->getRow('SELECT * FROM wp_jet_cct_historial_del_ticket ORDER BY _ID DESC LIMIT 1');
$check($history['id_ticket'] === '55' && $history['cct_author_id'] === '5007' && $history['id_empleado'] === '5007', 'El historial del caso queda con el id_empleado real de quien lo programó.');

$preventive = new PreventiveNoAccessFollowupSource($db);
$fakePrev = ['context_json' => json_encode(['ticket_pk' => 55])];
$check($preventive->check($fakePrev) === null, 'Preventiva en espera de respuesta: sigue.');
$pdo->exec("UPDATE wp_jet_cct_tickets SET id_revision_preventiva = '31' WHERE _ID = 55");
$check(($preventive->check($fakePrev)['reason'] ?? '') === 'Se registró la revisión preventiva.', 'Con revisión preventiva: respondido.');
$pdo->exec("UPDATE wp_jet_cct_tickets SET id_revision_preventiva = '', estado_administrativo = 'Agendado' WHERE _ID = 55");
$check(($preventive->check($fakePrev)['status'] ?? '') === 'respondido', 'Fuera de "En espera de respuesta": respondido.');
$pdo->exec("UPDATE wp_jet_cct_tickets SET estado = 'Cerrado' WHERE _ID = 55");
$check(($preventive->check($fakePrev)['status'] ?? '') === 'cerrado', 'Caso cerrado: cerrado.');

// --- Casos jurídicos: respuesta desde el enlace
$cases = new LegalCaseService($db, new Settings($db));
$cases->ensureSchema();
$files = new \SCM\Support\StoredFileService(sys_get_temp_dir(), SCM_BASE_URL, SCM_APP_SECRET, 1048576);
$comms = new LegalCommunicationService($db, $cases, $files, $gateway);
$types = $cases->types(true);
$caseId = $cases->create(['name' => 'Caso daños', 'type_id' => $types[0]['id'], 'description' => '', 'contract_id' => 9, 'responsible_id' => '5007', 'opened_date' => '2026-12-01', 'due_date' => '', 'next_action' => ''], $cases->contractParties(9), $actor);
$parties = $cases->detail($caseId)['parties'];
$sent = $comms->send($caseId, ['channels' => ['email', 'whatsapp'], 'subject' => 'Requerimiento', 'body' => '<p>Hola {{nombre_destinatario}}</p>', 'template_id' => 0, 'document_ids' => [], 'recipients' => [['party_id' => $parties[0]['id'], 'kind' => 'to'], ['party_id' => $parties[1]['id'], 'kind' => 'to']]], [], $actor);
$commId = (int) $sent['communication_id'];
$tenantRow = $db->getRow("SELECT * FROM wp_scm_legal_communication_recipients WHERE communication_id = ? AND dedupe_key = ?", [$commId, "legal-comm:{$commId}:1:email"]);
$legal = new LegalCommunicationFollowupSource($db, $cases);
$key = LegalCommunicationFollowupSource::key($commId, 1);
$check(LegalCommunicationFollowupSource::parseKey($key) === [$commId, 1], 'Clave por comunicación y destinatario.');
$legalId = $service->schedule(['source' => 'legal', 'source_key' => $key, 'reference' => LegalCaseService::code($caseId), 'subject' => 'la comunicación “Requerimiento”',
  'person' => ['name' => 'Laura Inquilina', 'email' => 'laura@example.com', 'phone' => '+573117654321'], 'channels' => ['email'], 'cc' => [['id' => '5007', 'name' => 'Ana', 'email' => 'ana@example.com']],
  'context' => ['case_id' => $caseId, 'communication_id' => $commId, 'index' => 1, 'recipient_id' => (int) $tenantRow['id']], 'sender' => $actor], $actor);
$legalRow = $service->find($legalId);
$check(str_starts_with($legal->link($legalRow), SCM_BASE_URL . '/comunicacion-caso.php?numero=' . $tenantRow['id']), 'El botón lleva a la comunicación firmada de esa persona.');
$check($legal->check($legalRow) === null, 'Caso abierto: sigue.');
$legal->record($legalRow, 'Recordatorio automático 1 de 3 enviado a Laura Inquilina.');
$events = array_column($cases->detail($caseId)['events'], 'action');
$check(in_array('recordatorio_respuesta', $events, true), 'Deja el recordatorio en la línea de tiempo del caso.');

$replies = new LegalPublicReplyService($db, $cases, $gateway, $service);
$fails(static fn() => $replies->reply((int) $tenantRow['id'], '  '), 'Escribe tu respuesta');
$before = count($gateway->emails);
$reply = $replies->reply((int) $tenantRow['id'], "Ya hablé con el propietario.\nGracias.");
$check($reply['stopped'] === 1 && $service->find($legalId)['status'] === 'respondido', 'Responder desde el enlace detiene su recordatorio.');
$events = $cases->detail($caseId)['events'];
$lastEvent = $events[count($events) - 1];
$check($lastEvent['action'] === 'respuesta_registrada' && $lastEvent['details']['canal'] === 'Enlace de la comunicación' && $lastEvent['actor_name'] === 'Laura Inquilina', 'La respuesta queda en la línea de tiempo a nombre de quien respondió.');
$notice = $gateway->emails[$before];
$check($notice['to'] === 'ana@example.com' && str_contains($notice['subject'], 'Respuesta recibida') && str_contains(html_entity_decode($notice['html'], ENT_QUOTES, 'UTF-8'), 'Ya hablé con el propietario.'), 'Avisa a quien envió con el texto de la respuesta.');
$ownerRow = $db->getRow("SELECT id FROM wp_scm_legal_communication_recipients WHERE communication_id = ? AND dedupe_key = ?", [$commId, "legal-comm:{$commId}:0:email"]);
$check($replies->reply((int) $ownerRow['id'], 'Recibido.')['stopped'] === 0, 'Otra persona puede responder sin recordatorio activo.');
for ($i = 0; $i < 4; $i++) $replies->reply((int) $tenantRow['id'], 'Respuesta ' . $i);
$fails(static fn() => $replies->reply((int) $tenantRow['id'], 'Una más'), 'varias respuestas hoy');
$cases->changeStatus($caseId, 'cerrado', '', $actor);
$check(($legal->check($legalRow)['status'] ?? '') === 'cerrado', 'Caso jurídico cerrado: cerrado.');

echo "Todas las comprobaciones pasaron.\n";
