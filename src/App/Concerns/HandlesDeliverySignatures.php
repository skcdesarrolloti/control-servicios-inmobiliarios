<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Modules\DeliverySignature\DeliverySignatureDocuments;
use SCM\Support\SchemaInspector;

/**
 * Firma por eSignatures del inventario y del acta de entrega desde el caso: enviar, editar a quien firma y reenviar.
 * Reemplaza el JetForm "Enviar inventario" y los escenarios de Make. Ver docs/firma-inventario-acta-esignatures.md.
 *
 * Operaciones (dentro de la acción AJAX de cada documento): sign_form (formulario), sign_send (enviar o reenviar) y
 * sign_signer (cambiar a quien firma en el mismo contrato).
 */
trait HandlesDeliverySignatures
{
  /** @var array<string,string> */
  private static array $deliverySignatureTables = ['inventario' => 'jet_cct_inventario', 'acta' => 'jet_cct_actas_de_entrega'];

  /** Campos {{…}} del documento. @param array<string,mixed> $row @return list<array<string,string>> */
  private function deliverySignatureFields(string $doc, array $row): array
  {
    $photos = trim((string) ($row['registro_fotografico'] ?? ''));
    $photos = preg_match('#^https?://#i', $photos) === 1 ? $photos : '';
    if ($doc === 'inventario') {
      return DeliverySignatureDocuments::inventory($row, ['link' => self::signedInventoryPublicUrl((int) $row['_ID']), 'registro' => $photos], $this->deliverySignatureExtra($row));
    }
    $inventoryId = (int) $this->correctiveReviewDigits((string) ($row['id_inventario'] ?? ''));
    return DeliverySignatureDocuments::act($row, ['inventario' => $inventoryId > 0 ? self::signedInventoryPublicUrl($inventoryId) : '', 'registro' => $photos], $this->deliverySignatureExtra($row));
  }

  /**
   * Barrio, destinación, tipo de inmueble y de negocio del contrato, el caso o el inmueble, para cuando el inventario o
   * el acta no los guardaron.
   *
   * @param array<string,mixed> $row @return array<string,string>
   */
  private function deliverySignatureExtra(array $row): array
  {
    $sources = [];
    try {
      $contractId = (int) $this->correctiveReviewDigits((string) ($row['id_contrato'] ?? ''));
      $contracts = $this->db->table('jet_cct_contratos_arrendamiento');
      $contract = $contractId > 0 ? ($this->db->getRow("SELECT * FROM `{$contracts}` WHERE `_ID` = ? LIMIT 1", [$contractId]) ?: []) : [];
      $ticketId = (int) $this->correctiveReviewDigits((string) ($row['id_ticket'] ?? ''));
      $ticket = $ticketId > 0 ? ($this->correctiveReviewTicket($ticketId) ?: []) : [];
      $propertyId = (int) $this->correctiveReviewDigits($this->correctiveReviewFirstText([$contract['id_inmueble_data'] ?? '', $ticket['id_inmueble_data'] ?? '']));
      $properties = $this->db->table('jet_cct_inmuebles');
      $property = $propertyId > 0 && $this->table_exists($properties) ? ($this->db->getRow("SELECT * FROM `{$properties}` WHERE `_ID` = ? LIMIT 1", [$propertyId]) ?: []) : [];
      $sources = [$property, $contract, $ticket];
    } catch (\Throwable $error) {
      error_log('[firma-entrega] datos del inmueble: ' . $error->getMessage());
    }
    $pick = function (array $keys) use ($sources): string {
      foreach ($sources as $source) {
        foreach ($keys as $key) {
          $value = trim((string) ($source[$key] ?? ''));
          if ($value !== '' && !str_starts_with($value, 'a:')) {
            return $value;
          }
        }
      }
      return '';
    };
    return array_filter([
      'barrio' => $pick(['barrio']),
      'destinacion' => $pick(['destinacion', 'destinacion_inmueble']),
      'tipo_de_inmueble' => $pick(['tipo_inmueble', 'tipo_de_inmueble']),
      'tipo_negocio' => $pick(['tipo_negocio', 'gestion_inmueble']),
    ], static fn(string $value): bool => $value !== '');
  }

