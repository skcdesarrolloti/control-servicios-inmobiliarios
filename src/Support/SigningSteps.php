<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Paso a paso de la firma con código (acta de satisfacción, inventario y actas de entrega y recibo, pagaré): 1. pedir el
 * código, 2. escribir el código, 3. confirmar los datos y firmar. Con JavaScript (ticket-completion-public.js) cada paso
 * aparece cuando se termina el anterior: el 2 al pedir el código (o con «Ya tengo un código»), el 3 al escribir los 6
 * dígitos. Sin JavaScript se ve todo. Estilos en ticket-completion.css (.scm-sign-*).
 */
final class SigningSteps
{
  private static function e(string $value): string
  {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
  }

  /** Guía corta de los tres pasos (arriba del paso 1). */
  public static function guide(): string
  {
    return '<ol class="scm-sign-guide" data-sign-guide aria-label="Cómo firmar">'
      . '<li data-sign-guide-step="1"><span>1</span>Pide tu código</li>'
      . '<li data-sign-guide-step="2"><span>2</span>Escribe el código</li>'
      . '<li data-sign-guide-step="3"><span>3</span>Confirma y firma</li></ol>';
  }

  /** Paso 1: por dónde recibir el código y el botón para pedirlo. $options: <option> ya escapados. */
  public static function codeRequest(string $options, string $otpStatus): string
  {
    return '<div class="scm-acta-record scm-sign-step" data-sign-step="1">'
      . '<h3><span class="scm-sign-step-number" aria-hidden="true">1</span>Pide tu código de verificación</h3>'
      . '<p class="scm-acta-help">Para confirmar que eres tú, te enviamos un código de 6 dígitos. Elige dónde quieres recibirlo y pulsa «Enviarme el código».</p>'
      . '<label>Recibir el código por<select data-acta-otp-channel>' . $options . '</select></label>'
      . '<button type="button" class="scm-acta-button scm-acta-secondary" data-acta-request-code' . ($options === '' ? ' disabled' : '') . '>Enviarme el código</button>'
      . '<p role="status" aria-live="polite" data-acta-otp-status>' . self::e($otpStatus) . '</p>'
      . '<p class="scm-acta-help">El código vence en 10 minutos. Puedes pedir hasta 5 códigos por hora.</p>'
      . '<button type="button" class="scm-sign-link" data-acta-have-code hidden>Ya tengo un código</button>'
      . '</div>';
  }

  /** Paso 2 (dentro del formulario): el código que le llegó. */
  public static function codeField(): string
  {
    return '<div class="scm-sign-step" data-sign-step="2">'
      . '<h3><span class="scm-sign-step-number" aria-hidden="true">2</span>Escribe el código que te llegó</h3>'
      . '<p class="scm-acta-help">Búscalo en tu WhatsApp o en tu correo (revisa también la carpeta de correo no deseado). Si pediste varios, usa el último.</p>'
      . '<label>Código de 6 dígitos *<input name="otp_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required></label>'
      . '</div>';
  }

  /** Abre el paso 3 (dentro del formulario): datos, aceptación y botón; se cierra con close(). */
  public static function signOpen(string $title = 'Confirma tus datos y firma', string $help = ''): string
  {
    return '<div class="scm-sign-step" data-sign-step="3">'
      . '<h3><span class="scm-sign-step-number" aria-hidden="true">3</span>' . self::e($title) . '</h3>'
      . ($help !== '' ? '<p class="scm-acta-help">' . self::e($help) . '</p>' : '');
  }

  public static function close(): string
  {
    return '</div>';
  }
}
