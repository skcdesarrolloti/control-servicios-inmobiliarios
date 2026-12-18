<?php

declare(strict_types=1);

namespace SCM\Modules\ReceiptReview;

use SCM\App\SuCasaControlServiciosInmobiliarios as App;
use SCM\Modules\DeliveryAct\DeliveryDate;
use SCM\Modules\DeliveryReview\DeliveryReviewForm;
use SCM\Support\ReceiptLinks;

/**
 * Contenido de las vistas del recibo, para la hoja tipo documento (DocumentSheet / DeliverySignature::publicSheet):
 * - review(): informe de la revisión antes de la desocupación: cada espacio con su estado inicial (inventario) y final.
 * - reviewAct(): acta de la revisión, la que firma el arrendatario: lo encontrado en cada espacio.
 * - act(): acta de recibo, con las lecturas inicial y final de los servicios.
 * Reemplazan las plantillas de eSignatures "ACTA DE REVISION ANTES DE LA DESOCUPACION" y "ACTA DE RECIBO" y las páginas
 * revision-de-recibo/acta-de-recibo de WordPress. Sin sucursal; quien la hizo va al final ("Realizado por").
 */
final class ReceiptPublicView
{
  /** @param array<string,mixed> $row revisión de recibo */
  public function review(array $row): string
  {
    $spaces = ReceiptReviewData::fromRecord($row);
    $html = $this->card('Datos de la revisión', $this->grid($this->people($row, 'Fecha de la revisión', DeliveryDate::long($row['fecha'] ?? ''))) . $this->facts($row) . $this->links($row, 'review'));
    $rows = '';
    $furniture = '';
    foreach ($spaces as $space) {
      if ($space['rows'] !== []) {
        $rows .= '<div class="scm-inv-block"><h3>' . $this->h((string) $space['title']) . '</h3>' . $this->table($space['rows'], true) . $this->found((string) $space['obs']) . '</div>';
      } elseif (!ReceiptReviewData::isNone((string) $space['obs'])) {
        $rows .= '<div class="scm-inv-block"><h3>' . $this->h((string) $space['title']) . '</h3>' . $this->found((string) $space['obs']) . '</div>';
      }
      if ($space['furniture'] !== []) {
        $furniture .= '<div class="scm-inv-block"><h3>' . $this->h((string) $space['title']) . '</h3>' . $this->table($space['furniture'], false) . $this->found((string) $space['obs_furniture']) . '</div>';
      }
    }
    if ($rows !== '') $html .= '<section class="scm-corrective-public-card scm-inv-section"><h2>Estado del inmueble frente al inventario inicial</h2>' . $rows . '</section>';
    if ($furniture !== '') $html .= '<section class="scm-corrective-public-card scm-inv-section"><h2>Muebles y enseres</h2>' . $furniture . '</section>';
    $result = $this->text($row['resultado_revision'] ?? '');
    $html .= $this->services($row, false)
      . $this->card('Observaciones', '<p class="scm-inv-text">' . nl2br($this->h($this->text($row['observaciones'] ?? '') ?: ReceiptReviewData::NONE)) . '</p>' . ($result !== '' ? '<p class="scm-inv-text"><strong>Resultado de la revisión:</strong> ' . $this->h($result) . '</p>' : ''))
      . $this->performed($row, 'Revisión antes de la desocupación realizada por SKC SuCasa Inmobiliaria.');
    return $html;
  }

