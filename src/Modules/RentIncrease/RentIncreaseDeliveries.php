<?php

declare(strict_types=1);

namespace SCM\Modules\RentIncrease;

use SCM\Core\Database;
use SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService;
use SCM\Support\SchemaInspector;

/** Si salieron el correo y el WhatsApp de cada carta de aumento, según la cola compartida. Solo lee. */
final class RentIncreaseDeliveries
{
  public const SOURCE_MODULE = 'cartas_aumento_arrendamiento';
  private const ROLES = ['arrendatario' => 'Arrendatario', 'propietario' => 'Propietario'];
  private const STATUSES = [
    'sent' => ['Enviado', 'ok'],
    'pending' => ['En cola', 'wait'],
    'processing' => ['Enviando', 'wait'],
    'failed' => ['Falló', 'bad'],
    'cancelled' => ['Cancelado', 'bad'],
  ];

  /** Texto de la plantilla scm_carta_aumento_arrendamiento_v1 (docs/whatsapp-carta-aumento-arrendamiento-template.json). */
  public const WHATSAPP_BODY = "Hola {{1}}.\n\nSe generó la carta de aumento de {{2}} del contrato #{{3}}, inmueble #{{4}}, ubicado en {{5}}.\n\nTe compartimos el PDF adjunto para tu consulta.\n\nAtentamente,\n{{6}}";
  public const WHATSAPP_FOOTER = 'SKC SuCasa Inmobiliaria';

  public function __construct(private Database $db)
  {
  }

