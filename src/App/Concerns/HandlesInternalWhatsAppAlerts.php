<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService;
use SCM\Modules\TicketCompletion\CompletionPolicy;
use SCM\Support\SharedNotificationsBridge;

/**
 * WhatsApp a los funcionarios configurados en Notificaciones internas para un evento (además del correo), con la
 * plantilla oficial de avisos generales (scm_notificacion_general_v1: nombre, mensaje y firma). Se encola en la cola
 * compartida (shared-notifications); los funcionarios sin celular válido solo reciben el correo. Lo usan la entrega
 * (acta_entrega_creada) y el recibo (acta_recibo_creada) de inmuebles.
 */
trait HandlesInternalWhatsAppAlerts
{
  /** Firma de la plantilla que cierra con «Atentamente»: Nombre - Cargo - Cel. 3015232054 (sin indicativo ni correo). @param array<string,mixed> $actor */
  private static function internalWhatsAppSignature(array $actor): string
  {
    $digits = (string) preg_replace('/\D+/', '', (string) ($actor['phone'] ?? ''));
    $phone = strlen($digits) > 10 ? substr($digits, -10) : $digits;
    $cargo = trim((string) ($actor['cargo'] ?? ''));
    return implode(' - ', array_filter([
      trim((string) ($actor['name'] ?? '')),
      $cargo !== 'Funcionario' ? $cargo : '',
      $phone !== '' ? 'Cel. ' . $phone : '',
    ], static fn(string $part): bool => $part !== '')) ?: 'SKC SuCasa Inmobiliaria';
  }

  /**
   * Encola el WhatsApp del evento a cada funcionario configurado con celular. $message va en una sola línea (Meta no
   * admite saltos en las variables). Devuelve cuántos se encolaron.
   * @param array<string,mixed> $actor
   */
  private function internalWhatsAppAlert(string $event, string $message, array $actor, string $dedupe, string $module): int
  {
    try {
      $ids = array_map('strval', $this->internalNotificationRecipientsForAction($event));
      if ($ids === []) return 0;
      $selected = array_fill_keys($ids, true);
      $phones = [];
      $queued = 0;
      foreach ($this->internalNotificationFuncionarioOptions() as $staff) {
        if (!isset($selected[(string) ($staff['id'] ?? '')])) continue;
        $phone = CompletionPolicy::phone((string) ($staff['phone'] ?? ''));
        if ($phone === '' || isset($phones[$phone])) continue;
        $phones[$phone] = true;
        $queued += $this->generalWhatsApp($phone, (string) ($staff['name'] ?? '') ?: 'Funcionario', $message, $actor, $event, $dedupe, $module) ? 1 : 0;
      }
      return $queued;
    } catch (\Throwable $error) {
      error_log('[aviso-interno-whatsapp] ' . $event . ': ' . $error->getMessage());
      return 0;
    }
  }

  /**
   * Un WhatsApp con la plantilla de avisos generales (nombre, mensaje en una línea y firma de quien registra) a un celular.
   * @param array<string,mixed> $actor
   */
  private function generalWhatsApp(string $phone, string $name, string $message, array $actor, string $event, string $dedupe, string $module): bool
  {
    $phone = CompletionPolicy::phone($phone);
    if ($phone === '') return false;
    $queue = (new SharedNotificationsBridge($this->db))->queue();
    if ($queue === null) return false;
    $clean = static fn(string $value, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, $max, 'UTF-8');
    $text = $clean($message, 900);
    $name = $clean($name, 80) ?: 'Funcionario';
    $id = $queue->enqueueWhatsAppOfficialTemplate($phone, AdministrativeNotificationsService::DEFAULT_WHATSAPP_TEMPLATE, [[
      'type' => 'body',
      'parameters' => [['type' => 'text', 'text' => $name], ['type' => 'text', 'text' => $text], ['type' => 'text', 'text' => $clean(self::internalWhatsAppSignature($actor), 200)]],
    ]], [
      'project_code' => 'control-servicios-inmobiliarios', 'source_module' => $module, 'internal_action' => $event,
      'destination_name' => $name, 'template_language' => 'es_CO', 'max_attempts' => 5,
      'message_text' => $text, 'dedupe_key' => $dedupe . ':whatsapp:' . $phone, 'meta' => ['event' => $event],
    ]);
    return (int) $id > 0;
  }
}
