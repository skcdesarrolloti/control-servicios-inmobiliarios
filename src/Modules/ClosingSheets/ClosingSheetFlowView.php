<?php

declare(strict_types=1);

namespace SCM\Modules\ClosingSheets;

use SCM\Modules\Pending\PublicServicesDocument;

/**
 * Páginas del flujo de la hoja de cierre: revisión de servicios antes de la ocupación
 * (revision-servicios-cierre.php), la hoja en solo lectura para aprobarla o no (hoja-cierre-ver.php), el listado
 * (hojas-cierre.php).
 */
final class ClosingSheetFlowView
{
  private const STATE_TONES = [
    ClosingSheetService::STATUS_NEW => 'warn', ClosingSheetWorkflow::STATUS_REVIEWED => 'info',
    ClosingSheetWorkflow::APPROVED => 'good', ClosingSheetWorkflow::REJECTED => 'bad', 'Realizada' => 'done', ClosingSheetWorkflow::DESISTED => 'off',
  ];

  /**
   * Estructura común (barra, encabezado y contenido).
   * @param array{base_url:string,logo:string,favicon:string,css:list<string>,js:list<string>,user:string,session:bool} $page
   * @param array<string,string> $facts
   */
  public static function page(array $page, string $title, string $eyebrow, string $icon, array $facts, string $body, string $state = '', bool $hero = true): string
  {
    $h = [self::class, 'e'];
    $facts = array_filter($facts, static fn($value): bool => trim((string) $value, ' #') !== '');
    $css = implode('', array_map(static fn(string $href): string => '<link rel="stylesheet" href="' . $h($href) . '">', $page['css']));
    $js = implode('', array_map(static fn(string $src): string => '<script src="' . $h($src) . '" defer></script>', $page['js']));
    return '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
      . '<title>' . $h($title) . ' · SKC SuCasa Inmobiliaria</title>'
      . ($page['favicon'] !== '' ? '<link rel="icon" href="' . $h($page['favicon']) . '" sizes="32x32">' : '')
      . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap">'
      . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200">'
      . $css . \SCM\Views\SessionGuardView::tags($page['base_url']) . $js . '</head><body class="scm-review-page cs-page csf-page' . (!empty($page['embed']) ? ' is-embed' : '') . '">'
      . '<main class="scm-review-page-shell cs-shell">'
      . ($hero ? '<section class="rp-hero"><span class="rp-hero-icon material-symbols-outlined" aria-hidden="true">' . $h($icon) . '</span><div class="rp-hero-text">'
        . '<p class="rp-eyebrow">' . $h($eyebrow) . '</p><h1>' . $h($title) . ($state !== '' ? ' ' . self::badge($state) : '') . '</h1>'
        . ($facts !== [] ? '<dl class="rp-facts">' . implode('', array_map(static fn($term, $value): string => '<div><dt>' . $h($term) . '</dt><dd>' . $h($value) . '</dd></div>', array_keys($facts), $facts)) . '</dl>' : '')
        . '</div></section>' : '')
      . $body . '</main></body></html>';
  }

  public static function badge(string $state): string
  {
    return '<span class="csf-badge is-' . (self::STATE_TONES[$state] ?? 'info') . '">' . self::e($state !== '' ? $state : 'Sin estado') . '</span>';
  }

  public static function message(string $title, string $text, string $icon = 'info', array $links = []): string
  {
    return '<section class="rp-card cs-done csf-message"><span class="material-symbols-outlined cs-done-icon is-' . self::e($icon) . '" aria-hidden="true">' . self::e($icon) . '</span>'
      . '<h2>' . self::e($title) . '</h2><p>' . self::e($text) . '</p>'
      . ($links !== [] ? '<div class="cs-actions">' . implode('', array_map(static fn(array $link): string => '<a class="' . ($link['primary'] ?? false ? 'cs-primary' : 'cs-secondary') . '" href="' . self::e($link['url']) . '">' . self::e($link['label']) . '</a>', $links)) . '</div>' : '')
      . '</section>';
  }

  /** Datos fijos de la hoja que se muestran arriba. @return array<string,string> */
  public static function facts(array $closing): array
  {
    $date = (int) ($closing['fecha'] ?? 0);
    return [
      'Inmueble' => '#' . trim((string) ($closing['id_inmueble'] ?? '')),
      'Dirección' => trim((string) ($closing['direccion'] ?? '')),
      'Arrendatario' => trim((string) ($closing['arrendatario'] ?? '')),
      'Hizo la hoja' => trim((string) ($closing['creador'] ?? '')),
      'Fecha' => $date > 0 ? self::date($date) : '',
    ];
  }

  // ---------------------------------------------------------------- revisión

