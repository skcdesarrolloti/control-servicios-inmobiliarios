<?php

declare(strict_types=1);

namespace SCM\Modules\Tools;

use SCM\Modules\OwnerCredits\OwnerCreditSimulator;
use SCM\Modules\Pending\PublicServicesUi as UI;

/** Herramientas del encabezado: Generar PSE y Calculadora de mora (public/assets/js/admin-tools.js). */
final class ToolsView
{
  private const HEADER_ICON = '!sp-inline-flex !sp-items-center !sp-justify-center !sp-p-2.5 !sp-bg-amber-50 !sp-rounded-xl !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-service-navy';
  private const SECTION_TITLE = '!sp-m-0 !sp-flex !sp-gap-2 !sp-items-center !sp-text-[10px] !sp-font-semibold !sp-uppercase !sp-tracking-wide !sp-text-service-navy';
  private const SECTION_HEAD = '!sp-flex !sp-flex-wrap !sp-justify-between !sp-items-center !sp-gap-2 !sp-pb-3 !sp-mb-4 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100';
  private const READONLY = '!sp-block !sp-box-border !sp-w-full !sp-h-10 !sp-px-3 !sp-border !sp-border-solid !sp-border-slate-200 !sp-rounded-lg !sp-bg-slate-100 !sp-text-service-navy !sp-text-xs !sp-font-semibold !sp-font-sans';

  /** @param array<string,string> $values valores sugeridos (PsePaymentFile::suggested) */
  public function pse(array $values = []): string
  {
    $value = static fn(string $key, string $fallback = ''): string => self::e((string) ($values[$key] ?? $fallback));
    $periods = [
      1 => ['title' => 'Primer periodo del mes', 'payments' => ['Primer pago del mes', 'Segundo pago del mes'], 'pct' => ['0', '1']],
      2 => ['title' => 'Segundo periodo del mes', 'payments' => ['Tercer pago del mes', 'Cuarto pago del mes'], 'pct' => ['2', '3']],
    ];
    $cards = '';
    foreach ($periods as $number => $period) {
      $rows = '';
      foreach ($period['payments'] as $index => $label) {
        $slot = $index + 1;
        $rows .= '<div class="!sp-grid !sp-grid-cols-[minmax(0,1fr)_96px] !sp-gap-3">'
          . $this->field($label, '<input class="' . UI::INPUT . '" type="date" name="p' . $number . '_pay' . $slot . '" value="' . $value('p' . $number . '_pay' . $slot) . '" required>')
          . $this->field('% recargo', '<input class="' . UI::INPUT . ' !sp-text-right" type="text" inputmode="decimal" name="p' . $number . '_pct' . $slot . '" value="' . $value('p' . $number . '_pct' . $slot, $period['pct'][$index]) . '" required>')
          . '</div>';
      }
      $rows .= $this->field('Fecha de publicación', '<input class="' . UI::INPUT . '" type="date" name="p' . $number . '_published" value="' . $value('p' . $number . '_published') . '" required>');
      $cards .= '<fieldset class="!sp-m-0 !sp-min-w-0 !sp-p-4 !sp-rounded-xl !sp-border !sp-border-solid !sp-border-slate-200 !sp-bg-slate-50/60 !sp-space-y-3">'
        . '<legend class="!sp-px-1 !sp-text-xs !sp-font-bold !sp-text-service-navy"><span class="!sp-inline-flex !sp-items-center !sp-justify-center !sp-w-5 !sp-h-5 !sp-mr-1 !sp-rounded-full !sp-bg-service-navy !sp-text-service-yellow !sp-text-[10px]">' . $number . '</span>' . $period['title'] . '</legend>'
        . $rows . '<p class="!sp-m-0 !sp-text-[10px] !sp-text-service-muted">Archivo: <strong>&lt;fecha de publicación&gt;_' . $number . 'Periodo.txt</strong></p></fieldset>';
    }

    return '<section class="!sp-font-sans !sp-text-service-navy !sp-bg-service-background !sp-p-3 sm:!sp-p-5 !sp-space-y-5" data-scm-tool="pse" data-scm-loaded="0">'
      . $this->header('payments', 'Generar PSE', 'Archivos planos de recaudo PSE · Primer y segundo periodo del mes · Convenio 48686')
      . '<div class="!sp-grid !sp-grid-cols-1 xl:!sp-grid-cols-12 !sp-gap-5 !sp-items-start">'
      . '<form class="' . UI::CARD . ' !sp-p-5 xl:!sp-col-span-7 !sp-space-y-5" data-pse-form autocomplete="off" novalidate>'
      . '<div class="' . self::SECTION_HEAD . ' !sp-mb-0"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">event</span>Fechas y recargos</h3><span class="!sp-text-[10px] !sp-text-service-muted">Sugeridas con los días y % de la última generación, llevados al mes actual</span></div>'
      . '<div class="!sp-grid !sp-grid-cols-1 md:!sp-grid-cols-2 !sp-gap-4">' . $cards . '</div>'
      . '<div class="!sp-space-y-2">' . $this->field('Excel de facturación (.xls o .xlsx)', '<input class="' . UI::INPUT . ' !sp-h-auto !sp-py-2 file:!sp-mr-3 file:!sp-px-3 file:!sp-py-1.5 file:!sp-rounded-md file:!sp-border-0 file:!sp-bg-service-navy file:!sp-text-white file:!sp-text-[11px] file:!sp-font-semibold" type="file" name="archivo" accept=".xls,.xlsx" required>')
      . '<p class="!sp-m-0 !sp-text-[10px] !sp-text-service-muted !sp-leading-relaxed">Primera hoja, encabezados en la fila 1. Columnas: <strong>A</strong> Anulada (solo se toman las facturas en "False"), <strong>B</strong> No. factura, <strong>E</strong> Valor, <strong>F</strong> IVA, <strong>G</strong> Retención, <strong>H</strong> ReteIVA, <strong>I</strong> ReteICA y <strong>J</strong> Admin PH.</p></div>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-3"><button class="' . UI::PRIMARY . '" type="submit" data-pse-submit><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">upload_file</span>Generar archivos</button>'
      . '<span class="!sp-text-[11px] !sp-text-service-muted" role="status" data-pse-status></span></div>'
      . '<div data-pse-result></div>'
      . '</form>'
      . '<section class="' . UI::CARD . ' !sp-p-5 xl:!sp-col-span-5">'
      . '<div class="' . self::SECTION_HEAD . '"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">inventory_2</span>Archivador</h3>'
      . '<button type="button" class="' . UI::SECONDARY . ' !sp-text-[11px]" data-pse-archive-refresh>' . UI::icon('refresh', '!sp-w-3.5 !sp-h-3.5') . 'Actualizar</button></div>'
      . '<input class="' . UI::INPUT . ' !sp-mb-3" type="search" placeholder="Buscar por fecha, p. ej. 202510" aria-label="Buscar en el archivador" data-pse-archive-filter>'
      . '<div data-pse-archive><p class="!sp-m-0 !sp-p-6 !sp-text-center !sp-text-xs !sp-text-service-muted">Cargando archivos…</p></div>'
      . '</section></div></section>';
  }

