<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\DeliveryAct\ClubPphPoints;
use SCM\Modules\DeliveryAct\ContractMonths;
use SCM\Modules\DeliveryAct\DeliveryActInput;
use SCM\Modules\DeliveryAct\DeliveryDate;
use SCM\Modules\DeliveryReview\DeliveryReviewForm;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Modules\Inventory\InventoryBilling;
use SCM\Modules\Inventory\InventorySchema;
use SCM\Support\SchemaInspector;

/**
 * Acta de entrega nativa en los casos de entrega. Reemplaza el JetForm "Añadir acta de entrega", sus hooks
 * (reporte-administrativos-unificado tipo entrega, asignar-puntos-efectivo-cliente, crear-meses-contratos) y el escenario
 * de Make; el hook entregar-inmueble ya no existe. La firma es propia, con enlace y código (HandlesDeliverySignatures).
 */
trait HandlesDeliveryActActions
{
  /** Categoría del reporte administrativo del acta (antes tipo "entrega" del hook unificado). */
  private static string $deliveryActReportCategory = 'Entrega';
  private static int $deliveryActMaxReports = 2;

  public function ajax_handler_delivery_act(): void
  {
    $this->verifyCsrf();
    if (!$this->canUseDashboardAction('inventory_manage')) {
      $this->jsonFail('No tienes permiso para gestionar actas de entrega.');
    }
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    $operation = trim((string) ($_POST['operation'] ?? 'read'));
    try {
      if (!$this->canAccessDeliveryReview($ticketId)) {
        http_response_code(403);
        $this->jsonFail('No tienes permiso para gestionar el acta de entrega de este caso.');
      }
      $actId = (int) ($_POST['review_id'] ?? 0);
      $context = $this->deliveryActContext($ticketId);
      $result = [];
      $mode = 'list';
      if ($operation === 'create') {
        $result = $this->deliveryActCreate($context);
      } elseif ($operation === 'update') {
        $result = $this->deliveryActUpdate($context, $actId);
      } elseif ($operation === 'new') {
        $this->deliveryActRequireInventorySent($context);
        $mode = 'new';
      } elseif ($operation === 'edit') {
        $this->deliverySignatureGuardChange('acta', $this->deliveryActTarget($context, $actId), 'editar');
        $mode = 'edit';
      } elseif (in_array($operation, ['sign_form', 'sign_send', 'sign_void'], true)) {
        $sign = (array) $this->deliverySignatureOperation('acta', $operation, $this->deliveryActTarget($context, $actId), $context['ticket']);
        if ($sign['form'] !== '') {
          $this->jsonOk(['html' => '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act">' . $sign['form'] . '</div>']);
        }
        $result = $sign['result'];
      } elseif ($operation !== 'read') {
        throw new \DomainException('Operación del acta de entrega no válida.');
      }
      $context = $this->deliveryActContext($ticketId);
      if ($mode === 'list' && $context['acts'] === [] && $operation === 'read' && $this->deliveryActInventorySent($context)) {
        $mode = 'new';
      }
      $this->jsonOk($result + ['html' => $this->renderDeliveryActPanel($context, $mode, $actId)]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  /** @return array{ticket:array<string,mixed>,contract:array<string,mixed>,property:array<string,mixed>,acts:list<array<string,mixed>>,inventory:array<string,mixed>} */
  private function deliveryActContext(int $ticketId): array
  {
    $ticket = $this->correctiveReviewTicket($ticketId);
    if (!$ticket) {
      throw new \DomainException('No se encontró el caso seleccionado.');
    }
    $contract = $this->correctiveReviewContract($ticket);
    $property = $this->correctiveReviewProperty($ticket, $contract);
    $table = $this->db->table('jet_cct_actas_de_entrega');
    $acts = [];
    if ($this->table_exists($table)) {
      $contractId = $this->correctiveReviewDigits($contract['_ID'] ?? ($ticket['id_contrato'] ?? ''));
      $where = '`id_ticket` = ?' . ($contractId !== '' ? ' OR `id_contrato` = ?' : '');
      $args = $contractId !== '' ? [(string) $ticketId, $contractId] : [(string) $ticketId];
      $acts = $this->db->getResults("SELECT * FROM `{$table}` WHERE ({$where}) AND COALESCE(`cct_status`, 'publish') = 'publish' ORDER BY `_ID` ASC", $args);
    }
    $inventory = [];
    $inventoryId = $this->correctiveReviewDigits($this->correctiveReviewFirstText([$contract['id_inventario'] ?? '', $ticket['id_inventario'] ?? '']));
    if ($inventoryId !== '') {
      $inventory = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_inventario')}` WHERE `_ID` = ? AND COALESCE(`cct_status`, 'publish') <> 'trash' LIMIT 1", [$inventoryId]) ?: [];
    }
    return ['ticket' => $ticket, 'contract' => $contract, 'property' => $property, 'acts' => $acts, 'inventory' => $inventory];
  }

  /**
   * Regla del flujo de entrega: el acta solo se crea cuando algún inventario vigente del caso o del contrato ya se envió a
   * firma (pendiente o firmado). @param array<string,mixed> $context
   */
  private function deliveryActInventorySent(array $context): bool
  {
    $table = $this->db->table('jet_cct_inventario');
    if (!$this->table_exists($table)) {
      return false;
    }
    $ticketId = (string) ($context['ticket']['_ID'] ?? '');
    $contractId = $this->correctiveReviewDigits($context['contract']['_ID'] ?? ($context['ticket']['id_contrato'] ?? ''));
    $where = '`id_ticket` = ?' . ($contractId !== '' ? ' OR `id_contrato` = ?' : '');
    $args = $contractId !== '' ? [$ticketId, $contractId] : [$ticketId];
    foreach ($this->db->getResults("SELECT * FROM `{$table}` WHERE ({$where}) AND COALESCE(`cct_status`, 'publish') <> 'trash'", $args) as $row) {
      if (\SCM\Modules\DeliverySignature\DeliverySignature::wasSent($row)) {
        return true;
      }
    }
    return false;
  }

  /** @param array<string,mixed> $context */
  private function deliveryActRequireInventorySent(array $context): void
  {
    if (!$this->deliveryActInventorySent($context)) {
      throw new \DomainException('Primero envía a firma el inventario del inmueble: el acta de entrega se habilita cuando el inventario está enviado o firmado.');
    }
  }

  /** @param array<string,mixed> $context @return array<string,mixed> */
  private function deliveryActTarget(array $context, int $actId): array
  {
    foreach ($context['acts'] as $row) {
      if ((int) ($row['_ID'] ?? 0) === $actId) {
        return $row;
      }
    }
    throw new \DomainException('El acta de entrega no pertenece a este caso o ya no existe.');
  }

  /** @return array{parking:list<string>,services:list<string>,agreements:list<string>} */
  private function deliveryActOptions(): array
  {
    return [
      'parking' => DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_PARKING),
      'services' => array_keys(DeliveryActInput::SERVICES),
      'agreements' => array_keys(InventorySchema::agreements()),
    ];
  }

  /** Lo que el formulario trae lleno al crear: contrato e inventario, como los presets del JetForm. @param array<string,mixed> $context @return array<string,mixed> */
  private function deliveryActDefaults(array $context): array
  {
    $contract = $context['contract'];
    $inventory = $context['inventory'];
    $ticket = $context['ticket'];
    $first = fn(array $values): string => $this->correctiveReviewFirstText($values);
    $defaults = [
      'fecha_entrega' => DeliveryDate::input(''),
      'observaciones' => (string) ($inventory['observaciones'] ?? ''),
      'cedula_arrendatario' => $first([$contract['documento_arrendatario'] ?? '', $inventory['cedula_arrendatario'] ?? '']),
      'cedula_delegado' => $first([$contract['documento_delegado'] ?? '', $inventory['cedula_delegado'] ?? '']),
    ];
    foreach (['tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'tiene_delegado', 'delegado', 'correo_delegado', 'celular_delegado', 'servicios_publicos', 'luz', 'agua', 'gas', 'medidor_luz', 'medidor_agua', 'medidor_gas', 'lectura_inicial_luz', 'lectura_inicial_agua', 'lectura_inicial_gas', 'acuerdos_precontractuales', 'acuerdos_precontractuales_pro', 'acuerdos_precontractuales_inm', 'acuerdos_precontractuales_arre', 'acuerdos_precontractuales_ext', 'acuerdos_precontractuales_co'] as $key) {
      $defaults[$key] = $first([$contract[$key] ?? '', $inventory[$key] ?? '', $ticket[$key] ?? '']);
    }
    // Un acuerdo marcado en el contrato sin texto no se marca: marcado y vacío no deja guardar el acta.
    $defaults['acuerdos_precontractuales'] = serialize($this->deliveryActWrittenAgreements($defaults));
    return $defaults;
  }

  /** Acuerdos marcados que tienen texto escrito. @param array<string,mixed> $values @return list<string> */
  private function deliveryActWrittenAgreements(array $values): array
  {
    $marked = DeliveryReviewForm::values($values['acuerdos_precontractuales'] ?? '');
    $written = [];
    foreach (InventorySchema::agreements() as $label => $column) {
      if (in_array($label, $marked, true) && trim((string) ($values[$column] ?? '')) !== '') $written[] = $label;
    }
    return $written;
  }

  /** @param array<string,mixed> $context */
  private function renderDeliveryActPanel(array $context, string $mode, int $actId): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    if ($mode !== 'list') {
      return '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act">' . $this->renderDeliveryActForm($context, $mode === 'edit' ? $this->deliveryActTarget($context, $actId) : []) . '</div>';
    }
    $html = '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act"><section class="scm-corrective-existing"><h3>Actas de entrega del contrato</h3>';
    foreach ($context['acts'] as $row) {
      $id = (int) $row['_ID'];
      $html .= '<article><div class="scm-corrective-existing-info">'
        . '<strong>Acta de entrega #' . $h((string) $id) . '</strong>'
        . '<span>Entrega: ' . $h((DeliveryDate::long($row['fecha_entrega'] ?? '') ?: DeliveryDate::long($row['fecha'] ?? '')) ?: '-') . ' · ' . $h((string) ($row['creador'] ?? '')) . '</span>'
        . '<span>Arrendatario: ' . $h(trim((string) ($row['arrendatario'] ?? '')) ?: '-') . ' · Inmueble ' . $h(trim((string) ($row['inmueble'] ?? '')) ?: '-') . '</span>'
        . $this->renderDeliverySignatureBlock('acta', $row)
        . '</div><div class="scm-corrective-existing-actions">'
        . '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-open-iframe data-iframe-url="' . $h(self::deliveryActPublicUrl($id)) . '" data-iframe-title="Acta de entrega #' . $h((string) $id) . '">Ver</button>'
        . '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-copy-link="' . $h(self::signedDeliveryActPublicUrl($id)) . '" title="Enlace para compartir; abre sin iniciar sesión">Copiar vínculo</button>'
        . ($this->deliverySignatureLocked($row) ? '' : '<button type="button" class="scm-acta-button scm-acta-secondary" data-delivery-act-edit-btn="' . $h((string) $id) . '">Editar</button>')
        . '</div></article>';
    }
    if ($context['acts'] === []) {
      $html .= $this->deliveryActInventorySent($context)
        ? '<p class="scm-inv-hint">Este caso aún no tiene acta de entrega.</p><button type="button" class="scm-acta-button" data-delivery-act-new>Crear acta de entrega</button>'
        : '<p class="scm-inv-hint">Primero envía a firma el inventario del inmueble (Crear o gestionar inventario › Enviar a firma). El acta de entrega se habilita cuando el inventario está enviado o firmado.</p>';
    }
    return $html . '<span data-corrective-review-message aria-live="polite"></span></section></div>';
  }

  /** @param array<string,mixed> $context @param array<string,mixed> $row */
  private function renderDeliveryActForm(array $context, array $row): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $editing = $row !== [];
    $values = $editing ? $row : $this->deliveryActDefaults($context);
    if ($editing) {
      $values['fecha_entrega'] = DeliveryDate::input($row['fecha_entrega'] ?? '');
    }
    $v = static fn(string $key): string => trim((string) ($values[$key] ?? ''));
    $options = $this->deliveryActOptions();
    $services = DeliveryReviewForm::values($values['servicios_publicos'] ?? '');
    $agreements = $this->deliveryActWrittenAgreements($values);
    $choice = static function (string $name, string $label, string $current, bool $required = false) use ($h): string {
      $out = '<fieldset class="scm-act-choice"' . ($required ? ' role="radiogroup" aria-label="' . $h($label) . '"' : '') . '><legend>' . $h($label) . ($required ? ' *' : '') . '</legend>';
      foreach (['Si' => 'Sí', 'No' => 'No'] as $value => $text) {
        $out .= '<label><input type="radio" name="' . $h($name) . '" value="' . $value . '"' . ($required ? ' required' : '') . (strcasecmp($current, $value) === 0 ? ' checked' : '') . '> ' . $text . '</label>';
      }
      return $out . '</fieldset>';
    };
    $input = static fn(string $name, string $label, string $value, string $type = 'text', bool $required = false, string $extra = ''): string => '<label class="scm-act-field"><span>' . $h($label) . ($required ? ' *' : '') . '</span><input type="' . $type . '" name="' . $h($name) . '" value="' . $h($value) . '"' . ($required ? ' data-act-required' : '') . $extra . '></label>';
    $area = static fn(string $name, string $label, string $value): string => '<label class="scm-act-field scm-act-wide"><span>' . $h($label) . '</span><textarea name="' . $h($name) . '" rows="3">' . $h($value) . '</textarea></label>';
    $parking = '<label class="scm-act-field"><span>Tipo de parqueadero *</span><select name="tipo_parqueadero" data-act-required><option value="">Selecciona</option>';
    foreach ($options['parking'] ?: [$v('tipo_parqueadero')] as $option) {
      if ($option !== '') {
        $parking .= '<option value="' . $h($option) . '"' . ($option === $v('tipo_parqueadero') ? ' selected' : '') . '>' . $h($option) . '</option>';
      }
    }
    $parking .= '</select></label>';

    $reports = (int) ($context['ticket']['reportes'] ?? 0);
    $config = $this->inventoryConfig();
    $transport = '';
    if (!$editing && $reports < self::$deliveryActMaxReports) {
      $preview = $this->deliveryActAmounts($context, false);
      $transport = '<section class="scm-act-section"><h3>Cobro</h3><p class="scm-inv-hint">Se genera el reporte administrativo de la entrega por ' . $h($this->format_cop_currency($preview['servicio'])) . ($preview['doble'] ? ' (doble: ' . $h(implode(', ', $preview['motivos'])) . ')' : '') . '.</p>'
        . $choice('con_transporte', '¿Cobrar transporte (' . $this->format_cop_currency(InventoryBilling::transport($config)) . ')?', '', true) . '</section>';
    } elseif (!$editing) {
      $transport = '<section class="scm-act-section"><h3>Cobro</h3><p class="scm-inv-hint">Este caso ya tiene ' . $reports . ' reportes administrativos (el máximo es ' . self::$deliveryActMaxReports . '): el acta no genera cobro de la entrega.</p></section>';
    }

    $serviceBlocks = '';
    foreach (DeliveryActInput::SERVICES as $service => $key) {
      $label = ['luz' => 'Energía', 'agua' => 'Agua', 'gas' => 'Gas'][$key];
      $number = ['luz' => 'NIC', 'agua' => 'Número de póliza', 'gas' => 'Número de contrato'][$key];
      // data-service-rule: el navegador avisa si es relleno (0, x, xx…); el servidor lo valida igual (ServiceData).
      $rule = static fn(string $html, string $type): string => str_replace('<input ', '<input data-service-rule="' . $type . '" ', $html);
      $serviceBlocks .= '<div class="scm-act-service" data-act-when="servicios" data-act-value="' . $h($service) . '"><h4>' . $label . '</h4><div class="scm-act-grid">'
        . $rule($input($key, $number, $v($key), 'text', true), 'id')
        . $rule($input('medidor_' . $key, 'Medidor', $v('medidor_' . $key), 'text', true), 'id')
        . $rule($input('lectura_inicial_' . $key, 'Lectura inicial', $v('lectura_inicial_' . $key), 'text', true), 'reading')
        . $input('fecha_corte_' . $key, 'Fecha de corte', preg_match('/^\d{4}-\d{2}-\d{2}$/', $v('fecha_corte_' . $key)) === 1 ? $v('fecha_corte_' . $key) : '', 'date')
        . '</div></div>';
    }
    $agreementBlocks = '';
    foreach (InventorySchema::agreements() as $label => $column) {
      $agreementBlocks .= '<div data-act-when="acuerdos" data-act-value="' . $h($label) . '">' . $area($column, 'Acuerdos con ' . mb_strtolower($label, 'UTF-8'), $v($column)) . '</div>';
    }
    $checks = static function (string $name, array $all, array $selected, array $labels = []) use ($h): string {
      $out = '<div class="scm-act-checks">';
      foreach ($all as $option) {
        $out .= '<label><input type="checkbox" name="' . $h($name) . '[]" value="' . $h($option) . '"' . (in_array($option, $selected, true) ? ' checked' : '') . '> ' . $h($labels[$option] ?? $option) . '</label>';
      }
      return $out . '</div>';
    };

    $intro = $editing
      ? '<p class="scm-inv-hint">Editar el acta actualiza sus datos y los del contrato. Si ya se envió a firma, al guardar se le reenvía sola la versión nueva a quien firma (el enlace anterior deja de servir).</p>'
      : '<p class="scm-inv-hint">Al guardar, el caso queda cerrado como <strong>Entregado</strong>, el contrato como Entregado y el inmueble como Arrendado (despublicado). Además se envía de una vez a firma a quien recibe (el delegado si tiene, si no el arrendatario), por correo y WhatsApp.</p>';
    if (!$editing && !$context['inventory']) {
      $intro .= '<p class="scm-inv-hint" data-act-missing-inventory>El contrato aún no tiene inventario. El acta lleva el enlace al inventario: conviene crearlo antes.</p>';
    }
    return '<form class="scm-svc-look" data-delivery-act-form' . ($editing ? ' data-delivery-act-edit' : '') . ' data-delivery-act-version="' . $h((string) ($row['cct_modified'] ?? '')) . '" autocomplete="off" novalidate>'
      . '<input type="hidden" name="review_id" value="' . $h((string) ($row['_ID'] ?? '')) . '">'
      . '<h3>' . ($editing ? 'Editar acta de entrega #' . $h((string) $row['_ID']) : 'Nueva acta de entrega') . '</h3>' . $intro
      . '<section class="scm-act-section"><h3>Entrega</h3>' . ($editing
        ? '<div class="scm-act-grid">' . $input('fecha_entrega', 'Fecha y hora de entrega (hora de Colombia)', $v('fecha_entrega'), 'datetime-local', true) . '</div>'
        : '<p class="scm-inv-hint">La fecha y la hora de entrega se registran solas al guardar el acta, cuando termina el proceso.</p>')
      . $choice('tiene_parqueadero', '¿Tiene parqueadero?', $v('tiene_parqueadero'))
      . '<div class="scm-act-grid" data-act-when="tiene_parqueadero" data-act-value="Si">' . $parking . $input('parqueaderos', 'Cantidad de parqueaderos', $v('parqueaderos'), 'text', true, ' inputmode="numeric" placeholder="Ej.: 1"') . $input('numero_parqueadero', 'Número(s) de parqueadero', $v('numero_parqueadero'), 'text', true, ' placeholder="Ej.: 12, 13"') . '</div>'
      . $choice('tiene_deposito', '¿Tiene depósito?', $v('tiene_deposito'))
      . '<div class="scm-act-grid" data-act-when="tiene_deposito" data-act-value="Si">' . $input('depositos', 'Cantidad de depósitos', $v('depositos'), 'text', true, ' inputmode="numeric" placeholder="Ej.: 1"') . '</div></section>'
      . '<section class="scm-act-section"><h3>Arrendatario</h3><p class="scm-inv-hint">Con estos datos se le envía el acta a firma: revisa que el correo y el celular (10 dígitos, para WhatsApp) estén bien escritos.</p><div class="scm-act-grid">'
      . $input('arrendatario', 'Nombre', $v('arrendatario'), 'text', true) . $input('cedula_arrendatario', 'Documento', $v('cedula_arrendatario'), 'text', true)
      . $input('correo_arrendatario', 'Correo', $v('correo_arrendatario'), 'email', true) . $input('celular_arrendatario', 'Celular', $v('celular_arrendatario'), 'tel', true, ' placeholder="Ej.: 3001234567"') . '</div>'
      . $choice('tiene_delegado', '¿Tiene delegado que recibe?', $v('tiene_delegado'))
      . '<p class="scm-inv-hint">Marca Sí si otra persona recibe en nombre del arrendatario: el acta se le envía a firma al delegado, no al arrendatario.</p>'
      . '<div class="scm-act-grid" data-act-when="tiene_delegado" data-act-value="Si">'
      . $input('delegado', 'Delegado', $v('delegado'), 'text', true) . $input('cedula_delegado', 'Documento', $v('cedula_delegado'), 'text', true)
      . $input('correo_delegado', 'Correo', $v('correo_delegado'), 'email', true) . $input('celular_delegado', 'Celular', $v('celular_delegado'), 'tel', true, ' placeholder="Ej.: 3001234567"') . '</div></section>'
      . '<section class="scm-act-section"><h3>Servicios públicos</h3><p class="scm-inv-hint">Marca solo los servicios que tiene el inmueble y escribe los datos reales del recibo: NIC, póliza o contrato, medidor y la lectura que marca hoy (será la lectura inicial del arrendatario). La fecha de corte es la que trae el recibo del servicio; si no la sabes, déjala vacía.</p>' . $checks('servicios', $options['services'], $services, ['Energia' => 'Energía']) . $serviceBlocks . '</section>'
      . '<section class="scm-act-section"><h3>Observaciones</h3>' . $area('observaciones', 'Observaciones adicionales (déjalo vacío si no hay)', $v('observaciones')) . '</section>'
      . '<section class="scm-act-section"><h3>Acuerdos precontractuales</h3>' . $checks('acuerdos', $options['agreements'], $agreements) . $agreementBlocks . '</section>'
      . $transport
      . '<div class="scm-acta-actions"><button type="submit" class="scm-acta-button">' . ($editing ? 'Guardar cambios' : 'Guardar acta de entrega') . '</button>'
      . ($context['acts'] !== [] ? '<button type="button" class="scm-acta-button scm-acta-secondary" data-delivery-act-list>Volver</button>' : '')
      . '<span data-corrective-review-message aria-live="polite"></span></div></form>';
  }

  /** @param array<string,mixed> $context @return array<string,mixed> */
  private function deliveryActCreate(array $context): array
  {
    if ($context['acts'] !== []) {
      throw new \DomainException('Este contrato ya tiene el acta de entrega #' . $context['acts'][0]['_ID'] . '. Edítala o reenvíala a firma.');
    }
    $this->deliveryActRequireInventorySent($context);
    $ticket = $context['ticket'];
    $contract = $context['contract'];
    $property = $context['property'];
    $inventory = $context['inventory'];
    $this->correctiveReviewValidateContext($ticket, $contract, $property);
    // La fecha y hora de entrega es la de guardar el acta (cuando termina el proceso).
    $input = DeliveryActInput::parse($_POST, $this->deliveryActOptions(), (string) ($GLOBALS['scmConfig']['timezone'] ?? 'America/Bogota'), time());
    $this->requireTransportChoice((array) $context['ticket'], self::$deliveryActMaxReports);
    $columns = $input['columns'];
    $schema = new SchemaInspector($this->db);
    $table = $this->db->table('jet_cct_actas_de_entrega');
    if (!$schema->tableExists($table)) {
      throw new \DomainException('No existe la tabla de actas de entrega.');
    }
    $ticketId = (int) $ticket['_ID'];
    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $first = fn(array $values): string => $this->correctiveReviewFirstText($values);
    $branch = $this->preventiveReviewBranch($ticket, $contract);
    $postId = (int) $this->correctiveReviewDigits($first([$ticket['id_inmueble'] ?? '', $contract['id_inmueble'] ?? '']));
    $meta = $this->deliveryReviewPostMeta($postId, ['entregas', 'actualizaciones', 'id_empleado', 'id_inmueble_data']);
    $reviewId = (string) (array_reverse($this->correctiveReviewSplitIds((string) ($ticket['id_revision_entrega'] ?? '')))[0] ?? '');
    $contractId = (int) $this->correctiveReviewDigits($first([$contract['_ID'] ?? '', $ticket['id_contrato'] ?? '']));
    $data = [
      'cct_status' => 'publish',
      'cct_author_id' => $employeeId,
      'cct_created' => $nowSql,
      'cct_modified' => $nowSql,
      'fecha' => (string) $now,
      'arrendador' => 'SKC SuCasa Inmobiliaria',
      'creador' => $actor['name'] ?? Auth::user(),
      'email_creador' => $actor['email'] ?? '',
      'celular_creador' => $actor['phone'] ?? '',
      'id_empleado' => $employeeId,
      'coordinador' => $branch['nombre_contractual'] ?? '',
      'email_coordinador' => $branch['correo_contractual'] ?? '',
      'celular_coordinador' => $branch['celular_contractual'] ?? '',
      'sucursal' => $first([$ticket['id_sucursal'] ?? '', $contract['sucursal'] ?? '', $property['sucursal'] ?? '']),
      'id_ticket' => (string) $ticketId,
      'id_inmueble' => $postId > 0 ? (string) $postId : '',
      'id_contrato' => $contractId > 0 ? (string) $contractId : '',
      'contrato' => $first([$contract['contrato'] ?? '', $ticket['contrato'] ?? '']),
      'inmueble' => $first([$contract['inmueble'] ?? '', $inventory['inmueble'] ?? '', $ticket['inmueble'] ?? '']),
      'direccion' => $first([$contract['direccion'] ?? '', $inventory['direccion'] ?? '', $ticket['direccion'] ?? '']),
      'tipo_de_inmueble' => $first([$contract['tipo_inmueble'] ?? '', $inventory['tipo_de_inmueble'] ?? '']),
      'tipo_negocio' => $first([$contract['gestion_inmueble'] ?? '', $ticket['tipo_negocio'] ?? '']),
      'destinacion' => $first([$contract['destinacion_inmueble'] ?? '', $ticket['destinacion'] ?? '']),
      'id_inventario' => (string) ($inventory['_ID'] ?? ''),
      'id_revision_entrega' => $reviewId,
      'id_revision' => $reviewId,
      'registro_fotografico' => $first([$contract['registro_fotografico'] ?? '', $inventory['registro_fotografico'] ?? '']),
      'id_propietario' => $first([$ticket['id_propietario'] ?? '', $contract['id_propietario'] ?? '']),
      'id_arrendatario' => $first([$ticket['id_arrendatario'] ?? '', $contract['id_arrendatario'] ?? '']),
      'propietario' => $first([$contract['propietario'] ?? '', $ticket['propietario'] ?? '']),
      'correo_propietario' => $first([$contract['correo_propietario'] ?? '', $ticket['correo_propietario'] ?? '']),
      'celular_propietario' => $first([$contract['celular_propietario'] ?? '', $ticket['celular_propietario'] ?? '']),
      'transporte' => '0',
    ] + $columns;

    $pdo = $this->db->pdo();
    $notes = '';
    // El cobro va en el mensaje para quien registra, no en el aviso interno.
    $charge = '';
    try {
      $pdo->beginTransaction();
      $insert = $schema->filterTableData($table, $data);
      if (!$this->db->insert($table, $insert)) {
        throw new \DomainException('No fue posible guardar el acta de entrega.');
      }
      $actId = (int) $this->db->lastInsertId();
      if ($actId <= 0) {
        throw new \DomainException('El acta de entrega se guardó sin identificador válido.');
      }
      $row = $insert + ['_ID' => $actId];
      $this->deliveryActSyncContract($schema, $contractId, $actId, $columns, true);
      $this->deliveryActSyncInventory($schema, (int) ($inventory['_ID'] ?? 0), $columns['fecha_entrega']);
      $this->deliveryActDelivered($schema, $context, $actId, $row, $actor, $employeeId, $postId, $meta, $now);
      $notes .= $charge = $this->deliveryActCreateReport($schema, $actId, $row, $this->deliveryActAmounts($context, $input['with_transport']), $ticket, $actor, $employeeId, $now, $nowSql);
      if ($contract) {
        try {
          $notes .= ClubPphPoints::award($this->db, $schema, $contract, $input['delivery'], $employeeId, (string) $ticketId, $postId > 0 ? (string) $postId : '');
        } catch (\DomainException $pphError) {
          // Sin los parámetros del club no se asignan puntos, pero la entrega no se detiene.
          $notes .= ' Club PPH: no se asignaron puntos (' . $pphError->getMessage() . ')';
        }
        $months = ContractMonths::fromDelivery($input['delivery'], (string) ($GLOBALS['scmConfig']['timezone'] ?? 'America/Bogota'));
        $contractTable = $this->db->table('jet_cct_contratos_arrendamiento');
        if ($months && $contractId > 0 && ($update = $schema->filterTableData($contractTable, $months))) {
          $this->db->update($contractTable, $update, ['_ID' => $contractId]);
        }
      }
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      if ($error instanceof \DomainException) {
        throw $error;
      }
      error_log('[acta-entrega] create ticket #' . $ticketId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible guardar el acta de entrega.');
    }
    $saved = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$actId]) ?: $row;
    $this->deliveryActNotify('acta_entrega_creada', $actId, $saved, $ticket, $actor, trim(str_replace($charge, '', $notes)));
    $this->deliveryActOwnerEmail($actId, $saved, $ticket, $branch);
    $this->deliveryActConsultantNotice($actId, $saved, $ticket, $actor);
    return ['message' => 'Acta de entrega #' . $actId . ' guardada. El caso quedó cerrado como Entregado.' . $notes . ' ' . $this->deliveryActSendToSign($saved, $ticket), 'review_id' => (string) $actId];
  }

