<?php

declare(strict_types=1);

namespace SCM\Surveys;

use SCM\Core\Database;

/**
 * Motor de la encuesta de atención, igual en los dos paneles y sobre una sola tabla (wp_scm_surveys): deja lista la encuesta,
 * la envía, guarda la respuesta una sola vez, marca lo que hay que revisar y calcula la nota de cada funcionario.
 *
 * Quien atendió no elige a quién se le pregunta, no ve la respuesta y no la puede cambiar. No responder es «sin respuesta»,
 * nunca satisfacción. No se guarda el correo ni el celular: solo una huella, para no preguntarle a la misma persona dos
 * veces en una semana, tampoco entre paneles.
 */
final class SurveyEngine
{
  public const PENDING = 'pendiente';
  public const SENDING = 'procesando';
  public const SENT = 'enviada';
  public const ANSWERED = 'respondida';
  public const SKIPPED = 'omitida';

  public const VALID_SECONDS = 7 * 86400;
  /** Se espera un rato antes de enviarla: no llega junto con el aviso del cierre y da tiempo de corregir un error. */
  public const DELAY = 600;
  public const MAX_COMMENT = 500;
  public const PERIODS = [30 => 'Últimos 30 días', 90 => 'Últimos 90 días', 365 => 'Último año'];
  private const BATCH = 50;

  private string $table;
  private bool $ready = false;

  public function __construct(private Database $db, private string $panel)
  {
    if (!isset(SurveyCatalog::PANELS[$panel])) {
      throw new \InvalidArgumentException('Panel inválido.');
    }
    $this->table = $db->table('scm_surveys');
  }

  public function settings(): SurveySettings
  {
    return SurveySettings::load($this->db, $this->panel);
  }

