<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\DeliveryAct\DeliveryDate;
use SCM\Modules\DeliveryAct\ServiceData;
use SCM\Modules\DeliveryReview\DeliveryReviewForm;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Modules\Inventory\InventoryBilling;
use SCM\Modules\Inventory\InventorySchema;
use SCM\Modules\ReceiptReview\ReceiptReviewData;
use SCM\Modules\TicketCompletion\CompletionPolicy;
use SCM\Support\PhotoRecordLink;
use SCM\Support\ReceiptLinks;
use SCM\Support\SchemaInspector;

/**
 * Recibo de inmueble nativo en los casos de recibo (docs/recibo-inmueble-nativo.md). Reemplaza los JetForm "Añadir
 * revision de recibo" (con su hook anadir-revision-recibo y el reporte-administrativos-unificado) y "Añadir acta de
 * recibo", sus correos fijos y los escenarios de Make.
 *
 * Flujo: el contrato necesita inventario (si no tiene, el caso crea el inventario anterior, sin cobro ni envío). Con
 * inventario se hace la revisión antes de la desocupación: crea la revisión (estado final de cada elemento frente al
 * inventario) y su acta (lo encontrado), que se envía a firma al arrendatario o su delegado. Con la revisión hecha sale el
 * acta de recibo: cierra el caso como Recibido, el contrato queda Recibido/Ex y el inmueble sin arrendatario;
 * también se envía a firma. Cada uno genera su reporte administrativo (máximo 2 por caso), doble si el inmueble
 * es amoblado, de 2 pisos o más o de más de 3 habitaciones.
 */
trait HandlesReceiptActions
{
  private static string $receiptReviewReportCategory = 'Revision antes de la desocupacion';
  private static string $receiptActReportCategory = 'Recibo';
  private static int $receiptMaxReports = 2;

  public function canAccessReceipt(int $ticketId): bool
  {
    return $this->canAccessCorrectiveReview($ticketId) || (Auth::isLoggedIn() && $ticketId > 0 && $this->canAccessDashboardTab('recibo'));
  }

  // ── Revisión antes de la desocupación ────────────────────────────────────────

