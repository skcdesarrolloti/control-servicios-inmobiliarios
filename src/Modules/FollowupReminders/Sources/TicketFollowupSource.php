<?php

declare(strict_types=1);

namespace SCM\Modules\FollowupReminders\Sources;

use SCM\Core\Database;
use SCM\Modules\FollowupReminders\FollowupReminderSource;
use SCM\Support\SchemaInspector;

/** Base de los recordatorios que viven en un caso (ticket): lectura del caso y traza en su historial. */
abstract class TicketFollowupSource implements FollowupReminderSource
{
  public function __construct(protected Database $db, protected ?SchemaInspector $schema = null)
  {
    $this->schema ??= new SchemaInspector($db);
  }

  /** @param array<string,mixed> $reminder @return array<string,mixed> */
  protected static function context(array $reminder): array
  {
    $context = json_decode((string) ($reminder['context_json'] ?? ''), true);
    return is_array($context) ? $context : [];
  }

  /** @return array<string,mixed>|null */
  protected function ticket(int $ticketPk): ?array
  {
    return $ticketPk > 0 ? $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_tickets')}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]) : null;
  }

  protected static function closed(array $ticket): bool
  {
    return strtolower(trim((string) ($ticket['estado'] ?? ''))) === 'cerrado';
  }

  /** El historial queda a nombre de quien programó el recordatorio, con su id_empleado real. */
  public function record(array $reminder, string $text): void
  {
    $table = $this->db->table('jet_cct_historial_del_ticket');
    $ticketPk = (int) (self::context($reminder)['ticket_pk'] ?? 0);
    if ($ticketPk <= 0 || !$this->schema->tableExists($table)) return;
    $now = date('Y-m-d H:i:s');
    $employeeId = (string) ($reminder['sender_id'] ?? '');
    $payload = $this->schema->filterTableData($table, [
      'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $now, 'cct_modified' => $now,
      'id_ticket' => $ticketPk, 'fecha' => time(), 'nombre' => (string) ($reminder['sender_name'] ?? ''), 'respuesta' => $text, 'id_empleado' => $employeeId, 'fue_editada' => 'Si',
    ]);
    if ($payload !== []) $this->db->insert($table, $payload);
  }
}
