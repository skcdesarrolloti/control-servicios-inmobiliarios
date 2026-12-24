<?php

declare(strict_types=1);

namespace SCM\Modules\OwnerCredits;

use SCM\Modules\LeaseContracts\ContractCoOwners;
use SCM\Modules\Pending\PublicServicesUi as UI;

/**
 * HTML del liquidador de créditos, de Métricas › Créditos a propietarios y de su configuración, con las
 * primitivas Tailwind del panel (PublicServicesUi). "Solicitud de crédito" y "Configuración" se abren desde el
 * encabezado del panel.
 */
final class OwnerCreditView
{
  private const VACANCY = [
    'Baja' => 'Baja · plazo y valor solicitados, tasa de política',
    'Media' => 'Media · plazo máximo, tasa de referencia',
    'Alta' => 'Alta · 3 meses, tasa de riesgo',
  ];
  private const STATUS_TONES = [
    'pendiente' => '!sp-bg-amber-50 !sp-text-amber-800 !sp-border-amber-200',
    'aprobado' => '!sp-bg-emerald-50 !sp-text-emerald-700 !sp-border-emerald-200',
    'rechazado' => '!sp-bg-red-50 !sp-text-red-700 !sp-border-red-200',
    'pagado' => '!sp-bg-blue-50 !sp-text-blue-700 !sp-border-blue-200',
    'anulado' => '!sp-bg-slate-100 !sp-text-slate-600 !sp-border-slate-200',
  ];
  private const SECTION = '!sp-bg-white !sp-rounded-xl !sp-border !sp-border-solid !sp-border-slate-200 !sp-shadow-card !sp-p-4 sm:!sp-p-5';
  private const H4 = '!sp-m-0 !sp-mb-3 !sp-flex !sp-items-center !sp-gap-2 !sp-text-xs !sp-font-bold !sp-text-service-navy';
  private const NOTE = '!sp-m-0 !sp-text-[11px] !sp-leading-relaxed !sp-text-service-muted';
  private const READONLY = '!sp-bg-slate-100 !sp-text-service-muted';
  /** Pestaña de etapa elegida (el JS la pone y la quita con estas mismas clases). */
  private const TAB_SELECTED = '!sp-ring-2 !sp-ring-service-navy';

  /** $canConfigure: puede cambiar la tasa de referencia desde el liquidador (permiso de configurar créditos). */
  public function __construct(private bool $canConfigure = false)
  {
  }

  /** Contenedor de Métricas › Créditos a propietarios; el listado llega por AJAX. */
  public function shell(): string
  {
    $ui = UI::class;
    $status = '<option value="">Todos</option>';
    foreach (OwnerCreditService::STATUSES as $key => $label) $status .= '<option value="' . $key . '">' . $label . '</option>';
    $field = static fn(string $label, string $control): string => '<label class="!sp-block"><span class="' . $ui::LABEL . '">' . self::e($label) . '</span>' . $control . '</label>';
    return '<section class="scm-owner-credits !sp-font-sans !sp-text-service-navy !sp-bg-service-background !sp-p-3 sm:!sp-p-5 !sp-space-y-5" data-scm-owner-credits data-scm-loaded="0">'
      . '<header class="' . $ui::CARD . ' !sp-p-5 !sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-4">'
      . '<div class="!sp-flex !sp-items-center !sp-gap-3"><span class="!sp-p-2.5 !sp-bg-amber-50 !sp-rounded-xl !sp-border !sp-border-solid !sp-border-amber-200">' . self::icon('cash', '!sp-w-6 !sp-h-6') . '</span>'
      . '<div><h2 class="!sp-m-0 !sp-text-xl !sp-font-bold !sp-text-service-navy">Créditos a propietarios</h2><p class="!sp-m-0 !sp-mt-1 !sp-text-xs !sp-text-service-muted">Solicitudes de financiación · Decisiones del liquidador · Cartera vigente por contrato</p></div></div>'
      . '<div class="!sp-text-right !sp-border-y-0 !sp-border-r-0 !sp-border-l !sp-border-solid !sp-border-slate-200 !sp-pl-4"><strong class="!sp-text-xl" data-owner-credit-count>0</strong><p class="!sp-m-0 !sp-text-[9px] !sp-uppercase !sp-text-service-muted">Créditos filtrados</p></div>'
      . '</header>'
      . '<div class="' . $ui::CARD . ' !sp-p-5"><div class="!sp-flex !sp-flex-wrap !sp-justify-between !sp-items-center !sp-gap-2 !sp-pb-3 !sp-mb-4 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100"><h3 class="!sp-m-0 !sp-flex !sp-gap-2 !sp-items-center !sp-text-[10px] !sp-font-semibold !sp-uppercase !sp-tracking-wide">' . $ui::icon('filter') . 'Filtros · Créditos</h3><span class="!sp-text-[10px] !sp-text-service-muted">"Solicitud de crédito" y su configuración están en el encabezado del panel</span></div>'
      . '<form data-owner-credit-filters autocomplete="off"><div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-4 !sp-gap-4">'
      . $field('Estado', '<select class="' . $ui::INPUT . '" name="status">' . $status . '</select>')
      . $field('Contabilidad', '<select class="' . $ui::INPUT . '" name="accounting"><option value="">Todos</option><option value="pendiente">Pendiente de contabilidad</option><option value="ingresado">Ingresado a contabilidad</option></select>')
      . $field('Solicitado desde', '<input class="' . $ui::INPUT . '" type="date" name="from">')
      . $field('Solicitado hasta', '<input class="' . $ui::INPUT . '" type="date" name="to">')
      . $field('Buscar', '<input class="' . $ui::INPUT . '" name="search" placeholder="Contrato, propietario, inmueble o cotización">')
      . '</div><div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-3 !sp-mt-5"><button class="' . $ui::PRIMARY . '" type="submit">' . $ui::icon('filter') . 'Filtrar</button>'
      . '<button class="!sp-bg-transparent !sp-border-0 !sp-text-service-muted !sp-text-xs !sp-cursor-pointer" type="reset" data-owner-credit-clear>Limpiar filtros</button></div></form></div>'
      . '<div data-owner-credit-report><p class="!sp-m-0 !sp-p-8 !sp-text-center !sp-text-xs !sp-text-service-muted">Cargando créditos…</p></div></section>';
  }