  /** @param array<string,mixed> $row acta de revisión antes de la desocupación */
  public function reviewAct(array $row): string
  {
    $spaces = ReceiptReviewData::fromRecord($row);
    $found = '';
    $furniture = '';
    foreach ($spaces as $space) {
      $found .= '<div><span>' . $this->h((string) $space['title']) . '</span><strong>' . nl2br($this->h((string) $space['obs'] ?: ReceiptReviewData::NONE)) . '</strong></div>';
      if ((string) ($space['obs_furniture'] ?? '') !== '') {
        $furniture .= '<div><span>' . $this->h((string) $space['title']) . '</span><strong>' . nl2br($this->h((string) $space['obs_furniture'])) . '</strong></div>';
      }
    }
    return $this->card('Datos de la revisión antes de la desocupación', $this->grid($this->people($row, 'Fecha de la revisión', DeliveryDate::long($row['fecha'] ?? ''))))
      . $this->card('Observaciones encontradas en el inmueble', '<div class="scm-corrective-public-grid">' . ($found !== '' ? $found : '<div><span>Inmueble</span><strong>' . ReceiptReviewData::NONE . '</strong></div>') . '</div>')
      . ($furniture !== '' ? $this->card('Observaciones encontradas en los muebles y enseres', '<div class="scm-corrective-public-grid">' . $furniture . '</div>') : '')
      . $this->card('Observaciones adicionales', '<p class="scm-inv-text">' . nl2br($this->h($this->text($row['observaciones'] ?? '') ?: ReceiptReviewData::NONE)) . '</p>')
      . $this->card('Documentos y registro fotográfico', $this->links($row, 'review_act'))
      . $this->closing($row, 'Para constancia se firma la presente acta de revisión antes de la desocupación', 'Revisión antes de la desocupación realizada por SKC SuCasa Inmobiliaria.', DeliveryDate::long($row['fecha'] ?? ''));
  }

  /** @param array<string,mixed> $row acta de recibo */
  public function act(array $row): string
  {
    $date = DeliveryDate::long($row['fecha_recibo'] ?? '') ?: DeliveryDate::long($row['fecha'] ?? '');
    return $this->card('Datos del acta de recibo', $this->grid($this->people($row, 'Fecha y hora de recibo', $date)) . $this->facts($row))
      . $this->manual($row, $date)
      . $this->services($row, true)
      . $this->card('Observaciones adicionales', '<p class="scm-inv-text">' . nl2br($this->h($this->text($row['observaciones'] ?? '') ?: ReceiptReviewData::NONE)) . '</p>')
      . $this->card('Documentos y registro fotográfico', $this->links($row, 'act'))
      . $this->closing($row, 'Para constancia se firma la presente acta de recibo', 'Acta de recibo realizada por SKC SuCasa Inmobiliaria.', $date);
  }

  /** Datos del inmueble y de quien entrega (el arrendatario o su delegado). @param array<string,mixed> $row @return array<string,string> */
  private function people(array $row, string $dateLabel, string $date): array
  {
    $type = $this->text($row['tipo_de_inmueble'] ?? '');
    $items = [
      $dateLabel => $date,
      'Dirección' => $this->text($row['direccion'] ?? ''),
      'Tipo de inmueble' => str_starts_with($type, 'a:') ? '' : $type,
      'Contrato' => ($contract = $this->text($row['contrato'] ?? '')) !== '' ? '#' . ltrim($contract, '#') : '',
      'Inmueble' => $this->text($row['inmueble'] ?? ''),
      'Arrendatario' => $this->text($row['arrendatario'] ?? ''),
      'Cédula del arrendatario' => $this->text($row['cedula_arrendatario'] ?? ''),
      'Correo del arrendatario' => $this->text($row['correo_arrendatario'] ?? ''),
      'Celular del arrendatario' => $this->text($row['celular_arrendatario'] ?? ''),
    ];
    if ($this->yes($row, 'tiene_delegado') && $this->text($row['delegado'] ?? '') !== '') {
      $items += [
        'Delegado' => $this->text($row['delegado']), 'Cédula del delegado' => $this->text($row['cedula_delegado'] ?? ''),
        'Correo del delegado' => $this->text($row['correo_delegado'] ?? ''), 'Celular del delegado' => $this->text($row['celular_delegado'] ?? ''),
      ];
    }
    return array_filter($items, static fn(string $value): bool => $value !== '');
  }

