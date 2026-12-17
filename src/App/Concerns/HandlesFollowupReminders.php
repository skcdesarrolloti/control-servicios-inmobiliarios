<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\App;
use SCM\Modules\FollowupReminders\FollowupReminderService;
use SCM\Modules\FollowupReminders\FollowupReminderSource;
use SCM\Modules\FollowupReminders\Sources\LegalCommunicationFollowupSource;
use SCM\Modules\FollowupReminders\Sources\PreventiveNoAccessFollowupSource;
use SCM\Modules\FollowupReminders\Sources\QuoteFollowupSource;
use SCM\Modules\LegalCases\LegalCaseService;
use SCM\Modules\LegalCases\LegalDeliveryGateway;
use SCM\Support\FuncionarioOptions;
use SCM\Support\InternalNotificationRecipients;
use SCM\Support\SchemaInspector;

/**
 * Recordatorios por falta de respuesta (ver docs/recordatorios-sin-respuesta.md). Los datos de quien debe responder salen
 * siempre del servidor: del navegador solo llegan el pendiente, el intervalo, el máximo, los canales y las copias.
 */
trait HandlesFollowupReminders
{
  private function followupReminderService(): FollowupReminderService
  {
    $service = new FollowupReminderService($this->db);
    $service->ensureSchema();
    return $service;
  }

  /** @return array<string,FollowupReminderSource> */
  private function followupReminderSources(): array
  {
    $cases = new LegalCaseService($this->db, App::settings());
    $cases->ensureSchema();
    $sources = [new LegalCommunicationFollowupSource($this->db, $cases), new QuoteFollowupSource($this->db), new PreventiveNoAccessFollowupSource($this->db)];
    return array_combine(array_map(static fn(FollowupReminderSource $source): string => $source->name(), $sources), $sources);
  }

  /** Cron: lo llaman bin/send-daily-task-reminder.php y bin/queue-worker.php. @return array<string,int> */
  public function processFollowupReminders(?\DateTimeImmutable $now = null): array
  {
    $now ??= new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota'));
    return $this->followupReminderService()->process($now, $this->followupReminderSources(), new LegalDeliveryGateway($this->db));
  }

  // --- Endpoints

  private function followupRequest(): array
  {
    $this->verifyCsrf();
    $source = (string) ($_POST['source'] ?? '');
    $key = trim((string) ($_POST['key'] ?? ''));
    if (!isset(FollowupReminderService::SOURCE_LABELS[$source]) || $key === '') $this->jsonFail('Pendiente no válido.');
    if ($source === 'legal' && !$this->canAccessDashboardTab('casos_juridicos')) $this->jsonFail('No tienes permiso para ver los casos jurídicos.');
    return [$source, $key];
  }

  private function followupFail(\Throwable $error, string $fallback): void
  {
    if ($error instanceof \DomainException || $error instanceof \InvalidArgumentException) $this->jsonFail($error->getMessage());
    error_log('[followup-reminder] ' . $error->getMessage());
    $this->jsonFail($fallback);
  }

  /** Estado de los recordatorios de un pendiente (o de todas las personas de una comunicación con `legal:{id}:*`). */
  public function ajax_handler_followup_reminders(): void
  {
    [$source, $key] = $this->followupRequest();
    try {
      $service = $this->followupReminderService();
      $sources = $this->followupReminderSources();
      $this->followupRefresh($service, $sources[$source], $source, $key);
      $targets = $this->followupTargets($source, $key, (int) ($_POST['ticket_pk'] ?? 0));
      $staff = $this->followupStaff();
      $defaultEmails = InternalNotificationRecipients::emailsForAction($this->db, 'recordatorio_sin_respuesta');
      $this->jsonOk([
        'source_label' => FollowupReminderService::SOURCE_LABELS[$source],
        'targets' => array_map(static fn(array $target): array => $target + ['reminders' => $service->forKey($source, $target['key'])], $targets),
        'staff' => array_map(static fn(array $person): array => ['id' => $person['id'], 'name' => $person['name'], 'cargo' => $person['cargo'], 'email' => $person['email']], $staff),
        'default_cc' => array_values(array_map(static fn(array $person): string => $person['id'], array_filter($staff, static fn(array $person): bool => in_array($person['email'], $defaultEmails, true)))),
        'defaults' => ['interval_days' => FollowupReminderService::DEFAULT_INTERVAL, 'max_count' => FollowupReminderService::DEFAULT_MAX, 'max_interval' => FollowupReminderService::MAX_INTERVAL, 'max_max' => FollowupReminderService::MAX_COUNT],
        'can_manage' => $this->canUseDashboardAction('followup_reminder_manage'),
      ]);
    } catch (\Throwable $error) {
      $this->followupFail($error, 'No se pudieron cargar los recordatorios.');
    }
  }

