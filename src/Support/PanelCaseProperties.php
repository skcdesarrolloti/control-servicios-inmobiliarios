<?php

declare(strict_types=1);

namespace SCM\Support;

use SCM\Core\Database;

/**
 * Casos de inmueble sin contrato (reparaciones antes de firmar, captaciones en curso):
 * - busca inmuebles registrados (`jet_cct_inmuebles`) por código web, dirección o propietario;
 * - arma los campos del caso desde el inmueble y la ficha del propietario (`jet_cct_inmuebles.id_propietario` = `jet_cct_propietarios._ID`);
 * - vincula después el inmueble o el contrato a un caso existente, y completa la copia que guardan sus revisiones,
 *   cotizaciones, órdenes y actas.
 *
 * Equivalencias con el contrato: `contrato.id_inmueble` = `inmuebles.codigo` (código web) y
 * `contrato.id_inmueble_data` = `inmuebles._ID`. El caso usa las mismas columnas.
 */
final class PanelCaseProperties
{
  /** Registros del flujo del caso que guardan su propia copia del contrato y del inmueble. */
  public const CHILD_TABLES = [
    'jet_cct_revision_correctiva',
    'jet_cct_revision_preventiva',
    'jet_cct_cotizacion_mantenimiento',
    'jet_cct_ordenes',
    'jet_cct_actas_de_satisfaccion',
  ];
  /** Columnas que se completan en esos registros (solo si están vacías). */
  private const CHILD_FIELDS = ['id_contrato', 'contrato', 'id_inmueble', 'inmueble', 'direccion', 'id_propietario', 'id_arrendatario', 'sucursal'];
  private const CONTRACT_COLUMNS = ['contrato', 'inmueble', 'id_inmueble', 'id_inmueble_data', 'direccion', 'propietario', 'arrendatario', 'estado', 'fin_contrato'];

  public function __construct(private Database $db, private SchemaInspector $schema) {}

  /**
   * Inmuebles registrados por código web, dirección o propietario (nombre o documento), cada uno con su propietario y
   * sus contratos; y los propietarios que coinciden, para crear el caso aunque el inmueble aún no esté registrado.
   * No filtra por estado: un inmueble en reparación previa casi nunca está publicado.
   * @return array{properties:list<array<string,mixed>>,owners:list<array<string,string>>}
   */
  public function search(string $query): array
  {
    $query = trim($query);
    if (mb_strlen($query) < 2 || mb_strlen($query) > 100) {
      throw new \InvalidArgumentException('Escribe entre 2 y 100 caracteres: código web, dirección o propietario.');
    }
    $owners = $this->matchingOwners($query);
    $table = $this->db->table('jet_cct_inmuebles');
    if (!$this->schema->tableExists($table)) {
      return ['properties' => [], 'owners' => array_slice(array_map(fn(array $owner): array => $this->ownerPayload($owner), $owners), 0, 10)];
    }
    $like = '%' . $this->db->escapeLike($query) . '%';
    $where = [];
    $args = [];
    if ($this->schema->columnExists($table, 'codigo')) {
      $where[] = '`codigo` LIKE ?';
      $args[] = $like;
    }
    // Dirección y nombre: cada palabra en cualquier orden («Andres Pretel» encuentra «Andres Felipe Pretel Cordoba»).
    foreach (['direccion', 'direccion_fisica', 'propietario'] as $column) {
      if ($this->schema->columnExists($table, $column)) {
        [$sql, $wordArgs] = self::wordsLike($this->db, "`{$column}`", $query);
        $where[] = $sql;
        array_push($args, ...$wordArgs);
      }
    }
    $ownerIds = array_values(array_filter(array_map(static fn(array $owner): string => trim((string) ($owner['_ID'] ?? '')), $owners)));
    if ($ownerIds !== [] && $this->schema->columnExists($table, 'id_propietario')) {
      $where[] = '`id_propietario` IN (' . implode(',', array_fill(0, count($ownerIds), '?')) . ')';
      array_push($args, ...$ownerIds);
    }
    $rows = [];
    if ($where !== []) {
      $status = $this->schema->columnExists($table, 'cct_status') ? "COALESCE(`cct_status`, '') <> 'trash' AND " : '';
      $order = $this->schema->columnExists($table, 'codigo') ? "(TRIM(COALESCE(`codigo`, '')) = ?) DESC, " : '';
      if ($order !== '') $args[] = $query;
      $rows = $this->db->getResults('SELECT ' . $this->propertySelect($table) . " FROM `{$table}` WHERE {$status}(" . implode(' OR ', $where) . ") ORDER BY {$order}`_ID` DESC LIMIT 30", $args);
    }
    $ownerById = [];
    foreach ($owners as $owner) $ownerById[trim((string) ($owner['_ID'] ?? ''))] = $owner;
    $missing = array_values(array_diff(array_unique(array_filter(array_map(static fn(array $row): string => trim((string) ($row['id_propietario'] ?? '')), $rows))), array_keys($ownerById)));
    foreach ($this->ownersByIds($missing) as $owner) $ownerById[trim((string) ($owner['_ID'] ?? ''))] = $owner;
    $contracts = $this->contractsForProperties($rows);
    $properties = [];
    foreach ($rows as $row) {
      $owner = $ownerById[trim((string) ($row['id_propietario'] ?? ''))] ?? null;
      $properties[] = $this->propertyPayload($row, $owner) + ['contracts' => $contracts[trim((string) ($row['_ID'] ?? ''))] ?? []];
    }
    return ['properties' => $properties, 'owners' => array_slice(array_map(fn(array $owner): array => $this->ownerPayload($owner), $owners), 0, 10)];
  }

