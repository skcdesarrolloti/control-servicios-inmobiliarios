<?php

declare(strict_types=1);

namespace SCM\Modules\FollowupReminders\Sources;

use SCM\App\SuCasaControlServiciosInmobiliarios;

/**
 * Cotización de mantenimiento enviada y esperando respuesta. Clave `cotizacion:{_ID de la cotización}`. Se cierra sola en
 * cuanto la cotización deja de estar "Esperando respuesta" (aprobada o desaprobada por el enlace, el panel o una nueva
 * cotización) o el caso se cierra.
 */
final class QuoteFollowupSource extends TicketFollowupSource
{
  public const WAITING = ['', 'esperando respuesta'];

  public function name(): string
  {
    return 'cotizacion';
  }

  public static function key(int $quoteId): string
  {
    return 'cotizacion:' . $quoteId;
  }

  public static function parseKey(string $key): ?int
  {
    return preg_match('/^cotizacion:(\d+)$/D', $key, $match) === 1 ? (int) $match[1] : null;
  }

  /** @return array<string,mixed>|null */
  public function quote(int $quoteId): ?array
  {
    return $quoteId > 0 ? $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_cotizacion_mantenimiento')}` WHERE `_ID` = ? LIMIT 1", [$quoteId]) : null;
  }

  /** @param array<string,mixed> $quote */
  public static function quoteState(array $quote): string
  {
    $state = trim((string) ($quote['estado'] ?? ''));
    return $state !== '' ? $state : trim((string) ($quote['estado_respuesta_cotizacion_mantenimiento'] ?? ''));
  }

  public function check(array $reminder): ?array
  {
    $context = self::context($reminder);
    $quote = $this->quote((int) ($context['quote_id'] ?? 0));
    if ($quote === null) return ['status' => 'cerrado', 'reason' => 'La cotización ya no existe.'];
    $state = self::quoteState($quote);
    if (!in_array(strtolower($state), self::WAITING, true)) {
      $answered = in_array(strtolower($state), ['aprobada', 'desaprobada'], true);
      return ['status' => $answered ? 'respondido' : 'cerrado', 'reason' => 'La cotización quedó ' . strtolower($state) . '.'];
    }
    $ticket = $this->ticket((int) ($context['ticket_pk'] ?? 0));
    if ($ticket !== null && self::closed($ticket)) return ['status' => 'cerrado', 'reason' => 'El caso se cerró.'];
    return null;
  }

  public function link(array $reminder): string
  {
    $quoteId = (int) (self::context($reminder)['quote_id'] ?? 0);
    return $quoteId > 0 ? SuCasaControlServiciosInmobiliarios::signedMaintenanceQuotePublicUrl($quoteId) : '';
  }
}