  public function ajax_handler_followup_reminder_schedule(): void
  {
    [$source, $key] = $this->followupRequest();
    $this->requireDashboardAction('followup_reminder_manage', 'Tu cargo no tiene permiso para programar recordatorios.');
    try {
      $actor = $this->legalCaseActor();
      $id = $this->followupSchedule($source, $key, (int) ($_POST['ticket_pk'] ?? 0), [
        'interval_days' => (int) ($_POST['interval_days'] ?? FollowupReminderService::DEFAULT_INTERVAL),
        'max_count' => (int) ($_POST['max_count'] ?? FollowupReminderService::DEFAULT_MAX),
        'channels' => $this->followupJsonList('channels'),
        'cc_ids' => $this->followupJsonList('cc_ids'),
      ], $actor);
      $this->jsonOk(['id' => $id, 'message' => 'Recordatorio programado.']);
    } catch (\Throwable $error) {
      $this->followupFail($error, 'No se pudo programar el recordatorio.');
    }
  }

  public function ajax_handler_followup_reminder_stop(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('followup_reminder_manage', 'Tu cargo no tiene permiso para detener recordatorios.');
    try {
      $service = $this->followupReminderService();
      $row = $service->find((int) ($_POST['id'] ?? 0));
      if ($row === null) throw new \DomainException('El recordatorio no existe.');
      if ($row['source'] === 'legal' && !$this->canAccessDashboardTab('casos_juridicos')) throw new \DomainException('No tienes permiso para ver los casos jurídicos.');
      $reason = trim(wp_unslash((string) ($_POST['reason'] ?? '')));
      if (mb_strlen($reason) < 3) throw new \DomainException('Escribe por qué se detiene (por ejemplo: "Respondió por teléfono").');
      $actor = $this->legalCaseActor();
      $responded = ($_POST['responded'] ?? '') === '1';
      $service->stop((int) $row['id'], $reason, $actor, $responded ? 'respondido' : 'detenido');
      $sources = $this->followupReminderSources();
      $sources[(string) $row['source']]->record($row, 'Recordatorio por falta de respuesta a ' . $row['person_name'] . ' ' . ($responded ? 'cerrado como respondido' : 'detenido') . ' por ' . $actor['name'] . ': ' . $reason);
      $this->jsonOk(['message' => 'Recordatorio detenido.']);
    } catch (\Throwable $error) {
      $this->followupFail($error, 'No se pudo detener el recordatorio.');
    }
  }

  // --- Programar

  /**
   * @param array{interval_days:int,max_count:int,channels:list<string>,cc_ids:list<string>} $options
   * @param array<string,string> $actor
   */
  private function followupSchedule(string $source, string $key, int $ticketPk, array $options, array $actor): int
  {
    $targets = $this->followupTargets($source, $key, $ticketPk);
    if (count($targets) !== 1) throw new \DomainException('Elige a una sola persona para programar el recordatorio.');
    $target = $targets[0];
    if (!$target['eligible']) throw new \DomainException($target['reason']);
    $staff = array_column($this->followupStaff(), null, 'id');
    $cc = [];
    foreach ($options['cc_ids'] as $id) {
      if (isset($staff[(string) $id])) $cc[] = $staff[(string) $id];
    }
    return $this->followupReminderService()->schedule([
      'source' => $source, 'source_key' => $target['key'], 'reference' => $target['reference'], 'subject' => $target['subject'],
      'person' => ['name' => $target['name'], 'email' => $target['email'], 'phone' => $target['phone']],
      'channels' => $options['channels'] !== [] ? $options['channels'] : $target['channels'],
      'cc' => $cc, 'interval_days' => $options['interval_days'], 'max_count' => $options['max_count'], 'base_date' => $target['base_date'],
      'context' => $target['context'], 'sender' => $target['sender'] ?: $actor,
    ], $actor);
  }

  /**
   * Programa recordatorios para cada destinatario "Para" de una comunicación recién enviada (casilla del formulario).
   * @param array{interval_days:int,max_count:int,cc_ids:list<string>} $options @param array<string,string> $actor
   * @return int Cuántos programó.
   */
  private function scheduleLegalCommunicationReminders(int $communicationId, array $options, array $actor): int
  {
    $count = 0;
    foreach ($this->followupTargets('legal', 'legal:' . $communicationId . ':*', 0) as $target) {
      if (!$target['eligible']) continue;
      $this->followupSchedule('legal', $target['key'], 0, $options + ['channels' => []], $actor);
      $count++;
    }
    return $count;
  }

