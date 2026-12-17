<?php

declare(strict_types=1);

namespace SCM\Modules\FollowupReminders;

use SCM\Core\Database;
use SCM\Modules\LegalCases\LegalDeliveryGateway;
use SCM\Support\EmailTemplate;
use SCM\Support\SchemaInspector;

require_once dirname(__DIR__, 2) . '/Support/ColombiaBusinessCalendar.php';

/**
 * Recordatorios por falta de respuesta, como los de las plataformas de firma: cada N días hábiles se le reenvía el aviso
 * a quien no ha respondido, con copia a los funcionarios elegidos, hasta que responde, se detiene o se agotan los envíos.
 *
 * Una fila por persona y pendiente (`source` + `source_key`). El cron (bin/send-daily-task-reminder.php) llama a process():
 * antes de cada envío pregunta al origen si todavía se espera respuesta, así un recordatorio nunca sale después de que la
 * persona respondió aunque nadie lo haya detenido a mano. Todo sale por shared-notifications.
 */
final class FollowupReminderService
{
  public const WHATSAPP_TEMPLATE = 'scm_recordatorio_respuesta_v1';
  public const STATUS_LABELS = ['activo' => 'Activo', 'respondido' => 'Respondido', 'detenido' => 'Detenido', 'agotado' => 'Sin respuesta', 'cerrado' => 'Cerrado'];
  public const SOURCE_LABELS = ['legal' => 'Comunicación de caso jurídico', 'cotizacion' => 'Cotización de mantenimiento', 'preventiva' => 'Constancia preventiva'];
  public const DEFAULT_INTERVAL = 3;
  public const DEFAULT_MAX = 3;
  public const MAX_INTERVAL = 15;
  public const MAX_COUNT = 10;
  /** Horario de envío en Colombia: desde las 9:00 y antes de las 18:00, solo días hábiles. */
  public const SEND_FROM_HOUR = 9;
  public const SEND_UNTIL_HOUR = 18;
  private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

  /** @var array<string,bool> */
  private static array $schemaReady = [];

  public function __construct(private Database $db, private ?SchemaInspector $schema = null)
  {
    $this->schema ??= new SchemaInspector($db);
  }

  public function table(string $name = 'reminders'): string
  {
    return $this->db->table('scm_followup_' . ($name === 'log' ? 'reminder_log' : 'reminders'));
  }

