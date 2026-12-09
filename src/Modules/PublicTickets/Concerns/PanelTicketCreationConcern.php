<?php

declare(strict_types=1);

namespace SCM\Modules\PublicTickets\Concerns;

use SCM\Core\Auth;
use SCM\Modules\Pending\PublicServicesCriticalTicket;
use SCM\Support\EmailTemplate;
use SCM\Support\FuncionarioOptions;
use SCM\Support\InternalNotificationRecipients;
use SCM\Support\PanelCaseAttachments;
use SCM\Support\PanelCaseCatalog;
use SCM\Support\PanelCaseNotifications;
use SCM\Support\SharedNotificationsBridge;

trait PanelTicketCreationConcern
{
  public function panelCaseOptions(): array
  {
    $themes = PanelCaseCatalog::helpTopics();
    $departments = ['Servicio al propietario', 'Servicio al arrendatario', 'Servicio a la copropiedad'];
    $themeDepartments = [PublicServicesCriticalTicket::TOPIC => 'Servicio al arrendatario'];
    return [
      'themes' => $themes,
      'departments' => $departments,
      'theme_departments' => $themeDepartments,
      'employees' => FuncionarioOptions::panelFuncionarios($this->db, $this->schema, 'employee', null, true),
      'max_file_bytes' => min((int) SCM_UPLOAD_MAX_BYTES, 10 * 1024 * 1024),
      'whatsapp_enabled' => PanelCaseNotifications::config()['enabled'],
      'ai' => \SCM\Support\PanelCaseAi::availability(),
      'draft_scope' => hash_hmac('sha256', 'panel-case-draft:' . Auth::employeeId(), (string) SCM_APP_SECRET),
    ];
  }

  public function searchPanelContracts(string $query, string $by): array
  {
    $columnsByType = [
      'contrato' => ['contrato'],
      'inmueble' => ['inmueble', 'id_inmueble'],
      'propietario' => ['propietario', 'id_propietario', 'documento_propietario'],
      'arrendatario' => ['arrendatario', 'id_arrendatario', 'documento_arrendatario'],
    ];
    if ($by === 'documento') return $this->searchPanelContractsByDocument($query);
    if (!isset($columnsByType[$by]) || mb_strlen(trim($query)) < 2 || mb_strlen($query) > 100) {
      throw new \InvalidArgumentException('Selecciona el tipo de búsqueda y escribe entre 2 y 100 caracteres.');
    }
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $where = [];
    $args = [];
    foreach ($columnsByType[$by] as $column) {
      if (!$this->schema->columnExists($table, $column)) continue;
      if ($column === $by && in_array($by, ['propietario', 'arrendatario'], true)) {
        // Nombre: cada palabra en cualquier orden («Andres Pretel» encuentra «Andres Felipe Pretel Cordoba»).
        [$sql, $wordArgs] = \SCM\Support\PanelCaseProperties::wordsLike($this->db, "`{$column}`", $query);
        $where[] = $sql;
        array_push($args, ...$wordArgs);
        continue;
      }
      $where[] = "`{$column}` LIKE ?";
      $args[] = '%' . $this->db->escapeLike(trim($query)) . '%';
    }
    if (in_array($by, ['propietario', 'arrendatario'], true)) {
      $personTable = $this->db->table('jet_cct_' . ($by === 'propietario' ? 'propietarios' : 'arrendatarios'));
      $personId = 'id_' . $by;
      if ($this->schema->columnExists($table, $personId) && $this->schema->tableExists($personTable)) {
        // Propietario: también los copropietarios registrados en el contrato (id_propietario_2..8).
        $contractColumns = [$personId];
        if ($by === 'propietario') {
          for ($i = 2; $i <= \SCM\Modules\LeaseContracts\ContractCoOwners::CONTRACT_MAX; $i++) {
            if ($this->schema->columnExists($table, 'id_propietario_' . $i)) $contractColumns[] = 'id_propietario_' . $i;
          }
        }
        $identities = [];
        foreach (['_ID', $personId] as $column) {
          if (!$this->schema->columnExists($personTable, $column)) continue;
          foreach ($contractColumns as $contractColumn) $identities[] = "CAST(p.`{$column}` AS CHAR) = `{$table}`.`{$contractColumn}`";
        }
        $documents = [];
        foreach (['documento', 'documento_juridico'] as $column) {
          if ($this->schema->columnExists($personTable, $column)) {
            $documents[] = "p.`{$column}` LIKE ?";
          }
        }
        if ($identities !== [] && $documents !== []) {
          $where[] = "EXISTS (SELECT 1 FROM `{$personTable}` p WHERE (" . implode(' OR ', $identities) . ') AND (' . implode(' OR ', $documents) . '))';
          foreach ($documents as $_document) $args[] = '%' . $this->db->escapeLike(trim($query)) . '%';
        }
      }
    }
    if ($where === []) return [];
    $select = ['_ID'];
    foreach (['contrato', 'inmueble', 'direccion', 'propietario', 'arrendatario', 'estado', 'fin_contrato'] as $column) {
      if ($this->schema->columnExists($table, $column)) $select[] = $column;
    }
    return $this->db->getResults('SELECT `' . implode('`, `', $select) . "` FROM `{$table}` WHERE (" . implode(' OR ', $where) . ') ORDER BY `_ID` DESC LIMIT 30', $args);
  }

