<?php

declare(strict_types=1);

namespace SCM\Support;

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Modules\Calendar\CalendarStore;
use SCM\Modules\Contracts\ContractReceiptSettings;

/**
 * Configuración › Avisos y responsables › Copiar ajustes: pasa a un funcionario lo que otro tiene asignado por persona
 * (Notificaciones internas, Guardian, avisos del calendario y responsables del recibo automático).
 * «Copiar» agrega al destino sin quitar al origen; «Reemplazar» pone al destino en el lugar del origen.
 * No toca el cargo ni sus permisos, y no traslada casos (eso es Gestor organizacional › Traslados).
 * Ver docs/copiar-ajustes-funcionario.md.
 */
final class EmployeeSettingsTransfer
{
  public const COPY = 'copiar';
  public const REPLACE = 'reemplazar';
  public const HISTORY_KEY = 'employee_settings_transfer_history';
  private const HISTORY_LIMIT = 100;

  // Mismas claves de PublicTicketsService (Guardian), guardadas en la configuración del panel.
  private const GUARDIAN_NOTIFY = 'scm_public_pqrs_notif_responsable';
  private const GUARDIAN_THEMES = 'scm_public_pqrs_corresponsables';
  private const ACTORS = ['default' => 'General', 'propietario' => 'Propietario', 'arrendatario' => 'Arrendatario', 'copropiedad' => 'Copropiedad', 'cliente' => 'Cliente'];
  private const RECEIPT = ['employee_id' => 'Funcionario responsable', 'coordinator_id' => 'Coordinador'];

  /**
   * @param array<string,array{label:string,items:array<string,array{label:string}>}> $catalog eventos de Notificaciones internas
   * @param bool $calendar el cargo de la sesión puede configurar las categorías del calendario
   */
  public function __construct(private Database $db, private Settings $settings, private array $catalog, private bool $calendar)
  {
  }

  /**
   * Funcionarios con cuántos ajustes tiene cada uno. Los inactivos solo salen si aún tienen alguno (para reemplazarlos).
   * @return list<array{id:string,nombre:string,cargo:string,activo:bool,ajustes:int}>
   */
  public function people(): array
  {
    $state = $this->state();
    $people = [];
    foreach ($this->employees() as $person) {
      $total = count($this->assigned($state, $person));
      if (!$person['activo'] && $total === 0) continue;
      $people[] = ['id' => $person['id'], 'nombre' => $person['nombre'], 'cargo' => $person['cargo'], 'activo' => $person['activo'], 'ajustes' => $total];
    }
    return $people;
  }

  /**
   * Qué pasaría con cada ajuste del origen.
   * @return array{origen:array<string,mixed>,destino:array<string,mixed>,modo:string,items:list<array{clave:string,seccion:string,nombre:string,estado:string,nota:string}>,advertencias:list<string>}
   */
  public function preview(string $from, string $to, string $mode): array
  {
    return $this->plan($this->state(), $from, $to, $mode);
  }

