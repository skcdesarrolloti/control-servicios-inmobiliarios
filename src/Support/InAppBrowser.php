<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Páginas públicas de firma abiertas desde WhatsApp: el enlace se abre en el navegador interno de la app y, para ver el
 * código, quien firma tiene que salir del documento. Aquí se detecta ese navegador, se ofrece abrir la página en el
 * navegador del teléfono y, al volver a abrir el enlace, se dice que el código ya se envió (y hasta qué hora sirve).
 * Lo usan entrega-firma.php (inventario y acta de entrega), ticket-acta.php (acta de satisfacción) y credito-pagare.php
 * (pagaré). Los estilos del aviso (.scm-inapp) están en ticket-completion.css.
 */
final class InAppBrowser
{
  /** ¿Navegador interno de una app? 'whatsapp', 'app' (Facebook, Instagram, otra vista web) o '' (navegador normal). */
  public static function detect(string $userAgent): string
  {
    if (stripos($userAgent, 'WhatsApp') !== false) return 'whatsapp';
    if (preg_match('/FBAN|FBAV|FB_IAB|Instagram|Line\/|; wv\)/i', $userAgent) === 1) return 'app';
    // iPhone/iPad: las vistas web de las apps no traen "Safari/" en el agente.
    if (preg_match('/iPhone|iPad|iPod/i', $userAgent) === 1 && stripos($userAgent, 'Safari/') === false) return 'app';
    return '';
  }

  /** Enlace que pide abrir la página en el navegador del teléfono: Chrome en Android, Safari en iPhone. */
  public static function externalUrl(string $url, string $userAgent): string
  {
    $parts = parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) return $url;
    $rest = $parts['host'] . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    if (stripos($userAgent, 'Android') !== false) {
      return 'intent://' . $rest . '#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=' . rawurlencode($url) . ';end';
    }
    if (preg_match('/iPhone|iPad|iPod/i', $userAgent) === 1) return 'x-safari-https://' . $rest;
    return $url;
  }

  /** Aviso con el botón «Abrir en el navegador»; vacío en un navegador normal. $url: el enlace personal de la página. */
  public static function banner(string $url, string $userAgent): string
  {
    $app = self::detect($userAgent);
    if ($app === '') return '';
    $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<aside class="scm-inapp" role="note"><strong>Estás viendo el documento dentro de ' . ($app === 'whatsapp' ? 'WhatsApp' : 'otra aplicación') . '</strong>'
      . '<p>Para firmar más fácil, ábrelo en tu navegador: así puedes volver al chat a ver el código sin cerrar el documento. Si lo cierras, no pasa nada: vuelve a abrir el enlace y sigue donde ibas.</p>'
      . '<a class="scm-inapp-open" href="' . $e(self::externalUrl($url, $userAgent)) . '">Abrir en el navegador</a>'
      . '<p class="scm-acta-help">Si el botón no funciona, toca el menú (⋮ o ···) y elige «Abrir en el navegador» o «Abrir en Safari».</p></aside>';
  }

  /**
   * Texto del código ya enviado y vigente, para mostrarlo al volver a abrir el enlace; vacío si no hay uno vigente.
   * $otpJson: la columna otp_json (queued, channel, last_request, expires_at).
   */
  public static function otpStatus(?string $otpJson, ?int $now = null): string
  {
    $now ??= time();
    $otp = json_decode((string) $otpJson, true);
    if (!is_array($otp) || empty($otp['queued']) || (int) ($otp['expires_at'] ?? 0) <= $now) return '';
    $time = static fn(int $at): string => strtr((new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone('America/Bogota'))->format('g:i a'), ['am' => 'a. m.', 'pm' => 'p. m.']);
    return 'Ya te enviamos un código por ' . (($otp['channel'] ?? '') === 'whatsapp' ? 'WhatsApp' : 'correo') . ' (a las ' . $time((int) ($otp['last_request'] ?? $now)) . ').'
      . ' Escríbelo abajo: vence a las ' . $time((int) $otp['expires_at']) . ' y solo sirve el último que pediste. Si no te llegó, pide otro en un minuto.';
  }
}
