<?php

declare(strict_types=1);

namespace SCM\Modules\OwnerCredits;

use SCM\Core\Database;
use SCM\Core\Settings;
use SCM\Modules\LeaseContracts\ContractCoOwners;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\FuncionarioOptions;
use SCM\Support\InternalNotificationRecipients;
use SCM\Support\SchemaInspector;
use SCM\Support\SmsQueue;

/**
 * Créditos a propietarios (tabla propia `scm_owner_credits`, independiente de los créditos de garantía de
 * servicios públicos de JetEngine).
 *
 * Flujo: la cotización queda con financiación "Sí" → se crea la solicitud (pendiente) y se avisa al evento interno
 * de su destinación (ver creditEvent). El funcionario abre el liquidador, revisa las políticas (contrato
 * vigente, siniestro, préstamos activos, tope por ingreso neto, usura) y aprueba o rechaza; si aprueba
 * incumpliendo alguna política debe justificarlo. La decisión queda en el historial del crédito, del caso y
 * del contrato y del inmueble y se avisa a los funcionarios de esa misma lista.
 *
 * Etapas del liquidador: Solicitud → Estudio (pendiente) → Firma de documentos → Respuesta. Al aprobar se envía el
 * pagaré y la carta de instrucciones a quien no los tenga firmados; cuando quedan firmados (o si ya lo estaban) se
 * envía la respuesta: carta de aprobación, pagaré firmado y condiciones con el plan de pagos, al propietario y a los funcionarios de
 * la misma lista. Un rechazo es su propia respuesta. Un crédito aprobado se marca después como
 * pagado o se anula.
 */
final class OwnerCreditService
{
  /** Aviso en todo valor que no es una aprobación (cupo, simulación): no genera promesas ni expectativas. */
  /**
   * Meses que puede pedir el propietario al financiar una cotización: siempre hasta 12. Si cumple con el plazo de su
   * contrato lo verifica el funcionario en el liquidador, que decide y le informa la respuesta.
   */
  public const QUOTE_REQUEST_MAX_TERM = 12;

  public const DISCLAIMER = 'Valores de referencia sujetos a las políticas de crédito y a los términos y condiciones de SKC SuCasa Inmobiliaria. No constituyen una aprobación ni un compromiso de desembolso: el crédito queda sujeto a estudio, verificación y aprobación.';

  public const STATUSES = [
    'pendiente' => 'Pendiente',
    'aprobado' => 'Aprobado',
    'rechazado' => 'Rechazado',
    'pagado' => 'Pagado',
    'anulado' => 'Anulado',
  ];
  /**
   * A quién se le hace el crédito. Hoy el flujo solo crea créditos a propietarios (la evaluación usa el canon
   * y la cuota se descuenta del giro); los demás tipos quedan listos en la tabla para cuando tengan su flujo.
   */
  public const BENEFICIARY_TYPES = [
    'propietario' => 'Propietario',
    'arrendatario' => 'Arrendatario',
    'codeudor' => 'Codeudor',
    'externo' => 'Externo',
    'funcionario' => 'Funcionario',
  ];
  /** Tipos que ya tienen flujo; los demás se muestran en la pregunta como "Próximamente". */
  public const AVAILABLE_BENEFICIARY_TYPES = ['propietario'];
  /** En la cotización el crédito sale del contrato del caso: no aplica a funcionarios. */
  public const QUOTE_BENEFICIARY_TYPES = ['propietario', 'arrendatario', 'codeudor', 'externo'];
  public const DEDUCTIONS = [
    'comision' => 'Comisión de administración + IVA',
    'garantia' => 'Garantía inmobiliaria',
    'poliza_servicios' => 'Póliza de servicios públicos',
    'otros' => 'Otros descuentos',
  ];
  /**
   * Listas de funcionarios por destinación, venga de donde venga el crédito: inmueble (servicios y cuotas), reparaciones
   * o libre inversión. Cada una recibe la solicitud, la decisión y la respuesta con los documentos.
   */
  public const EVENT_REQUESTED = 'credito_propietario_solicitado';
  public const EVENT_REPAIR_REQUESTED = 'credito_propietario_cotizacion';
  public const EVENT_FREE_REQUESTED = 'credito_propietario_libre_inversion';
  /** Documentos finales del crédito aprobado (carta, pagarés firmados y plan de pagos), para los tres tipos de crédito. */
  public const EVENT_DOCUMENTS = 'credito_propietario_documentos';
  /** Un contrato que respalda un crédito vigente va a terminar (o ya se recibió) y todavía quedan cuotas. */
  public const EVENT_CONTRACT_EXIT = 'credito_propietario_contrato_termina';
  public const STAGES = ['solicitud' => 'Solicitud', 'estudio' => 'Estudio', 'firma' => 'Firma de documentos', 'respuesta' => 'Respuesta'];
  /** Plantillas de WhatsApp de la respuesta, con el PDF en el encabezado: una por documento, o una sola con todos unidos. */
  public const RESPONSE_TEMPLATES = [
    'unificado' => 'scm_credito_documentos_v1',
    OwnerCreditResponseDocuments::LETTER => 'scm_credito_carta_aprobacion_v1',
    'pagare' => 'scm_credito_pagare_firmado_doc_v1',
    OwnerCreditResponseDocuments::PLAN => 'scm_credito_plan_pagos_v1',
  ];
  private const MIN_NOTE = 10;

  private SchemaInspector $schema;

  /** Sin $settings se usa la configuración de la app al momento de necesitarla (la sincronización nunca debe fallar). */
  private ?OwnerCreditPromissoryService $promissory = null;
  /** @var (\Closure(string,string):string)|null HTML y título → bytes del PDF de la respuesta */
  private ?\Closure $responsePdf = null;
  /** @var (\Closure(string,string):array{path:string,url:string})|null bytes y nombre → archivo guardado con enlace firmado */
  private ?\Closure $responseStore = null;
  private ?\Closure $responseMerge = null;

  public function __construct(private Database $db, private ?Settings $settings = null, ?SchemaInspector $schema = null)
  {
    $this->schema = $schema ?: new SchemaInspector($db);
  }

  /** Pagarés de las personas (se firman una vez y sirven para todos sus créditos). Al firmar sigue la respuesta. */
  public function promissory(): OwnerCreditPromissoryService
  {
    if ($this->promissory === null) $this->usePromissory(new OwnerCreditPromissoryService($this->db, (string) (defined('SCM_APP_SECRET') ? SCM_APP_SECRET : ''), (string) (defined('SCM_BASE_URL') ? SCM_BASE_URL : '')));
    return $this->promissory;
  }

  public function usePromissory(OwnerCreditPromissoryService $promissory): void
  {
    $promissory->afterSign(fn(array $row): bool => $this->afterPromissorySigned($row));
    $this->promissory = $promissory;
  }

  /** Pruebas: cómo se generan y guardan los PDF de la respuesta (por defecto Chromium y la carpeta de cargas). */
  public function useResponseFiles(\Closure $pdf, \Closure $store, ?\Closure $merge = null): void
  {
    $this->responsePdf = $pdf;
    $this->responseStore = $store;
    $this->responseMerge = $merge;
  }

  /**
   * Dueños del contrato principal con el estado de su pagaré, y quiénes deben firmarlo para este crédito. Personal
   * (libre inversión): solo el beneficiario. Crédito del inmueble: todos los copropietarios, y cada uno necesita
   * documento y contacto (`contact_missing`) para recibirlo. En ambos no se puede cambiar quién firma. Los créditos
   * decididos antes del % siguen con la regla anterior (el beneficiario o los que eligió el analista).
   * @return array{owners:list<array<string,mixed>>,required:list<string>,missing:list<string>,mode:string,locked:bool,contact_missing:list<string>}
   */
  public function promissoryState(array $credit): array
  {
    $owners = self::withSignContacts($credit, array_map(function (array $owner) use ($credit): array {
      if (trim((string) $owner['document']) === '') $owner['document'] = $this->ownerDocument($owner, $this->contractById((int) $credit['contract_id']) ?? []);
      return $owner;
    }, $this->contractOwners((int) $credit['contract_id'])));
    $keys = array_column($owners, 'key');
    $mode = self::mode($credit);
    $contactMissing = [];
    if ($mode === 'reparaciones') {
      $repairOwners = $this->repairOwners($credit, $owners);
      $required = array_values(array_intersect($keys, array_column($repairOwners, 'key'))) ?: $keys;
      foreach ($repairOwners as $owner) {
        if (trim((string) $owner['document']) === '' || (trim((string) $owner['email']) === '' && trim((string) $owner['phone']) === '')) $contactMissing[] = (string) $owner['name'];
      }
    } else {
      $stored = $mode === 'historico' ? json_decode((string) ($credit['promissory_signers'] ?? ''), true) : null;
      $required = is_array($stored) ? array_values(array_intersect($keys, array_map('strval', $stored))) : [];
      if ($required === []) {
        $beneficiary = array_values(array_filter($this->ownerChoices($credit), static fn(array $row): bool => !empty($row['current'])));
        $required = [$beneficiary[0]['key'] ?? ($keys[0] ?? '')];
      }
    }
    $status = $this->promissory()->statusFor($owners);
    foreach ($status as &$row) $row['required'] = in_array($row['key'], $required, true);
    unset($row);
    $missing = array_values(array_map(static fn(array $row): string => (string) $row['name'], array_filter($status, static fn(array $row): bool => $row['required'] && $row['status'] !== 'firmado')));
    return ['owners' => $status, 'required' => array_values(array_filter($required)), 'missing' => $missing, 'mode' => $mode, 'locked' => self::signersLocked($credit), 'contact_missing' => $contactMissing];
  }

  /**
   * Copropietarios de un crédito del inmueble: decidido, los que quedaron congelados (por clave) con sus datos de
   * hoy; pendiente, los del contrato. @param list<array<string,mixed>>|null $owners contractOwners() ya leídos
   * @return list<array<string,mixed>>
   */
  private function repairOwners(array $credit, ?array $owners = null): array
  {
    $owners ??= self::withSignContacts($credit, array_map(function (array $owner) use ($credit): array {
      if (trim((string) $owner['document']) === '') $owner['document'] = $this->ownerDocument($owner, $this->contractById((int) $credit['contract_id']) ?? []);
      return $owner;
    }, $this->contractOwners((int) $credit['contract_id'])));
    $stored = json_decode((string) ($credit['evaluation_json'] ?? ''), true);
    $frozen = !in_array((string) $credit['status'], ['pendiente', 'simulacion'], true) && is_array($stored) ? array_column((array) ($stored['share']['owners'] ?? []), 'key') : [];
    $kept = $frozen !== [] ? array_values(array_filter($owners, static fn(array $owner): bool => in_array($owner['key'], $frozen, true))) : [];
    return $kept !== [] ? $kept : $owners;
  }

  /**
   * A quién se avisa del crédito (solicitud, rechazo y respuesta): el beneficiario y, en reparaciones, cada copropietario.
   * El beneficiario va primero con el contacto guardado en el crédito.
   * @return list<array{key:string,name:string,document:string,email:string,phone:string}>
   */
  private function creditRecipients(array $credit): array
  {
    $beneficiary = ['key' => '', 'name' => (string) $credit['owner_name'], 'document' => (string) ($credit['owner_document'] ?? ''), 'email' => (string) $credit['owner_email'], 'phone' => (string) $credit['owner_phone']];
    if (self::mode($credit) !== 'reparaciones') return [$beneficiary];
    $out = [$beneficiary];
    foreach ($this->repairOwners($credit) as $owner) {
      $same = ContractCoOwners::sameDocument((string) $owner['document'], $beneficiary['document']) || ((string) $owner['owner_id'] !== '' && (string) $owner['owner_id'] === (string) $credit['owner_id']);
      if ($same) {
        $out[0]['key'] = (string) $owner['key'];
        continue;
      }
      $out[] = array_intersect_key($owner, array_flip(['key', 'name', 'document', 'email', 'phone']));
    }
    return $out;
  }

  /**
   * Quita el correo o el celular que ya recibe alguien anterior de la lista (dos copropietarios con el mismo contacto
   * reciben un solo aviso). @param list<array<string,string>> $recipients @return list<array<string,string>>
   */
  private function uniqueContacts(array $recipients): array
  {
    $emails = [];
    $phones = [];
    foreach ($recipients as $index => $recipient) {
      $email = strtolower(trim((string) $recipient['email']));
      $phone = preg_replace('/\D+/', '', (string) $recipient['phone']) ?? '';
      if ($email !== '' && isset($emails[$email])) $recipients[$index]['email'] = '';
      if ($phone !== '' && isset($phones[$phone])) $recipients[$index]['phone'] = '';
      $emails[$email] = true;
      $phones[$phone] = true;
    }
    return array_values($recipients);
  }

  /** Quién firma lo fija la destinación (libre inversión: el beneficiario; del inmueble: todos); solo los históricos se eligen. */
  public static function signersLocked(array $credit): bool
  {
    return self::mode($credit) !== 'historico';
  }

  /** El analista elige quiénes firman el pagaré de este crédito (uno o todos los propietarios del contrato). @param list<string> $keys */
  public function setPromissorySigners(int $id, array $keys, array $actor): array
  {
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if (self::signersLocked($credit)) throw new \DomainException(self::mode($credit) === 'reparaciones'
      ? 'En los créditos del inmueble (servicios públicos, cuotas de administración, reparaciones) firman todos los copropietarios: no se puede cambiar quién firma.'
      : 'En libre inversión firma solo el beneficiario del crédito: no se puede cambiar quién firma.');
    if (!self::signersEditable($credit)) throw new \DomainException('Solo se puede cambiar quién firma antes de enviar la respuesta del crédito.');
    $owners = $this->contractOwners((int) $credit['contract_id']);
    $keys = array_values(array_intersect(array_column($owners, 'key'), array_map('strval', $keys)));
    if ($keys === []) throw new \DomainException('Elige al menos una persona que firme el pagaré.');
    $this->db->update($this->table(), $this->schema->filterTableData($this->table(), ['promissory_signers' => json_encode($keys, JSON_THROW_ON_ERROR), 'updated_at' => time()]), ['id' => $id]);
    $names = array_values(array_map(static fn(array $owner): string => (string) $owner['name'], array_filter($owners, static fn(array $owner): bool => in_array($owner['key'], $keys, true))));
    $this->event($id, 'pagare_firmantes', $actor, ['nota' => 'Firman el pagaré: ' . implode(', ', $names) . '.']);
    return $this->promissoryState($this->find($id) ?? $credit);
  }

  /**
   * Envía el pagaré y la carta de instrucciones a los firmantes que aún no lo tienen firmado (o lo reenvía).
   * @param list<string> $channels email|whatsapp
   * @return array{sent:list<string>,signed:list<string>,errors:list<string>}
   */
  public function sendPromissory(int $id, array $channels, array $actor, string $onlyKey = ''): array
  {
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if ($credit['status'] !== 'aprobado' || (int) ($credit['response_sent_at'] ?? 0) > 0) throw new \DomainException('El pagaré se envía después de aprobar el crédito y antes de enviar la respuesta.');
    $result = ['sent' => [], 'signed' => [], 'errors' => []];
    $state = $this->promissoryState($credit);
    // Reparaciones: el pagaré se envía a todos a la vez; si a alguno le falta documento o contacto, no se envía.
    if ($state['contact_missing'] !== []) throw new \DomainException('Falta el documento o el contacto (correo o celular) de ' . implode(', ', $state['contact_missing']) . '. Complétalo en el mandato o en la hoja de cierre antes de enviar el pagaré: en los créditos del inmueble firman todos los copropietarios.');
    foreach ($state['owners'] as $owner) {
      if (!$owner['required'] || ($onlyKey !== '' && (string) $owner['key'] !== $onlyKey)) continue;
      if ($owner['status'] === 'firmado') { $result['signed'][] = (string) $owner['name']; continue; }
      try {
        $sent = $this->promissory()->send($owner, $id, $channels, $actor, !empty($this->config()['whatsapp_unified_templates']));
        $result['sent'][] = $owner['name'] . ' (' . implode(', ', array_keys(array_filter($sent['queued']))) . ')';
      } catch (\DomainException $error) {
        $result['errors'][] = $error->getMessage();
      }
    }
    if ($result['sent'] !== []) $this->event($id, 'pagare_enviado', $actor, ['nota' => 'Pagaré y carta de instrucciones enviados a ' . implode('; ', $result['sent']) . '.']);
    if ($result['sent'] === [] && $result['errors'] !== []) throw new \DomainException(implode(' ', $result['errors']));
    return $result;
  }

  /** Quién firma se elige durante el estudio o la firma, hasta que sale la respuesta. */
  public static function signersEditable(array $credit): bool
  {
    return $credit['status'] === 'pendiente' || ($credit['status'] === 'aprobado' && (int) ($credit['response_sent_at'] ?? 0) <= 0);
  }

  /**
   * Etapa del liquidador: pendiente = estudio; aprobado = firma mientras falte un pagaré exigido y luego respuesta
   * hasta enviarla; con la respuesta enviada, rechazado o pagado = completo. Anulado no avanza.
   * @param list<string> $missing firmantes sin pagaré firmado
   */
  public static function stage(array $credit, array $missing, bool $requirePromissory): string
  {
    return match (true) {
      $credit['status'] === 'pendiente' => 'estudio',
      $credit['status'] === 'anulado' => 'anulado',
      $credit['status'] === 'aprobado' && (int) ($credit['response_sent_at'] ?? 0) <= 0 => $requirePromissory && $missing !== [] ? 'firma' : 'respuesta',
      default => 'completo',
    };
  }

  /** Anula un pagaré (la persona tendrá que firmar uno nuevo) y lo deja en el historial del crédito con que se envió. */
  public function voidPromissory(int $promissoryId, string $note, array $actor): array
  {
    $row = $this->promissory()->void($promissoryId, $note, $actor);
    if ((int) $row['credit_id'] > 0) $this->event((int) $row['credit_id'], 'pagare_anulado', $actor, ['nota' => 'Pagaré ' . OwnerCreditPromissoryService::number($promissoryId) . ' de ' . $row['owner_name'] . ' anulado: ' . $note]);
    return $row;
  }

  /**
   * Correo y celular con que firma cada persona en este crédito (p. ej. está en otro país y no tiene el contacto del
   * contrato a la mano). Solo vive en el crédito: no cambia el mandato ni la hoja de cierre.
   * @param list<array<string,mixed>> $owners @return list<array<string,mixed>>
   */
  private static function withSignContacts(array $credit, array $owners): array
  {
    $contacts = json_decode((string) ($credit['promissory_contacts'] ?? ''), true);
    if (!is_array($contacts) || $contacts === []) return $owners;
    foreach ($owners as $index => $owner) {
      $contact = $contacts[(string) $owner['key']] ?? null;
      if (!is_array($contact)) continue;
      $owners[$index]['email'] = (string) ($contact['email'] ?? '');
      $owners[$index]['phone'] = (string) ($contact['phone'] ?? '');
      $owners[$index]['contact_changed'] = true;
    }
    return $owners;
  }

