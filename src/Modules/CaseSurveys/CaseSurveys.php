<?php

declare(strict_types=1);

namespace SCM\Modules\CaseSurveys;

use SCM\Core\Database;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\InternalNotificationRecipients;
use SCM\Support\PanelCaseNotifications;
use SCM\Support\SharedNotificationsBridge;
use SCM\Surveys\SurveyEngine;
use SCM\Surveys\SurveySettings;

/**
 * La encuesta de atención de los casos: cuando un caso se cierra se le pregunta a quien lo pidió. El envío, la respuesta, la
 * revisión y las notas son del motor compartido con el panel comercial (SCM\Surveys, igual en los dos repositorios).
 *
 * Busca los cierres en la tabla de casos (bin/queue-worker.php) en lugar de engancharse a cada formulario: así cuenta igual
 * un caso cerrado a mano, por un acta o por una revisión. Un caso se encuesta una sola vez.
 */
final class CaseSurveys
{
  public const PANEL = 'inmobiliario';
  public const TEMPLATE = 'scm_encuesta_atencion_v1';
  public const REVIEW_ACTION = 'encuesta_por_revisar';
  /** Estado administrativo con el que el acta cierra el caso => su momento. Los demás cierres son «caso». */
  private const BY_STATE = ['entregado' => 'entrega', 'recibido' => 'recibo'];
  /** No son una atención terminada. */
  private const SKIPPED_STATES = ['desistido', 'anulado'];
  /** Solo se miran los cierres recientes: un caso viejo que alguien edite no se encuesta. */
  private const WINDOW = 2 * 86400;
  private const LABELS = ['propietario' => 'propietario', 'arrendatario' => 'arrendatario', 'copropiedad' => 'copropiedad', 'cliente' => 'tercero'];
  private const TABLES = ['propietario' => 'jet_cct_propietarios', 'arrendatario' => 'jet_cct_arrendatarios', 'copropiedad' => 'jet_cct_copropiedades', 'tercero' => 'jet_cct_clientes'];

  private SurveyEngine $engine;

  /**
   * @param (\Closure(string|list<string>,string,string,string):bool)|null $email (para, asunto, html, clave). En las pruebas.
   * @param (\Closure(string,string,list<string>,string,string):bool)|null $whatsapp (celular, nombre, variables, enlace, clave). En las pruebas.
   */
  public function __construct(private Database $db, private ?\Closure $email = null, private ?\Closure $whatsapp = null)
  {
    $this->engine = new SurveyEngine($db, self::PANEL);
  }

  /**
   * Una corrida del worker: deja listas las encuestas de los casos recién cerrados y envía las que ya esperaron, en horario
   * laboral.
   * @return array{listas:int,enviadas:int}
   */
  public function run(int $now): array
  {
    $settings = $this->engine->settings();
    if ($settings->mode() === SurveySettings::OFF) {
      return ['listas' => 0, 'enviadas' => 0];
    }
    $ready = $this->collect($settings->started($this->db, $now), $now);
    return ['listas' => $ready, 'enviadas' => self::isWorkingTime($now) ? $this->engine->dispatch(fn(array $survey, string $reference): bool => $this->send($survey, $reference), $now) : 0];
  }