  /** @param array<string,mixed> $row */
  private function facts(array $row): string
  {
    $parking = $this->yes($row, 'tiene_parqueadero')
      ? (implode(' · ', array_filter([$this->text($row['tipo_parqueadero'] ?? ''), $this->text($row['parqueaderos'] ?? ''), $this->text($row['numero_parqueadero'] ?? '') !== '' ? '# ' . $this->text($row['numero_parqueadero']) : ''])) ?: 'Sí')
      : ($this->text($row['tiene_parqueadero'] ?? '') !== '' ? 'No' : '');
    $storage = $this->yes($row, 'tiene_deposito') ? ($this->text($row['depositos'] ?? '') ?: 'Sí') : ($this->text($row['tiene_deposito'] ?? '') !== '' ? 'No' : '');
    $items = array_filter(['Parqueadero' => $parking, 'Depósito' => $storage], static fn(string $value): bool => $value !== '');
    return $items === [] ? '' : $this->grid($items, 'scm-corrective-public-grid--summary');
  }

  /** Servicios con datos; en el acta de recibo con lectura inicial y final. @param array<string,mixed> $row */
  private function services(array $row, bool $readings): string
  {
    $cards = '';
    foreach ([['Energía', 'luz', 'NIC'], ['Agua', 'agua', 'Póliza'], ['Gas', 'gas', 'Contrato']] as [$label, $key, $number]) {
      $items = array_filter([
        $number => $this->text($row[$key] ?? ''),
        'Medidor' => $this->text($row['medidor_' . $key] ?? ''),
        'Lectura inicial' => $readings ? $this->text($row['lectura_inicial_' . $key] ?? '') : '',
        'Lectura final' => $readings ? $this->text($row['lectura_final_' . $key] ?? '') : '',
      ], static fn(string $value): bool => $value !== '');
      if ($items !== []) {
        $cards .= '<div class="scm-delivery-public-card"><h3>' . $label . '</h3>' . $this->grid($items) . '</div>';
      }
    }
    return $cards === '' ? '' : '<section class="scm-corrective-public-card scm-delivery-public-section"><h2>Servicios públicos</h2><div class="scm-delivery-public-cards">' . $cards . '</div></section>';
  }

