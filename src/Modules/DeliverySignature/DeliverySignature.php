<?php

declare(strict_types=1);

namespace SCM\Modules\DeliverySignature;

use SCM\Support\ESignatures;

/**
 * Envío a firma por eSignatures del inventario y del acta de entrega (reemplaza los escenarios de Make).
 *
 * - Firmantes: 1) quien recibe (el arrendatario, o su delegado), editable; 2) el funcionario que lo envía, con firma
 *   automática y como dueño del contrato en eSignatures.
 * - Reenviar: firmado por todos → error; si no, se crea un contrato nuevo y después se anula el anterior (el documento
 *   nunca queda sin contrato). Editar el firmante cambia el mismo contrato y le reenvía el enlace si cambió su contacto.
 * - Solo se envían los campos que tiene la plantilla, así una plantilla sin algún {{campo}} no hace fallar el envío.
 */
final class DeliverySignature
{
  public const DOCS = [
    'inventario' => [
      'template' => '1ec80a35-5183-4790-87ee-70663ee58e98',
      'config' => 'esignatures_template_inventario',
      'title' => 'INVENTARIO #%d DEL INMUEBLE #%s',
      'label' => 'Inventario',
    ],
    'acta' => [
      'template' => '4aee1926-e49c-47c9-b0de-acdd3a46b2cc',
      'config' => 'esignatures_template_acta',
      'title' => 'ACTA DE ENTREGA #%d DEL INMUEBLE #%s',
      'label' => 'Acta de entrega',
    ],
  ];
  public const REDIRECT_URL = 'https://sucasainmobiliaria.com.co/gracias-por-su-firma/';
  public const ROLE_TENANT = 'ARRENDATARIO';
  public const ROLE_DELEGATE = 'DELEGADO DEL ARRENDATARIO';
  public const ROLE_EMPLOYEE = 'QUIEN ELABORA EN REPRESENTACIÓN DEL ADMINISTRADOR';

  public const NOT_SENT = 'No enviado';
  public const SENT = 'Enviado';
  public const SIGNED = 'Firmado';
  public const WITHDRAWN = 'Anulado';

  /** @param array<string,string> $templates documento => id de plantilla (de la configuración) */
  public function __construct(private ESignatures $api, private array $templates = [])
  {
  }

  /** @param array<string,mixed> $config */
  public static function fromConfig(array $config): ?self
  {
    $api = ESignatures::fromConfig($config);
    if ($api === null) {
      return null;
    }
    $templates = [];
    foreach (self::DOCS as $doc => $info) {
      $templates[$doc] = trim((string) ($config[$info['config']] ?? '')) ?: $info['template'];
    }
    return new self($api, $templates);
  }

  public static function fromRuntime(): ?self
  {
    return self::fromConfig((array) ($GLOBALS['scmConfig'] ?? []));
  }

  public function api(): ESignatures
  {
    return $this->api;
  }

  public function template(string $doc): string
  {
    $template = $this->templates[$doc] ?? (self::DOCS[$doc]['template'] ?? '');
    if ($template === '') {
      throw new \DomainException('No hay plantilla de eSignatures para «' . $doc . '».');
    }
    return $template;
  }

  public static function title(string $doc, int $id, string $property): string
  {
    $property = trim($property);
    return $property === '' ? mb_strtoupper(self::DOCS[$doc]['label'], 'UTF-8') . ' #' . $id : sprintf(self::DOCS[$doc]['title'], $id, $property);
  }

  /**
   * Quien recibe y firma: el firmante guardado (si se editó) o, si no, el delegado (cuando tiene) o el arrendatario.
   * @param array<string,mixed> $row @return array{nombre:string,documento:string,correo:string,celular:string,rol:string}
   */
  public static function receiver(array $row): array
  {
    $t = static fn(string $key): string => trim((string) preg_replace('/\s+/u', ' ', (string) ($row[$key] ?? '')));
    if ($t('firmante_nombre') !== '') {
      return ['nombre' => $t('firmante_nombre'), 'documento' => $t('firmante_documento'), 'correo' => $t('firmante_correo'), 'celular' => $t('firmante_celular'), 'rol' => $t('firmante_rol') ?: self::ROLE_TENANT];
    }
    if (strcasecmp($t('tiene_delegado'), 'Si') === 0 && $t('delegado') !== '') {
      return ['nombre' => $t('delegado'), 'documento' => $t('cedula_delegado'), 'correo' => $t('correo_delegado'), 'celular' => $t('celular_delegado'), 'rol' => self::ROLE_DELEGATE];
    }
    return ['nombre' => $t('arrendatario'), 'documento' => $t('cedula_arrendatario'), 'correo' => $t('correo_arrendatario'), 'celular' => $t('celular_arrendatario'), 'rol' => self::ROLE_TENANT];
  }