  /** @param list<array{name:string,size:int,modified:int,records:int}> $files */
  public function pseArchive(array $files): string
  {
    if ($files === []) {
      return '<p class="!sp-m-0 !sp-p-6 !sp-text-center !sp-text-xs !sp-text-service-muted">Aún no hay archivos generados desde el panel.</p>';
    }
    $html = '<ul class="!sp-m-0 !sp-p-0 !sp-list-none !sp-divide-y !sp-divide-slate-100 !sp-max-h-[520px] !sp-overflow-y-auto">';
    foreach ($files as $file) {
      $html .= '<li class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-3 !sp-py-2.5" data-pse-archive-item="' . self::e($file['name']) . '">'
        . '<div class="!sp-min-w-0"><strong class="!sp-block !sp-truncate !sp-text-xs">' . self::e($file['name']) . '</strong>'
        . '<span class="!sp-block !sp-text-[10px] !sp-text-service-muted">' . self::e(date(($file['origin'] ?? '') === 'historico' ? 'd/m/Y' : 'd/m/Y H:i', $file['modified'])) . ' · ' . (int) $file['records'] . ' factura(s) · ' . self::e(number_format($file['size'] / 1024, 1, ',', '.')) . ' KB</span>'
        . '<span class="!sp-block !sp-text-[10px] !sp-text-service-muted">' . self::e(self::archiveOrigin($file)) . '</span></div>'
        . '<button type="button" class="' . UI::SECONDARY . ' !sp-text-[11px] !sp-shrink-0" data-pse-download="' . self::e($file['name']) . '">' . UI::icon('download', '!sp-w-3.5 !sp-h-3.5') . 'Descargar</button></li>';
    }
    return $html . '</ul>';
  }

  /** @param array{actor_name?:string,origin?:string,versions?:int} $file */
  private static function archiveOrigin(array $file): string
  {
    $origin = (string) ($file['origin'] ?? '');
    if ($origin === 'historico') return 'Archivo histórico (cargarpse)';
    $actor = trim((string) ($file['actor_name'] ?? ''));
    $versions = (int) ($file['versions'] ?? 0);
    $text = $actor !== '' ? 'Generado por ' . $actor : 'Generado desde el panel';
    return $versions > 1 ? $text . ' · ' . $versions . ' versiones' : $text;
  }

  /** @param array{records:int,annulled:int,without_value:int,files:list<array{name:string,period:int,published:string,total_first:int,total_second:int}>} $result */
  public function pseResult(array $result): string
  {
    $money = static fn(int $value): string => '$ ' . number_format($value, 0, ',', '.');
    $files = '';
    foreach ($result['files'] as $file) {
      $files .= '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-p-3 !sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-emerald-200">'
        . '<div class="!sp-min-w-0"><strong class="!sp-block !sp-text-xs">' . self::e($file['name']) . '</strong>'
        . '<span class="!sp-text-[10px] !sp-text-service-muted">Periodo ' . (int) $file['period'] . ' · 1.er pago ' . self::e($money($file['total_first'])) . ' · 2.º pago ' . self::e($money($file['total_second'])) . '</span></div>'
        . '<button type="button" class="' . UI::NAVY . '" data-pse-download="' . self::e($file['name']) . '">' . UI::icon('download', '!sp-w-3.5 !sp-h-3.5 !sp-text-service-yellow') . 'Descargar</button></div>';
    }
    $skipped = [];
    if ($result['annulled'] > 0) $skipped[] = $result['annulled'] . ' anulada(s)';
    if ($result['without_value'] > 0) $skipped[] = $result['without_value'] . ' sin valor a pagar';
    return '<div class="!sp-p-4 !sp-rounded-xl !sp-bg-emerald-50 !sp-border !sp-border-solid !sp-border-emerald-200 !sp-space-y-3">'
      . '<p class="!sp-m-0 !sp-flex !sp-items-center !sp-gap-2 !sp-text-xs !sp-font-semibold !sp-text-emerald-800"><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">check_circle</span>'
      . (int) $result['records'] . ' factura(s) incluidas en cada archivo' . ($skipped !== [] ? ' · Omitidas: ' . self::e(implode(', ', $skipped)) : '') . '</p>'
      . '<div class="!sp-grid !sp-grid-cols-1 !sp-gap-2">' . $files . '</div></div>';
  }

