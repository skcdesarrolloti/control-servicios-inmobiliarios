<?php

declare(strict_types=1);

namespace SCM\Modules\FollowupReminders;

/**
 * Origen de un recordatorio por falta de respuesta (comunicación jurídica, cotización, constancia preventiva).
 * El motor solo pregunta al origen si todavía se espera respuesta, qué enlace lleva el aviso y dónde dejar la traza.
 */
interface FollowupReminderSource
{
  /** Clave guardada en `source`: legal, cotizacion, preventiva. */
  public function name(): string;

  /**
   * null mientras siga esperando respuesta. Si ya no, ['status' => respondido|cerrado, 'reason' => texto] y el
   * recordatorio se cierra sin enviar.
   * @param array<string,mixed> $reminder
   * @return array{status:string,reason:string}|null
   */
  public function check(array $reminder): ?array;

  /** Enlace del botón del aviso ('' si no hay). @param array<string,mixed> $reminder */
  public function link(array $reminder): string;

  /** Traza en el historial propio del origen (línea de tiempo del caso, historial del ticket). @param array<string,mixed> $reminder */
  public function record(array $reminder, string $text): void;
}
