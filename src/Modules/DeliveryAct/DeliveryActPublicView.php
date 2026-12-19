<?php

declare(strict_types=1);

namespace SCM\Modules\DeliveryAct;

use SCM\Core\Database;
use SCM\Modules\DeliveryReview\DeliveryReviewForm;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Modules\Inventory\InventorySchema;

/**
 * Documento nativo del acta de entrega (reemplaza la página "acta-de-entrega" de WordPress): datos de la entrega,
 * parqueadero y depósito, servicios con lectura inicial y fecha de corte, observaciones, acuerdos y firmas.
 * Usa los estilos del inventario (inventory-public.css), que ya traen su @media print.
 */
final class DeliveryActPublicView
{
  /** @var callable(int):string|null Enlace (firmado) a la vista del inventario. */
  private $inventoryUrl;

  /** @param callable(int):string|null $inventoryUrl */
  public function __construct(private Database $db, ?callable $inventoryUrl = null)
  {
    $this->inventoryUrl = $inventoryUrl;
  }

  public function headerHtml(): string
  {
    $logo = function_exists('system_image') ? system_image('portal_logo_url', defined('SCM_DEFAULT_PORTAL_LOGO_URL') ? (string) SCM_DEFAULT_PORTAL_LOGO_URL : '') : '';
    return '<header class="scm-corrective-public-head">'
      . '<span class="scm-corrective-public-logo">' . ($logo !== '' ? '<img src="' . $this->h($logo) . '" alt="SKC SuCasa Inmobiliaria">' : '') . '</span>'
      . '<div><p>SKC SuCasa Inmobiliaria</p><strong>Acta de entrega del inmueble</strong></div>'
      . '</header>';
  }

  /** @return array{title:string,content:string,status:int} */
  public function render(int $actId): array
  {
    if ($actId <= 0) {
      return $this->error('Acta no disponible', 'El número del acta de entrega no es válido.', 400);
    }
    $table = $this->db->table('jet_cct_actas_de_entrega');
    $row = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? AND COALESCE(`cct_status`, 'publish') <> 'trash' LIMIT 1", [$actId]);
    if (!$row) {
      return $this->error('Acta no encontrada', 'No encontramos un acta de entrega con ese número.', 404);
    }
    // La página pública pone su propio botón Imprimir encima de la hoja: aquí no se repite.
    return $this->renderRow($row, false);
  }

  /**
   * Documento de un registro ya leído (también la copia guardada al enviarlo a firma).
   * @param array<string,mixed> $row @return array{title:string,content:string,status:int}
   */
  public function renderRow(array $row, bool $printButton = true): array
  {
    $title = 'Acta de entrega #' . (int) ($row['_ID'] ?? 0);
    $delegated = $this->yes($row, 'tiene_delegado') && $this->text($row['delegado'] ?? '') !== '';
    $meta = [
      'Fecha y hora de entrega' => DeliveryDate::long($row['fecha_entrega'] ?? '') ?: DeliveryDate::long($row['fecha'] ?? ''),
      'Contrato' => $this->hash($this->text($row['contrato'] ?? '')),
      'Inmueble' => $this->text($row['inmueble'] ?? ''),
      'Tipo de inmueble' => $this->propertyType($row),
      'Dirección' => $this->text($row['direccion'] ?? ''),
      'Propietario' => $this->text($row['propietario'] ?? ''),
      'Arrendatario' => $this->text($row['arrendatario'] ?? ''),
      'Documento del arrendatario' => $this->text($row['cedula_arrendatario'] ?? ''),
    ];
    if ($delegated) {
      $meta['Delegado que recibe'] = $this->text($row['delegado']);
      $meta['Documento del delegado'] = $this->text($row['cedula_delegado'] ?? '');
    }
    $meta = array_filter($meta, static fn(string $value): bool => $value !== '');
    $content = '<article class="scm-corrective-public-card scm-corrective-public-hero">'
      . '<div class="scm-corrective-public-title"><h1>' . $this->h($title) . '</h1>' . $this->signedStamp($row) . '</div>'
      . ($printButton ? '<div class="scm-corrective-public-actions"><button type="button" data-scm-print>Imprimir</button></div>' : '')
      . '</article>'
      . '<section class="scm-corrective-public-card"><h2>Información general</h2><div class="scm-corrective-public-grid">' . $this->grid($meta) . '</div>'
      . $this->facts($row) . $this->documents($row) . '</section>'
      . $this->services($row)
      . $this->observations($row)
      . $this->agreements($row)
      . $this->closing($row, $delegated);
    return ['title' => $title, 'content' => $content, 'status' => 200];
  }

  /** Sello de la firma electrónica, si ya la firmó quien recibe. @param array<string,mixed> $row */
  private function signedStamp(array $row): string
  {
    if ($this->text($row['estado_firma'] ?? '') !== DeliverySignature::SIGNED) {
      return '';
    }
    $date = DeliveryDate::long($row['fecha_firma'] ?? '');
    $who = $this->text($row['firmante_nombre'] ?? '');
    return '<p class="scm-inv-note">Firmada electrónicamente' . ($who !== '' ? ' por ' . $this->h($who) : '') . ($date !== '' ? ' el ' . $this->h(rtrim($date, '.')) : '') . '.</p>';
  }

