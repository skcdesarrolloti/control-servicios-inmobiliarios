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
    return ucfirst($doc) . ' ' . $id . ': ' . $data['estado_firma'];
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