  private function collect(SurveySettings $settings, int $now): int
  {
    $this->engine->ensureTable();
    $trial = $settings->trialEmployee();
    $states = implode(',', array_fill(0, count(self::SKIPPED_STATES), '?'));
    $rows = $this->db->getResults(
      'SELECT t.* FROM `' . $this->db->table('jet_cct_tickets') . "` t WHERE LOWER(TRIM(COALESCE(t.`estado`, ''))) = 'cerrado'"
      // Las tareas comerciales están en la misma tabla: las encuesta su panel.
      . " AND TRIM(COALESCE(t.`estado_administrativo`, '')) <> '' AND LOWER(TRIM(t.`estado_administrativo`)) NOT IN ({$states})"
      . ' AND t.`fecha_actualizacion` >= ?' . ($trial !== '' ? ' AND TRIM(t.`id_empleado`) = ?' : '')
      . ' AND NOT EXISTS (SELECT 1 FROM `' . $this->db->table('scm_surveys') . '` s WHERE s.`panel` = ? AND s.`id_registro` = t.`_ID`)'
      . ' ORDER BY t.`fecha_actualizacion` ASC LIMIT 200',
      array_merge(self::SKIPPED_STATES, [max($settings->since(), $now - self::WINDOW)], $trial !== '' ? [$trial] : [], [self::PANEL])
    );
    $ready = 0;
    foreach ($rows as $ticket) {
      $moment = self::BY_STATE[self::plain((string) $ticket['estado_administrativo'])] ?? 'caso';
      if (!$settings->asksAt($moment)) continue;
      foreach ($this->contacts($moment, $ticket) as $contact) $ready += $this->engine->capture($moment, [
        'ref' => (int) $ticket['_ID'], 'numero' => self::number($ticket), 'audiencia' => $contact['audiencia'], 'empleado' => trim((string) ($ticket['id_empleado'] ?? '')),
        'correo' => $contact['correo'], 'celular' => $contact['celular'],
      ], ['texto' => trim(implode(' · ', array_filter([trim((string) ($ticket['asunto'] ?? '')), trim((string) ($ticket['tema_ayuda'] ?? ''))])))], $now) ? 1 : 0;
    }
    return $ready;
  }

