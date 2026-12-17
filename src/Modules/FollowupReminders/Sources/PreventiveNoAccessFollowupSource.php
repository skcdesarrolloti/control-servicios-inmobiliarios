<?php

declare(strict_types=1);

namespace SCM\Modules\FollowupReminders\Sources;

use SCM\Support\CaseReplyNotifications;

/**
 * Revisión preventiva sin autorización de acceso (constancia preventiva). Clave `preventiva:{_ID del caso}`; va al
 * arrendatario. Se da por respondido cuando se registra la revisión preventiva o el caso sale de "En espera de respuesta".
 */
final class PreventiveNoAccessFollowupSource extends TicketFollowupSource
{
  public const WAITING_STATE = 'en espera de respuesta';

  public function name(): string
  {
    return 'preventiva';
  }

  public static function key(int $ticketPk): string
  {
    return 'preventiva:' . $ticketPk;
  }

  public static function parseKey(string $key): ?int
  {
    return preg_match('/^preventiva:(\d+)$/D', $key, $match) === 1 ? (int) $match[1] : null;
  }

  /** @param array<string,mixed> $ticket */
  public static function waiting(array $ticket): bool
  {
    return trim((string) ($ticket['id_revision_preventiva'] ?? '')) === '' && !self::closed($ticket)
      && strtolower(trim((string) ($ticket['estado_administrativo'] ?? ''))) === self::WAITING_STATE;
  }

  public function check(array $reminder): ?array
  {
    $ticket = $this->ticket((int) (self::context($reminder)['ticket_pk'] ?? 0));
    if ($ticket === null) return ['status' => 'cerrado', 'reason' => 'El caso ya no existe.'];
    if (self::closed($ticket)) return ['status' => 'cerrado', 'reason' => 'El caso se cerró.'];
    if (trim((string) ($ticket['id_revision_preventiva'] ?? '')) !== '') return ['status' => 'respondido', 'reason' => 'Se registró la revisión preventiva.'];
    if (!self::waiting($ticket)) return ['status' => 'respondido', 'reason' => 'El caso pasó a "' . trim((string) ($ticket['estado_administrativo'] ?? '')) . '".'];
    return null;
  }

  public function link(array $reminder): string
  {
    $ticketPk = (int) (self::context($reminder)['ticket_pk'] ?? 0);
    return $ticketPk > 0 ? CaseReplyNotifications::emailCaseUrl($ticketPk, 'arrendatario') : '';
  }
}
