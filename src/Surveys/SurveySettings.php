<?php

declare(strict_types=1);

namespace SCM\Surveys;

use SCM\Core\Database;

/**
 * Configuración › Encuestas de atención de cada panel, en su fila `encuestas_atencion_{panel}` de wp_jet_cct_confi_sistema:
 * si está apagada, en prueba con un funcionario o activa para todos, en qué momentos pregunta, las preguntas propias y
 * cuántas respuestas hacen falta para mostrar la nota de una persona. Igual en los dos paneles.
 *
 * Nace en prueba. Cambiar de estado vuelve a empezar la cuenta (`desde`): lo que se cerró antes no se encuesta.
 */
final class SurveySettings
{
  public const OFF = 'apagada';
  public const TRIAL = 'prueba';
  public const ACTIVE = 'activa';
  public const MODES = [self::OFF => 'Apagada', self::TRIAL => 'En prueba', self::ACTIVE => 'Activa para todos'];
  public const DEFAULT_TRIAL_EMPLOYEE = '1';
  public const DEFAULT_MINIMUM = 10;
  private const SETTING = 'encuestas_atencion_';

  /** @param array{modo:string,prueba:string,desde:int,minimo:int,momentos:array<string,array{activo:bool,preguntas:list<string>}>} $values */
  private function __construct(private string $panel, private array $values) {}

  public static function load(Database $db, string $panel): self
  {
    $raw = $db->getVar('SELECT `valor` FROM `' . $db->table('jet_cct_confi_sistema') . '` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1', [self::SETTING . $panel]);
    $saved = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $saved = is_array($saved) ? $saved : [];
    $moments = [];
    foreach (SurveyCatalog::MOMENTS as $key => [$owner]) {
      if ($owner !== $panel) continue;
      $own = is_array($saved['momentos'][$key] ?? null) ? $saved['momentos'][$key] : [];
      // Un momento nuevo no se enciende solo en un panel que ya estaba configurado.
      $moments[$key] = ['activo' => (bool) ($own['activo'] ?? !isset($saved['momentos'])), 'preguntas' => self::texts($own['preguntas'] ?? [])];
    }
    $trial = trim((string) ($saved['prueba'] ?? ''));
    return new self($panel, [
      'modo' => isset(self::MODES[$saved['modo'] ?? '']) ? (string) $saved['modo'] : self::TRIAL,
      'prueba' => $trial !== '' ? $trial : self::DEFAULT_TRIAL_EMPLOYEE,
      'desde' => (int) ($saved['desde'] ?? 0),
      'minimo' => max(1, (int) ($saved['minimo'] ?? self::DEFAULT_MINIMUM)),
      'momentos' => $moments,
    ]);
  }

  public function mode(): string
  {
    return $this->values['modo'];
  }

  public function isTrial(): bool
  {
    return $this->values['modo'] === self::TRIAL;
  }

  /** Con quién se prueba; '' si no está en prueba. */
  public function trialEmployee(): string
  {
    return $this->isTrial() ? $this->values['prueba'] : '';
  }

  /** Si se encuesta por lo que atiende esa persona. */
  public function includes(string $employee): bool
  {
    return match ($this->values['modo']) {
      self::ACTIVE => true,
      self::TRIAL => trim($employee) === $this->values['prueba'],
      default => false,
    };
  }

  /** Si a esa persona la están calificando en alguno de los dos paneles (para mostrarle Mi calificación). */
  public static function rates(Database $db, string $employee): bool
  {
    if (trim($employee) === '') return false;
    foreach (array_keys(SurveyCatalog::PANELS) as $panel) {
      if (self::load($db, $panel)->includes($employee)) return true;
    }
    return false;
  }

  public function asksAt(string $moment): bool
  {
    return $this->values['modo'] !== self::OFF && ($this->values['momentos'][$moment]['activo'] ?? false);
  }

  /** @return list<string> */
  public function extraQuestions(string $moment): array
  {
    return $this->values['momentos'][$moment]['preguntas'] ?? [];
  }

  public function minimum(): int
  {
    return $this->values['minimo'];
  }

  public function since(): int
  {
    return $this->values['desde'];
  }

  /** La primera corrida fija desde cuándo se encuesta. */
  public function started(Database $db, int $now): self
  {
    if ($this->values['desde'] > 0) {
      return $this;
    }
    self::store($db, $this->panel, array_merge($this->values, ['desde' => $now]), '');
    return self::load($db, $this->panel);
  }