  /**
   * @param array<string,mixed> $ticket
   * @return list<array{audiencia:string,nombre:string,correo:string,celular:string}>
   */
  public function contacts(string $moment, array $ticket): array
  {
    if ($moment === 'caso') {
      $contact = $this->contact($ticket);
      return $contact === null ? [] : [$contact];
    }
    // Entregas y recibos: las dos partes del contrato, con los datos del contrato, que el acta deja al día.
    $contractId = (int) preg_replace('/\D+/', '', (string) ($ticket['id_contrato'] ?? ''));
    $contract = $contractId > 0 ? $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_contratos_arrendamiento') . '` WHERE `_ID` = ? LIMIT 1', [$contractId]) : null;
    $out = [];
    foreach (['propietario', 'arrendatario'] as $role) {
      $contact = $this->party($contract ?? [], $role) ?? $this->party($ticket, $role);
      if ($contact !== null) $out[] = $contact;
    }
    return $out;
  }

  /** Datos de una de las partes en el contrato o el caso; null sin correo ni celular válidos. @param array<string,mixed> $row @return array{audiencia:string,nombre:string,correo:string,celular:string}|null */
  private function party(array $row, string $role): ?array
  {
    $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    return $this->valid(['audiencia' => $role, 'nombre' => $text($role), 'correo' => $text('correo_' . $role), 'celular' => PanelCaseNotifications::phone($text('celular_' . $role), $text('indicativo_' . $role) ?: '57')]);
  }

  /**
   * Un funcionario que pidió algo para sí o como prueba no cuenta como cliente, salvo mientras se prueba.
   * @param array{audiencia:string,nombre:string,correo:string,celular:string} $contact
   * @return array{audiencia:string,nombre:string,correo:string,celular:string}|null
   */
  private function valid(array $contact): ?array
  {
    if (filter_var($contact['correo'], FILTER_VALIDATE_EMAIL) === false) $contact['correo'] = '';
    return ($contact['correo'] === '' && $contact['celular'] === '') || (!$this->engine->settings()->isTrial() && $this->isEmployee($contact)) ? null : $contact;
  }

  /**
   * A quién se le pregunta: a quien pidió el caso. Si lo creó un funcionario, el solicitante es él mismo: se le pregunta al
   * arrendatario en las reparaciones y al propietario en lo contable y las certificaciones; en los demás temas no se sabe a
   * quién se atendió y no se pregunta.
   * @param array<string,mixed> $ticket
   * @return array{audiencia:string,nombre:string,correo:string,celular:string}|null Sin correo ni celular válidos, null.
   */
  public function contact(array $ticket): ?array
  {
    $text = static fn(string $key): string => trim((string) ($ticket[$key] ?? ''));
    $by = self::plain($text('creador_por') ?: $text('creado_por'));
    if (isset(self::LABELS[$by])) {
      return $this->valid(['audiencia' => self::LABELS[$by], 'nombre' => $text('solicitante'), 'correo' => $text('correo_solicitante'), 'celular' => PanelCaseNotifications::phone($text('celular_solicitante'), $text('indicativo') ?: '57')]);
    }
    if ($by === 'funcionario') {
      $topic = self::plain($text('tema_ayuda'));
      $audience = preg_match('/^(reparaciones (necesarias|locativas|voluntarias)|mejoras utiles)/', $topic) === 1 ? 'arrendatario' : (preg_match('/^(contable|certificaciones)/', $topic) === 1 ? 'propietario' : '');
      return $audience === '' ? null : $this->party($ticket, $audience);
    }
    return null;
  }

  /** @param array<string,string> $contact */
  private function isEmployee(array $contact): bool
  {
    return $contact['correo'] !== '' && $this->db->getVar('SELECT 1 FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE LOWER(TRIM(`correo`)) = ? AND `activo` = 'Si' LIMIT 1", [mb_strtolower($contact['correo'])]) !== null;
  }

  /** @param array<string,mixed> $survey */
  private function send(array $survey, string $reference): bool
  {
    $ticket = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_tickets') . '` WHERE `_ID` = ? LIMIT 1', [(int) $survey['id_registro']]);
    // Si el caso se reabrió, no se pregunta por algo que sigue en curso.
    if ($ticket === null || self::plain((string) ($ticket['estado'] ?? '')) !== 'cerrado') {
      return false;
    }
    $contact = array_values(array_filter($this->contacts((string) $survey['momento'], $ticket), static fn(array $contact): bool => $contact['audiencia'] === $survey['audiencia']))[0] ?? null;
    if ($contact === null) {
      return false;
    }
    $about = ['entrega' => 'la entrega del inmueble', 'recibo' => 'el recibo del inmueble'][$survey['momento']] ?? '';
    $blocked = $this->blocked($contact);
    $name = $contact['nombre'] !== '' && !ctype_digit($contact['nombre']) ? $contact['nombre'] : 'cliente';
    $number = self::number($ticket);
    $key = 'encuesta:caso:' . (int) $survey['id'];
    $sent = false;
    if ($contact['correo'] !== '' && !$blocked['email']) {
      $sent = $this->email($contact['correo'], '¿Cómo fue su atención?', EmailTemplate::render('¿Cómo fue su atención?',
        '<p>Estimado/a <strong>' . EmailTemplate::e($name) . '</strong>, queremos saber cómo le fue con nosotros en ' . ($about !== '' ? $about . ', ' : 'su ') . 'caso <strong>#' . EmailTemplate::e($number) . '</strong>.</p><p>Son preguntas cortas. Sus respuestas llegan al equipo de calidad y no las ve quien le atendió. Responder es voluntario.</p>',
        ['ticket_url' => rtrim((string) SCM_BASE_URL, '/') . '/encuesta.php?e=' . $reference, 'ticket_label' => 'Responder la encuesta']), $key) || $sent;
    }
    if ($contact['celular'] !== '' && !$blocked['whatsapp']) {
      $sent = $this->whatsapp($contact['celular'], $name, [$name, $number . ($about !== '' ? ' (' . preg_replace('/^(la|el) /', '', $about) . ')' : '')], $reference, $key . ':whatsapp') || $sent;
    }
    return $sent;
  }

  /** Preferencias de contacto de la ficha. @param array{audiencia:string,nombre:string,correo:string,celular:string} $contact @return array{email:bool,whatsapp:bool} */
  private function blocked(array $contact): array
  {
    try {
      $row = $this->db->getRow('SELECT MAX(`bloqueo_email`) AS email, MAX(`bloqueo_whatsapp`) AS whatsapp FROM `' . $this->db->table(self::TABLES[$contact['audiencia']]) . "` WHERE TRIM(`correo`) <> '' AND LOWER(TRIM(`correo`)) = ?", [mb_strtolower($contact['correo'])]);
    } catch (\Throwable) {
      return ['email' => false, 'whatsapp' => false];
    }
    return ['email' => (int) ($row['email'] ?? 0) === 1, 'whatsapp' => (int) ($row['whatsapp'] ?? 0) === 1];
  }

