<?php

declare(strict_types=1);

namespace SCM\Modules\DeliverySignature;

use SCM\Core\Database;
use SCM\Support\ESignatures;
use SCM\Support\SchemaInspector;

/**
 * Aviso de eSignatures para el inventario y el acta de entrega (public/esignatures-webhook.php). eSignatures tiene un
 * solo webhook por cuenta y apunta al panel comercial: allá se reenvía a este panel lo que no es un mandato.
 *
 * - contract-signed: guarda el PDF firmado y deja el registro "Firmado".
 * - contract-withdrawn (anulado o rechazado): "Anulado", para corregirlo y reenviarlo.
 * No se confía en el aviso: el estado y el PDF se consultan a la API. Solo cuenta el contrato vigente del registro
 * (id_esignatures). Si algo falla, lanza la excepción: el webhook responde 500 y eSignatures reintenta.
 */
final class DeliverySignatureWebhook
{
  public const TABLES = ['inventario' => 'jet_cct_inventario', 'acta' => 'jet_cct_actas_de_entrega'];

  /** @param callable(string):string $storePdf Descarga el PDF y devuelve su enlace guardado. */
  public function __construct(private Database $db, private ESignatures $api, private $storePdf)
  {
  }

  /** @param array<string,mixed> $notice */
  public function process(array $notice): string
  {
    $event = (string) ($notice['status'] ?? '');
    $contract = trim((string) ($notice['data']['contract']['id'] ?? ''));
    if (!in_array($event, ['contract-signed', 'contract-withdrawn'], true) || $contract === '') {
      return 'Ignorado (' . $event . ')';
    }
    $info = $this->api->contract($contract);
    [$doc] = explode(':', (string) ($info['metadata'] ?? ($notice['data']['contract']['metadata'] ?? '')) . ':', 2);
    if (!isset(self::TABLES[$doc])) {
      return 'El contrato ' . $contract . ' no es de un inventario ni de un acta de entrega';
    }
    $table = $this->db->table(self::TABLES[$doc]);
    $row = $this->db->getRow("SELECT * FROM `{$table}` WHERE `id_esignatures` = ? LIMIT 1", [$contract]);
    if (!is_array($row)) {
      return 'El contrato ' . $contract . ' no es el vigente de ningún ' . $doc;
    }
    $id = (int) $row['_ID'];
    $current = trim((string) ($row['estado_firma'] ?? ''));
    $status = (string) ($info['status'] ?? '');
    // Al eliminar un documento enviado a firma, el panel anula su contrato: ese aviso no pide reenviar nada.
    if ($event === 'contract-withdrawn' && trim((string) ($row['cct_status'] ?? '')) === 'trash') {
      return ucfirst($doc) . ' ' . $id . ': eliminado en el panel, anulación registrada';
    }
    if ($event === 'contract-signed') {
      if ($status !== 'signed') {
        return ucfirst($doc) . ' ' . $id . ': el contrato aún no está firmado (' . $status . ')';
      }
      if ($current === DeliverySignature::SIGNED && trim((string) ($row['pdf_firmado'] ?? '')) !== '') {
        return ucfirst($doc) . ' ' . $id . ': ya estaba firmado';
      }
      $pdf = (string) ($info['contract_pdf_url'] ?? '');
      if ($pdf === '') {
        throw new \RuntimeException('El contrato firmado no trae contract_pdf_url.');
      }
      $data = ['estado_firma' => DeliverySignature::SIGNED, 'pdf_firmado' => ($this->storePdf)($pdf), 'fecha_firma' => time()];
    } else {
      if ($status !== 'withdrawn' || $current === DeliverySignature::SIGNED) {
        return ucfirst($doc) . ' ' . $id . ': sin cambios (' . $status . ')';
      }
      $data = ['estado_firma' => DeliverySignature::WITHDRAWN];
    }
    $data['cct_modified'] = date('Y-m-d H:i:s');
    $schema = new SchemaInspector($this->db);
    $this->db->update($table, $schema->filterTableData($table, $data), ['_ID' => $id]);
    $this->history($schema, $doc, $id, $row, $data['estado_firma']);
    $this->notify($doc, $id, $data + $row);
    return ucfirst($doc) . ' ' . $id . ': ' . $data['estado_firma'];
  }