  /** @return array<string,mixed>|null */
  public function property(int $id): ?array
  {
    $table = $this->db->table('jet_cct_inmuebles');
    if ($id <= 0 || !$this->schema->tableExists($table)) return null;
    return $this->db->getRow('SELECT ' . $this->propertySelect($table) . " FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$id]) ?: null;
  }

  /** @return array<string,mixed>|null */
  public function owner(int $id): ?array
  {
    return $id > 0 ? ($this->ownersByIds([(string) $id])[0] ?? null) : null;
  }

  /** Propietario del inmueble según su ficha, o null si no tiene. @param array<string,mixed> $property */
  public function propertyOwner(array $property): ?array
  {
    return $this->owner((int) ($property['id_propietario'] ?? 0));
  }

  /**
   * Datos del propietario escritos a mano cuando no tiene ficha. Correo y celular son opcionales, pero sin ellos no se le
   * puede avisar ni firmar el acta.
   * @return array{nombre:string,correo:string,celular:string,indicativo:string}
   */
  public static function manualOwner(array $input): array
  {
    $text = static fn(string $key, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($input[$key] ?? ''))) ?? ''), 0, $max);
    $owner = ['nombre' => $text('owner_nombre', 150), 'correo' => strtolower($text('owner_correo', 150)), 'celular' => preg_replace('/\D+/', '', $text('owner_celular', 30)) ?? '', 'indicativo' => '+57'];
    if ($owner['nombre'] === '') throw new \InvalidArgumentException('Escribe el nombre del propietario.');
    if ($owner['correo'] !== '' && !filter_var($owner['correo'], FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('El correo del propietario no es válido.');
    if ($owner['celular'] !== '' && (strlen($owner['celular']) < 7 || strlen($owner['celular']) > 15)) throw new \InvalidArgumentException('El celular del propietario debe tener entre 7 y 15 dígitos.');
    return $owner;
  }

  /** Dirección escrita a mano (propietario sin inmueble registrado). @return array{direccion:string,barrio:string} */
  public static function manualAddress(array $input): array
  {
    $text = static fn(string $key, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($input[$key] ?? ''))) ?? ''), 0, $max);
    $address = ['direccion' => $text('direccion_manual', 200), 'barrio' => $text('barrio_manual', 100)];
    if (mb_strlen($address['direccion']) < 5) throw new \InvalidArgumentException('Escribe la dirección del inmueble (mínimo 5 caracteres).');
    return $address;
  }

  /**
   * Columnas del caso para un inmueble (registrado o con dirección a mano) y su propietario (ficha o a mano).
   * Solo un propietario con ficha guarda `id_propietario`: así editar contactos nunca toca la ficha de otra persona.
   * @param array<string,mixed>|null $property
   * @param array<string,mixed>|null $owner ficha de `jet_cct_propietarios`
   * @param array<string,string>|null $manualOwner
   * @param array<string,string>|null $manualAddress
   * @return array<string,string>
   */
  public function ticketFields(?array $property, ?array $owner, ?array $manualOwner = null, ?array $manualAddress = null): array
  {
    $fields = [];
    if ($property) {
      $fields['id_inmueble'] = trim((string) ($property['codigo'] ?? ''));
      $fields['id_inmueble_data'] = trim((string) ($property['_ID'] ?? ''));
      $fields['direccion'] = self::first([$property['direccion'] ?? '', $property['direccion_fisica'] ?? '']);
      $fields['barrio'] = trim((string) ($property['barrio'] ?? ''));
      $fields['tipo_inmueble'] = trim((string) ($property['tipo_inmueble'] ?? ''));
    } elseif ($manualAddress) {
      $fields['direccion'] = $manualAddress['direccion'];
      $fields['barrio'] = $manualAddress['barrio'];
    }
    if ($owner) {
      $contact = $this->ownerContact($owner);
      $fields += [
        'id_propietario' => trim((string) ($owner['_ID'] ?? '')),
        'propietario' => $contact['nombre'],
        'correo_propietario' => $contact['correo'],
        'celular_propietario' => $contact['celular'],
        'indicativo_propietario' => $contact['indicativo'],
      ];
    } elseif ($manualOwner) {
      $fields += [
        'propietario' => $manualOwner['nombre'],
        'correo_propietario' => $manualOwner['correo'],
        'celular_propietario' => $manualOwner['celular'],
        'indicativo_propietario' => $manualOwner['indicativo'],
      ];
    }
    return array_filter($fields, static fn(string $value): bool => $value !== '');
  }

  /** @return array{nombre:string,correo:string,celular:string,indicativo:string} */
  public function ownerContact(array $owner): array
  {
    $indicativo = preg_replace('/[^0-9]/', '', (string) ($owner['indicativo'] ?? '')) ?: '57';
    return [
      'nombre' => self::first([$owner['nombre'] ?? '', $owner['nombre_juridico'] ?? '']),
      'correo' => trim((string) ($owner['correo'] ?? '')),
      'celular' => trim((string) ($owner['celular'] ?? '')),
      'indicativo' => '+' . $indicativo,
    ];
  }

  /** @return array<string,mixed> */
  public function propertyPayload(array $row, ?array $owner): array
  {
    return [
      '_ID' => trim((string) ($row['_ID'] ?? '')),
      'codigo' => trim((string) ($row['codigo'] ?? '')),
      'estado' => trim((string) ($row['estado'] ?? '')),
      'direccion' => self::first([$row['direccion'] ?? '', $row['direccion_fisica'] ?? '']),
      'barrio' => trim((string) ($row['barrio'] ?? '')),
      'ciudad' => trim((string) ($row['ciudad'] ?? '')),
      'tipo_inmueble' => trim((string) ($row['tipo_inmueble'] ?? '')),
      'owner' => $owner ? $this->ownerPayload($owner) : null,
    ];
  }

  /** @return array<string,string> */
  public function ownerPayload(array $owner): array
  {
    $contact = $this->ownerContact($owner);
    return [
      '_ID' => trim((string) ($owner['_ID'] ?? '')),
      'nombre' => $contact['nombre'],
      'documento' => self::first([$owner['documento'] ?? '', $owner['documento_juridico'] ?? '']),
      'correo' => $contact['correo'],
      'celular' => $contact['celular'],
    ];
  }

  /**
   * Estado del caso para vincular: qué tiene y qué le falta.
   * @return array<string,mixed>
   */
  public function linkState(int $ticketPk): array
  {
    $ticket = $this->ticket($ticketPk);
    $property = trim((string) ($ticket['id_inmueble_data'] ?? '')) !== '' ? $this->property((int) $ticket['id_inmueble_data']) : null;
    return [
      'ticket_pk' => $ticketPk,
      'has_contract' => trim((string) ($ticket['id_contrato'] ?? '')) !== '',
      'has_property' => trim((string) ($ticket['id_inmueble_data'] ?? '')) !== '' || trim((string) ($ticket['id_inmueble'] ?? '')) !== '',
      'contrato' => trim((string) ($ticket['contrato'] ?? '')),
      'codigo' => trim((string) ($ticket['id_inmueble'] ?? '')),
      'direccion' => trim((string) ($ticket['direccion'] ?? '')),
      'propietario' => trim((string) ($ticket['propietario'] ?? '')),
      'property' => $property ? $this->propertyPayload($property, null) + ['contracts' => $this->contractsForProperties([$property])[trim((string) $property['_ID'])] ?? []] : null,
    ];
  }

  /**
   * Vincula al caso el contrato (`$mode = contrato`) o el inmueble registrado (`$mode = inmueble`) que le faltaba.
   * El caso toma los datos del contrato o del inmueble y su propietario; los vacíos conservan lo que el caso ya tenía.
   * Revisiones, cotizaciones, órdenes y actas del caso completan solo sus columnas vacías. Deja historial del caso y
   * del inmueble. No cambia estados del caso.
   * @param array{name:string,email:string,phone:string,employee_id:string} $actor
   * @return array{message:string,updated:array<string,int>}
   */
  public function link(int $ticketPk, string $mode, int $targetId, array $actor): array
  {
    $ticket = $this->ticket($ticketPk);
    $tickets = $this->db->table('jet_cct_tickets');
    if ($mode === 'contrato') {
      if (trim((string) ($ticket['id_contrato'] ?? '')) !== '') throw new \InvalidArgumentException('El caso ya tiene un contrato vinculado.');
      $contract = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_contratos_arrendamiento') . '` WHERE `_ID` = ? LIMIT 1', [$targetId]) ?: null;
      if (!$contract) throw new \InvalidArgumentException('Selecciona un contrato existente.');
      $current = trim((string) ($ticket['id_inmueble_data'] ?? ''));
      $currentCode = trim((string) ($ticket['id_inmueble'] ?? ''));
      // Si el caso ya tiene inmueble, el contrato debe ser de ese mismo inmueble (por _ID o por código web).
      $sameProperty = ($current === '' && $currentCode === '')
        || ($current !== '' && $current === trim((string) ($contract['id_inmueble_data'] ?? '')))
        || ($currentCode !== '' && $currentCode === trim((string) ($contract['id_inmueble'] ?? '')));
      if (!$sameProperty) {
        throw new \InvalidArgumentException('El contrato ' . trim((string) ($contract['contrato'] ?? '')) . ' es de otro inmueble (código web ' . trim((string) ($contract['id_inmueble'] ?? '-')) . '); el caso es del código web ' . ($currentCode !== '' ? $currentCode : $current) . '.');
      }
      $fields = [
        'id_contrato' => trim((string) ($contract['_ID'] ?? '')),
        'contrato' => trim((string) ($contract['contrato'] ?? '')),
        'id_inmueble' => trim((string) ($contract['id_inmueble'] ?? '')),
        'id_inmueble_data' => trim((string) ($contract['id_inmueble_data'] ?? '')),
        'inmueble' => trim((string) ($contract['inmueble'] ?? '')),
        'direccion' => trim((string) ($contract['direccion'] ?? '')),
        'barrio' => trim((string) ($contract['barrio'] ?? '')),
        'sucursal' => trim((string) ($contract['sucursal'] ?? '')),
        'id_propietario' => trim((string) ($contract['id_propietario'] ?? '')),
        'propietario' => trim((string) ($contract['propietario'] ?? '')),
        'correo_propietario' => trim((string) ($contract['correo_propietario'] ?? '')),
        'celular_propietario' => trim((string) ($contract['celular_propietario'] ?? '')),
        'indicativo_propietario' => trim((string) ($contract['indicativo_propietario'] ?? '')),
        'id_arrendatario' => trim((string) ($contract['id_arrendatario'] ?? '')),
        'arrendatario' => trim((string) ($contract['arrendatario'] ?? '')),
        'correo_arrendatario' => trim((string) ($contract['correo_arrendatario'] ?? '')),
        'celular_arrendatario' => trim((string) ($contract['celular_arrendatario'] ?? '')),
        'indicativo_arrendatario' => trim((string) ($contract['indicativo_arrendatario'] ?? '')),
      ];
      foreach (['indicativo_propietario', 'indicativo_arrendatario'] as $key) {
        $digits = preg_replace('/\D+/', '', $fields[$key]) ?? '';
        $fields[$key] = $digits !== '' ? '+' . $digits : '';
      }
      $label = 'el contrato ' . ($fields['contrato'] !== '' ? $fields['contrato'] : '#' . $fields['id_contrato'])
        . ($fields['id_inmueble'] !== '' ? ' (inmueble código web ' . $fields['id_inmueble'] . ')' : '');
    } elseif ($mode === 'inmueble') {
      if (trim((string) ($ticket['id_contrato'] ?? '')) !== '' || trim((string) ($ticket['id_inmueble_data'] ?? '')) !== '') {
        throw new \InvalidArgumentException('El caso ya tiene un inmueble vinculado.');
      }
      $property = $this->property($targetId);
      if (!$property) throw new \InvalidArgumentException('Selecciona un inmueble registrado.');
      $owner = $this->propertyOwner($property);
      // Con ficha de propietario, sus datos reemplazan los escritos a mano; sin ficha, el caso conserva los que tenía.
      $fields = $this->ticketFields($property, $owner);
      $label = 'el inmueble código web ' . trim((string) ($property['codigo'] ?? '')) . ($owner ? ' (propietario ' . $this->ownerContact($owner)['nombre'] . ')' : '');
    } else {
      throw new \InvalidArgumentException('Elige si vas a vincular el contrato o el inmueble.');
    }

    $update = [];
    foreach ($fields as $column => $value) {
      if ($value !== '') $update[$column] = $value;
    }
    if ($update === []) throw new \InvalidArgumentException('El registro elegido no tiene datos para completar el caso.');
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $pdo = $this->db->pdo();
    $updated = [];
    $pdo->beginTransaction();
    try {
      $data = $this->schema->filterTableData($tickets, $update + ['fecha_actualizacion' => $now, 'cct_modified' => $nowSql]);
      $this->db->update($tickets, $data, ['_ID' => $ticketPk]);
      $merged = array_merge($ticket, $update);
      $updated = $this->completeChildRecords($ticket, $merged);
      $children = array_sum($updated);
      $message = 'Se vinculó ' . $label . ' al caso.' . ($children > 0 ? ' Se completaron ' . $children . ' registro(s) del caso (revisiones, cotizaciones, órdenes o actas) que no tenían esos datos.' : '');
      $this->insertHistory($ticketPk, $merged, $actor, $message, $now, $nowSql);
      $pdo->commit();
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $e;
    }
    return ['message' => $message, 'updated' => $updated];
  }

  /** @return array<string,mixed> */
  private function ticket(int $ticketPk): array
  {
    $table = $this->db->table('jet_cct_tickets');
    $ticket = $ticketPk > 0 ? $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]) : null;
    if (!$ticket) throw new \InvalidArgumentException('Caso no encontrado.');
    return $ticket;
  }

  /**
   * Completa las columnas vacías de los registros del flujo del caso con los datos nuevos.
   * @return array<string,int> filas actualizadas por tabla
   */
  private function completeChildRecords(array $ticket, array $merged): array
  {
    $values = [
      'id_contrato' => trim((string) ($merged['id_contrato'] ?? '')),
      'contrato' => ltrim(trim((string) ($merged['contrato'] ?? '')), '#'),
      'id_inmueble' => trim((string) ($merged['id_inmueble'] ?? '')),
      'inmueble' => trim((string) ($merged['inmueble'] ?? '')),
      'direccion' => trim((string) ($merged['direccion'] ?? '')),
      'id_propietario' => trim((string) ($merged['id_propietario'] ?? '')),
      'id_arrendatario' => trim((string) ($merged['id_arrendatario'] ?? '')),
      'sucursal' => trim((string) ($merged['sucursal'] ?? '')),
    ];
    $keys = array_values(array_unique(array_filter([trim((string) ($ticket['_ID'] ?? '')), trim((string) ($ticket['id_ticket'] ?? ''))])));
    $out = [];
    foreach (self::CHILD_TABLES as $name) {
      $table = $this->db->table($name);
      if (!$this->schema->tableExists($table) || !$this->schema->columnExists($table, 'id_ticket')) continue;
      $columns = array_values(array_filter(self::CHILD_FIELDS, fn(string $column): bool => $values[$column] !== '' && $this->schema->columnExists($table, $column)));
      if ($columns === []) continue;
      $rows = $this->db->getResults('SELECT `_ID`, `' . implode('`, `', $columns) . "` FROM `{$table}` WHERE TRIM(CAST(`id_ticket` AS CHAR)) IN (" . implode(',', array_fill(0, count($keys), '?')) . ')', $keys);
      $count = 0;
      foreach ($rows as $row) {
        $data = [];
        foreach ($columns as $column) {
          if (trim((string) ($row[$column] ?? '')) === '') $data[$column] = $values[$column];
        }
        if ($data !== []) $count += $this->db->update($table, $data, ['_ID' => $row['_ID']]) > 0 ? 1 : 0;
      }
      if ($count > 0) $out[$name] = $count;
    }
    return $out;
  }

  private function insertHistory(int $ticketPk, array $ticket, array $actor, string $message, int $now, string $nowSql): void
  {
    $employeeId = (string) ($actor['employee_id'] ?? '');
    $base = ['cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'id_empleado' => $employeeId, 'fecha' => $now];
    $histories = [
      'jet_cct_historial_del_ticket' => [
        'id_ticket' => $ticketPk,
        'nombre' => (string) ($actor['name'] ?? ''),
        'correo' => (string) ($actor['email'] ?? ''),
        'celular' => (string) ($actor['phone'] ?? ''),
        'respuesta' => '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>',
      ],
      'jet_cct_historial_del_inmueble' => [
        'id_ticket' => (string) $ticketPk,
        'funcionario' => (string) ($actor['name'] ?? ''),
        'observacion' => 'Caso #' . $ticketPk . ': ' . $message,
        'tipo_reporte' => 'Ticket',
        'id_inmueble' => trim((string) ($ticket['id_inmueble'] ?? '')),
        'id_inmueble_data' => trim((string) ($ticket['id_inmueble_data'] ?? '')),
      ],
    ];
    foreach ($histories as $name => $fields) {
      $table = $this->db->table($name);
      if (!$this->schema->tableExists($table)) continue;
      if ($name === 'jet_cct_historial_del_inmueble' && $fields['id_inmueble'] === '' && $fields['id_inmueble_data'] === '') continue;
      $data = $this->schema->filterTableData($table, array_merge($base, $fields));
      if ($data !== []) $this->db->insert($table, $data);
    }
  }

  /** @return list<array<string,mixed>> */
  private function matchingOwners(string $query): array
  {
    $table = $this->db->table('jet_cct_propietarios');
    if (!$this->schema->tableExists($table)) return [];
    $where = [];
    $args = [];
    foreach (['nombre', 'nombre_juridico'] as $column) {
      if ($this->schema->columnExists($table, $column)) {
        [$sql, $wordArgs] = self::wordsLike($this->db, "`{$column}`", $query);
        $where[] = $sql;
        array_push($args, ...$wordArgs);
      }
    }
    $document = preg_replace('/[\s.]+/', '', $query) ?? '';
    if (preg_match('/^[0-9A-Za-z-]{4,20}$/', $document) === 1) {
      foreach (['documento', 'documento_juridico'] as $column) {
        if ($this->schema->columnExists($table, $column)) {
          $where[] = "REPLACE(REPLACE(`{$column}`, '.', ''), ' ', '') LIKE ?";
          $args[] = '%' . $this->db->escapeLike($document) . '%';
        }
      }
    }
    if ($where === []) return [];
    $status = $this->schema->columnExists($table, 'cct_status') ? "COALESCE(`cct_status`, '') <> 'trash' AND " : '';
    return $this->db->getResults('SELECT ' . $this->ownerSelect($table) . " FROM `{$table}` WHERE {$status}(" . implode(' OR ', $where) . ') ORDER BY `_ID` DESC LIMIT 50', $args);
  }

  /** @param list<string> $ids @return list<array<string,mixed>> */
  private function ownersByIds(array $ids): array
  {
    $table = $this->db->table('jet_cct_propietarios');
    $ids = array_values(array_filter($ids, static fn(string $id): bool => ctype_digit($id)));
    if ($ids === [] || !$this->schema->tableExists($table)) return [];
    return $this->db->getResults('SELECT ' . $this->ownerSelect($table) . " FROM `{$table}` WHERE `_ID` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
  }

  /** @param list<array<string,mixed>> $properties @return array<string,list<array<string,mixed>>> contratos por `_ID` del inmueble */
  private function contractsForProperties(array $properties): array
  {
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    if ($properties === [] || !$this->schema->tableExists($table)) return [];
    $ids = array_values(array_unique(array_filter(array_map(static fn(array $row): string => trim((string) ($row['_ID'] ?? '')), $properties))));
    $codes = array_values(array_unique(array_filter(array_map(static fn(array $row): string => trim((string) ($row['codigo'] ?? '')), $properties))));
    $where = [];
    $args = [];
    if ($ids !== [] && $this->schema->columnExists($table, 'id_inmueble_data')) {
      $where[] = 'TRIM(`id_inmueble_data`) IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
      array_push($args, ...$ids);
    }
    if ($codes !== [] && $this->schema->columnExists($table, 'id_inmueble')) {
      $where[] = 'TRIM(`id_inmueble`) IN (' . implode(',', array_fill(0, count($codes), '?')) . ')';
      array_push($args, ...$codes);
    }
    if ($where === []) return [];
    $select = ['_ID'];
    foreach (self::CONTRACT_COLUMNS as $column) {
      if ($this->schema->columnExists($table, $column)) $select[] = $column;
    }
    $rows = $this->db->getResults('SELECT `' . implode('`, `', $select) . "` FROM `{$table}` WHERE " . implode(' OR ', $where) . ' ORDER BY `_ID` DESC LIMIT 200', $args);
    $byCode = [];
    foreach ($properties as $property) {
      $code = trim((string) ($property['codigo'] ?? ''));
      if ($code !== '') $byCode[$code] = trim((string) ($property['_ID'] ?? ''));
    }
    $out = [];
    foreach ($rows as $row) {
      $propertyId = trim((string) ($row['id_inmueble_data'] ?? ''));
      if (!in_array($propertyId, $ids, true)) $propertyId = $byCode[trim((string) ($row['id_inmueble'] ?? ''))] ?? '';
      if ($propertyId !== '') $out[$propertyId][] = $row;
    }
    return $out;
  }

  private function propertySelect(string $table): string
  {
    $columns = ['_ID'];
    foreach (['codigo', 'estado', 'direccion', 'direccion_fisica', 'barrio', 'ciudad', 'tipo_inmueble', 'id_propietario', 'propietario'] as $column) {
      if ($this->schema->columnExists($table, $column)) $columns[] = $column;
    }
    return '`' . implode('`, `', $columns) . '`';
  }

  private function ownerSelect(string $table): string
  {
    $columns = ['_ID'];
    foreach (['nombre', 'nombre_juridico', 'documento', 'documento_juridico', 'correo', 'celular', 'indicativo'] as $column) {
      if ($this->schema->columnExists($table, $column)) $columns[] = $column;
    }
    return '`' . implode('`, `', $columns) . '`';
  }

  /**
   * Condición SQL que exige cada palabra de la búsqueda en la columna, en cualquier orden (máximo 6 palabras).
   * @return array{0:string,1:list<string>}
   */
  public static function wordsLike(Database $db, string $column, string $query): array
  {
    $words = array_slice(array_values(array_filter(preg_split('/\s+/u', trim($query)) ?: [], static fn(string $word): bool => $word !== '')), 0, 6);
    if ($words === []) $words = [trim($query)];
    return ['(' . implode(' AND ', array_fill(0, count($words), "{$column} LIKE ?")) . ')', array_map(static fn(string $word): string => '%' . $db->escapeLike($word) . '%', $words)];
  }

  private static function first(array $values): string
  {
    foreach ($values as $value) {
      $value = trim((string) $value);
      if ($value !== '') return $value;
    }
    return '';
  }
}
