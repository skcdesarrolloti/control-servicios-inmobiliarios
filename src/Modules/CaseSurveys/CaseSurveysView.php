<?php

declare(strict_types=1);

namespace SCM\Modules\CaseSurveys;

use SCM\Modules\Pending\PublicServicesUi as UI;
use SCM\Surveys\SurveyCatalog;
use SCM\Surveys\SurveyEngine;

/** Métricas › Encuestas de atención y Configuración › Encuestas de atención (public/assets/js/admin-surveys.js). */
final class CaseSurveysView
{
  private const PILLS = ['por_revisar' => 'Por revisar', 'respondidas' => 'Respondidas', 'sin_respuesta' => 'Sin respuesta', 'todas' => 'Todas'];
  private const TH = '!sp-px-4 !sp-py-3 !sp-text-left !sp-text-[10px] !sp-uppercase !sp-tracking-wide !sp-font-bold !sp-text-service-muted';
  private const TD = '!sp-px-4 !sp-py-3 !sp-text-xs';
  private const ROW = '!sp-border-0 !sp-border-t !sp-border-solid !sp-border-slate-100';

  public static function shell(): string
  {
    return '<section class="!sp-font-sans !sp-text-service-navy" data-scm-surveys aria-live="polite"><div class="!sp-grid !sp-gap-4" data-scm-surveys-content><p class="!sp-m-0 !sp-p-8 !sp-text-center !sp-text-xs !sp-text-service-muted">Cargando encuestas…</p></div></section>';
  }

  /**
   * @param array<string,mixed> $listing SurveyEngine::listing
   * @param array<string,mixed>|null $scores SurveyEngine::scores, si se pidió la calificación.
   */
  public static function render(array $listing, ?array $scores): string
  {
    $counts = $listing['counts'];
    $f = $listing['filters'];
    $answered = (int) $counts['respondidas'];
    $total = (int) $counts['todas'];
    $pill = static fn(bool $active): string => '!sp-inline-flex !sp-items-center !sp-gap-2 !sp-px-3 !sp-py-2 !sp-rounded-lg !sp-border !sp-border-solid !sp-text-xs !sp-font-semibold !sp-font-sans !sp-cursor-pointer '
      . ($active ? '!sp-bg-service-navy !sp-text-white !sp-border-service-navy' : '!sp-bg-white !sp-text-service-navy !sp-border-slate-300 hover:!sp-bg-slate-50');
    $html = '<div class="' . UI::CARD . ' !sp-p-5 !sp-flex !sp-items-start !sp-gap-4"><span class="material-symbols-outlined !sp-text-[28px] !sp-p-2.5 !sp-rounded-xl !sp-bg-service-lilac !sp-text-service-blue" aria-hidden="true">reviews</span>'
      . '<div><h2 class="!sp-m-0 !sp-text-lg !sp-font-bold">Encuestas de atención</h2><p class="!sp-m-0 !sp-mt-1 !sp-text-xs !sp-text-service-muted">Lo que cuentan propietarios, arrendatarios, copropiedades y terceros cuando se cierra su caso. Una queja no prueba una falla: revísala antes de concluir.</p>'
      . '<p class="!sp-m-0 !sp-mt-2 !sp-text-xs"><strong>' . $answered . '</strong> de <strong>' . $total . '</strong> respondieron' . ($total > 0 ? ' (' . (int) round($answered * 100 / $total) . ' %)' : '') . '.</p></div></div>';
    if ($listing['prueba']) {
      $html .= '<p class="!sp-m-0 !sp-p-3 !sp-rounded-lg !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-xs !sp-text-amber-900" role="note"><strong>En prueba.</strong> Solo se envía por los casos de una persona del equipo. Se activa en Configuración › Módulos › Encuestas de atención.</p>';
    }
    $html .= '<div class="' . UI::CARD . ' !sp-p-3 !sp-flex !sp-flex-wrap !sp-items-center !sp-gap-2">';
    foreach (self::PILLS as $key => $label) {
      $active = $scores === null && $f['estado'] === $key;
      $html .= '<button type="button" class="' . $pill($active) . '" aria-pressed="' . ($active ? 'true' : 'false') . '" data-survey-state="' . $key . '">' . $label . ' <span>' . (int) $counts[$key] . '</span></button>';
    }
    $html .= '<button type="button" class="' . $pill($scores !== null) . '" aria-pressed="' . ($scores !== null ? 'true' : 'false') . '" data-survey-scores><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">star</span>Calificación del equipo</button><span class="!sp-flex-1"></span>';
    if ($scores !== null) {
      $html .= self::select('ca_dias', 'Período', SurveyEngine::PERIODS, (string) $scores['dias']) . self::select('ca_panel', 'Panel', ['' => 'Los dos paneles'] + SurveyCatalog::PANELS, (string) $scores['panel']);
      return $html . '</div>' . self::scores($scores);
    }
    $html .= self::select('ca_empleado', 'Funcionario', ['' => 'Todo el equipo'] + $listing['employees'], (string) $f['empleado']) . '</div>';
    if ($listing['rows'] === []) {
      return $html . '<div class="' . UI::CARD . ' !sp-p-10 !sp-text-center"><span class="material-symbols-outlined !sp-text-[32px] !sp-text-service-muted" aria-hidden="true">reviews</span><p class="!sp-m-0 !sp-text-sm !sp-font-semibold">No hay encuestas aquí</p><p class="!sp-m-0 !sp-text-xs !sp-text-service-muted">Salen cuando la persona responde. Se envían al cerrar su caso.</p></div>';
    }
    foreach ($listing['rows'] as $row) $html .= self::row($row);
    return $html;
  }