  /**
   * Aviso a los funcionarios de Notificaciones internas › Entregas (entrega_documento_firmado / _anulado). Va en cola;
   * si falla solo se registra, para que eSignatures no reintente un aviso ya guardado.
   *
   * @param array<string,mixed> $row
   */
  private function notify(string $doc, int $id, array $row): int
  {
    $signed = ($row['estado_firma'] ?? '') === DeliverySignature::SIGNED;
    $event = $signed ? 'entrega_documento_firmado' : 'entrega_documento_anulado';
    try {
      $configured = [];
      foreach (\SCM\Support\InternalNotificationRecipients::contactsForAction($this->db, $event) as $contact) {
        $email = strtolower(trim((string) ($contact['email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
          $configured[$email] = ['name' => trim((string) ($contact['name'] ?? '')), 'email' => $email, 'role' => 'funcionario_configurado'];
        }
      }
      if ($configured === []) {
        return 0;
      }
      $copies = array_keys($configured);
      $recipients = \SCM\Support\InternalEmailCopies::recipients(array_values($configured), $copies);
      $text = static fn(string $key): string => trim((string) ($row[$key] ?? ''));
      $e = static fn(string $value): string => \SCM\Support\EmailTemplate::e($value);
      $acta = $doc === 'acta';
      $label = ($acta ? 'Acta de entrega #' : 'Inventario #') . $id;
      $subject = $label . ($signed ? ($acta ? ' firmada' : ' firmado') : ($acta ? ' rechazada o anulada' : ' rechazado o anulado') . ' en eSignatures')
        . ($text('contrato') !== '' ? ' - contrato #' . $text('contrato') : '');
      $view = $acta ? \SCM\App\SuCasaControlServiciosInmobiliarios::signedDeliveryActPublicUrl($id) : \SCM\App\SuCasaControlServiciosInmobiliarios::signedInventoryPublicUrl($id);
      $buttons = [];
      if ($signed && preg_match('#^https?://#i', $text('pdf_firmado')) === 1) {
        $buttons[] = ['url' => $text('pdf_firmado'), 'label' => 'Ver PDF firmado'];
      }
      $buttons[] = ['url' => $view, 'label' => $acta ? 'Ver acta de entrega' : 'Ver inventario'];
      $who = $text('firmante_nombre') !== '' ? $text('firmante_nombre') : 'Quien recibe el inmueble';
      $what = ($acta ? 'el acta de entrega #' : 'el inventario #') . $id . ($text('inmueble') !== '' ? ' del inmueble <b>' . $e($text('inmueble')) . '</b>' : '')
        . ($text('direccion') !== '' ? ', ubicado en <b>' . $e($text('direccion')) . '</b>' : '');
      $ticket = $text('id_ticket');
      $queue = new \SCM\Support\EmailQueue($this->db);
      $queued = 0;
      foreach ($recipients as $recipient) {
        $name = trim((string) ($recipient['name'] ?? '')) ?: 'Usuario';
        $content = '<p style="margin:0 0 16px;font-weight:600;">Apreciado(a) ' . $e($name) . ':</p>'
          . ($signed
            ? '<p style="margin:0 0 14px;line-height:1.65;"><b>' . $e($who) . '</b> firmó en eSignatures ' . $what . '. El PDF firmado quedó guardado en el caso.</p>'
            : '<p style="margin:0 0 14px;line-height:1.65;">eSignatures avisó que ' . $what . ' fue <b>rechazado o anulado</b>' . ($text('firmante_nombre') !== '' ? ' (firmante: ' . $e($text('firmante_nombre')) . ')' : '') . '.</p>'
              . '<p style="margin:0 0 14px;line-height:1.65;">Corrige lo que haga falta y reenvíalo a firma desde el caso' . ($ticket !== '' ? ' #' . $e($ticket) : '') . '.</p>')
          . ($text('contrato') !== '' || $text('arrendatario') !== '' ? '<p style="margin:0;line-height:1.65;">' . ($text('contrato') !== '' ? '<b>Contrato:</b> #' . $e($text('contrato')) : '') . ($text('arrendatario') !== '' ? ($text('contrato') !== '' ? ' · ' : '') . '<b>Arrendatario:</b> ' . $e($text('arrendatario')) : '') . '</p>' : '');
        $html = \SCM\Support\EmailTemplate::render($subject, $content, ['buttons' => $buttons]);
        $queued += $queue->enqueue((string) $recipient['email'], $subject, $html, [
          'source_module' => $acta ? 'acta_entrega' : 'inventario', 'internal_action' => $event, 'internal_cc' => $copies, 'destination_name' => $name,
          'dedupe_key' => $event . ':' . $doc . ':' . $id . ':' . $text('id_esignatures') . ':' . strtolower((string) $recipient['email']),
          'meta' => ['event' => $event, 'documento' => $doc, 'id' => $id, 'id_ticket' => $ticket, 'contrato' => $text('contrato')],
        ]);
      }
      return $queued;
    } catch (\Throwable $error) {
      error_log('[firma-entrega:webhook] notificaciones ' . $event . ' ' . $doc . ' #' . $id . ': ' . $error->getMessage());
      return 0;
    }
  }

  /** @param array<string,mixed> $row */
  private function history(SchemaInspector $schema, string $doc, int $id, array $row, string $state): void
  {
    $ticketId = trim((string) ($row['id_ticket'] ?? ''));
    $table = $this->db->table('jet_cct_historial_del_ticket');
    if ($ticketId === '' || !$schema->tableExists($table)) {
      return;
    }
    $label = $doc === 'acta' ? 'El acta de entrega #' . $id : 'El inventario #' . $id;
    $text = $state === DeliverySignature::SIGNED ? $label . ' fue firmado en eSignatures.' : $label . ' fue anulado o rechazado en eSignatures; hay que corregirlo y reenviarlo.';
    if ($doc === 'acta' && $state === DeliverySignature::SIGNED) {
      $text = 'El acta de entrega #' . $id . ' fue firmada en eSignatures.';
    }
    $now = time();
    $payload = $schema->filterTableData($table, [
      'cct_status' => 'publish', 'cct_created' => date('Y-m-d H:i:s', $now), 'cct_modified' => date('Y-m-d H:i:s', $now),
      'id_ticket' => $ticketId, 'fecha' => $now, 'nombre' => 'eSignatures', 'respuesta' => '<p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>',
      $doc === 'acta' ? 'id_acta_entrega' : 'id_inventario' => (string) $id,
    ]);
    if ($payload) {
      $this->db->insert($table, $payload);
    }
  }

  /** Descarga el PDF firmado (curl) y lo guarda con su enlace firmado. */
  public static function downloader(\SCM\Support\StoredFileService $files): callable
  {
    return static function (string $url) use ($files): string {
      $curl = curl_init($url);
      curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60]);
      $pdf = curl_exec($curl);
      $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
      curl_close($curl);
      if (!is_string($pdf) || $status !== 200 || strncmp($pdf, '%PDF', 4) !== 0) {
        throw new \RuntimeException('No se pudo descargar el PDF firmado (HTTP ' . $status . ').');
      }
      return $files->storePdfBytes($pdf);
    };
  }
}
