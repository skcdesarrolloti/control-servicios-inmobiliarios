<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\DeliveryReview\DeliveryReviewForm;
use SCM\Modules\Inventory\DeliveryProcessView;
use SCM\Modules\Inventory\InventoryBilling;
use SCM\Modules\Inventory\InventoryDraftStore;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Modules\Inventory\InventoryDuplicator;
use SCM\Modules\Inventory\InventoryVoiceAssistant;
use SCM\Modules\Inventory\InventoryInput;
use SCM\Modules\Inventory\InventorySchema;
use SCM\Modules\Inventory\InventorySuggestions;
use SCM\Modules\TicketCompletion\CompletionPolicy;
use SCM\Support\SchemaInspector;

/**
 * Inventario del inmueble nativo en los casos de entrega. Reemplaza los JetForm "Añadir inventario" y "Editar inventario"
 * y guarda en el mismo CCT. Un contrato puede tener varios inventarios cuando entrega más de un inmueble.
 */
trait HandlesInventoryActions
{
  public function ajax_handler_inventory(): void
  {
    $this->verifyCsrf();
    if (!$this->canUseDashboardAction('inventory_manage')) {
      $this->jsonFail('No tienes permiso para gestionar inventarios.');
    }
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    $operation = trim((string) ($_POST['operation'] ?? 'read'));
    try {
      if (!$this->canAccessInventoryCase($ticketId)) {
        http_response_code(403);
        $this->jsonFail('No tienes permiso para gestionar el inventario de este caso.');
      }
      $inventoryId = (int) ($_POST['review_id'] ?? 0);
      $this->inventoryGuardReceipt($this->inventoryContext($ticketId), $operation, $inventoryId);
      $result = [];
      $mode = 'list';
      if ($operation === 'create') {
        $result = $this->inventoryCreate($ticketId);
      } elseif ($operation === 'update') {
        $result = $this->inventoryUpdate($ticketId, $inventoryId);
      } elseif ($operation === 'delete') {
        if (!$this->canUseDashboardAction('inventory_delete')) {
          $this->jsonFail('No tienes permiso para eliminar inventarios.');
        }
        $result = $this->inventoryDelete($ticketId, $inventoryId);
      } elseif (in_array($operation, ['sign_form', 'sign_send', 'sign_void'], true)) {
        // Firma propia (antes JetForm "Enviar inventario" + Make). Solo el inventario de la entrega.
        $context = $this->inventoryContext($ticketId);
        if ($context['receipt']) {
          throw new \DomainException('El inventario anterior de un caso de recibo no se envía a firma.');
        }
        $sign = (array) $this->deliverySignatureOperation('inventario', $operation, $this->inventoryTarget($context, $inventoryId), $context['ticket']);
        if ($sign['form'] !== '') {
          $this->jsonOk(['html' => '<div class="scm-acta scm-corrective-review scm-preventive-review scm-inventory-review">' . $sign['form'] . '</div>']);
        }
        $result = $sign['result'];
      } elseif ($operation === 'new') {
        $mode = 'new';
      } elseif ($operation === 'edit') {
        $this->deliverySignatureGuardChange('inventario', $this->inventoryTarget($this->inventoryContext($ticketId), $inventoryId), 'editar');
        $mode = 'edit';
      } elseif ($operation === 'previous') {
        $this->jsonOk(['state' => $this->inventoryPreviousState($ticketId, (int) ($_POST['source_id'] ?? 0))]);
      } elseif ($operation !== 'read') {
        throw new \DomainException('Operación de inventario no válida.');
      }
      $context = $this->inventoryContext($ticketId);
      if ($mode === 'list' && $context['inventories'] === [] && $operation === 'read') {
        $mode = 'new';
      }
      $this->jsonOk($result + ['html' => $this->renderInventoryPanel($context, $mode, $inventoryId)]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  /** Autoguardado en servidor: una fila comprimida por funcionario, caso e inventario. */
  public function ajax_handler_inventory_draft(): void
  {
    $this->verifyCsrf();
    if (!$this->canUseDashboardAction('inventory_manage')) {
      $this->jsonFail('No tienes permiso para gestionar inventarios.');
    }
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    if (!$this->canAccessInventoryCase($ticketId)) {
      http_response_code(403);
      $this->jsonFail('No tienes permiso para este caso.');
    }
    $inventoryId = max(0, (int) ($_POST['review_id'] ?? 0));
    $store = new InventoryDraftStore($this->db);
    try {
      $employee = $this->inventoryDraftEmployee();
      $operation = (string) ($_POST['operation'] ?? 'get');
      if ($operation === 'save') {
        $this->jsonOk($store->save($employee, $ticketId, $inventoryId, (string) ($_POST['payload'] ?? ''), (int) ($_POST['revision'] ?? 0)));
      }
      if ($operation === 'delete') {
        $store->delete($employee, $ticketId, $inventoryId);
        $this->jsonOk(['status' => 'deleted']);
      }
      $this->jsonOk(['draft' => $store->get($employee, $ticketId, $inventoryId, self::inventoryLegacyDraftUser())]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  private function inventorySchema(): SchemaInspector
  {
    return new SchemaInspector($this->db);
  }

  /** Casos de entrega (como la revisión antes de la ocupación) y casos de recibo, para el inventario anterior. */
  private function canAccessInventoryCase(int $ticketId): bool
  {
    if ($this->canAccessDeliveryReview($ticketId)) {
      return true;
    }
    return Auth::isLoggedIn() && $ticketId > 0 && $this->canAccessDashboardTab('recibo')
      && $this->inventoryIsReceiptTicket($this->correctiveReviewTicket($ticketId));
  }

  /** @param array<string,mixed> $ticket */
  private function inventoryIsReceiptTicket(array $ticket): bool
  {
    $normalize = static function (string $value): string {
      $value = mb_strtolower(trim($value), 'UTF-8');
      return strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
    };
    $topic = $normalize((string) ($ticket['tema_ayuda'] ?? ''));
    if ($topic === '') {
      return false;
    }
    $topics = (array) (\SCM\App\SuCasaControlServiciosInmobiliarios::configuredGenericTicketTabDefinitions()['recibo']['temas'] ?? []);
    return in_array($topic, array_map(static fn($item): string => $normalize((string) $item), $topics), true);
  }

  /** @param array<string,mixed> $row */
  private function inventoryFromCase(array $row, int $ticketId): bool
  {
    return (int) ($row['id_ticket'] ?? 0) === $ticketId;
  }

  /**
   * En un caso de recibo solo se crea el inventario si el contrato no tiene ninguno, y solo se editan o eliminan los
   * creados desde ese mismo caso: el de la entrega se gestiona en su caso.
   *
   * @param array<string,mixed> $context
   */
  private function inventoryGuardReceipt(array $context, string $operation, int $inventoryId): void
  {
    if (!$context['receipt']) {
      return;
    }
    $ticketId = (int) ($context['ticket']['_ID'] ?? 0);
    if (in_array($operation, ['new', 'create'], true) && $context['inventories'] !== []) {
      throw new \DomainException('El contrato ya tiene inventario #' . $context['inventories'][0]['_ID'] . '. En los casos de recibo solo se crea cuando el contrato no tiene.');
    }
    if (in_array($operation, ['edit', 'update', 'delete'], true) && !$this->inventoryFromCase($this->inventoryTarget($context, $inventoryId), $ticketId)) {
      throw new \DomainException('Este inventario se gestiona desde el caso de entrega donde se creó.');
    }
  }

  /** @return array{ticket:array<string,mixed>,contract:array<string,mixed>,property:array<string,mixed>,inventories:list<array<string,mixed>>,receipt:bool} */
  private function inventoryContext(int $ticketId): array
  {
    $ticket = $this->correctiveReviewTicket($ticketId);
    if (!$ticket) {
      throw new \DomainException('No se encontró el caso seleccionado.');
    }
    $contract = $this->correctiveReviewContract($ticket);
    $property = $this->correctiveReviewProperty($ticket, $contract);
    $table = $this->db->table('jet_cct_inventario');
    $contractId = $this->correctiveReviewDigits($contract['_ID'] ?? ($ticket['id_contrato'] ?? ''));
    $where = '`id_ticket` = ?' . ($contractId !== '' ? ' OR `id_contrato` = ?' : '');
    $args = $contractId !== '' ? [(string) $ticketId, $contractId] : [(string) $ticketId];
    $inventories = $this->db->getResults("SELECT * FROM `{$table}` WHERE ({$where}) AND COALESCE(`cct_status`, 'publish') = 'publish' ORDER BY `_ID` ASC", $args);
    return ['ticket' => $ticket, 'contract' => $contract, 'property' => $property, 'inventories' => $inventories, 'receipt' => $this->inventoryIsReceiptTicket($ticket)];
  }

  /** @param array<string,mixed> $context @return array<string,mixed> */
  private function inventoryTarget(array $context, int $inventoryId): array
  {
    foreach ($context['inventories'] as $row) {
      if ((int) ($row['_ID'] ?? 0) === $inventoryId) {
        return $row;
      }
    }
    throw new \DomainException('El inventario no pertenece a este caso o ya no existe.');
  }

  /** @return array<string,mixed> */
  private function inventoryConfig(): array
  {
    $table = $this->db->table('jet_cct_confi_sistema');
    $placeholders = implode(',', array_fill(0, count(InventoryBilling::CONFIG_KEYS), '?'));
    $config = [];
    foreach ($this->db->getResults("SELECT `funcion`, `valor` FROM `{$table}` WHERE `funcion` IN ({$placeholders}) ORDER BY `_ID`", InventoryBilling::CONFIG_KEYS) as $row) {
      $config[(string) $row['funcion']] = $row['valor'] ?? '';
    }
    return $config;
  }

  /** @return array{types:list<string>,categories:list<string>} */
  private function inventoryOptions(): array
  {
    return [
      'types' => DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_TYPE) ?: ['Nuevo', 'Anterior'],
      'categories' => DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_CATEGORY) ?: ['No amoblado', 'Amoblado'],
      'electrical' => DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_ELECTRICAL),
    ];
  }

  /** @return array<string,mixed> */
  private function inventoryInputFromRequest(bool $requirePhotos): array
  {
    $payload = json_decode((string) ($_POST['payload'] ?? ''), true);
    if (!is_array($payload)) {
      throw new \DomainException('No se recibieron los datos del inventario.');
    }
    return InventoryInput::parse($payload, $this->inventoryOptions(), $requirePhotos);
  }

  /** @return array<string,mixed> */
  private function inventoryCreate(int $ticketId): array
  {
    $schema = $this->inventorySchema();
    $table = $this->db->table('jet_cct_inventario');
    $context = $this->inventoryContext($ticketId);
    $ticket = $context['ticket'];
    $contract = $context['contract'];
    $property = $context['property'];
    $this->correctiveReviewValidateContext($ticket, $contract, $property);
    $receipt = $context['receipt'];
    $input = $this->inventoryInputFromRequest(true);
    $columns = $input['columns'];
    // Tipo de negocio y destinación no se editan en el inventario: vienen del inmueble, del caso o del contrato.
    $columns = array_replace($columns, $this->inventoryBusinessFields($context));
    if ($receipt) {
      // Recibo de un contrato sin inventario: queda como Anterior, sin cobro y fuera de los anexos.
      $columns['tipo_inventario'] = InventorySchema::PREVIOUS_TYPE;
    }
    // El primer inventario es el del inmueble del contrato; los siguientes son de otros inmuebles entregados en el mismo contrato.
    $principalId = $this->correctiveReviewDigits($contract['id_inventario'] ?? '');
    $isAdditional = $principalId !== '' && $this->inventoryExists($principalId, $context['inventories']);

    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $branch = $this->preventiveReviewBranch($ticket, $contract);
    $first = fn(array $values): string => $this->correctiveReviewFirstText($values);
    $postId = $isAdditional ? '' : $this->correctiveReviewDigits($first([$ticket['id_inmueble'] ?? '', $contract['id_inmueble'] ?? '']));
    $reviewId = (string) (array_reverse($this->correctiveReviewSplitIds((string) ($ticket['id_revision_entrega'] ?? '')))[0] ?? '');

    $data = [
      'cct_status' => 'publish',
      'cct_author_id' => $employeeId,
      'cct_created' => $nowSql,
      'cct_modified' => $nowSql,
      'fecha' => $now,
      'fecha_entrega' => $now,
      'arrendador' => 'SKC SuCasa Inmobiliaria',
      'se_envio' => 'No',
      'incluir_anexos' => $receipt ? 'No' : 'Si',
      'creador' => $actor['name'] ?? Auth::user(),
      'email_creador' => $actor['email'] ?? '',
      'celular_creador' => $actor['phone'] ?? '',
      'id_empleado' => $employeeId,
      'coordinador' => $branch['nombre_contractual'] ?? '',
      'email_coordinador' => $branch['correo_contractual'] ?? '',
      'celular_coordinador' => $branch['celular_contractual'] ?? '',
      'sucursal' => $first([$ticket['id_sucursal'] ?? '', $contract['sucursal'] ?? '', $property['sucursal'] ?? '']),
      'id_ticket' => (string) $ticketId,
      'id_inmueble' => $postId,
      'id_contrato' => $this->correctiveReviewDigits($first([$contract['_ID'] ?? '', $ticket['id_contrato'] ?? ''])),
      'id_revision_entrega' => $reviewId,
      'id_propietario' => $first([$ticket['id_propietario'] ?? '', $contract['id_propietario'] ?? '']),
      'id_arrendatario' => $first([$ticket['id_arrendatario'] ?? '', $contract['id_arrendatario'] ?? '']),
      'propietario' => $first([$contract['propietario'] ?? '', $ticket['propietario'] ?? '']),
      'correo_propietario' => $first([$contract['correo_propietario'] ?? '', $ticket['correo_propietario'] ?? '']),
      'celular_propietario' => $first([$contract['celular_propietario'] ?? '', $ticket['celular_propietario'] ?? '']),
      'id_estudio_aseguradora' => $first([$ticket['id_estudio_aseguradora'] ?? '', $contract['id_estudio_aseguradora'] ?? '']),
      'numero_solicitud' => $first([$ticket['numero_solicitud'] ?? '', $contract['numero_solicitud'] ?? '']),
    ] + $columns;

    $pdo = $this->db->pdo();
    $reportNote = '';
    try {
      $pdo->beginTransaction();
      $insert = $schema->filterTableData($table, $data);
      if (!$this->db->insert($table, $insert)) {
        throw new \DomainException('No fue posible guardar el inventario.');
      }
      $inventoryId = (int) $this->db->lastInsertId();
      if ($inventoryId <= 0) {
        throw new \DomainException('El inventario se guardó sin identificador válido.');
      }
      if (!$isAdditional) {
        $this->inventorySyncPrincipal($schema, $inventoryId, $columns, $ticket, $contract, $actor, $now, $receipt);
      }
      if ($receipt) {
        $this->inventoryHistory($schema, $ticketId, $inventoryId, $actor, $employeeId, 'Se registró el inventario anterior #' . $inventoryId . ' del inmueble porque el contrato no tenía inventario.', $postId, 'Se registró el inventario anterior #' . $inventoryId . ' del inmueble en el proceso de recibo.');
      } elseif ((string) $columns['tipo_inventario'] === InventorySchema::NEW_TYPE) {
        $this->inventoryHistory($schema, $ticketId, $inventoryId, $actor, $employeeId, 'Se ha elaborado el inventario antes de la ocupación de acuerdo al proceso de entrega. Procederemos a enviarlo al momento de la entrega.', $postId, 'Se ha realizado el inventario inicial a su inmueble.');
        $reportNote = $this->inventoryCreateReport($schema, $inventoryId, $insert + $data, $input['with_transport'], $ticket, $actor, $employeeId, $reviewId, $now, $nowSql);
      }
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      if ($error instanceof \DomainException) {
        throw $error;
      }
      error_log('[inventario] create ticket #' . $ticketId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible guardar el inventario.');
    }
    $this->inventoryClearDraft($ticketId, 0);
    $this->inventoryLearnOptions();
    $this->inventoryNotify('inventario_creado', $inventoryId, $insert + $data, $ticket, $actor, $reportNote);
    return ['message' => 'Inventario #' . $inventoryId . ' guardado.' . $reportNote, 'review_id' => (string) $inventoryId];
  }

  /** @param list<array<string,mixed>> $inventories */
  private function inventoryExists(string $id, array $inventories): bool
  {
    foreach ($inventories as $row) {
      if ((string) ($row['_ID'] ?? '') === $id) {
        return true;
      }
    }
    return false;
  }

  /**
   * Lo que hacía el JetForm con el contrato, el caso y la ficha del inmueble. Solo aplica al inventario principal.
   *
   * @param array<string,mixed> $columns @param array<string,mixed> $ticket @param array<string,mixed> $contract @param array<string,mixed> $actor
   */
  private function inventorySyncPrincipal(SchemaInspector $schema, int $inventoryId, array $columns, array $ticket, array $contract, array $actor, int $now, bool $receipt = false): void
  {
    $contractTable = $this->db->table('jet_cct_contratos_arrendamiento');
    $contractId = (int) ($contract['_ID'] ?? 0);
    if ($contractId > 0 && $schema->tableExists($contractTable)) {
      $update = array_intersect_key($columns, array_flip(['direccion', 'arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'delegado', 'correo_delegado', 'celular_delegado', 'luz', 'agua', 'gas', 'medidor_luz', 'medidor_agua', 'medidor_gas', 'tiene_delegado', 'registro_fotografico', 'servicios_publicos', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'fecha_linderos', 'conjunto_lin', 'torre_lin', 'inmueble_lin', 'parqueadero_lin', 'deposito_lin', 'acuerdos_precontractuales', 'acuerdos_precontractuales_pro', 'acuerdos_precontractuales_inm', 'acuerdos_precontractuales_arre', 'acuerdos_precontractuales_ext', 'acuerdos_precontractuales_co']));
      // Solo un enlace real reemplaza el registro fotográfico del contrato (no "No asignado").
      if (!\SCM\Support\PhotoRecordLink::isUrl((string) ($update['registro_fotografico'] ?? ''))) {
        unset($update['registro_fotografico']);
      }
      $update['documento_arrendatario'] = (string) ($columns['cedula_arrendatario'] ?? '');
      $update['documento_delegado'] = (string) ($columns['cedula_delegado'] ?? '');
      // Con el acta de entrega ya registrada, el arrendatario, el delegado, los servicios, el parqueadero, el depósito y
      // los acuerdos del contrato son los del acta (más recientes): editar el inventario no los devuelve a los suyos.
      if ($inventoryId === 0 && trim((string) ($contract['id_acta_entrega'] ?? '')) !== '' && trim((string) ($contract['id_acta_entrega'] ?? '')) !== '0') {
        $update = array_diff_key($update, array_flip(['arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'documento_arrendatario', 'tiene_delegado', 'delegado', 'correo_delegado', 'celular_delegado', 'documento_delegado', 'servicios_publicos', 'luz', 'agua', 'gas', 'medidor_luz', 'medidor_agua', 'medidor_gas', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'acuerdos_precontractuales', 'acuerdos_precontractuales_pro', 'acuerdos_precontractuales_inm', 'acuerdos_precontractuales_arre', 'acuerdos_precontractuales_ext', 'acuerdos_precontractuales_co']));
      }
      if ($inventoryId > 0) {
        $update['id_inventario'] = (string) $inventoryId;
      }
      $update = $schema->filterTableData($contractTable, $update);
      if ($update) {
        $this->db->update($contractTable, $update, ['_ID' => $contractId]);
      }
    }
    if ($inventoryId > 0) {
      $ticketTable = $this->db->table('jet_cct_tickets');
      // Mismo cambio del JetForm con el estado vigente: los "En ejecucion por …" se retiraron (docs/ejecutado-caso.md).
      // En un caso de recibo el inventario anterior no avanza el caso: solo se vincula.
      $ticketUpdate = $schema->filterTableData($ticketTable, $receipt ? [
        'id_inventario' => (string) $inventoryId,
        'estado_inventario' => 'Si',
        'fecha_actualizacion' => $now,
      ] : [
        'id_inventario' => (string) $inventoryId,
        'estado_inventario' => 'Si',
        'estado_administrativo' => CompletionPolicy::EXECUTION_STATE,
        'fecha_actualizacion' => $now,
        'nombre_empleado' => $actor['name'] ?? Auth::user(),
        'correo_empleado' => $actor['email'] ?? '',
        'celular_empleado' => $actor['phone'] ?? '',
      ]);
      if ($ticketUpdate) {
        $this->db->update($ticketTable, $ticketUpdate, ['_ID' => (int) ($ticket['_ID'] ?? 0)]);
      }
    }
    $postId = (int) $this->correctiveReviewDigits($this->correctiveReviewFirstText([$ticket['id_inmueble'] ?? '', $contract['id_inmueble'] ?? '']));
    if ($postId > 0) {
      $meta = [
        'direccion-fisica' => (string) ($columns['direccion'] ?? ''), 'luz' => (string) ($columns['luz'] ?? ''), 'agua' => (string) ($columns['agua'] ?? ''), 'gas' => (string) ($columns['gas'] ?? ''),
        'tiene-parqueadero' => (string) ($columns['tiene_parqueadero'] ?? ''), 'tipo-parqueadero' => (string) ($columns['tipo_parqueadero'] ?? ''), 'parqueaderos' => (string) ($columns['parqueaderos'] ?? ''),
        'parqueadero' => (string) ($columns['numero_parqueadero'] ?? ''), 'tiene-deposito' => (string) ($columns['tiene_deposito'] ?? ''), 'depositos' => (string) ($columns['depositos'] ?? ''),
        'servicios-publicos' => DeliveryReviewForm::values($columns['servicios_publicos'] ?? ''),
      ];
      if ($inventoryId > 0) {
        $meta['id_inventario'] = (string) $inventoryId;
      }
      foreach ($meta as $key => $value) {
        $this->deliveryReviewSetPostMeta($postId, $key, $value);
      }
    }
  }

  /**
   * Reporte administrativo del inventario tipo Nuevo: tarifa vigente, doble si es amoblado o de varios pisos, máximo 2 por caso.
   *
   * @param array<string,mixed> $inventory @param array<string,mixed> $ticket @param array<string,mixed> $actor
   */
  private function inventoryCreateReport(SchemaInspector $schema, int $inventoryId, array $inventory, bool $withTransport, array $ticket, array $actor, string $employeeId, string $reviewId, int $now, string $nowSql): string
  {
    $table = $this->db->table('jet_cct_reportes_administrativos');
    if (!$schema->tableExists($table)) {
      return '';
    }
    $ticketId = (int) ($ticket['_ID'] ?? 0);
    $count = (int) $this->db->getVar("SELECT COUNT(*) FROM `{$table}` WHERE `id_ticket` = ? AND `categoria` = ? AND NOT " . \SCM\Modules\AdministrativeReports\AdministrativeReportsService::transportOnlySql(), [(string) $ticketId, InventoryBilling::REPORT_CATEGORY]);
    if ($count >= InventoryBilling::MAX_REPORTS_PER_CASE) {
      return ' No se generó reporte administrativo: el caso ya tiene ' . InventoryBilling::MAX_REPORTS_PER_CASE . '.';
    }
    $amounts = InventoryBilling::amounts($this->inventoryConfig(), (string) ($inventory['categoria_inventario'] ?? ''), $inventory['cantidad_pisos'] ?? 1, $withTransport, $inventory['cantidad_habitaciones'] ?? 0);
    if ($amounts['base'] <= 0) {
      throw new \DomainException('No se pudo calcular la tarifa del servicio. Revisa salario, días de trabajo y porcentaje en la configuración del sistema.');
    }
    $text = static fn(string $key): string => trim((string) ($inventory[$key] ?? ''));
    $payload = $schema->filterTableData($table, [
      'cct_status' => 'publish',
      'cct_author_id' => $employeeId,
      'cct_created' => $nowSql,
      'cct_modified' => $nowSql,
      'id_ticket' => (string) $ticketId,
      'id_empleado' => $employeeId,
      'creador' => $actor['name'] ?? Auth::user(),
      'fecha' => $now,
      'fecha_revision' => $now,
      'fecha_ticket' => trim((string) ($ticket['fecha'] ?? '')),
      'fue_pagado' => 'No',
      'exportado' => 'No',
      'categoria' => InventoryBilling::REPORT_CATEGORY,
      'descripcion' => InventoryBilling::description($text('contrato'), $text('numero_solicitud')),
      'valor' => (string) $amounts['total'],
      'transporte' => (string) $amounts['transporte'],
      'valor_mantenimiento' => (string) $amounts['servicio'],
      'valor_revision' => (string) $amounts['servicio'],
      'sucursal' => $text('sucursal'),
      'contrato' => $text('contrato'),
      'inmueble' => $text('inmueble'),
      'arrendatario' => $text('arrendatario'),
      'id_contrato' => $text('id_contrato'),
      'id_inmueble' => $text('id_inmueble'),
      'id_rev_entrega' => $reviewId,
      'id_estudio_aseguradora' => $text('id_estudio_aseguradora'),
      'numero_solicitud' => $text('numero_solicitud'),
    ]);
    if (!$this->db->insert($table, $payload)) {
      throw new \DomainException('No fue posible crear el reporte administrativo del inventario.');
    }
    $reportId = (int) $this->db->lastInsertId();
    $inventoryTable = $this->db->table('jet_cct_inventario');
    $link = $schema->filterTableData($inventoryTable, ['id_reporte_administrativo' => (string) $reportId, 'reporte_realizado' => 'Si']);
    if ($link) {
      $this->db->update($inventoryTable, $link, ['_ID' => $inventoryId]);
    }
    $ticketTable = $this->db->table('jet_cct_tickets');
    // El contador del caso suma este reporte a los que ya tenía (acta, cobro manual…); antes se reescribía con los del
    // inventario y borraba los demás.
    $current = (int) $this->db->getVar("SELECT `reportes` FROM `{$ticketTable}` WHERE `_ID` = ? LIMIT 1", [$ticketId]);
    $ticketUpdate = $schema->filterTableData($ticketTable, ['reportes' => (string) (max($current, $count) + 1), 'tuvo_reporte' => 'Si']);
    if ($ticketUpdate) {
      $this->db->update($ticketTable, $ticketUpdate, ['_ID' => $ticketId]);
    }
    return ' Reporte administrativo #' . $reportId . ' por ' . $this->format_cop_currency($amounts['total']) . ($amounts['doble'] ? ' (servicio doble)' : '') . '.';
  }

  /** @return array<string,mixed> */
  private function inventoryUpdate(int $ticketId, int $inventoryId): array
  {
    $schema = $this->inventorySchema();
    $table = $this->db->table('jet_cct_inventario');
    $context = $this->inventoryContext($ticketId);
    $row = $this->inventoryTarget($context, $inventoryId);
    $this->deliverySignatureGuardChange('inventario', $row, 'editar');
    if (!hash_equals((string) ($row['cct_modified'] ?? ''), (string) ($_POST['version'] ?? ''))) {
      throw new \DomainException('Otro funcionario modificó este inventario mientras lo editabas. Vuelve a abrirlo; tu borrador sigue guardado.');
    }
    $input = $this->inventoryInputFromRequest(false);
    $columns = $input['columns'];
    // Tipo de negocio y destinación no se editan en el inventario: queda lo que ya tenía.
    unset($columns['tipo_negocio'], $columns['destinacion']);
    if ($context['receipt']) {
      $columns['tipo_inventario'] = InventorySchema::PREVIOUS_TYPE;
    }
    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $nowSql = date('Y-m-d H:i:s', max($now, (strtotime((string) ($row['cct_modified'] ?? '')) ?: 0) + 1));
    $pdo = $this->db->pdo();
    $reportNote = '';
    try {
      $pdo->beginTransaction();
      $this->db->update($table, $schema->filterTableData($table, ['cct_modified' => $nowSql, 'id_empleado' => $employeeId] + $columns), ['_ID' => $inventoryId]);
      if ((string) ($context['contract']['id_inventario'] ?? '') === (string) $inventoryId) {
        $this->inventorySyncPrincipal($schema, 0, $columns, $context['ticket'], $context['contract'], $actor, $now, $context['receipt']);
      }
      $reportNote = $this->inventoryAdjustReport($schema, $row, $columns, $input['with_transport'], $nowSql);
      $this->inventoryHistory($schema, $ticketId, $inventoryId, $actor, $employeeId, 'Se ha editado el inventario #' . $inventoryId . '.', '', '');
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      if ($error instanceof \DomainException) {
        throw $error;
      }
      error_log('[inventario] update #' . $inventoryId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible actualizar el inventario.');
    }
    $this->inventoryClearDraft($ticketId, $inventoryId);
    $this->inventoryLearnOptions();
    return ['message' => 'Inventario #' . $inventoryId . ' actualizado.' . $reportNote . $this->deliverySignatureResendAfterEdit('inventario', $inventoryId, (array) $context['ticket']), 'review_id' => (string) $inventoryId];
  }

  /**
   * Recalcula el reporte si cambió lo que define el cobro. Uno ya exportado o pagado no se toca.
   *
   * @param array<string,mixed> $row @param array<string,mixed> $columns
   */
  private function inventoryAdjustReport(SchemaInspector $schema, array $row, array $columns, bool $withTransport, string $nowSql): string
  {
    $reportId = (int) ($row['id_reporte_administrativo'] ?? 0);
    $table = $this->db->table('jet_cct_reportes_administrativos');
    if ($reportId <= 0 || !$schema->tableExists($table)) {
      return '';
    }
    $report = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$reportId]);
    if (!$report) {
      return '';
    }
    $amounts = InventoryBilling::amounts($this->inventoryConfig(), (string) ($columns['categoria_inventario'] ?? ''), $columns['cantidad_pisos'] ?? 1, $withTransport, $columns['cantidad_habitaciones'] ?? 0);
    if ((int) ($report['valor'] ?? 0) === $amounts['total'] || $amounts['base'] <= 0) {
      return '';
    }
    if (strcasecmp((string) ($report['exportado'] ?? ''), 'Si') === 0 || strcasecmp((string) ($report['fue_pagado'] ?? ''), 'Si') === 0) {
      return ' El reporte administrativo #' . $reportId . ' ya fue exportado o pagado, por eso no se recalculó.';
    }
    $this->db->update($table, $schema->filterTableData($table, [
      'valor' => (string) $amounts['total'], 'transporte' => (string) $amounts['transporte'],
      'valor_mantenimiento' => (string) $amounts['servicio'], 'valor_revision' => (string) $amounts['servicio'], 'cct_modified' => $nowSql,
    ]), ['_ID' => $reportId]);
    return ' Reporte administrativo #' . $reportId . ' recalculado a ' . $this->format_cop_currency($amounts['total']) . '.';
  }

  /**
   * Lo escrito con «+ Otros» en «Agregar rápido» (payload.nuevos) se agrega al glosario de JetEngine del espacio para que
   * la próxima vez salga, bien escrito (primera letra en mayúscula). Solo lo que sigue en el inventario. Un fallo aquí no
   * deshace lo guardado.
   */
  private function inventoryLearnOptions(): void
  {
    $payload = json_decode((string) ($_POST['payload'] ?? ''), true);
    if (!is_array($payload) || !is_array($payload['nuevos'] ?? null)) {
      return;
    }
    $sections = InventorySchema::sections();
    foreach ($payload['nuevos'] as $key => $values) {
      $glossary = (int) ($sections[$key]['glossary'] ?? 0);
      if ($glossary <= 0 || !is_array($values)) {
        continue;
      }
      $rows = is_array($payload['sections'][$key]['rows'] ?? null) ? $payload['sections'][$key]['rows'] : [];
      $present = array_map(static fn($row): string => DeliveryReviewForm::optionKey(is_array($row) ? (string) ($row['d'] ?? '') : ''), $rows);
      $keep = array_values(array_filter($values, static fn($value): bool => is_string($value) && in_array(DeliveryReviewForm::optionKey($value), $present, true)));
      try {
        DeliveryReviewForm::addGlossaryOptions($this->db, $glossary, array_slice($keep, 0, 10));
      } catch (\Throwable $error) {
        error_log('[inventario] glosario ' . $glossary . ': ' . $error->getMessage());
      }
    }
  }

  /** @return array<string,mixed> */
  private function inventoryDelete(int $ticketId, int $inventoryId): array
  {
    $schema = $this->inventorySchema();
    $table = $this->db->table('jet_cct_inventario');
    $context = $this->inventoryContext($ticketId);
    $row = $this->inventoryTarget($context, $inventoryId);
    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $nowSql = date('Y-m-d H:i:s');
    // Un inventario que ya está en un acta de entrega no se elimina: el acta, su PDF y sus correos lo enlazan.
    $actas = $this->db->table('jet_cct_actas_de_entrega');
    if ($schema->tableExists($actas)) {
      $actId = (int) $this->db->getVar("SELECT `_ID` FROM `{$actas}` WHERE `id_inventario` = ? AND COALESCE(`cct_status`, 'publish') <> 'trash' ORDER BY `_ID` DESC LIMIT 1", [(string) $inventoryId]);
      if ($actId > 0) throw new \DomainException('El inventario #' . $inventoryId . ' ya está en el acta de entrega #' . $actId . ': no se puede eliminar, porque el acta y su PDF lo enlazan. Si tiene un error, edítalo.');
    }
    // Firmado no se elimina; enviado a firma, primero se anula el envío (el enlace deja de servir).
    $note = $this->deliverySignatureWithdrawBeforeDelete('inventario', $row);
    $trash = ['cct_status' => 'trash', 'cct_modified' => $nowSql] + ($note !== '' ? ['estado_firma' => \SCM\Modules\DeliverySignature\DeliverySignature::WITHDRAWN] : []);
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      $this->db->update($table, $schema->filterTableData($table, $trash), ['_ID' => $inventoryId]);
      // Si era el principal, otro inventario vigente del contrato toma su lugar.
      $remaining = array_values(array_filter($context['inventories'], static fn(array $item): bool => (int) ($item['_ID'] ?? 0) !== $inventoryId));
      $next = $remaining !== [] ? (string) $remaining[count($remaining) - 1]['_ID'] : '';
      $contractTable = $this->db->table('jet_cct_contratos_arrendamiento');
      if ((string) ($context['contract']['id_inventario'] ?? '') === (string) $inventoryId && $schema->tableExists($contractTable)) {
        $this->db->update($contractTable, $schema->filterTableData($contractTable, ['id_inventario' => $next]), ['_ID' => (int) $context['contract']['_ID']]);
      }
      if ((string) ($context['ticket']['id_inventario'] ?? '') === (string) $inventoryId) {
        $ticketTable = $this->db->table('jet_cct_tickets');
        $this->db->update($ticketTable, $schema->filterTableData($ticketTable, ['id_inventario' => $next, 'estado_inventario' => $next !== '' ? 'Si' : '']), ['_ID' => $ticketId]);
      }
      $reportId = (int) ($row['id_reporte_administrativo'] ?? 0);
      $reports = $this->db->table('jet_cct_reportes_administrativos');
      if ($reportId > 0 && $schema->tableExists($reports)) {
        $report = $this->db->getRow("SELECT `exportado`, `fue_pagado` FROM `{$reports}` WHERE `_ID` = ? LIMIT 1", [$reportId]);
        if ($report && strcasecmp((string) ($report['exportado'] ?? ''), 'Si') !== 0 && strcasecmp((string) ($report['fue_pagado'] ?? ''), 'Si') !== 0) {
          $this->db->delete($reports, ['_ID' => $reportId]);
          $note .= ' Se eliminó su reporte administrativo #' . $reportId . '.';
        } elseif ($report) {
          $note .= ' Su reporte administrativo #' . $reportId . ' ya fue exportado o pagado y se conserva.';
        }
      }
      $this->inventoryHistory($schema, $ticketId, $inventoryId, $actor, $employeeId, 'Se ha eliminado el inventario #' . $inventoryId . ' del caso.' . $note, trim((string) ($row['id_inmueble'] ?? '')), 'Se eliminó el inventario #' . $inventoryId . ' del inmueble.');
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      error_log('[inventario] delete #' . $inventoryId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible eliminar el inventario.');
    }
    $this->inventoryClearDraft($ticketId, $inventoryId);
    return ['message' => 'Inventario #' . $inventoryId . ' eliminado.' . $note];
  }

  /**
   * Correos de Notificaciones internas → Entregas (inventario registrado; editarlo o eliminarlo no avisa: queda en el historial). Solo a los funcionarios
   * configurados en el evento; sin destinatarios no se envía nada. Un fallo aquí no deshace lo guardado.
   *
   * @param array<string,mixed> $inventory @param array<string,mixed> $ticket @param array<string,mixed> $actor
   */
  private function inventoryNotify(string $event, int $inventoryId, array $inventory, array $ticket, array $actor, string $note): int
  {
    try {
      $configured = $this->correctiveReviewInternalEmailRecipients($event);
      $recipients = $this->correctiveReviewUniqueEmailRecipients(array_map(static fn(array $item): array => $item + ['role' => 'funcionario_configurado'], $configured));
      $copies = array_column($configured, 'email');
      $recipients = \SCM\Support\InternalEmailCopies::recipients($recipients, $copies);
      if ($recipients === []) {
        return 0;
      }
      [$verb, $participle] = ['registró', 'registrado'];
      $text = static fn(string $key): string => trim((string) ($inventory[$key] ?? ''));
      $ticketLabel = trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) ($ticket['_ID'] ?? '');
      $contract = $text('contrato');
      $address = $text('direccion');
      $subject = 'Inventario ' . $participle . ($contract !== '' ? ' del contrato #' . $contract : '') . ($ticketLabel !== '' ? ' - caso #' . $ticketLabel : '');
      $actorName = trim((string) ($actor['name'] ?? '')) ?: 'Un funcionario';
      $e = static fn(string $value): string => \SCM\Support\EmailTemplate::e($value);
      $details = '<p style="margin:0;line-height:1.65;"><b>Tipo:</b> ' . $e($text('tipo_inventario') ?: InventorySchema::NEW_TYPE)
        . ($text('categoria_inventario') !== '' ? ' · <b>Categoría:</b> ' . $e($text('categoria_inventario')) : '')
        . ($text('cantidad_pisos') !== '' ? ' · <b>Pisos:</b> ' . $e($text('cantidad_pisos')) : '')
        . ($text('arrendatario') !== '' ? '<br><b>Arrendatario:</b> ' . $e($text('arrendatario')) : '')
        . (trim($note) !== '' ? '<br><b>Cobro:</b> ' . $e(trim($note)) : '') . '</p>';
      $url = self::signedInventoryPublicUrl($inventoryId);
      $queue = new \SCM\Support\EmailQueue($this->db);
      $queued = 0;
      foreach ($recipients as $recipient) {
        $name = trim((string) ($recipient['name'] ?? '')) ?: 'Usuario';
        $role = (string) ($recipient['role'] ?? 'destinatario');
        $content = '<p style="margin:0 0 16px;font-weight:600;">' . (count($copies) > 1 ? 'Apreciado equipo' : 'Apreciado(a) ' . $e($name)) . ':</p>'
          . '<p style="margin:0 0 14px;line-height:1.65;"><b>' . $e($actorName) . '</b> ' . $verb . ' el inventario #' . $inventoryId
          . ($contract !== '' ? ' del contrato <b>#' . $e($contract) . '</b>' : '') . ($address !== '' ? ', inmueble ubicado en <b>' . $e($address) . '</b>' : '') . '.</p>'
          . $details;
        $html = \SCM\Support\EmailTemplate::render($subject, $content, $url !== '' ? ['buttons' => [['url' => $url, 'label' => 'Ver inventario']]] : []);
        $queued += $queue->enqueue((string) $recipient['email'], $subject, $html, [
          'source_module' => 'inventario',
          'internal_action' => $event,
          'internal_cc' => $copies,
          'destination_name' => $name,
          'dedupe_key' => $event . ':' . $inventoryId . ':' . $role . ':' . strtolower((string) $recipient['email']),
          'payload' => ['inventory_url' => $url, 'reply_to' => (string) ($actor['email'] ?? '')],
          'meta' => ['event' => $event, 'role' => $role, 'id_inventario' => $inventoryId, 'id_ticket' => $ticketLabel, 'contrato' => $contract, 'actor' => $actorName],
        ]);
      }
      return $queued;
    } catch (\Throwable $error) {
      error_log('[inventario] notificaciones ' . $event . ' #' . $inventoryId . ': ' . $error->getMessage());
      return 0;
    }
  }

  private function inventoryHistory(SchemaInspector $schema, int $ticketId, int $inventoryId, array $actor, string $employeeId, string $ticketMessage, string $propertyId, string $propertyMessage): void
  {
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $common = ['cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'id_ticket' => (string) $ticketId, 'fecha' => $now, 'id_empleado' => $employeeId];
    $ticketTable = $this->db->table('jet_cct_historial_del_ticket');
    if ($schema->tableExists($ticketTable)) {
      $payload = $schema->filterTableData($ticketTable, $common + [
        'nombre' => $actor['name'] ?? Auth::user(), 'correo' => $actor['email'] ?? '', 'celular' => $actor['phone'] ?? '',
        'respuesta' => '<p>' . htmlspecialchars($ticketMessage, ENT_QUOTES, 'UTF-8') . '</p>', 'id_inventario' => (string) $inventoryId,
      ]);
      if ($payload) {
        $this->db->insert($ticketTable, $payload);
      }
    }
    $propertyTable = $this->db->table('jet_cct_historial_del_inmueble');
    if ($propertyMessage !== '' && $propertyId !== '' && $schema->tableExists($propertyTable)) {
      $payload = $schema->filterTableData($propertyTable, $common + [
        'id_inmueble' => $propertyId, 'tipo_reporte' => 'Revision de entrega', 'observacion' => $propertyMessage, 'funcionario' => $actor['name'] ?? Auth::user(),
      ]);
      if ($payload) {
        $this->db->insert($propertyTable, $payload);
      }
    }
  }

  private function inventoryClearDraft(int $ticketId, int $inventoryId): void
  {
    try {
      (new InventoryDraftStore($this->db))->delete($this->inventoryDraftEmployee(), $ticketId, $inventoryId);
    } catch (\Throwable $error) {
      error_log('[inventario] borrador: ' . $error->getMessage());
    }
  }

  /** Dueño del borrador en `scm_form_drafts`: el id_empleado real del funcionario, como en el panel comercial. */
  private function inventoryDraftEmployee(): string
  {
    return $this->correctiveReviewFirstText([Auth::employeeId(), Auth::userId()]);
  }

  /** Clave con la que la tabla anterior (`scm_inventory_drafts`) guardaba los borradores, para traerlos una vez. */
  private static function inventoryLegacyDraftUser(): string
  {
    return hash('sha256', 'inventario|' . (string) Auth::userId());
  }

  /** Elementos de otro inventario del mismo inmueble, para no empezar desde cero. @return array<string,mixed> */
  private function inventoryPreviousState(int $ticketId, int $sourceId): array
  {
    $context = $this->inventoryContext($ticketId);
    $allowed = $this->inventoryPreviousOptions($context);
    if (!isset($allowed[$sourceId])) {
      throw new \DomainException('Ese inventario no se puede usar como base para este caso.');
    }
    $row = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_inventario')}` WHERE `_ID` = ? LIMIT 1", [$sourceId]);
    $state = $this->inventoryState((array) $row);
    // Copia del inventario anterior: elementos, muebles, linderos y cómo es el inmueble (tipo, categoría, pisos,
    // habitaciones y baños por piso, tipos de espacio, parqueadero y depósito). Las partes, los servicios y los acuerdos
    // siguen siendo los del contrato del caso; el formulario solo llena con esto los linderos y el parqueadero vacíos.
    $data = array_intersect_key($state['data'], array_flip(['tipo_de_inmueble', 'categoria_inventario', 'cantidad_pisos', 'cantidad_habitaciones', 'cantidad_banos', 'habitacion_pisos', 'bano_pisos', 'tipos', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos']));
    return ['sections' => $state['sections'], 'furniture' => $state['furniture'], 'boundaries' => $state['boundaries'], 'data' => $data];
  }

  /** @param array<string,mixed> $context @return array<int,string> */
  private function inventoryPreviousOptions(array $context): array
  {
    // Inventarios anteriores del mismo inmueble: por su código web (id_inmueble) y, para los que no lo traen, por su
    // código SIMI. Incluye los hechos con el formulario anterior de WordPress (desde 2023).
    $property = $this->correctiveReviewDigits($this->correctiveReviewFirstText([$context['ticket']['id_inmueble'] ?? '', $context['contract']['id_inmueble'] ?? '']));
    $simi = $this->correctiveReviewDigits($this->correctiveReviewFirstText([$context['contract']['inmueble'] ?? '', $context['ticket']['inmueble'] ?? '']));
    $out = [];
    foreach ($context['inventories'] as $row) {
      $out[(int) $row['_ID']] = 'Inventario #' . $row['_ID'] . ' · este contrato';
    }
    $where = [];
    $args = [];
    if ($property !== '') {
      $where[] = '`id_inmueble` = ?';
      $args[] = $property;
    }
    if ($simi !== '') {
      $where[] = "(COALESCE(`id_inmueble`, '') IN ('', '0') AND `inmueble` = ?)";
      $args[] = $simi;
    }
    if ($where !== []) {
      $table = $this->db->table('jet_cct_inventario');
      $rows = $this->db->getResults("SELECT `_ID`, `fecha`, `cct_created`, `tipo_inventario`, `categoria_inventario`, `contrato` FROM `{$table}` WHERE (" . implode(' OR ', $where) . ") AND COALESCE(`cct_status`, 'publish') = 'publish' ORDER BY `_ID` DESC LIMIT 60", $args);
      foreach ($rows as $row) {
        if (isset($out[(int) $row['_ID']])) {
          continue;
        }
        $time = (int) ($row['fecha'] ?? 0) ?: (int) strtotime((string) ($row['cct_created'] ?? ''));
        $contract = trim((string) ($row['contrato'] ?? ''));
        $out[(int) $row['_ID']] = implode(' · ', array_filter([
          'Inventario #' . $row['_ID'],
          $time > 0 ? date('d/m/Y', $time) : 'sin fecha',
          trim((string) ($row['tipo_inventario'] ?? '')),
          trim((string) ($row['categoria_inventario'] ?? '')),
          $contract !== '' && DeliverySignature::assigned($contract) ? 'contrato #' . ltrim($contract, '#') : '',
        ]));
      }
    }
    return $out;
  }

  /** Inventario guardado → estado del formulario. @param array<string,mixed> $row @return array<string,mixed> */
  private function inventoryState(array $row): array
  {
    $data = [];
    foreach (['tipo_inventario', 'categoria_inventario', 'contrato', 'inmueble', 'direccion', 'tipo_de_inmueble', 'registro_fotografico', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'arrendatario', 'cedula_arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'tiene_delegado', 'delegado', 'cedula_delegado', 'correo_delegado', 'celular_delegado', 'cantidad_habitaciones', 'cantidad_banos', 'observaciones', 'luz', 'agua', 'gas', 'medidor_luz', 'medidor_agua', 'medidor_gas'] as $key) {
      $data[$key] = html_entity_decode(trim((string) ($row[$key] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    foreach (InventorySchema::agreements() as $column) {
      $data[$column] = trim((string) ($row[$column] ?? ''));
    }
    if (str_starts_with($data['tipo_de_inmueble'], 'a:')) {
      $data['tipo_de_inmueble'] = '';
    }
    $data['cantidad_pisos'] = (string) InventorySchema::floors($row['cantidad_pisos'] ?? 1);
    $ts = (int) ($row['fecha_linderos'] ?? 0);
    $data['fecha_linderos'] = $ts > 0 ? date('Y-m-d', $ts) : date('Y-m-d');
    $data['servicios'] = DeliveryReviewForm::values($row['servicios_publicos'] ?? '');
    $data['acuerdos'] = DeliveryReviewForm::values($row['acuerdos_precontractuales'] ?? '');

    $boundaries = [];
    foreach (InventorySchema::boundaries() as $column => $group) {
      $boundaries[$column] = [];
      foreach (DeliveryReviewForm::rows($row[$column] ?? '') as $stored) {
        $item = ['num' => trim((string) ($stored['num_parqueadero'] ?? ''))];
        foreach ($group['sides'] as $side) {
          $item[$side] = trim((string) ($stored[$side . '_' . $group['suffix']] ?? ''));
        }
        $boundaries[$column][] = $item;
      }
    }

    $sections = [];
    $furniture = [];
    $roomMax = 0;
    $bathMax = 0;
    foreach (InventorySchema::sections() as $key => $section) {
      $rows = InventorySchema::rowsFromStored($row[$key] ?? '', $section['suffix']);
      if ($key === InventorySchema::ELECTRICAL) {
        // Los copiados desde otras secciones se recalculan al guardar.
        $rows = array_values(array_filter($rows, static fn(array $item): bool => $item['src'] === ''));
      }
      $sections[$key] = [
        'rows' => $rows,
        'floor' => $section['floor'] === '' ? '' : ($section['group'] !== 'general' ? (string) InventorySchema::floorNumber($row[$section['floor']] ?? 1) : trim((string) ($row[$section['floor']] ?? ''))),
        'details' => $section['details'] !== '' ? trim((string) ($row[$section['details']] ?? '')) : '',
      ];
      $furniture[$key] = InventorySchema::rowsFromStored($row[$section['furniture']] ?? '', $section['furniture_suffix']);
      if ($rows !== [] || $furniture[$key] !== []) {
        if ($section['group'] === 'habitacion') $roomMax = max($roomMax, $section['index']);
        if ($section['group'] === 'bano') $bathMax = max($bathMax, $section['index']);
      }
    }
    $data['cantidad_habitaciones'] = (string) max((int) $data['cantidad_habitaciones'], $roomMax);
    $data['cantidad_banos'] = (string) max((int) $data['cantidad_banos'], $bathMax);
    $types = json_decode((string) ($row['tipos_espacios'] ?? ''), true);
    $data['tipos'] = is_array($types) ? $types : [];
    // Habitaciones y baños por piso, según el piso guardado en cada uno.
    $floors = InventorySchema::floors($data['cantidad_pisos']);
    foreach (['habitacion' => ['cantidad_habitaciones', 'habitacion_pisos'], 'bano' => ['cantidad_banos', 'bano_pisos']] as $group => [$field, $target]) {
      $counts = array_fill(0, $floors, 0);
      foreach (InventorySchema::sections() as $key => $section) {
        if ($section['group'] === $group && $section['index'] <= (int) $data[$field]) {
          $counts[min($floors, InventorySchema::floorNumber($sections[$key]['floor'])) - 1]++;
        }
      }
      $data[$target] = $counts;
    }
    return ['data' => $data, 'boundaries' => $boundaries, 'sections' => $sections, 'furniture' => $furniture];
  }

  /**
   * Tipo de negocio y destinación: vienen del inmueble, del caso o del contrato y no se editan en el inventario.
   * @param array<string,mixed> $context @return array{tipo_negocio:string,destinacion:string}
   */
  private function inventoryBusinessFields(array $context): array
  {
    $first = fn(array $values): string => $this->correctiveReviewFirstText($values);
    $property = is_array($context['property'] ?? null) ? $context['property'] : [];
    $ticket = is_array($context['ticket'] ?? null) ? $context['ticket'] : [];
    $contract = is_array($context['contract'] ?? null) ? $context['contract'] : [];
    return [
      'tipo_negocio' => $first([$property['tipo_negocio'] ?? '', $ticket['tipo_negocio'] ?? '', $contract['gestion_inmueble'] ?? '']),
      'destinacion' => $first([$property['destinacion'] ?? '', $ticket['destinacion'] ?? '', $contract['destinacion_inmueble'] ?? '']),
    ];
  }

  /** Inventario nuevo: lo que ya se conoce del contrato y del inmueble, igual que los valores por defecto del JetForm. */
  private function inventoryDefaults(array $context, bool $additional): array
  {
    $ticket = $context['ticket'];
    $contract = $context['contract'];
    $property = $context['property'];
    $base = $this->deliveryReviewDefaults($ticket, $contract, $property);
    $first = fn(array $values): string => $this->correctiveReviewFirstText($values);
    $row = [
      'contrato' => ltrim($first([$contract['contrato'] ?? '', $ticket['contrato'] ?? '']), '#'),
      'arrendatario' => $first([$contract['arrendatario'] ?? '', $ticket['arrendatario'] ?? '']),
      'cedula_arrendatario' => $first([$contract['documento_arrendatario'] ?? '']),
      'correo_arrendatario' => $first([$contract['correo_arrendatario'] ?? '', $ticket['correo_arrendatario'] ?? '']),
      'celular_arrendatario' => $first([$contract['celular_arrendatario'] ?? '', $ticket['celular_arrendatario'] ?? '']),
      'servicios_publicos' => $base['servicios_publicos'] ?? '',
      'luz' => $first([$contract['luz'] ?? '']), 'agua' => $first([$contract['agua'] ?? '']), 'gas' => $first([$contract['gas'] ?? '']),
      'medidor_luz' => $first([$contract['medidor_luz'] ?? '']), 'medidor_agua' => $first([$contract['medidor_agua'] ?? '']), 'medidor_gas' => $first([$contract['medidor_gas'] ?? '']),
      'acuerdos_precontractuales' => $contract['acuerdos_precontractuales'] ?? '',
      'registro_fotografico' => $additional ? '' : ($base['registro_fotografico'] ?? ''),
      'tipo_inventario' => InventorySchema::NEW_TYPE,
      'categoria_inventario' => 'No amoblado',
    ];
    // Tipo de negocio y destinación: siempre los del inmueble, del caso o del contrato (no se editan).
    $row += $this->inventoryBusinessFields($context);
    foreach (InventorySchema::agreements() as $column) {
      $row[$column] = $contract[$column] ?? '';
    }
    if (!$additional) {
      $reviewFloors = $this->inventoryReviewFloors($ticket);
      $row += [
        'inmueble' => $first([$contract['inmueble'] ?? '', $ticket['inmueble'] ?? '']),
        'direccion' => $first([$contract['direccion'] ?? '', $ticket['direccion'] ?? '', $property['direccion'] ?? '']),
        'tipo_de_inmueble' => $first([$property['tipo_inmueble'] ?? '', $ticket['tipo_inmueble'] ?? '', $contract['tipo_inmueble'] ?? '']),
        'tiene_parqueadero' => $base['tiene_parqueadero'] ?? '', 'tipo_parqueadero' => $base['tipo_parqueadero'] ?? '', 'parqueaderos' => $base['parqueaderos'] ?? '',
        'numero_parqueadero' => $base['numero_parqueadero'] ?? '', 'tiene_deposito' => $base['tiene_deposito'] ?? '', 'depositos' => $base['depositos'] ?? '',
        'cantidad_habitaciones' => $base['habitaciones'] ?? '', 'cantidad_banos' => $base['banos'] ?? '', 'cantidad_pisos' => $reviewFloors,
        'fecha_linderos' => $contract['fecha_linderos'] ?? '', 'conjunto_lin' => $contract['conjunto_lin'] ?? '', 'torre_lin' => $contract['torre_lin'] ?? '',
        'inmueble_lin' => $contract['inmueble_lin'] ?? '', 'parqueadero_lin' => $contract['parqueadero_lin'] ?? '', 'deposito_lin' => $contract['deposito_lin'] ?? '',
      ];
      // Habitaciones y baños como quedaron en la revisión antes de la ocupación: cuántos, en qué piso y de qué tipo.
      $rooms = $this->inventoryReviewRooms($ticket);
      if ($rooms !== null) {
        $types = [];
        foreach (['habitacion' => 'cantidad_habitaciones', 'bano' => 'cantidad_banos'] as $group => $countField) {
          $position = 0;
          foreach (InventorySchema::sections() as $key => $section) {
            if ($section['group'] !== $group || !isset($rooms[$group][$position])) {
              continue;
            }
            $row[$section['floor']] = (string) $rooms[$group][$position]['floor'];
            if ($rooms[$group][$position]['type'] !== '') {
              $types[$key] = $rooms[$group][$position]['type'];
            }
            $position++;
          }
          if ($rooms[$group] !== []) {
            $row[$countField] = (string) count($rooms[$group]);
          }
        }
        if ($types !== []) {
          $row['tipos_espacios'] = (string) json_encode($types, JSON_UNESCAPED_UNICODE);
        }
      }
    }
    return $row;
  }

  /**
   * Habitaciones y baños de la revisión antes de la ocupación del caso (también los de servicio), en orden de piso, con su
   * piso y su tipo. Null si el caso no tiene revisión.
   *
   * @param array<string,mixed> $ticket @return array{habitacion:list<array{floor:int,type:string}>,bano:list<array{floor:int,type:string}>}|null
   */
  private function inventoryReviewRooms(array $ticket): ?array
  {
    $ids = $this->correctiveReviewSplitIds((string) ($ticket['id_revision_entrega'] ?? ''));
    $id = (int) (end($ids) ?: 0);
    $table = $this->db->table('jet_cct_revision_entrega');
    if ($id <= 0 || !$this->table_exists($table)) {
      return null;
    }
    $review = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? AND COALESCE(`cct_status`, 'publish') <> 'trash' LIMIT 1", [$id]);
    if (!$review) {
      return null;
    }
    $spaces = DeliveryReviewForm::spaces();
    $floors = InventorySchema::floors($review['piso'] ?? 1);
    $out = [];
    foreach (['habitacion' => ['habitacion', 'hab_ser'], 'bano' => ['bano', 'bano_ser']] as $group => $keys) {
      $items = [];
      foreach ($keys as $order => $key) {
        $allowed = $group === 'habitacion' ? InventorySchema::ROOM_TYPES : InventorySchema::BATH_TYPES;
        foreach (DeliveryReviewForm::rows($review[$key] ?? '') as $position => $item) {
          $type = $order === 1 ? DeliveryReviewForm::SERVICE_TYPE : DeliveryReviewForm::normalizeType($group, trim((string) ($item[$spaces[$key]['type']] ?? '')));
          $items[] = [
            'floor' => min($floors, InventorySchema::floorNumber($item[DeliveryReviewForm::floorKey($key)] ?? 1)),
            'type' => in_array($type, $allowed, true) ? $type : '',
            'sort' => $order * 1000 + $position,
          ];
        }
      }
      // Primero los del piso 1, luego los del 2…; dentro de cada piso, en el orden de la revisión.
      usort($items, static fn(array $a, array $b): int => [$a['floor'], $a['sort']] <=> [$b['floor'], $b['sort']]);
      $out[$group] = array_map(static fn(array $item): array => ['floor' => $item['floor'], 'type' => $item['type']], array_slice($items, 0, InventorySchema::MAX_ROOMS));
    }
    return $out;
  }

  /** @param array<string,mixed> $ticket */
  private function inventoryReviewFloors(array $ticket): string
  {
    $ids = $this->correctiveReviewSplitIds((string) ($ticket['id_revision_entrega'] ?? ''));
    $id = (int) (end($ids) ?: 0);
    if ($id <= 0) {
      return '1';
    }
    $value = $this->db->getVar("SELECT `piso` FROM `{$this->db->table('jet_cct_revision_entrega')}` WHERE `_ID` = ? LIMIT 1", [$id]);
    return (string) InventorySchema::floors($value ?? 1);
  }

  /** @return array<string,mixed> */
  private function inventoryCatalog(): array
  {
    $profiles = [];
    foreach (['', 'Apartamento', 'Casa', 'Apartaestudio', 'Casa lote', 'Lote', 'Local', 'Oficina', 'Consultorio', 'Hotel', 'Bodega'] as $type) {
      $profiles[$type] = InventorySchema::profile($type);
    }
    $sections = [];
    foreach (InventorySchema::sections() as $key => $section) {
      $sections[] = ['key' => $key, 'label' => $section['label'], 'group' => $section['group'], 'index' => $section['index'], 'glossary' => $section['glossary'] > 0 ? DeliveryReviewForm::glossary($this->db, $section['glossary']) : [], 'floor' => $section['floor'] !== ''];
    }
    $boundaries = [];
    foreach (InventorySchema::boundaries() as $column => $group) {
      $boundaries[] = ['key' => $column] + $group;
    }
    $options = $this->inventoryOptions();
    return [
      'sections' => $sections,
      'boundaries' => $boundaries,
      'profiles' => $profiles,
      'types' => $options['types'],
      'categories' => $options['categories'],
      'states' => DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_STATE) ?: ['Bueno', 'Regular', 'Malo'],
      'parking' => DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_PARKING),
      'services' => DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_SERVICES) ?: ['Agua', 'Gas', 'Energia'],
      'agreements' => InventorySchema::agreements(),
      'roomTypes' => InventorySchema::ROOM_TYPES,
      'bathTypes' => InventorySchema::BATH_TYPES,
      'electrical' => $options['electrical'],
      'suggestions' => (new InventorySuggestions($this->db, SCM_STORAGE_PATH . '/data/inventory-suggestions.json'))->all(),
    ];
  }

  /** @param array<string,mixed> $context */
  private function renderInventoryPanel(array $context, string $mode, int $inventoryId): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $inventories = $context['inventories'];
    $canDelete = $this->canUseDashboardAction('inventory_delete');
    $receipt = $context['receipt'];
    $ticketId = (int) ($context['ticket']['_ID'] ?? 0);
    $fromDelivery = $receipt && array_filter($inventories, fn(array $row): bool => !$this->inventoryFromCase($row, $ticketId)) !== [];
    ob_start();
    ?>
    <div class="scm-acta scm-corrective-review scm-preventive-review scm-inventory-review">
      <?php if ($mode === 'list'): ?>
        <section class="scm-corrective-existing">
          <h3>Inventarios del contrato</h3>
          <?php if ($fromDelivery): ?>
            <p class="scm-inv-hint">El contrato ya tiene inventario. En los casos de recibo solo se crea uno (tipo Anterior) cuando el contrato no tiene; el existente se edita desde el caso de entrega.</p>
          <?php endif; ?>
          <?php foreach ($inventories as $row): $id = (int) $row['_ID']; $principal = (string) ($context['contract']['id_inventario'] ?? '') === (string) $id; $manage = !$receipt || $this->inventoryFromCase($row, $ticketId); ?>
            <article>
              <div class="scm-corrective-existing-info">
                <strong>Inventario #<?= $h((string) $id) ?><?= $principal ? ' · principal' : '' ?></strong>
                <span><?= $h($this->correctiveReviewDateLabel($this->correctiveReviewDisplayDateRaw($row))) ?> · <?= $h((string) ($row['creador'] ?? '')) ?></span>
                <span><?= $h(trim((string) ($row['tipo_inventario'] ?? ''))) ?> · <?= $h(trim((string) ($row['categoria_inventario'] ?? ''))) ?> · Inmueble <?= $h(trim((string) ($row['inmueble'] ?? '')) ?: '-') ?></span>
                <span><?= $h(trim((string) ($row['direccion'] ?? ''))) ?></span>
                <?php if (!$receipt && $manage): ?><?= $this->renderDeliverySignatureBlock('inventario', $row) ?><?php endif; ?>
              </div>
              <div class="scm-corrective-existing-actions">
                <button type="button" class="scm-acta-button scm-acta-secondary" data-scm-open-iframe data-iframe-url="<?= $h(self::inventoryPublicUrl($id)) ?>" data-iframe-title="Inventario #<?= $h((string) $id) ?>">Ver</button>
                <button type="button" class="scm-acta-button scm-acta-secondary" data-scm-copy-link="<?= $h(self::signedInventoryPublicUrl($id)) ?>" title="Enlace para compartir; abre sin iniciar sesión">Copiar vínculo</button>
                <?php if ($manage && !$this->deliverySignatureLocked($row)): ?><button type="button" class="scm-acta-button scm-acta-secondary" data-inventory-edit="<?= $h((string) $id) ?>">Editar</button><?php endif; ?>
                <?php if ($manage && $canDelete && !$this->deliverySignatureLocked($row)): ?><button type="button" class="scm-acta-button scm-acta-danger" data-inventory-delete="<?= $h((string) $id) ?>">Eliminar</button><?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
          <span data-corrective-review-message aria-live="polite"></span>
        </section>
      <?php else: ?>
        <?= $this->renderInventoryForm($context, $mode === 'edit' ? $this->inventoryTarget($context, $inventoryId) : []) ?>
      <?php endif; ?>
    </div>
    <?php
    return (string) ob_get_clean();
  }

  /** @param array<string,mixed> $context @param array<string,mixed> $row */
  private function renderInventoryForm(array $context, array $row): string
  {
    $editing = $row !== [];
    $principalId = $this->correctiveReviewDigits($context['contract']['id_inventario'] ?? '');
    $additional = !$editing && $principalId !== '' && $this->inventoryExists($principalId, $context['inventories']);
    $state = $this->inventoryState($editing ? $row : $this->inventoryDefaults($context, $additional));
    $config = $this->inventoryConfig();
    $reportId = (int) ($row['id_reporte_administrativo'] ?? 0);
    $withTransport = true;
    if ($reportId > 0) {
      $withTransport = (int) $this->db->getVar("SELECT COALESCE(`transporte`, 0) FROM `{$this->db->table('jet_cct_reportes_administrativos')}` WHERE `_ID` = ? LIMIT 1", [$reportId]) > 0;
    }
    $state['data']['con_transporte'] = $withTransport ? 'Si' : 'No';
    if (!$editing) {
      $state['data']['tiene_delegado'] = '';
    }
    if ($context['receipt']) {
      $state['data']['tipo_inventario'] = InventorySchema::PREVIOUS_TYPE;
    }
    $previous = [];
    if (!$editing) {
      foreach ($this->inventoryPreviousOptions($context) as $id => $label) {
        $previous[] = ['id' => $id, 'label' => $label];
      }
    }
    $payload = [
      'editing' => $editing,
      'additional' => $additional,
      'receipt' => $context['receipt'],
      'inventoryId' => (int) ($row['_ID'] ?? 0),
      'version' => (string) ($row['cct_modified'] ?? ''),
      'hasReport' => $reportId > 0,
      'state' => $state,
      'catalog' => $this->inventoryCatalog(),
      'previous' => $previous,
      'billing' => ['base' => InventoryBilling::fee($config), 'transporte' => InventoryBilling::transport($config)],
      'voice' => $this->canUseInventoryVoice(),
    ];
    $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    // El proceso de entrega hace primero la revisión antes de la ocupación; no se bloquea, pero se avisa.
    // Cuando se registre después, el inventario queda enlazado a ella.
    $missingReview = !$context['receipt'] && $this->correctiveReviewSplitIds((string) ($context['ticket']['id_revision_entrega'] ?? '')) === [];
    return '<form class="scm-svc-look" data-inventory-form' . ($editing ? ' data-inventory-editing' : '') . ' autocomplete="off" novalidate>'
      . ($missingReview ? '<p class="scm-inv-hint" data-inventory-missing-review>Este caso aún no tiene revisión antes de la ocupación. En el proceso de entrega se hace primero; puedes continuar con el inventario y quedará enlazado a la revisión cuando se registre.</p>' : '')
      . '<script type="application/json" data-inventory-config>' . $json . '</script>'
      . '<div data-inventory-root></div><span data-corrective-review-message aria-live="polite"></span></form>';
  }

  /** Actividades administrativas › Proceso de entrega: listados paginados con búsqueda. */
  public function ajax_handler_delivery_process_list(): void
  {
    $this->verifyCsrf();
    $kind = (string) ($_POST['kind'] ?? '');
    // Proceso de recibo: revisiones antes de la desocupación, sus actas y actas de recibo (docs/recibo-inmueble-nativo.md).
    $receipt = DeliveryProcessView::RECEIPT_KINDS[$kind] ?? null;
    $inventories = $kind === 'inventarios';
    $acts = $kind === 'actas' || ($receipt !== null && $kind !== 'revisiones_recibo');
    $tab = $receipt !== null ? $receipt['tab'] : ($acts ? 'actas_entrega' : ($inventories ? 'inventarios_entrega' : 'revisiones_ocupacion'));
    if (!$this->canAccessDashboardTab($tab)) {
      $this->jsonFail('No tienes permiso para ver este listado.');
    }
    $table = $this->db->table($receipt !== null ? $receipt['table'] : ($acts ? 'jet_cct_actas_de_entrega' : ($inventories ? 'jet_cct_inventario' : 'jet_cct_revision_entrega')));
    $contracts = $this->db->table('jet_cct_contratos_arrendamiento');
    $columns = $receipt !== null
      ? $receipt['columns']
      : ($acts
      ? ['_ID', 'fecha', 'fecha_entrega', 'cct_created', 'contrato', 'inmueble', 'direccion', 'arrendatario', 'propietario', 'id_ticket', 'creador']
      : ($inventories
        ? ['_ID', 'fecha', 'cct_created', 'tipo_inventario', 'categoria_inventario', 'contrato', 'inmueble', 'direccion', 'arrendatario', 'propietario', 'tipo_de_inmueble', 'cantidad_habitaciones', 'cantidad_banos', 'id_ticket', 'creador']
        : ['_ID', 'fecha', 'cct_created', 'contrato', 'inmueble', 'direccion', 'tip_inm', 'habitaciones', 'banos', 'destinatario', 'id_ticket', 'creador']));
    // El estado de la firma (si ya existe la columna) se muestra y oculta Editar en los inventarios firmados.
    $signature = ($inventories || $acts) && $this->inventorySchema()->columnExists($table, 'estado_firma');
    if ($signature) {
      $columns[] = 'estado_firma';
      if ($this->inventorySchema()->columnExists($table, 'firmante_nombre')) {
        $columns[] = 'firmante_nombre';
      }
      // Actas de recibo con la aseguradora: firmadas en físico (acta manual).
      if ($this->inventorySchema()->columnExists($table, 'recibido_con_aseguradora')) {
        $columns[] = 'recibido_con_aseguradora';
      }
    }
    // Propietario y arrendatario: los del registro y, si faltan (las revisiones no guardan arrendatario), los del contrato.
    $owner = $inventories || $acts || $receipt !== null ? 't.`propietario`' : 't.`destinatario`';
    $tenant = $inventories || $acts || $receipt !== null ? "COALESCE(NULLIF(t.`arrendatario`, ''), c.`arrendatario`)" : 'c.`arrendatario`';
    $text = static fn(string $key): string => mb_substr(trim(strip_tags(wp_unslash((string) ($_POST[$key] ?? '')))), 0, 120, 'UTF-8');
    $where = ["COALESCE(t.`cct_status`, 'publish') = 'publish'"];
    $args = [];
    $search = $text('q');
    if ($search !== '') {
      $searchable = ['t.`_ID`', 't.`id_ticket`', 't.`contrato`', 'c.`contrato`', 't.`inmueble`', 't.`direccion`', $owner, $tenant, 't.`creador`'];
      $where[] = '(' . implode(' OR ', array_map(static fn(string $column): string => "CAST({$column} AS CHAR) LIKE ?", $searchable)) . ')';
      array_push($args, ...array_fill(0, count($searchable), '%' . $this->db->escapeLike($search) . '%'));
    }
    $contract = ltrim($text('contrato'), '#');
    if ($contract !== '') {
      $where[] = '(t.`contrato` IN (?, ?) OR c.`contrato` = ?)';
      array_push($args, $contract, '#' . $contract, $contract);
    }
    $property = $text('inmueble');
    if ($property !== '') {
      $where[] = '(t.`inmueble` = ? OR c.`inmueble` = ?)';
      array_push($args, $property, $property);
    }
    $case = ltrim($text('caso'), '#');
    if ($case !== '') {
      $where[] = 't.`id_ticket` = ?';
      $args[] = $case;
    }
    foreach (['propietario' => "COALESCE(NULLIF({$owner}, ''), c.`propietario`)", 'arrendatario' => $tenant, 'funcionario' => 't.`creador`'] as $field => $column) {
      $value = $text($field);
      if ($value !== '') {
        $where[] = "{$column} LIKE ?";
        $args[] = '%' . $this->db->escapeLike($value) . '%';
      }
    }
    if ($inventories) {
      foreach (['tipo' => 'tipo_inventario', 'categoria' => 'categoria_inventario'] as $field => $column) {
        $value = $text($field);
        if ($value !== '') {
          $where[] = "t.`{$column}` = ?";
          $args[] = $value;
        }
      }
    }
    $firma = $text('firma');
    if ($signature && in_array($firma, ['No enviado', 'Enviado', 'Firmado', 'Anulado'], true)) {
      if ($firma === 'No enviado') {
        $where[] = "COALESCE(t.`estado_firma`, '') IN ('', 'No enviado')";
      } else {
        $where[] = 't.`estado_firma` = ?';
        $args[] = $firma;
      }
    }
    foreach (['desde' => '>=', 'hasta' => '<='] as $field => $operator) {
      $date = $text($field);
      if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
        $where[] = "DATE(t.`cct_created`) {$operator} ?";
        $args[] = $date;
      }
    }
    $condition = implode(' AND ', $where);
    $from = "`{$table}` t LEFT JOIN `{$contracts}` c ON c.`_ID` = t.`id_contrato`";
    $perPage = in_array((int) ($_POST['per_page'] ?? 0), DeliveryProcessView::PER_PAGE, true) ? (int) $_POST['per_page'] : DeliveryProcessView::PER_PAGE[0];
    try {
      $total = (int) $this->db->getVar("SELECT COUNT(*) FROM {$from} WHERE {$condition}", $args);
      $pages = max(1, (int) ceil($total / $perPage));
      $page = min(max(1, (int) ($_POST['page'] ?? 1)), $pages);
      $offset = ($page - 1) * $perPage;
      $select = implode(', ', array_map(static fn(string $column): string => "t.`{$column}`", $columns))
        . ', c.`contrato` AS c_contrato, c.`inmueble` AS c_inmueble, c.`propietario` AS c_propietario, c.`arrendatario` AS c_arrendatario';
      $rows = $this->db->getResults("SELECT {$select} FROM {$from} WHERE {$condition} ORDER BY t.`_ID` DESC LIMIT {$perPage} OFFSET {$offset}", $args);
    } catch (\Throwable $error) {
      error_log('[proceso-entrega] ' . $error->getMessage());
      $this->jsonFail('No se pudo cargar el listado.');
    }
    $html = $receipt !== null
      ? DeliveryProcessView::receipt($kind, $rows, ['manage' => $this->canUseDashboardAction($kind === 'actas_recibo' ? 'inventory_manage' : 'delivery_review_manage')], $page, $pages, $total)
      : ($acts
      ? DeliveryProcessView::acts($rows, ['manage' => $this->canUseDashboardAction('inventory_manage')], $page, $pages, $total, static fn(int $id): string => self::deliveryActPublicUrl($id), static fn(int $id): string => self::signedDeliveryActPublicUrl($id))
      : ($inventories
      ? DeliveryProcessView::inventories($rows, ['manage' => $this->canUseDashboardAction('inventory_manage')], $page, $pages, $total, static fn(int $id): string => self::inventoryPublicUrl($id), static fn(int $id): string => self::signedInventoryPublicUrl($id))
      : DeliveryProcessView::reviews($rows, ['manage' => $this->canUseDashboardAction('delivery_review_manage')], $page, $pages, $total, static fn(int $id): string => self::deliveryReviewPublicUrl($id), static fn(int $id): string => self::signedDeliveryReviewPublicUrl($id))));
    $this->jsonOk(['html' => $html, 'total' => $total]);
  }

  /** Herramientas › Duplicar inventario: vista previa y copia hacia el contrato de otro caso. */
  public function ajax_handler_inventory_duplicate(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('herramienta_duplicar_inventario')) {
      $this->jsonFail('No tienes permiso para duplicar inventarios.');
    }
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    $sourceId = (int) ($_POST['inventario_id'] ?? 0);
    $schema = $this->inventorySchema();
    $table = $this->db->table('jet_cct_inventario');
    $source = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? AND COALESCE(`cct_status`, 'publish') = 'publish' LIMIT 1", [$sourceId]);
    if (!$source) {
      $this->jsonFail('No se encontró el inventario origen.');
    }
    try {
      $context = $this->inventoryContext($ticketId);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
    $contract = $context['contract'];
    if ((int) ($contract['_ID'] ?? 0) <= 0) {
      $this->jsonFail('El caso destino no tiene contrato.');
    }
    $principalId = $this->correctiveReviewDigits($contract['id_inventario'] ?? '');
    $additional = $principalId !== '' && $this->inventoryExists($principalId, $context['inventories']);
    if ((string) ($_POST['operation'] ?? 'preview') !== 'execute') {
      $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
      $line = static fn(string $label, $value): string => '<li><span>' . $h($label) . '</span><strong>' . $h(trim((string) $value) !== '' ? $value : '-') . '</strong></li>';
      $this->jsonOk(['html' => '<div class="scm-inv-dup"><div><h4>Origen: inventario #' . $sourceId . '</h4><ul>'
        . $line('Contrato', $source['contrato'] ?? '') . $line('Inmueble', $source['inmueble'] ?? '') . $line('Dirección', $source['direccion'] ?? '')
        . $line('Categoría', $source['categoria_inventario'] ?? '') . $line('Elementos que se copian', InventoryDuplicator::elementCount($source))
        . '</ul></div><div><h4>Destino: caso #' . $ticketId . '</h4><ul>'
        . $line('Contrato', $contract['contrato'] ?? '') . $line('Inmueble', $contract['inmueble'] ?? '') . $line('Dirección', $contract['direccion'] ?? '')
        . $line('Arrendatario', $contract['arrendatario'] ?? '') . $line('Propietario', $contract['propietario'] ?? '') . '</ul></div></div>'
        . '<p class="scm-inv-hint">' . ($additional
          ? 'Este contrato ya tiene el inventario #' . $h($principalId) . ': la copia quedará como inventario adicional y también irá en los anexos.'
          : 'La copia quedará como inventario principal del contrato y del caso. Las partes, servicios y linderos se toman del contrato destino. No genera reporte administrativo.') . '</p>']);
    }
    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $row = InventoryDuplicator::build($source, $contract, $context['ticket'], ['name' => (string) ($actor['name'] ?? Auth::user()), 'email' => (string) ($actor['email'] ?? ''), 'phone' => (string) ($actor['phone'] ?? ''), 'employee_id' => $employeeId], $now);
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      if (!$this->db->insert($table, $schema->filterTableData($table, $row))) {
        throw new \DomainException('No fue posible copiar el inventario.');
      }
      $newId = (int) $this->db->lastInsertId();
      if (!$additional) {
        $contractTable = $this->db->table('jet_cct_contratos_arrendamiento');
        $this->db->update($contractTable, $schema->filterTableData($contractTable, ['id_inventario' => (string) $newId]), ['_ID' => (int) $contract['_ID']]);
        $ticketTable = $this->db->table('jet_cct_tickets');
        $this->db->update($ticketTable, $schema->filterTableData($ticketTable, ['id_inventario' => (string) $newId, 'estado_inventario' => 'Si', 'estado' => 'En proceso', 'estado_administrativo' => CompletionPolicy::EXECUTION_STATE, 'fecha_actualizacion' => $now]), ['_ID' => $ticketId]);
      }
      $this->inventoryHistory($schema, $ticketId, $newId, $actor, $employeeId, 'Se ha elaborado el inventario antes de la ocupación de acuerdo al proceso de entrega, a partir del inventario #' . $sourceId . '. Procederemos a enviarlo al momento de la entrega.', '', '');
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      error_log('[inventario-duplicar] ' . $error->getMessage());
      $this->jsonFail($error instanceof \DomainException ? $error->getMessage() : 'No fue posible copiar el inventario.');
    }
    $this->jsonOk(['message' => 'Se creó el inventario #' . $newId . ($additional ? ' como adicional del contrato.' : ' como principal del contrato.'), 'id' => $newId, 'url' => self::inventoryPublicUrl($newId)]);
  }

  /** Dictado: audio o texto → filas propuestas. No guarda nada; el funcionario revisa y acepta. No lleva ticket_pk para no bloquear el caso mientras responde MiniMax. */
  public function ajax_handler_inventory_voice(): void
  {
    $this->verifyCsrf();
    // La revisión antes de la ocupación solo dicta observaciones (texto, sin filas): basta su permiso.
    $review = in_array((string) ($_POST['target'] ?? ''), ['revision', 'recibo'], true);
    if ($review ? !$this->canUseDashboardAction('delivery_review_manage') : !$this->canUseDashboardAction('inventory_manage')) {
      $this->jsonFail($review ? 'No tienes permiso para gestionar revisiones antes de la ocupación.' : 'No tienes permiso para gestionar inventarios.');
    }
    $caseTicket = (int) ($_POST['case_ticket'] ?? 0);
    if (!($review ? ($this->canAccessDeliveryReview($caseTicket) || $this->canAccessReceipt($caseTicket)) : $this->canAccessInventoryCase($caseTicket))) {
      http_response_code(403);
      $this->jsonFail('No tienes permiso para este caso.');
    }
    $assistant = new InventoryVoiceAssistant();
    if (!$assistant->available()) {
      $this->jsonFail('El dictado está pendiente de activar con la clave de MiniMax en el servidor.');
    }
    $limiter = new \SCM\Support\FileRateLimiter(SCM_STORAGE_PATH . '/data/rate-limits');
    if (!$limiter->consume('inventory-voice:employee:' . Auth::employeeId(), 40, 600) || !$limiter->consume('inventory-voice:global', 300, 3600)) {
      $this->jsonFail('Se alcanzó el límite de dictados. Espera unos minutos o registra las filas a mano.');
    }
    $textOnly = $review || (string) ($_POST['solo_texto'] ?? '') === '1';
    $furniture = false;
    $catalog = [];
    $label = '';
    if (!$review) {
      [$kind, $key] = array_pad(explode(':', (string) ($_POST['target'] ?? ''), 2), 2, '');
      $section = InventorySchema::sections()[$key] ?? null;
      if ($section === null || !in_array($kind, ['sections', 'furniture'], true)) {
        $this->jsonFail('La sección del dictado no es válida.');
      }
      $furniture = $kind === 'furniture';
      $catalog = !$textOnly && !$furniture && $section['glossary'] > 0 ? DeliveryReviewForm::glossary($this->db, $section['glossary']) : [];
      $label = $section['label'] . ($furniture ? ' (muebles y enseres)' : '');
    }
    try {
      $text = mb_substr(trim(strip_tags((string) ($_POST['text'] ?? ''))), 0, InventoryVoiceAssistant::MAX_TEXT, 'UTF-8');
      if ($text === '') {
        $file = $_FILES['audio'] ?? null;
        $tmp = is_array($file) ? (string) ($file['tmp_name'] ?? '') : '';
        if (!is_array($file) || (int) ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp) || (int) $file['size'] > InventoryVoiceAssistant::MAX_AUDIO_BYTES) {
          throw new \DomainException('No se recibió el audio o es demasiado largo. Graba máximo dos minutos.');
        }
        $header = (string) file_get_contents($tmp, false, null, 0, 12);
        if (!str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WAVE') {
          throw new \DomainException('El formato del audio no es válido.');
        }
        $text = $assistant->transcribe($tmp);
      }
      // Dictado de una observación: solo el texto, sin convertirlo en filas.
      if ($textOnly) {
        $this->jsonOk(['text' => $text]);
      }
      $this->jsonOk(['text' => $text, 'rows' => $assistant->structure($text, $label, $catalog, $furniture)]);
    } catch (\DomainException $error) {
      if ($error->getCode() === InventoryVoiceAssistant::TRANSCRIPTION_FAILED) {
        $this->jsonOk(['transcription_failed' => true, 'message' => $error->getMessage()]);
      }
      $this->jsonFail($error->getMessage());
    }
  }

  private function canUseInventoryVoice(): bool
  {
    return (new InventoryVoiceAssistant())->available();
  }
}