  /** @param array<string,mixed> $row */
  private static function row(array $row): string
  {
    $done = $row['estado'] === SurveyEngine::ANSWERED;
    $tag = static fn(string $text, string $classes): string => '<span class="!sp-px-2 !sp-py-0.5 !sp-rounded-full !sp-text-[10px] !sp-font-semibold ' . $classes . '">' . self::e($text) . '</span>';
    $html = '<article class="' . UI::CARD . ' !sp-p-5 !sp-space-y-3" data-survey-row="' . (int) $row['id'] . '"><div class="!sp-flex !sp-flex-wrap !sp-items-start !sp-justify-between !sp-gap-3"><div>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-2"><strong class="!sp-text-sm">Caso #' . self::e($row['numero']) . '</strong>' . $tag(SurveyCatalog::AUDIENCES[$row['audiencia']] ?? '', '!sp-bg-service-lilac !sp-text-service-blue')
      . (in_array($row['momento'], ['entrega', 'recibo'], true) ? $tag($row['momento'] === 'entrega' ? 'Entrega' : 'Recibo', '!sp-bg-slate-100 !sp-text-service-navy') : '')
      . ($done ? '' : $tag($row['vencida'] ? 'Venció sin respuesta' : 'Esperando respuesta', '!sp-bg-amber-50 !sp-text-amber-900')) . '</div>'
      . '<p class="!sp-m-0 !sp-mt-1 !sp-text-xs !sp-text-service-muted">Atendió ' . self::e($row['funcionario'] ?: 'sin asignar') . (($row['interno']['texto'] ?? '') !== '' ? ' · ' . self::e($row['interno']['texto']) : '') . '</p></div>'
      . ($done && (string) $row['conclusion'] === '' ? '<button type="button" class="' . UI::PRIMARY . '" data-survey-review="' . (int) $row['id'] . '" data-survey-number="' . self::e($row['numero']) . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">rate_review</span>Revisar</button>' : '') . '</div>';
    if (!$done) return $html . '</article>';
    $html .= '<dl class="!sp-m-0 !sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-3">';
    foreach (SurveyEngine::questionsOf($row) as $key => [$question, $options]) {
      $value = (string) ($row['respuesta'][$key] ?? '');
      // Un «No» a una pregunta propia no siempre es malo.
      $bad = in_array($value, ['no', '1', '2'], true) && isset(SurveyCatalog::LABELS[$key]);
      $html .= '<div class="!sp-p-3 !sp-rounded-lg !sp-border !sp-border-solid ' . ($bad ? '!sp-bg-red-50 !sp-border-red-200' : '!sp-bg-white !sp-border-slate-200') . '"><dt class="!sp-text-[10px] !sp-font-semibold !sp-text-service-muted">' . self::e(SurveyCatalog::LABELS[$key] ?? $question) . '</dt><dd class="!sp-m-0 !sp-text-xs !sp-font-semibold">' . self::e($options[$value] ?? '—') . '</dd></div>';
    }
    $html .= '</dl>';
    if ((string) $row['comentario'] !== '') $html .= '<blockquote class="!sp-m-0 !sp-pl-3 !sp-border-0 !sp-border-l-4 !sp-border-solid !sp-border-service-yellow !sp-text-xs">' . nl2br(self::e($row['comentario'])) . '</blockquote>';
    if ((string) $row['conclusion'] !== '') $html .= '<p class="!sp-m-0 !sp-text-xs"><strong>' . self::e(SurveyCatalog::FINDINGS[$row['conclusion']] ?? '') . ':</strong> ' . self::e($row['conclusion_nota']) . '</p>';
    return $html . '</article>';
  }

  /** @param array<string,mixed> $scores */
  private static function scores(array $scores): string
  {
    $note = static fn(?float $value): string => $value === null ? '—' : number_format($value, 1, ',', '');
    $percent = static fn(?int $value): string => $value === null ? '—' : $value . ' %';
    $all = $scores['general'];
    $html = '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-3">';
    foreach ([['Atención general', $note($all['nota']) . ($all['nota'] === null ? '' : ' de 5')], ['Respondieron', $all['respondidas'] . ' de ' . $all['enviadas'] . ' (' . $all['participacion'] . ' %)'], ['Dicen que respondimos a tiempo', $percent($all['a_tiempo'])]] as [$label, $value]) {
      $html .= '<div class="' . UI::CARD . ' !sp-p-4"><span class="!sp-block !sp-text-[11px] !sp-text-service-muted">' . self::e($label) . '</span><strong class="!sp-text-lg">' . self::e($value) . '</strong></div>';
    }
    $html .= '</div>';
    if ($scores['funcionarios'] === []) return $html;
    foreach ([['Por funcionario', 'Funcionario', $scores['funcionarios']], ['Por tipo de persona', 'Quién responde', $scores['audiencias']]] as [$title, $first, $rows]) {
      $html .= '<div class="' . UI::CARD . '"><h3 class="!sp-m-0 !sp-p-4 !sp-text-sm !sp-font-bold">' . $title . '</h3><div class="!sp-overflow-x-auto"><table class="!sp-w-full !sp-border-collapse"><thead class="!sp-bg-slate-50"><tr>'
        . implode('', array_map(static fn(string $head): string => '<th class="' . self::TH . '">' . $head . '</th>', [$first, 'Respuestas', 'Atención (1 a 5)', 'A tiempo', 'Se resolvió'])) . '</tr></thead><tbody>';
      foreach ($rows as $row) {
        $html .= '<tr class="' . self::ROW . '" data-survey-score><td class="' . self::TD . '"><strong>' . self::e($row['nombre']) . '</strong>' . (isset($row['id']) ? '<span class="!sp-block !sp-text-[10px] !sp-text-service-muted">' . self::e(implode(' y ', $row['paneles'])) . '</span>' : '') . '</td><td class="' . self::TD . '">' . (int) $row['respondidas'] . ' de ' . (int) $row['enviadas'] . '</td>'
          . ($row['nota'] === null ? '<td class="' . self::TD . ' !sp-text-service-muted" colspan="3">Aún sin nota: necesita ' . (int) $scores['minimo'] . ' respuestas</td>'
            : '<td class="' . self::TD . ' !sp-font-bold">' . $note($row['nota']) . '</td><td class="' . self::TD . '">' . $percent($row['a_tiempo']) . '</td><td class="' . self::TD . '">' . $percent($row['resuelto']) . '</td>') . '</tr>';
      }
      $html .= '</tbody></table></div></div>';
    }
    return $html . '<p class="!sp-m-0 !sp-text-[11px] !sp-text-service-muted">Con las respuestas de los dos paneles. No responder no baja la nota.</p>';
  }

  /** @param array<string,mixed> $view SurveySettings::view */
  public static function settingsForm(array $view): string
  {
    $help = ['apagada' => 'No se le envía a nadie.', 'prueba' => 'Para ensayar: solo se pregunta por los casos del funcionario que elijas abajo. Por los demás no se envía nada.', 'activa' => 'Se pregunta por los casos de todo el equipo, desde que guardes.'];
    $modes = '';
    foreach ($view['modos'] as $mode => $label) {
      $modes .= '<label class="!sp-flex !sp-items-start !sp-gap-2 !sp-p-3 !sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-cursor-pointer"><input type="radio" name="modo" value="' . self::e($mode) . '"' . ($view['modo'] === $mode ? ' checked' : '') . '><span><strong class="!sp-block !sp-text-xs">' . self::e($label) . '</strong><span class="!sp-text-[11px] !sp-text-service-muted">' . self::e($help[$mode] ?? '') . '</span></span></label>';
    }
    $people = '<option value="">Selecciona</option>';
    foreach ($view['funcionarios'] as $person) {
      $people .= '<option value="' . self::e($person['id']) . '"' . ($person['id'] === $view['prueba'] ? ' selected' : '') . '>' . self::e($person['nombre'] ?: 'Funcionario ' . $person['id']) . '</option>';
    }
    $moments = '';
    foreach ($view['momentos'] as $moment) {
      $inputs = '';
      for ($i = 0; $i < $view['max_preguntas']; $i++) {
        $inputs .= '<input type="text" class="' . UI::INPUT . '" maxlength="140" data-survey-question aria-label="Pregunta propia ' . ($i + 1) . '" placeholder="Pregunta propia de Sí o No (opcional)" value="' . self::e($moment['preguntas'][$i] ?? '') . '">';
      }
      $moments .= '<div class="!sp-p-4 !sp-space-y-3 !sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200" data-survey-moment="' . self::e($moment['clave']) . '"><label class="!sp-flex !sp-items-start !sp-gap-2 !sp-cursor-pointer"><input type="checkbox" data-survey-active' . ($moment['activo'] ? ' checked' : '') . '><span><strong class="!sp-block !sp-text-xs">' . self::e($moment['nombre']) . '</strong><span class="!sp-text-[11px] !sp-text-service-muted">' . self::e($moment['ayuda']) . '</span></span></label>' . $inputs . '</div>';
    }
    return '<form class="!sp-flex !sp-flex-col !sp-min-h-0 !sp-font-sans !sp-text-service-navy" data-survey-settings-form autocomplete="off" novalidate><div class="!sp-flex-1 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6 !sp-space-y-5">'
      . '<p class="!sp-m-0 !sp-text-[11px] !sp-text-service-muted !sp-leading-relaxed">A quien pidió el caso se le pregunta, por correo y WhatsApp, cómo fue su atención. Las respuestas se ven en Métricas › Encuestas de atención; quien atendió no las ve. El panel comercial tiene su propia activación.</p>'
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-3">' . $modes . '</div>'
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-4"><label class="!sp-block" data-survey-trial><span class="' . UI::LABEL . '">¿Con qué funcionario se ensaya?</span><select class="' . UI::INPUT . '" name="prueba">' . $people . '</select></label>'
      . '<label class="!sp-block"><span class="' . UI::LABEL . '">Respuestas para mostrar la nota de una persona</span><input type="number" min="1" max="200" class="' . UI::INPUT . '" name="minimo" value="' . (int) $view['minimo'] . '"></label></div>'
      . '<h4 class="!sp-m-0 !sp-text-xs !sp-font-bold">Cuándo se pregunta</h4>' . $moments . '</div>'
      . '<footer class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-px-4 sm:!sp-px-6 !sp-py-3 !sp-bg-white !sp-border-0 !sp-border-t !sp-border-solid !sp-border-slate-200"><span class="!sp-text-[11px] !sp-text-service-muted" role="status" data-survey-settings-status></span>'
      . '<button type="submit" class="' . UI::PRIMARY . '"><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">save</span>Guardar</button></footer></form>';
  }

  /** @param array<int|string,string> $options */
  private static function select(string $name, string $label, array $options, string $selected): string
  {
    $html = '<select class="!sp-h-9 !sp-w-auto !sp-max-w-full !sp-px-3 !sp-border !sp-border-solid !sp-border-slate-300 !sp-rounded-lg !sp-bg-white !sp-text-service-navy !sp-text-xs !sp-font-sans" data-survey-filter name="' . $name . '" aria-label="' . $label . '">';
    foreach ($options as $value => $text) $html .= '<option value="' . self::e($value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . self::e($text) . '</option>';
    return $html . '</select>';
  }

  private static function e(mixed $value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
}