  public function mora(): string
  {
    $input = UI::INPUT;
    $button = static fn(string $class, string $data, string $icon, string $label): string => '<button type="button" class="' . $class . '" data-mora-action="' . $data . '"><span class="material-symbols-outlined !sp-text-[17px]" aria-hidden="true">' . $icon . '</span>' . $label . '</button>';
    $breakdownRow = static fn(string $label, string $key, bool $strong = false): string => '<tr class="!sp-border-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0' . ($strong ? ' !sp-font-bold' : '') . '"><th class="!sp-py-2 !sp-pr-3 !sp-text-left !sp-text-[11px] ' . ($strong ? '!sp-font-bold' : '!sp-font-medium') . ' !sp-text-service-navy">' . $label . '</th><td class="!sp-py-2 !sp-text-right !sp-text-xs !sp-font-semibold !sp-whitespace-nowrap" data-mora="' . $key . '">$0</td></tr>';
    $note = static fn(string $title, string $body): string => '<div class="!sp-p-4 !sp-rounded-xl !sp-bg-slate-50 !sp-border !sp-border-solid !sp-border-slate-200 !sp-h-full"><h4 class="!sp-m-0 !sp-mb-2 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-navy">' . $title . '</h4>' . $body . '</div>';
    $pre = static fn(string $key, string $text): string => '<pre class="!sp-m-0 !sp-whitespace-pre-wrap !sp-break-words !sp-font-sans !sp-text-[11px] !sp-leading-relaxed !sp-text-service-navy !sp-bg-transparent !sp-border-0 !sp-p-0" data-mora="' . $key . '">' . $text . '</pre>';
    $kpi = static fn(string $label, string $key, bool $accent = false): string => '<div class="' . ($accent ? '!sp-bg-service-navy !sp-border-service-navy' : '!sp-bg-white !sp-border-slate-200') . ' !sp-rounded-xl !sp-border !sp-border-solid !sp-p-4"><p class="!sp-m-0 !sp-text-[10px] !sp-font-bold !sp-uppercase !sp-tracking-wide ' . ($accent ? '!sp-text-service-yellow' : '!sp-text-service-muted') . '">' . $label . '</p><p class="!sp-m-0 !sp-mt-1 !sp-text-lg !sp-font-extrabold ' . ($accent ? '!sp-text-white' : '!sp-text-service-navy') . '" data-mora="' . $key . '">$0</p></div>';
    $heads = '';
    foreach (['#' => '', 'Concepto' => '', 'Tipo' => '', 'Valor canon' => 'r', 'Valor pagado' => 'r', 'Vencimiento' => '', 'Pago' => '', '% penal' => 'r', 'Días' => 'r', 'Meses' => 'r', 'Interés mora' => 'r', 'Cláusula penal' => 'r', 'Mayor' => 'r', 'Método' => '', '' => ''] as $label => $align) {
      $heads .= '<th class="!sp-px-2 !sp-py-3 !sp-text-[9px] !sp-uppercase !sp-tracking-wide !sp-font-bold !sp-text-service-muted !sp-whitespace-nowrap ' . ($align === 'r' ? '!sp-text-right' : '!sp-text-left') . '">' . $label . '</th>';
    }

    return '<section class="!sp-font-sans !sp-text-service-navy !sp-bg-service-background !sp-p-3 sm:!sp-p-5 !sp-space-y-5" data-scm-tool="mora" data-scm-loaded="0">'
      . $this->header('gavel', 'Calculadora de mora', 'Calcula intereses por canon, los compara con la cláusula penal y cobra automáticamente el mayor valor', '<span class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-px-3 !sp-py-1.5 !sp-rounded-full !sp-bg-emerald-50 !sp-border !sp-border-solid !sp-border-emerald-200 !sp-text-emerald-800 !sp-text-[11px] !sp-font-semibold"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">verified_user</span>Fuente oficial: Superfinanciera</span>')
      . '<div class="!sp-grid !sp-grid-cols-1 xl:!sp-grid-cols-12 !sp-gap-5 !sp-items-start">'
      . '<div class="xl:!sp-col-span-4 !sp-space-y-5">'
      . '<section class="' . UI::CARD . ' !sp-p-5"><div class="' . self::SECTION_HEAD . '"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">tune</span>Parámetros</h3></div>'
      . '<div class="!sp-grid !sp-grid-cols-2 !sp-gap-4">'
      . '<div class="!sp-col-span-2">' . $this->field('Tasa efectiva anual consumo y ordinario (%)', '<input class="' . $input . '" data-mora="annualRate" type="text" inputmode="decimal" autocomplete="off" placeholder="19,06">') . '</div>'
      . '<div class="!sp-col-span-2">' . $this->field('Cláusula penal global por cuota (%)', '<input class="' . $input . '" data-mora="globalPenaltyPct" type="text" inputmode="decimal" autocomplete="off" value="4">') . '</div>'
      . '<div class="!sp-col-span-2"><span class="' . UI::LABEL . '">Fecha de pago global (opcional)</span><div class="!sp-flex !sp-gap-2"><input class="' . $input . '" data-mora="globalPaymentDate" type="date" aria-label="Fecha de pago global">' . $button(UI::SECONDARY . ' !sp-shrink-0', 'applyGlobalDate', 'event_available', 'Aplicar') . '</div></div>'
      . '<div class="!sp-col-span-2">' . $this->field('Nombre del cliente', '<input class="' . $input . '" data-mora="clientName" type="text" placeholder="Nombre completo">') . '</div>'
      . '<div class="!sp-col-span-2">' . $this->field('Cédula', '<input class="' . $input . '" data-mora="clientDocument" type="text" placeholder="Número de cédula">') . '</div>'
      . '<div class="!sp-col-span-2">' . $this->field('Descripción', '<textarea class="' . $input . ' !sp-h-auto !sp-py-2" data-mora="clientDescription" rows="2" placeholder="Detalle del caso para el cliente"></textarea>') . '</div>'
      . $this->field('Mora anual (%)', '<input class="' . self::READONLY . '" data-mora="moraAnnualRate" type="text" readonly>')
      . $this->field('Mora mensual (%)', '<input class="' . self::READONLY . '" data-mora="moraMonthlyRate" type="text" readonly>')
      . '<div class="!sp-col-span-2">' . $button(UI::NAVY . ' !sp-w-full !sp-py-2.5 !sp-text-xs', 'syncSuperfin', 'sync', 'Actualizar resolución SFC') . '</div>'
      . '</div></section>'
      . '<section class="' . UI::CARD . ' !sp-p-5"><div class="' . self::SECTION_HEAD . '"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">account_balance</span>Resolución vigente</h3></div>'
      . '<dl class="!sp-m-0 !sp-space-y-2 !sp-text-xs">'
      . '<div class="!sp-flex !sp-justify-between !sp-gap-3"><dt class="!sp-text-service-muted">Resolución</dt><dd class="!sp-m-0 !sp-font-semibold !sp-text-right" data-mora="resolutionLabel">Sin cargar</dd></div>'
      . '<div class="!sp-flex !sp-justify-between !sp-gap-3"><dt class="!sp-text-service-muted">Vigencia</dt><dd class="!sp-m-0 !sp-font-semibold !sp-text-right" data-mora="vigenciaText">Sin cargar</dd></div>'
      . '<div class="!sp-flex !sp-justify-between !sp-gap-3"><dt class="!sp-text-service-muted">Última actualización</dt><dd class="!sp-m-0 !sp-font-semibold !sp-text-right" data-mora="updatedAtText">Sin cargar</dd></div></dl>'
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 xl:!sp-grid-cols-1 !sp-gap-2 !sp-mt-4">'
      . '<a class="' . UI::SECONDARY . ' !sp-no-underline aria-disabled:!sp-opacity-50 aria-disabled:!sp-pointer-events-none" data-mora="resolutionLink" href="#" target="_blank" rel="noopener" aria-disabled="true">Ver acto de resolución</a>'
      . '<a class="' . UI::SECONDARY . ' !sp-no-underline aria-disabled:!sp-opacity-50 aria-disabled:!sp-pointer-events-none" data-mora="bulletinLink" href="#" target="_blank" rel="noopener" aria-disabled="true">Ver comunicado mensual</a></div>'
      . '<div class="!sp-flex !sp-items-start !sp-gap-2 !sp-mt-4 !sp-p-3 !sp-rounded-lg !sp-border !sp-border-solid !sp-text-[11px] !sp-font-medium" data-mora="statusBox" role="status"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true" data-mora="statusIcon">info</span><span data-mora="statusText">Cargando tasa oficial…</span></div>'
      . '</section></div>'
      . '<div class="xl:!sp-col-span-8 !sp-space-y-5 !sp-min-w-0">'
      . '<section class="' . UI::CARD . ' !sp-p-5"><div class="' . self::SECTION_HEAD . '"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">receipt_long</span>Cánones</h3>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-gap-2"><input class="!sp-hidden" type="file" accept=".xlsx,.xls" data-mora="excelInput">'
      . $button(UI::SECONDARY, 'importExcel', 'table_view', 'Importar Excel')
      . $button(UI::SECONDARY, 'addRow', 'add', 'Agregar ítem')
      . $button(UI::PRIMARY, 'calculate', 'calculate', 'Calcular cobro')
      . $button(UI::NAVY . ' !sp-text-xs', 'pdfClient', 'picture_as_pdf', 'PDF cliente')
      . $button(UI::SECONDARY, 'pdfAdmin', 'picture_as_pdf', 'PDF admin')
      . '</div></div>'
      . '<div class="!sp-overflow-x-auto !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200"><table class="!sp-w-full !sp-min-w-[1180px] !sp-border-collapse !sp-text-[11px]"><thead class="!sp-bg-slate-50"><tr>' . $heads . '</tr></thead><tbody data-mora="installmentsBody"></tbody></table></div>'
      . '</section>'
      . '<section class="' . UI::CARD . ' !sp-p-5 !sp-space-y-4"><div class="' . self::SECTION_HEAD . ' !sp-mb-0"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">summarize</span>Resumen</h3></div>'
      . '<div class="!sp-grid !sp-grid-cols-2 md:!sp-grid-cols-4 !sp-gap-3">' . $kpi('Capital', 'kpiCapital') . $kpi('Interés mora', 'kpiInterest') . $kpi('Cláusula penal', 'kpiPenalty') . $kpi('Total recomendado', 'kpiRecommended', true) . '</div>'
      . '<div class="!sp-grid !sp-grid-cols-1 lg:!sp-grid-cols-2 !sp-gap-4">'
      . $note('Resumen visual valor a pagar', '<table class="!sp-w-full !sp-border-collapse"><tbody>' . $breakdownRow('Valor canon', 'payBreakdownCanon') . $breakdownRow('Servicios públicos', 'payBreakdownServices') . $breakdownRow('Intereses de mora', 'payBreakdownInterest') . $breakdownRow('Recargo aplicado (informativo)', 'payBreakdownRecargo') . $breakdownRow('Total discriminado (canon + servicios + intereses)', 'payBreakdownTotal', true) . $breakdownRow('Total pagado', 'payBreakdownPaid') . $breakdownRow('Saldo pendiente', 'payBreakdownSaldo') . '</tbody></table>')
      . $note('Discriminación de pago', '<table class="!sp-w-full !sp-border-collapse"><tbody>' . $breakdownRow('Pago total', 'applyPayTotal') . $breakdownRow('Pago total de servicio público', 'applyPayServicesTotal') . $breakdownRow('Pago total de intereses', 'applyPayInterestTotal') . $breakdownRow('Pago total del canon', 'applyPayCanonTotal') . $breakdownRow('Saldo pendiente', 'applyPayPending', true) . '</tbody></table>')
      . $note('Descripción cuenta de cobro', $pre('chargeDescriptionText', 'Calcula para generar la descripción automática.'))
      . $note('Registro contable sugerido', $pre('accountingEntryText', 'Calcula para generar el registro contable.'))
      . '<div class="lg:!sp-col-span-2">' . $note('Discriminación detallada por canon', $pre('paymentDetailText', 'Calcula para discriminar el valor por cada detalle.')) . '</div>'
      . '</div></section>'
      . '</div></div></section>';
  }

