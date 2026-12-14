<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Cliente de la API de eSignatures.com. Es la misma cuenta y el mismo token del contrato de mandato del panel comercial
 * (dashboard-comercial/src/Commercial/Mandates/MandateSignature.php): token como usuario de Basic Auth, contraseña vacía.
 * El token va solo en el .env (ESIGNATURES_TOKEN).
 */
final class ESignatures
{
  public const API = 'https://esignatures.com/api';

  /** @var callable(string,string,?array<string,mixed>):array<string,mixed> */
  private $http;

  /** @param (callable(string,string,?array<string,mixed>):array<string,mixed>)|null $http Llamada a la API (pruebas). */
  public function __construct(string $token, private bool $test = false, ?callable $http = null)
  {
    $this->http = $http ?? static function (string $method, string $path, ?array $body) use ($token): array {
      return self::curl($token, $method, $path, $body);
    };
  }

  /** Desde la configuración (ESIGNATURES_TOKEN y ESIGNATURES_TEST); null si no hay token. @param array<string,mixed> $config */
  public static function fromConfig(array $config): ?self
  {
    $token = trim((string) ($config['esignatures_token'] ?? ''));
    return $token === '' ? null : new self($token, (bool) ($config['esignatures_test'] ?? false));
  }

  public static function fromRuntime(): ?self
  {
    return self::fromConfig((array) ($GLOBALS['scmConfig'] ?? []));
  }

  public function test(): bool
  {
    return $this->test;
  }

  /** @param array<string,mixed>|null $body @return array<string,mixed> */
  public function call(string $method, string $path, ?array $body = null): array
  {
    return ($this->http)($method, $path, $body);
  }

  /** @return array<string,mixed> */
  public function contract(string $id): array
  {
    return (array) ($this->call('GET', 'contracts/' . rawurlencode($id))['data']['contract'] ?? []);
  }

  public function templateMarkdown(string $template): string
  {
    return (string) ($this->call('GET', 'templates/' . rawurlencode($template) . '/content')['data']['markdown'] ?? '');
  }

  public function withdraw(string $id): void
  {
    if (trim($id) !== '') {
      $this->call('POST', 'contracts/' . rawurlencode(trim($id)) . '/withdraw');
    }
  }

  /** ¿El aviso trae la firma X-Signature-SHA256 correcta (HMAC-SHA256 del cuerpo con el token, en hex o base64)? */
  public static function validSignature(string $body, string $header, string $token): bool
  {
    $hmac = hash_hmac('sha256', $body, $token, true);
    $header = trim($header);
    return $header !== '' && $token !== '' && (hash_equals(bin2hex($hmac), strtolower($header)) || hash_equals(base64_encode($hmac), $header));
  }

  /** Celular en formato internacional: con + se deja; si no, se antepone el indicativo (57 por defecto). */
  public static function mobile(string $number, string $country = '57'): string
  {
    $digits = (string) preg_replace('/\D/', '', $number);
    if ($digits === '') {
      return '';
    }
    if (str_starts_with(trim($number), '+')) {
      return '+' . $digits;
    }
    $country = (string) preg_replace('/\D/', '', $country) ?: '57';
    // Un celular colombiano escrito con su indicativo (573001234567) no se duplica.
    if (strlen($digits) === 12 && str_starts_with($digits, $country)) {
      return '+' . $digits;
    }
    return '+' . $country . $digits;
  }

  /** @param array<string,mixed>|null $body @return array<string,mixed> */
  private static function curl(string $token, string $method, string $path, ?array $body): array
  {
    $curl = curl_init(self::API . '/' . ltrim($path, '/'));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_USERPWD => $token . ':', CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40]);
    if ($body !== null) {
      curl_setopt($curl, CURLOPT_POSTFIELDS, (string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($response === false) {
      throw new \RuntimeException('eSignatures no respondió: ' . $error);
    }
    $json = json_decode((string) $response, true);
    if ($status < 200 || $status >= 300 || !is_array($json)) {
      throw new \RuntimeException('eSignatures respondió con error ' . $status . ': ' . mb_substr(trim((string) $response), 0, 400));
    }
    return $json;
  }
}