  /** @param array<string,mixed> $row @return array{state:string,contract:string,changed:bool,sent:bool,signed:bool} */
  private function deliverySignatureStatus(string $doc, array $row): array
  {
    $contract = trim((string) ($row['id_esignatures'] ?? ''));
    $state = trim((string) ($row['estado_firma'] ?? ''));
    if ($state === '') {
      $state = $contract !== '' ? DeliverySignature::SENT : DeliverySignature::NOT_SENT;
    }
    $sent = $contract !== '' && $state === DeliverySignature::SENT;
    $fingerprint = trim((string) ($row['huella_firma'] ?? ''));
    $changed = $sent && $fingerprint !== '' && $fingerprint !== DeliverySignature::fingerprint($this->deliverySignatureFields($doc, $row));
    return ['state' => $state, 'contract' => $contract, 'changed' => $changed, 'sent' => $sent, 'signed' => $state === DeliverySignature::SIGNED];
  }

  /** ¿Ya lo firmó quien recibe? Entonces es el documento legal: no se edita ni se elimina. @param array<string,mixed> $row */
  private function deliverySignatureLocked(array $row): bool
  {
    return trim((string) ($row['estado_firma'] ?? '')) === DeliverySignature::SIGNED;
  }

  /** Impide editar o eliminar un documento firmado. $action: editar | eliminar. @param array<string,mixed> $row */
  private function deliverySignatureGuardChange(string $doc, array $row, string $action): void
  {
    if ($this->deliverySignatureLocked($row)) {
      $label = $doc === 'acta' ? 'El acta de entrega #' . ($row['_ID'] ?? '') . ' ya fue firmada' : 'El inventario #' . ($row['_ID'] ?? '') . ' ya fue firmado';
      throw new \DomainException($label . ' en eSignatures: no se puede ' . $action . ', porque dejaría de coincidir con el PDF firmado.');
    }
  }

  /**
   * Antes de eliminar un documento enviado a firma, anula su contrato en eSignatures para que quien firma ya no pueda
   * firmarlo. Si no se puede anular, no se elimina. Devuelve la nota para el historial.
   *
   * @param array<string,mixed> $row
   */
  private function deliverySignatureWithdrawBeforeDelete(string $doc, array $row): string
  {
    $this->deliverySignatureGuardChange($doc, $row, 'eliminar');
    $status = $this->deliverySignatureStatus($doc, $row);
    if (!$status['sent']) {
      return '';
    }
    $service = DeliverySignature::fromRuntime();
    if ($service === null) {
      throw new \DomainException('Está enviado a firma y no se puede anular en eSignatures porque falta ESIGNATURES_TOKEN en el .env del panel. No se eliminó.');
    }
    try {
      $service->api()->withdraw($status['contract']);
    } catch (\Throwable $error) {
      error_log('[firma-entrega] anular ' . $doc . ' #' . ($row['_ID'] ?? '') . ' al eliminar: ' . $error->getMessage());
      throw new \DomainException('Está enviado a firma y eSignatures no permitió anularlo. Intenta de nuevo en unos minutos; no se eliminó.');
    }
    return ' Se anuló su envío a firma en eSignatures.';
  }

  /** Columnas de la firma: se crean con bin/add-delivery-signature-fields.php. */
  private function deliverySignatureRequireColumns(SchemaInspector $schema, string $doc): void
  {
    $table = $this->db->table(self::$deliverySignatureTables[$doc]);
    if (!$schema->columnExists($table, 'id_esignatures') || !$schema->columnExists($table, 'estado_firma')) {
      throw new \DomainException('Falta preparar la base de datos para la firma: ejecuta php bin/add-delivery-signature-fields.php --aplicar en el servidor.');
    }
  }