  /** Calculadora de mercado; los filtros se llenan con los valores reales de la tabla (scm_tools_market_options). */
  public function market(bool $admin): string
  {
    $select = static fn(string $name, string $first = 'Todos', string $options = ''): string => '<select class="' . UI::INPUT . '" name="' . $name . '" data-market-field="' . $name . '"><option value="">' . $first . '</option>' . $options . '</select>';
    $rooms = '';
    for ($i = 1; $i <= 30; $i++) $rooms .= '<option value="' . $i . '">' . $i . '</option>';
    $yesNo = '<option value="Si">Sí</option><option value="No">No</option>';
    $badge = $admin
      ? '<span class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-px-3 !sp-py-1.5 !sp-rounded-full !sp-bg-service-navy !sp-text-service-yellow !sp-text-[11px] !sp-font-semibold"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">lock_open</span>Vista completa de estadística</span>'
      : '';

    return '<section class="!sp-font-sans !sp-text-service-navy !sp-bg-service-background !sp-p-3 sm:!sp-p-5 !sp-space-y-5" data-scm-tool="market" data-scm-loaded="0">'
      . $this->header('query_stats', 'Calculadora de mercado', 'Precio por m² de venta y de arriendo según los inmuebles registrados · Análisis estadístico inmobiliario', $badge)
      . '<form class="' . UI::CARD . ' !sp-p-5" data-market-form autocomplete="off">'
      . '<div class="' . self::SECTION_HEAD . '"><h3 class="' . self::SECTION_TITLE . '">' . UI::icon('filter') . 'Filtros</h3><span class="!sp-text-[10px] !sp-text-service-muted" data-market-options-status>Cargando opciones…</span></div>'
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-4 !sp-gap-4">'
      . '<div>' . $this->field('Ruta', $select('ruta', 'Todas las rutas')) . '<p class="!sp-hidden !sp-m-0 !sp-mt-2 !sp-max-h-20 !sp-overflow-y-auto !sp-p-2 !sp-rounded-md !sp-bg-amber-50 !sp-border-0 !sp-border-l-4 !sp-border-solid !sp-border-service-yellow !sp-text-[10px] !sp-leading-relaxed !sp-text-service-navy" data-market-route-info></p></div>'
      . $this->field('Barrio', $select('barrio'))
      . $this->field('Estrato', $select('estrato'))
      . $this->field('Tipo de inmueble', $select('tipo_inmueble'))
      . $this->field('Categoría', $select('categoria', 'Venta y arriendo', '<option value="Venta">Venta</option><option value="Arriendo">Arriendo</option>'))
      . $this->field('Destinación', $select('destinacion'))
      . $this->field('Habitaciones', $select('habitaciones', 'Todas', $rooms))
      . $this->field('Edad máxima (años)', '<input class="' . UI::INPUT . '" type="text" inputmode="numeric" name="edad" placeholder="Ej: 5 (hasta 5 años)">')
      . '<div class="sm:!sp-col-span-2 !sp-grid !sp-grid-cols-3 !sp-gap-3">'
      . $this->field('Parqueadero', $select('parqueadero', '—', $yesNo))
      . $this->field('Depósito', $select('deposito', '—', $yesNo))
      . $this->field('Vigilancia', $select('vigilancia', '—', $yesNo))
      . '</div>'
      . '<fieldset class="sm:!sp-col-span-2 !sp-m-0 !sp-min-w-0 !sp-p-0 !sp-border-0"><legend class="' . UI::LABEL . '">Estado del inmueble</legend><div class="!sp-flex !sp-flex-wrap !sp-gap-x-4 !sp-gap-y-2" data-market-states></div></fieldset>'
      . '</div>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-3 !sp-mt-5"><button class="' . UI::PRIMARY . '" type="submit" data-market-submit><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">query_stats</span>Generar estadística</button>'
      . '<button class="!sp-bg-transparent !sp-border-0 !sp-text-service-muted !sp-text-xs !sp-cursor-pointer" type="reset" data-market-clear>Limpiar filtros</button>'
      . '<span class="!sp-text-[11px] !sp-text-service-muted" role="status" data-market-status></span></div>'
      . '</form>'
      . '<div class="!sp-space-y-5" data-market-results></div>'
      . '<div data-market-table></div>'
      . '</section>';
  }

