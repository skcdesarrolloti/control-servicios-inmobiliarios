<?php

declare(strict_types=1);

namespace SCM\Modules\ContractMovements;

/** Actividades de Cartera › Informe de desocupaciones: mes, vista previa, informe escrito, envío e historial. */
final class VacateReportView
{
  private const MONTHS = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

  public function renderShell(int $year, int $month): string
  {
    $h = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $years = '';
    for ($y = $year + 1; $y >= max(2020, $year - 5); $y--) {
      $years .= '<option value="' . $y . '"' . ($y === $year ? ' selected' : '') . '>' . $y . '</option>';
    }
    $months = '';
    foreach (self::MONTHS as $index => $name) {
      $months .= '<option value="' . ($index + 1) . '"' . ($index + 1 === $month ? ' selected' : '') . '>' . $h($name) . '</option>';
    }
    return '<style>' . VacateReportDocument::styles() . '</style>'
      . '<section class="scm-cm scm-vr" data-scm-vacate-report aria-labelledby="scm-vr-title">'
      . '<header class="scm-cm-head"><div class="scm-cm-head-copy"><p class="scm-cm-kicker">Actividades de cartera</p><h1 id="scm-vr-title">Informe de desocupaciones</h1>'
      . '<p class="scm-cm-subtitle">Desocupaciones realizadas, contratos pendientes por desocupar con fecha e imprevistos del mes. Escribe tu análisis, genera el informe y envíalo por correo o WhatsApp a gerencia o a otros funcionarios.</p></div>'
      . '<form class="scm-vr-period" data-scm-vr-period onsubmit="return false;">'
      . '<label class="scm-cm-field"><span>Año</span><select name="year" data-scm-vr-year>' . $years . '</select></label>'
      . '<label class="scm-cm-field"><span>Mes</span><select name="month" data-scm-vr-month>' . $months . '</select></label>'
      . '<button type="button" class="scm-cm-btn" data-scm-vr-load><span class="material-symbols-outlined" aria-hidden="true">refresh</span><span>Consultar</span></button>'
      . '</form></header>'
      . '<div class="scm-cm-status" data-scm-vr-status role="status" aria-live="polite">Cargando el mes&hellip;</div>'
      . '<div class="scm-vr-grid">'
      . '<div class="scm-vr-preview" data-scm-vr-preview></div>'
      . '<aside class="scm-cm-card scm-vr-compose"><header><h2>Informe escrito</h2></header>'
      . '<p class="scm-vr-help">Parte de un borrador con las cifras del mes: complétalo con el análisis (causas, gestiones, riesgos, acuerdos con propietarios). Al generar el informe se guardan las cifras de este momento.</p>'
      . '<label class="scm-vr-label" for="scm-vr-body">Análisis del mes</label>'
      . '<textarea id="scm-vr-body" class="scm-vr-textarea" rows="14" maxlength="20000" data-scm-vr-body placeholder="Escribe aquí el informe para gerencia"></textarea>'
      . '<div class="scm-vr-compose-actions"><button type="button" class="scm-cm-btn" data-scm-vr-draft title="Volver a escribir el borrador con las cifras del mes">Borrador con cifras</button>'
      . '<button type="button" class="scm-cm-btn scm-vr-primary" data-scm-vr-save disabled><span class="material-symbols-outlined" aria-hidden="true">description</span><span>Generar informe</span></button></div>'
      . '<div class="scm-vr-result" data-scm-vr-result hidden></div>'
      . '</aside></div>'
      . '<section class="scm-cm-card is-wide"><header><h2>Informes generados</h2></header><div data-scm-vr-history><p class="scm-cm-muted">Sin informes todavía.</p></div></section>'
      . '</section>';
  }
}