  /** @return array<string,mixed> Lo que pinta la pantalla de Configuración. */
  public function view(Database $db): array
  {
    $people = [];
    foreach ($db->getResults('SELECT `id_empleado`, `nombre` FROM `' . $db->table('jet_cct_funcionarios') . "` WHERE `activo` = 'Si' ORDER BY `nombre`") as $row) {
      if (trim((string) $row['id_empleado']) !== '') $people[] = ['id' => trim((string) $row['id_empleado']), 'nombre' => trim((string) $row['nombre'])];
    }
    $moments = [];
    foreach ($this->values['momentos'] as $key => $moment) {
      $moments[] = ['clave' => $key, 'nombre' => SurveyCatalog::MOMENTS[$key][1], 'ayuda' => SurveyCatalog::MOMENTS[$key][2], 'activo' => $moment['activo'], 'preguntas' => $moment['preguntas']];
    }
    return ['modo' => $this->values['modo'], 'modos' => self::MODES, 'prueba' => $this->values['prueba'], 'minimo' => $this->values['minimo'], 'momentos' => $moments, 'funcionarios' => $people, 'max_preguntas' => SurveyCatalog::MAX_EXTRA];
  }

  /**
   * @param array<string,mixed> $input modo, prueba, minimo y momentos (clave => activo, preguntas)
   * @throws \InvalidArgumentException Con lo que falta o está mal.
   */
  public static function save(Database $db, string $panel, array $input, string $employee, int $now): self
  {
    $current = self::load($db, $panel);
    $mode = is_string($input['modo'] ?? null) ? $input['modo'] : '';
    if (!isset(self::MODES[$mode])) {
      throw new \InvalidArgumentException('Elige si la encuesta está apagada, en prueba o activa.');
    }
    $trial = is_scalar($input['prueba'] ?? null) ? trim((string) $input['prueba']) : '';
    if ($mode === self::TRIAL && ($trial === '' || $db->getVar('SELECT 1 FROM `' . $db->table('jet_cct_funcionarios') . "` WHERE TRIM(`id_empleado`) = ? AND `activo` = 'Si' LIMIT 1", [$trial]) === null)) {
      throw new \InvalidArgumentException('Elige el funcionario con el que se prueba.');
    }
    $minimum = is_scalar($input['minimo'] ?? null) ? (int) $input['minimo'] : 0;
    if ($minimum < 1 || $minimum > 200) {
      throw new \InvalidArgumentException('El mínimo de respuestas va de 1 a 200.');
    }
    $moments = [];
    foreach (array_keys($current->values['momentos']) as $key) {
      $sent = is_array($input['momentos'][$key] ?? null) ? $input['momentos'][$key] : [];
      $moments[$key] = ['activo' => filter_var($sent['activo'] ?? false, FILTER_VALIDATE_BOOLEAN), 'preguntas' => self::texts($sent['preguntas'] ?? [])];
    }
    if ($mode !== self::OFF && !in_array(true, array_column($moments, 'activo'), true)) {
      throw new \InvalidArgumentException('Marca al menos un momento para preguntar, o deja la encuesta apagada.');
    }
    $trial = $trial !== '' ? $trial : $current->values['prueba'];
    $changed = $mode !== $current->values['modo'] || ($mode === self::TRIAL && $trial !== $current->values['prueba']);
    self::store($db, $panel, ['modo' => $mode, 'prueba' => $trial, 'desde' => $changed || $current->since() === 0 ? $now : $current->since(), 'minimo' => $minimum, 'momentos' => $moments], $employee);
    return self::load($db, $panel);
  }

  /** @return list<string> */
  private static function texts(mixed $raw): array
  {
    $out = [];
    foreach (is_array($raw) ? $raw : [] as $text) {
      $text = is_scalar($text) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $text))), 0, 140) : '';
      if ($text !== '' && !in_array($text, $out, true)) $out[] = $text;
    }
    return array_slice($out, 0, SurveyCatalog::MAX_EXTRA);
  }

  /** @param array<string,mixed> $values */
  private static function store(Database $db, string $panel, array $values, string $employee): void
  {
    $table = $db->table('jet_cct_confi_sistema');
    $name = self::SETTING . $panel;
    $now = date('Y-m-d H:i:s');
    $data = ['valor' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'cct_modified' => $now] + (ctype_digit($employee) ? ['cct_author_id' => $employee] : []);
    $id = (int) $db->getVar("SELECT `_ID` FROM `{$table}` WHERE `funcion` = ? ORDER BY `_ID` DESC LIMIT 1", [$name]);
    if ($id > 0) {
      $db->update($table, $data, ['_ID' => $id]);
      return;
    }
    $db->insert($table, $data + ['funcion' => $name, 'cct_status' => 'publish', 'cct_created' => $now]);
  }
}
