<?php

declare(strict_types=1);

namespace SCM\Modules\LegalCases;

use SCM\Core\Database;
use SCM\Modules\FollowupReminders\FollowupReminderService;
use SCM\Modules\FollowupReminders\Sources\LegalCommunicationFollowupSource;
use SCM\Support\EmailTemplate;

/**
 * Respuesta del destinatario desde el enlace firmado de la comunicación (public/comunicacion-caso.php), como en las
 * plataformas de firma: queda en la línea de tiempo del caso, detiene sus recordatorios y avisa a quien envió.
 */
final class LegalPublicReplyService
{
  public const MAX_LENGTH = 5000;
  /** Respuestas por destinatario en 24 horas: evita que un enlace filtrado llene el caso. */
  public const DAILY_LIMIT = 5;

  public function __construct(private Database $db, private LegalCaseService $cases, private LegalDeliveryGateway $gateway, private ?FollowupReminderService $reminders = null)
  {
    $this->reminders ??= new FollowupReminderService($db);
  }

  /** @return array{event_id:int,stopped:int} */
  public function reply(int $recipientId, string $text): array
  {
    $text = trim(str_replace("\r\n", "\n", $text));
    if (mb_strlen($text) < 3) throw new \DomainException('Escribe tu respuesta.');
    if (mb_strlen($text) > self::MAX_LENGTH) throw new \DomainException('La respuesta admite máximo ' . self::MAX_LENGTH . ' caracteres.');
    $this->cases->ensureSchema();
    $recipient = $this->db->getRow("SELECT r.*, c.`case_id`, c.`subject` AS `comm_subject`, c.`reply_to`, c.`sender_name` FROM `{$this->cases->table('communication_recipients')}` r
      JOIN `{$this->cases->table('communications')}` c ON c.`id` = r.`communication_id` WHERE r.`id` = ? AND r.`kind` = 'to' LIMIT 1", [$recipientId]);
    if ($recipient === null) throw new \DomainException('Esta comunicación no admite respuestas desde el enlace.');
    $caseId = (int) $recipient['case_id'];
    $since = time() - 86400;
    $recent = 0;
    foreach ($this->db->getCol("SELECT `details_json` FROM `{$this->cases->table('case_events')}` WHERE `case_id` = ? AND `action` = 'respuesta_registrada' AND `created_at` >= ?", [$caseId, $since]) as $json) {
      $details = json_decode((string) $json, true);
      if ((int) ($details['recipient_id'] ?? 0) === $recipientId) $recent++;
    }
    if ($recent >= self::DAILY_LIMIT) throw new \DomainException('Ya enviaste varias respuestas hoy. Si necesitas agregar algo, responde al correo o comunícate con SKC SuCasa Inmobiliaria.');

    $name = (string) $recipient['name'];
    $subject = (string) ($recipient['rendered_subject'] ?: $recipient['comm_subject']);
    $eventId = $this->cases->event($caseId, 'respuesta_registrada', ['id' => '', 'name' => $name], [
      'canal' => 'Enlace de la comunicación', 'remitente' => $name, 'asunto' => 'Re: ' . $subject, 'fecha_recepcion' => FollowupReminderService::today(), 'texto' => $text,
      'recipient_id' => $recipientId, 'communication_id' => (int) $recipient['communication_id'],
    ]);
    $this->db->update($this->cases->table(), ['updated_at' => time()], ['id' => $caseId]);

    $stopped = 0;
    $copies = [];
    if (preg_match('/^legal-comm:(\d+):(\d+):/', (string) $recipient['dedupe_key'], $match) === 1) {
      $key = LegalCommunicationFollowupSource::key((int) $match[1], (int) $match[2]);
      $active = $this->reminders->active('legal', $key);
      if ($active !== null) $copies = array_column(json_decode((string) $active['cc_json'], true) ?: [], 'email');
      $stopped = $this->reminders->stopFor('legal', $key, 'respondido', 'Respondió desde el enlace de la comunicación.', ['name' => $name]);
    }
    $this->notify($recipient, $caseId, $subject, $name, $text, $copies);
    return ['event_id' => $eventId, 'stopped' => $stopped];
  }

  /** @param array<string,mixed> $recipient @param list<string> $copies */
  private function notify(array $recipient, int $caseId, string $subject, string $name, string $text, array $copies): void
  {
    $to = strtolower(trim((string) $recipient['reply_to']));
    if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
      $to = (string) array_shift($copies);
      if ($to === '') return;
    }
    $code = LegalCaseService::code($caseId);
    $title = 'Respuesta recibida · ' . $code . ' · ' . $subject;
    $url = rtrim((string) SCM_BASE_URL, '/') . '/index.php?tab=casos_juridicos&scm_legal_case=' . $caseId;
    $body = '<p><strong>' . EmailTemplate::e($name) . '</strong> respondió desde el enlace la comunicación <strong>' . EmailTemplate::e($subject) . '</strong> del caso ' . EmailTemplate::e($code) . '.</p>'
      . '<div style="margin:12px 0;padding:12px 14px;border-left:3px solid #0f1e36;background:#f8fafc;white-space:pre-wrap;">' . nl2br(EmailTemplate::e($text)) . '</div>'
      . '<p>La respuesta quedó en la línea de tiempo del caso y sus recordatorios se detuvieron.</p>';
    try {
      $this->gateway->email($to, $title, EmailTemplate::render($title, $body, ['buttons' => [['url' => $url, 'label' => 'Ver caso']]]), [
        'source_module' => 'casos_juridicos', 'destination_name' => (string) $recipient['sender_name'], 'dedupe_key' => 'legal-reply:' . $recipient['id'] . ':' . time(),
        'internal_cc' => array_values(array_diff($copies, [$to])), 'meta' => ['event' => 'respuesta_comunicacion_caso', 'case_id' => $caseId],
      ]);
    } catch (\Throwable $error) {
      error_log('[legal-public-reply] aviso #' . $recipient['id'] . ': ' . $error->getMessage());
    }
  }
}