  /** @param array<string,mixed> $report */
  public function report(array $report, bool $canOpen, bool $canVoid = false, bool $canAccount = false): string
  {
    $ui = UI::class;
    $t = $report['totals'];
    $metric = static fn(string $label, string $value, string $hint, string $icon): string => '<article class="' . $ui::CARD . ' !sp-p-4 !sp-flex !sp-gap-3 !sp-items-start">'
      . '<span class="!sp-p-2 !sp-rounded-lg !sp-bg-service-lilac !sp-text-service-blue">' . self::icon($icon, '!sp-w-4 !sp-h-4') . '</span>'
      . '<div class="!sp-min-w-0"><p class="!sp-m-0 !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">' . self::e($label) . '</p><strong class="!sp-block !sp-mt-1 !sp-text-lg !sp-text-service-navy">' . $value . '</strong>'
      . ($hint !== '' ? '<p class="!sp-m-0 !sp-mt-0.5 !sp-text-[10px] !sp-text-service-muted">' . self::e($hint) . '</p>' : '') . '</div></article>';
    $html = '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-3 !sp-gap-4 !sp-mb-5" data-owner-credit-total="' . (int) $t['count'] . '">'
      . $metric('Solicitudes', (string) $t['count'], $t['pendiente'] . ' pendientes de evaluar', 'document')
      . $metric('Aprobados', (string) ($t['aprobado'] + $t['pagado']), $t['rechazado'] . ' rechazados', 'check')
      . $metric('Tasa de aprobación', $t['approval_rate'] === null ? '—' : number_format($t['approval_rate'] * 100, 0) . ' %', 'Sobre créditos decididos', 'chart')
      . $metric('Monto aprobado', self::money($t['approved_amount']), 'Intereses: ' . self::money($t['interest']), 'cash')
      . $metric('Saldo vigente', self::money($t['outstanding']), $t['aprobado'] . ' créditos por pagar', 'clock')
      . $metric('Saldo pagado', self::money($t['paid']), 'Según cuotas vencidas', 'check')
      . '</div>';
    $html .= '<div class="' . $ui::CARD . '"><div class="!sp-p-4"><h3 class="!sp-m-0 !sp-font-bold !sp-text-sm">Créditos registrados</h3><p class="!sp-m-0 !sp-mt-1 !sp-text-[10px] !sp-text-service-muted">Ábrelos en el liquidador para evaluarlos, ver su tabla de amortización o cerrarlos.</p></div>';
    if ($report['rows'] === []) return $html . '<p class="!sp-m-0 !sp-p-8 !sp-text-center !sp-text-xs !sp-text-service-muted">No hay créditos con los filtros actuales.</p></div>';
    $th = '!sp-text-left !sp-text-[9px] !sp-uppercase !sp-tracking-wide !sp-font-bold !sp-text-service-muted !sp-px-3 !sp-py-4 !sp-border-x-0 !sp-border-y !sp-border-solid !sp-border-slate-200';
    $td = '!sp-border-x-0 !sp-border-y-0 !sp-px-3 !sp-py-4 !sp-align-top';
    $small = static fn(string $text): string => '<small class="!sp-block !sp-mt-0.5 !sp-text-[10px] !sp-text-service-muted">' . $text . '</small>';
    $html .= '<div class="!sp-overflow-x-auto"><table class="!sp-w-full !sp-border-collapse !sp-text-[10px] !sp-text-service-navy !sp-min-w-[1050px]"><thead class="!sp-bg-slate-50"><tr>';
    foreach (['#', 'Contrato / propietario', 'Origen', 'Solicitado', 'Aprobado', 'Cuota', 'Saldo', 'Estado', 'Fecha', 'Acciones'] as $label) $html .= '<th class="' . $th . '">' . $label . '</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($report['rows'] as $row) {
      $approved = in_array($row['status'], ['aprobado', 'pagado'], true);
      $html .= '<tr class="!sp-bg-white hover:!sp-bg-slate-50 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100">'
        . '<td class="' . $td . ' !sp-font-semibold">' . (int) $row['id'] . '</td>'
        . '<td class="' . $td . '"><span class="!sp-inline-flex !sp-px-2 !sp-py-1 !sp-rounded !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-amber-900 !sp-font-bold">#' . self::e($row['contract_code']) . '</span>' . $small(self::e($row['owner_name']) . ' · Inm. ' . self::e($row['property'])) . '</td>'
        . '<td class="' . $td . '">' . ((int) $row['quote_id'] > 0 ? 'Cotización #' . (int) $row['quote_id'] . ((string) $row['ticket_id'] !== '' ? $small('Caso #' . self::e($row['ticket_id'])) : '') : 'Manual') . '</td>'
        . '<td class="' . $td . ' !sp-whitespace-nowrap"><strong>' . self::money($row['requested_amount']) . '</strong>' . $small((int) $row['requested_term'] . ' meses') . '</td>'
        . '<td class="' . $td . ' !sp-whitespace-nowrap">' . ($approved ? '<strong>' . self::money($row['approved_amount']) . '</strong>' . $small((int) $row['approved_term'] . ' m · ' . self::percent((float) $row['approved_rate'])) : '—') . '</td>'
        . '<td class="' . $td . ' !sp-whitespace-nowrap">' . ($approved ? self::money($row['monthly_payment']) : '—') . '</td>'
        . '<td class="' . $td . ' !sp-whitespace-nowrap">' . ($row['balance'] !== null ? self::money($row['balance']) : '—') . '</td>'
        . '<td class="' . $td . '">' . self::status((string) $row['status']) . ((int) $row['policy_override'] === 1 ? $small('Fuera de política') : '')
        . ($row['status'] === 'aprobado' ? $small((int) ($row['response_sent_at'] ?? 0) > 0 ? 'Respuesta enviada ' . date('d/m/Y', (int) $row['response_sent_at']) : ((int) ($row['promissory_id'] ?? 0) > 0 ? 'Respuesta por enviar' : 'Firma de documentos')) : '')
        . self::accountingTag($row) . '</td>'
        . '<td class="' . $td . ' !sp-whitespace-nowrap">' . date('d/m/Y', (int) $row['created_at']) . ((int) $row['decided_at'] > 0 ? $small('Decidido ' . date('d/m/Y', (int) $row['decided_at'])) : '') . '</td>'
        . '<td class="' . $td . '"><div class="!sp-flex !sp-flex-wrap !sp-gap-2" data-owner-credit-actions>'
        . ($canOpen && $approved ? '<button type="button" class="' . $ui::NAVY . ' !sp-whitespace-nowrap" data-owner-credit-detail data-credit-id="' . (int) $row['id'] . '">' . $ui::icon('eye', '!sp-w-3 !sp-h-3 !sp-text-service-yellow') . 'Ver crédito</button>'
          . '<button type="button" class="' . $ui::SECONDARY . ' !sp-whitespace-nowrap" data-owner-credit-detail="documentos" data-credit-id="' . (int) $row['id'] . '">' . $ui::icon('document', '!sp-w-3 !sp-h-3') . 'Documentos</button>' : '')
        . ($canAccount && OwnerCreditService::accountingPending($row) ? '<button type="button" class="' . $ui::SECONDARY . ' !sp-whitespace-nowrap" data-owner-credit-accounting="1" data-owner-credit-accounting-list data-credit-id="' . (int) $row['id'] . '">' . $ui::icon('check', '!sp-w-3 !sp-h-3') . 'Marcar en contabilidad</button>' : '')
        . ($canOpen && !$approved ? '<button type="button" class="' . $ui::NAVY . ' !sp-whitespace-nowrap" data-owner-credit-open data-credit-id="' . (int) $row['id'] . '">' . $ui::icon('eye', '!sp-w-3 !sp-h-3 !sp-text-service-yellow') . 'Ver solicitud</button>' : '')
        . ($canOpen && !$approved && (int) ($row['promissory_id'] ?? 0) > 0 ? '<button type="button" class="' . $ui::SECONDARY . ' !sp-whitespace-nowrap" data-owner-credit-list-promissory="' . (int) $row['promissory_id'] . '" data-number="' . self::e($row['promissory_number']) . '" data-owner="' . self::e($row['owner_name']) . '" title="' . self::e('Pagaré ' . $row['promissory_number'] . ' firmado') . '">' . $ui::icon('document', '!sp-w-3 !sp-h-3') . 'Pagaré</button>' : '')
        . ($canVoid && $row['status'] === 'pendiente' ? '<button type="button" class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-px-3 !sp-py-2 !sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-red-200 !sp-text-red-700 !sp-text-xs !sp-font-semibold !sp-whitespace-nowrap !sp-cursor-pointer hover:!sp-bg-red-50" data-owner-credit-void data-credit-id="' . (int) $row['id'] . '">' . $ui::icon('close', '!sp-w-3 !sp-h-3') . 'Anular</button>' : '')
        . '</div></td></tr>';
    }
    return $html . '</tbody></table></div></div>';
  }

  /** Etiqueta de contabilidad del listado; vacía hasta que se envía la respuesta. @param array<string,mixed> $row */
  private static function accountingTag(array $row): string
  {
    $at = (int) ($row['accounting_at'] ?? 0);
    if ($at > 0) return '<small class="!sp-block !sp-mt-0.5 !sp-text-[10px] !sp-font-semibold !sp-text-emerald-700">Ingresado a contabilidad ' . date('d/m/Y', $at) . '</small>';
    return OwnerCreditService::accountingPending($row) ? '<small class="!sp-block !sp-mt-0.5 !sp-text-[10px] !sp-font-semibold !sp-text-amber-800">Pendiente de contabilidad</small>' : '';
  }

  /**
   * Popup de un crédito aprobado: sus condiciones, los documentos enviados y el ingreso a contabilidad, sin el liquidador.
   * @param array<string,mixed> $work OwnerCreditService::workspace()
   */
  public function detail(array $work, bool $canAccount): string
  {
    $ui = UI::class;
    $credit = $work['credit'];
    $id = (int) $credit['id'];
    $date = static fn(int $ts): string => $ts > 0 ? date('d/m/Y', $ts) : 'Sin fecha';
    $amount = (float) $credit['approved_amount'];
    $interest = (float) $credit['total_interest'];
    $pairs = [
      'Propietario' => (string) $credit['owner_name'],
      'Documento' => (string) ($credit['owner_document'] ?? ''),
      'Contrato' => '#' . $credit['contract_code'],
      'Inmueble' => trim((string) $credit['property'] . ((string) $credit['address'] !== '' ? ' · ' . $credit['address'] : '')),
      'Destinación' => (string) $credit['purpose'],
      'Solicitado' => self::money($credit['requested_amount']) . ((int) $credit['requested_term'] > 0 ? ' a ' . (int) $credit['requested_term'] . ' meses' : ''),
      'Total de intereses' => self::money($interest),
      'Total a pagar' => self::money($amount + $interest),
      'Primera cuota' => $date((int) ($work['first_payment_ts'] ?? 0)),
      'Última cuota' => $date((int) ($work['last_payment_ts'] ?? 0)),
      'Aprobó' => (string) $credit['decided_by_name'],
      'Fecha de aprobación' => $date((int) $credit['decided_at']),
      'Respuesta enviada' => $date((int) ($credit['response_sent_at'] ?? 0)),
      'Cuenta para el giro' => ($account = OwnerCreditService::disbursementAccount($credit)) !== null ? OwnerCreditService::disbursementLabel($account) : 'Sin registrar',
    ];
    $rows = '';
    foreach ($pairs as $label => $value) {
      if (trim($value) === '') continue;
      $rows .= '<div class="!sp-min-w-0"><dt class="!sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">' . self::e($label) . '</dt><dd class="!sp-m-0 !sp-mt-0.5 !sp-text-[11px] !sp-font-semibold !sp-text-service-navy !sp-break-words">' . self::e($value) . '</dd></div>';
    }
    $note = trim((string) $credit['decision_note']);
    $conditions = '<section class="' . self::SECTION . '"><div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-3"><h4 class="' . self::H4 . ' !sp-mb-0">' . self::icon('cash') . 'Condiciones del crédito</h4>' . self::status((string) $credit['status']) . '</div>'
      . '<div class="!sp-grid !sp-grid-cols-2 lg:!sp-grid-cols-4 !sp-gap-3 !sp-mb-4">'
      . self::tile('Valor aprobado', self::money($amount), 'key') . self::tile('Cuota mensual', self::money($credit['monthly_payment']), 'key')
      . self::tile('Plazo', (int) $credit['approved_term'] . ' meses') . self::tile('Tasa N.M.V', self::fine((float) $credit['approved_rate'])) . '</div>'
      . '<dl class="!sp-m-0 !sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-3 !sp-gap-3">' . $rows . '</dl>'
      . ((int) $credit['policy_override'] === 1 ? '<p class="' . self::NOTE . ' !sp-mt-3 !sp-text-amber-800 !sp-font-semibold">Aprobado fuera de política.</p>' : '')
      . ($note !== '' ? '<p class="' . self::NOTE . ' !sp-mt-2 !sp-whitespace-pre-wrap">' . self::e($note) . '</p>' : '') . '</section>';

    $view = static fn(string $attrs, string $label): string => '<button type="button" class="' . $ui::SECONDARY . ' !sp-whitespace-nowrap" data-credit-id="' . $id . '" ' . $attrs . '>' . $ui::icon('eye', '!sp-w-3 !sp-h-3') . self::e($label) . '</button>';
    $doc = static fn(string $title, string $hint, string $action): string => '<li class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-py-2 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0"><span class="!sp-min-w-0"><b class="!sp-block !sp-text-[11px] !sp-text-service-navy">' . self::e($title) . '</b><span class="!sp-text-[10px] !sp-text-service-muted">' . self::e($hint) . '</span></span>' . $action . '</li>';
    $documents = $doc('Carta de aprobación', 'Condiciones aprobadas y forma de pago.', $view('data-owner-credit-detail-doc="carta"', 'Ver carta'));
    foreach ((array) ($work['promissory']['owners'] ?? []) as $owner) {
      if (empty($owner['required'])) continue;
      $signed = $owner['status'] === 'firmado';
      $documents .= $doc('Pagaré y carta de instrucciones · ' . $owner['name'], $signed ? $owner['number'] . ' · firmado el ' . $date((int) $owner['signed_at']) . '.' : 'Pendiente de firma.',
        $signed ? $view('data-owner-credit-detail-doc="pagare" data-promissory-id="' . (int) $owner['promissory_id'] . '" data-number="' . self::e($owner['number']) . '"', 'Ver pagaré') : '');
    }
    $documents .= $doc('Condiciones y plan de pagos', 'Tabla de amortización completa.', $view('data-owner-credit-detail-doc="plan"', 'Ver plan de pagos'));
    $documents = '<section class="' . self::SECTION . '" data-owner-credit-detail-documents><h4 class="' . self::H4 . ' !sp-mb-1">' . self::icon('document') . 'Documentos enviados</h4><ul class="!sp-m-0 !sp-p-0 !sp-list-none">' . $documents . '</ul></section>';

    $at = (int) ($credit['accounting_at'] ?? 0);
    $sent = (int) ($credit['response_sent_at'] ?? 0) > 0;
    $state = $at > 0 ? '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-emerald-700">Ingresado</span>' : ($sent ? '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-amber-800">Pendiente</span>' : '');
    $text = $at > 0 ? 'Ingresado el ' . date('d/m/Y g:i a', $at) . ((string) ($credit['accounting_by'] ?? '') !== '' ? ' por ' . $credit['accounting_by'] : '') . '.'
      : ($sent ? 'Márcalo cuando el crédito quede registrado en SIMI y en contabilidad. El panel no contabiliza: esta marca solo avisa que ya se hizo.' : 'Se podrá marcar cuando se envíe la respuesta al propietario.');
    $action = !$canAccount || !$sent ? '' : ($at > 0
      ? '<button type="button" class="' . $ui::SECONDARY . '" data-owner-credit-accounting="0" data-credit-id="' . $id . '">Quitar marca</button>'
      : '<button type="button" class="' . $ui::PRIMARY . '" data-owner-credit-accounting="1" data-credit-id="' . $id . '">' . $ui::icon('check', '!sp-w-3.5 !sp-h-3.5') . 'Marcar como ingresado</button>');
    $accounting = '<section class="' . self::SECTION . '" data-owner-credit-accounting-box><div class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-1"><h4 class="' . self::H4 . ' !sp-mb-0">' . self::icon('check') . 'Contabilidad</h4>' . $state . '</div>'
      . '<p class="' . self::NOTE . '">' . self::e($text) . '</p>' . ($action !== '' ? '<div class="!sp-flex !sp-justify-end !sp-mt-3" data-owner-credit-actions>' . $action . '</div>' : '')
      . '<p class="!sp-m-0 !sp-mt-1 !sp-text-[11px]" data-owner-credit-accounting-status role="status" aria-live="polite"></p></section>';

    return '<div class="!sp-flex !sp-flex-col !sp-gap-4 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6" data-owner-credit-detail-box>' . $conditions . $documents . $accounting
      . '<div class="!sp-flex !sp-justify-end"><button type="button" class="' . $ui::SECONDARY . '" data-owner-credit-open data-credit-id="' . $id . '">Abrir liquidador</button></div></div>';
  }

  /** @param array<string,mixed> $work */
  public function workspace(array $work, bool $canDecide, bool $canManage): string
  {
    $ui = UI::class;
    $credit = $work['credit'];
    $contract = $work['contract'];
    $ev = $work['evaluation'];
    $c = $work['conditions'];
    $editable = $credit['status'] === 'pendiente' && $canDecide;
    $lock = $editable ? '' : ' readonly';
    // Editables en blanco; de solo lectura en gris.
    $inputClass = $editable ? UI::field('!sp-bg-white') : $ui::INPUT . ' ' . self::READONLY;
    $field = static fn(string $label, string $control, string $class = ''): string => '<label class="!sp-block' . ($class !== '' ? ' ' . $class : '') . '"><span class="' . $ui::LABEL . '">' . self::e($label) . '</span>' . $control . '</label>';
    $money = static fn(string $name, float $value, string $attrs = ''): string => '<input class="' . $inputClass . '" name="' . $name . '" inputmode="numeric" data-owner-credit-money value="' . self::e(self::money($value)) . '"' . $attrs . $lock . '>';
    // Al cambiar el canon, la comisión y la garantía se recalculan en la misma proporción (el JS usa estos valores base).
    $defaultIncome = $work['income_defaults'] ?? ['gross' => 0.0, 'deductions' => []];
    $select = static fn(string $name, string $options): string => '<select class="' . $inputClass . '" name="' . $name . '"' . ($editable ? '' : ' disabled') . '>' . $options . '</select>';
    $chip = static fn(string $label, string $value): string => '<span class="!sp-inline-flex !sp-items-center !sp-gap-1 !sp-px-2.5 !sp-py-1 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-[10px] !sp-text-service-muted">' . self::e($label) . ' <b class="!sp-text-service-navy">' . $value . '</b></span>';
    $analyst = $ev['analyst'] ?? ['siniestro' => $contract['siniestrado'], 'siniestrados' => [], 'has_credits' => false];
    $yesNo = static fn(string $name, bool $value, string $label): string => '<select class="' . $inputClass . '" name="' . $name . '" aria-label="' . self::e($label) . '"' . ($editable ? '' : ' disabled') . '><option value="no"' . ($value ? '' : ' selected') . '>No</option><option value="si"' . ($value ? ' selected' : '') . '>Sí</option></select>';
    $siniestroTile = $editable
      ? '<div class="!sp-rounded-lg !sp-border !sp-border-solid ' . ($analyst['siniestro'] ? '!sp-border-red-200 !sp-bg-red-50/60' : '!sp-border-service-yellow !sp-bg-amber-50/40') . ' !sp-p-3"><span class="!sp-block !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted !sp-mb-1.5">¿Siniestrado?</span>' . $yesNo('siniestro', (bool) $analyst['siniestro'], '¿Algún contrato siniestrado?')
        . '<span class="!sp-block !sp-mt-1.5 !sp-text-[10px] !sp-text-service-muted">' . self::e($analyst['siniestrados'] !== [] ? 'Cartera: ' . implode(', ', $analyst['siniestrados']) . '.' : 'Cartera no marcó ninguno de sus contratos.') . '</span></div>'
      : self::tile('Siniestro', $analyst['siniestro'] ? 'Siniestrado' : 'No', $analyst['siniestro'] ? 'bad' : 'key');
    $years = $contract['inicio_ts'] > 0 && $contract['fin_ts'] > 0 ? number_format(($contract['fin_ts'] - $contract['inicio_ts']) / 86400 / 365, 1, ',', '.') : '—';

    $endTile = $editable
      ? '<div class="!sp-rounded-lg !sp-border !sp-border-solid !sp-border-service-yellow !sp-bg-amber-50/40 !sp-p-3"><span class="!sp-block !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted !sp-mb-1.5">Fin del contrato</span>'
        . '<input class="' . $ui::INPUT . ' !sp-h-8 !sp-bg-white" type="date" name="contract_end" value="' . ($contract['fin_ts'] > 0 ? date('Y-m-d', $contract['fin_ts']) : '') . '" aria-label="Fin del contrato">'
        . '<span class="!sp-block !sp-mt-1.5 !sp-text-[10px] !sp-text-service-muted">Si la cambias, se guarda en el contrato al aprobar o rechazar.</span></div>'
      : self::tile('Fin del contrato', $contract['fin_ts'] > 0 ? date('d/m/Y', $contract['fin_ts']) : '—');

    $deductions = '';
    foreach (OwnerCreditService::DEDUCTIONS as $key => $label) {
      $scale = in_array($key, OwnerCreditService::CANON_DEDUCTIONS, true) ? ' data-owner-credit-scale-base="' . round((float) ($defaultIncome['deductions'][$key] ?? 0)) . '"' : '';
      $deductions .= $field('(−) ' . $label, $money('ded_' . $key, (float) ($ev['deductions'][$key] ?? 0), $scale));
    }
    $purposes = OwnerCreditSettings::PURPOSES;
    // Créditos antiguos pueden tener una destinación que ya no está en la lista: se conserva para no perderla al guardar.
    if ($credit['purpose'] !== '' && !in_array($credit['purpose'], $purposes, true)) array_unshift($purposes, (string) $credit['purpose']);
    $purposeOptions = '';
    foreach ($purposes as $purpose) $purposeOptions .= '<option' . ($purpose === $credit['purpose'] ? ' selected' : '') . '>' . self::e($purpose) . '</option>';
    $vacancyOptions = '';
    foreach (self::VACANCY as $key => $label) $vacancyOptions .= '<option value="' . $key . '"' . ($key === $ev['vacancy'] ? ' selected' : '') . '>' . self::e($label) . '</option>';
    $active = self::activeStage($work);

    return '<form class="!sp-font-sans !sp-text-service-navy !sp-flex-1 !sp-min-h-0 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6 !sp-space-y-5" data-owner-credit-form data-credit-id="' . (int) $credit['id'] . '" autocomplete="off">'
      . '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-2">' . self::status((string) $credit['status'])
      . ($editable && ($ev['other_contracts'] ?? []) !== [] ? self::mainContractSelect($contract, $ev['other_contracts']) : $chip('Contrato principal', '#' . self::e($contract['code']))) . ((int) $credit['quote_id'] > 0 && $editable ? self::beneficiarySelect($credit) : '') . ($editable && count($work['owners'] ?? []) > 1 ? self::ownerSelect($credit, $work['owners']) : $chip(OwnerCreditService::beneficiaryLabel($credit), self::e($credit['owner_name']) . ((string) ($credit['owner_document'] ?? '') !== '' ? ' · ' . self::e($credit['owner_document']) : ''))) . $chip('Inmueble', self::e($credit['property']))
      . ((int) $credit['quote_id'] > 0 ? $chip('Cotización', '#' . (int) $credit['quote_id']) : $chip('Origen', 'Manual'))
      . '<button type="button" class="' . $ui::NAVY . ' !sp-ml-auto" data-owner-credit-pdf title="Documento interno para funcionarios">' . $ui::icon('document', '!sp-w-3.5 !sp-h-3.5 !sp-text-service-yellow') . 'Ver documento del crédito</button></div>'
      . self::stepper($work, $active)
      . self::endDates((array) ($work['end_dates'] ?? []))

      // 1. Solicitud: lo que pide el propietario y el contrato con el que se respalda.
      . self::stageBlock('solicitud', '1', 'Solicitud', 'Lo que pide el propietario y el contrato del que se descuentan las cuotas.', $active === 'solicitud',
        '<div class="!sp-grid !sp-grid-cols-1 lg:!sp-grid-cols-2 !sp-gap-5 !sp-items-start">'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::icon('building') . 'Contrato de arriendo vigente</h4>' . self::guide('contrato', [
        'Fin del contrato' => 'Define cuántos meses se puede prestar: se cuentan los meses completos (de 30 días) que faltan hasta esa fecha. Si el contrato fue renovado y la fecha está desactualizada, corrígela aquí; se guarda en el contrato al aprobar o rechazar.',
        'Años arrendados' => 'Tiempo entre el inicio y el fin del contrato. Un historial largo da más confianza.',
        'Siniestro' => 'Lo marca Cartera cuando un contrato fue reportado a la aseguradora por mora. Incumple la política si está siniestrado el contrato principal o uno que paga cuotas del crédito; si es otro contrato del propietario, queda como aviso. Confírmalo con Cartera y corrígelo con Sí o No si el sistema no está al día.',
      ]) . '<div class="!sp-grid !sp-grid-cols-2 sm:!sp-grid-cols-3 !sp-gap-3">'
      . self::tile('Inicio del contrato', $contract['inicio_ts'] > 0 ? date('d/m/Y', $contract['inicio_ts']) : '—') . $endTile . self::tile('Años arrendados', $years)
      . self::tile('Estado', self::e($contract['estado'] ?: '—')) . self::tile('Aseguradora', self::e($contract['aseguradora'] ?: '—'))
      . $siniestroTile
      . '</div></section>'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . $ui::icon('document') . 'Información de la solicitud</h4>' . self::guide('solicitud', [
        'Valor solicitado' => 'Lo que pide el propietario. Si viene de una cotización, es el total de la cotización.',
        'Plazo solicitado' => 'Meses en que quiere pagar. Escríbelo según lo que pidió; no puede superar los meses que faltan para el fin del contrato, porque las cuotas se descuentan del canon.',
        'Destinación' => 'Para qué usará el dinero.',
        '¿Tiene créditos vigentes?' => 'El sistema propone Sí cuando tiene créditos aprobados aquí. Con Sí, su saldo se resta del cupo y sus cuotas se restan del ingreso disponible en cada fecha de pago. Con No, no descuenta nada.',
        'Otras obligaciones mensuales' => 'Lo que el propietario ya tiene comprometido cada mes y que no está en los descuentos del contrato ni en créditos de este sistema. Se resta del ingreso disponible para la cuota; no repitas descuentos.',
        'Probabilidad de que desocupen' => 'La sugiere el sistema con el seguimiento de renovación del contrato principal: no prórroga o terminación respondida dentro del término (renovación 0 %) o renovación menor de 50 % = Alta; de 50 % a 79 % = Media; 80 % o más, o "no salida" reportada = Baja. Puedes cambiarla según tu criterio. Baja: se respeta lo pedido con la tasa de referencia. Media: plazo hasta el fin del contrato con la tasa de referencia. Alta: máximo 3 meses con la tasa de riesgo.',
      ]) . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-4">'
      . $field('Fecha de solicitud', '<input class="' . $ui::INPUT . ' ' . self::READONLY . '" value="' . date('d/m/Y', (int) $credit['created_at']) . '" readonly>')
      . $field('Valor solicitado', $money('requested_amount', (float) ($credit['requested_amount'] ?? 0)))
      . $field('Plazo solicitado (meses)', '<input class="' . $inputClass . '" name="requested_term" type="number" min="1" max="60" placeholder="Escribe los meses" value="' . ((int) $credit['requested_term'] > 0 ? (int) $credit['requested_term'] : '') . '"' . $lock . '>')
      . $field('Destinación del crédito', $select('purpose', $purposeOptions))
      . $field('Probabilidad de que desocupen', $select('vacancy', $vacancyOptions))
      . $field('¿Tiene créditos vigentes?', $yesNo('has_credits', (bool) $analyst['has_credits'], '¿Tiene créditos vigentes?'))
      . $field('Otras obligaciones mensuales', $money('other_obligations', (float) ($analyst['other_obligations'] ?? 0)))
      . '</div>' . self::vacancyNote($ev) . '</section>'
      . '<div class="lg:!sp-col-span-2">' . self::disbursementSection($work, $canDecide) . '</div>'
      . '</div>')

      // 2. Estudio: ingreso y condiciones a la izquierda; a la derecha, las condiciones del crédito siempre a la vista,
      // el cupo, los botones de detalle (popups) y la política; debajo, las políticas y la tabla de amortización.
      . self::stageBlock('estudio', '2', 'Estudio', 'Ingreso, condiciones, políticas y cobertura; aquí se aprueba o se rechaza.', $active === 'estudio',
        '<div class="!sp-grid !sp-grid-cols-1 lg:!sp-grid-cols-12 !sp-gap-5 !sp-items-start">'
      // Columna de datos y entradas.
      . '<div class="lg:!sp-col-span-7 !sp-space-y-5">'

      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::icon('cash') . 'Ingreso del propietario</h4>' . self::guide('ingreso', [
        'Ingreso bruto (canon)' => 'Lo que paga el arrendatario cada mes. Si ya tuvo aumento, ajústalo: solo cambia este crédito, no el contrato.',
        'Descuentos' => 'Lo que se le descuenta al propietario cada mes antes de girarle: comisión de administración con IVA, garantía inmobiliaria (seguro de arrendamiento) y póliza de servicios públicos. Salen del contrato de mandato; sin mandato se estima un porcentaje del canon (Configuración). Si cambias el canon, la comisión y la garantía se recalculan en la misma proporción; la póliza de servicios no depende del canon. Después puedes corregir cualquiera a mano.',
        'Ingreso neto (INO)' => 'Canon menos descuentos: lo que realmente recibe el propietario y con lo que paga la cuota.',
      ]) . '<p class="' . self::NOTE . ' !sp-mb-3">' . self::e($work['income_source']) . '</p>'
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-4">' . $field('Ingreso bruto (canon)', $money('gross', $ev['gross'], ' data-owner-credit-base-gross="' . round((float) $defaultIncome['gross']) . '"')) . $deductions . '</div>'
      . ($editable ? '<p class="' . self::NOTE . ' !sp-mt-3">Puedes ajustar el canon (por ejemplo, si ya tuvo aumento) y los descuentos: solo cambian este crédito, no el contrato.</p>' : '')
      . self::otherIncome($ev) . '</section>'

      . '<section class="' . self::SECTION . ' !sp-border-service-yellow"><div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-3"><h4 class="' . self::H4 . ' !sp-mb-0">' . $ui::icon('edit') . 'Condiciones según el analista</h4>'
      . ($editable ? '<button type="button" class="' . $ui::SECONDARY . ' !sp-text-[10px]" data-owner-credit-use-suggested>' . $ui::icon('refresh', '!sp-w-3 !sp-h-3') . 'Usar condición sugerida</button>' : '') . '</div>'
      . self::guide('analista', [
        'Qué son' => 'Las condiciones que realmente se aprueban. Arrancan con la condición sugerida y las puedes ajustar.',
        'Valor a colocar' => 'El dinero que se presta.',
        'Plazo' => 'Número de cuotas mensuales.',
        'Tasa base N.M.V' => 'Tasa nominal mes vencido antes del descuento: el interés de cada mes sobre el saldo. Se sugiere la tasa de referencia (o la de riesgo, o la usura si la supera).',
        'Descuento según política' => 'Lo eliges tú, de 0 % a 5 % de a 0,5 %: se descuenta de la tasa base (1 % sobre 2,10 % = 2,079 %). Por defecto 0 %. Queda en el historial del crédito, en el documento interno y en la carta de aprobación.',
        'Tasa final' => 'Tasa base menos el descuento: la que se aprueba y con la que se calcula la cuota. Por debajo de la tasa mínima queda fuera de política; por encima de la usura no se puede aprobar.',
        'Cuota' => 'Fija, calculada como la función PAGO de Excel; se descuenta de los giros del canon.',
        'Fecha de desembolso' => 'Día en que se le entrega el dinero al propietario (por defecto hoy; cámbiala si se desembolsa otro día). Define el calendario: si es hasta el día 15, la primera cuota vence el 30 de ese mes; si es del 16 en adelante, el 30 del mes siguiente (en febrero, el último día). De ahí salen las fechas de la tabla, la cobertura de cada cuota y la fecha en que el crédito queda pagado.',
      ])
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-4">'
      . $field('Valor a colocar', $money('amount', $c['amount']))
      . $field('Plazo (meses)', '<input class="' . $inputClass . '" name="term" type="number" min="1" max="60" value="' . (int) $c['term'] . '"' . $lock . '>')
      . $field('Fecha de desembolso', '<input class="' . $inputClass . '" type="date" name="disbursed_at" value="' . date('Y-m-d', (int) ($work['disbursed_ts'] ?? 0) ?: time()) . '"' . $lock . '>')
      . $field('Tasa base N.M.V (%)', '<input class="' . $inputClass . '" name="rate" inputmode="decimal" value="' . self::e(number_format((float) ($c['base_rate'] ?? $c['rate']) * 100, 4, ',', '')) . '"' . $lock . '>')
      . $field('Descuento según política', $select('rate_discount', self::discountOptions((float) ($c['rate_discount'] ?? 0))))
      . $field('Tasa final N.M.V', '<input class="' . $ui::INPUT . ' ' . self::READONLY . ' !sp-font-bold" data-owner-credit-final-rate value="' . self::e(self::fine((float) $c['rate'])) . '" readonly tabindex="-1">')
      . '</div>' . $this->rateInfo($work, $editable) . '</section>'
      . '</div>'
      // Columna de resultados (se refresca al editar).
      . '<div class="lg:!sp-col-span-5 !sp-space-y-5" data-owner-credit-results>' . $this->results($work) . '</div>'
      . '</div>'
      . '<div data-owner-credit-results-below>' . $this->resultsBelow($work) . '</div>'

      . '<div data-owner-credit-schedule>' . $this->schedule($work) . '</div>'
      . ($credit['status'] === 'pendiente' ? $this->actions($credit, $canDecide, $canManage, $work['adjustments'] ?? [], $work) : $this->decisionSummary($credit, $work['adjustments'] ?? [])))

      // 3. Firma de documentos y 4. Respuesta: después de aprobar.
      . self::stageBlock('firma', '3', 'Firma de documentos', 'Pagaré en blanco y carta de instrucciones, firmados por el propietario después de aprobar.', $active === 'firma', self::promissorySection($work, $canDecide, $canManage))
      . self::stageBlock('respuesta', '4', 'Respuesta al propietario', 'Carta de aprobación, pagaré firmado y plan de pagos, al propietario y a los funcionarios configurados.', $active === 'respuesta', self::responseSection($work, $canDecide))
      . ($credit['status'] !== 'pendiente' ? $this->actions($credit, $canDecide, $canManage, [], $work, false) : '')
      . $this->history($work)
      . '</form>'
      . ($credit['status'] === 'aprobado' ? self::prepaymentForm($work) : '');
  }

  /**
   * Fechas fin de los contratos del propietario (OwnerCreditEndDates::rows), siempre a la vista mientras está
   * pendiente. `can_update` agrega el botón a los contratos que se pueden actualizar.
   * @param array{rows?:list<array<string,mixed>>,can_update?:bool} $info
   */
  private static function endDates(array $info): string
  {
    $rows = (array) ($info['rows'] ?? []);
    if ($rows === []) return '';
    $canUpdate = !empty($info['can_update']);
    $review = count(array_filter($rows, static fn(array $row): bool => (bool) $row['review']));
    $items = '';
    foreach ($rows as $row) {
      $tone = ['ok' => '!sp-text-emerald-700', 'salida' => '!sp-text-red-700'][$row['state']] ?? '!sp-text-amber-800';
      $items .= '<li class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-py-2 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0 !sp-text-[11px]" data-owner-credit-end-row="' . self::e($row['state']) . '"><span class="!sp-min-w-0 !sp-flex-1"><b class="!sp-block !sp-text-service-navy">Contrato #' . self::e($row['contrato']) . ($row['inmueble'] !== '' ? ' · Inmueble ' . self::e($row['inmueble']) : '') . ($row['main'] ? ' · principal' : '') . ' · fin ' . ($row['end'] !== '' ? OwnerCreditEndDates::dmy((string) $row['end']) : 'sin fecha') . '</b><span class="!sp-block ' . $tone . '">' . self::e($row['detail']) . '</span></span>'
        . ($canUpdate && $row['editable'] ? '<button type="button" class="' . UI::SECONDARY . '" data-owner-credit-end-date="' . (int) $row['id'] . '" data-contract="' . self::e($row['contrato']) . '" data-end="' . self::e($row['end']) . '">Actualizar fecha fin</button>' : '') . '</li>';
    }
    return '<section class="' . self::SECTION . ($review > 0 ? ' !sp-border-service-yellow' : '') . '" data-owner-credit-end-dates><h4 class="' . self::H4 . '">' . self::icon('clock') . 'Fechas fin de los contratos · ' . ($review > 0 ? $review . ' por revisar' : 'al día') . '</h4>'
      . '<p class="' . self::NOTE . ' !sp-mt-2">El plazo máximo y la cobertura se calculan con estas fechas. Si un contrato se renovó y su fecha quedó vieja, el crédito sale con menos plazo del que corresponde.' . ($canUpdate ? ' Aquí se guarda de una vez en el contrato, solo para alargarla porque se renovó. Para actualizar varios: Herramientas › Actualizar fechas fin.' : ' Para actualizarlas se necesita el permiso «Actualizar la fecha fin de contratos renovados».') . '</p>'
      . '<ul class="!sp-m-0 !sp-mt-2 !sp-p-0 !sp-list-none">' . $items . '</ul><p class="!sp-m-0 !sp-mt-2 !sp-text-[11px]" data-owner-credit-end-status role="status" aria-live="polite"></p></section>';
  }

  /**
   * Pestaña que se abre con el liquidador: la etapa en curso (pendiente: estudio; esperando firmas: firma; con la
   * respuesta lista, enviada o rechazado: respuesta). Anulado abre el estudio.
   * @param array<string,mixed> $work
   */
  private static function activeStage(array $work): string
  {
    return match ((string) ($work['stage'] ?? 'estudio')) {
      'firma' => 'firma',
      'respuesta', 'completo' => 'respuesta',
      default => 'estudio',
    };
  }

  /**
   * Barra de etapas: Solicitud → Estudio → Firma de documentos → Respuesta, con lo que pasó o falta en cada una. Son
   * pestañas: cada paso muestra solo el bloque de su etapa ($active es la que se ve al abrir).
   * @param array<string,mixed> $work
   */
  private static function stepper(array $work, string $active): string
  {
    $credit = $work['credit'];
    $status = (string) $credit['status'];
    $stage = (string) ($work['stage'] ?? 'estudio');
    $current = ['estudio' => 1, 'firma' => 2, 'respuesta' => 3, 'completo' => 4][$stage] ?? -1;
    $missing = (array) ($work['promissory']['missing'] ?? []);
    $sentAt = (int) ($credit['response_sent_at'] ?? 0);
    $date = static fn($ts): string => (int) $ts > 0 ? date('d/m/Y', (int) $ts) : '';
    $details = [
      'solicitud' => 'Registrada el ' . $date($credit['created_at']),
      'estudio' => match ($status) {
        'pendiente' => 'En estudio',
        'rechazado' => 'Rechazado el ' . $date($credit['decided_at']),
        'anulado' => 'Anulado',
        default => 'Aprobado el ' . $date($credit['decided_at']),
      },
      'firma' => match (true) {
        in_array($status, ['rechazado', 'anulado'], true) => 'No aplica',
        $status === 'pendiente' => 'Se envía al aprobar',
        $missing === [] => 'Firmado',
        empty($work['settings']['require_promissory']) => 'No exigido',
        default => 'Falta: ' . implode(', ', $missing),
      },
      'respuesta' => match (true) {
        $sentAt > 0 => 'Enviada el ' . $date($sentAt),
        $status === 'anulado' => 'No aplica',
        $stage === 'respuesta' => 'Lista para enviar',
        default => 'Pendiente',
      },
    ];
    $items = '';
    $index = 0;
    foreach (OwnerCreditService::STAGES as $key => $label) {
      $skipped = $key === 'firma' && in_array($status, ['rechazado', 'anulado'], true);
      $state = $status === 'anulado' && $index > 1 ? 'skip' : ($skipped ? 'skip' : ($index < $current ? 'done' : ($index === $current ? 'current' : 'todo')));
      $tone = ['done' => '!sp-border-emerald-200 !sp-bg-emerald-50/60', 'current' => '!sp-border-service-yellow !sp-bg-amber-50', 'todo' => '!sp-border-slate-200 !sp-bg-white', 'skip' => '!sp-border-slate-200 !sp-bg-slate-50 !sp-opacity-60'][$state];
      $dot = ['done' => '!sp-bg-emerald-600 !sp-text-white', 'current' => '!sp-bg-service-navy !sp-text-white', 'todo' => '!sp-bg-slate-200 !sp-text-service-muted', 'skip' => '!sp-bg-slate-200 !sp-text-service-muted'][$state];
      $selected = $key === $active;
      // Una etapa a la que aún no se llega (o que no aplica) no se puede abrir.
      $locked = in_array($state, ['todo', 'skip'], true) && !$selected;
      $items .= '<li class="!sp-min-w-0" role="presentation"><button type="button" role="tab" id="scm-owner-credit-tab-' . $key . '" aria-controls="scm-owner-credit-stage-' . $key . '" aria-selected="' . ($selected ? 'true' : 'false') . '"' . ($locked ? ' disabled aria-disabled="true" title="' . self::e($state === 'skip' ? 'No aplica para este crédito.' : 'Se habilita cuando el crédito llegue a esta etapa.') . '"' : '') . ' class="!sp-flex !sp-items-start !sp-gap-2 !sp-w-full !sp-h-full !sp-p-2.5 !sp-rounded-lg !sp-border !sp-border-solid ' . $tone . ($selected ? ' ' . self::TAB_SELECTED : '') . ' !sp-text-left !sp-font-sans ' . ($locked ? '!sp-cursor-not-allowed' : '!sp-cursor-pointer hover:!sp-border-service-yellow') . '" data-owner-credit-stage-go="' . $key . '" data-owner-credit-stage-state="' . $state . '"' . ($state === 'current' ? ' aria-current="step"' : '') . '>'
        . '<span class="!sp-flex !sp-items-center !sp-justify-center !sp-shrink-0 !sp-w-6 !sp-h-6 !sp-rounded-full ' . $dot . ' !sp-text-[10px] !sp-font-bold">' . ($state === 'done' ? UI::icon('check', '!sp-w-3 !sp-h-3') : (string) ($index + 1)) . '</span>'
        . '<span class="!sp-min-w-0"><b class="!sp-block !sp-text-[11px] !sp-text-service-navy">' . self::e($label) . '</b><span class="!sp-block !sp-text-[10px] !sp-text-service-muted !sp-break-words">' . self::e($details[$key]) . '</span></span></button></li>';
      $index++;
    }
    return '<nav aria-label="Etapas del crédito"><ol class="!sp-m-0 !sp-p-0 !sp-list-none !sp-grid !sp-grid-cols-2 lg:!sp-grid-cols-4 !sp-gap-2" role="tablist" data-owner-credit-stepper>' . $items . '</ol></nav>';
  }

  /** Panel de una etapa (pestaña del stepper) con su número y para qué sirve; solo se ve el de la pestaña elegida. */
  private static function stageBlock(string $key, string $number, string $title, string $hint, bool $active, string $content): string
  {
    return '<section class="!sp-rounded-2xl !sp-border !sp-border-solid !sp-border-slate-200 !sp-bg-slate-50/50" role="tabpanel" id="scm-owner-credit-stage-' . $key . '" aria-labelledby="scm-owner-credit-tab-' . $key . '" data-owner-credit-stage="' . $key . '"' . ($active ? '' : ' hidden') . '>'
      . '<header class="!sp-flex !sp-items-center !sp-gap-3 !sp-px-4 !sp-py-3">'
      . '<span class="!sp-flex !sp-items-center !sp-justify-center !sp-shrink-0 !sp-w-7 !sp-h-7 !sp-rounded-full !sp-bg-service-navy !sp-text-white !sp-text-xs !sp-font-bold">' . $number . '</span>'
      . '<span class="!sp-min-w-0 !sp-flex-1"><b class="!sp-block !sp-text-sm !sp-text-service-navy">' . self::e($title) . '</b><span class="!sp-block !sp-text-[10px] !sp-text-service-muted">' . self::e($hint) . '</span></span></header>'
      . '<div class="!sp-px-3 sm:!sp-px-4 !sp-pb-4 !sp-space-y-5">' . $content . '</div></section>';
  }

  /**
   * 4. Respuesta: los documentos que recibe el propietario (carta de aprobación, pagaré firmado y plan de pagos),
   * a quién se enviaron y el botón para enviarla o reenviarla.
   * @param array<string,mixed> $work
   */
  private static function responseSection(array $work, bool $canDecide): string
  {
    $ui = UI::class;
    $credit = $work['credit'];
    $status = (string) $credit['status'];
    $stage = (string) ($work['stage'] ?? '');
    $response = is_array($work['response'] ?? null) ? $work['response'] : null;
    $sentAt = (int) ($credit['response_sent_at'] ?? 0);
    $note = static fn(string $text): string => '<section class="' . self::SECTION . '"><p class="' . self::NOTE . '">' . self::e($text) . '</p></section>';
    if ($status === 'pendiente') return $note('Al aprobar se le envía el pagaré para firmar a quien no lo tenga firmado. Cuando quede firmado se envía la respuesta: carta de aprobación, pagaré firmado y condiciones con el plan de pagos, al propietario y a los funcionarios de Notificaciones internas › Documentos del crédito aprobado.');
    if ($status === 'anulado') return $note('Crédito anulado: no se envía respuesta.');
    $queued = (array) ($response['queued'] ?? []);
    $delivery = $sentAt > 0
      ? 'Enviada el ' . date('d/m/Y g:i a', $sentAt) . ((string) ($response['by'] ?? '') !== '' ? ' por ' . $response['by'] : '') . ': propietario ' . (int) ($queued['email'] ?? 0) . ' correo(s) y ' . (int) ($queued['whatsapp'] ?? 0) . ' WhatsApp'
        . (isset($queued['internal']) ? '; funcionarios ' . (int) $queued['internal'] . ' correo(s) y ' . (int) ($queued['internal_whatsapp'] ?? 0) . ' WhatsApp' : '') . '.'
      : '';
    if ($status === 'rechazado') return $note('La respuesta de no aprobación se envió al decidir. Al propietario no se le escribe el motivo: solo lo ven los funcionarios. ' . $delivery);

    $missing = (array) ($work['promissory']['missing'] ?? []);
    $link = static fn(string $attr, string $label): string => '<button type="button" class="!sp-p-0 !sp-border-0 !sp-bg-transparent !sp-text-[10px] !sp-font-semibold !sp-text-service-blue !sp-cursor-pointer" ' . $attr . '>' . self::e($label) . '</button>';
    $row = static fn(string $title, string $detail, string $action): string => '<li class="!sp-flex !sp-gap-3 !sp-items-start !sp-justify-between !sp-py-2 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0 !sp-text-[11px]"><span class="!sp-min-w-0"><b class="!sp-block !sp-text-service-navy">' . self::e($title) . '</b><span class="!sp-block !sp-text-service-muted">' . self::e($detail) . '</span></span>' . $action . '</li>';
    $rows = $row('Carta de aprobación', 'Condiciones aprobadas, forma de pago y firma de ' . ((string) $credit['decided_by_name'] ?: 'quien aprobó') . '.', $link('data-owner-credit-document="carta"', 'Ver carta'));
    foreach ((array) ($work['promissory']['owners'] ?? []) as $owner) {
      if (!$owner['required']) continue;
      $rows .= $row('Pagaré y carta de instrucciones · ' . $owner['name'], $owner['status'] === 'firmado' ? 'Firmado el ' . date('d/m/Y', (int) $owner['signed_at']) . ' · ' . $owner['number'] . '.' : 'Pendiente de firma.',
        $owner['status'] === 'firmado' ? $link('data-owner-credit-document-promissory="' . (int) $owner['promissory_id'] . '" data-number="' . self::e($owner['number']) . '"', 'Ver pagaré') : '');
    }
    $rows .= $row('Condiciones y plan de pagos', 'Condiciones aprobadas y tabla de amortización completa.', $link('data-owner-credit-document="plan"', 'Ver plan de pagos'));
    $wait = $stage === 'firma' ? 'Se envía automáticamente cuando firme el pagaré: falta ' . implode(', ', $missing) . '.' : '';
    $button = $canDecide && $status === 'aprobado' && $stage !== 'firma'
      ? '<button type="button" class="' . ($sentAt > 0 ? $ui::SECONDARY : $ui::PRIMARY) . ' !sp-ml-auto" data-owner-credit-response-send="' . ($sentAt > 0 ? 'reenviar' : 'enviar') . '">' . $ui::icon('document', '!sp-w-3.5 !sp-h-3.5') . ($sentAt > 0 ? 'Reenviar respuesta' : 'Enviar respuesta') . '</button>'
      : '';
    return '<section class="' . self::SECTION . '" data-owner-credit-response><div class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-1"><h4 class="' . self::H4 . ' !sp-mb-0">' . self::icon('shield') . 'Documentos de la respuesta</h4>'
      . ($sentAt > 0 ? '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-emerald-700">Enviada</span>' : '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-amber-800">Sin enviar</span>') . '</div>'
      . self::guide('respuesta', [
        'Qué recibe el propietario' => 'Un correo con la carta de aprobación, el pagaré y la carta de instrucciones firmados y las condiciones con el plan de pagos adjuntos. Por WhatsApp llega un mensaje por documento, porque cada plantilla con documento lleva un solo PDF.',
        'Funcionarios' => 'Los de Notificaciones internas › Créditos a propietarios › Documentos del crédito aprobado (la misma lista para los tres tipos de crédito) reciben el correo con los mismos adjuntos y, si está activo en Configuración, los WhatsApp.',
        'Cuándo sale' => 'Sola, cuando el propietario firma el pagaré (o al aprobar si ya lo tenía firmado). También se puede enviar o reenviar desde aquí.',
      ])
      . '<ul class="!sp-m-0 !sp-p-0 !sp-list-none">' . $rows . '</ul>'
      . ($delivery !== '' ? '<p class="' . self::NOTE . ' !sp-mt-2">' . self::e($delivery) . '</p>' : '')
      . ($wait !== '' ? '<p class="' . self::NOTE . ' !sp-mt-2 !sp-text-amber-800">' . self::e($wait) . '</p>' : '')
      . ($button !== '' ? '<div class="!sp-flex !sp-mt-3">' . $button . '</div>' : '')
      . '<p class="!sp-m-0 !sp-mt-2 !sp-text-[11px]" data-owner-credit-response-status role="status" aria-live="polite"></p></section>';
  }

  /**
   * Columna derecha del estudio, que se refresca al editar: avisos, condiciones del crédito (siempre a la vista), cupo,
   * botones de detalle (condición sugerida, cobertura, plan de descuento y cambios, que abren un popup) y política.
   * @param array<string,mixed> $work
   */
  public function results(array $work): string
  {
    $ev = $work['evaluation'];
    $s = $ev['suggested'];
    $endChanged = (int) ($work['contract']['fin_saved_ts'] ?? 0) !== (int) ($work['contract']['fin_ts'] ?? 0);
    $termError = (string) ($work['term_error'] ?? '');
    $others = $ev['other_contracts'] ?? [];
    $where = $this->canConfigure ? 'aquí, debajo de Condiciones según el analista, o en Configuración' : 'en Configuración (pídelo a quien configura créditos)';
    // Con la usura de otro periodo no se puede aprobar: se avisa mientras el crédito está en estudio.
    $stale = $work['credit']['status'] === 'pendiente' ? (string) ($work['usury_stale'] ?? '') : '';
    return ($stale !== '' ? self::alert($stale, 'bad') : '')
      . ($termError !== '' ? self::alert($termError, 'bad') : '')
      . (($usury = self::usuryWarning((float) $work['settings']['reference_rate'], (float) $ev['usury_monthly_legal'], $where)) !== '' ? self::alert($usury, 'bad') : '')
      . self::summary($work)
      . self::preapproval($work)
      . ($endChanged ? self::alert('Estás calculando con la fecha fin ' . date('d/m/Y', (int) $work['contract']['fin_ts']) . '. Se guardará en el contrato al aprobar o rechazar el crédito.', 'info') : '')
      . self::details($work)
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::icon('chart') . 'Política de créditos</h4>' . self::guide('politica', [
        'Valor máximo a prestar' => 'Tope = ingreso neto de todos los contratos del propietario × los meses de política (Configuración, hoy ' . (int) $work['settings']['income_months'] . ').',
        'Plazo máximo por vigencia' => 'Meses de vigencia que le quedan al contrato más largo del propietario menos el margen de Configuración (hoy ' . (int) ($work['settings']['term_margin_months'] ?? 2) . ' meses): n − 2. Es un límite: la cobertura de pago decide cuántas se pueden pagar.',
        'Mayor plazo con cobertura' => 'El plazo más largo, hasta el máximo por vigencia, en el que todas las cuotas del valor solicitado (a la tasa de referencia) tienen ingreso disponible.',
        'Tasa mínima' => 'Tasa de referencia menos el descuento máximo de Configuración: lo más bajo que puedes aprobar dentro de política.',
        'Cuota de política' => 'La cuota si se prestara el valor máximo al plazo máximo.',
        'Meses / valor que excede' => 'Diferencia entre la política y lo pedido; en rojo cuando lo pedido la supera.',
        'Tasa para el riesgo' => 'Solo cuando lo pedido supera el valor máximo: cobra la usura mensual sobre la parte que excede. Si lo pedido cabe en el tope, no aplica.',
      ]) . '<div class="!sp-grid !sp-grid-cols-2 !sp-gap-3">'
      . self::tile($others !== [] ? 'Ingreso neto de este contrato' : 'Ingreso neto (INO)', self::money($ev['net_income']), 'key')
      . self::shareTiles($ev)
      . ($others !== [] ? self::tile('Ingreso neto total (' . (count($others) + 1) . ' contratos)', self::money($ev['total_net_income']), 'key') : '')
      . self::tile('Valor máximo a prestar', self::money($ev['max_amount']), 'key')
      . self::tile('Plazo máximo por vigencia', (int) ($ev['term_limit'] ?? $ev['max_months']) . ' meses')
      . self::tile('Mayor plazo con cobertura', (int) $ev['max_months'] > 0 ? (int) $ev['max_months'] . ' meses' : 'Ninguno', (int) $ev['max_months'] > 0 ? '' : 'bad')
      . self::tile('Tasa mínima (descuento máximo)', self::percent($ev['policy_rate']))
      . self::tile('Cuota de política', self::money($ev['policy_payment']))
      . self::tile('Tasa para el riesgo', ($ev['risk_applies'] ?? true) ? self::percent($ev['risk_rate']) : 'No aplica')
      . self::tile('Meses que excede', (string) $ev['exceed_months'], $ev['exceed_months'] < 0 ? 'bad' : '')
      . self::tile('Valor que excede', self::money($ev['exceed_amount'], true), $ev['exceed_amount'] < 0 ? 'bad' : '')
      . '</div><p class="' . self::NOTE . ' !sp-mt-3">Plazo máximo por vigencia: ' . self::e(OwnerCreditService::termBasis($ev)) . '.</p>'
      . ($others !== [] ? '<ul class="!sp-m-0 !sp-mt-2 !sp-pl-4 !sp-text-[10px] !sp-text-service-muted">' . implode('', array_map(static fn(array $row): string => '<li>Contrato #' . self::e($row['contrato']) . ' · SIMI ' . self::e($row['inmueble']) . ' · ingreso neto ' . self::money((float) ($row['net_total'] ?? $row['net_income']))
        . ((float) ($row['share'] ?? 1.0) < 0.9999 ? ' · participación ' . self::e(ContractCoOwners::percentLabel((float) $row['share'])) . ((string) ($row['share_source'] ?? '') === 'partes_iguales' ? ' (partes iguales)' : '') . ' = ' . self::money((float) $row['net_income']) : '')
        . ' · ' . (int) $row['max_months'] . ' meses de vigencia</li>', $others)) . '</ul>' : '')
      . '</section>';
  }

  /**
   * Debajo del estudio, a todo el ancho: las políticas (lista a dos columnas). Se refresca junto con results().
   * @param array<string,mixed> $work
   */
  public function resultsBelow(array $work): string
  {
    $ui = UI::class;
    $policies = '';
    foreach ($work['policies'] as $policy) {
      $policies .= '<li class="!sp-flex !sp-gap-2.5 !sp-items-start !sp-py-2.5 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0">'
        . '<span class="!sp-mt-0.5 !sp-flex !sp-items-center !sp-justify-center !sp-w-5 !sp-h-5 !sp-rounded-full ' . ($policy['ok'] ? '!sp-bg-emerald-50 !sp-text-emerald-600' : '!sp-bg-red-50 !sp-text-red-600') . '">' . $ui::icon($policy['ok'] ? 'check' : 'close', '!sp-w-3 !sp-h-3') . '</span>'
        . '<span class="!sp-min-w-0"><b class="!sp-block !sp-text-[11px] ' . ($policy['ok'] ? '!sp-text-service-navy' : '!sp-text-red-700') . '">' . self::e($policy['label']) . '</b><span class="!sp-block !sp-text-[10px] !sp-text-service-muted">' . self::e($policy['detail']) . '</span></span></li>';
    }
    return '<section class="' . self::SECTION . '"' . (self::needsNote($work) ? ' data-owner-credit-needs-note' : '') . '><div class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-1"><h4 class="' . self::H4 . ' !sp-mb-0">' . self::icon('shield') . 'Políticas</h4>'
      . ($work['policies_ok'] ? '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-emerald-700">Cumple todas</span>' : '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-red-700">Incumple políticas</span>') . '</div>'
      . self::guide('politicas', [
        'Requisitos' => 'Contrato activo y no próximo a vencer, plazo dentro de la vigencia, sin siniestro, valor dentro del cupo disponible (tope menos el saldo de sus créditos vigentes), valor dentro del tope, tasa bajo la usura y cuota con cobertura en todas las fechas.',
        'Cobertura' => 'Si ningún plazo cubre todas las cuotas con el valor, no se puede aprobar ni con justificación: hay que bajar el valor.',
        'Si alguna está en rojo' => 'Puedes aprobar igual, pero con justificación: el crédito queda marcado "Fuera de política" y la razón queda en el historial.',
      ])
      . '<ul class="!sp-m-0 !sp-p-0 !sp-list-none lg:!sp-grid lg:!sp-grid-cols-2 lg:!sp-gap-x-6">' . $policies . '</ul>'
      . ($work['policies_ok'] ? '' : '<p class="' . self::NOTE . ' !sp-mt-2">Para aprobar fuera de política escribe la justificación al final; quedará en el historial.</p>')
      . '</section>';
  }

  /**
   * Condiciones del crédito siempre a la vista (se recalculan al editar, con el descuento): valor, plazo, tasa final,
   * cuota, intereses, total y las fechas de desembolso y de las cuotas.
   * @param array<string,mixed> $work
   */
  private static function summary(array $work): string
  {
    $c = $work['conditions'];
    $date = static fn(int $ts): string => $ts > 0 ? date('d/m/Y', $ts) : '—';
    $discount = (float) ($c['rate_discount'] ?? 0);
    return '<section class="' . self::SECTION . ' !sp-border-service-yellow" data-owner-credit-summary><h4 class="' . self::H4 . '">' . self::icon('cash') . 'Condiciones del crédito</h4>'
      . '<div class="!sp-grid !sp-grid-cols-2 sm:!sp-grid-cols-3 !sp-gap-3">'
      . self::tile('Valor a colocar', self::money($c['amount']), 'key')
      . self::tile('Plazo', (int) $c['term'] . ((int) $c['term'] === 1 ? ' cuota' : ' cuotas'))
      . self::tile('Tasa final N.M.V', self::e(self::fine((float) $c['rate'])))
      . self::tile('Cuota mensual', self::money($c['payment']), 'key')
      . self::tile('Total intereses', self::money($c['total_interest']))
      . self::tile('Total a pagar', self::money((float) $c['amount'] + (float) $c['total_interest']), 'key')
      . '</div><p class="' . self::NOTE . ' !sp-mt-3">' . self::e(($discount > 0 ? 'Descuento según política: ' . OwnerCreditService::discountText($discount, (float) $c['base_rate'], (float) $c['rate']) : 'Sin descuento según política') . '. '
        . 'Desembolso ' . $date((int) ($work['disbursed_ts'] ?? 0)) . ' · primera cuota ' . $date((int) ($work['first_payment_ts'] ?? 0)) . ' · última cuota ' . $date((int) ($work['last_payment_ts'] ?? 0)) . '.') . '</p></section>';
  }

  /**
   * Botones de detalle con su estado (condición sugerida, cobertura de pago, plan de descuento y cambios frente al
   * sistema); cada uno abre su bloque en un popup dentro del liquidador.
   * @param array<string,mixed> $work
   */
  private static function details(array $work): string
  {
    $ev = $work['evaluation'];
    $s = $ev['suggested'];
    $empty = static fn(string $title, string $text): string => '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::e($title) . '</h4><p class="' . self::NOTE . '">' . self::e($text) . '</p></section>';
    $suggested = '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::icon('target') . 'Condición sugerida · probabilidad ' . self::e($ev['vacancy']) . '</h4>'
      . self::guide('sugerida', [
        'Qué es' => 'La propuesta automática del simulador según la probabilidad de desocupación elegida. Úsala con "Usar condición sugerida" o ajusta las condiciones del analista.',
      ])
      . '<div class="!sp-grid !sp-grid-cols-2 !sp-gap-3" data-owner-credit-suggested data-amount="' . round((float) $s['amount']) . '" data-term="' . (int) $s['term'] . '" data-rate="' . self::e(number_format($s['rate'] * 100, 4, ',', '')) . '">'
      . self::tile('Plazo', $s['term'] . ' meses') . self::tile('Tasa', self::percent($s['rate']))
      . self::tile('Valor a colocar', self::money($s['amount'])) . self::tile('Cuota mensual', self::money($s['payment']), 'key')
      . '</div>' . (!empty($s['rate_capped']) ? '<p class="' . self::NOTE . ' !sp-mt-2">La tasa de esta condición superaba la usura; se sugiere la usura mes vencido (' . self::percent($ev['usury_monthly_legal']) . ').</p>' : '')
      . (!empty($s['uncovered']) ? '<p class="' . self::NOTE . ' !sp-mt-2 !sp-text-red-700">Con este valor ningún plazo tiene cobertura en todas sus cuotas: baja el valor.</p>' : '') . '</section>';
    $coverage = self::coverage($work);
    $covered = (bool) ($ev['coverage']['ok'] ?? false);
    $plan = self::discountPlan($work);
    $contracts = [];
    $direct = false;
    foreach ($work['discount_plan'] ?? [] as $segment) {
      foreach ($segment['parts'] as $part) $contracts['#' . $part['contrato']] = true;
      if ((float) $segment['direct'] >= 0.5) $direct = true;
    }
    $items = [
      'sugerida' => ['Condición sugerida', 'Probabilidad ' . $ev['vacancy'] . ' · ' . (int) $s['term'] . ' meses · cuota ' . self::money($s['payment']), !empty($s['uncovered']) ? 'bad' : '', $suggested],
      'cobertura' => ['Cobertura de pago', $coverage === '' ? 'Indica valor y plazo' : ($covered ? 'Con cobertura en todas las cuotas' : 'Sin cobertura'), $coverage !== '' && !$covered ? 'bad' : '', $coverage ?: $empty('Cobertura de pago', 'Indica el valor y el plazo para revisar la cobertura de cada cuota.')],
      'plan' => ['Plan de descuento por contrato', $plan === '' ? 'Indica valor y plazo' : 'Contrato ' . implode(', ', array_keys($contracts)) . ($direct ? ' · con pago directo' : ''), $direct ? 'bad' : '', $plan ?: $empty('Plan de descuento por contrato', 'Indica el valor y el plazo para ver de qué contrato se descuenta cada cuota.')],
    ];
    // Los cambios se revisan antes de decidir; decidido, quedan en el resumen de la decisión.
    if ($work['credit']['status'] === 'pendiente') {
      $count = count($work['adjustments'] ?? []);
      $items['cambios'] = ['Cambios frente al sistema', $count === 0 ? 'Sin cambios' : $count . ($count === 1 ? ' cambio' : ' cambios'), '', self::adjustments($work['adjustments'] ?? [], true)];
    }
    $buttons = '';
    $dialogs = '';
    foreach ($items as $key => [$title, $detail, $tone, $content]) {
      $buttons .= '<button type="button" class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-2 !sp-w-full !sp-p-3 !sp-rounded-lg !sp-border !sp-border-solid ' . ($tone === 'bad' ? '!sp-border-red-200 !sp-bg-red-50/60' : '!sp-border-slate-200 !sp-bg-white') . ' !sp-text-left !sp-font-sans !sp-cursor-pointer hover:!sp-border-service-yellow" data-owner-credit-dialog-open="' . $key . '" aria-haspopup="dialog">'
        . '<span class="!sp-min-w-0"><b class="!sp-block !sp-text-[11px] !sp-text-service-navy">' . self::e($title) . '</b><span class="!sp-block !sp-text-[10px] ' . ($tone === 'bad' ? '!sp-text-red-700 !sp-font-semibold' : '!sp-text-service-muted') . '">' . self::e($detail) . '</span></span>'
        . '<span class="!sp-shrink-0 !sp-text-[10px] !sp-font-semibold !sp-text-service-blue">Ver</span></button>';
      $dialogs .= '<div class="!sp-fixed !sp-inset-0 !sp-z-50 !sp-overflow-y-auto !sp-bg-slate-900/40 !sp-p-4" data-owner-credit-dialog="' . $key . '" role="dialog" aria-modal="true" aria-label="' . self::e($title) . '" hidden>'
        . '<div class="!sp-relative !sp-mx-auto !sp-my-8 !sp-w-full !sp-max-w-3xl">'
        . '<button type="button" class="!sp-absolute !sp-top-3 !sp-right-3 !sp-z-10 !sp-flex !sp-items-center !sp-justify-center !sp-w-8 !sp-h-8 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-service-navy !sp-text-lg !sp-cursor-pointer hover:!sp-bg-slate-50" data-owner-credit-dialog-close aria-label="Cerrar">&times;</button>'
        . $content . '</div></div>';
    }
    return '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::icon('target') . 'Detalle del cálculo</h4>'
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 !sp-gap-2">' . $buttons . '</div></section>' . $dialogs;
  }

  /**
   * Debajo de las condiciones: semáforo de la tasa, tasa de referencia y usura vigente con su fecha. Quien decide puede
   * volver a consultar la usura; quien configura créditos cambia la tasa de referencia en el campo y se guarda sola.
   * @param array<string,mixed> $work
   */
  private function rateInfo(array $work, bool $editable): string
  {
    $ui = UI::class;
    $settings = $work['settings'];
    $usuryMonthly = (float) ($work['evaluation']['usury_monthly_legal'] ?? 0);
    $synced = (int) ($settings['usury_synced_at'] ?? 0);
    $text = 'Tasa de referencia <b class="!sp-text-service-navy">' . self::e(self::fine((float) $settings['reference_rate'])) . '</b> N.M.V · Usura <b class="!sp-text-service-navy">' . self::e(self::percent((float) $settings['usury_annual'])) . ' E.A.</b> ('
      . self::e(self::fine($usuryMonthly)) . ' mensual)' . self::e(OwnerCreditService::usuryPeriod($settings))
      . (!empty($settings['usury_auto']) ? ($synced > 0 ? ' · consultada el ' . date('d/m/Y g:i a', $synced) : '') : ' · usura manual (Configuración)') . '.';
    $actions = '';
    if ($editable) {
      $actions .= !empty($settings['usury_auto']) ? '<button type="button" class="' . $ui::SECONDARY . ' !sp-text-[10px]" data-owner-credit-rate-action="usury">' . $ui::icon('refresh', '!sp-w-3 !sp-h-3') . 'Actualizar usura</button>' : '';
      if ($this->canConfigure) {
        $actions .= '<label class="!sp-flex !sp-items-center !sp-gap-2 !sp-text-[10px] !sp-text-service-muted">Tasa de referencia (%)'
          . '<input class="' . $ui::INPUT . ' !sp-h-8 !sp-w-24 !sp-bg-white" name="reference_rate" inputmode="decimal" value="' . self::e(number_format((float) $settings['reference_rate'] * 100, 4, ',', '')) . '" aria-label="Nueva tasa de referencia N.M.V" data-owner-credit-reference-rate></label>';
      }
    }
    // Solo mientras se estudia: un crédito ya decidido conserva sus condiciones aunque la usura cambie.
    $state = OwnerCreditUsuryRate::status($settings);
    $badge = $editable ? '<p class="!sp-m-0 !sp-mb-2 !sp-flex !sp-flex-wrap !sp-items-center !sp-gap-2 !sp-text-[11px]" data-owner-credit-rate-state="' . ($state['ok'] ? 'ok' : 'bad') . '">'
      . '<span class="!sp-rounded-full !sp-border !sp-border-solid !sp-px-2 !sp-py-0.5 !sp-font-bold ' . ($state['ok'] ? '!sp-bg-emerald-50 !sp-text-emerald-700 !sp-border-emerald-200' : '!sp-bg-red-50 !sp-text-red-700 !sp-border-red-200') . '">' . self::e($state['label']) . '</span>'
      . '<span class="' . ($state['ok'] ? '!sp-text-emerald-700' : '!sp-text-red-700 !sp-font-semibold') . '">' . self::e($state['detail']) . '</span></p>' : '';
    return '<div class="!sp-mt-4 !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200 !sp-bg-slate-50 !sp-p-3" data-owner-credit-rates>'
      . $badge . '<p class="' . self::NOTE . '">' . $text . '</p>'
      . ((string) ($settings['usury_sync_error'] ?? '') !== '' ? '<p class="' . self::NOTE . ' !sp-mt-1 !sp-text-red-700">No se pudo actualizar la usura: ' . self::e($settings['usury_sync_error']) . ' Se usa la última tasa guardada.</p>' : '')
      . ($actions !== '' ? '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-2 !sp-mt-2">' . $actions . '</div>' : '')
      . '<p class="!sp-m-0 !sp-mt-1 !sp-text-[11px]" data-owner-credit-rates-status role="status" aria-live="polite"></p></div>';
  }

  /** Opciones del descuento según política: 0 % a 5 %, de a 0,5 %. */
  private static function discountOptions(float $selected): string
  {
    $options = '';
    foreach (OwnerCreditService::rateDiscounts() as $discount) {
      $options .= '<option value="' . self::e(number_format($discount * 100, 2, '.', '')) . '"' . (abs($discount - $selected) < 1e-9 ? ' selected' : '') . '>' . self::e(OwnerCreditService::discountLabel($discount)) . '</option>';
    }
    return $options;
  }

  /** Tasa con 4 decimales: "2,0882 %". */
  private static function fine(float $rate): string
  {
    return number_format($rate * 100, 4, ',', '.') . ' %';
  }

  /**
   * De qué contrato se descuenta cada cuota. El crédito es de la persona: si un contrato termina, su parte pasa a los
   * demás; lo que ninguno cubre lo paga el propietario directo.
   * @param array<string,mixed> $work
   */
  private static function discountPlan(array $work): string
  {
    $plan = $work['discount_plan'] ?? [];
    if ($plan === []) return '';
    $money = static fn(float $value): string => self::money($value);
    $rows = '';
    foreach ($plan as $segment) {
      $range = $segment['from'] === $segment['to'] ? 'Cuota ' . $segment['from'] : 'Cuotas ' . $segment['from'] . '–' . $segment['to'];
      $parts = implode('', array_map(static fn(array $part): string => '<span class="!sp-block">Contrato #' . self::e($part['contrato']) . ' <b class="!sp-text-service-navy">' . $money((float) $part['amount']) . '</b></span>', $segment['parts']));
      if ($segment['direct'] >= 0.5) $parts .= '<span class="!sp-block !sp-font-semibold !sp-text-red-700">Pago directo del propietario ' . $money((float) $segment['direct']) . '</span>';
      $rows .= '<li class="!sp-flex !sp-gap-3 !sp-justify-between !sp-py-2 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0 !sp-text-[11px]"><b class="!sp-whitespace-nowrap">' . $range . '</b><span class="!sp-text-right !sp-text-service-muted">' . $parts . '</span></li>';
    }
    $dates = 'Desembolso ' . date('d/m/Y', (int) $work['disbursed_ts']) . ' · primera cuota ' . date('d/m/Y', (int) $work['first_payment_ts']) . ((int) $work['last_payment_ts'] > 0 ? ' · última cuota ' . date('d/m/Y', (int) $work['last_payment_ts']) : '') . '.';
    return '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::icon('building') . 'Plan de descuento por contrato</h4>'
      . self::guide('plan', [
        'Qué es' => 'De qué giro se descuenta cada cuota. Se prefiere un solo contrato; si ninguno alcanza solo, la cuota se reparte en proporción al ingreso neto de cada contrato.',
        'Si un contrato termina' => 'Deja de cubrir cuotas y su parte pasa a los demás contratos. Si ninguno queda vigente, el propietario paga directo.',
        'Fin del crédito' => 'Queda pagado automáticamente cuando vence la última cuota.',
      ])
      . '<ul class="!sp-m-0 !sp-p-0 !sp-list-none">' . $rows . '</ul><p class="' . self::NOTE . ' !sp-mt-2">' . self::e($dates) . '</p></section>';
  }

  /** @param array<string,mixed> $work */
  public function schedule(array $work): string
  {
    $c = $work['conditions'];
    $th = '!sp-text-right !sp-text-[9px] !sp-uppercase !sp-tracking-wide !sp-font-bold !sp-text-service-muted !sp-px-3 !sp-py-3 !sp-border-x-0 !sp-border-y !sp-border-solid !sp-border-slate-200 first:!sp-text-left';
    $td = '!sp-text-right !sp-px-3 !sp-py-2.5 !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-100 first:!sp-text-left';
    $rows = '';
    foreach ($work['schedule'] as $line) {
      $rows .= '<tr><td class="' . $td . ' !sp-font-semibold">' . $line['mes'] . '</td><td class="' . $td . '">' . ((int) ($line['fecha'] ?? 0) > 0 ? date('d/m/Y', (int) $line['fecha']) : '') . '</td><td class="' . $td . '">' . self::money($line['saldo_inicial']) . '</td><td class="' . $td . ' !sp-font-semibold">' . self::money($line['cuota']) . '</td><td class="' . $td . '">' . self::money($line['interes']) . '</td><td class="' . $td . '">' . self::money($line['abono']) . '</td><td class="' . $td . '">' . self::money($line['saldo']) . '</td></tr>';
    }
    $head = '';
    foreach (['Mes', 'Fecha', 'Saldo de capital', 'Cuota', 'Intereses', 'Abono a capital', 'Saldo'] as $label) $head .= '<th class="' . $th . '">' . $label . '</th>';
    return '<section class="' . self::SECTION . '"><div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3 !sp-mb-3"><h4 class="' . self::H4 . ' !sp-mb-0">' . UI::icon('calendar') . 'Tabla de amortización</h4>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-gap-2">'
      . '<span class="!sp-px-2.5 !sp-py-1 !sp-rounded-full !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200 !sp-text-[10px]">Cuota <b>' . self::money($c['payment']) . '</b></span>'
      . '<span class="!sp-px-2.5 !sp-py-1 !sp-rounded-full !sp-bg-slate-100 !sp-text-[10px]">Intereses <b>' . self::money($c['total_interest']) . '</b></span>'
      . '<span class="!sp-px-2.5 !sp-py-1 !sp-rounded-full !sp-bg-slate-100 !sp-text-[10px]">Total a pagar <b>' . self::money($c['amount'] + $c['total_interest']) . '</b></span></div></div>'
      . self::guide('tabla', [
        'Cómo leerla' => 'Cada fila es un mes. La cuota se divide en intereses (saldo × tasa) y abono a capital; el saldo baja hasta $0. La cuota se descuenta del giro del canon al propietario.',
      ])
      . ($rows === '' ? '<p class="' . self::NOTE . '">Indica valor y plazo para ver la tabla.</p>' : '<div class="!sp-overflow-x-auto !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200"><table class="!sp-w-full !sp-border-collapse !sp-text-[11px] !sp-text-service-navy !sp-min-w-[560px]"><thead class="!sp-bg-slate-50"><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></div>')
      . '</section>';
  }

  /** Si otro crédito sigue vigente o ya se pagó: el saldo sale de las cuotas vencidas, no de lo descontado en SIMI. @param array<string,mixed> $row */
  private static function creditProgress(array $row): string
  {
    if ($row['status'] === 'pagado') return '<span class="!sp-w-full !sp-text-[10px] !sp-font-semibold !sp-text-emerald-700">Pagado · ' . (int) $row['approved_term'] . ' de ' . (int) $row['approved_term'] . ' cuotas vencidas</span>';
    if ($row['status'] !== 'aprobado') return '';
    return '<span class="!sp-w-full !sp-text-[10px] !sp-font-semibold !sp-text-amber-800">Vigente · saldo ' . self::money((float) $row['balance']) . ' · ' . (int) $row['installments_due'] . ' de ' . (int) $row['approved_term'] . ' cuotas vencidas</span>';
  }

  /** @param array<string,mixed> $work */
  private function history(array $work): string
  {
    $item = '!sp-py-2 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0 !sp-text-[11px]';
    $others = '';
    foreach ($work['other_credits'] as $row) {
      $others .= '<li class="' . $item . ' !sp-flex !sp-flex-wrap !sp-items-center !sp-gap-2"><b>#' . (int) $row['id'] . '</b> Contrato ' . self::e($row['contract_code']) . ' ' . self::status((string) $row['status']) . ' <span class="!sp-text-service-muted">' . self::money((float) ($row['approved_amount'] ?? 0) ?: (float) $row['requested_amount']) . ' · ' . date('d/m/Y', (int) $row['created_at']) . '</span>' . self::creditProgress($row) . '</li>';
    }
    $labels = ['solicitado' => 'Solicitud registrada', 'reabierto' => 'Solicitud reabierta', 'aprobado' => 'Aprobado', 'rechazado' => 'Rechazado', 'pagado' => 'Marcado como pagado', 'anulado' => 'Anulado', 'fecha_fin' => 'Fecha fin del contrato corregida', 'beneficiario' => 'Beneficiario cambiado', 'contrato_principal' => 'Contrato principal cambiado', 'pagare_firmantes' => 'Firmantes del pagaré', 'pagare_enviado' => 'Pagaré enviado para firmar', 'pagare_anulado' => 'Pagaré anulado', 'pagare_contacto' => 'Contacto para firmar cambiado', 'cuenta_giro' => 'Cuenta para el giro', 'respuesta_enviada' => 'Respuesta enviada', 'contabilidad' => 'Ingresado a contabilidad', 'contabilidad_quitada' => 'Marca de contabilidad quitada', 'plazo' => 'Plazo solicitado cambiado', 'valor' => 'Valor solicitado cambiado', 'salida_contrato' => 'Aviso: el contrato termina'];
    $events = '';
    foreach ($work['events'] as $event) {
      $detail = trim((string) ($event['details']['nota'] ?? $event['details']['motivo'] ?? ''));
      $changes = array_values(array_filter((array) ($event['details']['ajustes'] ?? []), 'is_string'));
      $events .= '<li class="' . $item . '"><b>' . self::e($labels[$event['action']] ?? $event['action']) . '</b> <span class="!sp-text-service-muted">· ' . date('d/m/Y g:i a', (int) $event['created_at']) . ($event['actor_name'] !== '' ? ' · ' . self::e($event['actor_name']) : '') . '</span>' . ($detail !== '' ? '<span class="!sp-block !sp-text-[10px] !sp-text-service-muted">' . self::e($detail) . '</span>' : '')
        . ($changes !== [] ? '<span class="!sp-block !sp-text-[10px] !sp-text-service-muted">Cambios frente al sistema: ' . self::e(implode(' · ', $changes)) . '</span>' : '') . '</li>';
    }
    return '<div class="!sp-grid !sp-grid-cols-1 lg:!sp-grid-cols-2 !sp-gap-5">'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . UI::icon('user') . 'Otros créditos del propietario</h4>' . ($others !== '' ? '<ul class="!sp-m-0 !sp-p-0 !sp-list-none">' . $others . '</ul>' : '<p class="' . self::NOTE . '">Sin otros créditos registrados.</p>') . '</section>'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . UI::icon('clock') . 'Historial del crédito</h4><ul class="!sp-m-0 !sp-p-0 !sp-list-none">' . $events . '</ul></section>'
      . '</div>';
  }

  /** @param array<string,mixed> $credit */
  /** @param list<array<string,mixed>> $adjustments */
  /**
   * Los demás contratos del propietario que suman al ingreso (tope y cupo). Sin ellos, aclara por qué solo hay uno:
   * solo cuentan los contratos Entregado o Por entregar, de los que hay canon para descontar.
   * @param array<string,mixed> $ev
   */
  private static function otherIncome(array $ev): string
  {
    $others = (array) ($ev['other_contracts'] ?? []);
    if ($others === []) return '<p class="' . self::NOTE . ' !sp-mt-3" data-owner-credit-other-income>Es el único contrato vigente del propietario: solo suman los contratos Entregado o Por entregar (los recibidos o terminados no tienen canon del cual descontar).</p>';
    $td = '!sp-px-2 !sp-py-1.5 !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-100';
    $rows = '';
    foreach ($others as $row) $rows .= '<tr><td class="' . $td . '">#' . self::e((string) $row['contrato']) . ((string) ($row['inmueble'] ?? '') !== '' ? ' · Inm. ' . self::e((string) $row['inmueble']) : '') . ((string) ($row['estado'] ?? '') !== '' ? ' · ' . self::e((string) $row['estado']) : '') . '</td><td class="' . $td . ' !sp-text-right">' . self::money($row['net_income']) . '</td></tr>';
    // Los valores de arriba (principal) se recalculan al escribir; estos se toman tal como están en el sistema.
    return '<div class="!sp-mt-4" data-owner-credit-other-income><p class="' . UI::LABEL . '">Otros contratos del propietario (ingreso neto)</p>'
      . '<table class="!sp-w-full !sp-border-collapse !sp-text-[11px] !sp-text-service-navy">' . $rows
      . '<tr><td class="!sp-px-2 !sp-py-1.5 !sp-font-bold">Total otros contratos</td><td class="!sp-px-2 !sp-py-1.5 !sp-text-right !sp-font-bold">' . self::money(array_sum(array_map(static fn(array $row): float => (float) $row['net_income'], $others))) . '</td></tr></table>'
      . '<p class="' . self::NOTE . ' !sp-mt-2">Se suman al ingreso neto del contrato principal (arriba) para el tope y el cupo preaprobado; el total aparece en Políticas. Solo el principal se puede ajustar aquí.</p></div>';
  }

  /**
   * Cobertura de pago de las condiciones: ingreso disponible frente a la cuota en cada fecha, primera fecha con
   * faltante, mayor plazo con cobertura y capital máximo para conservar el plazo.
   * @param array<string,mixed> $work
   */
  private static function coverage(array $work): string
  {
    $c = $work['evaluation']['coverage'] ?? null;
    if (!is_array($c) || (float) ($work['conditions']['amount'] ?? 0) <= 0 || (int) ($work['conditions']['term'] ?? 0) <= 0) return '';
    $ok = (bool) $c['ok'];
    $status = $ok ? '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-emerald-700">Con cobertura</span>' : '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-red-700">Sin cobertura</span>';
    $gap = $c['shortfall'] ?? null;
    $rows = '';
    $td = '!sp-px-2 !sp-py-1.5 !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-100';
    foreach ((array) $c['rows'] as $row) {
      $rows .= '<tr class="' . ($row['ok'] ? '' : '!sp-bg-red-50 !sp-text-red-800') . '"><td class="' . $td . '">' . (int) $row['mes'] . '</td><td class="' . $td . '">' . date('d/m/Y', (int) $row['fecha']) . '</td>'
        . '<td class="' . $td . ' !sp-text-right">' . self::money($row['disponible']) . '</td><td class="' . $td . ' !sp-text-right">' . self::money($row['cuota']) . '</td>'
        . '<td class="' . $td . ' !sp-text-right">' . ($row['ratio'] === null ? '—' : number_format((float) $row['ratio'], 2, ',', '.')) . '</td></tr>';
    }
    $percent = number_format((float) $c['factor'] * 100, 0, ',', '.') . ' %';
    return '<section class="' . self::SECTION . '" data-owner-credit-coverage><div class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-1"><h4 class="' . self::H4 . ' !sp-mb-0">' . self::icon('shield') . 'Cobertura de pago</h4>' . $status . '</div>'
      . self::guide('cobertura', [
        'Qué revisa' => 'En cada fecha de pago suma el ingreso neto de los contratos vigentes ese día (× el % utilizable de Configuración) y le resta las cuotas de sus otros créditos y las otras obligaciones. Un contrato que termina antes de la fecha deja de aportar: no se supone que se renueva.',
        'Cuándo cumple' => 'Solo si en todas las cuotas el disponible es al menos la cuota × la cobertura mínima. Acortar el plazo sube la cuota, por eso se prueban todos los plazos.',
        'Valor máximo' => 'El mayor valor que se puede prestar conservando el plazo con cobertura en todas sus cuotas.',
      ])
      . '<div class="!sp-grid !sp-grid-cols-2 !sp-gap-3">'
      . self::tile('Valor y plazo de las condiciones', $ok ? 'Con cobertura' : 'Sin cobertura', $ok ? 'key' : 'bad')
      . self::tile('Mayor plazo con cobertura', (int) $c['best_term'] > 0 ? (int) $c['best_term'] . ' meses · ' . self::money($c['best_payment']) : 'Ninguno', (int) $c['best_term'] > 0 ? '' : 'bad')
      . self::tile('Primera fecha con faltante', is_array($gap) ? date('d/m/Y', (int) $gap['fecha']) . ' · faltan ' . self::money((float) $gap['faltante_pago'] > 0 ? $gap['faltante_pago'] : $gap['faltante_cobertura']) : 'Ninguna', is_array($gap) ? 'bad' : '')
      . self::tile('Valor máximo para ' . (int) $c['max_capital_term'] . ' meses', self::money($c['max_capital']))
      . '</div>'
      . '<p class="' . self::NOTE . ' !sp-mt-3">Ingreso utilizable ' . $percent . ' · cobertura mínima ' . number_format((float) $c['min_coverage'], 2, ',', '.') . ((float) $c['other_obligations'] > 0 ? ' · otras obligaciones ' . self::money($c['other_obligations']) : '') . ((array) $c['credits'] !== [] ? ' · cuotas de los créditos ' . implode(', ', array_map(static fn(int $id): string => '#' . $id, (array) $c['credits'])) : '') . '.</p>'
      . ($rows !== '' ? '<details class="!sp-mt-2"><summary class="!sp-cursor-pointer !sp-text-[10px] !sp-font-semibold !sp-text-service-blue">Ver disponible por fecha</summary><table class="!sp-w-full !sp-mt-2 !sp-border-collapse !sp-text-[10px] !sp-text-service-navy"><thead><tr class="!sp-text-left !sp-text-service-muted"><th class="' . $td . '">Cuota</th><th class="' . $td . '">Fecha</th><th class="' . $td . ' !sp-text-right">Disponible</th><th class="' . $td . ' !sp-text-right">Cuota</th><th class="' . $td . ' !sp-text-right">Cobertura</th></tr></thead><tbody>' . $rows . '</tbody></table></details>' : '')
      . '</section>';
  }

  /**
   * Simulador de abono extraordinario de un crédito aprobado: formulario aparte del liquidador (no recalcula ni
   * guarda el crédito).
   * @param array<string,mixed> $work
   */
  private static function prepaymentForm(array $work): string
  {
    $ui = UI::class;
    $id = (int) $work['credit']['id'];
    return '<form class="' . self::SECTION . ' !sp-mt-5" data-owner-credit-prepay-form data-credit-id="' . $id . '" novalidate>'
      . '<h4 class="' . self::H4 . '">' . self::icon('cash') . 'Simular abono extraordinario</h4>'
      . self::guide('abono', [
        'Qué hace' => 'Compara qué pasa si el propietario abona a capital: reducir plazo (conserva la cuota y termina antes) o reducir cuota (conserva las fechas y baja la cuota). Es solo una simulación: no registra el pago ni cambia el crédito.',
        'Cómo se aplica el dinero' => 'Primero salda el interés causado a la fecha; el resto va a capital. Si supera el saldo, el crédito se cancela y la diferencia queda como excedente por conciliar.',
        'Supuestos' => 'El crédito está al día (las cuotas vencidas hasta esa fecha ya se descontaron) y sin otros cargos. Entre dos vencimientos, el interés se calcula con una prorrata por días que aún debe validar contabilidad.',
      ])
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-4 !sp-items-end">'
      . '<label class="!sp-block"><span class="' . $ui::LABEL . '">Fecha del abono</span><input class="' . UI::field('!sp-bg-white') . '" type="date" name="prepay_date" value="' . date('Y-m-d') . '" min="' . date('Y-m-d', (int) $work['disbursed_ts']) . '"></label>'
      . '<label class="!sp-block"><span class="' . $ui::LABEL . '">Valor del abono</span><input class="' . UI::field('!sp-bg-white') . '" name="prepay_amount" inputmode="numeric" data-owner-credit-money placeholder="$0"></label>'
      . '<button type="submit" class="' . $ui::PRIMARY . '">' . $ui::icon('refresh', '!sp-w-3.5 !sp-h-3.5') . 'Simular abono</button>'
      . '</div><p class="!sp-m-0 !sp-mt-2 !sp-text-[11px]" data-owner-credit-status role="status" aria-live="polite"></p>'
      . '<div class="!sp-mt-4" data-owner-credit-prepay-results></div></form>';
  }

  /**
   * Resultado de la simulación de abono: liquidación del dinero y las dos alternativas lado a lado.
   * @param array<string,mixed> $r OwnerCreditService::prepayment()
   */
  public static function prepaymentResults(array $r): string
  {
    $l = $r['liquidation'];
    $date = static fn(int $ts): string => $ts > 0 ? date('d/m/Y', $ts) : '—';
    $cents = static fn(float $value): string => '$' . number_format($value, 2, ',', '.');
    $html = ($r['proposal'] ? self::alert('El abono cae entre dos vencimientos: el interés causado (' . $r['accrual']['days_elapsed'] . ' de ' . $r['accrual']['days_period'] . ' días) se calcula con una prorrata propuesta que aún debe validar contabilidad.', 'info') : '')
      . '<div class="!sp-grid !sp-grid-cols-2 sm:!sp-grid-cols-3 !sp-gap-3">'
      . self::tile('Saldo de capital', $cents($l['previous_balance']))
      . self::tile('Intereses causados a la fecha', $cents($l['interest_paid']))
      . self::tile('Abono a capital', $cents($l['capital']), 'key')
      . self::tile('Nuevo saldo', $cents($l['new_balance']), 'key')
      . ($l['surplus'] > 0 ? self::tile('Excedente por conciliar', $cents($l['surplus']), 'bad') : '')
      . '</div>';
    if ($r['paid_off']) {
      return $html . '<p class="' . self::NOTE . ' !sp-mt-3" data-owner-credit-prepay-paid-off>Con este abono el crédito queda <b>cancelado totalmente</b>: no quedan cuotas.' . ($l['surplus'] > 0 ? ' El excedente no se devuelve ni se registra solo: hay que conciliarlo.' : '') . '</p>';
    }
    $labels = ['reduce_term' => ['Reducir plazo', 'Conserva la cuota y termina antes.'], 'reduce_payment' => ['Reducir cuota', 'Conserva las fechas y baja la cuota.']];
    $td = '!sp-px-2 !sp-py-1 !sp-border-x-0 !sp-border-t-0 !sp-border-b !sp-border-solid !sp-border-slate-100';
    $columns = '';
    foreach ($labels as $key => [$title, $hint]) {
      $o = $r['options'][$key];
      $last = $o['rows'] === [] ? null : $o['rows'][array_key_last($o['rows'])];
      $rows = implode('', array_map(static fn(array $row): string => '<tr><td class="' . $td . '">' . (int) $row['numero'] . '</td><td class="' . $td . '">' . date('d/m/Y', (int) $row['fecha']) . '</td><td class="' . $td . ' !sp-text-right">' . $cents($row['cuota']) . '</td><td class="' . $td . ' !sp-text-right">' . $cents($row['interes']) . '</td><td class="' . $td . ' !sp-text-right">' . $cents($row['saldo']) . '</td></tr>', $o['rows']));
      $columns .= '<article class="!sp-rounded-xl !sp-border !sp-border-solid !sp-border-slate-200 !sp-p-4" data-owner-credit-prepay-option="' . $key . '">'
        . '<h5 class="!sp-m-0 !sp-text-sm !sp-font-bold !sp-text-service-navy">' . $title . '</h5><p class="' . self::NOTE . ' !sp-mb-3">' . $hint . '</p>'
        . '<div class="!sp-grid !sp-grid-cols-2 !sp-gap-2">'
        . self::tile('Pagos pendientes', (string) $o['installments'])
        . self::tile('Cuota regular', $cents((float) ($o['rows'][0]['cuota'] ?? 0)))
        . self::tile('Último pago', $last !== null ? $cents((float) $last['cuota']) : '—')
        . self::tile('Fecha final', $date((int) $o['last_ts']))
        . self::tile('Intereses futuros', $cents($o['interest']))
        . self::tile('Ahorro de intereses', $cents($o['savings']), 'key')
        . '</div>'
        . ($o['early_close'] ? '<p class="' . self::NOTE . ' !sp-mt-2">El saldo se extingue una cuota antes por el ajuste de centavos.</p>' : '')
        . '<details class="!sp-mt-3"><summary class="!sp-cursor-pointer !sp-text-[10px] !sp-font-semibold !sp-text-service-blue">Ver cuotas</summary><table class="!sp-w-full !sp-mt-2 !sp-border-collapse !sp-text-[10px] !sp-text-service-navy"><thead><tr class="!sp-text-left !sp-text-service-muted"><th class="' . $td . '">#</th><th class="' . $td . '">Fecha</th><th class="' . $td . ' !sp-text-right">Cuota</th><th class="' . $td . ' !sp-text-right">Interés</th><th class="' . $td . ' !sp-text-right">Saldo</th></tr></thead><tbody>' . $rows . '</tbody></table></details>'
        . '</article>';
    }
    return $html . '<div class="!sp-grid !sp-grid-cols-1 md:!sp-grid-cols-2 !sp-gap-4 !sp-mt-4">' . $columns . '</div>'
      . '<p class="' . self::NOTE . ' !sp-mt-3">Sin abono quedarían ' . $r['reference']['installments'] . ' cuotas con ' . $cents($r['reference']['interest']) . ' de intereses futuros. '
      . 'Si SIMI exige abrir otro registro, sería por el nuevo saldo de capital (' . $cents($r['simi']['capital']) . ') con desembolso adicional de $0, ligado al crédito #' . (int) $r['simi']['original'] . '; soporte y contabilidad deben confirmar cómo retirar los cobros sustituidos.</p>'
      . '<p class="' . self::NOTE . ' !sp-mt-1">Simulación: no registra el pago ni cambia el crédito.</p>';
  }

  /**
   * 3. Firma de documentos: pagaré en blanco y carta de instrucciones, quién firma, en qué va cada uno y el envío del
   * enlace. Se envía al aprobar; cada persona lo firma una vez y sirve para todos sus créditos.
   * @param array<string,mixed> $work
   */
  private static function promissorySection(array $work, bool $canDecide, bool $canManage): string
  {
    $state = $work['promissory'] ?? null;
    $creditStatus = (string) $work['credit']['status'];
    if (in_array($creditStatus, ['rechazado', 'anulado'], true)) return '<section class="' . self::SECTION . '"><p class="' . self::NOTE . '">' . ($creditStatus === 'rechazado' ? 'No aplica: la solicitud no fue aprobada.' : 'Crédito anulado.') . '</p></section>';
    if (!is_array($state) || $state['owners'] === []) return '<section class="' . self::SECTION . '"><p class="' . self::NOTE . '">El contrato no tiene propietarios registrados para firmar el pagaré.</p></section>';
    $ui = UI::class;
    $pending = $creditStatus === 'pendiente';
    // Quién firma se elige hasta enviar la respuesta; el enlace se envía (o reenvía) después de aprobar.
    $editable = OwnerCreditService::signersEditable($work['credit']) && $canDecide;
    $canSend = $editable && $creditStatus === 'aprobado';
    $several = count($state['owners']) > 1;
    // Quién firma lo fija la destinación (libre inversión: el beneficiario; del inmueble: todos): sin casillas. Solo
    // los créditos históricos dejan elegir.
    $locked = !empty($state['locked']);
    $done = $state['missing'] === [];
    $rows = '';
    foreach ($state['owners'] as $owner) {
      if ($locked && !$owner['required']) continue;
      $status = match (true) {
        $owner['status'] === 'firmado' => '<span class="!sp-font-semibold !sp-text-emerald-700">Firmado el ' . date('d/m/Y', (int) $owner['signed_at']) . ' · ' . self::e($owner['number']) . '</span><span class="!sp-block !sp-text-service-muted">Sirve para todos sus créditos: no lo vuelve a firmar.</span>',
        $owner['status'] === 'pendiente' => '<span class="!sp-font-semibold ' . ($owner['expired'] ? '!sp-text-red-700' : '!sp-text-amber-800') . '">' . ($owner['expired'] ? 'Enlace vencido' : 'Pendiente de firma') . ' · ' . self::e($owner['number']) . '</span><span class="!sp-block !sp-text-service-muted">Enviado el ' . date('d/m/Y H:i', (int) $owner['sent_at']) . '.</span>',
        default => '<span class="!sp-text-service-muted">Sin enviar</span>',
      };
      $check = $several && $editable && !$locked
        ? '<input type="checkbox" class="!sp-mt-0.5" name="promissory_signers[]" value="' . self::e($owner['key']) . '" data-owner-credit-promissory-signer' . ($owner['required'] ? ' checked' : '') . ' aria-label="' . self::e('Firma ' . $owner['name']) . '">'
        : '';
      // El PDF firmado se ve en el visor del mismo popup.
      $links = ($owner['status'] === 'firmado' ? '<button type="button" class="!sp-p-0 !sp-border-0 !sp-bg-transparent !sp-text-[10px] !sp-font-semibold !sp-text-service-blue !sp-cursor-pointer" data-owner-credit-promissory-pdf="' . (int) $owner['promissory_id'] . '" data-number="' . self::e($owner['number']) . '">Ver pagaré firmado</button>' : '')
        // Otro correo o celular (p. ej. está en otro país): se guarda en el crédito y se le reenvía el enlace solo a él.
        . ($editable && $owner['required'] && $owner['status'] !== 'firmado' ? '<button type="button" class="!sp-p-0 !sp-border-0 !sp-bg-transparent !sp-text-[10px] !sp-font-semibold !sp-text-service-blue !sp-cursor-pointer !sp-whitespace-nowrap" data-owner-credit-promissory-contact="' . self::e($owner['key']) . '" data-name="' . self::e($owner['name']) . '" data-email="' . self::e($owner['email']) . '" data-phone="' . self::e($owner['phone']) . '">Cambiar correo o celular</button>' : '')
        . ($owner['promissory_id'] > 0 && $canManage ? '<button type="button" class="!sp-p-0 !sp-border-0 !sp-bg-transparent !sp-text-[10px] !sp-font-semibold !sp-text-red-700 !sp-cursor-pointer" data-owner-credit-promissory-void="' . (int) $owner['promissory_id'] . '">Anular</button>' : '');
      $rows .= '<li class="!sp-flex !sp-gap-2.5 !sp-items-start !sp-py-2 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0 !sp-text-[11px]">' . $check
        . '<span class="!sp-min-w-0 !sp-flex-1"><b class="!sp-block !sp-text-service-navy">' . self::e($owner['name']) . ($owner['required'] ? '' : ' <span class="!sp-font-normal !sp-text-service-muted">· no firma este crédito</span>') . '</b>'
        . '<span class="!sp-block !sp-text-service-muted">' . (trim((string) $owner['document']) !== '' ? 'C.C. ' . self::e($owner['document']) : 'Sin documento registrado') . ' · ' . self::e(implode(' · ', array_filter([(string) $owner['email'], (string) $owner['phone']])) ?: 'sin contacto') . (!empty($owner['contact_changed']) ? ' <span class="!sp-text-service-blue">(contacto para este crédito)</span>' : '') . '</span>'
        . ($owner['required'] ? $status : '') . '</span>'
        . '<span class="!sp-flex !sp-flex-col !sp-items-end !sp-gap-1">' . $links . '</span></li>';
    }
    $missingSent = array_filter($state['owners'], static fn(array $o): bool => $o['required'] && $o['status'] !== 'firmado');
    $resend = array_filter($missingSent, static fn(array $o): bool => $o['status'] === 'pendiente') !== [];
    $send = $canSend && !$done
      ? '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-gap-3 !sp-mt-3" data-owner-credit-promissory-send-box>'
        . '<span class="' . $ui::LABEL . ' !sp-mb-0">Enviar por</span>'
        . '<label class="!sp-flex !sp-items-center !sp-gap-1 !sp-text-[11px]"><input type="checkbox" name="promissory_channels[]" value="email" checked> Correo</label>'
        . '<label class="!sp-flex !sp-items-center !sp-gap-1 !sp-text-[11px]"><input type="checkbox" name="promissory_channels[]" value="whatsapp" checked> WhatsApp</label>'
        . '<button type="button" class="' . $ui::NAVY . ' !sp-ml-auto" data-owner-credit-promissory-send>' . $ui::icon('document', '!sp-w-3.5 !sp-h-3.5 !sp-text-service-yellow') . ($resend ? 'Reenviar enlace para firmar' : 'Enviar para firmar') . '</button></div>'
      : '';
    return '<section class="' . self::SECTION . '" data-owner-credit-promissory><div class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-1"><h4 class="' . self::H4 . ' !sp-mb-0">' . self::icon('shield') . 'Pagaré y carta de instrucciones</h4>'
      . ($done ? '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-emerald-700">Firmado</span>' : '<span class="!sp-flex !sp-items-center !sp-gap-3">'
        // Los propietarios firman desde su enlace: este botón vuelve a consultar si ya firmaron sin cerrar el popup.
        . ($resend ? '<button type="button" class="' . $ui::SECONDARY . '" data-owner-credit-promissory-refresh title="Consultar si ya firmaron">' . $ui::icon('refresh', '!sp-w-3.5 !sp-h-3.5') . 'Actualizar estado</button>' : '')
        . '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-red-700">Falta firma</span></span>') . '</div>'
      . self::guide('pagare', [
        'Qué es' => 'Un pagaré en blanco (sin valor, interés ni vencimiento) con su carta de instrucciones, que autoriza a llenarlo si el propietario incumple, por el total que deba de sus créditos del Pasaporte SuCasa.',
        'Una sola vez' => 'Cada persona lo firma una vez y respalda todos sus créditos. Si ya lo firmó, no se le vuelve a pedir.',
        'Quién firma' => 'Lo fija la destinación y no se puede cambiar. Libre inversión: firma solo el beneficiario del crédito. Servicios públicos, cuotas de administración y reparaciones y mantenimiento: firman todos los copropietarios del inmueble.',
        'Cómo firma' => 'Recibe un enlace personal por correo o WhatsApp y firma con su nombre, su número de documento y un código de verificación, como el acta de satisfacción.',
        'Cuándo se firma' => 'Después de aprobar: al aprobar se envía el enlace a quien no lo tenga firmado. Cuando todos los firmantes lo firman, sale sola la respuesta con la carta de aprobación, el pagaré firmado y el plan de pagos.',
      ])
      . ($several && $editable && !$locked ? '<p class="' . self::NOTE . ' !sp-mb-1">Marca quiénes firman el pagaré de este crédito.</p>' : '')
      . ($state['mode'] === 'personal' && $several ? '<p class="' . self::NOTE . ' !sp-mb-1">Crédito de libre inversión: lo firma solo el beneficiario. Los demás propietarios del contrato no firman ni reciben avisos.</p>' : '')
      . ($state['mode'] === 'reparaciones' && $several ? '<p class="' . self::NOTE . ' !sp-mb-1">Crédito del inmueble (' . self::e(mb_strtolower((string) $work['credit']['purpose'])) . '): lo firman todos los copropietarios y a todos les llegan la confirmación, la respuesta y los pagarés firmados.</p>' : '')
      . ((array) ($state['contact_missing'] ?? []) !== [] ? '<p class="' . self::NOTE . ' !sp-mb-1 !sp-font-semibold !sp-text-red-700" data-owner-credit-co-owner-contact>Copropietarios con documento y contacto: falta el de ' . self::e(implode(', ', (array) $state['contact_missing'])) . '. Complétalo en el mandato o en la hoja de cierre; sin eso no se envía el pagaré.</p>' : '')
      . '<ul class="!sp-m-0 !sp-p-0 !sp-list-none">' . $rows . '</ul>'
      . (!$done && in_array($creditStatus, ['pendiente', 'aprobado'], true) ? (!empty($work['settings']['require_promissory'])
        ? '<p class="' . self::NOTE . ' !sp-mt-2' . ($pending ? '' : ' !sp-text-red-700') . '">' . ($pending ? 'Al aprobar se enviará el pagaré para firmar a ' : 'Para enviar la respuesta falta el pagaré firmado de ') . self::e(implode(', ', $state['missing'])) . '.</p>'
        : '<p class="' . self::NOTE . ' !sp-mt-2">En Configuración el pagaré no es obligatorio para enviar la respuesta; falta el de ' . self::e(implode(', ', $state['missing'])) . '.</p>') : '')
      . $send
      . '<p class="!sp-m-0 !sp-mt-2 !sp-text-[11px]" data-owner-credit-promissory-status role="status" aria-live="polite"></p></section>';
  }

  private const BANKS = ['Bancolombia', 'Banco de Bogotá', 'Davivienda', 'BBVA', 'Banco de Occidente', 'Banco Popular', 'Banco AV Villas', 'Banco Caja Social', 'Scotiabank Colpatria', 'Banco Agrario', 'Banco Itaú', 'Banco GNB Sudameris', 'Banco Falabella', 'Banco Pichincha', 'Bancoomeva', 'Banco Finandina', 'Banco Serfinanza', 'Lulo Bank', 'Nu', 'Nequi', 'Daviplata'];

  /**
   * Cuenta a la que se gira el crédito: la registra el analista en la solicitud y se puede corregir hasta enviar la
   * respuesta. Va en el documento del crédito, la carta de aprobación y el plan de pagos.
   */
  private static function disbursementSection(array $work, bool $canDecide): string
  {
    $ui = UI::class;
    $credit = $work['credit'];
    $saved = OwnerCreditService::disbursementAccount($credit);
    $editable = $canDecide && OwnerCreditService::signersEditable($credit);
    $account = $saved ?? ['bank' => '', 'type' => 'ahorros', 'number' => '', 'holder' => (string) $credit['owner_name'], 'holder_document' => (string) ($credit['owner_document'] ?? '')];
    $field = static fn(string $label, string $control): string => '<label class="!sp-block"><span class="' . $ui::LABEL . '">' . self::e($label) . '</span>' . $control . '</label>';
    $input = static fn(string $name, string $value, string $attrs = ''): string => '<input class="' . ($editable ? UI::field('!sp-bg-white') : $ui::INPUT . ' ' . self::READONLY) . '" name="disb_' . $name . '" value="' . self::e($value) . '"' . $attrs . ($editable ? '' : ' readonly') . '>';
    $types = '';
    foreach (OwnerCreditService::ACCOUNT_TYPES as $key => $label) $types .= '<option value="' . $key . '"' . ($key === $account['type'] ? ' selected' : '') . '>' . self::e($label) . '</option>';
    $banks = '';
    foreach (self::BANKS as $bank) $banks .= '<option value="' . self::e($bank) . '">';
    $state = $saved !== null
      ? '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-emerald-700">Registrada</span>'
      : '<span class="!sp-text-[10px] !sp-font-semibold !sp-text-amber-800">Sin registrar</span>';
    return '<section class="' . self::SECTION . '" data-owner-credit-disbursement><div class="!sp-flex !sp-items-center !sp-justify-between !sp-gap-2 !sp-mb-1"><h4 class="' . self::H4 . ' !sp-mb-0">' . self::icon('cash') . 'Cuenta para el giro del crédito</h4>' . $state . '</div>'
      . self::guide('giro', [
        'Para qué' => 'Es la cuenta a la que se transfiere el dinero aprobado. Queda en el documento del crédito, en la carta de aprobación y en el plan de pagos que recibe el propietario.',
        'Titular' => 'Se sugiere el beneficiario del crédito. Si el propietario pide girar a otra persona, escribe su nombre y documento tal como aparecen en el banco.',
        'Cuándo' => 'Se puede registrar o corregir hasta enviar la respuesta. Si la escribes antes de aprobar, se guarda también al aprobar.',
      ])
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-5 !sp-gap-4">'
      . $field('Banco', $input('bank', $account['bank'], ' list="scm-owner-credit-banks" maxlength="120" placeholder="Ej. Bancolombia" autocomplete="off"') . '<datalist id="scm-owner-credit-banks">' . $banks . '</datalist>')
      . $field('Tipo de cuenta', '<select class="' . ($editable ? UI::field('!sp-bg-white') : $ui::INPUT . ' ' . self::READONLY) . '" name="disb_type"' . ($editable ? '' : ' disabled') . '>' . $types . '</select>')
      . $field('Número de cuenta', $input('number', $account['number'], ' inputmode="numeric" maxlength="30" placeholder="Solo números"'))
      . $field('Titular de la cuenta', $input('holder', $account['holder'], ' maxlength="190"'))
      . $field('Documento del titular', $input('holder_document', $account['holder_document'], ' maxlength="20"'))
      . '</div>'
      . ($editable ? '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-end !sp-gap-3 !sp-mt-3"><button type="button" class="' . $ui::NAVY . '" data-owner-credit-disbursement-save>' . $ui::icon('check', '!sp-w-3.5 !sp-h-3.5 !sp-text-service-yellow') . 'Guardar cuenta</button></div>' : '')
      . '<p class="!sp-m-0 !sp-mt-2 !sp-text-[11px]" data-owner-credit-disbursement-status role="status" aria-live="polite"></p></section>';
  }

  /** Aprobar exige justificación solo cuando incumple alguna política. */
  private static function needsNote(array $work): bool
  {
    return !($work['policies_ok'] ?? true);
  }

  /**
   * Botones de la decisión (pendiente, dentro del Estudio) o de gestión del crédito ya decidido (marcar como pagado,
   * anular), con la observación que piden.
   */
  private function actions(array $credit, bool $canDecide, bool $canManage, array $adjustments = [], array $work = [], bool $withDecision = true): string
  {
    $ui = UI::class;
    $status = (string) $credit['status'];
    $danger = '!sp-inline-flex !sp-items-center !sp-justify-center !sp-gap-2 !sp-px-4 !sp-py-2.5 !sp-rounded-lg !sp-bg-white !sp-text-red-700 !sp-border !sp-border-solid !sp-border-red-200 !sp-text-xs !sp-font-semibold !sp-font-sans !sp-cursor-pointer hover:!sp-bg-red-50 disabled:!sp-opacity-50';
    $buttons = '';
    if ($status === 'pendiente' && $canDecide) {
      $buttons .= '<button type="button" class="' . $danger . '" data-owner-credit-decide="rechazado">' . $ui::icon('close', '!sp-w-3.5 !sp-h-3.5') . 'Rechazar</button>'
        . '<button type="button" class="' . $ui::PRIMARY . '" data-owner-credit-decide="aprobado">' . $ui::icon('check', '!sp-w-3.5 !sp-h-3.5') . 'Aprobar crédito</button>';
    }
    if ($status === 'aprobado' && $canManage) {
      $buttons .= '<button type="button" class="' . $ui::NAVY . ' !sp-text-xs !sp-px-4 !sp-py-2.5" data-owner-credit-close="pagado">' . $ui::icon('check', '!sp-w-3.5 !sp-h-3.5 !sp-text-service-yellow') . 'Marcar como pagado</button>';
    }
    if (in_array($status, ['pendiente', 'aprobado', 'rechazado'], true) && $canManage) {
      $buttons .= '<button type="button" class="' . $danger . '" data-owner-credit-close="anulado">Anular</button>';
    }
    $decision = $withDecision ? $this->decisionSummary($credit, $adjustments, false) : '';
    if ($buttons === '') return $decision !== '' ? '<section class="' . self::SECTION . '">' . $decision . '</section>' : '';
    // La observación aparece al pulsar Rechazar, Marcar como pagado o Anular, y al pulsar Aprobar solo si incumple políticas.
    return '<section class="' . self::SECTION . '">' . ($status === 'pendiente' ? '' : '<h4 class="' . self::H4 . '">' . self::icon('edit') . 'Gestión del crédito</h4>') . $decision
      . '<label class="!sp-block" style="display:none !important" data-owner-credit-note-box><span class="' . $ui::LABEL . '">' . ($status === 'pendiente' ? 'Observación / justificación' : 'Observación') . '</span>'
      . '<textarea class="' . $ui::INPUT . ' !sp-h-20 !sp-py-2 !sp-resize-y" name="note" rows="3" maxlength="2000" placeholder="Explica el motivo (mínimo 10 caracteres); queda guardado con la decisión."></textarea></label>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-end !sp-gap-3 !sp-mt-4" data-owner-credit-actions>' . $buttons . '</div>'
      . '<p class="!sp-m-0 !sp-mt-2 !sp-text-[11px] !sp-text-right" data-owner-credit-status role="status" aria-live="polite"></p></section>';
  }

  /** Quién decidió, cuándo y con qué observación, y los cambios aprobados frente al sistema. */
  private function decisionSummary(array $credit, array $adjustments, bool $section = true): string
  {
    $status = (string) $credit['status'];
    if ($status === 'pendiente') return '';
    $note = (string) ($credit['decision_note'] ?? '');
    $html = '<div class="!sp-rounded-lg !sp-bg-slate-50 !sp-p-3 !sp-mb-3 !sp-text-[11px]"><b>Decisión:</b> ' . self::status($status) . ((string) $credit['decided_by_name'] !== '' ? ' por ' . self::e($credit['decided_by_name']) : '') . ((int) $credit['decided_at'] > 0 ? ' el ' . date('d/m/Y', (int) $credit['decided_at']) : '') . ($note !== '' ? '<p class="' . self::NOTE . ' !sp-mt-1.5">' . nl2br(self::e($note)) . '</p>' : '') . '</div>'
      . self::adjustments($adjustments, false);
    return $section ? '<section class="' . self::SECTION . '">' . $html . '</section>' : $html;
  }

  /**
   * Cambios frente a lo que propone el sistema: en vivo mientras está pendiente y, decidido, los que quedaron guardados.
   * @param list<array<string,mixed>> $items
   */
  private static function adjustments(array $items, bool $live): string
  {
    if ($items === []) return $live ? '<section class="' . self::SECTION . '" data-owner-credit-adjustments><h4 class="' . self::H4 . '">' . self::icon('edit') . 'Cambios frente al sistema</h4><p class="' . self::NOTE . '">Sin cambios: apruebas lo que propone el sistema.</p></section>' : '';
    $rows = implode('', array_map(static fn(array $item): string => '<li class="!sp-flex !sp-gap-2 !sp-justify-between !sp-py-1.5 !sp-border-t-0 !sp-border-x-0 !sp-border-b !sp-border-solid !sp-border-slate-100 last:!sp-border-b-0 !sp-text-[11px]"><span><b class="!sp-text-service-navy">' . self::e($item['label']) . ':</b> ' . self::e($item['detail']) . '</span>'
      . ($live && $item['key'] === 'politicas' ? '<span class="!sp-whitespace-nowrap !sp-text-[10px] !sp-font-semibold !sp-text-amber-800">Requiere justificación</span>' : '') . '</li>', $items));
    return '<section class="' . self::SECTION . '" data-owner-credit-adjustments><h4 class="' . self::H4 . '">' . self::icon('edit') . ($live ? 'Cambios frente al sistema' : 'Cambios aprobados frente al sistema') . '</h4>'
      . ($live ? self::guide('cambios', ['Qué es' => 'Lo que cambiaste frente a lo que calcula o propone el sistema. Queda guardado con la decisión, con tu nombre y la justificación. Solo se registra: la justificación se pide únicamente si la solicitud incumple alguna política.']) : '')
      . '<ul class="!sp-m-0 !sp-p-0 !sp-list-none">' . $rows . '</ul></section>';
  }

  /** @param array<string,mixed> $settings */
  public function settingsForm(array $settings): string
  {
    $ui = UI::class;
    $field = static fn(string $label, string $control, string $hint = ''): string => '<label class="!sp-block"><span class="' . $ui::LABEL . '">' . self::e($label) . '</span>' . $control . ($hint !== '' ? '<span class="!sp-block !sp-mt-1 !sp-text-[10px] !sp-text-service-muted">' . self::e($hint) . '</span>' : '') . '</label>';
    $input = static fn(string $name, string $value, string $extra = ''): string => '<input class="' . $ui::INPUT . '" name="' . $name . '" value="' . self::e($value) . '"' . $extra . '>';
    $yesNo = static fn(string $name, bool $value): string => '<select class="' . $ui::INPUT . '" name="' . $name . '"><option value="1"' . ($value ? ' selected' : '') . '>Sí</option><option value="0"' . ($value ? '' : ' selected') . '>No</option></select>';
    $pct = static fn(float $value, int $decimals = 2): string => number_format($value * 100, $decimals, ',', '');
    $auto = (bool) $settings['usury_auto'];
    $lock = $auto ? ' readonly' : '';
    $source = $auto
      ? 'Automática desde datos.gov.co (Superfinanciera): interés bancario corriente de consumo y ordinario ' . $pct((float) $settings['usury_bank_rate']) . ' % × 1,5'
        . ((string) $settings['usury_resolution'] !== '' ? ', resolución ' . $settings['usury_resolution'] : '')
        . ((string) $settings['usury_valid_until'] !== '' ? ', vigente hasta ' . date('d/m/Y', (int) strtotime((string) $settings['usury_valid_until'])) : '') . '.'
        . ((int) $settings['usury_synced_at'] > 0 ? ' Última consulta: ' . date('d/m/Y g:i a', (int) $settings['usury_synced_at']) . '.' : '')
      : 'Manual: se usa la tasa escrita aquí.';
    $grid = '!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-2 lg:!sp-grid-cols-3 !sp-gap-4';
    return '<form class="!sp-font-sans !sp-text-service-navy !sp-flex-1 !sp-min-h-0 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6 !sp-space-y-5" data-owner-credit-settings-form autocomplete="off">'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::icon('chart') . 'Tasa de usura</h4><p class="' . self::NOTE . ' !sp-mb-3">' . self::e($source) . '</p>'
      . ((string) $settings['usury_sync_error'] !== '' ? self::alert('No se pudo actualizar: ' . $settings['usury_sync_error'] . ' Se conserva la última tasa.', 'bad') : '')
      . '<div class="' . $grid . '">'
      . $field('Origen de la tasa', '<select class="' . $ui::INPUT . '" name="usury_auto"><option value="1"' . ($auto ? ' selected' : '') . '>Automática (datos.gov.co)</option><option value="0"' . ($auto ? '' : ' selected') . '>Manual</option></select>')
      . $field('Tasa de usura (E.A., %)', $input('usury_annual', $pct($settings['usury_annual']), ' inputmode="decimal"' . $lock), 'La tasa mensual del crédito no puede superar su equivalente mes vencido.')
      . $field('Vigente desde', '<input class="' . $ui::INPUT . '" type="date" name="usury_updated_at" value="' . self::e($settings['usury_updated_at']) . '"' . $lock . '>')
      . '</div>' . ($auto ? '<button type="button" class="' . $ui::SECONDARY . ' !sp-mt-4" data-owner-credit-usury-refresh>' . $ui::icon('refresh', '!sp-w-3.5 !sp-h-3.5') . 'Actualizar ahora desde datos.gov.co</button>' : '') . '</section>'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . self::icon('cash') . 'Variables de entrada</h4>'
      . (($usury = self::usuryWarning((float) $settings['reference_rate'], (1 + (float) $settings['usury_annual']) ** (1 / 12) - 1)) !== '' ? '<div class="!sp-mb-4">' . self::alert($usury, 'bad') . '</div>' : '')
      . '<div class="' . $grid . '">'
      . $field('Tasa de referencia N.M.V (%)', $input('reference_rate', $pct($settings['reference_rate']), ' inputmode="decimal"'), 'Tasa normal de crédito de consumo de referencia.')
      . $field('Descuento máximo de tasa (%)', $input('policy_discount', $pct($settings['policy_discount'], 1), ' inputmode="decimal"'), 'El analista puede bajar la tasa de referencia hasta este porcentaje al aprobar; más abajo queda fuera de política. La simulación usa la tasa de referencia, sin descuento.')
      . $field('Descuento sin mandato (% del canon)', $input('no_mandate_deduction', $pct($settings['no_mandate_deduction'], 1), ' inputmode="decimal"'), 'Cuando el contrato no tiene mandato con comisión registrada.')
      . $field('Meses de ingreso neto a prestar', '<input class="' . $ui::INPUT . '" type="number" name="income_months" min="1" max="24" value="' . (int) $settings['income_months'] . '">', 'Tope = ingreso neto × estos meses.')
      . $field('Meses mínimos de contrato restantes', '<input class="' . $ui::INPUT . '" type="number" name="min_remaining_months" min="0" max="60" value="' . (int) $settings['min_remaining_months'] . '">', 'Por debajo se alerta "contrato próximo a vencer".')
      . $field('Ingreso utilizable para la cuota (%)', $input('usable_income_factor', $pct($settings['usable_income_factor'], 1), ' inputmode="decimal"'), 'Porción del ingreso neto de cada contrato (canon − descuentos) que se puede comprometer con la cuota. 100 % = todo.')
      . $field('Cobertura mínima (veces la cuota)', $input('min_coverage', number_format((float) $settings['min_coverage'], 2, ',', ''), ' inputmode="decimal"'), 'En cada fecha de pago el ingreso disponible debe ser al menos la cuota por este número. 1,00 = alcanza exacto; 1,20 exige 20 % de margen.')
      . $field('Meses de margen antes del fin del contrato', '<input class="' . $ui::INPUT . '" type="number" name="term_margin_months" min="0" max="12" value="' . (int) $settings['term_margin_months'] . '">', 'Plazo máximo = meses de vigencia que le quedan al contrato más largo menos estos meses (n − 2). Aplica a la solicitud, a la cotización y al liquidador.')
      . $field('Plazo máximo del crédito (meses)', '<input class="' . $ui::INPUT . '" type="number" name="max_term" min="1" max="60" value="' . (int) $settings['max_term'] . '">', 'Tope de plazo: el máximo es el menor entre n − margen y estos meses. Si el contrato no deja cuotas, se permite hasta este tope para que el analista revise la fecha fin.')
      . '</div></section>'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . UI::icon('bolt') . 'Avisos</h4><div class="' . $grid . '">'
      . $field('Exigir pagaré firmado para enviar la respuesta', $yesNo('require_promissory', (bool) ($settings['require_promissory'] ?? true)), 'Al aprobar se envía el pagaré en blanco y la carta de instrucciones a quienes elija el analista; la respuesta sale cuando lo firman. Cada persona lo firma una vez y sirve para todos sus créditos.')
      . $field('Correo al propietario al registrar la solicitud', $yesNo('notify_owner_request_email', (bool) $settings['notify_owner_request_email']), 'Le confirma que realizó la solicitud (valor, plazo, destinación, contrato y la cotización si viene de una) y que queda sujeta a estudio, verificación y aprobación.')
      . $field('WhatsApp al propietario al registrar la solicitud', $yesNo('notify_owner_request_whatsapp', (bool) $settings['notify_owner_request_whatsapp']), 'Plantilla scm_credito_propietario_solicitud_v1.')
      . $field('Correo al propietario con la respuesta', $yesNo('notify_owner_email', (bool) $settings['notify_owner_email']), 'Rechazo: avisa que no fue aprobado, sin el motivo. Aprobación: condiciones y tabla de amortización con la carta de aprobación, el pagaré firmado y el plan de pagos adjuntos.')
      . $field('WhatsApp al propietario con la respuesta', $yesNo('notify_owner_whatsapp', (bool) $settings['notify_owner_whatsapp']), 'Rechazo: plantilla scm_credito_propietario_decision_v1. Aprobación: los documentos de la respuesta (ver la opción de un solo mensaje). El enlace para firmar el pagaré sale siempre al aprobar, por correo y WhatsApp, aunque esto esté en No.')
      . $field('WhatsApp a funcionarios', $yesNo('notify_staff_whatsapp', (bool) $settings['notify_staff_whatsapp']), 'Al solicitar (plantilla scm_credito_propietario_solicitud_funcionario_v1), al aprobar o rechazar (scm_credito_propietario_respuesta_funcionario_v1) y con los documentos de la respuesta.')
      . $field('Documentos de la respuesta en un solo WhatsApp', $yesNo('whatsapp_unified_templates', (bool) $settings['whatsapp_unified_templates']), 'Actívalo solo cuando Meta apruebe scm_credito_documentos_v1 y scm_credito_pagare_firma_v2. Sí: un mensaje con todos los PDF unidos, y el enlace del pagaré avisa que fue aprobado. No: un mensaje por documento (scm_credito_carta_aprobacion_v1, scm_credito_pagare_firmado_doc_v1 y scm_credito_plan_pagos_v1).')
      . '</div><p class="' . self::NOTE . ' !sp-mt-3">El correo interno siempre se envía a quienes estén en Notificaciones internas › Créditos a propietarios: solicitud y decisión (según la destinación), pagaré firmado y documentos del crédito aprobado. Si una lista está vacía, ese aviso no le llega a nadie; las de reparaciones y libre inversión vacías usan la de inmueble. Anular un crédito aprobado también avisa por correo a la lista de su decisión y, si ya se enviaron los documentos, a la de documentos. Si un contrato con crédito vigente va a terminar y quedan cuotas, se avisa por correo a su propia lista.</p></section>'
      . '<div class="!sp-flex !sp-items-center !sp-justify-end !sp-gap-3"><p class="!sp-m-0 !sp-text-[11px]" data-owner-credit-status role="status" aria-live="polite"></p><button type="submit" class="' . $ui::PRIMARY . '">' . $ui::icon('check', '!sp-w-3.5 !sp-h-3.5') . 'Guardar configuración</button></div></form>';
  }

  public function newForm(): string
  {
    $ui = UI::class;
    $options = '';
    foreach (OwnerCreditSettings::PURPOSES as $purpose) $options .= '<option>' . self::e($purpose) . '</option>';
    $field = static fn(string $label, string $control): string => '<label class="!sp-block"><span class="' . $ui::LABEL . '">' . $label . '</span>' . $control . '</label>';
    $step = static fn(string $n): string => '<span class="!sp-flex !sp-items-center !sp-justify-center !sp-w-5 !sp-h-5 !sp-rounded-full !sp-bg-service-navy !sp-text-white !sp-text-[10px]">' . $n . '</span>';
    $required = ' <em class="!sp-not-italic !sp-text-red-600">*</em>';
    // El solicitante se identifica por su documento: así ya se sabe quién es y en qué contratos es propietario.
    return '<form class="!sp-font-sans !sp-text-service-navy !sp-flex-1 !sp-min-h-0 !sp-overflow-y-auto !sp-p-4 sm:!sp-p-6 !sp-space-y-5" data-owner-credit-new-form autocomplete="off" novalidate><input type="hidden" name="contract_id" value=""><input type="hidden" name="owner_key" value="">'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . $step('1') . '¿Para quién es el crédito?</h4>'
      . self::guide('nuevo-tipo', [
        'Tipos' => 'Propietario, arrendatario, codeudor, externo o funcionario. Por ahora solo está habilitado el crédito a propietarios; los demás se habilitarán con su propia evaluación.',
      ])
      . self::beneficiaryTypes(array_keys(OwnerCreditService::BENEFICIARY_TYPES), 'propietario') . '</section>'
      . '<section class="' . self::SECTION . '"><h4 class="' . self::H4 . '">' . $step('2') . 'Documento o nombre del propietario</h4>'
      . self::guide('nuevo-documento', [
        'Qué escribir' => 'La cédula o el NIT de quien pide el crédito, con o sin puntos, o su nombre. Por nombre aparecen las personas que coinciden: elige una y se buscan sus contratos por su documento.',
        'Qué encuentra' => 'Los contratos de arrendamiento donde esa persona es propietaria (en el contrato, en su ficha o en el contrato de mandato, aunque sean varios propietarios).',
        'Cupo preaprobado por verificar' => 'Valor máximo que se puede solicitar y plazo máximo en meses, calculados con todos sus contratos. Es una referencia: el analista revisa contratos, políticas y cobertura al analizar la solicitud.',
      ])
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-[minmax(0,1fr)_auto] !sp-gap-3 !sp-items-end">'
      . $field('Cédula, NIT o nombre' . $required, '<input class="' . $ui::INPUT . '" name="document" data-owner-credit-search-query placeholder="Ej. 1143415938 o Royner Guardo">')
      . '<button type="button" class="' . $ui::NAVY . ' !sp-h-10" data-owner-credit-search>' . $ui::icon('filter', '!sp-w-3.5 !sp-h-3.5') . 'Buscar</button></div>'
      . '<p class="' . self::NOTE . ' !sp-mt-2" data-owner-credit-search-status></p>'
      . '<div class="!sp-mt-2 !sp-p-3 !sp-rounded-lg !sp-bg-white !sp-border !sp-border-solid !sp-border-slate-200" data-owner-credit-person hidden></div>'
      . '<div class="!sp-mt-2 !sp-p-3 !sp-rounded-lg !sp-bg-amber-50 !sp-border !sp-border-solid !sp-border-amber-200" data-owner-credit-preapproval hidden></div>'
      . '<div class="!sp-grid !sp-gap-2 !sp-mt-2" data-owner-credit-search-results aria-label="Propietarios encontrados"></div></section>'
      . '<section class="' . self::SECTION . '" data-owner-credit-request hidden><h4 class="' . self::H4 . '">' . $step('3') . 'Datos de la solicitud</h4>'
      . self::guide('nuevo-datos', [
        'Qué pasa al registrar' => 'Solo se registra lo que pide el propietario: todavía no se aprueba nada. El analista la analiza en el liquidador (contratos, políticas, cuota y cobertura) y ahí se aprueba o rechaza.',
        'Plazo solicitado' => 'Los meses que pidió el propietario, hasta el plazo máximo del cupo preaprobado. Si el contrato fue renovado y la fecha no está al día, regístralo con el máximo: el analista corrige la fecha fin en el liquidador.',
      ])
      . '<div class="!sp-grid !sp-grid-cols-1 sm:!sp-grid-cols-3 !sp-gap-3">'
      . $field('Valor solicitado' . $required, '<input class="' . $ui::INPUT . '" name="amount" inputmode="numeric" data-owner-credit-money required>')
      . $field('Plazo solicitado (meses)' . $required, '<input class="' . $ui::INPUT . '" name="term" type="number" min="1" max="60" placeholder="Escribe los meses" required>')
      . $field('Destinación', '<select class="' . $ui::INPUT . '" name="purpose">' . $options . '</select>')
      . '</div><p class="' . self::NOTE . ' !sp-mt-2" data-owner-credit-term-hint></p>'
      // Qué ingreso cuenta y quién firma según la destinación (lo llena el JS al elegir contrato y destinación).
      . '<p class="!sp-m-0 !sp-mt-3 !sp-p-2.5 !sp-rounded-lg !sp-bg-blue-50 !sp-border !sp-border-solid !sp-border-blue-200 !sp-text-[11px] !sp-text-service-navy" data-owner-credit-purpose-hint hidden></p>'
      . '<p class="!sp-m-0 !sp-mt-3 !sp-p-2.5 !sp-rounded-lg !sp-bg-slate-50 !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-[11px] !sp-font-semibold !sp-text-service-navy" data-owner-credit-disclaimer>' . self::e(OwnerCreditService::DISCLAIMER) . '</p></section>'
      . '<div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-end !sp-gap-3"><p class="!sp-m-0 !sp-text-[11px]" data-owner-credit-status role="status" aria-live="polite"></p>'
      . '<button type="submit" class="' . $ui::PRIMARY . '" data-owner-credit-register>' . $ui::icon('check', '!sp-w-3.5 !sp-h-3.5') . 'Registrar solicitud</button></div></form>';
  }

  /**
   * Pregunta "¿Para quién es el crédito?" de la solicitud nueva. Los tipos sin flujo aparecen deshabilitados.
   * @param list<string> $types
   */
  private static function beneficiaryTypes(array $types, string $selected): string
  {
    $html = '';
    foreach ($types as $type) {
      $available = in_array($type, OwnerCreditService::AVAILABLE_BENEFICIARY_TYPES, true);
      $html .= '<label class="!sp-flex !sp-items-center !sp-gap-2 !sp-p-3 !sp-rounded-lg !sp-border !sp-border-solid !sp-border-slate-200 !sp-text-xs ' . ($available ? '!sp-bg-white !sp-cursor-pointer hover:!sp-border-service-yellow' : '!sp-bg-slate-50 !sp-text-service-muted !sp-cursor-not-allowed') . '">'
        . '<input type="radio" name="beneficiary_type" value="' . $type . '"' . ($type === $selected ? ' checked' : '') . ($available ? '' : ' disabled') . '>'
        . '<span><strong class="!sp-block ' . ($available ? '!sp-text-service-navy' : '') . '">' . self::e(OwnerCreditService::BENEFICIARY_TYPES[$type]) . '</strong>'
        . ($available ? '' : '<span class="!sp-block !sp-text-[10px]">Próximamente</span>') . '</span></label>';
    }
    return '<div class="!sp-grid !sp-grid-cols-2 sm:!sp-grid-cols-5 !sp-gap-2" role="radiogroup" aria-label="Para quién es el crédito">' . $html . '</div>';
  }

  /**
   * Participación del solicitante en el contrato principal e ingreso atribuible (neto × participación), cuando el
   * contrato tiene copropietarios. En el crédito del inmueble se muestra el 100 % del contrato.
   * @param array<string,mixed> $ev evaluación del liquidador
   */
  private static function shareTiles(array $ev): string
  {
    $share = is_array($ev['share'] ?? null) ? $ev['share'] : null;
    if ($share === null || count((array) ($share['owners'] ?? [])) <= 1) return '';
    $value = (float) ($share['value'] ?? 1.0);
    $label = ($share['mode'] ?? '') === 'reparaciones' ? 'Participación · crédito del inmueble' : 'Participación del solicitante';
    $equal = (string) ($share['source'] ?? '') === 'partes_iguales';
    return self::tile($label, self::e(ContractCoOwners::percentLabel($value)) . ($equal ? ' (partes iguales, sin % registrado)' : ''), $equal ? 'bad' : '')
      . self::tile('Ingreso atribuible', self::money((float) ($ev['attributable_income'] ?? (float) $ev['net_income'] * $value)), 'key');
  }

  /**
   * Cupo preaprobado de la persona con todos sus contratos, también en las solicitudes que vienen de una cotización.
   * Solo mientras está pendiente: decidido, el cupo de hoy ya incluye este crédito.
   * @param array<string,mixed> $work
   */
  private static function preapproval(array $work): string
  {
    $p = $work['preapproval'] ?? null;
    if (!is_array($p) || !in_array($work['credit']['status'], ['pendiente', 'simulacion'], true)) return '';
    $requested = (float) $p['requested'];
    $fits = $requested <= (float) $p['available'] + 0.5;
    $note = $requested > 0
      ? ((int) $work['credit']['quote_id'] > 0 ? 'La cotización pide ' : 'Se solicitan ') . self::money($requested) . ($fits ? ': está dentro del cupo disponible.' : ': supera el cupo disponible en ' . self::money($requested - (float) $p['available']) . '.')
      : 'Escribe el valor solicitado para compararlo con el cupo.';
    return '<section class="' . self::SECTION . ' !sp-border-service-yellow" data-owner-credit-preapproval-summary><h4 class="' . self::H4 . '">' . self::icon('cash') . 'Cupo preaprobado del propietario</h4>'
      . self::guide('cupo', [
        'Cupo preaprobado' => 'Ingreso neto de todos sus contratos Entregado o Por entregar × los meses de política (Configuración).',
        'Saldo de créditos vigentes' => 'Lo que todavía debe de sus créditos aprobados; se resta del cupo.',
        'Plazo máximo' => 'Meses de vigencia del contrato más largo menos el margen de Configuración (n − 2). Con el valor pedido, la cobertura de pago puede bajarlo.',
      ])
      . '<div class="!sp-grid !sp-grid-cols-2 !sp-gap-3">'
      . self::tile('Cupo (' . (int) $p['contracts'] . ' contrato' . ((int) $p['contracts'] === 1 ? '' : 's') . ')', self::money((float) $p['amount']), 'key')
      . self::tile('Saldo de créditos vigentes', self::money((float) $p['outstanding']))
      . self::tile('Disponible', self::money((float) $p['available']), (float) $p['available'] < 0.5 ? 'bad' : 'key')
      . self::tile('Plazo máximo', (int) $p['max_term'] . ' meses', (int) $p['max_term'] <= 0 ? 'bad' : '')
      . '</div><p class="' . self::NOTE . ' !sp-mt-3' . ($fits ? '' : ' !sp-text-red-700 !sp-font-semibold') . '">' . self::e($note) . '</p>'
      . '<p class="' . self::NOTE . ' !sp-mt-2 !sp-font-semibold !sp-text-service-navy" data-owner-credit-disclaimer>' . self::e(OwnerCreditService::DISCLAIMER) . '</p></section>';
  }

  /**
   * La tasa de referencia (la que se sugiere y se simula) no puede superar la usura: el crédito se recorta a la usura,
   * pero la referencia de Configuración está desactualizada. Indica hasta cuánto bajarla.
   */
  public static function usuryWarning(float $referenceRate, float $usuryMonthly, string $where = 'en Configuración'): string
  {
    if ($referenceRate <= $usuryMonthly + 1e-9) return '';
    // Con 4 decimales: la diferencia puede ser de milésimas (2,1200 % frente a 2,1176 %).
    return 'La tasa de referencia (' . self::fine($referenceRate) . ' mensual) supera la usura (' . self::fine($usuryMonthly) . ' mensual): los créditos se recortan a la usura. Baja la tasa de referencia ' . $where . ' a máximo ' . number_format(floor($usuryMonthly * 10000) / 100, 2, ',', '.') . ' %.';
  }

  /** Por qué el sistema sugiere esa probabilidad de desocupación y avisos de los demás contratos. @param array<string,mixed> $ev */
  private static function vacancyNote(array $ev): string
  {
    $signal = $ev['vacancy_signal'] ?? null;
    if (!is_array($signal)) return '';
    $differs = $signal['level'] !== $ev['vacancy'];
    return '<p class="' . self::NOTE . ' !sp-mt-3" data-owner-credit-vacancy-note>Probabilidad sugerida por el sistema: <b>' . self::e($signal['reason']) . '</b>' . ($differs ? ' Elegiste ' . self::e($ev['vacancy']) . '.' : '') . '</p>'
      . implode('', array_map(static fn(string $alert): string => self::alert($alert, 'bad'), $signal['alerts']));
  }

  /** @param array<string,mixed> $contract @param list<array<string,mixed>> $others */
  private static function mainContractSelect(array $contract, array $others): string
  {
    $options = '<option value="' . (int) $contract['id'] . '" selected>#' . self::e($contract['code']) . '</option>';
    foreach ($others as $row) $options .= '<option value="' . (int) $row['id'] . '">#' . self::e($row['contrato']) . ' · ' . (int) $row['max_months'] . ' meses</option>';
    return '<label class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-px-2.5 !sp-py-0.5 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-service-yellow !sp-text-[10px] !sp-text-service-muted" title="La cuota se descuenta primero de este contrato">Contrato principal'
      . '<select class="!sp-h-6 !sp-py-0 !sp-pl-1 !sp-pr-6 !sp-rounded !sp-border-0 !sp-bg-transparent !sp-text-[10px] !sp-font-bold !sp-text-service-navy" name="main_contract_id" data-owner-credit-main-contract aria-label="Contrato principal">' . $options . '</select></label>';
  }

  /** @param list<array{key:string,name:string,document:string,current:bool}> $owners */
  private static function ownerSelect(array $credit, array $owners): string
  {
    $options = '';
    foreach ($owners as $owner) $options .= '<option value="' . self::e($owner['key']) . '"' . ($owner['current'] ? ' selected' : '') . '>' . self::e($owner['name'] . ($owner['document'] !== '' ? ' · ' . $owner['document'] : '')) . '</option>';
    return '<label class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-px-2.5 !sp-py-0.5 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-service-yellow !sp-text-[10px] !sp-text-service-muted">' . self::e(OwnerCreditService::beneficiaryLabel($credit))
      . '<select class="!sp-h-6 !sp-py-0 !sp-pl-1 !sp-pr-6 !sp-rounded !sp-border-0 !sp-bg-transparent !sp-text-[10px] !sp-font-bold !sp-text-service-navy" name="owner_key" data-owner-credit-owner aria-label="A quién es el crédito">' . $options . '</select></label>';
  }

  /** En el liquidador de una cotización: para quién es el crédito (sin funcionario; solo propietario habilitado por ahora). */
  private static function beneficiarySelect(array $credit): string
  {
    $current = (string) ($credit['beneficiary_type'] ?? 'propietario');
    $options = '';
    foreach (OwnerCreditService::QUOTE_BENEFICIARY_TYPES as $type) {
      $available = in_array($type, OwnerCreditService::AVAILABLE_BENEFICIARY_TYPES, true);
      $options .= '<option value="' . $type . '"' . ($type === $current ? ' selected' : '') . ($available ? '' : ' disabled') . '>' . self::e(OwnerCreditService::BENEFICIARY_TYPES[$type]) . ($available ? '' : ' (próximamente)') . '</option>';
    }
    return '<label class="!sp-inline-flex !sp-items-center !sp-gap-1.5 !sp-px-2.5 !sp-py-0.5 !sp-rounded-full !sp-bg-white !sp-border !sp-border-solid !sp-border-service-yellow !sp-text-[10px] !sp-text-service-muted">¿Para quién es el crédito?'
      . '<select class="!sp-h-6 !sp-py-0 !sp-pl-1 !sp-pr-6 !sp-rounded !sp-border-0 !sp-bg-transparent !sp-text-[10px] !sp-font-bold !sp-text-service-navy" name="beneficiary_type" aria-label="Para quién es el crédito">' . $options . '</select></label>';
  }

  public static function status(string $status): string
  {
    return '<span class="!sp-inline-flex !sp-items-center !sp-px-2.5 !sp-py-1 !sp-rounded-full !sp-border !sp-border-solid !sp-text-[10px] !sp-font-bold ' . (self::STATUS_TONES[$status] ?? self::STATUS_TONES['anulado']) . '">' . self::e(OwnerCreditService::STATUSES[$status] ?? $status) . '</span>';
  }

  /**
   * Guía desplegable "¿Qué es esto?" de una sección. @param array<string,string> $items término => explicación
   */
  private static function guide(string $key, array $items): string
  {
    $rows = '';
    foreach ($items as $term => $text) {
      $rows .= '<li class="!sp-py-1"><b class="!sp-text-service-navy">' . self::e($term) . ':</b> ' . self::e($text) . '</li>';
    }
    return '<details class="!sp-mb-3 !sp-rounded-lg !sp-bg-service-lilac !sp-border !sp-border-solid !sp-border-indigo-100" data-owner-credit-guide="' . self::e($key) . '">'
      . '<summary class="!sp-flex !sp-items-center !sp-gap-1.5 !sp-px-3 !sp-py-2 !sp-cursor-pointer !sp-text-[10px] !sp-font-semibold !sp-text-service-blue">' . self::icon('info', '!sp-w-3.5 !sp-h-3.5') . 'Guía: ¿qué significa cada dato?</summary>'
      . '<ul class="!sp-m-0 !sp-px-3 !sp-pb-3 !sp-pl-7 !sp-list-disc !sp-text-[11px] !sp-leading-relaxed !sp-text-service-muted">' . $rows . '</ul></details>';
  }

  private static function tile(string $label, string $value, string $tone = ''): string
  {
    $box = ['key' => '!sp-border-service-yellow !sp-bg-amber-50/40', 'bad' => '!sp-border-red-200 !sp-bg-red-50/60'][$tone] ?? '!sp-border-slate-200 !sp-bg-slate-50/60';
    return '<div class="!sp-rounded-lg !sp-border !sp-border-solid ' . $box . ' !sp-p-3"><span class="!sp-block !sp-text-[9px] !sp-font-bold !sp-uppercase !sp-tracking-wide !sp-text-service-muted">' . self::e($label) . '</span><strong class="!sp-block !sp-mt-1 !sp-text-sm ' . ($tone === 'bad' ? '!sp-text-red-700' : '!sp-text-service-navy') . '">' . $value . '</strong></div>';
  }

  private static function alert(string $text, string $tone): string
  {
    $classes = $tone === 'bad' ? '!sp-bg-red-50 !sp-text-red-700 !sp-border-red-200' : '!sp-bg-blue-50 !sp-text-blue-800 !sp-border-blue-200';
    return '<p class="!sp-m-0 !sp-flex !sp-items-start !sp-gap-2 !sp-p-3 !sp-rounded-lg !sp-border !sp-border-solid ' . $classes . ' !sp-text-[11px] !sp-font-semibold" role="' . ($tone === 'bad' ? 'alert' : 'status') . '">' . UI::icon('alert', '!sp-w-4 !sp-h-4') . '<span>' . self::e($text) . '</span></p>';
  }

  /** Íconos propios del módulo; el resto se toma de PublicServicesUi. */
  public static function icon(string $name, string $classes = '!sp-w-4 !sp-h-4'): string
  {
    $paths = [
      'cash' => 'M3 7h18v10H3V7zm9 2.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 1 0 0-5zM6 10v4m12-4v4',
      'chart' => 'M4 20V10m6 10V4m6 16v-7m4 7H2',
      'shield' => 'M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6l-8-3zm-3 9 2 2 4-4',
      'target' => 'M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18zm0 4a5 5 0 1 0 0 10 5 5 0 1 0 0-10zm0 4a1 1 0 1 0 0 2 1 1 0 1 0 0-2z',
      'info' => 'M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18zM12 11v5m0-8h.01',
      'chevron' => 'm6 9 6 6 6-6',
    ];
    if (!isset($paths[$name])) return UI::icon($name, $classes);
    return '<svg class="' . $classes . ' !sp-shrink-0" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="' . $paths[$name] . '"></path></svg>';
  }

  public static function money($value, bool $signed = false): string
  {
    $number = (float) $value;
    return ($signed && $number < 0 ? '−' : '') . '$' . number_format(abs($number), 0, ',', '.');
  }

  public static function percent(float $rate): string
  {
    return number_format($rate * 100, 2, ',', '.') . ' %';
  }

  private static function e($value): string
  {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
  }
}
