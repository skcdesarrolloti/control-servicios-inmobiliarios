<?php

declare(strict_types=1);

namespace SCM\Modules\DeliverySignature;

use SCM\Core\Database;
use SCM\Modules\DeliveryAct\DeliveryActPublicView;
use SCM\Modules\Inventory\InventoryPublicView;
use SCM\Modules\ReceiptReview\ReceiptPublicView;
use SCM\Modules\OwnerCredits\OwnerCreditPromissoryService;
use SCM\Modules\OwnerCredits\OwnerCreditPromissoryVerification;
use SCM\Modules\TicketCompletion\CompletionDelivery;
use SCM\Modules\TicketCompletion\CompletionPolicy;
use SCM\Support\EmailQueue;
use SCM\Support\DocumentSheet;
use SCM\Support\EmailTemplate;
use SCM\Support\HtmlPdfRenderer;
use SCM\Support\InternalNotificationRecipients;
use SCM\Support\PhotoRecordLink;
use SCM\Support\SchemaInspector;
use SCM\Support\SharedNotificationsBridge;
use SCM\Support\SmsQueue;

/**
 * Firma propia del inventario y del acta de entrega (reemplaza eSignatures), como el acta de satisfacción y el pagaré:
 * quien recibe el inmueble abre su enlace personal (token HMAC con vencimiento), revisa el documento, pide un código de
 * 6 dígitos por correo o WhatsApp, escribe su nombre y documento y acepta expresamente. Se guarda una copia del
 * documento enviado (con su huella), la evidencia de la firma y el PDF firmado con su HMAC en la tabla privada
 * wp_scm_delivery_signatures. El registro del inventario o del acta solo lleva el estado (estado_firma, fecha_firma,
 * pdf_firmado…). Ver docs/firma-inventario-acta-entrega.md.
 */
final class DeliverySignature
{
  /**
   * Documentos que se firman. process: entrega (quien recibe el inmueble firma) o recibo (el arrendatario que lo entrega:
   * acta de revisión antes de la desocupación y acta de recibo, docs/recibo-inmueble-nativo.md).
   */
  public const DOCS = [
    'inventario' => ['label' => 'Inventario', 'title' => 'Inventario del inmueble', 'table' => 'jet_cct_inventario', 'article' => 'el inventario', 'subject' => 'del inventario', 'history' => 'id_inventario', 'process' => 'entrega', 'feminine' => false, 'sent_event' => 'inventario_enviado_firma', 'signed_event' => 'inventario_firmado'],
    'acta' => ['label' => 'Acta de entrega', 'title' => 'Acta de entrega', 'table' => 'jet_cct_actas_de_entrega', 'article' => 'el acta de entrega', 'subject' => 'del acta de entrega', 'history' => 'id_acta_entrega', 'process' => 'entrega', 'feminine' => true, 'sent_event' => 'acta_entrega_enviada_firma', 'signed_event' => 'acta_entrega_firmada'],
    'acta_revision' => ['label' => 'Acta de revisión antes de la desocupación', 'title' => 'Acta de revisión antes de la desocupación', 'table' => 'jet_cct_actas_revision_desocupacion', 'article' => 'el acta de revisión antes de la desocupación', 'subject' => 'del acta de revisión antes de la desocupación', 'history' => 'id_acta_revision', 'process' => 'recibo', 'feminine' => true, 'sent_event' => 'acta_revision_enviada_firma', 'signed_event' => 'acta_revision_firmada'],
    'acta_recibo' => ['label' => 'Acta de recibo', 'title' => 'Acta de recibo', 'table' => 'jet_cct_actas_de_recibo', 'article' => 'el acta de recibo', 'subject' => 'del acta de recibo', 'history' => 'id_acta_recibo', 'process' => 'recibo', 'feminine' => true, 'sent_event' => 'acta_recibo_enviada_firma', 'signed_event' => 'acta_recibo_firmada'],
  ];
  /** Plantillas de WhatsApp (Utilidad, es_CO) aprobadas en Meta: docs/crear-plantilla-whatsapp-firma-entrega.md. */
  public const WHATSAPP_INVITATION_TEMPLATE = 'scm_entrega_firma_v1';
  public const WHATSAPP_SIGNED_TEMPLATE = 'scm_entrega_firmada_v1';
  /** La invitación del recibo dice «proceso de recibo» (docs/crear-plantilla-whatsapp-firma-recibo.md); la copia firmada es la misma. */
  public const WHATSAPP_RECEIPT_INVITATION_TEMPLATE = 'scm_recibo_firma_v1';
  public const ROLE_TENANT = 'ARRENDATARIO';
  public const ROLE_DELEGATE = 'DELEGADO DEL ARRENDATARIO';

  /** Estado que se guarda en el registro (estado_firma). */
  public const NOT_SENT = 'No enviado';
  public const SENT = 'Enviado';
  public const SIGNED = 'Firmado';
  public const WITHDRAWN = 'Anulado';

  public const CONSENT = 'Confirmo que soy la persona que recibe el inmueble (o su delegado), que revisé este documento y que estoy de acuerdo con su contenido. Acepto firmarlo electrónicamente con mi nombre, mi número de documento y el código de verificación enviado a mi contacto.';
  public const CONSENT_RECEIPT = 'Confirmo que soy el arrendatario que entrega el inmueble (o su delegado), que revisé este documento y que estoy de acuerdo con su contenido. Acepto firmarlo electrónicamente con mi nombre, mi número de documento y el código de verificación enviado a mi contacto.';
  private const VERSION = 'ENTREGA_FIRMA_V1';
  private const LINK_DAYS = 30;
  /** Columnas del registro que no son parte del documento firmado (estado de la firma, auditoría, cobro). */
  private const VOLATILE = ['cct_modified', 'cct_created', 'cct_status', 'cct_author_id', 'cct_single_post_id', 'id_empleado', 'estado_firma', 'fecha_envio_firma', 'fecha_firma', 'pdf_firmado', 'firmante_nombre', 'firmante_documento', 'firmante_correo', 'firmante_celular', 'firmante_rol', 'enviado_por', 'huella_firma', 'id_esignatures', 'se_envio', 'id_reporte_administrativo', 'transporte'];

  /**
   * Columnas que otros pasos del proceso escriben en el documento después de enviarlo, sin cambiar lo que se firma: al
   * registrar el acta se copia su fecha de entrega al inventario y la revisión se le vincula. No cuentan como «se editó
   * después de enviarlo» (antes el panel pedía reenviar el inventario sin motivo).
   */
  private const SYNCED = ['inventario' => ['fecha_entrega', 'id_revision_entrega']];

  /** @var array<string,bool> */
  private static array $schemaReady = [];
  private SchemaInspector $schema;
  /** @var \Closure(string,string,array<string,mixed>):int */
  private \Closure $enqueue;
  /** @var \Closure(array<string,mixed>,array<string,mixed>):string */
  private \Closure $renderPdf;
  private bool $sharedQueue;
  /** @var list<string> */
  private array $pendingDispatch = [];

  public function __construct(private Database $db, private string $secret, private string $baseUrl, ?\Closure $enqueue = null, ?\Closure $renderPdf = null, ?SchemaInspector $schema = null)
  {
    $this->schema = $schema ?: new SchemaInspector($db);
    $this->sharedQueue = $enqueue === null;
    $this->enqueue = $enqueue ?? fn(string $channel, string $to, array $message): int => $this->deliver($channel, $to, $message);
    $this->renderPdf = $renderPdf ?? fn(array $row, array $payload): string => $this->pdfBytes($row, $payload);
  }

  public static function fromRuntime(Database $db): self
  {
    return new self($db, (string) (defined('SCM_APP_SECRET') ? SCM_APP_SECRET : ''), (string) (defined('SCM_BASE_URL') ? SCM_BASE_URL : ''));
  }

  public function table(): string
  {
    return $this->db->table('scm_delivery_signatures');
  }