  /** @param array<string,mixed> $row */
  private function facts(array $row): string
  {
    $facts = [
      'Parqueadero' => $this->yes($row, 'tiene_parqueadero')
        ? (implode(' · ', array_filter([$this->text($row['tipo_parqueadero'] ?? ''), $this->text($row['parqueaderos'] ?? ''), $this->text($row['numero_parqueadero'] ?? '') !== '' ? '# ' . $this->text($row['numero_parqueadero']) : ''])) ?: 'Sí')
        : 'No',
      'Depósito' => $this->yes($row, 'tiene_deposito') ? ($this->text($row['depositos'] ?? '') ?: 'Sí') : 'No',
    ];
    return '<div class="scm-corrective-public-grid scm-corrective-public-grid--summary scm-inv-facts">' . $this->grid($facts) . '</div>';
  }

  /** Inventario (en esta misma pestaña) y registro fotográfico (Drive, en otra pestaña con aviso). @param array<string,mixed> $row */
  private function documents(array $row): string
  {
    $html = '';
    $inventoryId = (int) preg_replace('/\D+/', '', $this->text($row['id_inventario'] ?? ''));
    if ($inventoryId > 0 && $this->inventoryUrl !== null) {
      $url = (string) ($this->inventoryUrl)($inventoryId);
      $html .= '<a class="scm-delivery-public-photo-link" href="' . $this->h($url) . '" target="_blank" rel="noopener">Ver inventario del inmueble<span aria-hidden="true"> ↗</span></a>'
        . '<span class="scm-delivery-public-print-link">Inventario: ' . $this->h($url) . '</span>';
    }
    // Revisión antes de la ocupación del caso (enlace firmado: abre con o sin sesión).
    $reviewId = (int) preg_replace('/\D+/', '', $this->text($row['id_revision_entrega'] ?? '') ?: $this->text($row['id_revision'] ?? ''));
    if ($reviewId > 0) {
      $url = \SCM\App\SuCasaControlServiciosInmobiliarios::signedDeliveryReviewPublicUrl($reviewId);
      $html .= '<a class="scm-delivery-public-photo-link" href="' . $this->h($url) . '" target="_blank" rel="noopener">Ver revisión antes de la ocupación<span aria-hidden="true"> ↗</span></a>'
        . '<span class="scm-delivery-public-print-link">Revisión antes de la ocupación: ' . $this->h($url) . '</span>';
    }
    $photo = $this->text($row['registro_fotografico'] ?? '');
    if (preg_match('#^https?://#i', $photo) === 1) {
      $html .= '<a class="scm-delivery-public-photo-link" href="' . $this->h($photo) . '" target="_blank" rel="noopener noreferrer">Ver registro fotográfico<span aria-hidden="true"> ↗</span></a>'
        . '<small class="scm-delivery-public-photo-hint">El registro fotográfico se abre en Google Drive, en otra pestaña.</small>'
        . '<span class="scm-delivery-public-print-link">Registro fotográfico: ' . $this->h($photo) . '</span>';
    } elseif ($photo !== '') {
      $html .= '<p class="scm-delivery-public-photo-hint">Registro fotográfico: ' . $this->h($photo) . '.</p>';
    }
    return $html === '' ? '' : '<div class="scm-delivery-public-photos">' . $html . '</div>';
  }

  /** Solo los servicios con datos. @param array<string,mixed> $row */
  private function services(array $row): string
  {
    $active = DeliveryReviewForm::values($row['servicios_publicos'] ?? '');
    $cards = '';
    foreach ([['Energia', 'Energía', 'luz', 'NIC'], ['Agua', 'Agua', 'agua', 'Póliza'], ['Gas', 'Gas', 'gas', 'Contrato']] as [$service, $label, $key, $numberLabel]) {
      $items = [
        $numberLabel => $this->text($row[$key] ?? ''),
        'Medidor' => $this->text($row['medidor_' . $key] ?? ''),
        'Lectura inicial' => $this->text($row['lectura_inicial_' . $key] ?? ''),
        'Fecha de corte' => $this->shortDate($row['fecha_corte_' . $key] ?? ''),
      ];
      $items = array_filter($items, static fn(string $value): bool => $value !== '');
      if ($items === [] && !in_array($service, $active, true)) {
        continue;
      }
      $list = '';
      foreach ($items ?: [$numberLabel => '-'] as $itemLabel => $value) {
        $list .= '<li><span>' . $this->h($itemLabel) . '</span><strong>' . $this->h($value) . '</strong></li>';
      }
      $cards .= '<div class="scm-delivery-public-card"><h3>' . $label . '</h3><ul class="scm-delivery-public-list">' . $list . '</ul></div>';
    }
    return $cards === '' ? '' : '<section class="scm-corrective-public-card scm-delivery-public-section"><h2>Servicios públicos</h2><div class="scm-delivery-public-cards">' . $cards . '</div></section>';
  }