  /** Grados de dificultad: recargo y criterio de la guía del plugin. */
  private const CLEANING_LEVELS = [
    0 => ['Muy bajo', 'Limpieza de mantenimiento, superficies lisas.'],
    1 => ['Bajo', 'Polvo y uso normal, poca acumulación.'],
    2 => ['Medio', 'Suciedad moderada, niños, grasa de cocina.'],
    3 => ['Medio alto', 'Acumulación visible en cocina y baños.'],
    4 => ['Alto', 'Suciedad fuerte o post-obra · requiere visita técnica.'],
    5 => ['Muy alto', 'Abandono prolongado; insumos ×1,5 · requiere visita técnica.'],
    6 => ['Extremo', 'Riesgo biológico; insumos ×1,5 · requiere visita y acta.'],
  ];

  /** @param array<string,mixed> $config CleaningSettings::read */
  public function cleaning(bool $internal, array $config): string
  {
    $percent = static fn(float $value): string => rtrim(rtrim(number_format($value * 100, 2, ',', '.'), '0'), ',') . ' %';
    $jornadas = '';
    foreach (CleaningCalculator::JORNADAS as $name => $rate) $jornadas .= '<option value="' . self::e($name) . '">' . self::e($name) . ($rate > 0 ? ' (+' . $percent($rate) . ')' : '') . '</option>';
    $distances = '';
    foreach ($config['transporte'] as $row) $distances .= '<option value="' . self::e((string) $row['rango']) . '">' . self::e((string) $row['rango']) . ' km</option>';
    $levels = '';
    $guide = '';
    foreach (self::CLEANING_LEVELS as $level => [$name, $detail]) {
      $levels .= '<option value="' . $level . '"' . ($level === 2 ? ' selected' : '') . '>' . $level . ' · ' . $name . ' (+' . $percent(CleaningCalculator::DIFICULTAD[$level]) . ')</option>';
      $guide .= '<tr><td class="!sp-py-1.5 !sp-pr-3 !sp-font-bold !sp-whitespace-nowrap">' . $level . ' · ' . $name . '</td><td class="!sp-py-1.5 !sp-pr-3 !sp-whitespace-nowrap">+' . $percent(CleaningCalculator::DIFICULTAD[$level]) . '</td><td class="!sp-py-1.5">' . self::e($detail) . '</td></tr>';
    }
    $workers = '';
    foreach (CleaningCalculator::WORKERS as $key => $label) $workers .= '<option value="' . $key . '">' . self::e($label) . '</option>';
    $pdf = static fn(string $mode, string $icon, string $label, string $class): string => '<button type="button" class="' . $class . '" data-cleaning-pdf="' . $mode . '" disabled><span class="material-symbols-outlined !sp-text-[17px]" aria-hidden="true">' . $icon . '</span>' . $label . '</button>';
    $badge = $internal
      ? '<span class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-px-3 !sp-py-1.5 !sp-rounded-full !sp-bg-service-navy !sp-text-service-yellow !sp-text-[11px] !sp-font-semibold"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">lock_open</span>Vista interna: costos y utilidades</span>'
      : '';

    return '<section class="!sp-font-sans !sp-text-service-navy !sp-bg-service-background !sp-p-3 sm:!sp-p-5 !sp-space-y-5" data-scm-tool="cleaning" data-scm-loaded="0">'
      . $this->header('cleaning_services', 'Calculadora de aseo', 'Cotiza el servicio de aseo por m², jornada, distancia y dificultad · Tarifas y márgenes en Configuración › Calculadora de aseo', $badge)
      . '<div class="!sp-grid !sp-grid-cols-1 xl:!sp-grid-cols-12 !sp-gap-5 !sp-items-start">'
      . '<form class="' . UI::CARD . ' !sp-p-5 xl:!sp-col-span-5 !sp-space-y-4" data-cleaning-form autocomplete="off">'
      . '<div class="' . self::SECTION_HEAD . ' !sp-mb-0"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">tune</span>Datos del servicio</h3></div>'
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-4">'
      . $this->field('Metros cuadrados (m²)', '<input class="' . UI::INPUT . '" type="text" inputmode="decimal" name="m2" value="60" required>')
      . $this->field('Jornada', '<select class="' . UI::INPUT . '" name="jornada">' . $jornadas . '</select>')
      . $this->field('Distancia', '<select class="' . UI::INPUT . '" name="distancia">' . $distances . '</select>')
      . $this->field('Grado de dificultad', '<select class="' . UI::INPUT . '" name="dificultad" data-cleaning-level>' . $levels . '</select>')
      . '<div class="sm:!sp-col-span-2">' . $this->field('Tipo de trabajador', '<select class="' . UI::INPUT . '" name="trabajador">' . $workers . '</select>') . '</div>'
      . $this->field('Cliente (opcional, sale en el PDF)', '<input class="' . UI::INPUT . '" type="text" name="cliente" maxlength="120" placeholder="Nombre del cliente">')
      . $this->field('Inmueble / dirección (opcional)', '<input class="' . UI::INPUT . '" type="text" name="direccion" maxlength="160" placeholder="Dirección del servicio">')
      . '</div>'
      . '<p class="!sp-hidden !sp-m-0 !sp-p-3 !sp-rounded-lg !sp-bg-red-50 !sp-border !sp-border-solid !sp-border-red-200 !sp-text-[11px] !sp-text-red-800" data-cleaning-protocol role="alert"><strong>Protocolo de seguridad:</strong> los grados 4, 5 y 6 requieren visita técnica previa o registro fotográfico detallado antes de confirmar el servicio.</p>'
      . '<details class="!sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200 !sp-bg-slate-50 !sp-p-3"><summary class="!sp-cursor-pointer !sp-text-xs !sp-font-semibold">Guía de grados de dificultad</summary><table class="!sp-w-full !sp-mt-2 !sp-border-collapse !sp-text-[11px]"><tbody>' . $guide . '</tbody></table></details>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-3"><button class="' . UI::PRIMARY . '" type="submit" data-cleaning-submit><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">calculate</span>Calcular costo</button>'
      . '<span class="!sp-text-[11px] !sp-text-service-muted" role="status" data-cleaning-status></span></div>'
      . '</form>'
      . '<section class="' . UI::CARD . ' !sp-p-5 xl:!sp-col-span-7 !sp-space-y-4">'
      . '<div class="' . self::SECTION_HEAD . ' !sp-mb-0"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">receipt_long</span>Resultado</h3>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-gap-2">' . $pdf('cliente', 'picture_as_pdf', 'PDF cliente', UI::NAVY . ' !sp-text-xs disabled:!sp-opacity-50')
      . ($internal ? $pdf('inmobiliaria', 'analytics', 'PDF inmobiliaria', UI::SECONDARY . ' disabled:!sp-opacity-50') . $pdf('funcionario', 'badge', 'PDF funcionario', UI::SECONDARY . ' disabled:!sp-opacity-50') : '')
      . '</div></div>'
      . '<div data-cleaning-result><p class="!sp-m-0 !sp-p-8 !sp-text-center !sp-text-xs !sp-text-service-muted">Ingresa los datos y calcula para ver el valor del servicio.</p></div>'
      . '</section></div></section>';
  }