  /**
   * Al crear el acta se envía de una vez a firma a quien recibe (el delegado si tiene, si no el arrendatario del acta),
   * por correo y WhatsApp. Si no se puede (datos incompletos o falla el envío), el acta queda guardada y se envía desde
   * «Enviar a firma». Devuelve el mensaje para el funcionario.
   *
   * @param array<string,mixed> $act @param array<string,mixed> $ticket
   */
  private function deliveryActSendToSign(array $act, array $ticket): string
  {
    return $this->deliverySignatureAutoSend('acta', $act, $ticket);
  }

  /** @param array<string,mixed> $context @return array<string,mixed> */
  private function deliveryActUpdate(array $context, int $actId): array
  {
    $row = $this->deliveryActTarget($context, $actId);
    $this->deliverySignatureGuardChange('acta', $row, 'editar');
    $input = DeliveryActInput::parse($_POST, $this->deliveryActOptions(), (string) ($GLOBALS['scmConfig']['timezone'] ?? 'America/Bogota'));
    $schema = new SchemaInspector($this->db);
    $table = $this->db->table('jet_cct_actas_de_entrega');
    $now = time();
    $update = $schema->filterTableData($table, $input['columns'] + ['cct_modified' => date('Y-m-d H:i:s', $now)]);
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      $this->db->update($table, $update, ['_ID' => $actId]);
      $contractId = (int) $this->correctiveReviewDigits($row['id_contrato'] ?? ($context['contract']['_ID'] ?? ''));
      $this->deliveryActSyncContract($schema, $contractId, $actId, $input['columns'], false);
      $this->deliveryActSyncInventory($schema, (int) $this->correctiveReviewDigits($row['id_inventario'] ?? ''), $input['columns']['fecha_entrega']);
      $months = ContractMonths::fromDelivery($input['delivery'], (string) ($GLOBALS['scmConfig']['timezone'] ?? 'America/Bogota'));
      $contractTable = $this->db->table('jet_cct_contratos_arrendamiento');
      if ($months && $contractId > 0 && ($monthUpdate = $schema->filterTableData($contractTable, $months))) {
        $this->db->update($contractTable, $monthUpdate, ['_ID' => $contractId]);
      }
      $actor = $this->ticketCompletionActor();
      $this->deliverySignatureHistory('acta', $actId, $context['ticket'], $actor, 'Se editó el acta de entrega #' . $actId . '.');
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      error_log('[acta-entrega] update #' . $actId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible guardar los cambios del acta de entrega.');
    }
    $saved = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$actId]) ?: ($input['columns'] + $row);
    return ['message' => 'Acta de entrega #' . $actId . ' actualizada.' . $this->deliverySignatureResendAfterEdit('acta', $actId, (array) $context['ticket']), 'review_id' => (string) $actId];
  }

  /** La fecha y hora de entrega del acta también queda en su inventario. */
  private function deliveryActSyncInventory(SchemaInspector $schema, int $inventoryId, string $delivery): void
  {
    $table = $this->db->table('jet_cct_inventario');
    if ($inventoryId <= 0 || $delivery === '' || !$schema->tableExists($table)) {
      return;
    }
    $update = $schema->filterTableData($table, ['fecha_entrega' => $delivery]);
    if ($update) {
      $this->db->update($table, $update, ['_ID' => $inventoryId]);
    }
  }

  /** Datos del acta en el contrato (como el JetForm). @param array<string,string> $columns */
  private function deliveryActSyncContract(SchemaInspector $schema, int $contractId, int $actId, array $columns, bool $delivered): void
  {
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    if ($contractId <= 0 || !$schema->tableExists($table)) {
      return;
    }
    $update = array_intersect_key($columns, array_flip(['fecha_entrega', 'arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'tiene_delegado', 'delegado', 'correo_delegado', 'celular_delegado', 'servicios_publicos', 'luz', 'medidor_luz', 'agua', 'medidor_agua', 'gas', 'medidor_gas', 'lectura_inicial_gas', 'lectura_inicial_agua', 'lectura_inicial_luz', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'acuerdos_precontractuales', 'acuerdos_precontractuales_pro', 'acuerdos_precontractuales_inm', 'acuerdos_precontractuales_arre', 'acuerdos_precontractuales_ext', 'acuerdos_precontractuales_co']));
    $update['documento_arrendatario'] = $columns['cedula_arrendatario'] ?? '';
    $update['documento_delegado'] = $columns['cedula_delegado'] ?? '';
    $update['id_acta_entrega'] = (string) $actId;
    if ($delivered) {
      $update['estado'] = 'Entregado';
    }
    $update = $schema->filterTableData($table, $update);
    if ($update) {
      $this->db->update($table, $update, ['_ID' => $contractId]);
    }
  }

  /**
   * Lo que hacía el JetForm al entregar: historial, caso cerrado, caso del cliente, inmueble arrendado y despublicado,
   * ficha de WordPress y estudio de aseguradora.
   *
   * @param array<string,mixed> $context @param array<string,mixed> $row @param array<string,mixed> $actor @param array<string,string> $meta
   */
  private function deliveryActDelivered(SchemaInspector $schema, array $context, int $actId, array $row, array $actor, string $employeeId, int $postId, array $meta, int $now): void
  {
    $ticket = $context['ticket'];
    $ticketId = (int) $ticket['_ID'];
    $nowSql = date('Y-m-d H:i:s', $now);
    $name = (string) ($actor['name'] ?? Auth::user());
    $common = ['cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'fecha' => $now, 'id_empleado' => $employeeId];

    $history = $this->db->table('jet_cct_historial_del_ticket');
    if ($schema->tableExists($history)) {
      $this->db->insert($history, $schema->filterTableData($history, $common + [
        'id_ticket' => (string) $ticketId, 'nombre' => $name, 'correo' => $actor['email'] ?? '', 'celular' => $actor['phone'] ?? '', 'id_acta_entrega' => (string) $actId,
        'respuesta' => '<p>Se ha elaborado el acta de entrega del inmueble de acuerdo al proceso de entrega de este inmueble. Se realizó la entrega del inmueble al nuevo arrendatario y se cerró el caso como inmueble entregado.</p>',
      ]));
    }
    $propertyHistory = $this->db->table('jet_cct_historial_del_inmueble');
    if ($postId > 0 && $schema->tableExists($propertyHistory)) {
      $this->db->insert($propertyHistory, $schema->filterTableData($propertyHistory, $common + [
        'id_ticket' => (string) $ticketId, 'id_inmueble' => (string) $postId, 'funcionario' => $name, 'tipo_reporte' => 'Entregado', 'observacion' => 'Su inmueble ha sido entregado al nuevo arrendatario.',
      ]));
    }

    // Regla del flujo de entrega (la misma del JetForm): el acta cierra el caso como Entregado.
    $tickets = $this->db->table('jet_cct_tickets');
    $this->db->update($tickets, $schema->filterTableData($tickets, [
      'estado' => 'Cerrado', 'estado_administrativo' => 'Entregado', 'estado_acta_entrega' => 'Si', 'id_acta_entrega' => (string) $actId,
      'fecha_actualizacion' => $now, 'cct_modified' => $nowSql,
    ]), ['_ID' => $ticketId]);

    // El caso del cliente está en el contrato (id_ticket_cliente); los casos de entrega no tienen esa columna.
    $clientTicket = (int) $this->correctiveReviewDigits($this->correctiveReviewFirstText([$ticket['id_ticket_cliente'] ?? '', $context['contract']['id_ticket_cliente'] ?? '']));
    if ($clientTicket > 0) {
      if ($schema->tableExists($history)) {
        $this->db->insert($history, $schema->filterTableData($history, $common + [
          'id_ticket' => (string) $clientTicket, 'nombre' => $name, 'correo' => $actor['email'] ?? '', 'celular' => $actor['phone'] ?? '', 'id_acta_entrega' => (string) $actId,
          'respuesta' => '<p>Hola, te contamos que nuestro asistente de recibo y entrega de inmuebles ha entregado su inmueble.</p>',
        ]));
      }
      $this->db->update($tickets, $schema->filterTableData($tickets, ['estado_comercial' => 'Entregado', 'estado' => 'Cerrado', 'fecha_actualizacion' => $now, 'cct_modified' => $nowSql]), ['_ID' => $clientTicket]);
    }

    $propertyData = (int) $this->correctiveReviewDigits($this->correctiveReviewFirstText([$meta['id_inmueble_data'] ?? '', $context['property']['_ID'] ?? '']));
    $properties = $this->db->table('jet_cct_inmuebles');
    if ($propertyData > 0 && $schema->tableExists($properties)) {
      $this->db->update($properties, $schema->filterTableData($properties, ['estado' => 'Arrendado', 'cct_modified' => $nowSql]), ['_ID' => $propertyData]);
    }

    $updates = (int) ($meta['actualizaciones'] ?? 0) + 1;
    $unpublish = $this->db->table('jet_cct_despublicaciones');
    if ($postId > 0 && $schema->tableExists($unpublish)) {
      $this->db->insert($unpublish, $schema->filterTableData($unpublish, $common + [
        'id_inmueble' => (string) $postId, 'empleado' => $name, 'actualizaciones' => (string) $updates, 'id_empleado_dueno' => (string) ($meta['id_empleado'] ?? ''),
        'tipo_publicacion' => (string) ($row['tipo_de_inmueble'] ?? ''), 'categoria_publicacion' => (string) ($row['tipo_negocio'] ?? ''), 'destinacion_publicacion' => (string) ($row['destinacion'] ?? ''),
        'observacion_despublicacion' => 'Arrendado por nosotros', 'estado' => 'Arrendado',
      ]));
    }

    $study = (int) $this->correctiveReviewDigits($this->correctiveReviewFirstText([$ticket['id_estudio_aseguradora'] ?? '', $context['contract']['id_estudio_aseguradora'] ?? '']));
    $studies = $this->db->table('jet_cct_estudios_aseguradoras');
    if ($study > 0 && $schema->tableExists($studies)) {
      $this->db->update($studies, $schema->filterTableData($studies, ['estado_contrato' => 'Entregado', 'cct_modified' => $nowSql]), ['_ID' => $study]);
    }

    if ($postId > 0) {
      $postMeta = [
        'id_acta_entrega' => (string) $actId, 'entregas' => (string) ((int) ($meta['entregas'] ?? 0) + 1), 'actualizaciones' => (string) $updates,
        'actualizado_por' => $employeeId, 'actualizado-por-nombre' => $name, 'fecha-actualizado' => (string) $now, 'fecha-despublicado' => (string) $now,
        'estado' => 'Arrendado', 'observacion-despublicacion' => 'Arrendado por nosotros',
        'servicios-publicos' => DeliveryReviewForm::values($row['servicios_publicos'] ?? ''), 'luz' => (string) ($row['luz'] ?? ''), 'agua' => (string) ($row['agua'] ?? ''), 'gas' => (string) ($row['gas'] ?? ''),
        'tiene-parqueadero' => (string) ($row['tiene_parqueadero'] ?? ''), 'tipo-parqueadero' => (string) ($row['tipo_parqueadero'] ?? ''), 'parqueaderos' => (string) ($row['parqueaderos'] ?? ''),
        'parqueadero' => (string) ($row['numero_parqueadero'] ?? ''), 'tiene-deposito' => (string) ($row['tiene_deposito'] ?? ''), 'depositos' => (string) ($row['depositos'] ?? ''),
      ];
      foreach ($postMeta as $key => $value) {
        $this->deliveryReviewSetPostMeta($postId, $key, $value);
      }
    }
  }

  /**
   * Reporte administrativo de la entrega (antes hook "reporte-administrativos-unificado", tipo entrega): solo si el caso
   * tiene menos de 2 reportes. Tarifa del servicio de la configuración del sistema, como el inventario, y doble con las
   * mismas reglas (amoblado, 2 pisos o más, más de 3 habitaciones).
   *
   * @param array<string,mixed> $row @param array{base:int,servicio:int,transporte:int,total:int,doble:bool,motivos:list<string>} $amounts
   * @param array<string,mixed> $ticket @param array<string,mixed> $actor
   */
  private function deliveryActCreateReport(SchemaInspector $schema, int $actId, array $row, array $amounts, array $ticket, array $actor, string $employeeId, int $now, string $nowSql): string
  {
    $table = $this->db->table('jet_cct_reportes_administrativos');
    $reports = (int) ($ticket['reportes'] ?? 0);
    if (!$schema->tableExists($table) || $reports >= self::$deliveryActMaxReports) {
      return '';
    }
    if ($amounts['base'] <= 0) {
      throw new \DomainException('No se pudo calcular la tarifa de la entrega. Revisa salario, días de trabajo y porcentaje en la configuración del sistema.');
    }
    $fee = $amounts['servicio'];
    $transport = $amounts['transporte'];
    $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
    $request = $this->correctiveReviewFirstText([$ticket['numero_solicitud'] ?? '', $ticket['id_estudio_aseguradora'] ?? '']);
    $this->db->insert($table, $schema->filterTableData($table, [
      'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql,
      'id_ticket' => (string) ($ticket['_ID'] ?? ''), 'id_empleado' => $employeeId, 'creador' => $actor['name'] ?? Auth::user(),
      'fecha' => $now, 'fecha_revision' => $now, 'fecha_ticket' => trim((string) ($ticket['fecha'] ?? '')), 'fue_pagado' => 'No', 'exportado' => 'No',
      'categoria' => self::$deliveryActReportCategory,
      'descripcion' => 'Contrato #' . ($text('contrato') !== '' ? $text('contrato') : 'No asignado') . ' con asegurable #' . ($request !== '' ? $request : 'No asignado') . ': Se hace la entrega formal del inmueble al nuevo arrendatario.' . ($amounts['doble'] ? ' Cobro doble: ' . implode(', ', $amounts['motivos']) . '.' : ''),
      'valor' => (string) ($fee + $transport), 'transporte' => (string) $transport, 'valor_mantenimiento' => (string) $fee, 'valor_revision' => (string) $fee,
      'sucursal' => $text('sucursal'), 'contrato' => $text('contrato'), 'inmueble' => $text('inmueble'), 'arrendatario' => $text('arrendatario'),
      'id_contrato' => $text('id_contrato'), 'id_inmueble' => $text('id_inmueble'), 'id_acta_entrega' => (string) $actId,
      'id_estudio_aseguradora' => trim((string) ($ticket['id_estudio_aseguradora'] ?? '')), 'numero_solicitud' => trim((string) ($ticket['numero_solicitud'] ?? '')),
    ]));
    $reportId = (int) $this->db->lastInsertId();
    $acts = $this->db->table('jet_cct_actas_de_entrega');
    if ($reportId > 0 && ($link = $schema->filterTableData($acts, ['id_reporte_administrativo' => (string) $reportId, 'transporte' => (string) $transport]))) {
      $this->db->update($acts, $link, ['_ID' => $actId]);
    }
    $tickets = $this->db->table('jet_cct_tickets');
    if ($ticketUpdate = $schema->filterTableData($tickets, ['reportes' => (string) ($reports + 1), 'tuvo_reporte' => 'Si'])) {
      $this->db->update($tickets, $ticketUpdate, ['_ID' => (int) ($ticket['_ID'] ?? 0)]);
    }
    return ' Reporte administrativo #' . $reportId . ' por ' . $this->format_cop_currency($fee + $transport) . '.';
  }

  /**
   * Si el documento va a generar cobro, «¿Cobrar transporte?» se responde siempre: antes venía en «No» y los reportes
   * quedaban con transporte 0 sin que nadie lo decidiera. @param array<string,mixed> $ticket
   */
  private function requireTransportChoice(array $ticket, int $maxReports): void
  {
    if ((int) ($ticket['reportes'] ?? 0) < $maxReports && !in_array((string) (is_scalar($_POST['con_transporte'] ?? null) ? $_POST['con_transporte'] : ''), ['Si', 'No'], true)) {
      throw new \DomainException('Responde si se cobra el transporte: Sí o No.');
    }
  }

  /**
   * Cobro de la entrega y del recibo con las reglas del inventario: amoblado, pisos y habitaciones. Las habitaciones son la
   * mayor cantidad entre el inventario y la ficha del inmueble (CCT y post): un inventario viejo puede traerla incompleta.
   * @param array<string,mixed> $context @return array{base:int,servicio:int,transporte:int,total:int,doble:bool,motivos:list<string>}
   */
  private function deliveryActAmounts(array $context, bool $withTransport): array
  {
    $inventory = (array) ($context['inventory'] ?? []);
    $property = (array) ($context['property'] ?? []);
    $category = trim((string) ($inventory['categoria_inventario'] ?? ''));
    if ($category === '' && strcasecmp(trim((string) ($property['amoblado'] ?? '')), 'Si') === 0) {
      $category = InventorySchema::FURNISHED;
    }
    $postId = (int) $this->correctiveReviewDigits($this->correctiveReviewFirstText([$context['ticket']['id_inmueble'] ?? '', $context['contract']['id_inmueble'] ?? '']));
    $meta = $this->deliveryReviewPostMeta($postId, ['habitaciones']);
    $rooms = max(InventorySchema::roomCount($inventory), InventorySchema::quantity($property['habitaciones'] ?? 0), InventorySchema::quantity($meta['habitaciones'] ?? 0));
    return InventoryBilling::amounts($this->inventoryConfig(), $category, InventorySchema::floorCount($inventory), $withTransport, $rooms);
  }

  /** Aviso interno (Notificaciones internas › Entregas). @param array<string,mixed> $row @param array<string,mixed> $ticket @param array<string,mixed> $actor */
  private function deliveryActNotify(string $event, int $actId, array $row, array $ticket, array $actor, string $note): int
  {
    if ($event === 'acta_entrega_creada') {
      // También por WhatsApp a los mismos funcionarios configurados (los que tienen celular).
      $field = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
      $this->internalWhatsAppAlert($event, 'Inmueble ' . $field('inmueble') . ' entregado' . ($field('contrato') !== '' ? ' (contrato #' . $field('contrato') . ')' : '') . ($field('direccion') !== '' ? ', ' . $field('direccion') : '') . ': ' . (trim((string) ($actor['name'] ?? '')) ?: 'Un funcionario') . ' registró el acta de entrega #' . $actId . '. Arrendatario: ' . ($field('arrendatario') ?: '-') . '. El caso quedó cerrado y el inmueble Arrendado.' . (trim($note) !== '' ? ' ' . trim($note) : ''), $actor, $event . ':' . $actId, 'entrega');
    }
    try {
      $configured = $this->correctiveReviewInternalEmailRecipients($event);
      $recipients = $this->correctiveReviewUniqueEmailRecipients(array_map(static fn(array $item): array => $item + ['role' => 'funcionario_configurado'], $configured));
      $copies = array_column($configured, 'email');
      $recipients = \SCM\Support\InternalEmailCopies::recipients($recipients, $copies);
      if ($recipients === []) {
        return 0;
      }
      $e = static fn(string $value): string => \SCM\Support\EmailTemplate::e($value);
      $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
      $ticketLabel = trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) ($ticket['_ID'] ?? '');
      $subject = 'Inmueble #' . $text('inmueble') . ' entregado' . ($text('contrato') !== '' ? ' del contrato #' . $text('contrato') : '');
      $actorName = trim((string) ($actor['name'] ?? '')) ?: 'Un funcionario';
      $buttons = [['url' => self::signedDeliveryActPublicUrl($actId), 'label' => 'Ver acta de entrega']];
      $inventoryId = (int) $this->correctiveReviewDigits($text('id_inventario'));
      $reviewId = (int) $this->correctiveReviewDigits($text('id_revision_entrega'));
      if ($reviewId > 0) $buttons[] = ['url' => self::signedDeliveryReviewPublicUrl($reviewId), 'label' => 'Ver revisión'];
      if ($inventoryId > 0) $buttons[] = ['url' => self::signedInventoryPublicUrl($inventoryId), 'label' => 'Ver inventario'];
      $queue = new \SCM\Support\EmailQueue($this->db);
      $queued = 0;
      foreach ($recipients as $recipient) {
        $name = trim((string) ($recipient['name'] ?? '')) ?: 'Usuario';
        $content = '<p style="margin:0 0 16px;font-weight:600;">' . (count($copies) > 1 ? 'Apreciado equipo' : 'Apreciado(a) ' . $e($name)) . ':</p>'
          . '<p style="margin:0 0 14px;line-height:1.65;"><b>' . $e($actorName) . '</b> registró el acta de entrega #' . $actId
          . ' del inmueble <b>' . $e($text('inmueble')) . '</b>' . ($text('direccion') !== '' ? ' ubicado en <b>' . $e($text('direccion')) . '</b>' : '') . ': el inmueble fue entregado al nuevo arrendatario.</p>'
          . '<p style="margin:0;line-height:1.65;"><b>Arrendatario:</b> ' . $e($text('arrendatario')) . (trim($note) !== '' ? '<br>' . $e(trim($note)) : '') . '</p>';
        $html = \SCM\Support\EmailTemplate::render($subject, $content, $buttons !== [] ? ['buttons' => $buttons] : []);
        $queued += $queue->enqueue((string) $recipient['email'], $subject, $html, [
          'source_module' => 'acta_entrega', 'internal_action' => $event, 'internal_cc' => $copies, 'destination_name' => $name,
          'dedupe_key' => $event . ':' . $actId . ':' . strtolower((string) $recipient['email']),
          'payload' => ['reply_to' => (string) ($actor['email'] ?? '')],
          'meta' => ['event' => $event, 'id_acta_entrega' => $actId, 'id_ticket' => $ticketLabel, 'contrato' => $text('contrato'), 'actor' => $actorName],
        ]);
      }
      return $queued;
    } catch (\Throwable $error) {
      error_log('[acta-entrega] notificaciones ' . $event . ' #' . $actId . ': ' . $error->getMessage());
      return 0;
    }
  }

  /**
   * Aviso al consultor de entrega del caso (consultor_entrega, con su correo y celular): el inmueble que cerró ya se
   * entregó. Correo y WhatsApp (plantilla de avisos generales) en cola. No se le envía si él mismo registró el acta, ni
   * el correo si ya lo recibe como funcionario configurado en «Acta de entrega registrada».
   * @param array<string,mixed> $row @param array<string,mixed> $ticket @param array<string,mixed> $actor
   * @return array{email:int,whatsapp:int}
   */
  private function deliveryActConsultantNotice(int $actId, array $row, array $ticket, array $actor): array
  {
    $sent = ['email' => 0, 'whatsapp' => 0];
    try {
      $notice = $this->deliveryActConsultantMessage($actId, $row, $ticket, $actor);
      if ($notice === null) return $sent;
      $event = 'acta_entrega_consultor';
      $configured = array_map(static fn(array $item): string => mb_strtolower((string) ($item['email'] ?? ''), 'UTF-8'), $this->correctiveReviewInternalEmailRecipients('acta_entrega_creada'));
      if ($notice['email'] !== '' && !in_array($notice['email'], $configured, true)) {
        $sent['email'] = (new \SCM\Support\EmailQueue($this->db))->enqueue($notice['email'], $notice['subject'], $notice['html'], [
          'source_module' => 'acta_entrega', 'internal_action' => $event, 'destination_name' => $notice['name'],
          'dedupe_key' => $event . ':' . $actId . ':' . $notice['email'], 'payload' => ['reply_to' => (string) ($actor['email'] ?? '')],
          'meta' => ['event' => $event, 'id_acta_entrega' => $actId, 'id_ticket' => (string) ($ticket['_ID'] ?? ''), 'contrato' => trim((string) ($row['contrato'] ?? '')), 'actor' => (string) ($actor['name'] ?? '')],
        ]) > 0 ? 1 : 0;
      }
      // Si ya es uno de los funcionarios de «Acta de entrega registrada», ese WhatsApp ya le llega: no se le repite.
      $selected = array_fill_keys(array_map('strval', $this->internalNotificationRecipientsForAction('acta_entrega_creada')), true);
      $staffPhones = [];
      foreach ($selected === [] ? [] : $this->internalNotificationFuncionarioOptions() as $staff) {
        if (isset($selected[(string) ($staff['id'] ?? '')])) $staffPhones[] = \SCM\Modules\TicketCompletion\CompletionPolicy::phone((string) ($staff['phone'] ?? ''));
      }
      if ($notice['phone'] !== '' && !in_array(\SCM\Modules\TicketCompletion\CompletionPolicy::phone($notice['phone']), array_filter($staffPhones), true)) {
        $sent['whatsapp'] = $this->generalWhatsApp($notice['phone'], $notice['name'], $notice['whatsapp'], $actor, $event, $event . ':' . $actId, 'entrega') ? 1 : 0;
      }
    } catch (\Throwable $error) {
      error_log('[acta-entrega] aviso al consultor #' . $actId . ': ' . $error->getMessage());
    }
    return $sent;
  }

  /**
   * Destinatario y textos del aviso al consultor de entrega, o null si el caso no tiene consultor con correo o celular, o
   * si el consultor es quien registró el acta.
   * @param array<string,mixed> $row @param array<string,mixed> $ticket @param array<string,mixed> $actor
   * @return array{name:string,email:string,phone:string,subject:string,html:string,whatsapp:string}|null
   */
  private function deliveryActConsultantMessage(int $actId, array $row, array $ticket, array $actor): ?array
  {
    $text = static fn(array $source, string $key): string => trim((string) preg_replace('/\s+/u', ' ', (string) ($source[$key] ?? '')));
    $name = $text($ticket, 'consultor_entrega');
    $email = mb_strtolower($text($ticket, 'consultor_entrega_correo'), 'UTF-8');
    $phone = $text($ticket, 'consultor_entrega_celular');
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) $email = '';
    if (strlen((string) preg_replace('/\D+/', '', $phone)) < 10) $phone = '';
    if ($name === '' || ($email === '' && $phone === '')) return null;
    $digits = static fn(string $value): string => substr((string) preg_replace('/\D+/', '', $value), -10);
    $actorEmail = mb_strtolower(trim((string) ($actor['email'] ?? '')), 'UTF-8');
    if (($email !== '' && $email === $actorEmail) || ($phone !== '' && $digits($phone) === $digits((string) ($actor['phone'] ?? '')))) return null;
    $actorName = trim((string) ($actor['name'] ?? '')) ?: 'Un funcionario';
    $property = $text($row, 'inmueble');
    $contract = $text($row, 'contrato');
    $address = $text($row, 'direccion');
    $tenant = $text($row, 'arrendatario');
    $date = DeliveryDate::long($row['fecha_entrega'] ?? '');
    $url = self::signedDeliveryActPublicUrl($actId);
    $what = 'el inmueble ' . $property . ($contract !== '' ? ' (contrato #' . $contract . ')' : '') . ($address !== '' ? ', ' . $address . ',' : '');
    $e = static fn(string $value): string => \SCM\Support\EmailTemplate::e($value);
    $subject = 'Inmueble #' . $property . ' entregado' . ($contract !== '' ? ' del contrato #' . $contract : '');
    $content = '<p style="margin:0 0 16px;font-weight:600;">Apreciado(a) ' . $e($name) . ':</p>'
      . '<p style="margin:0 0 14px;line-height:1.65;">Te contamos que <b>' . $e($what) . '</b> ya fue entregado al arrendatario' . ($tenant !== '' ? ' <b>' . $e($tenant) . '</b>' : '') . ($date !== '' ? ' el ' . $e($date) : '') . '. Eres el consultor de entrega de este caso.</p>'
      . '<p style="margin:0;line-height:1.65;"><b>' . $e($actorName) . '</b> registró el acta de entrega #' . $actId . '. Puedes consultarla con el botón.</p>';
    return [
      'name' => $name, 'email' => $email, 'phone' => $phone, 'subject' => $subject,
      'html' => \SCM\Support\EmailTemplate::render($subject, $content, ['buttons' => [['url' => $url, 'label' => 'Ver acta de entrega']]]),
      'whatsapp' => 'Te contamos que ' . $what . ' ya fue entregado al arrendatario' . ($tenant !== '' ? ' ' . $tenant : '') . ($date !== '' ? ' el ' . $date : '') . '. Eres el consultor de entrega de este caso. ' . $actorName . ' registró el acta de entrega #' . $actId . '. Consúltala aquí: ' . $url,
    ];
  }

  /**
   * Correo al propietario: su inmueble fue entregado (el mismo del JetForm), con la revisión, el inventario, el
   * registro fotográfico y su portal. Firma el coordinador contractual.
   * @param array<string,mixed> $row @param array<string,mixed> $ticket @param array<string,string> $branch
   */
  private function deliveryActOwnerEmail(int $actId, array $row, array $ticket, array $branch): int
  {
    $email = mb_strtolower(trim((string) ($row['correo_propietario'] ?? '')), 'UTF-8');
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
      return 0;
    }
    try {
      $e = static fn(string $value): string => \SCM\Support\EmailTemplate::e($value);
      $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
      $subject = 'Inmueble #' . $text('inmueble') . ' entregado del contrato #' . $text('contrato');
      $buttons = [['url' => self::signedDeliveryActPublicUrl($actId), 'label' => 'Ver acta de entrega']];
      $reviewId = (int) $this->correctiveReviewDigits($text('id_revision_entrega'));
      $inventoryId = (int) $this->correctiveReviewDigits($text('id_inventario'));
      if ($reviewId > 0) $buttons[] = ['url' => self::signedDeliveryReviewPublicUrl($reviewId), 'label' => 'Ver revisión antes de la ocupación'];
      if ($inventoryId > 0) $buttons[] = ['url' => self::signedInventoryPublicUrl($inventoryId), 'label' => 'Ver inventario inicial'];
      if (preg_match('#^https?://#i', $text('registro_fotografico')) === 1) $buttons[] = ['url' => $text('registro_fotografico'), 'label' => 'Ver registro fotográfico'];
      $buttons[] = ['url' => 'https://sucasainmobiliaria.com.co/propietario', 'label' => 'Entrar a mi cuenta'];
      $coordinator = trim((string) ($branch['nombre_contractual'] ?? ''));
      $content = '<p style="margin:0 0 16px;font-weight:600;">Apreciado(a) ' . $e($text('propietario') ?: 'propietario') . ':</p>'
        . '<p style="margin:0 0 14px;line-height:1.65;">Su inmueble <b>' . $e($text('inmueble')) . '</b>' . ($text('direccion') !== '' ? ' ubicado en <b>' . $e($text('direccion')) . '</b>' : '') . ' ha sido entregado al nuevo arrendatario.</p>'
        . '<p style="margin:0 0 14px;line-height:1.65;">Recuerde que tiene acceso al portal de propietarios usando su número de documento como usuario y contraseña.</p>'
        . ($coordinator !== '' ? '<p style="margin:0;line-height:1.65;">Cordialmente: <b>' . $e($coordinator) . '</b>' . (trim((string) ($branch['celular_contractual'] ?? '')) !== '' ? ' · ' . $e((string) $branch['celular_contractual']) : '') . ' - Coordinador contractual, SKC SuCasa Inmobiliaria.</p>' : '');
      $html = \SCM\Support\EmailTemplate::render($subject, $content, ['buttons' => $buttons]);
      return (new \SCM\Support\EmailQueue($this->db))->enqueue($email, $subject, $html, [
        'source_module' => 'acta_entrega', 'destination_name' => $text('propietario'),
        'dedupe_key' => 'acta_entrega_propietario:' . $actId . ':' . $email,
        'payload' => ['reply_to' => trim((string) ($branch['correo_contractual'] ?? ''))],
        'meta' => ['event' => 'acta_entrega_propietario', 'id_acta_entrega' => $actId, 'id_ticket' => (string) ($ticket['_ID'] ?? '')],
      ]);
    } catch (\Throwable $error) {
      error_log('[acta-entrega] correo propietario #' . $actId . ': ' . $error->getMessage());
      return 0;
    }
  }
}