  public function ensureSchema(): void
  {
    $key = $this->table();
    if (isset(self::$schemaReady[$key])) return;
    $tables = [
      'reminders' => "id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, source VARCHAR(20) NOT NULL, source_key VARCHAR(120) NOT NULL, reference VARCHAR(190) NOT NULL DEFAULT '',
        subject VARCHAR(255) NOT NULL DEFAULT '', person_name VARCHAR(190) NOT NULL DEFAULT '', email VARCHAR(190) NOT NULL DEFAULT '', phone VARCHAR(40) NOT NULL DEFAULT '',
        channels VARCHAR(30) NOT NULL DEFAULT 'email', cc_json MEDIUMTEXT NOT NULL, context_json MEDIUMTEXT NOT NULL,
        sender_id VARCHAR(40) NOT NULL DEFAULT '', sender_name VARCHAR(190) NOT NULL DEFAULT '', sender_email VARCHAR(190) NOT NULL DEFAULT '', sender_cargo VARCHAR(190) NOT NULL DEFAULT '', sender_phone VARCHAR(40) NOT NULL DEFAULT '',
        interval_days INT NOT NULL DEFAULT 3, max_count INT NOT NULL DEFAULT 3, sent_count INT NOT NULL DEFAULT 0, base_date VARCHAR(10) NOT NULL DEFAULT '', next_date VARCHAR(10) NOT NULL DEFAULT '',
        last_sent_at BIGINT NULL, status VARCHAR(20) NOT NULL DEFAULT 'activo', stop_reason VARCHAR(255) NOT NULL DEFAULT '', stopped_by VARCHAR(190) NOT NULL DEFAULT '', stopped_at BIGINT NULL,
        created_by_id VARCHAR(40) NOT NULL DEFAULT '', created_by_name VARCHAR(190) NOT NULL DEFAULT '', created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
        KEY idx_source_key (source_key), KEY idx_status (status), KEY idx_next (next_date)",
      'log' => "id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, reminder_id BIGINT UNSIGNED NOT NULL, action VARCHAR(20) NOT NULL, actor_name VARCHAR(190) NOT NULL DEFAULT '',
        details VARCHAR(500) NOT NULL DEFAULT '', created_at BIGINT NOT NULL, KEY idx_reminder (reminder_id)",
    ];
    foreach ($tables as $name => $columns) {
      if ($this->schema->tableExists($this->table($name))) continue;
      $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table($name)}` ({$columns}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    self::$schemaReady[$key] = true;
  }

  // --- Programar y detener

  /**
   * Programa (o reprograma, si ya hay uno activo para la misma persona y pendiente) el recordatorio.
   * @param array<string,mixed> $input source, source_key, reference, subject, person{name,email,phone}, channels, cc[{id,name,email}],
   *   interval_days, max_count, base_date (Y-m-d del envío original), context, sender{id,name,email,cargo,phone}
   * @param array<string,string> $actor
   */
  public function schedule(array $input, array $actor, ?string $today = null): int
  {
    $today ??= self::today();
    $source = (string) ($input['source'] ?? '');
    $key = trim((string) ($input['source_key'] ?? ''));
    if (!isset(self::SOURCE_LABELS[$source]) || $key === '' || strlen($key) > 120) throw new \DomainException('No se pudo identificar qué pendiente recordar.');
    $person = (array) ($input['person'] ?? []);
    $email = strtolower(trim((string) ($person['email'] ?? '')));
    $phone = trim((string) ($person['phone'] ?? ''));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) $email = '';
    $channels = array_values(array_intersect(['email', 'whatsapp'], (array) ($input['channels'] ?? ['email'])));
    if ($email === '') $channels = array_values(array_diff($channels, ['email']));
    if ($phone === '') $channels = array_values(array_diff($channels, ['whatsapp']));
    if ($channels === []) throw new \DomainException('Quien debe responder no tiene correo ni celular para los canales elegidos.');
    $interval = (int) ($input['interval_days'] ?? self::DEFAULT_INTERVAL);
    $max = (int) ($input['max_count'] ?? self::DEFAULT_MAX);
    if ($interval < 1 || $interval > self::MAX_INTERVAL) throw new \DomainException('El intervalo debe estar entre 1 y ' . self::MAX_INTERVAL . ' días hábiles.');
    if ($max < 1 || $max > self::MAX_COUNT) throw new \DomainException('La cantidad de recordatorios debe estar entre 1 y ' . self::MAX_COUNT . '.');
    $sender = (array) ($input['sender'] ?? []);
    $senderEmail = strtolower(trim((string) ($sender['email'] ?? '')));
    $cc = [];
    foreach ((array) ($input['cc'] ?? []) as $copy) {
      $copyEmail = strtolower(trim((string) ($copy['email'] ?? '')));
      if (filter_var($copyEmail, FILTER_VALIDATE_EMAIL) === false || isset($cc[$copyEmail])) continue;
      $cc[$copyEmail] = ['id' => (string) ($copy['id'] ?? ''), 'name' => (string) ($copy['name'] ?? ''), 'email' => $copyEmail];
    }
    $base = self::validDate((string) ($input['base_date'] ?? '')) ?? $today;
    $next = self::addBusinessDays($base, $interval);
    if ($next < $today) $next = $today;
    $now = time();
    $data = [
      'reference' => mb_substr(trim((string) ($input['reference'] ?? '')), 0, 190), 'subject' => mb_substr(trim((string) ($input['subject'] ?? '')), 0, 255),
      'person_name' => mb_substr(trim((string) ($person['name'] ?? '')), 0, 190), 'email' => $email, 'phone' => mb_substr($phone, 0, 40), 'channels' => implode(',', $channels),
      'cc_json' => (string) json_encode(array_values($cc), JSON_UNESCAPED_UNICODE), 'context_json' => (string) json_encode((array) ($input['context'] ?? []), JSON_UNESCAPED_UNICODE),
      'sender_id' => (string) ($sender['id'] ?? ''), 'sender_name' => (string) ($sender['name'] ?? ''), 'sender_email' => filter_var($senderEmail, FILTER_VALIDATE_EMAIL) ? $senderEmail : '',
      'sender_cargo' => (string) ($sender['cargo'] ?? ''), 'sender_phone' => (string) ($sender['phone'] ?? ''),
      'interval_days' => $interval, 'max_count' => $max, 'base_date' => $base, 'updated_at' => $now,
    ];
    $existing = $this->active($source, $key);
    if ($existing !== null) {
      // Reprogramar conserva los envíos hechos; si el nuevo máximo ya se alcanzó, queda un último envío.
      $data['max_count'] = max($max, (int) $existing['sent_count'] + 1);
      $data['next_date'] = (int) $existing['sent_count'] > 0 ? max($today, self::addBusinessDays(self::dateOf((int) $existing['last_sent_at']), $interval)) : $next;
      $this->db->update($this->table(), $data, ['id' => (int) $existing['id']]);
      $this->log((int) $existing['id'], 'reprogramado', $actor['name'] ?? '', 'Cada ' . $interval . ' días hábiles, máximo ' . $data['max_count'] . '. Próximo: ' . self::dateLabel((string) $data['next_date']) . '.');
      return (int) $existing['id'];
    }
    $this->db->insert($this->table(), $data + [
      'source' => $source, 'source_key' => $key, 'sent_count' => 0, 'next_date' => $next, 'status' => 'activo',
      'created_by_id' => (string) ($actor['id'] ?? ''), 'created_by_name' => (string) ($actor['name'] ?? ''), 'created_at' => $now,
    ]);
    $id = (int) $this->db->lastInsertId();
    $this->log($id, 'programado', $actor['name'] ?? '', 'Cada ' . $interval . ' días hábiles, máximo ' . $max . '. Primero: ' . self::dateLabel($next) . '.');
    return $id;
  }

  /** @param array<string,string> $actor */
  public function stop(int $id, string $reason, array $actor, string $status = 'detenido'): void
  {
    $row = $this->find($id);
    if ($row === null) throw new \DomainException('El recordatorio no existe.');
    if ($row['status'] !== 'activo') throw new \DomainException('El recordatorio ya no está activo.');
    $this->close($row, $status, $reason, $actor['name'] ?? '');
  }

  /**
   * Cierra los activos de un pendiente (todas las personas si $key termina en ':*'). Devuelve cuántos cerró.
   * @param array<string,string> $actor
   */
  public function stopFor(string $source, string $key, string $status, string $reason, array $actor): int
  {
    $this->ensureSchema();
    $prefix = str_ends_with($key, ':*');
    $rows = $prefix
      ? $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `source` = ? AND `source_key` LIKE ? AND `status` = 'activo'", [$source, $this->db->escapeLike(substr($key, 0, -1)) . '%'])
      : $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `source` = ? AND `source_key` = ? AND `status` = 'activo'", [$source, $key]);
    foreach ($rows as $row) $this->close($row, $status, $reason, $actor['name'] ?? '');
    return count($rows);
  }

  /** @param array<string,mixed> $row */
  private function close(array $row, string $status, string $reason, string $actorName): void
  {
    if (!isset(self::STATUS_LABELS[$status]) || $status === 'activo') $status = 'detenido';
    $reason = mb_substr(trim($reason), 0, 255);
    $this->db->update($this->table(), ['status' => $status, 'stop_reason' => $reason, 'stopped_by' => mb_substr($actorName, 0, 190), 'stopped_at' => time(), 'updated_at' => time()], ['id' => (int) $row['id']]);
    $this->log((int) $row['id'], $status, $actorName, $reason);
  }

  // --- Consulta

  /** @return array<string,mixed>|null */
  public function find(int $id): ?array
  {
    $this->ensureSchema();
    return $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `id` = ? LIMIT 1", [$id]);
  }

  /** @return array<string,mixed>|null */
  public function active(string $source, string $key): ?array
  {
    $this->ensureSchema();
    return $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `source` = ? AND `source_key` = ? AND `status` = 'activo' ORDER BY `id` DESC LIMIT 1", [$source, $key]);
  }

  /**
   * Recordatorios (activos y anteriores) de un pendiente, con su bitácora. Con ':*' al final trae todas las personas.
   * @return list<array<string,mixed>>
   */
  public function forKey(string $source, string $key): array
  {
    $this->ensureSchema();
    $rows = str_ends_with($key, ':*')
      ? $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `source` = ? AND `source_key` LIKE ? ORDER BY `id` DESC", [$source, $this->db->escapeLike(substr($key, 0, -1)) . '%'])
      : $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `source` = ? AND `source_key` = ? ORDER BY `id` DESC", [$source, $key]);
    return array_map(fn(array $row): array => $this->present($row, true), $rows);
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  public function present(array $row, bool $withLog = false): array
  {
    $out = [
      'id' => (int) $row['id'], 'source' => (string) $row['source'], 'source_key' => (string) $row['source_key'], 'reference' => (string) $row['reference'], 'subject' => (string) $row['subject'],
      'person_name' => (string) $row['person_name'], 'email' => (string) $row['email'], 'phone' => (string) $row['phone'], 'channels' => array_values(array_filter(explode(',', (string) $row['channels']))),
      'cc' => self::decode((string) $row['cc_json']), 'interval_days' => (int) $row['interval_days'], 'max_count' => (int) $row['max_count'], 'sent_count' => (int) $row['sent_count'],
      'base_date' => (string) $row['base_date'], 'next_date' => (string) $row['status'] === 'activo' ? (string) $row['next_date'] : '', 'last_sent_at' => (int) ($row['last_sent_at'] ?? 0),
      'status' => (string) $row['status'], 'status_label' => self::STATUS_LABELS[(string) $row['status']] ?? (string) $row['status'], 'stop_reason' => (string) $row['stop_reason'],
      'stopped_by' => (string) $row['stopped_by'], 'created_by_name' => (string) $row['created_by_name'], 'created_at' => (int) $row['created_at'],
    ];
    if ($withLog) {
      $out['log'] = array_map(static fn(array $entry): array => ['action' => (string) $entry['action'], 'actor' => (string) $entry['actor_name'], 'details' => (string) $entry['details'], 'at' => (int) $entry['created_at']],
        $this->db->getResults("SELECT * FROM `{$this->table('log')}` WHERE `reminder_id` = ? ORDER BY `id`", [(int) $row['id']]));
    }
    return $out;
  }

  /** @return list<array<string,mixed>> Activos con envío para hoy o atrasado. */
  public function due(string $today): array
  {
    $this->ensureSchema();
    return $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'activo' AND `next_date` <> '' AND `next_date` <= ? ORDER BY `next_date`, `id` LIMIT 200", [$today]);
  }

  // --- Cron

  /**
   * Envía los recordatorios que tocan. Solo en días hábiles, de 9:00 a 18:00 (Colombia); fuera de ese horario no hace nada,
   * así un cron caído no manda recordatorios de noche. Cada envío lleva dedupe_key propio: si el cron corre dos veces no duplica.
   * @param array<string,FollowupReminderSource> $sources
   * @return array{sent:int,closed:int,exhausted:int,skipped:int}
   */
  public function process(\DateTimeImmutable $now, array $sources, LegalDeliveryGateway $gateway): array
  {
    $result = ['sent' => 0, 'closed' => 0, 'exhausted' => 0, 'skipped' => 0];
    $now = $now->setTimezone(new \DateTimeZone('America/Bogota'));
    $hour = (int) $now->format('G');
    $today = $now->format('Y-m-d');
    if ($hour < self::SEND_FROM_HOUR || $hour >= self::SEND_UNTIL_HOUR || !\SkcColombiaBusinessCalendar::isBusinessDay($today)) return $result;
    if (!$gateway->ready()) return $result;
    foreach ($this->due($today) as $row) {
      $source = $sources[(string) $row['source']] ?? null;
      if ($source === null) {
        $result['skipped']++;
        continue;
      }
      try {
        $done = $source->check($row);
        if ($done !== null) {
          $this->close($row, $done['status'], $done['reason'], 'Sistema');
          $result['closed']++;
          continue;
        }
        $this->deliver($row, $source, $gateway, $today);
        $result['sent']++;
        if ((int) $row['sent_count'] + 1 >= (int) $row['max_count']) $result['exhausted']++;
      } catch (\Throwable $error) {
        error_log('[followup-reminder] #' . $row['id'] . ': ' . $error->getMessage());
        $result['skipped']++;
      }
    }
    return $result;
  }

  /** @param array<string,mixed> $row */
  private function deliver(array $row, FollowupReminderSource $source, LegalDeliveryGateway $gateway, string $today): void
  {
    $number = (int) $row['sent_count'] + 1;
    $max = (int) $row['max_count'];
    $channels = explode(',', (string) $row['channels']);
    $link = $source->link($row);
    $cc = array_column(self::decode((string) $row['cc_json']), 'email');
    $subject = 'Recordatorio: ' . ($row['subject'] !== '' ? $row['subject'] : $row['reference']);
    $dedupe = 'followup:' . $row['id'] . ':' . $number;
    $queued = 0;
    if (in_array('email', $channels, true) && $row['email'] !== '') {
      $html = EmailTemplate::render($subject, $this->emailBody($row, $number, $max, $link !== ''), $link !== '' ? ['buttons' => [['url' => $link, 'label' => 'Ver y responder']]] : []);
      $payload = $row['sender_email'] !== '' ? ['reply_to' => (string) $row['sender_email']] : [];
      if ($gateway->email((string) $row['email'], $subject, $html, ['source_module' => 'recordatorio_respuesta', 'destination_name' => (string) $row['person_name'], 'dedupe_key' => $dedupe . ':email', 'internal_cc' => $cc, 'payload' => $payload, 'meta' => ['event' => 'recordatorio_respuesta', 'reminder_id' => (int) $row['id'], 'source' => (string) $row['source']]])) $queued++;
    }
    if (in_array('whatsapp', $channels, true) && $row['phone'] !== '' && $link !== '') {
      $params = [self::line((string) $row['person_name'] ?: 'Cordial saludo', 60), self::line(trim($row['subject'] . ($row['reference'] !== '' ? ' (' . $row['reference'] . ')' : '')), 200), self::dateLabel((string) $row['base_date']), $this->signature($row)];
      $suffix = self::buttonSuffix($link);
      if ($gateway->whatsapp((string) $row['phone'], (string) $row['person_name'], 'Recordatorio: ' . $params[1], ['source_module' => 'recordatorio_respuesta', 'dedupe_key' => $dedupe . ':whatsapp', 'template_name' => self::WHATSAPP_TEMPLATE, 'template_language' => 'es_CO', 'template_components' => [
        ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => $value], $params)],
        ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $suffix]]],
      ]])) $queued++;
    }
    if ($queued === 0) throw new \RuntimeException('No se pudo encolar ningún canal.');

    $exhausted = $number >= $max;
    $this->db->update($this->table(), ['sent_count' => $number, 'last_sent_at' => time(), 'next_date' => $exhausted ? '' : self::addBusinessDays($today, (int) $row['interval_days']), 'updated_at' => time()], ['id' => (int) $row['id']]);
    $this->log((int) $row['id'], 'enviado', 'Sistema', 'Recordatorio ' . $number . ' de ' . $max . ' a ' . $row['person_name'] . ($cc !== [] ? ' (copia: ' . implode(', ', $cc) . ')' : '') . '.');
    $text = 'Recordatorio automático ' . $number . ' de ' . $max . ' enviado a ' . $row['person_name'] . ' por falta de respuesta' . ($row['subject'] !== '' ? ' a: ' . $row['subject'] : '') . '.';
    if ($exhausted) {
      $reason = 'Se enviaron los ' . $max . ' recordatorios sin respuesta registrada.';
      $this->close(array_merge($row, ['sent_count' => $number]), 'agotado', $reason, 'Sistema');
      $text .= ' ' . $reason . ' No se enviarán más.';
      $this->notifyExhausted($row, $gateway, $max);
    }
    try {
      $source->record($row, $text);
    } catch (\Throwable $error) {
      error_log('[followup-reminder] historial #' . $row['id'] . ': ' . $error->getMessage());
    }
  }

  /** Al agotarse, el funcionario que lo programó y las copias saben que deben gestionarlo por otra vía. @param array<string,mixed> $row */
  private function notifyExhausted(array $row, LegalDeliveryGateway $gateway, int $max): void
  {
    $cc = array_column(self::decode((string) $row['cc_json']), 'email');
    $to = $row['sender_email'] !== '' ? (string) $row['sender_email'] : array_shift($cc);
    if ($to === null || $to === '') return;
    $title = 'Sin respuesta tras ' . $max . ' recordatorios · ' . ($row['reference'] ?: $row['subject']);
    $e = static fn(string $value): string => EmailTemplate::e($value);
    $body = '<p><strong>' . $e((string) $row['person_name']) . '</strong> no ha respondido' . ($row['subject'] !== '' ? ' a <strong>' . $e((string) $row['subject']) . '</strong>' : '') . ($row['reference'] !== '' ? ' (' . $e((string) $row['reference']) . ')' : '') . '.</p>'
      . '<p>Se enviaron los ' . $max . ' recordatorios programados y no se enviarán más. Gestiona el pendiente por otra vía o vuelve a programarlo desde el panel.</p>';
    $gateway->email($to, $title, EmailTemplate::render($title, $body), ['source_module' => 'recordatorio_respuesta', 'dedupe_key' => 'followup:' . $row['id'] . ':agotado', 'internal_cc' => array_values(array_diff($cc, [$to])), 'meta' => ['event' => 'recordatorio_respuesta_agotado', 'reminder_id' => (int) $row['id']]]);
  }

  /** @param array<string,mixed> $row */
  private function emailBody(array $row, int $number, int $max, bool $hasLink): string
  {
    $e = static fn(string $value): string => EmailTemplate::e($value);
    $what = $row['subject'] !== '' ? '<strong>' . $e((string) $row['subject']) . '</strong>' : 'la comunicación';
    $html = '<p>Hola ' . $e((string) $row['person_name'] ?: 'cordial saludo') . ':</p>'
      . '<p>El ' . $e(self::dateLabel((string) $row['base_date'])) . ' te enviamos ' . $what . ($row['reference'] !== '' ? ' (' . $e((string) $row['reference']) . ')' : '') . ' y aún no hemos recibido tu respuesta.</p>'
      . '<p>' . ($hasLink ? 'Puedes consultarla y responder desde el botón de este correo' : 'Puedes responder a este correo') . '. Si ya respondiste, por favor omite este mensaje.</p>'
      . '<p style="color:#6b7280;font-size:13px;">Recordatorio ' . $number . ' de ' . $max . '.</p>';
    $lines = array_filter(['<strong>' . $e((string) $row['sender_name']) . '</strong>', $e((string) $row['sender_cargo']), ($phone = self::nationalPhone((string) $row['sender_phone'])) !== '' ? 'Cel. ' . $e($phone) : '', 'SKC SuCasa Inmobiliaria']);
    return $html . '<p>Atentamente,<br>' . implode('<br>', $lines) . '</p>';
  }

  /** Firma de WhatsApp: Nombre - Cargo - Cel. 3015232054. @param array<string,mixed> $row */
  private function signature(array $row): string
  {
    $phone = self::nationalPhone((string) $row['sender_phone']);
    $signature = implode(' - ', array_filter([self::line((string) $row['sender_name'], 80), self::line((string) $row['sender_cargo'], 80), $phone !== '' ? 'Cel. ' . $phone : '']));
    return $signature !== '' ? $signature : 'SKC SuCasa Inmobiliaria';
  }

  private function log(int $id, string $action, string $actor, string $details): void
  {
    $this->db->insert($this->table('log'), ['reminder_id' => $id, 'action' => $action, 'actor_name' => mb_substr($actor, 0, 190), 'details' => mb_substr($details, 0, 500), 'created_at' => time()]);
  }

  // --- Utilidades

  public static function today(): string
  {
    return (new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota')))->format('Y-m-d');
  }

  public static function dateOf(int $timestamp): string
  {
    return (new \DateTimeImmutable('@' . max(0, $timestamp)))->setTimezone(new \DateTimeZone('America/Bogota'))->format('Y-m-d');
  }

  /** Suma días hábiles de Colombia (sin domingos ni festivos). */
  public static function addBusinessDays(string $date, int $days): string
  {
    $day = new \DateTimeImmutable($date, new \DateTimeZone('America/Bogota'));
    while ($days > 0) {
      $day = $day->modify('+1 day');
      if (\SkcColombiaBusinessCalendar::isBusinessDay($day->format('Y-m-d'))) $days--;
    }
    return $day->format('Y-m-d');
  }

  public static function dateLabel(string $date): string
  {
    $day = self::validDate($date);
    if ($day === null) return '';
    $parsed = new \DateTimeImmutable($day);
    return $parsed->format('j') . ' de ' . self::MONTHS[(int) $parsed->format('n') - 1] . ' de ' . $parsed->format('Y');
  }

  private static function validDate(string $date): ?string
  {
    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date ? $date : null;
  }

  /** @return list<array<string,string>> */
  private static function decode(string $json): array
  {
    $items = json_decode($json, true);
    return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
  }

  private static function nationalPhone(string $phone): string
  {
    $digits = (string) preg_replace('/\D+/', '', $phone);
    return strlen($digits) === 12 && str_starts_with($digits, '57') ? substr($digits, 2) : $digits;
  }

  /** Meta rechaza variables con saltos de línea o más de tres espacios seguidos. */
  private static function line(string $value, int $max): string
  {
    return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, $max);
  }

  /** El botón de la plantilla es https://sucasainmobiliaria.com.co/{{1}}: se envía solo la ruta. */
  private static function buttonSuffix(string $url): string
  {
    $parts = parse_url($url);
    $path = ltrim((string) ($parts['path'] ?? ''), '/');
    return strtolower((string) ($parts['host'] ?? '')) === 'sucasainmobiliaria.com.co' && $path !== '' ? $path . (isset($parts['query']) ? '?' . $parts['query'] : '') : $url;
  }
}