  /** @param array<string,mixed> $config CleaningSettings::read */
  public function cleaningSettingsForm(array $config): string
  {
    $fields = '';
    foreach (CleaningSettings::GLOBALS as $key => [$label, , $percent]) {
      $value = (float) ($config[$key] ?? 0);
      $shown = $percent ? rtrim(rtrim(number_format($value * 100, 4, ',', ''), '0'), ',') : rtrim(rtrim(number_format($value, 4, ',', ''), '0'), ',');
      $hint = match ($key) {
        'salario' => 'Valor compartido: también lo usan actas de cierre, reportes administrativos y revisiones.',
        'factor_prestacional' => 'Divide la mano de obra para el costo real del funcionario.',
        'valor_pasaje_trans' => 'El auxilio del trabajador es el 50 % de dos pasajes.',
        default => $percent ? 'En porcentaje (19 = 19 %).' : '',
      };
      $fields .= '<label class="!sp-block"><span class="' . UI::LABEL . '">' . self::e($label) . ($percent ? ' (%)' : '') . '</span><input class="' . UI::INPUT . '" type="text" inputmode="decimal" name="' . $key . '" value="' . self::e($shown) . '" data-cleaning-global>'
        . ($hint !== '' ? '<span class="!sp-block !sp-mt-1 !sp-text-[10px] !sp-text-service-muted">' . self::e($hint) . '</span>' : '') . '</label>';
    }
    $table = function (string $key, string $title, string $note, array $columns) use ($config): string {
      $head = '';
      foreach ($columns as [$label]) $head .= '<th class="!sp-px-2 !sp-py-2 !sp-text-left !sp-text-[9px] !sp-uppercase !sp-tracking-wide !sp-font-bold !sp-text-service-muted">' . $label . '</th>';
      $template = '<tr data-cleaning-row>';
      foreach ($columns as [, $field, $mode]) $template .= '<td class="!sp-px-2 !sp-py-1.5"><input class="' . UI::INPUT . ' !sp-h-8" type="text"' . ($mode === 'number' ? ' inputmode="decimal"' : '') . ' data-field="' . $field . '" value="{' . $field . '}"></td>';
      $template .= '<td class="!sp-px-2 !sp-py-1.5 !sp-text-right"><button type="button" class="!sp-inline-flex !sp-items-center !sp-justify-center !sp-w-8 !sp-h-8 !sp-rounded-md !sp-bg-white !sp-border !sp-border-solid !sp-border-red-200 !sp-text-red-700 !sp-cursor-pointer hover:!sp-bg-red-50" data-cleaning-remove-row aria-label="Quitar fila"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">delete</span></button></td></tr>';
      $rows = '';
      foreach ((array) ($config[$key] ?? []) as $row) {
        $line = $template;
        foreach ($columns as [, $field, $mode]) {
          $value = $row[$field] ?? '';
          $shown = $mode === 'number' ? rtrim(rtrim(number_format((float) $value, 4, ',', ''), '0'), ',') : (string) $value;
          $line = str_replace('{' . $field . '}', self::e($shown), $line);
        }
        $rows .= $line;
      }
      $empty = preg_replace('/value="\{[a-z]+\}"/', 'value=""', $template) ?? $template;
      return '<section class="!sp-space-y-2" data-cleaning-table="' . $key . '"><div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-2"><div><h4 class="!sp-m-0 !sp-text-xs !sp-font-bold">' . $title . '</h4><p class="!sp-m-0 !sp-text-[10px] !sp-text-service-muted">' . $note . '</p></div>'
        . '<button type="button" class="' . UI::SECONDARY . ' !sp-text-[11px]" data-cleaning-add-row><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">add</span>Agregar fila</button></div>'
        . '<div class="!sp-overflow-x-auto !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200"><table class="!sp-w-full !sp-border-collapse"><thead class="!sp-bg-slate-50"><tr>' . $head . '<th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
        . '<template data-cleaning-row-template>' . $empty . '</template></section>';
    };

    return '<form class="!sp-flex !sp-flex-col !sp-min-h-0 !sp-font-sans !sp-text-service-navy" data-cleaning-settings-form autocomplete="off">'
      . '<div class="!sp-flex-1 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6 !sp-space-y-6">'
      . '<section class="!sp-space-y-3"><h4 class="!sp-m-0 !sp-text-xs !sp-font-bold">Variables globales</h4><div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-4 !sp-gap-4">' . $fields . '</div></section>'
      . $table('insumos', 'Insumos', 'Costo por unidad y consumo por m².', [['Nombre', 'nombre', 'text'], ['Unidad', 'unidad', 'text'], ['Costo', 'costo', 'number'], ['Consumo / m²', 'consumo', 'number']])
      . $table('transporte', 'Tarifas de transporte', 'Valor por trayecto: el cálculo con funcionario cobra ida y regreso (×2).', [['Rango (km)', 'rango', 'text'], ['Valor por trayecto', 'valor', 'number']])
      . $table('tramos', 'Tramos de m² y horas', 'Cada área usa el primer tramo cuyo "hasta" la cubre; por encima del último se suma 1 hora cada 50 m².', [['Desde (m²)', 'desde', 'number'], ['Hasta (m²)', 'hasta', 'number'], ['Horas', 'horas', 'number']])
      . '</div>'
      . '<footer class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-px-4 sm:!sp-px-6 !sp-py-3 !sp-bg-white !sp-border-0 !sp-border-t !sp-border-solid !sp-border-slate-200">'
      . '<span class="!sp-text-[11px] !sp-text-service-muted" role="status" data-cleaning-settings-status>Se guarda en la misma configuración que usa el plugin de WordPress.</span>'
      . '<button type="submit" class="' . UI::PRIMARY . '"><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">save</span>Guardar configuración</button></footer>'
      . '</form>';
  }

