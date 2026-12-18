<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Hoja tipo documento de las vistas de entrega (revisión antes de la ocupación, inventario y acta de entrega), como el
 * acta de satisfacción y la revisión de servicios públicos: logo, empresa, título, estado, el contenido con tablas y el
 * pie con el NIT y la huella. Estilos: ticket-completion-document.css + delivery-signature.css (`.scm-delivery-doc`).
 */
final class DocumentSheet
{
  /** $dateLine: HTML (ya escapado). $state y $fingerprint: texto; vacíos no salen. */
  public static function render(string $title, string $state, string $dateLine, string $body, string $fingerprint = ''): string
  {
    $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $logo = function_exists('system_image') ? (string) \system_image('portal_logo_url', defined('SCM_DEFAULT_PORTAL_LOGO_URL') ? (string) SCM_DEFAULT_PORTAL_LOGO_URL : '') : '';
    return '<article class="scm-acta-receipt scm-delivery-doc">'
      . '<header class="scm-acta-receipt-head">' . ($logo !== '' ? '<span class="scm-acta-logo"><img src="' . $e($logo) . '" alt="SKC SuCasa Inmobiliaria"></span>' : '')
      . '<p class="scm-acta-company">SKC SuCasa Inmobiliaria</p><h1>' . $e(mb_strtoupper($title, 'UTF-8')) . '</h1>'
      . ($state !== '' ? '<p class="scm-acta-receipt-state">' . $e($state) . '</p>' : '') . '</header>'
      . ($dateLine !== '' ? '<p class="scm-acta-receipt-date">' . $dateLine . '</p>' : '')
      . $body
      . '<footer class="scm-acta-receipt-footer"><p>SKC SuCasa Inmobiliaria · NIT 900623242-4</p>'
      . ($fingerprint !== '' ? '<p class="scm-acta-fingerprint">Huella del documento (SHA-256): ' . $e($fingerprint) . '</p>' : '') . '</footer></article>';
  }
}