  /**
   * Inventario, revisión, acta de la revisión y registro fotográfico (Drive en otra pestaña, con aviso). Enlaces firmados:
   * abren con o sin sesión. $from: la vista que los muestra (no se enlaza a sí misma).
   * @param array<string,mixed> $row
   */
  private function links(array $row, string $from): string
  {
    $id = static fn(mixed $value): int => (int) preg_replace('/\D+/', '', is_scalar($value) ? (string) $value : '');
    $html = '';
    $link = function (string $url, string $label) use (&$html): void {
      // En otra pestaña: así no se pierde el documento que se está viendo.
      $html .= '<a class="scm-delivery-public-photo-link" href="' . $this->h($url) . '" target="_blank" rel="noopener">' . $this->h($label) . '<span aria-hidden="true"> ↗</span></a><span class="scm-delivery-public-print-link">' . $this->h($label) . ': ' . $this->h($url) . '</span>';
    };
    if (($inventory = $id($row['id_inventario'] ?? '')) > 0) $link(App::signedInventoryPublicUrl($inventory), 'Ver inventario inicial');
    $review = $from === 'review' ? 0 : $id($from === 'act' ? ($row['id_revision_recibo'] ?? '') : ($row['id_revision'] ?? ''));
    if ($review > 0) $link(ReceiptLinks::signed(ReceiptLinks::REVIEW, $review), 'Ver revisión antes de la desocupación');
    if ($from === 'act' && ($reviewAct = $id($row['id_acta_revision'] ?? '')) > 0) $link(ReceiptLinks::signed(ReceiptLinks::REVIEW_ACT, $reviewAct), 'Ver acta de revisión antes de la desocupación');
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

  /** @param list<array<string,string>> $rows */
  private function table(array $rows, bool $material): string
  {
    $body = '';
    foreach ($rows as $row) {
      $body .= '<tr><td>' . $this->h((string) ($row['d'] ?? '')) . '</td><td>' . $this->h((string) ($row['c'] ?? '')) . '</td>'
        . ($material ? '<td>' . $this->h((string) ($row['m'] ?? '')) . '</td>' : '')
        . '<td>' . $this->state((string) ($row['e'] ?? '')) . '</td><td>' . $this->state((string) ($row['f'] ?? '')) . '</td><td>' . $this->h((string) ($row['o'] ?? '')) . '</td></tr>';
    }
    return '<div class="scm-inv-table-wrap"><table class="scm-inv-table"><thead><tr><th>Descripción</th><th>Cantidad</th>' . ($material ? '<th>Tipo de material</th>' : '')
      . '<th>Estado inicial</th><th>Estado final</th><th>Observaciones del inventario</th></tr></thead><tbody>' . $body . '</tbody></table></div>';
  }

  private function found(string $text): string
  {
    return '<p class="scm-inv-note"><strong>Observaciones encontradas:</strong> ' . nl2br($this->h($text !== '' ? $text : ReceiptReviewData::NONE)) . '</p>';
  }

  /** @param array<string,mixed> $row */
  private function closing(array $row, string $sentence, string $performed, string $date): string
  {
    $delegated = $this->yes($row, 'tiene_delegado') && $this->text($row['delegado'] ?? '') !== '';
    $creator = $this->text($row['creador'] ?? '');
    $signers = $this->party('Verificador de inmuebles', $creator, $this->text($row['email_creador'] ?? ''), $this->text($row['celular_creador'] ?? ''));
    $coordinator = $this->text($row['coordinador'] ?? '');
    if ($coordinator !== '' && mb_strtolower($coordinator, 'UTF-8') !== mb_strtolower($creator, 'UTF-8')) {
      $signers .= $this->party('Coordinador contractual', $coordinator, $this->text($row['email_coordinador'] ?? ''), $this->text($row['celular_coordinador'] ?? ''));
    }
    if ($this->insurer($row)) {
      // Recibo con la aseguradora: el acta se firmó en físico; la copia va en «Acta manual».
      $signers .= $this->party('Recibido con la aseguradora', $this->text($row['aseguradora'] ?? ''), '', '');
      $sentence = 'El acta de recibo se firmó en físico con la aseguradora (copia en «Acta manual firmada»)';
    } else {
      $signers .= $delegated
        ? $this->party('Quien entrega en representación del arrendatario', $this->text($row['delegado']), $this->text($row['correo_delegado'] ?? ''), $this->text($row['celular_delegado'] ?? ''))
        : $this->party('Quien entrega (arrendatario)', $this->text($row['arrendatario'] ?? ''), $this->text($row['correo_arrendatario'] ?? ''), $this->text($row['celular_arrendatario'] ?? ''));
    }
    return '<section class="scm-corrective-public-card scm-inv-closing"><p class="scm-inv-text">' . $this->h($sentence) . ($date !== '' ? ' el ' . $this->h(rtrim($date, '.')) : '') . '.</p>'
      . '<div class="scm-inv-signatures">' . $signers . '</div><p class="scm-inv-performed">' . $this->h($performed) . '</p></section>';
  }

  /** Quien hizo la revisión, como sello al final. @param array<string,mixed> $row */
  private function performed(array $row, string $sentence): string
  {
    $creator = $this->text($row['creador'] ?? '');
    return '<section class="scm-corrective-public-card scm-inv-closing"><div class="scm-inv-signatures">'
      . $this->party('Realizado por', $creator, $this->text($row['email_creador'] ?? ''), $this->text($row['celular_creador'] ?? ''))
      . '</div><p class="scm-inv-performed">' . $this->h($sentence) . '</p></section>';
  }

  private function party(string $role, string $name, string $email, string $phone): string
  {
    return '<div class="scm-inv-signature"><span class="scm-inv-signature-line"></span><strong>' . $this->h($name !== '' ? $name : '-') . '</strong><small>' . $this->h($role) . '</small>'
      . ($email !== '' ? '<small>' . $this->h($email) . '</small>' : '') . ($phone !== '' ? '<small>Cel. ' . $this->h($phone) . '</small>' : '') . '</div>';
  }

  /** ¿Recibo con la aseguradora (acta manual firmada en físico)? @param array<string,mixed> $row */
  private function insurer(array $row): bool
  {
    return strcasecmp($this->text($row['recibido_con_aseguradora'] ?? ''), 'Si') === 0;
  }

  /**
   * Recibo con la aseguradora: aseguradora, fecha y las fotos o el PDF del acta manual, que se ven en esta misma página
   * (el PDF se carga en un visor de la página: file.php lo sirve aislado y el navegador no lo muestra en un marco).
   * @param array<string,mixed> $row
   */
  private function manual(array $row, string $date): string
  {
    if (!$this->insurer($row)) return '';
    $files = \SCM\App\SuCasaControlServiciosInmobiliarios::receiptInsurerFiles($row);
    $media = '';
    foreach ($files as $i => $file) {
      $label = 'Acta manual · archivo ' . ($i + 1);
      if ($file['mime'] === 'application/pdf') {
        $media .= '<figure class="scm-receipt-manual-pdf"><iframe title="' . $this->h($label) . '" data-receipt-pdf="' . $this->h($file['url']) . '"></iframe>'
          . '<figcaption>' . $this->h($label) . ' (PDF)</figcaption><span class="scm-delivery-public-print-link">' . $this->h($label) . ': ' . $this->h($file['url']) . '</span></figure>';
      } else {
        $media .= '<figure class="scm-receipt-manual-photo"><img src="' . $this->h($file['url']) . '" alt="' . $this->h($label) . '" loading="lazy"><figcaption>' . $this->h($label) . '</figcaption></figure>';
      }
    }
    $script = str_contains($media, 'data-receipt-pdf')
      ? '<script>document.querySelectorAll("[data-receipt-pdf]").forEach(function(f){fetch(f.getAttribute("data-receipt-pdf"),{credentials:"same-origin"}).then(function(r){if(!r.ok)throw new Error();return r.blob();}).then(function(b){f.src=URL.createObjectURL(new Blob([b],{type:"application/pdf"}));}).catch(function(){var p=document.createElement("p");p.className="scm-inv-text";p.textContent="No se pudo cargar el PDF del acta manual.";f.replaceWith(p);});});</script>'
      : '';
    return $this->card('Acta manual firmada con la aseguradora', $this->grid(['Aseguradora' => $this->text($row['aseguradora'] ?? ''), 'Fecha y hora de recibo' => $date, 'Archivos' => (string) count($files)])
      . ($media !== '' ? '<div class="scm-receipt-manual">' . $media . '</div>' . $script : '<p class="scm-inv-text">No hay archivos del acta manual.</p>'));
  }

  private function card(string $title, string $body): string
  {
    return $body === '' ? '' : '<section class="scm-corrective-public-card"><h2>' . $this->h($title) . '</h2>' . $body . '</section>';
  }

  /** @param array<string,string> $items */
  private function grid(array $items, string $class = ''): string
  {
    $html = '';
    foreach ($items as $label => $value) {
      $html .= '<div><span>' . $this->h($label) . '</span><strong>' . $this->h($value !== '' ? $value : '-') . '</strong></div>';
    }
    return '<div class="scm-corrective-public-grid' . ($class !== '' ? ' ' . $class : '') . '">' . $html . '</div>';
  }

  private function state(string $state): string
  {
    $key = strtr(mb_strtolower(trim($state), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
    $tone = ['bueno' => 'good', 'buena' => 'good', 'regular' => 'fair', 'malo' => 'bad', 'mala' => 'bad'][$key] ?? '';
    return $tone === '' ? $this->h($state !== '' ? $state : '-') : '<span class="scm-inv-state-badge is-' . $tone . '">' . $this->h($state) . '</span>';
  }

  /** @param array<string,mixed> $row */
  private function yes(array $row, string $key): bool
  {
    return strcasecmp($this->text($row[$key] ?? ''), 'Si') === 0;
  }

  private function text(mixed $value): string
  {
    return is_array($value) ? '' : trim(strip_tags(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
  }

  private function h(string $value): string
  {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
}