  /** @param array<string,mixed> $row */
  private function observations(array $row): string
  {
    $text = $this->text($row['observaciones'] ?? '');
    return '<section class="scm-corrective-public-card"><h2>Observaciones adicionales</h2><p class="scm-inv-text">' . nl2br($this->h($text !== '' ? $text : 'Ninguna')) . '</p></section>';
  }

  /** Solo los acuerdos escritos. @param array<string,mixed> $row */
  private function agreements(array $row): string
  {
    $html = '';
    foreach (InventorySchema::agreements() as $label => $column) {
      $text = $this->text($row[$column] ?? '');
      if ($text !== '') {
        $html .= '<p class="scm-inv-text"><strong>' . $this->h($label) . ':</strong> ' . nl2br($this->h($text)) . '</p>';
      }
    }
    return $html === '' ? '' : '<section class="scm-corrective-public-card scm-inv-note-card"><h2>Acuerdos precontractuales</h2>' . $html . '</section>';
  }

  /** Firmas: quien hizo la entrega, el coordinador contractual y quien recibe; cierre "realizada por". @param array<string,mixed> $row */
  private function closing(array $row, bool $delegated): string
  {
    $creator = $this->text($row['creador'] ?? '');
    $coordinator = $this->text($row['coordinador'] ?? '');
    $signers = $this->party('Verificador de inmuebles', $creator, $this->text($row['email_creador'] ?? ''), $this->text($row['celular_creador'] ?? ''));
    if ($coordinator !== '' && mb_strtolower($coordinator, 'UTF-8') !== mb_strtolower($creator, 'UTF-8')) {
      $signers .= $this->party('Coordinador contractual y de servicios públicos', $coordinator, $this->text($row['email_coordinador'] ?? ''), $this->text($row['celular_coordinador'] ?? ''));
    }
    $receiver = $delegated
      ? $this->party('Quien recibe en representación del arrendatario', $this->text($row['delegado']), $this->text($row['correo_delegado'] ?? ''), $this->text($row['celular_delegado'] ?? ''))
      : $this->party('Quien recibe (arrendatario)', $this->text($row['arrendatario'] ?? ''), $this->text($row['correo_arrendatario'] ?? ''), $this->text($row['celular_arrendatario'] ?? ''));
    $date = DeliveryDate::long($row['fecha_entrega'] ?? '') ?: DeliveryDate::long($row['fecha'] ?? '');
    return '<section class="scm-corrective-public-card scm-inv-closing">'
      . '<p class="scm-inv-text">Para constancia se firma la presente acta de entrega' . ($date !== '' ? ' el ' . $this->h(rtrim($date, '.')) : '') . '.</p>'
      . '<div class="scm-inv-signatures">' . $signers . $receiver . '</div>'
      . '<p class="scm-inv-performed">Acta de entrega realizada por SKC SuCasa Inmobiliaria.</p></section>';
  }

  private function party(string $role, string $name, string $email, string $phone): string
  {
    return '<div class="scm-inv-signature"><span class="scm-inv-signature-line"></span><strong>' . $this->h($name !== '' ? $name : '-') . '</strong>'
      . '<small>' . $this->h($role) . '</small>'
      . ($email !== '' ? '<small>' . $this->h($email) . '</small>' : '')
      . ($phone !== '' ? '<small>Cel. ' . $this->h($phone) . '</small>' : '')
      . '</div>';
  }

  /** @param array<string,mixed> $row */
  private function yes(array $row, string $key): bool
  {
    return strcasecmp($this->text($row[$key] ?? ''), 'Si') === 0;
  }

  /** @param array<string,mixed> $row */
  private function propertyType(array $row): string
  {
    // Algunos registros antiguos guardaron el tipo serializado (a:1:{i:0;i:106;}); no es un dato legible.
    $type = $this->text($row['tipo_de_inmueble'] ?? '');
    return str_starts_with($type, 'a:') ? '' : $type;
  }

  private function shortDate(mixed $value): string
  {
    $stored = DeliveryDate::stored($value);
    return $stored === null ? '' : $stored[0]->format('d/m/Y');
  }

  /** @param array<string,string> $items */
  private function grid(array $items): string
  {
    $html = '';
    foreach ($items as $label => $value) {
      $html .= '<div><span>' . $this->h($label) . '</span><strong>' . $this->h($value !== '' ? $value : '-') . '</strong></div>';
    }
    return $html;
  }

  private function text(mixed $value): string
  {
    if (is_array($value)) {
      return '';
    }
    return trim(strip_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
  }

  private function hash(string $value): string
  {
    return $value === '' ? '' : '#' . ltrim($value, '#');
  }

  /** @return array{title:string,content:string,status:int} */
  private function error(string $title, string $message, int $status): array
  {
    return [
      'title' => $title,
      'content' => '<article class="scm-corrective-public-card scm-corrective-public-error"><h1>' . $this->h($title) . '</h1><p role="alert">' . $this->h($message) . '</p></article>',
      'status' => $status,
    ];
  }

  private function h(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
}