  /**
   * Copropiedades por nombre o NIT, cada una con sus contratos vinculados (id_copropiedad o NIT del contrato).
   * @return list<array<string,mixed>>
   */
  public function searchPanelCopropiedades(string $query): array
  {
    if (mb_strlen(trim($query)) < 2 || mb_strlen($query) > 100) {
      throw new \InvalidArgumentException('Escribe entre 2 y 100 caracteres del nombre o NIT de la copropiedad.');
    }
    $out = [];
    foreach ($this->findCopropiedadRecords($query, 15) as $record) {
      $out[] = $this->panelCopropiedadPayload($record) + ['contracts' => $this->panelCopropiedadContracts($record)];
    }
    return $out;
  }

  /** Ficha de copropiedad para el panel, o null si no existe. */
  public function panelCopropiedad(int $id): ?array
  {
    return $this->findCopropiedadRecordById((string) $id);
  }

  private function panelCopropiedadPayload(array $record): array
  {
    $payload = [];
    foreach (['_ID', 'copropiedad', 'nit', 'administrador', 'correo', 'contacto', 'direccion'] as $field) {
      $payload[$field] = trim((string) ($record[$field] ?? ''));
    }
    return $payload;
  }

  /** @return list<array<string,mixed>> */
  private function panelCopropiedadContracts(array $record): array
  {
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $where = [];
    $args = [];
    if ($this->schema->columnExists($table, 'id_copropiedad')) {
      $where[] = "TRIM(CAST(`id_copropiedad` AS CHAR)) = ?";
      $args[] = trim((string) ($record['_ID'] ?? ''));
    }
    $nits = $this->copropiedadNitVariants($record);
    if ($nits !== [] && $this->schema->columnExists($table, 'nit_copropiedad')) {
      $where[] = "REPLACE(REPLACE(REPLACE(TRIM(COALESCE(`nit_copropiedad`, '')), '.', ''), '-', ''), ' ', '') IN (" . implode(',', array_fill(0, count($nits), '?')) . ')';
      array_push($args, ...$nits);
    }
    if ($where === []) return [];
    $select = ['_ID'];
    foreach (['contrato', 'inmueble', 'direccion', 'propietario', 'arrendatario', 'estado', 'fin_contrato'] as $column) {
      if ($this->schema->columnExists($table, $column)) $select[] = $column;
    }
    return $this->db->getResults('SELECT `' . implode('`, `', $select) . "` FROM `{$table}` WHERE (" . implode(' OR ', $where) . ') ORDER BY `_ID` DESC LIMIT 60', $args);
  }

  private function contractBelongsToCopropiedad(array $contract, array $record): bool
  {
    if (trim((string) ($contract['id_copropiedad'] ?? '')) === trim((string) ($record['_ID'] ?? ''))) return true;
    return in_array($this->normalizeDigits((string) ($contract['nit_copropiedad'] ?? '')), $this->copropiedadNitVariants($record), true);
  }

  /** NIT de la ficha en dígitos, con y sin dígito de verificación (los contratos suelen guardarlo sin él). @return list<string> */
  private function copropiedadNitVariants(array $record): array
  {
    $raw = trim((string) ($record['nit'] ?? ''));
    $variants = [$this->normalizeDigits($raw)];
    if (preg_match('/^(.*\d)\s*-\s*\d$/', $raw, $match)) $variants[] = $this->normalizeDigits($match[1]);
    return array_values(array_unique(array_filter($variants, static fn(string $nit): bool => strlen($nit) >= 6)));
  }