  /**
   * Deja lista una encuesta. No la crea si está apagada, si ese momento no pregunta o, en prueba, si es de otra persona.
   * @param array{ref:int,numero:string,audiencia:string,empleado:string,correo:string,celular:string} $about
   * @param array<string,mixed> $internal Lo que se registró: resultado, motivo y pausa se comparan con la respuesta; texto se muestra.
   */
  public function capture(string $moment, array $about, array $internal, int $now): bool
  {
    $settings = $this->settings();
    if ((SurveyCatalog::MOMENTS[$moment][0] ?? '') !== $this->panel || !isset(SurveyCatalog::AUDIENCES[$about['audiencia']]) || !$settings->asksAt($moment) || !$settings->includes($about['empleado'])) {
      return false;
    }
    $this->ensureTable();
    $this->db->insert($this->table, [
      'panel' => $this->panel, 'momento' => $moment, 'id_registro' => $about['ref'], 'numero' => mb_substr($about['numero'], 0, 40), 'audiencia' => $about['audiencia'],
      'persona' => self::person($about['correo'], $about['celular']), 'id_empleado' => trim($about['empleado']), 'fecha' => $now, 'estado' => self::PENDING,
      'interno' => json_encode($internal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
      // Las preguntas propias quedan con la encuesta: cambiarlas en Configuración no altera las ya creadas.
      'preguntas' => json_encode($settings->extraQuestions($moment), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ]);
    return true;
  }

  /**
   * Envía las que están listas. En prueba no hay límite por persona, para poder repetir la prueba con el mismo celular.
   * @param callable(array<string,mixed>,string):bool $send Recibe la encuesta y la referencia firmada de su enlace; vuelve a
   *   mirar el registro (si se reabrió, no se envía) y dice si salió por algún canal.
   * @return int Cuántas se enviaron.
   */
  public function dispatch(callable $send, int $now): int
  {
    $this->ensureTable();
    $settings = $this->settings();
    $sent = 0;
    foreach ($this->db->getResults("SELECT * FROM `{$this->table}` WHERE `panel` = ? AND `estado` = ? AND `fecha` <= ? ORDER BY `fecha` ASC, `id` ASC LIMIT " . self::BATCH, [$this->panel, self::PENDING, $now - self::DELAY]) as $row) {
      $id = (int) $row['id'];
      // Se toma antes de enviar: si el proceso se corta a mitad, no se envía dos veces.
      if ($this->db->update($this->table, ['estado' => self::SENDING], ['id' => $id, 'estado' => self::PENDING]) !== 1) {
        continue;
      }
      $ok = false;
      if ($now - (int) $row['fecha'] < self::VALID_SECONDS && $settings->asksAt((string) $row['momento']) && $settings->includes((string) $row['id_empleado']) && ($settings->isTrial() || !$this->recentlyAsked($row, $now))) {
        try {
          $ok = $send($row, SurveyAccess::reference($id, $now + self::VALID_SECONDS));
        } catch (\Throwable $exception) {
          error_log('[encuesta:envio] Encuesta ' . $id . ': ' . $exception->getMessage());
        }
      }
      $this->db->update($this->table, $ok ? ['estado' => self::SENT, 'enviada_en' => $now, 'vence' => $now + self::VALID_SECONDS] : ['estado' => self::SKIPPED], ['id' => $id]);
      $sent += $ok ? 1 : 0;
    }
    return $sent;
  }

  /** A la misma persona, o a la misma parte de un registro, una sola encuesta cada 7 días. @param array<string,mixed> $row */
  private function recentlyAsked(array $row, int $now): bool
  {
    return $this->db->getVar(
      "SELECT 1 FROM `{$this->table}` WHERE `id` <> ? AND `estado` IN (?, ?) AND `enviada_en` >= ? AND ((`persona` <> '' AND `persona` = ?) OR (`panel` = ? AND `id_registro` = ? AND `audiencia` = ?)) LIMIT 1",
      [(int) $row['id'], self::SENT, self::ANSWERED, $now - self::VALID_SECONDS, (string) $row['persona'], $this->panel, (int) $row['id_registro'], (string) $row['audiencia']]
    ) !== null;
  }

  /** @return array<string,mixed>|null La encuesta si el enlace sirve y sigue sin responder. */
  public function open(int $id, int $now): ?array
  {
    $row = $this->find($id);
    return $row !== null && $row['estado'] === self::SENT && (int) $row['vence'] > $now ? $row : null;
  }

  public function isAnswered(int $id): bool
  {
    return ($this->find($id)['estado'] ?? '') === self::ANSWERED;
  }

  /** @return array<string,mixed>|null */
  private function find(int $id): ?array
  {
    $this->ensureTable();
    return $id > 0 ? $this->db->getRow("SELECT * FROM `{$this->table}` WHERE `id` = ? AND `panel` = ? LIMIT 1", [$id, $this->panel]) : null;
  }

  /** @param array<string,mixed> $row @return array<string,array{0:string,1:array<int|string,string>}> */
  public static function questionsOf(array $row): array
  {
    $extra = $row['preguntas'] ?? [];
    return SurveyCatalog::questions((string) $row['momento'], (int) $row['id'], array_values(array_filter(is_array($extra) ? $extra : self::decode($extra), 'is_string')));
  }

  /**
   * Guarda la respuesta (una sola vez, no se edita), la compara con lo que se registró y dice si hay que revisarla.
   * @param array<string,mixed> $input
   * @return array<string,mixed>|null La encuesta con `revisar`; null si el enlace ya no sirve.
   * @throws \InvalidArgumentException Con la pregunta que falta.
   */
  public function answer(int $id, array $input, int $now): ?array
  {
    $row = $this->open($id, $now);
    if ($row === null) {
      return null;
    }
    $answers = [];
    foreach (self::questionsOf($row) as $key => [$question, $options]) {
      $value = $input[$key] ?? null;
      if (!is_string($value) || !isset($options[$value])) {
        throw new \InvalidArgumentException('Falta responder: ' . $question);
      }
      $answers[$key] = $value;
    }
    $comment = is_string($input['comentario'] ?? null) ? mb_substr(trim(strip_tags($input['comentario'])), 0, self::MAX_COMMENT) : '';
    $internal = self::decode($row['interno']);
    $contrast = [];
    foreach (['resultado', 'motivo', 'pausa'] as $key) {
      if (!isset($answers[$key])) continue;
      $ours = (string) ($internal[$key] ?? 'desconocido');
      $contrast[$key] = in_array($answers[$key], ['desconocido', 'na'], true) || in_array($ours, ['desconocido', ''], true) ? 'sin_base' : ($answers[$key] === $ours ? 'coincide' : 'difiere');
    }
    // Las preguntas propias de Configuración no cuentan: un «No» ahí no siempre es una queja.
    $fixed = array_filter($answers, static fn(string $key): bool => !str_starts_with($key, 'x'), ARRAY_FILTER_USE_KEY);
    $review = in_array('difiere', $contrast, true) || (int) $answers['nota'] <= 2 || in_array('no', $fixed, true) || ($answers['influencia'] ?? '') === 'negativa' || ($answers['motivo'] ?? '') === 'servicio'
      || ($row['momento'] === 'cierre' && ($answers['resultado'] ?? '') === 'busca') || (int) ($internal['alertas'] ?? 0) > 0;
    $saved = $this->db->update($this->table, [
      'estado' => self::ANSWERED, 'nota' => (int) $answers['nota'], 'respuesta' => json_encode($answers, JSON_THROW_ON_ERROR), 'comentario' => $comment, 'contraste' => json_encode($contrast, JSON_THROW_ON_ERROR),
      'revisar' => $review ? 1 : 0, 'respondida_en' => $now,
    ], ['id' => $id, 'estado' => self::SENT]) === 1;
    return $saved ? array_merge($row, ['revisar' => $review]) : null;
  }

  /**
   * Encuestas de este panel para quien las revisa. Quien atendió nunca ve la respuesta, aunque tenga el permiso, salvo
   * durante la prueba, en que la misma persona hace los dos papeles.
   * @param array<string,mixed> $input
   * @return array{rows:list<array<string,mixed>>,counts:array<string,int>,employees:array<int|string,string>,filters:array{estado:string,empleado:string},prueba:bool}
   */
  public function listing(array $input, string $me, int $now): array
  {
    $this->ensureTable();
    $trial = $this->settings()->isTrial();
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? mb_substr(trim((string) $input[$key]), 0, 40) : '';
    $filters = ['estado' => in_array($text('ca_estado'), ['respondidas', 'sin_respuesta', 'todas'], true) ? $text('ca_estado') : 'por_revisar', 'empleado' => $text('ca_empleado')];
    $counts = ['por_revisar' => 0, 'respondidas' => 0, 'sin_respuesta' => 0, 'todas' => 0];
    if ($me === '') {
      return ['rows' => [], 'counts' => $counts, 'employees' => [], 'filters' => $filters, 'prueba' => $trial];
    }
    $rows = $this->db->getResults(
      "SELECT s.*, t.`solicitante` FROM `{$this->table}` s LEFT JOIN `" . $this->db->table('jet_cct_tickets') . '` t ON t.`_ID` = s.`id_registro`'
      . ' WHERE s.`panel` = ? AND s.`estado` IN (?, ?) ORDER BY COALESCE(NULLIF(s.`respondida_en`, 0), s.`enviada_en`) DESC, s.`id` DESC LIMIT 1000',
      [$this->panel, self::SENT, self::ANSWERED]
    );
    $names = $this->employeeNames();
    $employees = [];
    $out = [];
    foreach ($rows as $row) {
      $owner = trim((string) $row['id_empleado']);
      if ($owner === $me && !$trial) continue;
      $row['funcionario'] = $names[$owner] ?? '';
      if ($owner !== '') $employees[$owner] = $row['funcionario'] ?: 'Funcionario ' . $owner;
      if ($filters['empleado'] !== '' && $owner !== $filters['empleado']) continue;
      foreach (['interno', 'respuesta', 'contraste', 'preguntas'] as $key) $row[$key] = self::decode($row[$key]);
      $row['vencida'] = $row['estado'] === self::SENT && (int) $row['vence'] <= $now;
      $answered = $row['estado'] === self::ANSWERED;
      $is = ['por_revisar' => $answered && (int) $row['revisar'] === 1 && (string) $row['conclusion'] === '', 'respondidas' => $answered, 'sin_respuesta' => !$answered, 'todas' => true];
      foreach ($is as $key => $yes) $counts[$key] += $yes ? 1 : 0;
      if ($is[$filters['estado']]) $out[] = $row;
    }
    asort($employees);
    return ['rows' => array_slice($out, 0, 200), 'counts' => $counts, 'employees' => $employees, 'filters' => $filters, 'prueba' => $trial];
  }

  /**
   * Nota de cada funcionario con lo que respondieron en los dos paneles. Con menos respuestas que el mínimo solo se dice
   * cuántas lleva: una sola queja no califica a nadie.
   * @return array{dias:int,panel:string,minimo:int,general:array<string,mixed>,funcionarios:list<array<string,mixed>>,audiencias:list<array<string,mixed>>}
   */
  public function scores(int $days, string $panel, int $now): array
  {
    $this->ensureTable();
    $days = isset(self::PERIODS[$days]) ? $days : 90;
    $panel = isset(SurveyCatalog::PANELS[$panel]) ? $panel : '';
    $minimum = $this->settings()->minimum();
    $rows = $this->db->getResults(
      "SELECT `panel`, `audiencia`, `id_empleado`, `estado`, `nota`, `respuesta` FROM `{$this->table}` WHERE `estado` IN (?, ?) AND `enviada_en` >= ?" . ($panel !== '' ? ' AND `panel` = ?' : ''),
      array_merge([self::SENT, self::ANSWERED, $now - $days * 86400], $panel !== '' ? [$panel] : [])
    );
    $all = self::add(null, []);
    $people = $kinds = [];
    foreach ($rows as $row) {
      $person = trim((string) $row['id_empleado']);
      $kind = (string) $row['audiencia'];
      $all = self::add($all, $row);
      $people[$person] = self::add($people[$person] ?? null, $row);
      $kinds[$kind] = self::add($kinds[$kind] ?? null, $row);
    }
    $names = $this->employeeNames();
    $list = [];
    foreach ($people as $id => $sum) {
      $id = (string) $id;
      $list[] = ['id' => $id, 'nombre' => ($names[$id] ?? '') ?: ($id === '' ? 'Sin asignar' : 'Funcionario ' . $id)] + self::summary($sum, $minimum);
    }
    usort($list, static fn(array $a, array $b): int => [$b['nota'] ?? 0, $b['respondidas'], $a['nombre']] <=> [$a['nota'] ?? 0, $a['respondidas'], $b['nombre']]);
    $audiences = [];
    foreach (SurveyCatalog::AUDIENCES as $key => $label) {
      if (isset($kinds[$key])) $audiences[] = ['nombre' => $label] + self::summary($kinds[$key], $minimum);
    }
    return ['dias' => $days, 'panel' => $panel, 'minimo' => $minimum, 'general' => self::summary($all, 1), 'funcionarios' => $list, 'audiencias' => $audiences];
  }

  /**
   * Mi calificación: lo que ve cada funcionario de sí mismo. Solo totales y promedios, con el mismo mínimo de respuestas:
   * nunca quién respondió, por cuál caso ni los comentarios.
   * @return array{activa:bool,minimo:int,periodos:list<array<string,mixed>>}
   */
  public function own(string $employee, int $now): array
  {
    $minimum = $this->settings()->minimum();
    if (!SurveySettings::rates($this->db, $employee)) {
      return ['activa' => false, 'minimo' => $minimum, 'periodos' => []];
    }
    $this->ensureTable();
    $rows = $this->db->getResults("SELECT `panel`, `estado`, `nota`, `respuesta`, `enviada_en` FROM `{$this->table}` WHERE `id_empleado` = ? AND `estado` IN (?, ?) AND `enviada_en` >= ?", [trim($employee), self::SENT, self::ANSWERED, $now - 365 * 86400]);
    $periods = [];
    foreach (self::PERIODS as $days => $label) {
      $sum = self::add(null, []);
      foreach ($rows as $row) {
        if ((int) $row['enviada_en'] >= $now - $days * 86400) $sum = self::add($sum, $row);
      }
      $periods[] = ['nombre' => $label] + self::summary($sum, $minimum);
    }
    return ['activa' => true, 'minimo' => $minimum, 'periodos' => $periods];
  }

  /**
   * @param array<string,mixed>|null $sum
   * @param array<string,mixed> $row Vacío para empezar en cero.
   * @return array<string,mixed>
   */
  private static function add(?array $sum, array $row): array
  {
    $sum ??= ['enviadas' => 0, 'respondidas' => 0, 'suma' => 0, 'respuesta' => 0, 'respuesta_de' => 0, 'resuelto' => 0, 'resuelto_de' => 0, 'paneles' => []];
    if ($row === []) return $sum;
    $sum['enviadas']++;
    $sum['paneles'][(string) $row['panel']] = SurveyCatalog::PANELS[(string) $row['panel']] ?? '';
    if ($row['estado'] !== self::ANSWERED) return $sum;
    $answers = self::decode($row['respuesta']);
    $sum['respondidas']++;
    $sum['suma'] += (int) $row['nota'];
    foreach (['respuesta', 'resuelto'] as $key) {
      $value = $answers[$key] ?? 'na';
      if ($value === 'na') continue;
      $sum[$key . '_de']++;
      if ($value === 'si') $sum[$key]++;
    }
    return $sum;
  }

  /** @param array<string,mixed> $sum @return array<string,mixed> */
  private static function summary(array $sum, int $minimum): array
  {
    $enough = $sum['respondidas'] >= max(1, $minimum);
    $share = static fn(string $key): ?int => $enough && $sum[$key . '_de'] > 0 ? (int) round($sum[$key] * 100 / $sum[$key . '_de']) : null;
    return [
      'enviadas' => $sum['enviadas'], 'respondidas' => $sum['respondidas'], 'participacion' => $sum['enviadas'] > 0 ? (int) round($sum['respondidas'] * 100 / $sum['enviadas']) : 0,
      'nota' => $enough ? round($sum['suma'] / $sum['respondidas'], 1) : null, 'a_tiempo' => $share('respuesta'), 'resuelto' => $share('resuelto'), 'paneles' => array_values($sum['paneles']),
    ];
  }

  /** Conclusión de quien revisa: una sola vez y nunca quien atendió (salvo durante la prueba). */
  public function review(int $id, string $finding, string $note, string $reviewer, int $now): void
  {
    if (!isset(SurveyCatalog::FINDINGS[$finding])) {
      throw new \InvalidArgumentException('Elige la conclusión.');
    }
    $note = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($note))), 0, 600);
    if (mb_strlen($note) < 5) {
      throw new \InvalidArgumentException('Escribe qué encontraste y qué se va a hacer.');
    }
    $row = $this->find($id);
    if ($row === null || $row['estado'] !== self::ANSWERED || (string) $row['conclusion'] !== '') {
      throw new \InvalidArgumentException('Esta encuesta ya fue revisada o no tiene respuesta. Actualiza la página.');
    }
    if ($reviewer === '' || (!$this->settings()->isTrial() && $reviewer === trim((string) $row['id_empleado']))) {
      throw new \InvalidArgumentException('La revisión la hace otra persona, no quien atendió.');
    }
    $this->db->update($this->table, ['conclusion' => $finding, 'conclusion_nota' => $note, 'conclusion_por' => $reviewer, 'conclusion_en' => $now], ['id' => $id]);
  }

  /** Huella de la persona: los últimos 10 dígitos del celular o, sin él, su correo. */
  public static function person(string $email, string $phone): string
  {
    $digits = (string) preg_replace('/\D+/', '', $phone);
    $key = strlen($digits) >= 10 ? substr($digits, -10) : mb_strtolower(trim($email));
    return $key === '' ? '' : substr(hash('sha256', 'scm-survey-person|' . $key), 0, 32);
  }

  /** @return array<int|string,string> */
  private function employeeNames(): array
  {
    $names = [];
    foreach ($this->db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $this->db->table('jet_cct_funcionarios') . '`') as $person) {
      $names[trim((string) $person['id_empleado'])] = trim((string) $person['nombre']);
    }
    return $names;
  }

  /** @return array<int|string,mixed> */
  private static function decode(mixed $json): array
  {
    $value = json_decode((string) $json, true);
    return is_array($value) ? $value : [];
  }

  public function ensureTable(): void
  {
    if ($this->ready) {
      return;
    }
    if ($this->db->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql') {
      $this->db->pdo()->exec(
        "CREATE TABLE IF NOT EXISTS `{$this->table}` (
          `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
          `panel` VARCHAR(15) NOT NULL,
          `momento` VARCHAR(20) NOT NULL,
          `id_registro` BIGINT UNSIGNED NOT NULL,
          `numero` VARCHAR(40) NOT NULL DEFAULT '',
          `audiencia` VARCHAR(15) NOT NULL,
          `persona` CHAR(32) NOT NULL DEFAULT '',
          `id_empleado` VARCHAR(40) NOT NULL DEFAULT '',
          `fecha` BIGINT NOT NULL,
          `estado` VARCHAR(15) NOT NULL,
          `interno` TEXT NOT NULL,
          `preguntas` TEXT NOT NULL,
          `enviada_en` BIGINT NOT NULL DEFAULT 0,
          `vence` BIGINT NOT NULL DEFAULT 0,
          `respondida_en` BIGINT NOT NULL DEFAULT 0,
          `nota` TINYINT UNSIGNED NOT NULL DEFAULT 0,
          `respuesta` TEXT NULL,
          `comentario` VARCHAR(600) NOT NULL DEFAULT '',
          `contraste` TEXT NULL,
          `revisar` TINYINT(1) NOT NULL DEFAULT 0,
          `conclusion` VARCHAR(15) NOT NULL DEFAULT '',
          `conclusion_nota` VARCHAR(600) NOT NULL DEFAULT '',
          `conclusion_por` VARCHAR(40) NOT NULL DEFAULT '',
          `conclusion_en` BIGINT NOT NULL DEFAULT 0,
          PRIMARY KEY (`id`),
          KEY `panel_estado` (`panel`, `estado`, `fecha`),
          KEY `registro` (`panel`, `momento`, `id_registro`),
          KEY `persona` (`persona`, `enviada_en`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci"
      );
    }
    $this->ready = true;
  }
}