  /**
   * Firmante escrito en el formulario, validado.
   * @param array<string,mixed> $input @return array{nombre:string,documento:string,correo:string,celular:string,rol:string}
   */
  public static function receiverFromInput(array $input): array
  {
    $t = static fn(string $key): string => trim((string) preg_replace('/\s+/u', ' ', is_scalar($input[$key] ?? null) ? (string) $input[$key] : ''));
    $receiver = ['nombre' => $t('firmante_nombre'), 'documento' => $t('firmante_documento'), 'correo' => mb_strtolower($t('firmante_correo'), 'UTF-8'), 'celular' => $t('firmante_celular'), 'rol' => $t('firmante_rol') === self::ROLE_DELEGATE ? self::ROLE_DELEGATE : self::ROLE_TENANT];
    if ($receiver['nombre'] === '') {
      throw new \DomainException('Escribe el nombre de quien firma.');
    }
    if ($receiver['correo'] === '' && $receiver['celular'] === '') {
      throw new \DomainException('Quien firma necesita correo o celular para recibir el documento.');
    }
    if ($receiver['correo'] !== '' && filter_var($receiver['correo'], FILTER_VALIDATE_EMAIL) === false) {
      throw new \DomainException('El correo de quien firma no es válido.');
    }
    if ($receiver['celular'] !== '' && strlen((string) preg_replace('/\D/', '', $receiver['celular'])) < 10) {
      throw new \DomainException('El celular de quien firma debe tener al menos 10 dígitos.');
    }
    return $receiver;
  }

  /**
   * Envía el documento a firma y devuelve el id del contrato nuevo.
   * @param list<array<string,string>> $fields placeholder_fields
   * @param array{nombre:string,documento:string,correo:string,celular:string,rol:string} $receiver
   * @param array{name?:string,email?:string,phone?:string} $sender funcionario que lo envía
   */
  public function send(string $doc, int $id, string $property, array $fields, array $receiver, array $sender, string $previous): string
  {
    $previousActive = false;
    if (trim($previous) !== '') {
      $status = (string) ($this->api->contract(trim($previous))['status'] ?? '');
      if ($status === 'signed') {
        throw new \DomainException('Este documento ya fue firmado en eSignatures; no se puede reenviar.');
      }
      $previousActive = in_array($status, ['sent', 'draft'], true);
    }
    $template = $this->template($doc);
    $body = [
      'template_id' => $template,
      'title' => self::title($doc, $id, $property),
      'locale' => 'es',
      'test' => $this->api->test() ? 'yes' : 'no',
      // El webhook ubica el registro por aquí (dashboard-comercial reenvía a este panel lo que no es un mandato).
      'metadata' => $doc . ':' . $id,
      'labels' => [self::DOCS[$doc]['label']],
      'signers' => self::signers($receiver, $sender),
      'assigned_user_email' => trim((string) ($sender['email'] ?? '')),
      'placeholder_fields' => $this->onlyTemplateFields($template, $fields),
    ];
    try {
      $response = $this->api->call('POST', 'contracts', $body);
    } catch (\RuntimeException $error) {
      // Si quien lo envía no es usuario de la cuenta de eSignatures, se envía sin dueño antes que dejar de enviarlo.
      if ($body['assigned_user_email'] === '') {
        throw $error;
      }
      error_log('[firma-entrega] ' . $doc . ' #' . $id . ': no se pudo asignar a ' . $body['assigned_user_email'] . ', se envía sin dueño: ' . $error->getMessage());
      unset($body['assigned_user_email']);
      $response = $this->api->call('POST', 'contracts', $body);
    }
    $new = (string) ($response['data']['contract']['id'] ?? '');
    if ($new === '') {
      throw new \RuntimeException('eSignatures no devolvió el id del contrato.');
    }
    if ($previousActive) {
      try {
        $this->api->withdraw(trim($previous));
      } catch (\Throwable $error) {
        error_log('[firma-entrega] ' . $doc . ' #' . $id . ': no se pudo anular el contrato anterior ' . $previous . ': ' . $error->getMessage());
      }
    }
    return $new;
  }