  /**
   * Contratos donde el documento (cédula o NIT, sin puntos ni espacios) es del propietario, arrendatario o
   * codeudores del contrato, de sus fichas de propietario/arrendatario o de uno de los propietarios del mandato.
   * @return list<array<string,mixed>>
   */
  private function searchPanelContractsByDocument(string $query): array
  {
    $document = preg_replace('/[\s.]+/', '', trim($query)) ?? '';
    if (preg_match('/^[0-9A-Za-z-]{4,20}$/', $document) !== 1) {
      throw new \InvalidArgumentException('Escribe el documento o NIT (mínimo 4 caracteres, sin letras extrañas).');
    }
    $like = '%' . $this->db->escapeLike($document) . '%';
    $clean = static fn(string $column): string => "REPLACE(REPLACE({$column}, '.', ''), ' ', '') LIKE ?";
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $where = [];
    $args = [];
    foreach (['documento_propietario', 'documento_arrendatario', 'documento_codeudor_1', 'documento_codeudor_2', 'documento_codeudor_3', 'documento_codeudor_4'] as $column) {
      if ($this->schema->columnExists($table, $column)) {
        $where[] = $clean("`{$column}`");
        $args[] = $like;
      }
    }
    // Primero los ids que coinciden en fichas y mandatos (una consulta por tabla), luego los contratos que los usan.
    $matchingIds = function (string $source, array $documentColumns, array $idColumns) use ($clean, $like): array {
      $documentColumns = array_values(array_filter($documentColumns, fn(string $column): bool => $this->schema->columnExists($source, $column)));
      $idColumns = array_values(array_filter($idColumns, fn(string $column): bool => $this->schema->columnExists($source, $column)));
      if ($documentColumns === [] || $idColumns === []) return [];
      $rows = $this->db->getResults('SELECT `' . implode('`, `', $idColumns) . "` FROM `{$source}` WHERE " . implode(' OR ', array_map(static fn(string $column): string => $clean("`{$column}`"), $documentColumns)) . ' LIMIT 200', array_fill(0, count($documentColumns), $like));
      $ids = [];
      foreach ($rows as $row) foreach ($idColumns as $column) if (trim((string) ($row[$column] ?? '')) !== '') $ids[trim((string) $row[$column])] = true;
      return array_keys($ids);
    };
    $mandateColumns = [];
    for ($i = 1; $i <= 6; $i++) array_push($mandateColumns, 'documento_' . $i, 'nit_' . $i);
    // Las fichas de propietario también cuentan para los copropietarios del contrato (id_propietario_2..8).
    $ownerColumns = ['id_propietario'];
    for ($i = 2; $i <= \SCM\Modules\LeaseContracts\ContractCoOwners::CONTRACT_MAX; $i++) $ownerColumns[] = 'id_propietario_' . $i;
    $links = [
      [$ownerColumns, $this->db->table('jet_cct_propietarios'), ['documento', 'documento_juridico'], ['_ID', 'id_propietario']],
      [['id_arrendatario'], $this->db->table('jet_cct_arrendatarios'), ['documento', 'documento_juridico'], ['_ID', 'id_arrendatario']],
      [['id_contrato_mandato'], $this->db->table('jet_cct_contrato_mandato'), $mandateColumns, ['_ID']],
    ];
    foreach ($links as [$columns, $source, $documentColumns, $idColumns]) {
      $columns = array_values(array_filter($columns, fn(string $column): bool => $this->schema->columnExists($table, $column)));
      if ($columns === [] || !$this->schema->tableExists($source)) continue;
      $ids = $matchingIds($source, $documentColumns, $idColumns);
      if ($ids === []) continue;
      foreach ($columns as $column) {
        $where[] = "`{$column}` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
        array_push($args, ...array_map('strval', $ids));
      }
    }
    if ($where === []) return [];
    $select = ['_ID'];
    foreach (['contrato', 'inmueble', 'direccion', 'propietario', 'arrendatario', 'estado', 'fin_contrato'] as $column) {
      if ($this->schema->columnExists($table, $column)) $select[] = $column;
    }
    return $this->db->getResults('SELECT `' . implode('`, `', $select) . "` FROM `{$table}` WHERE (" . implode(' OR ', $where) . ') ORDER BY `_ID` DESC LIMIT 30', $args);
  }