  /** @param list<int> $letterIds @return array<int,list<array<string,mixed>>> carta => envíos */
  public function forLetters(array $letterIds, string $type): array
  {
    $letterIds = array_values(array_unique(array_filter(array_map('intval', $letterIds))));
    $table = AdministrativeNotificationsService::QUEUE_TABLE;
    if ($letterIds === [] || !(new SchemaInspector($this->db))->tableExists($table)) return [];
    $where = $args = [];
    foreach ($letterIds as $id) {
      foreach (['carta_aumento_' . $type . '_' . $id, 'carta_aumento_whatsapp_' . $type . '_' . $id] as $key) {
        // Prefijo, para usar el índice de dedupe_key.
        $where[] = '`dedupe_key` LIKE ?';
        $args[] = $this->db->escapeLike($key . ':') . '%';
      }
    }
    $rows = $this->db->getResults(
      "SELECT `id`, `channel`, `destination`, `status`, `sent_at`, `created_at`, `last_error`, `meta_json`, JSON_UNQUOTE(JSON_EXTRACT(`payload_json`, '$.cc')) AS `cc_json` FROM `{$table}`
       WHERE `source_module` = ? AND (" . implode(' OR ', $where) . ') ORDER BY `id` ASC',
      array_merge([self::SOURCE_MODULE], $args)
    );
    $byLetter = [];
    foreach ($rows as $row) {
      $meta = json_decode((string) ($row['meta_json'] ?? ''), true);
      $id = (int) ($meta['letter_id'] ?? 0);
      if ($id > 0) $byLetter[$id][] = $row + ['role' => (string) ($meta['recipient_role'] ?? '')];
    }
    return $byLetter;
  }

  /** El mensaje de una carta tal como se envió. @return array<string,mixed> */
  public function message(int $id): array
  {
    $table = AdministrativeNotificationsService::QUEUE_TABLE;
    $row = $id > 0 && (new SchemaInspector($this->db))->tableExists($table)
      ? $this->db->getRow("SELECT * FROM `{$table}` WHERE `id` = ? AND `source_module` = ? LIMIT 1", [$id, self::SOURCE_MODULE])
      : null;
    if (!is_array($row)) throw new \DomainException('No se encontró ese envío de la carta.');
    return self::present($row);
  }

  /** @param array<string,mixed> $row fila de la cola @return array<string,mixed> */
  public static function present(array $row): array
  {
    $payload = json_decode((string) ($row['payload_json'] ?? ''), true) ?: [];
    $email = (string) ($row['channel'] ?? '') === 'email';
    $error = trim((string) ($row['last_error'] ?? ''));
    $status = (string) ($row['status'] ?? '');
    $at = strtotime((string) (($row['sent_at'] ?? '') ?: ($row['created_at'] ?? '')));
    return [
      'channel' => $email ? 'email' : 'whatsapp',
      'subject' => $email ? (string) ($row['subject'] ?? '') : '',
      'html' => $email ? (string) ($row['message_html'] ?? '') : '',
      'text' => $email ? (string) ($row['message_text'] ?? '') : self::whatsappText($payload),
      'footer' => $email ? '' : self::WHATSAPP_FOOTER,
      'name' => trim((string) ($row['destination_name'] ?? '')),
      'destination' => (string) ($row['destination'] ?? ''),
      'status' => self::STATUSES[$status][0] ?? $status,
      'date' => $at ? date('d/m/Y H:i', $at) : '',
      'copies' => array_values(array_filter((array) ($payload['cc'] ?? []), 'is_string')),
      'attachment' => self::attachmentName($payload),
      'error' => in_array($status, ['failed', 'cancelled'], true) ? (AdministrativeNotificationsService::queueErrorHint($error) ?: $error) : '',
    ];
  }

  /** La plantilla con los datos que se enviaron: el texto suelto de la cola es solo un respaldo que nadie recibe. @param array<string,mixed> $payload */
  private static function whatsappText(array $payload): string
  {
    foreach ((array) ($payload['components'] ?? []) as $component) {
      if (($component['type'] ?? '') !== 'body') continue;
      $values = [];
      foreach (array_values((array) ($component['parameters'] ?? [])) as $index => $parameter) $values['{{' . ($index + 1) . '}}'] = (string) ($parameter['text'] ?? '');
      return strtr(self::WHATSAPP_BODY, $values);
    }
    return '';
  }

  /** @param array<string,mixed> $payload */
  private static function attachmentName(array $payload): string
  {
    if (isset($payload['attachments'][0]['name'])) return (string) $payload['attachments'][0]['name'];
    foreach ((array) ($payload['components'] ?? []) as $component) {
      $name = $component['parameters'][0]['document']['filename'] ?? '';
      if (($component['type'] ?? '') === 'header' && $name !== '') return (string) $name;
    }
    return '';
  }

  /**
   * Una línea por persona, con su correo y su WhatsApp. Sin envíos en la cola devuelve vacío: la carta se hizo por fuera
   * de este panel y no hay cómo saberlo.
   * @param list<array<string,mixed>> $deliveries @param array<string,mixed> $letter
   * @return list<array{label:string,channels:list<array{id?:int,label:string,status:string,tone:string,detail:string}>}>
   */
  public static function summary(array $deliveries, array $letter): array
  {
    if ($deliveries === []) return [];
    $found = [];
    $copies = $unknown = [];
    foreach ($deliveries as $row) {
      $channel = (string) ($row['channel'] ?? '');
      // Los WhatsApp anteriores no guardaban a quién iban: se reconoce por el celular de la carta.
      $roles = isset(self::ROLES[$row['role'] ?? '']) ? [(string) $row['role']] : self::rolesByPhone((string) ($row['destination'] ?? ''), $letter);
      foreach ($roles as $role) $found[$role][$channel] = $row;
      if ($roles === []) $unknown[] = $row;
      foreach ((array) json_decode((string) ($row['cc_json'] ?? ''), true) as $email) if (is_string($email) && $email !== '') $copies[strtolower($email)] = true;
    }
    // El celular pudo cambiar después: se asigna a quien falte, en el orden en que se encolan (arrendatario, propietario).
    foreach ($unknown as $row) {
      foreach (array_keys(self::ROLES) as $role) {
        if (isset($found[$role][$row['channel']])) continue;
        $found[$role][$row['channel']] = $row;
        break;
      }
    }
    $out = [];
    foreach (self::ROLES as $role => $label) {
      $channels = [];
      foreach (['email' => 'Correo', 'whatsapp' => 'WhatsApp'] as $channel => $name) {
        $row = $found[$role][$channel] ?? null;
        if ($row === null) {
          $channels[] = ['label' => $name, 'status' => 'No salió', 'tone' => 'none', 'detail' => 'No hay envío: revisa el dato de contacto.'];
          continue;
        }
        [$status, $tone] = self::STATUSES[(string) ($row['status'] ?? '')] ?? [(string) ($row['status'] ?? ''), 'wait'];
        $at = strtotime((string) (($row['sent_at'] ?? '') ?: ($row['created_at'] ?? '')));
        $channels[] = ['id' => (int) ($row['id'] ?? 0), 'label' => $name, 'status' => $status, 'tone' => $tone,
          'detail' => trim((string) ($row['destination'] ?? '') . ($at ? ' · ' . date('d/m/Y H:i', $at) : '') . ($tone === 'bad' && trim((string) ($row['last_error'] ?? '')) !== '' ? ' · ' . mb_substr(trim((string) $row['last_error']), 0, 160) : ''))];
      }
      $out[] = ['label' => $label, 'channels' => $channels];
    }
    if ($copies !== []) $out[] = ['label' => 'Copia interna', 'channels' => [['label' => count($copies) . (count($copies) === 1 ? ' funcionario' : ' funcionarios'), 'status' => '', 'tone' => 'none', 'detail' => implode(', ', array_keys($copies))]]];
    return $out;
  }

  /** @param array<string,mixed> $letter @return list<string> */
  private static function rolesByPhone(string $destination, array $letter): array
  {
    $digits = static fn(string $value): string => substr(preg_replace('/\D+/', '', $value) ?? '', -10);
    $phone = $digits($destination);
    if (strlen($phone) < 7) return [];
    return array_values(array_filter(array_keys(self::ROLES), static fn(string $role): bool => $digits((string) ($letter[$role . '_celular'] ?? '')) === $phone));
  }
}
