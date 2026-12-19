<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Support\PhotoRecordLink;
use SCM\Support\SchemaInspector;

/**
 * Firma propia del inventario y del acta de entrega desde el caso (como el acta de satisfacción): enviar a quien
 * recibe, reenviar (con otro firmante o después de editar) y anular el envío. Quien recibe firma en
 * entrega-firma.php con su nombre, su documento y un código. Ver docs/firma-inventario-acta-entrega.md.
 *
 * Operaciones (dentro de la acción AJAX de cada documento): sign_form (formulario), sign_send (enviar o reenviar) y
 * sign_void (anular el envío pendiente).
 */
trait HandlesDeliverySignatures
{
  private ?DeliverySignature $deliverySignatureServiceInstance = null;

  private function deliverySignatureService(): DeliverySignature
  {
    return $this->deliverySignatureServiceInstance ??= DeliverySignature::fromRuntime($this->db);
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
      $feminine = $doc !== 'inventario';
      $label = ucfirst(DeliverySignature::DOCS[$doc]['article'] ?? 'el documento') . ' #' . ($row['_ID'] ?? '') . ' ya fue firmad' . ($feminine ? 'a' : 'o');
      throw new \DomainException($label . ': no se puede ' . $action . ', porque dejaría de coincidir con el PDF firmado.');
    }
  }

  /**
   * Antes de eliminar un documento enviado a firma, anula el envío para que su enlace deje de servir. Un firmado no se
   * elimina. Devuelve la nota para el historial.
   *
   * @param array<string,mixed> $row
   */
  private function deliverySignatureWithdrawBeforeDelete(string $doc, array $row): string
  {
    $this->deliverySignatureGuardChange($doc, $row, 'eliminar');
    $voided = $this->deliverySignatureService()->void($doc, (int) ($row['_ID'] ?? 0), 'Se eliminó el documento.', $this->ticketCompletionActor());
    return $voided !== null ? ' Se anuló su envío a firma: el enlace de quien firma dejó de servir.' : '';
  }

  /**
   * Contrato, inmueble SIMI y registro fotográfico que el documento tiene en "No asignado" y su contrato ya tiene
   * asignados (el documento se hizo antes de asignar el contrato). Devuelve las columnas a actualizar.
   * @param array<string,mixed> $row @return array<string,string>
   */
  private function deliverySignatureAssignmentFromContract(array $row): array
  {
    if (DeliverySignature::missingAssignment($row) === []) return [];
    $contractId = (int) $this->correctiveReviewDigits($row['id_contrato'] ?? '');
    if ($contractId <= 0) return [];
    try {
      $contract = $this->db->getRow("SELECT `contrato`, `inmueble`, `registro_fotografico` FROM `{$this->db->table('jet_cct_contratos_arrendamiento')}` WHERE `_ID` = ? LIMIT 1", [$contractId]);
    } catch (\Throwable $error) {
      error_log('[firma-entrega] contrato #' . $contractId . ': ' . $error->getMessage());
      return [];
    }
    if (!is_array($contract)) return [];
    $update = [];
    foreach (['contrato', 'inmueble'] as $field) {
      $value = trim((string) ($contract[$field] ?? ''));
      if (!DeliverySignature::assigned((string) ($row[$field] ?? '')) && DeliverySignature::assigned($value)) $update[$field] = $value;
    }
    $photos = trim((string) ($contract['registro_fotografico'] ?? ''));
    if (!PhotoRecordLink::isUrl((string) ($row['registro_fotografico'] ?? '')) && PhotoRecordLink::isUrl($photos)) $update['registro_fotografico'] = $photos;
    return $update;
  }

  /** Lo que le falta asignar al documento, contando lo que ya tiene su contrato. @param array<string,mixed> $row @return list<string> */
  private function deliverySignatureMissingAssignment(array $row): array
  {
    return DeliverySignature::missingAssignment($this->deliverySignatureAssignmentFromContract($row) + $row);
  }

  /** @param array<string,mixed> $row @return array{state:string,row:array<string,mixed>|null,sent:bool,signed:bool,changed:bool,expired:bool} */
  private function deliverySignatureStatus(string $doc, array $row): array
  {
    return $this->deliverySignatureService()->status($doc, $row);
  }

  /** Estado y botones de la firma en el listado del caso. @param array<string,mixed> $row */
  private function renderDeliverySignatureBlock(string $doc, array $row): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $id = (string) ($row['_ID'] ?? '');
    try {
      $status = $this->deliverySignatureStatus($doc, $row);
    } catch (\Throwable $error) {
      error_log('[firma-entrega] estado ' . $doc . ' #' . $id . ': ' . $error->getMessage());
      return '';
    }
    $sent = $status['row'];
    $missing = $status['signed'] ? [] : $this->deliverySignatureMissingAssignment($row);
    $stateText = $status['sent'] ? 'Pendiente de firma' . ($status['expired'] ? ' (enlace vencido)' : '') : ($status['legacy'] ? (strcasecmp(trim((string) ($row['recibido_con_aseguradora'] ?? '')), 'Si') === 0 ? 'Firmada en físico (acta manual con la aseguradora)' : 'Firmado (proceso anterior)') : $status['state']);
    $tone = $status['signed'] ? 'is-signed' : ($status['sent'] ? 'is-sent' : ($status['state'] === DeliverySignature::WITHDRAWN ? 'is-withdrawn' : 'is-pending'));
    $html = '<div class="scm-esign" data-esign-doc="' . $h($doc) . '">'
      . '<span class="scm-esign-state ' . $tone . '">Firma: ' . $h($stateText) . '</span>';
    if ($sent !== null) {
      $html .= '<span class="scm-esign-who">' . ($status['signed'] ? 'Firmó ' : 'Firma ') . $h((string) $sent['signer_name']) . ((string) $sent['signer_email'] !== '' ? ' · ' . $h((string) $sent['signer_email']) : '') . '</span>';
    }
    $html .= '<span class="scm-esign-actions">';
    if ($status['legacy']) {
      // Firmado en el proceso anterior: no hay PDF firmado en el panel.
    } elseif ($status['signed']) {
      $html .= '<button type="button" class="scm-acta-button scm-acta-secondary" data-scm-open-iframe data-iframe-url="' . $h($this->deliverySignatureService()->staffUrl((int) $sent['id']) . '&format=pdf&inline=1') . '" data-iframe-title="' . $h(DeliverySignature::label($doc, (int) $id) . ' firmado') . '">Ver PDF firmado</button>';
    } elseif ($status['sent']) {
      $html .= '<button type="button" class="scm-acta-button scm-acta-secondary" data-esign-open="resend" data-esign-id="' . $h($id) . '"' . ($missing !== [] ? ' disabled' : '') . '>Reenviar o cambiar firmante</button>'
        . '<button type="button" class="scm-acta-button scm-acta-danger" data-esign-void="' . $h($id) . '">Anular envío</button>';
    } else {
      $html .= '<button type="button" class="scm-acta-button" data-esign-open="send" data-esign-id="' . $h($id) . '"' . ($missing !== [] ? ' disabled' : '') . '>Enviar a firma</button>';
    }
    $html .= '</span>';
    if ($missing !== []) {
      $html .= '<small class="scm-esign-warning">Para enviarlo a firma falta asignar ' . $h(count($missing) > 1 ? implode(', ', array_slice($missing, 0, -1)) . ' y ' . end($missing) : $missing[0]) . ' (está en «No asignado»). Se toman del contrato cuando lo asignen' . ($doc === 'inventario' ? ', o edita el inventario' : '') . '.</small>';
    } elseif ($status['changed']) {
      $html .= '<small class="scm-esign-warning">Se editó después de enviarlo a firma: reenvíalo para que quien firma vea los cambios.</small>';
    } elseif ($status['expired']) {
      $html .= '<small class="scm-esign-warning">El enlace venció sin firmar: reenvíalo.</small>';
    } elseif ($status['state'] === DeliverySignature::WITHDRAWN) {
      $html .= '<small class="scm-esign-warning">El envío anterior se anuló. Envíalo de nuevo cuando esté listo.</small>';
    }
    return $html . '</div>';
  }

  /** Formulario de quien firma. $mode: send | resend. @param array<string,mixed> $row */
  private function renderDeliverySignatureForm(string $doc, array $row, string $mode): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $id = (string) ($row['_ID'] ?? '');
    $label = DeliverySignature::DOCS[$doc]['label'];
    $receiver = DeliverySignature::receiver($row);
    if ($mode === 'resend') {
      // Con un envío pendiente se ofrece a quien firma según lo editado después (delegado nuevo, correo o celular corregidos).
      try {
        $status = $this->deliverySignatureService()->status($doc, $row);
        $payload = $status['sent'] ? json_decode((string) ($status['row']['payload_json'] ?? ''), true) : null;
        if (is_array($payload['record'] ?? null)) $receiver = DeliverySignature::receiverAfterEdit($row, $payload['record']);
      } catch (\Throwable $error) {
        error_log('[firma-entrega] firmante del reenvío ' . $doc . ' #' . $id . ': ' . $error->getMessage());
      }
    }
    $actor = $this->ticketCompletionActor();
    $whatsapp = DeliverySignature::whatsappEnabled();
    $titles = ['send' => 'Enviar a firma', 'resend' => 'Reenviar a firma'];
    $notes = [
      'send' => 'Le llega a ' . ((DeliverySignature::DOCS[$doc]['process'] ?? 'entrega') === 'recibo' ? 'el arrendatario que entrega el inmueble (o su delegado)' : 'quien recibe el inmueble (el arrendatario o su delegado)') . ' un enlace personal para revisar el documento y firmarlo con su nombre, su número de documento y un código que pide desde el mismo enlace. El enlace vence en 30 días.',
      'resend' => 'Se envía un enlace nuevo con el contenido actual del documento y el firmante que indiques: el enlace anterior deja de servir.',
    ];
    $field = static fn(string $name, string $text, string $value, string $type = 'text', string $extra = ''): string => '<label class="scm-esign-field"><span>' . $text . '</span><input type="' . $type . '" name="' . $name . '" value="' . $h($value) . '"' . $extra . '></label>';
    $delegate = $receiver['rol'] === DeliverySignature::ROLE_DELEGATE;
    // El arrendatario se muestra siempre, firme él o su delegado; al cambiar «Quien firma» se llenan sus datos o los del delegado.
    $tenant = DeliverySignature::tenant($row);
    $delegateData = DeliverySignature::delegate($row);
    $person = static fn(array $p): string => $h((string) json_encode($p, JSON_UNESCAPED_UNICODE));
    $tenantItem = static fn(string $text, string $value): string => '<div><dt>' . $text . '</dt><dd>' . ($value !== '' ? $h($value) : '<em>Sin dato</em>') . '</dd></div>';
    return '<form class="scm-esign-form" data-esign-form data-esign-operation="sign_send" data-esign-mode="' . $h($mode) . '" data-esign-tenant="' . $person($tenant) . '" data-esign-delegate="' . $person($delegateData) . '" novalidate>'
      . '<h3>' . $h($titles[$mode] ?? $titles['send']) . ' · ' . $h($label) . ' #' . $h($id) . '</h3>'
      . '<p class="scm-inv-hint">' . $h($notes[$mode] ?? $notes['send']) . '</p>'
      . '<input type="hidden" name="review_id" value="' . $h($id) . '">'
      . '<section class="scm-esign-tenant" aria-label="Datos del arrendatario"><h4>Arrendatario</h4><dl>'
      . $tenantItem('Nombre', $tenant['nombre']) . $tenantItem('Documento', $tenant['documento']) . $tenantItem('Correo', $tenant['correo']) . $tenantItem('Celular', $tenant['celular'])
      . '</dl></section>'
      . '<fieldset class="scm-esign-role"><legend>Quien firma</legend>'
      . '<label><input type="radio" name="firmante_rol" value="' . $h(DeliverySignature::ROLE_TENANT) . '"' . ($delegate ? '' : ' checked') . '> Arrendatario</label>'
      . '<label><input type="radio" name="firmante_rol" value="' . $h(DeliverySignature::ROLE_DELEGATE) . '"' . ($delegate ? ' checked' : '') . '> Delegado del arrendatario</label>'
      . '</fieldset>'
      . '<div class="scm-esign-grid">'
      . $field('firmante_nombre', 'Nombre *', $receiver['nombre'], 'text', ' required maxlength="120"')
      . $field('firmante_documento', 'Documento *', $receiver['documento'], 'text', ' required maxlength="30"')
      . $field('firmante_correo', 'Correo', $receiver['correo'], 'email', ' maxlength="150"')
      . $field('firmante_celular', 'Celular', $receiver['celular'], 'tel', ' maxlength="20" placeholder="Ej.: 3001234567"')
      . '</div>'
      . '<p class="scm-inv-hint">Necesita al menos el correo o el celular (10 dígitos). Si firma el delegado, lo que escribas aquí queda como delegado en el documento y en el contrato; si firma el arrendatario, sus datos del documento no cambian (para corregirlos, edita el documento).</p>'
      . '<fieldset class="scm-esign-role"><legend>Enviar el enlace por</legend>'
      . '<label><input type="checkbox" name="canales[]" value="email" checked> Correo</label>'
      . ($whatsapp ? '<label><input type="checkbox" name="canales[]" value="whatsapp"' . ($receiver['celular'] !== '' ? ' checked' : '') . '> WhatsApp</label>' : '<small class="scm-inv-hint">WhatsApp se activa cuando Meta apruebe la plantilla.</small>')
      . '</fieldset>'
      . '<p class="scm-esign-sender">Lo envía: <strong>' . $h((string) ($actor['name'] ?? '')) . '</strong>, en representación de SKC SuCasa Inmobiliaria. Te avisamos cuando lo firmen.</p>'
      . '<div class="scm-corrective-existing-actions">'
      . '<button type="submit" class="scm-acta-button">' . $h($titles[$mode] ?? $titles['send']) . '</button>'
      . '<button type="button" class="scm-acta-button scm-acta-secondary" data-esign-cancel>Cancelar</button>'
      . '</div><span data-corrective-review-message aria-live="polite"></span></form>';
  }

  /**
   * Envía o reenvía el documento a firma con quien firma escrito en el formulario (o el firmante y los canales dados).
   * @param array<string,mixed> $row @param array<string,mixed> $ticket @param array{nombre:string,documento:string,correo:string,celular:string,rol:string}|null $receiver
   * @param list<string>|null $channels @return array{message:string}
   */
  private function deliverySignatureSend(string $doc, array $row, array $ticket, ?array $receiver = null, ?array $channels = null): array
  {
    // Lo que quedó en «No asignado» y el contrato ya tiene asignado se toma del contrato; si aún falta, no se envía.
    $id = (int) $row['_ID'];
    $receiver ??= DeliverySignature::receiverFromInput($_POST);
    $channels ??= array_values(array_filter((array) ($_POST['canales'] ?? ['email']), 'is_string'));
    // Antes de escribir nada (contrato, delegado): si no hay por dónde mandarle el enlace, no se toca el documento.
    $usable = array_filter($channels, static fn(string $channel): bool => $channel === 'email' ? filter_var($receiver['correo'], FILTER_VALIDATE_EMAIL) !== false : ($channel === 'whatsapp' && DeliverySignature::whatsappEnabled() && \SCM\Modules\TicketCompletion\CompletionPolicy::phone($receiver['celular']) !== ''));
    if ($usable === []) throw new \DomainException('Elige cómo le llega el enlace: ' . $receiver['nombre'] . ' necesita un correo válido' . (DeliverySignature::whatsappEnabled() ? ' o un celular' : '') . '.');
    $filled = $this->deliverySignatureAssignmentFromContract($row);
    if (($missing = DeliverySignature::missingAssignment($filled + $row)) !== []) throw new \DomainException(DeliverySignature::missingAssignmentMessage($doc, $id, $missing));
    if ($filled !== []) {
      $table = $this->db->table(DeliverySignature::DOCS[$doc]['table']);
      $this->db->update($table, $filled + ['cct_modified' => date('Y-m-d H:i:s')], ['_ID' => $id]);
      $row = $filled + $row;
    }
    $actor = $this->ticketCompletionActor();
    // Si firma el delegado, sus datos quedan en el documento (y en el contrato) antes de tomar la copia que se firma.
    $synced = $this->deliverySignatureSyncDelegate($doc, $row, $receiver);
    $row = $synced['record'] + $row;
    $result = $this->deliverySignatureService()->send($doc, $row, $ticket, $receiver, $channels, $actor);
    $label = DeliverySignature::DOCS[$doc]['article'] . ' #' . $id;
    $sentBy = array_keys(array_filter($result['queued']));
    $this->deliverySignatureHistory($doc, $id, $ticket, $actor, ($result['resent'] ? 'Se reenvió ' : 'Se envió ') . $label . ' a firma a ' . $receiver['nombre'] . ' (documento ' . $receiver['documento'] . ')' . ($sentBy !== [] ? ' por ' . implode(' y ', array_map(static fn(string $c): string => $c === 'email' ? 'correo' : 'WhatsApp', $sentBy)) : '') . '.'
      . ($filled !== [] ? ' Estaban en «No asignado» y se tomaron del contrato: ' . implode(', ', array_map(static fn(string $k): string => ['contrato' => 'contrato', 'inmueble' => 'inmueble SIMI', 'registro_fotografico' => 'registro fotográfico'][$k] ?? $k, array_keys($filled))) . '.' : '')
      . ($synced['record'] !== [] ? ' Se actualizaron los datos del delegado en ' . $label . ($synced['contract'] ? ' y en el contrato' : '') . '.' : ''));
    if ($sentBy === []) {
      return ['message' => 'Quedó listo para firma, pero no se pudo encolar el mensaje a ' . $receiver['nombre'] . '. Revisa su correo o celular y reenvíalo.'];
    }
    return ['message' => ($result['resent'] ? 'Reenviado' : 'Enviado') . ' a firma: le llega a ' . $receiver['nombre'] . ' por ' . implode(' y ', array_map(static fn(string $c): string => $c === 'email' ? 'correo' : 'WhatsApp', $sentBy)) . '. Te avisamos cuando lo firme.'];
  }

  /**
   * Envío a firma al crear el documento (acta de entrega, actas del recibo): a quien firma (el delegado si tiene, si no el
   * arrendatario), por correo y WhatsApp. Si no se puede, el documento queda guardado y se envía desde «Enviar a firma».
   * Devuelve el mensaje para el funcionario. @param array<string,mixed> $row @param array<string,mixed> $ticket
   */
  private function deliverySignatureAutoSend(string $doc, array $row, array $ticket, ?array $receiver = null): string
  {
    $feminine = $doc !== 'inventario';
    try {
      $receiver ??= DeliverySignature::receiver($row);
      // Un correo o un celular mal escrito no impide enviarlo por el otro medio.
      if (filter_var($receiver['correo'], FILTER_VALIDATE_EMAIL) === false) $receiver['correo'] = '';
      if (strlen((string) preg_replace('/\D/', '', $receiver['celular'])) < 10) $receiver['celular'] = '';
      $receiver = DeliverySignature::receiverFromInput([
        'firmante_nombre' => $receiver['nombre'], 'firmante_documento' => $receiver['documento'], 'firmante_correo' => $receiver['correo'],
        'firmante_celular' => $receiver['celular'], 'firmante_rol' => $receiver['rol'],
      ]);
      return $this->deliverySignatureSend($doc, $row, $ticket, $receiver, ['email', 'whatsapp'])['message'];
    } catch (\DomainException $error) {
      return 'No se envió a firma: ' . $error->getMessage() . ' Envía' . ($feminine ? 'la' : 'lo') . ' desde «Enviar a firma».';
    } catch (\Throwable $error) {
      error_log('[firma-entrega] envío a firma ' . $doc . ' #' . ($row['_ID'] ?? '') . ': ' . $error->getMessage());
      return 'No se pudo enviar a firma. Envía' . ($feminine ? 'la' : 'lo') . ' desde «Enviar a firma».';
    }
  }

  /**
   * Al guardar cambios en un documento que espera firma, se reenvía solo la versión nueva a quien firma (el enlace anterior
   * deja de servir). Así nadie firma una copia que ya no coincide con el registro. Devuelve el texto para el funcionario
   * ('' si no estaba enviado o no cambió nada de lo que se firma). @param array<string,mixed> $ticket
   */
  private function deliverySignatureResendAfterEdit(string $doc, int $id, array $ticket): string
  {
    if ($id <= 0) return '';
    try {
      $table = $this->db->table(DeliverySignature::DOCS[$doc]['table']);
      $row = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$id]);
      if (!is_array($row)) return '';
      $status = $this->deliverySignatureService()->status($doc, $row);
    } catch (\Throwable $error) {
      error_log('[firma-entrega] reenvío tras editar ' . $doc . ' #' . $id . ': ' . $error->getMessage());
      return '';
    }
    if (!$status['sent'] || !$status['changed']) return '';
    // A quien firma según lo editado (delegado nuevo, correo o celular corregidos), no al firmante del envío anterior.
    $payload = json_decode((string) ($status['row']['payload_json'] ?? ''), true);
    $sent = is_array($payload['record'] ?? null) ? $payload['record'] : [];
    return ' Estaba enviad' . ($doc === 'inventario' ? 'o' : 'a') . ' a firma, así que se reenvió la versión nueva (el enlace anterior ya no sirve). ' . $this->deliverySignatureAutoSend($doc, $row, $ticket, DeliverySignature::receiverAfterEdit($row, $sent));
  }

  /** Anula el envío pendiente (pide confirmación con motivo en el panel). @param array<string,mixed> $row @param array<string,mixed> $ticket @return array{message:string} */
  private function deliverySignatureVoid(string $doc, array $row, array $ticket): array
  {
    $note = trim((string) ($_POST['motivo'] ?? ''));
    if (mb_strlen($note) < 5) throw new \DomainException('Escribe el motivo para anular el envío a firma.');
    $id = (int) $row['_ID'];
    $actor = $this->ticketCompletionActor();
    if ($this->deliverySignatureService()->void($doc, $id, $note, $actor) === null) {
      throw new \DomainException('Este documento no tiene un envío a firma pendiente.');
    }
    $label = DeliverySignature::DOCS[$doc]['article'] . ' #' . $id;
    $this->deliverySignatureHistory($doc, $id, $ticket, $actor, 'Se anuló el envío a firma de ' . $label . '. Motivo: ' . $note);
    return ['message' => 'Envío a firma anulado: el enlace de quien firma dejó de servir.'];
  }

  /** Columna del contrato que apunta a cada documento: solo se toca el contrato si este documento es el suyo. */
  private const DELIVERY_SIGNATURE_CONTRACT_LINK = ['inventario' => 'id_inventario', 'acta' => 'id_acta_entrega', 'acta_revision' => 'id_acta_revision_desocupacion', 'acta_recibo' => 'id_acta_recibo'];

  /**
   * Firma el delegado: el nombre, documento, correo y celular escritos al enviar quedan como delegado del documento (y del
   * contrato, si apunta a este documento), igual que si se hubiera editado. Si firma el arrendatario no se toca nada.
   * @param array<string,mixed> $row @param array{nombre:string,documento:string,correo:string,celular:string,rol:string} $receiver
   * @return array{record:array<string,string>,contract:bool}
   */
  private function deliverySignatureSyncDelegate(string $doc, array $row, array $receiver): array
  {
    if ($receiver['rol'] !== DeliverySignature::ROLE_DELEGATE) return ['record' => [], 'contract' => false];
    $delegate = ['tiene_delegado' => 'Si', 'delegado' => $receiver['nombre'], 'cedula_delegado' => $receiver['documento'], 'correo_delegado' => $receiver['correo'], 'celular_delegado' => $receiver['celular']];
    $same = true;
    foreach ($delegate as $key => $value) $same = $same && trim((string) ($row[$key] ?? '')) === $value;
    if ($same) return ['record' => [], 'contract' => false];
    $id = (int) $row['_ID'];
    $schema = new SchemaInspector($this->db);
    $table = $this->db->table(DeliverySignature::DOCS[$doc]['table']);
    $record = $schema->filterTableData($table, $delegate);
    if ($record === []) return ['record' => [], 'contract' => false];
    $this->db->update($table, $record + $schema->filterTableData($table, ['cct_modified' => date('Y-m-d H:i:s')]), ['_ID' => $id]);
    $contract = false;
    $contractId = (int) $this->correctiveReviewDigits($row['id_contrato'] ?? '');
    $contracts = $this->db->table('jet_cct_contratos_arrendamiento');
    $link = self::DELIVERY_SIGNATURE_CONTRACT_LINK[$doc] ?? '';
    if ($contractId > 0 && $link !== '' && $schema->tableExists($contracts) && $schema->columnExists($contracts, $link)) {
      $linked = (string) $this->db->getVar("SELECT `{$link}` FROM `{$contracts}` WHERE `_ID` = ? LIMIT 1", [$contractId]);
      if ((int) $this->correctiveReviewDigits($linked) === $id) {
        $update = $schema->filterTableData($contracts, ['tiene_delegado' => 'Si', 'delegado' => $receiver['nombre'], 'documento_delegado' => $receiver['documento'], 'correo_delegado' => $receiver['correo'], 'celular_delegado' => $receiver['celular'], 'cct_modified' => date('Y-m-d H:i:s')]);
        if ($update !== []) {
          $this->db->update($contracts, $update, ['_ID' => $contractId]);
          $contract = true;
        }
      }
    }
    return ['record' => $record, 'contract' => $contract];
  }

  /** @param array<string,mixed> $ticket @param array<string,mixed> $actor */
  private function deliverySignatureHistory(string $doc, int $id, array $ticket, array $actor, string $message): void
  {
    $schema = new SchemaInspector($this->db);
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
      DeliverySignature::DOCS[$doc]['history'] => (string) $id,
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
      $this->deliverySignatureGuardChange($doc, $row, 'reenviar');
      if (($missing = $this->deliverySignatureMissingAssignment($row)) !== []) throw new \DomainException(DeliverySignature::missingAssignmentMessage($doc, (int) ($row['_ID'] ?? 0), $missing));
      $mode = (string) ($_POST['mode'] ?? 'send');
      return ['result' => [], 'form' => $this->renderDeliverySignatureForm($doc, $row, $mode === 'resend' ? 'resend' : 'send')];
    }
    if ($operation === 'sign_send') {
      return ['result' => $this->deliverySignatureSend($doc, $row, $ticket), 'form' => ''];
    }
    if ($operation === 'sign_void') {
      return ['result' => $this->deliverySignatureVoid($doc, $row, $ticket), 'form' => ''];
    }
    return null;
  }
}