  /**
   * Simulador de crédito (admin-tools.js, initCreditSimulator): el servidor calcula con la configuración de créditos.
   * @param array{rate:float,usury:float,policy_rate:float,max_term:int,default_term:int,purposes:list<string>} $defaults CreditSimulationService::defaults()
   */
  public function creditSimulator(array $defaults, array $rateStatus = []): string
  {
    $pct = static fn(float $value): string => rtrim(rtrim(number_format($value * 100, 4, ',', ''), '0'), ',');
    $recipients = '';
    foreach (CreditSimulationService::RECIPIENTS as $key => $label) $recipients .= '<option value="' . self::e($key) . '">' . self::e($label) . '</option>';
    $purposes = '<option value="">Sin especificar</option>';
    foreach ($defaults['purposes'] as $purpose) $purposes .= '<option value="' . self::e($purpose) . '">' . self::e($purpose) . '</option>';
    $hint = static fn(string $text): string => '<span class="!sp-block !sp-mt-1 !sp-text-[10px] !sp-text-service-muted">' . $text . '</span>';
    $button = static fn(string $class, string $data, string $icon, string $label): string => '<button type="button" class="' . $class . ' disabled:!sp-opacity-50" ' . $data . ' disabled><span class="material-symbols-outlined !sp-text-[17px]" aria-hidden="true">' . $icon . '</span>' . $label . '</button>';

    return '<section class="!sp-font-sans !sp-text-service-navy !sp-bg-service-background !sp-p-3 sm:!sp-p-5 !sp-space-y-5" data-scm-tool="credit-simulator">'
      . $this->header('calculate', 'Simulador de crédito', 'Dile al cliente cuánto pagaría cada mes y cuánto le cuesta el crédito.')
      . $this->creditSimulatorHelp()
      . '<div class="!sp-grid !sp-grid-cols-1 xl:!sp-grid-cols-12 !sp-gap-5 !sp-items-start">'
      . '<form class="' . UI::CARD . ' !sp-p-5 xl:!sp-col-span-4 !sp-space-y-4" data-credit-sim-form autocomplete="off" novalidate>'
      . '<div class="' . self::SECTION_HEAD . ' !sp-mb-0"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">tune</span>Datos del crédito</h3></div>'
      . '<div data-credit-sim-rate>' . ($rateStatus !== [] ? $this->creditRateCard($rateStatus) : '') . '</div>'
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-4">'
      . $this->field('Valor del crédito', '<input class="' . UI::INPUT . '" type="text" inputmode="numeric" name="valor" placeholder="Ej: 2.500.000" required data-credit-sim-money>')
      . $this->field('Plazo (meses)', '<input class="' . UI::INPUT . '" type="number" min="1" max="' . OwnerCreditSimulator::MAX_TERM . '" step="1" name="plazo" value="' . (int) $defaults['default_term'] . '" required>' . $hint('En cuántas cuotas lo paga. Máximo de la política: ' . (int) $defaults['max_term'] . ' meses.'))
      . $this->field('Tasa de interés mensual (%)', '<input class="' . UI::INPUT . '" type="text" inputmode="decimal" name="tasa" value="' . self::e($pct((float) $defaults['rate'])) . '" required>' . $hint('Ya viene la vigente: déjala así, salvo que te autoricen otra. Máximo legal: ' . self::e($pct((float) $defaults['usury'])) . ' %.'))
      . $this->field('Fecha de desembolso', '<input class="' . UI::INPUT . '" type="date" name="desembolso" value="' . self::e(date('Y-m-d')) . '">' . $hint('Día en que se le entrega el dinero. Del 1 al 15, la primera cuota vence ese mes; desde el 16, el siguiente.'))
      . '<div class="sm:!sp-col-span-2">' . $this->field('Destinación', '<select class="' . UI::INPUT . '" name="destinacion">' . $purposes . '</select>') . '</div>'
      . '</div>'
      . '<fieldset class="!sp-m-0 !sp-min-w-0 !sp-p-4 !sp-rounded-xl !sp-border !sp-border-solid !sp-border-slate-200 !sp-bg-slate-50/60 !sp-space-y-3">'
      . '<legend class="!sp-px-1 !sp-text-xs !sp-font-bold !sp-text-service-navy">Cliente (opcional, sale en el PDF)</legend>'
      . $this->field('Tipo de cliente', '<select class="' . UI::INPUT . '" name="destinatario">' . $recipients . '</select>')
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-3">'
      . $this->field('Nombre', '<input class="' . UI::INPUT . '" type="text" name="nombre" maxlength="120" placeholder="Nombre completo">')
      . $this->field('Cédula o NIT', '<input class="' . UI::INPUT . '" type="text" name="documento" maxlength="40">')
      . '</div>'
      . $this->field('Observaciones', '<textarea class="' . UI::INPUT . ' !sp-h-auto !sp-py-2" name="observaciones" rows="2" maxlength="600" placeholder="Detalle para el cliente (opcional)"></textarea>')
      . '</fieldset>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-3"><button class="' . UI::PRIMARY . '" type="submit" data-credit-sim-submit><span class="material-symbols-outlined !sp-text-[18px]" aria-hidden="true">calculate</span>Simular</button>'
      . '<span class="!sp-text-[11px] !sp-text-service-muted" role="status" data-credit-sim-status></span></div>'
      . '</form>'
      . '<section class="' . UI::CARD . ' !sp-p-5 xl:!sp-col-span-8 !sp-space-y-4 !sp-min-w-0">'
      . '<div class="' . self::SECTION_HEAD . ' !sp-mb-0"><h3 class="' . self::SECTION_TITLE . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">receipt_long</span>Resultado</h3>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-gap-2">' . $button(UI::SECONDARY, 'data-credit-sim-copy', 'content_copy', 'Copiar resumen') . $button(UI::NAVY . ' !sp-text-xs', 'data-credit-sim-pdf', 'picture_as_pdf', 'PDF para el cliente') . '</div></div>'
      . '<div data-credit-sim-result><p class="!sp-m-0 !sp-p-8 !sp-text-center !sp-text-xs !sp-text-service-muted">Escribe el valor y el plazo, y pulsa Simular. Aquí verás la cuota, el total a pagar y el detalle mes a mes.</p></div>'
      . '</section></div></section>';
  }

  /** Cómo usar el simulador y qué no responde (cupo y aprobación), siempre a la vista. */
  private function creditSimulatorHelp(): string
  {
    $step = static fn(int $number, string $title, string $text): string => '<li class="!sp-flex !sp-items-start !sp-gap-3"><span class="!sp-inline-flex !sp-items-center !sp-justify-center !sp-w-6 !sp-h-6 !sp-shrink-0 !sp-rounded-full !sp-bg-service-navy !sp-text-white !sp-text-[11px] !sp-font-bold" aria-hidden="true">' . $number . '</span>'
      . '<span class="!sp-min-w-0 !sp-text-[11px] !sp-leading-relaxed !sp-text-service-muted"><b class="!sp-block !sp-text-xs !sp-text-service-navy">' . $title . '</b>' . $text . '</span></li>';
    return '<section class="' . UI::CARD . ' !sp-p-5 !sp-space-y-4" data-credit-sim-help><ol class="!sp-m-0 !sp-p-0 !sp-list-none !sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-4">'
      . $step(1, 'Escribe el valor y el plazo', 'La tasa y la fecha ya vienen puestas. Los datos del cliente son opcionales y salen en el PDF.')
      . $step(2, 'Pulsa Simular', 'Revisa la cuota. Si le queda alta, prueba otro plazo en la tabla «Cuota según el plazo».')
      . $step(3, 'Compártela', 'Copia el resumen para WhatsApp o descarga el PDF.')
      . '</ol><p class="!sp-m-0 !sp-p-3 !sp-rounded-lg !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-[11px] !sp-text-service-navy"><b>Esto no aprueba ni registra un crédito.</b> Para saber cuánto se le puede prestar a un propietario usa «Simulador de ingreso neto»; para pedirlo, registra la solicitud en «Créditos a propietarios».</p></section>';
  }