  /** Estado y botones de la firma en el listado del caso. @param array<string,mixed> $row */
  private function renderDeliverySignatureBlock(string $doc, array $row): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $id = (string) ($row['_ID'] ?? '');
    $status = $this->deliverySignatureStatus($doc, $row);
    $tone = ['Firmado' => 'is-signed', 'Enviado' => 'is-sent', 'Anulado' => 'is-withdrawn'][$status['state']] ?? 'is-pending';
    $receiver = DeliverySignature::receiver($row);
    $html = '<div class="scm-esign" data-esign-doc="' . $h($doc) . '">'
      . '<span class="scm-esign-state ' . $tone . '">Firma: ' . $h($status['state']) . '</span>';
    if ($status['contract'] !== '' && $receiver['nombre'] !== '') {
      $html .= '<span class="scm-esign-who">Firma ' . $h($receiver['nombre']) . ($receiver['correo'] !== '' ? ' · ' . $h($receiver['correo']) : '') . '</span>';
    }
    $html .= '<span class="scm-esign-actions">';
    if ($status['signed']) {
      $pdf = trim((string) ($row['pdf_firmado'] ?? ''));
      if ($pdf !== '') {
        $html .= '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-open-iframe data-iframe-url="' . $h($pdf) . '" data-iframe-title="' . $h(DeliverySignature::DOCS[$doc]['label'] . ' #' . $id . ' firmado') . '">Ver PDF firmado</button>';
      }
    } elseif ($status['sent']) {
      $html .= '<button type="button" class="scm-acta-button scm-acta-secondary" data-esign-open="signer" data-esign-id="' . $h($id) . '">Editar firmante</button>'
        . '<button type="button" class="scm-acta-button scm-acta-secondary" data-esign-open="resend" data-esign-id="' . $h($id) . '">Reenviar</button>';
    } else {
      $html .= '<button type="button" class="scm-acta-button" data-esign-open="send" data-esign-id="' . $h($id) . '">' . ($status['state'] === DeliverySignature::WITHDRAWN ? 'Reenviar a firma' : 'Enviar a firma') . '</button>';
    }
    $html .= '</span>';
    if ($status['changed']) {
      $html .= '<small class="scm-esign-warning">Se editó después de enviarlo a firma: reenvíalo para que quien firma vea los cambios.</small>';
    } elseif ($status['state'] === DeliverySignature::WITHDRAWN) {
      $html .= '<small class="scm-esign-warning">El contrato se anuló o fue rechazado en eSignatures. Corrige lo que haga falta y reenvíalo.</small>';
    }
    return $html . '</div>';
  }

  /** Formulario de quien firma. $mode: send | resend | signer. @param array<string,mixed> $row */
  private function renderDeliverySignatureForm(string $doc, array $row, string $mode): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $id = (string) ($row['_ID'] ?? '');
    $label = DeliverySignature::DOCS[$doc]['label'];
    $receiver = DeliverySignature::receiver($row);
    $actor = $this->ticketCompletionActor();
    $titles = ['send' => 'Enviar a firma', 'resend' => 'Reenviar a firma', 'signer' => 'Editar firmante'];
    $notes = [
      'send' => 'Se envía por eSignatures a quien recibe el inmueble. Tú firmas automáticamente como quien elabora en representación de SKC SuCasa Inmobiliaria.',
      'resend' => 'Se crea un contrato nuevo en eSignatures con el contenido actual y se anula el anterior: el enlace que ya tenía quien firma deja de servir y le llega uno nuevo.',
      'signer' => 'Cambia a quien firma en el mismo contrato de eSignatures, sin reenviar el documento. Si cambias el correo o el celular, le llega el enlace de nuevo.',
    ];
    $field = static fn(string $name, string $text, string $value, string $type = 'text', string $extra = ''): string => '<label class="scm-esign-field"><span>' . $text . '</span><input type="' . $type . '" name="' . $name . '" value="' . $h($value) . '"' . $extra . '></label>';
    $delegate = $receiver['rol'] === DeliverySignature::ROLE_DELEGATE;
    return '<form class="scm-esign-form" data-esign-form data-esign-operation="' . ($mode === 'signer' ? 'sign_signer' : 'sign_send') . '" data-esign-mode="' . $h($mode) . '" novalidate>'
      . '<h3>' . $h($titles[$mode] ?? $titles['send']) . ' · ' . $h($label) . ' #' . $h($id) . '</h3>'
      . '<p class="scm-inv-hint">' . $h($notes[$mode] ?? $notes['send']) . '</p>'
      . '<input type="hidden" name="review_id" value="' . $h($id) . '">'
      . '<fieldset class="scm-esign-role"><legend>Quien firma</legend>'
      . '<label><input type="radio" name="firmante_rol" value="' . $h(DeliverySignature::ROLE_TENANT) . '"' . ($delegate ? '' : ' checked') . '> Arrendatario</label>'
      . '<label><input type="radio" name="firmante_rol" value="' . $h(DeliverySignature::ROLE_DELEGATE) . '"' . ($delegate ? ' checked' : '') . '> Delegado del arrendatario</label>'
      . '</fieldset>'
      . '<div class="scm-esign-grid">'
      . $field('firmante_nombre', 'Nombre', $receiver['nombre'], 'text', ' required maxlength="120"')
      . $field('firmante_documento', 'Documento', $receiver['documento'], 'text', ' maxlength="30"')
      . $field('firmante_correo', 'Correo', $receiver['correo'], 'email', ' maxlength="150"')
      . $field('firmante_celular', 'Celular', $receiver['celular'], 'tel', ' maxlength="20"')
      . '</div>'
      . '<p class="scm-esign-sender">Firma automática: <strong>' . $h((string) ($actor['name'] ?? '')) . '</strong>' . (trim((string) ($actor['email'] ?? '')) !== '' ? ' · ' . $h((string) $actor['email']) : ' · <em>sin correo en Funcionarios</em>') . '</p>'
      . '<div class="scm-corrective-existing-actions">'
      . '<button type="submit" class="scm-acta-button">' . $h($titles[$mode] ?? $titles['send']) . '</button>'
      . '<button type="button" class="scm-acta-button scm-acta-secondary" data-esign-cancel>Cancelar</button>'
      . '</div><span data-corrective-review-message aria-live="polite"></span></form>';
  }

  /**
   * Envía o reenvía el documento a firma con quien firma escrito en el formulario.
   * @param array<string,mixed> $row @param array<string,mixed> $ticket @return array{message:string}
   */
  private function deliverySignatureSend(string $doc, array $row, array $ticket): array
  {
    $schema = new SchemaInspector($this->db);
    $this->deliverySignatureRequireColumns($schema, $doc);
    $service = DeliverySignature::fromRuntime();
    if ($service === null) {
      throw new \DomainException('La firma digital no está configurada: falta ESIGNATURES_TOKEN en el .env del panel.');
    }
    $receiver = DeliverySignature::receiverFromInput($_POST);
    $id = (int) $row['_ID'];
    $status = $this->deliverySignatureStatus($doc, $row);
    if ($status['signed']) {
      throw new \DomainException('Este documento ya fue firmado; no se puede reenviar.');
    }
    $actor = $this->ticketCompletionActor();
    $fields = $this->deliverySignatureFields($doc, $row);
    try {
      $contract = $service->send($doc, $id, trim((string) ($row['inmueble'] ?? '')), $fields, $receiver, ['name' => (string) ($actor['name'] ?? ''), 'email' => (string) ($actor['email'] ?? ''), 'phone' => (string) ($actor['phone'] ?? '')], $status['contract']);
    } catch (\DomainException $error) {
      throw $error;
    } catch (\Throwable $error) {
      error_log('[firma-entrega] ' . $doc . ' #' . $id . ': ' . $error->getMessage());
      throw new \DomainException('eSignatures no recibió el documento. Intenta de nuevo en unos minutos.');
    }
    $now = time();
    $table = $this->db->table(self::$deliverySignatureTables[$doc]);
    $update = [
      'id_esignatures' => $contract,
      'estado_firma' => DeliverySignature::SENT,
      'fecha_envio_firma' => $now,
      'firmante_nombre' => $receiver['nombre'],
      'firmante_documento' => $receiver['documento'],
      'firmante_correo' => $receiver['correo'],
      'firmante_celular' => $receiver['celular'],
      'firmante_rol' => $receiver['rol'],
      'enviado_por' => (string) ($actor['name'] ?? Auth::user()),
      'huella_firma' => DeliverySignature::fingerprint($fields),
      'cct_modified' => date('Y-m-d H:i:s', $now),
    ];
    if ($doc === 'inventario') {
      $update['se_envio'] = 'Si';
    }
    $this->db->update($table, $schema->filterTableData($table, $update), ['_ID' => $id]);
    $resent = $status['contract'] !== '';
    $label = $doc === 'acta' ? 'el acta de entrega #' . $id : 'el inventario #' . $id;
    $this->deliverySignatureHistory($schema, $doc, $id, $ticket, $actor, ($resent ? 'Se reenvió ' : 'Se envió ') . $label . ' a firma por eSignatures a ' . $receiver['nombre'] . ($receiver['correo'] !== '' ? ' (' . $receiver['correo'] . ')' : '') . '.');
    return ['message' => ($resent ? 'Reenviado' : 'Enviado') . ' a firma: le llega a ' . $receiver['nombre'] . ' por ' . implode(' y ', array_filter([$receiver['correo'] !== '' ? 'correo' : '', $receiver['celular'] !== '' ? 'SMS' : ''])) . '.'];
  }

  /** Cambia a quien firma en el mismo contrato. @param array<string,mixed> $row @param array<string,mixed> $ticket @return array{message:string} */
  private function deliverySignatureUpdateSigner(string $doc, array $row, array $ticket): array
  {
    $schema = new SchemaInspector($this->db);
    $this->deliverySignatureRequireColumns($schema, $doc);
    $service = DeliverySignature::fromRuntime();
    if ($service === null) {
      throw new \DomainException('La firma digital no está configurada: falta ESIGNATURES_TOKEN en el .env del panel.');
    }
    $status = $this->deliverySignatureStatus($doc, $row);
    if (!$status['sent']) {
      throw new \DomainException('Este documento no está pendiente de firma: usa Enviar a firma.');
    }
    $receiver = DeliverySignature::receiverFromInput($_POST);
    $id = (int) $row['_ID'];
    try {
      $resent = $service->updateReceiver($status['contract'], $receiver);
    } catch (\DomainException $error) {
      throw $error;
    } catch (\Throwable $error) {
      error_log('[firma-entrega] firmante ' . $doc . ' #' . $id . ': ' . $error->getMessage());
      throw new \DomainException('eSignatures no aceptó el cambio de firmante. Intenta de nuevo o reenvía el documento.');
    }
    $table = $this->db->table(self::$deliverySignatureTables[$doc]);
    $this->db->update($table, $schema->filterTableData($table, [
      'firmante_nombre' => $receiver['nombre'], 'firmante_documento' => $receiver['documento'], 'firmante_correo' => $receiver['correo'],
      'firmante_celular' => $receiver['celular'], 'firmante_rol' => $receiver['rol'], 'cct_modified' => date('Y-m-d H:i:s'),
    ]), ['_ID' => $id]);
    $actor = $this->ticketCompletionActor();
    $label = $doc === 'acta' ? 'del acta de entrega #' . $id : 'del inventario #' . $id;
    $this->deliverySignatureHistory($schema, $doc, $id, $ticket, $actor, 'Se cambió quien firma ' . $label . ': ' . $receiver['nombre'] . ($receiver['correo'] !== '' ? ' (' . $receiver['correo'] . ')' : '') . '.');
    return ['message' => 'Firmante actualizado' . ($resent ? ' y se le reenvió el enlace.' : '.')];
  }

  /** @param array<string,mixed> $ticket @param array<string,mixed> $actor */
  private function deliverySignatureHistory(SchemaInspector $schema, string $doc, int $id, array $ticket, array $actor, string $message): void
  {
    $table = $this->db->table('jet_cct_historial_del_ticket');
    $ticketId = (string) ($ticket['_ID'] ?? '');
    if ($ticketId === '' || !$schema->tableExists($table)) {
      return;
    }
    $now = time();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $payload = $schema->filterTableData($table, [
      'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => date('Y-m-d H:i:s', $now), 'cct_modified' => date('Y-m-d H:i:s', $now),
      'id_ticket' => $ticketId, 'fecha' => $now, 'id_empleado' => $employeeId, 'nombre' => $actor['name'] ?? Auth::user(),
      'correo' => $actor['email'] ?? '', 'celular' => $actor['phone'] ?? '', 'respuesta' => '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>',
      $doc === 'acta' ? 'id_acta_entrega' : 'id_inventario' => (string) $id,
    ]);
    if ($payload) {
      $this->db->insert($table, $payload);
    }
  }

  /**
   * Atiende las operaciones de firma de una acción AJAX. Devuelve null si la operación no es de firma.
   * @param array<string,mixed> $row @param array<string,mixed> $ticket @return array{result:array<string,mixed>,form:string}|null
   */
  private function deliverySignatureOperation(string $doc, string $operation, array $row, array $ticket): ?array
  {
    if ($operation === 'sign_form') {
      $mode = (string) ($_POST['mode'] ?? 'send');
      return ['result' => [], 'form' => $this->renderDeliverySignatureForm($doc, $row, in_array($mode, ['send', 'resend', 'signer'], true) ? $mode : 'send')];
    }
    if ($operation === 'sign_send') {
      return ['result' => $this->deliverySignatureSend($doc, $row, $ticket), 'form' => ''];
    }
    if ($operation === 'sign_signer') {
      return ['result' => $this->deliverySignatureUpdateSigner($doc, $row, $ticket), 'form' => ''];
    }
    return null;
  }
}