  /** Antes de mostrar, cierra los activos cuyo pendiente ya se resolvió (sin esperar al cron). */
  private function followupRefresh(FollowupReminderService $service, FollowupReminderSource $source, string $name, string $key): void
  {
    foreach ($service->forKey($name, $key) as $reminder) {
      if ($reminder['status'] !== 'activo') continue;
      $row = $service->find($reminder['id']);
      $done = $row !== null ? $source->check($row) : null;
      if ($done !== null) $service->stop($reminder['id'], $done['reason'], ['name' => 'Sistema'], $done['status']);
    }
  }

  /** Cierra los recordatorios activos de un caso jurídico (al cerrarlo o al registrar la respuesta de alguien). @param list<int>|null $onlyIds */
  private function closeLegalCaseReminders(int $caseId, string $status, string $reason, array $actor, ?array $onlyIds = null): int
  {
    $service = $this->followupReminderService();
    $closed = 0;
    foreach ($this->db->getResults("SELECT `id`, `context_json` FROM `{$service->table()}` WHERE `source` = 'legal' AND `status` = 'activo'") as $row) {
      $context = json_decode((string) $row['context_json'], true);
      if ((int) ($context['case_id'] ?? 0) !== $caseId || ($onlyIds !== null && !in_array((int) $row['id'], $onlyIds, true))) continue;
      $service->stop((int) $row['id'], $reason, $actor, $status);
      $closed++;
    }
    return $closed;
  }

  /** Recordatorios de las comunicaciones de un caso jurídico, para el detalle del caso. @return list<array<string,mixed>> */
  private function followupLegalCaseReminders(int $caseId): array
  {
    $service = $this->followupReminderService();
    $out = [];
    foreach ($this->db->getResults("SELECT * FROM `{$service->table()}` WHERE `source` = 'legal' ORDER BY `id` DESC LIMIT 500") as $row) {
      $context = json_decode((string) $row['context_json'], true);
      if ((int) ($context['case_id'] ?? 0) !== $caseId) continue;
      $out[] = $service->present($row) + ['communication_id' => (int) ($context['communication_id'] ?? 0)];
    }
    return $out;
  }
  // --- A quién se le recuerda: siempre resuelto en el servidor

  /**
   * @return list<array{key:string,name:string,email:string,phone:string,subject:string,reference:string,base_date:string,channels:list<string>,
   *   eligible:bool,reason:string,context:array<string,mixed>,sender:array<string,string>}>
   */
  private function followupTargets(string $source, string $key, int $ticketPk): array
  {
    return match ($source) {
      'legal' => $this->followupLegalTargets($key),
      'cotizacion' => [$this->followupQuoteTarget($key, $ticketPk)],
      'preventiva' => [$this->followupPreventiveTarget($key)],
      default => throw new \DomainException('Pendiente no válido.'),
    };
  }

  /** @return list<array<string,mixed>> */
  private function followupLegalTargets(string $key): array
  {
    $all = preg_match('/^legal:(\d+):\*$/D', $key, $match) === 1;
    $parsed = $all ? [(int) $match[1], -1] : LegalCommunicationFollowupSource::parseKey($key);
    if ($parsed === null) throw new \DomainException('Comunicación no válida.');
    [$communicationId, $onlyIndex] = $parsed;
    $cases = new LegalCaseService($this->db, App::settings());
    $cases->ensureSchema();
    $communication = $this->db->getRow("SELECT * FROM `{$cases->table('communications')}` WHERE `id` = ? LIMIT 1", [$communicationId]);
    if ($communication === null) throw new \DomainException('La comunicación no existe.');
    $case = $this->db->getRow("SELECT `status` FROM `{$cases->table()}` WHERE `id` = ? LIMIT 1", [(int) $communication['case_id']]);
    $people = [];
    foreach ($this->db->getResults("SELECT * FROM `{$cases->table('communication_recipients')}` WHERE `communication_id` = ? AND `kind` = 'to' ORDER BY `id`", [$communicationId]) as $row) {
      if (preg_match('/^legal-comm:\d+:(\d+):(email|whatsapp)$/D', (string) $row['dedupe_key'], $parts) !== 1) continue;
      $index = (int) $parts[1];
      if (!$all && $index !== $onlyIndex) continue;
      $people[$index] ??= ['name' => (string) $row['name'], 'email' => '', 'phone' => '', 'recipient_id' => 0, 'subject' => (string) $row['rendered_subject']];
      $people[$index][$parts[2] === 'email' ? 'email' : 'phone'] = (string) $row['destination'];
      if ($parts[2] === 'email' || $people[$index]['recipient_id'] === 0) $people[$index]['recipient_id'] = (int) $row['id'];
    }
    $staff = array_column($this->followupStaff(), null, 'id');
    $senderInfo = $staff[(string) $communication['sender_id']] ?? [];
    $sender = ['id' => (string) $communication['sender_id'], 'name' => (string) $communication['sender_name'], 'email' => (string) ($communication['reply_to'] ?: ($senderInfo['email'] ?? '')), 'cargo' => (string) ($senderInfo['cargo'] ?? ''), 'phone' => (string) ($senderInfo['phone'] ?? '')];
    $closed = ($case['status'] ?? 'cerrado') === 'cerrado';
    $targets = [];
    foreach ($people as $index => $person) {
      $targets[] = [
        'key' => LegalCommunicationFollowupSource::key($communicationId, $index), 'name' => $person['name'], 'email' => $person['email'], 'phone' => $person['phone'],
        'subject' => 'la comunicación “' . ($person['subject'] !== '' ? $person['subject'] : (string) $communication['subject']) . '”', 'reference' => LegalCaseService::code((int) $communication['case_id']),
        'base_date' => FollowupReminderService::dateOf((int) $communication['created_at']), 'channels' => array_values(array_filter(explode(',', (string) $communication['channels']))),
        'eligible' => !$closed, 'reason' => $closed ? 'El caso jurídico está cerrado.' : '',
        'context' => ['case_id' => (int) $communication['case_id'], 'communication_id' => $communicationId, 'index' => $index, 'recipient_id' => $person['recipient_id']], 'sender' => $sender,
      ];
    }
    if ($targets === []) throw new \DomainException('La comunicación no tiene destinatarios "Para".');
    return $targets;
  }