  /**
   * @param array{closing:array<string,mixed>,services:array<string,array<string,mixed>>,results:list<string>,last_review:array<string,mixed>|null} $form
   * @param array<string,string> $hidden firma o nonce @param array<string,mixed> $actor
   */
  public static function reviewBody(array $form, array $hidden, array $actor, string $viewUrl): string
  {
    $closing = $form['closing'];
    $resultOptions = static fn(string $selected) => '<option value="">Selecciona…</option>' . implode('', array_map(
      static fn(string $value): string => '<option value="' . self::e($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . self::e(ClosingSheetWorkflow::statusLabel($value)) . '</option>', $form['results']));
    $blocks = '';
    foreach ($form['services'] as $key => $service) {
      $id = 'csf_' . $key;
      $blocks .= '<fieldset class="cs-section csf-service" data-csf-service' . ($service['checked'] ? '' : ' data-off') . '><legend>' . self::e($service['label']) . '</legend>'
        . '<label class="cs-check csf-toggle"><input type="checkbox" name="revisar[' . self::e($key) . ']" value="1" data-csf-toggle' . ($service['checked'] ? ' checked' : '') . '> <span>Revisar este servicio</span></label>'
        . '<div class="cs-grid" data-csf-fields>'
        . self::input($id . '_cuenta', 'cuenta_' . $key, $service['account_label'], $service['account'], 'text', 'Se actualiza en la hoja y en el mandato.')
        . self::input($id . '_medidor', 'medidor_' . $key, '# Medidor', $service['meter'])
        . self::input($id . '_corte', 'corte_' . $key, 'Fecha de corte', $service['cutoff'], 'date')
        . '<div class="cs-field"><label class="cs-label" for="' . $id . '_resultado">Resultado en tiempo <span class="cs-req" aria-hidden="true">*</span></label><select class="cs-input" id="' . $id . '_resultado" name="resultado_' . self::e($key) . '" data-csf-required data-csf-status>' . $resultOptions((string) $service['status']) . '</select></div>'
        . self::input($id . '_valor', 'valor_' . $key, 'Resultado en valores', $service['value'], 'text', 'Al día: 0. En mora: el valor adeudado en pesos.')
        . '</div></fieldset>';
    }
    $last = $form['last_review'];
    $previous = $last !== null
      ? '<p class="cs-note csf-note"><span class="material-symbols-outlined" aria-hidden="true">history</span> Ya hay una revisión de esta hoja (#' . (int) $last['_ID'] . ', ' . self::e(self::date((int) ($last['fecha'] ?? 0))) . ', ' . self::e($last['realizado_por'] ?? '') . '). Si registras otra, la hoja toma los nuevos resultados.</p>'
      : '';
    return '<form class="cs-form" data-csf-form data-csf-draft="cierre:revision:' . (int) $closing['_ID'] . '" method="post" novalidate>'
      . self::hidden($hidden + ['accion' => 'revision'])
      . '<section class="cs-section csf-intro"><p>Revisa cada servicio del inmueble antes de entregarlo. Al guardar, la hoja de cierre pasa a <strong>' . self::e(ClosingSheetWorkflow::STATUS_REVIEWED) . '</strong>, se avisa a quienes la aprueban y se envía al propietario el resultado (según la configuración).</p>'
      . '<p class="csf-actor"><span class="material-symbols-outlined" aria-hidden="true">badge</span> Queda registrada a nombre de <strong>' . self::e($actor['name']) . '</strong> (ID empleado ' . self::e($actor['employee_id']) . ').</p>' . $previous . '</section>'
      . $blocks
      . '<p class="cs-error" data-csf-error role="alert" hidden></p>'
      . '<div class="cs-actions"><a class="cs-secondary" href="' . self::e($viewUrl) . '"><span class="material-symbols-outlined" aria-hidden="true">visibility</span> Ver hoja de cierre</a>'
      . '<button type="submit" class="cs-primary"><span class="material-symbols-outlined" aria-hidden="true">fact_check</span> Registrar revisión</button></div>'
      . '</form>' . self::done();
  }

  // ---------------------------------------------------------------- hoja en solo lectura

  /** Datos del negocio que van en el resumen de arriba (no se repiten en su sección): columna => [etiqueta, en pesos]. */
  private const SUMMARY = [
    'valor_canon' => ['Canon', true], 'valor_administracion' => ['Administración', true], 'incluye_iva' => ['¿Canon con IVA?', false],
    'iva_total_precio' => ['IVA del canon', true], 'meses_contrato' => ['Meses de contrato', false], 'tasa_administracion' => ['Comisión (%)', false],
    'porcentaje_incremento' => ['Incremento pactado', false], 'derechos_inmobiliarios' => ['Derechos inmobiliarios', false], 'dias_gracia' => ['Días de gracia', false],
  ];

  /**
   * La hoja como documento (membrete, resumen, secciones, revisión, lista de chequeo y firmas), con las acciones afuera.
   * @param array{closing:array<string,mixed>,values:array<string,mixed>,owners:list<array<string,mixed>>,options:array<string,mixed>,review:array<string,mixed>|null,results:list<array<string,mixed>>,signers:list<array<string,mixed>>,company:array<string,string>} $sheet
   * @param array{view:bool,review:bool,respond:bool,edit:bool} $can @param array<string,string> $hidden @param array<string,string> $links review y edit
   */
  public static function sheetBody(array $sheet, array $can, array $hidden, array $links, string $logo = ''): string
  {
    $closing = $sheet['closing'];
    $state = ClosingSheetWorkflow::state($closing);
    $actions = '';
    if ($can['review'] && ClosingSheetWorkflow::canReview($closing)) {
      $actions .= '<a class="cs-primary" href="' . self::e($links['review']) . '"><span class="material-symbols-outlined" aria-hidden="true">fact_check</span> ' . ($sheet['review'] !== null ? 'Repetir revisión de servicios' : 'Hacer revisión de servicios') . '</a>';
    }
    // Editar una hoja aprobada la devuelve a "Esperando respuesta"; una realizada ya tiene contrato y una desistida no cambia.
    if ($can['edit'] && !in_array($state, ['Realizada', ClosingSheetWorkflow::DESISTED], true)) {
      $actions .= '<a class="cs-secondary" href="' . self::e($links['edit']) . '"><span class="material-symbols-outlined" aria-hidden="true">edit</span> Editar hoja</a>';
    }
    // El formulario para responder va al final, después de leer la hoja; arriba solo un atajo hasta él.
    $respond = $can['respond'] && ClosingSheetWorkflow::canRespond($closing);
    if ($respond) {
      $actions = '<a class="cs-primary" href="#responder"><span class="material-symbols-outlined" aria-hidden="true">rate_review</span> Ir a responder</a>' . $actions;
    }
    $desist = !empty($can['desist']) && ClosingSheetDesist::canDesist($closing) && !empty($sheet['desist_reasons']);
    if ($desist) {
      $actions .= '<button type="button" class="cs-secondary csf-desist-open" data-csf-desist-open><span class="material-symbols-outlined" aria-hidden="true">block</span> Desistir negocio</button>';
    }
    $actions .= '<button type="button" class="cs-secondary" data-csf-print><span class="material-symbols-outlined" aria-hidden="true">print</span> Imprimir</button>';

    $html = '<div class="cs-actions csf-toolbar">' . $actions . '</div>';
    if (!$respond && $can['respond'] && $state === ClosingSheetService::STATUS_NEW) {
      $html .= '<p class="cs-note csf-note csf-pending"><span class="material-symbols-outlined" aria-hidden="true">schedule</span> Podrás aprobarla o no cuando se registre la revisión de servicios públicos.</p>';
    }

    $values = $sheet['values'];
    $summary = [];
    foreach (self::SUMMARY as $column => [$label, $money]) {
      $value = $values[$column] ?? '';
      $summary[] = [$label, self::amount(is_array($value) ? '' : (string) $value, $money)];
    }
    $exceptions = $sheet['exceptions'] ?? [];
    $doc = self::docHeader($closing, $sheet['company'], $logo)
      . self::desistBlock($closing)
      . self::exceptionsBlock($exceptions)
      . self::responseBlock($closing)
      . self::keyValues('Resumen del negocio', $summary, 'csf-summary')
      . self::keyValues('Datos del estudio y entrega', [
        ['Fecha posible de entrega', self::anyDate($closing['fecha_posible_entrega'] ?? '')], ['Aseguradora', (string) ($closing['aseguradora'] ?? '')],
        ['Número de solicitud', (string) ($closing['numero_solicitud'] ?? '')], ['Medio', (string) ($closing['medio'] ?? '')],
        ['Ubicación de llaves', (string) ($closing['ubicacion_llaves'] ?? '')],
        ['Encargado de llaves', trim((string) ($closing['persona_llaves'] ?? '') . ' ' . (string) ($closing['contacto_llaves'] ?? ''))],
      ]);
    foreach (ClosingSheetForm::SECTIONS as [$title, $fields]) {
      if ($title === 'Datos del negocio') {
        $fields = array_values(array_filter($fields, static fn(array $field): bool => !isset(self::SUMMARY[$field['name']])));
        $title = 'Inmueble y negocio';
      }
      $doc .= self::readSection($title, $fields, $values, $sheet['options']);
      if ($title === 'Propietario') {
        $doc .= self::ownersBlock($sheet['owners'], $values);
      }
    }
    $doc .= self::reviewBlock($sheet) . self::checklistBlock($values, $sheet['documents'] ?? [], $sheet['owners'], array_column($exceptions, null, 'item')) . self::signatures($sheet['signers']) . self::docFooter($sheet['company']);
    return $html . '<article class="csf-doc">' . $doc . '</article>' . ($respond ? self::responseForm($hidden, $state, count($exceptions)) : '')
      . ($desist ? self::desistDialog($hidden, $sheet['desist_reasons']) : '')
      . '<dialog class="csf-dialog" data-csf-dialog><header><strong>Revisión de servicios públicos</strong><button type="button" class="cs-secondary" data-csf-dialog-close>Cerrar</button></header><iframe title="Revisión de servicios públicos" referrerpolicy="no-referrer"></iframe></dialog>'
      . ClosingSheetDocumentsView::dialogs() . self::done();
  }

  /** @param array<string,string> $company */
  private static function docHeader(array $closing, array $company, string $logo): string
  {
    $date = (int) ($closing['fecha'] ?? 0);
    $facts = [
      'Fecha' => $date > 0 ? self::date($date) : '', 'Inmueble' => '#' . trim((string) ($closing['id_inmueble'] ?? '')),
      'Dirección' => trim((string) ($closing['direccion'] ?? '')), 'Propietario' => trim((string) ($closing['propietario'] ?? '')),
      'Arrendatario' => trim((string) ($closing['arrendatario'] ?? '')), 'Mandato' => '#' . trim((string) ($closing['id_contrato'] ?? '')),
    ];
    $items = '';
    foreach ($facts as $term => $value) {
      if (trim($value, ' #') !== '') {
        $items .= '<div><dt>' . self::e($term) . '</dt><dd>' . self::e($value) . '</dd></div>';
      }
    }
    return '<header class="csf-doc-head"><div class="csf-doc-brand">' . ($logo !== '' ? '<img src="' . self::e($logo) . '" alt="SKC SuCasa Inmobiliaria">' : '')
      . '<div><strong>SKC SuCasa Inmobiliaria</strong><span>NIT ' . self::e($company['nit']) . '</span></div></div>'
      . '<div class="csf-doc-title"><p>Hoja de cierre de negocio</p><h1>#' . (int) $closing['_ID'] . '</h1>' . self::badge(ClosingSheetWorkflow::state($closing)) . '</div></header>'
      . '<dl class="csf-doc-facts">' . $items . '</dl>';
  }

  /** @param list<array{0:string,1:string}> $pairs */
  private static function keyValues(string $title, array $pairs, string $class = ''): string
  {
    $items = '';
    foreach ($pairs as [$label, $value]) {
      if (trim($value) !== '') {
        $items .= '<div class="csf-item"><dt>' . self::e($label) . '</dt><dd>' . self::e($value) . '</dd></div>';
      }
    }
    return $items === '' ? '' : '<section class="cs-section ' . $class . '"><h2>' . self::e($title) . '</h2><dl class="csf-grid">' . $items . '</dl></section>';
  }

  /** Cierre del documento: quién elaboró, verificó y autorizó, con su firma si la tiene en Funcionarios. @param list<array<string,mixed>> $signers */
  private static function signatures(array $signers): string
  {
    $html = '';
    foreach ($signers as $signer) {
      $done = trim((string) $signer['name']) !== '';
      $html .= '<div class="csf-sign' . ($done ? '' : ' is-pending') . '"><div class="csf-sign-line">'
        . ($done && $signer['signature'] !== '' ? '<img src="' . self::e($signer['signature']) . '" alt="Firma de ' . self::e($signer['name']) . '">' : '') . '</div>'
        . '<strong>' . self::e($done ? $signer['name'] : 'Pendiente') . '</strong>'
        . '<span>' . self::e($signer['action'] . ' · ' . ($done && $signer['cargo'] !== '' ? $signer['cargo'] : $signer['role'])) . '</span>'
        . ($done && (int) $signer['date'] > 0 ? '<small>' . self::e(self::date((int) $signer['date'])) . '</small>' : '') . '</div>';
    }
    return '<section class="cs-section csf-signatures"><h2>Realizado por</h2><div class="csf-sign-grid">' . $html . '</div></section>';
  }

  /** @param array<string,string> $company */
  private static function docFooter(array $company): string
  {
    $parts = array_filter(['SKC SuCasa Inmobiliaria', 'NIT ' . $company['nit'], $company['address'], $company['phone'] !== '' ? 'Tel. ' . $company['phone'] : '', $company['email']]);
    return '<footer class="csf-doc-foot">' . self::e(implode(' · ', $parts)) . '</footer>';
  }

  /** Valores en pesos con $ (los que traen texto, como "No aplica", quedan igual). */
  private static function amount(string $value, bool $money): string
  {
    $value = trim($value);
    if (!$money || $value === '' || preg_match('/^[\d.]+$/', $value) !== 1) {
      return $value;
    }
    return '$' . number_format((int) str_replace('.', '', $value), 0, ',', '.');
  }

  /** Fecha guardada como timestamp o como texto. */
  private static function anyDate(mixed $value): string
  {
    $value = trim((string) $value);
    if ($value === '' || $value === '0') {
      return '';
    }
    return ctype_digit($value) ? self::date((int) $value) : $value;
  }

  private static function responseBlock(array $closing): string
  {
    $state = ClosingSheetWorkflow::state($closing);
    if (!in_array($state, [ClosingSheetWorkflow::APPROVED, ClosingSheetWorkflow::REJECTED, 'Realizada'], true) || trim((string) ($closing['aprobador'] ?? '')) === '') {
      return '';
    }
    $note = trim((string) ($closing['observacion_respuesta'] ?? ''));
    $date = (int) ($closing['fecha_repuesta'] ?? 0);
    return '<section class="cs-section csf-response is-' . (self::STATE_TONES[$state] ?? 'info') . '"><h2>Respuesta</h2>'
      . '<p><strong>' . self::e($state === 'Realizada' ? ClosingSheetWorkflow::APPROVED : $state) . '</strong> por ' . self::e($closing['aprobador']) . ($date > 0 ? ' el ' . self::e(self::date($date)) : '') . '.</p>'
      . ($note !== '' ? '<p class="csf-quote">' . nl2br(self::e($note)) . '</p>' : '') . '</section>';
  }

  /**
   * Excepciones a políticas de la lista de chequeo, en rojo y antes de todo, para quien aprueba.
   * @param list<array<string,mixed>> $exceptions ClosingSheetPolicies::exceptions()
   */
  private static function exceptionsBlock(array $exceptions): string
  {
    if ($exceptions === []) {
      return '';
    }
    $rows = '';
    foreach ($exceptions as $entry) {
      $policies = '';
      foreach ($entry['policies'] as $policy) {
        $policies .= '<details><summary>Política #' . (int) $policy['id'] . ': ' . self::e($policy['title']) . '</summary>'
          . ($policy['text'] !== '' ? '<p>' . nl2br(self::e($policy['text'])) . '</p>' : '') . '</details>';
      }
      $justification = trim((string) $entry['justification']);
      $file = ($entry['kind'] ?? '') === ClosingSheetPolicies::KIND_FILE;
      $rows .= '<li><p class="csf-breach-item"><span class="csf-result is-bad">' . self::e($file ? 'Falta el archivo' : $entry['state']) . '</span> <strong>' . self::e($entry['text']) . '</strong> <small>' . self::e($entry['group']) . '</small></p>'
        . ($file ? '<p class="csf-breach-rule">Está en «Cumple», pero el archivo obligatorio no se ha subido.</p>' : ($entry['note'] !== '' ? '<p class="csf-breach-rule">' . self::e($entry['note']) . '</p>' : '')) . $policies
        . ($justification !== ''
          ? '<p class="csf-breach-why"><b>' . ($file ? 'Por qué no se adjuntó:' : 'Justificación:') . '</b> ' . nl2br(self::e($justification)) . ($entry['by'] !== '' ? ' <small>— ' . self::e($entry['by']) . ((int) $entry['at'] > 0 ? ', ' . self::e(self::date((int) $entry['at'])) : '') . '</small>' : '') . '</p>'
          : '<p class="csf-breach-why is-missing"><b>Sin justificación</b> (la hoja se llenó antes de esta regla).</p>')
        . '</li>';
    }
    $files = count(array_filter($exceptions, static fn(array $entry): bool => ($entry['kind'] ?? '') === ClosingSheetPolicies::KIND_FILE));
    $policies = count($exceptions) - $files;
    $parts = array_filter([
      $policies > 0 ? ($policies === 1 ? 'una política incumplida' : $policies . ' políticas incumplidas') : '',
      $files > 0 ? ($files === 1 ? 'un archivo obligatorio pendiente' : $files . ' archivos obligatorios pendientes') : '',
    ]);
    return '<section class="cs-section csf-breaches" role="alert"><h2><span class="material-symbols-outlined" aria-hidden="true">gpp_bad</span> ' . self::e(ucfirst(implode(' y ', $parts))) . '</h2>'
      . '<p class="csf-breach-lead">Revisa cada excepción y su justificación antes de aprobar la hoja.</p><ul class="csf-breach-list">' . $rows . '</ul></section>';
  }

  /** @param array<string,string> $hidden */
  private static function responseForm(array $hidden, string $state, int $breaches = 0): string
  {
    return '<form class="cs-section csf-respond" id="responder" data-csf-form data-csf-confirm data-csf-breaches="' . $breaches . '" method="post" novalidate><h2>Responder la hoja de cierre</h2>'
      . self::hidden($hidden + ['accion' => 'respuesta'])
      . ($breaches > 0 ? '<p class="csf-breach-alert" role="alert"><span class="material-symbols-outlined" aria-hidden="true">gpp_bad</span> Esta hoja tiene ' . ($breaches === 1 ? 'una excepción' : $breaches . ' excepciones') . ' (políticas incumplidas o archivos obligatorios pendientes). Revisa las justificaciones en rojo al inicio de la hoja antes de aprobarla.</p>' : '')
      . ($state === ClosingSheetWorkflow::REJECTED ? '<p class="cs-note">No se había aprobado; quien la hizo la corrigió o vuelve a ponerla a consideración.</p>' : '')
      . '<label class="cs-label" for="csf_observacion">Observación <span class="cs-help">(obligatoria si no se aprueba; la recibe quien hizo la hoja)</span></label>'
      . '<textarea class="cs-input" id="csf_observacion" name="observacion" rows="3" maxlength="2000"></textarea>'
      . '<p class="cs-error" data-csf-error role="alert" hidden></p>'
      . '<div class="cs-actions"><button type="submit" name="estado" value="' . self::e(ClosingSheetWorkflow::REJECTED) . '" class="cs-secondary csf-reject"><span class="material-symbols-outlined" aria-hidden="true">block</span> No aprobar</button>'
      . '<button type="submit" name="estado" value="' . self::e(ClosingSheetWorkflow::APPROVED) . '" class="cs-primary csf-approve"><span class="material-symbols-outlined" aria-hidden="true">verified</span> Aprobar</button></div></form>';
  }

  /** Negocio desistido: motivo, fecha y quién (o si se marcó sola porque el contrato o el estudio ya estaban desistidos). */
  private static function desistBlock(array $closing): string
  {
    if (ClosingSheetWorkflow::state($closing) !== ClosingSheetWorkflow::DESISTED) {
      return '';
    }
    $reason = trim((string) ($closing['razon_desistido'] ?? ''));
    $who = trim((string) ($closing['desistido_por'] ?? ''));
    $date = (int) ($closing['fecha_desistido'] ?? 0);
    $auto = str_starts_with($who, 'Automático');
    return '<section class="cs-section csf-response is-off"><h2>Negocio desistido</h2>'
      . '<p><strong>' . self::e(ClosingSheetWorkflow::DESISTED) . '</strong>'
      . ($auto ? ' porque ' . ($who === ClosingSheetDesist::AUTO_BY_STUDY ? 'el estudio de aseguradora' : 'el contrato de arrendamiento') . ' ya estaba desistido' : ($who !== '' ? ' por ' . self::e($who) : ''))
      . ($date > 0 && !$auto ? ' el ' . self::e(self::date($date)) : '') . '.</p>'
      . ($reason !== '' ? '<p class="csf-quote">Motivo: ' . nl2br(self::e($reason)) . '</p>' : '')
      . '<p class="cs-note">Ya no se puede editar, revisar ni aprobar.</p></section>';
  }

  /**
   * Ventana para desistir el negocio (replica el formulario "Desistir negocio" de WordPress).
   * @param array<string,string> $hidden @param list<string> $reasons
   */
  private static function desistDialog(array $hidden, array $reasons): string
  {
    $options = '<option value="">Elige el motivo</option>';
    foreach ($reasons as $reason) {
      $options .= '<option value="' . self::e($reason) . '">' . self::e($reason) . '</option>';
    }
    return '<dialog class="csf-dialog csf-desist-dialog" data-csf-desist-dialog aria-labelledby="csf_desist_title">'
      . '<form class="csf-desist" data-csf-form method="post" novalidate>'
      . '<header><strong id="csf_desist_title">Desistir negocio</strong><button type="button" class="cs-secondary" data-csf-desist-close>Cerrar</button></header>'
      . '<div class="csf-desist-body">' . self::hidden($hidden + ['accion' => 'desistir'])
      . '<p class="cs-note">Al confirmar:</p><ul class="csf-desist-list">'
      . '<li>el contrato "No asignado" del estudio queda <b>Desistido</b>;</li>'
      . '<li>el inmueble vuelve a <b>En borrador</b> para revisarlo y publicarlo de nuevo;</li>'
      . '<li>el estudio de aseguradora queda <b>Aprobado</b> con el contrato desistido (si es <b>' . self::e(ClosingSheetDesist::CHANGE_PROPERTY) . '</b>, vuelve a <b>Esperando respuesta</b>);</li>'
      . '<li>el caso de entrega se cierra como <b>Desistido</b>;</li>'
      . '<li>la hoja queda <b>' . self::e(ClosingSheetWorkflow::DESISTED) . '</b> y se avisa a Notificaciones internas › Negocio desistido.</li></ul>'
      . '<label class="cs-label" for="csf_razon_desistido">Motivo <span class="cs-req" aria-hidden="true">*</span></label>'
      . '<select class="cs-input" id="csf_razon_desistido" name="razon_desistido" data-csf-required required>' . $options . '</select>'
      . '<label class="cs-label" for="csf_observacion_desistido">Observación <span class="cs-help">(opcional; va en el historial y en el aviso)</span></label>'
      . '<textarea class="cs-input" id="csf_observacion_desistido" name="observacion" rows="3" maxlength="2000"></textarea>'
      . '<label class="csf-check"><input type="checkbox" name="confirmar" value="1" data-csf-confirm-check> Confirmo que el negocio se desistió. No se puede deshacer desde el panel.</label>'
      . '<p class="cs-error" data-csf-error role="alert" hidden></p>'
      . '<div class="cs-actions"><button type="button" class="cs-secondary" data-csf-desist-close>Cancelar</button>'
      . '<button type="submit" class="cs-primary csf-reject"><span class="material-symbols-outlined" aria-hidden="true">block</span> Desistir negocio</button></div>'
      . '</div></form></dialog>';
  }

  private static function reviewBlock(array $sheet): string
  {
    $review = $sheet['review'];
    $results = $sheet['results'];
    if ($review === null && $results === []) {
      return '<section class="cs-section"><h2>Revisión de servicios públicos</h2><p class="cs-note">Todavía no se ha hecho la revisión antes de la ocupación.</p></section>';
    }
    $rows = '';
    foreach ($results as $result) {
      $rows .= '<tr><td><strong>' . self::e($result['label']) . '</strong><small>' . self::e(trim($result['account_label'] . ' ' . $result['account'])) . ($result['meter'] !== '' ? ' · Medidor ' . self::e($result['meter']) : '') . '</small></td>'
        . '<td>' . self::e($result['reviewed'] > 0 ? self::date($result['reviewed']) : '—') . '</td>'
        . '<td>' . self::e($result['cutoff'] > 0 ? self::date($result['cutoff']) : '—') . '</td>'
        . '<td><span class="csf-result' . ($result['status'] === 'Al dia' ? ' is-good' : ' is-bad') . '">' . self::e(ClosingSheetWorkflow::statusLabel($result['status'])) . '</span></td>'
        . '<td>' . self::e(ClosingSheetWorkflow::money($result['value'])) . '</td></tr>';
    }
    $who = $review !== null ? 'Revisión #' . (int) $review['_ID'] . ' · ' . trim((string) ($review['realizado_por'] ?? '')) . ' · ' . self::date((int) ($review['fecha'] ?? 0)) : 'Verificó: ' . trim((string) ($sheet['closing']['verificador'] ?? ''));
    return '<section class="cs-section"><h2>Revisión de servicios públicos</h2><p class="cs-note">' . self::e($who) . '</p>'
      . '<div class="cs-table-wrap"><table class="cs-table"><thead><tr><th>Servicio</th><th>Revisado</th><th>Fecha de corte</th><th>Resultado</th><th>Valor</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
      . ($review !== null ? '<div class="cs-actions csf-left"><button type="button" class="cs-secondary" data-csf-preview="' . self::e(PublicServicesDocument::url((int) $review['_ID'])) . '"><span class="material-symbols-outlined" aria-hidden="true">description</span> Ver documento de la revisión</button></div>' : '')
      . '</section>';
  }

  /** @param list<array<string,mixed>> $fields @param array<string,mixed> $values @param array<string,mixed> $options */
  private static function readSection(string $title, array $fields, array $values, array $options): string
  {
    // Codeudores: un bloque por persona.
    [$fields, $groups] = ClosingSheetForm::personGroups($fields);
    $people = '';
    foreach ($groups as $person => $personFields) {
      $block = self::readItems($personFields, $values, $options);
      if ($block !== '') {
        $people .= '<div class="csf-person"><h3>' . self::e($person) . '</h3><dl class="csf-grid">' . $block . '</dl></div>';
      }
    }
    $items = self::readItems($fields, $values, $options);
    return $items === '' && $people === '' ? '' : '<section class="cs-section"><h2>' . self::e($title) . '</h2>' . ($items !== '' ? '<dl class="csf-grid">' . $items . '</dl>' : '') . $people . '</section>';
  }

  /** @param list<array<string,mixed>> $fields @param array<string,mixed> $values @param array<string,mixed> $options */
  private static function readItems(array $fields, array $values, array $options): string
  {
    $items = '';
    foreach ($fields as $field) {
      if (!ClosingSheetService::visible($field, $values)) {
        continue;
      }
      $value = $values[$field['name']] ?? '';
      if (is_string($value) && preg_match('/^a:\d+:\{/', $value) === 1) {
        $value = @unserialize($value, ['allowed_classes' => false]) ?: [];
      }
      $shown = self::shown($field, $value, $options);
      if ($shown === '') {
        continue;
      }
      $wide = in_array($field['type'], ['textarea', 'repeater'], true) || isset(self::ICON_LISTS[$field['name']]);
      $items .= '<div class="csf-item' . ($wide ? ' is-wide' : '') . '"><dt>' . self::e($field['label']) . '</dt><dd>' . $shown . '</dd></div>';
    }
    return $items;
  }

  /** Listas que se muestran como etiquetas con ícono (amenidades y servicios). */
  private const ICON_LISTS = ['zonas_sociales' => true, 'servicios_publicos' => true];

  /**
   * Ícono (Material Symbols) de una amenidad o servicio, por palabra clave para que las opciones nuevas del glosario
   * también tengan uno; el orden importa (piscina infantil antes que infantil, plazoleta BBQ antes que plazoleta).
   */
  private const ICONS = [
    'piscina' => 'pool', 'pool' => 'pool', 'bbq' => 'outdoor_grill', 'parrilla' => 'outdoor_grill', 'sky bar' => 'nightlife',
    'barra' => 'local_bar', 'bar' => 'local_bar', 'gimnasio' => 'fitness_center', 'gym' => 'fitness_center', 'golf' => 'golf_course',
    'polideportivo' => 'sports_basketball', 'cancha' => 'sports_soccer', 'parque infantil' => 'toys', 'guarderia' => 'child_care',
    'juegos' => 'casino', 'biblioteca' => 'local_library', 'estudio' => 'menu_book', 'ejecutivo' => 'business_center',
    'administracion' => 'admin_panel_settings', 'salon social' => 'celebration', 'multi escenario' => 'theater_comedy',
    'teatro' => 'theaters', 'sauna' => 'hot_tub', 'turco' => 'waves', 'spa' => 'spa', 'zen' => 'self_improvement',
    'solarium' => 'wb_sunny', 'chorros' => 'water_drop', 'ducha' => 'shower', 'bano' => 'wc', 'lavanderia' => 'local_laundry_service',
    'locker' => 'inventory_2', 'bodega' => 'warehouse', 'lobby' => 'chair', 'recepcion' => 'room_service', 'espera' => 'event_seat',
    'bahia' => 'directions_car', 'parqueadero' => 'local_parking', 'agua' => 'water_drop', 'acueducto' => 'water_drop',
    'energia' => 'bolt', 'luz' => 'bolt', 'gas' => 'local_fire_department', 'internet' => 'wifi', 'telefon' => 'call', 'aseo' => 'delete',
  ];

  private static function icon(string $label): string
  {
    $key = strtolower(strtr(trim($label), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ñ' => 'n']));
    foreach (self::ICONS as $word => $icon) {
      if (str_contains($key, $word)) {
        return $icon;
      }
    }
    return 'check_circle';
  }

  /** Valor listo para mostrar (HTML escapado). @param array<string,mixed> $field @param array<string,mixed> $options */
  private static function shown(array $field, mixed $value, array $options): string
  {
    if (isset(self::ICON_LISTS[$field['name']]) && is_array($value)) {
      $labels = self::labels($field, $options);
      $chips = '';
      foreach ($value as $one) {
        $text = trim((string) ($labels[(string) $one] ?? $one));
        if ($text !== '') {
          $chips .= '<li><span class="material-symbols-outlined" aria-hidden="true">' . self::icon($text) . '</span>' . self::e($text) . '</li>';
        }
      }
      return $chips === '' ? '' : '<ul class="csf-chips">' . $chips . '</ul>';
    }
    if ($field['type'] === 'repeater') {
      $rows = array_values(array_filter(is_array($value) ? $value : [], 'is_array'));
      $columns = ClosingSheetForm::REPEATERS[$field['name']] ?? [];
      if ($rows === [] || $columns === []) {
        return '';
      }
      return '<div class="cs-table-wrap"><table class="cs-table csf-mini"><thead><tr>' . implode('', array_map(static fn(array $c): string => '<th>' . self::e($c['label']) . '</th>', $columns)) . '</tr></thead><tbody>'
        . implode('', array_map(static fn(array $row): string => '<tr>' . implode('', array_map(static fn(array $c): string => '<td>' . self::e($row[$c['name']] ?? '') . '</td>', $columns)) . '</tr>', $rows)) . '</tbody></table></div>';
    }
    $labels = self::labels($field, $options);
    if (is_array($value)) {
      $parts = array_filter(array_map(static fn($one): string => trim((string) ($labels[(string) $one] ?? $one)), $value), static fn(string $one): bool => $one !== '');
      return self::e(implode(', ', $parts));
    }
    $text = trim((string) $value);
    if ($text === '') {
      return '';
    }
    $text = (string) ($labels[$text] ?? $text);
    return $field['type'] === 'textarea' ? nl2br(self::e($text)) : self::e($field['type'] === 'time' ? substr($text, 0, 5) : $text);
  }

  /** @param array<string,mixed> $field @param array<string,mixed> $options @return array<string,string> */
  private static function labels(array $field, array $options): array
  {
    $source = $field['options'] ?? null;
    $list = is_array($source) ? $source : (is_string($source) ? ($options[$source] ?? []) : []);
    return is_array($list) && !array_is_list($list) ? array_map('strval', $list) : [];
  }

  /** Copropietarios en tarjetas; el principal con los datos de la hoja. @param list<array<string,mixed>> $owners @param array<string,mixed> $values */
  private static function ownersBlock(array $owners, array $values): string
  {
    if (count($owners) < 2) {
      return '';
    }
    $cards = '';
    foreach ($owners as $owner) {
      $main = (int) $owner['index'] === 1;
      $name = $main ? ((string) ($values['propietario'] ?? '') ?: (string) $owner['name']) : (string) $owner['name'];
      $type = $main ? (string) ($values['tipo_persona_propietario'] ?? '') : (string) $owner['type'];
      $details = array_filter([
        ['Participación', ($owner['percent'] ?? '') !== '' ? $owner['percent'] . ' %' : 'Sin registrar'],
        ['Tipo de persona', $type === 'Juridica' ? 'Jurídica' : $type],
        ['Documento', trim(($main ? (string) ($values['tipo_documento_propietario'] ?? '') : (string) ($owner['document_type'] ?? '')) . ' ' . ($main ? (string) ($values['documento_propietario'] ?? '') : (string) ($owner['document'] ?? '')))],
        ['Correo', $main ? (string) ($values['correo_propietario'] ?? '') : (string) ($owner['email'] ?? '')],
        ['Celular', $main ? (string) ($values['celular_propietario'] ?? '') : (string) ($owner['phone'] ?? '')],
        ['Representante legal', $type === 'Juridica' ? trim(($main ? (string) ($values['representante_propietario'] ?? '') : (string) ($owner['representative'] ?? '')) . ' ' . ($main ? (string) ($values['documento_representante_propietario'] ?? '') : (string) ($owner['representative_document'] ?? ''))) : ''],
      ], static fn(array $pair): bool => trim($pair[1]) !== '');
      $cards .= '<div class="csf-person"><h3>' . self::e(($main ? 'Propietario principal' : 'Copropietario ' . (int) $owner['index']) . ' · ' . $name) . '</h3><dl class="csf-grid">'
        . implode('', array_map(static fn(array $pair): string => '<div class="csf-item"><dt>' . self::e($pair[0]) . '</dt><dd>' . self::e($pair[1]) . '</dd></div>', $details)) . '</dl></div>';
    }
    return '<section class="cs-section"><h2>Propietarios y participación</h2>' . $cards . '</section>';
  }

  /**
   * Lista de chequeo con los archivos de cada documento (se ven en la misma página) y los documentos adicionales.
   * @param array<string,mixed> $values @param list<array<string,mixed>> $documents @param list<array<string,mixed>> $owners
   */
  /** @param array<string,array<string,mixed>> $exceptions ítem => excepción a política */
  private static function checklistBlock(array $values, array $documents = [], array $owners = [], array $exceptions = []): string
  {
    $html = '';
    $counts = ['good' => 0, 'bad' => 0, 'muted' => 0];
    $files = ClosingSheetDocumentsView::byItem($documents);
    $names = [];
    foreach ($owners as $owner) {
      $names[(int) ($owner['index'] ?? 0)] = (string) ($owner['name'] ?? '');
    }
    foreach (ClosingSheetForm::CHECKLIST as $notesColumn => [$group, $when, $items]) {
      if ($when !== null && !ClosingSheetService::visible(['when' => $when], $values)) {
        continue;
      }
      $rows = '';
      foreach ($items as [$column, $text]) {
        $state = trim((string) ($values[$column] ?? ''));
        $note = trim((string) ($values['__notes'][$column] ?? ''));
        $attached = '';
        foreach ($files as $key => $list) {
          if (str_starts_with($key, $column . '|')) {
            $person = (int) substr($key, strlen($column) + 1);
            $attached .= ClosingSheetDocumentsView::readList($list, $notesColumn === ClosingSheetForm::OWNER_DOCUMENTS ? ClosingSheetDocuments::personLabel($person, $names[$person] ?? '') : '', $column, $person);
          }
        }
        if ($state === '' && $note === '' && $attached === '') {
          continue;
        }
        $tone = ClosingSheetDocumentsView::tone($state);
        $counts[$tone]++;
        $missing = $documents !== [] && $tone === 'good' && $attached === '' && isset(ClosingSheetForm::DOCUMENT_ITEMS[$column]) ? '<small class="cd-warn">Cumple, pero sin archivo en el panel.</small>' : '';
        $breach = $exceptions[$column] ?? null;
        $fileBreach = $breach !== null && ($breach['kind'] ?? '') === ClosingSheetPolicies::KIND_FILE;
        $why = $breach !== null ? '<small class="csf-breach-why">' . (trim((string) $breach['justification']) !== ''
          ? '<b>' . ($fileBreach ? 'Archivo obligatorio pendiente:' : 'Excepción a política:') . '</b> ' . nl2br(self::e($breach['justification']))
          : '<b>Incumple una política</b> (sin justificación).') . '</small>' : '';
        if ($fileBreach) {
          $missing = '';
        }
        $rows .= '<li' . ($breach !== null ? ' class="is-breach"' : '') . '><span class="csf-result is-' . $tone . '">' . self::e($state !== '' ? $state : 'Sin estado') . '</span><div><p>' . self::e($text) . '</p>' . ($note !== '' ? '<small>' . nl2br(self::e($note)) . '</small>' : '') . $why . $missing . $attached . '</div></li>';
      }
      if ($rows !== '') {
        $html .= '<div class="csf-check-group"><h3>' . self::e($group) . '</h3><ul class="csf-checklist">' . $rows . '</ul></div>';
      }
    }
    $extra = ClosingSheetDocumentsView::readList($files[ClosingSheetForm::EXTRA_DOCUMENTS . '|0'] ?? [], '', ClosingSheetForm::EXTRA_DOCUMENTS);
    if ($extra !== '') {
      $html .= '<div class="csf-check-group"><h3>Documentos adicionales</h3>' . $extra . '</div>';
    }
    $totals = $html === '' ? '' : '<p class="csf-check-totals"><span class="csf-result is-good">Cumple: ' . $counts['good'] . '</span>'
      . '<span class="csf-result is-bad">No cumple: ' . $counts['bad'] . '</span><span class="csf-result is-muted">No aplica u otro: ' . $counts['muted'] . '</span>'
      . ($documents !== [] ? '<span class="csf-result is-muted">Archivos: ' . count($documents) . '</span>' : '') . '</p>'
      . ($documents !== [] ? ClosingSheetDocumentsView::actorBar($names, $values) : '');
    return '<section class="cs-section csf-checks"><h2>Lista de chequeo y documentos</h2>' . $totals . ($html !== '' ? $html : '<p class="cs-note">La hoja no tiene lista de chequeo (hojas anteriores a la lista).</p>') . '</section>';
  }

  // ---------------------------------------------------------------- listado

  /**
   * @param array<string,int> $counts estado => cantidad @param list<array<string,mixed>> $rows
   * @param array{review:bool,respond:bool,edit:bool} $can
   */
  public static function listBody(array $counts, array $rows, string $state, string $query, array $can, string $baseUrl): string
  {
    $tabs = '';
    foreach (ClosingSheetWorkflow::LIST_STATES as $option) {
      $tabs .= '<a class="csf-tab' . ($option === $state ? ' is-active' : '') . '" href="?' . self::e(http_build_query(['estado' => $option, 'q' => $query])) . '">' . self::e($option) . ' <span>' . (int) ($counts[$option] ?? 0) . '</span></a>';
    }
    $body = '';
    foreach ($rows as $row) {
      $id = (int) $row['_ID'];
      $actions = '<a class="cs-secondary" href="hoja-cierre-ver.php?numero=' . $id . '">Ver</a>';
      if ($can['review'] && ClosingSheetWorkflow::canReview($row)) {
        $actions .= '<a class="cs-secondary" href="revision-servicios-cierre.php?numero=' . $id . '">Revisar servicios</a>';
      }
      if ($can['respond'] && ClosingSheetWorkflow::canRespond($row)) {
        $actions .= '<a class="cs-primary" href="hoja-cierre-ver.php?numero=' . $id . '">Responder</a>';
      }
      $body .= '<tr><td><strong>#' . $id . '</strong><small>' . self::e(self::date((int) ($row['fecha'] ?? 0))) . '</small></td>'
        . '<td>' . self::e($row['direccion'] ?? '') . '<small>Inmueble #' . self::e($row['id_inmueble'] ?? '') . '</small></td>'
        . '<td>' . self::e($row['arrendatario'] ?? '') . '</td>'
        . '<td>' . self::e($row['creador'] ?? '') . (trim((string) ($row['verificador'] ?? '')) !== '' ? '<small>Revisó: ' . self::e($row['verificador']) . '</small>' : '') . (trim((string) ($row['aprobador'] ?? '')) !== '' ? '<small>Respondió: ' . self::e($row['aprobador']) . '</small>' : '') . '</td>'
        . '<td>' . self::badge(ClosingSheetWorkflow::state($row)) . '</td><td><div class="csf-row-actions">' . $actions . '</div></td></tr>';
    }
    return '<section class="cs-section"><form class="csf-search" method="get"><input type="hidden" name="estado" value="' . self::e($state) . '">'
      . '<input class="cs-input" type="search" name="q" value="' . self::e($query) . '" placeholder="Buscar por número, inmueble, dirección, arrendatario o propietario">'
      . '<button class="cs-primary" type="submit"><span class="material-symbols-outlined" aria-hidden="true">search</span> Buscar</button></form>'
      . '<nav class="csf-tabs" aria-label="Estados">' . $tabs . '</nav>'
      . ($body !== '' ? '<div class="cs-table-wrap"><table class="cs-table csf-list"><thead><tr><th>Hoja</th><th>Inmueble</th><th>Arrendatario</th><th>Funcionarios</th><th>Estado</th><th></th></tr></thead><tbody>' . $body . '</tbody></table></div>'
        : '<p class="cs-note">No hay hojas de cierre en este estado' . ($query !== '' ? ' con esa búsqueda' : '') . '.</p>')
      . '<p class="cs-note">Se muestran las 100 más recientes. <a href="' . self::e($baseUrl . '/index.php') . '">Volver al panel</a></p></section>';
  }

  // ---------------------------------------------------------------- piezas

  private static function done(): string
  {
    return '<section class="rp-card cs-done" data-csf-done hidden aria-live="polite"><span class="material-symbols-outlined cs-done-icon" aria-hidden="true">task_alt</span>'
      . '<h2 data-csf-done-title></h2><p data-csf-done-text></p><div class="cs-actions" data-csf-done-links></div></section>';
  }

  private static function input(string $id, string $name, string $label, string $value, string $type = 'text', string $help = ''): string
  {
    return '<div class="cs-field"><label class="cs-label" for="' . self::e($id) . '">' . self::e($label) . ' <span class="cs-req" aria-hidden="true">*</span></label>'
      . '<input class="cs-input" type="' . self::e($type) . '" id="' . self::e($id) . '" name="' . self::e($name) . '" value="' . self::e($value) . '" data-csf-required' . ($type === 'text' ? ' maxlength="180"' : '') . '>'
      . ($help !== '' ? '<small class="cs-help">' . self::e($help) . '</small>' : '') . '</div>';
  }

  /** @param array<string,string> $fields */
  private static function hidden(array $fields): string
  {
    return implode('', array_map(static fn($name, $value): string => '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">', array_keys($fields), $fields));
  }

  public static function date(int $timestamp): string
  {
    return $timestamp > 0 ? (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('America/Bogota'))->format('d/m/Y') : '';
  }

  public static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
}