  /**
   * Cambia el correo y el celular a los que se envía el enlace para firmar el pagaré de una persona y, si el crédito ya
   * está aprobado, se lo reenvía solo a ella. Si es el beneficiario, los avisos y la respuesta del crédito también van ahí.
   * El celular de otro país se escribe con su indicativo (+1 305…); sin "+" se toma como celular de Colombia.
   * @param list<string> $channels email|whatsapp
   * @return array{sent:list<string>,signed:list<string>,errors:list<string>,resent:bool}
   */
  public function setPromissoryContact(int $id, string $key, string $email, string $phone, array $channels, array $actor): array
  {
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if (!self::signersEditable($credit)) throw new \DomainException('El contacto para firmar se cambia antes de enviar la respuesta del crédito.');
    $owner = null;
    foreach ($this->promissoryState($credit)['owners'] as $row) if ((string) $row['key'] === $key) $owner = $row;
    if ($owner === null) throw new \DomainException('Esa persona no es propietaria del contrato principal.');
    if ($owner['status'] === 'firmado') throw new \DomainException((string) $owner['name'] . ' ya firmó el pagaré: no hace falta cambiar su contacto.');
    $email = strtolower(trim($email));
    $phoneInput = trim($phone);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \DomainException('El correo no es válido.');
    $phone = $phoneInput === '' ? '' : \SCM\Modules\TicketCompletion\CompletionPolicy::phone($phoneInput);
    if ($phoneInput !== '' && $phone === '') throw new \DomainException('El celular no es válido. Si es de otro país, escríbelo con el indicativo, por ejemplo +1 305 555 1234.');
    if ($email === '' && $phone === '') throw new \DomainException('Escribe el correo, el celular o ambos.');
    $contacts = json_decode((string) ($credit['promissory_contacts'] ?? ''), true);
    $contacts = is_array($contacts) ? $contacts : [];
    $contacts[$key] = ['email' => mb_substr($email, 0, 190), 'phone' => $phone, 'at' => time(), 'by' => (string) ($actor['name'] ?? '')];
    $data = ['promissory_contacts' => json_encode($contacts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => time()];
    // Si es el beneficiario, la respuesta y los demás avisos del crédito también le llegan al contacto nuevo.
    if (ContractCoOwners::sameDocument((string) $owner['document'], (string) ($credit['owner_document'] ?? '')) || ((string) $owner['owner_id'] !== '' && (string) $owner['owner_id'] === (string) $credit['owner_id'])) {
      $data += ['owner_email' => mb_substr($email, 0, 190), 'owner_phone' => mb_substr($phone, 0, 40)];
    }
    $this->db->update($this->table(), $this->schema->filterTableData($this->table(), $data), ['id' => $id]);
    $describe = static fn(string $mail, string $cel): string => implode(' · ', array_filter([$mail, $cel])) ?: 'sin contacto';
    $this->event($id, 'pagare_contacto', $actor, ['nota' => 'Contacto para firmar de ' . $owner['name'] . ': ' . $describe((string) $owner['email'], (string) $owner['phone']) . ' → ' . $describe($email, $phone) . '.']);
    $result = ['sent' => [], 'signed' => [], 'errors' => [], 'resent' => false];
    if ($credit['status'] === 'aprobado' && $owner['required']) {
      $result = $this->sendPromissory($id, $channels, $actor, $key) + ['resent' => true];
    }
    return $result;
  }

  /** Tipos de cuenta para el giro del crédito. */
  public const ACCOUNT_TYPES = ['ahorros' => 'Ahorros', 'corriente' => 'Corriente', 'deposito' => 'Depósito electrónico (Nequi, Daviplata…)'];

  /**
   * Cuenta a la que se gira el crédito, como la registró el analista: banco, tipo, número, titular y su documento.
   * @return array{bank:string,type:string,number:string,holder:string,holder_document:string}|null
   */
  public static function disbursementAccount(array $credit): ?array
  {
    $account = json_decode((string) ($credit['disbursement_json'] ?? ''), true);
    if (!is_array($account) || trim((string) ($account['number'] ?? '')) === '') return null;
    return ['bank' => (string) ($account['bank'] ?? ''), 'type' => (string) ($account['type'] ?? ''), 'number' => (string) $account['number'], 'holder' => (string) ($account['holder'] ?? ''), 'holder_document' => (string) ($account['holder_document'] ?? '')];
  }

  /** "Ahorros No. 123 de Bancolombia, a nombre de Ana Pérez (C.C. 123)". */
  public static function disbursementLabel(array $account): string
  {
    $type = $account['type'] === 'deposito' ? 'depósito electrónico' : mb_strtolower(self::ACCOUNT_TYPES[$account['type']] ?? '');
    return trim('Cuenta ' . ($type !== '' ? $type . ' ' : '') . 'No. ' . $account['number'] . ' de ' . $account['bank'] . ', a nombre de ' . $account['holder'] . ($account['holder_document'] !== '' ? ' (identificación ' . $account['holder_document'] . ')' : ''));
  }

  /**
   * Cuenta escrita en el formulario (campos disb_*). Todo vacío = sin cuenta; si se escribe algo, debe estar completa.
   * @param array<string,mixed> $input @return array<string,string>|null
   */
  public static function disbursementFromInput(array $input): ?array
  {
    $clean = static fn(string $key): string => trim(preg_replace('/\s+/u', ' ', (string) ($input['disb_' . $key] ?? '')) ?? '');
    $account = ['bank' => $clean('bank'), 'type' => $clean('type'), 'number' => preg_replace('/[\s.]+/', '', $clean('number')) ?? '', 'holder' => $clean('holder'), 'holder_document' => preg_replace('/[\s.,]+/', '', $clean('holder_document')) ?? ''];
    // El titular viene sugerido con el beneficiario: sin banco ni número no hay cuenta.
    if ($account['bank'] === '' && $account['number'] === '') return null;
    if ($account['bank'] === '') throw new \DomainException('Escribe el banco de la cuenta para el giro.');
    if (!isset(self::ACCOUNT_TYPES[$account['type']])) throw new \DomainException('Elige el tipo de cuenta para el giro.');
    if (preg_match('/^[0-9-]{4,30}$/D', $account['number']) !== 1) throw new \DomainException('El número de la cuenta para el giro solo lleva dígitos (y guiones), mínimo 4.');
    if ($account['holder'] === '') throw new \DomainException('Escribe a nombre de quién está la cuenta para el giro.');
    if (preg_match('/^[0-9A-Za-z-]{4,20}$/D', $account['holder_document']) !== 1) throw new \DomainException('Escribe el documento del titular de la cuenta para el giro.');
    return ['bank' => mb_substr($account['bank'], 0, 120), 'type' => $account['type'], 'number' => $account['number'], 'holder' => mb_substr($account['holder'], 0, 190), 'holder_document' => $account['holder_document']];
  }

  /**
   * Guarda (o quita, con todo vacío) la cuenta a la que se gira el crédito. Se puede corregir hasta enviar la respuesta,
   * porque va en la carta de aprobación y en el plan de pagos.
   * @param array<string,mixed> $input campos disb_*
   */
  public function setDisbursementAccount(int $id, array $input, array $actor): ?array
  {
    $this->ensureSchema();
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if (!self::signersEditable($credit)) throw new \DomainException('La cuenta para el giro se puede cambiar hasta enviar la respuesta del crédito.');
    $account = self::disbursementFromInput($input);
    $before = self::disbursementAccount($credit);
    if ($account === $before) return $account;
    $this->db->update($this->table(), $this->schema->filterTableData($this->table(), ['disbursement_json' => $account === null ? null : json_encode($account + ['at' => time(), 'by' => (string) ($actor['name'] ?? '')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => time()]), ['id' => $id]);
    $this->event($id, 'cuenta_giro', $actor, ['nota' => $account === null ? 'Se quitó la cuenta para el giro.' : 'Giro a: ' . self::disbursementLabel($account) . '.']);
    return $account;
  }

  /** Cuenta en pantalla si está completa; si no, la guardada. Nunca falla: el recálculo no depende de ella. */
  private function screenAccount(array $credit, array $input): ?array
  {
    if (!array_key_exists('disb_bank', $input)) return self::disbursementAccount($credit);
    try {
      return self::disbursementFromInput($input);
    } catch (\DomainException) {
      return self::disbursementAccount($credit);
    }
  }

  /** @return array<string,mixed> */
  private function config(): array
  {
    return OwnerCreditSettings::read($this->settings ?? \SCM\Core\App::settings());
  }

  public function table(): string { return $this->db->table('scm_owner_credits'); }
  private function eventsTable(): string { return $this->db->table('scm_owner_credit_events'); }
  private function sourcesTable(): string { return $this->db->table('scm_owner_credit_sources'); }

  /** Tablas ya verificadas en esta petición (las tarjetas de cotización consultan el estado una por una). */
  private static array $schemaReady = [];

  public function ensureSchema(): void
  {
    if (isset(self::$schemaReady[$this->table()])) return;
    self::$schemaReady[$this->table()] = true;
    // Solo se crea lo que falta: en MySQL un CREATE TABLE (aunque la tabla exista) cierra la transacción abierta, y
    // esto se puede llamar con una en curso (al decidir o al firmar el pagaré).
    if (!$this->schema->tableExists($this->table())) $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table()}` (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      quote_id BIGINT UNSIGNED NULL, ticket_id VARCHAR(40) NOT NULL DEFAULT '',
      contract_id BIGINT UNSIGNED NOT NULL DEFAULT 0, contract_code VARCHAR(60) NOT NULL DEFAULT '',
      property VARCHAR(60) NOT NULL DEFAULT '', address VARCHAR(255) NOT NULL DEFAULT '',
      owner_id VARCHAR(60) NOT NULL DEFAULT '', owner_name VARCHAR(190) NOT NULL DEFAULT '',
      owner_email VARCHAR(190) NOT NULL DEFAULT '', owner_phone VARCHAR(40) NOT NULL DEFAULT '', owner_document VARCHAR(40) NOT NULL DEFAULT '',
      beneficiary_type VARCHAR(20) NOT NULL DEFAULT 'propietario',
      purpose VARCHAR(120) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'pendiente',
      requested_amount DECIMAL(14,2) NOT NULL DEFAULT 0, requested_term INT NOT NULL DEFAULT 0,
      vacancy VARCHAR(10) NOT NULL DEFAULT 'Baja', gross_income DECIMAL(14,2) NOT NULL DEFAULT 0,
      deductions_json TEXT NULL, net_income DECIMAL(14,2) NOT NULL DEFAULT 0,
      max_amount DECIMAL(14,2) NOT NULL DEFAULT 0, max_months INT NOT NULL DEFAULT 0,
      approved_amount DECIMAL(14,2) NULL, approved_term INT NULL, approved_rate DECIMAL(10,6) NULL,
      monthly_payment DECIMAL(14,2) NULL, total_interest DECIMAL(14,2) NULL, disbursed_at BIGINT NULL, first_payment_ts BIGINT NULL,
      policy_json MEDIUMTEXT NULL, evaluation_json MEDIUMTEXT NULL, policy_override TINYINT NOT NULL DEFAULT 0,
      decision_note TEXT NULL, decided_by_id VARCHAR(40) NOT NULL DEFAULT '', decided_by_name VARCHAR(190) NOT NULL DEFAULT '',
      decided_at BIGINT NULL, closed_at BIGINT NULL,
      created_by_id VARCHAR(40) NOT NULL DEFAULT '', created_by_name VARCHAR(190) NOT NULL DEFAULT '',
      created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
      UNIQUE KEY uniq_quote (quote_id), KEY idx_status (status), KEY idx_owner (owner_id), KEY idx_contract (contract_id), KEY idx_beneficiary_type (beneficiary_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$this->schema->tableExists($this->eventsTable())) $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->eventsTable()}` (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, credit_id BIGINT UNSIGNED NOT NULL,
      action VARCHAR(40) NOT NULL, actor_id VARCHAR(40) NOT NULL DEFAULT '', actor_name VARCHAR(190) NOT NULL DEFAULT '',
      details_json MEDIUMTEXT NOT NULL, created_at BIGINT NOT NULL, KEY idx_credit (credit_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Contratos que respaldan un crédito aprobado: de ellos se descuenta la cuota (el crédito es de la persona).
    if (!$this->schema->tableExists($this->sourcesTable())) $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->sourcesTable()}` (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, credit_id BIGINT UNSIGNED NOT NULL, contract_id BIGINT UNSIGNED NOT NULL,
      contract_code VARCHAR(60) NOT NULL DEFAULT '', property VARCHAR(60) NOT NULL DEFAULT '', net_income DECIMAL(14,2) NOT NULL DEFAULT 0,
      end_ts BIGINT NULL, is_primary TINYINT NOT NULL DEFAULT 0, created_at BIGINT NOT NULL, KEY idx_credit (credit_id), KEY idx_contract (contract_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$this->schema->columnExists($this->table(), 'owner_document')) {
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN owner_document VARCHAR(40) NOT NULL DEFAULT ''");
      // El inspector guarda las columnas en caché: uno nuevo ya ve la columna agregada.
      $this->schema = new SchemaInspector($this->db);
    }
    if (!$this->schema->columnExists($this->table(), 'disbursed_at')) {
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN disbursed_at BIGINT NULL");
      $this->schema = new SchemaInspector($this->db);
    }
    // Quién debe tener el pagaré firmado para aprobar este crédito (claves de dueños del contrato principal).
    if (!$this->schema->columnExists($this->table(), 'promissory_signers')) {
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN promissory_signers TEXT NULL");
      $this->schema = new SchemaInspector($this->db);
    }
    // Los créditos existentes quedan como "propietario" por el valor por defecto.
    if (!$this->schema->columnExists($this->table(), 'beneficiary_type')) {
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN beneficiary_type VARCHAR(20) NOT NULL DEFAULT 'propietario'");
      $this->db->pdo()->exec("CREATE INDEX idx_beneficiary_type ON `{$this->table()}` (beneficiary_type)");
      $this->schema = new SchemaInspector($this->db);
    }
    // Ingreso a contabilidad: lo marca el funcionario después de registrar el crédito (el panel no contabiliza).
    if (!$this->schema->columnExists($this->table(), 'accounting_at')) {
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN accounting_at BIGINT NULL");
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN accounting_by VARCHAR(190) NOT NULL DEFAULT ''");
      $this->schema = new SchemaInspector($this->db);
    }
    // Respuesta al propietario (carta, pagaré firmado y plan de pagos): cuándo se envió y a quién.
    if (!$this->schema->columnExists($this->table(), 'response_sent_at')) {
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN response_sent_at BIGINT NULL");
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN response_json MEDIUMTEXT NULL");
      $this->schema = new SchemaInspector($this->db);
    }
    // Cuenta a la que se gira el crédito (banco, tipo, número, titular), registrada por el analista.
    if (!$this->schema->columnExists($this->table(), 'disbursement_json')) {
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN disbursement_json TEXT NULL");
      $this->schema = new SchemaInspector($this->db);
    }
    // Correo y celular con que firma cada persona el pagaré de este crédito, cuando no son los del contrato.
    if (!$this->schema->columnExists($this->table(), 'promissory_contacts')) {
      $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN promissory_contacts TEXT NULL");
      $this->schema = new SchemaInspector($this->db);
    }
  }

  /**
   * Llamado cada vez que cambia la financiación de una cotización. "Sí" crea (o reabre si estaba anulada)
   * la solicitud y avisa; "No" anula la solicitud pendiente. Nunca lanza: la respuesta de la cotización manda.
   * $term son los meses elegidos al responder (validados antes con assertQuoteTerm); 0 = el máximo del propietario.
   * @param array{employee_id?:string,name?:string} $actor
   */
  public function syncFromQuote(int $quoteId, string $financing, array $actor, int $term = 0): void
  {
    try {
      $this->ensureSchema();
      $financing = strtolower(trim($financing));
      $credit = $this->byQuote($quoteId);
      if ($financing === 'si') {
        if ($credit === null) {
          $id = $this->createFromQuote($quoteId, $actor, $term);
          if ($id > 0) $this->notifyRequested($id, $actor);
        } elseif ($credit['status'] === 'anulado') {
          $total = $this->quoteTotal($quoteId);
          $this->setStatus((int) $credit['id'], 'pendiente', $this->schema->filterTableData($this->table(), self::REOPEN_RESET) + ($term > 0 ? ['requested_term' => $term] : []) + ($total > 0 ? ['requested_amount' => $total] : []));
          $this->event((int) $credit['id'], 'reabierto', $actor, ['motivo' => 'La cotización volvió a quedar con financiación Sí.']);
          $this->recordRequestHistory((int) $credit['id'], $actor, true);
          $this->notifyRequested((int) $credit['id'], $actor);
        } elseif ($credit['status'] === 'pendiente') {
          // Se cambió el plazo o el total de la cotización con la financiación ya en Sí: se actualiza lo solicitado.
          if ($term > 0 && $term !== (int) $credit['requested_term']) {
            $this->setStatus((int) $credit['id'], 'pendiente', ['requested_term' => $term]);
            $this->event((int) $credit['id'], 'plazo', $actor, ['antes' => (int) $credit['requested_term'], 'despues' => $term, 'nota' => 'Plazo solicitado: ' . (int) $credit['requested_term'] . ' → ' . $term . ' meses.']);
          }
          $total = $this->quoteTotal($quoteId);
          if ($total > 0 && abs($total - (float) $credit['requested_amount']) >= 1) {
            $this->setStatus((int) $credit['id'], 'pendiente', ['requested_amount' => $total]);
            $this->event((int) $credit['id'], 'valor', $actor, ['nota' => 'Valor solicitado: ' . self::formatMoney((float) $credit['requested_amount']) . ' → ' . self::formatMoney($total) . ' (total de la cotización #' . $quoteId . ').']);
          }
        }
      } elseif ($financing === 'no' && $credit !== null && $credit['status'] === 'pendiente') {
        $this->setStatus((int) $credit['id'], 'anulado', ['closed_at' => time()]);
        $this->event((int) $credit['id'], 'anulado', $actor, ['motivo' => 'La cotización quedó sin financiación.']);
        $this->recordHistories($credit, 'Crédito anulado', 'Crédito #' . $credit['id'] . ' anulado: la cotización #' . (int) $credit['quote_id'] . ' quedó sin financiación.', $actor);
      }
    } catch (\Throwable $error) {
      error_log('[owner-credit-sync] ' . $error->getMessage());
    }
  }

  /**
   * Al reabrir una solicitud anulada se borra lo de la decisión anterior (queda en su historial). Si no, el crédito
   * seguía con la respuesta «enviada» y, al aprobarlo de nuevo, no salían el pagaré ni los documentos.
   */
  private const REOPEN_RESET = [
    'closed_at' => null, 'decided_at' => null, 'decided_by_id' => '', 'decided_by_name' => '', 'decision_note' => null, 'policy_override' => 0,
    'policy_json' => null, 'evaluation_json' => null, 'approved_amount' => null, 'approved_term' => null, 'approved_rate' => null,
    'monthly_payment' => null, 'total_interest' => null, 'disbursed_at' => null, 'first_payment_ts' => null,
    'response_sent_at' => null, 'response_json' => null, 'accounting_at' => null, 'accounting_by' => '',
  ];

  private function quoteTotal(int $quoteId): float
  {
    return round(self::money($this->db->getVar("SELECT `total` FROM `{$this->db->table('jet_cct_cotizacion_mantenimiento')}` WHERE `_ID` = ? LIMIT 1", [$quoteId]) ?? ''), 2);
  }

  /**
   * Plazo máximo para financiar una cotización (crédito del inmueble): cuotas antes del fin del contrato más largo
   * del propietario (el del inmueble incluido) − margen, sin pasar del tope de Configuración; sin cuotas, ese tope.
   */
  public function quoteTermLimit(int $quoteId): int
  {
    $quote = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_cotizacion_mantenimiento')}` WHERE `_ID` = ? LIMIT 1", [$quoteId]);
    $contract = is_array($quote) ? ($this->contractById((int) ($quote['id_contrato'] ?? 0)) ?? $this->contractByRef((string) ($quote['contrato'] ?? ''))) : null;
    if ($contract !== null) return $this->requestTermLimit($this->repairTerm($contract, $this->ownerDocument($this->contractOwners((int) $contract['_ID'])[0] ?? null, $contract)));
    return OwnerCreditCalculator::fallbackTerm($this->config());
  }

  /**
   * Cuotas estimadas para financiar una cotización, para que el propietario decida antes de pedir el crédito: el plan de
   * cada plazo que puede pedir (1 a 12 meses) sobre el total de la cotización, a la tasa de referencia (sin pasar la
   * usura). No registra nada: el analista define las condiciones finales.
   * @return array{amount:float,rate:float,effective_annual:float,max_term:int,plans:array<int,array<string,mixed>>}
   */
  public function quoteFinancingPreview(int $quoteId): array
  {
    $quote = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_cotizacion_mantenimiento')}` WHERE `_ID` = ? LIMIT 1", [$quoteId]);
    $amount = is_array($quote) ? self::money($quote['total'] ?? '') : 0.0;
    $maxTerm = self::QUOTE_REQUEST_MAX_TERM;
    $rate = OwnerCreditSimulator::rate($this->config());
    $plans = [];
    if ($amount > 0 && $rate > 0) {
      for ($term = 1; $term <= min($maxTerm, OwnerCreditSimulator::MAX_TERM); $term++) $plans[$term] = OwnerCreditSimulator::simulate($amount, $term, $rate);
    }
    return ['amount' => $amount, 'rate' => $rate, 'effective_annual' => OwnerCreditSimulator::effectiveAnnual($rate), 'max_term' => $maxTerm, 'plans' => $plans];
  }

  /** Preaprobado de un crédito del inmueble: su contrato al 100 % más los demás contratos del propietario. @return array<string,mixed> */
  private function repairTerm(array $contract, string $document): array
  {
    try {
      $rows = $document !== '' ? $this->ownerPortfolio($document) : [];
    } catch (\InvalidArgumentException) {
      $rows = [];
    }
    return OwnerCreditCalculator::preapproval(self::withPropertyAtFull($rows, $this->portfolioRow($contract, null)), $this->config());
  }

  /**
   * Contratos del propietario con el del inmueble al 100 % de su ingreso neto (si no aparece por el documento, se
   * agrega); los demás quedan con la participación del propietario.
   * @param list<array<string,mixed>> $rows ownerPortfolio() @param array<string,mixed> $property portfolioRow()
   * @return list<array<string,mixed>>
   */
  private static function withPropertyAtFull(array $rows, array $property): array
  {
    foreach ($rows as $index => $row) {
      if ((int) $row['id'] !== (int) $property['id']) continue;
      $rows[$index]['net_income'] = (float) $row['net_total'];
      return $rows;
    }
    return array_merge([['net_income' => (float) $property['net_total']] + $property], $rows);
  }

  /**
   * Los meses elegidos al responder la cotización con financiación Sí: de 1 a 12. El plazo del contrato no limita la
   * solicitud; el funcionario lo verifica en el liquidador. @throws \DomainException
   */
  public function assertQuoteTerm(int $quoteId, int $term): void
  {
    if ($term <= 0) throw new \DomainException('Indica a cuántos meses se financia la cotización.');
    if ($term > self::QUOTE_REQUEST_MAX_TERM) throw new \DomainException('El plazo máximo para financiar la cotización #' . $quoteId . ' es de ' . self::QUOTE_REQUEST_MAX_TERM . ' meses.');
  }

  /**
   * Lo que el funcionario revisa en el panel antes de registrar la financiación de una cotización: propietario, plazo
   * máximo según su contrato, ingreso neto, cupo preaprobado y cuánto del ingreso se puede usar para la cuota. Es solo
   * informativo (no va a la vista pública). Null si la cotización no tiene contrato.
   * @return array<string,mixed>|null
   */
  public function quoteFinancingEvaluation(int $quoteId): ?array
  {
    $quote = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_cotizacion_mantenimiento')}` WHERE `_ID` = ? LIMIT 1", [$quoteId]);
    if (!is_array($quote)) return null;
    $contract = $this->contractById((int) ($quote['id_contrato'] ?? 0)) ?? $this->contractByRef((string) ($quote['contrato'] ?? ''));
    if ($contract === null) return null;
    $owner = $this->contractOwners((int) $contract['_ID'])[0] ?? null;
    $document = $this->ownerDocument($owner, $contract);
    $preapproval = $this->repairTerm($contract, $document);
    $settings = $this->config();
    $net = max(0.0, (float) $preapproval['net_income']);
    $credit = null;
    try {
      $this->ensureSchema();
      $row = $this->byQuote($quoteId);
      if ($row !== null) $credit = ['id' => (int) $row['id'], 'status' => self::STATUSES[$row['status']] ?? (string) $row['status']];
    } catch (\Throwable $error) {
      error_log('[quote-financing-evaluation] ' . $error->getMessage());
    }
    return [
      'owner' => $owner !== null ? (string) $owner['name'] : (string) ($contract['propietario'] ?? ''),
      'document' => $document,
      'contract' => (string) ($contract['contrato'] ?? ''),
      'property' => (string) ($contract['inmueble'] ?? $contract['id_inmueble'] ?? ''),
      'contracts' => (int) $preapproval['contracts'],
      'max_term' => $this->requestTermLimit($preapproval),
      'term_basis' => (string) $preapproval['term_basis'],
      'net_income' => round($net),
      'income_months' => (int) $preapproval['income_months'],
      'cupo' => round((float) $preapproval['amount']),
      // Lo que puede ir a la cuota cada mes: el % utilizable del ingreso neto, dividido por la cobertura mínima.
      'available' => round($net * (float) $settings['usable_income_factor'] / max(1.0, (float) $settings['min_coverage'])),
      'credit' => $credit,
    ];
  }

  /**
   * Reinicio de cotización para pruebas: el crédito ligado queda anulado y se suelta de la cotización, así la próxima
   * respuesta con financiación crea uno nuevo (con sus avisos). Un crédito pagado no se toca. @throws \DomainException
   */
  public function detachFromQuoteForReset(int $quoteId, array $actor): int
  {
    $this->ensureSchema();
    $credit = $this->byQuote($quoteId);
    if ($credit === null) return 0;
    if ($credit['status'] === 'pagado') throw new \DomainException('La cotización #' . $quoteId . ' tiene el crédito #' . $credit['id'] . ' pagado; no se puede reiniciar.');
    $this->setStatus((int) $credit['id'], 'anulado', ['quote_id' => null, 'closed_at' => (int) ($credit['closed_at'] ?? 0) ?: time()]);
    $this->event((int) $credit['id'], 'anulado', $actor, ['motivo' => 'Se reinició la cotización #' . $quoteId . ' para pruebas.', 'cotizacion' => $quoteId]);
    return (int) $credit['id'];
  }

  /** Abre el crédito de una cotización desde su tarjeta; si no existe lo crea sin notificar (cotizaciones previas). */
  public function ensureForQuote(int $quoteId, array $actor): int
  {
    $this->ensureSchema();
    $credit = $this->byQuote($quoteId);
    if ($credit !== null) return (int) $credit['id'];
    $id = $this->createFromQuote($quoteId, $actor);
    if ($id <= 0) throw new \DomainException('La cotización no existe o no tiene contrato vinculado.');
    return $id;
  }

  /** Crédito sin cotización, a partir del número de contrato. */
  public function createManual(int $contractId, float $amount, int $term, string $purpose, array $actor, string $contractEnd = '', string $ownerKey = '', string $beneficiaryType = 'propietario'): int
  {
    $this->ensureSchema();
    if (!isset(self::BENEFICIARY_TYPES[$beneficiaryType])) throw new \DomainException('Indica para quién es el crédito.');
    if (!in_array($beneficiaryType, self::AVAILABLE_BENEFICIARY_TYPES, true)) throw new \DomainException('Los créditos a ' . strtolower(self::BENEFICIARY_TYPES[$beneficiaryType]) . ' todavía no están disponibles.');
    $contract = $this->contractById($contractId);
    if ($contract === null) throw new \DomainException('Selecciona un contrato de la búsqueda.');
    $owners = $this->contractOwners($contractId);
    $owner = null;
    foreach ($owners as $candidate) if ($candidate['key'] === $ownerKey) $owner = $candidate;
    if ($owner === null) {
      if (count($owners) > 1) throw new \DomainException('Selecciona a quién se le hace el crédito.');
      $owner = $owners[0] ?? null;
    }
    if ($amount <= 0) throw new \DomainException('Indica el valor solicitado.');
    $storedEnd = self::timestamp($contract['fin_contrato'] ?? '');
    $endTs = self::dateInput($contractEnd) ?: $storedEnd;
    if ($term <= 0) throw new \DomainException('Indica el plazo solicitado en meses.');
    $this->assertRequestTerm($term, $this->ownerDocument($owner, $contract), self::isRepair(['purpose' => $purpose]) ? $contract : null);
    $id = $this->insertCredit($contract, null, '', $amount, $purpose, $actor, $term, $owner, $beneficiaryType);
    // La fecha fin corregida en el formulario se guarda en el contrato (con historial).
    if ($endTs !== $storedEnd) $this->saveContractEnd($this->find($id) ?? [], $endTs, $actor);
    $this->notifyRequested($id, $actor);
    return $id;
  }

  /**
   * Simulación desde "Nueva solicitud", sin registrar la solicitud: el mismo cálculo del liquidador con el contrato
   * elegido y los demás contratos del propietario. Exige valor y plazo.
   * @return array<string,mixed> workspace con estado "simulacion", más preapproval y portfolio
   */
  public function simulation(string $document, int $contractId, float $amount, int $term, string $purpose, string $ownerKey, array $actor): array
  {
    $this->ensureSchema();
    $portfolio = $this->ownerPortfolio($document);
    $row = null;
    foreach ($portfolio as $candidate) if ($candidate['id'] === $contractId) $row = $candidate;
    $contract = $row !== null ? $this->contractById($contractId) : null;
    if ($row === null || $contract === null) throw new \DomainException('Busca al propietario por documento y elige el contrato.');
    $owner = null;
    foreach ($this->contractOwners($contractId) as $candidate) if ($candidate['key'] === ($ownerKey !== '' ? $ownerKey : $row['owner']['key'])) $owner = $candidate;
    if ($owner !== null && $owner['document'] === '') $owner['document'] = (string) $row['owner']['document'];
    // La simulación es la que se revisa con el propietario antes de registrar: sin valor o sin plazo no se genera.
    if ($amount <= 0) throw new \DomainException('Escribe el valor solicitado para simular.');
    if ($term <= 0) throw new \DomainException('Escribe el plazo solicitado en meses para simular.');
    if (!in_array($purpose, OwnerCreditSettings::PURPOSES, true)) $purpose = OwnerCreditSettings::PURPOSES[0];
    // Crédito del inmueble: el contrato elegido al 100 % más los demás contratos del propietario.
    $repair = self::isRepair(['purpose' => $purpose]);
    $preapproval = $repair ? $this->repairPreapproval($portfolio, $row, $document) : OwnerCreditCalculator::preapproval($portfolio, $this->config());
    $this->assertRequestTerm($term, $document, $repair ? $contract : null);
    $credit = ['id' => 0, 'status' => 'simulacion', 'evaluation_json' => null, 'policy_override' => 0, 'decision_note' => '', 'decided_by_name' => '', 'decided_at' => 0]
      + $this->creditRow($contract, null, '', $amount, $purpose, $actor, $term, $owner, 'propietario');
    $credit['status'] = 'simulacion';
    return $this->workspaceFor($credit, ['amount' => $amount, 'term' => $term]) + ['preapproval' => $preapproval, 'portfolio' => $portfolio];
  }

  /** La simulación generada queda en el historial de cada contrato del propietario y de su inmueble. @param array<string,mixed> $work simulation() */
  public function recordSimulation(array $work, array $actor): void
  {
    $credit = $work['credit'];
    $c = $work['conditions'];
    $pre = $work['preapproval'];
    $money = static fn($value): string => '$' . number_format((float) $value, 0, ',', '.');
    $message = 'Simulación de crédito para el propietario ' . $credit['owner_name'] . ((string) $credit['owner_document'] !== '' ? ' (documento ' . $credit['owner_document'] . ')' : '') . ': '
      . $money($c['amount']) . ' a ' . (int) $c['term'] . ' meses, tasa ' . number_format($c['rate'] * 100, 2, ',', '.') . ' % N.M.V, cuota ' . $money($c['payment']) . '. '
      . 'Cupo preaprobado ' . $money($pre['amount']) . ' con ' . $pre['contracts'] . ' contrato(s), hasta ' . $pre['max_term'] . ' cuotas. '
      . 'Cuotas a descontar del contrato #' . $credit['contract_code'] . '. Es una simulación: no se registró solicitud.';
    foreach ($work['portfolio'] as $row) {
      $this->recordHistories(['id' => 0, 'quote_id' => 0, 'ticket_id' => '', 'contract_id' => $row['id'], 'contract_code' => $row['contrato']], 'Simulación de crédito', $message, $actor);
    }
  }

  /**
   * "Nueva solicitud": contratos Entregado o Por entregar donde el documento (cédula o NIT) es de un propietario, con esa persona ya
   * resuelta como beneficiaria. Busca el documento exacto (sin puntos ni espacios) en los propietarios del
   * mandato, en documento_propietario del contrato y en la ficha del propietario.
   * @return list<array{contract:array<string,mixed>,owner:array{key:string,name:string,document:string,email:string,phone:string}}>
   */
  public function contractsByOwnerDocument(string $document): array
  {
    $document = self::document($document);
    if (preg_match('/^[0-9A-Z-]{4,20}$/', $document) !== 1) throw new \InvalidArgumentException('Escribe el documento o NIT del propietario (mínimo 4 caracteres).');
    $clean = static fn(string $column): string => "UPPER(REPLACE(REPLACE({$column}, '.', ''), ' ', '')) = ?";
    $contracts = $this->db->table('jet_cct_contratos_arrendamiento');
    $where = [];
    $args = [];
    if ($this->schema->columnExists($contracts, 'documento_propietario')) {
      $where[] = $clean('`documento_propietario`');
      $args[] = $document;
    }
    $mandates = $this->db->table('jet_cct_contrato_mandato');
    $owners = $this->db->table('jet_cct_propietarios');
    // Fichas de propietario con ese documento: el contrato las tiene como principal (id_propietario) o como
    // copropietario (id_propietario_2..8).
    $profileIds = [];
    foreach ([['id_contrato_mandato', $mandates, ['documento_1', 'documento_2', 'documento_3', 'documento_4', 'documento_5', 'documento_6'], ['_ID']], ['id_propietario', $owners, ['documento', 'documento_juridico'], ['_ID', 'id_propietario']]] as [$link, $source, $documentColumns, $idColumns]) {
      if (!$this->schema->columnExists($contracts, $link) || !$this->schema->tableExists($source)) continue;
      $documentColumns = array_values(array_filter($documentColumns, fn(string $column): bool => $this->schema->columnExists($source, $column)));
      $idColumns = array_values(array_filter($idColumns, fn(string $column): bool => $this->schema->columnExists($source, $column)));
      if ($documentColumns === [] || $idColumns === []) continue;
      $ids = [];
      $rows = $this->db->getResults('SELECT `' . implode('`, `', $idColumns) . "` FROM `{$source}` WHERE " . implode(' OR ', array_map(static fn(string $column): string => $clean("`{$column}`"), $documentColumns)) . ' LIMIT 100', array_fill(0, count($documentColumns), $document));
      foreach ($rows as $row) foreach ($idColumns as $column) if (trim((string) ($row[$column] ?? '')) !== '') $ids[trim((string) $row[$column])] = true;
      if ($ids === []) continue;
      $links = [$link];
      if ($source === $owners) {
        $profileIds = $ids;
        for ($i = 2; $i <= ContractCoOwners::CONTRACT_MAX; $i++) if ($this->schema->columnExists($contracts, 'id_propietario_' . $i)) $links[] = 'id_propietario_' . $i;
      }
      foreach ($links as $column) {
        $where[] = "`{$column}` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
        array_push($args, ...array_map('strval', array_keys($ids)));
      }
    }
    if ($where === []) return [];
    $results = [];
    // Solo contratos vigentes o por iniciar: de los demás no hay canon del cual descontar.
    foreach ($this->db->getResults("SELECT * FROM `{$contracts}` WHERE (" . implode(' OR ', $where) . ") AND LOWER(TRIM(`estado`)) IN ('entregado', 'por entregar') ORDER BY (LOWER(TRIM(`estado`)) = 'entregado') DESC, `_ID` DESC LIMIT 30", $args) as $contract) {
      $candidates = $this->contractOwners((int) $contract['_ID']);
      $owner = null;
      // La persona entre los propietarios: por documento (sin puntos ni dígito de verificación) o por su ficha.
      foreach ($candidates as $candidate) {
        if (self::document($candidate['document']) === $document || ContractCoOwners::sameDocument($candidate['document'], $document) || isset($profileIds[(string) $candidate['owner_id']])) { $owner = $candidate; break; }
      }
      // Por la ficha en id_propietario_N: el copropietario N del contrato.
      if ($owner === null) {
        foreach ($candidates as $candidate) {
          $id = trim((string) ($contract[(int) $candidate['index'] === 1 ? 'id_propietario' : 'id_propietario_' . (int) $candidate['index']] ?? ''));
          if ((int) $candidate['index'] > 1 && $id !== '' && isset($profileIds[$id])) { $owner = $candidate; break; }
        }
      }
      // El documento estaba en el contrato o en la ficha del propietario principal: es el propietario principal.
      $principal = self::document((string) ($contract['documento_propietario'] ?? '')) === $document || isset($profileIds[trim((string) ($contract['id_propietario'] ?? ''))]);
      if ($owner === null && ($principal || count($candidates) === 1)) $owner = $candidates[0] ?? null;
      if ($owner === null) continue;
      if ($owner['document'] === '') $owner['document'] = $document;
      $results[] = ['contract' => $contract, 'owner' => array_intersect_key($owner, array_flip(['key', 'name', 'document', 'email', 'phone', 'owner_id', 'share', 'share_source', 'share_detail']))];
    }
    return $results;
  }

  /**
   * "Nueva solicitud" por nombre: propietarios de contratos Entregado o Por entregar cuyo nombre (o razón social)
   * contiene todas las palabras escritas. Se agrupan por documento; luego se busca por ese documento.
   * @return list<array{name:string,document:string,contracts:int}>
   */
  public function ownersByName(string $name): array
  {
    $words = array_values(array_filter(preg_split('/\s+/u', self::fold($name)) ?: [], static fn(string $word): bool => mb_strlen($word) >= 2));
    if ($words === []) throw new \InvalidArgumentException('Escribe el nombre del propietario (mínimo 3 letras).');
    $contracts = $this->db->table('jet_cct_contratos_arrendamiento');
    $mandates = $this->db->table('jet_cct_contrato_mandato');
    $like = static fn(string $column): string => '(' . implode(' AND ', array_fill(0, count($words), "{$column} LIKE ?")) . ')';
    $likeArgs = array_map(fn(string $word): string => '%' . $this->db->escapeLike($word) . '%', $words);
    $where = [];
    $args = [];
    if ($this->schema->columnExists($contracts, 'propietario')) {
      $where[] = $like('c.`propietario`');
      array_push($args, ...$likeArgs);
    }
    $join = '';
    if ($this->schema->columnExists($contracts, 'id_contrato_mandato') && $this->schema->tableExists($mandates)) {
      $join = " LEFT JOIN `{$mandates}` m ON m.`_ID` = c.`id_contrato_mandato`";
      for ($i = 1; $i <= 6; $i++) {
        // nombre_N es el propietario (en persona jurídica, la razón social); empresa_N es el representante legal.
        if (!$this->schema->columnExists($mandates, 'nombre_' . $i)) continue;
        $where[] = $like('m.`nombre_' . $i . '`');
        array_push($args, ...$likeArgs);
      }
    }
    // Copropietarios registrados solo en el contrato (id_propietario_2..8): por el nombre de su ficha.
    $profiles = $this->db->table('jet_cct_propietarios');
    $coOwnerColumns = array_values(array_filter(array_map(static fn(int $i): string => 'id_propietario_' . $i, range(2, ContractCoOwners::CONTRACT_MAX)), fn(string $column): bool => $this->schema->columnExists($contracts, $column)));
    if ($coOwnerColumns !== [] && $this->schema->tableExists($profiles) && $this->schema->columnExists($profiles, 'nombre')) {
      $ids = array_map('strval', $this->db->getCol("SELECT `_ID` FROM `{$profiles}` WHERE " . $like('`nombre`') . ' LIMIT 50', $likeArgs));
      foreach ($ids === [] ? [] : $coOwnerColumns as $column) {
        $where[] = 'c.`' . $column . '` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        array_push($args, ...$ids);
      }
    }
    if ($where === []) return [];
    $people = [];
    foreach ($this->db->getResults("SELECT c.* FROM `{$contracts}` c{$join} WHERE (" . implode(' OR ', $where) . ") AND LOWER(TRIM(c.`estado`)) IN ('entregado', 'por entregar') ORDER BY c.`_ID` DESC LIMIT 60", $args) as $contract) {
      foreach ($this->contractOwners((int) $contract['_ID']) as $owner) {
        $folded = self::fold($owner['name']);
        foreach ($words as $word) if (!str_contains($folded, $word)) continue 2;
        $document = self::document($this->ownerDocument($owner, $contract));
        if ($document === '') continue;
        $people[$document] ??= ['name' => $owner['name'], 'document' => $document, 'contracts' => 0];
        $people[$document]['contracts']++;
      }
    }
    return array_slice(array_values($people), 0, 20);
  }

  /** Minúsculas sin tildes, para comparar nombres. */
  private static function fold(string $value): string
  {
    return strtr(mb_strtolower(trim($value)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
  }

  /**
   * Contratos del propietario con su ingreso neto y vigencia, ordenados para preseleccionar: primero el de vigencia
   * más larga (en empate, Entregado). Con ellos se calcula el cupo preaprobado y el plazo máximo. `net_income` es el
   * ingreso atribuible a la persona (neto × su participación); `net_total`, el neto del contrato al 100 %.
   * @return list<array<string,mixed>>
   */
  public function ownerPortfolio(string $document, int $fromTs = 0): array
  {
    $rows = [];
    foreach ($this->contractsByOwnerDocument($document) as $index => ['contract' => $contract, 'owner' => $owner]) {
      $rows[] = $this->portfolioRow($contract, $owner, $fromTs) + ['order' => $index];
    }
    usort($rows, static fn(array $a, array $b): int => [$b['max_months'], $a['order']] <=> [$a['max_months'], $b['order']]);
    return array_map(static function (array $row): array { unset($row['order']); return $row; }, $rows);
  }

  /** Fila de un contrato en ownerPortfolio(), con la participación de $owner (una fila de contractOwners). @return array<string,mixed> */
  private function portfolioRow(array $contract, ?array $owner, int $fromTs = 0): array
  {
    $end = self::timestamp($contract['fin_contrato'] ?? '');
    $income = $this->defaultIncome($contract);
    $deductions = array_sum($income['deductions']);
    $net = max(0.0, $income['gross'] - $deductions);
    $share = min(1.0, max(0.0, (float) ($owner['share'] ?? 1.0)));
    return [
      'id' => (int) ($contract['_ID'] ?? 0), 'contrato' => (string) ($contract['contrato'] ?? ''), 'inmueble' => (string) ($contract['inmueble'] ?? ''),
      'direccion' => (string) ($contract['direccion'] ?? ''), 'estado' => (string) ($contract['estado'] ?? ''), 'arrendatario' => (string) ($contract['arrendatario'] ?? ''),
      'fin' => $end > 0 ? date('d/m/Y', $end) : '', 'end_ts' => $end, 'start_ts' => self::timestamp($contract['inicio_contrato'] ?? ''), 'max_months' => OwnerCreditCalculator::monthsUntil($fromTs ?: time(), $end),
      'canon' => $income['gross'], 'deductions' => $deductions, 'net_total' => $net, 'net_income' => $net * $share,
      'share' => $share, 'share_source' => (string) ($owner['share_source'] ?? 'unico'), 'share_detail' => (string) ($owner['share_detail'] ?? ''),
      'siniestrado' => self::isYes($contract['esta_sinestrado'] ?? ''), 'owner' => $owner,
    ];
  }

  /**
   * "Nueva solicitud": contratos de la persona, su cupo preaprobado personal (con el % de cada contrato, menos lo que
   * debe de sus créditos y su parte de las reparaciones vigentes) y, por contrato, el cupo del inmueble (ese contrato
   * al 100 % más los demás, menos lo que ya los compromete). El formulario muestra uno u otro según la destinación.
   * @return array{contracts:list<array<string,mixed>>,preapproval:array<string,mixed>,checks:list<array<string,mixed>>}
   */
  public function requestPreapproval(string $document): array
  {
    $rows = $this->ownerPortfolio($document);
    $preapproval = OwnerCreditCalculator::preapproval($rows, $this->config());
    $shares = [];
    foreach ($rows as $row) $shares[(int) $row['id']] = (float) $row['share'];
    $preapproval['outstanding'] = $rows === [] ? 0.0 : $this->outstandingByDocument($document, array_map(static fn(array $row): string => (string) ($row['owner']['owner_id'] ?? ''), $rows), $shares);
    $preapproval['available'] = max(0.0, $preapproval['amount'] - $preapproval['outstanding']);
    foreach ($rows as $index => $row) $rows[$index]['repair'] = $this->repairPreapproval($rows, $row, $document);
    return ['contracts' => $rows, 'preapproval' => $preapproval, 'checks' => $this->requestChecks($rows, $preapproval)];
  }

  /**
   * Cupo de un crédito del inmueble del contrato $row: (su ingreso neto al 100 % + el de los demás contratos del
   * propietario) × meses de política, plazo con el contrato más largo, menos el saldo de lo que ya compromete el
   * contrato y de las deudas del propietario. @param list<array<string,mixed>> $portfolio ownerPortfolio()
   * @param array<string,mixed> $row portfolioRow() @return array<string,mixed>
   */
  private function repairPreapproval(array $portfolio, array $row, string $document, int $excludeId = 0): array
  {
    $rows = self::withPropertyAtFull($portfolio, $row);
    $preapproval = OwnerCreditCalculator::preapproval($rows, $this->config());
    $preapproval['repair'] = true;
    $shares = [];
    foreach ($rows as $item) $shares[(int) $item['id']] = (int) $item['id'] === (int) $row['id'] ? 1.0 : (float) $item['share'];
    $ownerIds = array_map(static fn(array $item): string => (string) ($item['owner']['owner_id'] ?? ''), $rows);
    $preapproval['outstanding'] = array_sum(array_map(fn(array $credit): float => $this->balance($credit) * (float) $credit['weight'], $this->repairObligations((int) $row['id'], $document, $ownerIds, $shares, $excludeId)));
    $preapproval['available'] = max(0.0, $preapproval['amount'] - $preapproval['outstanding']);
    return $preapproval;
  }

  /**
   * Demás contratos del propietario del crédito (por su documento), para el tope y el plazo consolidados. Un
   * crédito ya decidido usa los que quedaron guardados en su evaluación.
   * @return list<array<string,mixed>>
   */
  private function otherContracts(array $credit, int $fromTs): array
  {
    if (!in_array($credit['status'], ['pendiente', 'simulacion'], true)) {
      $stored = json_decode((string) ($credit['evaluation_json'] ?? ''), true);
      // Los decididos antes de consolidar contratos no tienen la lista: se evaluaron solo con su contrato.
      return is_array($stored) && isset($stored['other_contracts']) && is_array($stored['other_contracts']) ? $stored['other_contracts'] : [];
    }
    $document = trim((string) ($credit['owner_document'] ?? ''));
    if ($document === '') return [];
    try {
      $rows = $this->ownerPortfolio($document, $fromTs);
    } catch (\InvalidArgumentException) {
      return [];
    }
    $others = [];
    foreach ($rows as $row) {
      if ($row['id'] === (int) $credit['contract_id']) continue;
      $others[] = array_intersect_key($row, array_flip(['id', 'contrato', 'inmueble', 'estado', 'fin', 'end_ts', 'start_ts', 'max_months', 'canon', 'deductions', 'net_income', 'net_total', 'share', 'share_source', 'share_detail', 'siniestrado']));
    }
    return $others;
  }

  private static function document(string $value): string
  {
    return strtoupper(preg_replace('/[\s.]+/', '', trim($value)) ?? '');
  }

  /** @return array<string,mixed>|null */
  public function find(int $id): ?array
  {
    $this->ensureSchema();
    $row = $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `id` = ? LIMIT 1", [$id]);
    return is_array($row) ? $row : null;
  }

  /**
   * Todo lo que necesita el liquidador. $input trae lo que el funcionario está editando (simulación);
   * sin $input se usan los valores guardados o los sugeridos.
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public function workspace(int $id, array $input = []): array
  {
    $this->settleFinished($id);
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if ($credit['status'] === 'pendiente' && trim((string) ($credit['owner_document'] ?? '')) === '') $credit = $this->fillOwnerDocument($credit);
    return $this->workspaceFor($credit, $input);
  }

  /** @param array<string,mixed> $credit fila guardada o simulación sin guardar @param array<string,mixed> $input */
  private function workspaceFor(array $credit, array $input = []): array
  {
    $id = (int) $credit['id'];
    $contract = $this->contractById((int) $credit['contract_id']) ?? [];
    $settings = $this->config();
    $stored = json_decode((string) ($credit['deductions_json'] ?? ''), true);
    $defaults = $this->defaultIncome($contract);
    $deductions = [];
    foreach (array_keys(self::DEDUCTIONS) as $key) {
      $deductions[$key] = array_key_exists('ded_' . $key, $input)
        ? self::money($input['ded_' . $key])
        : (is_array($stored) && array_key_exists($key, $stored) ? (float) $stored[$key] : (float) ($defaults['deductions'][$key] ?? 0));
    }
    $gross = array_key_exists('gross', $input) ? self::money($input['gross']) : ((float) $credit['gross_income'] > 0 ? (float) $credit['gross_income'] : $defaults['gross']);
    $requested = array_key_exists('requested_amount', $input) ? self::money($input['requested_amount']) : (float) $credit['requested_amount'];
    $requestedTerm = array_key_exists('requested_term', $input) ? max(0, (int) $input['requested_term']) : (int) $credit['requested_term'];
    $pending = in_array($credit['status'], ['pendiente', 'simulacion'], true);
    $requestTs = (int) $credit['created_at'];
    $storedEndTs = self::timestamp($contract['fin_contrato'] ?? '');
    $inputEndTs = self::dateInput($input['contract_end'] ?? '');
    // El mismo día guardado con otra hora no es un cambio de fecha.
    $endTs = $inputEndTs > 0 && date('Y-m-d', $inputEndTs) !== date('Y-m-d', $storedEndTs) ? $inputEndTs : $storedEndTs;
    $evaluationTs = in_array($credit['status'], ['pendiente', 'simulacion'], true) ? time() : $requestTs;
    // Personal: la participación del beneficiario en cada contrato. Crédito del inmueble: 100 % del contrato del
    // inmueble. Un crédito decidido conserva lo que quedó congelado al decidir (los anteriores, 100 %).
    $mode = $pending ? (self::isRepair(['purpose' => (string) ($input['purpose'] ?? $credit['purpose'])]) ? 'reparaciones' : 'personal') : self::mode($credit);
    $shareInfo = $this->creditShare($credit, $mode, $pending);
    // Tope y plazo con todos los contratos del propietario, no solo con el que se descuentan las cuotas.
    $others = $this->otherContracts($credit, $evaluationTs);
    $vacancySignal = $this->vacancySignal(array_merge([['id' => (int) $credit['contract_id'], 'contrato' => (string) ($contract['contrato'] ?? $credit['contract_code']), 'end_ts' => $storedEndTs]], $others));
    $vacancy = in_array($input['vacancy'] ?? null, ['Alta', 'Media', 'Baja'], true) ? (string) $input['vacancy'] : ($pending ? $vacancySignal['level'] : ((string) ($credit['vacancy'] ?? '') ?: 'Baja'));

    $decided = in_array($credit['status'], ['aprobado', 'pagado'], true);
    // Calendario acordado: corte 15/16 desde el desembolso y vencimientos el día 30 (fin de febrero).
    $disbursedTs = $decided
      ? ((int) ($credit['disbursed_at'] ?? 0) ?: (int) strtotime(date('Y-m-d', (int) $credit['decided_at'])))
      : (self::dateInput($input['disbursed_at'] ?? '') ?: (int) strtotime('today'));
    $firstPaymentTs = $decided && (int) ($credit['first_payment_ts'] ?? 0) > 0 ? (int) $credit['first_payment_ts'] : OwnerCreditCoverage::firstDueTs($disbursedTs);

    // Créditos vigentes que pesan sobre este crédito, cada uno con su peso: en personal, los de la persona al 100 % y
    // las reparaciones de sus contratos según su participación; en el inmueble, además, lo que ya compromete su contrato.
    $shares = [(int) $credit['contract_id'] => (float) $shareInfo['value']];
    foreach ($others as $row) $shares[(int) $row['id']] = (float) ($row['share'] ?? 1.0);
    $approved = $mode === 'reparaciones'
      ? $this->repairObligations((int) $credit['contract_id'], (string) ($credit['owner_document'] ?? ''), [(string) $credit['owner_id']], $shares, $id)
      : $this->personObligations((string) ($credit['owner_document'] ?? ''), [(string) $credit['owner_id']], $shares, $id, (int) $credit['contract_id']);
    $outstanding = array_sum(array_map(fn(array $row): float => $this->balance($row) * (float) $row['weight'], $approved));
    // Siniestro y créditos vigentes los propone el sistema; el analista los corrige (Sí/No) tras verificar con Cartera.
    $stored = in_array($credit['status'], ['pendiente', 'simulacion'], true) ? [] : (json_decode((string) ($credit['evaluation_json'] ?? ''), true)['analyst'] ?? []);
    // Solo se conserva lo que el analista cambió frente al sistema; lo demás sigue al sistema.
    $overrides = [];
    $choice = static function (string $key, bool $system) use ($input, $stored, &$overrides): bool {
      $value = in_array($input[$key] ?? null, ['si', 'no'], true) ? $input[$key] === 'si'
        : (is_array($stored) && in_array($key, (array) ($stored['overrides'] ?? []), true) ? (bool) ($stored[$key] ?? $system) : $system);
      if ($value !== $system) $overrides[] = $key;
      return $value;
    };
    $hasCredits = $choice('has_credits', $approved !== []);
    $extraObligations = array_key_exists('other_obligations', $input) ? self::money($input['other_obligations']) : (float) ($stored['other_obligations'] ?? 0);

    // Cobertura de pago: ingreso utilizable de cada contrato en cada vencimiento, menos las cuotas de sus otros
    // créditos vigentes (si el analista confirma que los tiene) y las otras obligaciones que indique.
    $margin = OwnerCreditCalculator::termMargin($settings);
    $mainActive = in_array(strtolower(trim((string) ($contract['estado'] ?? ''))), ['entregado', 'por entregar'], true);
    $coverageContracts = array_merge([[
      'id' => (int) $credit['contract_id'], 'contrato' => (string) ($contract['contrato'] ?? $credit['contract_code']), 'inmueble' => (string) $credit['property'],
      // Solo la parte del beneficiario del ingreso del contrato paga su cuota.
      'net_income' => max(0.0, $gross - array_sum($deductions)) * (float) $shareInfo['value'], 'start_ts' => self::timestamp($contract['inicio_contrato'] ?? ''), 'end_ts' => $endTs, 'active' => $mainActive,
    ]], array_map(static fn(array $row): array => [
      'id' => (int) $row['id'], 'contrato' => (string) $row['contrato'], 'inmueble' => (string) ($row['inmueble'] ?? ''), 'net_income' => (float) $row['net_income'],
      'start_ts' => (int) ($row['start_ts'] ?? 0), 'end_ts' => (int) ($row['end_ts'] ?? 0) ?: self::timestamp(str_replace('/', '-', (string) ($row['fin'] ?? ''))), 'active' => true,
    ], $others));
    // Plazo máximo: meses de vigencia del contrato más largo menos el margen (n − 2). La cobertura revisa cada cuota
    // del calendario hasta el fin del contrato (o hasta el plazo pedido, si es mayor).
    $longestEnd = max(0, ...array_map(static fn(array $row): int => (int) $row['end_ts'], $coverageContracts));
    $longestMonths = max(OwnerCreditCalculator::monthsUntil($evaluationTs, $endTs), ...array_map(static fn(array $row): int => (int) $row['max_months'], $others ?: [['max_months' => 0]]));
    $termLimit = OwnerCreditCalculator::capTerm(max(0, $longestMonths - $margin), $settings);
    $dueDates = OwnerCreditCoverage::dueDates($firstPaymentTs, max(1, OwnerCreditCoverage::duesUntil($firstPaymentTs, $longestEnd, 600), $termLimit, $requestedTerm));
    $obligations = array_map(fn(int $date): float => $extraObligations + ($hasCredits ? $this->creditPaymentsDue($approved, $date) : 0.0), $dueDates);
    $slots = OwnerCreditCoverage::availability($dueDates, $coverageContracts, (float) $settings['usable_income_factor'], $obligations);
    $minCoverage = (float) $settings['min_coverage'];

    $evaluation = OwnerCreditCalculator::evaluate([
      'gross' => $gross, 'deductions' => $deductions, 'requested_amount' => $requested, 'requested_term' => $requestedTerm,
      'request_ts' => $evaluationTs, 'contract_end_ts' => $endTs, 'vacancy' => $vacancy,
      'other_net_income' => array_sum(array_map(static fn(array $row): float => (float) $row['net_income'], $others)),
      'longest_months' => $others === [] ? 0 : max(array_map(static fn(array $row): int => (int) $row['max_months'], $others)),
      'coverage' => ['availability' => $slots, 'term_limit' => $termLimit, 'min_coverage' => $minCoverage],
      'share' => (float) $shareInfo['value'],
    ], $settings);
    // Se congela con la decisión (evaluation_json): modo, participación y copropietarios de ese momento.
    $evaluation['share'] = $shareInfo;
    $evaluation['other_contracts'] = $others;
    $evaluation['vacancy_signal'] = $vacancySignal;
    $evaluation['term_basis'] = OwnerCreditCalculator::termBasisText($longestMonths, $margin, $longestEnd, $others !== [], OwnerCreditCalculator::maxTerm($settings));

    $suggested = $evaluation['suggested'];
    $amount = array_key_exists('amount', $input) ? self::money($input['amount']) : ($decided ? (float) $credit['approved_amount'] : (float) $suggested['amount']);
    $term = array_key_exists('term', $input) ? max(0, (int) $input['term']) : ($decided ? (int) $credit['approved_term'] : (int) $suggested['term']);
    // Tasa base (la sugerida o la que escribe el analista) menos el descuento según política que elige el analista
    // (0 a 5 %, sobre la tasa base). Un crédito decidido conserva la base y el descuento con que se aprobó.
    $decidedAnalyst = (array) $stored;
    $discount = array_key_exists('rate_discount', $input) ? self::rateDiscount($input['rate_discount']) : (float) ($decidedAnalyst['rate_discount'] ?? 0);
    $baseRate = array_key_exists('rate', $input) ? self::rate($input['rate']) : ($decided ? (float) ($decidedAnalyst['base_rate'] ?? $credit['approved_rate']) : floor((float) $suggested['rate'] * 1000000 + 0.000001) / 1000000);
    $rate = round($baseRate * (1 - $discount), 6);
    // Plan a centavos: la última cuota se ajusta para dejar el saldo en cero.
    $amortization = OwnerCreditCoverage::plan($amount, $rate, $term);
    $payment = $amortization['payment'];
    $schedule = $amortization['rows'];
    foreach ($schedule as $index => $line) $schedule[$index]['fecha'] = self::installmentTs($firstPaymentTs, $index + 1);
    $evaluation['coverage'] = $this->coverageSummary($amount, $rate, $term, $requestedTerm, $slots, $termLimit, $minCoverage, $settings, $extraObligations, $hasCredits ? $approved : []);
    $sources = $this->discountSources($credit, $contract, $evaluation, $endTs);
    $plan = OwnerCreditCalculator::discountPlan(array_map(fn(array $source): array => $source + ['covers' => $this->coveredInstallments($source, $firstPaymentTs, $term)], $sources), $payment, $term, (int) $credit['contract_id']);
    // Todos los contratos de la persona: las políticas de estado, vigencia y siniestro se revisan sobre todos.
    $all = array_merge([[
      'id' => (int) $credit['contract_id'], 'contrato' => (string) ($contract['contrato'] ?? $credit['contract_code']), 'estado' => (string) ($contract['estado'] ?? ''),
      'siniestrado' => self::isYes($contract['esta_sinestrado'] ?? ''), 'max_months' => (int) $evaluation['contract_months'], 'fin' => $endTs > 0 ? date('d/m/Y', $endTs) : '',
      'share' => (float) $shareInfo['value'], 'share_source' => (string) $shareInfo['source'], 'share_detail' => (string) $shareInfo['detail'],
    ]], $others);
    $siniestrados = array_values(array_map(static fn(array $row): string => '#' . $row['contrato'], array_filter($all, static fn(array $row): bool => !empty($row['siniestrado']))));
    $evaluation['analyst'] = ['siniestro' => $choice('siniestro', $siniestrados !== []), 'siniestrados' => $siniestrados, 'has_credits' => $hasCredits, 'other_obligations' => $extraObligations, 'base_rate' => $baseRate, 'rate_discount' => $discount];
    if ($pending && $evaluation['vacancy'] !== $vacancySignal['level']) $overrides[] = 'vacancy';
    $evaluation['analyst']['overrides'] = $overrides;
    // Cupo preaprobado de la persona con todos sus contratos, menos el saldo de sus créditos aprobados.
    $counted = $evaluation['analyst']['has_credits'] ? $outstanding : 0.0;
    $preapproval = [
      'amount' => (float) $evaluation['max_amount'], 'contracts' => count($all), 'net_income' => (float) $evaluation['total_net_income'],
      'outstanding' => $counted, 'system_outstanding' => $outstanding, 'available' => max(0.0, (float) $evaluation['max_amount'] - $counted), 'max_term' => (int) $evaluation['term_limit'],
      'credits' => array_map(static fn(array $row): int => (int) $row['id'], $approved), 'requested' => $requested,
    ];
    $policies = $this->policies($all, $evaluation, $settings, $amount, $term, $rate, $payment, $plan, $preapproval);
    // El plazo solicitado nunca puede pasar de las cuotas que vencen antes del fin del contrato más largo.
    $termError = $requestedTerm <= 0 ? 'Escribe el plazo solicitado (meses) para evaluar el crédito.' : ($requestedTerm > $evaluation['term_limit'] ? self::termMessage($requestedTerm, $evaluation) : '');
    $promissory = $id > 0 ? $this->promissoryState($credit) : null;

    return [
      'credit' => $credit,
      'contract' => [
        'id' => (int) ($contract['_ID'] ?? 0), 'code' => (string) ($contract['contrato'] ?? $credit['contract_code']),
        'estado' => (string) ($contract['estado'] ?? ''), 'inicio_ts' => self::timestamp($contract['inicio_contrato'] ?? ''),
        'fin_ts' => $endTs, 'fin_saved_ts' => $storedEndTs, 'canon' => self::money($contract['valor_canon'] ?? ''), 'siniestrado' => self::isYes($contract['esta_sinestrado'] ?? ''),
        'aseguradora' => (string) ($contract['aseguradora'] ?? ''),
      ],
      'income_source' => $defaults['source'],
      'income_defaults' => $defaults,
      'term_error' => $termError,
      'usury_stale' => OwnerCreditUsuryRate::staleMessage($settings),
      'settings' => $settings,
      'evaluation' => $evaluation,
      'conditions' => ['amount' => $amount, 'term' => $term, 'rate' => $rate, 'base_rate' => $baseRate, 'rate_discount' => $discount, 'payment' => $payment, 'total_interest' => array_sum(array_column($schedule, 'interes'))],
      'schedule' => $schedule,
      'disbursed_ts' => $disbursedTs,
      // Cuenta del giro: la que está en pantalla (documento del crédito) o la guardada.
      'disbursement' => $this->screenAccount($credit, $input),
      'first_payment_ts' => $firstPaymentTs,
      'last_payment_ts' => $term > 0 ? self::installmentTs($firstPaymentTs, $term) : 0,
      'sources' => $sources,
      'discount_plan' => $plan,
      'preapproval' => $preapproval,
      'owners' => $credit['status'] === 'pendiente' ? $this->ownerChoices($credit) : [],
      'promissory' => $promissory,
      'stage' => self::stage($credit, $promissory['missing'] ?? [], !empty($settings['require_promissory'])),
      'response' => json_decode((string) ($credit['response_json'] ?? ''), true) ?: null,
      'policies' => $policies,
      'policies_ok' => !in_array(false, array_column($policies, 'ok'), true),
      // Decidido: lo que quedó guardado con la decisión; pendiente: se recalcula con lo que está editando.
      'adjustments' => $pending ? $this->adjustments($evaluation, $defaults, $policies, ['amount' => $amount, 'term' => $term, 'rate' => $rate, 'base_rate' => $baseRate, 'rate_discount' => $discount], $storedEndTs, $endTs)
        : array_values((array) (json_decode((string) ($credit['evaluation_json'] ?? ''), true)['adjustments'] ?? [])),
      'other_credits' => $this->ownerCredits($credit),
      'events' => $id > 0 ? $this->events($id) : [],
    ];
  }

  /**
   * Aprueba o rechaza. Los valores se recalculan aquí; lo que llega del navegador solo son entradas.
   * @param array<string,mixed> $input
   * @return array<string,mixed>
   */
  public function decide(int $id, string $decision, array $input, array $actor): array
  {
    if (!in_array($decision, ['aprobado', 'rechazado'], true)) throw new \DomainException('Decisión no válida.');
    $note = trim((string) ($input['note'] ?? ''));
    $purpose = trim((string) ($input['purpose'] ?? ''));
    // Las tablas se revisan antes de abrir la transacción: un cambio de estructura en MySQL la cerraría a mitad de camino
    // (la aprobación quedaba guardada pero no salían el historial, los avisos ni el pagaré).
    $this->ensureSchema();
    $this->promissory()->ensureSchema();
    // Igual con la cola de avisos: se inicia antes, o los avisos y el pagaré que salen al aprobar no se encolan.
    $this->promissory()->prewarmQueue();
    $pdo = $this->db->pdo();
    $pdo->beginTransaction();
    try {
      $locked = $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `id` = ? LIMIT 1 FOR UPDATE", [$id]);
      if (!is_array($locked)) throw new \DomainException('El crédito ya no existe.');
      if ($locked['status'] !== 'pendiente') throw new \DomainException('Este crédito ya fue ' . strtolower(self::STATUSES[$locked['status']] ?? $locked['status']) . '.');
      $work = $this->workspace($id, $input);
      if ($decision === 'aprobado' && $work['term_error'] !== '') throw new \DomainException($work['term_error']);
      // Transparencia: no se aprueba con una usura de otro periodo (rechazar sí se puede).
      if ($decision === 'aprobado' && $work['usury_stale'] !== '') throw new \DomainException($work['usury_stale']);
      // La usura es un tope legal: no se puede aprobar por encima ni con justificación.
      if ($decision === 'aprobado' && $work['conditions']['rate'] > $work['evaluation']['usury_monthly_legal'] + 1e-9) {
        throw new \DomainException('La tasa supera la usura (' . number_format($work['evaluation']['usury_monthly_legal'] * 100, 4, ',', '.') . ' % mensual). Bájala para poder aprobar.');
      }
      // Cobertura: se recalcula con los contratos y parámetros vigentes justo antes del desembolso. Si ningún plazo
      // cubre todas las cuotas con este valor y esta fuente de pago, no se aprueba (ni con justificación).
      $coverage = $work['evaluation']['coverage'] ?? [];
      if ($decision === 'aprobado' && !($coverage['ok'] ?? false) && (int) ($coverage['best_term'] ?? 0) === 0) {
        throw new \DomainException('Ningún plazo tiene cobertura en todas sus cuotas con ' . self::formatMoney((float) $work['conditions']['amount']) . ' y los contratos del propietario'
          . ((float) ($coverage['max_capital'] ?? 0) > 0 ? '. Con ' . (int) $coverage['max_capital_term'] . ' meses el valor máximo es ' . self::formatMoney((float) $coverage['max_capital']) : '') . '. Baja el valor para poder aprobar.');
      }
      if ($work['contract']['fin_ts'] !== $work['contract']['fin_saved_ts']) $this->saveContractEnd($locked, $work['contract']['fin_ts'], $actor);
      $conditions = $work['conditions'];
      $evaluation = $work['evaluation'];
      if ($decision === 'rechazado' && mb_strlen($note) < self::MIN_NOTE) throw new \DomainException('Escribe el motivo del rechazo (mínimo ' . self::MIN_NOTE . ' caracteres).');
      if ($decision === 'aprobado') {
        if ($conditions['amount'] <= 0 || $conditions['term'] <= 0) throw new \DomainException('Indica el valor y el plazo a aprobar.');
        if (!$work['policies_ok'] && mb_strlen($note) < self::MIN_NOTE) throw new \DomainException('La solicitud incumple políticas: escribe la justificación de la aprobación (mínimo ' . self::MIN_NOTE . ' caracteres).');
      }
      // El pagaré ya no se exige para aprobar: se firma después, en la etapa "Firma de documentos".
      $now = time();
      // La cuenta para el giro escrita en la solicitud se guarda con la decisión (si no se guardó antes).
      $account = array_key_exists('disb_bank', $input) ? self::disbursementFromInput($input) : self::disbursementAccount($locked);
      $accountChanged = array_key_exists('disb_bank', $input) && $account !== self::disbursementAccount($locked);
      $data = [
        'status' => $decision,
        'purpose' => $purpose !== '' ? mb_substr($purpose, 0, 120) : (string) $locked['purpose'],
        'requested_amount' => self::money($input['requested_amount'] ?? $locked['requested_amount']),
        'requested_term' => max(0, (int) ($input['requested_term'] ?? $locked['requested_term'])),
        'vacancy' => $evaluation['vacancy'],
        'gross_income' => $evaluation['gross'],
        'deductions_json' => json_encode($evaluation['deductions'], JSON_THROW_ON_ERROR),
        'net_income' => $evaluation['net_income'],
        'max_amount' => $evaluation['max_amount'],
        'max_months' => $evaluation['max_months'],
        'policy_json' => json_encode($work['policies'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'evaluation_json' => json_encode($evaluation + ['settings' => $work['settings'], 'adjustments' => $work['adjustments']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'policy_override' => $decision === 'aprobado' && !$work['policies_ok'] ? 1 : 0,
        'decision_note' => $note,
        'decided_by_id' => (string) ($actor['employee_id'] ?? ''),
        'decided_by_name' => (string) ($actor['name'] ?? ''),
        'decided_at' => $now,
        'updated_at' => $now,
      ];
      if ($accountChanged) $data['disbursement_json'] = $account === null ? null : json_encode($account + ['at' => $now, 'by' => (string) ($actor['name'] ?? '')], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
      if ($decision === 'aprobado') {
        $data += [
          'approved_amount' => round($conditions['amount'], 2), 'approved_term' => $conditions['term'],
          'approved_rate' => round($conditions['rate'], 6), 'monthly_payment' => round($conditions['payment'], 2),
          'total_interest' => round($conditions['total_interest'], 2), 'disbursed_at' => $work['disbursed_ts'], 'first_payment_ts' => $work['first_payment_ts'],
        ];
      }
      $this->db->update($this->table(), $this->schema->filterTableData($this->table(), $data), ['id' => $id]);
      if ($decision === 'aprobado') $this->saveSources($id, (int) $locked['contract_id'], $work['sources']);
      if ($accountChanged) $this->event($id, 'cuenta_giro', $actor, ['nota' => $account === null ? 'Se quitó la cuenta para el giro.' : 'Giro a: ' . self::disbursementLabel($account) . '.']);
      $this->event($id, $decision, $actor, ['nota' => $note, 'condiciones' => $decision === 'aprobado' ? $conditions : null, 'incumple' => array_values(array_map(static fn(array $p): string => $p['label'], array_filter($work['policies'], static fn(array $p): bool => !$p['ok']))), 'ajustes' => array_map(static fn(array $item): string => $item['label'] . ': ' . $item['detail'], $work['adjustments'])]);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }

    $credit = $this->find($id) ?? [];
    $summary = $this->decisionSummary($credit);
    $this->recordHistories($credit, $decision === 'aprobado' ? 'Crédito aprobado' : 'Crédito rechazado', $summary, $actor);
    // Los demás contratos que respaldan el crédito también lo registran (sin repetir el historial del caso).
    if ($decision === 'aprobado') {
      foreach ($this->storedSources($id) as $source) {
        if ((int) $source['contract_id'] === (int) $credit['contract_id']) continue;
        $this->recordHistories(['ticket_id' => '', 'contract_id' => (int) $source['contract_id'], 'contract_code' => (string) $source['contract_code']] + $credit, 'Crédito aprobado', $summary . ' Este contrato respalda el crédito (contrato principal #' . $credit['contract_code'] . ').', $actor);
      }
    }
    $queued = $this->notifyDecision($credit);
    $next = ['promissory' => [], 'response' => null, 'errors' => []];
    if ($decision === 'rechazado') {
      // El rechazo es la respuesta: queda enviada con la decisión.
      $this->markResponse($id, ['at' => time(), 'by' => (string) ($actor['name'] ?? ''), 'decision' => 'rechazado', 'queued' => ['email' => $queued['email'], 'whatsapp' => $queued['whatsapp']], 'documents' => []]);
    } else {
      $next = $this->advanceApproved($id, $actor);
    }
    return ['credit' => $this->find($id) ?? $credit, 'queued' => $queued, 'next' => $next];
  }

  /**
   * Después de aprobar: si falta el pagaré firmado (y la configuración lo exige) se envía a los firmantes; si no falta,
   * se envía de una vez la respuesta con los documentos. Nunca deshace la aprobación: los errores se devuelven.
   * @return array{promissory:list<string>,response:?array<string,mixed>,errors:list<string>}
   */
  private function advanceApproved(int $id, array $actor): array
  {
    $result = ['promissory' => [], 'response' => null, 'errors' => []];
    try {
      $credit = $this->find($id);
      if ($credit === null || $credit['status'] !== 'aprobado') return $result;
      $settings = $this->config();
      $state = $this->promissoryState($credit);
      if (!empty($settings['require_promissory']) && $state['missing'] !== []) {
        // Al aprobar, el pagaré sale de una vez por correo y WhatsApp (a cada firmante, por los canales que tenga).
        $sent = $this->sendPromissory($id, ['email', 'whatsapp'], $actor);
        $result['promissory'] = $sent['sent'];
        $result['errors'] = $sent['errors'];
      } else {
        $result['response'] = $this->sendResponse($id, $actor);
      }
    } catch (\Throwable $error) {
      if (!$error instanceof \DomainException) error_log('[owner-credit-advance] ' . $error->getMessage());
      $result['errors'][] = $error instanceof \DomainException ? $error->getMessage() : 'No se pudo continuar con la firma o la respuesta; hazlo desde el liquidador.';
    }
    return $result;
  }

  /**
   * Respuesta de un crédito aprobado con sus documentos firmados: correo con la carta de aprobación, el pagaré firmado
   * y las condiciones con el plan de pagos adjuntos, y un WhatsApp por documento (la plantilla con encabezado de documento solo lleva un
   * PDF). Los mismos documentos van a los funcionarios de Notificaciones internas › «Documentos del crédito aprobado»
   * (EVENT_DOCUMENTS), sea cual sea el tipo de crédito. Se puede reenviar.
   * @return array{email:int,whatsapp:int,internal:int,internal_whatsapp:int,documents:list<string>}
   */
  public function sendResponse(int $id, array $actor): array
  {
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if ($credit['status'] !== 'aprobado') throw new \DomainException('La respuesta con documentos se envía para créditos aprobados.');
    $settings = $this->config();
    $state = $this->promissoryState($credit);
    if (!empty($settings['require_promissory']) && $state['missing'] !== []) throw new \DomainException('Falta el pagaré firmado de ' . implode(', ', $state['missing']) . '. La respuesta se envía cuando esté firmado.');
    $signer = $this->funcionarioSigner(trim((string) $credit['decided_by_id']), trim((string) $credit['decided_by_name']));
    $now = time();
    $documents = [];
    foreach ([OwnerCreditResponseDocuments::LETTER, 'pagare', OwnerCreditResponseDocuments::PLAN] as $kind) {
      if ($kind !== 'pagare') {
        $documents[] = ['kind' => $kind, 'label' => OwnerCreditResponseDocuments::TITLES[$kind] . ' del crédito #' . $id, 'filename' => OwnerCreditResponseDocuments::FILENAMES[$kind] . '-credito-' . $id . '.pdf', 'bytes' => $this->responsePdfBytes($credit, $kind, $signer, $now)];
        continue;
      }
      // Pagarés firmados de quienes firman este crédito (el pagaré es de la persona y sirve para todos sus créditos).
      foreach ($state['owners'] as $owner) {
        if (!$owner['required'] || $owner['status'] !== 'firmado') continue;
        $row = $this->promissory()->find((int) $owner['promissory_id']);
        $documents[] = ['kind' => 'pagare', 'label' => 'Pagaré ' . $owner['number'] . ' y carta de instrucciones firmados', 'filename' => 'pagare-' . $owner['number'] . '-firmado.pdf', 'bytes' => $this->promissory()->pdf($row), 'promissory' => $row];
      }
    }
    foreach ($documents as $index => $document) $documents[$index] += ($this->responseStore ?? static fn(string $bytes, string $name): array => self::storeResponseFile($bytes, $name))($document['bytes'], $document['filename']);
    // WhatsApp lleva un documento por mensaje: con la plantilla única va todo en un PDF. El correo conserva los archivos
    // por separado y, si no se pueden unir, el WhatsApp también, para que nadie se quede sin sus documentos.
    $unifiedActive = !empty($settings['whatsapp_unified_templates']);
    $unified = $unifiedActive ? $this->unifiedDocument($id, $documents) : null;
    $whatsappDocuments = $unified !== null ? [$unified] : $documents;

    $money = static fn($value): string => OwnerCreditResponseDocuments::money((float) $value);
    $clean = static fn($value, int $limit = 120): string => mb_substr(preg_replace('/\s+/u', ' ', trim((string) $value)) ?: 'Sin dato', 0, $limit);
    $signature = self::signerLine($signer);
    // Variables del cuerpo de cada plantilla para quien recibe (propietario o funcionario).
    $first = (int) ($credit['first_payment_ts'] ?? 0);
    $params = static function (array $document, string $recipient) use ($credit, $first, $money, $clean, $signature, $id): array {
      return match ($document['kind']) {
        'unificado' => [$clean($recipient, 80), (string) $id, $money($credit['approved_amount']), (string) (int) $credit['approved_term'], $money($credit['monthly_payment']), $first > 0 ? date('d/m/Y', $first) : 'Sin fecha', $clean($signature, 200)],
        OwnerCreditResponseDocuments::LETTER => [$clean($recipient, 80), (string) $id, $clean($credit['owner_name']), $money($credit['approved_amount']), (string) (int) $credit['approved_term'], $money($credit['monthly_payment']), $clean($signature, 200)],
        'pagare' => [$clean($recipient, 80), (string) OwnerCreditPromissoryService::number((int) $document['promissory']['id']), $clean($document['promissory']['owner_name']), date('d/m/Y', (int) $document['promissory']['signed_at']), (string) $id, $clean($signature, 200)],
        default => [$clean($recipient, 80), (string) $id, $clean($credit['owner_name']), (string) (int) $credit['approved_term'], $money($credit['monthly_payment']), $first > 0 ? date('d/m/Y', $first) : 'Sin fecha', $clean($signature, 200)],
      };
    };
    $queued = ['email' => 0, 'whatsapp' => 0, 'internal' => 0, 'internal_whatsapp' => 0, 'documents' => array_column($documents, 'label')];
    $title = 'Crédito #' . $id . ' aprobado · Contrato ' . $credit['contract_code'];
    $attachments = array_map(static fn(array $document): array => ['path' => $document['path'], 'name' => $document['filename']], $documents);
    try {
      $email = new EmailQueue($this->db);
      // En reparaciones, cada copropietario recibe la carta, todos los pagarés firmados y el plan de pagos.
      foreach ($this->uniqueContacts($this->creditRecipients($credit)) as $position => $recipient) {
        $suffix = $position === 0 ? '' : ':' . $recipient['key'];
        $name = (string) $recipient['name'];
        if ($settings['notify_owner_email'] && filter_var($recipient['email'], FILTER_VALIDATE_EMAIL)) {
          $queued['email'] += $email->enqueue([$recipient['email']], $title, EmailTemplate::render('Crédito aprobado', $this->ownerEmailBody($credit, $signer, $name)), [
            'source_module' => 'creditos_propietarios', 'destination_name' => $name, 'payload' => ['attachments' => $attachments],
            'dedupe_key' => 'owner-credit-response:' . $id . ':' . $now . $suffix, 'meta' => ['credit_id' => $id, 'event' => 'respuesta'],
          ]);
        }
        if ($settings['notify_owner_whatsapp'] && trim((string) $recipient['phone']) !== '') {
          foreach ($whatsappDocuments as $index => $document) $queued['whatsapp'] += $this->responseWhatsapp((string) $recipient['phone'], $name, $document, $params($document, $name ?: 'Propietario'), 'owner-credit-response-wa:' . $id . ':' . $now . ':' . $index . $suffix, $id);
        }
      }
      $staffEvent = self::EVENT_DOCUMENTS;
      $copies = InternalNotificationRecipients::emailsForAction($this->db, $staffEvent);
      if ($copies !== []) {
        $url = self::panelUrl($id);
        $details = 'Se envió al propietario ' . $credit['owner_name'] . ' la respuesta del crédito #' . $id . ' (' . $money($credit['approved_amount']) . ' a ' . (int) $credit['approved_term'] . ' meses, cuota ' . $money($credit['monthly_payment']) . ') con: ' . implode(', ', $queued['documents']) . '.';
        $queued['internal'] = $email->enqueue($copies, 'Respuesta enviada: ' . $title, EmailTemplate::render('Respuesta de crédito enviada', '<p>' . EmailTemplate::e($details) . '</p>', ['buttons' => [['url' => $url, 'label' => 'Abrir crédito #' . $id]]]), [
          'source_module' => $staffEvent, 'internal_action' => $staffEvent, 'internal_cc' => $copies, 'payload' => ['attachments' => $attachments],
          'dedupe_key' => 'internal-admin:' . $staffEvent . ':respuesta:' . $id . ':' . $now, 'meta' => ['event' => $staffEvent],
        ]);
      }
      if ($settings['notify_staff_whatsapp']) {
        $sent = [];
        foreach (InternalNotificationRecipients::contactsForAction($this->db, $staffEvent) as $contact) {
          $phone = preg_replace('/\D+/', '', (string) ($contact['phone'] ?? '')) ?? '';
          if ($phone === '' || isset($sent[$phone])) continue;
          $sent[$phone] = true;
          foreach ($whatsappDocuments as $index => $document) $queued['internal_whatsapp'] += $this->responseWhatsapp((string) $contact['phone'], (string) ($contact['name'] ?? ''), $document, $params($document, (string) ($contact['name'] ?? '') ?: 'Funcionario'), 'owner-credit-response-staff-wa:' . $id . ':' . $now . ':' . $phone . ':' . $index, $id);
        }
      }
    } catch (\Throwable $error) {
      error_log('[owner-credit-response] ' . $error->getMessage());
      // Si falló antes de encolar algo al propietario, el crédito sigue sin respuesta y se puede reintentar.
      if ($queued['email'] + $queued['whatsapp'] === 0) {
        throw new \DomainException('No se pudo enviar la respuesta del crédito #' . $id . ' al propietario. Intenta nuevamente.');
      }
    }
    $resent = (int) ($credit['response_sent_at'] ?? 0) > 0;
    $this->markResponse($id, ['at' => $now, 'by' => (string) ($actor['name'] ?? ''), 'decision' => 'aprobado', 'queued' => array_diff_key($queued, ['documents' => 1]), 'documents' => $queued['documents']]);
    $summary = ($resent ? 'Respuesta reenviada' : 'Respuesta enviada') . ' al propietario con ' . implode(', ', $queued['documents']) . ' (' . $queued['email'] . ' correo(s), ' . $queued['whatsapp'] . ' WhatsApp).' . ($unifiedActive && $unified === null ? ' Los documentos no se pudieron unir: por WhatsApp salieron por separado.' : '');
    $this->event($id, 'respuesta_enviada', $actor, ['nota' => $summary]);
    $this->recordHistories($credit, $resent ? 'Respuesta de crédito reenviada' : 'Respuesta de crédito enviada', 'Crédito #' . $id . ': ' . $summary, $actor);
    return $queued;
  }

  /**
   * Copia con todos los documentos en un PDF para el WhatsApp. Los originales no cambian.
   * @param list<array<string,mixed>> $documents @return array<string,mixed>|null
   */
  private function unifiedDocument(int $id, array $documents): ?array
  {
    try {
      $bytes = ($this->responseMerge ?? static fn(array $pdfs): ?string => \SCM\Support\PdfMerger::merge($pdfs))(array_column($documents, 'bytes'));
      if (!is_string($bytes) || $bytes === '') throw new \RuntimeException('No se pudo unir los PDF.');
      $filename = 'documentos-credito-' . $id . '.pdf';
      return ['kind' => 'unificado', 'label' => 'Documentos del crédito #' . $id, 'filename' => $filename, 'bytes' => $bytes] + ($this->responseStore ?? static fn(string $bytes, string $name): array => self::storeResponseFile($bytes, $name))($bytes, $filename);
    } catch (\Throwable $error) {
      error_log('[owner-credit-response] Crédito #' . $id . ': ' . $error->getMessage());
      return null;
    }
  }

  /** Carta de aprobación o condiciones con plan de pagos en PDF (también para verlos desde el liquidador). */
  public function responsePdf(int $id, string $kind): string
  {
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if (!in_array($credit['status'], ['aprobado', 'pagado'], true)) throw new \DomainException('La carta de aprobación y el plan de pagos existen para créditos aprobados.');
    if (!isset(OwnerCreditResponseDocuments::TITLES[$kind])) throw new \DomainException('Documento no válido.');
    $sent = (int) ($credit['response_sent_at'] ?? 0);
    // Conservan la fecha con que se enviaron.
    return $this->responsePdfBytes($credit, $kind, $this->funcionarioSigner(trim((string) $credit['decided_by_id']), trim((string) $credit['decided_by_name'])), $sent > 0 ? $sent : time());
  }

  private function responsePdfBytes(array $credit, string $kind, array $signer, int $date): string
  {
    $settings = (json_decode((string) ($credit['evaluation_json'] ?? ''), true)['settings'] ?? null) ?: $this->config();
    // Reparaciones: la carta nombra a todos los titulares.
    $holders = self::mode($credit) === 'reparaciones' ? array_map(static fn(array $row): array => ['name' => (string) $row['name'], 'document' => (string) $row['document']], $this->creditRecipients($credit)) : [];
    $html = $kind === OwnerCreditResponseDocuments::LETTER
      ? OwnerCreditResponseDocuments::letter($credit, ['signer' => $signer, 'margin' => (int) ($settings['term_margin_months'] ?? 2), 'date' => $date, 'holders' => $holders])
      : OwnerCreditResponseDocuments::plan($credit, ['signer' => $signer, 'date' => $date]);
    $title = OwnerCreditResponseDocuments::TITLES[$kind] . ' · Crédito #' . (int) $credit['id'];
    return ($this->responsePdf ?? static fn(string $html, string $title): string => OwnerCreditResponseDocuments::pdf($html, $title))($html, $title);
  }

  /** Guarda el PDF con nombre aleatorio: la ruta se adjunta al correo y el enlace firmado va al WhatsApp. @return array{path:string,url:string} */
  public static function storeResponseFile(string $bytes, string $filename): array
  {
    $dir = (string) SCM_UPLOAD_PATH;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new \DomainException('No se pudo preparar la carpeta de los documentos del crédito.');
    $name = bin2hex(random_bytes(12)) . '_' . time() . '.pdf';
    $path = rtrim($dir, '/\\') . '/' . $name;
    if (file_put_contents($path, $bytes, LOCK_EX) === false) throw new \DomainException('No se pudo guardar ' . $filename . '.');
    return ['path' => $path, 'url' => \SCM\Support\StoredFileService::fromRuntime()->urlFor($name)];
  }

  /** Un WhatsApp con un documento en el encabezado. @param list<string> $params */
  private function responseWhatsapp(string $phone, string $name, array $document, array $params, string $dedupe, int $creditId): int
  {
    $template = self::RESPONSE_TEMPLATES[$document['kind']];
    return (new SmsQueue($this->db))->enqueue($phone, $name, $document['label'] . ': ' . $document['url'], [
      'source_module' => 'creditos_propietarios', 'dedupe_key' => $dedupe, 'template_name' => $template, 'template_language' => 'es_CO',
      'template_components' => [
        ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => ['link' => $document['url'], 'filename' => $document['filename']]]]],
        ['type' => 'body', 'parameters' => array_map(static fn(string $text): array => ['type' => 'text', 'text' => $text], $params)],
      ],
      'document_url' => $document['url'], 'document_filename' => $document['filename'], 'credit_id' => $creditId,
    ]) ? 1 : 0;
  }

  private function markResponse(int $id, array $response): void
  {
    $this->db->update($this->table(), $this->schema->filterTableData($this->table(), ['response_sent_at' => (int) $response['at'], 'response_json' => json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => time()]), ['id' => $id]);
  }

  /**
   * Al firmar un pagaré: los créditos aprobados de esa persona que esperaban la firma envían su respuesta. Devuelve
   * true si la respuesta le lleva (o le llevará, cuando firmen los demás) a quien firmó su copia del pagaré: así no
   * recibe dos veces el mismo documento. Mientras tanto la puede descargar desde su enlace.
   * @param array<string,mixed> $promissory fila firmada de scm_owner_credit_promissory
   */
  public function afterPromissorySigned(array $promissory): bool
  {
    $document = OwnerCreditPromissoryService::normalizeDocument((string) ($promissory['owner_document'] ?? ''));
    $handled = false;
    try {
      $this->ensureSchema();
      $rows = $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'aprobado' AND (`response_sent_at` IS NULL OR `response_sent_at` = 0) ORDER BY `id`");
      foreach ($rows as $credit) {
        $state = $this->promissoryState($credit);
        // También cuenta si es uno de los copropietarios que deben firmar, aunque su pagaré haya salido por otro crédito.
        $mustSign = array_filter($state['owners'], static fn(array $owner): bool => $owner['required'] && OwnerCreditPromissoryService::normalizeDocument((string) $owner['document']) === $document) !== [];
        if (!$mustSign && (int) $credit['id'] !== (int) ($promissory['credit_id'] ?? 0) && OwnerCreditPromissoryService::normalizeDocument((string) ($credit['owner_document'] ?? '')) !== $document) continue;
        $settings = $this->config();
        $carries = ($settings['notify_owner_email'] || $settings['notify_owner_whatsapp']) && array_filter($state['owners'], static fn(array $owner): bool => $owner['required'] && OwnerCreditPromissoryService::normalizeDocument((string) $owner['document']) === $document) !== [];
        if ($state['missing'] !== []) {
          $handled = $handled || $carries;
          continue;
        }
        try {
          $this->sendResponse((int) $credit['id'], ['employee_id' => (string) $credit['decided_by_id'], 'name' => (string) $credit['decided_by_name']]);
          $handled = $handled || $carries;
        } catch (\Throwable $error) {
          error_log('[owner-credit-response:auto] crédito #' . (int) $credit['id'] . ': ' . $error->getMessage());
        }
      }
    } catch (\Throwable $error) {
      error_log('[owner-credit-response:auto] ' . $error->getMessage());
    }
    return $handled;
  }

  /** Crédito aprobado → pagado; pendiente, aprobado o rechazado (p. ej. por equivocación) → anulado. Siempre con nota. */
  public function changeStatus(int $id, string $status, string $note, array $actor): array
  {
    $allowed = ['pagado' => ['aprobado'], 'anulado' => ['pendiente', 'aprobado', 'rechazado']];
    if (!isset($allowed[$status])) throw new \DomainException('Estado no válido.');
    $note = trim($note);
    if (mb_strlen($note) < self::MIN_NOTE) throw new \DomainException('Escribe una observación (mínimo ' . self::MIN_NOTE . ' caracteres).');
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if (!in_array($credit['status'], $allowed[$status], true)) throw new \DomainException('No se puede marcar como ' . strtolower(self::STATUSES[$status]) . ' un crédito ' . strtolower(self::STATUSES[$credit['status']] ?? $credit['status']) . '.');
    $unsigned = $status === 'pagado' ? $this->unsignedPromissoryNames($credit) : [];
    if ($unsigned !== []) throw new \DomainException('No se puede marcar como pagado: falta el pagaré firmado de ' . implode(', ', $unsigned) . '. Si el crédito no se va a hacer, anúlalo.');
    $previous = (string) $credit['status'];
    $this->setStatus($id, $status, ['closed_at' => time(), 'decision_note' => trim((string) $credit['decision_note'] . "\n" . self::STATUSES[$status] . ': ' . $note)]);
    $this->event($id, $status, $actor, ['nota' => $note, 'estado_anterior' => $credit['status']]);
    $credit = $this->find($id) ?? $credit;
    $this->recordHistories($credit, 'Crédito ' . strtolower(self::STATUSES[$status]), 'Crédito #' . $id . ' marcado como ' . strtolower(self::STATUSES[$status]) . '. ' . $note, $actor);
    if ($status === 'anulado' && $previous === 'aprobado') $this->notifyAnnulled($credit, $note, $actor);
    return $credit;
  }

  /**
   * Quiénes faltan por firmar el pagaré de un crédito que todavía no se ha entregado. Vacío si ya se le envió la
   * respuesta, si la configuración no exige el pagaré o si es un crédito decidido con la regla anterior.
   * @return list<string>
   */
  private function unsignedPromissoryNames(array $credit): array
  {
    if ((int) ($credit['response_sent_at'] ?? 0) > 0 || self::mode($credit) === 'historico' || empty($this->config()['require_promissory'])) return [];
    return array_values($this->promissoryState($credit)['missing']);
  }

  /**
   * Un crédito aprobado que se anula se avisa por correo a quienes recibieron la decisión y, si ya se habían enviado los
   * documentos, a los de «Documentos del crédito aprobado» (p. ej. contabilidad). Al propietario no se le escribe.
   */
  private function notifyAnnulled(array $credit, string $note, array $actor): void
  {
    $id = (int) $credit['id'];
    $sent = (int) ($credit['response_sent_at'] ?? 0) > 0;
    $title = 'Crédito aprobado anulado #' . $id . ' · contrato ' . $credit['contract_code'];
    $details = 'El crédito #' . $id . ' de ' . $credit['owner_name'] . ' por ' . self::formatMoney((float) $credit['approved_amount']) . ' fue anulado por ' . ((string) ($actor['name'] ?? '') ?: 'el panel') . '. Motivo: ' . $note
      . ($sent ? ' Los documentos ya se le habían enviado al propietario.' : '') . ((int) ($credit['accounting_at'] ?? 0) > 0 ? ' Estaba marcado como ingresado a contabilidad.' : '') . ' Al propietario no se le avisa automáticamente.';
    $action = $this->creditEvent($credit);
    $reference = 'anulado:' . $id . ':' . (int) $credit['closed_at'];
    $this->notifyInternal($id, $action, $title, $details, $reference);
    if ($sent) $this->notifyInternal($id, self::EVENT_DOCUMENTS, $title, $details, $reference, InternalNotificationRecipients::emailsForAction($this->db, $action));
  }

  /**
   * Lo que falta atender en créditos, para las alertas y el calendario: solicitudes sin decidir y créditos con la
   * respuesta enviada que no se han ingresado a contabilidad, los más antiguos primero.
   * @return array{requests:list<array<string,mixed>>,accounting:list<array<string,mixed>>}
   */
  public function pendingAttention(): array
  {
    $this->ensureSchema();
    return [
      'requests' => $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'pendiente' ORDER BY `created_at`, `id` LIMIT 500"),
      'accounting' => $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` IN ('aprobado', 'pagado') AND `response_sent_at` > 0 AND (`accounting_at` IS NULL OR `accounting_at` = 0) ORDER BY `response_sent_at`, `id` LIMIT 500"),
    ];
  }

  /**
   * Salidas por avisar: contratos que respaldan un crédito aprobado con cuotas después de la salida. Cada contrato se
   * avisa una vez por fecha (evento `salida_contrato`); si la fecha cambia se avisa de nuevo, y recibirlo después no
   * repite el aviso.
   * @param array<string,array<string,mixed>> $exits ContractVacatePlan::byContract()
   * @param array<int,string> $received contratos ya recibidos => fecha de recibo (AAAA-MM-DD o vacía)
   * @return list<array{credit:array<string,mixed>,contract_id:int,date:string,note:string}>
   */
  public function pendingContractExits(array $exits, array $received): array
  {
    $this->ensureSchema();
    $this->settleFinished();
    $out = [];
    foreach ($this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'aprobado' ORDER BY `id`") as $credit) {
      $id = (int) $credit['id'];
      $contracts = [(int) $credit['contract_id'] => ['contract_code' => (string) $credit['contract_code'], 'property' => (string) $credit['property']]];
      foreach ($this->storedSources($id) as $source) $contracts[(int) $source['contract_id']] = $source;
      $notified = [];
      foreach ($this->db->getResults("SELECT `details_json` FROM `{$this->eventsTable()}` WHERE `credit_id` = ? AND `action` = 'salida_contrato'", [$id]) as $row) {
        $details = json_decode((string) $row['details_json'], true);
        if (is_array($details)) $notified[(int) ($details['contract_id'] ?? 0)][] = (string) ($details['fecha'] ?? '');
      }
      foreach ($contracts as $contractId => $contract) {
        if ($contractId <= 0) continue;
        $exit = $exits[(string) $contractId] ?? null;
        $open = is_array($exit) && !empty($exit['abierto']);
        if (!$open && !array_key_exists($contractId, $received)) continue;
        $date = $open ? (string) $exit['fin'] : $received[$contractId];
        if ($open ? in_array($date, $notified[$contractId] ?? [], true) : isset($notified[$contractId])) continue;
        // Sin fecha de primera cuota no se sabe cuántas quedan: se avisa igual.
        $first = (int) ($credit['first_payment_ts'] ?? 0);
        $left = (int) $credit['approved_term'];
        if ($first > 0) {
          $exitTs = (int) strtotime(($date !== '' ? $date : date('Y-m-d')) . ' 23:59:59');
          for ($paid = 1; $paid <= (int) $credit['approved_term'] && self::installmentTs($first, $paid) <= $exitTs; $paid++) $left--;
          if ($left <= 0) continue;
        }
        $day = $date !== '' ? date('d/m/Y', (int) strtotime($date)) : '';
        $origin = $open ? trim((string) ($exit['origen_label'] ?? '')) : '';
        $note = 'Contrato #' . $contract['contract_code'] . ((string) $contract['property'] !== '' ? ' (inmueble ' . $contract['property'] . ')' : '')
          . ($open ? ' termina el ' . $day . ($origin !== '' ? ' (' . $origin . ')' : '') : ' ya se recibió' . ($day !== '' ? ' el ' . $day : '')) . '. '
          . ($first > 0 ? ($left === 1 ? 'Queda 1 cuota' : 'Quedan ' . $left . ' cuotas') . ' por vencer después de esa fecha.' : 'El crédito aún no tiene fecha de primera cuota.');
        $out[] = ['credit' => $credit, 'contract_id' => $contractId, 'date' => $date, 'note' => $note];
      }
    }
    return $out;
  }

  /**
   * Encola los avisos de pendingContractExits() a "Notificaciones internas". El evento del historial se guarda solo si
   * salió: sin funcionarios en la lista, sale cuando la configuren. No cambia el crédito ni le avisa al propietario.
   * @return array{queued:int,skipped:int}
   */
  public function notifyContractExits(array $exits, array $received): array
  {
    $result = ['queued' => 0, 'skipped' => 0];
    foreach ($this->pendingContractExits($exits, $received) as $item) {
      $credit = $item['credit'];
      $id = (int) $credit['id'];
      $main = $item['contract_id'] === (int) $credit['contract_id'];
      $queued = $this->notifyInternal($id, self::EVENT_CONTRACT_EXIT, 'Contrato que termina con crédito vigente · crédito #' . $id,
        $item['note'] . ' Respalda el crédito #' . $id . ' de ' . $credit['owner_name'] . ($main ? '' : ' (contrato principal #' . $credit['contract_code'] . ')') . ': saldo estimado ' . self::formatMoney($this->balance($credit))
        . ', cuota mensual ' . self::formatMoney((float) $credit['monthly_payment']) . '. Definan cómo se pagará lo que falta. Al propietario no se le avisa automáticamente.',
        'salida:' . $id . ':' . $item['contract_id'] . ':' . $item['date']);
      if ($queued <= 0) {
        $result['skipped']++;
        continue;
      }
      $this->event($id, 'salida_contrato', ['employee_id' => '', 'name' => 'Sistema'], ['nota' => $item['note'], 'contract_id' => $item['contract_id'], 'fecha' => $item['date']]);
      $result['queued'] += $queued;
    }
    return $result;
  }

  /** Ya se le envió la respuesta al propietario y falta registrarlo en contabilidad. */
  public static function accountingPending(array $credit): bool
  {
    return in_array((string) ($credit['status'] ?? ''), ['aprobado', 'pagado'], true) && (int) ($credit['response_sent_at'] ?? 0) > 0 && (int) ($credit['accounting_at'] ?? 0) <= 0;
  }

  /**
   * Marca o desmarca el ingreso a contabilidad, con trazabilidad en el crédito, el contrato y el inmueble. No cambia el
   * estado ni el saldo del crédito: es solo el aviso de que el funcionario ya lo registró.
   * @return array<string,mixed> crédito actualizado
   */
  public function setAccounting(int $id, bool $done, array $actor): array
  {
    $this->ensureSchema();
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if (!in_array($credit['status'], ['aprobado', 'pagado'], true) || (int) ($credit['response_sent_at'] ?? 0) <= 0) throw new \DomainException('Solo se ingresan a contabilidad los créditos aprobados con su respuesta enviada.');
    if ($done === ((int) ($credit['accounting_at'] ?? 0) > 0)) return $credit;
    $name = (string) ($actor['name'] ?? '');
    $this->db->update($this->table(), $this->schema->filterTableData($this->table(), ['accounting_at' => $done ? time() : null, 'accounting_by' => $done ? mb_substr($name, 0, 190) : '']), ['id' => $id]);
    $this->event($id, $done ? 'contabilidad' : 'contabilidad_quitada', $actor, ['nota' => $done ? 'Ingresado a contabilidad.' : 'Se quitó la marca de ingresado a contabilidad.']);
    $this->recordHistories($credit, $done ? 'Crédito ingresado a contabilidad' : 'Crédito pendiente de contabilidad', 'Crédito #' . $id . ($done ? ' ingresado a contabilidad.' : ': se quitó la marca de ingresado a contabilidad.'), $actor);
    return $this->find($id) ?? $credit;
  }

  /**
   * Anula una solicitud pendiente desde el listado: solo cambia el estado. No escribe eventos ni historiales
   * y deja de contar en el informe (solo se ve filtrando por "Anulado").
   */
  public function voidRequest(int $id): void
  {
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('La solicitud ya no existe.');
    if ($credit['status'] !== 'pendiente') throw new \DomainException('Solo se pueden anular solicitudes pendientes.');
    $this->setStatus($id, 'anulado', ['closed_at' => time()]);
  }

  /**
   * Listado y totales de Actividades administrativas › Créditos. Los anulados no cuentan salvo que se filtren.
   * @param array<string,mixed> $filters
   * @return array<string,mixed>
   */
  public function report(array $filters): array
  {
    $this->ensureSchema();
    $this->settleFinished();
    $where = ['1=1'];
    $args = [];
    $status = (string) ($filters['status'] ?? '');
    if (isset(self::STATUSES[$status])) { $where[] = '`status` = ?'; $args[] = $status; }
    else $where[] = "`status` <> 'anulado'";
    $type = (string) ($filters['beneficiary_type'] ?? '');
    if (isset(self::BENEFICIARY_TYPES[$type]) && $this->schema->columnExists($this->table(), 'beneficiary_type')) { $where[] = '`beneficiary_type` = ?'; $args[] = $type; }
    foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
      $ts = self::timestamp($filters[$key] ?? '');
      if ($ts > 0) { $where[] = "`created_at` {$op} ?"; $args[] = $key === 'to' ? $ts + 86399 : $ts; }
    }
    $accounting = (string) ($filters['accounting'] ?? '');
    if ($accounting === 'pendiente') $where[] = "`status` IN ('aprobado', 'pagado') AND `response_sent_at` > 0 AND (`accounting_at` IS NULL OR `accounting_at` = 0)";
    elseif ($accounting === 'ingresado') $where[] = '`accounting_at` > 0';
    $search = trim((string) ($filters['search'] ?? ''));
    if ($search !== '') {
      $like = '%' . $this->db->escapeLike($search) . '%';
      $where[] = '(`contract_code` LIKE ? OR `owner_name` LIKE ? OR `property` LIKE ? OR CAST(`quote_id` AS CHAR) = ?)';
      array_push($args, $like, $like, $like, $search);
    }
    $rows = $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE " . implode(' AND ', $where) . ' ORDER BY `created_at` DESC, `id` DESC LIMIT 500', $args);
    $totals = array_fill_keys(array_keys(self::STATUSES), 0);
    $approvedAmount = 0.0;
    $outstanding = 0.0;
    $paid = 0.0;
    $interest = 0.0;
    foreach ($rows as &$row) {
      $totals[$row['status']] = ($totals[$row['status']] ?? 0) + 1;
      $row['balance'] = null;
      if (in_array($row['status'], ['aprobado', 'pagado'], true)) {
        $approvedAmount += (float) $row['approved_amount'];
        $interest += (float) $row['total_interest'];
      }
      if ($row['status'] === 'aprobado') {
        $row['balance'] = $this->balance($row);
        $outstanding += $row['balance'];
      }
      // Capital de las cuotas ya vencidas: lo real se descuenta y contabiliza en SIMI.
      if ($row['status'] === 'pagado') $paid += (float) $row['approved_amount'];
      if ($row['status'] === 'aprobado') $paid += max(0.0, (float) $row['approved_amount'] - $row['balance']);
    }
    unset($row);
    // Pagaré firmado del beneficiario: sirve para todos sus créditos, así que se muestra en cada fila.
    $signed = $this->promissory()->signedByDocuments(array_map(static fn(array $row): string => (string) ($row['owner_document'] ?? ''), $rows));
    foreach ($rows as &$row) {
      $row['promissory_id'] = $signed[OwnerCreditPromissoryService::normalizeDocument((string) ($row['owner_document'] ?? ''))] ?? 0;
      $row['promissory_number'] = $row['promissory_id'] > 0 ? OwnerCreditPromissoryService::number($row['promissory_id']) : '';
    }
    unset($row);
    $decided = $totals['aprobado'] + $totals['pagado'] + $totals['rechazado'];
    return [
      'rows' => $rows,
      'totals' => $totals + [
        'count' => count($rows),
        'approved_amount' => $approvedAmount,
        'outstanding' => $outstanding,
        'paid' => $paid,
        'interest' => $interest,
        'approval_rate' => $decided > 0 ? ($totals['aprobado'] + $totals['pagado']) / $decided : null,
      ],
    ];
  }

  /** Fecha de la cuota $number (1 = primera). */
  public static function installmentTs(int $firstPaymentTs, int $number): int
  {
    return OwnerCreditCoverage::installmentTs($firstPaymentTs, $number);
  }

  /**
   * Simula un abono extraordinario a un crédito aprobado, sin registrarlo: se supone al día (las cuotas vencidas hasta
   * la fecha del abono ya se descontaron) y sin otros cargos. Entre vencimientos, el interés causado se liquida con
   * la prorrata propuesta del paquete de abonos (convención pendiente de validar con contabilidad).
   * @return array<string,mixed> OwnerCreditPrepayment::simulate() + credit, prepay_ts, accrual, proposal, simi
   */
  public function prepayment(int $id, string $date, float $amount): array
  {
    $work = $this->workspace($id);
    $credit = $work['credit'];
    if ($credit['status'] !== 'aprobado') throw new \DomainException('Solo se pueden simular abonos a créditos aprobados.');
    if ($amount <= 0) throw new \DomainException('Indica el valor del abono.');
    $prepayTs = self::dateInput($date) ?: (int) strtotime('today');
    $disbursedTs = (int) $work['disbursed_ts'];
    if ($prepayTs < $disbursedTs) throw new \DomainException('La fecha del abono no puede ser anterior al desembolso (' . date('d/m/Y', $disbursedTs) . ').');
    $paid = array_values(array_filter($work['schedule'], static fn(array $row): bool => (int) $row['fecha'] <= $prepayTs));
    $pending = array_values(array_filter($work['schedule'], static fn(array $row): bool => (int) $row['fecha'] > $prepayTs));
    if ($pending === []) throw new \DomainException('El crédito ya no tiene cuotas pendientes a esa fecha.');
    $balance = $paid === [] ? (float) $work['conditions']['amount'] : (float) $paid[array_key_last($paid)]['saldo'];
    $rate = (float) $work['conditions']['rate'];
    $periodStart = $paid === [] ? $disbursedTs : (int) $paid[array_key_last($paid)]['fecha'];
    $accrual = OwnerCreditPrepayment::accrual($balance, $rate, $periodStart, $prepayTs, (int) $pending[0]['fecha']);
    // Abono justo en la fecha de la última cuota (o del desembolso): no hay interés causado y el tramo es completo.
    if ($accrual['days_elapsed'] === 0) $accrual['first_rate'] = $rate;
    $result = OwnerCreditPrepayment::simulate($balance, (float) $work['conditions']['payment'], $rate, $accrual['first_rate'], $accrual['interest'], $amount,
      array_map(static fn(array $row): int => (int) $row['fecha'], $pending), (int) $pending[0]['mes']);
    return $result + [
      'credit' => $credit,
      'prepay_ts' => $prepayTs,
      'paid_installments' => count($paid),
      'accrual' => $accrual,
      // La prorrata entre vencimientos es una propuesta: hay que validarla antes de cobrar con ella.
      'proposal' => $accrual['days_elapsed'] > 0,
      // Si SIMI exige otro registro: solo el saldo de capital, sin nuevo desembolso, ligado al crédito original.
      'simi' => ['original' => (int) $credit['id'], 'capital' => $result['liquidation']['new_balance'], 'disbursement' => 0.0],
    ];
  }

  /** Cuotas de los otros créditos aprobados de la persona que vencen en esa fecha (desde su primera hasta su última). */
  private function creditPaymentsDue(array $credits, int $date): float
  {
    $total = 0.0;
    foreach ($credits as $row) {
      $first = (int) ($row['first_payment_ts'] ?? 0);
      $last = $first > 0 ? self::installmentTs($first, (int) $row['approved_term']) : 0;
      if ($first > 0 && ($date < $first || $date > $last)) continue;
      // weight: la parte de esa cuota que le corresponde (participación en una reparación o fuente de descuento).
      $total += ((float) ($row['monthly_payment'] ?? 0) ?: OwnerCreditCoverage::payment((float) $row['approved_amount'], (float) $row['approved_rate'], (int) $row['approved_term'])) * (float) ($row['weight'] ?? 1.0);
    }
    return $total;
  }

  /**
   * Resultado de la cobertura que se muestra y se guarda con la decisión: si las condiciones tienen cobertura, el
   * mayor plazo que sí la tiene con su cuota, la primera fecha con faltante, el capital máximo para conservar el
   * plazo y los parámetros usados (regla, % utilizable, cobertura mínima, obligaciones).
   * @param list<array<string,mixed>> $slots OwnerCreditCoverage::availability()
   * @return array<string,mixed>
   */
  private function coverageSummary(float $amount, float $rate, int $term, int $requestedTerm, array $slots, int $termLimit, float $minCoverage, array $settings, float $extra, array $credits): array
  {
    $check = $term > 0 && $amount > 0 && $term <= count($slots) ? OwnerCreditCoverage::check($amount, $rate, $term, $slots, $minCoverage) : null;
    $best = $amount > 0 && $termLimit > 0 ? OwnerCreditCoverage::bestTerm($amount, $rate, $termLimit, $slots, $minCoverage) : ['term' => 0, 'payment' => 0.0, 'last_ts' => 0];
    $keep = $term > 0 ? $term : $requestedTerm;
    return [
      'rule' => OwnerCreditCoverage::RULE,
      'factor' => (float) $settings['usable_income_factor'],
      'min_coverage' => $minCoverage,
      'other_obligations' => $extra,
      'credits' => array_map(static fn(array $row): int => (int) $row['id'], $credits),
      'term_limit' => $termLimit,
      'term' => $term,
      'checked' => $check !== null,
      'ok' => $check !== null && $check['ok'],
      'payment' => $check['payment'] ?? 0.0,
      'shortfall' => $check['shortfall'] ?? null,
      'rows' => $check['rows'] ?? [],
      'best_term' => (int) $best['term'],
      'best_payment' => (float) $best['payment'],
      'best_last_ts' => (int) $best['last_ts'],
      'max_capital_term' => $keep,
      'max_capital' => $keep > 0 && $keep <= count($slots) ? OwnerCreditCoverage::maxCapital($rate, $keep, $slots, $minCoverage) : 0.0,
    ];
  }

  /**
   * Un crédito aprobado queda pagado solo cuando vence su última cuota (primera cuota = desembolso + 1 mes). Sin $id
   * revisa todos los aprobados. Devuelve cuántos cerró.
   */
  public function settleFinished(?int $id = null): int
  {
    $this->ensureSchema();
    $rows = $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'aprobado' AND `first_payment_ts` > 0" . ($id !== null ? ' AND `id` = ?' : ''), $id !== null ? [$id] : []);
    $system = ['employee_id' => '', 'name' => 'Sistema'];
    $closed = 0;
    foreach ($rows as $credit) {
      $last = self::installmentTs((int) $credit['first_payment_ts'], (int) $credit['approved_term']);
      if ($last <= 0 || $last > time()) continue;
      // Sin el pagaré firmado nunca se entregó: no puede quedar pagado solo por la fecha.
      if ($this->unsignedPromissoryNames($credit) !== []) continue;
      $note = 'Pagado automáticamente: la cuota ' . (int) $credit['approved_term'] . ' de ' . (int) $credit['approved_term'] . ' venció el ' . date('d/m/Y', $last) . '.';
      // Solo uno cierra el crédito aunque dos peticiones lleguen a la vez.
      $changed = $this->db->update($this->table(), ['status' => 'pagado', 'closed_at' => $last, 'updated_at' => time(), 'decision_note' => trim((string) $credit['decision_note'] . "\n" . $note)], ['id' => (int) $credit['id'], 'status' => 'aprobado']);
      if ($changed < 1) continue;
      $this->event((int) $credit['id'], 'pagado', $system, ['nota' => $note, 'estado_anterior' => 'aprobado']);
      $this->recordHistories($credit, 'Crédito pagado', 'Crédito #' . $credit['id'] . ' ' . lcfirst($note), $system);
      $closed++;
    }
    return $closed;
  }

  /**
   * Saldo de capital de los créditos aprobados de la persona: por documento o por cualquiera de sus fichas de
   * propietario (un crédito guardado sin documento se encuentra por la ficha). Con $shares (contrato => participación)
   * también su parte de las reparaciones vigentes de esos contratos.
   * @param list<string> $ownerIds @param array<int,float> $shares
   */
  public function outstandingByDocument(string $document, array $ownerIds = [], array $shares = []): float
  {
    $this->ensureSchema();
    $this->settleFinished();
    return array_sum(array_map(fn(array $credit): float => $this->balance($credit) * (float) $credit['weight'], $this->personObligations($document, $ownerIds, $shares)));
  }

  /**
   * Créditos de la persona (por documento o por sus fichas de propietario), del más reciente al más antiguo, para
   * consultarlos fuera del panel (bot de WhatsApp). Sin simulaciones.
   * @return list<array<string,mixed>>
   */
  public function creditsForDocument(string $document, int $limit = 10): array
  {
    $this->ensureSchema();
    $document = self::document($document);
    if (preg_match('/^[0-9A-Z-]{4,20}$/', $document) !== 1) throw new \InvalidArgumentException('Falta el documento del propietario.');
    $this->settleFinished();
    $ids = ['doc:' . $document];
    $profiles = $this->db->table('jet_cct_propietarios');
    if ($this->schema->tableExists($profiles) && $this->schema->columnExists($profiles, 'documento')) {
      array_push($ids, ...array_map('strval', $this->db->getCol("SELECT `_ID` FROM `{$profiles}` WHERE UPPER(REPLACE(REPLACE(`documento`, '.', ''), ' ', '')) = ? LIMIT 20", [$document])));
    }
    $rows = $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` <> 'simulacion' AND (UPPER(REPLACE(REPLACE(`owner_document`, '.', ''), ' ', '')) = ? OR `owner_id` IN (" . implode(',', array_fill(0, count($ids), '?')) . ")) ORDER BY `id` DESC LIMIT " . max(1, min(50, $limit)), [$document, ...$ids]);
    return array_map(static fn(array $row): array => [
      'id' => (int) $row['id'], 'status' => (string) $row['status'], 'status_label' => OwnerCreditBotApi::statusLabel((string) $row['status']),
      'purpose' => (string) $row['purpose'], 'contract_code' => (string) $row['contract_code'],
      'requested_amount' => (float) $row['requested_amount'], 'requested_term' => (int) $row['requested_term'],
      'approved_amount' => $row['approved_amount'] !== null ? (float) $row['approved_amount'] : null, 'approved_term' => $row['approved_term'] !== null ? (int) $row['approved_term'] : null,
      'monthly_payment' => $row['monthly_payment'] !== null ? (float) $row['monthly_payment'] : null,
      'created_at' => (int) $row['created_at'], 'decided_at' => (int) ($row['decided_at'] ?? 0) ?: null, 'response_sent' => (int) ($row['response_sent_at'] ?? 0) > 0,
    ], $rows);
  }

  /**
   * Crédito del inmueble (servicios públicos, cuotas de administración, reparaciones): su contrato al 100 % más los
   * demás contratos del propietario, y firman todos los copropietarios. El modo se sigue llamando "reparaciones".
   */
  public static function isRepair(array $credit): bool
  {
    return in_array(trim((string) ($credit['purpose'] ?? '')), OwnerCreditSettings::PROPERTY_PURPOSES, true);
  }

  /**
   * "personal" o "reparaciones". Un crédito ya decidido usa el modo congelado en su evaluación; los decididos antes de
   * registrar la participación quedan "historico" (al 100 % y con la regla de firmas anterior).
   */
  public static function mode(array $credit): string
  {
    if (!in_array((string) ($credit['status'] ?? ''), ['pendiente', 'simulacion'], true)) {
      $stored = json_decode((string) ($credit['evaluation_json'] ?? ''), true);
      $mode = is_array($stored) && is_array($stored['share'] ?? null) ? (string) ($stored['share']['mode'] ?? '') : '';
      return in_array($mode, ['personal', 'reparaciones'], true) ? $mode : 'historico';
    }
    return self::isRepair($credit) ? 'reparaciones' : 'personal';
  }

  /**
   * Participación con que se evalúa el crédito y los copropietarios del contrato principal. Personal: la del
   * beneficiario (por documento o ficha); reparaciones: 100 %. Decidido: la congelada (antes del %, 100 %).
   * @return array{value:float,source:string,detail:string,mode:string,owners:list<array<string,mixed>>}
   */
  private function creditShare(array $credit, string $mode, bool $pending): array
  {
    if (!$pending) {
      $stored = json_decode((string) ($credit['evaluation_json'] ?? ''), true);
      if (is_array($stored) && is_array($stored['share'] ?? null)) return $stored['share'] + ['value' => 1.0, 'source' => 'historico', 'detail' => '', 'mode' => $mode, 'owners' => []];
      return ['value' => 1.0, 'source' => 'historico', 'detail' => '', 'mode' => 'historico', 'owners' => []];
    }
    $owners = $this->contractOwners((int) $credit['contract_id']);
    $list = array_map(static fn(array $owner): array => ['key' => (string) $owner['key'], 'name' => (string) $owner['name'], 'document' => (string) $owner['document'], 'share' => (float) $owner['share'], 'source' => (string) $owner['share_source']], $owners);
    $base = ['mode' => $mode, 'owners' => $list];
    if ($mode === 'reparaciones') return ['value' => 1.0, 'source' => 'reparaciones', 'detail' => ''] + $base;
    $document = (string) ($credit['owner_document'] ?? '');
    $ownerId = trim((string) ($credit['owner_id'] ?? ''));
    foreach ($owners as $owner) {
      if (ContractCoOwners::sameDocument((string) $owner['document'], $document) || ($ownerId !== '' && (string) $owner['owner_id'] === $ownerId)) {
        return ['value' => (float) $owner['share'], 'source' => (string) $owner['share_source'], 'detail' => (string) $owner['share_detail']] + $base;
      }
    }
    if (count($owners) <= 1) return ['value' => 1.0, 'source' => 'unico', 'detail' => ''] + $base;
    return ['value' => 1 / count($owners), 'source' => 'partes_iguales', 'detail' => 'el beneficiario no aparece entre los propietarios registrados del contrato'] + $base;
  }

  /**
   * Créditos aprobados que pesan sobre la persona, con `weight`: los suyos al 100 % y, de los contratos de $shares, las
   * reparaciones vigentes por su participación (saldo y cuota × participación). Una reparación suya de un contrato que
   * ya no está en $shares sigue contando completa.
   * @param list<string> $ownerIds @param array<int,float> $shares contrato => participación
   * @return list<array<string,mixed>>
   */
  private function personObligations(string $document, array $ownerIds, array $shares, int $excludeId = 0, int $fallbackContract = 0): array
  {
    $document = self::document($document);
    $ownerIds = array_values(array_unique(array_filter(array_map(static fn($id): string => trim((string) $id), $ownerIds), static fn(string $id): bool => $id !== '' && !str_starts_with($id, 'doc:'))));
    $where = [];
    $args = [];
    if ($document !== '') { $where[] = "UPPER(REPLACE(REPLACE(`owner_document`, '.', ''), ' ', '')) = ?"; $args[] = $document; }
    if ($ownerIds !== []) { $where[] = '`owner_id` IN (' . implode(',', array_fill(0, count($ownerIds), '?')) . ')'; array_push($args, ...$ownerIds); }
    if ($where === [] && $fallbackContract > 0) { $where[] = '`contract_id` = ?'; $args[] = $fallbackContract; }
    $out = [];
    if ($where !== []) {
      $args[] = $excludeId;
      foreach ($this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'aprobado' AND (" . implode(' OR ', $where) . ') AND `id` <> ?', $args) as $row) {
        if (self::mode($row) === 'reparaciones' && isset($shares[(int) $row['contract_id']])) continue;
        $out[(int) $row['id']] = $row + ['weight' => 1.0];
      }
    }
    foreach ($this->repairCreditsOnContracts(array_keys($shares), $excludeId) as $row) {
      $out[(int) $row['id']] = ['weight' => (float) $shares[(int) $row['contract_id']]] + $row;
    }
    return array_values($out);
  }

  /**
   * Lo que ya compromete el ingreso de un contrato (para un crédito del inmueble): sus reparaciones vigentes al
   * 100 % y la parte de los créditos personales que se descuenta de él (su ingreso frente al de todas las fuentes
   * de ese crédito). @return list<array<string,mixed>> con `weight`
   */
  private function contractObligations(int $contractId, int $excludeId = 0): array
  {
    $out = [];
    foreach ($this->repairCreditsOnContracts([$contractId], $excludeId) as $row) $out[(int) $row['id']] = $row + ['weight' => 1.0];
    $ids = array_map('intval', $this->db->getCol("SELECT DISTINCT `credit_id` FROM `{$this->sourcesTable()}` WHERE `contract_id` = ? AND `credit_id` <> ?", [$contractId, $excludeId]));
    if ($ids === []) return array_values($out);
    foreach ($this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'aprobado' AND `id` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
      if (isset($out[(int) $row['id']])) continue;
      $sources = $this->storedSources((int) $row['id']);
      $total = array_sum(array_map(static fn(array $source): float => (float) $source['net_income'], $sources));
      $mine = array_sum(array_map(static fn(array $source): float => (int) $source['contract_id'] === $contractId ? (float) $source['net_income'] : 0.0, $sources));
      $out[(int) $row['id']] = $row + ['weight' => $total > 0 ? $mine / $total : 1.0 / max(1, count($sources))];
    }
    return array_values($out);
  }

  /**
   * Lo que pesa sobre un crédito del inmueble: lo que ya compromete su contrato y las deudas del propietario con sus
   * demás contratos ($shares). Un crédito que aparece en ambas cuenta una vez, con el mayor peso.
   * @param list<string> $ownerIds @param array<int,float> $shares contrato => participación (el del inmueble, 1)
   * @return list<array<string,mixed>> con `weight`
   */
  private function repairObligations(int $contractId, string $document, array $ownerIds, array $shares, int $excludeId = 0): array
  {
    $out = [];
    foreach ([...$this->contractObligations($contractId, $excludeId), ...$this->personObligations($document, $ownerIds, $shares, $excludeId)] as $row) {
      $id = (int) $row['id'];
      if (!isset($out[$id]) || (float) $row['weight'] > (float) $out[$id]['weight']) $out[$id] = $row;
    }
    return array_values($out);
  }

  /** Créditos de reparaciones aprobados (modo congelado "reparaciones") de esos contratos. @param list<int> $contractIds @return list<array<string,mixed>> */
  private function repairCreditsOnContracts(array $contractIds, int $excludeId = 0): array
  {
    $contractIds = array_values(array_unique(array_filter(array_map('intval', $contractIds))));
    if ($contractIds === []) return [];
    $rows = $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'aprobado' AND `contract_id` IN (" . implode(',', array_fill(0, count($contractIds), '?')) . ') AND `id` <> ?', [...$contractIds, $excludeId]);
    return array_values(array_filter($rows, static fn(array $row): bool => self::mode($row) === 'reparaciones'));
  }

  /**
   * Cambia a quién es el crédito, entre los propietarios del contrato principal, mientras está pendiente (en las
   * solicitudes de cotización se toma el primero del mandato). Queda en el historial.
   * @return array<string,mixed>
   */
  public function changeOwner(int $id, string $ownerKey, array $actor): array
  {
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if ($credit['status'] !== 'pendiente') throw new \DomainException('Solo se puede cambiar a quién es el crédito mientras está pendiente.');
    $owner = null;
    foreach ($this->contractOwners((int) $credit['contract_id']) as $candidate) if ($candidate['key'] === $ownerKey) $owner = $candidate;
    if ($owner === null) throw new \DomainException('Selecciona uno de los propietarios del contrato.');
    $document = $this->ownerDocument($owner, $this->contractById((int) $credit['contract_id']) ?? []);
    if ($owner['owner_id'] === (string) $credit['owner_id'] && self::document($document) === self::document((string) $credit['owner_document'])) return $credit;
    $this->db->update($this->table(), $this->schema->filterTableData($this->table(), [
      'owner_id' => $owner['owner_id'], 'owner_name' => mb_substr($owner['name'], 0, 190), 'owner_email' => mb_substr($owner['email'], 0, 190),
      'owner_phone' => mb_substr($owner['phone'], 0, 40), 'owner_document' => mb_substr($document, 0, 40), 'updated_at' => time(),
    ]), ['id' => $id]);
    $label = static fn(string $name, string $doc): string => $name . ($doc !== '' ? ' (' . $doc . ')' : '');
    $change = $label((string) $credit['owner_name'], (string) $credit['owner_document']) . ' → ' . $label($owner['name'], $document);
    $this->event($id, 'beneficiario', $actor, ['nota' => 'Beneficiario: ' . $change]);
    $updated = $this->find($id) ?? $credit;
    $this->recordHistories($updated, 'Cambio de beneficiario del crédito', 'Crédito #' . $id . ': beneficiario cambiado de ' . $change . '.', $actor);
    return $updated;
  }

  /**
   * Cambia el contrato principal (del que se descuenta primero la cuota) por otro contrato de la persona mientras la
   * solicitud está pendiente. El ingreso se toma de nuevo del contrato elegido. Queda en el historial.
   * @return array<string,mixed>
   */
  public function changeContract(int $id, int $contractId, array $actor): array
  {
    $credit = $this->find($id);
    if ($credit === null) throw new \DomainException('El crédito ya no existe.');
    if ($credit['status'] !== 'pendiente') throw new \DomainException('Solo se puede cambiar el contrato principal mientras el crédito está pendiente.');
    if ($contractId === (int) $credit['contract_id']) return $credit;
    $document = trim((string) ($credit['owner_document'] ?? ''));
    if ($document === '' || !in_array($contractId, array_column($this->ownerPortfolio($document), 'id'), true)) throw new \DomainException('Elige uno de los contratos Entregado o Por entregar del propietario.');
    $contract = $this->contractById($contractId);
    if ($contract === null) throw new \DomainException('El contrato ya no existe.');
    $income = $this->defaultIncome($contract);
    $this->db->update($this->table(), $this->schema->filterTableData($this->table(), [
      'contract_id' => $contractId, 'contract_code' => (string) ($contract['contrato'] ?? ''), 'property' => (string) ($contract['inmueble'] ?? $contract['id_inmueble'] ?? ''),
      'address' => mb_substr((string) ($contract['direccion'] ?? ''), 0, 255), 'gross_income' => $income['gross'],
      'deductions_json' => json_encode($income['deductions'], JSON_THROW_ON_ERROR), 'updated_at' => time(),
    ]), ['id' => $id]);
    $change = '#' . $credit['contract_code'] . ' → #' . ($contract['contrato'] ?? '');
    $this->event($id, 'contrato_principal', $actor, ['nota' => 'Contrato principal: ' . $change]);
    $updated = $this->find($id) ?? $credit;
    $this->recordHistories($updated, 'Cambio de contrato principal del crédito', 'Crédito #' . $id . ': contrato principal cambiado de ' . $change . '; la cuota se descontará primero de este contrato.', $actor);
    return $updated;
  }

  /**
   * Lo que el analista cambió frente a lo que propone el sistema (o lo que incumple), para guardarlo con la decisión.
   * Solo se registran (con la decisión); aprobar exige justificación únicamente cuando incumple políticas.
   * @param array<string,mixed> $evaluation @param array<string,mixed> $defaults defaultIncome()
   * @param list<array<string,mixed>> $policies @param array{amount:float,term:int,rate:float,base_rate:float,rate_discount:float} $conditions
   * @return list<array{key:string,label:string,detail:string,note:bool}>
   */
  private function adjustments(array $evaluation, array $defaults, array $policies, array $conditions, int $storedEndTs, int $endTs): array
  {
    $money = static fn(float $value): string => '$' . number_format($value, 0, ',', '.');
    $percent = static fn(float $value): string => number_format($value * 100, 2, ',', '.') . ' %';
    $yes = static fn(bool $value): string => $value ? 'Sí' : 'No';
    $items = [];
    $failed = array_values(array_filter($policies, static fn(array $policy): bool => !$policy['ok']));
    if ($failed !== []) $items[] = ['key' => 'politicas', 'label' => 'Políticas incumplidas', 'detail' => implode(', ', array_column($failed, 'label')), 'note' => true];
    if (abs((float) $evaluation['gross'] - (float) $defaults['gross']) >= 1) $items[] = ['key' => 'canon', 'label' => 'Canon', 'detail' => $money((float) $defaults['gross']) . ' → ' . $money((float) $evaluation['gross']), 'note' => true];
    // Con el canon ajustado, comisión y garantía se comparan con su valor escalado: solo cuenta lo que el analista cambió a mano.
    $expected = self::scaledDeductions($defaults, (float) $evaluation['gross']);
    foreach (self::DEDUCTIONS as $key => $label) {
      $from = (float) ($expected[$key] ?? 0);
      $to = (float) ($evaluation['deductions'][$key] ?? 0);
      if (abs($to - $from) >= 1) $items[] = ['key' => 'ded_' . $key, 'label' => $label, 'detail' => $money($from) . ' → ' . $money($to), 'note' => true];
    }
    $analyst = $evaluation['analyst'] ?? [];
    $overrides = (array) ($analyst['overrides'] ?? []);
    if (in_array('siniestro', $overrides, true)) $items[] = ['key' => 'siniestro', 'label' => 'Siniestro', 'detail' => 'sistema ' . $yes(!$analyst['siniestro']) . ' → analista ' . $yes((bool) $analyst['siniestro']), 'note' => true];
    if (in_array('has_credits', $overrides, true)) $items[] = ['key' => 'has_credits', 'label' => 'Créditos vigentes', 'detail' => 'sistema ' . $yes(!$analyst['has_credits']) . ' → analista ' . $yes((bool) $analyst['has_credits']), 'note' => true];
    if (in_array('vacancy', $overrides, true)) $items[] = ['key' => 'vacancy', 'label' => 'Probabilidad de desocupación', 'detail' => 'sistema ' . $evaluation['vacancy_signal']['level'] . ' → analista ' . $evaluation['vacancy'], 'note' => true];
    $suggested = $evaluation['suggested'];
    if (abs((float) $conditions['base_rate'] - (float) $suggested['rate']) > 1e-7) $items[] = ['key' => 'tasa', 'label' => 'Tasa', 'detail' => 'sugerida ' . $percent((float) $suggested['rate']) . ' → ' . $percent((float) $conditions['base_rate']) . ' mensual', 'note' => true];
    // El descuento según política lo decide el analista: no exige justificación, pero queda registrado con la decisión.
    if ((float) $conditions['rate_discount'] > 0) $items[] = ['key' => 'descuento', 'label' => 'Descuento según política', 'detail' => self::discountText((float) $conditions['rate_discount'], (float) $conditions['base_rate'], (float) $conditions['rate']), 'note' => false];
    if (abs((float) $conditions['amount'] - (float) $suggested['amount']) >= 1) $items[] = ['key' => 'valor', 'label' => 'Valor', 'detail' => 'sugerido ' . $money((float) $suggested['amount']) . ' → ' . $money((float) $conditions['amount']), 'note' => false];
    if ((int) $conditions['term'] !== (int) $suggested['term']) $items[] = ['key' => 'plazo', 'label' => 'Plazo', 'detail' => 'sugerido ' . (int) $suggested['term'] . ' → ' . (int) $conditions['term'] . ' meses', 'note' => false];
    if ($endTs !== $storedEndTs) $items[] = ['key' => 'fecha_fin', 'label' => 'Fecha fin del contrato', 'detail' => ($storedEndTs > 0 ? date('d/m/Y', $storedEndTs) : 'sin fecha') . ' → ' . ($endTs > 0 ? date('d/m/Y', $endTs) : 'sin fecha'), 'note' => false];
    return $items;
  }

  /**
   * Plazo de una solicitud manual: hasta el plazo máximo del preaprobado (cuotas antes del fin del contrato más largo, sin pasar del
   * tope). Si sus contratos no dan cuotas se permite hasta el tope, para que el analista revise la fecha fin.
   */
  public function requestTermLimit(array $preapproval): int
  {
    return (int) $preapproval['max_term'] > 0 ? (int) $preapproval['max_term'] : (int) ($preapproval['fallback_term'] ?? OwnerCreditCalculator::fallbackTerm($this->config()));
  }

  /** @param array<string,mixed>|null $repairContract crédito del inmueble: ese contrato cuenta aunque no salga por el documento */
  private function assertRequestTerm(int $term, string $document, ?array $repairContract = null): void
  {
    if ($repairContract !== null) {
      $limit = $this->requestTermLimit($this->repairTerm($repairContract, $document));
      if ($term > $limit) throw new \DomainException('El plazo solicitado (' . $term . ' meses) supera el máximo de ' . $limit . ' cuotas del propietario. Corrige el plazo.');
      return;
    }
    try {
      $portfolio = $this->ownerPortfolio($document);
    } catch (\InvalidArgumentException) {
      return;
    }
    if ($portfolio === []) return;
    $limit = $this->requestTermLimit(OwnerCreditCalculator::preapproval($portfolio, $this->config()));
    if ($term > $limit) throw new \DomainException('El plazo solicitado (' . $term . ' meses) supera el máximo de ' . $limit . ' cuotas del propietario. Corrige el plazo.');
  }

  /**
   * Probabilidad de desocupación sugerida con el seguimiento de renovación de los contratos: una no prórroga o
   * terminación respondida dentro del término deja la renovación en 0 % (desocupación del 100 %). Decide el contrato
   * principal (el primero); los demás en riesgo alto se avisan. Renovación < 50 % → Alta, < 80 % → Media, ≥ 80 % o
   * "no salida" reportada → Baja. Sin seguimiento del ciclo vigente se sugiere Baja.
   * @param list<array<string,mixed>> $contracts id, contrato, end_ts
   * @return array{level:string,reason:string,alerts:list<string>}
   */
  public function vacancySignal(array $contracts): array
  {
    $result = ['level' => 'Baja', 'reason' => 'Sin seguimiento de renovación del contrato principal: se sugiere Baja.', 'alerts' => []];
    $table = $this->db->table('scm_contract_renewal');
    $ids = array_values(array_filter(array_map(static fn(array $row): int => (int) $row['id'], $contracts)));
    if ($ids === [] || !$this->schema->tableExists($table)) return $result;
    $states = [];
    foreach ($this->db->getResults("SELECT `contract_id`, `end_ts`, `probability`, `no_exit` FROM `{$table}` WHERE `contract_id` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) $states[(int) $row['contract_id']] = $row;
    foreach (array_values($contracts) as $index => $contract) {
      $state = $states[(int) $contract['id']] ?? null;
      // La probabilidad es del ciclo de la fecha fin vigente: la de un ciclo anterior ya no cuenta.
      if ($state === null || (int) $state['end_ts'] !== (int) ($contract['end_ts'] ?? 0)) continue;
      $probability = $state['probability'] === null || $state['probability'] === '' ? null : (float) $state['probability'];
      if ((int) $state['no_exit'] === 1) {
        [$level, $why] = ['Baja', 'el arrendatario reportó que no sale'];
      } elseif ($probability === null) {
        continue;
      } else {
        $percent = rtrim(rtrim(number_format($probability, 2, ',', ''), '0'), ',') . ' %';
        $case = $probability <= 0 ? $this->withinTermCase((int) $contract['id']) : '';
        $level = $probability < 50 ? 'Alta' : ($probability < 80 ? 'Media' : 'Baja');
        $why = 'renovación ' . $percent . ($case !== '' ? ' (no prórroga o terminación respondida dentro del término, caso #' . $case . ')' : '');
      }
      if ($index === 0) {
        $result['level'] = $level;
        $result['reason'] = $level . ': contrato #' . $contract['contrato'] . ' con ' . $why . '.';
      } elseif ($level === 'Alta') {
        $result['alerts'][] = 'Contrato #' . $contract['contrato'] . ' con ' . $why . ': su parte de la cuota deja de descontarse en su fecha fin.';
      }
    }
    return $result;
  }

  /** Caso de la última respuesta dentro del término que dejó la renovación del contrato en 0 %. */
  private function withinTermCase(int $contractId): string
  {
    $table = $this->db->table('scm_contract_renewal_events');
    if (!$this->schema->tableExists($table)) return '';
    foreach ($this->db->getResults("SELECT `details_json` FROM `{$table}` WHERE `contract_id` = ? AND `action` = 'renewal_saved' ORDER BY `id` DESC LIMIT 10", [$contractId]) as $row) {
      $details = json_decode((string) $row['details_json'], true);
      if (is_array($details) && ($details['term'] ?? '') === 'dentro') return (string) ($details['case_number'] ?? '');
    }
    return '';
  }

  /**
   * Revisión previa que ve quien registra la solicitud: las reglas del liquidador que no dependen del valor pedido.
   * @param list<array<string,mixed>> $rows ownerPortfolio() @param array<string,mixed> $preapproval
   * @return list<array{label:string,ok:bool,detail:string}>
   */
  public function requestChecks(array $rows, array $preapproval): array
  {
    if ($rows === []) return [];
    $minMonths = (int) $this->config()['min_remaining_months'];
    $money = static fn(float $value): string => '$' . number_format($value, 0, ',', '.');
    $active = array_filter($rows, static fn(array $row): bool => strtolower(trim((string) $row['estado'])) === 'entregado');
    $siniestrados = array_map(static fn(array $row): string => '#' . $row['contrato'], array_filter($rows, static fn(array $row): bool => !empty($row['siniestrado'])));
    $longest = $rows[0];
    $outstanding = (float) ($preapproval['outstanding'] ?? 0);
    $vacancy = $this->vacancySignal($rows);
    return [
      ['label' => 'Contrato activo', 'ok' => $active !== [], 'detail' => count($active) . ' de ' . count($rows) . ' contrato' . (count($rows) === 1 ? '' : 's') . ' Entregado.'],
      ['label' => 'Contrato no próximo a vencer', 'ok' => (int) $longest['max_months'] >= $minMonths && (int) $longest['max_months'] > 0, 'detail' => 'El más largo (#' . $longest['contrato'] . ') tiene ' . (int) $longest['max_months'] . ' meses de vigencia. Mínimo: ' . $minMonths . '.'],
      // Sin valor aún no hay plan de descuento: aquí solo incumple el principal; los demás se revisan al simular.
      ['label' => 'Sin siniestro', 'ok' => empty($rows[0]['siniestrado']), 'detail' => $siniestrados === [] ? 'Ningún contrato marcado como siniestrado por Cartera.' : (empty($rows[0]['siniestrado']) ? 'Aviso: Cartera marcó como siniestrado ' . implode(', ', $siniestrados) . '. Solo incumple si paga cuotas del crédito; se revisa al simular.' : 'Cartera marcó como siniestrado el contrato principal #' . $rows[0]['contrato'] . '.')],
      ['label' => 'Sin créditos vigentes', 'ok' => $outstanding < 0.5, 'detail' => $outstanding < 0.5 ? 'No tiene créditos aprobados en el sistema.' : 'Debe ' . $money($outstanding) . ' de créditos vigentes; queda disponible ' . $money((float) ($preapproval['available'] ?? 0)) . '.'],
      ['label' => 'Plazo disponible', 'ok' => (int) ($preapproval['max_term'] ?? 0) > 0, 'detail' => 'Hasta ' . (int) ($preapproval['max_term'] ?? 0) . ' cuotas.'],
      ['label' => 'Probabilidad de desocupación', 'ok' => $vacancy['level'] !== 'Alta' && $vacancy['alerts'] === [], 'detail' => trim($vacancy['reason'] . ' ' . implode(' ', $vacancy['alerts']))],
    ];
  }

  /** Propietarios del contrato principal para elegir a quién es el crédito, marcando el actual. @return list<array<string,mixed>> */
  private function ownerChoices(array $credit): array
  {
    $document = self::document((string) ($credit['owner_document'] ?? ''));
    $owners = $this->contractOwners((int) $credit['contract_id']);
    $current = '';
    foreach ($owners as $owner) if ($document !== '' && self::document($owner['document']) === $document) $current = $owner['key'];
    if ($current === '') foreach ($owners as $owner) if ($owner['owner_id'] === (string) $credit['owner_id'] && $owner['name'] === (string) $credit['owner_name']) $current = $owner['key'];
    return array_map(static fn(array $owner): array => array_intersect_key($owner, array_flip(['key', 'name', 'document'])) + ['current' => $owner['key'] === $current], $owners);
  }

  /** Solicitud pendiente guardada sin documento (contrato sin mandato): se completa desde la ficha del propietario. */
  private function fillOwnerDocument(array $credit): array
  {
    $document = $this->ownerDocument(['owner_id' => (string) $credit['owner_id'], 'document' => ''], $this->contractById((int) $credit['contract_id']) ?? []);
    if ($document === '') return $credit;
    $this->db->update($this->table(), $this->schema->filterTableData($this->table(), ['owner_document' => mb_substr($document, 0, 40)]), ['id' => (int) $credit['id']]);
    return ['owner_document' => $document] + $credit;
  }

  /**
   * Documento del beneficiario: el del mandato o, si falta, el de su ficha de propietario o (si es el propietario
   * principal) el del contrato. Sin documento el crédito no se restaría del cupo de la persona.
   * @param array<string,string>|null $owner
   */
  private function ownerDocument(?array $owner, array $contract): string
  {
    $document = trim((string) ($owner['document'] ?? ''));
    if ($document !== '') return $document;
    $ownerId = trim((string) ($owner['owner_id'] ?? ($contract['id_propietario'] ?? '')));
    $table = $this->db->table('jet_cct_propietarios');
    if ($ownerId !== '' && !str_starts_with($ownerId, 'doc:') && $this->schema->tableExists($table)) {
      $columns = array_values(array_filter(['documento', 'documento_juridico'], fn(string $column): bool => $this->schema->columnExists($table, $column)));
      $ids = array_values(array_filter(['_ID', 'id_propietario'], fn(string $column): bool => $this->schema->columnExists($table, $column)));
      if ($columns !== [] && $ids !== []) {
        $row = $this->db->getRow('SELECT `' . implode('`, `', $columns) . "` FROM `{$table}` WHERE " . implode(' OR ', array_map(static fn(string $column): string => "`{$column}` = ?", $ids)) . ' LIMIT 1', array_fill(0, count($ids), $ownerId));
        foreach ($columns as $column) if (is_array($row) && trim((string) ($row[$column] ?? '')) !== '') return trim((string) $row[$column]);
      }
    }
    return $ownerId === '' || $ownerId === (string) ($contract['id_propietario'] ?? '') ? trim((string) ($contract['documento_propietario'] ?? '')) : '';
  }

  /**
   * Contratos de los que se puede descontar la cuota: los guardados al aprobar o, mientras se evalúa, el contrato
   * principal y los demás contratos del propietario. El estado se lee del contrato: si ya no está Entregado o Por
   * entregar, deja de cubrir cuotas y su parte pasa a los demás.
   * @return list<array{id:int,contrato:string,inmueble:string,net_income:float,end_ts:int,estado:string}>
   */
  private function discountSources(array $credit, array $contract, array $evaluation, int $endTs): array
  {
    $stored = (int) $credit['id'] > 0 && in_array($credit['status'], ['aprobado', 'pagado'], true) ? $this->storedSources((int) $credit['id']) : [];
    if ($stored !== []) {
      return array_map(function (array $row): array {
        $current = $this->contractById((int) $row['contract_id']) ?? [];
        return ['id' => (int) $row['contract_id'], 'contrato' => (string) $row['contract_code'], 'inmueble' => (string) $row['property'], 'net_income' => (float) $row['net_income'], 'end_ts' => (int) $row['end_ts'], 'estado' => (string) ($current['estado'] ?? '')];
      }, $stored);
    }
    $sources = [[
      'id' => (int) $credit['contract_id'], 'contrato' => (string) ($contract['contrato'] ?? $credit['contract_code']), 'inmueble' => (string) $credit['property'],
      // De cada contrato se descuenta solo la parte de la persona (en reparaciones, el 100 %).
      'net_income' => (float) ($evaluation['attributable_income'] ?? $evaluation['net_income']), 'end_ts' => $endTs, 'estado' => (string) ($contract['estado'] ?? ''),
    ]];
    foreach ($evaluation['other_contracts'] ?? [] as $row) {
      $sources[] = [
        'id' => (int) $row['id'], 'contrato' => (string) $row['contrato'], 'inmueble' => (string) $row['inmueble'], 'net_income' => (float) $row['net_income'],
        'end_ts' => (int) ($row['end_ts'] ?? 0) ?: self::timestamp(str_replace('/', '-', (string) ($row['fin'] ?? ''))), 'estado' => (string) ($row['estado'] ?? ''),
      ];
    }
    return $sources;
  }

  /** Cuotas del plazo que vencen antes del fin del contrato (o antes de hoy, si el contrato ya no está vigente). */
  private function coveredInstallments(array $source, int $firstPaymentTs, int $term): int
  {
    $end = (int) $source['end_ts'];
    if (!in_array(strtolower(trim((string) $source['estado'])), ['entregado', 'por entregar'], true)) $end = $end > 0 ? min($end, time()) : time();
    $covered = 0;
    for ($number = 1; $number <= $term; $number++) {
      if (self::installmentTs($firstPaymentTs, $number) > $end) break;
      $covered++;
    }
    return $covered;
  }

  /** @return list<array<string,mixed>> */
  private function storedSources(int $creditId): array
  {
    return array_values($this->db->getResults("SELECT * FROM `{$this->sourcesTable()}` WHERE `credit_id` = ? ORDER BY `is_primary` DESC, `id` ASC", [$creditId]));
  }

  /** @param list<array<string,mixed>> $sources */
  private function saveSources(int $creditId, int $primaryId, array $sources): void
  {
    $this->db->delete($this->sourcesTable(), ['credit_id' => $creditId]);
    foreach ($sources as $source) {
      $this->db->insert($this->sourcesTable(), [
        'credit_id' => $creditId, 'contract_id' => (int) $source['id'], 'contract_code' => mb_substr((string) $source['contrato'], 0, 60), 'property' => mb_substr((string) $source['inmueble'], 0, 60),
        'net_income' => round((float) $source['net_income'], 2), 'end_ts' => (int) $source['end_ts'] ?: null, 'is_primary' => (int) $source['id'] === $primaryId ? 1 : 0, 'created_at' => time(),
      ]);
    }
  }

  /** Saldo de capital estimado según las cuotas vencidas desde la primera fecha de pago. */
  public function balance(array $credit): float
  {
    $schedule = OwnerCreditCoverage::plan((float) $credit['approved_amount'], (float) $credit['approved_rate'], (int) $credit['approved_term'])['rows'];
    $first = (int) ($credit['first_payment_ts'] ?? 0);
    if ($first <= 0 || time() < $first) return (float) $credit['approved_amount'];
    $paid = 0;
    while ($paid < count($schedule) && self::installmentTs($first, $paid + 1) <= time()) $paid++;
    return $paid >= count($schedule) ? 0.0 : (float) $schedule[$paid - 1]['saldo'];
  }

  /**
   * Guarda en el contrato la fecha fin corregida en el liquidador; se llama al aprobar o rechazar (y al crear
   * un crédito manual). Queda en el historial del crédito, del caso, del contrato y del inmueble.
   */
  private function saveContractEnd(array $credit, int $ts, array $actor): void
  {
    $contract = $this->contractById((int) $credit['contract_id']);
    if ($contract === null) throw new \DomainException('El crédito no tiene contrato vinculado.');
    $previous = self::timestamp($contract['fin_contrato'] ?? '');
    $start = self::timestamp($contract['inicio_contrato'] ?? '');
    if ($start > 0 && $ts <= $start) throw new \DomainException('La fecha fin debe ser posterior al inicio del contrato (' . date('d/m/Y', $start) . ').');
    if ($previous === $ts) return;
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    $this->db->update($table, $this->schema->filterTableData($table, ['fin_contrato' => (string) $ts, 'cct_modified' => date('Y-m-d H:i:s')]), ['_ID' => (int) $contract['_ID']]);
    $change = ($previous > 0 ? date('d/m/Y', $previous) : 'sin fecha') . ' → ' . date('d/m/Y', $ts);
    $this->event((int) $credit['id'], 'fecha_fin', $actor, ['nota' => 'Fecha fin del contrato: ' . $change]);
    $this->recordHistories($credit, 'Actualización de fecha fin', 'Fecha fin del contrato #' . ($contract['contrato'] ?? $credit['contract_code']) . ' actualizada desde el liquidador de créditos (crédito #' . $credit['id'] . '): ' . $change . '.', $actor);
  }

  /** @param array<string,mixed> $evaluation */
  private static function termMessage(int $term, array $evaluation): string
  {
    return 'El plazo solicitado (' . $term . ' meses) no puede superar el máximo de ' . $evaluation['term_limit'] . ' meses (' . self::termBasis($evaluation) . '). Corrige el plazo o la fecha fin.';
  }

  /** "9 cuotas vencen antes del fin del contrato más largo, el 30/09/2027". @param array<string,mixed> $evaluation */
  public static function termBasis(array $evaluation): string
  {
    // Los créditos decididos antes del calendario de cobertura no guardaron la base: se describe con sus meses.
    return (string) ($evaluation['term_basis'] ?? ((int) ($evaluation['longest_months'] ?? 0) . ' meses de vigencia del contrato'));
  }

  private static function formatMoney(float $value): string
  {
    return '$' . number_format($value, 0, ',', '.');
  }

  /** Fecha del formulario (AAAA-MM-DD) a la medianoche, como se guarda fin_contrato. */
  private static function dateInput($value): int
  {
    $text = trim((string) $value);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 ? (int) (strtotime($text . ' 00:00:00') ?: 0) : 0;
  }

  /** @return array<string,mixed>|null */
  public function byQuote(int $quoteId): ?array
  {
    if ($quoteId <= 0) return null;
    $row = $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `quote_id` = ? LIMIT 1", [$quoteId]);
    return is_array($row) ? $row : null;
  }

  /** Estado del crédito por cotización, para las tarjetas. @param list<int> $quoteIds @return array<int,string> */
  public function statusesForQuotes(array $quoteIds): array
  {
    $ids = array_values(array_filter(array_map('intval', $quoteIds)));
    if ($ids === []) return [];
    try {
      $this->ensureSchema();
      $rows = $this->db->getResults("SELECT `quote_id`, `status` FROM `{$this->table()}` WHERE `quote_id` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
    } catch (\Throwable $error) {
      error_log('[owner-credit-status] ' . $error->getMessage());
      return [];
    }
    $map = [];
    foreach ($rows as $row) $map[(int) $row['quote_id']] = (string) $row['status'];
    return $map;
  }

  private function createFromQuote(int $quoteId, array $actor, int $requestedTerm = 0): int
  {
    $quote = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_cotizacion_mantenimiento')}` WHERE `_ID` = ? LIMIT 1", [$quoteId]);
    if (!is_array($quote)) return 0;
    $contract = $this->contractById((int) ($quote['id_contrato'] ?? 0)) ?? $this->contractByRef((string) ($quote['contrato'] ?? ''));
    if ($contract === null) return 0;
    // Plazo: el elegido al responder o, si no se eligió, el máximo del propietario (cuotas antes del fin de su contrato
    // más largo − margen). Como antes, sin documento del propietario queda en 0 hasta que alguien lo escriba.
    $term = $requestedTerm;
    $document = $this->ownerDocument($this->contractOwners((int) $contract['_ID'])[0] ?? null, $contract);
    if ($term <= 0 && $document !== '') $term = (int) $this->repairTerm($contract, $document)['max_term'];
    return $this->insertCredit($contract, $quoteId, (string) ($quote['id_ticket'] ?? ''), self::money($quote['total'] ?? ''), OwnerCreditSettings::REPAIR_PURPOSE, $actor, $term);
  }

  /** @param array<string,string>|null $owner beneficiario elegido (contractOwners); sin él, el propietario del contrato */
  private function insertCredit(array $contract, ?int $quoteId, string $ticketId, float $amount, string $purpose, array $actor, int $term = 0, ?array $owner = null, string $beneficiaryType = 'propietario'): int
  {
    $this->db->insert($this->table(), $this->schema->filterTableData($this->table(), $this->creditRow($contract, $quoteId, $ticketId, $amount, $purpose, $actor, $term, $owner, $beneficiaryType)));
    $id = (int) $this->db->lastInsertId();
    $this->event($id, 'solicitado', $actor, ['cotizacion' => $quoteId, 'valor' => $amount]);
    $this->recordRequestHistory($id, $actor, false);
    return $id;
  }

  /** Fila de una solicitud nueva (también la de una simulación, que no se guarda). @return array<string,mixed> */
  private function creditRow(array $contract, ?int $quoteId, string $ticketId, float $amount, string $purpose, array $actor, int $term, ?array $owner, string $beneficiaryType): array
  {
    $owner ??= $this->contractOwners((int) ($contract['_ID'] ?? 0))[0] ?? null;
    // Plazo: el que escribió el funcionario o, desde una cotización, el máximo del propietario (0 si no se pudo calcular).
    $income = $this->defaultIncome($contract);
    $now = time();
    $phone = $owner !== null ? $owner['phone'] : self::phone((string) ($contract['celular_propietario'] ?? ''), (string) ($contract['indicativo_propietario'] ?? ''));
    return [
      'quote_id' => $quoteId, 'ticket_id' => $ticketId,
      'contract_id' => (int) ($contract['_ID'] ?? 0), 'contract_code' => (string) ($contract['contrato'] ?? ''),
      'property' => (string) ($contract['inmueble'] ?? $contract['id_inmueble'] ?? ''), 'address' => mb_substr((string) ($contract['direccion'] ?? ''), 0, 255),
      'owner_id' => $owner !== null ? $owner['owner_id'] : (string) ($contract['id_propietario'] ?? ''),
      'owner_name' => mb_substr($owner !== null ? $owner['name'] : (string) ($contract['propietario'] ?? ''), 0, 190),
      'owner_email' => mb_substr($owner !== null ? $owner['email'] : trim((string) ($contract['correo_propietario'] ?? '')), 0, 190),
      'owner_phone' => mb_substr($phone, 0, 40), 'owner_document' => mb_substr($this->ownerDocument($owner, $contract), 0, 40),
      'beneficiary_type' => $beneficiaryType,
      'purpose' => $purpose, 'status' => 'pendiente', 'requested_amount' => round($amount, 2), 'requested_term' => $term,
      'vacancy' => 'Baja', 'gross_income' => $income['gross'], 'deductions_json' => json_encode($income['deductions'], JSON_THROW_ON_ERROR),
      'created_by_id' => (string) ($actor['employee_id'] ?? ''), 'created_by_name' => (string) ($actor['name'] ?? ''),
      'created_at' => $now, 'updated_at' => $now,
    ];
  }

  /** La solicitud (o su reapertura) también queda en los historiales del caso, del contrato y del inmueble. */
  private function recordRequestHistory(int $id, array $actor, bool $reopened): void
  {
    $credit = $this->find($id);
    if ($credit === null) return;
    $message = 'Crédito #' . $id . ($reopened ? ' reabierto' : ' solicitado') . ' por el propietario ' . $credit['owner_name'] . ': $'
      . number_format((float) $credit['requested_amount'], 0, ',', '.')
      . ((int) $credit['quote_id'] > 0 ? ' para la cotización #' . (int) $credit['quote_id'] : '')
      . '. Pendiente de evaluar en el liquidador.';
    $this->recordHistories($credit, 'Solicitud de crédito', $message, $actor);
  }

  /**
   * Ingreso del propietario: canon del contrato y descuentos del contrato de mandato (comisión con IVA,
   * garantía y póliza de servicios públicos). Sin mandato se descuenta el porcentaje configurado del canon;
   * el funcionario puede corregirlos en el liquidador.
   * @return array{gross:float,deductions:array<string,float>,source:string}
   */
  public function defaultIncome(array $contract): array
  {
    $canon = self::money($contract['valor_canon'] ?? '');
    $letterCanon = $this->increasedCanon($contract);
    $canonNote = '';
    if ($letterCanon > $canon) {
      $canonNote = ' Canon con el aumento de la carta #' . (int) $contract['id_carta_aumento_canon'] . ' ($' . number_format($letterCanon, 0, ',', '.') . '; el contrato dice $' . number_format($canon, 0, ',', '.') . ').';
      $canon = $letterCanon;
    }
    $deductions = array_fill_keys(array_keys(self::DEDUCTIONS), 0.0);
    $mandateId = (int) ($contract['id_contrato_mandato'] ?? 0);
    $mandateTable = $this->db->table('jet_cct_contrato_mandato');
    $mandate = $mandateId > 0 && $this->schema->tableExists($mandateTable)
      ? $this->db->getRow("SELECT * FROM `{$mandateTable}` WHERE `_ID` = ? LIMIT 1", [$mandateId])
      : null;
    if (is_array($mandate) && self::money($mandate['total_comision'] ?? '') > 0) {
      $deductions['comision'] = self::money($mandate['total_comision'] ?? '');
      $deductions['garantia'] = self::isYes($mandate['incluye_garantia'] ?? '') ? self::money($mandate['precio_mes_garantia'] ?? '') : 0.0;
      $deductions['poliza_servicios'] = self::isYes($mandate['incluye_garantia_servicios'] ?? '') ? self::money($mandate['precio_mes_servicios'] ?? '') : 0.0;
      return ['gross' => $canon, 'deductions' => $deductions, 'source' => self::leaseLabel($contract) . ': comisión, garantía y póliza según su contrato de mandato.' . $canonNote];
    }
    // Sin mandato (o sin comisión registrada) se descuenta un porcentaje fijo del canon, configurable (15 % por defecto).
    $percent = (float) $this->config()['no_mandate_deduction'];
    $deductions['otros'] = round($canon * $percent);
    return ['gross' => $canon, 'deductions' => $deductions, 'source' => 'Estimado: el contrato no tiene mandato con comisión registrada; se descuenta el ' . rtrim(rtrim(number_format($percent * 100, 2, ',', ''), '0'), ',') . ' % del canon. Corrige los descuentos si conoces los valores reales.' . $canonNote];
  }

  /** "Contrato de arrendamiento #817 · inmueble 10420" */
  private static function leaseLabel(array $contract): string
  {
    $property = trim((string) ($contract['inmueble'] ?? $contract['id_inmueble'] ?? ''));
    return 'Contrato de arrendamiento #' . trim((string) ($contract['contrato'] ?? '')) . ($property !== '' ? ' · inmueble ' . $property : '');
  }

  /**
   * Descuentos que se calculan sobre el canon (comisión con IVA, garantía y, sin mandato, el % estimado): si el
   * analista ajusta el canon se escalan en la misma proporción. La póliza de servicios no depende del canon.
   */
  public const CANON_DEDUCTIONS = ['comision', 'garantia', 'otros'];

  /** Descuentos sugeridos para un canon distinto al del contrato. @param array{gross:float,deductions:array<string,float>} $defaults @return array<string,float> */
  public static function scaledDeductions(array $defaults, float $gross): array
  {
    $base = (float) $defaults['gross'];
    $out = $defaults['deductions'];
    if ($base <= 0) return $out;
    foreach (self::CANON_DEDUCTIONS as $key) $out[$key] = round((float) ($out[$key] ?? 0) * $gross / $base);
    return $out;
  }

  /** Canon de la última carta de aumento de canon del contrato (0 si no hay). */
  private function increasedCanon(array $contract): float
  {
    $letterId = (int) ($contract['id_carta_aumento_canon'] ?? 0);
    $table = $this->db->table('jet_cct_cartas_aumento');
    if ($letterId <= 0 || !$this->schema->tableExists($table) || !$this->schema->columnExists($table, 'canon')) return 0.0;
    return self::money($this->db->getVar("SELECT `canon` FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$letterId]) ?? '');
  }

  /** @return list<array{key:string,label:string,ok:bool,detail:string}> */
  /** @param list<array{from:int,to:int,parts:list<array<string,mixed>>,direct:float}> $plan */
  /**
   * @param list<array<string,mixed>> $all contrato principal y demás contratos de la persona
   * @param array<string,mixed> $preapproval cupo disponible = tope − saldo de los créditos vigentes de la persona
   */
  private function policies(array $all, array $evaluation, array $settings, float $amount, int $term, float $rate, float $payment, array $plan, array $preapproval): array
  {
    $minMonths = (int) $settings['min_remaining_months'];
    $money = static fn(float $value): string => '$' . number_format($value, 0, ',', '.');
    $available = (float) $preapproval['available'];
    $others = $preapproval['credits'];
    $analyst = $evaluation['analyst'];
    $credits = implode(', ', array_map(static fn(int $id): string => '#' . $id, $others));
    $active = array_filter($all, static fn(array $row): bool => strtolower(trim((string) $row['estado'])) === 'entregado');
    $longest = $all[0];
    foreach ($all as $row) if ((int) $row['max_months'] > (int) $longest['max_months']) $longest = $row;
    $siniestrados = implode(', ', $analyst['siniestrados']);
    $direct = array_values(array_filter($plan, static fn(array $segment): bool => $segment['direct'] >= 0.5));
    $contractsUsed = [];
    foreach ($plan as $segment) foreach ($segment['parts'] as $part) $contractsUsed['#' . $part['contrato']] = true;
    // El siniestro solo incumple en el contrato principal o en los que pagan cuotas; en los demás es un aviso.
    $paying = array_keys($contractsUsed + ['#' . $all[0]['contrato'] => true]);
    $siniestroRisk = array_values(array_intersect($analyst['siniestrados'], $paying));
    $siniestroOk = !$analyst['siniestro'] || ($analyst['siniestrados'] !== [] && $siniestroRisk === []);
    $siniestroDetail = match (true) {
      !$analyst['siniestro'] => $siniestrados !== '' ? 'Cartera marcó como siniestrado ' . $siniestrados . ', pero el analista indicó que no (verificado con Cartera).' : 'Sin siniestro registrado en ' . (count($all) > 1 ? 'ninguno de sus ' . count($all) . ' contratos' : 'cartera') . '; por verificar con Cartera.',
      $analyst['siniestrados'] === [] => 'El analista indicó que hay un siniestro.',
      $siniestroRisk !== [] => 'Cartera marcó como siniestrado ' . implode(', ', $siniestroRisk) . ', que ' . (count($siniestroRisk) === 1 ? 'es el contrato principal o paga' : 'son el contrato principal o pagan') . ' cuotas de este crédito.',
      default => 'Aviso: Cartera marcó como siniestrado ' . $siniestrados . ', pero no es el contrato principal ni paga cuotas de este crédito' . ($contractsUsed !== [] ? ' (se descuentan de ' . implode(', ', array_keys($contractsUsed)) . ')' : '') . '.',
    };
    $creditsDetail = match (true) {
      !$analyst['has_credits'] && $others !== [] => 'El analista indicó que no tiene créditos vigentes (el sistema registra ' . $credits . ' por ' . $money((float) $preapproval['system_outstanding']) . '); cupo disponible ' . $money($available) . '.',
      !$analyst['has_credits'] => 'Sin créditos vigentes: cupo disponible ' . $money($available) . '.',
      $others === [] => 'El analista indicó créditos vigentes por fuera del sistema; el cupo disponible (' . $money($available) . ') no los descuenta: para aprobar escribe la justificación.',
      default => 'Saldo de créditos vigentes ' . $money((float) $preapproval['outstanding']) . ' (' . $credits . '); cupo disponible ' . $money($available) . '.',
    };
    $percent = static fn(float $value): string => number_format($value * 100, 2, ',', '.') . ' %';
    return [
      ['key' => 'contrato_activo', 'label' => 'Contrato activo', 'ok' => $active !== [], 'detail' => count($all) === 1 ? 'Estado del contrato: ' . ((string) $all[0]['estado'] ?: 'sin contrato') . '.' : count($active) . ' de ' . count($all) . ' contratos Entregado (' . implode(', ', array_map(static fn(array $row): string => '#' . $row['contrato'] . ' ' . ($row['estado'] ?: 'sin estado'), $all)) . ').'],
      ['key' => 'vigencia', 'label' => 'Contrato no próximo a vencer', 'ok' => (int) $evaluation['longest_months'] >= $minMonths && (int) $evaluation['longest_months'] > 0, 'detail' => (int) $evaluation['longest_months'] > 0 ? $evaluation['longest_months'] . ' meses hasta el fin del contrato ' . (count($all) > 1 ? 'más largo, #' . $longest['contrato'] . ' ' : '') . '(' . ($longest['fin'] ?: 'sin fecha') . '). Mínimo: ' . $minMonths . '.' : 'Ningún contrato tiene meses de vigencia.'],
      ['key' => 'plazo', 'label' => 'Plazo dentro de la vigencia', 'ok' => $term > 0 && $term <= (int) ($evaluation['term_limit'] ?? $evaluation['max_months']), 'detail' => 'Plazo ' . $term . ' meses; máximo ' . (int) ($evaluation['term_limit'] ?? $evaluation['max_months']) . ' (' . self::termBasis($evaluation) . ').'],
      ['key' => 'siniestro', 'label' => 'Contrato no siniestrado', 'ok' => $siniestroOk, 'detail' => $siniestroDetail],
      ['key' => 'sin_credito_vigente', 'label' => 'Sin otro crédito vigente', 'ok' => !$analyst['has_credits'], 'detail' => match (true) {
        $analyst['has_credits'] && $others !== [] => 'Tiene crédito vigente ' . $credits . ' con saldo de ' . $money((float) $preapproval['outstanding']) . ': para aprobar otro escribe la justificación.',
        $analyst['has_credits'] => 'El analista indicó créditos vigentes por fuera del sistema: para aprobar escribe la justificación.',
        $others !== [] => 'El analista indicó que no tiene créditos vigentes, aunque el sistema registra ' . $credits . '.',
        default => 'No tiene otros créditos vigentes.',
      }],
      ['key' => 'prestamos', 'label' => 'Valor dentro del cupo disponible', 'ok' => $amount <= $available + 0.5 && !($analyst['has_credits'] && $others === []), 'detail' => $creditsDetail],
      ['key' => 'monto', 'label' => 'Valor dentro del tope', 'ok' => $amount > 0 && $amount <= $evaluation['max_amount'] + 0.5, 'detail' => $money($amount) . ' de un tope de ' . $money($evaluation['max_amount']) . ' (' . (int) $settings['income_months'] . ' × ingreso neto' . (($evaluation['other_contracts'] ?? []) !== [] ? ' de ' . (count($evaluation['other_contracts']) + 1) . ' contratos, ' . $money($evaluation['total_net_income']) : '') . ').'],
      ['key' => 'tasa_minima', 'label' => 'Tasa dentro del descuento máximo', 'ok' => $rate >= (float) $evaluation['policy_rate'] - 1e-9, 'detail' => 'Tasa ' . $percent($rate) . ' mensual; referencia ' . $percent((float) $settings['reference_rate']) . ' con descuento máximo de ' . $percent((float) $settings['policy_discount']) . ' = mínimo ' . $percent((float) $evaluation['policy_rate']) . '.'],
      ['key' => 'usura', 'label' => 'Tasa por debajo de la usura', 'ok' => $rate <= $evaluation['usury_monthly_legal'] + 1e-9, 'detail' => 'Tasa ' . $percent($rate) . ' mes vencido (' . $percent((1 + $rate) ** 12 - 1) . ' E.A.); usura ' . $percent((float) $settings['usury_annual']) . ' E.A. = ' . $percent($evaluation['usury_monthly_legal']) . ' mensual' . ((string) $settings['usury_updated_at'] !== '' ? ', vigente desde ' . date('d/m/Y', (int) strtotime((string) $settings['usury_updated_at'])) : '') . '.'],
      self::coveragePolicy($evaluation['coverage'] ?? null, $payment, $direct === [] ? array_keys($contractsUsed) : []),
      self::sharePolicy($all, $evaluation['share'] ?? null),
    ];
  }

  /**
   * Porcentaje de participación registrado: incumple (se aprueba con justificación) si en algún contrato que suma al
   * cupo la parte de la persona salió en partes iguales porque falta el %. El crédito del inmueble usa el 100 % de su contrato.
   * @param list<array<string,mixed>> $all contrato principal y demás contratos @param array<string,mixed>|null $share creditShare()
   * @return array{key:string,label:string,ok:bool,detail:string}
   */
  public static function sharePolicy(array $all, ?array $share): array
  {
    $policy = ['key' => 'participacion', 'label' => 'Porcentaje de participación registrado'];
    $mode = (string) ($share['mode'] ?? 'historico');
    if ($mode === 'historico') return $policy + ['ok' => true, 'detail' => 'Crédito decidido antes de registrar la participación: se evaluó con el 100 % del contrato.'];
    if ($mode === 'reparaciones') {
      $owners = (array) ($share['owners'] ?? []);
      $names = implode(', ', array_map(static fn(array $owner): string => (string) $owner['name'], $owners));
      return $policy + ['ok' => true, 'detail' => 'Crédito del inmueble: se usa el 100 % del ingreso del contrato del inmueble, más los demás contratos del propietario,' . (count($owners) > 1 ? ' y firman los ' . count($owners) . ' copropietarios (' . $names . ')' : '') . '.'];
    }
    $missing = [];
    $shown = [];
    foreach ($all as $row) {
      $source = (string) ($row['share_source'] ?? 'unico');
      $label = '#' . $row['contrato'] . ' ' . ContractCoOwners::percentLabel((float) ($row['share'] ?? 1.0));
      if ($source === 'partes_iguales') $missing[] = $label . ' en partes iguales' . ((string) ($row['share_detail'] ?? '') !== '' ? ' (' . $row['share_detail'] . ')' : '');
      elseif ($source !== 'unico') $shown[] = $label;
    }
    if ($missing !== []) return $policy + ['ok' => false, 'detail' => 'Sin % registrado: ' . implode('; ', $missing) . '. Cárgalo en el mandato o en la hoja de cierre; para aprobar así escribe la justificación.'];
    return $policy + ['ok' => true, 'detail' => $shown === [] ? 'Único propietario: 100 % del ingreso.' : 'Participación del solicitante: ' . implode(', ', $shown) . '.'];
  }

  /**
   * Cobertura de pago (regla de la empresa): en cada vencimiento el ingreso disponible debe alcanzar la cuota por la
   * cobertura mínima. Si no, dice la primera fecha con faltante, qué contrato vence y el mayor plazo que sí cubre.
   * @param array<string,mixed>|null $coverage coverageSummary() @param list<string> $contracts de los que se descuenta
   * @return array{key:string,label:string,ok:bool,detail:string}
   */
  public static function coveragePolicy(?array $coverage, float $payment, array $contracts = []): array
  {
    $money = static fn(float $value): string => '$' . number_format($value, 0, ',', '.');
    $policy = ['key' => 'cuota', 'label' => 'Cuota con cobertura en todas las fechas'];
    if ($payment <= 0) return $policy + ['ok' => false, 'detail' => 'Sin cuota.'];
    if ($coverage === null || empty($coverage['checked'])) return $policy + ['ok' => false, 'detail' => 'El plazo supera las cuotas del calendario que se pueden revisar.'];
    $basis = (float) $coverage['factor'] < 1 || (float) $coverage['min_coverage'] > 1
      ? ' (' . number_format((float) $coverage['factor'] * 100, 0, ',', '.') . ' % del ingreso neto, cobertura mínima ' . number_format((float) $coverage['min_coverage'], 2, ',', '.') . ')' : '';
    if ($coverage['ok']) {
      return $policy + ['ok' => true, 'detail' => 'Las ' . (int) $coverage['term'] . ' cuotas tienen ingreso disponible' . $basis . ($contracts !== [] ? '; se descuentan ' . (count($contracts) === 1 ? 'del contrato ' : 'de los contratos ') . implode(', ', $contracts) : '') . '.'];
    }
    $gap = $coverage['shortfall'];
    $ended = implode(', ', array_map(static fn(array $row): string => '#' . $row['contrato'] . ' (vence ' . date('d/m/Y', (int) $row['end_ts']) . ')', (array) ($gap['bajas'] ?? [])));
    $missing = (float) $gap['faltante_pago'] > 0 ? 'faltan ' . $money((float) $gap['faltante_pago']) . ' para pagarla' : 'la paga, pero faltan ' . $money((float) $gap['faltante_cobertura']) . ' para la cobertura mínima';
    $best = (int) $coverage['best_term'] > 0
      ? 'El mayor plazo con cobertura es ' . (int) $coverage['best_term'] . ' meses, cuota ' . $money((float) $coverage['best_payment']) . '.'
      : 'Ningún plazo cubre todas las cuotas con este valor y estos contratos: no se puede aprobar.';
    return $policy + ['ok' => false, 'detail' => 'El ' . date('d/m/Y', (int) $gap['fecha']) . ' habría ' . $money((float) $gap['disponible']) . ' disponibles frente a una cuota de ' . $money((float) $gap['cuota']) . ': ' . $missing
      . ($ended !== '' ? ' (deja de aportar ' . $ended . ')' : '') . $basis . '. ' . $best];
  }

  /** Otros créditos de la misma persona (documento o id de propietario; sin ninguno, del mismo contrato). @return list<array<string,mixed>> */
  private function ownerCredits(array $credit): array
  {
    $owner = trim((string) $credit['owner_id']);
    $document = self::document((string) ($credit['owner_document'] ?? ''));
    $where = [];
    $args = [];
    if ($document !== '') { $where[] = "UPPER(REPLACE(REPLACE(`owner_document`, '.', ''), ' ', '')) = ?"; $args[] = $document; }
    if ($owner !== '') { $where[] = '`owner_id` = ?'; $args[] = $owner; }
    if ($where === []) { $where[] = '`contract_id` = ?'; $args[] = (int) $credit['contract_id']; }
    $args[] = (int) $credit['id'];
    $rows = $this->db->getResults("SELECT `id`, `status`, `contract_code`, `approved_amount`, `approved_term`, `approved_rate`, `monthly_payment`, `first_payment_ts`, `requested_amount`, `created_at` FROM `{$this->table()}` WHERE (" . implode(' OR ', $where) . ') AND `id` <> ? ORDER BY `id` DESC', $args);
    // Cómo va cada crédito: el saldo y las cuotas salen del plan por fechas, igual que en el listado.
    return array_values(array_map(function (array $row): array {
      if ($row['status'] === 'pagado') return $row + ['balance' => 0.0, 'installments_due' => (int) $row['approved_term']];
      if ($row['status'] !== 'aprobado') return $row;
      $first = (int) $row['first_payment_ts'];
      $due = 0;
      while ($first > 0 && $due < (int) $row['approved_term'] && self::installmentTs($first, $due + 1) <= time()) $due++;
      return $row + ['balance' => $this->balance($row), 'installments_due' => $due];
    }, $rows));
  }

  /** @return list<array<string,mixed>> */
  private function events(int $id): array
  {
    return array_values(array_map(static function (array $row): array {
      $row['details'] = json_decode((string) $row['details_json'], true) ?: [];
      unset($row['details_json']);
      return $row;
    }, $this->db->getResults("SELECT * FROM `{$this->eventsTable()}` WHERE `credit_id` = ? ORDER BY `id` DESC", [$id])));
  }

  private function event(int $id, string $action, array $actor, array $details): void
  {
    $this->db->insert($this->eventsTable(), [
      'credit_id' => $id, 'action' => $action, 'actor_id' => (string) ($actor['employee_id'] ?? ''),
      'actor_name' => (string) ($actor['name'] ?? ''), 'details_json' => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => time(),
    ]);
  }

  private function setStatus(int $id, string $status, array $extra = []): void
  {
    $this->db->update($this->table(), ['status' => $status, 'updated_at' => time()] + $extra, ['id' => $id]);
  }

  private function decisionSummary(array $credit): string
  {
    $money = static fn($value): string => '$' . number_format((float) $value, 0, ',', '.');
    if ($credit['status'] !== 'aprobado') {
      return 'Crédito #' . $credit['id'] . ' rechazado (solicitado ' . $money($credit['requested_amount']) . '). Motivo: ' . $credit['decision_note'];
    }
    $discount = self::rateDiscountOf($credit);
    return 'Crédito #' . $credit['id'] . ' aprobado: ' . $money($credit['approved_amount']) . ' a ' . $credit['approved_term'] . ' meses, tasa '
      . number_format((float) $credit['approved_rate'] * 100, 2, ',', '.') . ' % N.M.V' . ($discount > 0 ? ' (descuento según política de ' . self::discountLabel($discount) . ')' : '') . ', cuota ' . $money($credit['monthly_payment']) . '.'
      . ((int) $credit['policy_override'] === 1 ? ' Aprobado fuera de política: ' . $credit['decision_note'] : ((string) $credit['decision_note'] !== '' ? ' ' . $credit['decision_note'] : ''));
  }

  /** Historial del caso (si viene de una cotización), del contrato y del inmueble. */
  private function recordHistories(array $credit, string $type, string $message, array $actor): void
  {
    $employee = (string) ($actor['employee_id'] ?? '');
    $now = date('Y-m-d H:i:s');
    try {
      $ticketTable = $this->db->table('jet_cct_historial_del_ticket');
      if ((string) $credit['ticket_id'] !== '' && $this->schema->tableExists($ticketTable)) {
        $row = $this->schema->filterTableData($ticketTable, [
          'cct_status' => 'publish', 'cct_author_id' => $employee, 'id_empleado' => $employee, 'cct_created' => $now, 'cct_modified' => $now,
          'fecha' => time(), 'id_ticket' => (string) $credit['ticket_id'], 'id_cotizacion_mantenimiento' => (string) ($credit['quote_id'] ?? ''),
          'nombre' => (string) ($actor['name'] ?? ''), 'respuesta' => $message, 'respuesta_cct_ticket' => $message, 'fue_editada' => 'Si',
        ]);
        if ($row !== []) $this->db->insert($ticketTable, $row);
      }
      $contractTable = $this->db->table('jet_cct_historial_contrato_arrendamiento');
      $contract = $this->contractById((int) $credit['contract_id']);
      if ($contract !== null && $this->schema->tableExists($contractTable)) {
        $row = $this->schema->filterTableData($contractTable, [
          'cct_status' => 'publish', 'cct_author_id' => $employee, 'cct_created' => $now, 'cct_modified' => $now,
          'id_empleado' => $employee, 'funcionario' => (string) ($actor['name'] ?? ''),
          'id_contrato' => (string) $contract['_ID'], 'contrato' => (string) ($contract['contrato'] ?? ''), 'inmueble' => (string) ($contract['inmueble'] ?? ''),
          'id_inmueble' => (string) ($contract['id_inmueble'] ?? ''), 'id_inmueble_data' => (string) ($contract['id_inmueble_data'] ?? ''),
          'fecha' => time(), 'tipo_reporte' => $type, 'observacion' => $message,
        ]);
        if ($row !== []) $this->db->insert($contractTable, $row);
      }
      // La misma gestión queda en el historial del inmueble, indicando el contrato.
      $propertyTable = $this->db->table('jet_cct_historial_del_inmueble');
      if ($contract !== null && $this->schema->tableExists($propertyTable)) {
        $note = 'Contrato #' . trim((string) ($contract['contrato'] ?? $credit['contract_code'])) . ': ' . $message;
        $row = $this->schema->filterTableData($propertyTable, [
          'cct_status' => 'publish', 'cct_author_id' => $employee, 'cct_created' => $now, 'cct_modified' => $now,
          'id_empleado' => $employee, 'funcionario' => (string) ($actor['name'] ?? ''), 'nombre_empleado' => (string) ($actor['name'] ?? ''),
          'id_contrato' => (string) $contract['_ID'], 'contrato' => (string) ($contract['contrato'] ?? ''), 'inmueble' => (string) ($contract['inmueble'] ?? ''),
          'id_inmueble' => (string) ($contract['id_inmueble'] ?? ''), 'id_inmueble_data' => (string) ($contract['id_inmueble_data'] ?? ''),
          'fecha' => time(), 'tipo_reporte' => $type, 'tipo_de_reporte_his' => $type, 'observacion' => $note, 'observacion_his' => $note,
        ]);
        if ($row !== []) $this->db->insert($propertyTable, $row);
      }
    } catch (\Throwable $error) {
      error_log('[owner-credit-history] ' . $error->getMessage());
    }
  }

  /**
   * Aviso de una solicitud nueva (o reabierta) a los funcionarios de su destinación (creditEvent). La que nace al
   * responder una cotización dice además cuál es y quién la respondió.
   * @param array{employee_id?:string,name?:string} $actor quien registró la solicitud o la respuesta de la cotización
   */
  private function notifyRequested(int $id, array $actor = []): void
  {
    $credit = $this->find($id);
    if ($credit === null) return;
    $request = self::requestText($credit);
    $by = trim((string) ($actor['name'] ?? '')) ?: ((string) $credit['created_by_name'] ?: 'el panel');
    $where = 'contrato ' . $credit['contract_code'] . ((string) $credit['property'] !== '' ? ', inmueble ' . $credit['property'] : '');
    $reference = 'solicitado:' . $id . ':' . (int) $credit['updated_at'];
    $quoteId = (int) $credit['quote_id'];
    $signer = $this->requestSigner($credit, $actor);
    $action = $this->creditEvent($credit);
    if ($quoteId > 0) {
      $ticket = trim((string) $credit['ticket_id']);
      $this->notifyInternal($id, $action, 'Crédito solicitado al responder la cotización #' . $quoteId,
        'El propietario ' . $credit['owner_name'] . ' respondió la cotización #' . $quoteId . ($ticket !== '' ? ' del caso ' . $ticket : '') . ' pidiendo financiarla con un crédito por ' . $request . ' (' . $where . ').'
        . ' Envió la cotización: ' . $signer['name'] . '. Registró la respuesta: ' . $by . '. Revisa la solicitud #' . $id . ' en el liquidador de créditos: queda sujeta a estudio, verificación y aprobación.',
        $reference);
    } else {
      $this->notifyInternal($id, $action, 'Solicitud de crédito de propietario #' . $id,
        'El propietario ' . $credit['owner_name'] . ' solicitó un crédito por ' . $request . ((string) $credit['purpose'] !== '' ? ', destinación ' . $credit['purpose'] : '') . ' (' . $where . ').'
        . ' Registró: ' . $by . '. Revísala en el liquidador de créditos: queda sujeta a estudio, verificación y aprobación.',
        $reference);
    }
    $this->notifyStaffRequestWhatsapp($action, $credit);
    $this->notifyOwnerRequested($credit, $signer);
  }

  /**
   * Lista de "Notificaciones internas" del crédito según su destinación: recibe la solicitud y la decisión (los
   * documentos finales van a EVENT_DOCUMENTS).
   * Si esa lista aún no tiene funcionarios va a la de inmueble, para que ningún crédito se quede sin aviso.
   */
  private function creditEvent(array $credit): string
  {
    $purpose = trim((string) ($credit['purpose'] ?? ''));
    $action = match (true) {
      (int) ($credit['quote_id'] ?? 0) > 0 || $purpose === OwnerCreditSettings::REPAIR_PURPOSE => self::EVENT_REPAIR_REQUESTED,
      self::isRepair($credit) => self::EVENT_REQUESTED,
      default => self::EVENT_FREE_REQUESTED,
    };
    return InternalNotificationRecipients::idsForAction($this->db, $action) !== [] ? $action : self::EVENT_REQUESTED;
  }

  /**
   * A quién se le confirma la solicitud: al beneficiario y, en los créditos del inmueble, solo al propietario principal
   * del contrato. Sin contacto del principal, va al beneficiario.
   * @return array{key:string,name:string,document:string,email:string,phone:string}
   */
  private function requestRecipient(array $credit): array
  {
    $beneficiary = ['key' => '', 'name' => (string) $credit['owner_name'], 'document' => (string) ($credit['owner_document'] ?? ''), 'email' => (string) $credit['owner_email'], 'phone' => (string) $credit['owner_phone']];
    if (!self::isRepair($credit)) return $beneficiary;
    $principal = $this->contractOwners((int) $credit['contract_id'])[0] ?? null;
    if ($principal === null || ContractCoOwners::sameDocument((string) $principal['document'], $beneficiary['document'])) return $beneficiary;
    $reachable = filter_var($principal['email'], FILTER_VALIDATE_EMAIL) || trim((string) $principal['phone']) !== '';
    return $reachable ? $principal : $beneficiary;
  }

  /**
   * Quién firma ("Atentamente") la confirmación al propietario: en una cotización, su coordinador (quien la envió);
   * en una solicitud manual, quien la registró.
   * @return array{name:string,cargo:string,email:string,phone:string}
   */
  private function requestSigner(array $credit, array $actor): array
  {
    $employeeId = '';
    $name = '';
    $email = '';
    $phone = '';
    if ((int) $credit['quote_id'] > 0) {
      $quote = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_cotizacion_mantenimiento')}` WHERE `_ID` = ? LIMIT 1", [(int) $credit['quote_id']]);
      if (is_array($quote)) {
        $employeeId = trim((string) ($quote['id_coordinador'] ?? ''));
        $name = trim((string) ($quote['coordinador'] ?? ''));
        $email = trim((string) ($quote['email_coordinador'] ?? ''));
        $phone = trim((string) ($quote['celular_coordinador'] ?? ''));
      }
    } else {
      $employeeId = trim((string) ($actor['employee_id'] ?? '')) ?: (string) $credit['created_by_id'];
      $name = trim((string) ($actor['name'] ?? '')) ?: (string) $credit['created_by_name'];
    }
    return $this->funcionarioSigner($employeeId, $name, $email, $phone);
  }

  /**
   * Firma con nombre, cargo, correo y celular del funcionario activo con ese id_empleado; si no aparece, se queda con
   * lo que se sabe y, sin nombre, firma la empresa.
   * @return array{name:string,cargo:string,email:string,phone:string}
   */
  private function funcionarioSigner(string $employeeId, string $name, string $email = '', string $phone = ''): array
  {
    $signer = ['name' => $name, 'cargo' => '', 'email' => $email, 'phone' => $phone];
    if ($employeeId !== '') {
      try {
        foreach (FuncionarioOptions::activeFuncionarios($this->db, $this->schema) as $funcionario) {
          if ($funcionario['employee_id'] !== $employeeId) continue;
          $signer = ['name' => $funcionario['name'] !== 'Funcionario' ? $funcionario['name'] : $name, 'cargo' => $funcionario['cargo'] !== 'Funcionario' ? $funcionario['cargo'] : '', 'email' => $funcionario['email'] ?: $email, 'phone' => $funcionario['phone'] ?: $phone];
          break;
        }
      } catch (\Throwable $error) {
        error_log('[owner-credit-signer] ' . $error->getMessage());
      }
    }
    if ($signer['name'] === '') $signer['name'] = 'SKC SuCasa Inmobiliaria';
    return $signer;
  }

  /** Firma del WhatsApp, como en las demás plantillas: "Royner Guardo - Asistente de Desarrollo TI - Cel. 3015232054". */
  private static function signerLine(array $signer): string
  {
    $phone = self::signerPhone($signer);
    return implode(' - ', array_filter([trim((string) ($signer['name'] ?? '')), trim((string) ($signer['cargo'] ?? '')), $phone !== '' ? 'Cel. ' . $phone : ''], static fn(string $value): bool => $value !== ''));
  }

  /** Celular nacional de quien firma (sin indicativo 57), para la firma de WhatsApp y correo. */
  private static function signerPhone(array $signer): string
  {
    $phone = preg_replace('/\D+/', '', (string) ($signer['phone'] ?? '')) ?: '';
    return strlen($phone) === 12 && str_starts_with($phone, '57') ? substr($phone, 2) : $phone;
  }

  /** "$893.723 a 12 meses": valor y plazo solicitados. */
  private static function requestText(array $credit): string
  {
    return '$' . number_format((float) $credit['requested_amount'], 0, ',', '.') . ((int) $credit['requested_term'] > 0 ? ' a ' . (int) $credit['requested_term'] . ' meses' : '');
  }

  /**
   * Confirmación al propietario de que su solicitud quedó registrada (correo y WhatsApp, cada uno configurable).
   * Una solicitud reabierta desde la cotización vuelve a avisar.
   * @return array{email:int,whatsapp:int}
   */
  private function notifyOwnerRequested(array $credit, array $signer = []): array
  {
    $signer += ['name' => 'SKC SuCasa Inmobiliaria', 'cargo' => '', 'email' => '', 'phone' => ''];
    $settings = $this->config();
    $queued = ['email' => 0, 'whatsapp' => 0];
    // Desde una cotización se dice qué financia: "$893.723 a 12 meses para financiar la cotización #574".
    $request = self::requestText($credit) . ((int) ($credit['quote_id'] ?? 0) > 0 ? ' para financiar la cotización #' . (int) $credit['quote_id'] : '');
    $dedupe = (int) $credit['id'] . ':' . (int) $credit['updated_at'];
    try {
      $recipient = $this->requestRecipient($credit);
      $name = (string) $recipient['name'];
      if ($settings['notify_owner_request_email'] && filter_var($recipient['email'], FILTER_VALIDATE_EMAIL)) {
        $title = 'Usted realizó una solicitud de crédito';
        $queued['email'] += (new EmailQueue($this->db))->enqueue([$recipient['email']], $title . ' · Contrato ' . $credit['contract_code'], EmailTemplate::render($title, self::ownerRequestEmailBody(['owner_name' => $name] + $credit, $signer, $name !== (string) $credit['owner_name'] ? (string) $credit['owner_name'] : '')), [
          'source_module' => 'creditos_propietarios', 'destination_name' => $name,
          'dedupe_key' => 'owner-credit-request:' . $dedupe, 'meta' => ['credit_id' => (int) $credit['id'], 'status' => 'pendiente'],
        ]);
      }
      if ($settings['notify_owner_request_whatsapp'] && trim((string) $recipient['phone']) !== '') {
        $params = [$name ?: 'Propietario', $request, (string) $credit['contract_code'], self::signerLine($signer)];
        $ok = (new SmsQueue($this->db))->enqueue((string) $recipient['phone'], $name, 'Usted realizó una solicitud de crédito por ' . $request . ' (contrato #' . $credit['contract_code'] . '). El crédito queda sujeto a estudio, verificación y aprobación. Atentamente, ' . self::signerLine($signer) . '.', [
          'source_module' => 'creditos_propietarios', 'dedupe_key' => 'owner-credit-request-wa:' . $dedupe,
          'template_name' => 'scm_credito_propietario_solicitud_v1', 'template_language' => 'es_CO',
          'template_components' => [['type' => 'body', 'parameters' => array_map(static fn(string $text): array => ['type' => 'text', 'text' => mb_substr(trim($text), 0, 300)], $params)]],
          'credit_id' => (int) $credit['id'],
        ]);
        $queued['whatsapp'] += $ok ? 1 : 0;
      }
    } catch (\Throwable $error) {
      error_log('[owner-credit-request-owner] ' . $error->getMessage());
    }
    return $queued;
  }

  /** @param array{name?:string,cargo?:string,email?:string} $signer @param string $beneficiary a nombre de quién quedó la solicitud, si quien recibe el aviso es otro (el propietario principal) */
  private static function ownerRequestEmailBody(array $credit, array $signer = [], string $beneficiary = ''): string
  {
    $e = static fn($value): string => EmailTemplate::e((string) $value);
    $quoteId = (int) ($credit['quote_id'] ?? 0);
    $rows = [
      'Solicitada por' => $beneficiary,
      'Cotización' => $quoteId > 0 ? '#' . $quoteId : '',
      'Valor solicitado' => '$' . number_format((float) $credit['requested_amount'], 0, ',', '.'),
      'Plazo solicitado' => (int) $credit['requested_term'] > 0 ? (int) $credit['requested_term'] . ' meses' : '',
      'Destinación' => (string) $credit['purpose'],
      'Contrato' => '#' . $credit['contract_code'] . ((string) $credit['property'] !== '' ? ' · Inmueble ' . $credit['property'] : ''),
    ];
    $list = '';
    foreach ($rows as $label => $value) if ($value !== '') $list .= $e($label) . ': <b>' . $e($value) . '</b><br>';
    return '<p style="margin:0 0 14px;font-weight:600;">Apreciado(a) ' . $e($credit['owner_name'] ?: 'propietario') . ':</p>'
      . '<p style="margin:0 0 14px;line-height:1.65;">' . ($quoteId > 0 ? 'Al responder la cotización #' . $quoteId . ' usted realizó una solicitud de crédito para financiarla' : 'Usted realizó una solicitud de crédito') . ' con estos datos:</p>'
      . '<p style="margin:0 0 14px;line-height:1.8;">' . $list . '</p>'
      . (self::isRepair($credit) ? '<p style="margin:0 0 14px;line-height:1.65;">Es un crédito del inmueble para ' . $e(mb_strtolower((string) $credit['purpose'])) . ': se paga con el ingreso del contrato. Si el inmueble tiene varios propietarios, al aprobarse lo firman <b>todos</b>.</p>' : '')
      . '<p style="margin:0 0 14px;line-height:1.65;">Recuerde que el crédito queda <b>sujeto a estudio, verificación y aprobación</b>. Le informaremos el resultado por este medio.</p>'
      . '<p style="margin:0 0 14px;line-height:1.65;font-size:12px;color:#475569;">' . $e(self::DISCLAIMER) . '</p>'
      . '<p style="margin:0;line-height:1.65;">Atentamente,<br>'
      . (trim((string) ($signer['name'] ?? '')) !== '' && $signer['name'] !== 'SKC SuCasa Inmobiliaria' ? '<b>' . $e($signer['name']) . '</b><br>' : '')
      . (trim((string) ($signer['cargo'] ?? '')) !== '' ? $e($signer['cargo']) . '<br>' : '')
      . (trim((string) ($signer['email'] ?? '')) !== '' ? $e($signer['email']) . '<br>' : '')
      . (self::signerPhone($signer) !== '' ? 'Cel. ' . $e(self::signerPhone($signer)) . '<br>' : '')
      . '<b>SKC SuCasa Inmobiliaria</b></p>';
  }

  /** @return array{email:int,whatsapp:int,internal:int,internal_whatsapp:int} */
  private function notifyDecision(array $credit): array
  {
    $settings = $this->config();
    $approved = $credit['status'] === 'aprobado';
    $title = $approved ? 'Crédito aprobado' : 'Solicitud de crédito no aprobada';
    $summary = $this->decisionSummary($credit);
    $queued = ['email' => 0, 'whatsapp' => 0, 'internal' => 0, 'internal_whatsapp' => 0];
    $queued['internal'] = $this->notifyInternal((int) $credit['id'], $this->creditEvent($credit), $title . ' #' . $credit['id'] . ' · contrato ' . $credit['contract_code'], $summary . ' Decidió: ' . $credit['decided_by_name'] . '.', 'decidido:' . $credit['id'] . ':' . (int) $credit['decided_at']);
    $money = static fn($value): string => '$' . number_format((float) $value, 0, ',', '.');
    // Respuesta a los funcionarios: plantilla corta scm_credito_propietario_respuesta_funcionario_v1.
    $result = $approved ? ((int) $credit['policy_override'] === 1 ? 'Aprobado fuera de política' : 'Aprobado') : 'No aprobado';
    $detail = $approved
      ? $money($credit['approved_amount']) . ' a ' . $credit['approved_term'] . ' meses, cuota ' . $money($credit['monthly_payment'])
      : 'Motivo: ' . trim((string) $credit['decision_note']);
    $contract = (string) $credit['contract_code'] . ((string) $credit['property'] !== '' ? ' · Inmueble ' . $credit['property'] : '');
    $decidedBy = (string) $credit['decided_by_name'] ?: 'el panel';
    $signer = $this->funcionarioSigner(trim((string) $credit['decided_by_id']), trim((string) $credit['decided_by_name']));
    $queued['internal_whatsapp'] = $this->notifyStaffWhatsapp($this->creditEvent($credit), $credit, 'scm_credito_propietario_respuesta_funcionario_v1',
      static fn(string $name, callable $clean): array => [$name, $clean($result, 60), $clean($credit['owner_name'], 120), $clean($detail, 300), $clean($contract, 80), $clean($decidedBy, 80)],
      'Crédito ' . mb_strtolower($result) . ': ' . $credit['owner_name'] . ', ' . $detail . ', contrato ' . $contract . '. Decidió ' . $decidedBy . '.');
    // Aprobado: el propietario recibe la respuesta con los documentos cuando firma el pagaré (sendResponse).
    if ($approved) return $queued;
    try {
      // En reparaciones el rechazo llega a todos los copropietarios.
      foreach ($this->uniqueContacts($this->creditRecipients($credit)) as $position => $recipient) {
        $suffix = $position === 0 ? '' : ':' . $recipient['key'];
        $name = (string) $recipient['name'];
        if ($settings['notify_owner_email'] && filter_var($recipient['email'], FILTER_VALIDATE_EMAIL)) {
          $queued['email'] += (new EmailQueue($this->db))->enqueue([$recipient['email']], $title . ' · Contrato ' . $credit['contract_code'], EmailTemplate::render($title, $this->ownerEmailBody($credit, $signer, $name)), [
            'source_module' => 'creditos_propietarios', 'destination_name' => $name,
            'dedupe_key' => 'owner-credit-decision:' . $credit['id'] . ':' . (int) $credit['decided_at'] . $suffix, 'meta' => ['credit_id' => (int) $credit['id'], 'status' => $credit['status']],
          ]);
        }
        if ($settings['notify_owner_whatsapp'] && trim((string) $recipient['phone']) !== '') {
          // Plantilla de 5 variables: propietario, destinación, contrato, resultado y quién firma (el analista que decidió).
          $detail = $approved
            ? 'Fue aprobada por ' . $money($credit['approved_amount']) . ' a ' . $credit['approved_term'] . ' meses, con cuota mensual de ' . $money($credit['monthly_payment']) . ' que se descontará de los giros de arrendamiento'
            : 'En esta oportunidad no fue aprobada. Si desea revisar alternativas, comuníquese con nosotros';
          $params = [$name ?: 'Propietario', mb_strtolower((string) $credit['purpose']) ?: 'libre inversión', (string) $credit['contract_code'], $detail, self::signerLine($signer)];
          $ok = (new SmsQueue($this->db))->enqueue((string) $recipient['phone'], $name, $title . ': ' . $detail, [
            'source_module' => 'creditos_propietarios', 'dedupe_key' => 'owner-credit-decision-wa:' . $credit['id'] . ':' . (int) $credit['decided_at'] . $suffix,
            'template_name' => 'scm_credito_propietario_decision_v1', 'template_language' => 'es_CO',
            'template_components' => [['type' => 'body', 'parameters' => array_map(static fn(string $text): array => ['type' => 'text', 'text' => mb_substr(trim($text), 0, 300)], $params)]],
            'credit_id' => (int) $credit['id'],
          ]);
          $queued['whatsapp'] += $ok ? 1 : 0;
        }
      }
    } catch (\Throwable $error) {
      error_log('[owner-credit-notify] ' . $error->getMessage());
    }
    return $queued;
  }

  /** @param string $recipient a quién va (en reparaciones, cada copropietario); vacío, el beneficiario */
  private function ownerEmailBody(array $credit, array $signer = [], string $recipient = ''): string
  {
    $e = static fn($value): string => EmailTemplate::e((string) $value);
    $money = static fn($value): string => '$' . number_format((float) $value, 0, ',', '.');
    $html = '<p style="margin:0 0 14px;font-weight:600;">Apreciado(a) ' . $e(($recipient !== '' ? $recipient : $credit['owner_name']) ?: 'propietario') . ':</p>';
    $holders = self::mode($credit) === 'reparaciones' ? $this->creditRecipients($credit) : [];
    if (count($holders) > 1) $html .= '<p style="margin:0 0 14px;line-height:1.65;">Crédito del inmueble para ' . $e(mb_strtolower((string) $credit['purpose'])) . ' a nombre de sus copropietarios: <b>' . $e(implode(', ', array_column($holders, 'name'))) . '</b>.</p>';
    $closing = '<p style="margin:14px 0 0;line-height:1.65;">Atentamente,<br>'
      . (trim((string) ($signer['name'] ?? '')) !== '' && $signer['name'] !== 'SKC SuCasa Inmobiliaria' ? '<b>' . $e($signer['name']) . '</b><br>' : '')
      . (trim((string) ($signer['cargo'] ?? '')) !== '' ? $e($signer['cargo']) . '<br>' : '')
      . (trim((string) ($signer['email'] ?? '')) !== '' ? $e($signer['email']) . '<br>' : '')
      . (self::signerPhone($signer) !== '' ? 'Cel. ' . $e(self::signerPhone($signer)) . '<br>' : '')
      . '<b>SKC SuCasa Inmobiliaria</b></p>';
    if ($credit['status'] !== 'aprobado') {
      return $html . '<p style="margin:0 0 14px;line-height:1.65;">Revisamos su solicitud de crédito por ' . $e($money($credit['requested_amount'])) . ((string) $credit['purpose'] !== '' ? ' para ' . $e(mb_strtolower((string) $credit['purpose'])) : '') . ' asociada al contrato <b>#' . $e($credit['contract_code']) . '</b> y en esta oportunidad no fue aprobada.</p>'
        . '<p style="margin:0;line-height:1.65;">Si desea conocer el detalle o revisar alternativas, comuníquese con nosotros.</p>' . $closing;
    }
    $rows = '';
    foreach (OwnerCreditCoverage::plan((float) $credit['approved_amount'], (float) $credit['approved_rate'], (int) $credit['approved_term'])['rows'] as $row) {
      $rows .= '<tr><td style="padding:4px 8px;border-bottom:1px solid #e2e8f0;">' . $row['mes'] . '</td><td style="padding:4px 8px;border-bottom:1px solid #e2e8f0;text-align:right;">' . $e($money($row['cuota'])) . '</td><td style="padding:4px 8px;border-bottom:1px solid #e2e8f0;text-align:right;">' . $e($money($row['interes'])) . '</td><td style="padding:4px 8px;border-bottom:1px solid #e2e8f0;text-align:right;">' . $e($money($row['abono'])) . '</td><td style="padding:4px 8px;border-bottom:1px solid #e2e8f0;text-align:right;">' . $e($money($row['saldo'])) . '</td></tr>';
    }
    return $html . '<p style="margin:0 0 14px;line-height:1.65;">Su solicitud de crédito asociada al contrato <b>#' . $e($credit['contract_code']) . '</b> fue <b>aprobada</b> con las siguientes condiciones:</p>'
      . '<p style="margin:0 0 14px;line-height:1.8;">Valor: <b>' . $e($money($credit['approved_amount'])) . '</b><br>Plazo: <b>' . (int) $credit['approved_term'] . ' meses</b><br>Tasa: <b>' . $e(number_format((float) $credit['approved_rate'] * 100, 2, ',', '.')) . ' % nominal mes vencido</b><br>Cuota mensual: <b>' . $e($money($credit['monthly_payment'])) . '</b></p>'
      . '<p style="margin:0 0 8px;line-height:1.65;">Las cuotas se descontarán de los giros de arrendamiento del inmueble. Adjuntamos la carta de aprobación, el pagaré y la carta de instrucciones firmados y las condiciones con el plan de pagos de su crédito.</p>'
      . '<table style="width:100%;border-collapse:collapse;font-size:12px;"><thead><tr style="background:#f1f5f9;"><th style="padding:4px 8px;text-align:left;">Mes</th><th style="padding:4px 8px;text-align:right;">Cuota</th><th style="padding:4px 8px;text-align:right;">Intereses</th><th style="padding:4px 8px;text-align:right;">Abono a capital</th><th style="padding:4px 8px;text-align:right;">Saldo</th></tr></thead><tbody>' . $rows . '</tbody></table>'
      . $closing;
  }

  /**
   * Ruta del panel que abre el liquidador de un crédito ("index.php?tab=credito_propietario&credito=2"). Sin sesión,
   * el login devuelve a esta misma ruta.
   */
  public static function panelPath(int $creditId): string
  {
    return 'index.php?tab=credito_propietario' . ($creditId > 0 ? '&credito=' . $creditId : '');
  }

  /** Enlace absoluto al liquidador del crédito, para los botones de correo y WhatsApp. */
  private static function panelUrl(int $creditId): string
  {
    return rtrim(defined('SCM_BASE_URL') ? (string) SCM_BASE_URL : '', '/') . '/' . self::panelPath($creditId);
  }

  /** @param list<string> $exclude correos que ya reciben este aviso por otra lista */
  private function notifyInternal(int $creditId, string $action, string $title, string $details, string $reference, array $exclude = []): int
  {
    try {
      $copies = array_values(array_diff(InternalNotificationRecipients::emailsForAction($this->db, $action), $exclude));
      if ($copies === []) return 0;
      $url = self::panelUrl($creditId);
      return (new EmailQueue($this->db))->enqueue($copies, $title, EmailTemplate::render($title, '<p>' . EmailTemplate::e($details) . '</p>', ['buttons' => [['url' => $url, 'label' => 'Abrir crédito #' . $creditId]]]), [
        'source_module' => $action, 'internal_action' => $action, 'internal_cc' => $copies,
        'dedupe_key' => 'internal-admin:' . $action . ':' . $reference, 'meta' => ['event' => $action],
      ]);
    } catch (\Throwable $error) {
      error_log('[owner-credit-internal:' . $action . '] ' . $error->getMessage());
      return 0;
    }
  }

  /** WhatsApp corto a los funcionarios por una solicitud nueva (plantilla scm_credito_propietario_solicitud_funcionario_v1). */
  private function notifyStaffRequestWhatsapp(string $action, array $credit): int
  {
    $quoteId = (int) $credit['quote_id'];
    $request = self::requestText($credit);
    $contract = (string) $credit['contract_code'] . ((string) $credit['property'] !== '' ? ' · Inmueble ' . $credit['property'] : '');
    $origin = $quoteId > 0 ? 'Cotización #' . $quoteId : 'Solicitud manual';
    $purpose = (string) $credit['purpose'];
    return $this->notifyStaffWhatsapp($action, $credit, 'scm_credito_propietario_solicitud_funcionario_v1',
      static fn(string $name, callable $clean): array => [$name, $clean($credit['owner_name'], 120), $clean($request, 120), $clean($purpose, 120), $clean($contract, 80), $clean($origin, 60)],
      'Nueva solicitud de crédito: ' . $credit['owner_name'] . ', ' . $request . ', destinación ' . ($purpose ?: 'sin dato') . ', contrato ' . $contract . ' (' . $origin . ').');
  }

  /**
   * WhatsApp a los funcionarios del evento interno, activable en la configuración de créditos. Un mensaje por celular.
   * $values recibe el nombre del funcionario y el limpiador de textos y devuelve las variables del cuerpo de $template.
   */
  private function notifyStaffWhatsapp(string $action, array $credit, string $template, callable $values, string $text): int
  {
    try {
      if (!$this->config()['notify_staff_whatsapp']) return 0;
      $base = parse_url(self::panelUrl((int) $credit['id']));
      $suffix = ltrim((string) ($base['path'] ?? ''), '/') . (isset($base['query']) ? '?' . $base['query'] : '');
      $clean = static fn($value, int $limit): string => mb_substr(preg_replace('/\s+/u', ' ', trim((string) $value)) ?: 'Sin dato', 0, $limit);
      $sms = new SmsQueue($this->db);
      $sent = [];
      foreach (InternalNotificationRecipients::contactsForAction($this->db, $action) as $contact) {
        $phone = preg_replace('/\D+/', '', (string) ($contact['phone'] ?? '')) ?? '';
        if ($phone === '' || isset($sent[$phone])) continue;
        $body = $values($clean($contact['name'] ?? 'Funcionario', 80), $clean);
        $ok = $sms->enqueue((string) $contact['phone'], (string) ($contact['name'] ?? ''), $text, [
          'source_module' => $action, 'dedupe_key' => 'owner-credit-staff-wa:' . $action . ':' . $credit['id'] . ':' . $credit['status'] . ':' . (int) $credit['updated_at'] . ':' . $phone,
          'template_name' => $template, 'template_language' => 'es_CO',
          'template_components' => [
            ['type' => 'body', 'parameters' => array_map(static fn(string $value): array => ['type' => 'text', 'text' => $value], $body)],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $suffix]]],
          ],
          'credit_id' => (int) $credit['id'],
        ]);
        if ($ok) $sent[$phone] = true;
      }
      return count($sent);
    } catch (\Throwable $error) {
      error_log('[owner-credit-staff-wa:' . $action . '] ' . $error->getMessage());
      return 0;
    }
  }

  /**
   * Personas a las que se les puede hacer el crédito: los propietarios del contrato de mandato (1 a 6) o,
   * sin mandato, el propietario del contrato de arrendamiento.
   * @return list<array{key:string,name:string,document:string,email:string,phone:string,owner_id:string}>
   */
  public function contractOwners(int $contractId): array
  {
    $contract = $this->contractById($contractId);
    if ($contract === null) return [];
    $mandateTable = $this->db->table('jet_cct_contrato_mandato');
    $mandateId = (int) ($contract['id_contrato_mandato'] ?? 0);
    $mandate = $mandateId > 0 && $this->schema->tableExists($mandateTable) ? $this->db->getRow("SELECT * FROM `{$mandateTable}` WHERE `_ID` = ? LIMIT 1", [$mandateId]) : null;
    // Las fichas cuentan también con mandato: si el mandato tiene un solo dueño, mandan los copropietarios del contrato.
    return ContractCoOwners::resolve($contract, is_array($mandate) ? $mandate : null, $this->coOwnerProfiles($contract));
  }

  /**
   * Fichas de propietarios de los `id_propietario_2..8` del contrato.
   * @return array<string,array<string,mixed>> `_ID` => ficha
   */
  private function coOwnerProfiles(array $contract): array
  {
    $ids = [];
    for ($i = 2; $i <= ContractCoOwners::CONTRACT_MAX; $i++) {
      $id = trim((string) ($contract['id_propietario_' . $i] ?? ''));
      if ($id !== '' && ctype_digit($id)) $ids[] = $id;
    }
    $table = $this->db->table('jet_cct_propietarios');
    if ($ids === [] || !$this->schema->tableExists($table)) return [];
    $profiles = [];
    foreach ($this->db->getResults("SELECT * FROM `{$table}` WHERE `_ID` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) $profiles[(string) $row['_ID']] = $row;
    return $profiles;
  }

  /** Celular con indicativo en dígitos (+57 314 5106244 → 573145106244). */
  private static function phone(string $phone, string $prefix): string
  {
    return ContractCoOwners::phone($phone, $prefix);
  }

  /** @return array<string,mixed>|null */
  private function contractById(int $id): ?array
  {
    if ($id <= 0) return null;
    $row = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_contratos_arrendamiento')}` WHERE `_ID` = ? LIMIT 1", [$id]);
    return is_array($row) ? $row : null;
  }

  /** @return array<string,mixed>|null */
  private function contractByRef(string $ref): ?array
  {
    $ref = trim(ltrim(trim($ref), '#'));
    if ($ref === '' || strcasecmp($ref, 'No asignado') === 0) return null;
    $row = $this->db->getRow("SELECT * FROM `{$this->db->table('jet_cct_contratos_arrendamiento')}` WHERE TRIM(`contrato`) = ? ORDER BY CASE WHEN LOWER(TRIM(`estado`)) = 'entregado' THEN 0 ELSE 1 END, `_ID` DESC LIMIT 1", [$ref]);
    return is_array($row) ? $row : null;
  }

  public static function beneficiaryLabel(array $credit): string
  {
    return self::BENEFICIARY_TYPES[(string) ($credit['beneficiary_type'] ?? '')] ?? self::BENEFICIARY_TYPES['propietario'];
  }

  public static function money($value): float
  {
    if (is_int($value) || is_float($value)) return max(0.0, (float) $value);
    $text = preg_replace('/[^\d,.\-]/', '', trim((string) $value)) ?? '';
    if ($text === '') return 0.0;
    if (str_contains($text, ',') && str_contains($text, '.')) {
      $text = strrpos($text, ',') > strrpos($text, '.') ? str_replace(',', '.', str_replace('.', '', $text)) : str_replace(',', '', $text);
    } elseif (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $text) === 1) {
      $text = str_replace('.', '', $text);
    } elseif (str_contains($text, ',')) {
      $text = preg_match('/^\d{1,3}(?:,\d{3})+$/', $text) === 1 ? str_replace(',', '', $text) : str_replace(',', '.', $text);
    }
    return is_numeric($text) ? max(0.0, (float) $text) : 0.0;
  }

  /** Descuentos según política que puede elegir el analista: de 0 a 5 % de la tasa base, de a 0,5 %. @return list<float> */
  public static function rateDiscounts(): array
  {
    return array_map(static fn(int $step): float => $step / 200, range(0, 10));
  }

  /** "1,5" o "1,5 %" → 0,015, ajustado al paso de 0,5 % y sin pasar de 5 %. */
  public static function rateDiscount($value): float
  {
    $text = str_replace(',', '.', trim(rtrim(trim((string) $value), '%')));
    if (!is_numeric($text)) return 0.0;
    return min(10, max(0, (int) round((float) $text * 2))) / 200;
  }

  /** Descuento según política con que se decidió un crédito (0 si no tuvo). */
  public static function rateDiscountOf(array $credit): float
  {
    $stored = json_decode((string) ($credit['evaluation_json'] ?? ''), true);
    return is_array($stored) ? (float) ($stored['analyst']['rate_discount'] ?? 0) : 0.0;
  }

  /** " · vigente del 01/11/2026 al 30/11/2026 · Res. 1472" (vacío si no se conoce la vigencia). @param array<string,mixed> $settings */
  public static function usuryPeriod(array $settings): string
  {
    $date = static fn(string $value): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? date('d/m/Y', (int) strtotime($value)) : '';
    $period = OwnerCreditUsuryRate::period($settings);
    $from = $date($period['from']);
    $to = $date($period['to']);
    $resolution = trim((string) ($settings['usury_resolution'] ?? ''));
    return ($from !== '' ? ($to !== '' ? ' · vigente del ' . $from . ' al ' . $to : ' · vigente desde ' . $from) : '') . ($resolution !== '' ? ' · Res. ' . $resolution : '');
  }

  /** "1,50 %" */
  public static function discountLabel(float $discount): string
  {
    return number_format($discount * 100, 2, ',', '.') . ' %';
  }

  /** "1,50 % sobre 2,1200 % = 2,0882 % mensual" */
  public static function discountText(float $discount, float $baseRate, float $rate): string
  {
    $fine = static fn(float $value): string => number_format($value * 100, 4, ',', '.') . ' %';
    return self::discountLabel($discount) . ' sobre ' . $fine($baseRate) . ' = ' . $fine($rate) . ' mensual';
  }

  /** El liquidador escribe la tasa en porcentaje N.M.V (2,3 = 0,023). */
  public static function rate($value): float
  {
    $text = str_replace(',', '.', trim(rtrim(trim((string) $value), '%')));
    return is_numeric($text) ? max(0.0, (float) $text / 100) : 0.0;
  }

  public static function timestamp($value): int
  {
    $text = trim((string) $value);
    if ($text === '') return 0;
    if (ctype_digit($text)) {
      $number = (int) $text;
      return $number > 9999999999 ? intdiv($number, 1000) : $number;
    }
    return (int) (strtotime($text) ?: 0);
  }

  private static function isYes($value): bool
  {
    return in_array(mb_strtolower(trim((string) $value), 'UTF-8'), ['si', 'sí', '1', 'yes'], true);
  }
}