  /**
   * Aplica solo los ajustes elegidos que siguen disponibles al momento de guardar.
   * @param array<int,mixed> $keys
   * @param array{id:string,nombre:string} $actor
   * @return array{message:string,aplicados:int}
   */
  public function apply(string $from, string $to, string $mode, array $keys, array $actor, int $now): array
  {
    $keys = array_fill_keys(array_map('strval', array_filter($keys, 'is_scalar')), true);
    if ($keys === []) throw new \InvalidArgumentException('Marca al menos un ajuste.');

    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      // Bloquea la configuración antes de leerla: otro guardado simultáneo espera y no se pierde.
      $lock = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
      $this->db->getRow('SELECT `_ID` FROM `' . $this->db->table('jet_cct_confi_sistema') . '` WHERE `funcion` = ? LIMIT 1' . $lock, [Settings::FUNCTION_KEY]);
      $this->settings->refresh();
      $state = $this->state($lock);
      $plan = $this->plan($state, $from, $to, $mode);
      $items = array_values(array_filter($plan['items'], static fn(array $item): bool => $item['estado'] === 'disponible' && isset($keys[$item['clave']])));
      if ($items === []) throw new \InvalidArgumentException('Los ajustes elegidos ya cambiaron. Vuelve a revisar la lista.');

      $replace = $mode === self::REPLACE;
      $source = $plan['origen'];
      $target = $plan['destino'];
      $changed = [];
      foreach ($items as $item) {
        [$section, $key] = explode(':', $item['clave'], 2);
        $changed[$section] = true;
        if ($section === 'aviso') {
          $state['avisos'][$key] = self::swap($state['avisos'][$key], $source['id'], $target['id'], $replace);
        } elseif ($section === 'guardian') {
          $state['guardian'] = self::swap($state['guardian'], $source['empleado'], $target['empleado'], $replace);
        } elseif ($section === 'tema') {
          [$actorKey, $theme] = explode('|', $key, 2);
          if (array_is_list($state['temas'][$theme])) {
            $state['temas'][$theme] = self::swap($state['temas'][$theme], $source['empleado'], $target['empleado'], $replace);
          } else {
            $state['temas'][$theme][$actorKey] = self::swap((array) $state['temas'][$theme][$actorKey], $source['empleado'], $target['empleado'], $replace);
          }
        } elseif ($section === 'calendario') {
          $ids = self::swap($state['calendario'][$key]['ids'], $source['empleado'], $target['empleado'], $replace);
          $this->db->update(CalendarStore::CATEGORIES, ['roles_notificar' => implode(',', $ids)], ['id' => (int) $key]);
        } elseif ($section === 'recibo') {
          $state['recibo'][$key] = $target['empleado'];
        }
      }

      $author = (int) $actor['id'];
      // Con los eventos nuevos ya escritos: si no, uno sin guardar seguiría heredando del que acaba de cambiar.
      if (isset($changed['aviso'])) {
        ksort($state['avisos']);
        $this->settings->set(InternalNotificationRecipients::SETTINGS_KEY, array_map(static fn(array $ids): array => array_map('strval', $ids), $state['avisos']), $author);
      }
      if (isset($changed['guardian'])) $this->settings->set(self::GUARDIAN_NOTIFY, $state['guardian'], $author);
      if (isset($changed['tema'])) $this->settings->set(self::GUARDIAN_THEMES, $state['temas'], $author);
      if (isset($changed['recibo'])) $this->settings->set(ContractReceiptSettings::KEY, $state['recibo'], $author);

      $history = $this->settings->get(self::HISTORY_KEY, []);
      $history = is_array($history) ? array_values($history) : [];
      $history[] = [
        'fecha' => $now, 'modo' => $mode, 'por' => $actor['nombre'], 'por_id' => $actor['id'],
        'origen' => $source['nombre'], 'origen_id' => $source['empleado'], 'destino' => $target['nombre'], 'destino_id' => $target['empleado'],
        'ajustes' => array_map(static fn(array $item): string => $item['seccion'] . ': ' . $item['nombre'], $items),
      ];
      $this->settings->set(self::HISTORY_KEY, array_slice($history, -self::HISTORY_LIMIT), $author);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      $this->settings->refresh();
      throw $error;
    }
    $this->settings->refresh();