  /** Un solo correo a los marcados en Notificaciones internas (en prueba, solo a esa persona), sin contar qué respondieron. @param array<string,mixed> $survey */
  public function warn(array $survey): void
  {
    $trial = $this->engine->settings()->trialEmployee();
    if ($trial !== '') {
      $emails = array_map('strval', $this->db->getCol('SELECT TRIM(`correo`) FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE TRIM(`id_empleado`) = ? AND `activo` = 'Si'", [$trial]));
    } else {
      // Quien atendió nunca lo recibe, aunque esté marcado.
      $own = array_map(static fn($email): string => mb_strtolower(trim((string) $email)), $this->db->getCol('SELECT `correo` FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE TRIM(`id_empleado`) = ?', [(string) $survey['id_empleado']]));
      $emails = array_values(array_diff(InternalNotificationRecipients::emailsForAction($this->db, self::REVIEW_ACTION), $own));
    }
    $emails = array_values(array_filter($emails, static fn(string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
    if ($emails === []) return;
    $number = EmailTemplate::e((string) $survey['numero']);
    $this->email($emails, 'Encuesta por revisar: caso #' . $survey['numero'], EmailTemplate::render('Encuesta por revisar',
      '<p>Respondieron la encuesta del caso <strong>#' . $number . '</strong> y hay algo por revisar.</p><p>Las respuestas están en <strong>Métricas › Encuestas de atención</strong>.</p>',
      ['ticket_url' => rtrim((string) SCM_BASE_URL, '/') . '/index.php?tab=encuestas_atencion', 'ticket_label' => 'Ver encuestas']), 'encuesta:revisar:' . (int) $survey['id']);
  }

  /** @param string|list<string> $to */
  private function email(string|array $to, string $subject, string $html, string $key): bool
  {
    if ($this->email !== null) return ($this->email)($to, $subject, $html, $key);
    return (new EmailQueue($this->db))->enqueue($to, $subject, $html, ['source_module' => 'encuesta_atencion', 'internal_cc' => [], 'dedupe_key' => $key, 'meta' => ['event' => 'encuesta_atencion']]) > 0;
  }

  /** @param list<string> $values */
  private function whatsapp(string $phone, string $name, array $values, string $reference, string $key): bool
  {
    if ($this->whatsapp !== null) return ($this->whatsapp)($phone, $name, $values, $reference, $key);
    $queue = (new SharedNotificationsBridge($this->db))->queue();
    if (!$queue) return false;
    return $queue->enqueueWhatsAppOfficialTemplate($phone, self::TEMPLATE, [
      ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => mb_substr((string) preg_replace('/\s+/u', ' ', $value), 0, 80)], $values)],
      ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $reference]]],
    ], ['project_code' => 'control-servicios-inmobiliarios', 'source_module' => 'encuesta_atencion', 'destination_name' => $name, 'template_language' => 'es_CO', 'max_attempts' => 5,
      'message_text' => 'Encuesta de atención del caso #' . $values[1], 'dedupe_key' => $key, 'meta' => ['event' => 'encuesta_atencion']]) > 0;
  }

  /** Lunes a viernes de 8 a 12 y de 2 a 6, y sábado de 8 a 12, sin festivos. */
  public static function isWorkingTime(int $now): bool
  {
    if (!class_exists('SkcColombiaBusinessCalendar', false)) require_once dirname(__DIR__, 2) . '/Support/ColombiaBusinessCalendar.php';
    $date = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('America/Bogota'));
    if (!\SkcColombiaBusinessCalendar::isBusinessDay($date->format('Y-m-d'))) return false;
    $hour = (int) $date->format('G');
    return ($hour >= 8 && $hour < 12) || ($date->format('N') !== '6' && $hour >= 14 && $hour < 18);
  }

  /** @param array<string,mixed> $ticket */
  private static function number(array $ticket): string
  {
    return trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) (int) $ticket['_ID'];
  }

  private static function plain(string $value): string
  {
    return strtr(mb_strtolower(trim($value), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
  }
}
