<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Página pública con la hoja tipo documento (DocumentSheet): cabeceras, estilos y botón Imprimir. La usan las vistas del
 * recibo (revision-recibo.php, acta-revision-desocupacion.php, acta-recibo.php).
 */
final class DocumentSheetPage
{
  public static function headers(): void
  {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    // El registro fotográfico (Drive) se abre en otra pestaña; los demás documentos, en esta misma.
    // connect-src y frame-src blob: el PDF del acta manual (recibo con la aseguradora) se carga y se muestra en la página.
    header("Content-Security-Policy: default-src 'none'; style-src 'self' https://fonts.googleapis.com 'unsafe-inline'; font-src 'self' https://fonts.gstatic.com; img-src 'self' https: data:; script-src 'self' 'unsafe-inline'; connect-src 'self'; frame-src blob:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
    header('X-Robots-Tag: noindex, nofollow');
  }

  /** $sheet: la hoja ya armada (o el aviso de error si $ok es false). */
  public static function render(string $title, string $sheet, bool $ok): string
  {
    $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $v = $e(defined('SCM_VERSION') ? (string) SCM_VERSION : '1');
    $favicon = function_exists('system_image') && defined('SCM_DEFAULT_PORTAL_FAVICON_URL') ? (string) \system_image('portal_favicon_url', SCM_DEFAULT_PORTAL_FAVICON_URL) : '';
    $content = $ok
      ? '<div class="scm-acta scm-acta-print"><button type="button" class="scm-acta-button scm-acta-secondary" data-scm-print>Imprimir</button></div>' . $sheet
      : '<main class="scm-acta scm-acta-document">' . $sheet . '</main>';
    $css = '';
    foreach (['corrective-review-public', 'preventive-review', 'delivery-review', 'inventory-public', 'ticket-completion', 'ticket-completion-document', 'delivery-signature'] as $file) {
      $css .= '<link rel="stylesheet" href="assets/css/' . $file . '.css?v=' . $v . '">';
    }
    return '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
      . '<title>' . $e($title) . ' · SKC SuCasa Inmobiliaria</title>' . ($favicon !== '' ? '<link rel="icon" href="' . $e($favicon) . '" sizes="32x32">' : '')
      . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap">'
      . $css . '<script src="assets/js/corrective-review-public.js?v=' . $v . '" defer></script></head>'
      . '<body class="scm-acta-page scm-delivery-signature-page">' . $content . '</body></html>';
  }
}