  /**
   * Recuadro "Tasa vigente" del simulador: si la usura rige hoy, la tasa con que se simula y cuándo se actualizó.
   * @param array<string,mixed> $status CreditSimulationService::rateStatus()
   */
  public function creditRateCard(array $status): string
  {
    $pct = static fn(float $value, int $decimals = 2): string => rtrim(rtrim(number_format($value * 100, $decimals, ',', '.'), '0'), ',') . ' %';
    $ok = (bool) $status['ok'];
    $row = static fn(string $label, string $value): string => '<div class="!sp-flex !sp-justify-between !sp-gap-3"><dt class="!sp-text-service-muted">' . $label . '</dt><dd class="!sp-m-0 !sp-font-semibold !sp-text-right">' . $value . '</dd></div>';
    $rows = $row('Tasa que se usa', self::e($pct((float) $status['rate'], 4)) . ' mensual')
      . $row('Tasa de SuCasa', self::e($pct((float) $status['reference'], 4)) . ' mensual' . ((string) $status['reference_updated'] !== '' ? '<span class="!sp-block !sp-font-normal !sp-text-service-muted">Cambiada el ' . self::e((string) $status['reference_updated']) . '</span>' : ''))
      . $row('Máximo legal (usura)', self::e($pct((float) $status['usury_annual'])) . ' anual (' . self::e($pct((float) $status['usury_monthly'], 4)) . ' mensual)' . ((string) $status['period'] !== '' ? '<span class="!sp-block !sp-font-normal !sp-text-service-muted">' . self::e(ucfirst((string) $status['period'])) . '</span>' : ''))
      . $row('Última actualización', self::e((string) $status['updated'] !== '' ? (string) $status['updated'] : 'Sin registro') . '<span class="!sp-block !sp-font-normal !sp-text-service-muted">' . self::e((string) $status['source']) . '</span>');
    $notes = '';
    if (!$ok) $notes .= '<p class="!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-font-semibold">El máximo legal guardado no rige hoy: confirma la tasa antes de darle cifras al cliente. Quien tenga permiso puede pulsar "Actualizar usura" en el liquidador de créditos.</p>';
    if ((string) $status['error'] !== '') $notes .= '<p class="!sp-m-0 !sp-mt-2 !sp-text-[11px]">No se pudo consultar datos.gov.co: ' . self::e((string) $status['error']) . ' Se usa la última tasa guardada.</p>';
    if (!empty($status['capped'])) $notes .= '<p class="!sp-m-0 !sp-mt-2 !sp-text-[11px]">La tasa de SuCasa supera el máximo legal: se simula con el máximo legal.</p>';
    return '<div class="!sp-p-3 !sp-rounded-lg !sp-border !sp-border-solid ' . ($ok ? '!sp-bg-emerald-50 !sp-border-emerald-200' : '!sp-bg-amber-50 !sp-border-amber-200') . ' !sp-text-service-navy" data-credit-sim-rate-state="' . ($ok ? 'ok' : 'stale') . '">'
      . '<p class="!sp-m-0 !sp-mb-2 !sp-flex !sp-items-center !sp-gap-1.5 !sp-text-xs !sp-font-bold ' . ($ok ? '!sp-text-emerald-800' : '!sp-text-amber-800') . '"><span class="material-symbols-outlined !sp-text-[16px]" aria-hidden="true">' . ($ok ? 'verified' : 'warning') . '</span>' . self::e((string) $status['label']) . '</p>'
      . '<dl class="!sp-m-0 !sp-space-y-1.5 !sp-text-[11px]">' . $rows . '</dl>' . $notes . '</div>';
  }

  public function endDates(): string
  {
    return '<div class="!sp-font-sans !sp-text-service-navy !sp-bg-service-background !sp-p-3 sm:!sp-p-5 !sp-space-y-5" data-scm-tool="end-dates">'
      . $this->header('event_repeat', 'Actualizar fechas fin', 'Pon al día la fecha fin de los contratos renovados que siguen vigentes. Los créditos y Por terminar se calculan con esta fecha.',
        '<button type="button" class="' . UI::NAVY . '" data-end-import><span class="material-symbols-outlined !sp-text-[17px]" aria-hidden="true">upload_file</span>Actualizar con Excel</button>')
      . '<section class="' . UI::CARD . ' !sp-p-5"><div class="scm-cm"><label class="scm-cm-search"><span class="material-symbols-outlined" aria-hidden="true">search</span>'
      . '<input type="search" data-end-search aria-label="Buscar contrato" placeholder="Busca por contrato, inmueble, dirección, arrendatario o propietario"></label>'
      . '<div class="scm-cm-chips" data-end-filters></div>'
      . '<p class="!sp-m-0 !sp-text-xs" data-end-status role="status" aria-live="polite"></p><div data-end-list></div></div></section></div>';
  }

  public function duplicateInventory(): string
  {
    $ui = \SCM\Modules\Pending\PublicServicesUi::class;
    return '<div class="!sp-font-sans !sp-text-service-navy !sp-bg-service-background !sp-p-3 sm:!sp-p-5 !sp-space-y-5" data-scm-tool="duplicate-inventory">'
      . $this->header('content_copy', 'Duplicar inventario', 'Copia los elementos de un inventario hacia el contrato de otro caso de entrega.')
      . '<section class="' . $ui::CARD . ' !sp-p-5 !sp-space-y-4"><form class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-4 !sp-items-end" data-duplicate-form novalidate>'
      . $this->field('Inventario origen (número)', '<input class="' . $ui::INPUT . '" type="number" min="1" name="inventario_id" required>')
      . $this->field('Caso destino (número interno)', '<input class="' . $ui::INPUT . '" type="number" min="1" name="ticket_pk" required>')
      . '<button type="submit" class="' . $ui::NAVY . '">Previsualizar</button></form>'
      . '<p class="!sp-m-0 !sp-text-xs" data-duplicate-status role="status"></p><div data-duplicate-preview></div></section></div>';
  }

  private function header(string $icon, string $title, string $subtitle, string $aside = ''): string
  {
    return '<header class="' . UI::CARD . ' !sp-p-5 !sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-4">'
      . '<div class="!sp-flex !sp-items-center !sp-gap-3"><span class="' . self::HEADER_ICON . '"><span class="material-symbols-outlined !sp-text-[24px]" aria-hidden="true">' . $icon . '</span></span>'
      . '<div><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">Herramientas</p><h2 class="!sp-m-0 !sp-text-xl !sp-font-bold !sp-text-service-navy">' . $title . '</h2><p class="!sp-m-0 !sp-mt-1 !sp-text-xs !sp-text-service-muted">' . $subtitle . '</p></div></div>'
      . $aside . '</header>';
  }

  private function field(string $label, string $control): string
  {
    return '<label class="!sp-block !sp-min-w-0"><span class="' . UI::LABEL . '">' . $label . '</span>' . $control . '</label>';
  }

  private static function e(string $value): string
  {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
}