  /** Authenticated panel entrypoint. Never called by the public portal. */
  public function createPanelTicket(array $input): array
  {
    if (!Auth::isLoggedIn()) throw new \InvalidArgumentException('Inicia sesión para crear casos.');
    $options = $this->panelCaseOptions();
    $title = trim(strip_tags((string) ($input['asunto'] ?? '')));
    $description = trim(strip_tags((string) ($input['descripcion'] ?? '')));
    $theme = trim((string) ($input['tema_ayuda'] ?? ''));
    $department = trim((string) ($input['departamento'] ?? ''));
    if ($title === '' || mb_strlen($title) > 200 || $description === '' || mb_strlen($description) > 10000) {
      throw new \InvalidArgumentException('Completa el título (máximo 200 caracteres) y la descripción (máximo 10.000).');
    }
    if (!in_array($theme, $options['themes'], true) || !in_array($department, $options['departments'], true)) {
      throw new \InvalidArgumentException('Selecciona un tema y un departamento válidos.');
    }
    $employees = array_column($options['employees'], null, 'employee_id');
    $activeEmployees = array_column(FuncionarioOptions::activeFuncionarios($this->db, $this->schema, 'employee', true), null, 'employee_id');
    $creator = $activeEmployees[(string) Auth::employeeId()] ?? null;
    $assignee = $employees[trim((string) ($input['id_empleado'] ?? ''))] ?? null;
    if (!$creator) throw new \InvalidArgumentException('El creador debe ser un funcionario activo.');
    if (!$assignee) throw new \InvalidArgumentException('Selecciona un responsable activo de los cargos habilitados en Configuración.');
    if (!filter_var($assignee['email'], FILTER_VALIDATE_EMAIL)) {
      throw new \InvalidArgumentException('El responsable no tiene un correo válido. Actualiza su ficha antes de asignarlo.');
    }
    // Contrato, copropiedad o ambos: la copropiedad puede radicar un caso general sin contrato.
    $contractId = (int) ($input['contract_id'] ?? 0);
    $communityId = (int) ($input['copropiedad_id'] ?? 0);
    $contract = null;
    if ($contractId > 0) {
      $contract = $this->db->getRow('SELECT * FROM `' . $this->db->table('jet_cct_contratos_arrendamiento') . '` WHERE `_ID` = ? LIMIT 1', [$contractId]) ?: null;
      if (!$contract) throw new \InvalidArgumentException('Selecciona un contrato existente.');
    }
    $community = null;
    if ($communityId > 0) {
      $community = $this->panelCopropiedad($communityId);
      if (!$community) throw new \InvalidArgumentException('Selecciona una copropiedad existente.');
    }
    if ($contract && $community && !$this->contractBelongsToCopropiedad($contract, $community)) {
      throw new \InvalidArgumentException('El contrato seleccionado no pertenece a esa copropiedad.');
    }
    // Sin contrato ni copropiedad: inmueble registrado, propietario con dirección a mano, o ambos a mano.
    $noContract = $contract || $community ? null : $this->panelNoContractCase($input);
    $notificationContract = $contract ?? [];
    if ($noContract) {
      $roles = is_array($input['notify_roles'] ?? null) ? $input['notify_roles'] : [];
      if (array_intersect($roles, ['arrendatario', 'copropiedad']) !== []) {
        throw new \InvalidArgumentException('Sin contrato solo se puede avisar al propietario.');
      }
      // Los avisos leen el propietario de estos datos (ficha o escritos a mano), sin buscar otra ficha por id.
      $notificationContract = ['contrato' => $noContract['label']] + array_intersect_key($noContract['fields'], array_flip(['propietario', 'correo_propietario', 'celular_propietario', 'indicativo_propietario']));
    }
    $notifications = new PanelCaseNotifications($this->db, $this->schema);
    $notificationPlan = $notifications->prepare($notificationContract, $assignee, $input, $community);
    $attachments = new PanelCaseAttachments();
    $attachments->validate($input);
    $tickets = $this->db->table('jet_cct_tickets');
    foreach (['imagenes', 'archivos'] as $field) {
      if (!empty($_FILES[$field]['name'][0]) && !$this->schema->columnExists($tickets, $field)) {
        throw new \RuntimeException('El esquema de casos no admite este tipo de adjunto.');
      }
    }
    // Queue initialization may run DDL: always prewarm before the business transaction.
    if (!(new SharedNotificationsBridge($this->db))->isAvailable()) {
      throw new \RuntimeException('La cola de notificaciones no está disponible. Intenta nuevamente.');
    }
    $stored = $attachments->store();
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      $contact = ['name' => $creator['name'], 'email' => $creator['email'], 'phone' => $creator['phone'], 'indicativo' => '+57', 'actor_id' => $creator['employee_id']];
      $responsible = ['nombre' => $assignee['name'], 'correo' => $assignee['email'], 'celular' => $assignee['phone'], 'id_empleado' => $assignee['employee_id']];
      $result = $this->insertTicket('funcionario', ['label' => 'Funcionario', 'medium' => 'Panel administrativo'], $theme, $department, $title, $description, $community ? ['copropiedad_record' => $community] : [], $contact, $responsible, $contract, null, $creator['employee_id']);
      if (empty($result['ok'])) throw new \RuntimeException('No se pudo guardar el caso.');
      $id = (int) $result['ticket_id'];
      $data = $this->schema->filterTableData($tickets, [
        'imagenes' => implode(',', array_column($stored['images'], 'url')),
        'archivos' => serialize($stored['documents']),
      ] + ($noContract['fields'] ?? []));
      if ($data !== []) $this->db->update($tickets, $data, ['_ID' => $id]);
      if ($contract) $this->insertPanelCaseHistory($id, $title, $creator, $assignee, $contract);
      elseif ($noContract && isset($noContract['fields']['id_inmueble_data'])) $this->insertPanelCaseHistory($id, $title, $creator, $assignee, $noContract['fields']);
      $recipients = array_merge([$assignee['email']], InternalNotificationRecipients::emailsForAction($this->db, 'nuevo_caso_panel'));
      $recipients = array_values(array_unique(array_map('strtolower', $recipients)));
      $recipients = \SCM\Support\InternalEmailCopies::plan($recipients,InternalNotificationRecipients::emailsForAction($this->db,'nuevo_caso_panel'))['to'];
      $content = '<p>Se creó el caso <b>#' . $id . '</b> en SKC SuCasa Inmobiliaria.</p>';
      $details = ['Título' => $title, 'Tema' => $theme, 'Departamento' => $department, 'Responsable' => $assignee['name']];
      if ($community) $details['Copropiedad'] = trim((string) ($community['copropiedad'] ?? '')) . (trim((string) ($community['nit'] ?? '')) !== '' ? ' · NIT ' . trim((string) $community['nit']) : '');
      if ($contract) {
        $details += ['Contrato' => $contract['contrato'] ?? '', 'Inmueble SIMI' => $contract['inmueble'] ?? '', 'Dirección' => $contract['direccion'] ?? ''];
      } elseif ($noContract) {
        $details += ['Contrato' => 'Sin contrato', 'Inmueble' => isset($noContract['fields']['id_inmueble']) ? 'Código web ' . $noContract['fields']['id_inmueble'] : 'No registrado', 'Dirección' => $noContract['fields']['direccion'] ?? '', 'Propietario' => $noContract['fields']['propietario'] ?? ''];
      } else {
        $details += ['Contrato' => 'Caso general de la copropiedad (sin contrato)', 'Dirección' => $community['direccion'] ?? ''];
      }
      $details['Creado por'] = $creator['name'];
      foreach ($details as $label => $value) {
        $content .= '<p><b>' . EmailTemplate::e($label) . ':</b> ' . EmailTemplate::e((string) $value) . '</p>';
      }
      $content .= '<p>' . nl2br(EmailTemplate::e($description)) . '</p><p>Adjuntos: ' . (count($stored['images']) + count($stored['documents'])) . '.</p>';
      $url = \SCM\Support\PublicCaseAccess::url($id, 'funcionario');
      $queued = $this->emailQueue->enqueue($recipients, 'Nuevo caso #' . $id . ': ' . $title, EmailTemplate::render('Nuevo caso asignado', $content, ['ticket_url' => $url]), [
        'source_module' => 'nuevo_caso_panel', 'dedupe_key' => 'nuevo_caso_panel:' . $id,
        'internal_action'=>'nuevo_caso_panel',
        'meta' => ['ticket_id' => $id, 'contract_id' => (int) ($contract['_ID'] ?? 0), 'copropiedad_id' => (int) ($community['_ID'] ?? 0), 'property_id' => (int) ($noContract['fields']['id_inmueble_data'] ?? 0), 'created_by_employee_id' => $creator['employee_id'], 'assigned_employee_id' => $assignee['employee_id']],
      ]);
      if ($queued !== count($recipients)) throw new \RuntimeException('No se pudieron encolar todos los correos. El caso no se guardó; intenta nuevamente.');
      $extra = $notifications->enqueue($notificationPlan, $id, $notificationContract, $title, $description, $theme, $creator, $recipients);
      $pdo->commit();
      $queued += $extra['email'];
      return ['ticket_id' => $id, 'queued' => $queued, 'whatsapp_queued' => $extra['whatsapp'], 'notification_details' => $extra['details'], 'message' => 'Caso #' . $id . ' creado. Correos encolados: ' . $queued . '. WhatsApp encolados: ' . $extra['whatsapp'] . '. ' . $extra['warning']];
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      $attachments->cleanup($stored);
      throw $e;
    }
  }

  public function panelCaseProperties(): \SCM\Support\PanelCaseProperties
  {
    return new \SCM\Support\PanelCaseProperties($this->db, $this->schema);
  }

  /**
   * Inmuebles registrados (código web, dirección o propietario) y propietarios, para casos sin contrato.
   * @return array{properties:list<array<string,mixed>>,owners:list<array<string,string>>}
   */
  public function searchPanelProperties(string $query): array
  {
    return $this->panelCaseProperties()->search($query);
  }

  /**
   * Caso de inmueble sin contrato (`case_scope`):
   * - inmueble: inmueble registrado (`property_id`) y el propietario de su ficha; si no tiene, propietario a mano.
   * - propietario: ficha de propietario (`owner_id`) y dirección a mano.
   * - manual: propietario y dirección a mano.
   * @return array{fields:array<string,string>,label:string}
   */
  private function panelNoContractCase(array $input): array
  {
    $scope = trim((string) ($input['case_scope'] ?? ''));
    $properties = $this->panelCaseProperties();
    if ($scope === 'inmueble') {
      $property = $properties->property((int) ($input['property_id'] ?? 0));
      if (!$property) throw new \InvalidArgumentException('Selecciona un inmueble registrado.');
      $owner = $properties->propertyOwner($property);
      $fields = $properties->ticketFields($property, $owner, $owner ? null : \SCM\Support\PanelCaseProperties::manualOwner($input));
      $code = trim((string) ($property['codigo'] ?? ''));
      return ['fields' => $fields, 'label' => 'Sin contrato · inmueble ' . ($code !== '' ? $code : '#' . $property['_ID'])];
    }
    if ($scope === 'propietario') {
      $owner = $properties->owner((int) ($input['owner_id'] ?? 0));
      if (!$owner) throw new \InvalidArgumentException('Selecciona un propietario registrado.');
      return ['fields' => $properties->ticketFields(null, $owner, null, \SCM\Support\PanelCaseProperties::manualAddress($input)), 'label' => 'Sin contrato · inmueble no registrado'];
    }
    if ($scope === 'manual') {
      $fields = $properties->ticketFields(null, null, \SCM\Support\PanelCaseProperties::manualOwner($input), \SCM\Support\PanelCaseProperties::manualAddress($input));
      return ['fields' => $fields, 'label' => 'Sin contrato · inmueble no registrado'];
    }
    throw new \InvalidArgumentException('Selecciona un contrato, una copropiedad, un inmueble o un propietario.');
  }

  private function insertPanelCaseHistory(int $id, string $title, array $creator, array $assignee, array $contract): void
  {
    $now = time();
    $base = ['cct_status' => 'publish', 'cct_author_id' => $creator['employee_id'], 'id_empleado' => $creator['employee_id'], 'id_ticket' => $id, 'fecha' => $now, 'cct_created' => date('Y-m-d H:i:s', $now), 'cct_modified' => date('Y-m-d H:i:s', $now)];
    $histories = [
      // Creation is an audit event for the property, not a consultant response.
      'jet_cct_historial_del_inmueble' => ['funcionario' => $creator['name'], 'observacion' => 'Caso creado desde el panel. Asignado a ' . $assignee['name'] . '. ' . $title, 'tipo_reporte' => 'Ticket', 'id_inmueble' => $contract['id_inmueble'] ?? '', 'id_inmueble_data' => $contract['id_inmueble_data'] ?? ''],
    ];
    foreach ($histories as $name => $fields) {
      $table = $this->db->table($name);
      if (!$this->schema->tableExists($table)) continue;
      $data = $this->schema->filterTableData($table, array_merge($base, $fields));
      if ($data !== []) $this->db->insert($table, $data);
    }
  }
}