  public function ajax_handler_receipt_review(): void
  {
    $this->verifyCsrf();
    if (!$this->canUseDashboardAction('delivery_review_manage')) {
      $this->jsonFail('No tienes permiso para gestionar revisiones antes de la desocupación.');
    }
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    $operation = trim((string) ($_POST['operation'] ?? 'read'));
    try {
      if (!$this->canAccessReceipt($ticketId)) {
        http_response_code(403);
        $this->jsonFail('No tienes permiso para gestionar el recibo de este caso.');
      }
      $id = (int) ($_POST['review_id'] ?? 0);
      $context = $this->receiptContext($ticketId);
      $result = [];
      $mode = 'list';
      if ($operation === 'create') {
        $result = $this->receiptReviewCreate($context);
      } elseif ($operation === 'update') {
        $result = $this->receiptReviewUpdate($context, $id);
      } elseif ($operation === 'new') {
        $this->receiptRequireInventory($context);
        $mode = 'new';
      } elseif ($operation === 'edit') {
        $this->deliverySignatureGuardChange('acta_revision', $this->receiptReviewActOf($context, $id), 'editar');
        $mode = 'edit';
      } elseif (in_array($operation, ['sign_form', 'sign_send', 'sign_void'], true)) {
        $sign = (array) $this->deliverySignatureOperation('acta_revision', $operation, $this->receiptTarget($context['review_acts'], $id, 'El acta de revisión'), $context['ticket']);
        if ($sign['form'] !== '') {
          $this->jsonOk(['html' => '<div class="scm-acta scm-corrective-review scm-preventive-review scm-receipt">' . $sign['form'] . '</div>']);
        }
        $result = $sign['result'];
      } elseif ($operation !== 'read') {
        throw new \DomainException('Operación de la revisión no válida.');
      }
      $context = $this->receiptContext($ticketId);
      if ($mode === 'list' && $context['reviews'] === [] && $operation === 'read' && $context['inventory'] !== []) {
        $mode = 'new';
      }
      $this->jsonOk($result + ['html' => $this->renderReceiptReviewPanel($context, $mode, $id)]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  // ── Acta de recibo ───────────────────────────────────────────────────────────

  public function ajax_handler_receipt_act(): void
  {
    $this->verifyCsrf();
    if (!$this->canUseDashboardAction('inventory_manage')) {
      $this->jsonFail('No tienes permiso para gestionar actas de recibo.');
    }
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    $operation = trim((string) ($_POST['operation'] ?? 'read'));
    try {
      if (!$this->canAccessReceipt($ticketId)) {
        http_response_code(403);
        $this->jsonFail('No tienes permiso para gestionar el recibo de este caso.');
      }
      $id = (int) ($_POST['review_id'] ?? 0);
      $context = $this->receiptContext($ticketId);
      $result = [];
      $mode = 'list';
      if ($operation === 'create') {
        $result = $this->receiptActCreate($context);
      } elseif ($operation === 'update') {
        $result = $this->receiptActUpdate($context, $id);
      } elseif ($operation === 'new') {
        $this->receiptRequireReview($context);
        $mode = 'new';
      } elseif ($operation === 'edit') {
        $this->deliverySignatureGuardChange('acta_recibo', $this->receiptTarget($context['acts'], $id, 'El acta de recibo'), 'editar');
        $mode = 'edit';
      } elseif (in_array($operation, ['sign_form', 'sign_send', 'sign_void'], true)) {
        $sign = (array) $this->deliverySignatureOperation('acta_recibo', $operation, $this->receiptTarget($context['acts'], $id, 'El acta de recibo'), $context['ticket']);
        if ($sign['form'] !== '') {
          $this->jsonOk(['html' => '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act">' . $sign['form'] . '</div>']);
        }
        $result = $sign['result'];
      } elseif ($operation !== 'read') {
        throw new \DomainException('Operación del acta de recibo no válida.');
      }
      $context = $this->receiptContext($ticketId);
      if ($mode === 'list' && $context['acts'] === [] && $operation === 'read' && $context['reviews'] !== []) {
        $mode = 'new';
      }
      $this->jsonOk($result + ['html' => $this->renderReceiptActPanel($context, $mode, $id)]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  // ── Contexto ─────────────────────────────────────────────────────────────────

  /**
   * Caso, contrato, inmueble, inventario del contrato (o el anterior creado desde el caso), revisiones con sus actas y
   * actas de recibo del caso.
   * @return array<string,mixed>
   */
  private function receiptContext(int $ticketId): array
  {
    $ticket = $this->correctiveReviewTicket($ticketId);
    if (!$ticket) {
      throw new \DomainException('No se encontró el caso seleccionado.');
    }
    $contract = $this->correctiveReviewContract($ticket);
    $property = $this->correctiveReviewProperty($ticket, $contract);
    $keys = array_values(array_unique(array_filter([(string) $ticketId, trim((string) ($ticket['id_ticket'] ?? ''))], static fn(string $key): bool => $key !== '')));
    $byTicket = function (string $table) use ($keys): array {
      $table = $this->db->table($table);
      if (!$this->table_exists($table)) {
        return [];
      }
      $marks = implode(',', array_fill(0, count($keys), '?'));
      return $this->db->getResults("SELECT * FROM `{$table}` WHERE `id_ticket` IN ({$marks}) AND COALESCE(`cct_status`, 'publish') = 'publish' ORDER BY `_ID` ASC", $keys);
    };
    $inventories = $this->db->table('jet_cct_inventario');
    $inventory = [];
    $inventoryId = $this->correctiveReviewDigits($contract['id_inventario'] ?? '');
    if ($inventoryId !== '') {
      $inventory = $this->db->getRow("SELECT * FROM `{$inventories}` WHERE `_ID` = ? AND COALESCE(`cct_status`, 'publish') <> 'trash' LIMIT 1", [$inventoryId]) ?: [];
    }
    if ($inventory === []) {
      $inventory = (array) (array_reverse($byTicket('jet_cct_inventario'))[0] ?? []);
    }
    $reviews = $byTicket('jet_cct_revision_recibo');
    $reviewActs = [];
    $actTable = $this->db->table('jet_cct_actas_revision_desocupacion');
    if ($reviews !== [] && $this->table_exists($actTable)) {
      $ids = array_map(static fn(array $row): string => (string) $row['_ID'], $reviews);
      $marks = implode(',', array_fill(0, count($ids), '?'));
      $reviewActs = $this->db->getResults("SELECT * FROM `{$actTable}` WHERE `id_revision` IN ({$marks}) AND COALESCE(`cct_status`, 'publish') = 'publish' ORDER BY `_ID` ASC", $ids);
    }
    return ['ticket' => $ticket, 'contract' => $contract, 'property' => $property, 'inventory' => $inventory, 'reviews' => $reviews, 'review_acts' => $reviewActs, 'acts' => $byTicket('jet_cct_actas_de_recibo')];
  }

  /** @param array<string,mixed> $context */
  private function receiptRequireInventory(array $context): void
  {
    if ($context['inventory'] === []) {
      throw new \DomainException('El contrato no tiene inventario: primero crea el inventario anterior (Complementarias › Crear inventario anterior). La revisión compara el inmueble con ese inventario.');
    }
  }

  /**
   * La revisión y el acta de recibo solo se crean en un caso de recibo abierto (el panel lo cumple; esto lo hace valer
   * también en el servidor). Un caso cerrado sin acta (p. ej. el arrendatario se quedó) no debe dejar el contrato
   * Recibido, el inmueble Por publicar ni generar cobro. @param array<string,mixed> $context
   */
  private function receiptRequireOpenCase(array $context): void
  {
    $topic = mb_strtolower(trim((string) ($context['ticket']['tema_ayuda'] ?? '')), 'UTF-8');
    if (!in_array($topic, ['recibo de inmuebles', 'recibo de inmueble', 'recibos de inmuebles'], true)) {
      throw new \DomainException('Este caso no es de recibo de inmuebles: la revisión y el acta de recibo se hacen desde un caso de recibo.');
    }
    if (strcasecmp(trim((string) ($context['ticket']['estado'] ?? '')), 'Cerrado') === 0) {
      throw new \DomainException('Este caso de recibo ya está cerrado: no se registran documentos nuevos. Si el inmueble sí se va a recibir, crea un caso de recibo nuevo.');
    }
  }

  /** @param array<string,mixed> $context */
  private function receiptRequireReview(array $context): void
  {
    if ($context['reviews'] === []) {
      throw new \DomainException('Primero haz la revisión antes de la desocupación: el acta de recibo sale después de la revisión.');
    }
  }

  /** @param list<array<string,mixed>> $rows @return array<string,mixed> */
  private function receiptTarget(array $rows, int $id, string $label): array
  {
    foreach ($rows as $row) {
      if ((int) ($row['_ID'] ?? 0) === $id) {
        return $row;
      }
    }
    throw new \DomainException($label . ' no pertenece a este caso o ya no existe.');
  }

  /** Acta de la revisión (por el número de la revisión). @param array<string,mixed> $context @return array<string,mixed> */
  private function receiptReviewActOf(array $context, int $reviewId): array
  {
    foreach ($context['review_acts'] as $row) {
      if ((int) ($row['id_revision'] ?? 0) === $reviewId) {
        return $row;
      }
    }
    return [];
  }

  // ── Panel de la revisión ─────────────────────────────────────────────────────

  /** @param array<string,mixed> $context */
  private function renderReceiptReviewPanel(array $context, string $mode, int $id): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    if ($mode !== 'list') {
      return '<div class="scm-acta scm-corrective-review scm-preventive-review scm-receipt">' . $this->renderReceiptReviewForm($context, $mode === 'edit' ? $this->receiptTarget($context['reviews'], $id, 'La revisión') : []) . '</div>';
    }
    $html = '<div class="scm-acta scm-corrective-review scm-preventive-review scm-receipt"><section class="scm-corrective-existing"><h3>Revisión antes de la desocupación</h3>';
    foreach ($context['reviews'] as $row) {
      $reviewId = (int) $row['_ID'];
      $act = $this->receiptReviewActOf($context, $reviewId);
      $actId = (int) ($act['_ID'] ?? 0);
      $html .= '<article><div class="scm-corrective-existing-info">'
        . '<strong>Revisión #' . $h((string) $reviewId) . ($actId > 0 ? ' · acta #' . $h((string) $actId) : '') . '</strong>'
        . '<span>' . $h(DeliveryDate::long($row['fecha'] ?? '') ?: '-') . ' · ' . $h((string) ($row['creador'] ?? '')) . '</span>'
        . '<span>Arrendatario: ' . $h(trim((string) ($row['arrendatario'] ?? '')) ?: '-') . ' · Inmueble ' . $h(trim((string) ($row['inmueble'] ?? '')) ?: '-') . '</span>'
        . ($act !== [] ? $this->renderDeliverySignatureBlock('acta_revision', $act) : '')
        . '</div><div class="scm-corrective-existing-actions">'
        . '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-open-iframe data-iframe-url="' . $h(ReceiptLinks::url(ReceiptLinks::REVIEW, $reviewId)) . '" data-iframe-title="Revisión antes de la desocupación #' . $h((string) $reviewId) . '">Ver revisión</button>'
        . ($actId > 0 ? '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-open-iframe data-iframe-url="' . $h(ReceiptLinks::url(ReceiptLinks::REVIEW_ACT, $actId)) . '" data-iframe-title="Acta de revisión #' . $h((string) $actId) . '">Ver acta</button>'
          . '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-copy-link="' . $h(ReceiptLinks::signed(ReceiptLinks::REVIEW_ACT, $actId)) . '" title="Enlace para compartir; abre sin iniciar sesión">Copiar vínculo</button>' : '')
        . ($act !== [] && $this->deliverySignatureLocked($act) ? '' : '<button type="button" class="scm-acta-button scm-acta-secondary" data-receipt-review-edit-btn="' . $h((string) $reviewId) . '">Editar</button>')
        . '</div></article>';
    }
    if ($context['reviews'] === []) {
      $html .= $context['inventory'] !== []
        ? '<p class="scm-inv-hint">Este caso aún no tiene revisión antes de la desocupación.</p><button type="button" class="scm-acta-button" data-receipt-review-new>Hacer la revisión</button>'
        : '<p class="scm-inv-hint">El contrato no tiene inventario: primero crea el inventario anterior (Complementarias › Crear inventario anterior). La revisión compara el inmueble con ese inventario.</p>';
    }
    return $html . '<span data-corrective-review-message aria-live="polite"></span></section></div>';
  }

  /** Lo que el formulario trae lleno al crear: contrato, inventario y caso. @param array<string,mixed> $context @return array<string,mixed> */
  private function receiptDefaults(array $context): array
  {
    $contract = $context['contract'];
    $inventory = $context['inventory'];
    $ticket = $context['ticket'];
    $first = fn(array $values): string => $this->correctiveReviewFirstText($values);
    $defaults = [
      'cedula_arrendatario' => $first([$contract['documento_arrendatario'] ?? '', $inventory['cedula_arrendatario'] ?? '']),
      'cedula_delegado' => $first([$contract['documento_delegado'] ?? '', $inventory['cedula_delegado'] ?? '']),
    ];
    foreach (['registro_fotografico', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'tiene_delegado', 'delegado', 'correo_delegado', 'celular_delegado', 'servicios_publicos', 'luz', 'agua', 'gas', 'medidor_luz', 'medidor_agua', 'medidor_gas', 'lectura_inicial_luz', 'lectura_inicial_agua', 'lectura_inicial_gas'] as $key) {
      $defaults[$key] = $first([$contract[$key] ?? '', $inventory[$key] ?? '', $ticket[$key] ?? '']);
    }
    // Lo que trae la revisión (si ya se hizo) manda para el acta: es lo más reciente.
    $review = (array) (array_reverse($context['reviews'])[0] ?? []);
    foreach (['registro_fotografico', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'arrendatario', 'cedula_arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'tiene_delegado', 'delegado', 'cedula_delegado', 'correo_delegado', 'celular_delegado', 'luz', 'agua', 'gas'] as $key) {
      if (trim((string) ($review[$key] ?? '')) !== '') $defaults[$key] = trim((string) $review[$key]);
    }
    return $defaults;
  }

  /**
   * Servicios marcados en el formulario. La revisión y el acta no tienen columna `servicios_publicos`: al editar se
   * deducen de los servicios que tienen número (NIC, póliza, contrato) o medidor; si no hay ninguno, los del contrato.
   * Sin esto, editar dejaba todos los servicios desmarcados y borraba sus datos al guardar.
   * @param array<string,mixed> $values @param array<string,mixed> $context @return array<int,string>
   */
  private function receiptServices(array $values, array $context): array
  {
    if (trim((string) ($values['servicios_publicos'] ?? '')) !== '') return DeliveryReviewForm::values($values['servicios_publicos']);
    $found = [];
    foreach (['Energia' => 'luz', 'Agua' => 'agua', 'Gas' => 'gas'] as $service => $key) {
      if (trim((string) ($values[$key] ?? '')) !== '' || trim((string) ($values['medidor_' . $key] ?? '')) !== '') $found[] = $service;
    }
    return $found !== [] ? $found : DeliveryReviewForm::values($context['contract']['servicios_publicos'] ?? '');
  }

  /** Datos que pide la revisión y el acta: parqueadero, depósito, arrendatario y delegado. @param array<string,string> $values */
  private function receiptPartyFields(array $values, callable $h): string
  {
    $v = static fn(string $key): string => trim((string) ($values[$key] ?? ''));
    $input = static fn(string $name, string $label, string $type = 'text', bool $required = true, string $extra = ''): string => '<label class="scm-delivery-field"><span>' . $h($label) . ($required ? ' *' : '') . '</span><input type="' . $type . '" name="' . $h($name) . '" value="' . $h($v($name)) . '" maxlength="190"' . ($required ? ' required' : '') . $extra . '></label>';
    $yesNo = static function (string $name, string $label) use ($v, $h): string {
      $out = '<div class="scm-prev-choice" role="radiogroup" aria-label="' . $h($label) . '">';
      foreach (['Si' => 'Sí', 'No' => 'No'] as $value => $text) {
        $out .= '<label><input type="radio" name="' . $h($name) . '" value="' . $value . '" required' . (strcasecmp($v($name), $value) === 0 ? ' checked' : '') . '><span>' . $text . '</span></label>';
      }
      return $out . '</div>';
    };
    $parking = '<select name="tipo_parqueadero" required><option value="">Selecciona</option>';
    foreach (DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_PARKING) ?: array_filter([$v('tipo_parqueadero')]) as $option) {
      $parking .= '<option value="' . $h($option) . '"' . ($option === $v('tipo_parqueadero') ? ' selected' : '') . '>' . $h($option) . '</option>';
    }
    $parking .= '</select>';
    return '<div class="scm-delivery-grid">'
      . '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>¿Tiene parqueadero? *</legend>' . $yesNo('tiene_parqueadero', '¿Tiene parqueadero?')
      . '<div class="scm-delivery-grid scm-delivery-grid--3" data-delivery-when="tiene_parqueadero=Si"' . ($v('tiene_parqueadero') === 'Si' ? '' : ' hidden') . '>'
      . '<label class="scm-delivery-field"><span>Tipo *</span>' . $parking . '</label>' . $input('parqueaderos', 'Cantidad', 'text', true, ' inputmode="numeric" placeholder="Ej.: 1"') . $input('numero_parqueadero', 'Número(s)', 'text', true, ' placeholder="Ej.: 12, 13"') . '</div></fieldset>'
      . '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>¿Tiene depósito? *</legend>' . $yesNo('tiene_deposito', '¿Tiene depósito?')
      . '<div data-delivery-when="tiene_deposito=Si"' . ($v('tiene_deposito') === 'Si' ? '' : ' hidden') . '>' . $input('depositos', 'Cantidad', 'text', true, ' inputmode="numeric" placeholder="Ej.: 1"') . '</div></fieldset></div>'
      . '<h4 class="scm-delivery-section-title">Arrendatario que entrega</h4><p class="scm-prev-muted">Con estos datos se le envía el documento a firma: revisa que el correo y el celular (10 dígitos, para WhatsApp) estén bien escritos.</p><div class="scm-delivery-grid scm-delivery-grid--3">'
      . $input('arrendatario', 'Nombre') . $input('cedula_arrendatario', 'Documento') . $input('correo_arrendatario', 'Correo', 'email') . $input('celular_arrendatario', 'Celular', 'tel', true, ' inputmode="tel" placeholder="Ej.: 3001234567"') . '</div>'
      . '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>¿Entrega un delegado del arrendatario? *</legend>' . $yesNo('tiene_delegado', '¿Tiene delegado?') . '<p class="scm-prev-muted scm-delivery-toggle-help">Marca Sí si otra persona entrega en nombre del arrendatario: el documento se le envía a firma al delegado, no al arrendatario.</p>'
      . '<div class="scm-delivery-grid scm-delivery-grid--3" data-delivery-when="tiene_delegado=Si"' . ($v('tiene_delegado') === 'Si' ? '' : ' hidden') . '>'
      . $input('delegado', 'Delegado') . $input('cedula_delegado', 'Documento') . $input('correo_delegado', 'Correo', 'email') . $input('celular_delegado', 'Celular', 'tel', true, ' inputmode="tel" placeholder="Ej.: 3001234567"') . '</div></fieldset>';
  }

  /** @param array<string,mixed> $context @param array<string,mixed> $row */
  private function renderReceiptReviewForm(array $context, array $row): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $editing = $row !== [];
    $this->receiptRequireInventory($context);
    $inventory = $context['inventory'];
    $values = $editing ? $row : $this->receiptDefaults($context);
    $v = static fn(string $key): string => trim((string) ($values[$key] ?? ''));
    $furnished = strcasecmp(trim((string) ($inventory['categoria_inventario'] ?? '')), InventorySchema::FURNISHED) === 0;
    // Al editar se muestran los espacios guardados; al crear, los del inventario.
    $spaces = $editing ? ReceiptReviewData::fromRecord($row) : ReceiptReviewData::spaces($inventory);
    $states = DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_STATE) ?: ['Bueno', 'Regular', 'Malo'];
    $results = DeliveryReviewForm::glossary($this->db, ReceiptReviewData::GLOSSARY_RESULT) ?: ['No requiere intervencion', 'Requiere intervencion', 'No apto para arrendar'];
    $steps = ['datos' => 'Datos', 'espacios' => 'Espacios'] + ($furnished ? ['muebles' => 'Muebles'] : []) + ['cierre' => 'Cierre'];
    $select = static function (string $name, array $options, string $current, string $placeholder, string $extra = '') use ($h): string {
      $out = '<select name="' . $h($name) . '"' . $extra . '><option value="">' . $h($placeholder) . '</option>';
      foreach ($options as $option) {
        $out .= '<option value="' . $h($option) . '"' . ($option === $current ? ' selected' : '') . '>' . $h($option) . '</option>';
      }
      return $out . '</select>';
    };
    // Cada elemento del inventario como fila (igual que el inventario): lo que dice el inventario a la izquierda y el
    // estado final con botones Bueno / Regular / Malo a la derecha.
    $tone = static fn(string $state): string => 'is-' . (preg_replace('/[^a-z]/', '', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $state) ?: $state)) ?: 'otro');
    $spaceTable = function (array $space, bool $furniture) use ($h, $states, $tone): string {
      $rows = $furniture ? $space['furniture'] : $space['rows'];
      if ($rows === []) {
        return '';
      }
      $key = (string) $space['key'];
      $field = $furniture ? 'mf' : 'f';
      $body = '';
      foreach ($rows as $i => $item) {
        $name = 'espacios[' . $key . '][' . $field . '][' . $i . ']';
        $initial = trim((string) ($item['e'] ?? ''));
        $final = (string) ($item['f'] ?? '');
        $meta = implode(' · ', array_filter([trim((string) ($item['c'] ?? '')) !== '' ? 'Cant. ' . trim((string) $item['c']) : '', $furniture ? '' : trim((string) ($item['m'] ?? ''))], static fn(string $part): bool => $part !== ''));
        $note = trim((string) ($item['o'] ?? ''));
        $buttons = '';
        foreach ($states as $state) {
          $buttons .= '<label class="' . $h($tone($state)) . '"><input type="radio" name="' . $h($name) . '" value="' . $h($state) . '" required' . ($state === $final ? ' checked' : '') . '><span>' . $h($state) . '</span></label>';
        }
        $body .= '<div class="scm-receipt-item" data-receipt-row>'
          . '<div class="scm-receipt-item-info"><strong>' . $h(trim((string) ($item['d'] ?? '')) ?: 'Elemento') . '</strong>'
          . ($meta !== '' ? '<span class="scm-receipt-item-meta">' . $h($meta) . '</span>' : '')
          . ($note !== '' && !ReceiptReviewData::isNone($note) ? '<span class="scm-receipt-item-note">' . nl2br($h($note)) . '</span>' : '') . '</div>'
          . '<div class="scm-receipt-item-initial" data-receipt-initial="' . $h($initial) . '"><small>Inicial</small><span class="scm-receipt-chip ' . $h($tone($initial)) . '">' . $h($initial ?: '-') . '</span></div>'
          . '<div class="scm-receipt-item-final"><small>Estado final *</small><div class="scm-receipt-states" role="radiogroup" aria-label="Estado final de ' . $h($item['d'] ?? '') . '">' . $buttons . '</div></div>'
          . '</div>';
      }
      $obsName = 'espacios[' . $key . '][' . ($furniture ? 'mobs' : 'obs') . ']';
      $obs = (string) ($furniture ? ($space['obs_furniture'] ?? '') : ($space['obs'] ?? ''));
      return '<fieldset class="scm-prev-block scm-receipt-space"><legend>' . $h($space['title']) . ($furniture ? ' · muebles' : '') . '</legend>'
        . '<div class="scm-receipt-space-head"><span>' . count($rows) . ' ' . (count($rows) === 1 ? 'elemento' : 'elementos') . ' del inventario</span>'
        . '<button type="button" class="scm-acta-button scm-acta-secondary scm-receipt-same" data-receipt-same>Todo igual al inventario</button></div>'
        . '<div class="scm-receipt-items">' . $body . '</div>'
        . '<div class="scm-delivery-obs"><label class="scm-prev-observation"><span>Observaciones encontradas (daños, faltantes o sugerencias)</span><textarea name="' . $h($obsName) . '" rows="2" maxlength="2000" placeholder="Ninguna">' . $h(ReceiptReviewData::isNone($obs) ? '' : $obs) . '</textarea></label></div></fieldset>';
    };
    $spacesHtml = '';
    $furnitureHtml = '';
    foreach ($spaces as $space) {
      $spacesHtml .= $spaceTable($space, false);
      if ($furnished) $furnitureHtml .= $spaceTable($space, true);
    }
    $services = $this->receiptServices($values, $context);
    $serviceFields = '';
    foreach (['Energia' => ['luz', 'Energía (NIC)'], 'Agua' => ['agua', 'Agua (póliza)'], 'Gas' => ['gas', 'Gas (contrato)']] as $service => [$key, $label]) {
      $serviceFields .= '<label class="scm-delivery-field" data-delivery-when="servicios_publicos=' . $h($service) . '"' . (in_array($service, $services, true) ? '' : ' hidden') . '><span>' . $h($label) . ' *</span><input type="text" name="' . $key . '" maxlength="60" required data-service-rule="id" value="' . $h($v($key)) . '"></label>';
    }
    $reports = (int) ($context['ticket']['reportes'] ?? 0);
    $charge = '';
    if (!$editing && $reports < self::$receiptMaxReports) {
      $preview = $this->receiptAmounts($context, false);
      $charge = '<fieldset class="scm-prev-block"><legend>Cobro</legend><p class="scm-prev-muted">Se genera el reporte administrativo de la revisión por ' . $h($this->format_cop_currency($preview['servicio'])) . ($preview['doble'] ? ' (doble: ' . $h(implode(', ', $preview['motivos'])) . ')' : '') . '.</p>'
        . '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>¿Cobrar transporte (' . $h($this->format_cop_currency(InventoryBilling::transport($this->inventoryConfig()))) . ')? *</legend><div class="scm-prev-choice" role="radiogroup" aria-label="¿Cobrar transporte?">'
        . '<label><input type="radio" name="con_transporte" value="Si" required><span>Sí</span></label><label><input type="radio" name="con_transporte" value="No" required><span>No</span></label></div></fieldset></fieldset>';
    }
    $reviewId = (int) ($row['_ID'] ?? 0);
    $summary = [
      'Contrato' => trim((string) ($context['contract']['contrato'] ?? '')) ?: '-',
      'Inmueble' => trim((string) ($context['contract']['inmueble'] ?? '')) ?: '-',
      'Dirección' => $this->correctiveReviewFirstText([$context['contract']['direccion'] ?? '', $inventory['direccion'] ?? '']) ?: '-',
      'Propietario' => trim((string) ($context['contract']['propietario'] ?? '')) ?: '-',
      'Inventario' => '#' . ($inventory['_ID'] ?? '') . ' · ' . (trim((string) ($inventory['categoria_inventario'] ?? '')) ?: '-'),
    ];
    $nav = '';
    $n = 0;
    foreach ($steps as $key => $label) {
      $n++;
      $nav .= '<li><button type="button" data-prev-goto="' . $key . '"' . ($n === 1 ? ' aria-current="step"' : '') . '><span>' . $n . '</span>' . $h($label) . '</button></li>';
    }
    $summaryHtml = '';
    foreach ($summary as $label => $value) {
      $summaryHtml .= '<div><span>' . $h($label) . '</span><strong>' . $h($value) . '</strong></div>';
    }
    return '<form class="scm-prev-wizard scm-delivery-wizard scm-receipt-wizard scm-svc-look" data-receipt-review-form' . ($editing ? ' data-receipt-review-edit' : '') . ($this->canUseInventoryVoice() ? ' data-delivery-voice' : '')
      . ' data-receipt-review-version="' . $h($editing ? hash('sha256', (string) ($row['cct_modified'] ?? '') . $reviewId) : 'new-' . ($inventory['_ID'] ?? '')) . '" autocomplete="off" novalidate>'
      . '<input type="hidden" name="ticket_pk" value="' . $h((string) ($context['ticket']['_ID'] ?? '')) . '">' . ($editing ? '<input type="hidden" name="review_id" value="' . $reviewId . '">' : '')
      . '<ol class="scm-prev-steps" data-prev-steps>' . $nav . '</ol><div class="scm-prev-progress" aria-hidden="true"><span data-prev-progress></span></div>'
      . '<p class="scm-delivery-autosave"><span class="material-symbols-outlined" aria-hidden="true">cloud_done</span>Lo que escribas se guarda solo en este equipo y en el servidor mientras terminas: puedes cerrar y continuar después.</p>'
      . '<section class="scm-prev-step" data-prev-step="datos"><header><h3>' . ($editing ? 'Editando la revisión antes de la desocupación #' . $reviewId : 'Nueva revisión antes de la desocupación') . '</h3><p>Confirma los datos. Lo que ya estaba en el contrato y en el inventario aparece diligenciado.</p></header>'
      . '<div class="scm-prev-summary">' . $summaryHtml . '</div><div class="scm-delivery-grid scm-delivery-grid--3">'
      . ($editing ? '<label class="scm-delivery-field"><span>Fecha y hora de la revisión *</span><input type="datetime-local" name="fecha" required value="' . $h(DeliveryDate::input($row['fecha'] ?? '')) . '"></label>' : '')
      . '<label class="scm-delivery-field"><span>Enlace del registro fotográfico *</span><input type="text" inputmode="url" name="registro_fotografico" required maxlength="500" value="' . $h($v('registro_fotografico')) . '" placeholder="https://drive.google.com/drive/folders/…"></label></div>'
      . '<p class="scm-prev-muted">Sube a la carpeta de Drive del inmueble las fotos del estado en que lo encuentras y pega aquí el enlace compartido.</p>'
      . $this->receiptPartyFields(array_map(static fn($value): string => is_scalar($value) ? (string) $value : '', $values), $h) . '</section>'
      . '<section class="scm-prev-step" data-prev-step="espacios" hidden><header><h3>Espacios</h3><p>Para cada elemento del inventario #' . $h((string) ($inventory['_ID'] ?? '')) . ' elige el estado en que lo encuentras. «Todo igual al inventario» copia el estado inicial y luego cambias solo lo distinto. Escribe lo encontrado en cada espacio (si no hay nada, queda «Ninguna»).</p></header>'
      . ($spacesHtml !== '' ? $spacesHtml : '<p class="scm-prev-muted">El inventario no tiene elementos registrados. Escribe lo encontrado en las observaciones del cierre.</p>') . '</section>'
      . ($furnished ? '<section class="scm-prev-step" data-prev-step="muebles" hidden><header><h3>Muebles y enseres</h3><p>El inmueble es amoblado: revisa cada mueble del inventario.</p></header>' . ($furnitureHtml !== '' ? $furnitureHtml : '<p class="scm-prev-muted">El inventario no tiene muebles registrados.</p>') . '</section>' : '')
      . '<section class="scm-prev-step" data-prev-step="cierre" hidden><header><h3>Cierre</h3><p>Observaciones generales, servicios públicos y resultado.' . ($editing ? '' : ' La fecha y la hora de la revisión se registran solas al guardar, cuando termina el proceso.') . '</p></header>'
      . '<div class="scm-delivery-obs"><label class="scm-prev-observation"><span>Observaciones generales</span><textarea name="observaciones" rows="3" maxlength="3000" placeholder="Ninguna">' . $h(ReceiptReviewData::isNone($v('observaciones')) ? '' : $v('observaciones')) . '</textarea></label></div>'
      . '<fieldset class="scm-prev-block"><legend>Servicios públicos</legend><div class="scm-delivery-chips" role="group" aria-label="Servicios públicos">'
      . implode('', array_map(static fn(string $service): string => '<label><input type="checkbox" name="servicios_publicos[]" value="' . $h($service) . '"' . (in_array($service, $services, true) ? ' checked' : '') . '><span>' . $h($service === 'Energia' ? 'Energía' : $service) . '</span></label>', ['Energia', 'Agua', 'Gas']))
      . '</div><div class="scm-delivery-grid scm-delivery-grid--3">' . $serviceFields . '</div></fieldset>'
      . '<label class="scm-delivery-field"><span>Resultado de la revisión *</span>' . $select('resultado_revision', $results, $editing ? (string) ($row['resultado_revision'] ?? '') : '', 'Elige un resultado', ' required') . '</label>'
      . $charge . '</section>'
      . '<footer class="scm-prev-nav"><button type="button" class="scm-acta-button scm-acta-secondary" data-prev-back hidden>Anterior</button>'
      . ($context['reviews'] !== [] ? '<button type="button" class="scm-acta-button scm-acta-secondary" data-receipt-review-list>Volver</button>' : '')
      . '<span data-corrective-review-message aria-live="polite"></span><button type="button" class="scm-acta-button" data-prev-next>Siguiente</button>'
      . '<button type="submit" class="scm-acta-button" data-prev-submit hidden>' . ($editing ? 'Guardar cambios' : 'Guardar revisión') . '</button></footer></form>';
  }

  // ── Entrada común ────────────────────────────────────────────────────────────

  /**
   * Parqueadero, depósito, arrendatario, delegado y servicios del formulario, validados.
   * @return array<string,string>
   */
  private function receiptPartyInput(): array
  {
    $text = static fn(string $key, int $max = 190): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($_POST[$key] ?? null) ? (string) $_POST[$key] : '')), 0, $max, 'UTF-8');
    $yes = static fn(string $key): string => in_array($text($key), ['Si', 'No'], true) ? $text($key) : '';
    $columns = [];
    foreach (['tiene_parqueadero' => '¿tiene parqueadero?', 'tiene_deposito' => '¿tiene depósito?', 'tiene_delegado' => '¿tiene delegado?'] as $key => $label) {
      $columns[$key] = $yes($key);
      if ($columns[$key] === '') throw new \DomainException('Responde ' . $label);
    }
    $required = ['arrendatario' => 'el nombre del arrendatario', 'cedula_arrendatario' => 'el documento del arrendatario', 'correo_arrendatario' => 'el correo del arrendatario', 'celular_arrendatario' => 'el celular del arrendatario'];
    if ($columns['tiene_parqueadero'] === 'Si') $required += ['tipo_parqueadero' => 'el tipo de parqueadero', 'parqueaderos' => 'la cantidad de parqueaderos', 'numero_parqueadero' => 'el número del parqueadero'];
    if ($columns['tiene_deposito'] === 'Si') $required += ['depositos' => 'la cantidad de depósitos'];
    if ($columns['tiene_delegado'] === 'Si') $required += ['delegado' => 'el nombre del delegado', 'cedula_delegado' => 'el documento del delegado', 'correo_delegado' => 'el correo del delegado', 'celular_delegado' => 'el celular del delegado'];
    foreach (['tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'depositos', 'arrendatario', 'cedula_arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'delegado', 'cedula_delegado', 'correo_delegado', 'celular_delegado'] as $key) {
      $columns[$key] = $text($key);
    }
    foreach ($required as $key => $label) {
      if ($columns[$key] === '') throw new \DomainException('Falta ' . $label . '.');
    }
    foreach (['correo_arrendatario', 'correo_delegado'] as $key) {
      $columns[$key] = mb_strtolower($columns[$key], 'UTF-8');
      if ($columns[$key] !== '' && filter_var($columns[$key], FILTER_VALIDATE_EMAIL) === false) throw new \DomainException('El correo ' . ($key === 'correo_delegado' ? 'del delegado' : 'del arrendatario') . ' no es válido.');
    }
    // El celular recibe el enlace de firma por WhatsApp: con menos de 10 dígitos no llega.
    foreach (['celular_arrendatario' => 'del arrendatario', 'celular_delegado' => 'del delegado'] as $key => $who) {
      if ($columns[$key] !== '' && strlen((string) preg_replace('/\D/', '', $columns[$key])) < 10) throw new \DomainException('El celular ' . $who . ' debe tener al menos 10 dígitos (le llega el enlace de firma por WhatsApp).');
    }
    if ($columns['tiene_parqueadero'] !== 'Si') foreach (['tipo_parqueadero', 'parqueaderos', 'numero_parqueadero'] as $key) $columns[$key] = '';
    if ($columns['tiene_deposito'] !== 'Si') $columns['depositos'] = '';
    if ($columns['tiene_delegado'] !== 'Si') foreach (['delegado', 'cedula_delegado', 'correo_delegado', 'celular_delegado'] as $key) $columns[$key] = '';
    $services = array_values(array_intersect(['Agua', 'Gas', 'Energia'], array_map('strval', (array) ($_POST['servicios_publicos'] ?? []))));
    $columns['servicios_publicos'] = serialize($services);
    foreach (['Energia' => 'luz', 'Agua' => 'agua', 'Gas' => 'gas'] as $service => $key) {
      $columns[$key] = in_array($service, $services, true) ? $text($key, 60) : '';
      if (in_array($service, $services, true) && ($error = ServiceData::identifierError(['luz' => 'El NIC de energía', 'agua' => 'La póliza de agua', 'gas' => 'El contrato de gas'][$key], $columns[$key])) !== '') throw new \DomainException($error);
    }
    return $columns;
  }

  // ── Crear y editar la revisión ───────────────────────────────────────────────

  /**
   * $at: al crear, la hora de guardar la revisión (cuando termina el proceso), que no se pide; al editar, null y se lee
   * el campo para corregirla.
   * @param array<string,mixed> $context @return array{columns:array<string,string>,detail:list<array<string,mixed>>,act:array<string,string>,with_transport:bool}
   */
  private function receiptReviewInput(array $context, array $spaces, bool $furnished, ?int $at = null): array
  {
    $timezone = (string) ($GLOBALS['scmConfig']['timezone'] ?? 'America/Bogota');
    $date = $at ?? DeliveryDate::parse(is_scalar($_POST['fecha'] ?? null) ? (string) $_POST['fecha'] : '', $timezone);
    if ($date === null) throw new \DomainException('Falta la fecha y hora de la revisión.');
    $photos = PhotoRecordLink::normalize(is_scalar($_POST['registro_fotografico'] ?? null) ? (string) $_POST['registro_fotografico'] : '');
    if (!PhotoRecordLink::isUrl($photos)) throw new \DomainException('Pega el enlace de la carpeta de Drive con el registro fotográfico de la revisión.');
    $columns = $this->receiptPartyInput();
    $states = DeliveryReviewForm::glossary($this->db, InventorySchema::GLOSSARY_STATE) ?: ['Bueno', 'Regular', 'Malo'];
    $detail = ReceiptReviewData::parse($_POST, $spaces, $states, $furnished);
    foreach ($detail as $space) {
      foreach (['rows' => '', 'furniture' => ' (muebles)'] as $part => $suffix) {
        foreach ($space[$part] as $row) {
          if ($row['f'] === '') throw new \DomainException('Falta el estado final de «' . $row['d'] . '» en ' . $space['title'] . $suffix . '.');
        }
      }
    }
    $results = DeliveryReviewForm::glossary($this->db, ReceiptReviewData::GLOSSARY_RESULT) ?: ['No requiere intervencion', 'Requiere intervencion', 'No apto para arrendar'];
    $result = trim((string) ($_POST['resultado_revision'] ?? ''));
    if (!in_array($result, $results, true)) throw new \DomainException('Elige el resultado de la revisión.');
    $observations = mb_substr(trim((string) ($_POST['observaciones'] ?? '')), 0, 3000, 'UTF-8');
    $columns += [
      'fecha' => (string) $date, 'registro_fotografico' => $photos, 'resultado_revision' => $result,
      'observaciones' => ReceiptReviewData::isNone($observations) ? ReceiptReviewData::NONE : $observations,
    ];
    return ['columns' => $columns, 'detail' => $detail, 'with_transport' => (string) ($_POST['con_transporte'] ?? '') === 'Si'];
  }

  /** Datos de la revisión y su acta que salen del caso, el contrato y el inventario. @param array<string,mixed> $context @return array<string,string> */
  private function receiptRecordBase(array $context, array $actor, string $employeeId): array
  {
    $ticket = $context['ticket'];
    $contract = $context['contract'];
    $inventory = $context['inventory'];
    $first = fn(array $values): string => $this->correctiveReviewFirstText($values);
    $branch = $this->preventiveReviewBranch($ticket, $contract);
    $type = $first([$contract['tipo_inmueble'] ?? '', $inventory['tipo_de_inmueble'] ?? '']);
    return [
      'arrendador' => 'SKC SuCasa Inmobiliaria', 'creador' => (string) ($actor['name'] ?? Auth::user()), 'email_creador' => (string) ($actor['email'] ?? ''), 'celular_creador' => (string) ($actor['phone'] ?? ''),
      'id_empleado' => $employeeId, 'coordinador' => (string) ($branch['nombre_contractual'] ?? ''), 'email_coordinador' => (string) ($branch['correo_contractual'] ?? ''), 'celular_coordinador' => (string) ($branch['celular_contractual'] ?? ''),
      'sucursal' => $first([$ticket['id_sucursal'] ?? '', $contract['sucursal'] ?? '']), 'id_ticket' => (string) ($ticket['_ID'] ?? ''),
      'id_inmueble' => $this->correctiveReviewDigits($first([$ticket['id_inmueble'] ?? '', $contract['id_inmueble'] ?? ''])),
      'id_contrato' => $this->correctiveReviewDigits($first([$contract['_ID'] ?? '', $ticket['id_contrato'] ?? ''])),
      'id_inventario' => (string) ($inventory['_ID'] ?? ''), 'contrato' => $first([$contract['contrato'] ?? '', $ticket['contrato'] ?? '']),
      'inmueble' => $first([$contract['inmueble'] ?? '', $inventory['inmueble'] ?? '', $ticket['inmueble'] ?? '']),
      'direccion' => $first([$contract['direccion'] ?? '', $inventory['direccion'] ?? '', $ticket['direccion'] ?? '']),
      'tipo_de_inmueble' => str_starts_with($type, 'a:') ? '' : $type,
      'tipo_negocio' => $first([$contract['gestion_inmueble'] ?? '', $inventory['tipo_negocio'] ?? '']), 'destinacion' => $first([$contract['destinacion_inmueble'] ?? '', $inventory['destinacion'] ?? '']),
      'categoria' => (string) ($inventory['categoria_inventario'] ?? ''),
      'id_propietario' => $first([$ticket['id_propietario'] ?? '', $contract['id_propietario'] ?? '']), 'id_arrendatario' => $first([$ticket['id_arrendatario'] ?? '', $contract['id_arrendatario'] ?? '']),
      'propietario' => $first([$contract['propietario'] ?? '', $ticket['propietario'] ?? '']), 'correo_propietario' => $first([$contract['correo_propietario'] ?? '', $ticket['correo_propietario'] ?? '']),
      'celular_propietario' => $first([$contract['celular_propietario'] ?? '', $ticket['celular_propietario'] ?? '']),
    ];
  }

  /** @param array<string,mixed> $context @return array<string,mixed> */
  private function receiptReviewCreate(array $context): array
  {
    if ($context['reviews'] !== []) {
      throw new \DomainException('Este caso ya tiene la revisión #' . $context['reviews'][0]['_ID'] . '. Edítala si hace falta.');
    }
    $this->receiptRequireOpenCase($context);
    $this->receiptRequireInventory($context);
    $ticket = $context['ticket'];
    $contract = $context['contract'];
    $inventory = $context['inventory'];
    $this->correctiveReviewValidateContext($ticket, $contract, $context['property']);
    $furnished = strcasecmp(trim((string) ($inventory['categoria_inventario'] ?? '')), InventorySchema::FURNISHED) === 0;
    $input = $this->receiptReviewInput($context, ReceiptReviewData::spaces($inventory), $furnished, time());
    $this->requireTransportChoice((array) $ticket, self::$receiptMaxReports);
    $schema = new SchemaInspector($this->db);
    $reviews = $this->db->table('jet_cct_revision_recibo');
    $acts = $this->db->table('jet_cct_actas_revision_desocupacion');
    if (!$schema->tableExists($reviews) || !$schema->tableExists($acts)) {
      throw new \DomainException('No existen las tablas de la revisión de recibo.');
    }
    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $base = $this->receiptRecordBase($context, $actor, $employeeId) + ['cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql];
    $inventoryCounts = ['habitaciones' => (string) ($inventory['cantidad_habitaciones'] ?? ''), 'banos' => (string) ($inventory['cantidad_banos'] ?? '')];
    $detail = ReceiptReviewData::encode($input['detail']);
    $pdo = $this->db->pdo();
    $notes = '';
    $charge = ''; // El cobro va en el mensaje para quien registra, no en el aviso interno.
    try {
      $pdo->beginTransaction();
      $reviewRow = $schema->filterTableData($reviews, $base + $input['columns'] + $inventoryCounts + ReceiptReviewData::reviewColumns($input['detail']) + ['detalle_espacios' => $detail]);
      if (!$this->db->insert($reviews, $reviewRow)) throw new \DomainException('No fue posible guardar la revisión.');
      $reviewId = (int) $this->db->lastInsertId();
      $actRow = $schema->filterTableData($acts, $base + $input['columns'] + ReceiptReviewData::actColumns($input['detail']) + ['detalle_espacios' => $detail, 'id_revision' => (string) $reviewId, 'estado_firma' => DeliverySignature::NOT_SENT]);
      if (!$this->db->insert($acts, $actRow)) throw new \DomainException('No fue posible guardar el acta de la revisión.');
      $actId = (int) $this->db->lastInsertId();
      $this->receiptReviewApply($schema, $context, $reviewId, $actId, $input['columns'], $now, $nowSql);
      $this->receiptHistory($schema, $context, $actor, $employeeId, $now, 'Se ha elaborado la revisión antes de la desocupación #' . $reviewId . ' (acta #' . $actId . ') de acuerdo al proceso de recibo. Procederemos a realizar el acta de recibo al revisar y confirmar que todos los detalles dentro del inmueble estén correctamente.', ['id_revision_recibo' => (string) $reviewId, 'id_acta_revision' => (string) $actId], 'Revision de recibo', 'Se ha realizado una revisión antes de la desocupación a su inmueble.');
      $notes .= $charge = $this->receiptReport($schema, $context, self::$receiptReviewReportCategory, 'Se realiza la revision antes de la desocupacion para verificar el estado actual del inmueble frente al inventario inicial.', ['id_revision_recibo' => (string) $reviewId], $base, $input['with_transport'], $actor, $employeeId, $now, $nowSql);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      if ($error instanceof \DomainException) throw $error;
      error_log('[revision-recibo] create ticket #' . ($ticket['_ID'] ?? '') . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible guardar la revisión antes de la desocupación.');
    }
    $saved = $this->db->getRow("SELECT * FROM `{$reviews}` WHERE `_ID` = ? LIMIT 1", [$reviewId]) ?: $reviewRow;
    $savedAct = $this->db->getRow("SELECT * FROM `{$acts}` WHERE `_ID` = ? LIMIT 1", [$actId]) ?: $actRow + ['_ID' => $actId];
    $this->receiptNotify('revision_recibo_creada', $saved, $ticket, $actor, 'registró la revisión antes de la desocupación #' . $reviewId, trim(str_replace($charge, '', $notes)), [
      ['url' => ReceiptLinks::signed(ReceiptLinks::REVIEW, $reviewId), 'label' => 'Ver revisión'], ['url' => ReceiptLinks::signed(ReceiptLinks::REVIEW_ACT, $actId), 'label' => 'Ver acta de la revisión'],
    ], 'Revisión antes de la desocupación del contrato #' . trim((string) ($saved['contrato'] ?? '')));
    $this->receiptOwnerEmail('revision', $saved, $ticket, ['url' => ReceiptLinks::signed(ReceiptLinks::REVIEW, $reviewId), 'label' => 'Consultar informe de inspección']);
    return ['message' => 'Revisión #' . $reviewId . ' y su acta #' . $actId . ' guardadas.' . $notes . ' ' . $this->deliverySignatureAutoSend('acta_revision', $savedAct, $ticket), 'review_id' => (string) $reviewId];
  }

  /** @param array<string,mixed> $context @return array<string,mixed> */
  private function receiptReviewUpdate(array $context, int $reviewId): array
  {
    $row = $this->receiptTarget($context['reviews'], $reviewId, 'La revisión');
    $act = $this->receiptReviewActOf($context, $reviewId);
    if ($act !== []) $this->deliverySignatureGuardChange('acta_revision', $act, 'editar');
    $furnished = strcasecmp((trim((string) ($row['categoria'] ?? '')) ?: trim((string) ($context['inventory']['categoria_inventario'] ?? ''))), InventorySchema::FURNISHED) === 0;
    $spaces = array_map(static fn(array $space): array => ['key' => $space['key'], 'title' => $space['title'], 'rows' => array_map(static fn(array $item): array => array_diff_key($item, ['f' => 1]), $space['rows']), 'furniture' => array_map(static fn(array $item): array => array_diff_key($item, ['f' => 1]), $space['furniture'])], ReceiptReviewData::fromRecord($row));
    $input = $this->receiptReviewInput($context, $spaces, $furnished);
    $schema = new SchemaInspector($this->db);
    $reviews = $this->db->table('jet_cct_revision_recibo');
    $acts = $this->db->table('jet_cct_actas_revision_desocupacion');
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $detail = ReceiptReviewData::encode($input['detail']);
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      $this->db->update($reviews, $schema->filterTableData($reviews, $input['columns'] + ReceiptReviewData::reviewColumns($input['detail']) + ['detalle_espacios' => $detail, 'cct_modified' => $nowSql]), ['_ID' => $reviewId]);
      if ($act !== []) {
        $this->db->update($acts, $schema->filterTableData($acts, $input['columns'] + ReceiptReviewData::actColumns($input['detail']) + ['detalle_espacios' => $detail, 'cct_modified' => $nowSql]), ['_ID' => (int) $act['_ID']]);
      }
      $this->receiptReviewApply($schema, $context, $reviewId, (int) ($act['_ID'] ?? 0), $input['columns'], $now, $nowSql, false);
      $this->deliverySignatureHistory('acta_revision', (int) ($act['_ID'] ?? 0), $context['ticket'], $this->ticketCompletionActor(), 'Se editó la revisión antes de la desocupación #' . $reviewId . '.');
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      error_log('[revision-recibo] update #' . $reviewId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible guardar los cambios de la revisión.');
    }
    return ['message' => 'Revisión #' . $reviewId . ' actualizada.' . $this->deliverySignatureResendAfterEdit('acta_revision', (int) ($act['_ID'] ?? 0), (array) $context['ticket']), 'review_id' => (string) $reviewId];
  }

  /**
   * Lo que hacía el JetForm y su hook al guardar la revisión: contrato Por recibir con los datos de la revisión, caso En
   * proceso / en ejecución con la revisión y su acta, y ficha del inmueble.
   * @param array<string,mixed> $context @param array<string,string> $columns
   */
  private function receiptReviewApply(SchemaInspector $schema, array $context, int $reviewId, int $actId, array $columns, int $now, string $nowSql, bool $created = true): void
  {
    $contractId = (int) $this->correctiveReviewDigits($context['contract']['_ID'] ?? ($context['ticket']['id_contrato'] ?? ''));
    $contracts = $this->db->table('jet_cct_contratos_arrendamiento');
    if ($contractId > 0 && $schema->tableExists($contracts)) {
      $update = array_intersect_key($columns, array_flip(['arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'tiene_delegado', 'delegado', 'correo_delegado', 'celular_delegado', 'luz', 'agua', 'gas', 'servicios_publicos', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'registro_fotografico']))
        + ['documento_arrendatario' => $columns['cedula_arrendatario'] ?? '', 'documento_delegado' => $columns['cedula_delegado'] ?? '', 'id_revision_recibo' => (string) $reviewId, 'id_acta_revision_desocupacion' => (string) $actId, 'cct_modified' => $nowSql];
      if ($created) $update['estado'] = 'Por recibir';
      if ($update = $schema->filterTableData($contracts, $update)) $this->db->update($contracts, $update, ['_ID' => $contractId]);
    }
    if ($created) {
      // Regla del flujo de recibo (la del JetForm y su hook): el caso sigue En proceso, en ejecución.
      $tickets = $this->db->table('jet_cct_tickets');
      $this->db->update($tickets, $schema->filterTableData($tickets, [
        'estado' => 'En proceso', 'estado_administrativo' => CompletionPolicy::EXECUTION_STATE, 'id_revision_recibo' => (string) $reviewId, 'id_acta_revision_desocupacion' => (string) $actId,
        'estado_rev_recibo' => 'Si', 'estado_acta_desocupacion' => 'Si', 'resultado_revision_recibo' => $columns['resultado_revision'] ?? '', 'fecha_actualizacion' => $now, 'cct_modified' => $nowSql,
      ]), ['_ID' => (int) $context['ticket']['_ID']]);
    }
    $postId = (int) $this->correctiveReviewDigits($this->correctiveReviewFirstText([$context['ticket']['id_inmueble'] ?? '', $context['contract']['id_inmueble'] ?? '']));
    if ($postId > 0) {
      foreach (['id_revision_recibo' => (string) $reviewId, 'id_acta_revision_desocupacion' => (string) $actId, 'servicios-publicos' => DeliveryReviewForm::values($columns['servicios_publicos'] ?? ''), 'luz' => $columns['luz'] ?? '', 'agua' => $columns['agua'] ?? '', 'gas' => $columns['gas'] ?? ''] as $key => $value) {
        $this->deliveryReviewSetPostMeta($postId, $key, $value);
      }
    }
  }

  // ── Panel y formulario del acta de recibo ────────────────────────────────────

  /** @param array<string,mixed> $context */
  private function renderReceiptActPanel(array $context, string $mode, int $id): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    if ($mode !== 'list') {
      return '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act">' . $this->renderReceiptActForm($context, $mode === 'edit' ? $this->receiptTarget($context['acts'], $id, 'El acta de recibo') : []) . '</div>';
    }
    $html = '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act"><section class="scm-corrective-existing"><h3>Acta de recibo</h3>';
    foreach ($context['acts'] as $row) {
      $actId = (int) $row['_ID'];
      $html .= '<article><div class="scm-corrective-existing-info">'
        . '<strong>Acta de recibo #' . $h((string) $actId) . '</strong>'
        . '<span>Recibo: ' . $h((DeliveryDate::long($row['fecha_recibo'] ?? '') ?: DeliveryDate::long($row['fecha'] ?? '')) ?: '-') . ' · ' . $h((string) ($row['creador'] ?? '')) . '</span>'
        . '<span>Arrendatario: ' . $h(trim((string) ($row['arrendatario'] ?? '')) ?: '-') . ' · Inmueble ' . $h(trim((string) ($row['inmueble'] ?? '')) ?: '-') . '</span>'
        . $this->renderDeliverySignatureBlock('acta_recibo', $row)
        . '</div><div class="scm-corrective-existing-actions">'
        . '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-open-iframe data-iframe-url="' . $h(ReceiptLinks::url(ReceiptLinks::ACT, $actId)) . '" data-iframe-title="Acta de recibo #' . $h((string) $actId) . '">Ver</button>'
        . '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-copy-link="' . $h(ReceiptLinks::signed(ReceiptLinks::ACT, $actId)) . '" title="Enlace para compartir; abre sin iniciar sesión">Copiar vínculo</button>'
        . ($this->deliverySignatureLocked($row) ? '' : '<button type="button" class="scm-acta-button scm-acta-secondary" data-receipt-act-edit-btn="' . $h((string) $actId) . '">Editar</button>')
        . '</div></article>';
    }
    if ($context['acts'] === []) {
      $html .= $context['reviews'] !== []
        ? '<p class="scm-inv-hint">Este caso aún no tiene acta de recibo.</p><button type="button" class="scm-acta-button" data-receipt-act-new>Crear acta de recibo</button>'
        : '<p class="scm-inv-hint">Primero haz la revisión antes de la desocupación: el acta de recibo sale después de la revisión.</p>';
    }
    return $html . '<span data-corrective-review-message aria-live="polite"></span></section></div>';
  }

  /** @param array<string,mixed> $context @param array<string,mixed> $row */
  private function renderReceiptActForm(array $context, array $row): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $editing = $row !== [];
    if (!$editing) $this->receiptRequireReview($context);
    $values = $editing ? $row : $this->receiptDefaults($context);
    $v = static fn(string $key): string => trim((string) ($values[$key] ?? ''));
    $services = $this->receiptServices($values, $context);
    $field = static fn(string $name, string $label, bool $required = false, string $type = 'text', string $rule = ''): string => '<label class="scm-delivery-field"><span>' . $h($label) . ($required ? ' *' : '') . '</span><input type="' . $type . '" name="' . $h($name) . '" maxlength="60" value="' . $h($v($name)) . '"' . ($required ? ' required' : '') . ($rule !== '' ? ' data-service-rule="' . $rule . '"' : '') . '></label>';
    $serviceBlocks = '';
    foreach (['Energia' => ['luz', 'Energía', 'NIC'], 'Agua' => ['agua', 'Agua', 'Número de póliza'], 'Gas' => ['gas', 'Gas', 'Número de contrato']] as $service => [$key, $label, $number]) {
      $serviceBlocks .= '<fieldset class="scm-prev-block" data-delivery-when="servicios_publicos=' . $h($service) . '"' . (in_array($service, $services, true) ? '' : ' hidden') . '><legend>' . $h($label) . '</legend><div class="scm-delivery-grid scm-delivery-grid--3">'
        . $field($key, $number, true, 'text', 'id') . $field('medidor_' . $key, 'Medidor', true, 'text', 'id') . $field('lectura_inicial_' . $key, 'Lectura inicial', true, 'text', 'reading') . $field('lectura_final_' . $key, 'Lectura final', true, 'text', 'reading') . '</div></fieldset>';
    }
    $reports = (int) ($context['ticket']['reportes'] ?? 0);
    $charge = '';
    if (!$editing && $reports < self::$receiptMaxReports) {
      $preview = $this->receiptAmounts($context, false);
      $charge = '<fieldset class="scm-prev-block"><legend>Cobro</legend><p class="scm-prev-muted">Se genera el reporte administrativo del recibo por ' . $h($this->format_cop_currency($preview['servicio'])) . ($preview['doble'] ? ' (doble: ' . $h(implode(', ', $preview['motivos'])) . ')' : '') . '.</p>'
        . '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>¿Cobrar transporte (' . $h($this->format_cop_currency(InventoryBilling::transport($this->inventoryConfig()))) . ')? *</legend><div class="scm-prev-choice" role="radiogroup" aria-label="¿Cobrar transporte?">'
        . '<label><input type="radio" name="con_transporte" value="Si" required><span>Sí</span></label><label><input type="radio" name="con_transporte" value="No" required><span>No</span></label></div></fieldset></fieldset>';
    }
    $intro = $editing
      ? '<p class="scm-inv-hint">Editar el acta actualiza sus datos y los del contrato. Si ya se envió a firma, al guardar se le reenvía sola la versión nueva al arrendatario (o su delegado) y el enlace anterior deja de servir.</p>'
      : '<p class="scm-inv-hint">Al guardar, el caso queda cerrado como <strong>Recibido</strong>, el contrato como Recibido y el inmueble queda sin el arrendatario. Además se envía de una vez a firma al arrendatario (o su delegado), por correo y WhatsApp.</p>';
    $actId = (int) ($row['_ID'] ?? 0);
    // Datos del caso a la vista: qué contrato e inmueble se recibe y de qué revisión sale el acta.
    $lastReview = (array) (array_reverse($context['reviews'])[0] ?? []);
    $summaryHtml = '';
    foreach ([
      'Contrato' => trim((string) ($context['contract']['contrato'] ?? '')) ?: '-',
      'Inmueble' => trim((string) ($context['contract']['inmueble'] ?? '')) ?: '-',
      'Dirección' => $this->correctiveReviewFirstText([$context['contract']['direccion'] ?? '', $context['inventory']['direccion'] ?? '']) ?: '-',
      'Revisión' => isset($lastReview['_ID']) ? '#' . $lastReview['_ID'] : '-',
    ] as $label => $value) {
      $summaryHtml .= '<div><span>' . $h($label) . '</span><strong>' . $h((string) $value) . '</strong></div>';
    }
    $summaryHtml = '<div class="scm-prev-summary">' . $summaryHtml . '</div>';
    return '<form class="scm-receipt-act scm-delivery-wizard scm-svc-look" data-receipt-act-form' . ($editing ? ' data-receipt-act-edit' : '') . ' data-receipt-act-version="' . $h($editing ? hash('sha256', (string) ($row['cct_modified'] ?? '') . $actId) : 'new') . '" autocomplete="off" novalidate>'
      . '<input type="hidden" name="ticket_pk" value="' . $h((string) ($context['ticket']['_ID'] ?? '')) . '">' . ($editing ? '<input type="hidden" name="review_id" value="' . $actId . '">' : '')
      . '<h3>' . ($editing ? 'Editar acta de recibo #' . $actId : 'Nueva acta de recibo') . '</h3>' . $intro . $summaryHtml
      . $this->receiptPartyFields(array_map(static fn($value): string => is_scalar($value) ? (string) $value : '', $values), $h)
      . '<fieldset class="scm-prev-block"><legend>Servicios públicos</legend><p class="scm-prev-muted">Marca los servicios que tiene el inmueble. La lectura inicial viene del contrato (la de la entrega); en «Lectura final» escribe lo que marca hoy el medidor.</p><div class="scm-delivery-chips" role="group" aria-label="Servicios públicos">'
      . implode('', array_map(static fn(string $service): string => '<label><input type="checkbox" name="servicios_publicos[]" value="' . $h($service) . '"' . (in_array($service, $services, true) ? ' checked' : '') . '><span>' . $h($service === 'Energia' ? 'Energía' : $service) . '</span></label>', ['Energia', 'Agua', 'Gas']))
      . '</div>' . $serviceBlocks . '</fieldset>'
      . '<div class="scm-delivery-obs"><label class="scm-prev-observation"><span>Observaciones adicionales</span><textarea name="observaciones" rows="3" maxlength="3000" placeholder="Ej.: se entregan 2 juegos de llaves y el control del parqueadero. Déjalo vacío si no hay.">' . $h(ReceiptReviewData::isNone($v('observaciones')) ? '' : $v('observaciones')) . '</textarea></label></div>'
      . $charge
      // Al final: la fecha y la hora en que se recibe. Al crear trae la hora actual y, si no se cambia, toma la de guardar.
      . '<fieldset class="scm-prev-block"><legend>Fecha y hora de recibo</legend><div class="scm-delivery-grid scm-delivery-grid--3">'
      . '<label class="scm-delivery-field"><span>Fecha y hora de recibo (hora de Colombia) *</span><input type="datetime-local" name="fecha_recibo" required value="' . $h(DeliveryDate::input($editing ? ($row['fecha_recibo'] ?? '') : '')) . '"' . ($editing ? '' : ' data-receipt-now') . '></label></div>'
      . ($editing ? '' : '<p class="scm-prev-muted">Trae la hora actual: si no la cambias, queda la hora en que guardas el acta.</p>') . '</fieldset>'
      . '<div class="scm-acta-actions"><button type="submit" class="scm-acta-button">' . ($editing ? 'Guardar cambios' : 'Guardar acta de recibo') . '</button>'
      . ($context['acts'] !== [] ? '<button type="button" class="scm-acta-button scm-acta-secondary" data-receipt-act-list>Volver</button>' : '')
      . '<span data-corrective-review-message aria-live="polite"></span></div></form>';
  }

  /** @return array{columns:array<string,string>,with_transport:bool} */
  private function receiptActInput(): array
  {
    $timezone = (string) ($GLOBALS['scmConfig']['timezone'] ?? 'America/Bogota');
    $date = DeliveryDate::parse(is_scalar($_POST['fecha_recibo'] ?? null) ? (string) $_POST['fecha_recibo'] : '', $timezone);
    if ($date === null) throw new \DomainException('Falta la fecha y hora de recibo.');
    $columns = $this->receiptPartyInput();
    $text = static fn(string $key): string => mb_substr(trim((string) (is_scalar($_POST[$key] ?? null) ? $_POST[$key] : '')), 0, 60, 'UTF-8');
    $services = DeliveryReviewForm::values($columns['servicios_publicos']);
    foreach (['Energia' => 'luz', 'Agua' => 'agua', 'Gas' => 'gas'] as $service => $key) {
      $active = in_array($service, $services, true);
      foreach (['medidor_', 'lectura_inicial_', 'lectura_final_'] as $prefix) {
        $columns[$prefix . $key] = $active ? $text($prefix . $key) : '';
      }
      if (!$active) continue;
      // Medidor y lecturas reales (no 0, x, xx…): ServiceData.
      $name = $key === 'luz' ? 'energía' : $key;
      foreach ([ServiceData::identifierError('El medidor de ' . $name, $columns['medidor_' . $key]), ServiceData::readingError('La lectura inicial de ' . $name, $columns['lectura_inicial_' . $key]), ServiceData::readingError('La lectura final de ' . $name, $columns['lectura_final_' . $key])] as $error) {
        if ($error !== '') throw new \DomainException($error);
      }
    }
    $observations = mb_substr(trim((string) ($_POST['observaciones'] ?? '')), 0, 3000, 'UTF-8');
    $columns += ['fecha_recibo' => (string) $date, 'observaciones' => ReceiptReviewData::isNone($observations) ? ReceiptReviewData::NONE : $observations];
    return ['columns' => $columns, 'with_transport' => (string) ($_POST['con_transporte'] ?? '') === 'Si'];
  }

  /** @param array<string,mixed> $context @return array<string,mixed> */
  private function receiptActCreate(array $context): array
  {
    if ($context['acts'] !== []) {
      throw new \DomainException('Este caso ya tiene el acta de recibo #' . $context['acts'][0]['_ID'] . '. Edítala o reenvíala a firma.');
    }
    $this->receiptRequireOpenCase($context);
    $this->receiptRequireReview($context);
    $ticket = $context['ticket'];
    $contract = $context['contract'];
    $this->correctiveReviewValidateContext($ticket, $contract, $context['property']);
    $input = $this->receiptActInput();
    $this->requireTransportChoice((array) $ticket, self::$receiptMaxReports);
    $schema = new SchemaInspector($this->db);
    $table = $this->db->table('jet_cct_actas_de_recibo');
    if (!$schema->tableExists($table)) throw new \DomainException('No existe la tabla de actas de recibo.');
    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $review = (array) array_reverse($context['reviews'])[0];
    $reviewAct = $this->receiptReviewActOf($context, (int) $review['_ID']);
    $base = $this->receiptRecordBase($context, $actor, $employeeId) + ['cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'fecha' => (string) $now];
    $links = [
      'id_revision_recibo' => (string) $review['_ID'], 'id_acta_revision' => (string) ($reviewAct['_ID'] ?? ''),
      'registro_fotografico' => $this->correctiveReviewFirstText([$review['registro_fotografico'] ?? '', $contract['registro_fotografico'] ?? '']),
      'estado_firma' => DeliverySignature::NOT_SENT,
    ];
    $postId = (int) $this->correctiveReviewDigits($base['id_inmueble']);
    $pdo = $this->db->pdo();
    $notes = '';
    $charge = ''; // El cobro va en el mensaje para quien registra, no en el aviso interno.
    try {
      $pdo->beginTransaction();
      // La cesión ya no se registra en el recibo: toda acta nueva queda como «No».
      $insert = $schema->filterTableData($table, $base + $input['columns'] + $links + ['es_cesion' => 'No']);
      if (!$this->db->insert($table, $insert)) throw new \DomainException('No fue posible guardar el acta de recibo.');
      $actId = (int) $this->db->lastInsertId();
      $this->receiptActApply($schema, $context, $actId, $input['columns'], $now, $nowSql, true);
      if ($this->receiptReceived($schema, $context, $actId, $input['columns'], $postId, $now)) $notes .= ' El inmueble quedó Por publicar en el panel comercial.';
      $this->receiptHistory($schema, $context, $actor, $employeeId, $now, 'Se ha elaborado el acta de recibo #' . $actId . ' del inmueble de acuerdo al proceso de recibo. Se recibió el inmueble del arrendatario y se cerró el caso como inmueble recibido.', ['id_acta_recibo' => (string) $actId], 'Recibido', 'Su inmueble ha sido recibido del ex-arrendatario.');
      $notes .= $charge = $this->receiptReport($schema, $context, self::$receiptActReportCategory, 'Se recibe el inmueble por parte del arrendatario y con el visto bueno del propietario.', ['id_acta_recibo' => (string) $actId], $base, $input['with_transport'], $actor, $employeeId, $now, $nowSql);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      if ($error instanceof \DomainException) throw $error;
      error_log('[acta-recibo] create ticket #' . ($ticket['_ID'] ?? '') . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible guardar el acta de recibo.');
    }
    $saved = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$actId]) ?: $insert + ['_ID' => $actId];
    $buttons = [['url' => ReceiptLinks::signed(ReceiptLinks::ACT, $actId), 'label' => 'Ver acta de recibo'], ['url' => ReceiptLinks::signed(ReceiptLinks::REVIEW, (int) $review['_ID']), 'label' => 'Ver revisión']];
    $this->receiptNotify('acta_recibo_creada', $saved, $ticket, $actor, 'registró el acta de recibo #' . $actId . ': el inmueble fue recibido', trim(str_replace($charge, '', $notes)), $buttons, 'Inmueble #' . trim((string) ($saved['inmueble'] ?? '')) . ' recibido del contrato #' . trim((string) ($saved['contrato'] ?? '')));
    $this->receiptOwnerEmail('recibo', $saved, $ticket, ['url' => ReceiptLinks::signed(ReceiptLinks::REVIEW, (int) $review['_ID']), 'label' => 'Ver revisión antes de la desocupación']);
    $this->receiptTenantEmail($saved, $ticket);
    return ['message' => 'Acta de recibo #' . $actId . ' guardada. El caso quedó cerrado como Recibido.' . $notes . ' ' . $this->deliverySignatureAutoSend('acta_recibo', $saved, $ticket), 'review_id' => (string) $actId];
  }

  /** @param array<string,mixed> $context @return array<string,mixed> */
  private function receiptActUpdate(array $context, int $actId): array
  {
    $row = $this->receiptTarget($context['acts'], $actId, 'El acta de recibo');
    $this->deliverySignatureGuardChange('acta_recibo', $row, 'editar');
    $input = $this->receiptActInput();
    $schema = new SchemaInspector($this->db);
    $table = $this->db->table('jet_cct_actas_de_recibo');
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $pdo = $this->db->pdo();
    try {
      $pdo->beginTransaction();
      $this->db->update($table, $schema->filterTableData($table, $input['columns'] + ['cct_modified' => $nowSql]), ['_ID' => $actId]);
      $this->receiptActApply($schema, $context, $actId, $input['columns'], $now, $nowSql, false);
      $this->deliverySignatureHistory('acta_recibo', $actId, $context['ticket'], $this->ticketCompletionActor(), 'Se editó el acta de recibo #' . $actId . '.');
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      error_log('[acta-recibo] update #' . $actId . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible guardar los cambios del acta de recibo.');
    }
    return ['message' => 'Acta de recibo #' . $actId . ' actualizada.' . $this->deliverySignatureResendAfterEdit('acta_recibo', $actId, (array) $context['ticket']), 'review_id' => (string) $actId];
  }

  /** Datos del acta en el contrato (como el JetForm). @param array<string,mixed> $context @param array<string,string> $columns */
  private function receiptActApply(SchemaInspector $schema, array $context, int $actId, array $columns, int $now, string $nowSql, bool $created): void
  {
    $contractId = (int) $this->correctiveReviewDigits($context['contract']['_ID'] ?? ($context['ticket']['id_contrato'] ?? ''));
    $contracts = $this->db->table('jet_cct_contratos_arrendamiento');
    if ($contractId <= 0 || !$schema->tableExists($contracts)) return;
    $update = array_intersect_key($columns, array_flip(['arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'tiene_delegado', 'delegado', 'correo_delegado', 'celular_delegado', 'servicios_publicos', 'luz', 'medidor_luz', 'lectura_inicial_luz', 'lectura_final_luz', 'agua', 'medidor_agua', 'lectura_inicial_agua', 'lectura_final_agua', 'gas', 'medidor_gas', 'lectura_inicial_gas', 'lectura_final_gas', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos', 'fecha_recibo']))
      + ['documento_arrendatario' => $columns['cedula_arrendatario'] ?? '', 'documento_delegado' => $columns['cedula_delegado'] ?? '', 'id_acta_recibo' => (string) $actId, 'cct_modified' => $nowSql];
    if ($created) $update += ['estado' => 'Recibido', 'tipo' => 'Ex'];
    if ($update = $schema->filterTableData($contracts, $update)) $this->db->update($contracts, $update, ['_ID' => $contractId]);
  }

  /**
   * Recibido (como el JetForm): el caso se cierra como Recibido y la ficha del inmueble suma el recibo. El inmueble queda sin el contrato ni el arrendatario y se desconecta su relación con él (relación 863 de JetEngine).
   * @param array<string,mixed> $context @param array<string,string> $columns
   */
  private function receiptReceived(SchemaInspector $schema, array $context, int $actId, array $columns, int $postId, int $now): bool
  {
    $nowSql = date('Y-m-d H:i:s', $now);
    $tickets = $this->db->table('jet_cct_tickets');
    // Regla del flujo de recibo (la del JetForm): el acta cierra el caso como Recibido.
    $this->db->update($tickets, $schema->filterTableData($tickets, [
      'estado' => 'Cerrado', 'estado_administrativo' => 'Recibido', 'estado_acta_recibo' => 'Si', 'id_acta_recibo' => (string) $actId, 'fecha_actualizacion' => $now, 'cct_modified' => $nowSql,
    ]), ['_ID' => (int) $context['ticket']['_ID']]);
    if ($postId <= 0) return false;
    $meta = $this->deliveryReviewPostMeta($postId, ['recibos', 'estado']);
    $toPublish = false;
    $postMeta = ['id_acta_recibo' => (string) $actId, 'recibos' => (string) ((int) ($meta['recibos'] ?? 0) + 1)];
    $postMeta += [
      'servicios-publicos' => DeliveryReviewForm::values($columns['servicios_publicos'] ?? ''), 'luz' => $columns['luz'] ?? '', 'agua' => $columns['agua'] ?? '', 'gas' => $columns['gas'] ?? '',
    ];
    // El inmueble queda sin el contrato ni el arrendatario (como el JetForm, que dejaba esos campos vacíos).
    $postmeta = $this->db->table('postmeta');
    if ($schema->tableExists($postmeta)) {
      $clear = ['id_contrato_arrendamiento', 'contrato', 'inmueble', 'id_arrendatario', 'arrendatario', 'documento-arrendatario', 'email-arrendatario', 'celular-arrendatario'];
      $this->db->pdo()->prepare("UPDATE `{$postmeta}` SET `meta_value` = '' WHERE `post_id` = ? AND `meta_key` IN (" . implode(',', array_fill(0, count($clear), '?')) . ')')->execute(array_merge([$postId], $clear));
    }
    $tenant = (int) $this->correctiveReviewDigits($this->correctiveReviewFirstText([$context['ticket']['id_arrendatario'] ?? '', $context['contract']['id_arrendatario'] ?? '']));
    $relation = $this->db->table('jet_rel_863');
    if ($tenant > 0 && $schema->tableExists($relation)) {
      $this->db->pdo()->prepare("DELETE FROM `{$relation}` WHERE `parent_object_id` = ? AND `child_object_id` = ?")->execute([$tenant, $postId]);
    }
    $toPublish = $this->receiptBackToPromotion($schema, $context, $postId, trim((string) ($meta['estado'] ?? '')), $now);
    if ($toPublish) $postMeta += ['estado' => 'Por publicar', 'por-publicar-origen' => 'Recibido', 'fecha-recibido' => (string) $now];
    foreach ($postMeta as $key => $value) {
      $this->deliveryReviewSetPostMeta($postId, $key, $value);
    }
    return $toPublish;
  }

  /**
   * Recibido, el inmueble vuelve a promoción: queda «Por publicar» en el CCT y en el post (meta estado, con
   * por-publicar-origen = Recibido), y sale en el panel comercial › Inmuebles › Pendientes por publicar, donde se decide
   * si se publica de nuevo o no (al publicarlo, el panel comercial lo trata como republicación: no cierra otra vez la
   * tarea de captación ni le da la bienvenida al propietario). Solo si estaba Arrendado u Ocupado (o sin estado): uno
   * vendido, desistido, vetado o «No publicar» no cambia. Queda en el historial del inmueble.
   * @param array<string,mixed> $context
   */
  private function receiptBackToPromotion(SchemaInspector $schema, array $context, int $postId, string $postState, int $now): bool
  {
    $properties = $this->db->table('jet_cct_inmuebles');
    $cct = $schema->tableExists($properties) ? $this->db->getRow("SELECT `_ID`, `estado` FROM `{$properties}` WHERE `codigo` = ? LIMIT 1", [(string) $postId]) : null;
    $state = $postState !== '' ? $postState : trim((string) ($cct['estado'] ?? ''));
    if (!in_array($state, ['Arrendado', 'Ocupado', ''], true)) return false;
    $nowSql = date('Y-m-d H:i:s', $now);
    if (is_array($cct) && ($update = $schema->filterTableData($properties, ['estado' => 'Por publicar', 'cct_modified' => $nowSql]))) {
      $this->db->update($properties, $update, ['_ID' => (int) $cct['_ID']]);
    }
    $history = $this->db->table('jet_cct_historial_del_inmueble');
    if ($schema->tableExists($history)) {
      $actor = $this->ticketCompletionActor();
      $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
      $this->db->insert($history, $schema->filterTableData($history, [
        'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'fecha' => $now, 'id_empleado' => $employeeId,
        'id_ticket' => (string) ($context['ticket']['_ID'] ?? ''), 'id_inmueble' => (string) $postId, 'funcionario' => (string) ($actor['name'] ?? Auth::user()),
        'tipo_reporte' => 'Por publicar', 'tipo_de_reporte_his' => 'Por publicar',
        'observacion' => 'El inmueble fue recibido' . ($state !== '' ? ' (estaba ' . $state . ')' : '') . ' y quedó por publicar: el área comercial decide si vuelve a promoción (Inmuebles › Pendientes por publicar).',
      ]));
    }
    return true;
  }

  // ── Historial, reportes y avisos ─────────────────────────────────────────────

  /** @param array<string,mixed> $context @param array<string,mixed> $actor @param array<string,string> $links */
  private function receiptHistory(SchemaInspector $schema, array $context, array $actor, string $employeeId, int $now, string $message, array $links, string $propertyType, string $propertyMessage): void
  {
    $nowSql = date('Y-m-d H:i:s', $now);
    $common = ['cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'fecha' => $now, 'id_empleado' => $employeeId, 'id_ticket' => (string) $context['ticket']['_ID']];
    $history = $this->db->table('jet_cct_historial_del_ticket');
    if ($schema->tableExists($history)) {
      $this->db->insert($history, $schema->filterTableData($history, $common + $links + [
        'nombre' => (string) ($actor['name'] ?? Auth::user()), 'correo' => (string) ($actor['email'] ?? ''), 'celular' => (string) ($actor['phone'] ?? ''),
        'respuesta' => '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>',
      ]));
    }
    $postId = $this->correctiveReviewDigits($this->correctiveReviewFirstText([$context['ticket']['id_inmueble'] ?? '', $context['contract']['id_inmueble'] ?? '']));
    $propertyHistory = $this->db->table('jet_cct_historial_del_inmueble');
    if ($postId !== '' && $schema->tableExists($propertyHistory)) {
      $this->db->insert($propertyHistory, $schema->filterTableData($propertyHistory, $common + [
        'id_inmueble' => $postId, 'funcionario' => (string) ($actor['name'] ?? Auth::user()), 'tipo_reporte' => $propertyType, 'observacion' => $propertyMessage,
      ]));
    }
  }

  /**
   * Cobro con las reglas del inventario: amoblado, 2 pisos o más o más de 3 habitaciones (con el inventario del contrato y
   * la ficha del inmueble). @param array<string,mixed> $context @return array{base:int,servicio:int,transporte:int,total:int,doble:bool,motivos:list<string>}
   */
  private function receiptAmounts(array $context, bool $withTransport): array
  {
    return $this->deliveryActAmounts($context, $withTransport);
  }

  /**
   * Reporte administrativo (antes hook reporte-administrativos-unificado): uno por la revisión y otro por el acta, como
   * máximo 2 por caso. @param array<string,mixed> $context @param array<string,string> $link @param array<string,string> $base
   */
  private function receiptReport(SchemaInspector $schema, array $context, string $category, string $description, array $link, array $base, bool $withTransport, array $actor, string $employeeId, int $now, string $nowSql): string
  {
    $table = $this->db->table('jet_cct_reportes_administrativos');
    $ticketId = (int) $context['ticket']['_ID'];
    $reports = (int) $this->db->getVar("SELECT COALESCE(`reportes`, 0) FROM `{$this->db->table('jet_cct_tickets')}` WHERE `_ID` = ? LIMIT 1", [$ticketId]);
    if (!$schema->tableExists($table) || $reports >= self::$receiptMaxReports) return '';
    $amounts = $this->receiptAmounts($context, $withTransport);
    if ($amounts['base'] <= 0) {
      throw new \DomainException('No se pudo calcular la tarifa. Revisa salario, días de trabajo y porcentaje en la configuración del sistema.');
    }
    $fee = $amounts['servicio'];
    $transport = $amounts['transporte'];
    $ticket = $context['ticket'];
    $this->db->insert($table, $schema->filterTableData($table, $link + [
      'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql,
      'id_ticket' => (string) $ticketId, 'id_empleado' => $employeeId, 'creador' => (string) ($actor['name'] ?? Auth::user()),
      'fecha' => $now, 'fecha_revision' => $now, 'fecha_ticket' => trim((string) ($ticket['fecha'] ?? '')), 'fue_pagado' => 'No', 'exportado' => 'No',
      'categoria' => $category,
      'descripcion' => 'Contrato #' . ($base['contrato'] !== '' ? $base['contrato'] : 'No asignado') . ': ' . $description . ($amounts['doble'] ? ' Cobro doble: ' . implode(', ', $amounts['motivos']) . '.' : ''),
      'valor' => (string) ($fee + $transport), 'transporte' => (string) $transport, 'valor_mantenimiento' => (string) $fee, 'valor_revision' => (string) $fee,
      'sucursal' => $base['sucursal'], 'contrato' => $base['contrato'], 'inmueble' => $base['inmueble'], 'arrendatario' => trim((string) ($_POST['arrendatario'] ?? '')),
      'id_contrato' => $base['id_contrato'], 'id_inmueble' => $base['id_inmueble'],
    ]));
    $reportId = (int) $this->db->lastInsertId();
    $tickets = $this->db->table('jet_cct_tickets');
    if ($update = $schema->filterTableData($tickets, ['reportes' => (string) ($reports + 1), 'tuvo_reporte' => 'Si'])) {
      $this->db->update($tickets, $update, ['_ID' => $ticketId]);
    }
    return ' Reporte administrativo #' . $reportId . ' por ' . $this->format_cop_currency($fee + $transport) . ($amounts['doble'] ? ' (doble)' : '') . '.';
  }

  /**
   * Aviso interno (Notificaciones internas › Recibos). @param array<string,mixed> $row @param array<string,mixed> $ticket
   * @param array<string,mixed> $actor @param list<array{url:string,label:string}> $buttons
   */
  private function receiptNotify(string $event, array $row, array $ticket, array $actor, string $did, string $note, array $buttons, string $subject): int
  {
    if ($event === 'acta_recibo_creada') {
      // También por WhatsApp a los mismos funcionarios configurados (los que tienen celular).
      $field = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
      $this->internalWhatsAppAlert($event, 'Inmueble ' . $field('inmueble') . ' recibido' . ($field('contrato') !== '' ? ' (contrato #' . $field('contrato') . ')' : '') . ($field('direccion') !== '' ? ', ' . $field('direccion') : '') . ': ' . (trim((string) ($actor['name'] ?? '')) ?: 'Un funcionario') . ' ' . $did . '. Arrendatario: ' . ($field('arrendatario') ?: '-') . '.' . (trim($note) !== '' ? ' ' . trim($note) : ''), $actor, $event . ':' . ($row['_ID'] ?? ''), 'recibo');
    }
    try {
      $configured = $this->correctiveReviewInternalEmailRecipients($event);
      $recipients = $this->correctiveReviewUniqueEmailRecipients(array_map(static fn(array $item): array => $item + ['role' => 'funcionario_configurado'], $configured));
      $copies = array_column($configured, 'email');
      $recipients = \SCM\Support\InternalEmailCopies::recipients($recipients, $copies);
      if ($recipients === []) return 0;
      $e = static fn(string $value): string => \SCM\Support\EmailTemplate::e($value);
      $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
      $actorName = trim((string) ($actor['name'] ?? '')) ?: 'Un funcionario';
      $queue = new \SCM\Support\EmailQueue($this->db);
      $queued = 0;
      foreach ($recipients as $recipient) {
        $name = trim((string) ($recipient['name'] ?? '')) ?: 'Usuario';
        $content = '<p style="margin:0 0 16px;font-weight:600;">' . (count($copies) > 1 ? 'Apreciado equipo' : 'Apreciado(a) ' . $e($name)) . ':</p>'
          . '<p style="margin:0 0 14px;line-height:1.65;"><b>' . $e($actorName) . '</b> ' . $e($did) . ' del inmueble <b>' . $e($text('inmueble')) . '</b>' . ($text('direccion') !== '' ? ' ubicado en <b>' . $e($text('direccion')) . '</b>' : '') . '.</p>'
          . '<p style="margin:0;line-height:1.65;"><b>Arrendatario:</b> ' . $e($text('arrendatario')) . (trim($note) !== '' ? '<br>' . $e(trim($note)) : '') . '</p>';
        $queued += $queue->enqueue((string) $recipient['email'], $subject, \SCM\Support\EmailTemplate::render($subject, $content, ['buttons' => $buttons]), [
          'source_module' => 'recibo', 'internal_action' => $event, 'internal_cc' => $copies, 'destination_name' => $name,
          'dedupe_key' => $event . ':' . ($row['_ID'] ?? '') . ':' . $text('cct_modified') . ':' . strtolower((string) $recipient['email']),
          'payload' => ['reply_to' => (string) ($actor['email'] ?? '')],
          'meta' => ['event' => $event, 'id' => (string) ($row['_ID'] ?? ''), 'id_ticket' => trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) ($ticket['_ID'] ?? ''), 'contrato' => $text('contrato'), 'actor' => $actorName],
        ]);
      }
      return $queued;
    } catch (\Throwable $error) {
      error_log('[recibo] notificaciones ' . $event . ': ' . $error->getMessage());
      return 0;
    }
  }

  /** Imagen del acta de hasta pronto: Promoción › Banner y revista del panel comercial (fila acta_hasta_pronto). */
  private function receiptFarewellImage(): string
  {
    try {
      $url = trim((string) $this->db->getVar("SELECT `valor` FROM `{$this->db->table('jet_cct_confi_sistema')}` WHERE `funcion` = 'acta_hasta_pronto' ORDER BY `_ID` DESC LIMIT 1"));
      return str_starts_with(strtolower($url), 'https://') ? $url : '';
    } catch (\Throwable) {
      return '';
    }
  }

  /**
   * Correo al propietario (los del JetForm): la revisión con su informe y, al recibir, que se terminó el contrato con la
   * imagen de hasta pronto. Firma el coordinador contractual.
   * @param array<string,mixed> $row @param array<string,mixed> $ticket @param array{url:string,label:string} $reviewButton
   */
  private function receiptOwnerEmail(string $stage, array $row, array $ticket, array $reviewButton): int
  {
    $email = mb_strtolower(trim((string) ($row['correo_propietario'] ?? '')), 'UTF-8');
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return 0;
    try {
      $e = static fn(string $value): string => \SCM\Support\EmailTemplate::e($value);
      $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
      $branch = $this->preventiveReviewBranch($ticket, ['sucursal' => $text('sucursal')]);
      $buttons = [$reviewButton];
      if (preg_match('#^https?://#i', $text('registro_fotografico')) === 1) $buttons[] = ['url' => $text('registro_fotografico'), 'label' => 'Ver registro fotográfico'];
      $buttons[] = ['url' => 'https://sucasainmobiliaria.com.co/propietario', 'label' => 'Entrar a mi cuenta'];
      $farewell = $stage === 'recibo' ? $this->receiptFarewellImage() : '';
      $subject = $stage === 'recibo'
        ? 'Inmueble #' . $text('inmueble') . ' recibido del contrato #' . $text('contrato')
        : 'Revisión antes de la desocupación del contrato #' . $text('contrato');
      $body = $stage === 'recibo'
        ? '<p style="margin:0 0 14px;line-height:1.65;">Hemos finalizado el contrato correspondiente al inmueble <b>' . $e($text('inmueble')) . '</b>' . ($text('direccion') !== '' ? ', ubicado en <b>' . $e($text('direccion')) . '</b>' : '') . ', que estuvo a su cargo en calidad de <b>propietario</b>. Esto no marca el final de la relación que con aprecio hemos construido; seguimos a su disposición para cualquier requerimiento futuro.</p>'
        : '<p style="margin:0 0 14px;line-height:1.65;">En el inmueble <b>' . $e($text('inmueble')) . '</b>' . ($text('direccion') !== '' ? ', ubicado en <b>' . $e($text('direccion')) . '</b>' : '') . ', se llevó a cabo la revisión antes de la desocupación. Los ítems revisados se detallan en el informe.</p>';
      $coordinator = trim((string) ($branch['nombre_contractual'] ?? ''));
      $content = '<p style="margin:0 0 16px;font-weight:600;">Apreciado(a) ' . $e($text('propietario') ?: 'propietario') . ':</p>' . $body
        . ($farewell !== '' ? '<p style="margin:0 0 14px;"><img src="' . $e($farewell) . '" alt="Hasta pronto" style="max-width:100%;height:auto;border-radius:8px;"></p>' : '')
        . '<p style="margin:0 0 14px;line-height:1.65;">Recuerde que tiene acceso al portal de propietarios usando su número de documento como usuario y contraseña.</p>'
        . ($coordinator !== '' ? '<p style="margin:0;line-height:1.65;">Cordialmente: <b>' . $e($coordinator) . '</b>' . (trim((string) ($branch['celular_contractual'] ?? '')) !== '' ? ' · ' . $e((string) $branch['celular_contractual']) : '') . ' - Coordinador contractual, SKC SuCasa Inmobiliaria.</p>' : '');
      return (new \SCM\Support\EmailQueue($this->db))->enqueue($email, $subject, \SCM\Support\EmailTemplate::render($subject, $content, ['buttons' => $buttons]), [
        'source_module' => 'recibo', 'destination_name' => $text('propietario'),
        'dedupe_key' => 'recibo_propietario:' . $stage . ':' . ($row['_ID'] ?? '') . ':' . $email,
        'payload' => ['reply_to' => trim((string) ($branch['correo_contractual'] ?? ''))],
        'meta' => ['event' => 'recibo_propietario_' . $stage, 'id' => (string) ($row['_ID'] ?? ''), 'id_ticket' => (string) ($ticket['_ID'] ?? '')],
      ]);
    } catch (\Throwable $error) {
      error_log('[recibo] correo propietario ' . $stage . ': ' . $error->getMessage());
      return 0;
    }
  }

  /** Correo de despedida al arrendatario que entregó (el del JetForm), con la imagen de hasta pronto. @param array<string,mixed> $row @param array<string,mixed> $ticket */
  private function receiptTenantEmail(array $row, array $ticket): int
  {
    $email = mb_strtolower(trim((string) ($row['correo_arrendatario'] ?? '')), 'UTF-8');
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return 0;
    try {
      $e = static fn(string $value): string => \SCM\Support\EmailTemplate::e($value);
      $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
      $branch = $this->preventiveReviewBranch($ticket, ['sucursal' => $text('sucursal')]);
      $farewell = $this->receiptFarewellImage();
      $subject = 'Inmueble #' . $text('inmueble') . ' recibido del contrato #' . $text('contrato');
      $coordinator = trim((string) ($branch['nombre_contractual'] ?? ''));
      $content = '<p style="margin:0 0 16px;font-weight:600;">Apreciado(a) ' . $e($text('arrendatario') ?: 'arrendatario') . ':</p>'
        . '<p style="margin:0 0 14px;line-height:1.65;">Hemos finalizado el contrato correspondiente al inmueble <b>' . $e($text('inmueble')) . '</b>' . ($text('direccion') !== '' ? ', ubicado en <b>' . $e($text('direccion')) . '</b>' : '') . ', que estuvo a su cargo en calidad de <b>arrendatario</b>. Esto no marca el final de la relación que con aprecio hemos construido; seguimos a su disposición para cualquier requerimiento futuro.</p>'
        . ($farewell !== '' ? '<p style="margin:0 0 14px;"><img src="' . $e($farewell) . '" alt="Hasta pronto" style="max-width:100%;height:auto;border-radius:8px;"></p>' : '')
        . ($coordinator !== '' ? '<p style="margin:0;line-height:1.65;">Cordialmente: <b>' . $e($coordinator) . '</b>' . (trim((string) ($branch['celular_contractual'] ?? '')) !== '' ? ' · ' . $e((string) $branch['celular_contractual']) : '') . ' - Coordinador contractual, SKC SuCasa Inmobiliaria.</p>' : '');
      return (new \SCM\Support\EmailQueue($this->db))->enqueue($email, $subject, \SCM\Support\EmailTemplate::render($subject, $content), [
        'source_module' => 'recibo', 'destination_name' => $text('arrendatario'),
        'dedupe_key' => 'recibo_arrendatario:' . ($row['_ID'] ?? '') . ':' . $email,
        'payload' => ['reply_to' => trim((string) ($branch['correo_contractual'] ?? ''))],
        'meta' => ['event' => 'recibo_arrendatario', 'id' => (string) ($row['_ID'] ?? ''), 'id_ticket' => (string) ($ticket['_ID'] ?? '')],
      ]);
    } catch (\Throwable $error) {
      error_log('[recibo] correo arrendatario: ' . $error->getMessage());
      return 0;
    }
  }
}
