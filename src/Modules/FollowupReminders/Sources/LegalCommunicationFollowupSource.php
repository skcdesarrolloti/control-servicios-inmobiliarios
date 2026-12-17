<?php

declare(strict_types=1);

namespace SCM\Modules\FollowupReminders\Sources;

use SCM\Core\Database;
use SCM\Modules\FollowupReminders\FollowupReminderSource;
use SCM\Modules\LegalCases\LegalCaseService;
use SCM\Modules\LegalCases\LegalCommunicationService;

/**
 * Comunicaciones de Casos jurídicos. Clave `legal:{comunicación}:{índice del destinatario}`: un recordatorio por persona.
 * La respuesta se detecta al momento (botón Responder del enlace o "Registrar respuesta"); aquí solo se cierra si el caso se cerró.
 */
final class LegalCommunicationFollowupSource implements FollowupReminderSource
{
  public function __construct(private Database $db, private LegalCaseService $cases) {}

  public function name(): string
  {
    return 'legal';
  }

  public static function key(int $communicationId, int $index): string
  {
    return 'legal:' . $communicationId . ':' . $index;
  }

  /** @return array{0:int,1:int}|null [comunicación, índice] */
  public static function parseKey(string $key): ?array
  {
    return preg_match('/^legal:(\d+):(\d+)$/D', $key, $match) === 1 ? [(int) $match[1], (int) $match[2]] : null;
  }

  public function check(array $reminder): ?array
  {
    $context = self::context($reminder);
    $status = $this->db->getVar("SELECT `status` FROM `{$this->cases->table()}` WHERE `id` = ? LIMIT 1", [(int) ($context['case_id'] ?? 0)]);
    if ($status === null) return ['status' => 'cerrado', 'reason' => 'El caso ya no existe.'];
    if ((string) $status === 'cerrado') return ['status' => 'cerrado', 'reason' => 'El caso jurídico se cerró.'];
    return null;
  }

  public function link(array $reminder): string
  {
    $recipientId = (int) (self::context($reminder)['recipient_id'] ?? 0);
    return $recipientId > 0 ? LegalCommunicationService::publicUrl($recipientId) : '';
  }

  public function record(array $reminder, string $text): void
  {
    $context = self::context($reminder);
    $this->cases->event((int) ($context['case_id'] ?? 0), 'recordatorio_respuesta', ['id' => '', 'name' => 'Sistema'], ['texto' => $text, 'communication_id' => (int) ($context['communication_id'] ?? 0)]);
  }

  /** @param array<string,mixed> $reminder @return array<string,mixed> */
  private static function context(array $reminder): array
  {
    $context = json_decode((string) ($reminder['context_json'] ?? ''), true);
    return is_array($context) ? $context : [];
  }
}