  /**
   * Cambia a quien recibe en el mismo contrato. Devuelve true si se le reenvió el enlace (cambió su correo o celular).
   * @param array{nombre:string,documento:string,correo:string,celular:string,rol:string} $receiver
   */
  public function updateReceiver(string $contract, array $receiver): bool
  {
    $info = $this->api->contract($contract);
    $status = (string) ($info['status'] ?? '');
    if ($status === 'signed') {
      throw new \DomainException('Este documento ya fue firmado; no se puede cambiar quien firma.');
    }
    if (!in_array($status, ['sent', 'draft'], true)) {
      throw new \DomainException('El contrato de eSignatures ya no está vigente (' . ($status ?: 'sin estado') . '). Reenvía el documento.');
    }
    $current = null;
    foreach ((array) ($info['signers'] ?? []) as $signer) {
      if ((int) ($signer['signing_order'] ?? 1) === 1) {
        $current = $signer;
        break;
      }
    }
    if (!is_array($current) || trim((string) ($current['id'] ?? '')) === '') {
      throw new \DomainException('No se encontró a quien recibe en el contrato de eSignatures. Reenvía el documento.');
    }
    $next = self::receiverSigner($receiver);
    $path = 'contracts/' . rawurlencode($contract) . '/signers/' . rawurlencode((string) $current['id']);
    $this->api->call('POST', $path, array_intersect_key($next, array_flip(['name', 'email', 'mobile', 'company_name', 'redirect_url'])));
    if (self::contact($current) === self::contact($next)) {
      return false;
    }
    $this->api->call('POST', $path . '/send_contract');
    return true;
  }

  /**
   * @param array{nombre:string,documento:string,correo:string,celular:string,rol:string} $receiver
   * @param array{name?:string,email?:string,phone?:string} $sender
   * @return list<array<string,mixed>>
   */
  public static function signers(array $receiver, array $sender): array
  {
    $name = trim((string) ($sender['name'] ?? ''));
    $email = trim((string) ($sender['email'] ?? ''));
    if ($name === '' || $email === '') {
      throw new \DomainException('Falta tu nombre o tu correo en la ficha de Funcionarios: eSignatures los necesita para la firma automática.');
    }
    return [
      self::receiverSigner($receiver),
      array_filter(['name' => $name, 'email' => $email, 'mobile' => ESignatures::mobile((string) ($sender['phone'] ?? '')), 'company_name' => self::ROLE_EMPLOYEE, 'signing_order' => 2, 'auto_sign' => 'yes'], static fn($value): bool => $value !== ''),
    ];
  }

  /** @param array{nombre:string,documento:string,correo:string,celular:string,rol:string} $receiver @return array<string,mixed> */
  private static function receiverSigner(array $receiver): array
  {
    $document = trim($receiver['documento']);
    return array_filter([
      'name' => trim($receiver['nombre']) . ($document !== '' ? ' - ' . $document : ''),
      'email' => trim($receiver['correo']),
      'mobile' => ESignatures::mobile($receiver['celular']),
      'company_name' => $receiver['rol'] ?: self::ROLE_TENANT,
      'signing_order' => 1,
      'auto_sign' => 'no',
      'redirect_url' => self::REDIRECT_URL,
    ], static fn($value): bool => $value !== '');
  }

  /** @param array<string,mixed> $signer */
  private static function contact(array $signer): string
  {
    return mb_strtolower(trim((string) ($signer['email'] ?? '')), 'UTF-8') . '|' . preg_replace('/\D/', '', (string) ($signer['mobile'] ?? ''));
  }

  /**
   * Deja solo los campos que la plantilla usa. Si la plantilla no se puede leer, se envían todos.
   * @param list<array<string,string>> $fields @return list<array<string,string>>
   */
  private function onlyTemplateFields(string $template, array $fields): array
  {
    try {
      $markdown = $this->api->templateMarkdown($template);
    } catch (\Throwable $error) {
      error_log('[firma-entrega] No se pudo leer la plantilla ' . $template . ': ' . $error->getMessage());
      return $fields;
    }
    if ($markdown === '') {
      return $fields;
    }
    return array_values(array_filter($fields, static fn(array $field): bool => str_contains($markdown, '{{' . ($field['placeholder_key'] ?? '') . '}}')));
  }

  /** Huella del contenido enviado: si cambia, el documento se editó después de enviarlo. @param list<array<string,string>> $fields */
  public static function fingerprint(array $fields): string
  {
    return substr(hash('sha256', (string) json_encode($fields, JSON_UNESCAPED_UNICODE)), 0, 32);
  }
}