  /** @return array<string,mixed> */
  private function followupQuoteTarget(string $key, int $ticketPk): array
  {
    $quoteId = QuoteFollowupSource::parseKey($key);
    if ($quoteId === null) throw new \DomainException('Cotización no válida.');
    $source = new QuoteFollowupSource($this->db);
    $quote = $source->quote($quoteId);
    if ($quote === null) throw new \DomainException('La cotización no existe.');
    $ticket = $ticketPk > 0 ? $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_tickets')}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]) : null;
    if ($ticket === null) {
      $quoteTicket = trim((string) ($quote['id_ticket'] ?? ''));
      $ticket = $quoteTicket === '' ? null : $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_tickets')}` WHERE `id_ticket` = ? OR `_ID` = ? ORDER BY `_ID` DESC LIMIT 1", [$quoteTicket, $quoteTicket]);
    }
    if ($ticket !== null) {
      $quoteIds = array_map('trim', explode(',', (string) ($ticket['id_cotizacion_mantenimiento'] ?? '')));
      $ticketRefs = array_filter([(string) $ticket['_ID'], trim((string) ($ticket['id_ticket'] ?? ''))]);
      if (!in_array((string) $quoteId, $quoteIds, true) && !in_array(trim((string) ($quote['id_ticket'] ?? '')), $ticketRefs, true)) throw new \DomainException('La cotización no pertenece a este caso.');
    }
    $state = QuoteFollowupSource::quoteState($quote);
    $sent = in_array(strtolower(trim((string) ($quote['se_envio'] ?? ''))), ['si', 'sí', '1', 'true'], true);
    $sentAt = (int) ($quote['fecha_envio'] ?? 0);
    if ($sentAt > 9999999999) $sentAt = intdiv($sentAt, 1000);
    $reason = '';
    if (!$sent) $reason = 'La cotización todavía no se ha enviado.';
    elseif (!in_array(strtolower($state), QuoteFollowupSource::WAITING, true)) $reason = 'La cotización ya no está esperando respuesta (' . strtolower($state) . ').';
    elseif ($ticket !== null && strtolower(trim((string) ($ticket['estado'] ?? ''))) === 'cerrado') $reason = 'El caso está cerrado.';
    $coordinatorEmail = strtolower(trim((string) ($quote['email_coordinador'] ?? '')));
    $logical = $ticket !== null ? (trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) $ticket['_ID']) : trim((string) ($quote['id_ticket'] ?? ''));
    return [
      'key' => QuoteFollowupSource::key($quoteId), 'name' => trim((string) ($quote['destinatario'] ?? '')), 'email' => strtolower(trim((string) ($quote['email_destinatario'] ?? ''))),
      'phone' => $this->maintenance_quote_whatsapp_phone((string) ($quote['indicativo_destinarario'] ?? '57'), (string) ($quote['celular_destinatario'] ?? '')),
      'subject' => 'la cotización de mantenimiento #' . $quoteId, 'reference' => $logical !== '' ? 'caso #' . $logical : '',
      'base_date' => $sentAt > 0 ? FollowupReminderService::dateOf($sentAt) : FollowupReminderService::today(), 'channels' => ['email', 'whatsapp'],
      'eligible' => $reason === '', 'reason' => $reason,
      'context' => ['quote_id' => $quoteId, 'ticket_pk' => $ticket !== null ? (int) $ticket['_ID'] : 0],
      'sender' => filter_var($coordinatorEmail, FILTER_VALIDATE_EMAIL) ? ['id' => trim((string) ($quote['id_coordinador'] ?? '')), 'name' => trim((string) ($quote['coordinador'] ?? '')), 'email' => $coordinatorEmail, 'cargo' => trim((string) ($quote['cargo_coordinador'] ?? '')), 'phone' => trim((string) ($quote['celular_coordinador'] ?? ''))] : [],
    ];
  }

  /** @return array<string,mixed> */
  private function followupPreventiveTarget(string $key): array
  {
    $ticketPk = PreventiveNoAccessFollowupSource::parseKey($key);
    if ($ticketPk === null) throw new \DomainException('Caso no válido.');
    $ticket = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_tickets')}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]);
    if ($ticket === null) throw new \DomainException('El caso no existe.');
    $hasNotice = trim((string) ($ticket['acta_no_acceso_preventiva'] ?? '')) !== '' || trim((string) ($ticket['pdf_no_acceso_preventiva'] ?? '')) !== '';
    $reason = '';
    if (!$hasNotice) $reason = 'Primero genera la constancia preventiva por no autorización.';
    elseif (!PreventiveNoAccessFollowupSource::waiting($ticket)) $reason = 'El caso ya no está "En espera de respuesta" o ya tiene revisión preventiva.';
    $name = '';
    foreach (['nombre_arrendatario', 'arrendatario_nombre', 'arrendatario', 'nombre_solicitante', 'solicitante'] as $field) {
      $value = trim((string) ($ticket[$field] ?? ''));
      if ($value !== '' && preg_match('/^\d+$/', $value) !== 1) {
        $name = $value;
        break;
      }
    }
    $phone = '';
    foreach (['celular_arrendatario', 'celular_solicitante', 'telefono_arrendatario', 'whatsapp_arrendatario'] as $field) {
      $phone = trim((string) ($ticket[$field] ?? ''));
      if ($phone !== '') break;
    }
    $email = strtolower(trim((string) ($ticket['correo_arrendatario'] ?? '')));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) $email = strtolower(trim((string) ($ticket['correo_solicitante'] ?? '')));
    $history = $this->db->table('jet_cct_historial_del_ticket');
    $last = (int) $this->db->getVar("SELECT MAX(`fecha`) FROM `{$history}` WHERE `id_ticket` = ? AND (`respuesta` LIKE '%omunicacion preventiva%' OR `respuesta` LIKE '%omunicación preventiva%')", [$ticketPk]);
    $logical = trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) $ticketPk;
    return [
      'key' => PreventiveNoAccessFollowupSource::key($ticketPk), 'name' => $name !== '' ? $name : 'Arrendatario', 'email' => $email, 'phone' => $phone,
      'subject' => 'la comunicación para coordinar la revisión preventiva del inmueble', 'reference' => 'caso #' . $logical,
      'base_date' => $last > 0 ? FollowupReminderService::dateOf($last) : FollowupReminderService::today(), 'channels' => ['email', 'whatsapp'],
      'eligible' => $reason === '', 'reason' => $reason, 'context' => ['ticket_pk' => $ticketPk], 'sender' => [],
    ];
  }

  /** Funcionarios activos con correo, para las copias. @return list<array{id:string,name:string,email:string,phone:string,cargo:string}> */
  private function followupStaff(): array
  {
    $out = [];
    foreach (FuncionarioOptions::activeFuncionarios($this->db, new SchemaInspector($this->db), 'employee', true) as $person) {
      $email = strtolower(trim((string) $person['email']));
      if ((string) $person['employee_id'] === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) continue;
      $out[] = ['id' => (string) $person['employee_id'], 'name' => (string) $person['name'], 'email' => $email, 'phone' => (string) $person['phone'], 'cargo' => (string) $person['cargo']];
    }
    return $out;
  }

  /** @return list<string> */
  private function followupJsonList(string $key): array
  {
    $decoded = json_decode(wp_unslash((string) ($_POST[$key] ?? '[]')), true);
    return is_array($decoded) ? array_values(array_map('strval', array_filter($decoded, 'is_scalar'))) : [];
  }
}