    $total = count($items);
    $count = $total === 1 ? '1 ajuste' : $total . ' ajustes';
    return ['aplicados' => $total, 'message' => $replace
      ? $target['nombre'] . ' reemplazó a ' . $source['nombre'] . ' en ' . $count . '.'
      : ($total === 1 ? 'Se copió ' : 'Se copiaron ') . $count . ' de ' . $source['nombre'] . ' a ' . $target['nombre'] . '.'];
  }

  /** @return list<array<string,mixed>> últimos movimientos, el más reciente primero */
  public function history(int $limit = 10): array
  {
    $history = $this->settings->get(self::HISTORY_KEY, []);
    return array_slice(array_reverse(array_values(array_filter(is_array($history) ? $history : [], 'is_array'))), 0, $limit);
  }

  /** @param array<string,mixed> $state @return array<string,mixed> */
  private function plan(array $state, string $from, string $to, string $mode): array
  {
    if (!in_array($mode, [self::COPY, self::REPLACE], true)) throw new \InvalidArgumentException('Elige si quieres copiar o reemplazar.');
    $people = $this->employees();
    $source = $people[$from] ?? null;
    $target = $people[$to] ?? null;
    if ($source === null || $target === null) throw new \InvalidArgumentException('Elige los dos funcionarios.');
    if ($source['empleado'] === $target['empleado']) throw new \InvalidArgumentException('Elige dos funcionarios distintos.');
    if (!$target['activo']) throw new \InvalidArgumentException('Quien recibe los ajustes debe ser un funcionario activo.');

    $replace = $mode === self::REPLACE;
    $operative = $this->operativeIds();
    $items = [];
    foreach ($this->assigned($state, $source) as $item) {
      [$section, $key] = explode(':', $item['clave'], 2);
      $status = 'disponible';
      $note = '';
      $has = in_array($section === 'aviso' ? $target['id'] : $target['empleado'], $item['ids'], true);
      if ($section === 'aviso' && !in_array($key, InternalNotificationRecipients::ALL_ACTIVE_ACTIONS, true) && !isset($operative[$target['id']])) {
        $status = 'no_aplica';
        $note = 'El cargo de ' . $target['nombre'] . ' no está marcado como Funcionario operativo.';
      } elseif ($section === 'recibo' && !$replace) {
        $status = 'no_aplica';
        $note = 'Solo admite una persona: usa Reemplazar.';
      } elseif ($has && !$replace) {
        $status = 'ya';
        $note = 'Ya lo tiene.';
      } elseif ($has) {
        $note = 'Ya lo tiene; solo se retira a ' . $source['nombre'] . '.';
      }
      $items[] = ['clave' => $item['clave'], 'seccion' => $item['seccion'], 'nombre' => $item['nombre'], 'estado' => $status, 'nota' => $note];
    }

    $warnings = [];
    if ($source['cargo_id'] !== $target['cargo_id']) {
      $warnings[] = 'Tienen cargos distintos: las pestañas, acciones y popups dependen del cargo y no se copian.';
    }
    if ($target['correo'] === '') $warnings[] = $target['nombre'] . ' no tiene correo registrado: no recibirá los avisos por correo.';
    if ($target['celular'] === '') $warnings[] = $target['nombre'] . ' no tiene celular registrado: no recibirá los avisos por WhatsApp.';
    return ['origen' => $source, 'destino' => $target, 'modo' => $mode, 'items' => $items, 'advertencias' => $warnings];
  }

  /**
   * Ajustes que tiene un funcionario. Notificaciones internas guarda el _ID; lo demás, el id_empleado.
   * @param array<string,mixed> $state @param array<string,mixed> $person
   * @return list<array{clave:string,seccion:string,nombre:string,ids:list<string>}>
   */
  private function assigned(array $state, array $person): array
  {
    $items = [];
    $add = static function (string $key, string $section, string $name, array $ids, string $id) use (&$items): void {
      if (in_array($id, $ids, true)) $items[] = ['clave' => $key, 'seccion' => $section, 'nombre' => $name, 'ids' => $ids];
    };
    foreach ($this->catalog as $group) {
      foreach ($group['items'] as $action => $item) {
        $add('aviso:' . $action, 'Notificaciones internas', $group['label'] . ' · ' . $item['label'], $state['avisos'][$action] ?? [], $person['id']);
      }
    }
    $add('guardian:nuevas', 'Guardian', 'Aviso de cada solicitud nueva', $state['guardian'], $person['empleado']);
    foreach ($state['temas'] as $theme => $value) {
      foreach (array_is_list($value) ? ['default' => $value] : $value as $actor => $ids) {
        if (!isset(self::ACTORS[$actor])) continue;
        $add('tema:' . $actor . '|' . $theme, 'Guardian', 'Corresponsable · ' . $theme . ' · ' . self::ACTORS[$actor], self::ids($ids), $person['empleado']);
      }
    }
    foreach ($state['calendario'] as $id => $category) {
      $add('calendario:' . $id, 'Calendario (compartido con el panel comercial)', $category['nombre'], $category['ids'], $person['empleado']);
    }
    foreach (self::RECEIPT as $field => $label) {
      $add('recibo:' . $field, 'Recibo automático de inmuebles', $label, self::ids([$state['recibo'][$field] ?? '']), $person['empleado']);
    }
    return $items;
  }

  /** @return array{avisos:array<string,list<string>>,guardian:list<string>,temas:array<string,array<mixed>>,calendario:array<string,array{nombre:string,ids:list<string>}>,recibo:array<string,mixed>} */
  private function state(string $lock = ''): array
  {
    $raw = $this->settings->get(InternalNotificationRecipients::SETTINGS_KEY, []);
    $notifications = array_map(self::ids(...), InternalNotificationRecipients::withLegacyFallbacks(is_array($raw) ? $raw : []));

    $themes = [];
    foreach (self::decoded($this->settings->get(self::GUARDIAN_THEMES, [])) as $theme => $value) {
      $themes[(string) $theme] = is_array($value) && !array_is_list($value) ? $value : self::ids($value);
    }

    $categories = [];
    if ($this->calendar && (new SchemaInspector($this->db))->tableExists(CalendarStore::CATEGORIES)) {
      foreach ($this->db->getResults('SELECT `id`, `nombre`, `roles_notificar` FROM `' . CalendarStore::CATEGORIES . '` ORDER BY `nombre` ASC' . $lock) as $row) {
        $categories[(string) $row['id']] = ['nombre' => (string) $row['nombre'], 'ids' => self::ids(explode(',', (string) ($row['roles_notificar'] ?? '')))];
      }
    }
    $receipt = $this->settings->get(ContractReceiptSettings::KEY, []);
    return [
      'avisos' => $notifications,
      'guardian' => self::ids(self::decoded($this->settings->get(self::GUARDIAN_NOTIFY, []))),
      'temas' => $themes,
      'calendario' => $categories,
      'recibo' => is_array($receipt) ? $receipt : [],
    ];
  }

  /** @return array<string,array{id:string,empleado:string,nombre:string,cargo:string,cargo_id:string,correo:string,celular:string,activo:bool}> por _ID */
  private function employees(): array
  {
    $cargos = [];
    foreach ($this->db->getResults('SELECT `_ID`, `nombre_cargo` FROM `' . $this->db->table('jet_cct_cargos') . '`') as $row) {
      $cargos[(string) $row['_ID']] = trim((string) $row['nombre_cargo']);
    }
    $people = [];
    foreach ($this->db->getResults('SELECT `_ID`, `id_empleado`, `nombre`, `id_cargo`, `correo`, `celular`, `activo` FROM `' . $this->db->table('jet_cct_funcionarios') . "` WHERE TRIM(COALESCE(`id_empleado`, '')) <> '' ORDER BY `nombre` ASC, `_ID` ASC") as $row) {
      $id = (string) $row['_ID'];
      $cargo = trim((string) $row['id_cargo']);
      $people[$id] = [
        'id' => $id,
        'empleado' => trim((string) $row['id_empleado']),
        'nombre' => trim((string) $row['nombre']) ?: 'Funcionario ' . $id,
        'cargo' => $cargos[$cargo] ?? '',
        'cargo_id' => $cargo,
        'correo' => trim((string) $row['correo']),
        'celular' => trim((string) $row['celular']),
        'activo' => strcasecmp(trim((string) $row['activo']), 'Si') === 0,
      ];
    }
    return $people;
  }

  /** @return array<string,true> _ID de los funcionarios que Notificaciones internas acepta en los eventos operativos */
  private function operativeIds(): array
  {
    $rows = FuncionarioOptions::panelFuncionarios($this->db, new SchemaInspector($this->db), 'primary', FuncionarioOptions::panelCargoIds($this->settings), true);
    return array_fill_keys(array_map('strval', array_column($rows, 'id')), true);
  }

  /**
   * El reemplazo conserva el puesto: en Guardian el primero de la lista es el responsable del caso.
   * @param array<mixed> $ids @return list<string>
   */
  private static function swap(array $ids, string $from, string $to, bool $replace): array
  {
    $ids = self::ids($ids);
    if (!$replace) return self::ids([...$ids, $to]);
    if (in_array($to, $ids, true)) {
      $fromAt = array_search($from, $ids, true);
      $toAt = array_search($to, $ids, true);
      if ($fromAt !== false && $toAt < $fromAt) return array_values(array_diff($ids, [$from]));
      $ids = array_values(array_diff($ids, [$to]));
    }
    return self::ids(array_map(static fn(string $id): string => $id === $from ? $to : $id, $ids));
  }

  /** @param mixed $values @return list<string> */
  private static function ids($values): array
  {
    $out = [];
    foreach (is_array($values) ? $values : [$values] as $value) {
      $id = is_scalar($value) ? trim((string) $value) : '';
      if ($id !== '' && $id !== '0' && !in_array($id, $out, true)) $out[] = $id;
    }
    return $out;
  }

  /** Guardian guardó antes estos valores como texto JSON o como un solo id. @param mixed $raw @return array<mixed> */
  private static function decoded($raw): array
  {
    if (is_string($raw)) {
      $json = json_decode($raw, true);
      $raw = is_array($json) ? $json : (trim($raw) !== '' ? [trim($raw)] : []);
    }
    return is_array($raw) ? $raw : [];
  }
}