  public function ensureSchema(): void
  {
    if (isset(self::$schemaReady[$this->table()])) return;
    self::$schemaReady[$this->table()] = true;
    if ($this->schema->tableExists($this->table())) return;
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table()}` (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      doc VARCHAR(20) NOT NULL, record_id BIGINT UNSIGNED NOT NULL, ticket_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
      status VARCHAR(20) NOT NULL DEFAULT 'pendiente',
      signer_name VARCHAR(190) NOT NULL DEFAULT '', signer_document VARCHAR(40) NOT NULL DEFAULT '', signer_email VARCHAR(190) NOT NULL DEFAULT '',
      signer_phone VARCHAR(40) NOT NULL DEFAULT '', signer_role VARCHAR(60) NOT NULL DEFAULT '', channels VARCHAR(40) NOT NULL DEFAULT 'email',
      payload_json MEDIUMTEXT NOT NULL, payload_hash CHAR(64) NOT NULL, token_nonce CHAR(64) NOT NULL, expires_at BIGINT NOT NULL,
      otp_json TEXT NULL, delivery_json MEDIUMTEXT NULL,
      signed_at BIGINT NULL, signed_json MEDIUMTEXT NULL, signed_pdf MEDIUMBLOB NULL, pdf_hash CHAR(64) NULL, pdf_hmac CHAR(64) NULL,
      voided_at BIGINT NULL, void_note TEXT NULL, voided_by_name VARCHAR(190) NOT NULL DEFAULT '',
      created_by_id VARCHAR(40) NOT NULL DEFAULT '', created_by_name VARCHAR(190) NOT NULL DEFAULT '',
      created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
      KEY idx_record (doc, record_id, status), KEY idx_ticket (ticket_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  }

  /** Aceptación que firma quien recibe (entrega) o quien entrega el inmueble (recibo). */
  public static function consent(string $doc): string
  {
    return (self::DOCS[$doc]['process'] ?? 'entrega') === 'recibo' ? self::CONSENT_RECEIPT : self::CONSENT;
  }

  public static function label(string $doc, int $recordId): string
  {
    return (self::DOCS[$doc]['label'] ?? 'Documento') . ' #' . $recordId;
  }

  /**
   * Quien recibe y firma. Si ya se envió: el arrendatario como se escribió al enviarlo, o el delegado del documento (sus
   * datos se guardan en el documento al enviarlo y se pueden editar después, así que mandan los del documento; si ya no
   * tiene delegado, el arrendatario). Si no se ha enviado: el delegado (cuando tiene) o el arrendatario.
   * @param array<string,mixed> $row @return array{nombre:string,documento:string,correo:string,celular:string,rol:string}
   */
  public static function receiver(array $row): array
  {
    $t = static fn(string $key): string => trim((string) preg_replace('/\s+/u', ' ', (string) ($row[$key] ?? '')));
    $delegate = self::delegate($row);
    if ($t('firmante_nombre') !== '' && $t('firmante_rol') !== self::ROLE_DELEGATE) {
      return ['nombre' => $t('firmante_nombre'), 'documento' => $t('firmante_documento'), 'correo' => $t('firmante_correo'), 'celular' => $t('firmante_celular'), 'rol' => self::ROLE_TENANT];
    }
    if ($t('firmante_nombre') !== '' && $delegate['nombre'] === '') return self::tenant($row) + ['rol' => self::ROLE_TENANT];
    if ($delegate['nombre'] !== '') return $delegate + ['rol' => self::ROLE_DELEGATE];
    return self::tenant($row) + ['rol' => self::ROLE_TENANT];
  }

  /**
   * A quién se reenvía al editar un documento que esperaba firma. Manda lo editado: si se agregó o cambió el delegado, le
   * llega al delegado; si se corrigió el correo o el celular del arrendatario, al dato nuevo. Solo si el funcionario había
   * elegido al arrendatario teniendo ya ese mismo delegado, sigue firmando el arrendatario. Lo que no se editó conserva lo
   * escrito al enviar. @param array<string,mixed> $record registro ya editado @param array<string,mixed> $sent registro de la copia enviada
   * @return array{nombre:string,documento:string,correo:string,celular:string,rol:string}
   */
  public static function receiverAfterEdit(array $record, array $sent): array
  {
    $t = static fn(array $row, string $key): string => trim((string) preg_replace('/\s+/u', ' ', is_scalar($row[$key] ?? null) ? (string) $row[$key] : ''));
    $delegate = self::delegate($record);
    $wasTenant = $t($record, 'firmante_nombre') !== '' && $t($record, 'firmante_rol') !== self::ROLE_DELEGATE;
    if ($delegate['nombre'] !== '' && !($wasTenant && $delegate === self::delegate($sent))) return $delegate + ['rol' => self::ROLE_DELEGATE];
    $tenant = self::tenant($record);
    if (!$wasTenant) return $tenant + ['rol' => self::ROLE_TENANT];
    // Firmaba el arrendatario: lo corregido en el documento manda; lo demás, lo escrito al enviar.
    $columns = ['nombre' => 'arrendatario', 'documento' => 'cedula_arrendatario', 'correo' => 'correo_arrendatario', 'celular' => 'celular_arrendatario'];
    $receiver = ['rol' => self::ROLE_TENANT];
    foreach ($columns as $field => $column) {
      $typed = $t($record, 'firmante_' . $field);
      $receiver[$field] = $tenant[$field] !== $t($sent, $column) || $typed === '' ? $tenant[$field] : $typed;
    }
    return ['nombre' => $receiver['nombre'], 'documento' => $receiver['documento'], 'correo' => $receiver['correo'], 'celular' => $receiver['celular'], 'rol' => self::ROLE_TENANT];
  }

  /** Datos del arrendatario del registro (se muestran siempre en el envío a firma). @param array<string,mixed> $row @return array{nombre:string,documento:string,correo:string,celular:string} */
  public static function tenant(array $row): array
  {
    $t = static fn(string $key): string => trim((string) preg_replace('/\s+/u', ' ', (string) ($row[$key] ?? '')));
    return ['nombre' => $t('arrendatario'), 'documento' => $t('cedula_arrendatario'), 'correo' => $t('correo_arrendatario'), 'celular' => $t('celular_arrendatario')];
  }

  /** Delegado del registro (vacío si no tiene). @param array<string,mixed> $row @return array{nombre:string,documento:string,correo:string,celular:string} */
  public static function delegate(array $row): array
  {
    $t = static fn(string $key): string => trim((string) preg_replace('/\s+/u', ' ', (string) ($row[$key] ?? '')));
    if (strcasecmp($t('tiene_delegado'), 'Si') !== 0 || $t('delegado') === '') return ['nombre' => '', 'documento' => '', 'correo' => '', 'celular' => ''];
    return ['nombre' => $t('delegado'), 'documento' => $t('cedula_delegado'), 'correo' => $t('correo_delegado'), 'celular' => $t('celular_delegado')];
  }

  /**
   * Firmante escrito en el formulario, validado. El documento es obligatorio: con él firma.
   * @param array<string,mixed> $input @return array{nombre:string,documento:string,correo:string,celular:string,rol:string}
   */
  public static function receiverFromInput(array $input): array
  {
    $t = static fn(string $key): string => trim((string) preg_replace('/\s+/u', ' ', is_scalar($input[$key] ?? null) ? (string) $input[$key] : ''));
    $receiver = ['nombre' => $t('firmante_nombre'), 'documento' => $t('firmante_documento'), 'correo' => mb_strtolower($t('firmante_correo'), 'UTF-8'), 'celular' => $t('firmante_celular'), 'rol' => $t('firmante_rol') === self::ROLE_DELEGATE ? self::ROLE_DELEGATE : self::ROLE_TENANT];
    if ($receiver['nombre'] === '') throw new \DomainException('Escribe el nombre de quien firma.');
    if (strlen(OwnerCreditPromissoryService::normalizeDocument($receiver['documento'])) < 4) throw new \DomainException('Escribe el número de documento de quien firma: lo necesitará para firmar.');
    if ($receiver['correo'] === '' && $receiver['celular'] === '') throw new \DomainException('Quien firma necesita correo o celular para recibir el enlace.');
    if ($receiver['correo'] !== '' && filter_var($receiver['correo'], FILTER_VALIDATE_EMAIL) === false) throw new \DomainException('El correo de quien firma no es válido.');
    if ($receiver['celular'] !== '' && strlen((string) preg_replace('/\D/', '', $receiver['celular'])) < 10) throw new \DomainException('El celular de quien firma debe tener al menos 10 dígitos.');
    return $receiver;
  }

  /** ¿Dato asignado? Ni vacío ni "No asignado" (contrato, inmueble). */
  public static function assigned(string $value): bool
  {
    $value = trim($value);
    return $value !== '' && $value !== '0' && preg_match('/^no\s*asignad[oa]$/iu', $value) !== 1;
  }

  /**
   * Lo que falta para enviarlo a firma: el contrato, el inmueble SIMI y el enlace del registro fotográfico. Las revisiones
   * e inventarios hechos antes de asignar el contrato quedan en "No asignado", y así no se firman.
   * @param array<string,mixed> $record @return list<string>
   */
  public static function missingAssignment(array $record): array
  {
    $missing = [];
    if (!self::assigned((string) ($record['contrato'] ?? ''))) $missing[] = 'el contrato';
    if (!self::assigned((string) ($record['inmueble'] ?? ''))) $missing[] = 'el inmueble SIMI';
    if (!PhotoRecordLink::isUrl((string) ($record['registro_fotografico'] ?? ''))) $missing[] = 'el registro fotográfico';
    return $missing;
  }

  /** «No se puede enviar a firma: falta asignar…». @param list<string> $missing */
  public static function missingAssignmentMessage(string $doc, int $recordId, array $missing): string
  {
    $list = count($missing) > 1 ? implode(', ', array_slice($missing, 0, -1)) . ' y ' . end($missing) : (string) ($missing[0] ?? '');
    return self::label($doc, $recordId) . ' no se puede enviar a firma: falta asignar ' . $list . ' (están en «No asignado» o vacíos). Cuando el contrato esté asignado, envíalo: así no queda firmado sin esos datos.';
  }

  /** La invitación y la copia también salen por WhatsApp (plantillas fijas, WHATSAPP_*_TEMPLATE). */
  public static function whatsappEnabled(): bool
  {
    return true;
  }

  /**
   * ¿El inventario ya se envió a firma (pendiente o firmado)? También cuenta el envío del formulario anterior de WordPress
   * (se_envio = Si sin estado de firma). Un envío anulado no cuenta. Sin esto no se puede crear el acta de entrega.
   * @param array<string,mixed> $record
   */
  public static function wasSent(array $record): bool
  {
    $state = trim((string) ($record['estado_firma'] ?? ''));
    if ($state !== '') return in_array($state, [self::SENT, self::SIGNED], true);
    return strcasecmp(trim((string) ($record['se_envio'] ?? '')), 'Si') === 0;
  }

  /** Lo que se firma: el registro sin el estado de la firma ni datos de auditoría. @param array<string,mixed> $record @return array<string,string> */
  public static function documentRecord(array $record): array
  {
    $out = [];
    foreach ($record as $key => $value) {
      if (!in_array((string) $key, self::VOLATILE, true) && is_scalar($value)) $out[(string) $key] = (string) $value;
    }
    ksort($out);
    return $out;
  }

  /** @param array<string,mixed> $record */
  public static function recordHash(array $record): string
  {
    return hash('sha256', self::json(self::documentRecord($record)));
  }

  /**
   * ¿El registro sigue igual a la copia enviada a firma? Compara la copia guardada en el envío, sin las columnas que
   * llena el proceso (SYNCED). @param array<string,mixed> $payload @param array<string,mixed> $record
   */
  public static function sameContent(string $doc, array $payload, array $record): bool
  {
    if (!is_array($payload['record'] ?? null)) return (string) ($payload['record_hash'] ?? '') === self::recordHash($record);
    $sent = [];
    foreach ($payload['record'] as $key => $value) {
      if (is_scalar($value)) $sent[(string) $key] = (string) $value;
    }
    $now = self::documentRecord($record) + ['_ID' => (string) ($record['_ID'] ?? '')];
    foreach (self::SYNCED[$doc] ?? [] as $key) unset($sent[$key], $now[$key]);
    ksort($sent);
    ksort($now);
    return $sent === $now;
  }

  /** Envío vigente (firmado o pendiente) del documento; el firmado manda. @return array<string,mixed>|null */
  public function current(string $doc, int $recordId): ?array
  {
    $this->ensureSchema();
    $row = $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `doc` = ? AND `record_id` = ? AND `status` IN ('firmado', 'pendiente') ORDER BY (`status` = 'firmado') DESC, `id` DESC LIMIT 1", [$doc, $recordId]);
    return is_array($row) ? $row : null;
  }

  /**
   * ¿Quedó firmado en el proceso anterior (fuera de esta firma)? estado_firma = Firmado sin envío propio: lo marca
   * bin/firmas-anteriores.php para lo enviado antes de la firma propia. No tiene PDF firmado ni certificado.
   * @param array<string,mixed> $record
   */
  public static function signedBefore(array $record, ?array $row): bool
  {
    return $row === null && trim((string) ($record['estado_firma'] ?? '')) === self::SIGNED;
  }

  /**
   * Estado para el panel. changed: el registro se editó después de enviarlo (hay que reenviarlo). legacy: firmado en el
   * proceso anterior (sin envío propio, row = null).
   * @param array<string,mixed> $record @return array{state:string,row:array<string,mixed>|null,sent:bool,signed:bool,changed:bool,expired:bool,legacy:bool}
   */
  public function status(string $doc, array $record): array
  {
    $row = $this->current($doc, (int) ($record['_ID'] ?? 0));
    $sent = $row !== null && $row['status'] === 'pendiente';
    $changed = false;
    if ($sent) {
      $payload = json_decode((string) $row['payload_json'], true) ?: [];
      $changed = !self::sameContent($doc, $payload, $record);
    }
    $legacy = self::signedBefore($record, $row);
    $state = $legacy ? self::SIGNED : ($row === null ? (trim((string) ($record['estado_firma'] ?? '')) === self::WITHDRAWN ? self::WITHDRAWN : self::NOT_SENT) : ($row['status'] === 'firmado' ? self::SIGNED : self::SENT));
    return ['state' => $state, 'row' => $row, 'sent' => $sent, 'signed' => $legacy || ($row !== null && $row['status'] === 'firmado'), 'changed' => $changed, 'expired' => $sent && (int) $row['expires_at'] < time(), 'legacy' => $legacy];
  }

  /**
   * Envía (o reenvía) el documento a firma. Un envío pendiente anterior se anula: su enlace deja de servir.
   * @param array<string,mixed> $record @param array<string,mixed> $ticket @param array{nombre:string,documento:string,correo:string,celular:string,rol:string} $receiver
   * @param list<string> $channels email|whatsapp @param array<string,mixed> $actor
   * @return array{id:int,queued:array<string,bool>,resent:bool}
   */
  public function send(string $doc, array $record, array $ticket, array $receiver, array $channels, array $actor): array
  {
    if (!isset(self::DOCS[$doc])) throw new \DomainException('Documento no válido.');
    $recordId = (int) ($record['_ID'] ?? 0);
    $this->ensureSchema();
    $channels = array_values(array_intersect(['email', 'whatsapp'], $channels));
    if (in_array('email', $channels, true) && !filter_var($receiver['correo'], FILTER_VALIDATE_EMAIL)) $channels = array_values(array_diff($channels, ['email']));
    if (in_array('whatsapp', $channels, true) && (!self::whatsappEnabled() || CompletionPolicy::phone($receiver['celular']) === '')) $channels = array_values(array_diff($channels, ['whatsapp']));
    if ($channels === []) throw new \DomainException('Elige cómo le llega el enlace: ' . $receiver['nombre'] . ' necesita un correo válido' . (self::whatsappEnabled() ? ' o un celular' : '') . '.');
    $now = time();
    $id = $this->locked(0, function () use ($doc, $record, $recordId, $ticket, $receiver, $channels, $actor, $now): array {
      $current = $this->current($doc, $recordId);
      if (self::signedBefore($record, $current)) throw new \DomainException(self::label($doc, $recordId) . ' ya quedó firmado en el proceso anterior; no se puede enviar a firma.');
      if ($current !== null && $current['status'] === 'firmado') throw new \DomainException(self::label($doc, $recordId) . ' ya fue firmado; no se puede reenviar.');
      // Contrato, inmueble SIMI y registro fotográfico en «No asignado»: no se firma sin ellos.
      if (($missing = self::missingAssignment($record)) !== []) throw new \DomainException(self::missingAssignmentMessage($doc, $recordId, $missing));
      if ($current !== null) {
        $this->voidUnlessSigned((int) $current['id'], 'Reenviado: se envió una versión nueva.', $actor, $now, self::label($doc, $recordId) . ' acaba de ser firmado; no se puede reenviar.');
      }
      $payload = [
        'version' => self::VERSION, 'doc' => $doc, 'record_id' => $recordId, 'number' => self::label($doc, $recordId), 'created_at' => $now,
        'record' => self::documentRecord($record) + ['_ID' => (string) $recordId], 'record_hash' => self::recordHash($record),
        'signer' => $receiver + ['documento_normalizado' => OwnerCreditPromissoryService::normalizeDocument($receiver['documento'])],
        'sender' => ['employee_id' => (string) ($actor['employee_id'] ?? ''), 'name' => (string) ($actor['name'] ?? ''), 'email' => (string) ($actor['email'] ?? ''), 'phone' => (string) ($actor['phone'] ?? '')],
        'ticket' => ['id' => (int) ($ticket['_ID'] ?? 0), 'label' => trim((string) ($ticket['id_ticket'] ?? '')) ?: (string) ($ticket['_ID'] ?? '')],
      ];
      $this->db->insert($this->table(), [
        'doc' => $doc, 'record_id' => $recordId, 'ticket_id' => (int) ($ticket['_ID'] ?? 0), 'status' => 'pendiente',
        'signer_name' => mb_substr($receiver['nombre'], 0, 190), 'signer_document' => mb_substr($receiver['documento'], 0, 40), 'signer_email' => mb_substr($receiver['correo'], 0, 190),
        'signer_phone' => mb_substr($receiver['celular'], 0, 40), 'signer_role' => $receiver['rol'], 'channels' => implode(',', $channels),
        'payload_json' => self::json($payload), 'payload_hash' => hash('sha256', self::json($payload)), 'token_nonce' => bin2hex(random_bytes(32)),
        'expires_at' => $now + self::LINK_DAYS * 86400, 'created_by_id' => (string) ($actor['employee_id'] ?? ''), 'created_by_name' => mb_substr((string) ($actor['name'] ?? ''), 0, 190),
        'created_at' => $now, 'updated_at' => $now,
      ]);
      $id = (int) $this->db->lastInsertId();
      $this->syncRecord($doc, $recordId, [
        'estado_firma' => self::SENT, 'fecha_envio_firma' => (string) $now, 'firmante_nombre' => $receiver['nombre'], 'firmante_documento' => $receiver['documento'],
        'firmante_correo' => $receiver['correo'], 'firmante_celular' => $receiver['celular'], 'firmante_rol' => $receiver['rol'], 'enviado_por' => (string) ($actor['name'] ?? ''),
        'huella_firma' => $payload['record_hash'], 'pdf_firmado' => '', 'fecha_firma' => '',
      ] + ($doc === 'inventario' ? ['se_envio' => 'Si'] : []));
      return ['id' => $id, 'resent' => $current !== null];
    });
    $row = $this->find((int) $id['id']);
    $queued = [];
    $url = $this->publicUrl($row);
    $payload = $this->payloadOf($row);
    $property = trim((string) ($payload['record']['inmueble'] ?? ''));
    $address = trim((string) ($payload['record']['direccion'] ?? ''));
    $what = self::DOCS[$doc]['article'] . ' No. ' . $recordId;
    foreach ($channels as $channel) {
      $text = 'Hola ' . $row['signer_name'] . ', SKC SuCasa Inmobiliaria te envía ' . $what . ($property !== '' ? ' del inmueble ' . $property : '') . ' para que lo revises y lo firmes electrónicamente. Enlace personal: ' . $url;
      $queued[$channel] = ($this->enqueue)($channel, $channel === 'email' ? (string) $row['signer_email'] : (string) $row['signer_phone'], [
        'event' => 'invitation', 'row' => $row, 'url' => $url, 'text' => $text, 'what' => $what, 'doc_label' => self::DOCS[$doc]['label'] . ' No. ' . $recordId, 'property' => $property !== '' ? $property : '-',
        'subject' => 'Firma ' . self::DOCS[$doc]['subject'] . ' No. ' . $recordId . ' · SKC SuCasa Inmobiliaria',
        'html' => '<p>Hola ' . EmailTemplate::e($row['signer_name']) . ',</p><p>Te enviamos <b>' . EmailTemplate::e($what) . '</b>' . ($property !== '' ? ' del inmueble <b>' . EmailTemplate::e($property) . '</b>' : '') . ($address !== '' ? ', ubicado en ' . EmailTemplate::e($address) : '') . ', para que lo revises y lo firmes electrónicamente.</p>'
          . '<p>Firma únicamente si estás de acuerdo con su contenido. Para firmar necesitarás tu nombre, tu número de documento y un código que te enviaremos al abrir el enlace. El enlace es personal y vence en ' . self::LINK_DAYS . ' días.</p>',
        'button' => ['url' => $url, 'label' => 'Revisar y firmar'], 'key' => 'invitation:' . $row['token_nonce'],
      ]) > 0;
    }
    $this->mergeDelivery((int) $row['id'], 'invitation', $queued);
    $this->notifySent($row, (bool) $id['resent'], $queued);
    return ['id' => (int) $row['id'], 'queued' => $queued, 'resent' => (bool) $id['resent']];
  }

  /**
   * Aviso a los funcionarios de Notificaciones internas › «… enviado(a) a firma» de ese documento (sent_event): a quién se
   * envió, por qué medio y si fue un reenvío. Un fallo aquí no deshace el envío.
   * @param array<string,mixed> $row @param array<string,bool> $queued
   */
  private function notifySent(array $row, bool $resent, array $queued): void
  {
    try {
      $doc = (string) $row['doc'];
      $event = (string) (self::DOCS[$doc]['sent_event'] ?? '');
      if ($event === '') return;
      $recipients = [];
      foreach (InternalNotificationRecipients::contactsForAction($this->db, $event) as $contact) {
        $email = strtolower(trim((string) ($contact['email'] ?? '')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $recipients[$email] = trim((string) ($contact['name'] ?? ''));
      }
      if ($recipients === []) return;
      $payload = $this->payloadOf($row);
      $recordId = (int) $row['record_id'];
      $label = self::label($doc, $recordId);
      $property = trim((string) ($payload['record']['inmueble'] ?? ''));
      $contract = trim((string) ($payload['record']['contrato'] ?? ''));
      $ticket = (string) ($payload['ticket']['label'] ?? '');
      $sender = trim((string) ($payload['sender']['name'] ?? '')) ?: 'Un funcionario';
      $sentBy = array_keys(array_filter($queued));
      $by = $sentBy !== [] ? ' por ' . implode(' y ', array_map(static fn(string $c): string => $c === 'email' ? 'correo' : 'WhatsApp', $sentBy)) : '';
      $sent = (self::DOCS[$doc]['feminine'] ?? false) ? ($resent ? 'reenviada' : 'enviada') : ($resent ? 'reenviado' : 'enviado');
      $subject = $label . ' ' . $sent . ' a firma' . ($contract !== '' ? ' - contrato #' . $contract : '');
      $content = '<p style="margin:0 0 14px;line-height:1.65;"><b>' . EmailTemplate::e($sender) . '</b> ' . ($resent ? 'reenvió' : 'envió') . ' ' . EmailTemplate::e(self::DOCS[$doc]['article'] . ' No. ' . $recordId) . ($property !== '' ? ' del inmueble <b>' . EmailTemplate::e($property) . '</b>' : '')
          . ' a firma de <b>' . EmailTemplate::e((string) $row['signer_name']) . '</b> (' . EmailTemplate::e(mb_strtolower((string) $row['signer_role'])) . ', documento ' . EmailTemplate::e((string) $row['signer_document']) . ')' . EmailTemplate::e($by) . '.'
          . ($resent ? ' El enlace anterior dejó de servir.' : '') . '</p>'
          . '<p style="margin:0 0 14px;line-height:1.65;">Aún no está firmado: el aviso de la firma llega por aparte' . ($ticket !== '' ? '. Caso #' . EmailTemplate::e($ticket) : '') . '.</p>';
      $this->queueInternalEmail($recipients, '', $subject, $content, ['url' => $this->staffUrl((int) $row['id']), 'label' => 'Ver documento enviado'], [
        'source_module' => self::DOCS[$doc]['process'] === 'recibo' ? 'recibo' : (['acta' => 'acta_entrega'][$doc] ?? 'inventario'), 'internal_action' => $event,
        'dedupe_key' => $event . ':' . (int) $row['id'],
        'meta' => ['event' => $event, 'documento' => $doc, 'id' => $recordId, 'id_ticket' => $ticket],
      ]);
    } catch (\Throwable $error) {
      error_log('[firma-entrega] aviso interno del envío #' . (int) ($row['id'] ?? 0) . ': ' . $error->getMessage());
    }
  }

  /** @return array<string,mixed> */
  public function find(int $id): array
  {
    $this->ensureSchema();
    $row = $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `id` = ? LIMIT 1", [$id]);
    if (!is_array($row)) throw new \DomainException('El documento para firma no existe.');
    return $row;
  }

  public function token(array $row): string
  {
    return hash_hmac('sha256', 'delivery-signature|' . (int) $row['id'] . '|' . $row['token_nonce'], $this->secret);
  }

  public function publicUrl(array $row): string
  {
    return rtrim($this->baseUrl, '/') . '/entrega-firma.php?id=' . (int) $row['id'] . '&token=' . $this->token($row);
  }

  /** Consulta interna (con sesión del panel). */
  public function staffUrl(int $id): string
  {
    return rtrim($this->baseUrl, '/') . '/entrega-firma.php?id=' . $id;
  }

  /** Acceso de quien firma: token del enlace vigente; un firmado se puede consultar mientras el enlace no venza. */
  public function publicRow(int $id, string $token): array
  {
    $row = $this->find($id);
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !hash_equals($this->token($row), $token)) throw new \DomainException('El enlace no es válido. Pide a la inmobiliaria que te lo envíe de nuevo.');
    if ($row['status'] === 'anulado') throw new \DomainException('Este enlace ya no está vigente: la inmobiliaria envió una versión nueva o anuló el envío. Revisa el último mensaje que te llegó.');
    if ((int) $row['expires_at'] < time()) throw new \DomainException('El enlace venció. Pide a la inmobiliaria que te lo envíe de nuevo.');
    return $row;
  }

  /** @return array<string,mixed> */
  public function payloadOf(array $row): array
  {
    $json = (string) $row['payload_json'];
    if (!hash_equals((string) $row['payload_hash'], hash('sha256', $json))) throw new \DomainException('El documento no coincide con su huella; no se puede usar.');
    return json_decode($json, true, 32, JSON_THROW_ON_ERROR);
  }

  /** @return array<string,string> canal => etiqueta enmascarada */
  public function verificationChannels(array $row): array
  {
    $out = [];
    if (filter_var((string) $row['signer_email'], FILTER_VALIDATE_EMAIL)) {
      [$user, $domain] = explode('@', (string) $row['signer_email'], 2);
      $out['email'] = 'Correo: ' . mb_substr($user, 0, 2) . '***@' . $domain;
    }
    if (CompletionDelivery::otpTemplate() !== '' && CompletionPolicy::phone((string) $row['signer_phone']) !== '') $out['whatsapp'] = 'WhatsApp: ***' . substr(preg_replace('/\D/', '', (string) $row['signer_phone']) ?? '', -4);
    return $out;
  }

  public function requestCode(int $id, string $token, string $channel): array
  {
    return $this->locked($id, function () use ($id, $token, $channel): array {
      $row = $this->publicRow($id, $token);
      if ($row['status'] !== 'pendiente') throw new \DomainException('Este documento ya no está pendiente de firma.');
      if (!isset($this->verificationChannels($row)[$channel])) throw new \DomainException('Canal de verificación no disponible. Usa el correo registrado o contacta a la inmobiliaria.');
      $label = self::label((string) $row['doc'], (int) $row['record_id']);
      return $this->verification()->request($row, $channel, function (string $code, string $nonce) use ($row, $channel, $label): bool {
        $text = 'Tu código para firmar ' . mb_strtolower($label, 'UTF-8') . ' es ' . $code . '. Vence en 10 minutos. No lo compartas. Si no lo solicitaste, ignora este mensaje.';
        return ($this->enqueue)($channel, $channel === 'email' ? (string) $row['signer_email'] : (string) $row['signer_phone'], [
          'event' => 'otp', 'row' => $row, 'code' => $code, 'text' => $text, 'subject' => 'Código de firma · ' . $label,
          'html' => '<p>' . EmailTemplate::e($text) . '</p>', 'key' => 'otp:' . $nonce,
        ]) > 0;
      });
    });
  }

  /**
   * Firma: nombre y documento de quien recibe, código vigente, aceptación expresa y la misma huella que se mostró.
   * Deja el registro Firmado con el enlace al PDF y el historial del caso; después le llega su copia y se avisa.
   * @param array<string,mixed> $input @return array<string,mixed> fila firmada
   */
  public function sign(int $id, string $token, array $input, string $ip, string $userAgent): array
  {
    // El código se valida fuera de la transacción: un intento fallido debe quedar contado aunque la firma no siga.
    $row = $this->publicRow($id, $token);
    $verification = null;
    if ($row['status'] === 'pendiente') {
      self::signature($input, $this->payloadOf($row)['signer'], (string) $row['doc']);
      $verification = $this->verification()->verify($row, $input['otp_code'] ?? '');
    }
    $row = $this->locked($id, function () use ($id, $token, $input, $ip, $userAgent, $verification): array {
      $row = $this->publicRow($id, $token);
      if ($row['status'] === 'firmado') return $row;
      if ($row['status'] !== 'pendiente' || $verification === null) throw new \DomainException('Este documento ya no está pendiente de firma.');
      $payload = $this->payloadOf($row);
      if (!hash_equals((string) $row['payload_hash'], (string) ($input['document_hash'] ?? ''))) throw new \DomainException('La versión del documento no coincide. Recarga la página y revísalo nuevamente.');
      $signature = self::signature($input, $payload['signer'], (string) $row['doc']);
      $signature['verification'] = $verification;
      $signature['signed_at'] = time();
      $signature['ip'] = substr($ip, 0, 45);
      $signature['user_agent'] = substr($userAgent, 0, 512);
      $signature['document_hash'] = $row['payload_hash'];
      $signature['token_fingerprint'] = hash('sha256', $token);
      $signature['evidence_hmac'] = hash_hmac('sha256', self::json($signature), $this->secret);
      $this->db->update($this->table(), ['status' => 'firmado', 'signed_at' => $signature['signed_at'], 'signed_json' => self::json($signature), 'otp_json' => null, 'expires_at' => $signature['signed_at'] + 365 * 86400, 'updated_at' => $signature['signed_at']], ['id' => $id]);
      $signedRow = $this->find($id);
      // El PDF firmado se guarda con su HMAC; si no se puede generar, la firma no se registra.
      $pdf = ($this->renderPdf)($signedRow, $payload);
      $hash = hash('sha256', $pdf);
      $this->db->update($this->table(), ['signed_pdf' => $pdf, 'pdf_hash' => $hash, 'pdf_hmac' => hash_hmac('sha256', $id . '|' . $row['payload_hash'] . '|' . $hash, $this->secret)], ['id' => $id]);
      $this->syncRecord((string) $row['doc'], (int) $row['record_id'], ['estado_firma' => self::SIGNED, 'fecha_firma' => (string) $signature['signed_at'], 'pdf_firmado' => $this->staffUrl($id) . '&format=pdf']);
      $this->history($payload, (string) $row['doc'], (int) $row['record_id'], 'Firma electrónica', self::label((string) $row['doc'], (int) $row['record_id']) . ' fue firmado electrónicamente por ' . $signature['name'] . ' (documento ' . $signature['document'] . ').');
      return $this->find($id);
    });
    if ($verification !== null) {
      $this->notifySigned($row);
    }
    return $row;
  }

  /** @param array<string,mixed> $signer @return array<string,mixed> */
  public static function signature(array $input, array $signer, string $doc = 'inventario'): array
  {
    if (($input['accepted'] ?? '') !== '1') throw new \DomainException('Debes leer y aceptar expresamente el documento para firmarlo.');
    $name = trim(preg_replace('/\s+/u', ' ', is_string($input['signature_name'] ?? null) ? $input['signature_name'] : '') ?? '');
    $expected = trim(preg_replace('/\s+/u', ' ', (string) ($signer['nombre'] ?? '')) ?? '');
    if ($name === '' || mb_strtolower($name, 'UTF-8') !== mb_strtolower($expected, 'UTF-8')) throw new \DomainException('Escribe tu nombre exactamente como aparece en el documento: ' . $expected . '.');
    $document = OwnerCreditPromissoryService::normalizeDocument(is_string($input['document'] ?? null) ? $input['document'] : '');
    if ($document === '' || !hash_equals(OwnerCreditPromissoryService::normalizeDocument((string) ($signer['documento'] ?? '')), $document)) throw new \DomainException('El número de documento no coincide con el de quien firma este documento.');
    return ['name' => $name, 'document' => $document, 'role' => (string) ($signer['rol'] ?? self::ROLE_TENANT), 'method' => 'typed-name-document-otp-and-explicit-consent', 'consent_version' => '1', 'consent_text' => self::consent($doc)];
  }

  /** PDF firmado guardado, verificado contra su HMAC. */
  public function pdf(array $row): string
  {
    if ($row['status'] !== 'firmado' || !is_string($row['signed_pdf']) || $row['signed_pdf'] === '') throw new \DomainException('El PDF solo está disponible cuando el documento está firmado.');
    $hash = hash('sha256', $row['signed_pdf']);
    if (!hash_equals((string) $row['pdf_hash'], $hash) || !hash_equals((string) $row['pdf_hmac'], hash_hmac('sha256', (int) $row['id'] . '|' . $row['payload_hash'] . '|' . $hash, $this->secret))) {
      throw new \DomainException('El PDF firmado no coincide con su registro; no se puede entregar.');
    }
    return $row['signed_pdf'];
  }

  /** Anula el envío pendiente del documento: el enlace deja de servir. Un firmado no se anula. */
  public function void(string $doc, int $recordId, string $note, array $actor): ?array
  {
    $current = $this->current($doc, $recordId);
    if ($current === null) return null;
    if ($current['status'] === 'firmado') throw new \DomainException(self::label($doc, $recordId) . ' ya fue firmado; no se puede anular el envío.');
    return $this->locked((int) $current['id'], function () use ($current, $doc, $recordId, $note, $actor): array {
      $now = time();
      $this->voidUnlessSigned((int) $current['id'], $note, $actor, $now, self::label($doc, $recordId) . ' acaba de ser firmado; no se puede anular el envío.');
      $this->syncRecord($doc, $recordId, ['estado_firma' => self::WITHDRAWN]);
      return $this->find((int) $current['id']);
    });
  }

  /** La condición de estado va en el UPDATE: si el cliente firmó mientras tanto, la firma manda y no se anula. */
  private function voidUnlessSigned(int $id, string $note, array $actor, int $now, string $signedMessage): void
  {
    $this->db->update($this->table(), ['status' => 'anulado', 'voided_at' => $now, 'void_note' => mb_substr($note, 0, 1000), 'voided_by_name' => mb_substr((string) ($actor['name'] ?? ''), 0, 190), 'otp_json' => null, 'updated_at' => $now], ['id' => $id, 'status' => 'pendiente']);
    if ((string) ($this->find($id)['status'] ?? '') === 'firmado') throw new \DomainException($signedMessage);
  }

  /**
   * Documento para la página de firma y el PDF: la copia guardada del registro y, si está firmado, el certificado.
   * @param array<string,mixed> $row @param array<string,mixed> $payload
   */
  public function document(array $row, array $payload, string $form = '', ?callable $inventoryUrl = null): string
  {
    $record = (array) $payload['record'];
    $content = match ((string) $payload['doc']) {
      'acta' => (string) (new DeliveryActPublicView($this->db, $inventoryUrl))->renderRow($record, false)['content'],
      'acta_revision' => (new ReceiptPublicView())->reviewAct($record),
      'acta_recibo' => (new ReceiptPublicView())->act($record),
      default => (string) (new InventoryPublicView($this->db))->renderRow($record, false)['content'],
    };
    $state = match ((string) $row['status']) {
      'firmado' => 'Firmado electrónicamente por ' . (string) $row['signer_name'],
      'anulado' => 'Envío a firma anulado',
      default => 'Pendiente de firma de ' . (string) $row['signer_name'],
    };
    $sent = (new \DateTimeImmutable('@' . (int) ($payload['created_at'] ?? 0)))->setTimezone(new \DateTimeZone('America/Bogota'))->format('d/m/Y H:i');
    return self::sheet($payload['doc'], (int) ($payload['record_id'] ?? 0), $state, 'Enviado para firma: <strong>' . self::e($sent) . ' (Colombia)</strong>', $content . $form . $this->certificate($row, $payload), (string) $row['payload_hash']);
  }

  /**
   * Vista pública del inventario o del acta (inventario.php, acta-entrega.php) en la misma hoja tipo documento: estado de
   * la firma arriba y, si se firmó con la firma propia, el certificado con su pista de auditoría al final.
   * $content: la vista pública (InventoryPublicView/DeliveryActPublicView::render).
   */
  public function publicSheet(string $doc, int $recordId, string $content): string
  {
    $row = null;
    $record = [];
    try {
      $record = $this->db->getRow("SELECT `estado_firma` FROM `{$this->db->table(self::DOCS[$doc]['table'])}` WHERE `_ID` = ? LIMIT 1", [$recordId]) ?: [];
      $row = $this->current($doc, $recordId);
    } catch (\Throwable $error) {
      error_log('[firma-entrega] hoja pública ' . $doc . ' #' . $recordId . ': ' . $error->getMessage());
    }
    $signed = $row !== null && $row['status'] === 'firmado';
    $date = static fn(int $time): string => (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('America/Bogota'))->format('d/m/Y H:i');
    $state = $signed ? 'Firmado electrónicamente por ' . (string) $row['signer_name']
      : (self::signedBefore($record, $row) ? 'Firmado' : ($row !== null ? 'Pendiente de firma de ' . (string) $row['signer_name'] : ''));
    $dateLine = $signed ? 'Firmado: <strong>' . self::e($date((int) $row['signed_at'])) . ' (Colombia)</strong>' : '';
    return self::sheet($doc, $recordId, $state, $dateLine, $content . ($signed ? $this->certificate($row, $this->payloadOf($row)) : ''), $signed ? (string) $row['payload_hash'] : '');
  }

  /** Hoja tipo documento (SCM\Support\DocumentSheet) con el título del inventario o del acta. */
  private static function sheet(string $doc, int $recordId, string $state, string $dateLine, string $body, string $fingerprint): string
  {
    return DocumentSheet::render((self::DOCS[$doc]['title'] ?? 'Documento') . ' #' . $recordId, $state, $dateLine, $body, $fingerprint);
  }

  /** Certificado de la firma electrónica con su pista de auditoría (solo firmado). @param array<string,mixed> $row @param array<string,mixed> $payload */
  private function certificate(array $row, array $payload): string
  {
    if ($row['status'] !== 'firmado') return '';
    $signature = json_decode((string) $row['signed_json'], true) ?: [];
    $verification = $signature['verification'] ?? [];
    $date = static fn(int $time): string => (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('America/Bogota'))->format('d/m/Y H:i:s');
    $sender = (array) ($payload['sender'] ?? []);
    $otpEmail = ($verification['channel'] ?? '') === 'email';
    $otpTo = $otpEmail ? (string) ($row['signer_email'] ?? '') : (string) ($row['signer_phone'] ?? '');
    $otpSent = (!empty($verification['code']) ? 'Código <strong>' . self::e((string) $verification['code']) . '</strong> enviado' : 'Código solicitado') . ' por ' . ($otpEmail ? 'correo electrónico' : 'WhatsApp') . ($otpTo !== '' ? ' a ' . self::e($otpTo) : '') . '.';
    return '<section class="scm-corrective-public-card scm-acta-signature-certificate scm-delivery-signature-certificate">'
      . '<div class="scm-acta-certificate-head"><h2>Firma<br>Electrónica</h2><div><strong>DOCUMENTO FINALIZADO</strong><p>' . self::e($date((int) $row['signed_at'])) . ' (Colombia)</p><p>ID: ' . self::e((string) $payload['number']) . '</p></div></div>'
      . '<div class="scm-acta-certificate-row"><div class="scm-acta-signature-mark"><p class="scm-acta-typed-signature">' . self::e((string) ($signature['name'] ?? '')) . '</p><small>Nombre escrito como firma</small></div>'
      . '<div class="scm-acta-signature-contact"><strong>' . self::e((string) ($signature['name'] ?? '')) . '</strong><p>' . self::e((string) ($signature['role'] ?? self::ROLE_TENANT)) . '</p><p>Documento No. ' . self::e((string) ($signature['document'] ?? '')) . '</p></div></div>'
      . '<div class="scm-acta-certificate-consent">' . self::e((string) ($signature['consent_text'] ?? '')) . '</div>'
      . '<h3 class="scm-acta-audit-title">PISTA DE AUDITORÍA (hora de Colombia)</h3><dl class="scm-acta-audit">'
      . '<div><dt>' . self::e($date((int) $payload['created_at'])) . '</dt><dd>Documento enviado para firma por ' . self::e((string) ($sender['name'] ?? '')) . ', en representación de SKC SuCasa Inmobiliaria.</dd></div>'
      . (!empty($verification['requested_at']) ? '<div><dt>' . self::e($date((int) $verification['requested_at'])) . '</dt><dd>' . $otpSent . '</dd></div>' : '')
      . (!empty($verification['verified_at']) ? '<div><dt>' . self::e($date((int) $verification['verified_at'])) . '</dt><dd>' . (!empty($verification['code']) ? 'Código ' . self::e((string) $verification['code']) . ' validado' : 'Código validado') . ' y aceptación expresa registrada.</dd></div>' : '')
      . '<div><dt>' . self::e($date((int) $row['signed_at'])) . '</dt><dd>Firmado por ' . self::e((string) ($signature['name'] ?? '')) . (!empty($signature['ip']) ? ' (IP: ' . self::e((string) $signature['ip']) . ')' : '') . '. Documento finalizado.</dd></div>'
      . '</dl></section>';
  }

  /** @param array<string,mixed> $row @param array<string,mixed> $payload */
  private function pdfBytes(array $row, array $payload): string
  {
    $root = dirname(__DIR__, 3);
    $inventory = static fn(int $id): string => \SCM\App\SuCasaControlServiciosInmobiliarios::signedInventoryPublicUrl($id);
    $bytes = HtmlPdfRenderer::render($this->document($row, $payload, '', $inventory), (string) $payload['number'] . ' firmado', [
      'stylesheets' => [$root . '/public/assets/css/corrective-review-public.css', $root . '/public/assets/css/preventive-review.css', $root . '/public/assets/css/delivery-review.css', $root . '/public/assets/css/inventory-public.css', $root . '/public/assets/css/ticket-completion-document.css', $root . '/public/assets/css/delivery-signature.css'],
      'external_fonts' => false, 'body_class' => 'scm-acta-page scm-delivery-signature-page scm-delivery-signature-pdf',
      'wrapper_class' => 'scm-delivery-signature-root', 'container_class' => 'scm-delivery-signature-container', 'allow_fallback' => false,
    ]);
    if ($bytes === null) throw new \DomainException('No se pudo generar el PDF firmado. Intenta nuevamente en unos minutos; la firma solo se guarda si se genera el documento.');
    return $bytes;
  }

  /** Estado de la firma en el registro del inventario o del acta (solo las columnas que existan). @param array<string,string> $data */
  private function syncRecord(string $doc, int $recordId, array $data): void
  {
    $table = $this->db->table(self::DOCS[$doc]['table']);
    if ($recordId <= 0 || !$this->schema->tableExists($table)) return;
    $update = $this->schema->filterTableData($table, $data);
    if ($update) $this->db->update($table, $update, ['_ID' => $recordId]);
  }

  /** @param array<string,mixed> $payload */
  private function history(array $payload, string $doc, int $recordId, string $name, string $message): void
  {
    $table = $this->db->table('jet_cct_historial_del_ticket');
    $ticketId = (int) ($payload['ticket']['id'] ?? 0);
    if ($ticketId <= 0 || !$this->schema->tableExists($table)) return;
    $now = time();
    $data = $this->schema->filterTableData($table, [
      'cct_status' => 'publish', 'cct_created' => date('Y-m-d H:i:s', $now), 'cct_modified' => date('Y-m-d H:i:s', $now),
      'id_ticket' => (string) $ticketId, 'fecha' => $now, 'nombre' => $name, 'respuesta' => '<p>' . self::e($message) . '</p>',
      self::DOCS[$doc]['history'] => (string) $recordId,
    ]);
    if ($data) $this->db->insert($table, $data);
  }

  /**
   * Copia a quien firmó (enlace a su PDF) y aviso a quien lo envió y a los funcionarios de Notificaciones internas ›
   * Entregas › firmado. Un fallo aquí no deshace la firma.
   * @param array<string,mixed> $row
   */
  private function notifySigned(array $row): void
  {
    try {
      $payload = $this->payloadOf($row);
      $doc = (string) $row['doc'];
      $recordId = (int) $row['record_id'];
      $label = self::label($doc, $recordId);
      $property = trim((string) ($payload['record']['inmueble'] ?? ''));
      $what = self::DOCS[$doc]['article'] . ' No. ' . $recordId;
      $url = $this->publicUrl($row) . '&format=pdf';
      $queued = [];
      foreach (array_filter(explode(',', (string) $row['channels'])) as $channel) {
        $text = 'Hola ' . $row['signer_name'] . ', confirmamos que firmaste ' . $what . ($property !== '' ? ' del inmueble ' . $property : '') . '. Descarga tu copia: ' . $url;
        $queued[$channel] = ($this->enqueue)($channel, $channel === 'email' ? (string) $row['signer_email'] : (string) $row['signer_phone'], [
          'event' => 'signed', 'row' => $row, 'url' => $url, 'text' => $text, 'what' => $what, 'doc_label' => self::DOCS[$doc]['label'] . ' No. ' . $recordId, 'property' => $property !== '' ? $property : '-',
          'subject' => $label . ' firmado · SKC SuCasa Inmobiliaria',
          'html' => '<p>Hola ' . EmailTemplate::e((string) $row['signer_name']) . ',</p><p>Confirmamos que firmaste <b>' . EmailTemplate::e($what) . '</b>' . ($property !== '' ? ' del inmueble <b>' . EmailTemplate::e($property) . '</b>' : '') . '. Conserva tu copia firmada.</p>',
          'button' => ['url' => $url, 'label' => 'Descargar copia firmada'], 'key' => 'signed',
        ]) > 0;
      }
      $this->mergeDelivery((int) $row['id'], 'signed', $queued);
      $recipients = [];
      // Notificaciones internas › Entregas o › Recibos: «… firmado(a)» de ese documento (signed_event).
      $event = (string) self::DOCS[$doc]['signed_event'];
      foreach (InternalNotificationRecipients::contactsForAction($this->db, $event) as $contact) {
        $email = strtolower(trim((string) ($contact['email'] ?? '')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $recipients[$email] = trim((string) ($contact['name'] ?? ''));
      }
      // Quien lo envió a firma también se entera, aunque no esté en la configuración.
      $senderEmail = strtolower(trim((string) ($payload['sender']['email'] ?? '')));
      if (filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) $recipients[$senderEmail] ??= (string) ($payload['sender']['name'] ?? '');
      if ($recipients === []) return;
      $signature = json_decode((string) $row['signed_json'], true) ?: [];
      $subject = $label . ((self::DOCS[$doc]['feminine'] ?? false) ? ' firmada' : ' firmado') . (trim((string) ($payload['record']['contrato'] ?? '')) !== '' ? ' - contrato #' . trim((string) $payload['record']['contrato']) : '');
      $content = '<p style="margin:0 0 14px;line-height:1.65;"><b>' . EmailTemplate::e((string) ($signature['name'] ?? $row['signer_name'])) . '</b> firmó electrónicamente ' . EmailTemplate::e($what) . ($property !== '' ? ' del inmueble <b>' . EmailTemplate::e($property) . '</b>' : '') . '. El PDF firmado quedó guardado en el caso' . ((string) ($payload['ticket']['label'] ?? '') !== '' ? ' #' . EmailTemplate::e((string) $payload['ticket']['label']) : '') . '.</p>';
      // Un solo correo: a quien lo envió a firma, con copia a los funcionarios configurados.
      $this->queueInternalEmail($recipients, $senderEmail, $subject, $content, ['url' => $this->staffUrl((int) $row['id']) . '&format=pdf', 'label' => 'Ver PDF firmado'], [
        'source_module' => ['acta' => 'acta_entrega', 'acta_revision' => 'recibo', 'acta_recibo' => 'recibo'][$doc] ?? 'inventario', 'internal_action' => $event,
        'dedupe_key' => $event . ':' . (int) $row['id'],
        'meta' => ['event' => $event, 'documento' => $doc, 'id' => $recordId, 'id_ticket' => (string) ($payload['ticket']['label'] ?? '')],
      ]);
    } catch (\Throwable $error) {
      error_log('[firma-entrega] avisos de la firma #' . (int) ($row['id'] ?? 0) . ': ' . $error->getMessage());
    }
  }

  /**
   * Un solo correo interno: a $to (si está entre los destinatarios; si no, al primero) con copia a los demás. Antes salía
   * un correo por funcionario y cada uno llevaba copia a todos, así que cada quien lo recibía tantas veces como
   * destinatarios hubiera. $recipients: correo => nombre. $content va después del saludo.
   * @param array<string,string> $recipients @param array{url:string,label:string} $button @param array<string,mixed> $options
   */
  private function queueInternalEmail(array $recipients, string $to, string $subject, string $content, array $button, array $options): int
  {
    if ($recipients === []) return 0;
    $to = isset($recipients[$to]) ? $to : (string) array_key_first($recipients);
    $copies = array_values(array_diff(array_keys($recipients), [$to]));
    $name = trim((string) $recipients[$to]);
    $greeting = $copies === [] ? 'Apreciado(a) ' . ($name !== '' ? $name : 'Usuario') : 'Apreciado equipo';
    $html = EmailTemplate::render($subject, '<p style="margin:0 0 16px;font-weight:600;">' . EmailTemplate::e($greeting) . ':</p>' . $content, ['buttons' => [$button]]);
    return (new EmailQueue($this->db))->enqueue($to, $subject, $html, $options + ['internal_cc' => $copies, 'destination_name' => $name]);
  }

  /**
   * Correo o WhatsApp por la cola compartida, intentando el envío inmediato. Las plantillas de WhatsApp se aprueban en
   * Meta (docs/whatsapp-entrega-*.json) y se activan por variable de entorno.
   * @param array<string,mixed> $m
   */
  private function deliver(string $channel, string $to, array $m): int
  {
    $row = $m['row'];
    $key = 'delivery-signature:' . (int) $row['id'] . ':' . $m['event'] . ':' . $channel . ':' . $m['key'];
    try {
      if ($channel === 'email') {
        $vars = isset($m['button']) ? ['buttons' => [$m['button']]] : [];
        $count = (new EmailQueue($this->db))->enqueue($to, (string) $m['subject'], EmailTemplate::render((string) $m['subject'], (string) $m['html'], $vars), [
          'source_module' => 'delivery-signature', 'dedupe_key' => $key, 'priority' => $m['event'] === 'otp' ? 200 : 100, 'meta' => ['event' => 'entrega_firma_' . $m['event'], 'signature_id' => (int) $row['id']],
        ]);
        $destination = strtolower(trim($to));
      } else {
        $phone = CompletionPolicy::phone($to);
        if ($phone === '') return 0;
        $receipt = (self::DOCS[(string) ($row['doc'] ?? '')]['process'] ?? 'entrega') === 'recibo';
        [$template, $parameters] = match ($m['event']) {
          'otp' => [CompletionDelivery::otpTemplate(), [(string) $m['code']]],
          // {{2}} es el documento sin artículo («Inventario No. 603», «Acta de entrega No. 440»).
          'invitation' => [$receipt ? self::WHATSAPP_RECEIPT_INVITATION_TEMPLATE : self::WHATSAPP_INVITATION_TEMPLATE, [(string) $row['signer_name'], (string) $m['doc_label'], (string) $m['property'], (string) $m['url']]],
          default => [self::WHATSAPP_SIGNED_TEMPLATE, [(string) $row['signer_name'], (string) $m['doc_label'], (string) $m['property'], (string) $m['url']]],
        };
        if ($template === '') return 0;
        $components = [['type' => 'body', 'parameters' => array_map(static fn(string $text): array => ['type' => 'text', 'text' => $text], $parameters)]];
        // Las plantillas de autenticación (código) llevan el código también en el botón de copiar.
        if ($m['event'] === 'otp') $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => (string) $m['code']]]];
        $count = (new SmsQueue($this->db))->enqueue($phone, (string) $row['signer_name'], (string) $m['text'], [
          'source_module' => 'delivery-signature', 'dedupe_key' => $key, 'template_name' => $template,
          'template_language' => trim((string) getenv($m['event'] === 'otp' ? 'SCM_ACTA_WHATSAPP_OTP_LANGUAGE' : 'SCM_ACTA_WHATSAPP_LANGUAGE')) ?: 'es_CO',
          'template_components' => $components, 'priority' => $m['event'] === 'otp' ? 200 : 100, 'max_attempts' => 3, 'event' => 'entrega_firma_' . $m['event'],
        ]) ? 1 : 0;
        $destination = $phone;
      }
      if ($count > 0) {
        if ($this->db->pdo()->inTransaction()) $this->pendingDispatch[] = $key . ':' . $destination;
        else $this->dispatchNow($key . ':' . $destination);
      }
      return $count;
    } catch (\Throwable $error) {
      error_log('[firma-entrega] No se pudo encolar ' . $m['event'] . ' por ' . $channel . ' de la firma #' . (int) $row['id'] . ': ' . $error->getMessage());
      return 0;
    }
  }

  private function verification(): OwnerCreditPromissoryVerification
  {
    return new OwnerCreditPromissoryVerification($this->db, $this->table(), $this->secret, 'delivery-signature');
  }

  /** @param array<string,bool> $queued */
  private function mergeDelivery(int $id, string $event, array $queued): void
  {
    $row = $this->find($id);
    $delivery = json_decode((string) ($row['delivery_json'] ?? ''), true) ?: [];
    $delivery[$event][] = ['at' => time(), 'queued' => $queued];
    $this->db->update($this->table(), ['delivery_json' => self::json($delivery)], ['id' => $id]);
  }

  /** La cola compartida crea sus tablas al iniciarse y no puede hacerlo dentro de una transacción. */
  private function prewarmQueue(): void
  {
    if (!$this->sharedQueue || $this->db->pdo()->inTransaction()) return;
    try {
      (new SharedNotificationsBridge($this->db))->queue();
    } catch (\Throwable $error) {
      error_log('[firma-entrega] No se pudo iniciar la cola compartida: ' . $error->getMessage());
    }
  }

  /** Serializa la operación (envío, código, firma, anulación). $id 0: sin fila que bloquear (envío nuevo). */
  private function locked(int $id, callable $callback): mixed
  {
    $this->ensureSchema();
    $this->prewarmQueue();
    $pdo = $this->db->pdo();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
      if ($id > 0) $this->db->getRow("SELECT `id` FROM `{$this->table()}` WHERE `id` = ? LIMIT 1" . ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''), [$id]);
      $result = $callback();
      if ($own && $pdo->inTransaction()) $pdo->commit();
    } catch (\Throwable $error) {
      if ($own && $pdo->inTransaction()) $pdo->rollBack();
      $this->pendingDispatch = [];
      throw $error;
    }
    if ($own) {
      $pending = $this->pendingDispatch;
      $this->pendingDispatch = [];
      foreach ($pending as $dedupeKey) $this->dispatchNow($dedupeKey);
    }
    return $result;
  }

  private function dispatchNow(string $dedupeKey): void
  {
    if (!$this->sharedQueue) return;
    try {
      (new SharedNotificationsBridge($this->db))->dispatchNow($dedupeKey);
    } catch (\Throwable) {
      // Queda en la cola compartida para reintento.
    }
  }

  private static function e(string $value): string
  {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  private static function json(array $value): string
  {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  }
}
