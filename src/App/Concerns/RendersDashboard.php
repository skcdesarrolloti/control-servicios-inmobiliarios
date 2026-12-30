<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService;
use SCM\Modules\CollectionManagement\CollectionPortfolioService;
use SCM\Support\FuncionarioOptions;

trait RendersDashboard
{
  public function renderPanel(array $overrideConfig = []): string
  {
    $config = array_merge([
      'ticket_url'     => \SCM\Support\CaseLink::base(),
      'preventiva_url' => self::defaultPreventiveReviewUrl(),
      'correctiva_url' => self::defaultCorrectiveReviewUrl(),
      'cotizacion_url' => self::DEFAULT_COTIZACION_URL,
      'acta_url'       => self::DEFAULT_ACTA_URL,
    ], $overrideConfig);
    // El calendario siempre usa la API propia del panel.
    $config['calendar_api_url'] = self::calendarApiUrl();
    unset($config['calendar_app_url']);

    $tabla = $this->db->table('jet_cct_tickets');
    if (!$this->table_exists($tabla)) {
      return '<div class="scm-error">No existe la tabla ' . self::h($tabla) . '.</div>';
    }

    $module = $this->get_servicios_inmobiliarios_module();
    $filterOptions = [
      'tema' => [],
      'my_ticket_topics' => [],
      'estado' => ['Nuevo', 'En proceso'],
      'estado_admin' => [],
      'prioridad' => [],
      'cotizacion_estado' => [],
      'revision_estado' => [],
      'funcionarios' => [],
      'barrios' => [],
    ];
    $calendarAllowedFuncionarios = [];
    $config['calendar_allowed_cargos'] = FuncionarioOptions::panelCargoIds();
    $config['calendar_allowed_funcionarios'] = $calendarAllowedFuncionarios;
    $config['calendar_allowed_employee_ids'] = array_values(array_filter(array_map(static function ($row): string {
      return trim((string) ($row['id_empleado'] ?? ''));
    }, $calendarAllowedFuncionarios)));
    $params = $module->parseParams($_GET);
    $stats = [];
    $tbodyHtml = '';
    $paginationHtml = '';

    $genericTabDefs = $this->get_generic_tab_definitions();
    $tabRaw = trim((string) ($_GET['scm_tab'] ?? ($_GET['tab'] ?? '')));
    $tabKey = mb_strtolower($tabRaw, 'UTF-8');
    $openTopicAliases = [
      'todos' => 'todos',
      'scm-panel-todos' => 'todos',
      'mant' => 'mant',
      'mantenimiento' => 'mant',
      'scm-panel-mant' => 'mant',
      'revision_preventiva' => 'preventiva',
      'revisión preventiva' => 'preventiva',
      'revision preventiva' => 'preventiva',
      'preventiva' => 'preventiva',
      'scm-panel-preventiva' => 'preventiva',
      'entrega' => 'entrega',
      'scm-panel-entrega' => 'entrega',
      'recibo' => 'recibo',
      'scm-panel-recibo' => 'recibo',
      'contractual' => 'contractual',
      'scm-panel-contractual' => 'contractual',
      'servicios_publicos' => 'servicios_publicos',
      'servicios-publicos' => 'servicios_publicos',
      'scm-panel-servicios_publicos' => 'servicios_publicos',
      'contable' => 'contable',
      'scm-panel-contable' => 'contable',
      'certificaciones' => 'certificaciones',
      'scm-panel-certificaciones' => 'certificaciones',
    ];
    $initialOpenTopic = $openTopicAliases[$tabKey] ?? '';

    $genericResults = [];
    foreach (['todos' => ['label' => 'Todos', 'temas' => [], 'prefix' => 'scmtd_']] + $genericTabDefs as $gTabKey => $gTabDef) {
      $gParams = $this->parse_params_generic($_GET, $gTabDef['prefix']);
      $genericResults[$gTabKey] = [
        'params' => $gParams,
        'result' => [
          'rows' => [],
          'stats' => ['total' => 0],
          'pagination' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'total_pages' => 1],
        ],
        'def' => $gTabDef,
        'loaded' => false,
      ];
    }

    $statusBucketDefs = $this->get_status_bucket_definitions();
    $statusTopicDefs = $this->get_status_topic_definitions();
    $statusResults = $this->build_status_bucket_results($statusBucketDefs, $statusTopicDefs, $config, $filterOptions, false);
    $currentEmployeeId = $this->current_employee_id();
    $config['calendar_current_employee_id'] = $currentEmployeeId;
    $myTicketsParams = $this->parse_params_generic($_GET, 'scm_my_');
    $myTicketsParams['fEmpleado'] = $currentEmployeeId !== '' ? $currentEmployeeId : '__sin_funcionario__';
    $myTicketsParams['_scmStatusBucket'] = 'active';
    $myTicketsParams['_scmMyAvailableCategories'] = $this->my_tickets_available_categories($currentEmployeeId);
    $myTicketsParams['_scmMyCategory'] = $this->resolve_my_tickets_category($_GET['scm_my_categoria'] ?? 'mantenimiento', $myTicketsParams['_scmMyAvailableCategories']);
    $myTicketsParams = $this->strip_my_tickets_hidden_filters($myTicketsParams);
    $myTicketsParams['fEstado'] = '';
    $myTicketsParams['_scmExcludeDepartamento'] = 'Servicio al cliente';
    $myTicketsResult = ['tbody' => $this->render_lazy_tickets_placeholder('Abre esta pestaña para cargar tus casos.'), 'pagination_html' => ''];
    $myTicketsStats = ['total' => 0];
    $cotizacionesParams = $this->parse_cotizaciones_mantenimiento_params($_GET, 'scmqt_');
    $cotizacionesResult = [
      'rows' => [],
      'stats' => ['total' => 0, 'no_enviadas' => 0, 'aprobadas' => 0, 'desaprobadas' => 0, 'esperando_respuesta' => 0, 'ordenes_total' => 0, 'valor_total' => 0],
      'pagination' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'total_pages' => 1],
    ];
    $openTopicDefs = [
      'todos' => ['label' => 'Todos'],
      'mant' => ['label' => 'Mantenimiento'],
      'preventiva' => ['label' => 'Preventiva'],
      'entrega' => ['label' => 'Entrega'],
      'recibo' => ['label' => 'Recibo'],
      'contractual' => ['label' => 'Contractual'],
      'servicios_publicos' => ['label' => 'Servicios públicos'],
      'contable' => ['label' => 'Contable'],
      'certificaciones' => ['label' => 'Certificaciones'],
    ];

    $pendingController = $this->get_pending_controller();
    $preventivasPendientesHtml = $this->render_pending_preventivas_shell($_GET);
    $serviciosPublicosPendientesHtml = $this->render_pending_servicios_publicos_shell($_GET);
    $reportesAdministrativosPendientesHtml = in_array('reportes_administrativos_pendientes', $this->currentDashboardAllowedTabs(), true)
      ? $this->renderAdministrativeReportsPanel($pendingController->renderReportesAdministrativosShell($filterOptions))
      : '';
    $actasSatisfaccionHtml = $this->render_ticket_completion_acts_shell($_GET);
    $contratosArrendamientoHtml = $this->renderLeaseContractsPanel();
    $cartasAumentoHtml = '';
    $dashboardPermissionTabs = $this->dashboardPermissionTabs();
    $tabMap = [
      'ini' => 'scm-panel-inicio',
      'inicio' => 'scm-panel-inicio',
      'home' => 'scm-panel-inicio',
      'resumen' => 'scm-panel-inicio',
      'scm-panel-inicio' => 'scm-panel-inicio',
      'vencimientos' => 'scm-panel-inicio',
      'vencimiento' => 'scm-panel-inicio',
      'tickets' => 'scm-panel-abiertos',
      'ticket' => 'scm-panel-abiertos',
      'casos' => 'scm-panel-abiertos',
      'historial' => 'scm-panel-historial-inmueble',
      'historial_inmueble' => 'scm-panel-historial-inmueble',
      'property_history' => 'scm-panel-historial-inmueble',
      'property-history' => 'scm-panel-historial-inmueble',
      'scm-panel-historial-inmueble' => 'scm-panel-historial-inmueble',
      'mi_calendario' => 'scm-panel-inicio',
      'mine' => 'scm-panel-inicio',
      'calendario_equipo' => 'scm-panel-inicio',
      'team' => 'scm-panel-inicio',
      'due' => 'scm-panel-inicio',
      'contract_termination' => 'scm-panel-inicio',
      'contract-termination' => 'scm-panel-inicio',
      'contrato_terminacion' => 'scm-panel-inicio',
      'solicitudes_terminacion' => 'scm-panel-inicio',
      'abiertos' => 'scm-panel-abiertos',
      'abierto' => 'scm-panel-abiertos',
      'scm-panel-abiertos' => 'scm-panel-abiertos',
      'dashboard' => 'scm-panel-metricas-casos',
      'metricas' => 'scm-panel-metricas-casos',
      'métricas' => 'scm-panel-metricas-casos',
      'metrics' => 'scm-panel-metricas-casos',
      'metricas_casos' => 'scm-panel-metricas-casos',
      'scm-panel-metricas' => 'scm-panel-metricas-casos',
      'scm-panel-metricas-casos' => 'scm-panel-metricas-casos',
      'metricas_cotizaciones' => 'scm-panel-metricas-cotizaciones',
      'cotizaciones_metricas' => 'scm-panel-metricas-cotizaciones',
      'scm-panel-metricas-cotizaciones' => 'scm-panel-metricas-cotizaciones',
      'metricas_preventivas' => 'scm-panel-metricas-preventivas',
      'scm-panel-metricas-preventivas' => 'scm-panel-metricas-preventivas',
      'metricas_costo_entrega_recibo' => 'scm-panel-metricas-costo-entrega-recibo',
      'scm-panel-metricas-costo-entrega-recibo' => 'scm-panel-metricas-costo-entrega-recibo',
      'metricas_costo_beneficio' => 'scm-panel-metricas-costo-beneficio',
      'scm-panel-metricas-costo-beneficio' => 'scm-panel-metricas-costo-beneficio',
      'metricas_servicios_publicos' => 'scm-panel-metricas-servicios-publicos',
      'scm-panel-metricas-servicios-publicos' => 'scm-panel-metricas-servicios-publicos',
      'metricas_crecimiento' => 'scm-panel-metricas-crecimiento',
      'crecimiento' => 'scm-panel-metricas-crecimiento',
      'scm-panel-metricas-crecimiento' => 'scm-panel-metricas-crecimiento',
      'metricas_api_docs' => 'scm-panel-metricas-api-docs',
      'api_docs_casos' => 'scm-panel-metricas-api-docs',
      'api_docs_mantenimiento' => 'scm-panel-metricas-api-docs',
      'api_docs_servicios' => 'scm-panel-metricas-api-docs',
      'api_docs_contratos' => 'scm-panel-metricas-api-docs',
      'api_docs_presupuesto' => 'scm-panel-metricas-api-docs',
      'scm-panel-metricas-api-docs' => 'scm-panel-metricas-api-docs',
      'mis_presupuestos' => 'scm-panel-mis-presupuestos',
      'scm-panel-mis-presupuestos' => 'scm-panel-mis-presupuestos',
      'presupuestos_funcionarios' => 'scm-panel-presupuestos-funcionarios',
      'encuestas_atencion' => 'scm-panel-encuestas-atencion',
      'scm-panel-encuestas-atencion' => 'scm-panel-encuestas-atencion',
      'scm-panel-presupuestos-funcionarios' => 'scm-panel-presupuestos-funcionarios',
      'credito_propietario' => 'scm-panel-credito-propietario',
      'metricas_creditos' => 'scm-panel-credito-propietario',
      'creditos' => 'scm-panel-credito-propietario',
      'scm-panel-credito-propietario' => 'scm-panel-credito-propietario',
      'herramienta_pse' => 'scm-panel-herramienta-pse',
      'generar_pse' => 'scm-panel-herramienta-pse',
      'pse' => 'scm-panel-herramienta-pse',
      'scm-panel-herramienta-pse' => 'scm-panel-herramienta-pse',
      'herramienta_mora' => 'scm-panel-herramienta-mora',
      'calculadora_mora' => 'scm-panel-herramienta-mora',
      'mora' => 'scm-panel-herramienta-mora',
      'scm-panel-herramienta-mora' => 'scm-panel-herramienta-mora',
      'herramienta_mercado' => 'scm-panel-herramienta-mercado',
      'calculadora_mercado' => 'scm-panel-herramienta-mercado',
      'mercado' => 'scm-panel-herramienta-mercado',
      'scm-panel-herramienta-mercado' => 'scm-panel-herramienta-mercado',
      'herramienta_aseo' => 'scm-panel-herramienta-aseo',
      'calculadora_aseo' => 'scm-panel-herramienta-aseo',
      'aseo' => 'scm-panel-herramienta-aseo',
      'scm-panel-herramienta-aseo' => 'scm-panel-herramienta-aseo',
      'herramienta_duplicar_inventario' => 'scm-panel-herramienta-duplicar-inventario',
      'scm-panel-herramienta-duplicar-inventario' => 'scm-panel-herramienta-duplicar-inventario',
      'herramienta_fechas_fin' => 'scm-panel-herramienta-fechas-fin',
      'actualizar_fechas_fin' => 'scm-panel-herramienta-fechas-fin',
      'scm-panel-herramienta-fechas-fin' => 'scm-panel-herramienta-fechas-fin',
      'herramienta_ingreso_neto' => 'scm-panel-herramienta-ingreso-neto',
      'simulador_ingreso_neto' => 'scm-panel-herramienta-ingreso-neto',
      'ingreso_neto' => 'scm-panel-herramienta-ingreso-neto',
      'scm-panel-herramienta-ingreso-neto' => 'scm-panel-herramienta-ingreso-neto',
      'herramienta_simulador_credito' => 'scm-panel-herramienta-simulador-credito',
      'simulador_credito' => 'scm-panel-herramienta-simulador-credito',
      'scm-panel-herramienta-simulador-credito' => 'scm-panel-herramienta-simulador-credito',
      'ocupaciones' => 'scm-panel-movimientos-contratos',
      'desocupaciones' => 'scm-panel-movimientos-contratos',
      'ocupaciones_vs_desocupaciones' => 'scm-panel-movimientos-contratos',
      'metricas_por_terminar' => 'scm-panel-movimientos-contratos',
      'metricas_aumentos' => 'scm-panel-movimientos-contratos',
      'cartera_ocupaciones' => 'scm-panel-movimientos-contratos',
      'cartera_desocupaciones' => 'scm-panel-movimientos-contratos',
      'cartera_por_entregar' => 'scm-panel-movimientos-contratos',
      'cartera_informe_desocupaciones' => 'scm-panel-informe-desocupaciones',
      'scm-panel-informe-desocupaciones' => 'scm-panel-informe-desocupaciones',
      'scm-panel-movimientos-contratos' => 'scm-panel-movimientos-contratos',
      'contract_owners' => 'scm-panel-funcionario-contratos',
      'scm-panel-funcionario-contratos' => 'scm-panel-funcionario-contratos',
      'casos_juridicos' => 'scm-panel-casos-juridicos',
      'scm-panel-casos-juridicos' => 'scm-panel-casos-juridicos',
      'gestor_organizacional' => 'scm-panel-gestor-organizacional',
      'scm-panel-gestor-organizacional' => 'scm-panel-gestor-organizacional',
      'postergados' => 'scm-panel-postergados',
      'scm-panel-postergados' => 'scm-panel-postergados',
      'cerrados' => 'scm-panel-cerrados',
      'scm-panel-cerrados' => 'scm-panel-cerrados',
      'mis_tickets' => 'scm-panel-mis-tickets',
      'mis-tickets' => 'scm-panel-mis-tickets',
      'mis tickets' => 'scm-panel-mis-tickets',
      'mis casos' => 'scm-panel-mis-tickets',
      'scm-panel-mis-tickets' => 'scm-panel-mis-tickets',
      'cotizaciones_mantenimiento' => 'scm-panel-cotizaciones-mantenimiento',
      'cotizaciones-mantenimiento' => 'scm-panel-cotizaciones-mantenimiento',
      'cotizaciones' => 'scm-panel-cotizaciones-mantenimiento',
      'scm-panel-cotizaciones-mantenimiento' => 'scm-panel-cotizaciones-mantenimiento',
      'ordenes_mantenimiento' => 'scm-panel-ordenes-mantenimiento',
      'ordenes-mantenimiento' => 'scm-panel-ordenes-mantenimiento',
      'ordenes' => 'scm-panel-ordenes-mantenimiento',
      'scm-panel-ordenes-mantenimiento' => 'scm-panel-ordenes-mantenimiento',
      'actas_satisfaccion' => 'scm-panel-actas-satisfaccion',
      'actas-satisfaccion' => 'scm-panel-actas-satisfaccion',
      'actas sin firmar' => 'scm-panel-actas-satisfaccion',
      'actas firmadas' => 'scm-panel-actas-satisfaccion',
      'scm-panel-actas-satisfaccion' => 'scm-panel-actas-satisfaccion',
      'calendario_actividades' => 'scm-panel-inicio',
      'calendario-actividades' => 'scm-panel-inicio',
      'calendario' => 'scm-panel-inicio',
      'agenda' => 'scm-panel-inicio',
      'scm-panel-calendario-actividades' => 'scm-panel-inicio',
      'notificaciones' => 'scm-panel-admin-notificaciones',
      'notificaciones-administrativas' => 'scm-panel-admin-notificaciones',
      'notificaciones_administrativas' => 'scm-panel-admin-notificaciones',
      'scm-panel-admin-notificaciones' => 'scm-panel-admin-notificaciones',
      'gestiones_cobro' => 'scm-panel-gestiones-cobro',
      'gestiones-cobro' => 'scm-panel-gestiones-cobro',
      'gestiones de cobro' => 'scm-panel-gestiones-cobro',
      'scm-panel-gestiones-cobro' => 'scm-panel-gestiones-cobro',
      'actividades_administrativas' => 'scm-panel-actividades-administrativas',
      'actividades-administrativas' => 'scm-panel-actividades-administrativas',
      'actividades administrativas' => 'scm-panel-actividades-administrativas',
      'scm-panel-actividades-administrativas' => 'scm-panel-actividades-administrativas',
      'contratos_arrendamiento' => 'scm-panel-contratos-arrendamiento',
      'contratos-arrendamiento' => 'scm-panel-contratos-arrendamiento',
      'contratos' => 'scm-panel-contratos-arrendamiento',
      'scm-panel-contratos-arrendamiento' => 'scm-panel-contratos-arrendamiento',
      'preventivas_pendientes' => 'scm-panel-preventivas-pendientes',
      'preventivas-pendientes' => 'scm-panel-preventivas-pendientes',
      'revision preventiva pendientes' => 'scm-panel-preventivas-pendientes',
      'scm-panel-preventivas-pendientes' => 'scm-panel-preventivas-pendientes',
      'servicios_publicos_pendientes' => 'scm-panel-servicios-publicos-pendientes',
      'servicios-publicos-pendientes' => 'scm-panel-servicios-publicos-pendientes',
      'scm-panel-servicios-publicos-pendientes' => 'scm-panel-servicios-publicos-pendientes',
      'liquidador_servicios_publicos' => 'scm-panel-liquidador-servicios-publicos',
      'liquidador-servicios-publicos' => 'scm-panel-liquidador-servicios-publicos',
      'liquidador de servicios publicos' => 'scm-panel-liquidador-servicios-publicos',
      'scm-panel-liquidador-servicios-publicos' => 'scm-panel-liquidador-servicios-publicos',
      'reportes_administrativos_pendientes' => 'scm-panel-reportes-administrativos-pendientes',
      'reportes-administrativos-pendientes' => 'scm-panel-reportes-administrativos-pendientes',
      'scm-panel-reportes-administrativos-pendientes' => 'scm-panel-reportes-administrativos-pendientes',
      'auditoria_canon_aseguradoras' => 'scm-panel-auditoria-canon-aseguradoras',
      'auditoria-canon-aseguradoras' => 'scm-panel-auditoria-canon-aseguradoras',
      'auditoria de canon y aseguradoras' => 'scm-panel-auditoria-canon-aseguradoras',
      'scm-panel-auditoria-canon-aseguradoras' => 'scm-panel-auditoria-canon-aseguradoras',
      'cartas_aumento' => 'scm-panel-cartas-aumento',
      'cartas-aumento' => 'scm-panel-cartas-aumento',
      'cartas de aumento' => 'scm-panel-cartas-aumento',
      'scm-panel-cartas-aumento' => 'scm-panel-cartas-aumento',
      'hojas_cierre' => 'scm-panel-hojas-cierre',
      'revisiones_ocupacion' => 'scm-panel-revisiones-ocupacion',
      'scm-panel-revisiones-ocupacion' => 'scm-panel-revisiones-ocupacion',
      'inventarios_entrega' => 'scm-panel-inventarios-entrega',
      'scm-panel-inventarios-entrega' => 'scm-panel-inventarios-entrega',
      'actas_entrega' => 'scm-panel-actas-entrega',
      'scm-panel-actas-entrega' => 'scm-panel-actas-entrega',
      'revisiones_desocupacion' => 'scm-panel-revisiones-desocupacion',
      'scm-panel-revisiones-desocupacion' => 'scm-panel-revisiones-desocupacion',
      'actas_revision_desocupacion' => 'scm-panel-actas-revision-desocupacion',
      'scm-panel-actas-revision-desocupacion' => 'scm-panel-actas-revision-desocupacion',
      'actas_recibo' => 'scm-panel-actas-recibo',
      'scm-panel-actas-recibo' => 'scm-panel-actas-recibo',
      'hojas-cierre' => 'scm-panel-hojas-cierre',
      'scm-panel-hojas-cierre' => 'scm-panel-hojas-cierre',
    ];
    $initialTab = $tabMap[$tabKey] ?? '';
    $contractSections = ['contracts-ending', 'contract-termination', 'contract-non-renewal'];
    $contractLegacyRoutes = [
      'contracts_ending' => 'contracts-ending', 'contracts-ending' => 'contracts-ending', 'contratos_por_terminar' => 'contracts-ending',
      'contract_termination' => 'contract-termination', 'contract-termination' => 'contract-termination', 'contrato_terminacion' => 'contract-termination', 'solicitudes_terminacion' => 'contract-termination', 'terminacion_contrato' => 'contract-termination',
      'contract_non_renewal' => 'contract-non-renewal', 'contract-non-renewal' => 'contract-non-renewal', 'contrato_no_prorroga' => 'contract-non-renewal', 'solicitudes_no_prorroga' => 'contract-non-renewal', 'no_prorroga_contrato' => 'contract-non-renewal',
    ];
    $requestedContractSection = str_replace('_', '-', trim((string) ($_GET['subtab'] ?? $_GET['scm_subtab'] ?? '')));
    $activeContractSection = 'scm-home-calendar-section-' . ($contractLegacyRoutes[$tabKey] ?? (in_array($requestedContractSection, $contractSections, true) ? $requestedContractSection : 'contracts-ending'));
    if ($tabKey === 'actividades_contractuales' || isset($contractLegacyRoutes[$tabKey]) || ($initialTab === 'scm-panel-inicio' && in_array($requestedContractSection, $contractSections, true))) {
      $initialTab = 'scm-panel-actividades-contractuales';
    }
    $administrativeActivityTabs = [
      'gestiones_cobro' => [
        'panel' => 'scm-panel-gestiones-cobro',
        'label' => $dashboardPermissionTabs['gestiones_cobro'] ?? 'Gestiones de cobro',
      ],
      'cotizaciones_mantenimiento' => [
        'panel' => 'scm-panel-cotizaciones-mantenimiento',
        'label' => $dashboardPermissionTabs['cotizaciones_mantenimiento'] ?? 'Cotizaciones de Mantenimiento',
      ],
      'ordenes_mantenimiento' => [
        'panel' => 'scm-panel-ordenes-mantenimiento',
        'label' => $dashboardPermissionTabs['ordenes_mantenimiento'] ?? 'Órdenes de Mantenimiento',
      ],
      'actas_satisfaccion' => [
        'panel' => 'scm-panel-actas-satisfaccion',
        'label' => $dashboardPermissionTabs['actas_satisfaccion'] ?? 'Actas de satisfacción',
      ],
      'preventivas_pendientes' => [
        'panel' => 'scm-panel-preventivas-pendientes',
        'label' => $dashboardPermissionTabs['preventivas_pendientes'] ?? 'Revisión Preventiva',
      ],
      'servicios_publicos_pendientes' => [
        'panel' => 'scm-panel-servicios-publicos-pendientes',
        'label' => $dashboardPermissionTabs['servicios_publicos_pendientes'] ?? 'Revisiones de Servicios Públicos',
      ],
      'liquidador_servicios_publicos' => [
        'panel' => 'scm-panel-liquidador-servicios-publicos',
        'label' => $dashboardPermissionTabs['liquidador_servicios_publicos'] ?? 'Liquidador de servicios publicos',
      ],
      'reportes_administrativos_pendientes' => [
        'panel' => 'scm-panel-reportes-administrativos-pendientes',
        'label' => $dashboardPermissionTabs['reportes_administrativos_pendientes'] ?? 'Reportes Administrativos',
      ],
      'auditoria_canon_aseguradoras' => [
        'panel' => 'scm-panel-auditoria-canon-aseguradoras',
        'label' => $dashboardPermissionTabs['auditoria_canon_aseguradoras'] ?? 'Auditoría de canon y aseguradoras',
      ],
      'cartas_aumento' => [
        'panel' => 'scm-panel-cartas-aumento',
        'label' => $dashboardPermissionTabs['cartas_aumento'] ?? 'Cartas de aumento',
      ],
      'hojas_cierre' => [
        'panel' => 'scm-panel-hojas-cierre',
        'label' => $dashboardPermissionTabs['hojas_cierre'] ?? 'Hojas de cierre',
      ],
      'historial_inmueble' => [
        'panel' => 'scm-panel-historial-inmueble',
        'label' => $dashboardPermissionTabs['historial_inmueble'] ?? 'Historial inmueble',
      ],
      'revisiones_ocupacion' => [
        'panel' => 'scm-panel-revisiones-ocupacion',
        'label' => $dashboardPermissionTabs['revisiones_ocupacion'] ?? 'Revisiones antes de la ocupación',
      ],
      'inventarios_entrega' => [
        'panel' => 'scm-panel-inventarios-entrega',
        'label' => $dashboardPermissionTabs['inventarios_entrega'] ?? 'Inventarios',
      ],
      'actas_entrega' => [
        'panel' => 'scm-panel-actas-entrega',
        'label' => $dashboardPermissionTabs['actas_entrega'] ?? 'Actas de entrega',
      ],
      'revisiones_desocupacion' => [
        'panel' => 'scm-panel-revisiones-desocupacion',
        'label' => $dashboardPermissionTabs['revisiones_desocupacion'] ?? 'Revisiones antes de la desocupación',
      ],
      'actas_revision_desocupacion' => [
        'panel' => 'scm-panel-actas-revision-desocupacion',
        'label' => $dashboardPermissionTabs['actas_revision_desocupacion'] ?? 'Actas de revisión',
      ],
      'actas_recibo' => [
        'panel' => 'scm-panel-actas-recibo',
        'label' => $dashboardPermissionTabs['actas_recibo'] ?? 'Actas de recibo',
      ],
    ];
    $administrativePanelToTab = [];
    foreach ($administrativeActivityTabs as $activityTabKey => $activityDef) {
      $administrativePanelToTab[(string) ($activityDef['panel'] ?? '')] = $activityTabKey;
    }
    $initialAdministrativeActivityKey = $administrativePanelToTab[$initialTab] ?? '';
    if ($initialAdministrativeActivityKey !== '') {
      $initialTab = 'scm-panel-actividades-administrativas';
    }
    if ($initialTab === '' && $initialOpenTopic !== '') {
      $initialTab = 'scm-panel-abiertos';
    }
    $iframeModeRaw = mb_strtolower(trim((string) ($_GET['scm_iframe'] ?? ($_GET['iframe'] ?? ''))), 'UTF-8');
    $iframeMode = in_array($iframeModeRaw, ['1', 'true', 'yes', 'si'], true);

    $dashboardAllowedTabs = $this->currentDashboardAllowedTabs();
    $dashboardPermissionConfig = $this->dashboardPermissionsConfig();
    $dashboardAllowedActions = $this->currentDashboardAllowedActions();
    $dashboardActionPermissionCatalog = $this->dashboardActionPermissionCatalog();
    $dashboardActionPermissionConfig = $this->dashboardActionPermissionsConfig();
    $dashboardCargoOptions = $this->getDashboardCargoOptions();
    $dashboardFuncionarioCargoIds = FuncionarioOptions::panelCargoIds();
    $adminDuePopupCargoIds = $this->adminDuePopupCargoIdsConfig();
    $canManageDashboardPermissions = $this->canManageDashboardPermissions();
    $canManagePublicPqrSettings = $this->canManagePublicPqrSettings();
    $canManageInternalNotificationSettings = $this->canManageInternalNotificationSettings();
    $cartasAumentoHtml = $this->renderRentIncreaseLettersPanel();
    $ordenesMantenimientoHtml = in_array('ordenes_mantenimiento', $dashboardAllowedTabs, true) ? $this->renderMaintenanceOrdersPanel() : '';
    $liquidadorServiciosPublicosHtml = $this->renderPublicServicesLiquidatorPanel();
    $allowedAdministrativeActivityTabs = [];
    foreach (array_keys($administrativeActivityTabs) as $activityTabKey) {
      if (in_array($activityTabKey, $dashboardAllowedTabs, true)) {
        $allowedAdministrativeActivityTabs[] = $activityTabKey;
      }
    }
    $canAccessAdministrativeCalendar = in_array('calendario_actividades', $dashboardAllowedTabs, true);
    $canAccessContractActivities = in_array('actividades_contractuales', $dashboardAllowedTabs, true);
    $firstMetricsPanel = 'scm-panel-metricas-casos';
    foreach (['metricas_casos' => 'scm-panel-metricas-casos', 'metricas_cotizaciones' => 'scm-panel-metricas-cotizaciones', 'metricas_preventivas' => 'scm-panel-metricas-preventivas', 'metricas_costo_entrega_recibo' => 'scm-panel-metricas-costo-entrega-recibo', 'metricas_costo_beneficio' => 'scm-panel-metricas-costo-beneficio', 'metricas_servicios_publicos' => 'scm-panel-metricas-servicios-publicos', 'metricas_contratos' => 'scm-panel-movimientos-contratos', 'metricas_crecimiento' => 'scm-panel-metricas-crecimiento', 'metricas_api_docs' => 'scm-panel-metricas-api-docs'] as $metricTab => $metricPanel) {
      if (in_array($metricTab, $dashboardAllowedTabs, true)) {
        $firstMetricsPanel = $metricPanel;
        break;
      }
    }
    // Cada sub-pestaña de Inicio y de Actividades contractuales tiene su propio permiso.
    $calendarSectionPermissions = [
      'scm-home-calendar-section-mine' => 'mi_calendario',
      'scm-home-calendar-section-team' => 'calendario_equipo',
      'scm-home-calendar-section-due' => 'vencimientos',
      'scm-home-calendar-section-contracts-ending' => 'contratos_por_terminar',
      'scm-home-calendar-section-contract-termination' => 'solicitudes_terminacion',
      'scm-home-calendar-section-contract-non-renewal' => 'solicitudes_no_prorroga',
    ];
    $sectionAllowed = static function (string $sectionId) use ($calendarSectionPermissions, $dashboardAllowedTabs): bool {
      $permission = $calendarSectionPermissions[$sectionId] ?? '';
      return $permission === '' || in_array($permission, $dashboardAllowedTabs, true);
    };
    $firstAllowedSection = static function (array $sectionIds) use ($sectionAllowed): string {
      foreach ($sectionIds as $sectionId) {
        if ($sectionAllowed($sectionId)) return $sectionId;
      }
      return (string) ($sectionIds[0] ?? '');
    };
    if (!$sectionAllowed($activeContractSection)) {
      $activeContractSection = $firstAllowedSection(['scm-home-calendar-section-contracts-ending', 'scm-home-calendar-section-contract-termination', 'scm-home-calendar-section-contract-non-renewal']);
    }
    $canAccessAdministrativeActivities = !empty($allowedAdministrativeActivityTabs);

    $dashboardPanelToTab = [
      'scm-panel-inicio' => 'calendario_actividades',
      'scm-panel-abiertos' => 'abiertos',
      'scm-panel-postergados' => 'postergados',
      'scm-panel-cerrados' => 'cerrados',
      'scm-panel-mis-tickets' => 'mis_tickets',
      'scm-panel-actividades-administrativas' => 'actividades_administrativas',
      'scm-panel-actividades-contractuales' => 'actividades_contractuales',
      'scm-panel-contratos-arrendamiento' => 'contratos_arrendamiento',
      'scm-panel-admin-notificaciones' => 'notificaciones',
      'scm-panel-metricas-casos' => 'metricas_casos',
      'scm-panel-metricas-cotizaciones' => 'metricas_cotizaciones',
      'scm-panel-metricas-preventivas' => 'metricas_preventivas',
      'scm-panel-metricas-costo-entrega-recibo' => 'metricas_costo_entrega_recibo',
      'scm-panel-metricas-costo-beneficio' => 'metricas_costo_beneficio',
      'scm-panel-metricas-servicios-publicos' => 'metricas_servicios_publicos',
      'scm-panel-metricas-crecimiento' => 'metricas_crecimiento',
      'scm-panel-metricas-api-docs' => 'metricas_api_docs',
      'scm-panel-mis-presupuestos' => 'mis_presupuestos',
      'scm-panel-presupuestos-funcionarios' => 'presupuestos_funcionarios',
      'scm-panel-encuestas-atencion' => 'encuestas_atencion',
      'scm-panel-credito-propietario' => 'credito_propietario',
      'scm-panel-movimientos-contratos' => 'metricas_contratos',
      'scm-panel-funcionario-contratos' => 'funcionario_contratos',
      'scm-panel-casos-juridicos' => 'casos_juridicos',
      'scm-panel-gestor-organizacional' => 'gestor_organizacional',
      'scm-panel-herramienta-pse' => 'herramienta_pse',
      'scm-panel-herramienta-mora' => 'herramienta_mora',
      'scm-panel-herramienta-mercado' => 'herramienta_mercado',
      'scm-panel-herramienta-aseo' => 'herramienta_aseo',
      'scm-panel-herramienta-duplicar-inventario' => 'herramienta_duplicar_inventario',
      'scm-panel-herramienta-fechas-fin' => 'herramienta_fechas_fin',
      'scm-panel-herramienta-ingreso-neto' => 'herramienta_ingreso_neto',
      'scm-panel-herramienta-simulador-credito' => 'herramienta_simulador_credito',
    ];
    if ($initialTab !== '') {
      $initialTabPermissionKey = $dashboardPanelToTab[$initialTab] ?? '';
      if ($initialTabPermissionKey === 'actividades_administrativas') {
        if ($initialAdministrativeActivityKey !== '' && !in_array($initialAdministrativeActivityKey, $allowedAdministrativeActivityTabs, true)) {
          $initialAdministrativeActivityKey = '';
        }
        if (!$canAccessAdministrativeActivities) {
          $initialTab = '';
        }
      } elseif ($initialTabPermissionKey !== '' && !in_array($initialTabPermissionKey, $dashboardAllowedTabs, true)) {
        $initialTab = '';
      }
    }
    if ($initialTab === '') {
      // Todos entran por Inicio: bienvenida, agenda del día y accesos rápidos según sus permisos.
      $initialTab = 'scm-panel-inicio';
    }
    if ($initialAdministrativeActivityKey === '' || !in_array($initialAdministrativeActivityKey, $allowedAdministrativeActivityTabs, true)) {
      $initialAdministrativeActivityKey = (string) ($allowedAdministrativeActivityTabs[0] ?? '');
    }

    $activeOpenTopic = isset($openTopicDefs[$initialOpenTopic]) ? $initialOpenTopic : 'mant';
    $hydrateMaintenanceRows = false;
    $result = [
      'rows' => [],
      'stats' => ['total' => 0],
      'pagination' => ['page' => 1, 'per_page' => 10, 'total' => 0, 'total_pages' => 1],
      'tbody' => '',
      'pagination_html' => '',
    ];
    $stats = is_array($result['stats'] ?? null) ? $result['stats'] : [];
    $tbodyHtml = $hydrateMaintenanceRows
      ? (string)($result['tbody'] ?? '')
      : $this->render_lazy_tickets_placeholder('Abre Mantenimiento para cargar los casos.');
    $paginationHtml = $hydrateMaintenanceRows ? (string)($result['pagination_html'] ?? '') : '';

    $homeNameParts = preg_split('/\s+/u', trim((string) Auth::user()), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $homeFirstName = isset($homeNameParts[0]) ? mb_convert_case((string) $homeNameParts[0], MB_CASE_TITLE, 'UTF-8') : '';

    $nonce = \SCM\Core\App::csrf()->token(self::NONCE_KEY);
    $apiUrl = defined('SCM_BASE_URL') ? (SCM_BASE_URL . '/api.php') : '/api.php';
    $runtimeData = [
      'ajaxUrl'      => $apiUrl,
      'baseUrl'      => rtrim((string) (defined('SCM_BASE_URL') ? SCM_BASE_URL : ''), '/'),
      'nonce'        => $nonce,
      'config'       => $config,
      'indicativos'  => $this->getIndicativoOptions(),
      'funcionarios' => $filterOptions['funcionarios'] ?? [],
      'initialTab' => $initialTab,
      'initialOpenTopic' => $initialOpenTopic,
      'iframeMode' => $iframeMode,
      'initialFilters' => array_map(
        static fn($value): string => is_scalar($value) ? trim((string) $value) : '',
        $_GET
      ),
      'guide'   => [
        'enabled' => true,
        'title'   => 'Guia de uso',
        'html'    => '<ul><li>Usa filtros para acotar resultados.</li><li>Estado de actualizacion = casos de mantenimiento y preventivos al dia o atrasados segun Configurar Vencimientos.</li><li>Sin actualizar desde gestion = dias desde la ultima actualizacion o seguimiento.</li></ul>',
      ],
      'actions' => [
        'mant'            => self::AJAX_ACTION,
        'seg'             => self::AJAX_SEGUIMIENTO,
        'nota'            => self::AJAX_NOTA,
        'ticket_response' => self::AJAX_TICKET_RESPONSE,
        'postpone_ticket' => self::AJAX_POSTPONE_TICKET,
        'status_tickets'  => self::AJAX_STATUS_TICKETS,
        'my_tickets'      => self::AJAX_MY_TICKETS,
        'export_cases_excel' => self::AJAX_EXPORT_CASES_EXCEL,
        'cotizaciones_mantenimiento' => self::AJAX_COTIZACIONES_MANTENIMIENTO,
        'actas_satisfaccion' => self::AJAX_TICKET_COMPLETION_LIST,
        'revision_correctiva' => self::AJAX_CORRECTIVE_REVIEW,
        'revision_preventiva' => self::AJAX_PREVENTIVE_REVIEW,
        'revision_entrega' => self::AJAX_DELIVERY_REVIEW,
        'inventario' => self::AJAX_INVENTORY,
        'acta_entrega' => self::AJAX_DELIVERY_ACT,
        'revision_recibo' => self::AJAX_RECEIPT_REVIEW,
        'acta_recibo' => self::AJAX_RECEIPT_ACT,
        'recibo_aseguradora' => self::AJAX_RECEIPT_INSURER,
        'cobro_manual' => self::AJAX_CASE_MANUAL_CHARGE,
        'inventory_draft' => self::AJAX_INVENTORY_DRAFT,
        'inventory_voice' => self::AJAX_INVENTORY_VOICE,
        'inventory_duplicate' => self::AJAX_INVENTORY_DUPLICATE,
        'delete_cotizacion' => self::AJAX_DELETE_COTIZACION,
        'approve_cotizacion' => self::AJAX_APPROVE_COTIZACION,
        'cotizacion_form_context' => self::AJAX_COTIZACION_FORM_CONTEXT,
        'cotizacion_save' => self::AJAX_COTIZACION_SAVE,
        'cotizacion_order_context' => self::AJAX_COTIZACION_ORDER_CONTEXT,
        'cotizacion_order_save' => self::AJAX_COTIZACION_ORDER_SAVE,
        'cotizacion_bank_save' => self::AJAX_COTIZACION_BANK_SAVE,
        'cotizacion_order_response' => self::AJAX_COTIZACION_ORDER_RESPONSE,
        'cotizacion_pdf' => self::AJAX_COTIZACION_MANTENIMIENTO_PDF,
        'cotizacion_order_pdf' => self::AJAX_COTIZACION_ORDER_PDF,
        'send_cotizacion' => self::AJAX_SEND_COTIZACION_MANTENIMIENTO,
        'activate_ticket' => self::AJAX_ACTIVATE_TICKET,
        'cotizacion_response' => self::AJAX_COTIZACION_RESPONSE,
        'repair_followup_notice' => self::AJAX_REPAIR_FOLLOWUP_NOTICE,
        'close_ticket'    => self::AJAX_CLOSE_TICKET,
        'contacts_update' => self::AJAX_CONTACTS_UPDATE,
        'todos'           => self::AJAX_TODOS,
        'entrega'         => self::AJAX_ENTREGA,
        'preventiva'      => self::AJAX_PREVENTIVA,
        'recibo'          => self::AJAX_RECIBO,
        'contable'        => self::AJAX_CONTABLE,
        'certificaciones' => self::AJAX_CERTIFICACIONES,
        'contractual'     => self::AJAX_CONTRACTUAL,
        'servicios_publicos' => self::AJAX_SERVICIOS_PUBLICOS_CASOS,
        'preventivas_pendientes' => self::AJAX_PREVENTIVAS_PENDIENTES,
        'servicios_publicos_pendientes' => self::AJAX_SERVICIOS_PUBLICOS_PENDIENTES,
        'revision_servicios_publicos' => self::AJAX_REVISION_SERVICIOS_PUBLICOS,
        'public_services_liquidator_search' => self::AJAX_PUBLIC_SERVICES_LIQUIDATOR_SEARCH,
        'public_services_liquidator_calculate' => self::AJAX_PUBLIC_SERVICES_LIQUIDATOR_CALCULATE,
        'public_services_liquidator_generate' => self::AJAX_PUBLIC_SERVICES_LIQUIDATOR_GENERATE,
        'reportes_administrativos_pendientes' => self::AJAX_REPORTES_ADMINISTRATIVOS_PENDIENTES,
        'admin_due_calendar' => self::AJAX_ADMIN_DUE_CALENDAR,
        'dashboard_alerts' => self::AJAX_DASHBOARD_ALERTS,
        'admin_due_case' => self::AJAX_ADMIN_DUE_CASE,
        'admin_due_settings_save' => self::AJAX_ADMIN_DUE_SETTINGS_SAVE,
        'contratos_arrendamiento' => self::AJAX_CONTRATOS_ARRENDAMIENTO,
        'contrato_recibido' => self::AJAX_CONTRATO_RECIBIDO,
        'contrato_ultima_preventiva' => self::AJAX_CONTRATO_ULTIMA_PREVENTIVA,
        'crear_ticket_administrativo' => self::AJAX_CREAR_TICKET_ADMINISTRATIVO,
        'aprobar_reporte_administrativo' => self::AJAX_APROBAR_REPORTE_ADMINISTRATIVO,
        'desaprobar_reporte_administrativo' => self::AJAX_DESAPROBAR_REPORTE_ADMINISTRATIVO,
        'damage_magnitude' => self::AJAX_DAMAGE_MAGNITUDE,
        'classify_magnitude' => self::AJAX_CLASSIFY_MAGNITUDE,
        'save_case_magnitude' => self::AJAX_SAVE_CASE_MAGNITUDE,
        'edit_case_data' => self::AJAX_EDIT_CASE_DATA,
        'save_property_location' => self::AJAX_SAVE_PROPERTY_LOCATION,
        'trasladar_caso' => self::AJAX_TRASLADAR_CASO,
        'asignar_pqr_publico' => self::AJAX_ASIGNAR_PQR_PUBLICO,
        'filtrar_pqr_publico' => self::AJAX_FILTER_PQR_PUBLICO,
        'guardar_corresponsable_pqr_publico' => self::AJAX_GUARDAR_CORRESPONSABLE_PQR_PUBLICO,
        'notif_responsable_pqr' => self::AJAX_GUARDAR_NOTIF_RESPONSABLE_PQR,
        'ticket_topic_settings_save' => self::AJAX_TICKET_TOPIC_SETTINGS_SAVE,
        'case_catalog_settings_save' => self::AJAX_CASE_CATALOG_SETTINGS_SAVE,
        'dashboard_permissions_read' => self::AJAX_DASHBOARD_PERMISSIONS_READ,
        'dashboard_permissions_save' => self::AJAX_DASHBOARD_PERMISSIONS_SAVE,
        'calendar_cita_notify' => self::AJAX_CALENDAR_CITA_NOTIFY,
        'admin_notifications_recipients' => self::AJAX_ADMIN_NOTIFICATIONS_RECIPIENTS,
        'admin_notifications_panel' => self::AJAX_ADMIN_NOTIFICATIONS_PANEL,
        'admin_notifications_stats' => self::AJAX_ADMIN_NOTIFICATIONS_STATS,
        'admin_notifications_send' => self::AJAX_ADMIN_NOTIFICATIONS_SEND,
        'admin_notifications_import' => self::AJAX_ADMIN_NOTIFICATIONS_IMPORT,
        'admin_notifications_payment_receipts_import' => self::AJAX_ADMIN_NOTIFICATIONS_PAYMENT_RECEIPTS_IMPORT,
        'admin_notifications_queue' => self::AJAX_ADMIN_NOTIFICATIONS_QUEUE,
        'admin_notifications_queue_delete' => self::AJAX_ADMIN_NOTIFICATIONS_QUEUE_DELETE,
        'admin_notifications_queue_message' => self::AJAX_ADMIN_NOTIFICATIONS_QUEUE_MESSAGE,
        'admin_notifications_filtered_ids' => self::AJAX_ADMIN_NOTIFICATIONS_FILTERED_IDS,
        'admin_notifications_community_get' => self::AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_GET,
        'admin_notifications_community_save' => self::AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_SAVE,
        'admin_notifications_community_contracts' => self::AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_CONTRACTS,
        'admin_notifications_community_link' => self::AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_LINK,
        'admin_notifications_community_catalog_add' => self::AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_CATALOG_ADD,
        'admin_notifications_payment_receipts_confirm' => self::AJAX_ADMIN_NOTIFICATIONS_PAYMENT_RECEIPTS_CONFIRM,
        'admin_notifications_queue_export' => self::AJAX_ADMIN_NOTIFICATIONS_QUEUE_EXPORT,
        'admin_notifications_collection' => self::AJAX_ADMIN_NOTIFICATIONS_COLLECTION,
        'admin_notifications_collection_options' => self::AJAX_ADMIN_NOTIFICATIONS_COLLECTION_OPTIONS,
        'admin_notifications_collection_queue' => self::AJAX_ADMIN_NOTIFICATIONS_COLLECTION_QUEUE,
        'admin_notifications_collection_log' => self::AJAX_ADMIN_NOTIFICATIONS_COLLECTION_LOG,
        'collection_portfolio_import' => self::AJAX_COLLECTION_PORTFOLIO_IMPORT,
        'collection_portfolio_action' => self::AJAX_COLLECTION_PORTFOLIO_ACTION,
        'collection_portfolio_pdf' => self::AJAX_COLLECTION_PORTFOLIO_PDF,
        'collection_portfolio_timeline' => self::AJAX_COLLECTION_PORTFOLIO_TIMELINE,
        'collection_queue_message' => self::AJAX_COLLECTION_QUEUE_MESSAGE,
        'internal_notifications_save' => self::AJAX_INTERNAL_NOTIFICATIONS_SAVE,
        'internal_events_sync' => self::AJAX_INTERNAL_EVENTS_SYNC,
        'public_pqr_settings_read' => self::AJAX_PUBLIC_PQR_SETTINGS_READ,
        'internal_notifications_read' => self::AJAX_INTERNAL_NOTIFICATIONS_READ,
        'metrics_execution' => self::AJAX_METRICS_EXECUTION,
        'dashboard_home' => self::AJAX_DASHBOARD_HOME,
        'property_history_report' => self::AJAX_PROPERTY_HISTORY_REPORT,
        'property_history_pdf' => self::AJAX_PROPERTY_HISTORY_PDF,
        'contract_termination_requests' => self::AJAX_CONTRACT_TERMINATION_REQUESTS,
        'contract_termination_respond' => self::AJAX_CONTRACT_TERMINATION_RESPOND,
        'contract_request_delete' => self::AJAX_CONTRACT_REQUEST_DELETE,
        'contract_request_reopen' => self::AJAX_CONTRACT_REQUEST_REOPEN,
        'contract_non_renewal_requests' => self::AJAX_CONTRACT_NON_RENEWAL_REQUESTS,
        'contract_non_renewal_respond' => self::AJAX_CONTRACT_NON_RENEWAL_RESPOND,
        'contracts_ending_months' => self::AJAX_CONTRACTS_ENDING_MONTHS,
        'contracts_ending_create_retention' => self::AJAX_CONTRACTS_ENDING_CREATE_RETENTION,
        'contracts_ending_import_preview' => self::AJAX_CONTRACTS_ENDING_IMPORT_PREVIEW,
        'contracts_ending_import_apply' => self::AJAX_CONTRACTS_ENDING_IMPORT_APPLY,
        'contracts_ending_renewal_save' => self::AJAX_CONTRACTS_ENDING_RENEWAL_SAVE,
        'contracts_ending_history' => self::AJAX_CONTRACTS_ENDING_HISTORY,
        'contracts_ending_history_manage' => self::AJAX_CONTRACTS_ENDING_HISTORY_MANAGE,
        'contracts_ending_case' => self::AJAX_CONTRACTS_ENDING_CASE,
        'contract_receipt_settings_read' => self::AJAX_CONTRACT_RECEIPT_SETTINGS_READ,
        'contract_receipt_settings_save' => self::AJAX_CONTRACT_RECEIPT_SETTINGS_SAVE,
        'dashboard_metrics' => self::AJAX_DASHBOARD_METRICS,
        'contract_movements' => self::AJAX_CONTRACT_MOVEMENTS,
        'contract_simi_audit' => self::AJAX_CONTRACT_SIMI_AUDIT,
        'contract_end_date' => self::AJAX_CONTRACT_END_DATE,
        'case_metrics' => self::AJAX_CASE_METRICS,
        'quote_metrics' => self::AJAX_QUOTE_METRICS,
        'maintenance_metrics' => self::AJAX_MAINTENANCE_METRICS,
        'maintenance_cost_benefit' => self::AJAX_MAINTENANCE_COST_BENEFIT,
        'quote_response_date' => self::AJAX_QUOTE_RESPONSE_DATE,
        'quote_assign_property' => self::AJAX_QUOTE_ASSIGN_PROPERTY,
        'quote_ledger_update' => self::AJAX_QUOTE_LEDGER_UPDATE,
        'quote_ledger' => self::AJAX_QUOTE_LEDGER,
        'contract_owners' => self::AJAX_CONTRACT_OWNERS,
        'contract_owners_save' => self::AJAX_CONTRACT_OWNERS_SAVE,
        'dashboard_filter_options' => self::AJAX_DASHBOARD_FILTER_OPTIONS,
        'canon_insurance_audit_list' => self::AJAX_CANON_INSURANCE_AUDIT_LIST,
        'canon_insurance_audit_import' => self::AJAX_CANON_INSURANCE_AUDIT_IMPORT,
        'canon_insurance_audit_observation' => self::AJAX_CANON_INSURANCE_AUDIT_OBSERVATION,
        'canon_insurance_audit_report' => self::AJAX_CANON_INSURANCE_AUDIT_REPORT,
        'canon_insurance_audit_mandates' => self::AJAX_CANON_INSURANCE_AUDIT_MANDATES,
        'canon_insurance_audit_link_mandate' => self::AJAX_CANON_INSURANCE_AUDIT_LINK_MANDATE,
        'canon_insurance_audit_requests' => self::AJAX_CANON_INSURANCE_AUDIT_REQUESTS,
        'canon_insurance_audit_update_request' => self::AJAX_CANON_INSURANCE_AUDIT_UPDATE_REQUEST,
        'canon_insurance_audit_update_platform_values' => self::AJAX_CANON_INSURANCE_AUDIT_UPDATE_PLATFORM_VALUES,
        'canon_insurance_audit_purge' => self::AJAX_CANON_INSURANCE_AUDIT_PURGE,
        'rent_increase_letters_list' => self::AJAX_RENT_INCREASE_LETTERS_LIST,
        'rent_increase_letters_create' => self::AJAX_RENT_INCREASE_LETTERS_CREATE,
        'maintenance_orders_list' => self::AJAX_MAINTENANCE_ORDERS_LIST,
        'maintenance_orders_detail' => self::AJAX_MAINTENANCE_ORDERS_DETAIL,
        'maintenance_orders_delete' => self::AJAX_MAINTENANCE_ORDERS_DELETE,
        'maintenance_orders_quotes' => self::AJAX_MAINTENANCE_ORDERS_QUOTES,
        'lease_contract_view' => self::AJAX_LEASE_CONTRACT_VIEW,
        'lease_contract_send' => self::AJAX_LEASE_CONTRACT_SEND,
        'lease_contract_desist' => self::AJAX_LEASE_CONTRACT_DESIST,
        'lease_contract_vacate' => self::AJAX_LEASE_CONTRACT_VACATE,
        'lease_contract_vacate_void' => self::AJAX_LEASE_CONTRACT_VACATE_VOID,
        'vacate_report_data' => self::AJAX_VACATE_REPORT_DATA,
        'vacate_report_save' => self::AJAX_VACATE_REPORT_SAVE,
        'vacate_report_send' => self::AJAX_VACATE_REPORT_SEND,
        'lease_contract_create' => self::AJAX_LEASE_CONTRACT_CREATE,
        'lease_contract_resend_acts' => self::AJAX_LEASE_CONTRACT_RESEND_ACTS,
        'lease_contract_annexes_ok' => self::AJAX_LEASE_CONTRACT_ANNEXES_OK,
        // Guía
        'guide_gcd_read' => self::AJAX_GUIDE_GCD_READ,
        'guide_gcd_save' => self::AJAX_GUIDE_GCD_SAVE,
        'guide_gcd_del'  => self::AJAX_GUIDE_GCD_DEL,
        'guide_grt_read' => self::AJAX_GUIDE_GRT_READ,
        'guide_grt_save' => self::AJAX_GUIDE_GRT_SAVE,
        'guide_grt_del'  => self::AJAX_GUIDE_GRT_DEL,
        'guide_gac_read' => self::AJAX_GUIDE_GAC_READ,
        'guide_gac_save' => self::AJAX_GUIDE_GAC_SAVE,
        'guide_gac_del'  => self::AJAX_GUIDE_GAC_DEL,
        'guide_gac_cats' => self::AJAX_GUIDE_GAC_CATS,
      ],
      'dashboardPermissions' => [
        'canManage' => $canManageDashboardPermissions,
        'cargo' => Auth::userCargo(),
        'allowedTabs' => $dashboardAllowedTabs,
        'tabs' => $dashboardPermissionTabs,
        'cargos' => $dashboardCargoOptions,
        'permissions' => $dashboardPermissionConfig,
        'actionCatalog' => $dashboardActionPermissionCatalog,
        'actionPermissions' => $dashboardActionPermissionConfig,
        'allowedActions' => $dashboardAllowedActions,
        'employeeCargoIds' => $dashboardFuncionarioCargoIds,
        'adminDuePopupCargoIds' => $adminDuePopupCargoIds,
      ],
      'caseExecutorOptions' => $this->caseExecutorOptions(),
      'caseHelpTopics' => \SCM\Support\PanelCaseCatalog::helpTopics(),
      // Las visibles en el panel sin las marcadas solo para el comercial (Panel de cada categoría, fila compartida).
      'calendarCategoryIds' => \SCM\Modules\Calendar\CalendarCategoryPanels::offeredHere($this->db, \SCM\Support\PanelCaseCatalog::calendarCategoryIds()),
      'actionPermissions' => [
        'actions' => array_fill_keys($dashboardAllowedActions, true),
        'maintenanceQuoteManage' => (
          $this->canUseDashboardAction('quote_manage')
          || $this->canUseDashboardAction('quote_create')
          || $this->canUseDashboardAction('quote_edit')
          || $this->canUseDashboardAction('quote_send')
          || $this->canUseDashboardAction('quote_order_create')
        ),
        'maintenanceQuoteDecide' => $this->canUseDashboardAction('quote_approve') || $this->canUseDashboardAction('quote_delete'),
      ],
      'duePopup' => [
        'enabled' => $this->shouldShowAdminDuePopup(),
        'cargoIds' => $adminDuePopupCargoIds,
      ],
      'alertPopup' => [
        'enabled' => $this->dashboardAlertKeysForCurrentCargo() !== [],
        'keys' => $this->dashboardAlertKeysForCurrentCargo(),
        'tabs' => $this->dashboardAlertsByMenuTabForCurrentCargo(),
        // Resumen del día en Inicio: no depende del interruptor de los popups automáticos.
        'summary' => $this->dashboardSummaryKeysForCurrentCargo() !== [],
      ],
      // Configuración › Popups y avisos: cómo salen los popups de este cargo.
      'popupBehavior' => \SCM\Support\DashboardPopupSettings::forCargo($this->dashboardPopupBehaviorMap(), (string) Auth::userCargo())
        + ['work' => $this->dashboardPopupGeneral()],
    ];

    $runtimeData['actions'] = $this->filterRuntimeActionsByPermission((array) $runtimeData['actions']);
    $runtimeJson   = json_encode($runtimeData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    $assetBaseUrl  = defined('SCM_BASE_URL') ? (SCM_BASE_URL . '/') : '/';
    $assetBasePath = defined('SCM_BASE_PATH') ? (SCM_BASE_PATH . DIRECTORY_SEPARATOR) : (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);

    $cssRel = 'assets/css/scm-admin.css';
    $jsRel  = 'assets/js/scm-admin.js';
    $dashboardRuntimeJsRel = 'assets/js/admin-dashboard-runtime.js';
    $collectionManagementJsRel = 'assets/js/admin-collection-management.js';
    $canonInsuranceAuditJsRel = 'assets/js/admin-canon-insurance-audit.js';
    $guideJsRel = 'assets/js/admin-guide.js';
    $damageCssRel = 'assets/css/scm-damage-magnitude.css';
    $damageJsRel  = 'assets/js/scm-damage-magnitude.js';
    $cssPath = $assetBasePath . $cssRel;
    $jsPath  = $assetBasePath . $jsRel;
    $dashboardRuntimeJsPath = $assetBasePath . $dashboardRuntimeJsRel;
    $collectionManagementJsPath = $assetBasePath . $collectionManagementJsRel;
    $canonInsuranceAuditJsPath = $assetBasePath . $canonInsuranceAuditJsRel;
    $guideJsPath = $assetBasePath . $guideJsRel;
    $damageCssPath = $assetBasePath . $damageCssRel;
    $damageJsPath  = $assetBasePath . $damageJsRel;
    $assetVersion = static function (string $path): string {
      $baseVersion = defined('SCM_VERSION') ? (string) SCM_VERSION : '1';
      return $baseVersion . '-' . (file_exists($path) ? (string) filemtime($path) : '0');
    };
    $cssVer = $assetVersion($cssPath);
    $jsVer  = $assetVersion($jsPath);
    $dashboardRuntimeJsVer = $assetVersion($dashboardRuntimeJsPath);
    $collectionManagementJsVer = $assetVersion($collectionManagementJsPath);
    $canonInsuranceAuditJsVer = $assetVersion($canonInsuranceAuditJsPath);
    $guideJsVer = $assetVersion($guideJsPath);
    $damageCssVer = $assetVersion($damageCssPath);
    $damageJsVer  = $assetVersion($damageJsPath);
    $cssUrl = self::h($assetBaseUrl . $cssRel . '?v=' . rawurlencode($cssVer));
    $jsUrl  = self::h($assetBaseUrl . $jsRel  . '?v=' . rawurlencode($jsVer));
    $dashboardRuntimeJsUrl = self::h($assetBaseUrl . $dashboardRuntimeJsRel . '?v=' . rawurlencode($dashboardRuntimeJsVer));
    $collectionManagementJsUrl = self::h($assetBaseUrl . $collectionManagementJsRel . '?v=' . rawurlencode($collectionManagementJsVer));
    $canonInsuranceAuditJsUrl = self::h($assetBaseUrl . $canonInsuranceAuditJsRel . '?v=' . rawurlencode($canonInsuranceAuditJsVer));
    $guideJsUrl = self::h($assetBaseUrl . $guideJsRel . '?v=' . rawurlencode($guideJsVer));
    $damageCssUrl = self::h($assetBaseUrl . $damageCssRel . '?v=' . rawurlencode($damageCssVer));
    $damageJsUrl  = self::h($assetBaseUrl . $damageJsRel  . '?v=' . rawurlencode($damageJsVer));

    ob_start();
?>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" media="all">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" media="all">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" media="all">
    <link rel="stylesheet" href="<?php echo $cssUrl; ?>" media="all">
    <link rel="stylesheet" href="<?php echo $damageCssUrl; ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/preventive-review.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/preventive-review.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/delivery-review.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/delivery-review.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/inventory-form.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/inventory-form.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/contract-movements.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/contract-movements.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/vacate-report.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/vacate-report.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/api-docs.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/api-docs.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/contract-ownership.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/contract-ownership.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/legal-cases.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/legal-cases.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/organization-manager.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/organization-manager.css'))); ?>" media="all">
    <link rel="stylesheet" href="<?php echo self::h($assetBaseUrl . 'assets/css/owner-net-income.css?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/css/owner-net-income.css'))); ?>" media="all">
    <?php // Primero: vigila las peticiones de todos los demás scripts. ?>
    <?php echo \SCM\Views\SessionGuardView::tags((string) SCM_BASE_URL); ?>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js" defer></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js" defer></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
    <div id="scm-app" class="scm-wrap scm-daisy" data-theme="scm-daisy" data-scm-runtime="<?php echo self::h((string)$runtimeJson); ?>">
      <div class="scm-panel-loader" data-scm-panel-loader hidden aria-hidden="true">
        <div class="scm-panel-loader-card" role="status" aria-live="polite" aria-atomic="true">
          <span class="scm-panel-loader-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="32" height="32" style="width:32px;height:32px;fill:none;stroke:#0f1e36;stroke-width:2.5;stroke-linecap:round;"><circle cx="12" cy="12" r="9" style="opacity:0.25;fill:none;stroke:currentColor;"></circle><path d="M21 12a9 9 0 0 0-9-9" style="fill:none;stroke:currentColor;"></path></svg>
          </span>
          <span class="scm-panel-loader-kicker">Preparando la vista</span>
          <strong data-scm-panel-loader-title>Cargando informaci&oacute;n</strong>
          <span data-scm-panel-loader-detail>Espera un momento mientras consultamos los datos.</span>
        </div>
      </div>
      <?php
      $isTicketTabActive = in_array($initialTab, [
        'scm-panel-abiertos',
        'scm-panel-mis-tickets',
        'scm-panel-postergados',
        'scm-panel-cerrados',
      ], true);
      ?>
      <div class="scm-tickets-header-wrap" id="scm-tickets-header-wrap"<?php echo !$isTicketTabActive ? ' style="display:none;"' : ''; ?>>
        <div class="scm-mesa-operativa-banner">
          <div class="scm-mesa-title-wrap">
            <div class="scm-mesa-icon-circle">
              <span class="material-symbols-outlined text-[24px]">assignment</span>
            </div>
            <div>
              <h2 class="scm-mesa-title">Mesa Operativa de Casos</h2>
              <div class="scm-mesa-subtitle">CONTROL DE MANTENIMIENTOS &amp; CASOS</div>
            </div>
          </div>
          <div class="scm-guide-bar scm-mesa-quick-actions" style="display:none !important;">
            <?php if ($canManageDashboardPermissions): ?>
              <button class="scm-guide-btn scm-permissions-btn" type="button" id="scm-open-permissions"><span class="material-symbols-outlined text-[16px]">lock</span> Permisos</button>
              <button class="scm-guide-btn scm-due-settings-shortcut" type="button" data-scm-open-due-settings><span class="material-symbols-outlined text-[16px]">calendar_month</span> Vencimientos</button>
            <?php endif; ?>
            <?php if ($canManagePublicPqrSettings || $canManageInternalNotificationSettings): ?>
              <button class="scm-guide-btn scm-internal-notifications-shortcut" type="button" id="scm-open-internal-notifications"><span class="material-symbols-outlined text-[16px]">notifications</span> Notificaciones</button>
            <?php endif; ?>
            <button class="scm-guide-btn" type="button" id="scm-open-actas-guide"><span class="material-symbols-outlined text-[16px]">description</span> Tipos de actas</button>
            <button class="scm-guide-btn" type="button" id="scm-open-guide"><span class="material-symbols-outlined text-[16px]">menu_book</span> Gu&iacute;as</button>
          </div>
        </div>
        <div class="scm-ticket-status-nav" id="scm-ticket-status-nav" role="tablist" aria-label="Vistas de casos">
          <?php if (in_array('abiertos', $dashboardAllowedTabs, true)): ?>
            <button class="scm-status-nav-pill<?php echo $initialTab === 'scm-panel-abiertos' ? ' active' : ''; ?>" type="button" data-ticket-status-target="scm-panel-abiertos">
              <span class="material-symbols-outlined text-[18px]">inbox</span>
              <span>Casos Abiertos</span>
            </button>
          <?php endif; ?>
          <?php if (in_array('mis_tickets', $dashboardAllowedTabs, true)): ?>
            <button class="scm-status-nav-pill<?php echo $initialTab === 'scm-panel-mis-tickets' ? ' active' : ''; ?>" type="button" data-ticket-status-target="scm-panel-mis-tickets">
              <span class="material-symbols-outlined text-[18px]">assignment_ind</span>
              <span>Mis Casos</span>
            </button>
          <?php endif; ?>
          <?php if (in_array('postergados', $dashboardAllowedTabs, true)): ?>
            <button class="scm-status-nav-pill<?php echo $initialTab === 'scm-panel-postergados' ? ' active' : ''; ?>" type="button" data-ticket-status-target="scm-panel-postergados">
              <span class="material-symbols-outlined text-[18px]">hourglass_empty</span>
              <span>Casos Postergados</span>
            </button>
          <?php endif; ?>
          <?php if (in_array('cerrados', $dashboardAllowedTabs, true)): ?>
            <button class="scm-status-nav-pill<?php echo $initialTab === 'scm-panel-cerrados' ? ' active' : ''; ?>" type="button" data-ticket-status-target="scm-panel-cerrados">
              <span class="material-symbols-outlined text-[18px]">task_alt</span>
              <span>Casos Cerrados</span>
            </button>
          <?php endif; ?>
        </div>
      </div>
      <div class="scm-tabs scm-main-tabs">
        <button class="scm-tab<?php echo $initialTab === 'scm-panel-inicio' ? ' active' : ''; ?>" data-tab="scm-panel-inicio" type="button"><i class="fas fa-house" aria-hidden="true"></i> Inicio</button>
        <?php foreach ($dashboardPanelToTab as $panelId => $permissionKey): ?>
          <?php
          if ($permissionKey === 'actividades_administrativas') {
            if (!$canAccessAdministrativeActivities) continue;
            $tabLabel = 'Actividades administrativas';
          } else {
            if (!in_array($permissionKey, $dashboardAllowedTabs, true)) continue;
            $tabLabel = $panelId === 'scm-panel-actividades-contractuales' ? 'Actividades contractuales' : (string)($dashboardPermissionTabs[$permissionKey] ?? $permissionKey);
            if ($panelId === 'scm-panel-movimientos-contratos') $tabLabel = 'Ocupaciones y desocupaciones';
            if ($panelId === 'scm-panel-metricas-casos') $tabLabel = 'Métricas de casos';
            if ($panelId === 'scm-panel-metricas-cotizaciones') $tabLabel = 'Métricas de cotizaciones';
            if ($panelId === 'scm-panel-metricas-preventivas') $tabLabel = 'Métricas de revisión preventiva';
            if ($panelId === 'scm-panel-metricas-servicios-publicos') $tabLabel = 'Métricas de servicios públicos';
            if ($panelId === 'scm-panel-metricas-crecimiento') $tabLabel = 'Crecimiento de la empresa';
            if ($panelId === 'scm-panel-metricas-api-docs') $tabLabel = 'Documentación API externas';
            if ($panelId === 'scm-panel-credito-propietario') $tabLabel = 'Créditos a propietarios';
            if ($panelId === 'scm-panel-funcionario-contratos') $tabLabel = 'Funcionario de contratos';
            if ($panelId === 'scm-panel-casos-juridicos') $tabLabel = 'Casos jurídicos';
            if ($panelId === 'scm-panel-gestor-organizacional') $tabLabel = 'Gestor organizacional';
            if ($panelId === 'scm-panel-inicio') $tabLabel = 'Calendario';
          }
          ?>
          <button class="scm-tab<?php echo $initialTab === $panelId ? ' active' : ''; ?>" data-tab="<?php echo esc_attr($panelId); ?>" data-permission-tab="<?php echo esc_attr($permissionKey); ?>" type="button"><?php echo esc_html($tabLabel); ?></button>
        <?php endforeach; ?>
      </div>

      <section class="scm-tab-panel scm-home-panel<?php echo $initialTab === 'scm-panel-inicio' ? ' active' : ''; ?>" id="scm-panel-inicio" data-scm-loaded="0" aria-label="Inicio">
        <?php
        $subtabReq = mb_strtolower(trim((string)($_GET['subtab'] ?? '')), 'UTF-8');
        $activeHomeSection = 'scm-home-calendar-section-mine';
        if ($subtabReq === 'due' || in_array($tabKey, ['due', 'vencimientos', 'vencimiento'], true)) {
          $activeHomeSection = 'scm-home-calendar-section-due';
        } elseif ($subtabReq === 'team' || in_array($tabKey, ['team', 'calendario_equipo'], true)) {
          $activeHomeSection = 'scm-home-calendar-section-team';
        } elseif ($subtabReq === 'mine' || $tabKey === 'mi_calendario') {
          $activeHomeSection = 'scm-home-calendar-section-mine';
        }
        if (!$sectionAllowed($activeHomeSection)) {
          $activeHomeSection = $firstAllowedSection(['scm-home-calendar-section-mine', 'scm-home-calendar-section-team', 'scm-home-calendar-section-due']);
        }
        // Inicio muestra la página de bienvenida; los calendarios se abren solo cuando se piden por enlace o menú.
        $calendarRouteKeys = ['mine', 'mi_calendario', 'team', 'calendario_equipo', 'due', 'vencimientos', 'vencimiento', 'calendario', 'calendario_actividades'];
        $homeView = $canAccessAdministrativeCalendar && (in_array($tabKey, $calendarRouteKeys, true) || in_array($subtabReq, ['mine', 'team', 'due'], true))
          ? 'calendar'
          : 'summary';
        $homeCanSeeAgenda = $canAccessAdministrativeCalendar && $sectionAllowed('scm-home-calendar-section-mine');
        ?>
        <div class="scm-start" data-scm-home-start data-scm-start-agenda-enabled="<?php echo $homeCanSeeAgenda ? '1' : '0'; ?>"<?php echo $homeView === 'summary' ? '' : ' hidden'; ?>>
          <section class="scm-start-hero">
            <div class="scm-start-hero-text">
              <span class="scm-start-date" data-scm-start-date></span>
              <h1><span data-scm-start-greeting>Hola</span><?php echo $homeFirstName !== '' ? ', ' . esc_html($homeFirstName) : ''; ?></h1>
              <p>Dashboard administrativo · SKC SuCasa Inmobiliaria</p>
            </div>
            <div class="scm-start-hero-stats" data-scm-start-stats hidden></div>
          </section>
          <section class="scm-start-card scm-start-pending" data-scm-start-pending hidden aria-labelledby="scm-start-pending-title">
            <header class="scm-start-card-head">
              <div><span class="scm-start-kicker">Resumen del día</span><h2 id="scm-start-pending-title">Lo que está pendiente</h2><small class="scm-start-updated" data-scm-start-pending-note></small></div>
              <button type="button" class="scm-start-link" data-scm-start-pending-all hidden>Revisar uno por uno <span class="material-symbols-outlined" aria-hidden="true">arrow_forward</span></button>
            </header>
            <div class="scm-pending-grid" data-scm-start-pending-list aria-live="polite"><div class="scm-start-empty">Revisando pendientes…</div></div>
          </section>
          <div class="scm-start-grid<?php echo $homeCanSeeAgenda ? '' : ' is-single'; ?>">
            <?php if ($homeCanSeeAgenda): ?>
              <section class="scm-start-card" aria-labelledby="scm-start-agenda-title">
                <header class="scm-start-card-head">
                  <div><span class="scm-start-kicker">Hoy</span><h2 id="scm-start-agenda-title">Mi agenda</h2></div>
                  <button type="button" class="scm-start-link" data-scm-start-calendar="scm-home-calendar-section-mine">Ver calendario <span class="material-symbols-outlined" aria-hidden="true">arrow_forward</span></button>
                </header>
                <div class="scm-start-agenda" data-scm-start-agenda><div class="scm-start-empty">Cargando tu agenda…</div></div>
              </section>
            <?php endif; ?>
            <section class="scm-start-card" data-scm-start-cases-card hidden aria-labelledby="scm-start-cases-title">
              <header class="scm-start-card-head">
                <div><span class="scm-start-kicker">Casos</span><h2 id="scm-start-cases-title">Estado general</h2></div>
                <span class="scm-start-updated" data-scm-start-updated></span>
              </header>
              <div data-scm-start-cases></div>
            </section>
          </div>
          <section class="scm-start-access" aria-labelledby="scm-start-access-title">
            <header class="scm-start-section-head">
              <span class="material-symbols-outlined" aria-hidden="true">bolt</span>
              <h2 id="scm-start-access-title">Accesos rápidos</h2>
            </header>
            <div class="scm-start-access-grid" data-scm-start-shortcuts></div>
          </section>
        </div>
        <?php if ($canAccessAdministrativeCalendar): ?>
          <section class="scm-home-calendar" aria-labelledby="scm-home-calendar-title" data-calendar-sections<?php echo $homeView === 'summary' ? ' hidden' : ''; ?>>
            <div class="scm-calendar-section-tabs" role="tablist" aria-label="Calendarios administrativos">
              <?php if ($sectionAllowed('scm-home-calendar-section-mine')): ?><button class="scm-status-topic-tab scm-calendar-section-tab<?php echo $activeHomeSection === 'scm-home-calendar-section-mine' ? ' active' : ''; ?>" type="button" data-calendar-section-target="scm-home-calendar-section-mine"><span class="material-symbols-outlined" aria-hidden="true">calendar_month</span><span>Mi calendario</span></button><?php endif; ?>
              <?php if ($sectionAllowed('scm-home-calendar-section-team')): ?><button class="scm-status-topic-tab scm-calendar-section-tab<?php echo $activeHomeSection === 'scm-home-calendar-section-team' ? ' active' : ''; ?>" type="button" data-calendar-section-target="scm-home-calendar-section-team"><span class="material-symbols-outlined" aria-hidden="true">groups</span><span>Calendario equipo</span></button><?php endif; ?>
              <?php if ($sectionAllowed('scm-home-calendar-section-due')): ?><button class="scm-status-topic-tab scm-calendar-section-tab<?php echo $activeHomeSection === 'scm-home-calendar-section-due' ? ' active' : ''; ?>" type="button" data-calendar-section-target="scm-home-calendar-section-due"><span class="material-symbols-outlined" aria-hidden="true">schedule</span><span>Vencimientos</span><em data-scm-calendar-due-nav-count hidden>0</em></button><?php endif; ?>
            </div>
            <div class="scm-calendar-section-panel<?php echo $activeHomeSection === 'scm-home-calendar-section-mine' ? ' active' : ''; ?>" id="scm-home-calendar-section-mine"<?php echo $sectionAllowed('scm-home-calendar-section-mine') ? '' : ' hidden'; ?> data-calendar-section-panel>
              <?php echo $this->render_calendario_actividades_panel($config, [
                'mode' => 'personal',
                'variant' => 'home',
                'title' => 'Mi calendario operativo',
                'title_id' => 'scm-home-calendar-title',
                'description' => 'Tu agenda mensual se sincroniza automáticamente con el funcionario asociado a tu sesión.',
                'show_report_action' => false,
                'show_kpis' => false,
                'show_employee_filter' => false,
              ]); ?>
            </div>
            <div class="scm-calendar-section-panel<?php echo $activeHomeSection === 'scm-home-calendar-section-team' ? ' active' : ''; ?>" id="scm-home-calendar-section-team"<?php echo $sectionAllowed('scm-home-calendar-section-team') ? '' : ' hidden'; ?> data-calendar-section-panel>
              <?php echo $this->render_calendario_actividades_panel($config, [
                'mode' => 'team',
                'variant' => 'home',
                'title' => 'Calendario operativo del equipo',
                'description' => 'Revisa la disponibilidad mensual y la agenda de los funcionarios operativos.',
                'show_kpis' => false,
              ]); ?>
            </div>
            <div class="scm-calendar-section-panel<?php echo $activeHomeSection === 'scm-home-calendar-section-due' ? ' active' : ''; ?>" id="scm-home-calendar-section-due"<?php echo $sectionAllowed('scm-home-calendar-section-due') ? '' : ' hidden'; ?> data-calendar-section-panel>
              <?php echo $this->render_calendario_actividades_panel($config, [
                'mode' => 'due',
                'view' => 'pending',
                'variant' => 'home',
                'title' => 'Vencimientos operativos',
                'description' => 'Control mensual de tareas administrativas pendientes y vencidas.',
                'show_create_actions' => false,
                'show_report_action' => false,
                'show_pending_action' => false,
              ]); ?>
            </div>

          </section>
        <?php endif; ?>
      </section>

      <?php if ($canAccessContractActivities): ?>
      <section class="scm-tab-panel<?php echo $initialTab === 'scm-panel-actividades-contractuales' ? ' active' : ''; ?>" id="scm-panel-actividades-contractuales" data-permission-tab="actividades_contractuales" aria-label="Actividades contractuales">
        <section class="scm-home-calendar" data-calendar-sections>
          <div class="scm-calendar-section-tabs" role="tablist" aria-label="Actividades contractuales">
              <?php if ($sectionAllowed('scm-home-calendar-section-contracts-ending')): ?><button class="scm-status-topic-tab scm-calendar-section-tab<?php echo $activeContractSection === 'scm-home-calendar-section-contracts-ending' ? ' active' : ''; ?>" type="button" data-calendar-section-target="scm-home-calendar-section-contracts-ending"><span class="material-symbols-outlined" aria-hidden="true">event_upcoming</span><span>Contratos por terminar</span></button><?php endif; ?>
              <?php if ($sectionAllowed('scm-home-calendar-section-contract-termination')): ?><button class="scm-status-topic-tab scm-calendar-section-tab<?php echo $activeContractSection === 'scm-home-calendar-section-contract-termination' ? ' active' : ''; ?>" type="button" data-calendar-section-target="scm-home-calendar-section-contract-termination"><span class="material-symbols-outlined" aria-hidden="true">description</span><span>Solicitudes de terminaci&oacute;n de contrato</span></button><?php endif; ?>
              <?php if ($sectionAllowed('scm-home-calendar-section-contract-non-renewal')): ?><button class="scm-status-topic-tab scm-calendar-section-tab<?php echo $activeContractSection === 'scm-home-calendar-section-contract-non-renewal' ? ' active' : ''; ?>" type="button" data-calendar-section-target="scm-home-calendar-section-contract-non-renewal"><span class="material-symbols-outlined" aria-hidden="true">event_busy</span><span>No pr&oacute;rroga de contrato</span></button><?php endif; ?>
          </div>
            <div class="scm-calendar-section-panel<?php echo $activeContractSection === 'scm-home-calendar-section-contracts-ending' ? ' active' : ''; ?>" id="scm-home-calendar-section-contracts-ending"<?php echo $sectionAllowed('scm-home-calendar-section-contracts-ending') ? '' : ' hidden'; ?> data-calendar-section-panel>
              <section class="scm-contracts-ending-panel scm-ending-workspace" data-scm-contracts-ending-panel data-ending-view="ending" aria-label="Contratos por terminar">
                <div class="scm-ending-intro" data-ending-intro>
                  <div class="scm-ending-heading">
                    <div class="scm-ending-title">
                      <div class="flex flex-wrap items-center gap-2"><span class="scm-ending-kicker">Contratos</span><span class="scm-ending-module">Módulo de Retención &amp; Terminaciones</span></div>
                      <h3>Contratos por terminar</h3>
                      <p>Escoge un año y mes para ver qué contratos llegan a fecha fin y crear casos comerciales de retención cuando aplique.</p>
                    </div>
                    <div class="scm-ending-tools">
                      <label for="scm-ending-year"><span>Año</span><select id="scm-ending-year" data-scm-contracts-ending-year></select></label>
                      <label for="scm-ending-month"><span>Mes</span><select id="scm-ending-month" data-scm-contracts-ending-month></select></label>
                      <button type="button" class="scm-ending-button scm-ending-primary" data-scm-contracts-ending-refresh><svg class="scm-ending-icon scm-ending-refresh-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 7v5h-5M4 17v-5h5M6 8a7 7 0 0 1 12-3l2 2M4 17l2 2a7 7 0 0 0 12-3"/></svg>Actualizar</button>
                    </div>
                  </div>
                </div>
                <form class="scm-ending-upload" data-scm-contracts-ending-import enctype="multipart/form-data" autocomplete="off">
                  <div><label class="scm-ending-label" for="scm-ending-file">Actualizar fecha fin desde Excel</label><p>Se cruzan No. Contrato + No. Inmueble y solo se aplica después de confirmar los cambios.</p></div>
                  <div class="scm-ending-upload-controls">
                    <input id="scm-ending-file" type="file" name="file" accept=".xls,.xlsx,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required aria-label="Seleccionar archivo de fechas fin">
                    <button type="submit" class="scm-ending-button scm-ending-primary">Previsualizar actualización</button>
                  </div>
                </form>
                <div class="scm-ending-nav-slot" data-ending-nav-slot>
                  <div class="scm-ending-tabs" role="tablist" aria-label="Gestión de contratos por terminar">
                    <button id="scm-ending-tab-ending" type="button" role="tab" aria-controls="scm-ending-content" aria-selected="true" data-contracts-ending-view="ending">Por terminar</button>
                    <button id="scm-ending-tab-renewal" type="button" role="tab" aria-controls="scm-ending-content" aria-selected="false" tabindex="-1" data-contracts-ending-view="renewal">Probabilidad y valor</button>
                    <button id="scm-ending-tab-no-exit" type="button" role="tab" aria-controls="scm-ending-content" aria-selected="false" tabindex="-1" data-contracts-ending-view="no-exit">No salida del inmueble</button>
                    <button id="scm-ending-tab-receipt" type="button" role="tab" aria-controls="scm-ending-content" aria-selected="false" tabindex="-1" data-contracts-ending-view="receipt">Recibo automático</button>
                  </div>
                </div>
                <div class="scm-ending-meta">
                  <div class="scm-ending-help" data-contracts-ending-help></div>
                  <div class="scm-ending-status" data-scm-contracts-ending-status role="status">Cargando contratos por terminar...</div>
                </div>
                <div class="scm-ending-metrics" data-scm-contracts-ending-summary></div>
                <div class="scm-contracts-ending-list" id="scm-ending-content" role="tabpanel" aria-labelledby="scm-ending-tab-ending" data-scm-contracts-ending-list></div>
              </section>
            </div>
            <?php foreach (['termination' => ['section' => 'contract-termination', 'title' => 'Solicitudes de terminación de contrato'], 'non-renewal' => ['section' => 'contract-non-renewal', 'title' => 'Solicitudes de no prórroga de contrato']] as $requestKind => $requestView): ?>
            <div class="scm-calendar-section-panel<?php echo $activeContractSection === 'scm-home-calendar-section-' . $requestView['section'] ? ' active' : ''; ?>" id="scm-home-calendar-section-<?php echo $requestView['section']; ?>"<?php echo $sectionAllowed('scm-home-calendar-section-' . $requestView['section']) ? '' : ' hidden'; ?> data-calendar-section-panel>
              <section class="scm-contract-workspace" data-scm-contract-<?php echo $requestKind; ?>-panel aria-label="<?php echo esc_attr($requestView['title']); ?>">
                <div class="scm-contract-heading">
                  <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2"><span class="scm-contract-kicker">Contratos</span><span class="inline-flex items-center gap-1.5 text-xs"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500" aria-hidden="true"></span>Gestión de arrendamiento</span></div>
                    <h3><?php echo esc_html($requestView['title']); ?></h3>
                    <p data-contract-description>Responde si la solicitud está dentro o fuera de término, elige destinatarios y cierra el caso con acta.</p>
                  </div>
                  <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <button type="button" class="scm-contract-button" data-contract-view-toggle aria-pressed="false">Ver contestadas</button>
                    <button type="button" class="scm-contract-button" data-scm-contract-<?php echo $requestKind; ?>-refresh><svg class="scm-contract-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M20 7v5h-5M4 17v-5h5M6 8a7 7 0 0 1 12-3l2 2M4 17l2 2a7 7 0 0 0 12-3"/></svg>Actualizar</button>
                  </div>
                </div>
                <div class="scm-contract-status" data-scm-contract-<?php echo $requestKind; ?>-status role="status">Cargando solicitudes pendientes...</div>
                <div class="scm-contract-metrics" data-scm-contract-<?php echo $requestKind; ?>-summary></div>
                <div class="flex flex-wrap items-center justify-between gap-3">
                  <div class="flex items-center gap-2"><span class="text-[10px] font-bold uppercase tracking-wider">Listado de casos</span><span class="scm-contract-tag" data-contract-count>0 registros</span></div>
                  <div class="flex items-center gap-2">
                    <button type="button" class="scm-contract-button" data-contract-filter-toggle aria-expanded="false" aria-controls="scm-contract-filters-<?php echo $requestKind; ?>"><svg class="scm-contract-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M3 6h18M6 12h12M10 18h4"/></svg>Filtrar</button>
                    <button type="button" class="scm-contract-button" data-contract-export><svg class="scm-contract-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M12 3v12m-4-4 4 4 4-4M4 17v4h16v-4"/></svg>Exportar</button>
                  </div>
                </div>
                <div id="scm-contract-filters-<?php echo $requestKind; ?>" data-contract-filters hidden>
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-4 rounded-xl bg-white p-4">
                    <label class="grid gap-2 text-xs font-semibold">Buscar caso<input type="search" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" data-contract-search placeholder="Caso, contrato, inmueble o solicitante"></label>
                    <label class="grid gap-2 text-xs font-semibold">Término<select class="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" data-contract-term-filter><option value="">Todos</option><option value="dentro">Dentro de término</option><option value="fuera">Fuera de término</option><option value="unknown">Sin cálculo de término</option></select></label>
                  </div>
                </div>
                <div class="flex flex-col gap-5" data-scm-contract-<?php echo $requestKind; ?>-list></div>
                <div class="rounded-xl bg-[#f2f3ff] p-4 text-xs leading-relaxed" data-contract-pending-note><strong class="block mb-1">Respuesta contractual</strong>Al responder se generará el acta y se cerrará la solicitud. La creación del caso comercial de retención es opcional.</div>
              </section>
            </div>
            <?php endforeach; ?>
        </section>
      </section>
      <?php endif; ?>

      <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-abiertos' ? ' active' : ''; ?>" id="scm-panel-abiertos" data-permission-tab="abiertos">
        <div class="scm-status-bucket scm-open-bucket" data-open-bucket="abiertos">
          <div class="scm-status-subtabs scm-open-subtabs flex items-center justify-between" role="tablist" aria-label="Casos abiertos">
            <div class="flex items-center gap-1.5 flex-wrap">
              <?php foreach ($openTopicDefs as $openTopicKey => $openTopicDef): ?>
                <button class="scm-status-topic-tab scm-open-topic-tab<?php echo $activeOpenTopic === $openTopicKey ? ' active' : ''; ?>" type="button" data-open-target="<?php echo esc_attr($openTopicKey); ?>"><?php echo esc_html((string)($openTopicDef['label'] ?? $openTopicKey)); ?></button>
              <?php endforeach; ?>
            </div>
          </div>

      <div class="scm-open-topic-panel<?php echo $activeOpenTopic === 'mant' ? ' active' : ''; ?>" id="scm-panel-mant" data-open-topic="mant" data-scm-loaded="<?php echo $hydrateMaintenanceRows ? '1' : '0'; ?>">
        <div class="scm-kpis-accordion" data-scm-kpis-accordion>
        <div class="scm-kpis scm-kpis-stitch scm-kpis-main">
          <div class="scm-kpi" data-kpi="total">
            <div class="scm-kpi-header">
              <span class="scm-kpi-label">TOTAL</span>
              <span class="material-symbols-outlined scm-kpi-icon">inbox</span>
            </div>
            <div class="scm-kpi-value-row">
              <span class="scm-kpi-value" id="scm-kpi-total"><?php echo esc_html((string)($stats['total'] ?? 0)); ?></span>
            </div>
            <div class="scm-kpi-indicator scm-kpi-indicator-total"></div>
          </div>
          <div class="scm-kpi" data-kpi="con-cotz">
            <div class="scm-kpi-header">
              <span class="scm-kpi-label">CON COTIZ.</span>
              <span class="material-symbols-outlined scm-kpi-icon text-emerald-500">receipt_long</span>
            </div>
            <div class="scm-kpi-value-row">
              <span class="scm-kpi-value text-emerald-700" id="scm-kpi-con-cotz"><?php echo esc_html((string)($stats['con_cotizacion'] ?? 0)); ?></span>
            </div>
            <div class="scm-kpi-indicator scm-kpi-indicator-con-cotz"></div>
          </div>
          <div class="scm-kpi" data-kpi="sin-cotz">
            <div class="scm-kpi-header">
              <span class="scm-kpi-label">SIN COTIZ.</span>
              <span class="material-symbols-outlined scm-kpi-icon text-amber-500">note_add</span>
            </div>
            <div class="scm-kpi-value-row">
              <span class="scm-kpi-value text-amber-700" id="scm-kpi-sin-cotz"><?php echo esc_html((string)($stats['sin_cotizacion'] ?? 0)); ?></span>
            </div>
            <div class="scm-kpi-indicator scm-kpi-indicator-sin-cotz"></div>
          </div>
          <div class="scm-kpi" data-kpi="con-prev">
            <div class="scm-kpi-header">
              <span class="scm-kpi-label">CON REVISIÓN</span>
              <span class="material-symbols-outlined scm-kpi-icon text-blue-500">fact_check</span>
            </div>
            <div class="scm-kpi-value-row">
              <span class="scm-kpi-value text-blue-700" id="scm-kpi-con-prev"><?php echo esc_html((string)($stats['con_revision'] ?? 0)); ?></span>
            </div>
            <div class="scm-kpi-indicator scm-kpi-indicator-con-prev"></div>
          </div>
          <div class="scm-kpi" data-kpi="sin-prev">
            <div class="scm-kpi-header">
              <span class="scm-kpi-label">SIN REVISIÓN</span>
              <span class="material-symbols-outlined scm-kpi-icon text-slate-400">visibility_off</span>
            </div>
            <div class="scm-kpi-value-row">
              <span class="scm-kpi-value text-slate-700" id="scm-kpi-sin-prev"><?php echo esc_html((string)($stats['sin_revision'] ?? 0)); ?></span>
            </div>
            <div class="scm-kpi-indicator scm-kpi-indicator-sin-prev"></div>
          </div>
        </div>

        <div class="scm-kpis-more" id="scm-mant-kpis-more">

        <?php echo $this->render_magnitude_kpis('scm-', $stats); ?>

        <?php echo $this->render_executor_kpis('scm-', $stats); ?>
        </div>
        <?php echo $this->render_kpis_toggle('scm-mant-kpis-more'); ?>
        </div>

        <div class="scm-filter-card card">
          <div class="scm-filter-header flex items-center justify-between mb-4">
            <div class="flex items-center gap-2.5">
              <span class="material-symbols-outlined text-[20px] text-slate-700">tune</span>
              <h3 class="text-sm font-bold text-slate-800 m-0">Filtros Avanzados de Casos</h3>
              <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-blue-50 text-blue-700 border border-blue-100" data-scm-filter-criteria-count>Criterios</span>
            </div>
            <button type="button" class="scm-filter-collapse-btn flex items-center gap-1 text-xs text-slate-500 hover:text-slate-800 font-medium" id="scm-filter-collapse-toggle">
              <span id="scm-filter-collapse-label">Colapsar panel</span>
              <span class="material-symbols-outlined text-[16px] transition-transform" id="scm-filter-collapse-icon">expand_less</span>
            </button>
          </div>
          <form id="scm-form" autocomplete="off">
            <input type="hidden" id="scm_page" name="scm_page" value="<?php echo esc_attr((string)($params['fPage'] ?? 1)); ?>">
            <div class="scm-grid" id="scm-filter-grid">
              <div class="scm-field"><label for="scm_estado">ESTADO</label><select id="scm_estado" name="scm_estado" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option><?php foreach (($filterOptions['estado'] ?? []) as $opt): ?><option value="<?php echo esc_attr($opt); ?>" <?php selected(($params['fEstado'] ?? ''), $opt); ?>><?php echo esc_html($opt); ?></option><?php endforeach; ?>
                </select></div>
              <div class="scm-field"><label for="scm_estado_admin">ESTADO ADMINISTRATIVO</label><select id="scm_estado_admin" name="scm_estado_admin" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option><?php foreach (($filterOptions["estado_admin"] ?? []) as $opt): ?><option value="<?php echo esc_attr($opt); ?>" <?php selected(($params["fEstadoAdmin"] ?? ""), $opt); ?>><?php echo esc_html($opt); ?></option><?php endforeach; ?>
                </select></div>
              <div class="scm-field"><label for="scm_id_empleado">FUNCIONARIO ASIGNADO</label><select id="scm_id_empleado" name="scm_id_empleado" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option><?php foreach (($filterOptions["funcionarios"] ?? []) as $func): $fId = trim((string)($func["id"] ?? ""));
                                                    if ($fId === "") continue; ?>
                    <option value="<?php echo esc_attr($fId); ?>" <?php selected(($params["fEmpleado"] ?? ""), $fId); ?>><?php echo esc_html((string)($func["label"] ?? $fId)); ?></option>
                  <?php endforeach; ?>
                </select></div>
              <div class="scm-field"><label for="scm_inmueble">INMUEBLE SIMI</label><input id="scm_inmueble" name="scm_inmueble" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($params['fInmueble'] ?? '')); ?>" placeholder="Ej: 10626"></div>
              <div class="scm-field"><label for="scm_contrato">CONTRATO</label><input id="scm_contrato" name="scm_contrato" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($params["fContrato"] ?? "")); ?>" placeholder="#562, #797..."></div>
              <div class="scm-field"><label for="scm_caso"># CASO</label><input id="scm_caso" name="scm_caso" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($params["fCaso"] ?? "")); ?>" placeholder="Ej: 10368"></div>
              <div class="scm-field"><label for="scm_asunto">ASUNTO / DESCRIPCIÓN</label><input id="scm_asunto" name="scm_asunto" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($params["fAsunto"] ?? "")); ?>" placeholder="Filtraciones, pintura..."></div>
              <div class="scm-field"><label for="scm_arrendatario">ARRENDATARIO</label><input id="scm_arrendatario" name="scm_arrendatario" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($params["fArrendatario"] ?? "")); ?>" placeholder="Nombre inquilino"></div>
              <div class="scm-field"><label for="scm_propietario">PROPIETARIO</label><input id="scm_propietario" name="scm_propietario" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($params["fPropietario"] ?? "")); ?>" placeholder="Nombre dueño"></div>
              <div class="scm-field"><label for="scm_barrio">BARRIO / SECTOR</label><select id="scm_barrio" name="scm_barrio" class="select select-bordered select-sm scm-select">
                  <option value="">Todos los sectores</option><?php foreach (($filterOptions["barrios"] ?? []) as $barrioOpt): ?><option value="<?php echo esc_attr((string)$barrioOpt); ?>" <?php selected((string)($params["fBarrio"] ?? ""), (string)$barrioOpt); ?>><?php echo esc_html((string)$barrioOpt); ?></option><?php endforeach; ?>
                </select></div>
              <div class="scm-field scm-date-range-field"><label id="scm_fecha_rango_label">RANGO DE FECHA</label><div class="scm-date-range-control" role="group" aria-labelledby="scm_fecha_rango_label"><div class="scm-date-range-part"><input id="scm_fecha_desde" name="scm_fecha_desde" type="date" value="<?php echo esc_attr((string)($params["fFechaDesde"] ?? "")); ?>" aria-label="Fecha desde"></div><span class="scm-date-range-separator" aria-hidden="true">&rarr;</span><div class="scm-date-range-part"><input id="scm_fecha_hasta" name="scm_fecha_hasta" type="date" value="<?php echo esc_attr((string)($params["fFechaHasta"] ?? "")); ?>" aria-label="Fecha hasta"></div></div></div>

              <div class="scm-field"><label for="scm_magnitud_caso">MAGNITUD / SEVERIDAD</label><select id="scm_magnitud_caso" name="scm_magnitud_caso" class="select select-bordered select-sm scm-select">
                  <option value="">Todas las magnitudes</option>
                  <option value="critico" <?php selected(($params['fMagnitudCaso'] ?? ''), 'critico'); ?>>Cr&iacute;tico</option>
                  <option value="alto" <?php selected(($params['fMagnitudCaso'] ?? ''), 'alto'); ?>>Alto</option>
                  <option value="medio" <?php selected(($params['fMagnitudCaso'] ?? ''), 'medio'); ?>>Medio</option>
                  <option value="bajo" <?php selected(($params['fMagnitudCaso'] ?? ''), 'bajo'); ?>>Bajo</option>
                </select></div>
              <div class="scm-field"><label for="scm_revision">REVISIÓN</label><select id="scm_revision" name="scm_revision" class="select select-bordered select-sm scm-select">
                  <option value="">Todas</option>
                  <option value="has" <?php selected(($params['fRevision'] ?? ''), 'has'); ?>>Con revisi&oacute;n</option>
                  <option value="none" <?php selected(($params['fRevision'] ?? ''), 'none'); ?>>Sin revisi&oacute;n</option>
                </select></div>
              <div class="scm-field"><label for="scm_perturbacion">PERTURBACIÓN</label><select id="scm_perturbacion" name="scm_perturbacion" class="select select-bordered select-sm scm-select">
                  <option value="">Todas</option>
                  <option value="has" <?php selected(strtolower((string) ($params['fPerturbacion'] ?? '')), 'has'); ?>>Con perturbaci&oacute;n</option>
                  <option value="none" <?php selected(strtolower((string) ($params['fPerturbacion'] ?? '')), 'none'); ?>>Sin perturbaci&oacute;n</option>
                </select></div>
              <div class="scm-field"><label for="scm_cotizacion">COTIZACIÓN</label><select id="scm_cotizacion" name="scm_cotizacion" class="select select-bordered select-sm scm-select">
                  <option value="">Todas</option>
                  <option value="has" <?php selected(($params['fCotizacion'] ?? ''), 'has'); ?>>Con cotizaci&oacute;n</option>
                  <option value="none" <?php selected(($params['fCotizacion'] ?? ''), 'none'); ?>>Sin cotizaci&oacute;n</option>
                </select></div>
              <div class="scm-field scm-cotizacion-dependent" data-cotizacion-dependent-for="scm_cotizacion"><label for="scm_cotizacion_enviada">FUE ENVIADA</label><select id="scm_cotizacion_enviada" name="scm_cotizacion_enviada" class="select select-bordered select-sm scm-select">
                  <option value="">Todas</option>
                  <option value="si" <?php selected(($params['fCotizacionEnviada'] ?? ''), 'si'); ?>>S&iacute;</option>
                  <option value="no" <?php selected(($params['fCotizacionEnviada'] ?? ''), 'no'); ?>>No</option>
                </select></div>
              <div class="scm-field scm-cotizacion-dependent" data-cotizacion-dependent-for="scm_cotizacion"><label for="scm_cotizacion_estado">ESTADO COTIZACIÓN</label><select id="scm_cotizacion_estado" name="scm_cotizacion_estado" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option><?php foreach (($filterOptions["cotizacion_estado"] ?? []) as $cotEstadoOpt): ?><option value="<?php echo esc_attr((string)$cotEstadoOpt); ?>" <?php selected((string)($params["fCotizacionEstado"] ?? ""), (string)$cotEstadoOpt); ?>><?php echo esc_html((string)$cotEstadoOpt); ?></option><?php endforeach; ?>
                </select></div>
                <?= \SCM\Support\CaseFilterFields::financing('scm_', $params) ?>
              <div class="scm-field"><label for="scm_estado_actualizacion">ESTADO DE ACTUALIZACIÓN</label><select id="scm_estado_actualizacion" name="scm_estado_actualizacion" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option>
                  <option value="al_dia" <?php selected(($params['fEstadoActualizacion'] ?? ''), 'al_dia'); ?>>Al d&iacute;a</option>
                  <option value="atrasado" <?php selected(($params['fEstadoActualizacion'] ?? ''), 'atrasado'); ?>>Atrasado</option>
                </select></div>
              <div class="scm-field"><label for="scm_sin_actualizar">SIN ACTUALIZAR DESDE GESTIÓN</label><select id="scm_sin_actualizar" name="scm_sin_actualizar" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option>
                  <option value="1" <?php selected(($params['fSinActualizar'] ?? ''), '1'); ?>>+1 d&iacute;a</option>
                  <option value="3" <?php selected(($params['fSinActualizar'] ?? ''), '3'); ?>>+3 d&iacute;as</option>
                  <option value="7" <?php selected(($params['fSinActualizar'] ?? ''), '7'); ?>>+7 d&iacute;as</option>
                </select></div>
              <div class="scm-field"><label for="scm_tuvo_seguimiento">TUVO SEGUIMIENTO</label><select id="scm_tuvo_seguimiento" name="scm_tuvo_seguimiento" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option>
                  <option value="Si" <?php selected(($params['fTuvoSeguimiento'] ?? ''), 'Si'); ?>>Si</option>
                  <option value="No" <?php selected(($params['fTuvoSeguimiento'] ?? ''), 'No'); ?>>No</option>
                </select></div>
              <?php echo \SCM\Support\CaseFilterFields::executor('scm_', $params, 'EJECUTADO POR'); ?>
            </div>
            <div class="scm-actions flex items-center justify-between flex-wrap gap-3 mt-4 pt-3 border-t border-slate-100">
              <div class="flex items-center gap-2.5 flex-wrap">
                <button class="scm-btn-primary btn font-semibold text-xs sm:text-sm shadow-xs flex items-center gap-1.5" type="submit">
                  <span class="material-symbols-outlined text-[16px]">search</span>
                  <span>Filtrar Casos</span>
                </button>
                <?php if ($canManageDashboardPermissions || $this->canUseDashboardAction('case_export_excel')): ?>
                  <button class="scm-btn-secondary btn btn-outline font-medium text-xs sm:text-sm flex items-center gap-1.5" type="button" data-scm-export-cases data-scm-export-topic="mantenimiento">
                    <span class="material-symbols-outlined text-[16px]">description</span>
                    <span>Exportar Excel</span>
                  </button>
                <?php endif; ?>
                <button class="scm-btn-secondary btn btn-outline scm-classify-magnitude font-medium text-xs sm:text-sm flex items-center gap-1.5" type="button" data-revision-type="correctiva">
                  <span class="material-symbols-outlined text-[16px]">calculate</span>
                  <span>Calcular magnitud daño</span>
                </button>
              </div>
              <div>
                <button class="text-xs text-slate-500 hover:text-slate-800 font-semibold underline-offset-4 hover:underline transition-colors cursor-pointer" type="button" id="scm-clear">
                  Limpiar filtros
                </button>
                <span class="scm-spinner" id="scm-spinner"><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span></span>
              </div>
            </div>
          </form>
        </div>

        <div class="scm-cases-section-head flex items-center justify-between my-5">
          <div class="scm-cases-section-title-wrap flex items-center gap-2.5">
            <h3 class="scm-cases-section-title text-base sm:text-lg font-bold text-slate-900 m-0">Casos en Gestión Activa</h3>
            <?php
              $visibleCasesCount = count((array)($result['rows'] ?? []));
              $totalCasesCount = (int)($stats['total'] ?? $visibleCasesCount);
              $countBadgeText = $totalCasesCount > 0 ? ('Mostrando ' . ($visibleCasesCount > 0 ? $visibleCasesCount : min(12, $totalCasesCount)) . ' de ' . $totalCasesCount) : 'Sin casos registrados';
            ?>
            <span class="scm-cases-count-badge text-xs font-semibold px-2.5 py-0.5 rounded-full bg-slate-100 text-slate-600 border border-slate-200" id="scm-cases-count-badge"><?php echo esc_html($countBadgeText); ?></span>
          </div>
          <div class="scm-cases-sort-wrap flex items-center gap-1.5 text-xs text-slate-500">
            <label class="scm-cases-sort-label font-medium" for="scm_sort">Ordenar por:</label>
            <select id="scm_sort" name="scm_sort" form="scm-form" class="select select-bordered select-sm scm-select scm-cases-sort-select">
              <option value="created_desc" <?php selected((string) ($params['fSort'] ?? 'created_desc'), 'created_desc'); ?>>Fecha de creaci&oacute;n reciente</option>
              <option value="created_asc" <?php selected((string) ($params['fSort'] ?? ''), 'created_asc'); ?>>Fecha de creaci&oacute;n antigua</option>
              <option value="stale_desc" <?php selected((string) ($params['fSort'] ?? ''), 'stale_desc'); ?>>M&aacute;s tiempo sin actualizar</option>
              <option value="stale_asc" <?php selected((string) ($params['fSort'] ?? ''), 'stale_asc'); ?>>Actualizados recientemente</option>
              <option value="magnitude_desc" <?php selected((string) ($params['fSort'] ?? ''), 'magnitude_desc'); ?>>Mayor magnitud</option>
              <option value="magnitude_asc" <?php selected((string) ($params['fSort'] ?? ''), 'magnitude_asc'); ?>>Menor magnitud</option>
            </select>
          </div>
        </div>

        <div class="scm-cards-wrap">
          <div class="scm-ticket-cards" id="scm-tbody"><?php echo $tbodyHtml; ?></div>
        </div>
        <div class="scm-pagination" id="scm-pagination"><?php echo $paginationHtml; ?></div>
      </div>

      <?php foreach (['todos', 'preventiva', 'entrega', 'recibo', 'contractual', 'servicios_publicos', 'contable', 'certificaciones'] as $gTabKey): $gTabData = $genericResults[$gTabKey];
        $gParams = $gTabData['params'];
        $gRows = $gTabData['result']['rows'];
        $gStats = $gTabData['result']['stats'];
        $gLoaded = !empty($gTabData['loaded']);
        $gPagination = is_array($gTabData['result']['pagination'] ?? null) ? $gTabData['result']['pagination'] : ['page' => 1, 'total_pages' => 1, 'total' => 0];
        $gCardsHtml = $gLoaded ? $this->render_generic_cards($gRows, $config, $gTabKey) : $this->render_lazy_tickets_placeholder();
        // Cada pestaña ya define su tema; el filtro solo tiene sentido en "Todos" (el navegador carga las opciones).
        $showTema = $gTabKey === 'todos';
        $gFilterOptions = $filterOptions;
        $gFormHtml = $this->render_generic_filter_form($gTabKey, $gTabData['def']['prefix'], $gParams, $showTema, array_filter([(string) ($gParams['fTema'] ?? '')]), $gFilterOptions);
        $gPaginationHtml = $gLoaded ? $this->get_generic_tickets_module()->render_generic_pagination($gTabKey, $gPagination) : ''; ?>
        <div class="scm-open-topic-panel<?php echo $activeOpenTopic === $gTabKey ? ' active' : ''; ?>" id="scm-panel-<?php echo esc_attr($gTabKey); ?>" data-open-topic="<?php echo esc_attr($gTabKey); ?>" data-scm-loaded="<?php echo $gLoaded ? '1' : '0'; ?>">
          <span id="scm-<?php echo esc_attr($gTabKey); ?>-count" style="display:none;"><?php echo esc_html((string)($gStats['total'] ?? 0)); ?></span>
          <?php echo $this->render_generic_tab_kpis($gTabKey, (array) $gStats); ?>
          <?php echo $gFormHtml; ?>
          <div class="scm-cards-wrap">
            <div class="scm-ticket-cards" id="scm-cards-<?php echo esc_attr($gTabKey); ?>"><?php echo $gCardsHtml; ?></div>
          </div>
          <div class="scm-pagination" id="scm-pagination-<?php echo esc_attr($gTabKey); ?>"><?php echo $gPaginationHtml; ?></div>
        </div>
      <?php endforeach; ?>
        </div>
      </div>

      <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-mis-tickets' ? ' active' : ''; ?>" id="scm-panel-mis-tickets" data-permission-tab="mis_tickets">
        <?php echo $this->render_my_tickets_panel($myTicketsResult, $myTicketsStats, $myTicketsParams, $filterOptions); ?>
      </div>

      <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-contratos-arrendamiento' ? ' active' : ''; ?>" id="scm-panel-contratos-arrendamiento" data-permission-tab="contratos_arrendamiento">
        <?php echo $contratosArrendamientoHtml; ?>
      </div>

      <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-postergados' ? ' active' : ''; ?>" id="scm-panel-postergados" data-permission-tab="postergados">
        <?php echo $this->render_status_bucket_panel('postergados', $statusBucketDefs['postergados'], $statusTopicDefs, $statusResults['postergados'] ?? []); ?>
      </div>

      <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-cerrados' ? ' active' : ''; ?>" id="scm-panel-cerrados" data-permission-tab="cerrados">
        <?php echo $this->render_status_bucket_panel('cerrados', $statusBucketDefs['cerrados'], $statusTopicDefs, $statusResults['cerrados'] ?? []); ?>
      </div>

      <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-actividades-administrativas' ? ' active' : ''; ?>" id="scm-panel-actividades-administrativas" data-permission-tab="actividades_administrativas">
        <div class="scm-admin-activities">
          <!-- Hidden bridge for runtime JS compatibility; navigation is handled from the header navbar dropdown -->
          <div class="scm-admin-activity-tabs-bridge" style="display:none !important;" aria-hidden="true">
            <?php foreach ($administrativeActivityTabs as $activityTabKey => $activityDef): ?>
              <?php if (!in_array($activityTabKey, $allowedAdministrativeActivityTabs, true)) continue; ?>
              <?php 
                $activityPanelId = (string)($activityDef['panel'] ?? '');
                $isActiveActivity = ($initialAdministrativeActivityKey === $activityTabKey);
              ?>
              <button
                class="scm-admin-activity-tab<?php echo $isActiveActivity ? ' active' : ''; ?>"
                type="button"
                data-admin-activity-key="<?php echo esc_attr($activityTabKey); ?>"
                data-admin-activity-target="<?php echo esc_attr($activityPanelId); ?>"
                data-admin-activity-label="<?php echo esc_attr((string)($activityDef['label'] ?? $activityTabKey)); ?>"
              ><?php echo esc_html((string)($activityDef['label'] ?? $activityTabKey)); ?></button>
            <?php endforeach; ?>
          </div>

          <?php if (in_array('gestiones_cobro', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'gestiones_cobro' ? ' active' : ''; ?>" id="scm-panel-gestiones-cobro" data-permission-tab="gestiones_cobro" data-admin-activity-panel="gestiones_cobro" data-scm-loaded="0">
              <?php echo $this->render_collection_management_shell(); ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('cotizaciones_mantenimiento', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'cotizaciones_mantenimiento' ? ' active' : ''; ?>" id="scm-panel-cotizaciones-mantenimiento" data-permission-tab="cotizaciones_mantenimiento" data-admin-activity-panel="cotizaciones_mantenimiento">
              <?php echo $this->render_cotizaciones_mantenimiento_panel($cotizacionesResult, $cotizacionesParams); ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('ordenes_mantenimiento', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'ordenes_mantenimiento' ? ' active' : ''; ?>" id="scm-panel-ordenes-mantenimiento" data-permission-tab="ordenes_mantenimiento" data-admin-activity-panel="ordenes_mantenimiento" data-scm-loaded="0">
              <?php echo $ordenesMantenimientoHtml; ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('actas_satisfaccion', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'actas_satisfaccion' ? ' active' : ''; ?>" id="scm-panel-actas-satisfaccion" data-permission-tab="actas_satisfaccion" data-admin-activity-panel="actas_satisfaccion" data-scm-loaded="0">
              <?php echo $actasSatisfaccionHtml; ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('preventivas_pendientes', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'preventivas_pendientes' ? ' active' : ''; ?>" id="scm-panel-preventivas-pendientes" data-permission-tab="preventivas_pendientes" data-admin-activity-panel="preventivas_pendientes" data-scm-loaded="0">
              <?php echo $preventivasPendientesHtml; ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('servicios_publicos_pendientes', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'servicios_publicos_pendientes' ? ' active' : ''; ?>" id="scm-panel-servicios-publicos-pendientes" data-permission-tab="servicios_publicos_pendientes" data-admin-activity-panel="servicios_publicos_pendientes" data-scm-loaded="0">
              <?php echo $serviciosPublicosPendientesHtml; ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('liquidador_servicios_publicos', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'liquidador_servicios_publicos' ? ' active' : ''; ?>" id="scm-panel-liquidador-servicios-publicos" data-permission-tab="liquidador_servicios_publicos" data-admin-activity-panel="liquidador_servicios_publicos">
              <?php echo $liquidadorServiciosPublicosHtml; ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('reportes_administrativos_pendientes', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'reportes_administrativos_pendientes' ? ' active' : ''; ?>" id="scm-panel-reportes-administrativos-pendientes" data-permission-tab="reportes_administrativos_pendientes" data-admin-activity-panel="reportes_administrativos_pendientes" data-scm-loaded="0">
              <?php echo $reportesAdministrativosPendientesHtml; ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('auditoria_canon_aseguradoras', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'auditoria_canon_aseguradoras' ? ' active' : ''; ?>" id="scm-panel-auditoria-canon-aseguradoras" data-permission-tab="auditoria_canon_aseguradoras" data-admin-activity-panel="auditoria_canon_aseguradoras" data-scm-loaded="0">
              <?php echo (new \SCM\Modules\CanonInsuranceAudit\CanonInsuranceAuditView())->renderPanel(); ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('cartas_aumento', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'cartas_aumento' ? ' active' : ''; ?>" id="scm-panel-cartas-aumento" data-permission-tab="cartas_aumento" data-admin-activity-panel="cartas_aumento" data-scm-loaded="0">
              <?php echo $cartasAumentoHtml; ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('hojas_cierre', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'hojas_cierre' ? ' active' : ''; ?>" id="scm-panel-hojas-cierre" data-permission-tab="hojas_cierre" data-admin-activity-panel="hojas_cierre" data-scm-loaded="0">
              <?php echo \SCM\Modules\ClosingSheets\ClosingSheetPanelView::shell(self::AJAX_CLOSING_SHEET_LIST); ?>
            </div>
          <?php endif; ?>

          <?php if (in_array('historial_inmueble', $allowedAdministrativeActivityTabs, true)): ?>
            <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === 'historial_inmueble' ? ' active' : ''; ?>" id="scm-panel-historial-inmueble" data-permission-tab="historial_inmueble" data-admin-activity-panel="historial_inmueble">
              <?php $phUi = \SCM\Modules\Pending\PublicServicesUi::class; ?>
              <section class="scm-property-history-v2 !sp-font-sans !sp-text-service-navy !sp-space-y-4" data-scm-property-history-panel aria-live="polite">
                <div class="<?php echo $phUi::CARD; ?> !sp-p-5 !sp-space-y-4">
                  <div class="!sp-flex !sp-flex-wrap !sp-items-center !sp-justify-between !sp-gap-3">
                    <div class="!sp-flex !sp-items-center !sp-gap-3"><span class="!sp-p-2.5 !sp-bg-amber-50 !sp-rounded-xl !sp-border !sp-border-solid !sp-border-amber-200"><?php echo $phUi::icon('clock', '!sp-w-6 !sp-h-6'); ?></span><div><h3 class="!sp-m-0 !sp-text-xl !sp-font-bold">Historial del inmueble</h3><p class="!sp-m-0 !sp-mt-1 !sp-text-xs !sp-text-service-muted">Contratos, casos, revisiones, cotizaciones, gestiones y movimientos en una sola línea de tiempo. Busca por contrato o por código web / inmueble.</p></div></div>
                  </div>
                  <form class="!sp-grid !sp-grid-cols-1 md:!sp-grid-cols-[1fr_1fr_auto_auto] !sp-items-end !sp-gap-3" data-scm-property-history-form autocomplete="off">
                    <label class="!sp-block" for="scm_property_history_contract"><span class="<?php echo $phUi::LABEL; ?>">Número de contrato</span><input id="scm_property_history_contract" name="contract_number" type="text" class="<?php echo $phUi::INPUT; ?>" placeholder="Ej: 660"></label>
                    <label class="!sp-block" for="scm_property_history_code"><span class="<?php echo $phUi::LABEL; ?>">Código web / inmueble</span><input id="scm_property_history_code" name="property_code" type="text" class="<?php echo $phUi::INPUT; ?>" placeholder="Ej: 3825"></label>
                    <button type="submit" class="<?php echo $phUi::PRIMARY; ?> !sp-h-10"><?php echo $phUi::icon('filter'); ?>Consultar historial</button>
                    <button type="button" class="<?php echo $phUi::SECONDARY; ?> !sp-h-10" data-scm-property-history-pdf disabled><?php echo $phUi::icon('download'); ?>Descargar PDF</button>
                  </form>
                  <p class="!sp-m-0 !sp-text-[11px] !sp-text-service-muted" data-scm-property-history-status role="status">Ingresa un contrato o un código web / inmueble para consultar.</p>
                </div>
                <div data-scm-property-history-results></div>
              </section>
            </div>
          <?php endif; ?>

          <?php foreach (['revisiones_ocupacion' => ['scm-panel-revisiones-ocupacion', 'revisiones'], 'inventarios_entrega' => ['scm-panel-inventarios-entrega', 'inventarios'], 'actas_entrega' => ['scm-panel-actas-entrega', 'actas'], 'revisiones_desocupacion' => ['scm-panel-revisiones-desocupacion', 'revisiones_recibo'], 'actas_revision_desocupacion' => ['scm-panel-actas-revision-desocupacion', 'actas_revision'], 'actas_recibo' => ['scm-panel-actas-recibo', 'actas_recibo']] as $deliveryTabKey => [$deliveryPanelId, $deliveryKind]): ?>
            <?php if (in_array($deliveryTabKey, $allowedAdministrativeActivityTabs, true)): ?>
              <div class="scm-admin-activity-panel<?php echo $initialAdministrativeActivityKey === $deliveryTabKey ? ' active' : ''; ?>" id="<?php echo esc_attr($deliveryPanelId); ?>" data-permission-tab="<?php echo esc_attr($deliveryTabKey); ?>" data-admin-activity-panel="<?php echo esc_attr($deliveryTabKey); ?>">
                <?php echo \SCM\Modules\Inventory\DeliveryProcessView::shell($deliveryKind, self::AJAX_DELIVERY_PROCESS_LIST); ?>
              </div>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      </div>

      <script src="<?php echo esc_url(rtrim((string) SCM_BASE_URL, '/') . '/assets/js/admin-dashboard-inline.js?v=' . SCM_VERSION); ?>" defer></script>
      <script src="<?php echo esc_url(rtrim((string) SCM_BASE_URL, '/') . '/assets/js/server-drafts.js?v=' . SCM_VERSION . '-' . (string) @filemtime(dirname(__DIR__, 3) . '/public/assets/js/server-drafts.js')); ?>" defer></script>
      <script src="<?php echo esc_url(rtrim((string) SCM_BASE_URL, '/') . '/assets/js/admin-case-create.js?v=' . SCM_VERSION . '-' . (string) @filemtime(dirname(__DIR__, 3) . '/public/assets/js/admin-case-create.js')); ?>" defer></script>
      <script src="<?php echo esc_url(rtrim((string) SCM_BASE_URL, '/') . '/assets/js/admin-case-link.js?v=' . SCM_VERSION . '-' . (string) @filemtime(dirname(__DIR__, 3) . '/public/assets/js/admin-case-link.js')); ?>" defer></script>
      <script src="<?php echo esc_url(rtrim((string) SCM_BASE_URL, '/') . '/assets/js/property-history-report.js?v=' . SCM_VERSION); ?>" defer></script>
      <script src="<?php echo esc_url(rtrim((string) SCM_BASE_URL, '/') . '/assets/js/admin-contract-note.js?v=' . SCM_VERSION . '-' . (string) @filemtime(dirname(__DIR__, 3) . '/public/assets/js/admin-contract-note.js')); ?>" defer></script>

      <?php if (in_array('notificaciones', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-admin-notificaciones' ? ' active' : ''; ?>" id="scm-panel-admin-notificaciones" data-permission-tab="notificaciones" data-scm-loaded="0">
          <?php echo $this->render_admin_notifications_shell(); ?>
        </div>
      <?php endif; ?>

      <?php if (in_array('funcionario_contratos', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-funcionario-contratos' ? ' active' : ''; ?>" id="scm-panel-funcionario-contratos" data-permission-tab="funcionario_contratos" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\ContractOwnership\ContractOwnershipView())->renderShell(in_array('contract_owner_change', $dashboardAllowedActions, true)); ?>
        </div>
      <?php endif; ?>

      <?php if (in_array('casos_juridicos', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-casos-juridicos' ? ' active' : ''; ?>" id="scm-panel-casos-juridicos" data-permission-tab="casos_juridicos" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\LegalCases\LegalCaseView())->renderShell(['manage' => in_array('legal_case_manage', $dashboardAllowedActions, true), 'send' => in_array('legal_case_send', $dashboardAllowedActions, true), 'config' => in_array('legal_case_config', $dashboardAllowedActions, true), 'export' => in_array('legal_case_export', $dashboardAllowedActions, true)], $assetBaseUrl . 'assets/vendor/quill/quill.js', $assetBaseUrl . 'assets/vendor/quill/quill.snow.css'); ?>
        </div>
      <?php endif; ?>

      <?php if (in_array('gestor_organizacional', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-gestor-organizacional' ? ' active' : ''; ?>" id="scm-panel-gestor-organizacional" data-permission-tab="gestor_organizacional" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\OrganizationManager\OrganizationManagerView())->renderShell(['view' => in_array('org_manager_view', $dashboardAllowedActions, true), 'manage' => in_array('org_manager_manage', $dashboardAllowedActions, true), 'delete' => in_array('org_manager_delete', $dashboardAllowedActions, true), 'transfer' => in_array('org_manager_transfer', $dashboardAllowedActions, true), 'export' => in_array('org_manager_export', $dashboardAllowedActions, true)], Auth::user(), $assetBaseUrl . 'assets/vendor/quill/quill.js', $assetBaseUrl . 'assets/vendor/quill/quill.snow.css'); ?>
        </div>
      <?php endif; ?>

      <?php if (in_array('metricas_contratos', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-movimientos-contratos' ? ' active' : ''; ?>" id="scm-panel-movimientos-contratos" data-permission-tab="metricas_contratos" data-scm-loaded="0">
          <?php
          // Abre la vista pedida si el cargo la tiene; si no, la primera que tenga.
          $contractMovementsView = \SCM\Modules\ContractMovements\ContractMovementsView::viewFromTab($tabKey);
          // Pendientes por entrega y Por terminar son partes de Ocupaciones y Desocupaciones: las ve quien ve esas vistas.
          $contractMovementsTabs = ['ocupaciones' => ['metricas_ocupaciones', 'cartera_ocupaciones'], 'por_entregar' => ['metricas_ocupaciones', 'cartera_ocupaciones'], 'desocupaciones' => ['metricas_desocupaciones', 'cartera_desocupaciones'], 'por_terminar' => ['metricas_desocupaciones', 'cartera_desocupaciones', 'metricas_por_terminar'], 'comparativo' => ['metricas_ocupaciones_vs'], 'aumentos' => ['metricas_aumentos']];
          if (array_intersect($contractMovementsTabs[$contractMovementsView] ?? [], $dashboardAllowedTabs) === []) {
            foreach ($contractMovementsTabs as $movementView => $movementTabs) {
              if (array_intersect($movementTabs, $dashboardAllowedTabs) !== []) { $contractMovementsView = $movementView; break; }
            }
          }
          echo (new \SCM\Modules\ContractMovements\ContractMovementsView())->renderShell($contractMovementsView);
          ?>
        </div>
      <?php endif; ?>

      <?php if (in_array('cartera_informe_desocupaciones', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-informe-desocupaciones' ? ' active' : ''; ?>" id="scm-panel-informe-desocupaciones" data-permission-tab="cartera_informe_desocupaciones" data-scm-loaded="0">
          <?php $vacateReportToday = new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota')); ?>
          <?php echo (new \SCM\Modules\ContractMovements\VacateReportView())->renderShell((int) $vacateReportToday->format('Y'), (int) $vacateReportToday->format('n')); ?>
        </div>
      <?php endif; ?>

        <?php if (in_array('mis_presupuestos', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-mis-presupuestos' ? ' active' : ''; ?>" id="scm-panel-mis-presupuestos" data-permission-tab="mis_presupuestos" data-scm-loaded="0">
          <?php $budgetToday = new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota')); ?>
          <?php echo (new \SCM\Modules\Metrics\EmployeeBudgetView())->shell((int) $budgetToday->format('Y'), (int) $budgetToday->format('n')); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('encuestas_atencion', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-encuestas-atencion' ? ' active' : ''; ?>" id="scm-panel-encuestas-atencion" data-permission-tab="encuestas_atencion" data-scm-loaded="0">
          <?php echo \SCM\Modules\CaseSurveys\CaseSurveysView::shell(); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('presupuestos_funcionarios', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-presupuestos-funcionarios' ? ' active' : ''; ?>" id="scm-panel-presupuestos-funcionarios" data-permission-tab="presupuestos_funcionarios" data-scm-loaded="0">
          <?php $budgetToday = new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota')); ?>
          <?php echo (new \SCM\Modules\Metrics\EmployeeBudgetView())->shell((int) $budgetToday->format('Y'), (int) $budgetToday->format('n'), FuncionarioOptions::panelFuncionarios($this->db)); ?>
        </div>
        <?php endif; ?>
      <?php if (in_array('metricas', $dashboardAllowedTabs, true)): ?>
        <?php $metricsPanelsView = new \SCM\Modules\Metrics\MetricsPanelsView(); ?>
        <?php if (in_array('metricas_casos', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-metricas-casos' ? ' active' : ''; ?>" id="scm-panel-metricas-casos" data-permission-tab="metricas_casos" data-scm-loaded="0">
          <?php echo $metricsPanelsView->renderCasesShell(); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('metricas_cotizaciones', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-metricas-cotizaciones' ? ' active' : ''; ?>" id="scm-panel-metricas-cotizaciones" data-permission-tab="metricas_cotizaciones" data-scm-loaded="0">
          <?php echo $metricsPanelsView->renderQuotesShell(); ?>
        </div>
        <?php endif; ?>
        <?php foreach (\SCM\Modules\Metrics\MaintenanceCostBenefitReport::SCOPES as $costScope => $costView): ?>
          <?php if (in_array($costView['tab'], $dashboardAllowedTabs, true)): ?>
          <div class="scm-tab-panel<?php echo $initialTab === $costView['panel'] ? ' active' : ''; ?>" id="<?php echo $costView['panel']; ?>" data-permission-tab="<?php echo $costView['tab']; ?>" data-scm-loaded="0">
            <?php echo $metricsPanelsView->renderCostBenefitShell($costScope); ?>
          </div>
          <?php endif; ?>
        <?php endforeach; ?>
        <?php $maintenanceMetricsView = new \SCM\Modules\Metrics\MaintenanceMetricsView(); ?>
        <?php if (in_array('metricas_preventivas', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-metricas-preventivas' ? ' active' : ''; ?>" id="scm-panel-metricas-preventivas" data-permission-tab="metricas_preventivas" data-scm-loaded="0">
          <?php echo $maintenanceMetricsView->shell('preventiva'); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('metricas_servicios_publicos', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-metricas-servicios-publicos' ? ' active' : ''; ?>" id="scm-panel-metricas-servicios-publicos" data-permission-tab="metricas_servicios_publicos" data-scm-loaded="0">
          <?php echo $maintenanceMetricsView->shell('servicios'); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('metricas_crecimiento', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-metricas-crecimiento' ? ' active' : ''; ?>" id="scm-panel-metricas-crecimiento" data-permission-tab="metricas_crecimiento" data-scm-loaded="0">
          <?php echo $maintenanceMetricsView->shell('crecimiento'); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('metricas_api_docs', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-metricas-api-docs' ? ' active' : ''; ?>" id="scm-panel-metricas-api-docs" data-permission-tab="metricas_api_docs" data-scm-loaded="1">
          <?php echo (new \SCM\Modules\Metrics\MetricsApiDocsView())->render(
            rtrim((string) SCM_BASE_URL, '/') . '/metrics-api.php',
            \SCM\Modules\Metrics\MetricsApi::activeTokenCount((string) ($GLOBALS['scmConfig']['metrics_api_tokens'] ?? '')),
            array_map(static fn(array $e): array => ['id' => (string) $e['id'], 'name' => (string) $e['name']], \SCM\Support\FuncionarioOptions::panelFuncionarios($this->db)),
            \SCM\Modules\Metrics\MetricsApiDocsView::viewFromTab((string) $tabKey)
          ); ?>
        </div>
        <?php endif; ?>
      <?php endif; ?>

      <?php // Herramientas: cada panel depende solo de su propio permiso, no de tener Métricas. ?>
        <?php if (in_array('herramienta_pse', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-herramienta-pse' ? ' active' : ''; ?>" id="scm-panel-herramienta-pse" data-permission-tab="herramienta_pse" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\Tools\ToolsView())->pse($this->toolsPseFormValues()); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('herramienta_mora', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-herramienta-mora' ? ' active' : ''; ?>" id="scm-panel-herramienta-mora" data-permission-tab="herramienta_mora" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\Tools\ToolsView())->mora(); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('herramienta_mercado', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-herramienta-mercado' ? ' active' : ''; ?>" id="scm-panel-herramienta-mercado" data-permission-tab="herramienta_mercado" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\Tools\ToolsView())->market($this->canSeeMarketStatsAdmin()); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('herramienta_aseo', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-herramienta-aseo' ? ' active' : ''; ?>" id="scm-panel-herramienta-aseo" data-permission-tab="herramienta_aseo" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\Tools\ToolsView())->cleaning($this->canSeeCleaningInternal(), (new \SCM\Modules\Tools\CleaningSettings($this->db))->read()); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('herramienta_duplicar_inventario', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-herramienta-duplicar-inventario' ? ' active' : ''; ?>" id="scm-panel-herramienta-duplicar-inventario" data-permission-tab="herramienta_duplicar_inventario">
          <?php echo (new \SCM\Modules\Tools\ToolsView())->duplicateInventory(); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('herramienta_fechas_fin', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-herramienta-fechas-fin' ? ' active' : ''; ?>" id="scm-panel-herramienta-fechas-fin" data-permission-tab="herramienta_fechas_fin" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\Tools\ToolsView())->endDates(); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('herramienta_ingreso_neto', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-herramienta-ingreso-neto' ? ' active' : ''; ?>" id="scm-panel-herramienta-ingreso-neto" data-permission-tab="herramienta_ingreso_neto" data-scm-loaded="0">
          <?php echo \SCM\Modules\Tools\OwnerPreapprovalView::render(new \SCM\Modules\Tools\OwnerPreapprovalService($this->db)); ?>
        </div>
        <?php endif; ?>
        <?php if (in_array('herramienta_simulador_credito', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-herramienta-simulador-credito' ? ' active' : ''; ?>" id="scm-panel-herramienta-simulador-credito" data-permission-tab="herramienta_simulador_credito">
          <?php $creditSimulation = new \SCM\Modules\Tools\CreditSimulationService(\SCM\Modules\OwnerCredits\OwnerCreditSettings::read(\SCM\Core\App::settings())); ?>
          <?php echo (new \SCM\Modules\Tools\ToolsView())->creditSimulator($creditSimulation->defaults(), $creditSimulation->rateStatus()); ?>
        </div>
        <?php endif; ?>

      <?php // Créditos (Actividades Administrativas): panel propio, no depende de Métricas. ?>
      <?php if (in_array('credito_propietario', $dashboardAllowedTabs, true)): ?>
        <div class="scm-tab-panel<?php echo $initialTab === 'scm-panel-credito-propietario' ? ' active' : ''; ?>" id="scm-panel-credito-propietario" data-permission-tab="credito_propietario" data-scm-loaded="0">
          <?php echo (new \SCM\Modules\OwnerCredits\OwnerCreditView())->shell(); ?>
        </div>
      <?php endif; ?>

      <?php echo \SCM\Views\GuideModalView::render(); ?>
      <?php if ($canManageDashboardPermissions): ?>
        <?php echo $this->renderDashboardPermissionsModal($dashboardPermissionTabs, $dashboardCargoOptions, $dashboardPermissionConfig, $dashboardFuncionarioCargoIds, $adminDuePopupCargoIds, $dashboardActionPermissionCatalog, $dashboardActionPermissionConfig); ?>
      <?php endif; ?>
      <?php if ($canManagePublicPqrSettings): ?>
        <button type="button" id="scm-open-pqr-settings" style="display:none !important;" aria-hidden="true" tabindex="-1">Configuraci&oacute;n de Guardian</button>
        <div id="scm-pqr-settings-modal" data-scm-lazy-settings="public-pqr" aria-hidden="true"></div>
        <button type="button" id="scm-open-ticket-topic-settings" style="display:none !important;" aria-hidden="true" tabindex="-1">Temas de Casos</button>
        <?php echo $this->renderDashboardTicketTopicSettingsModal(); ?>
        <button type="button" id="scm-open-case-catalog-settings" style="display:none !important;" aria-hidden="true" tabindex="-1">Temas de ayuda</button>
        <?php echo $this->renderDashboardCaseCatalogSettingsModal(); ?>
      <?php endif; ?>
      <?php if ($canManageInternalNotificationSettings): ?>
        <div id="scm-internal-notifications-modal" data-scm-lazy-settings="internal-notifications" aria-hidden="true"></div>
      <?php endif; ?>

      <div class="scm-case-modal" id="scm-case-modal" aria-hidden="true">
        <div class="scm-case-dialog" role="dialog" aria-modal="true" aria-labelledby="scm-case-title">
          <button class="scm-case-close" type="button" aria-label="Cerrar vista del caso" onclick="scmCloseCase(this)">&times;</button>
          <div class="scm-case-head">
            <div class="scm-case-breadcrumb">
              <span class="material-symbols-outlined text-[16px]">folder_managed</span>
              <span>Casos</span>
              <span class="material-symbols-outlined text-[14px]">chevron_right</span>
              <span id="scm-case-breadcrumb-dept">Servicios Inmobiliarios</span>
              <span class="material-symbols-outlined text-[14px]">chevron_right</span>
              <span class="scm-case-breadcrumb-num" id="scm-case-breadcrumb-num">#...</span>
            </div>
            <div class="scm-case-head-main">
              <div class="scm-case-head-meta" id="scm-case-meta"></div>
              <h3 id="scm-case-title">Vista del caso</h3>
              <div id="scm-case-subtitle"></div>
            </div>
            <div class="scm-case-head-actions" id="scm-case-head-actions"></div>
          </div>
          <div class="scm-case-body" id="scm-case-body"></div>
        </div>
      </div>
    </div>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/scm-photo-compress.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/scm-photo-compress.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/server-drafts.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/server-drafts.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/ticket-completion-form-state.js?v=' . SCM_VERSION); ?>" data-scm-draft-user="<?php echo self::h((string) \SCM\Core\Auth::userId()); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-inventory-form.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-inventory-form.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/quote-financing-preview.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/quote-financing-preview.js'))); ?>" defer></script>
    <script src="<?php echo $jsUrl; ?>" defer></script>
    <script src="<?php echo $dashboardRuntimeJsUrl; ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-config-modals.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-config-modals.js'))); ?>" defer></script>
    <script src="<?php echo $collectionManagementJsUrl; ?>" defer></script>
    <script src="<?php echo $canonInsuranceAuditJsUrl; ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-owner-credits.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-owner-credits.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-tools.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-tools.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/owner-net-income.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/owner-net-income.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-administrative-reports.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-administrative-reports.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-delivery-process.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-delivery-process.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-closing-sheets.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-closing-sheets.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-contract-end-dates.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-contract-end-dates.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-contract-movements.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-contract-movements.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-vacate-report.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-vacate-report.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-api-docs.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-api-docs.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-case-metrics.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-case-metrics.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-quote-metrics.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-quote-metrics.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-quote-quality.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-quote-quality.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-cost-benefit-metrics.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-cost-benefit-metrics.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-surveys.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-surveys.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-employee-settings.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-employee-settings.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-contract-ownership.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-contract-ownership.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/admin-legal-cases.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/admin-legal-cases.js'))); ?>" defer></script>
    <script src="<?php echo self::h($assetBaseUrl . 'assets/js/organization-manager.js?v=' . rawurlencode($assetVersion($assetBasePath . 'assets/js/organization-manager.js'))); ?>" defer></script>
    <script src="<?php echo $guideJsUrl; ?>" defer></script>
    <script src="<?php echo $damageJsUrl; ?>" defer></script>
<?php
    return (string)ob_get_clean();
  }

  private function renderDashboardTicketTopicSettingsModal(): string
  {
    $topicTabsHtml = '';
    foreach (self::configuredGenericTicketTabDefinitions() as $tabKey => $definition) {
      $label = trim((string) ($definition['label'] ?? $tabKey));
      $topics = self::sanitizeTicketTopicList($definition['temas'] ?? []);
      $topicCount = count($topics);
      $topicChips = '';
      foreach ($topics as $topic) {
        $topicChips .= '<span class="scm-topic-chip">' . esc_html($topic) . '</span>';
      }
      $topicTabsHtml .= '<section class="scm-ticket-topic-config-field scm-topic-card" data-scm-topic-card="' . esc_attr((string) $tabKey) . '" data-scm-topic-label="' . esc_attr($label) . '">';
      $topicTabsHtml .= '<header class="scm-topic-card-head"><strong>' . esc_html($label) . '</strong><em data-scm-topic-count>' . esc_html((string) $topicCount) . ' temas</em></header>';
      $topicTabsHtml .= '<div class="scm-topic-chips" data-scm-topic-chips>' . $topicChips . '</div>';
      $topicTabsHtml .= '<div class="scm-topic-add"><input type="text" data-scm-topic-input placeholder="Agregar tema y presionar Enter" aria-label="Agregar tema a ' . esc_attr($label) . '" autocomplete="off"><button type="button" data-scm-topic-add aria-label="Agregar tema"><span class="material-symbols-outlined" aria-hidden="true">add</span></button></div>';
      $topicTabsHtml .= '<details class="scm-topic-raw"><summary>Editar como lista</summary><textarea name="topics[' . esc_attr((string) $tabKey) . ']" class="textarea textarea-bordered scm-input" rows="5" data-scm-topic-source aria-label="Temas de ' . esc_attr($label) . ', uno por línea">' . esc_textarea(implode("\n", $topics)) . '</textarea><small>Un tema por l&iacute;nea. Sirve para pegar varios temas a la vez.</small></details>';
      $topicTabsHtml .= '</section>';
    }

    ob_start();
?>
    <div id="scm-ticket-topic-settings-modal" class="scm-pqr-settings-modal scm-ticket-topic-settings-modal scm-config-modal--topics scm-tw-modal fixed inset-0 z-50 p-3 bg-slate-900/70 backdrop-blur-md" aria-hidden="true">
      <div class="scm-pqr-settings-dialog scm-tw-dialog bg-white rounded-2xl shadow-xl flex flex-col overflow-hidden border border-slate-200" role="dialog" aria-modal="true" aria-labelledby="scm-ticket-topic-settings-title">
        <button type="button" class="scm-pqr-settings-close scm-tw-close" id="scm-close-ticket-topic-settings" aria-label="Cerrar">&times;</button>
        <div class="scm-pqr-settings-head scm-tw-head bg-[#0f1e36] text-white px-6 py-5 flex items-start gap-4">
          <span class="scm-config-head-icon material-symbols-outlined shrink-0" aria-hidden="true">sell</span>
          <h3 id="scm-ticket-topic-settings-title" class="text-2xl font-bold text-white">Temas de Casos</h3>
          <span class="scm-config-head-badge inline-flex rounded-full text-[10px] font-bold uppercase">Taxonom&iacute;a operativa</span>
          <p>Define qu&eacute; valores de <code>tema_ayuda</code> alimentan Entrega, Preventiva, Recibo, Contractual y las dem&aacute;s pesta&ntilde;as operativas.</p>
        </div>
        <div class="scm-topic-toolbar">
          <label class="scm-perm-search">
            <span class="material-symbols-outlined" aria-hidden="true">search</span>
            <input type="search" data-scm-topic-search placeholder="Buscar un tema en todas las bandejas" aria-label="Buscar tema" autocomplete="off">
          </label>
          <p data-scm-topic-summary></p>
        </div>
        <div class="scm-config-info-strip"><strong>C&oacute;mo funciona:</strong> un caso entra a la bandeja cuyo tema coincide con su <code>tema_ayuda</code>. Los temas marcados en &aacute;mbar est&aacute;n en m&aacute;s de una bandeja. Si dejas una bandeja vac&iacute;a, vuelve a usar sus temas por defecto.</div>
        <section class="scm-pqr-settings-section bg-slate-100 p-6">
          <form id="scm-ticket-topic-tabs-form" class="scm-ticket-topic-tabs-form scm-pqr-config-form" method="post" autocomplete="off">
            <div class="scm-ticket-topic-config-grid"><?php echo $topicTabsHtml; ?></div>
            <div class="scm-pqr-config-actions">
              <button type="submit" class="scm-btn-primary btn btn-primary btn-sm">Guardar temas</button>
              <small class="scm-ticket-topic-tabs-msg" aria-live="polite"></small>
            </div>
          </form>
        </section>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function renderDashboardCaseCatalogSettingsModal(): string
  {
    $topics = \SCM\Support\PanelCaseCatalog::helpTopics();
    $topicChips = '';
    foreach ($topics as $topic) {
      $topicChips .= '<span class="scm-topic-chip">' . esc_html($topic) . '</span>';
    }

    ob_start();
?>
    <div id="scm-case-catalog-settings-modal" class="scm-pqr-settings-modal scm-ticket-topic-settings-modal scm-config-modal--topics scm-tw-modal fixed inset-0 z-50 p-3 bg-slate-900/70 backdrop-blur-md" aria-hidden="true">
      <div class="scm-pqr-settings-dialog scm-tw-dialog bg-white rounded-2xl shadow-xl flex flex-col overflow-hidden border border-slate-200" role="dialog" aria-modal="true" aria-labelledby="scm-case-catalog-settings-title">
        <button type="button" class="scm-pqr-settings-close scm-tw-close" id="scm-close-case-catalog-settings" aria-label="Cerrar">&times;</button>
        <div class="scm-pqr-settings-head scm-tw-head bg-[#0f1e36] text-white px-6 py-5 flex items-start gap-4">
          <span class="scm-config-head-icon material-symbols-outlined shrink-0" aria-hidden="true">category</span>
          <h3 id="scm-case-catalog-settings-title" class="text-2xl font-bold text-white">Temas de ayuda</h3>
          <span class="scm-config-head-badge inline-flex rounded-full text-[10px] font-bold uppercase">Opciones del panel</span>
          <p>Define qu&eacute; temas de ayuda se ofrecen al crear o editar un caso. Las categor&iacute;as del calendario se configuran en Configuraci&oacute;n &rsaquo; Categor&iacute;as del calendario.</p>
        </div>
        <section class="scm-pqr-settings-section bg-slate-100 p-6">
          <form id="scm-case-catalog-form" class="scm-pqr-config-form" method="post" autocomplete="off">
            <div class="scm-ticket-topic-config-grid">
              <section class="scm-ticket-topic-config-field scm-topic-card" data-scm-topic-card="help_topics" data-scm-topic-label="Temas de ayuda">
                <header class="scm-topic-card-head"><strong>Temas de ayuda</strong><em data-scm-topic-count><?php echo esc_html((string) count($topics)); ?> temas</em></header>
                <div class="scm-topic-chips" data-scm-topic-chips><?php echo $topicChips; ?></div>
                <div class="scm-topic-add"><input type="text" data-scm-topic-input placeholder="Agregar tema y presionar Enter" aria-label="Agregar tema de ayuda" autocomplete="off"><button type="button" data-scm-topic-add aria-label="Agregar tema"><span class="material-symbols-outlined" aria-hidden="true">add</span></button></div>
                <details class="scm-topic-raw"><summary>Editar como lista</summary><textarea name="help_topics" class="textarea textarea-bordered scm-input" rows="6" data-scm-topic-source aria-label="Temas de ayuda, uno por línea"><?php echo esc_textarea(implode("\n", $topics)); ?></textarea><small>Un tema por l&iacute;nea. Se usan en Crear nuevo caso, Editar datos del caso y crear caso desde contratos.</small></details>
              </section>
            </div>
            <div class="scm-pqr-config-actions">
              <button type="submit" class="scm-btn-primary btn btn-primary btn-sm">Guardar configuraci&oacute;n</button>
              <small class="scm-case-catalog-msg" aria-live="polite"></small>
            </div>
          </form>
        </section>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function renderDashboardPublicPqrSettingsModal(): string
  {
    $currentNotifIds = \SCM\Modules\PublicTickets\PublicTicketsService::getNotifResponsables();
    $selectedNotifMap = [];
    foreach ($currentNotifIds as $notifId) {
      $notifId = trim((string) $notifId);
      if ($notifId !== '') {
        $selectedNotifMap[$notifId] = true;
      }
    }

    $themes = $this->get_public_pqr_themes();
    $corresponsables = $this->get_public_pqr_corresponsables();
    $corresponsableCandidates = $this->get_public_pqr_corresponsable_candidates();

    $notifOptions = '';
    foreach ($corresponsableCandidates as $func) {
      $id = trim((string) ($func['id'] ?? ''));
      if ($id === '') {
        continue;
      }
      $label = trim((string) ($func['label'] ?? $id));
      $sel = isset($selectedNotifMap[$id]) ? ' selected' : '';
      $notifOptions .= '<option value="' . self::h($id) . '"' . $sel . '>' . self::h($label) . '</option>';
    }

    $buildCorrespOptions = function (array $selectedIds) use ($corresponsableCandidates): string {
      $selectedCorresponsables = [];
      foreach ($selectedIds as $idSaved) {
        $idSaved = trim((string) $idSaved);
        if ($idSaved !== '') {
          $selectedCorresponsables[$idSaved] = true;
        }
      }

      $options = '';
      foreach ($corresponsableCandidates as $func) {
        $id = trim((string) ($func['id'] ?? ''));
        if ($id === '') {
          continue;
        }
        $label = trim((string) ($func['label'] ?? $id));
        $selected = isset($selectedCorresponsables[$id]) ? ' selected' : '';
        $options .= '<option value="' . self::h($id) . '"' . $selected . '>' . self::h($label) . '</option>';
      }

      return $options;
    };
    $countSelected = static function (array $selectedIds): int {
      $selected = [];
      foreach ($selectedIds as $selectedId) {
        $selectedId = trim((string) $selectedId);
        if ($selectedId !== '') {
          $selected[$selectedId] = true;
        }
      }
      return count($selected);
    };

    $correspGridHtml = '';
    $themeIndex = 0;
    foreach ($themes as $theme) {
      $assignmentValue = is_array($corresponsables[$theme] ?? null) ? $corresponsables[$theme] : [];
      $generalIds = $this->public_pqr_corresponsable_scope_ids($assignmentValue, 'default');
      $ownerIds = $this->public_pqr_corresponsable_scope_ids($assignmentValue, 'propietario');
      $tenantIds = $this->public_pqr_corresponsable_scope_ids($assignmentValue, 'arrendatario');
      $coproIds = $this->public_pqr_corresponsable_scope_ids($assignmentValue, 'copropiedad');
      $clientIds = $this->public_pqr_corresponsable_scope_ids($assignmentValue, 'cliente');
      $totalSelected = $countSelected(array_merge($generalIds, $ownerIds, $tenantIds, $coproIds, $clientIds));
      $generalOptions = $buildCorrespOptions($generalIds);
      $ownerOptions = $buildCorrespOptions($ownerIds);
      $tenantOptions = $buildCorrespOptions($tenantIds);
      $coproOptions = $buildCorrespOptions($coproIds);
      $clientOptions = $buildCorrespOptions($clientIds);
      $isOpen = $themeIndex < 3 || $totalSelected > 0;

      $correspGridHtml .= '<details class="scm-pqr-theme-details"' . ($isOpen ? ' open' : '') . '>';
      $correspGridHtml .= '<summary><span>' . self::h((string) $theme) . '</span><small>' . self::h((string) $totalSelected) . ' seleccionados</small></summary>';
      $correspGridHtml .= '<form class="scm-public-pqr-corresponsable-form scm-pqr-config-form scm-dashboard-pqr-config-form" method="post" autocomplete="off">';
      $correspGridHtml .= '<input type="hidden" name="tema_ayuda" value="' . self::h((string) $theme) . '">';
      $correspGridHtml .= '<small>General aplica cuando no hay responsable especifico por actor.</small>';
      $correspGridHtml .= '<label>General</label>';
      $correspGridHtml .= '<select name="corresponsable_ids[]" class="select select-bordered select-sm scm-select" multiple size="4">' . $generalOptions . '</select>';
      $correspGridHtml .= '<label>Propietario</label>';
      $correspGridHtml .= '<select name="corresponsable_actor[propietario][]" class="select select-bordered select-sm scm-select" multiple size="4">' . $ownerOptions . '</select>';
      $correspGridHtml .= '<label>Arrendatario</label>';
      $correspGridHtml .= '<select name="corresponsable_actor[arrendatario][]" class="select select-bordered select-sm scm-select" multiple size="4">' . $tenantOptions . '</select>';
      $correspGridHtml .= '<label>Copropiedad</label>';
      $correspGridHtml .= '<select name="corresponsable_actor[copropiedad][]" class="select select-bordered select-sm scm-select" multiple size="4">' . $coproOptions . '</select>';
      $correspGridHtml .= '<label>Cliente</label>';
      $correspGridHtml .= '<select name="corresponsable_actor[cliente][]" class="select select-bordered select-sm scm-select" multiple size="4">' . $clientOptions . '</select>';
      $correspGridHtml .= '<div class="scm-pqr-config-actions"><button type="submit" class="scm-btn-primary btn btn-primary btn-sm">Guardar</button><small class="scm-public-pqr-corresponsable-msg" aria-live="polite"></small></div>';
      $correspGridHtml .= '</form>';
      $correspGridHtml .= '</details>';
      $themeIndex++;
    }

    if (empty($corresponsableCandidates)) {
      $correspGridHtml = '<p class="scm-pqr-config-empty">No hay funcionarios disponibles para configurar.</p>';
    }

    ob_start();
?>
    <div id="scm-pqr-settings-modal" class="scm-pqr-settings-modal scm-config-modal--guardian scm-tw-modal fixed inset-0 z-50 p-3 bg-slate-900/70 backdrop-blur-md" data-scm-dashboard-pqr-settings="1" aria-hidden="true">
      <div class="scm-pqr-settings-dialog scm-tw-dialog bg-white rounded-2xl shadow-xl flex flex-col overflow-hidden border border-slate-200" role="dialog" aria-modal="true" aria-labelledby="scm-pqr-settings-title">
        <button type="button" class="scm-pqr-settings-close scm-tw-close" id="scm-close-pqr-settings" aria-label="Cerrar">&times;</button>
        <div class="scm-pqr-settings-head scm-tw-head bg-[#0f1e36] text-white px-6 py-5 flex items-start gap-4">
          <span class="scm-config-head-icon material-symbols-outlined" aria-hidden="true">shield</span>
          <h3 id="scm-pqr-settings-title" class="text-2xl font-bold text-white">Configuraci&oacute;n de Guardian</h3>
          <p>Define qui&eacute;n recibe notificaciones nuevas y qui&eacute;nes quedan como corresponsables por tipo de solicitud.</p>
        </div>
        <section class="scm-pqr-settings-section">
          <h4>Funcionarios que reciben notificaciones</h4>
          <p>Recibir&aacute;n WhatsApp y correo cada vez que se cree una solicitud desde Guardian. Puedes seleccionar varios funcionarios.</p>
          <form class="scm-notif-responsable-form scm-pqr-config-form scm-dashboard-pqr-config-form" method="post" autocomplete="off">
            <div class="scm-pqr-settings-select-wrap">
              <select name="notif_responsable_ids[]" class="select select-bordered select-sm scm-select" multiple size="4"><?php echo $notifOptions; ?></select>
              <small>Busca el funcionario y selecciónalo; puedes retirar cada chip con la x.</small>
            </div>
            <button type="submit" class="scm-btn-primary btn btn-primary btn-sm">Guardar</button>
            <small class="scm-notif-responsable-msg" aria-live="polite"></small>
          </form>
        </section>
        <section class="scm-pqr-settings-section">
          <h4>Corresponsables por tipo de solicitud</h4>
          <p>Puedes seleccionar responsables generales o espec&iacute;ficos por propietario, arrendatario, copropiedad y cliente.</p>
          <div class="scm-pqr-settings-grid"><?php echo $correspGridHtml; ?></div>
        </section>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function renderDashboardInternalNotificationsModal(): string
  {
    $settings = $this->internalNotificationSettingsConfig();
    $catalog = $this->internalNotificationActionCatalog();
    $funcionarios = $this->internalNotificationFuncionarioOptions();
    $allActiveFuncionarios = $this->internalNotificationFuncionarioOptions(true);
    $buildOptions = function (array $selectedIds, bool $allActive = false) use ($funcionarios, $allActiveFuncionarios): string {
      $selected = [];
      foreach ($selectedIds as $selectedId) {
        $selected[(string) ((int) $selectedId)] = true;
      }
      $html = '';
      foreach ($allActive ? $allActiveFuncionarios : $funcionarios as $funcionario) {
        $id = trim((string) ($funcionario['id'] ?? ''));
        if ($id === '') {
          continue;
        }
        $label = trim((string) ($funcionario['label'] ?? $id));
        $html .= '<option value="' . esc_attr($id) . '"' . (isset($selected[$id]) ? ' selected' : '') . '>' . esc_html($label) . '</option>';
      }
      return $html;
    };

    $groupsHtml = '';
    // Filtros: elegir una acción para ver quién la recibe, o un funcionario para ver qué acciones tiene.
    $actionOptions = '';
    foreach ($catalog as $groupKey => $group) {
      $actionOptions .= '<optgroup label="' . esc_attr((string) ($group['label'] ?? $groupKey)) . '">';
      foreach ((array) ($group['items'] ?? []) as $actionKey => $item) {
        $action = trim((string) $actionKey);
        if ($action === '') {
          continue;
        }
        $label = (string) ($item['label'] ?? $action);
        $actionOptions .= '<option value="' . esc_attr($action) . '" data-label="' . esc_attr($label) . '">' . esc_html($label) . '</option>';
      }
      $actionOptions .= '</optgroup>';
    }
    $people = [];
    foreach (array_merge($funcionarios, $allActiveFuncionarios) as $funcionario) {
      $id = trim((string) ($funcionario['id'] ?? ''));
      if ($id !== '') $people[$id] = trim((string) ($funcionario['label'] ?? $id));
    }
    asort($people, SORT_NATURAL | SORT_FLAG_CASE);
    $peopleOptions = '';
    foreach ($people as $id => $label) {
      $peopleOptions .= '<option value="' . esc_attr((string) $id) . '">' . esc_html($label) . '</option>';
    }
    $filterHtml = '<div class="scm-internal-notif-filter" data-internal-notif-filter>'
      . '<label><span>Acción</span><select class="select select-bordered select-sm" data-internal-notif-filter-action><option value="">Todas las acciones</option>' . $actionOptions . '</select></label>'
      . '<label><span>Funcionario</span><select class="select select-bordered select-sm" data-internal-notif-filter-person><option value="">Todos los funcionarios</option>' . $peopleOptions . '</select></label>'
      . '<button type="button" class="btn btn-ghost btn-sm" data-internal-notif-filter-clear>Limpiar</button>'
      . '<small data-internal-notif-filter-status aria-live="polite"></small>'
      . '</div>';
    foreach ($catalog as $groupKey => $group) {
      $groupsHtml .= '<section class="scm-internal-notif-group" data-internal-notif-group="' . esc_attr((string) $groupKey) . '">';
      $groupsHtml .= '<h4>' . esc_html((string) ($group['label'] ?? $groupKey)) . '</h4>';
      foreach ((array) ($group['items'] ?? []) as $actionKey => $item) {
        $action = trim((string) $actionKey);
        if ($action === '') {
          continue;
        }
        $selectedIds = is_array($settings[$action] ?? null) ? $settings[$action] : [];
        $groupsHtml .= '<div class="scm-internal-notif-action" data-internal-notif-action="' . esc_attr($action) . '">';
        $groupsHtml .= '<div class="scm-internal-notif-action-head">';
        $groupsHtml .= '<strong>' . esc_html((string) ($item['label'] ?? $action)) . '</strong>';
        $groupsHtml .= '<span>' . esc_html(str_replace(['Email interno en cola','Email interno'],['CC por correo','CC por correo'],(string) ($item['channel'] ?? 'CC por correo'))) . '</span>';
        $groupsHtml .= '</div>';
        $groupsHtml .= '<p>' . esc_html((string) ($item['description'] ?? '')) . '</p>';
        $groupsHtml .= '<select name="settings[' . esc_attr($action) . '][]" class="select select-bordered select-sm scm-select" multiple size="4">' . $buildOptions($selectedIds, in_array($action, \SCM\Support\InternalNotificationRecipients::ALL_ACTIVE_ACTIONS, true)) . '</select>';
        $groupsHtml .= '</div>';
      }
      $groupsHtml .= '</section>';
    }
    if ($funcionarios === [] && $allActiveFuncionarios === []) {
      $groupsHtml = '<p class="scm-pqr-config-empty">No hay funcionarios activos disponibles para configurar.</p>';
    }

    ob_start();
?>
    <div id="scm-internal-notifications-modal" class="scm-pqr-settings-modal scm-internal-notifications-modal scm-config-modal--internal scm-tw-modal fixed inset-0 z-50 p-3 bg-slate-900/70 backdrop-blur-md" aria-hidden="true">
      <div class="scm-pqr-settings-dialog scm-internal-notifications-dialog scm-tw-dialog bg-white rounded-2xl shadow-xl flex flex-col overflow-hidden border border-slate-200" role="dialog" aria-modal="true" aria-labelledby="scm-internal-notifications-title">
        <button type="button" class="scm-pqr-settings-close scm-tw-close" id="scm-close-internal-notifications" aria-label="Cerrar">&times;</button>
        <div class="scm-pqr-settings-head scm-tw-head bg-[#0f1e36] text-white px-6 py-5">
          <span class="scm-config-head-badge inline-flex rounded-full text-[10px] font-bold uppercase">Configuraci&oacute;n &amp; despacho</span>
          <h3 id="scm-internal-notifications-title" class="text-2xl font-bold text-white">Notificaciones internas administrativas</h3>
          <p>Selecciona los funcionarios que reciben copia en CC de los correos de cada acción. WhatsApp y calendario conservan sus destinatarios individuales.</p>
        </div>
        <form id="scm-internal-notifications-form" class="scm-internal-notifications-form" autocomplete="off">
          <div class="scm-internal-notifications-body">
          <div class="scm-config-info-strip"><strong>Copias por acción:</strong> Los funcionarios seleccionados reciben CC del correo principal. Si el aviso es solo interno, uno queda en Para y los demás en CC. El autor no se agrega automáticamente. Los códigos de firma son exclusivos del firmante.</div>
          <section class="scm-pqr-settings-section">
            <h4>Acciones y destinatarios internos</h4>
            <p>Selecciona uno o varios funcionarios por acción. Sus correos reciben CC; dejar una acción vacía desactiva sus copias internas.</p>
            <?php echo $filterHtml; ?>
            <div class="scm-internal-notif-grid"><?php echo $groupsHtml; ?></div>
          </section>
          </div>
          <div class="scm-pqr-config-actions scm-internal-notif-actions">
            <small id="scm-internal-notifications-msg" aria-live="polite"></small>
            <button type="submit" class="scm-btn-primary btn btn-primary btn-sm">Guardar notificaciones internas</button>
          </div>
        </form>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,string> $tabs @param array<int,array<string,string>> $cargos @param array<string,array<int,string>> $permissions @param array<int,string> $employeeCargoIds @param array<int,string> $adminDuePopupCargoIds @param array<string,array{label:string,items:array<string,string>}> $actionCatalog @param array<string,array<int,string>> $actionPermissions */
  private function renderDashboardPermissionsModal(array $tabs, array $cargos, array $permissions, array $employeeCargoIds, array $adminDuePopupCargoIds, array $actionCatalog = [], array $actionPermissions = []): string
  {
    // Mismos grupos, orden y opciones que el menú del header (includes/header.php).
    $tabGroupDefs = [
      ['label' => 'Inicio', 'tabs' => [
        'mi_calendario' => '',
        'calendario_equipo' => '',
        'vencimientos' => '',
        'historial_inmueble' => '',
      ]],
      ['label' => 'Gestión de casos', 'tabs' => [
        'abiertos' => '',
        'mis_tickets' => '',
        'postergados' => '',
        'cerrados' => '',
      ]],
      ['label' => 'Actividades administrativas', 'hint' => 'Mantenimiento', 'tabs' => [
        'cotizaciones_mantenimiento' => '',
        'ordenes_mantenimiento' => '',
        'actas_satisfaccion' => '',
        'preventivas_pendientes' => '',
      ]],
      ['label' => 'Actividades administrativas', 'hint' => 'Servicios públicos y otras', 'tabs' => [
        'servicios_publicos_pendientes' => '',
        'liquidador_servicios_publicos' => '',
        'reportes_administrativos_pendientes' => '',
        'cartas_aumento' => '',
        'hojas_cierre' => '',
      ]],
      ['label' => 'Actividades administrativas', 'hint' => 'Proceso de entrega', 'tabs' => [
        'revisiones_ocupacion' => '',
        'inventarios_entrega' => '',
        'actas_entrega' => '',
      ]],
      ['label' => 'Actividades administrativas', 'hint' => 'Proceso de recibo', 'tabs' => [
        'revisiones_desocupacion' => '',
        'actas_revision_desocupacion' => '',
        'actas_recibo' => '',
      ]],
      ['label' => 'Actividades administrativas', 'hint' => 'Créditos', 'tabs' => [
        'credito_propietario' => '',
      ]],
      ['label' => 'Actividades de cartera', 'tabs' => [
        'gestiones_cobro' => '',
        'auditoria_canon_aseguradoras' => '',
        'cartera_ocupaciones' => '',
        'cartera_desocupaciones' => '',
        'metricas_aumentos' => '',
        'cartera_informe_desocupaciones' => '',
      ]],
      ['label' => 'Actividades contractuales', 'tabs' => [
        'contratos_arrendamiento' => '',
        'contratos_por_terminar' => '',
        'solicitudes_terminacion' => '',
        'solicitudes_no_prorroga' => '',
        'funcionario_contratos' => '',
        'casos_juridicos' => '',
      ]],
      ['label' => 'Notificaciones', 'tabs' => ['notificaciones' => '']],
      ['label' => 'Herramientas', 'tabs' => [
        'herramienta_pse' => '',
        'herramienta_mora' => '',
        'herramienta_mercado' => '',
        'herramienta_aseo' => '',
        'herramienta_duplicar_inventario' => '',
        'herramienta_ingreso_neto' => '',
        'herramienta_simulador_credito' => '',
      ]],
      ['label' => 'Métricas', 'tabs' => [
        'metricas_casos' => '',
        'metricas_cotizaciones' => '',
        'metricas_preventivas' => '',
        'metricas_costo_entrega_recibo' => '',
        'metricas_costo_beneficio' => '',
        'metricas_servicios_publicos' => '',
        'metricas_ocupaciones' => '',
        'metricas_desocupaciones' => '',
        'metricas_ocupaciones_vs' => '',
        'metricas_crecimiento' => '',
        'metricas_api_docs' => 'Documentación de la API de métricas para Excel, Power BI u otras apps',
        'mis_presupuestos' => '',
        'encuestas_atencion' => 'Respuestas de clientes, propietarios, arrendatarios y terceros, y la calificación de cada funcionario',
        'presupuestos_funcionarios' => 'Permite consultar las metas de los funcionarios configurados en filtros',
        'reportes_gerenciales' => 'Enlace en el menú Métricas al tablero de Reportes gerenciales (lo que ve allá depende de su cargo)',
      ]],
    ];
    $tabGroups = [];
    $groupedTabKeys = [];
    foreach ($tabGroupDefs as $groupDef) {
      $items = [];
      foreach ($groupDef['tabs'] as $tabKey => $tabHint) {
        if (!isset($tabs[$tabKey])) continue;
        $items[$tabKey] = ['label' => $tabs[$tabKey], 'hint' => $tabHint];
        $groupedTabKeys[$tabKey] = true;
      }
      if ($items) $tabGroups[] = ['label' => $groupDef['label'], 'hint' => (string) ($groupDef['hint'] ?? ''), 'items' => $items];
    }
    $ungroupedTabs = array_diff_key($tabs, $groupedTabKeys);
    if ($ungroupedTabs) {
      $tabGroups[] = ['label' => 'Otras pestañas', 'hint' => '', 'items' => array_map(static fn(string $label): array => ['label' => $label, 'hint' => ''], $ungroupedTabs)];
    }
    $permSections = $this->dashboardPermissionSections($tabGroups, $tabs, $actionCatalog);
    $selectedEmployeeCargoIds = [];
    foreach ($employeeCargoIds as $cargoId) {
      $cargoId = trim((string) $cargoId);
      if ($cargoId !== '') {
        $selectedEmployeeCargoIds[$cargoId] = true;
      }
    }
    $allActionKeys = [];
    $cargoIds = array_values(array_filter(array_map(static fn(array $cargo): string => trim((string) ($cargo['id'] ?? '')), $cargos)));
    $selectedPermissionCargo = in_array(Auth::userCargo(), $cargoIds, true) ? Auth::userCargo() : ($cargoIds[0] ?? '');
    foreach ($actionCatalog as $group) {
      foreach (array_keys((array) ($group['items'] ?? [])) as $actionKey) {
        $allActionKeys[] = (string) $actionKey;
      }
    }
    ob_start();
?>
    <div class="scm-permissions-modal scm-config-modal--permissions scm-tw-modal fixed inset-0 z-50 p-3 bg-slate-900/70 backdrop-blur-md" id="scm-permissions-modal" aria-hidden="true">
      <div class="scm-permissions-dialog scm-tw-dialog bg-white rounded-2xl shadow-xl flex flex-col overflow-hidden border border-slate-200" role="dialog" aria-modal="true" aria-labelledby="scm-permissions-title">
        <button type="button" class="scm-permissions-close scm-tw-close" id="scm-close-permissions" aria-label="Cerrar">&times;</button>
        <div class="scm-permissions-head scm-tw-head bg-[#0f1e36] text-white px-6 py-5">
          <div>
            <span class="scm-config-head-icon material-symbols-outlined" aria-hidden="true">admin_panel_settings</span>
            <h3 id="scm-permissions-title" class="text-2xl font-bold text-white">Permisos y popups por cargo</h3>
            <span class="scm-config-head-badge inline-flex rounded-full text-[10px] font-bold uppercase">Control de accesos &amp; roles</span>
            <p>Elige un cargo y define qu&eacute; pesta&ntilde;as ve, qu&eacute; botones usa en cada una y qu&eacute; popups y avisos recibe. Los cambios se aplican al guardar.</p>
          </div>
        </div>
        <form class="scm-permissions-form scm-perm-form" id="scm-permissions-form" data-scm-perm-form>
          <div class="scm-perm-layout">
            <aside class="scm-perm-sidebar" aria-label="Cargos">
              <label class="scm-perm-cargo-select" for="scm-permissions-cargo">
                <span>Cargo a configurar</span>
                <select id="scm-permissions-cargo">
                  <?php foreach ($cargos as $cargo): $cargoId = trim((string) ($cargo['id'] ?? '')); if ($cargoId === '') continue; ?>
                    <option value="<?php echo esc_attr($cargoId); ?>" <?php selected($selectedPermissionCargo, $cargoId); ?>><?php echo esc_html((string) ($cargo['name'] ?? $cargo['label'] ?? ('Cargo ' . $cargoId))); ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label class="scm-perm-search">
                <span class="material-symbols-outlined" aria-hidden="true">search</span>
                <input type="search" data-scm-perm-cargo-search placeholder="Buscar cargo" aria-label="Buscar cargo" autocomplete="off">
              </label>
              <div class="scm-perm-cargo-list" role="list">
                <?php foreach ($cargos as $cargo): $cargoId = trim((string) ($cargo['id'] ?? '')); if ($cargoId === '') continue; $cargoName = trim((string) ($cargo['name'] ?? ($cargo['label'] ?? ''))); $cargoName = $cargoName !== '' ? $cargoName : ('Cargo ' . $cargoId); $cargoTotal = trim((string) ($cargo['total'] ?? '')); ?>
                  <button type="button" role="listitem" class="scm-perm-cargo<?php echo $cargoId === $selectedPermissionCargo ? ' is-active' : ''; ?>" data-scm-perm-cargo-pick="<?php echo esc_attr($cargoId); ?>" data-scm-perm-cargo-name="<?php echo esc_attr(mb_strtolower($cargoName, 'UTF-8')); ?>">
                    <strong><?php echo esc_html($cargoName); ?></strong>
                    <small><?php echo $cargoTotal !== '' ? esc_html($cargoTotal . ' funcionario' . ($cargoTotal === '1' ? '' : 's')) : 'ID ' . esc_html($cargoId); ?></small>
                    <em data-scm-perm-cargo-summary="<?php echo esc_attr($cargoId); ?>"></em>
                  </button>
                <?php endforeach; ?>
                <p class="scm-perm-empty" data-scm-perm-cargo-empty hidden>Ning&uacute;n cargo coincide.</p>
              </div>
              <p class="scm-perm-hint">Un cargo sin configurar sigue viendo todas las pesta&ntilde;as y acciones.</p>
            </aside>

            <div class="scm-perm-main">
              <?php foreach ($cargos as $cargo): $cargoId = trim((string) ($cargo['id'] ?? '')); if ($cargoId === '') continue; $cargoName = trim((string) ($cargo['name'] ?? ($cargo['label'] ?? ''))); $cargoName = $cargoName !== '' ? $cargoName : ('Cargo ' . $cargoId); $cargoTotal = trim((string) ($cargo['total'] ?? '')); $isSelectedCargo = isset($selectedEmployeeCargoIds[$cargoId]); ?>
                <header class="scm-perm-cargo-head" data-permission-cargo="<?php echo esc_attr($cargoId); ?>" <?php if ($cargoId !== $selectedPermissionCargo) echo 'hidden'; ?>>
                  <div>
                    <h4><?php echo esc_html($cargoName); ?></h4>
                    <p>ID cargo <strong><?php echo esc_html($cargoId); ?></strong><?php if ($cargoTotal !== ''): ?> · <?php echo esc_html($cargoTotal); ?> funcionario<?php echo $cargoTotal === '1' ? '' : 's'; ?><?php endif; ?></p>
                  </div>
                  <div class="scm-perm-switches">
                    <label class="scm-permissions-check scm-perm-switch scm-funcionario-cargo-check<?php echo $isSelectedCargo ? ' is-checked' : ''; ?>" title="Aparece en filtros de funcionario, traslados, calendario, responsables y notificaciones internas. No cambia permisos de acceso.">
                      <input type="checkbox" name="employee_cargo_ids[]" value="<?php echo esc_attr($cargoId); ?>" <?php checked($isSelectedCargo); ?>>
                      <span><b>Funcionario operativo</b><small>Visible en filtros, traslados y responsables</small></span>
                    </label>
                  </div>
                </header>
              <?php endforeach; ?>

              <div class="scm-perm-toolbar">
                <div class="scm-perm-panes" role="tablist" aria-label="Tipo de permiso">
                  <button type="button" role="tab" class="scm-perm-pane-btn is-active" aria-selected="true" data-scm-perm-pane="tabs">
                    <span class="material-symbols-outlined" aria-hidden="true">tab</span>Pesta&ntilde;as y acciones <em data-scm-perm-pane-count="tabs" title="Pesta&ntilde;as activas"></em><?php if (!empty($actionCatalog)): ?><em class="is-soft" data-scm-perm-pane-count="actions" title="Acciones activas"></em><?php endif; ?>
                  </button>
                  <button type="button" role="tab" class="scm-perm-pane-btn" aria-selected="false" data-scm-perm-pane="alerts">
                    <span class="material-symbols-outlined" aria-hidden="true">notifications_active</span>Popups y avisos <em data-scm-perm-pane-count="alerts"></em>
                  </button>
                </div>
                <label class="scm-perm-search scm-perm-filter">
                  <span class="material-symbols-outlined" aria-hidden="true">filter_list</span>
                  <input type="search" data-scm-perm-filter placeholder="Filtrar permisos" aria-label="Filtrar permisos" autocomplete="off">
                </label>
              </div>

              <?php // Pestañas y acciones juntas: cada acción va debajo de la pestaña de su tema (como las subpestañas del panel comercial). ?>
              <div class="scm-perm-pane" data-scm-perm-pane-body="tabs">
                <?php foreach ($cargos as $cargo): $cargoId = trim((string) ($cargo['id'] ?? '')); if ($cargoId === '') continue; $allowed = $permissions[$cargoId] ?? array_keys($tabs); $allowedActions = array_key_exists($cargoId, $actionPermissions) ? (array) $actionPermissions[$cargoId] : $allActionKeys; ?>
                  <section class="scm-permission-card scm-perm-tree-card" data-scm-perm-kind="tabs" data-permission-cargo="<?php echo esc_attr($cargoId); ?>" <?php if ($cargoId !== $selectedPermissionCargo) echo 'hidden'; ?>>
                    <div class="scm-permission-card-head">
                      <p>Marca las pesta&ntilde;as que ver&aacute; en el men&uacute;. Bajo cada una est&aacute;n sus botones: funcionan donde aparezca el bot&oacute;n (por ejemplo, en la ficha del caso) aunque la pesta&ntilde;a est&eacute; apagada.</p>
                      <button type="button" class="scm-permission-select-all" data-scm-perm-all="<?php echo esc_attr($cargoId); ?>">Marcar todo</button>
                    </div>
                    <div class="scm-permission-options">
                      <?php foreach ($permSections as $section): ?>
                        <div class="scm-permissions-option-group scm-perm-section" data-scm-perm-group>
                          <div class="scm-permissions-option-group-title">
                            <span class="scm-perm-section-name"><span class="material-symbols-outlined" aria-hidden="true"><?php echo esc_html($section['icon']); ?></span><?php echo esc_html($section['label']); ?> <em data-scm-perm-group-count></em></span>
                            <button type="button" class="scm-perm-group-toggle" data-scm-perm-group-all>Marcar grupo</button>
                          </div>
                          <?php foreach ($section['subgroups'] as $subgroup): ?>
                            <?php if ($subgroup['hint'] !== ''): ?><div class="scm-permissions-subgroup"><?php echo esc_html($subgroup['hint']); ?></div><?php endif; ?>
                            <div class="scm-perm-rows">
                              <?php foreach ($subgroup['rows'] as $row): ?>
                                <div class="scm-perm-row<?php echo $row['tab'] === '' ? ' is-pseudo' : ''; ?>" data-scm-perm-item>
                                  <?php if ($row['tab'] !== ''): $isChecked = in_array($row['tab'], $allowed, true); ?>
                                    <label class="scm-permissions-check scm-perm-tab-check<?php echo $isChecked ? ' is-checked' : ''; ?>" data-scm-perm-title<?php if ($row['hint'] !== ''): ?> title="<?php echo esc_attr($row['hint']); ?>"<?php endif; ?>>
                                      <input type="checkbox" name="permissions[<?php echo esc_attr($cargoId); ?>][]" value="<?php echo esc_attr($row['tab']); ?>" <?php checked($isChecked); ?>>
                                      <span><?php echo esc_html($row['label']); ?><?php if ($row['hint'] !== ''): ?><small class="scm-permissions-check-hint"><?php echo esc_html($row['hint']); ?></small><?php endif; ?></span>
                                    </label>
                                  <?php else: ?>
                                    <div class="scm-perm-row-title">
                                      <span class="material-symbols-outlined" aria-hidden="true"><?php echo esc_html($row['icon']); ?></span>
                                      <span data-scm-perm-title><?php echo esc_html($row['label']); ?><?php if ($row['hint'] !== ''): ?><small class="scm-permissions-check-hint"><?php echo esc_html($row['hint']); ?></small><?php endif; ?></span>
                                    </div>
                                  <?php endif; ?>
                                  <?php if ($row['actions'] !== []): ?>
                                    <details class="scm-perm-row-actions">
                                      <summary><span class="material-symbols-outlined" aria-hidden="true">smart_button</span>Acciones <em data-scm-perm-actions-count></em></summary>
                                      <div class="scm-perm-action-list">
                                        <?php foreach ($row['actions'] as $actionKey => $actionItem): $isChecked = in_array((string) $actionKey, $allowedActions, true); ?>
                                          <label class="scm-permissions-check scm-perm-action<?php echo $isChecked ? ' is-checked' : ''; ?>" data-scm-perm-subitem<?php if ($actionItem['full'] !== $actionItem['label']): ?> title="<?php echo esc_attr($actionItem['full']); ?>"<?php endif; ?>>
                                            <input type="checkbox" name="action_permissions[<?php echo esc_attr($cargoId); ?>][]" value="<?php echo esc_attr((string) $actionKey); ?>" <?php checked($isChecked); ?>>
                                            <span><?php echo esc_html($actionItem['label']); ?></span>
                                          </label>
                                        <?php endforeach; ?>
                                        <?php if (count($row['actions']) > 2): ?><button type="button" class="scm-perm-row-all" data-scm-perm-row-all>Marcar todas</button><?php endif; ?>
                                      </div>
                                    </details>
                                  <?php endif; ?>
                                </div>
                              <?php endforeach; ?>
                            </div>
                          <?php endforeach; ?>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  </section>
                <?php endforeach; ?>
              </div>
              <div class="scm-perm-pane" data-scm-perm-pane-body="alerts" hidden>
                <?php $popupAlertKeys = $this->dashboardPopupAlertKeys(); $alertTabsConfig = $this->dashboardAlertTabs(); $popupBehaviorMap = $this->dashboardPopupBehaviorMap(); $popupGeneral = $this->dashboardPopupGeneral(); ?>
                <section class="scm-popup-general" aria-labelledby="scm-popup-master-title">
                  <div class="scm-popup-general-head">
                    <span class="material-symbols-outlined" aria-hidden="true">notifications_paused</span>
                    <div><h4 id="scm-popup-master-title">Popups autom&aacute;ticos</h4><p>Apagado, no sale ning&uacute;n popup de pendientes a ning&uacute;n cargo, ni en Inicio ni en las pesta&ntilde;as. Lo marcado abajo se conserva para cuando lo enciendas. No cambia el Resumen del d&iacute;a de Inicio, la pesta&ntilde;a Vencimientos, Mis actividades ni el recordatorio diario por correo o WhatsApp.</p></div>
                  </div>
                  <label class="scm-popup-behavior-check"><input type="checkbox" data-scm-popup-general="popups_enabled" value="1" <?php checked($popupGeneral['popups_enabled']); ?>><span>Mostrar los popups autom&aacute;ticos<small>Marca y guarda para que vuelvan a salir. Cada persona los ve al recargar el panel.</small></span></label>
                </section>
                <section class="scm-popup-general" data-scm-popup-general-box aria-labelledby="scm-popup-general-title">
                  <div class="scm-popup-general-head">
                    <span class="material-symbols-outlined" aria-hidden="true">schedule</span>
                    <div><h4 id="scm-popup-general-title">Horarios para todos los cargos</h4><p>El horario laboral aplica a los cargos con &laquo;Solo en horario laboral&raquo;. El recordatorio diario nunca sale en festivo.</p></div>
                  </div>
                  <div class="scm-popup-general-grid">
                    <fieldset>
                      <legend>Horario laboral</legend>
                      <div class="scm-popup-time-row">
                        <label>Desde <input type="time" step="900" data-scm-popup-general="work_start" value="<?php echo esc_attr($popupGeneral['work_start']); ?>"></label>
                        <label>Hasta <input type="time" step="900" data-scm-popup-general="work_end" value="<?php echo esc_attr($popupGeneral['work_end']); ?>"></label>
                      </div>
                      <div class="scm-popup-days" role="group" aria-label="Días laborales">
                        <?php foreach (\SCM\Support\DashboardPopupSettings::WEEKDAYS as $dayNumber => $dayLabel): ?>
                          <label><input type="checkbox" data-scm-popup-general-day="work_days" value="<?php echo (int) $dayNumber; ?>" <?php checked(in_array($dayNumber, $popupGeneral['work_days'], true)); ?>><span><?php echo esc_html($dayLabel); ?></span></label>
                        <?php endforeach; ?>
                      </div>
                    </fieldset>
                    <fieldset>
                      <legend>Recordatorio diario por correo o WhatsApp</legend>
                      <div class="scm-popup-time-row">
                        <label>Hora de env&iacute;o
                          <select data-scm-popup-general="reminder_hour">
                            <?php for ($reminderHour = 5; $reminderHour <= 20; $reminderHour++): ?>
                              <option value="<?php echo $reminderHour; ?>" <?php selected((int) $popupGeneral['reminder_hour'], $reminderHour); ?>><?php echo esc_html(($reminderHour % 12 === 0 ? 12 : $reminderHour % 12) . ':00 ' . ($reminderHour < 12 ? 'a. m.' : 'p. m.')); ?></option>
                            <?php endfor; ?>
                          </select>
                        </label>
                      </div>
                      <div class="scm-popup-days" role="group" aria-label="Días del recordatorio">
                        <?php foreach (\SCM\Support\DashboardPopupSettings::WEEKDAYS as $dayNumber => $dayLabel): ?>
                          <label><input type="checkbox" data-scm-popup-general-day="reminder_days" value="<?php echo (int) $dayNumber; ?>" <?php checked(in_array($dayNumber, $popupGeneral['reminder_days'], true)); ?>><span><?php echo esc_html($dayLabel); ?></span></label>
                        <?php endforeach; ?>
                      </div>
                    </fieldset>
                    <fieldset>
                      <legend>Firmas pendientes a quien supervisa</legend>
                      <div class="scm-popup-time-row">
                        <label>D&iacute;as sin firma <input type="number" min="0" max="30" step="1" data-scm-popup-general="supervisor_days" value="<?php echo (int) $popupGeneral['supervisor_days']; ?>"></label>
                      </div>
                      <p class="scm-perm-group-note">Antes de esos d&iacute;as, el inventario o el acta solo le sale a quien lo hizo.</p>
                    </fieldset>
                  </div>
                </section>
                <?php foreach ($cargos as $cargo): $cargoId = trim((string) ($cargo['id'] ?? '')); if ($cargoId === '') continue; $allowedAlerts = $this->dashboardAlertPermissions()[$cargoId] ?? []; ?>
                  <section class="scm-permission-card scm-permission-action-card" data-scm-perm-kind="alerts" data-permission-cargo="<?php echo esc_attr($cargoId); ?>" <?php if ($cargoId !== $selectedPermissionCargo) echo 'hidden'; ?>>
                    <div class="scm-permission-card-head">
                      <p>Popups, vencimientos y recordatorio diario de este cargo, para que no se le olvide hacer algo. <span data-scm-perm-card-count></span></p>
                      <button type="button" class="scm-permission-select-all" data-scm-perm-all="<?php echo esc_attr($cargoId); ?>">Marcar todo</button>
                    </div>
                    <?php $cargoBehavior = \SCM\Support\DashboardPopupSettings::forCargo($popupBehaviorMap, $cargoId); ?>
                    <div class="scm-popup-behavior" data-scm-popup-behavior data-cargo="<?php echo esc_attr($cargoId); ?>">
                      <h5><span class="material-symbols-outlined" aria-hidden="true">tune</span>C&oacute;mo salen los popups de este cargo</h5>
                      <div class="scm-popup-behavior-grid">
                        <label><span>Papel del cargo</span>
                          <select data-scm-popup-field="role" title="Decide a qui&eacute;n le sale cada pendiente, en los popups y en el Resumen del d&iacute;a">
                            <?php foreach (\SCM\Support\DashboardPopupSettings::ROLES as $optionKey => $optionLabel): ?><option value="<?php echo esc_attr($optionKey); ?>" <?php selected($cargoBehavior['role'], $optionKey); ?>><?php echo esc_html($optionLabel); ?></option><?php endforeach; ?>
                          </select>
                        </label>
                        <label><span>Cada cu&aacute;nto salen</span>
                          <select data-scm-popup-field="frequency">
                            <?php foreach (\SCM\Support\DashboardPopupSettings::FREQUENCIES as $optionKey => $optionLabel): ?><option value="<?php echo esc_attr((string) $optionKey); ?>" <?php selected($cargoBehavior['frequency'], (string) $optionKey); ?>><?php echo esc_html($optionLabel); ?></option><?php endforeach; ?>
                          </select>
                        </label>
                        <label><span>Al cerrar</span>
                          <select data-scm-popup-field="close">
                            <?php foreach (\SCM\Support\DashboardPopupSettings::CLOSE_MODES as $optionKey => $optionLabel): ?><option value="<?php echo esc_attr($optionKey); ?>" <?php selected($cargoBehavior['close'], $optionKey); ?>><?php echo esc_html($optionLabel); ?></option><?php endforeach; ?>
                          </select>
                        </label>
                        <label><span>Recordatorio diario incluye</span>
                          <select data-scm-popup-field="reminder_scope">
                            <?php foreach (\SCM\Support\DashboardPopupSettings::SCOPES as $optionKey => $optionLabel): ?><option value="<?php echo esc_attr($optionKey); ?>" <?php selected($cargoBehavior['reminder_scope'], $optionKey); ?>><?php echo esc_html($optionLabel); ?></option><?php endforeach; ?>
                          </select>
                        </label>
                        <label class="scm-popup-behavior-check"><input type="checkbox" data-scm-popup-field="work_hours_only" value="1" <?php checked($cargoBehavior['work_hours_only']); ?>><span>Solo en horario laboral<small>Fuera del horario no sale ning&uacute;n popup autom&aacute;tico.</small></span></label>
                      </div>
                    </div>
                    <div class="scm-permission-options">
                      <?php foreach ($this->dashboardAlertCatalog() as $alertGroup): ?>
                        <div class="scm-permissions-option-group" data-scm-perm-group>
                          <div class="scm-permissions-option-group-title"><span><?php echo esc_html($alertGroup['label']); ?></span><button type="button" class="scm-perm-group-toggle" data-scm-perm-group-all>Marcar grupo</button></div>
                          <div class="scm-permissions-option-group-grid">
                            <?php foreach ($alertGroup['items'] as $alertKey => $alertItem): $isDueAlert = $alertKey === self::ALERT_ADMIN_DUE; $isChecked = $isDueAlert ? in_array($cargoId, $adminDuePopupCargoIds, true) : in_array($alertKey, $allowedAlerts, true); $picksTabs = in_array((string) $alertKey, $popupAlertKeys, true); $alertTabKeys = $alertTabsConfig[$cargoId][$alertKey] ?? []; ?>
                              <?php if ($picksTabs): ?><div class="scm-alert-option" data-scm-perm-item><?php endif; ?>
                              <label class="scm-permissions-check<?php echo $isChecked ? ' is-checked' : ''; ?>" title="<?php echo esc_attr($alertItem['hint']); ?>"<?php echo $picksTabs ? '' : ' data-scm-perm-item'; ?>>
                                <input type="checkbox" name="<?php echo $isDueAlert ? 'admin_due_popup_cargo_ids[]' : 'alert_permissions[' . esc_attr($cargoId) . '][]'; ?>" value="<?php echo esc_attr($isDueAlert ? $cargoId : $alertKey); ?>" <?php checked($isChecked); ?>>
                                <span><?php echo esc_html($alertItem['label']); ?><small class="scm-permissions-check-hint"><?php echo esc_html($alertItem['hint']); ?></small></span>
                              </label>
                              <?php if ($picksTabs): ?>
                                <button type="button" class="scm-alert-tabs-btn<?php echo $alertTabKeys !== [] ? ' is-set' : ''; ?>" data-scm-alert-tabs-open data-alert-label="<?php echo esc_attr($alertItem['label']); ?>" aria-haspopup="dialog"><?php echo esc_html(\SCM\Support\DashboardAlertTabs::summary(array_map(static fn(string $tab): string => (string) ($tabs[$tab] ?? $tab), $alertTabKeys))); ?></button>
                                <input type="hidden" data-scm-alert-tabs-value data-cargo="<?php echo esc_attr($cargoId); ?>" data-alert="<?php echo esc_attr((string) $alertKey); ?>" value="<?php echo esc_attr(implode(',', $alertTabKeys)); ?>">
                              </div><?php endif; ?>
                            <?php endforeach; ?>
                          </div>
                        </div>
                      <?php endforeach; ?>
                      <?php // Una fila por tipo con sus dos casillas: lo que atiende y lo que entra en el recordatorio diario. ?>
                      <?php $dueColumns = ['due_type_permissions' => ['Atiende', $this->adminDueTypesConfiguredFor(self::ADMIN_DUE_TYPE_SETTING, $cargoId, $this->adminDueAllTypes())], 'due_reminder_types' => ['Recordatorio', $this->adminDueTypesConfiguredFor(self::ADMIN_DUE_REMINDER_SETTING, $cargoId, $this->adminDueAllTypes())]]; ?>
                      <div class="scm-permissions-option-group" data-scm-perm-group>
                        <div class="scm-permissions-option-group-title"><span>Vencimientos por tipo</span><button type="button" class="scm-perm-group-toggle" data-scm-perm-group-all>Marcar grupo</button></div>
                        <p class="scm-perm-group-note"><b>Atiende</b>: calendario, filtros, contador y popup (tambi&eacute;n requiere ver la pesta&ntilde;a del tipo). <b>Recordatorio</b>: entra en el correo y el WhatsApp diario; solo aplica a lo que atiende.</p>
                        <div class="scm-due-matrix" role="table" aria-label="Vencimientos por tipo">
                          <div class="scm-due-matrix-head" role="row"><span role="columnheader">Tipo de vencimiento</span><span role="columnheader">Atiende</span><span role="columnheader">Recordatorio</span></div>
                          <?php foreach ($this->adminDueTypeLabelsByTheme() as $dueTheme => $dueThemeLabels): ?>
                            <div class="scm-permissions-subgroup" role="row"><span role="cell"><?php echo esc_html($dueTheme); ?></span></div>
                            <?php foreach ($dueThemeLabels as $dueType => $dueLabel): ?>
                              <div class="scm-due-matrix-row" role="row" data-scm-perm-item>
                                <span role="cell" data-scm-perm-title><?php echo esc_html($dueLabel); ?></span>
                                <?php foreach ($dueColumns as $dueField => [$dueColumnLabel, $dueSelected]): $isChecked = in_array($dueType, $dueSelected, true); ?>
                                  <label role="cell" class="scm-permissions-check scm-perm-mini<?php echo $isChecked ? ' is-checked' : ''; ?>" title="<?php echo esc_attr($dueColumnLabel . ': ' . $dueLabel); ?>">
                                    <input type="checkbox" name="<?php echo esc_attr($dueField . '[' . $cargoId . '][]'); ?>" value="<?php echo esc_attr($dueType); ?>" <?php checked($isChecked); ?>>
                                    <span class="scm-perm-mini-text"><?php echo esc_html($dueColumnLabel); ?></span>
                                  </label>
                                <?php endforeach; ?>
                              </div>
                            <?php endforeach; ?>
                          <?php endforeach; ?>
                        </div>
                      </div>
                    </div>
                  </section>
                <?php endforeach; ?>
              </div>
              <p class="scm-perm-empty" data-scm-perm-filter-empty hidden>Ning&uacute;n permiso coincide con el filtro.</p>
            </div>
          </div>
          <div class="scm-alert-tabs-picker" data-scm-alert-tabs-picker role="dialog" aria-modal="true" aria-labelledby="scm-alert-tabs-title" hidden>
            <div class="scm-alert-tabs-box">
              <h4 id="scm-alert-tabs-title">Mostrar tambi&eacute;n en estas pesta&ntilde;as</h4>
              <p class="scm-alert-tabs-name" data-scm-alert-tabs-name></p>
              <p class="scm-alert-tabs-help">Sale al entrar a la pesta&ntilde;a, con la misma frecuencia del cargo en cada una, adem&aacute;s de Inicio. Solo aplica si la alerta est&aacute; activa y el cargo tiene esa pesta&ntilde;a.</p>
              <div class="scm-alert-tabs-list">
                <?php foreach ($tabGroups as $tabGroup): ?>
                  <div class="scm-alert-tabs-group">
                    <strong><?php echo esc_html($tabGroup['label'] . ($tabGroup['hint'] !== '' ? ' · ' . $tabGroup['hint'] : '')); ?></strong>
                    <div class="scm-alert-tabs-grid">
                      <?php foreach ($tabGroup['items'] as $tabKey => $tabItem): ?>
                        <label><input type="checkbox" value="<?php echo esc_attr((string) $tabKey); ?>" data-scm-alert-tab><span><?php echo esc_html($tabItem['label']); ?></span></label>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
              <div class="scm-alert-tabs-actions">
                <button type="button" class="scm-alert-tabs-cancel" data-scm-alert-tabs-cancel>Cancelar</button>
                <button type="button" class="scm-btn-primary btn btn-primary" data-scm-alert-tabs-apply>Aplicar</button>
              </div>
            </div>
          </div>
          <div class="scm-permissions-actions">
            <p class="scm-permissions-msg" id="scm-permissions-msg" aria-live="polite"></p>
            <button type="submit" class="scm-btn-primary btn btn-primary">Guardar permisos</button>
          </div>
        </form>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /**
   * Permisos por cargo › Pestañas y acciones: las secciones del menú, cada pestaña con las acciones de su tema debajo.
   * Las acciones que no son de una pestaña van en filas propias (ficha del caso, registros que ve, gestor organizacional);
   * una acción nueva sin ubicar sale en «Otras acciones» hasta que se agregue a dashboardActionTabMap().
   * @param list<array{label:string,hint:string,items:array<string,array{label:string,hint:string}>}> $tabGroups
   * @param array<string,string> $tabs @param array<string,array{label:string,items:array<string,string>}> $actionCatalog
   * @return list<array{label:string,icon:string,subgroups:list<array{hint:string,rows:list<array<string,mixed>>}>}>
   */
  private function dashboardPermissionSections(array $tabGroups, array $tabs, array $actionCatalog): array
  {
    $pseudoRows = [
      '@caso' => ['section' => 'Gestión de casos', 'hint' => '', 'label' => 'Ficha del caso', 'desc' => 'Botones del caso en cualquier lista donde se abra', 'icon' => 'folder_open'],
      '@mantenimiento' => ['section' => 'Actividades administrativas', 'hint' => 'Mantenimiento', 'label' => 'Registros que ve', 'desc' => 'Cotizaciones, órdenes, actas y preventivas', 'icon' => 'visibility'],
      '@gestor' => ['section' => 'Gestor organizacional', 'hint' => '', 'label' => 'Áreas, cargos, políticas y funcionarios', 'desc' => 'Mi gestión la tienen todos; esto es lo adicional', 'icon' => 'badge'],
      '@otras' => ['section' => 'Otras acciones', 'hint' => '', 'label' => 'Sin pestaña propia', 'desc' => 'Acciones nuevas aún sin ubicar en el menú', 'icon' => 'more_horiz'],
    ];
    $sectionIcons = [
      'Inicio' => 'home', 'Gestión de casos' => 'folder_open', 'Actividades administrativas' => 'assignment',
      'Actividades de cartera' => 'account_balance_wallet', 'Actividades contractuales' => 'contract',
      'Notificaciones' => 'notifications', 'Herramientas' => 'construction', 'Métricas' => 'monitoring',
      'Gestor organizacional' => 'account_tree',
    ];
    // Dentro de su pestaña sobra el prefijo «Tema: …» de la etiqueta completa (queda en el title).
    $shortLabel = static function (string $label): string {
      $pos = mb_strpos($label, ': ');
      if ($pos === false || $pos > 40) return $label;
      $rest = mb_substr($label, $pos + 2);
      return mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1);
    };
    $map = $this->dashboardActionTabMap();
    $actionsByRow = [];
    foreach ($actionCatalog as $group) {
      foreach ((array) ($group['items'] ?? []) as $actionKey => $actionLabel) {
        $target = $map[(string) $actionKey] ?? '@otras';
        if ($target[0] === '@' ? !isset($pseudoRows[$target]) : !isset($tabs[$target])) $target = '@otras';
        $full = (string) $actionLabel;
        $actionsByRow[$target][(string) $actionKey] = ['label' => $target === '@otras' ? $full : $shortLabel($full), 'full' => $full];
      }
    }

    $sections = [];
    $addRow = static function (string $section, string $hint, array $row) use (&$sections, $sectionIcons): void {
      if (!isset($sections[$section])) $sections[$section] = ['label' => $section, 'icon' => $sectionIcons[$section] ?? 'more_horiz', 'subgroups' => []];
      if (!isset($sections[$section]['subgroups'][$hint])) $sections[$section]['subgroups'][$hint] = ['hint' => $hint, 'rows' => []];
      $sections[$section]['subgroups'][$hint]['rows'][] = $row;
    };
    foreach ($tabGroups as $tabGroup) {
      foreach ($tabGroup['items'] as $tabKey => $tabItem) {
        $addRow($tabGroup['label'], $tabGroup['hint'], ['tab' => (string) $tabKey, 'label' => $tabItem['label'], 'hint' => $tabItem['hint'], 'icon' => '', 'actions' => $actionsByRow[$tabKey] ?? []]);
      }
    }
    foreach ($pseudoRows as $rowKey => $pseudo) {
      if (empty($actionsByRow[$rowKey])) continue;
      $addRow($pseudo['section'], $pseudo['hint'], ['tab' => '', 'label' => $pseudo['label'], 'hint' => $pseudo['desc'], 'icon' => $pseudo['icon'], 'actions' => $actionsByRow[$rowKey]]);
    }
    return array_values(array_map(static function (array $section): array {
      $section['subgroups'] = array_values($section['subgroups']);
      return $section;
    }, $sections));
  }

  /** Pestaña (o fila propia, con @) bajo la que se muestra cada acción de dashboardActionPermissionCatalog(). @return array<string,string> */
  private function dashboardActionTabMap(): array
  {
    $map = [];
    $put = static function (string $target, array $keys) use (&$map): void {
      foreach ($keys as $key) $map[$key] = $target;
    };
    $put('@caso', ['case_followup', 'case_schedule', 'case_note', 'case_postpone', 'case_respond', 'contract_history_manage', 'case_transfer', 'case_activate', 'case_close', 'case_edit_magnitude', 'case_edit_data', 'case_edit_executor', 'case_completion_act', 'corrective_review_manage', 'case_contacts_edit', 'case_link_property', 'case_magnitude_calculate', 'case_export_excel']);
    $put('preventivas_pendientes', ['preventive_review_manage', 'preventive_review_send']);
    $put('revisiones_ocupacion', ['delivery_review_manage']);
    $put('inventarios_entrega', ['inventory_manage', 'inventory_delete']);
    $put('actas_satisfaccion', ['act_resend', 'act_cancel', 'act_archive', 'quote_acta_create']);
    $put('cotizaciones_mantenimiento', ['quote_manage', 'quote_create', 'quote_edit', 'quote_financing', 'quote_send', 'quote_fee_configure', 'quote_respond', 'quote_approve', 'quote_delete', 'quote_repair_followup', 'quote_reset_dev']);
    $put('ordenes_mantenimiento', ['quote_order_view', 'quote_order_create', 'quote_order_edit', 'quote_order_respond', 'quote_order_delete']);
    $put('@mantenimiento', ['maintenance_view_all']);
    $put('vencimientos', ['admin_case_create']);
    $put('reportes_administrativos_pendientes', ['admin_report_review', 'admin_report_pending_view', 'admin_report_own', 'admin_report_manage', 'admin_report_edit_values', 'admin_report_view_all', 'admin_report_payments', 'admin_report_accounts']);
    $put('servicios_publicos_pendientes', ['public_services_review_save']);
    $put('liquidador_servicios_publicos', ['public_services_liquidation_generate']);
    $put('cartas_aumento', ['rent_increase_letter_create']);
    $put('credito_propietario', ['owner_credit_decide', 'owner_credit_manage', 'owner_credit_configure', 'owner_credit_accounting']);
    $put('mi_calendario', ['calendar_categories_configure']);
    $put('herramienta_mercado', ['market_stats_admin']);
    $put('herramienta_aseo', ['cleaning_internal_view', 'cleaning_configure']);
    $put('gestiones_cobro', ['collection_import', 'collection_action']);
    $put('encuestas_atencion', ['survey_configure']);
    $put('auditoria_canon_aseguradoras', ['canon_audit_import', 'canon_audit_edit']);
    $put('notificaciones', ['notifications_send', 'notifications_import', 'notifications_queue_delete', 'notifications_community_edit']);
    $put('contratos_arrendamiento', ['contract_annexes_send', 'contract_desist', 'contract_vacate_notice', 'contract_create', 'contract_owner_change', 'contract_documents_manage']);
    $put('cartera_desocupaciones', ['contract_end_date_update']);
    $put('hojas_cierre', ['closing_sheet_create', 'closing_sheet_edit', 'closing_sheet_review', 'closing_sheet_respond', 'closing_sheet_desist', 'closing_sheet_policy_configure']);
    $put('casos_juridicos', ['legal_case_manage', 'legal_case_send', 'legal_case_config', 'legal_case_export']);
    $put('@gestor', ['org_manager_view', 'org_manager_manage', 'org_manager_delete', 'org_manager_transfer', 'org_manager_export']);
    return $map;
  }

  private function current_employee_id(): string
  {
    $userId = Auth::userId();
    if ($userId <= 0) {
      return '';
    }

    $table = $this->db->table('jet_cct_funcionarios');
    if (!$this->table_exists($table)) {
      return '';
    }

    $row = $this->db->getRow(
      "SELECT TRIM(COALESCE(`id_empleado`, '')) AS id_empleado FROM `{$table}` WHERE `_ID` = ? LIMIT 1",
      [$userId]
    );

    return is_array($row) ? trim((string) ($row['id_empleado'] ?? '')) : '';
  }

  /** @return array<string,string> */
  private function parse_cotizaciones_mantenimiento_params(array $input, string $prefix = 'scmqt_'): array
  {
    $clean = static function ($value): string {
      return trim(sanitize_text_field(wp_unslash((string) ($value ?? ''))));
    };
    $page = max(1, (int) $clean($input[$prefix . 'page'] ?? '1'));
    $perPage = max(10, min(60, (int) $clean($input[$prefix . 'per_page'] ?? '20')));

    $singleDate = $clean($input[$prefix . 'fecha'] ?? '');
    $dateFrom = $clean($input[$prefix . 'fecha_desde'] ?? '');
    $dateTo = $clean($input[$prefix . 'fecha_hasta'] ?? '');
    if ($singleDate !== '' && $dateFrom === '' && $dateTo === '') {
      $dateFrom = $singleDate;
      $dateTo = $singleDate;
    }
    $estado = $clean($input[$prefix . 'estado'] ?? '');
    if (in_array(strtolower(trim($estado)), ['sin_estado', 'sin estado'], true)) {
      $estado = '__sin_estado__';
    }

    return [
      'fPage' => (string) $page,
      'fPerPage' => (string) $perPage,
      'fCotizacion' => $clean($input[$prefix . 'cotizacion'] ?? ''),
      'fCotizacionExact' => $clean($input[$prefix . 'cotizacion_exact'] ?? ''),
      'fTicket' => $clean($input[$prefix . 'caso'] ?? $input[$prefix . 'ticket'] ?? $input[$prefix . 'id_ticket'] ?? ''),
      'fTicketExact' => $clean($input[$prefix . 'caso_exact'] ?? $input[$prefix . 'ticket_exact'] ?? $input[$prefix . 'id_ticket_exact'] ?? ''),
      'fFecha' => $singleDate,
      'fFechaDesde' => $dateFrom,
      'fFechaHasta' => $dateTo,
      'fDestinatario' => $clean($input[$prefix . 'destinatario'] ?? ''),
      'fFuncionario' => $clean($input[$prefix . 'funcionario'] ?? ''),
      'fInmueble' => $clean($input[$prefix . 'inmueble'] ?? ''),
      'fContrato' => $clean($input[$prefix . 'contrato'] ?? ''),
      'fEnviada' => $clean($input[$prefix . 'enviada'] ?? ''),
      'fEstado' => $estado,
      'fTipoMantenimiento' => $clean($input[$prefix . 'tipo_mantenimiento'] ?? ''),
      'fCategoria' => $clean($input[$prefix . 'categoria'] ?? ''),
    ];
  }

  /**
   * @param bool $fromCase Se abre desde un caso que el funcionario puede ver (canViewCaseQuotes): no aplica Mi portafolio.
   * @return array<string,mixed>
   */
  private function query_cotizaciones_mantenimiento(array $p, bool $fromCase = false): array
  {
    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    $ordersTable = $this->db->table('jet_cct_ordenes');
    if (!$this->table_exists($table)) {
      return ['rows' => [], 'stats' => ['total' => 0], 'pagination' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'total_pages' => 1]];
    }

    $where = ['1=1'];
    $args = [];
    // Sin permiso de ver todo, el funcionario solo ve las cotizaciones que realizó o coordina.
    $ownScope = $fromCase ? null : $this->maintenanceOwnRecordsCondition(['c.`id_empleado`', 'c.`cct_author_id`', 'c.`id_coordinador`']);
    if ($ownScope !== null) {
      $where[] = $ownScope[0];
      $args = array_merge($args, $ownScope[1]);
    }
    $like = function (string $column, string $value) use (&$where, &$args): void {
      if ($value === '') {
        return;
      }
      $where[] = "COALESCE(c.`{$column}`, '') LIKE ?";
      $args[] = '%' . $this->db->escapeLike($value) . '%';
    };

    if (($p['fCotizacionExact'] ?? '') !== '') {
      $where[] = 'c.`_ID` = ?';
      $args[] = (int) $p['fCotizacionExact'];
    } elseif (($p['fCotizacion'] ?? '') !== '') {
      $where[] = 'CAST(c.`_ID` AS CHAR) LIKE ?';
      $args[] = '%' . $this->db->escapeLike((string) $p['fCotizacion']) . '%';
    }
    if (($p['fTicketExact'] ?? '') !== '') {
      $where[] = "TRIM(COALESCE(c.`id_ticket`, '')) = ?";
      $args[] = trim((string) $p['fTicketExact']);
    } else {
      $like('id_ticket', (string) ($p['fTicket'] ?? ''));
    }
    $like('destinatario', (string) ($p['fDestinatario'] ?? ''));
    if (($p['fFuncionario'] ?? '') !== '') {
      $term = '%' . $this->db->escapeLike((string) $p['fFuncionario']) . '%';
      $where[] = "(COALESCE(c.`id_empleado`, '') LIKE ? OR COALESCE(c.`coordinador`, '') LIKE ? OR COALESCE(c.`creador`, '') LIKE ?)";
      $args[] = $term;
      $args[] = $term;
      $args[] = $term;
    }
    if (($p['fInmueble'] ?? '') !== '') {
      $term = '%' . $this->db->escapeLike((string) $p['fInmueble']) . '%';
      $where[] = "(COALESCE(c.`inmueble`, '') LIKE ? OR COALESCE(c.`id_inmueble`, '') LIKE ?)";
      $args[] = $term;
      $args[] = $term;
    }
    if (($p['fContrato'] ?? '') !== '') {
      $term = '%' . $this->db->escapeLike((string) $p['fContrato']) . '%';
      $where[] = "CAST(c.`contrato` AS CHAR) LIKE ?";
      $args[] = $term;
    }

    if (($p['fFechaDesde'] ?? '') !== '') {
      $ts = strtotime((string) $p['fFechaDesde'] . ' 00:00:00');
      if ($ts !== false) {
        $where[] = 'COALESCE(c.`fecha`, 0) >= ?';
        $args[] = (int) $ts;
      }
    }
    if (($p['fFechaHasta'] ?? '') !== '') {
      $ts = strtotime((string) $p['fFechaHasta'] . ' 23:59:59');
      if ($ts !== false) {
        $where[] = 'COALESCE(c.`fecha`, 0) <= ?';
        $args[] = (int) $ts;
      }
    }

    if (($p['fTipoMantenimiento'] ?? '') !== '') {
      $where[] = "LOWER(TRIM(COALESCE(c.`tipo_mantenimiento`, ''))) = ?";
      $args[] = strtolower(trim((string) $p['fTipoMantenimiento']));
    }
    if (($p['fCategoria'] ?? '') !== '') {
      $where[] = "LOWER(TRIM(COALESCE(c.`categoria_cotizacion`, ''))) = ?";
      $args[] = strtolower(trim((string) $p['fCategoria']));
    }

    $tabWhereSql = implode(' AND ', $where);
    $tabArgs = $args;

    if (($p['fEstado'] ?? '') !== '') {
      $stateFilter = strtolower(trim((string) $p['fEstado']));
      if (in_array($stateFilter, ['__sin_estado__', 'sin_estado', 'sin estado'], true)) {
        $where[] = "(TRIM(COALESCE(c.`estado`, '')) = '' OR LOWER(TRIM(COALESCE(c.`estado`, ''))) = 'sin estado')";
      } else {
        $where[] = "LOWER(TRIM(COALESCE(c.`estado`, ''))) = ?";
        $args[] = $stateFilter;
      }
    }
    if (($p['fEnviada'] ?? '') !== '') {
      $sent = strtolower(trim((string) $p['fEnviada']));
      if (in_array($sent, ['si', 'sí', '1', 'true', 'enviada', 'enviado'], true)) {
        $where[] = "LOWER(TRIM(COALESCE(c.`se_envio`, ''))) IN ('si', 'sí', '1', 'true', 'enviada', 'enviado')";
      } elseif (in_array($sent, ['no', '0', 'false', 'none', 'sin'], true)) {
        $where[] = "(TRIM(COALESCE(c.`se_envio`, '')) = '' OR LOWER(TRIM(COALESCE(c.`se_envio`, ''))) IN ('no', '0', 'false'))";
      }
    }

    $whereSql = implode(' AND ', $where);
    $total = (int) $this->db->getVar("SELECT COUNT(1) FROM `{$table}` c WHERE {$whereSql}", $args);
    $page = max(1, (int) ($p['fPage'] ?? 1));
    $perPage = max(10, min(60, (int) ($p['fPerPage'] ?? 20)));
    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
      $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $ordersSelect = $this->table_exists($ordersTable)
      ? "(SELECT COUNT(1) FROM `{$ordersTable}` o WHERE TRIM(COALESCE(o.`id_cotizacion`, '')) = CAST(c.`_ID` AS CHAR)) AS ordenes_total"
      : '0 AS ordenes_total';
    $rows = $this->db->getResults(
      "SELECT c.*, {$ordersSelect}
       FROM `{$table}` c
       WHERE {$whereSql}
       ORDER BY COALESCE(NULLIF(c.`fecha`, 0), UNIX_TIMESTAMP(c.`cct_created`)) DESC, c.`_ID` DESC
       LIMIT ? OFFSET ?",
      array_merge($args, [$perPage, $offset])
    );

    return [
      'rows' => $this->attach_cotizacion_orders(is_array($rows) ? $rows : []),
      'stats' => $this->aggregate_cotizaciones_mantenimiento($whereSql, $args),
      'tab_stats' => $this->aggregate_cotizaciones_mantenimiento($tabWhereSql, $tabArgs),
      'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages],
    ];
  }

  /** @param array<int,array<string,mixed>> $rows @return array<int,array<string,mixed>> */
  private function attach_cotizacion_orders(array $rows): array
  {
    $ordersTable = $this->db->table('jet_cct_ordenes');
    if (empty($rows) || !$this->table_exists($ordersTable)) {
      return $rows;
    }

    $ids = [];
    foreach ($rows as $row) {
      $id = trim((string) ($row['_ID'] ?? ''));
      if ($id !== '') {
        $ids[$id] = true;
      }
    }
    if (empty($ids)) {
      return $rows;
    }

    $idList = array_keys($ids);
    $ph = implode(',', array_fill(0, count($idList), '?'));
    $orderRows = $this->db->getResults(
      "SELECT `_ID`, `id_cotizacion`, `id_ticket`, `fecha`, `estado`, `proveedor`, `valor`, `actividad`,
              `categoria`, `concepto`, `direccion`, `creador`, `coordinador`, `autorizador`, `contrato`,
              `id_contrato`, `inmueble`, `id_inmueble`, `sucursal`, `tipo_identificacion_proveedor`,
              `identificacion_proveedor`, `correo_proveedor`, `celular_proveedor`, `direccion_proveedor`,
              `titular_proveedor`, `identificacion_cuenta_proveedor`, `tipo_cuenta_proveedor`,
              `cuenta_proveedor`, `banco_proveedor`, `correo_pago_proveedor`, `cct_created`, `cct_modified`
       FROM `{$ordersTable}`
       WHERE TRIM(COALESCE(`id_cotizacion`, '')) IN ({$ph})
       ORDER BY `_ID` DESC",
      $idList
    );
    $map = [];
    foreach ($orderRows as $order) {
      $idCot = trim((string) ($order['id_cotizacion'] ?? ''));
      if ($idCot !== '') {
        $map[$idCot][] = $order;
      }
    }
    foreach ($rows as &$row) {
      $id = trim((string) ($row['_ID'] ?? ''));
      $row['_scm_ordenes'] = $id !== '' && isset($map[$id]) ? $map[$id] : [];
    }
    unset($row);

    return $rows;
  }

  /** @return array<string,int|float> */
  private function aggregate_cotizaciones_mantenimiento(string $whereSql, array $args): array
  {
    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    $ordersTable = $this->db->table('jet_cct_ordenes');
    $row = $this->db->getRow(
      "SELECT
        COUNT(1) AS total,
        SUM(CASE WHEN TRIM(COALESCE(c.`se_envio`, '')) = '' OR LOWER(TRIM(COALESCE(c.`se_envio`, ''))) IN ('no', '0', 'false') THEN 1 ELSE 0 END) AS no_enviadas,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(c.`estado`, ''))) = 'aprobada' THEN 1 ELSE 0 END) AS aprobadas,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(c.`estado`, ''))) = 'desaprobada' THEN 1 ELSE 0 END) AS desaprobadas,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(c.`estado`, ''))) = 'esperando respuesta' THEN 1 ELSE 0 END) AS esperando_respuesta,
        SUM(CASE WHEN TRIM(COALESCE(c.`estado`, '')) = '' OR LOWER(TRIM(COALESCE(c.`estado`, ''))) = 'sin estado' THEN 1 ELSE 0 END) AS sin_estado,
        SUM(COALESCE(c.`total`, 0)) AS valor_total
       FROM `{$table}` c
       WHERE {$whereSql}",
      $args
    ) ?: [];

    $ordersTotal = 0;
    if ($this->table_exists($ordersTable)) {
      $ordersTotal = (int) $this->db->getVar(
        "SELECT COUNT(1)
         FROM `{$ordersTable}` o
         INNER JOIN `{$table}` c ON TRIM(COALESCE(o.`id_cotizacion`, '')) = CAST(c.`_ID` AS CHAR)
         WHERE {$whereSql}",
        $args
      );
    }

    return [
      'total' => (int) ($row['total'] ?? 0),
      'no_enviadas' => (int) ($row['no_enviadas'] ?? 0),
      'aprobadas' => (int) ($row['aprobadas'] ?? 0),
      'desaprobadas' => (int) ($row['desaprobadas'] ?? 0),
      'esperando_respuesta' => (int) ($row['esperando_respuesta'] ?? 0),
      'sin_estado' => (int) ($row['sin_estado'] ?? 0),
      'ordenes_total' => $ordersTotal,
      'valor_total' => (float) ($row['valor_total'] ?? 0),
    ];
  }

  /** @return array<string,mixed> */
  private function maintenance_quote_month_metrics(string $month): array
  {
    $month = trim($month);
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
      $month = date('Y-m');
    }
    $monthStart = strtotime($month . '-01 00:00:00');
    if ($monthStart === false) {
      $monthStart = strtotime(date('Y-m-01 00:00:00')) ?: time();
      $month = date('Y-m', $monthStart);
    }
    $monthEnd = strtotime(date('Y-m-t 23:59:59', $monthStart)) ?: $monthStart;
    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (!$this->table_exists($table)) {
      return $this->empty_maintenance_quote_month_metrics($month);
    }

    $schema = new \SCM\Support\SchemaInspector($this->db);
    $columns = $schema->getTableColumns($table);
    $hasColumn = static fn(string $column): bool => in_array($column, $columns, true);

    $statusColumns = array_values(array_filter(
      ['estado', 'estado_cotizacion_mantenimiento', 'estado_respuesta_cotizacion_mantenimiento', 'estado_respuesta', 'respuesta'],
      $hasColumn
    ));
    if ($statusColumns === []) {
      return $this->empty_maintenance_quote_month_metrics($month);
    }

    $dateColumns = array_values(array_filter(['fecha', 'cct_created'], $hasColumn));
    if ($dateColumns === []) {
      return $this->empty_maintenance_quote_month_metrics($month);
    }

    $where = ['(' . implode(' OR ', array_map(
      static fn(string $column): string => "LOWER(TRIM(COALESCE(c.`{$column}`, ''))) IN ('aprobada', 'aprobado', 'finalizado')",
      $statusColumns
    )) . ')'];
    $args = [];
    $dateParts = [];
    foreach ($dateColumns as $column) {
      $dateParts[] = "((CAST(NULLIF(TRIM(CAST(c.`{$column}` AS CHAR)), '') AS UNSIGNED) BETWEEN ? AND ?) OR (UNIX_TIMESTAMP(c.`{$column}`) BETWEEN ? AND ?))";
      array_push($args, $monthStart, $monthEnd, $monthStart, $monthEnd);
    }
    $where[] = '(' . implode(' OR ', $dateParts) . ')';

    $ticketsTable = $this->db->table('jet_cct_tickets');
    $joinTicket = '';
    $ticketSelect = "'' AS _scm_ticket_acta_satisfaccion, '' AS _scm_ticket_estado_acta";
    if ($this->table_exists($ticketsTable) && $hasColumn('id_ticket')) {
      $joinTicket = " LEFT JOIN `{$ticketsTable}` t ON TRIM(COALESCE(c.`id_ticket`, '')) = CAST(t.`_ID` AS CHAR)";
      if ($schema->columnExists($ticketsTable, 'id_ticket')) {
        $joinTicket = " LEFT JOIN `{$ticketsTable}` t ON (TRIM(COALESCE(c.`id_ticket`, '')) = CAST(t.`_ID` AS CHAR) OR TRIM(COALESCE(c.`id_ticket`, '')) = TRIM(COALESCE(t.`id_ticket`, '')))";
      }
      $ticketSelect = "t.`id_acta_satisfaccion` AS _scm_ticket_acta_satisfaccion, t.`estado_acta_satisfaccion` AS _scm_ticket_estado_acta";
    }

    $orderParts = [];
    foreach ($dateColumns as $column) {
      $orderParts[] = "COALESCE(NULLIF(CAST(c.`{$column}` AS UNSIGNED), 0), UNIX_TIMESTAMP(c.`{$column}`))";
    }
    $orderSql = $orderParts !== [] ? 'COALESCE(' . implode(', ', $orderParts) . ', c.`_ID`) DESC, c.`_ID` DESC' : 'c.`_ID` DESC';

    $rows = $this->db->getResults(
      "SELECT c.*, {$ticketSelect}
       FROM `{$table}` c
       {$joinTicket}
       WHERE " . implode(' AND ', $where) . "
       ORDER BY {$orderSql}
       LIMIT 500",
      $args
    );
    $rows = is_array($rows) ? $rows : [];
    $linkedTicketCards = $this->cotizacion_linked_ticket_cards_by_rows($rows);

    $approved = 0;
    $finished = 0;
    $adminApproved = 0.0;
    $adminFinished = 0.0;
    $items = [];
    $finishedItems = [];
    foreach ($rows as $row) {
      $approved++;
      $admin = $this->maintenance_quote_admin_amount($row);
      $adminApproved += $admin;
      $actaId = trim((string) ($row['id_acta_satisfaccion'] ?? ''));
      if ($actaId === '') {
        $ticketActState = strtolower(trim((string) ($row['_scm_ticket_estado_acta'] ?? '')));
        $ticketActId = trim((string) ($row['_scm_ticket_acta_satisfaccion'] ?? ''));
        if ($ticketActId !== '' && ($ticketActState === '' || in_array($ticketActState, ['si', 'sí', 'signed', 'firmada', 'firmado', 'finalizada', 'finalizado'], true))) {
          $actaId = $ticketActId;
        }
      }
      $isFinished = $actaId !== '';
      if ($isFinished) {
        $finished++;
        $adminFinished += $admin;
      }
      $ticketRef = trim((string) ($row['id_ticket'] ?? ''));
      $item = [
        'id' => trim((string) ($row['_ID'] ?? '')),
        'ticket' => $ticketRef,
        'contrato' => trim((string) ($row['contrato'] ?? $row['id_contrato'] ?? '')),
        'direccion' => trim((string) ($row['direccion'] ?? '')),
        'inmueble' => trim((string) ($row['inmueble'] ?? $row['id_inmueble'] ?? '')),
        'destinatario' => trim((string) ($row['destinatario'] ?? '')),
        'estado' => $this->maintenance_quote_first_value($row, $statusColumns),
        'fecha_cotizacion' => $this->maintenance_quote_date_label($row, $dateColumns),
        'fecha_aprobacion' => $this->maintenance_quote_date_label($row, $dateColumns),
        'administracion' => $admin,
        'acta_id' => $actaId,
        'trabajo_terminado' => $isFinished,
        'case_source_html' => $this->cotizacion_linked_ticket_card_for_row($row, $linkedTicketCards),
      ];
      $items[] = $item;
      if ($isFinished) {
        $finishedItems[] = $item;
      }
    }

    return [
      'month' => $month,
      'from' => date('Y-m-d', $monthStart),
      'to' => date('Y-m-d', $monthEnd),
      'aprobadas' => $approved,
      'administracion_aprobada' => $adminApproved,
      'terminadas' => $finished,
      'administracion_terminada' => $adminFinished,
      'items' => array_slice($items, 0, 100),
      'finished_items' => array_slice($finishedItems, 0, 100),
    ];
  }

  /** @return array<string,mixed> */
  private function empty_maintenance_quote_month_metrics(string $month): array
  {
    return [
      'month' => preg_match('/^\d{4}-\d{2}$/', $month) ? $month : date('Y-m'),
      'from' => '',
      'to' => '',
      'aprobadas' => 0,
      'administracion_aprobada' => 0,
      'terminadas' => 0,
      'administracion_terminada' => 0,
      'items' => [],
      'finished_items' => [],
    ];
  }

  /** @param array<string,mixed> $row */
  private function maintenance_quote_admin_amount(array $row): float
  {
    $admin = $this->cotizacion_money_value($row, ['total_admon', 'total_administracion', 'administracion']);
    if ($admin > 0) {
      return $admin;
    }
    $subtotal = $this->cotizacion_money_value($row, ['total_materiales'])
      + $this->cotizacion_money_value($row, ['total_mano_obra'])
      + $this->cotizacion_money_value($row, ['total_maquinarias'])
      + $this->cotizacion_money_value($row, ['total_otros_costos']);
    $percentage = $this->parse_cop_number($row['porcentaje_admon'] ?? null);
    if ($subtotal <= 0 || $percentage === null || $percentage <= 0) {
      return 0.0;
    }
    return round($subtotal * ($percentage / 100));
  }

  /** @param array<string,mixed> $row @param array<int,string> $columns */
  private function maintenance_quote_first_value(array $row, array $columns): string
  {
    foreach ($columns as $column) {
      $value = trim((string) ($row[$column] ?? ''));
      if ($value !== '') {
        return $value;
      }
    }
    return '';
  }

  /** @param array<string,mixed> $row @param array<int,string> $columns */
  private function maintenance_quote_date_label(array $row, array $columns): string
  {
    foreach ($columns as $column) {
      $value = $row[$column] ?? null;
      $ts = is_numeric($value) ? (int) $value : (strtotime((string) $value) ?: 0);
      if ($ts > 0) {
        return date('d/m/Y', $ts);
      }
    }
    return '';
  }

  /** Pestañas de "Mis casos" por categoría; cada una tiene sus propios Abiertos/Postergados/Cerrados. */
  private function my_tickets_categories(): array
  {
    // Mismo orden que las pestañas de casos abiertos.
    $categories = ['todos' => 'Todos', 'mantenimiento' => 'Mantenimiento'];
    $labels = ['preventiva' => 'Preventiva', 'entrega' => 'Entrega', 'recibo' => 'Recibo', 'contractual' => 'Contractual', 'servicios_publicos' => 'Servicios públicos', 'contable' => 'Contable', 'certificaciones' => 'Certificaciones'];
    $definitions = $this->get_generic_tab_definitions();
    foreach ($labels as $key => $label) {
      if (isset($definitions[$key])) $categories[$key] = $label;
    }
    foreach (array_keys($definitions) as $key) {
      $categories[$key] = $categories[$key] ?? ucfirst((string) $key);
    }
    $categories['otros'] = 'Otros';
    return $categories;
  }

  private function my_tickets_category($value): string
  {
    $category = is_string($value) ? strtolower(trim($value)) : '';
    return array_key_exists($category, $this->my_tickets_categories()) ? $category : 'mantenimiento';
  }

  /** Claves de las pestañas de "Mis casos" en las que el funcionario tiene al menos un caso, en orden. */
  private function my_tickets_available_categories(string $employeeId): array
  {
    if ($employeeId === '') {
      return [];
    }
    $counts = $this->my_tickets_category_counts(array_keys($this->my_tickets_categories()), $employeeId, 'Servicio al cliente');
    return array_keys(array_filter($counts, static fn(int $count): bool => $count > 0));
  }

  /** Si la categoría pedida no tiene casos, abre la primera que sí tenga. */
  private function resolve_my_tickets_category($value, array $available): string
  {
    $category = $this->my_tickets_category($value);
    if ($available === [] || in_array($category, $available, true)) {
      return $category;
    }
    return (string) (array_values(array_diff($available, ['todos']))[0] ?? $available[0]);
  }

  /** "Mis casos" muestra solo Total y "Magnitud del caso" en todas sus pestañas. */
  private function render_my_tickets_kpis(string $category, array $stats): string
  {
    $prefix = 'scm-mis_tickets-';
    return '<div class="scm-kpis-accordion scm-kpis-single" data-scm-kpis-accordion>'
      . '<div class="scm-kpis scm-kpis-stitch scm-kpis-main" style="--scm-kpi-cols: 5">' . $this->render_kpi_card($prefix . 'kpi-total', 'Total', 'inbox', 'navy', $stats['total'] ?? 0, 'total') . '</div>'
      . '<div class="scm-kpis-more" id="' . esc_attr($prefix . 'kpis-more') . '">' . $this->render_magnitude_kpis($prefix, $stats) . '</div>'
      . $this->render_kpis_toggle($prefix . 'kpis-more')
      . '</div>';
  }

  /** Filtros que "Mis casos" no muestra; se anulan para que un enlace viejo no filtre a escondidas. */
  private function strip_my_tickets_hidden_filters(array $params): array
  {
    if (($params['_scmMyCategory'] ?? '') !== 'todos') {
      $params['fTema'] = '';
    }
    foreach (['fAsunto', 'fEstadoActualizacion', 'fSinActualizar', 'fTuvoSeguimiento', 'fEjecutado'] as $key) {
      $params[$key] = '';
    }
    $params['fSort'] = 'created_desc';
    $params['_scmExecutorKpis'] = false;
    return $params;
  }

  private function render_my_tickets_panel(array $result, array $stats, array $params, array $filterOptions): string
  {
    $cards = (string) ($result['tbody'] ?? '');
    $pagination = (string) ($result['pagination_html'] ?? '');
    $bucket = $this->myTicketsStatusBucket($params['_scmStatusBucket'] ?? 'active');
    $category = $this->my_tickets_category($params['_scmMyCategory'] ?? 'mantenimiento');
    $categories = $this->my_tickets_categories();
    $labels = ['active'=>'Abiertos', 'postergados'=>'Postergados', 'cerrados'=>'Cerrados'];
    $params['_scmStatusBucket'] = $bucket;
    $params['_scmMyCategory'] = $category;
    // Solo se muestran las categorías con casos del funcionario; las demás quedan ocultas.
    $available = is_array($params['_scmMyAvailableCategories'] ?? null) ? $params['_scmMyAvailableCategories'] : array_keys($categories);
    $categoryTabs = '<div class="scm-status-subtabs scm-my-ticket-category-tabs" role="tablist" aria-label="Categoría de mis casos"><div class="flex items-center gap-1.5 flex-wrap">';
    foreach ($categories as $key => $label) {
      $selected = $key === $category;
      $hidden = !in_array($key, $available, true);
      $categoryTabs .= '<button type="button" class="scm-status-topic-tab' . ($selected ? ' active' : '') . '" role="tab" aria-selected="' . ($selected ? 'true' : 'false') . '" tabindex="' . ($selected ? '0' : '-1') . '" data-my-tickets-category="' . esc_attr($key) . '"' . ($hidden ? ' hidden' : '') . '>' . esc_html($label) . '</button>';
    }
    $categoryTabs .= '</div></div>'
      . '<p class="scm-my-ticket-category-note" data-my-tickets-category-note>'
      . ($available === [] ? 'Aún no tienes casos asignados en ninguna categoría.' : 'Solo aparecen las categorías en las que tienes casos asignados.')
      . '</p>';
    $tabs = '<div class="scm-my-ticket-state-tabs" role="tablist" aria-label="Estado de mis casos">';
    foreach ($labels as $key => $label) {
      $selected = $key === $bucket;
      $tabs .= '<button type="button" class="scm-my-ticket-state-tab' . ($selected ? ' active' : '') . '" id="scm-my-state-' . $key . '" role="tab" aria-controls="scm-my-tickets-results" aria-selected="' . ($selected ? 'true' : 'false') . '" tabindex="' . ($selected ? '0' : '-1') . '" data-my-tickets-status="' . $key . '">' . $label . '</button>';
    }
    $tabs .= '</div>';
    // La categoría ya define el tema: el filtro "Tema" solo se muestra en "Todos".
    $form = $this->render_generic_filter_form('mis_tickets', 'scm_my_', $params, true, array_filter([(string) ($params['fTema'] ?? '')]), $filterOptions, 'mis_tickets', 'Mis casos · ' . $categories[$category] . ' · ' . $labels[$bucket]);
    return '<span id="scm-mis_tickets-count" style="display:none;">' . esc_html((string) ($stats['total'] ?? 0)) . '</span>'
      . '<div class="scm-status-topic-head"><div><h3>Mis casos</h3><p>Casos asignados a tu funcionario, excepto los de Servicio al cliente.</p></div><span class="scm-status-count"><strong data-my-tickets-total>' . esc_html((string) ($stats['total'] ?? 0)) . '</strong> casos</span></div>'
      . $categoryTabs
      . $tabs
      . '<div id="scm-my-tickets-results" role="tabpanel" aria-labelledby="scm-my-state-' . $bucket . '">'
      . '<div data-scm-my-tickets-kpis>' . $this->render_my_tickets_kpis($category, $stats) . '</div>'
      . $form
      . '<div class="scm-cards-wrap"><div class="scm-ticket-cards" id="scm-cards-mis_tickets">' . $cards . '</div></div>'
      . '<div class="scm-pagination" id="scm-pagination-mis_tickets">' . $pagination . '</div></div>';
  }

  /** @param array<string,mixed> $config */
  private function render_calendario_actividades_panel(array $config, array $options = []): string
  {
    $apiUrl = self::calendarApiUrl();
    $allowedFuncionarios = is_array($config['calendar_allowed_funcionarios'] ?? null) ? $config['calendar_allowed_funcionarios'] : [];
    $allowedCargos = is_array($config['calendar_allowed_cargos'] ?? null) ? $config['calendar_allowed_cargos'] : FuncionarioOptions::panelCargoIds();
    $currentCalendarEmployeeId = trim((string) ($config['calendar_current_employee_id'] ?? ''));
    $allowedFuncionariosJson = json_encode($allowedFuncionarios, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    $mode = in_array((string) ($options['mode'] ?? 'team'), ['personal', 'team', 'due'], true) ? (string) $options['mode'] : 'team';
    $view = (string) ($options['view'] ?? 'month');
    $variant = trim((string) ($options['variant'] ?? ''));
    $panelClasses = 'scm-calendar-panel';
    if ($variant !== '') {
      $panelClasses .= ' scm-calendar-panel--' . preg_replace('/[^a-z0-9_-]+/i', '-', $variant);
    }
    if ($view === 'pending') {
      $panelClasses .= ' scm-calendar-panel--pending';
    }
    if ($mode === 'personal') {
      $panelClasses .= ' scm-calendar-panel--personal';
    }
    $title = trim((string) ($options['title'] ?? 'Calendario'));
    $titleId = trim((string) ($options['title_id'] ?? ''));
    $description = trim((string) ($options['description'] ?? 'Agenda citas, consulta disponibilidad y crea eventos solo para los cargos operativos permitidos.'));
    $showCreateActions = !array_key_exists('show_create_actions', $options) || (bool) $options['show_create_actions'];
    $showPendingAction = !array_key_exists('show_pending_action', $options) || (bool) $options['show_pending_action'];
    $showReportAction = !array_key_exists('show_report_action', $options) || (bool) $options['show_report_action'];
    $showKpis = !array_key_exists('show_kpis', $options) || (bool) $options['show_kpis'];
    $showEmployeeFilter = !array_key_exists('show_employee_filter', $options) || (bool) $options['show_employee_filter'];
    $allowedTypes = ['evento', 'recordatorio'];
    $presetTypes = is_array($options['preset_types'] ?? null) ? $options['preset_types'] : $allowedTypes;
    $presetTypes = array_values(array_intersect($allowedTypes, array_map(static fn($type) => trim((string) $type), $presetTypes)));
    if (!$presetTypes) {
      $presetTypes = $allowedTypes;
    }
    $presetStatuses = is_array($options['preset_statuses'] ?? null) ? $options['preset_statuses'] : ['pending'];
    $presetStatuses = array_values(array_intersect(['pending', 'completed'], array_map(static fn($status) => trim((string) $status), $presetStatuses)));
    if (!$presetStatuses) {
      $presetStatuses = ['pending'];
    }
    $typeChecked = static fn(string $type): string => in_array($type, $presetTypes, true) ? 'checked' : '';
    $statusChecked = static fn(string $status): string => in_array($status, $presetStatuses, true) ? 'checked' : '';
    $totalLabel = trim((string) ($options['total_label'] ?? ''));
    if ($totalLabel === '') {
      $totalLabel = $view === 'pending'
        ? 'vencimientos'
        : (count($presetTypes) === 1
          ? ($presetTypes[0] === 'tarea' ? 'tareas' : ($presetTypes[0] === 'recordatorio' ? 'recordatorios' : 'eventos programados'))
          : 'items programados');
    }
    $canConfigureDueCalendar = $this->canManageDashboardPermissions();
    $employeeLabel = $mode === 'personal' ? 'Funcionario' : 'Funcionario';
    $employeePlaceholder = $mode === 'personal' ? 'Mi calendario' : 'Selecciona funcionario';

    ob_start();
?>
    <div class="<?php echo esc_attr($panelClasses); ?>"
      data-scm-calendar-panel
      data-calendar-mode="<?php echo esc_attr($mode); ?>"
      data-calendar-view="<?php echo esc_attr($view); ?>"
      data-calendar-lock-current="<?php echo $mode === 'personal' ? '1' : '0'; ?>"
      data-calendar-api-url="<?php echo esc_attr($apiUrl); ?>"
      data-calendar-can-configure="<?php echo $canConfigureDueCalendar ? '1' : '0'; ?>"
      data-calendar-current-employee-id="<?php echo esc_attr($currentCalendarEmployeeId); ?>"
      data-calendar-allowed-cargos="<?php echo esc_attr(implode(',', array_map('strval', $allowedCargos))); ?>"
      data-calendar-employees-json="<?php echo esc_attr($allowedFuncionariosJson ?: '[]'); ?>">
      <div class="scm-status-topic-head scm-calendar-head">
        <div>
          <div class="scm-calendar-title-row">
            <h3<?php echo $titleId !== '' ? ' id="' . esc_attr($titleId) . '"' : ''; ?>><?php echo esc_html($title); ?></h3>
            <span class="scm-status-count"><strong data-scm-calendar-total>0</strong> <?php echo esc_html($totalLabel); ?></span>
          </div>
          <p><?php echo esc_html($description); ?></p>
        </div>
        <div class="scm-calendar-head-actions">
          <?php if ($showPendingAction): ?>
            <button type="button" class="scm-case-work-btn scm-calendar-pending-action" data-scm-calendar-open-pending><span class="material-symbols-outlined" aria-hidden="true">warning</span><span>Eventos pendientes</span><em data-scm-calendar-pending-action-count>0</em></button>
          <?php endif; ?>
          <?php if ($showCreateActions): ?>
            <?php if ($mode === 'personal'): ?>
              <button type="button" class="scm-case-work-btn scm-calendar-reminder-action" data-scm-calendar-open-create data-calendar-mode="single" data-calendar-kind="reminder"><span class="material-symbols-outlined" aria-hidden="true">notifications_active</span><span>Recordatorio</span></button>
            <?php endif; ?>
            <button type="button" class="scm-case-work-btn scm-calendar-multiple-action" data-scm-calendar-open-create data-calendar-mode="multiple"><span class="material-symbols-outlined" aria-hidden="true">inventory_2</span><span>Evento m&uacute;ltiple</span></button>
            <button type="button" class="scm-btn-primary btn btn-primary scm-calendar-create-action" data-scm-calendar-open-create data-calendar-mode="single"><span class="material-symbols-outlined" aria-hidden="true">add</span><span>Crear evento</span></button>
          <?php endif; ?>
          <?php if ($showReportAction): ?>
            <button type="button" class="scm-case-work-btn scm-calendar-report-btn" data-scm-calendar-open-report>Informe del d&iacute;a</button>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($showKpis): ?>
      <div class="scm-calendar-kpis">
        <div class="scm-kpi"><div class="scm-kpi-label"><?php echo $view === 'pending' ? 'Total vencimientos' : 'Pendientes'; ?></div><div class="scm-kpi-value" data-scm-calendar-pending>0</div></div>
        <div class="scm-kpi"><div class="scm-kpi-label"><?php echo $view === 'pending' ? 'En control' : 'Realizados'; ?></div><div class="scm-kpi-value" data-scm-calendar-done>0</div></div>
        <div class="scm-kpi"><div class="scm-kpi-label"><?php echo $view === 'pending' ? 'Vencen hoy' : 'Hoy'; ?></div><div class="scm-kpi-value" data-scm-calendar-today>0</div></div>
      </div>
      <?php endif; ?>

      <?php if ($view !== 'pending'): ?>
      <section class="scm-calendar-card scm-calendar-filter-card">
        <form class="scm-calendar-filter-form" data-scm-calendar-filters autocomplete="off">
          <div class="scm-grid">
            <?php if ($showEmployeeFilter): ?>
            <div class="scm-field"><label><?php echo esc_html($employeeLabel); ?></label><select class="select select-bordered select-sm scm-select" name="id_empleado" data-scm-calendar-filter-employees><option value=""><?php echo esc_html($employeePlaceholder); ?></option></select></div>
            <?php else: ?>
            <input type="hidden" name="id_empleado" value="<?php echo esc_attr($currentCalendarEmployeeId); ?>">
            <?php endif; ?>
            <div class="scm-field"><label>Categor&iacute;a del evento</label><select class="select select-bordered select-sm scm-select" name="id_categoria" data-scm-calendar-filter-categories><option value="">Todas las categor&iacute;as</option></select></div>
          </div>
          <div class="scm-calendar-layer-filters" data-scm-calendar-layer-filters aria-label="Filtros de calendario">
            <div class="scm-calendar-layer-group" aria-label="Capas visibles">
              <label class="scm-calendar-layer-chip scm-calendar-layer-chip--event">
                <input type="checkbox" name="item_type" value="evento" <?php echo $typeChecked('evento'); ?>>
                <span class="material-symbols-outlined" aria-hidden="true">event</span>
                <strong>Eventos</strong>
              </label>
              <label class="scm-calendar-layer-chip scm-calendar-layer-chip--reminder">
                <input type="checkbox" name="item_type" value="recordatorio" <?php echo $typeChecked('recordatorio'); ?>>
                <span class="material-symbols-outlined" aria-hidden="true">notifications_active</span>
                <strong>Recordatorios</strong>
              </label>
              <label class="scm-calendar-layer-chip scm-calendar-layer-chip--pending" title="Muestra lo que a&uacute;n no se ha marcado como realizado">
                <input type="checkbox" name="item_status" value="pending" <?php echo $statusChecked('pending'); ?>>
                <span class="material-symbols-outlined" aria-hidden="true">pending_actions</span>
                <strong>Pendientes</strong>
              </label>
              <label class="scm-calendar-layer-chip scm-calendar-layer-chip--done" title="Muestra lo que ya se marc&oacute; como realizado">
                <input type="checkbox" name="item_status" value="completed" <?php echo $statusChecked('completed'); ?>>
                <span class="material-symbols-outlined" aria-hidden="true">check_circle</span>
                <strong>Realizados</strong>
              </label>
            </div>
          </div>
          <div class="scm-actions">
            <button class="scm-calendar-filter-btn scm-calendar-filter-btn--primary" type="submit"><span class="material-symbols-outlined" aria-hidden="true">filter_alt</span><span>Filtrar</span></button>
            <button class="scm-calendar-filter-btn scm-calendar-filter-btn--ghost" type="button" data-scm-calendar-clear>Limpiar</button>
            <span class="scm-spinner" data-scm-calendar-spinner><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span></span>
          </div>
        </form>
      </section>
      <?php endif; ?>

      <?php if ($view === 'pending'): ?>
        <section class="scm-calendar-card scm-calendar-due-filter-card">
          <div class="scm-calendar-card-head">
            <div>
              <span class="scm-calendar-action-kicker">Filtro</span>
              <h4>Tipo de vencimiento</h4>
              <p>Filtra el calendario por el control que necesitas revisar.</p>
            </div>
          </div>
          <?php $dueAllowedTypes = $this->adminDueTypesForCalendarTab(); ?>
          <?php $dueSummaryTypes = $this->adminDueSummaryTypes($dueAllowedTypes, $this->adminDueCanSeeAllTypes()); ?>
          <form class="scm-calendar-due-type-filter" data-scm-calendar-due-type-filter autocomplete="off">
            <?php if (in_array('servicios_publicos_critico', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--no-prorroga-contrato"><input type="checkbox" name="due_type" value="servicios_publicos_critico" checked><span class="material-symbols-outlined" aria-hidden="true">warning</span><strong>Servicios críticos · 72 horas</strong></label><?php endif; ?>
            <?php if (in_array('servicios_publicos_pendientes', $dueSummaryTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--preventiva-sin-enviar"><input type="checkbox" name="due_type" value="servicios_publicos_pendientes" checked><span class="material-symbols-outlined" aria-hidden="true">bolt</span><strong>Servicios públicos pendientes</strong></label><?php endif; ?>
            <?php if (in_array('preventiva_pendiente', $dueSummaryTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--ticket-preventiva-sin-cita"><input type="checkbox" name="due_type" value="preventiva_pendiente" checked><span class="material-symbols-outlined" aria-hidden="true">home_repair_service</span><strong>Preventivas pendientes</strong></label><?php endif; ?>
            <?php if (in_array('preventiva_sin_enviar', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--preventiva-sin-enviar"><input type="checkbox" name="due_type" value="preventiva_sin_enviar" checked><span class="material-symbols-outlined" aria-hidden="true">task_alt</span><strong>Preventivas sin enviar</strong></label><?php endif; ?>
            <?php if (in_array('ticket_preventiva_sin_cita', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--ticket-preventiva-sin-cita"><input type="checkbox" name="due_type" value="ticket_preventiva_sin_cita" checked><span class="material-symbols-outlined" aria-hidden="true">event_busy</span><strong>Casos sin cita preventiva</strong></label><?php endif; ?>
            <?php if (in_array('preventiva_cita_sin_realizar', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--preventiva-cita-sin-realizar"><input type="checkbox" name="due_type" value="preventiva_cita_sin_realizar" checked><span class="material-symbols-outlined" aria-hidden="true">pending_actions</span><strong>Preventivas con cita sin realizar</strong></label><?php endif; ?>
            <?php if (in_array('cotizacion_sin_enviar', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--cotizacion-sin-enviar"><input type="checkbox" name="due_type" value="cotizacion_sin_enviar" checked><span class="material-symbols-outlined" aria-hidden="true">receipt_long</span><strong>Cotizaciones sin enviar</strong></label><?php endif; ?>
            <?php if (in_array('cotizacion_enviada_sin_respuesta', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--cotizacion-enviada-sin-respuesta"><input type="checkbox" name="due_type" value="cotizacion_enviada_sin_respuesta" checked><span class="material-symbols-outlined" aria-hidden="true">mark_email_unread</span><strong>Cotizaciones sin respuesta</strong></label><?php endif; ?>
            <?php if (in_array('terminacion_contrato_pendiente', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--terminacion-contrato"><input type="checkbox" name="due_type" value="terminacion_contrato_pendiente" checked><span class="material-symbols-outlined" aria-hidden="true">contract_edit</span><strong>Terminación de contrato</strong></label><?php endif; ?>
            <?php if (in_array('no_prorroga_contrato_pendiente', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--no-prorroga-contrato"><input type="checkbox" name="due_type" value="no_prorroga_contrato_pendiente" checked><span class="material-symbols-outlined" aria-hidden="true">event_busy</span><strong>No prórroga de contrato</strong></label><?php endif; ?>
            <?php if (in_array('orden_mantenimiento_sin_respuesta', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--cotizacion-sin-enviar"><input type="checkbox" name="due_type" value="orden_mantenimiento_sin_respuesta" checked><span class="material-symbols-outlined" aria-hidden="true">engineering</span><strong>Órdenes sin respuesta</strong></label><?php endif; ?>
            <?php if (in_array('contrato_anexos_sin_enviar', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--ticket-preventiva-sin-cita"><input type="checkbox" name="due_type" value="contrato_anexos_sin_enviar" checked><span class="material-symbols-outlined" aria-hidden="true">forward_to_inbox</span><strong>Contratos sin enviar</strong></label><?php endif; ?>
            <?php if (in_array('caso_juridico_fecha_limite', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--no-prorroga-contrato"><input type="checkbox" name="due_type" value="caso_juridico_fecha_limite" checked><span class="material-symbols-outlined" aria-hidden="true">gavel</span><span>Casos jur&iacute;dicos</span></label><?php endif; ?>
            <?php if (in_array('credito_solicitud_pendiente', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--preventiva-cita-sin-realizar"><input type="checkbox" name="due_type" value="credito_solicitud_pendiente" checked><span class="material-symbols-outlined" aria-hidden="true">request_quote</span><span>Solicitudes de cr&eacute;dito</span></label><?php endif; ?>
            <?php if (in_array('credito_contabilidad_pendiente', $dueAllowedTypes, true)): ?><label class="scm-calendar-due-chip scm-calendar-due-chip--ticket-preventiva-sin-cita"><input type="checkbox" name="due_type" value="credito_contabilidad_pendiente" checked><span class="material-symbols-outlined" aria-hidden="true">account_balance</span><span>Cr&eacute;ditos sin contabilidad</span></label><?php endif; ?>
          </form>
        </section>
      <?php endif; ?>
      <div class="scm-calendar-layout<?php echo $view === 'pending' ? ' scm-calendar-due-layout' : ''; ?>">
        <section class="scm-calendar-card scm-calendar-board-card">
          <div class="scm-calendar-card-head">
            <div>
              <span class="scm-calendar-action-kicker">Vista mensual</span>
              <h4 data-scm-calendar-title>Calendario</h4>
              <p><?php echo $view === 'pending' ? 'Haz clic en un d&iacute;a para revisar los casos con vencimiento agrupado.' : 'Haz clic en un d&iacute;a para ver sus eventos o crear uno nuevo.'; ?></p>
            </div>
            <div class="scm-calendar-month-actions">
              <button type="button" class="scm-case-work-btn" data-scm-calendar-prev aria-label="Mes anterior">&lsaquo;</button>
              <button type="button" class="scm-case-work-btn" data-scm-calendar-today-btn>Hoy</button>
              <button type="button" class="scm-case-work-btn" data-scm-calendar-next aria-label="Mes siguiente">&rsaquo;</button>
              <span class="scm-calendar-view-switch" aria-label="Vista de calendario"><button type="button" class="active" data-scm-calendar-view-mode="month" aria-pressed="true">Mes</button><button type="button" data-scm-calendar-view-mode="week" aria-pressed="false">Semana</button><button type="button" data-scm-calendar-view-mode="day" aria-pressed="false">D&iacute;a</button></span>
            </div>
          </div>
          <div class="scm-calendar-weekdays" aria-hidden="true"><span>Lun</span><span>Mar</span><span>Mi&eacute;</span><span>Jue</span><span>Vie</span><span>S&aacute;b</span><span>Dom</span></div>
          <div class="scm-calendar-month-grid" data-scm-calendar-grid aria-live="polite">
            <div class="scm-calendar-loading">Cargando calendario...</div>
          </div>
        </section>

        <aside class="scm-calendar-side-rail">
          <section class="scm-calendar-card scm-calendar-day-card">
            <div class="scm-calendar-card-head">
              <div>
                <span class="scm-calendar-action-kicker">Agenda del d&iacute;a</span>
                <h4 data-scm-calendar-day-title>Selecciona un d&iacute;a</h4>
                <p data-scm-calendar-day-subtitle><?php echo $view === 'pending' ? 'Los vencimientos se agrupan por tipo de control.' : 'Los eventos se muestran seg&uacute;n funcionario, estado y categor&iacute;a.'; ?></p>
              </div>
              <button type="button" class="scm-case-work-btn" data-scm-calendar-refresh>Actualizar</button>
            </div>
            <div class="scm-calendar-events" data-scm-calendar-events><div class="scm-empty scm-empty-cards">Selecciona un d&iacute;a del calendario.</div></div>
            <?php if ($view !== 'pending'): ?>
              <button type="button" class="scm-btn-primary btn btn-primary scm-calendar-day-create" data-scm-calendar-open-create data-calendar-mode="single">Crear evento para este d&iacute;a</button>
            <?php endif; ?>
          </section>
          <section class="scm-calendar-card scm-calendar-upcoming-card">
            <div class="scm-calendar-upcoming-head">
              <span>Pr&oacute;ximos en el mes</span>
              <button type="button" data-scm-calendar-upcoming-all>Ver todos</button>
            </div>
            <div class="scm-calendar-upcoming-list" data-scm-calendar-upcoming>
              <div class="scm-empty scm-empty-cards">Sin pr&oacute;ximos eventos.</div>
            </div>
          </section>
        </aside>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @return array<int,array<string,string>> */
  private function get_calendar_allowed_funcionarios(): array
  {
    $rows = FuncionarioOptions::panelFuncionarios($this->db, new \SCM\Support\SchemaInspector($this->db));
    $out = [];
    foreach ($rows as $row) {
      $employeeId = trim((string) ($row['employee_id'] ?? $row['id'] ?? ''));
      if ($employeeId === '') {
        continue;
      }
      $out[] = [
        'id_empleado' => $employeeId,
        'nombre' => trim((string) ($row['name'] ?? $employeeId)),
        'rol' => trim((string) ($row['cargo'] ?? '')),
        'id_cargo' => trim((string) ($row['id_cargo'] ?? '')),
      ];
    }
    return $out;
  }

  private function render_admin_notifications_panel(): string
  {
    $service = new AdministrativeNotificationsService($this->db);
    $types = $service->types();
    $stats = [];
    $emailTemplates = $service->emailTemplates();
    $whatsappTemplates = $service->whatsappTemplates();
    $senderProfile = $service->senderProfile();
    $emailCopyContacts = $service->manualEmailCopyContacts();
    $queueEmployees = \SCM\Support\FuncionarioOptions::activeFuncionarios($this->db, new \SCM\Support\SchemaInspector($this->db), 'primary');
    $firstType = (string) array_key_first($types);
    $firstEmailTemplate = is_array(reset($emailTemplates)) ? reset($emailTemplates) : [];
    $defaultEmailSubject = (string) ($firstEmailTemplate['subject'] ?? '');
    $emailBannerUrl = function_exists('system_image')
      ? system_image('banner_sitio_web', 'https://sucasainmobiliaria.com.co/wp-content/uploads/2026/06/banner-sitio-web.png')
      : 'https://sucasainmobiliaria.com.co/wp-content/uploads/2026/06/banner-sitio-web.png';
    $icon = static fn(string $name): string => '<span class="material-symbols-outlined scm-an-icon" aria-hidden="true">' . esc_html($name) . '</span>';
    $typeIcon = static fn(string $typeKey): string => match (true) {
      str_starts_with($typeKey, 'propietarios') => 'person',
      str_starts_with($typeKey, 'arrendatarios') => 'key',
      str_starts_with($typeKey, 'copropiedades') => 'apartment',
      str_starts_with($typeKey, 'proveedores') => 'handyman',
      str_starts_with($typeKey, 'funcionarios') => 'badge',
      default => 'contacts',
    };

    ob_start();
?>
    <div class="scm-admin-notifications scm-an"
      data-scm-admin-notifications
      data-admin-notif-sms-prefix="<?php echo esc_attr(\SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService::SMS_PREFIX); ?>"
      data-admin-notif-sender-name="<?php echo esc_attr((string) ($senderProfile['name'] ?? '')); ?>"
      data-admin-notif-sender-cargo="<?php echo esc_attr((string) ($senderProfile['cargo'] ?? '')); ?>"
      data-admin-notif-sender-phone="<?php echo esc_attr((string) ($senderProfile['phone'] ?? '')); ?>"
      data-admin-notif-sender-signature="<?php echo esc_attr((string) ($senderProfile['signature'] ?? '')); ?>"
      data-admin-notif-email-banner="<?php echo esc_attr((string) $emailBannerUrl); ?>">
      <header class="scm-an-hero">
        <div class="scm-an-hero-copy">
          <span class="scm-an-kicker">Comunicaciones</span>
          <h3>Notificaciones</h3>
          <p>Busca destinatarios y encola mensajes por Email, SMS o WhatsApp sin crear campa&ntilde;as.</p>
        </div>
        <div class="scm-an-hero-stat">
          <?php echo $icon('group'); ?>
          <span><strong data-admin-notif-total>0</strong><small>destinatarios en la pesta&ntilde;a activa</small></span>
        </div>
      </header>

      <div class="scm-admin-notif-tabs" role="tablist" aria-label="Vistas de notificaciones">
        <button type="button" class="active" role="tab" aria-selected="true" data-admin-notif-view-tab="recipients">
          <?php echo $icon('contacts'); ?>
          <span><strong>Destinatarios</strong><small>Buscar, seleccionar y enviar</small></span>
        </button>
        <button type="button" role="tab" aria-selected="false" data-admin-notif-view-tab="queue">
          <?php echo $icon('outgoing_mail'); ?>
          <span><strong>Cola de notificaciones</strong><small>Estado de cada env&iacute;o</small></span>
        </button>
      </div>

      <div class="scm-admin-notif-view-panel active" data-admin-notif-view-panel="recipients">
      <div class="scm-admin-notif-stats" aria-label="Resumen de destinatarios">
        <?php foreach ($types as $typeKey => $typeDef): $typeStats = $stats[$typeKey] ?? ['total' => 0, 'email' => 0, 'phone' => 0]; ?>
          <button type="button" class="scm-admin-notif-stat<?php echo $typeKey === $firstType ? ' active' : ''; ?><?php echo preg_match('/_no_activ/', (string) $typeKey) ? ' is-inactive' : ''; ?>" data-admin-notif-type-shortcut="<?php echo esc_attr((string) $typeKey); ?>">
            <?php echo $icon($typeIcon((string) $typeKey)); ?>
            <span class="scm-an-stat-copy">
              <span><?php echo esc_html((string) ($typeDef['label'] ?? $typeKey)); ?></span>
              <strong data-admin-notif-stat-total>-</strong>
              <small data-admin-notif-stat-contact>Clic para consultar</small>
            </span>
          </button>
        <?php endforeach; ?>
      </div>

      <section class="scm-admin-notif-card scm-admin-notif-import-card" data-admin-notif-import-wrap>
        <form data-admin-notif-import enctype="multipart/form-data">
          <div class="scm-admin-notif-import-copy">
            <span class="scm-an-tile-icon"><?php echo $icon('upload_file'); ?></span>
            <div>
              <span class="scm-an-kicker">Cruce por Excel SIMI</span>
              <h4>Importar y seleccionar destinatarios</h4>
              <p>Sube un .xls, .xlsx o .csv con columnas como <strong>contrato</strong>, <strong>inmueble_simi</strong>, <strong>NoInm</strong>, <strong>cedula</strong> y <strong>canon</strong>. El sistema cruza el archivo solo con la pesta&ntilde;a activa.</p>
              <p class="scm-admin-notif-import-scope" data-admin-notif-import-scope>Se cruzar&aacute; solo en la pesta&ntilde;a activa.</p>
              <p class="scm-admin-notif-import-examples">
                <a href="assets/examples/notificaciones-importacion-simi.xlsx" download><?php echo $icon('download'); ?>Ejemplo XLSX</a>
                <a href="assets/examples/notificaciones-importacion-simi.csv" download><?php echo $icon('download'); ?>Ejemplo CSV</a>
              </p>
            </div>
          </div>
          <div class="scm-admin-notif-import-controls">
            <label class="scm-an-file">
              <span>Archivo de cruce</span>
              <input type="file" name="file" accept=".xls,.xlsx,.csv,text/csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" data-admin-notif-import-file>
            </label>
            <div class="scm-an-file-actions">
              <button type="submit" class="scm-an-btn is-navy"><?php echo $icon('upload'); ?>Importar Excel</button>
              <button type="button" class="scm-an-btn" data-admin-notif-import-report hidden><?php echo $icon('download'); ?>Descargar cruce</button>
              <button type="button" class="scm-an-btn is-ghost" data-admin-notif-import-clear>Quitar importaci&oacute;n</button>
            </div>
          </div>
          <p class="scm-admin-notif-import-result" data-admin-notif-import-result aria-live="polite"></p>
        </form>
        <form class="scm-admin-notif-receipts-import is-hidden" data-admin-notif-payment-receipts-import enctype="multipart/form-data" hidden style="display:none;">
          <div class="scm-admin-notif-import-copy">
            <span class="scm-an-tile-icon"><?php echo $icon('picture_as_pdf'); ?></span>
            <div>
              <span class="scm-an-kicker">Comprobantes copropiedades</span>
              <h4>Importar soportes PDF por NIT</h4>
              <p>Sube los comprobantes de pago en PDF. El nombre debe iniciar o contener el NIT de la copropiedad; si incluye apartamento o torre, el sistema lo agrega al detalle del mensaje.</p>
            </div>
          </div>
          <button type="button" class="scm-an-filename-guide-btn" data-admin-notif-filename-guide-open aria-haspopup="dialog"><?php echo $icon('help'); ?>&iquest;C&oacute;mo nombrar el PDF?</button>
          <div class="scm-admin-notif-import-controls">
            <label class="scm-an-file">
              <span>Comprobantes PDF</span>
              <input type="file" name="receipts[]" accept="application/pdf,.pdf" multiple data-admin-notif-payment-receipts-file>
            </label>
            <div class="scm-an-file-actions">
              <button type="submit" class="scm-an-btn is-navy"><?php echo $icon('upload'); ?>Importar comprobantes</button>
            </div>
          </div>
        </form>
      </section>

      <section class="scm-admin-notif-card scm-admin-notif-filter-card">
        <form data-admin-notif-search autocomplete="off">
          <input type="hidden" id="scm-admin-notif-type" name="type" value="<?php echo esc_attr($firstType); ?>" data-admin-notif-type>
          <input type="hidden" id="scm-admin-notif-q" name="q" value="" data-admin-notif-query>
          <div class="scm-admin-notif-filter-grid">
            <div class="scm-field scm-admin-notif-search-field">
              <label for="scm-admin-notif-name">Nombre</label>
              <input id="scm-admin-notif-name" name="nombre" type="search" class="scm-input" placeholder="Nombre o raz&oacute;n social" data-admin-notif-name>
            </div>
            <div class="scm-field scm-admin-notif-search-field">
              <label for="scm-admin-notif-email">Correo</label>
              <input id="scm-admin-notif-email" name="correo" type="search" class="scm-input" placeholder="correo@ejemplo.com" data-admin-notif-email>
            </div>
            <div class="scm-field scm-admin-notif-search-field">
              <label for="scm-admin-notif-phone">Celular</label>
              <input id="scm-admin-notif-phone" name="celular" type="search" inputmode="tel" class="scm-input" placeholder="3001234567" data-admin-notif-phone>
            </div>
            <div class="scm-field scm-admin-notif-search-field">
              <label for="scm-admin-notif-document">Documento</label>
              <input id="scm-admin-notif-document" name="documento" type="search" class="scm-input" placeholder="C&eacute;dula, NIT o documento" data-admin-notif-document>
            </div>
            <div class="scm-field scm-admin-notif-contract-extra" data-admin-notif-contract-extra-wrap>
              <label for="scm-admin-notif-inmueble-simi">Inmueble SIMI</label>
              <input id="scm-admin-notif-inmueble-simi" name="inmueble_simi" type="text" class="scm-input" placeholder="Ej: 10628" data-admin-notif-inmueble-simi>
            </div>
            <div class="scm-field scm-admin-notif-contract-extra" data-admin-notif-contract-extra-wrap>
              <label for="scm-admin-notif-contract-number">Contrato</label>
              <input id="scm-admin-notif-contract-number" name="contract_number" type="text" class="scm-input" placeholder="N&uacute;mero de contrato" data-admin-notif-contract-number>
            </div>
            <div class="scm-admin-notif-filter-actions">
              <button type="submit" class="scm-an-btn is-navy"><?php echo $icon('search'); ?>Buscar</button>
              <button type="button" class="scm-an-btn" data-admin-notif-clear>Limpiar</button>
            </div>
          </div>
        </form>
      </section>

      <div class="scm-admin-notif-layout scm-admin-notif-layout--single">
        <section class="scm-admin-notif-card">
          <div class="scm-admin-notif-section-head">
            <div>
              <span class="scm-an-kicker">Lista de contactos</span>
              <h4 data-admin-notif-list-title>Propietarios</h4>
              <p>Selecciona registros visibles o todos los filtrados; la selecci&oacute;n se conserva al buscar o cambiar de p&aacute;gina.</p>
            </div>
            <div class="scm-admin-notif-section-actions">
              <span class="scm-an-selection-count" data-admin-notif-selection-count aria-live="polite">0 seleccionados</span>
              <button type="button" class="scm-an-btn" data-admin-notif-select-visible><?php echo $icon('select_check_box'); ?>Seleccionar visibles</button>
              <button type="button" class="scm-an-btn" data-admin-notif-select-filtered><?php echo $icon('select_all'); ?><span data-admin-notif-select-filtered-label>Seleccionar todos los filtrados</span></button>
              <button type="button" class="scm-an-btn is-navy" data-admin-notif-community-new hidden><?php echo $icon('add_business'); ?>Nueva copropiedad</button>
              <span class="scm-an-launch-group" role="group" aria-label="Enviar notificaci&oacute;n a los seleccionados">
                <button type="button" class="scm-admin-notif-channel-launch scm-admin-notif-channel-launch--email" data-admin-notif-open-channel="email"><?php echo $icon('mail'); ?>Email</button>
                <button type="button" class="scm-admin-notif-channel-launch scm-admin-notif-channel-launch--sms" data-admin-notif-open-channel="sms"><?php echo $icon('sms'); ?>SMS</button>
                <button type="button" class="scm-admin-notif-channel-launch scm-admin-notif-channel-launch--whatsapp" data-admin-notif-open-channel="whatsapp"><?php echo $icon('chat'); ?>WhatsApp</button>
              </span>
              <button type="button" class="scm-admin-notif-channel-launch scm-admin-notif-channel-launch--all" data-admin-notif-open-all-channels><?php echo $icon('send'); ?>Todos los canales</button>
            </div>
          </div>
          <div class="scm-admin-notif-recipients" data-admin-notif-recipients>
            <div class="scm-admin-notif-empty"><strong>Cargando destinatarios...</strong><span>Un momento mientras preparamos la lista.</span></div>
          </div>
          <div class="scm-admin-notif-pagination" data-admin-notif-pagination></div>
        </section>
      </div>
      </div>

      <section class="scm-admin-notif-card scm-admin-notif-queue-card scm-admin-notif-view-panel" data-admin-notif-view-panel="queue" data-admin-notif-queue-card hidden>
          <div class="scm-admin-notif-section-head">
            <div>
              <span class="scm-an-kicker">Trazabilidad</span>
              <h4>Cola de notificaciones</h4>
              <p>Muestra todo el historial por defecto; usa los filtros para revisar fecha, canal, pesta&ntilde;a, plantilla, funcionario o estado.</p>
            </div>
            <div class="scm-an-queue-head-actions">
              <span class="scm-an-segmented" role="group" aria-label="Ver la cola por">
                <button type="button" class="is-active" aria-pressed="true" data-admin-notif-queue-mode="messages"><?php echo $icon('list'); ?>Mensajes</button>
                <button type="button" aria-pressed="false" data-admin-notif-queue-mode="batches"><?php echo $icon('stacks'); ?>Lotes</button>
              </span>
              <button type="button" class="scm-an-btn" data-admin-notif-queue-export><?php echo $icon('download'); ?>Exportar Excel</button>
              <button type="button" class="scm-an-btn" data-admin-notif-queue-refresh><?php echo $icon('refresh'); ?>Actualizar cola</button>
            </div>
          </div>
          <form class="scm-admin-notif-queue-filters" data-admin-notif-queue-form autocomplete="off">
            <div class="scm-field">
              <label for="scm-admin-notif-queue-date-from">Desde</label>
              <input id="scm-admin-notif-queue-date-from" name="date_from" type="date" class="scm-input" data-admin-notif-queue-date-from>
            </div>
            <div class="scm-field">
              <label for="scm-admin-notif-queue-date-to">Hasta</label>
              <input id="scm-admin-notif-queue-date-to" name="date_to" type="date" class="scm-input" data-admin-notif-queue-date-to>
            </div>
            <div class="scm-field">
              <label for="scm-admin-notif-queue-status">Estado</label>
              <select id="scm-admin-notif-queue-status" name="status" class="scm-select" data-admin-notif-queue-status>
                <option value="">Todos</option>
                <option value="pending">Pendiente</option>
                <option value="processing">Procesando</option>
                <option value="sent">Enviada</option>
                <option value="failed">Fallida</option>
                <option value="cancelled">Cancelada</option>
              </select>
            </div>
            <div class="scm-field">
              <label for="scm-admin-notif-queue-channel">Canal</label>
              <select id="scm-admin-notif-queue-channel" name="channel" class="scm-select" data-admin-notif-queue-channel>
                <option value="">Todos</option>
                <option value="email">Email</option>
                <option value="whatsapp">WhatsApp</option>
                <option value="sms">SMS</option>
              </select>
            </div>
            <div class="scm-field">
              <label for="scm-admin-notif-queue-type">Pesta&ntilde;a</label>
              <select id="scm-admin-notif-queue-type" name="type" class="scm-select" data-admin-notif-queue-type>
                <option value="">Todas</option>
                <?php foreach ($types as $typeKey => $typeDef): ?>
                  <option value="<?php echo esc_attr((string) $typeKey); ?>"><?php echo esc_html((string) ($typeDef['label'] ?? $typeKey)); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="scm-field">
              <label for="scm-admin-notif-queue-template">Plantilla</label>
              <input id="scm-admin-notif-queue-template" name="template" type="search" class="scm-input" placeholder="Nombre t&eacute;cnico" data-admin-notif-queue-template>
            </div>
            <div class="scm-field">
              <label for="scm-admin-notif-queue-employee">Funcionario</label>
              <select id="scm-admin-notif-queue-employee" name="employee" class="scm-select" data-admin-notif-queue-employee>
                <option value="">Todos</option>
                <option value="system">Autom&aacute;ticos / sin funcionario</option>
                <?php foreach ($queueEmployees as $queueEmployee): ?>
                  <option value="<?php echo esc_attr((string) $queueEmployee['id']); ?>"><?php echo esc_html((string) $queueEmployee['name']); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="scm-field scm-admin-notif-queue-search">
              <label for="scm-admin-notif-queue-q">Buscar</label>
              <input id="scm-admin-notif-queue-q" name="q" type="search" class="scm-input" placeholder="Nombre, destino, asunto, error o lote" data-admin-notif-queue-q>
            </div>
            <div class="scm-admin-notif-queue-actions">
              <button type="submit" class="scm-an-btn is-navy"><?php echo $icon('search'); ?>Consultar cola</button>
              <button type="button" class="scm-an-btn" data-admin-notif-queue-clear>Limpiar</button>
            </div>
          </form>
          <div class="scm-admin-notif-queue-summary" data-admin-notif-queue-summary></div>
          <div class="scm-admin-notif-queue-results" data-admin-notif-queue-results>
            <div class="scm-admin-notif-empty"><strong>Cola sin consultar</strong><span>Presiona consultar o actualizar para revisar los env&iacute;os.</span></div>
          </div>
          <div class="scm-admin-notif-pagination" data-admin-notif-queue-pagination></div>
      </section>

      <div class="scm-admin-notif-modal scm-an-filename-guide-modal" data-admin-notif-filename-guide hidden role="dialog" aria-modal="true" aria-labelledby="scm-admin-notif-filename-guide-title">
        <div class="scm-admin-notif-modal-backdrop" data-admin-notif-filename-guide-close aria-hidden="true"></div>
        <section class="scm-admin-notif-modal-panel">
          <div class="scm-admin-notif-modal-head">
            <span class="scm-an-modal-icon"><?php echo $icon('help'); ?></span>
            <div class="scm-admin-notif-modal-titleblock">
              <span class="scm-an-kicker">Soportes de pago</span>
              <h4 id="scm-admin-notif-filename-guide-title">&iquest;C&oacute;mo nombrar el PDF?</h4>
              <p>As&iacute; el sistema reconoce la copropiedad, el periodo y el inmueble de cada comprobante.</p>
            </div>
            <button type="button" class="scm-modal-close" data-admin-notif-filename-guide-close aria-label="Cerrar gu&iacute;a"><?php echo $icon('close'); ?></button>
          </div>
                <div class="scm-an-filename-guide-body scm-an-filename-guide" data-admin-notif-filename-guide-body>
                  <p class="scm-an-filename-format"><code>NIT</code> <code>MES</code> <code>A&Ntilde;O</code> <code>APTO n&uacute;mero</code> <code>TORRE n&uacute;mero</code> <span>.pdf</span></p>
                  <ul>
                    <li><strong>NIT al inicio:</strong> con o sin puntos y d&iacute;gito de verificaci&oacute;n. No pongas otros n&uacute;meros antes (celulares, cuentas o valores), porque se mezclan con el NIT.</li>
                    <li><strong>Mes en letras y despu&eacute;s el a&ntilde;o:</strong> el a&ntilde;o pegado al NIT (<code>900135868 2026 OCTUBRE</code>) se lee como parte del NIT.</li>
                    <li><strong>Apartamento y torre (opcional):</strong> escribe <code>APTO 302</code> y <code>TORRE 10</code> completos; as&iacute; se identifican los contratos. Abreviaturas como <code>T10</code> solo se muestran como texto.</li>
                    <li><strong>Varios apartamentos:</strong> sep&aacute;ralos con coma (<code>APTO 1702, APTO 1701 T7</code>). No uses <code>;</code> <code>&amp;</code> <code>$</code> ni comillas: el servidor bloquea esos archivos por seguridad (el sistema cambia <code>;</code> por coma autom&aacute;ticamente).</li>
                <li>Un PDF por soporte. Si subes varios PDF del mismo NIT, se env&iacute;an juntos en un solo mensaje.</li>
                  </ul>
                  <p class="scm-an-filename-examples-title">Ejemplos correctos</p>
                  <ul class="scm-an-filename-examples">
                    <li><code>901133921 SEPTIEMBRE 2026 APTO 302 TORRE 10.pdf</code></li>
                    <li><code>900.135.868-4 OCTUBRE 2026 APTO 102.pdf</code></li>
                    <li><code>901692013 OCTUBRE 2026.pdf</code> <span>(sin inmueble)</span></li>
                  </ul>
                  <p class="scm-an-filename-note">Antes de confirmar podr&aacute;s revisar y corregir NIT, periodo, inmuebles y copropiedad de cada PDF.</p>
                </div>
          <div class="scm-an-community-foot">
            <button type="button" class="scm-an-btn is-navy" data-admin-notif-filename-guide-close>Entendido</button>
          </div>
        </section>
      </div>

      <div class="scm-admin-notif-modal scm-an-queue-message-modal" data-admin-notif-queue-message-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-admin-notif-queue-message-title">
        <div class="scm-admin-notif-modal-backdrop" data-admin-notif-queue-message-close aria-hidden="true"></div>
        <section class="scm-admin-notif-modal-panel">
          <div class="scm-admin-notif-modal-head">
            <span class="scm-an-modal-icon"><?php echo $icon('mail'); ?></span>
            <div class="scm-admin-notif-modal-titleblock">
              <span class="scm-an-kicker">Cola de notificaciones</span>
              <h4 id="scm-admin-notif-queue-message-title" data-admin-notif-queue-message-title>Mensaje</h4>
              <p data-admin-notif-queue-message-subtitle>Vista del mensaje tal como lo recibe el destinatario.</p>
            </div>
            <button type="button" class="scm-modal-close" data-admin-notif-queue-message-close aria-label="Cerrar mensaje"><?php echo $icon('close'); ?></button>
          </div>
          <div class="scm-an-queue-message-body" data-admin-notif-queue-message-body aria-live="polite"></div>
        </section>
      </div>

      <div class="scm-admin-notif-modal scm-an-receipts-review-modal" data-admin-notif-receipts-review hidden role="dialog" aria-modal="true" aria-labelledby="scm-admin-notif-receipts-review-title">
        <div class="scm-admin-notif-modal-backdrop" aria-hidden="true"></div>
        <section class="scm-admin-notif-modal-panel">
          <div class="scm-admin-notif-modal-head">
            <span class="scm-an-modal-icon"><?php echo $icon('fact_check'); ?></span>
            <div class="scm-admin-notif-modal-titleblock">
              <span class="scm-an-kicker">Comprobantes copropiedades</span>
              <h4 id="scm-admin-notif-receipts-review-title">Revisar soportes antes de confirmar</h4>
              <p data-admin-notif-receipts-review-summary>Corrige NIT, periodo o inmuebles y elige la copropiedad de cada PDF.</p>
            </div>
            <button type="button" class="scm-modal-close" data-admin-notif-receipts-review-close aria-label="Cerrar"><?php echo $icon('close'); ?></button>
          </div>
          <div class="scm-an-receipts-review-body">
            <div class="scm-an-receipts-review-wrap">
              <table class="scm-an-receipts-review-table">
                <thead><tr><th>Incluir</th><th>Archivo</th><th>NIT</th><th>Periodo</th><th>Inmueble(s)</th><th>Copropiedad</th><th>Estado</th></tr></thead>
                <tbody data-admin-notif-receipts-review-rows></tbody>
              </table>
            </div>
            <div class="scm-an-receipts-pdf" data-admin-notif-receipts-pdf hidden>
              <div class="scm-an-receipts-pdf-head"><strong data-admin-notif-receipts-pdf-title>PDF</strong><button type="button" class="scm-an-btn" data-admin-notif-receipts-pdf-close>Cerrar vista</button></div>
              <iframe title="Vista previa del comprobante" src="about:blank"></iframe>
            </div>
          </div>
          <div class="scm-an-community-foot">
            <span class="scm-an-receipts-review-count" data-admin-notif-receipts-review-count></span>
            <button type="button" class="scm-an-btn" data-admin-notif-receipts-review-close>Cancelar</button>
            <button type="button" class="scm-an-btn is-navy" data-admin-notif-receipts-review-confirm><?php echo $icon('check'); ?>Confirmar soportes</button>
          </div>
        </section>
      </div>

      <div class="scm-admin-notif-modal scm-an-community-modal" data-admin-notif-community-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-admin-notif-community-title">
        <div class="scm-admin-notif-modal-backdrop" aria-hidden="true"></div>
        <section class="scm-admin-notif-modal-panel">
          <div class="scm-admin-notif-modal-head">
            <span class="scm-an-modal-icon"><?php echo $icon('apartment'); ?></span>
            <div class="scm-admin-notif-modal-titleblock">
              <span class="scm-an-kicker">Copropiedades</span>
              <h4 id="scm-admin-notif-community-title" data-admin-notif-community-title>Nueva copropiedad</h4>
              <p data-admin-notif-community-subtitle>Completa los datos de la copropiedad.</p>
            </div>
            <button type="button" class="scm-modal-close" data-admin-notif-community-close aria-label="Cerrar"><?php echo $icon('close'); ?></button>
          </div>
          <form class="scm-an-community-form" data-admin-notif-community-form autocomplete="off" novalidate>
            <input type="hidden" name="id" value="" data-admin-notif-community-id>
            <div class="scm-an-community-linked" data-admin-notif-community-linked hidden></div>
            <fieldset class="scm-an-community-group">
              <legend>Datos de la copropiedad</legend>
              <div class="scm-field is-wide"><label for="scm-an-community-copropiedad">Copropiedad *</label><input id="scm-an-community-copropiedad" name="copropiedad" type="text" class="scm-input" maxlength="255" required></div>
              <div class="scm-field"><label for="scm-an-community-nit">NIT *</label><input id="scm-an-community-nit" name="nit" type="text" class="scm-input" inputmode="numeric" pattern="\d{5,15}" maxlength="15" placeholder="Solo números, sin dígito de verificación" required data-admin-notif-community-nit><small class="scm-an-field-hint">Ej.: 900901454 (sin puntos ni -DV)</small></div>
              <div class="scm-field"><label for="scm-an-community-barrio">Barrio *</label><select id="scm-an-community-barrio" name="barrio" class="scm-select" required data-admin-notif-community-select="barrios"></select></div>
              <div class="scm-an-community-new" data-admin-notif-community-new-panel="barrios" hidden>
                <strong>Agregar barrio nuevo</strong>
                <div class="scm-an-community-new-grid">
                  <div class="scm-field is-wide"><label>Nombre del barrio *</label><input type="text" class="scm-input" maxlength="160" data-catalog-field="barrio"></div>
                  <div class="scm-field"><label>Ciudad</label><input type="text" class="scm-input" maxlength="80" value="Cartagena" data-catalog-field="ciudad"></div>
                  <div class="scm-field"><label>Departamento</label><input type="text" class="scm-input" maxlength="80" value="Bol&iacute;var" data-catalog-field="departamento"></div>
                  <div class="scm-field"><label>Latitud *</label><input type="text" class="scm-input" inputmode="decimal" placeholder="10.3910" data-catalog-field="latitud"></div>
                  <div class="scm-field"><label>Longitud *</label><input type="text" class="scm-input" inputmode="decimal" placeholder="-75.4794" data-catalog-field="longitud"></div>
                  <div class="scm-field"><label>C&oacute;digo postal *</label><input type="text" class="scm-input" inputmode="numeric" maxlength="6" placeholder="130001" data-catalog-field="codigo_postal"></div>
                  <input type="hidden" value="Colombia" data-catalog-field="pais">
                </div>
                <div class="scm-an-community-new-actions">
                  <button type="button" class="scm-an-btn" data-admin-notif-community-new-cancel="barrios">Cancelar</button>
                  <button type="button" class="scm-an-btn is-navy" data-admin-notif-community-new-save="barrios">Agregar barrio</button>
                </div>
              </div>
              <div class="scm-field"><label for="scm-an-community-direccion">Direcci&oacute;n</label><input id="scm-an-community-direccion" name="direccion" type="text" class="scm-input" maxlength="255"></div>
            </fieldset>
            <fieldset class="scm-an-community-group">
              <legend>Contacto</legend>
              <div class="scm-field is-wide"><label for="scm-an-community-administrador">Administrador *</label><input id="scm-an-community-administrador" name="administrador" type="text" class="scm-input" maxlength="255" required></div>
              <div class="scm-field"><label for="scm-an-community-indicativo">Indicativo</label><select id="scm-an-community-indicativo" name="indicativo" class="scm-select" data-admin-notif-community-select="indicativos"></select></div>
              <div class="scm-field"><label for="scm-an-community-contacto">Contacto (celular) *</label><input id="scm-an-community-contacto" name="contacto" type="text" class="scm-input" maxlength="255" required></div>
              <div class="scm-field is-wide"><label for="scm-an-community-correo">Correo *</label><input id="scm-an-community-correo" name="correo" type="email" class="scm-input" maxlength="255" required></div>
            </fieldset>
            <fieldset class="scm-an-community-group">
              <legend>Cuenta bancaria</legend>
              <div class="scm-field"><label for="scm-an-community-tipo-cuenta">Tipo de cuenta</label><select id="scm-an-community-tipo-cuenta" name="tipo_cuenta" class="scm-select" data-admin-notif-community-select="tipos_cuenta"></select></div>
              <div class="scm-field"><label for="scm-an-community-numero-cuenta">N&uacute;mero de cuenta</label><input id="scm-an-community-numero-cuenta" name="numero_cuenta" type="text" class="scm-input" maxlength="255"></div>
              <div class="scm-field is-wide"><label for="scm-an-community-banco">Banco</label><select id="scm-an-community-banco" name="banco" class="scm-select" data-admin-notif-community-select="bancos"></select></div>
              <div class="scm-an-community-new" data-admin-notif-community-new-panel="bancos" hidden>
                <strong>Agregar banco nuevo</strong>
                <div class="scm-an-community-new-grid">
                  <div class="scm-field is-wide"><label>Nombre del banco *</label><input type="text" class="scm-input" maxlength="160" data-catalog-field="banco"></div>
                  <input type="hidden" value="Colombia" data-catalog-field="pais">
                </div>
                <div class="scm-an-community-new-actions">
                  <button type="button" class="scm-an-btn" data-admin-notif-community-new-cancel="bancos">Cancelar</button>
                  <button type="button" class="scm-an-btn is-navy" data-admin-notif-community-new-save="bancos">Agregar banco</button>
                </div>
              </div>
            </fieldset>
            <section class="scm-an-community-group scm-an-community-properties" data-admin-notif-community-properties hidden>
              <div class="scm-an-community-properties-head">
                <strong>Inmuebles vinculados</strong>
                <span>Vincula contratos de arrendamiento por su n&uacute;mero. Un contrato entregado activa la copropiedad.</span>
              </div>
              <div class="scm-an-community-search">
                <input type="search" class="scm-input" inputmode="numeric" placeholder="N&uacute;mero de contrato (ej. 853)" aria-label="Buscar n&uacute;mero de contrato" data-admin-notif-community-search>
                <button type="button" class="scm-an-btn" data-admin-notif-community-search-btn><?php echo $icon('search'); ?>Buscar</button>
              </div>
              <div class="scm-an-community-contracts" data-admin-notif-community-results></div>
              <div class="scm-an-community-contracts" data-admin-notif-community-linked-list></div>
            </section>
            <div class="scm-an-community-foot">
              <button type="button" class="scm-an-btn" data-admin-notif-community-close>Cancelar</button>
              <button type="submit" class="scm-an-btn is-navy" data-admin-notif-community-submit><?php echo $icon('save'); ?><span data-admin-notif-community-submit-label>Crear copropiedad</span></button>
            </div>
          </form>
        </section>
      </div>

      <div class="scm-admin-notif-modal" data-admin-notif-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-admin-notif-modal-title">
        <div class="scm-admin-notif-modal-backdrop" aria-hidden="true"></div>
        <section class="scm-admin-notif-card scm-admin-notif-composer scm-admin-notif-modal-panel">
          <div class="scm-admin-notif-modal-head">
            <span class="scm-an-modal-icon"><?php echo $icon('campaign'); ?></span>
            <div class="scm-admin-notif-modal-titleblock">
              <span class="scm-an-kicker" data-admin-notif-modal-kicker>Mensaje</span>
              <h4 id="scm-admin-notif-modal-title">Enviar notificaci&oacute;n</h4>
              <p data-admin-notif-modal-description>Prepara el mensaje, elige canales y revisa la vista previa antes de encolar. Si hay texto escrito, el cierre pide confirmaci&oacute;n.</p>
            </div>
            <button type="button" class="scm-modal-close" data-admin-notif-close-composer aria-label="Cerrar"><?php echo $icon('close'); ?></button>
          </div>
          <form data-admin-notif-send autocomplete="off">
            <input type="hidden" name="type" value="<?php echo esc_attr($firstType); ?>" data-admin-notif-send-type>
            <input type="hidden" name="q" value="" data-admin-notif-send-query>
            <input type="hidden" name="nombre" value="" data-admin-notif-send-name>
            <input type="hidden" name="correo" value="" data-admin-notif-send-email>
            <input type="hidden" name="celular" value="" data-admin-notif-send-phone>
            <input type="hidden" name="documento" value="" data-admin-notif-send-document>
            <input type="hidden" name="contract_status" value="" data-admin-notif-send-contract-status>
            <input type="hidden" name="inmueble_simi" value="" data-admin-notif-send-inmueble-simi>
            <input type="hidden" name="contract_number" value="" data-admin-notif-send-contract-number>
            <input type="hidden" name="import_payload" value="" data-admin-notif-import-payload>

            <div class="scm-admin-notif-section-head scm-admin-notif-selected-head">
              <div>
                <span class="scm-an-kicker">Destinatarios</span>
                <h4><strong data-admin-notif-selected-count>0</strong> seleccionados</h4>
                <p>Escoge canales, plantilla y revisa la vista previa antes de encolar.</p>
              </div>
              <button type="button" class="scm-an-btn" data-admin-notif-open-selected><?php echo $icon('group'); ?>Ver seleccionados</button>
            </div>

            <div class="scm-admin-notif-channel-group" role="group" aria-label="Canales">
              <label class="scm-admin-notif-channel-pill scm-admin-notif-channel-pill--email">
                <input type="checkbox" name="channels[]" value="email" data-admin-notif-channel checked>
                <span class="scm-admin-notif-channel-icon" aria-hidden="true"><span class="material-symbols-outlined">mail</span></span>
                <span class="scm-admin-notif-channel-copy"><strong>Email</strong><small>HTML con banner y firma</small></span>
              </label>
              <label class="scm-admin-notif-channel-pill scm-admin-notif-channel-pill--sms">
                <input type="checkbox" name="channels[]" value="sms" data-admin-notif-channel>
                <span class="scm-admin-notif-channel-icon" aria-hidden="true"><span class="material-symbols-outlined">sms</span></span>
                <span class="scm-admin-notif-channel-copy"><strong>SMS</strong><small>Texto corto con marca</small></span>
              </label>
              <label class="scm-admin-notif-channel-pill scm-admin-notif-channel-pill--whatsapp">
                <input type="checkbox" name="channels[]" value="whatsapp" data-admin-notif-channel>
                <span class="scm-admin-notif-channel-icon" aria-hidden="true"><span class="material-symbols-outlined">chat</span></span>
                <span class="scm-admin-notif-channel-copy"><strong>WhatsApp</strong><small>Plantilla oficial Meta</small></span>
              </label>
            </div>

            <div class="scm-admin-notif-test-mode" data-admin-notif-test-mode-wrap>
              <label class="scm-admin-notif-test-toggle">
                <input type="checkbox" name="test_mode" value="1" data-admin-notif-test-mode>
                <span><strong>Modo prueba</strong><small>Enviar todo a un correo y celular de prueba sin cambiar los datos del destinatario.</small></span>
              </label>
              <div class="scm-admin-notif-test-fields" data-admin-notif-test-fields hidden>
                <div class="scm-field">
                  <label for="scm-admin-notif-test-email">Correo de prueba</label>
                  <input id="scm-admin-notif-test-email" name="test_email" type="email" class="scm-input" value="roycreativos@gmail.com" data-admin-notif-test-email>
                </div>
                <div class="scm-field">
                  <label for="scm-admin-notif-test-phone">Celular de prueba</label>
                  <input id="scm-admin-notif-test-phone" name="test_phone" type="tel" class="scm-input" value="3006838984" data-admin-notif-test-phone>
                </div>
                <div class="scm-admin-notif-test-real-contacts" data-admin-notif-test-real-contacts></div>
              </div>
            </div>

            <fieldset class="scm-admin-notif-email-copies" data-admin-notif-email-copies>
              <legend>Copia por correo (CC)</legend>
              <label class="scm-admin-notif-test-toggle">
                <input type="checkbox" name="email_copy_enabled" value="1" data-admin-notif-email-copy-enabled>
                <span><strong>Enviar copia por correo (CC)</strong><small>Opcional para este envío. Se envía una copia de cada correo a las direcciones indicadas.</small></span>
              </label>
              <div class="scm-admin-notif-email-copy-fields" data-admin-notif-email-copy-fields hidden>
                <p><strong>Copia a quien crea este envío:</strong><br>
                  <?php echo esc_html($emailCopyContacts['creator'] !== null ? $emailCopyContacts['creator']['name'] . ' · ' . $emailCopyContacts['creator']['email'] : 'Tu usuario no tiene un correo válido registrado. Selecciona otro funcionario o agrega un correo.'); ?>
                </p>
                <div class="scm-admin-notif-copy-picker">
                  <label for="scm-admin-notif-copy-search">Agregar funcionarios en copia</label>
                  <input id="scm-admin-notif-copy-search" type="search" class="scm-input" placeholder="Buscar por nombre, cargo o correo" data-admin-notif-copy-search>
                  <span aria-live="polite"><strong data-admin-notif-copy-count>0</strong> funcionarios adicionales seleccionados</span>
                  <div class="scm-admin-notif-copy-options" role="group" aria-label="Funcionarios adicionales en copia">
                    <?php foreach ($emailCopyContacts['employees'] as $copyEmployee): ?>
                      <?php if ($emailCopyContacts['creator'] !== null && $copyEmployee['employee_id'] === $emailCopyContacts['creator']['employee_id']) continue; ?>
                      <label class="scm-admin-notif-copy-option" data-admin-notif-copy-option>
                        <input type="checkbox" name="email_copy_employee_ids[]" value="<?php echo esc_attr((string) $copyEmployee['employee_id']); ?>" data-admin-notif-copy-employee disabled>
                        <span><strong><?php echo esc_html($copyEmployee['name']); ?></strong><small><?php echo esc_html($copyEmployee['cargo'] . ' · ' . $copyEmployee['email']); ?></small></span>
                      </label>
                    <?php endforeach; ?>
                    <p data-admin-notif-copy-empty hidden>No se encontraron funcionarios con correo válido.</p>
                  </div>
                </div>
                <div class="scm-field">
                  <label for="scm-admin-notif-additional-emails">Otros correos en copia (opcional)</label>
                  <textarea id="scm-admin-notif-additional-emails" name="additional_emails" class="scm-input" rows="2" maxlength="6000" placeholder="correo@ejemplo.com, otro@ejemplo.com" aria-describedby="scm-admin-notif-email-copy-help" data-admin-notif-additional-emails disabled></textarea>
                  <small id="scm-admin-notif-email-copy-help">Hasta 20 correos adicionales separados por comas, punto y coma o saltos de línea. Los destinatarios podrán ver las direcciones en CC.</small>
                </div>
              </div>
              <p data-admin-notif-email-copy-test-note hidden>Modo prueba: el correo va a tu dirección de prueba y la copia llega a los correos que elijas aquí.</p>
            </fieldset>

            <input type="hidden"
              name="email_template"
              value="<?php echo esc_attr((string) ($firstEmailTemplate['name'] ?? '')); ?>"
              data-admin-notif-email-template
              data-subject="<?php echo esc_attr((string) ($firstEmailTemplate['subject'] ?? '')); ?>"
              data-message="<?php echo esc_attr((string) ($firstEmailTemplate['editable_message'] ?? $firstEmailTemplate['body'] ?? '')); ?>"
              data-preview-template="<?php echo esc_attr((string) ($firstEmailTemplate['body'] ?? '')); ?>"
              data-requires-message="<?php echo !empty($firstEmailTemplate['requires_message']) ? '1' : '0'; ?>"
              data-message-only="<?php echo !empty($firstEmailTemplate['message_only']) ? '1' : '0'; ?>"
              data-template-html="<?php echo !empty($firstEmailTemplate['is_html']) ? '1' : '0'; ?>"
              data-template-fixed="<?php echo !empty($firstEmailTemplate['fixed_body']) ? '1' : '0'; ?>"
              data-template-full="<?php echo !empty($firstEmailTemplate['is_full_document']) ? '1' : '0'; ?>">

            <div class="scm-admin-notif-template-card" data-admin-notif-whatsapp-template-wrap>
              <div class="scm-field">
                <label for="scm-admin-notif-whatsapp-template">Tipo de mensaje</label>
                <select id="scm-admin-notif-whatsapp-template" name="whatsapp_template" class="scm-select" data-admin-notif-whatsapp-template>
                  <?php foreach ($whatsappTemplates as $templateKey => $template):
                    $linkedEmailTemplateName = (string) ($template['email_template'] ?? \SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService::DEFAULT_EMAIL_TEMPLATE);
                    $linkedEmailTemplate = is_array($emailTemplates[$linkedEmailTemplateName] ?? null)
                      ? $emailTemplates[$linkedEmailTemplateName]
                      : ($emailTemplates[\SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService::DEFAULT_EMAIL_TEMPLATE] ?? $firstEmailTemplate);
                    $templateActors = implode(',', array_map('strval', (array) ($template['actors'] ?? [])));
                    ?>
                    <option value="<?php echo esc_attr((string) $templateKey); ?>"
                      data-template-name="<?php echo esc_attr((string) ($template['name'] ?? $templateKey)); ?>"
                      data-actors="<?php echo esc_attr($templateActors); ?>"
                      data-template-mode="<?php echo esc_attr((string) ($template['parameter_mode'] ?? 'name_message_signature')); ?>"
                      data-template-body="<?php echo esc_attr((string) ($template['body'] ?? '')); ?>"
                      data-template-variables="<?php echo esc_attr((string) json_encode(array_values((array) ($template['variables'] ?? [])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>"
                      data-email-template="<?php echo esc_attr((string) ($linkedEmailTemplate['name'] ?? $linkedEmailTemplateName)); ?>"
                      data-email-subject="<?php echo esc_attr((string) ($linkedEmailTemplate['subject'] ?? '')); ?>"
                      data-email-message="<?php echo esc_attr((string) ($linkedEmailTemplate['editable_message'] ?? $linkedEmailTemplate['body'] ?? '')); ?>"
                      data-email-preview-template="<?php echo esc_attr((string) ($linkedEmailTemplate['body'] ?? '')); ?>"
                      data-email-requires-message="<?php echo !empty($linkedEmailTemplate['requires_message']) ? '1' : '0'; ?>"
                      data-email-message-only="<?php echo !empty($linkedEmailTemplate['message_only']) ? '1' : '0'; ?>"
                      data-email-template-html="<?php echo !empty($linkedEmailTemplate['is_html']) ? '1' : '0'; ?>"
                      data-email-template-fixed="<?php echo !empty($linkedEmailTemplate['fixed_body']) ? '1' : '0'; ?>"
                      data-email-template-full="<?php echo !empty($linkedEmailTemplate['is_full_document']) ? '1' : '0'; ?>">
                      <?php echo esc_html((string) ($template['label'] ?? $template['name'] ?? 'Plantilla')); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="scm-field" data-admin-notif-subject-wrap>
              <label for="scm-admin-notif-subject">Asunto para Email</label>
              <input id="scm-admin-notif-subject" name="subject" type="text" class="scm-input" placeholder="Ej: Informaci&oacute;n importante" value="<?php echo esc_attr($defaultEmailSubject); ?>" data-admin-notif-subject>
            </div>

            <div class="scm-field scm-admin-notif-message-field" data-admin-notif-message-field>
              <label for="scm-admin-notif-message">Mensaje</label>
              <div class="scm-admin-notif-message-toolbar" aria-label="Herramientas del mensaje">
                <button type="button" data-admin-notif-preview-toggle>Ocultar vista previa</button>
                <button type="button" data-admin-notif-copy-message>Copiar</button>
                <button type="button" data-admin-notif-clear-message>Limpiar</button>
              </div>
              <textarea id="scm-admin-notif-message" name="message" class="scm-textarea" rows="8" placeholder="Escribe el mensaje..." data-admin-notif-message></textarea>
              <small class="scm-admin-notif-sms-counter" data-admin-notif-sms-counter>0/160 SMS</small>
            </div>

            <div class="scm-admin-notif-no-message-note" data-admin-notif-no-message-note hidden>
              <strong>Esta plantilla no necesita mensaje adicional.</strong>
              <span>Solo revisa la vista previa y encola la notificaci&oacute;n.</span>
            </div>

            <div class="scm-admin-notif-preview" data-admin-notif-preview></div>

            <p class="scm-admin-notif-result" data-admin-notif-result aria-live="polite"></p>
            <div class="scm-admin-notif-submit-row">
              <span class="scm-spinner" data-admin-notif-spinner><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span></span>
              <button type="button" class="scm-an-btn" data-admin-notif-close-composer>Cancelar</button>
              <button type="submit" class="scm-an-btn is-primary" data-admin-notif-submit><?php echo $icon('send'); ?>Encolar notificaci&oacute;n</button>
            </div>
          </form>
        </section>
        <div class="scm-admin-notif-confirm" data-admin-notif-confirm hidden role="dialog" aria-modal="true" aria-labelledby="scm-admin-notif-confirm-title">
          <div class="scm-admin-notif-confirm-backdrop" aria-hidden="true"></div>
          <section class="scm-admin-notif-confirm-panel">
            <span class="scm-an-confirm-icon"><?php echo $icon('warning'); ?></span>
            <h5 id="scm-admin-notif-confirm-title">Cerrar notificaci&oacute;n</h5>
            <p>Tienes una notificaci&oacute;n en edici&oacute;n. &iquest;Quieres cerrar sin enviarla?</p>
            <div class="scm-admin-notif-confirm-actions">
              <button type="button" class="scm-an-btn" data-admin-notif-confirm-cancel>Seguir editando</button>
              <button type="button" class="scm-an-btn is-danger" data-admin-notif-confirm-accept>Cerrar sin enviar</button>
            </div>
          </section>
        </div>
      </div>

      <div class="scm-admin-notif-modal scm-admin-notif-selected-modal" data-admin-notif-selected-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-admin-notif-selected-modal-title">
        <div class="scm-admin-notif-modal-backdrop" aria-hidden="true"></div>
        <section class="scm-admin-notif-card scm-admin-notif-modal-panel">
          <div class="scm-admin-notif-modal-head">
            <span class="scm-an-modal-icon"><?php echo $icon('group'); ?></span>
            <div class="scm-admin-notif-modal-titleblock">
              <span class="scm-an-kicker">Destinatarios</span>
              <h4 id="scm-admin-notif-selected-modal-title">Seleccionados para enviar</h4>
              <p data-admin-notif-selected-modal-summary>Revisa los destinatarios marcados y quita los que no deban recibir la notificaci&oacute;n.</p>
            </div>
            <button type="button" class="scm-modal-close" data-admin-notif-close-selected aria-label="Cerrar"><?php echo $icon('close'); ?></button>
          </div>
          <div class="scm-admin-notif-selected-tools">
            <button type="button" class="scm-an-btn is-danger-ghost" data-admin-notif-selected-clear><?php echo $icon('deselect'); ?>Deseleccionar todos</button>
          </div>
          <div class="scm-admin-notif-selected-list" data-admin-notif-selected-list></div>
        </section>
      </div>

    </div>
<?php
    return (string) ob_get_clean();
  }

  private function render_admin_notifications_shell(): string
  {
    return '<div class="scm-admin-notif-empty" data-scm-admin-notifications-shell role="status" aria-live="polite">'
      . '<strong>Notificaciones listas para consultar</strong>'
      . '<span>Abre esta sección para cargar destinatarios y plantillas.</span>'
      . '</div>';
  }

  private function render_collection_management_panel(array $input): string
  {
    $portfolioFilters = [
      'status' => trim((string) ($input['scmgc_estado'] ?? '')),
      'stage' => trim((string) ($input['scmgc_etapa'] ?? '')),
      'movement' => trim((string) ($input['scmgc_movimiento'] ?? '')),
      'search' => trim((string) ($input['scmgc_buscar'] ?? '')),
      'page' => max(1, (int) ($input['scmgc_cartera_page'] ?? 1)),
      'per_page' => 40,
    ];
    $portfolioService = new CollectionPortfolioService($this->db);
    $portfolio = $portfolioService->dashboard($portfolioFilters);
    $portfolioRows = is_array($portfolio['rows'] ?? null) ? $portfolio['rows'] : [];
    $portfolioSummary = is_array($portfolio['summary'] ?? null) ? $portfolio['summary'] : [];
    $portfolioApplied = is_array($portfolio['filters'] ?? null) ? $portfolio['filters'] : [];
    $portfolioPagination = is_array($portfolio['pagination'] ?? null) ? $portfolio['pagination'] : [];
    $latestImport = is_array($portfolio['latest_import'] ?? null) ? $portfolio['latest_import'] : null;
    $contractsFilters = [
      'status' => trim((string) ($input['scmgc_contratos_estado'] ?? '')),
      'stage' => trim((string) ($input['scmgc_contratos_etapa'] ?? '')),
      'search' => trim((string) ($input['scmgc_contratos_buscar'] ?? '')),
      'list' => trim((string) ($input['scmgc_contratos_lista'] ?? '')),
      'page' => max(1, (int) ($input['scmgc_contratos_page'] ?? 1)),
      'per_page' => 60,
    ];
    $contractsPortfolio = $portfolioService->contractsDashboard($contractsFilters);
    $contractRows = is_array($contractsPortfolio['rows'] ?? null) ? $contractsPortfolio['rows'] : [];
    $contractApplied = is_array($contractsPortfolio['filters'] ?? null) ? $contractsPortfolio['filters'] : [];
    $contractPagination = is_array($contractsPortfolio['pagination'] ?? null) ? $contractsPortfolio['pagination'] : [];
    $contractList = is_array($contractsPortfolio['list'] ?? null) ? $contractsPortfolio['list'] : null;
    $rawReportDrilldowns = $portfolioService->reportDrilldowns();
    $prelegalNoticeAccounts = (int) ($rawReportDrilldowns['aviso_prejuridico']['count'] ?? count((array) ($rawReportDrilldowns['aviso_prejuridico']['rows'] ?? [])));
    $claimNoticeAccounts = (int) ($rawReportDrilldowns['aviso_siniestro']['count'] ?? count((array) ($rawReportDrilldowns['aviso_siniestro']['rows'] ?? [])));
    $reportDrilldowns = $this->collection_report_drilldown_payload($rawReportDrilldowns);

    $managementFilters = [
      'date_from' => trim((string) ($input['scmgc_fecha_desde'] ?? '')),
      'date_to' => trim((string) ($input['scmgc_fecha_hasta'] ?? '')),
      'type' => trim((string) ($input['scmgc_tipo'] ?? '')),
      'contract' => sanitize_text_field(wp_unslash((string) ($input['scmgc_contrato'] ?? ''))),
      'property' => sanitize_text_field(wp_unslash((string) ($input['scmgc_inmueble'] ?? ''))),
      'tenant' => sanitize_text_field(wp_unslash((string) ($input['scmgc_arrendatario'] ?? ''))),
    ];
    $page = max(1, (int) ($input['scmgc_page'] ?? 1));
    $service = new AdministrativeNotificationsService($this->db);
    $senderProfile = $service->senderProfile();
    $report = $service->collectionManagementReport($managementFilters, $page, 20);
    $rows = is_array($report['rows'] ?? null) ? $report['rows'] : [];
    $stats = is_array($report['stats'] ?? null) ? $report['stats'] : ['total' => 0, 'by_type' => []];
    $byType = is_array($stats['by_type'] ?? null) ? $stats['by_type'] : [];
    $byTypeDrilldownKeys = [];
    foreach ($byType as $typeLabel => $typeTotal) {
      $typeName = (string) $typeLabel;
      $groupKey = $this->collection_report_concept_group_key($typeName);
      $typeReport = $service->collectionManagementReport(['type' => $typeName], 1, 100);
      $typeRows = is_array($typeReport['rows'] ?? null) ? $typeReport['rows'] : [];
      $reportDrilldowns[$groupKey] = $this->collection_management_report_drilldown_payload(
        $typeName,
        $typeRows,
        (int) $typeTotal
      );
      $byTypeDrilldownKeys[$typeName] = $groupKey;
    }
    $reportDrilldownsJson = json_encode($reportDrilldowns, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    if (!is_string($reportDrilldownsJson)) {
      $reportDrilldownsJson = '{}';
    }
    $types = array_values(array_unique(array_filter(array_map('strval', (array) ($report['types'] ?? [])))));
    foreach (['Canon', 'Administracion', 'Servicios publicos'] as $fixedType) {
      if (!in_array($fixedType, $types, true)) {
        $types[] = $fixedType;
      }
    }
    $pagination = is_array($report['pagination'] ?? null) ? $report['pagination'] : ['page' => 1, 'total_pages' => 1, 'total' => 0];
    $applied = is_array($report['filters'] ?? null) ? $report['filters'] : ['date_from' => '', 'date_to' => '', 'type' => ''];
    $currentTotal = (int) ($portfolioPagination['total'] ?? 0);
    $dateFrom = (string) ($applied['date_from'] ?? '');
    $dateTo = (string) ($applied['date_to'] ?? '');
    $currentType = (string) ($applied['type'] ?? '');
    $currentContract = (string) ($applied['contract'] ?? '');
    $currentProperty = (string) ($applied['property'] ?? '');
    $currentTenant = (string) ($applied['tenant'] ?? '');
    $queueFilters = [
      'date_from' => trim((string) ($input['scmgc_queue_fecha_desde'] ?? '')),
      'date_to' => trim((string) ($input['scmgc_queue_fecha_hasta'] ?? '')),
      'status' => sanitize_key((string) ($input['scmgc_queue_estado'] ?? '')),
      'channel' => sanitize_key((string) ($input['scmgc_queue_canal'] ?? '')),
      'type' => sanitize_key((string) ($input['scmgc_queue_tipo'] ?? '')),
      'template' => trim((string) ($input['scmgc_queue_plantilla'] ?? '')),
      'q' => trim((string) ($input['scmgc_queue_buscar'] ?? '')),
      'page' => max(1, (int) ($input['scmgc_queue_page'] ?? 1)),
      'per_page' => 25,
      'scope' => 'collection-management',
    ];
    $queueReport = $service->notificationQueue($queueFilters);
    $queueRows = is_array($queueReport['rows'] ?? null) ? $queueReport['rows'] : [];
    $queueStats = is_array($queueReport['stats'] ?? null) ? $queueReport['stats'] : ['total' => 0, 'pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0];
    $queuePagination = is_array($queueReport['pagination'] ?? null) ? $queueReport['pagination'] : ['page' => 1, 'total_pages' => 1, 'total' => 0];
    $queueApplied = is_array($queueReport['filters'] ?? null) ? $queueReport['filters'] : $queueFilters;
    $activeView = sanitize_key((string) ($input['scmgc_view'] ?? 'principal'));
    if (!in_array($activeView, ['principal', 'contratos', 'informe', 'historial', 'cola'], true)) {
      $activeView = 'principal';
    }
    $totalAccounts = (int) ($portfolioSummary['total'] ?? 0);
    $debtorAccounts = (int) ($portfolioSummary['debtors'] ?? 0);
    $currentAccounts = (int) ($portfolioSummary['current'] ?? 0);
    $creditAccounts = (int) ($portfolioSummary['credits'] ?? 0);
    $upToDateAccounts = $currentAccounts;
    $notUpToDateAccounts = $debtorAccounts;
    $reviewAccounts = (int) ($portfolioSummary['without_data'] ?? 0) + (int) ($portfolioSummary['unmatched'] ?? 0);
    $prelegalAccounts = (int) ($portfolioSummary['prejuridical'] ?? 0);
    $claimAccounts = (int) ($portfolioSummary['claims'] ?? 0);
    $normalDebtAccounts = max(0, $debtorAccounts - $prelegalAccounts - $claimAccounts);
    $portfolioBalance = (float) ($portfolioSummary['balance'] ?? 0);
    $averageDebt = $debtorAccounts > 0 ? $portfolioBalance / $debtorAccounts : 0.0;
    $debtRate = $totalAccounts > 0 ? (int) round(($debtorAccounts / $totalAccounts) * 100) : 0;
    $matchedRate = $totalAccounts > 0 ? (int) round(((max(0, $totalAccounts - $reviewAccounts)) / $totalAccounts) * 100) : 0;
    $stageTotal = $normalDebtAccounts + $prelegalAccounts + $claimAccounts;
    $normalStageRate = $stageTotal > 0 ? (int) round(($normalDebtAccounts / $stageTotal) * 100) : 0;
    $prelegalStageRate = $stageTotal > 0 ? (int) round(($prelegalAccounts / $stageTotal) * 100) : 0;
    $claimStageRate = $stageTotal > 0 ? max(0, 100 - $normalStageRate - $prelegalStageRate) : 0;
    $reportCutoff = is_array($latestImport)
      ? $this->collection_date((string) ($latestImport['source_date'] ?? ''))
      : 'Sin auxiliar cargado';

    ob_start();
?>
    <div class="scm-collection-log scm-portfolio scm-gc" data-scm-collection-log data-scm-collection-log-loaded="1" data-scm-portfolio data-scm-portfolio-sender-signature="<?php echo esc_attr((string) ($senderProfile['signature_line'] ?? $senderProfile['signature'] ?? 'Control Servicios Inmobiliarios')); ?>">
      <header class="scm-gc-hero">
        <div class="scm-gc-hero-copy">
          <span class="scm-gc-kicker">Cartera y cobranza</span>
          <h3>Control de cartera y gestiones de cobro</h3>
          <p>Actualiza saldos con el auxiliar 1380, identifica pagos, registra gestiones, prepara cartas prejur&iacute;dicas y env&iacute;a avisos previos de siniestro desde un solo lugar.</p>
        </div>
        <dl class="scm-gc-hero-stats">
          <div><dt>Cuentas visibles</dt><dd><?php echo esc_html((string) $currentTotal); ?></dd></div>
          <div class="is-danger"><dt>Con deuda</dt><dd><?php echo esc_html((string) $debtorAccounts); ?></dd></div>
          <div class="is-wide"><dt>Cartera pendiente</dt><dd><?php echo esc_html($this->collection_money($portfolioBalance)); ?></dd></div>
          <div><dt>Corte 1380</dt><dd class="is-small"><?php echo esc_html($reportCutoff); ?></dd></div>
        </dl>
      </header>

      <div class="scm-gc-tabs" role="tablist" aria-label="Vistas de control de cartera">
        <?php foreach (['principal' => ['Cartera principal', 'Operación diaria', 'account_balance_wallet'], 'contratos' => ['Todos los contratos', 'Auditoría completa', 'description'], 'informe' => ['Informe gerencial', 'Resumen para dirección', 'monitoring'], 'historial' => ['Historial', 'Trazabilidad completa', 'history'], 'cola' => ['Cola de notificaciones', 'Envíos de cartera', 'outgoing_mail']] as $viewKey => $viewMeta): ?>
          <button type="button" id="scm-portfolio-tab-<?php echo esc_attr($viewKey); ?>" class="scm-gc-tab<?php echo $activeView === $viewKey ? ' is-active' : ''; ?>" role="tab" aria-selected="<?php echo $activeView === $viewKey ? 'true' : 'false'; ?>" aria-controls="scm-portfolio-panel-<?php echo esc_attr($viewKey); ?>" tabindex="<?php echo $activeView === $viewKey ? '0' : '-1'; ?>" data-scm-portfolio-tab="<?php echo esc_attr($viewKey); ?>">
            <?php echo $this->collection_gc_icon($viewMeta[2]); ?>
            <span><strong><?php echo esc_html($viewMeta[0]); ?></strong><small><?php echo esc_html($viewMeta[1]); ?></small></span>
          </button>
        <?php endforeach; ?>
      </div>

      <section id="scm-portfolio-panel-informe" class="scm-gc-view" role="tabpanel" aria-labelledby="scm-portfolio-tab-informe" data-scm-portfolio-panel="informe"<?php echo $activeView === 'informe' ? '' : ' hidden'; ?>>
        <script type="application/json" data-scm-portfolio-report-details><?php echo $reportDrilldownsJson; ?></script>
        <div class="scm-gc-card scm-gc-section-head">
          <div><span class="scm-gc-kicker">Informe para gerencia administrativa</span><h4>Estado ejecutivo de la cartera</h4><p>Cifras consolidadas del &uacute;ltimo auxiliar y de las gestiones registradas. Corte contable: <strong><?php echo esc_html($reportCutoff); ?></strong>.</p></div>
          <button type="button" class="scm-gc-btn" data-scm-portfolio-report-print><?php echo $this->collection_gc_icon('print'); ?>Imprimir / guardar PDF</button>
        </div>

        <div class="scm-gc-kpis" aria-label="Resumen ejecutivo de cartera">
          <?php foreach ([
            ['is-navy', 'Cartera pendiente', $this->collection_money($portfolioSummary['balance'] ?? 0), ((int) ($portfolioSummary['debtors'] ?? 0)) . ' contratos con saldo', 'cartera_pendiente', 'Ver contratos'],
            ['is-danger', 'Contratos no al día', (string) $notUpToDateAccounts, 'Saldo positivo pendiente', 'no_al_dia', 'Ver pendientes'],
            ['is-success', 'Contratos al día', (string) $upToDateAccounts, 'Saldo exacto en 0', 'al_dia', 'Ver al día'],
            ['is-info', 'Saldo a favor', (string) $creditAccounts, 'No registran deuda', 'saldo_favor', 'Ver saldos'],
            ['is-success', 'Pagaron en el último cargue', (string) ((int) ($portfolioSummary['paid'] ?? 0)), 'Dejaron de tener saldo positivo', 'pagaron_ultimo_cargue', 'Ver pagos'],
            ['is-warning', 'Sin cruce', (string) $reviewAccounts, 'Requieren verificación', 'sin_cruce', 'Ver pendientes'],
            ['is-indigo', 'Aviso prejurídico', (string) $prelegalNoticeAccounts, 'Cartas enviadas', 'aviso_prejuridico', 'Ver avisos'],
            ['is-indigo', 'Aviso siniestro', (string) $claimNoticeAccounts, 'Notificación preventiva', 'aviso_siniestro', 'Ver avisos'],
            ['is-danger', 'Siniestrados', (string) $claimAccounts, $prelegalAccounts . ' en prejurídico', 'etapa_siniestro', 'Ver siniestros'],
          ] as $kpi): ?>
            <article class="scm-gc-kpi <?php echo esc_attr($kpi[0]); ?>"><span><?php echo esc_html($kpi[1]); ?></span><strong><?php echo esc_html($kpi[2]); ?></strong><small><?php echo esc_html($kpi[3]); ?></small><?php echo $this->render_collection_report_drilldown_button($kpi[4], $kpi[5]); ?></article>
          <?php endforeach; ?>
        </div>

        <div class="scm-gc-report-grid">
          <article class="scm-gc-card scm-gc-report-card is-summary">
            <span class="scm-gc-kicker">Lectura ejecutiva</span>
            <h5>Resumen del corte</h5>
            <p>La cartera pendiente es de <strong><?php echo esc_html($this->collection_money($portfolioBalance)); ?></strong>, distribuida en <strong><?php echo esc_html((string) $debtorAccounts); ?> contratos</strong>. El saldo promedio por contrato moroso es de <strong><?php echo esc_html($this->collection_money($averageDebt)); ?></strong>.</p>
            <ul>
              <li><strong><?php echo esc_html((string) $upToDateAccounts); ?></strong> contratos est&aacute;n al d&iacute;a y <strong><?php echo esc_html((string) $notUpToDateAccounts); ?></strong> no est&aacute;n al d&iacute;a por saldo positivo.</li>
              <li><strong><?php echo esc_html((string) ((int) ($portfolioSummary['paid'] ?? 0))); ?></strong> contratos pagaron desde el cargue anterior.</li>
              <li><strong><?php echo esc_html((string) $prelegalAccounts); ?></strong> est&aacute;n en etapa prejur&iacute;dica y <strong><?php echo esc_html((string) $claimAccounts); ?></strong> marcados como siniestro.</li>
              <li><strong><?php echo esc_html((string) $reviewAccounts); ?></strong> registros requieren verificaci&oacute;n de cruce con contratos.</li>
              <li>Se han registrado <strong><?php echo esc_html((string) ((int) ($stats['total'] ?? 0))); ?></strong> gestiones de cobro en el historial.</li>
            </ul>
          </article>
          <article class="scm-gc-card scm-gc-report-card">
            <span class="scm-gc-kicker">Indicadores de control</span>
            <h5>Calidad y exposici&oacute;n</h5>
            <?php foreach ([
              ['Contratos no al día', (string) $notUpToDateAccounts, $debtRate . '% de la cartera vigente', 'no_al_dia'],
              ['Contratos al día', (string) $upToDateAccounts, 'Saldo exacto en 0', 'al_dia'],
              ['Cuentas cruzadas', $matchedRate . '%', max(0, $totalAccounts - $reviewAccounts) . ' cuentas identificadas', 'cuentas_cruzadas'],
              ['Al día o a favor', (string) ($currentAccounts + $creditAccounts), $creditAccounts . ' presentan saldo a favor', 'al_dia_o_favor'],
            ] as $metric): ?>
              <div class="scm-gc-metric"><div><span><?php echo esc_html($metric[0]); ?></span><small><?php echo esc_html($metric[2]); ?></small></div><strong><?php echo esc_html($metric[1]); ?></strong><?php echo $this->render_collection_report_drilldown_button($metric[3], 'Ver'); ?></div>
            <?php endforeach; ?>
          </article>
        </div>

        <div class="scm-gc-report-grid is-even">
          <article class="scm-gc-card scm-gc-report-card">
            <span class="scm-gc-kicker">Etapas de cobro</span>
            <h5>Distribuci&oacute;n de contratos con deuda</h5>
            <?php foreach ([['Cobro normal', $normalDebtAccounts, $normalStageRate, 'is-navy', 'etapa_normal'], ['Prejurídico', $prelegalAccounts, $prelegalStageRate, 'is-warning', 'etapa_prejuridico'], ['Siniestro', $claimAccounts, $claimStageRate, 'is-danger', 'etapa_siniestro']] as $stageMetric): ?>
              <div class="scm-gc-bar-row">
                <div><span><?php echo esc_html($stageMetric[0]); ?></span><strong><?php echo esc_html((string) $stageMetric[1]); ?> <small><?php echo esc_html((string) $stageMetric[2]); ?>%</small></strong><?php echo $this->render_collection_report_drilldown_button((string) $stageMetric[4], 'Ver grupo'); ?></div>
                <div class="scm-gc-bar" role="img" aria-label="<?php echo esc_attr($stageMetric[0] . ': ' . $stageMetric[1] . ' contratos'); ?>"><i class="<?php echo esc_attr($stageMetric[3]); ?>" style="width: <?php echo esc_attr((string) max(0, min(100, (int) $stageMetric[2]))); ?>%"></i></div>
              </div>
            <?php endforeach; ?>
          </article>
          <article class="scm-gc-card scm-gc-report-card">
            <span class="scm-gc-kicker">Actividad del equipo</span>
            <h5>Gestiones por concepto</h5>
            <?php if ($byType === []): ?><p class="scm-gc-muted-note">A&uacute;n no hay gestiones clasificadas para resumir.</p><?php else: ?>
              <dl class="scm-gc-types"><?php foreach ($byType as $typeLabel => $typeTotal): $typeName = (string) $typeLabel; ?><div><dt><?php echo esc_html($this->collection_management_type_label($typeName)); ?></dt><dd><?php echo esc_html((string) ((int) $typeTotal)); ?></dd><?php echo $this->render_collection_report_drilldown_button((string) ($byTypeDrilldownKeys[$typeName] ?? $this->collection_report_concept_group_key($typeName)), 'Ver'); ?></div><?php endforeach; ?></dl>
            <?php endif; ?>
          </article>
        </div>
      </section>

      <section id="scm-portfolio-panel-principal" class="scm-gc-view" role="tabpanel" aria-labelledby="scm-portfolio-tab-principal" data-scm-portfolio-panel="principal"<?php echo $activeView === 'principal' ? '' : ' hidden'; ?>>
        <ol class="scm-gc-steps" aria-label="Guía de acciones de cartera">
          <li><span>1</span><div><strong>Hacer gesti&oacute;n</strong><p>Registra llamada, acuerdo o compromiso; puede programar seguimiento y enviar mensajes. No cambia la etapa de cobro.</p></div></li>
          <li><span>2</span><div><strong>Preparar carta prejur&iacute;dica</strong><p>Abre una vista previa. Descargar o enviar registra la etapa prejur&iacute;dica.</p></div></li>
          <li><span>3</span><div><strong>Notificar siniestro</strong><p>Muestra la vista previa y encola el aviso previo por WhatsApp y email. No cambia la etapa del contrato.</p></div></li>
          <li><span>4</span><div><strong>Marcar/Quitar siniestro</strong><p>Marca la etapa administrativa, registra historial del inmueble y avisa al funcionario configurado. Se puede devolver con Quitar siniestro.</p></div></li>
        </ol>

        <section class="scm-gc-card scm-gc-import">
          <form data-scm-portfolio-import enctype="multipart/form-data">
            <div class="scm-gc-import-copy">
              <span class="scm-gc-import-icon"><?php echo $this->collection_gc_icon('upload_file'); ?></span>
              <div>
                <span class="scm-gc-kicker">Fuente de saldos</span>
                <h4>Actualizar con auxiliar 1380</h4>
                <p>El saldo final de cada inmueble y NIT define el estado. Cada cargue reemplaza la foto vigente y conserva el historial.</p>
                <ul class="scm-gc-legend" aria-label="Interpretación del saldo">
                  <li class="is-danger"><b>Positivo</b> con deuda</li>
                  <li class="is-success"><b>0</b> al d&iacute;a</li>
                  <li class="is-info"><b>Negativo</b> saldo a favor</li>
                </ul>
                <?php if (is_array($latestImport)): ?>
                  <small class="scm-gc-import-meta"><?php echo $this->collection_gc_icon('history'); ?>&Uacute;ltimo cargue: <b><?php echo esc_html((string) ($latestImport['source_filename'] ?? '')); ?></b> &middot; corte <?php echo esc_html($this->collection_date((string) ($latestImport['source_date'] ?? ''))); ?> &middot; <?php echo esc_html($this->format_collection_management_date($latestImport['uploaded_at'] ?? '')); ?> por <?php echo esc_html((string) ($latestImport['uploaded_by_name'] ?? '')); ?></small>
                <?php else: ?>
                  <small class="scm-gc-import-meta"><?php echo $this->collection_gc_icon('info'); ?>A&uacute;n no se ha cargado un auxiliar de cartera.</small>
                <?php endif; ?>
              </div>
            </div>
            <div class="scm-gc-import-actions">
              <label class="scm-gc-file"><span>Archivo .xls o .xlsx</span><input type="file" name="file" accept=".xls,.xlsx,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>
              <button type="submit" class="scm-gc-btn is-primary"><?php echo $this->collection_gc_icon('sync'); ?>Procesar cartera</button>
              <?php if ($this->canManageDashboardPermissions()): ?><button type="button" class="scm-gc-btn is-danger-ghost" data-scm-portfolio-reset><?php echo $this->collection_gc_icon('delete_sweep'); ?>Limpiar pruebas 1380</button><?php endif; ?>
              <p data-scm-portfolio-import-result class="scm-gc-result" aria-live="polite"></p>
            </div>
          </form>
        </section>

        <section class="scm-gc-card scm-gc-table-card">
          <div class="scm-gc-section-head">
            <div><span class="scm-gc-kicker">Cartera actual</span><h4>Contratos, saldos y etapa de cobranza</h4><p>Busca, filtra y ejecuta la siguiente acci&oacute;n sin salir del m&oacute;dulo.</p></div>
            <span class="scm-gc-count"><strong><?php echo esc_html((string) ((int) ($portfolioPagination['total'] ?? 0))); ?></strong> registros</span>
          </div>
          <form method="get" autocomplete="off" data-scm-collection-log-form class="scm-gc-filters">
            <input type="hidden" name="scm_tab" value="gestiones_cobro">
            <input type="hidden" name="scmgc_view" value="principal">
            <input type="hidden" name="scmgc_cartera_page" value="1">
            <label class="scm-gc-field is-search"><span>Buscar</span><input id="scmgc_buscar" name="scmgc_buscar" type="search" value="<?php echo esc_attr((string) ($portfolioApplied['search'] ?? '')); ?>" placeholder="Arrendatario, documento, contrato o inmueble"></label>
            <label class="scm-gc-field"><span>Estado de saldo</span><select id="scmgc_estado" name="scmgc_estado">
              <?php foreach (['' => 'Todos', 'deuda' => 'Con deuda', 'al_dia' => 'Al día', 'saldo_favor' => 'Saldo a favor', 'sin_dato' => 'Contrato sin dato', 'sin_contrato' => 'Cuenta sin contrato'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected((string) ($portfolioApplied['status'] ?? ''), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
            </select></label>
            <label class="scm-gc-field"><span>Etapa</span><select id="scmgc_etapa" name="scmgc_etapa">
              <?php foreach (['' => 'Todas', 'normal' => 'Cobro normal', 'prejuridico' => 'Prejurídico', 'siniestro' => 'Siniestro'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected((string) ($portfolioApplied['stage'] ?? ''), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
            </select></label>
            <label class="scm-gc-field"><span>Movimiento</span><select id="scmgc_movimiento" name="scmgc_movimiento">
              <option value="">Todos</option>
              <option value="paid_latest" <?php selected((string) ($portfolioApplied['movement'] ?? ''), 'paid_latest'); ?>>Pagaron en el &uacute;ltimo cargue</option>
            </select></label>
            <div class="scm-gc-filter-actions">
              <button type="submit" class="scm-gc-btn is-navy"><?php echo $this->collection_gc_icon('filter_alt'); ?>Filtrar</button>
              <a class="scm-gc-btn" href="?scm_tab=gestiones_cobro" data-scm-collection-log-clear>Limpiar</a>
            </div>
          </form>

          <?php if ($portfolioRows === []): ?>
            <?php echo $this->render_collection_gc_empty('Sin registros de cartera', 'Carga el auxiliar 1380 o cambia los filtros actuales.'); ?>
          <?php else: ?>
            <?php echo $this->render_collection_portfolio_bulk_toolbar('principal', (int) ($portfolioPagination['total'] ?? 0)); ?>
            <div class="scm-gc-table-wrap">
              <table class="scm-gc-table">
                <thead>
                  <tr>
                    <th class="is-check"><input type="checkbox" data-scm-portfolio-bulk-check-all aria-label="Seleccionar registros visibles de cartera principal"></th>
                    <th>Estado</th>
                    <th>Arrendatario</th>
                    <th>Contrato</th>
                    <th>Inmueble</th>
                    <th class="is-num">Saldo actual</th>
                    <th class="is-num">Variaci&oacute;n</th>
                    <th>Etapa</th>
                    <th>&Uacute;ltima acci&oacute;n</th>
                    <th>Acciones</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($portfolioRows as $row):
                    $rowStatus = (string) ($row['status'] ?? 'sin_dato');
                    $rowStage = (string) ($row['collection_stage'] ?? 'normal');
                    $balance = $row['balance'] !== null ? (float) $row['balance'] : null;
                    $previous = $row['previous_balance'] !== null ? (float) $row['previous_balance'] : null;
                    $variation = $balance !== null && $previous !== null ? $balance - $previous : null;
                    $rowPortfolioId = (int) ($row['id'] ?? 0);
                    $rowTenantId = (int) ($row['tenant_id'] ?? 0);
                    $rowContractId = (int) ($row['contract_id'] ?? 0);
                    $canManage = $rowContractId > 0;
                    $canCollect = $canManage && $rowStatus === 'deuda';
                  ?>
                    <tr>
                      <td class="is-check"><input type="checkbox" data-scm-portfolio-bulk-check data-portfolio-id="<?php echo esc_attr((string) $rowPortfolioId); ?>" data-tenant-id="<?php echo esc_attr((string) $rowTenantId); ?>" data-contract-id="<?php echo esc_attr((string) $rowContractId); ?>" data-can-manage="<?php echo $canManage ? '1' : '0'; ?>" data-can-collect="<?php echo $canCollect ? '1' : '0'; ?>" aria-label="Seleccionar contrato <?php echo esc_attr((string) (($row['contract_number'] ?? '') ?: $rowContractId)); ?>"<?php echo $canManage ? '' : ' disabled'; ?>></td>
                      <td><?php echo $this->collection_gc_status_chip($rowStatus); ?></td>
                      <td class="is-person"><strong><?php echo esc_html((string) (($row['tenant_name'] ?? '') ?: 'Sin nombre en plataforma')); ?></strong><small><?php echo esc_html((string) (($row['tenant_document'] ?? '') ?: '-')); ?></small></td>
                      <td><span class="scm-gc-code"><?php echo esc_html((string) (($row['contract_number'] ?? '') ?: '-')); ?></span></td>
                      <td class="is-property"><strong><?php echo esc_html((string) (($row['property_code'] ?? '') ?: '-')); ?></strong><small><?php echo esc_html((string) (($row['property_address'] ?? '') ?: 'Sin dirección')); ?></small></td>
                      <td class="is-num is-money"><?php echo $balance === null ? '&mdash;' : esc_html($this->collection_money($balance)); ?></td>
                      <td class="is-num"><?php echo $this->collection_gc_variation($variation); ?></td>
                      <td><?php echo $this->collection_gc_stage_chip($rowStage); ?></td>
                      <td class="is-last"><?php echo esc_html($this->collection_portfolio_action_label((string) ($row['last_action_type'] ?? ''))); ?><small><?php echo esc_html($this->format_collection_management_date($row['last_action_at'] ?? '')); ?></small></td>
                      <td class="is-actions"><?php echo $this->render_collection_portfolio_row_actions($row, $rowPortfolioId, $canCollect, $rowStage, false); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php echo $this->render_collection_portfolio_pagination($portfolioPagination, $portfolioApplied); ?>
          <?php endif; ?>
        </section>
      </section>

      <section id="scm-portfolio-panel-contratos" class="scm-gc-view" role="tabpanel" aria-labelledby="scm-portfolio-tab-contratos" data-scm-portfolio-panel="contratos"<?php echo $activeView === 'contratos' ? '' : ' hidden'; ?>>
        <section class="scm-gc-card scm-gc-table-card">
          <div class="scm-gc-section-head">
            <div><span class="scm-gc-kicker">Contratos activos</span><h4>Todos los contratos de arrendamiento</h4><p>Audita todos los contratos activos y valida si ya tienen saldo cruzado con la &uacute;ltima 1380.</p></div>
            <span class="scm-gc-count"><strong><?php echo esc_html((string) ((int) ($contractPagination['total'] ?? 0))); ?></strong> contratos</span>
          </div>
          <form method="get" autocomplete="off" data-scm-collection-log-form class="scm-gc-filters is-contracts">
            <input type="hidden" name="scm_tab" value="gestiones_cobro">
            <input type="hidden" name="scmgc_view" value="contratos">
            <input type="hidden" name="scmgc_contratos_page" value="1">
            <input type="hidden" name="scmgc_contratos_lista" value="<?php echo esc_attr((string) ($contractApplied['list'] ?? '')); ?>" data-scm-contracts-list-token>
            <label class="scm-gc-field is-search"><span>Buscar contrato</span><input id="scmgc_contratos_buscar" name="scmgc_contratos_buscar" type="search" value="<?php echo esc_attr((string) ($contractApplied['search'] ?? '')); ?>" placeholder="Arrendatario, documento, contrato, inmueble, celular o propietario"></label>
            <label class="scm-gc-field"><span>Estado de saldo</span><select id="scmgc_contratos_estado" name="scmgc_contratos_estado">
              <?php foreach (['' => 'Todos', 'deuda' => 'Con deuda', 'al_dia' => 'Al día', 'saldo_favor' => 'Saldo a favor', 'sin_dato' => 'Sin dato 1380'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected((string) ($contractApplied['status'] ?? ''), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
            </select></label>
            <label class="scm-gc-field"><span>Etapa</span><select id="scmgc_contratos_etapa" name="scmgc_contratos_etapa">
              <?php foreach (['' => 'Todas', 'normal' => 'Cobro normal', 'prejuridico' => 'Prejurídico', 'siniestro' => 'Siniestro'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected((string) ($contractApplied['stage'] ?? ''), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
            </select></label>
            <div class="scm-gc-filter-actions">
              <button type="submit" class="scm-gc-btn is-navy"><?php echo $this->collection_gc_icon('filter_alt'); ?>Filtrar contratos</button>
              <a class="scm-gc-btn" href="?scm_tab=gestiones_cobro&amp;scmgc_view=contratos&amp;scmgc_contratos_buscar=&amp;scmgc_contratos_estado=&amp;scmgc_contratos_etapa=&amp;scmgc_contratos_lista=&amp;scmgc_contratos_page=1" data-scm-collection-log-clear>Limpiar</a>
              <button type="button" class="scm-gc-btn" data-scm-contracts-excel-pick title="Sube un Excel con columnas de cédula/NIT o inmueble (ej. facturación) para seleccionar esos contratos"><?php echo $this->collection_gc_icon('upload_file'); ?>Seleccionar desde Excel</button>
            </div>
          </form>
          <form class="scm-gc-excel-form" data-scm-contracts-excel-form hidden><input type="file" name="file" accept=".xls,.xlsx,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" data-scm-contracts-excel-file></form>
          <?php if ($contractList !== null) { echo $this->render_collection_contract_list_banner($contractList, (int) ($contractPagination['total'] ?? 0)); } ?>

          <?php if ($contractRows === []): ?>
            <?php echo $this->render_collection_gc_empty('Sin contratos para mostrar', 'No hay contratos activos con los filtros actuales.'); ?>
          <?php else: ?>
            <?php echo $this->render_collection_portfolio_bulk_toolbar('contratos', (int) ($contractPagination['total'] ?? 0)); ?>
            <div class="scm-gc-table-wrap">
              <table class="scm-gc-table">
                <thead>
                  <tr>
                    <th class="is-check"><input type="checkbox" data-scm-portfolio-bulk-check-all aria-label="Seleccionar contratos visibles"></th>
                    <th>Estado</th>
                    <th>Arrendatario</th>
                    <th>Contrato</th>
                    <th>Inmueble</th>
                    <th class="is-num">Saldo 1380</th>
                    <th>Etapa</th>
                    <th>&Uacute;ltima acci&oacute;n</th>
                    <th>Acciones</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($contractRows as $row):
                    $rowStatus = (string) ($row['status'] ?? 'sin_dato');
                    $rowStage = (string) ($row['collection_stage'] ?? 'normal');
                    $balance = $row['balance'] !== null ? (float) $row['balance'] : null;
                    $portfolioId = (int) ($row['id'] ?? 0);
                    $contractTenantId = (int) ($row['tenant_id'] ?? 0);
                    $contractId = (int) ($row['contract_id'] ?? 0);
                    $canManageContract = $contractId > 0;
                    $canCollect = $portfolioId > 0 && $rowStatus === 'deuda';
                  ?>
                    <tr>
                      <td class="is-check"><input type="checkbox" data-scm-portfolio-bulk-check data-portfolio-id="<?php echo esc_attr((string) $portfolioId); ?>" data-tenant-id="<?php echo esc_attr((string) $contractTenantId); ?>" data-contract-id="<?php echo esc_attr((string) $contractId); ?>" data-can-manage="<?php echo $canManageContract ? '1' : '0'; ?>" data-can-collect="<?php echo $canCollect ? '1' : '0'; ?>" aria-label="Seleccionar contrato <?php echo esc_attr((string) (($row['contract_number'] ?? '') ?: $contractId)); ?>"<?php echo $canManageContract ? '' : ' disabled'; ?>></td>
                      <td><?php echo $this->collection_gc_status_chip($rowStatus); ?></td>
                      <td class="is-person"><strong><?php echo esc_html((string) (($row['tenant_name'] ?? '') ?: 'Sin nombre en plataforma')); ?></strong><small><?php echo esc_html((string) (($row['tenant_document'] ?? '') ?: '-')); ?> &middot; <?php echo esc_html((string) (($row['tenant_phone'] ?? '') ?: 'Sin celular')); ?></small></td>
                      <td><span class="scm-gc-code"><?php echo esc_html((string) (($row['contract_number'] ?? '') ?: '-')); ?></span></td>
                      <td class="is-property"><strong><?php echo esc_html((string) (($row['property_code'] ?? '') ?: '-')); ?></strong><small><?php echo esc_html((string) (($row['property_address'] ?? '') ?: 'Sin dirección')); ?></small></td>
                      <td class="is-num is-money"><?php echo $balance === null ? '<span class="scm-gc-muted-note">Sin cruce</span>' : esc_html($this->collection_money($balance)); ?></td>
                      <td><?php echo $this->collection_gc_stage_chip($rowStage); ?></td>
                      <td class="is-last"><?php echo esc_html($this->collection_portfolio_action_label((string) ($row['last_action_type'] ?? ''))); ?><small><?php echo esc_html($this->format_collection_management_date($row['last_action_at'] ?? '')); ?></small></td>
                      <td class="is-actions"><?php echo $this->render_collection_portfolio_row_actions($row, $portfolioId, $canCollect, $rowStage, true); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php echo $this->render_collection_contracts_pagination($contractPagination, $contractApplied); ?>
          <?php endif; ?>
        </section>
      </section>

      <section id="scm-portfolio-panel-historial" class="scm-gc-view" role="tabpanel" aria-labelledby="scm-portfolio-tab-historial" data-scm-portfolio-panel="historial"<?php echo $activeView === 'historial' ? '' : ' hidden'; ?>>
        <section class="scm-gc-card scm-gc-table-card">
          <div class="scm-gc-section-head"><div><span class="scm-gc-kicker">Trazabilidad</span><h4>Historial de gestiones de cobro</h4><p>Todos los registros operativos y sus notificaciones, ya centralizados en este m&oacute;dulo.</p></div><span class="scm-gc-count"><strong><?php echo esc_html((string) ((int) ($pagination['total'] ?? 0))); ?></strong> gestiones</span></div>
          <form method="get" autocomplete="off" data-scm-collection-log-form class="scm-gc-filters is-history">
            <input type="hidden" name="scm_tab" value="gestiones_cobro"><input type="hidden" name="scmgc_view" value="historial"><input type="hidden" name="scmgc_page" value="1">
            <label class="scm-gc-field"><span>Fecha desde</span><input id="scmgc_fecha_desde" name="scmgc_fecha_desde" type="date" value="<?php echo esc_attr($dateFrom); ?>"></label>
            <label class="scm-gc-field"><span>Fecha hasta</span><input id="scmgc_fecha_hasta" name="scmgc_fecha_hasta" type="date" value="<?php echo esc_attr($dateTo); ?>"></label>
            <label class="scm-gc-field"><span>Concepto</span><select id="scmgc_tipo" name="scmgc_tipo"><option value="">Todos</option><?php foreach ($types as $typeOption): ?><option value="<?php echo esc_attr($typeOption); ?>" <?php selected($currentType, $typeOption); ?>><?php echo esc_html($this->collection_management_type_label($typeOption)); ?></option><?php endforeach; ?></select></label>
            <label class="scm-gc-field"><span>Contrato</span><input id="scmgc_contrato" name="scmgc_contrato" type="search" value="<?php echo esc_attr($currentContract); ?>" placeholder="N&uacute;mero de contrato"></label>
            <label class="scm-gc-field"><span>Inmueble SIMI</span><input id="scmgc_inmueble" name="scmgc_inmueble" type="search" value="<?php echo esc_attr($currentProperty); ?>" placeholder="C&oacute;digo SIMI o direcci&oacute;n"></label>
            <label class="scm-gc-field"><span>Arrendatario</span><input id="scmgc_arrendatario" name="scmgc_arrendatario" type="search" value="<?php echo esc_attr($currentTenant); ?>" placeholder="Nombre del arrendatario"></label>
            <div class="scm-gc-filter-actions"><button type="submit" class="scm-gc-btn is-navy"><?php echo $this->collection_gc_icon('filter_alt'); ?>Filtrar historial</button><a class="scm-gc-btn" href="?scm_tab=gestiones_cobro&amp;scmgc_view=historial&amp;scmgc_fecha_desde=&amp;scmgc_fecha_hasta=&amp;scmgc_tipo=&amp;scmgc_contrato=&amp;scmgc_inmueble=&amp;scmgc_arrendatario=&amp;scmgc_page=1" data-scm-collection-log-clear>Limpiar</a></div>
          </form>
          <?php if ($rows === []): ?>
            <?php echo $this->render_collection_gc_empty('Sin gestiones registradas', 'No hay registros con los filtros actuales.'); ?>
          <?php else: ?>
            <div class="scm-gc-table-wrap"><table class="scm-gc-table"><thead><tr><th>Fecha</th><th>Contrato</th><th>Inmueble</th><th>Arrendatario</th><th>Concepto</th><th>Realizado por</th><th>Observaci&oacute;n</th><th>Mensajes</th></tr></thead><tbody>
            <?php foreach ($rows as $row): ?><tr><td class="is-nowrap"><?php echo esc_html($this->format_collection_management_date($row['fecha_raw'] ?? '')); ?></td><td><span class="scm-gc-code"><?php echo esc_html((string) (($row['contrato'] ?? '') ?: '-')); ?></span></td><td><?php echo esc_html((string) (($row['inmueble'] ?? '') ?: '-')); ?></td><td class="is-person"><strong><?php echo esc_html((string) (($row['arrendatario'] ?? '') ?: '-')); ?></strong></td><td><span class="scm-gc-chip is-indigo"><?php echo esc_html($this->collection_management_type_label((string) ($row['tipo_gestion'] ?? ''))); ?></span></td><td><?php echo esc_html((string) (($row['realizado_por'] ?? '') ?: '-')); ?></td><td class="is-note"><?php echo esc_html((string) (($row['observacion'] ?? '') ?: '-')); ?></td><td><button type="button" class="scm-gc-action" data-scm-collection-queue="<?php echo esc_attr((string) ((int) ($row['id'] ?? 0))); ?>"><?php echo $this->collection_gc_icon('forum'); ?>Ver</button></td></tr><?php endforeach; ?>
            </tbody></table></div><?php echo $this->render_collection_management_pagination($pagination, $applied); ?>
          <?php endif; ?>
        </section>
      </section>

      <section id="scm-portfolio-panel-cola" class="scm-gc-view" role="tabpanel" aria-labelledby="scm-portfolio-tab-cola" data-scm-portfolio-panel="cola"<?php echo $activeView === 'cola' ? '' : ' hidden'; ?>>
        <section class="scm-gc-card scm-gc-table-card">
          <div class="scm-gc-section-head">
            <div><span class="scm-gc-kicker">Trazabilidad</span><h4>Cola de notificaciones de cartera</h4><p>Revisa los correos, WhatsApp y SMS generados desde Gestiones de cobro sin salir del m&oacute;dulo.</p></div>
            <button type="submit" class="scm-gc-btn" form="scmgc-queue-filters"><?php echo $this->collection_gc_icon('refresh'); ?>Actualizar cola</button>
          </div>
          <div class="scm-gc-queue-stats">
            <?php foreach ([['Total', 'total', 'is-navy'], ['Pendientes', 'pending', 'is-warning'], ['Procesando', 'processing', 'is-indigo'], ['Enviadas', 'sent', 'is-success'], ['Fallidas', 'failed', 'is-danger']] as $metric): ?>
              <article class="<?php echo esc_attr($metric[2]); ?>"><span><?php echo esc_html($metric[0]); ?></span><strong><?php echo esc_html((string) ((int) ($queueStats[$metric[1]] ?? 0))); ?></strong></article>
            <?php endforeach; ?>
          </div>
          <form method="get" autocomplete="off" id="scmgc-queue-filters" data-scm-collection-log-form class="scm-gc-filters is-queue">
            <input type="hidden" name="scm_tab" value="gestiones_cobro">
            <input type="hidden" name="scmgc_view" value="cola">
            <input type="hidden" name="scmgc_queue_page" value="1">
            <label class="scm-gc-field"><span>Desde</span><input id="scmgc_queue_fecha_desde" name="scmgc_queue_fecha_desde" type="date" value="<?php echo esc_attr((string) ($queueApplied['date_from'] ?? '')); ?>"></label>
            <label class="scm-gc-field"><span>Hasta</span><input id="scmgc_queue_fecha_hasta" name="scmgc_queue_fecha_hasta" type="date" value="<?php echo esc_attr((string) ($queueApplied['date_to'] ?? '')); ?>"></label>
            <label class="scm-gc-field"><span>Estado</span><select id="scmgc_queue_estado" name="scmgc_queue_estado">
              <?php foreach (['' => 'Todos', 'pending' => 'Pendiente', 'processing' => 'Procesando', 'sent' => 'Enviada', 'failed' => 'Fallida', 'cancelled' => 'Cancelada'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected((string) ($queueApplied['status'] ?? ''), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
            </select></label>
            <label class="scm-gc-field"><span>Canal</span><select id="scmgc_queue_canal" name="scmgc_queue_canal">
              <?php foreach (['' => 'Todos', 'email' => 'Email', 'whatsapp' => 'WhatsApp', 'sms' => 'SMS'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected((string) ($queueApplied['channel'] ?? ''), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
            </select></label>
            <label class="scm-gc-field"><span>Destinatario</span><select id="scmgc_queue_tipo" name="scmgc_queue_tipo">
              <?php foreach (['' => 'Todos', 'arrendatarios_activos' => 'Arrendatarios', 'codeudores' => 'Codeudores', 'funcionarios' => 'Funcionarios'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected((string) ($queueApplied['type'] ?? ''), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
            </select></label>
            <label class="scm-gc-field"><span>Plantilla</span><input id="scmgc_queue_plantilla" name="scmgc_queue_plantilla" type="search" value="<?php echo esc_attr((string) ($queueApplied['template'] ?? '')); ?>" placeholder="Nombre técnico"></label>
            <label class="scm-gc-field is-search"><span>Buscar</span><input id="scmgc_queue_buscar" name="scmgc_queue_buscar" type="search" value="<?php echo esc_attr((string) ($queueApplied['q'] ?? '')); ?>" placeholder="Nombre, destino, asunto, error o lote"></label>
            <div class="scm-gc-filter-actions">
              <button type="submit" class="scm-gc-btn is-navy"><?php echo $this->collection_gc_icon('search'); ?>Consultar cola</button>
              <a class="scm-gc-btn" href="?scm_tab=gestiones_cobro&amp;scmgc_view=cola&amp;scmgc_queue_page=1" data-scm-collection-log-clear>Limpiar</a>
            </div>
          </form>
          <?php if ($queueRows === []): ?>
            <?php echo $this->render_collection_gc_empty('Sin notificaciones de cartera', 'No hay mensajes con los filtros actuales.'); ?>
          <?php else: ?>
            <div class="scm-gc-table-wrap">
              <table class="scm-gc-table">
                <thead><tr><th>ID</th><th>Fecha</th><th>Estado</th><th>Canal</th><th>Destinatario</th><th>Plantilla</th><th>Lote</th><th class="is-num">Intentos</th><th>Detalle</th><th>Mensaje</th></tr></thead>
                <tbody>
                  <?php foreach ($queueRows as $queueRow): ?>
                    <?php
                      $queueStatusKey = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($queueRow['status_key'] ?? $queueRow['status'] ?? 'other'));
                      $queueStatusKey = is_string($queueStatusKey) && $queueStatusKey !== '' ? $queueStatusKey : 'other';
                      $queueStatusTone = ['pending' => 'is-warning', 'processing' => 'is-indigo', 'sent' => 'is-success', 'failed' => 'is-danger'][$queueStatusKey] ?? 'is-muted';
                    ?>
                    <tr>
                      <td><strong>#<?php echo esc_html((string) ((int) ($queueRow['id'] ?? 0))); ?></strong></td>
                      <td class="is-nowrap"><?php echo esc_html($this->format_collection_management_date($queueRow['created_at'] ?? '')); ?><small><?php echo trim((string) ($queueRow['sent_at'] ?? '')) !== '' ? 'Enviada: ' . esc_html($this->format_collection_management_date($queueRow['sent_at'] ?? '')) : ''; ?></small></td>
                      <td><span class="scm-gc-chip <?php echo esc_attr($queueStatusTone); ?>"><?php echo esc_html((string) ($queueRow['status_label'] ?? $queueRow['status'] ?? '-')); ?></span></td>
                      <td><?php echo esc_html((string) ($queueRow['channel_label'] ?? $queueRow['channel'] ?? '-')); ?><small><?php echo esc_html((string) ($queueRow['provider'] ?? '')); ?></small></td>
                      <td class="is-person"><strong><?php echo esc_html((string) (($queueRow['destination_name'] ?? '') ?: '-')); ?></strong><small><?php echo esc_html((string) (($queueRow['destination'] ?? '') ?: '-')); ?><?php echo trim((string) ($queueRow['recipient_role_label'] ?? '')) !== '' ? ' · ' . esc_html((string) ($queueRow['recipient_role_label'] ?? '')) : ''; ?></small></td>
                      <td><code class="scm-gc-code"><?php echo esc_html((string) (($queueRow['template_name'] ?? '') ?: '-')); ?></code><small><?php echo esc_html((string) (($queueRow['type_label'] ?? '') ?: 'Cartera')); ?></small></td>
                      <td><code class="scm-gc-code"><?php echo esc_html((string) (($queueRow['batch_id'] ?? '') ?: '-')); ?></code></td>
                      <td class="is-num"><?php echo esc_html((string) ((int) ($queueRow['attempts'] ?? 0))); ?>/<?php echo esc_html((string) ((int) ($queueRow['max_attempts'] ?? 0))); ?></td>
                      <td class="is-note"><strong><?php echo esc_html((string) (($queueRow['subject'] ?? '') ?: 'Mensaje de cartera')); ?></strong><small><?php echo esc_html(mb_substr(trim((string) (($queueRow['last_error'] ?? '') ?: ($queueRow['message_text'] ?? ''))), 0, 160, 'UTF-8')); ?></small></td>
                      <td><button type="button" class="scm-gc-action is-primary" data-scm-collection-queue-message="<?php echo esc_attr((string) ((int) ($queueRow['id'] ?? 0))); ?>" title="Ver el mensaje tal como se envía al destinatario"><?php echo $this->collection_gc_icon('visibility'); ?>Ver mensaje</button></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <?php echo $this->render_collection_queue_pagination($queuePagination, $queueApplied); ?>
          <?php endif; ?>
        </section>
      </section>

      <?php echo $this->render_collection_management_modal(); ?>
      <?php echo $this->render_collection_letter_preview_modal(); ?>
      <?php echo $this->render_collection_report_drilldown_modal(); ?>
      <?php echo $this->render_collection_portfolio_timeline_modal(); ?>
      <?php echo $this->render_collection_queue_message_modal(); ?>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function render_collection_management_shell(): string
  {
    return '<div class="scm-collection-log" data-scm-collection-log data-scm-collection-log-loaded="0">'
      . '<div class="scm-admin-notif-empty" role="status" aria-live="polite">'
      . '<strong>Gestiones de cobro listas para consultar</strong>'
      . '<span>Abre esta sección para cargar el reporte.</span>'
      . '</div></div>';
  }

  private function render_collection_management_modal(): string
  {
    ob_start();
?>
    <div class="scm-admin-notif-modal scm-gc-modal" data-scm-portfolio-management-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-portfolio-management-title">
      <div class="scm-admin-notif-modal-backdrop" data-scm-portfolio-management-close aria-hidden="true"></div>
      <section class="scm-gc-modal-panel is-md">
        <header class="scm-gc-modal-head">
          <span class="scm-gc-modal-icon"><?php echo $this->collection_gc_icon('support_agent'); ?></span>
          <div><span class="scm-gc-kicker">Cobranza</span><h4 id="scm-portfolio-management-title">Registrar gesti&oacute;n de cobro</h4><p data-scm-portfolio-management-context>Selecciona un contrato de la cartera.</p></div>
          <button type="button" class="scm-gc-modal-close" data-scm-portfolio-management-close aria-label="Cerrar"><?php echo $this->collection_gc_icon('close'); ?></button>
        </header>
        <form class="scm-gc-modal-body scm-gc-modal-form" data-scm-portfolio-management-form autocomplete="off">
          <input type="hidden" name="type" value="arrendatarios_activos">
          <input type="hidden" name="portfolio_id" value="">
          <input type="hidden" name="ids[]" value="">
          <input type="hidden" name="contract_ids[]" value="">
          <label class="scm-gc-field"><span>Concepto</span><select id="scm-portfolio-management-type" name="tipo_gestion_cobro"><option value="Canon">Canon</option><option value="Administracion">Administraci&oacute;n</option><option value="Servicios publicos">Servicios p&uacute;blicos</option></select></label>
          <label class="scm-gc-field"><span>Observaci&oacute;n <b aria-hidden="true">*</b></span><textarea id="scm-portfolio-management-observation" name="observacion" rows="5" maxlength="2000" required aria-describedby="scm-portfolio-management-observation-help" placeholder="Ejemplo: Se llam&oacute; al arrendatario. Se comprometi&oacute; a pagar el 30/08 y enviar el soporte por WhatsApp."></textarea><small id="scm-portfolio-management-observation-help">Describe el contacto, el compromiso y el siguiente paso. Esta nota quedar&aacute; en el historial.</small></label>
          <div class="scm-gc-notify-box">
            <div><strong><?php echo $this->collection_gc_icon('notifications_active'); ?>Notificar al guardar</strong><span>Opcional. Usa la plantilla de gesti&oacute;n de cobro para el arrendatario y los codeudores seleccionados.</span></div>
            <div class="scm-gc-channel-group" role="group" aria-label="Canales de notificaci&oacute;n">
              <label class="scm-gc-channel"><input type="checkbox" name="notify_channels[]" value="whatsapp" checked><span>WhatsApp</span></label>
              <label class="scm-gc-channel"><input type="checkbox" name="notify_channels[]" value="email" checked><span>Email</span></label>
              <label class="scm-gc-channel"><input type="checkbox" name="notify_channels[]" value="sms"><span>SMS</span></label>
            </div>
          </div>
          <div class="scm-gc-msg-preview" role="region" aria-label="Vista previa del mensaje">
            <span>Vista previa del mensaje</span>
            <div class="scm-gc-bubble" data-scm-management-preview></div>
            <small data-scm-management-preview-note>El email lleva este mismo texto con el formato de correo.</small>
          </div>
          <div class="scm-gc-codeudores" data-scm-portfolio-codeudores hidden><div><strong>Codeudores</strong><span>Selecciona qui&eacute;nes tambi&eacute;n recibir&aacute;n la notificaci&oacute;n.</span></div><div class="scm-gc-codeudores-list" data-scm-portfolio-codeudores-list></div></div>
          <p class="scm-gc-result" data-scm-portfolio-management-result aria-live="polite"></p>
          <footer class="scm-gc-modal-foot">
            <button type="button" class="scm-gc-btn" data-scm-portfolio-management-close>Cancelar</button>
            <button type="submit" class="scm-gc-btn is-navy"><span class="scm-gc-spinner" aria-hidden="true"></span><?php echo $this->collection_gc_icon('save'); ?>Guardar gesti&oacute;n</button>
          </footer>
        </form>
      </section>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function render_collection_letter_preview_modal(): string
  {
    ob_start();
?>
    <div class="scm-admin-notif-modal scm-gc-modal" data-scm-portfolio-letter-preview-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-portfolio-letter-preview-title">
      <div class="scm-admin-notif-modal-backdrop" data-scm-portfolio-letter-preview-close aria-hidden="true"></div>
      <section class="scm-gc-modal-panel is-lg">
        <header class="scm-gc-modal-head">
          <span class="scm-gc-modal-icon"><?php echo $this->collection_gc_icon('gavel'); ?></span>
          <div><span class="scm-gc-kicker">Vista previa</span><h4 id="scm-portfolio-letter-preview-title" data-scm-portfolio-letter-preview-title>Carta prejur&iacute;dica</h4><p data-scm-portfolio-letter-preview-context>Revisa el documento antes de registrarlo o enviarlo.</p></div>
          <button type="button" class="scm-gc-modal-close" data-scm-portfolio-letter-preview-close aria-label="Cerrar vista previa"><?php echo $this->collection_gc_icon('close'); ?></button>
        </header>
        <div class="scm-gc-modal-body">
          <div class="scm-gc-callout"><?php echo $this->collection_gc_icon('info'); ?><div><strong>La vista previa no cambia la etapa ni env&iacute;a mensajes.</strong><span>Al descargar se registra la carta prejur&iacute;dica y su etapa. Al enviar tambi&eacute;n se encola el correo para el arrendatario.</span></div></div>
          <div class="scm-gc-pdf-frame"><iframe src="about:blank" title="Vista previa de la carta en PDF" data-scm-portfolio-letter-preview-frame></iframe></div>
        </div>
        <footer class="scm-gc-modal-foot">
          <button type="button" class="scm-gc-btn" data-scm-portfolio-letter-preview-close>Cerrar</button>
          <button type="button" class="scm-gc-btn" data-scm-portfolio-letter-preview-download><?php echo $this->collection_gc_icon('download'); ?>Descargar y registrar</button>
          <button type="button" class="scm-gc-btn is-primary" data-scm-portfolio-letter-preview-send><?php echo $this->collection_gc_icon('send'); ?>Enviar y registrar</button>
        </footer>
      </section>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function render_collection_report_drilldown_modal(): string
  {
    ob_start();
?>
    <div class="scm-admin-notif-modal scm-gc-modal" data-scm-portfolio-report-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-portfolio-report-detail-title">
      <div class="scm-admin-notif-modal-backdrop" data-scm-portfolio-report-close aria-hidden="true"></div>
      <section class="scm-gc-modal-panel is-xl">
        <header class="scm-gc-modal-head">
          <span class="scm-gc-modal-icon"><?php echo $this->collection_gc_icon('monitoring'); ?></span>
          <div><span class="scm-gc-kicker">Detalle del informe</span><h4 id="scm-portfolio-report-detail-title" data-scm-portfolio-report-title>Grupo de cartera</h4><p data-scm-portfolio-report-subtitle>Contratos incluidos en este indicador.</p></div>
          <button type="button" class="scm-gc-modal-close" data-scm-portfolio-report-close aria-label="Cerrar detalle"><?php echo $this->collection_gc_icon('close'); ?></button>
        </header>
        <div class="scm-gc-modal-toolbar">
          <span class="scm-gc-count" data-scm-portfolio-report-count>0 contratos</span>
          <label class="scm-gc-field is-inline"><span class="sr-only">Buscar</span><input type="search" data-scm-portfolio-report-search placeholder="Nombre, contrato, inmueble o saldo"></label>
          <button type="button" class="scm-gc-btn" data-scm-portfolio-report-search-clear>Limpiar</button>
        </div>
        <div class="scm-gc-modal-body">
          <div class="scm-gc-table-wrap" data-scm-portfolio-report-body></div>
        </div>
      </section>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function render_collection_portfolio_timeline_modal(): string
  {
    ob_start();
?>
    <div class="scm-admin-notif-modal scm-gc-modal" data-scm-portfolio-timeline-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-portfolio-timeline-title">
      <div class="scm-admin-notif-modal-backdrop" data-scm-portfolio-timeline-close aria-hidden="true"></div>
      <section class="scm-gc-modal-panel is-lg">
        <header class="scm-gc-modal-head">
          <span class="scm-gc-modal-icon"><?php echo $this->collection_gc_icon('timeline'); ?></span>
          <div><span class="scm-gc-kicker">Trazabilidad</span><h4 id="scm-portfolio-timeline-title" data-scm-portfolio-timeline-title>Contrato de arrendamiento</h4><p data-scm-portfolio-timeline-subtitle>Movimientos de cartera, gestiones registradas y reportes del inmueble asociados.</p></div>
          <button type="button" class="scm-gc-modal-close" data-scm-portfolio-timeline-close aria-label="Cerrar trazabilidad"><?php echo $this->collection_gc_icon('close'); ?></button>
        </header>
        <div class="scm-gc-modal-body">
          <div class="scm-gc-timeline-summary" data-scm-portfolio-timeline-summary aria-live="polite"></div>
          <div class="scm-gc-timeline" data-scm-portfolio-timeline-body aria-live="polite">
            <?php echo $this->render_collection_gc_empty('Selecciona un contrato', 'Aquí verás la trazabilidad de cartera.'); ?>
          </div>
        </div>
      </section>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function render_collection_queue_message_modal(): string
  {
    ob_start();
?>
    <div class="scm-admin-notif-modal scm-gc-modal" data-scm-collection-queue-message-modal hidden role="dialog" aria-modal="true" aria-labelledby="scm-collection-queue-message-title">
      <div class="scm-admin-notif-modal-backdrop" data-scm-collection-queue-message-close aria-hidden="true"></div>
      <section class="scm-gc-modal-panel is-lg">
        <header class="scm-gc-modal-head">
          <span class="scm-gc-modal-icon"><?php echo $this->collection_gc_icon('mail'); ?></span>
          <div><span class="scm-gc-kicker">Cola de notificaciones</span><h4 id="scm-collection-queue-message-title" data-scm-collection-queue-message-title>Mensaje de cartera</h4><p data-scm-collection-queue-message-subtitle>Vista del mensaje tal como lo recibe el destinatario.</p></div>
          <button type="button" class="scm-gc-modal-close" data-scm-collection-queue-message-close aria-label="Cerrar mensaje"><?php echo $this->collection_gc_icon('close'); ?></button>
        </header>
        <div class="scm-gc-modal-body" data-scm-collection-queue-message-body aria-live="polite"></div>
      </section>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,array<string,mixed>> $groups @return array<string,array<string,mixed>> */
  private function collection_report_drilldown_payload(array $groups): array
  {
    $payload = [];
    foreach ($groups as $key => $group) {
      $rows = [];
      foreach ((array) ($group['rows'] ?? []) as $row) {
        if (!is_array($row)) {
          continue;
        }
        $balance = array_key_exists('balance', $row) && $row['balance'] !== null ? (float) $row['balance'] : null;
        $rows[] = [
          'tenant' => (string) (($row['tenant_name'] ?? '') ?: 'Sin nombre'),
          'document' => (string) (($row['tenant_document'] ?? '') ?: '-'),
          'phone' => (string) (($row['tenant_phone'] ?? '') ?: ''),
          'email' => (string) (($row['tenant_email'] ?? '') ?: ''),
          'contract' => (string) (($row['contract_number'] ?? '') ?: '-'),
          'property' => (string) (($row['property_code'] ?? '') ?: '-'),
          'address' => (string) (($row['property_address'] ?? '') ?: ''),
          'landlord' => (string) (($row['landlord_name'] ?? '') ?: ''),
          'balance' => $balance,
          'balance_label' => $balance === null ? '-' : $this->collection_money($balance),
          'status' => (string) ($row['status'] ?? ''),
          'status_label' => $this->collection_portfolio_status_label((string) ($row['status'] ?? '')),
          'stage' => (string) ($row['collection_stage'] ?? ''),
          'stage_label' => $this->collection_portfolio_stage_label((string) ($row['collection_stage'] ?? '')),
          'last_action' => $this->collection_portfolio_action_label((string) ($row['last_action_type'] ?? '')),
          'last_action_at' => $this->format_collection_management_date($row['last_action_at'] ?? ''),
        ];
      }
      $payload[(string) $key] = [
        'title' => (string) ($group['title'] ?? 'Grupo de cartera'),
        'subtitle' => (string) ($group['subtitle'] ?? ''),
        'count' => (int) ($group['count'] ?? count($rows)),
        'rows' => $rows,
      ];
    }
    return $payload;
  }

  /** @param array<int,array<string,mixed>> $rows @return array<string,mixed> */
  private function collection_management_report_drilldown_payload(string $typeLabel, array $rows, int $total): array
  {
    $cleanRows = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $cleanRows[] = [
        'kind' => 'management',
        'date' => $this->format_collection_management_date($row['fecha_raw'] ?? ''),
        'tenant' => (string) (($row['arrendatario'] ?? '') ?: 'Sin nombre'),
        'contract' => (string) (($row['contrato'] ?? '') ?: '-'),
        'property' => (string) (($row['inmueble'] ?? '') ?: '-'),
        'address' => (string) (($row['direccion'] ?? '') ?: ''),
        'landlord' => (string) (($row['propietario'] ?? '') ?: ''),
        'concept' => $this->collection_management_type_label((string) ($row['tipo_gestion'] ?? $typeLabel)),
        'observation' => (string) (($row['observacion'] ?? '') ?: '-'),
        'performed_by' => (string) (($row['realizado_por'] ?? '') ?: '-'),
        'role' => (string) (($row['cargo'] ?? '') ?: ''),
      ];
    }
    return [
      'kind' => 'management',
      'title' => 'Gestiones de ' . $this->collection_management_type_label($typeLabel),
      'subtitle' => 'Últimas ' . count($cleanRows) . ' gestiones registradas para este concepto. Total histórico: ' . $total . '.',
      'count' => $total,
      'rows' => $cleanRows,
    ];
  }

  private function render_collection_report_drilldown_button(string $group, string $label): string
  {
    return '<button type="button" class="scm-gc-detail-btn" data-scm-portfolio-report-group="' . esc_attr($group) . '">' . esc_html($label) . '</button>';
  }

  private function collection_report_concept_group_key(string $typeLabel): string
  {
    $label = $this->collection_management_type_label($typeLabel);
    if (function_exists('remove_accents')) {
      $label = \remove_accents($label);
    } else {
      $label = strtr($label, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
      ]);
    }
    $key = sanitize_key($label);
    return 'gestion_concepto_' . ($key !== '' ? $key : 'sin_tipo');
  }

  private function collection_money(mixed $value): string
  {
    return '$' . number_format((float) $value, 0, ',', '.');
  }

  private function collection_date(string $value): string
  {
    $timestamp = strtotime($value);
    return $timestamp === false ? '-' : date('d/m/Y', $timestamp);
  }

  /** @param array<string,mixed> $list */
  private function render_collection_contract_list_banner(array $list, int $visible): string
  {
    $clearHref = '?scm_tab=gestiones_cobro&amp;scmgc_view=contratos&amp;scmgc_contratos_buscar=&amp;scmgc_contratos_estado=&amp;scmgc_contratos_etapa=&amp;scmgc_contratos_lista=&amp;scmgc_contratos_page=1';
    if (!empty($list['expired'])) {
      return '<div class="scm-gc-excel-banner is-expired" role="status">'
        . $this->collection_gc_icon('history_toggle_off')
        . '<div><strong>La lista cargada desde Excel venció</strong><span>Vuelve a subir el archivo para seleccionar sus contratos.</span></div>'
        . '<a class="scm-gc-action" href="' . $clearHref . '" data-scm-collection-log-clear>' . $this->collection_gc_icon('close') . 'Quitar lista</a></div>';
    }
    $unmatched = array_values(array_filter((array) ($list['unmatched'] ?? []), 'is_array'));
    $unmatchedCount = (int) ($list['unmatched_count'] ?? count($unmatched));
    ob_start();
?>
    <div class="scm-gc-excel-banner" role="status">
      <?php echo $this->collection_gc_icon('table_view'); ?>
      <div>
        <strong>Lista desde Excel: <?php echo esc_html((string) ($list['file_name'] ?? 'archivo')); ?></strong>
        <span><?php echo esc_html((string) ((int) ($list['matched_entries'] ?? 0))); ?> de <?php echo esc_html((string) ((int) ($list['entries'] ?? 0))); ?> fila(s) del archivo cruzaron con <?php echo esc_html((string) ((int) ($list['contracts'] ?? 0))); ?> contrato(s) activo(s)<?php echo $visible !== (int) ($list['contracts'] ?? 0) ? ' &middot; ' . esc_html((string) $visible) . ' con los filtros actuales' : ''; ?>. Cruce por c&eacute;dula/NIT del arrendatario y, si no aparece, por c&oacute;digo de inmueble.</span>
        <?php if ($unmatchedCount > 0): ?>
          <details class="scm-gc-excel-unmatched">
            <summary><?php echo esc_html((string) $unmatchedCount); ?> fila(s) sin contrato activo</summary>
            <ul>
              <?php foreach ($unmatched as $entry): ?>
                <li><strong><?php echo esc_html((string) (($entry['name'] ?? '') ?: 'Sin nombre')); ?></strong> <small>Doc. <?php echo esc_html((string) (($entry['document'] ?? '') ?: '-')); ?> &middot; Inmueble <?php echo esc_html((string) (($entry['property'] ?? '') ?: '-')); ?></small></li>
              <?php endforeach; ?>
              <?php if ($unmatchedCount > count($unmatched)): ?><li><small>&hellip; y <?php echo esc_html((string) ($unmatchedCount - count($unmatched))); ?> m&aacute;s.</small></li><?php endif; ?>
            </ul>
          </details>
        <?php endif; ?>
      </div>
      <a class="scm-gc-action" href="<?php echo $clearHref; ?>" data-scm-collection-log-clear><?php echo $this->collection_gc_icon('close'); ?>Quitar lista</a>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function render_collection_portfolio_bulk_toolbar(string $scope, int $total = 0): string
  {
    $scopeLabel = $scope === 'contratos' ? 'contratos visibles' : 'registros visibles';
    ob_start();
?>
    <div class="scm-gc-bulkbar" data-scm-portfolio-bulkbar data-scm-bulk-scope="<?php echo esc_attr($scope); ?>" data-scm-bulk-total="<?php echo esc_attr((string) max(0, $total)); ?>">
      <div class="scm-gc-bulkbar-info">
        <strong><?php echo $this->collection_gc_icon('checklist'); ?>Acciones en lote</strong>
        <span data-scm-portfolio-bulk-count>0 <?php echo esc_html($scopeLabel); ?> seleccionados</span>
        <small data-scm-portfolio-bulk-all-note hidden>Se usar&aacute;n los resultados del filtro guardado; puedes buscar o paginar para desmarcar excepciones.</small>
      </div>
      <div class="scm-gc-bulkbar-actions" role="group" aria-label="Acciones en lote de cartera">
        <button type="button" class="scm-gc-action" data-scm-portfolio-bulk-all><?php echo $this->collection_gc_icon('select_all'); ?>Usar todos los filtrados</button>
        <button type="button" class="scm-gc-action" data-scm-portfolio-bulk-clear hidden><?php echo $this->collection_gc_icon('deselect'); ?>Volver a selecci&oacute;n visible</button>
        <button type="button" class="scm-gc-action is-reset" data-scm-portfolio-bulk-none hidden><?php echo $this->collection_gc_icon('close'); ?>Quitar selecci&oacute;n</button>
        <button type="button" class="scm-gc-action is-primary" data-scm-portfolio-bulk-action="management" disabled><?php echo $this->collection_gc_icon('support_agent'); ?>Hacer gesti&oacute;n</button>
        <button type="button" class="scm-gc-action" data-scm-portfolio-bulk-action="due_date" disabled><?php echo $this->collection_gc_icon('event_available'); ?>Notificar pago</button>
        <button type="button" class="scm-gc-action is-warning" data-scm-portfolio-bulk-action="prejuridico" disabled><?php echo $this->collection_gc_icon('gavel'); ?>Prejur&iacute;dico</button>
        <button type="button" class="scm-gc-action is-warning" data-scm-portfolio-bulk-action="siniestro" disabled><?php echo $this->collection_gc_icon('campaign'); ?>Notificar siniestro</button>
        <button type="button" class="scm-gc-action is-danger" data-scm-portfolio-bulk-action="mark_siniestro" disabled><?php echo $this->collection_gc_icon('report'); ?>Marcar siniestro</button>
      </div>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function collection_gc_icon(string $name): string
  {
    return '<span class="material-symbols-outlined scm-gc-icon" aria-hidden="true">' . esc_html($name) . '</span>';
  }

  private function collection_gc_status_chip(string $status): string
  {
    $tone = ['deuda' => 'is-danger', 'al_dia' => 'is-success', 'saldo_favor' => 'is-info', 'sin_contrato' => 'is-warning'][$status] ?? 'is-muted';
    return '<span class="scm-gc-chip ' . $tone . '">' . esc_html($this->collection_portfolio_status_label($status)) . '</span>';
  }

  private function collection_gc_stage_chip(string $stage): string
  {
    $tone = ['prejuridico' => 'is-warning', 'siniestro' => 'is-danger-solid'][$stage] ?? 'is-neutral';
    return '<span class="scm-gc-chip ' . $tone . '">' . esc_html($this->collection_portfolio_stage_label($stage)) . '</span>';
  }

  private function collection_gc_variation(?float $variation): string
  {
    if ($variation === null) {
      return '<span class="scm-gc-variation">&mdash;</span>';
    }
    if ($variation == 0.0) {
      return '<span class="scm-gc-variation">' . esc_html($this->collection_money(0)) . '</span>';
    }
    $isUp = $variation > 0;
    return '<span class="scm-gc-variation ' . ($isUp ? 'is-up' : 'is-down') . '">'
      . $this->collection_gc_icon($isUp ? 'trending_up' : 'trending_down')
      . esc_html(($isUp ? '+' : '') . $this->collection_money($variation)) . '</span>';
  }

  private function render_collection_gc_empty(string $title, string $message): string
  {
    return '<div class="scm-gc-empty">' . $this->collection_gc_icon('inbox') . '<strong>' . esc_html($title) . '</strong><span>' . esc_html($message) . '</span></div>';
  }

  /** @param array<string,mixed> $row */
  private function render_collection_portfolio_row_actions(array $row, int $portfolioId, bool $canCollect, string $stage, bool $isContractsView): string
  {
    $contractId = (int) ($row['contract_id'] ?? 0);
    if ($contractId <= 0) {
      return '<span class="scm-gc-muted-note">' . ($isContractsView ? 'Sin foto de cartera' : 'Cruce pendiente') . '</span>';
    }
    $tenantName = esc_attr((string) ($row['tenant_name'] ?? ''));
    $contractNumber = esc_attr((string) ($row['contract_number'] ?? ''));
    $ids = 'data-portfolio-id="' . esc_attr((string) $portfolioId) . '"';
    $names = 'data-tenant-name="' . $tenantName . '" data-contract-number="' . $contractNumber . '"';
    $button = fn(string $tone, string $icon, string $label, string $attrs, string $title): string => '<button type="button" class="scm-gc-action' . ($tone !== '' ? ' ' . $tone : '') . '" ' . $attrs . ' title="' . esc_attr($title) . '">' . $this->collection_gc_icon($icon) . $label . '</button>';

    $main = $button('is-primary', 'support_agent', 'Hacer gesti&oacute;n', 'data-scm-portfolio-management ' . $ids . ' data-tenant-id="' . esc_attr((string) ((int) ($row['tenant_id'] ?? 0))) . '" data-contract-id="' . esc_attr((string) $contractId) . '" ' . $names, $isContractsView ? 'Registrar gestión de cobro e historial del inmueble aunque no exista foto 1380' : 'Registrar contacto, acuerdo, compromiso o seguimiento sin cambiar la etapa')
      . $button('', 'timeline', 'Trazabilidad', 'data-scm-portfolio-timeline ' . $ids . ' data-contract-id="' . esc_attr((string) $contractId) . '" data-property-code="' . esc_attr((string) ($row['property_code'] ?? '')) . '" ' . $names, 'Ver movimientos, gestiones y reportes de cartera de este contrato');

    if ($portfolioId <= 0) {
      return '<div class="scm-gc-actions"><div>' . $main . '</div><span class="scm-gc-muted-note">Sin foto de cartera</span></div>';
    }

    $balance = $row['balance'] ?? null;
    $more = $button('', 'add_card', 'Anexar saldo', 'data-scm-portfolio-balance ' . $ids . ' data-current-balance="' . esc_attr($balance === null ? '' : (string) ((float) $balance)) . '" ' . $names, 'Anexar o corregir saldo manual para pruebas o ajustes de cartera')
      . $button('', 'event_available', 'Notificar pago', 'data-scm-portfolio-due-date ' . $ids . ' ' . $names, 'Registrar gestión Canon y enviar notificación informativa de fecha de pago');
    if ($canCollect) {
      $more .= $button('is-warning', 'gavel', 'Preparar prejur&iacute;dico', 'data-scm-portfolio-letter="prejuridico" ' . $ids, 'Revisar la carta antes de descargarla o enviarla')
        . $button('is-warning', 'campaign', 'Notificar siniestro', 'data-scm-portfolio-siniestro ' . $ids . ' ' . $names, 'Muestra vista previa y encola aviso previo por WhatsApp y email, sin marcar siniestro');
      if ($stage !== 'siniestro') {
        $more .= $button('is-danger', 'report', 'Marcar siniestro', 'data-scm-portfolio-stage="siniestro" data-scm-portfolio-current-stage="' . esc_attr($stage) . '" ' . $ids, 'Marca la etapa siniestro, registra historial del inmueble y avisa al funcionario configurado');
      }
    }
    if ($stage === 'siniestro') {
      $more .= $button('is-reset', 'undo', 'Quitar siniestro', 'data-scm-portfolio-stage="normal" data-scm-portfolio-current-stage="siniestro" ' . $ids, 'Quita la marca de siniestro y devuelve el contrato a cobro normal');
    } elseif ($stage === 'prejuridico') {
      $more .= $button('is-reset', 'undo', 'Quitar prejur&iacute;dico', 'data-scm-portfolio-stage="normal" data-scm-portfolio-current-stage="prejuridico" ' . $ids, 'Quita la etapa prejurídica y devuelve el contrato a cobro normal');
    } elseif (!$canCollect) {
      $more .= '<span class="scm-gc-muted-note">Sin saldo para escalar</span>';
    }

    return '<div class="scm-gc-actions"><div>' . $main . '</div><div>' . $more . '</div></div>';
  }

  /** @param array<string,string> $base */
  private function render_collection_gc_pagination(array $pagination, array $base, string $pageKey): string
  {
    $page = max(1, (int) ($pagination['page'] ?? 1));
    $totalPages = max(1, (int) ($pagination['total_pages'] ?? 1));
    $total = max(0, (int) ($pagination['total'] ?? 0));
    if ($total <= 0 || $totalPages <= 1) {
      return '';
    }
    $link = static fn(int $target): string => '?' . http_build_query($base + [$pageKey => $target]);
    $navLink = static fn(int $target, string $label, bool $disabled, string $aria): string => '<a class="scm-gc-page' . ($disabled ? ' is-disabled' : '') . '" href="' . esc_url($link($target)) . '" aria-label="' . esc_attr($aria) . '"' . ($disabled ? ' aria-disabled="true" tabindex="-1"' : '') . '>' . $label . '</a>';
    $html = '<nav class="scm-gc-pagination scm-collection-log-pagination" aria-label="Paginación"><span>P&aacute;gina <strong>' . esc_html((string) $page) . '</strong> de ' . esc_html((string) $totalPages) . ' &middot; ' . esc_html((string) $total) . ' registros</span><div>';
    $html .= $navLink(1, '&laquo;', $page <= 1, 'Primera página') . $navLink(max(1, $page - 1), '&lsaquo;', $page <= 1, 'Página anterior');
    for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++) {
      $html .= '<a class="scm-gc-page' . ($i === $page ? ' is-active' : '') . '" href="' . esc_url($link($i)) . '"' . ($i === $page ? ' aria-current="page"' : '') . '>' . esc_html((string) $i) . '</a>';
    }
    $html .= $navLink(min($totalPages, $page + 1), '&rsaquo;', $page >= $totalPages, 'Página siguiente') . $navLink($totalPages, '&raquo;', $page >= $totalPages, 'Última página');
    return $html . '</div></nav>';
  }

  private function collection_portfolio_status_label(string $status): string
  {
    return [
      'deuda' => 'Con deuda',
      'al_dia' => 'Al día',
      'saldo_favor' => 'Saldo a favor',
      'sin_dato' => 'Sin dato',
      'sin_contrato' => 'Sin contrato',
    ][$status] ?? 'Por revisar';
  }

  private function collection_portfolio_stage_label(string $stage): string
  {
    return [
      'normal' => 'Cobro normal',
      'prejuridico' => 'Prejurídico',
      'siniestro' => 'Siniestro',
    ][$stage] ?? 'Cobro normal';
  }

  private function collection_portfolio_action_label(string $action): string
  {
    if ($action === '') {
      return 'Sin acciones';
    }
    $labels = [
      'gestion_cobro' => 'Gestión registrada',
      'notificacion_fecha_pago' => 'Notificación de fecha de pago',
      'recordatorio_fecha_cobro' => 'Notificación de fecha de pago',
      'saldo_manual' => 'Saldo anexado',
      'pago_detectado' => 'Pago detectado',
      'estado_normal' => 'Etapa normalizada',
      'estado_prejuridico' => 'Marcado prejurídico',
      'estado_siniestro' => 'Marcado siniestro',
      'siniestro_notificado' => 'Aviso siniestro enviado',
      'carta_prejuridico_generada' => 'Carta prejurídica generada',
      'carta_prejuridico_enviada' => 'Carta prejurídica enviada',
      'carta_siniestro_generada' => 'Carta de siniestro generada',
      'carta_siniestro_enviada' => 'Carta de siniestro enviada',
    ];
    return $labels[$action] ?? ucfirst(str_replace('_', ' ', $action));
  }

  private function render_collection_portfolio_pagination(array $pagination, array $filters): string
  {
    return $this->render_collection_gc_pagination($pagination, [
      'scm_tab' => 'gestiones_cobro',
      'scmgc_view' => 'principal',
      'scmgc_buscar' => (string) ($filters['search'] ?? ''),
      'scmgc_estado' => (string) ($filters['status'] ?? ''),
      'scmgc_etapa' => (string) ($filters['stage'] ?? ''),
      'scmgc_movimiento' => (string) ($filters['movement'] ?? ''),
    ], 'scmgc_cartera_page');
  }

  private function render_collection_contracts_pagination(array $pagination, array $filters): string
  {
    return $this->render_collection_gc_pagination($pagination, [
      'scm_tab' => 'gestiones_cobro',
      'scmgc_view' => 'contratos',
      'scmgc_contratos_buscar' => (string) ($filters['search'] ?? ''),
      'scmgc_contratos_estado' => (string) ($filters['status'] ?? ''),
      'scmgc_contratos_etapa' => (string) ($filters['stage'] ?? ''),
      'scmgc_contratos_lista' => (string) ($filters['list'] ?? ''),
    ], 'scmgc_contratos_page');
  }

  private function collection_management_type_label(string $type): string
  {
    $normalized = strtolower(strtr(trim($type), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']));
    if (str_contains($normalized, 'servicio')) {
      return 'Servicios públicos';
    }
    if (str_contains($normalized, 'admin')) {
      return 'Administración';
    }
    if (str_contains($normalized, 'canon')) {
      return 'Canon';
    }
    return trim($type) !== '' ? trim($type) : 'Sin tipo';
  }

  private function format_collection_management_date($value): string
  {
    $raw = trim((string) $value);
    if ($raw === '') {
      return '-';
    }
    if (ctype_digit($raw)) {
      $ts = (int) $raw;
    } else {
      $ts = strtotime($raw);
    }
    return $ts > 0 ? date('d/m/Y H:i', $ts) : $raw;
  }

  private function render_collection_management_pagination(array $pagination, array $filters): string
  {
    return $this->render_collection_gc_pagination($pagination, [
      'scm_tab' => 'gestiones_cobro',
      'scmgc_view' => 'historial',
      'scmgc_fecha_desde' => (string) ($filters['date_from'] ?? ''),
      'scmgc_fecha_hasta' => (string) ($filters['date_to'] ?? ''),
      'scmgc_tipo' => (string) ($filters['type'] ?? ''),
      'scmgc_contrato' => (string) ($filters['contract'] ?? ''),
      'scmgc_inmueble' => (string) ($filters['property'] ?? ''),
      'scmgc_arrendatario' => (string) ($filters['tenant'] ?? ''),
    ], 'scmgc_page');
  }

  private function render_collection_queue_pagination(array $pagination, array $filters): string
  {
    return $this->render_collection_gc_pagination($pagination, [
      'scm_tab' => 'gestiones_cobro',
      'scmgc_view' => 'cola',
      'scmgc_queue_fecha_desde' => (string) ($filters['date_from'] ?? ''),
      'scmgc_queue_fecha_hasta' => (string) ($filters['date_to'] ?? ''),
      'scmgc_queue_estado' => (string) ($filters['status'] ?? ''),
      'scmgc_queue_canal' => (string) ($filters['channel'] ?? ''),
      'scmgc_queue_tipo' => (string) ($filters['type'] ?? ''),
      'scmgc_queue_plantilla' => (string) ($filters['template'] ?? ''),
      'scmgc_queue_buscar' => (string) ($filters['q'] ?? ''),
    ], 'scmgc_queue_page');
  }

  /** @return array<string,array{label:string,items:array<int,array{title:string,text:string}>}> */
  private function admin_notification_message_guides(): array
  {
    return [
      'propietarios' => [
        'label' => 'Propietarios',
        'items' => [
          [
            'title' => 'Renta abonada',
            'text' => "Sr(a). Propietario(a), cordial saludo.\n\nLe informamos que el pago de la renta correspondiente a su inmueble en administración fue abonado a la cuenta registrada.\n\nAgradecemos verificar la transacción y comunicarnos cualquier novedad.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Confirmación de gestión',
            'text' => "Sr(a). Propietario(a), cordial saludo.\n\nLe confirmamos que su solicitud fue recibida y se encuentra en gestión por parte de nuestro equipo. Le estaremos informando cualquier avance o requerimiento adicional.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Actualización de datos',
            'text' => "Sr(a). Propietario(a), cordial saludo.\n\nCon el fin de mantener actualizada la información de contacto y pagos, agradecemos confirmar si sus datos registrados continúan vigentes.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
        ],
      ],
      'arrendatarios' => [
        'label' => 'Arrendatarios',
        'items' => [
          [
            'title' => 'Recordatorio amable',
            'text' => "Sr(a). Arrendatario(a), cordial saludo.\n\nLe recordamos revisar sus obligaciones pendientes relacionadas con el inmueble arrendado. Si ya realizó el pago o gestión correspondiente, puede hacer caso omiso a este mensaje.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Soporte recibido',
            'text' => "Sr(a). Arrendatario(a), cordial saludo.\n\nConfirmamos la recepción del soporte enviado. Nuestro equipo realizará la verificación correspondiente y le informará si se requiere información adicional.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Solicitud de información',
            'text' => "Sr(a). Arrendatario(a), cordial saludo.\n\nPara continuar con la gestión solicitada, agradecemos enviarnos la información o soporte pendiente por este mismo medio.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
        ],
      ],
      'copropiedades' => [
        'label' => 'Copropiedades',
        'items' => [
          [
            'title' => 'Envío de soportes de pago',
            'text' => "Buenos días, cordial saludo.\n\nAdjuntamos los soportes de pago correspondientes al mes de agosto de 2026 del Apto \"----------\", para su respectiva verificación.\n\nAgradecemos su colaboración con el envío del recibo de caja correspondiente a dichos pagos.\n\nQuedamos atentos.\n\nCordialmente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Solicitud de recibo de caja',
            'text' => "Buenos días, cordial saludo.\n\nAgradecemos nos compartan el recibo de caja correspondiente al pago realizado del inmueble \"----------\", con el fin de completar el soporte en nuestro sistema.\n\nQuedamos atentos a su amable respuesta.\n\nCordialmente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Confirmación de pago administración',
            'text' => "Buenos días, cordial saludo.\n\nLes informamos que se realizó el pago de administración correspondiente al inmueble \"----------\". Agradecemos validar el ingreso y remitir el soporte o recibo de caja correspondiente.\n\nCordialmente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Consulta de estado de cuenta',
            'text' => "Buenos días, cordial saludo.\n\nSolicitamos amablemente el estado de cuenta actualizado del inmueble \"----------\" para realizar la revisión y gestión correspondiente.\n\nQuedamos atentos.\n\nCordialmente,\n{{firma_funcionario_linea}}",
          ],
        ],
      ],
      'proveedores' => [
        'label' => 'Proveedores',
        'items' => [
          [
            'title' => 'Solicitud de cotización',
            'text' => "Cordial saludo.\n\nAgradecemos nos compartan cotización para la solicitud relacionada, incluyendo descripción del servicio, valor, tiempo estimado de ejecución y condiciones de garantía.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Seguimiento de servicio',
            'text' => "Cordial saludo.\n\nSolicitamos amablemente confirmar el estado del servicio asignado e informar la fecha estimada de atención o finalización.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
        ],
      ],
      'funcionarios' => [
        'label' => 'Funcionarios',
        'items' => [
          [
            'title' => 'Asignación interna',
            'text' => "Hola {{nombre}}.\n\nSe te ha asignado una gestión para revisión. Por favor valida la información y actualiza el estado correspondiente cuando avances.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
          [
            'title' => 'Recordatorio interno',
            'text' => "Hola {{nombre}}.\n\nTe recordamos revisar las gestiones pendientes asignadas para mantener actualizada la trazabilidad del proceso.\n\nAtentamente,\n{{firma_funcionario_linea}}",
          ],
        ],
      ],
    ];
  }

  private function render_cotizaciones_mantenimiento_panel(array $result, array $params): string
  {
    $stats = is_array($result['stats'] ?? null) ? $result['stats'] : [];
    $tabStats = is_array($result['tab_stats'] ?? null) ? $result['tab_stats'] : $stats;
    $pagination = is_array($result['pagination'] ?? null) ? $result['pagination'] : ['page' => 1, 'total_pages' => 1, 'total' => 0];
    $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
    return '<span id="scm-cotizaciones_mantenimiento-count" style="display:none;">' . esc_html((string) ($stats['total'] ?? 0)) . '</span>'
      . '<div class="scm-status-topic-head"><div><h3>Cotizaciones de Mantenimiento</h3><p>Control de env&iacute;o, respuesta, &oacute;rdenes y acciones de cotizaci&oacute;n.</p></div><span class="scm-status-count"><strong id="scm-cotizaciones_mantenimiento-kpi-total">' . esc_html((string) ($stats['total'] ?? 0)) . '</strong> cotizaciones</span></div>'
      . $this->render_cotizaciones_mantenimiento_state_tabs($params, $tabStats)
      . $this->render_cotizaciones_mantenimiento_kpis($stats)
      . $this->render_cotizaciones_mantenimiento_filter_form($params)
      . '<div class="scm-cotizaciones-list" id="scm-cards-cotizaciones_mantenimiento">' . $this->render_cotizaciones_mantenimiento_cards($rows) . '</div>'
      . '<div class="scm-pagination" id="scm-pagination-cotizaciones_mantenimiento">' . $this->render_cotizaciones_mantenimiento_pagination($pagination) . '</div>';
  }

  private function render_cotizaciones_mantenimiento_kpis(array $stats): string
  {
    $items = [
      ['key' => 'total', 'label' => 'Total', 'id' => 'total-card', 'value' => (string) ($stats['total'] ?? 0)],
      ['key' => 'no-enviadas', 'label' => 'Sin enviar', 'id' => 'no-enviadas', 'value' => (string) ($stats['no_enviadas'] ?? 0)],
      ['key' => 'aprobadas', 'label' => 'Aprobadas', 'id' => 'aprobadas', 'value' => (string) ($stats['aprobadas'] ?? 0)],
      ['key' => 'desaprobadas', 'label' => 'Desaprobadas', 'id' => 'desaprobadas', 'value' => (string) ($stats['desaprobadas'] ?? 0)],
      ['key' => 'esperando-respuesta', 'label' => 'Esperando respuesta', 'id' => 'esperando-respuesta', 'value' => (string) ($stats['esperando_respuesta'] ?? 0)],
      ['key' => 'ordenes', 'label' => '&Oacute;rdenes', 'id' => 'ordenes', 'value' => (string) ($stats['ordenes_total'] ?? 0)],
      ['key' => 'valor-total', 'label' => 'Total cotizaciones', 'id' => 'valor-total', 'value' => $this->format_cop_currency($stats['valor_total'] ?? 0), 'class' => ' scm-kpi-money'],
    ];

    $html = '<div class="scm-kpis scm-kpis-daisy scm-cotizaciones-kpis">';
    foreach ($items as $item) {
      $html .= '<div class="scm-kpi' . esc_attr((string) ($item['class'] ?? '')) . '" data-scm-cotizacion-kpi="' . esc_attr((string) $item['key']) . '"><div class="scm-kpi-label">' . (string) $item['label'] . '</div><div class="scm-kpi-value" id="scm-cotizaciones_mantenimiento-kpi-' . esc_attr((string) $item['id']) . '">' . esc_html((string) $item['value']) . '</div></div>';
    }
    return $html . '</div>';
  }

  private function render_cotizaciones_mantenimiento_filter_form(array $p): string
  {
    $funcionarios = [];
    ob_start();
?>
    <div class="scm-filter-card card">
      <h3>Filtros</h3>
      <form id="scm-form-cotizaciones_mantenimiento" autocomplete="off">
        <input type="hidden" id="scmqt_page" name="scmqt_page" value="<?php echo esc_attr((string) ($p['fPage'] ?? '1')); ?>">
        <input type="hidden" id="scmqt_estado" name="scmqt_estado" value="<?php echo esc_attr((string) ($p['fEstado'] ?? '')); ?>">
        <input type="hidden" id="scmqt_enviada" name="scmqt_enviada" value="<?php echo esc_attr((string) ($p['fEnviada'] ?? '')); ?>">
        <div class="scm-grid">
          <div class="scm-field"><label for="scmqt_cotizacion">Cotizaci&oacute;n</label><input id="scmqt_cotizacion" name="scmqt_cotizacion" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string) ($p['fCotizacion'] ?? '')); ?>" placeholder="Ej: 528"></div>
          <div class="scm-field"><label for="scmqt_ticket"># caso</label><input id="scmqt_ticket" name="scmqt_ticket" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string) ($p['fTicket'] ?? '')); ?>" placeholder="Ej: 10055"></div>
          <div class="scm-field scm-date-range-field"><label id="scmqt_fecha_rango_label">Fecha</label><div class="scm-date-range-control" role="group" aria-labelledby="scmqt_fecha_rango_label"><div class="scm-date-range-part"><span>Desde</span><input id="scmqt_fecha_desde" name="scmqt_fecha_desde" type="date" value="<?php echo esc_attr((string) ($p['fFechaDesde'] ?? '')); ?>" aria-label="Fecha desde"></div><span class="scm-date-range-separator" aria-hidden="true">&rarr;</span><div class="scm-date-range-part"><span>Hasta</span><input id="scmqt_fecha_hasta" name="scmqt_fecha_hasta" type="date" value="<?php echo esc_attr((string) ($p['fFechaHasta'] ?? '')); ?>" aria-label="Fecha hasta"></div></div></div>
          <div class="scm-field"><label for="scmqt_destinatario">Destinatario</label><input id="scmqt_destinatario" name="scmqt_destinatario" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string) ($p['fDestinatario'] ?? '')); ?>"></div>
          <div class="scm-field"><label for="scmqt_funcionario">Funcionario</label><select id="scmqt_funcionario" name="scmqt_funcionario" class="select select-bordered select-sm scm-select scm-select2" data-placeholder="Buscar funcionario..."><option value="">Todos</option><?php foreach ($funcionarios as $func): $fId = trim((string) ($func['id'] ?? '')); ?><option value="<?php echo esc_attr($fId); ?>" <?php selected((string) ($p['fFuncionario'] ?? ''), $fId); ?>><?php echo esc_html((string) ($func['label'] ?? $fId)); ?></option><?php endforeach; ?></select></div>
          <div class="scm-field"><label for="scmqt_inmueble">Inmueble SIMI</label><input id="scmqt_inmueble" name="scmqt_inmueble" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string) ($p['fInmueble'] ?? '')); ?>"></div>
          <div class="scm-field"><label for="scmqt_contrato">Contrato</label><input id="scmqt_contrato" name="scmqt_contrato" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string) ($p['fContrato'] ?? '')); ?>"></div>
          <div class="scm-field"><label for="scmqt_tipo_mantenimiento">Tipo mantenimiento</label><select id="scmqt_tipo_mantenimiento" name="scmqt_tipo_mantenimiento" class="select select-bordered select-sm scm-select"><option value="">Todos</option></select></div>
          <div class="scm-field"><label for="scmqt_categoria">Categor&iacute;a</label><select id="scmqt_categoria" name="scmqt_categoria" class="select select-bordered select-sm scm-select"><option value="">Todas</option></select></div>
          <div class="scm-field"><label>Ver</label><?php echo $this->maintenancePortfolioSelect('select select-bordered select-sm scm-select'); ?></div>
        </div>
        <div class="scm-actions"><button class="scm-btn-primary btn btn-primary" type="submit">Filtrar</button><button class="scm-btn-secondary btn btn-outline" type="button" id="scm-clear-cotizaciones_mantenimiento">Limpiar</button><span class="scm-spinner" id="scm-spinner-cotizaciones_mantenimiento"><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span></span></div>
      </form>
    </div>
<?php
    return (string) ob_get_clean();
  }

  private function render_cotizaciones_mantenimiento_state_tabs(array $p, array $stats = []): string
  {
    $activeState = strtolower(trim((string) ($p['fEstado'] ?? '')));
    $activeSent = strtolower(trim((string) ($p['fEnviada'] ?? '')));
    $states = [
      ['state' => '', 'sent' => '', 'label' => 'Todos', 'key' => 'total'],
      ['state' => '', 'sent' => 'no', 'label' => 'Sin enviar', 'key' => 'no_enviadas'],
      ['state' => 'Aprobada', 'sent' => '', 'label' => 'Aprobadas', 'key' => 'aprobadas'],
      ['state' => 'Desaprobada', 'sent' => '', 'label' => 'Desaprobadas', 'key' => 'desaprobadas'],
      ['state' => 'Esperando respuesta', 'sent' => '', 'label' => 'Esperando respuesta', 'key' => 'esperando_respuesta'],
    ];

    $html = '<div class="scm-cotizacion-state-tabs" role="tablist" aria-label="Estados de cotizaciones">';
    foreach ($states as $tab) {
      $state = (string) ($tab['state'] ?? '');
      $sent = (string) ($tab['sent'] ?? '');
      $label = (string) ($tab['label'] ?? '');
      $key = (string) ($tab['key'] ?? '');
      $normalizedState = strtolower(trim($state));
      $normalizedSent = strtolower(trim($sent));
      $isActive = $normalizedSent !== ''
        ? ($activeSent === $normalizedSent && $activeState === '')
        : ($activeSent === '' && ($activeState === $normalizedState || ($activeState === '' && $normalizedState === '')));
      $count = $key !== '' ? (string) ($stats[$key] ?? 0) : '0';
      $countId = $key !== '' ? ' id="scm-cotizaciones_mantenimiento-tab-' . esc_attr(str_replace('_', '-', $key)) . '"' : '';
      $html .= '<button type="button" class="scm-cotizacion-state-tab' . ($isActive ? ' active' : '') . '" data-cotizacion-state="' . esc_attr($state) . '" data-cotizacion-sent="' . esc_attr($sent) . '" aria-selected="' . ($isActive ? 'true' : 'false') . '"><span>' . esc_html($label) . '</span><strong' . $countId . '>' . esc_html($count) . '</strong></button>';
    }
    return $html . '</div>';
  }

  /** @return array<int,array{id:string,label:string}> */
  private function cotizaciones_funcionario_options(): array
  {
    return \SCM\Support\FuncionarioOptions::panelFuncionarios($this->db, new \SCM\Support\SchemaInspector($this->db));
  }

  /** @return array<int,string> */
  private function cotizaciones_distinct_options(string $column): array
  {
    $allowed = ['estado', 'tipo_mantenimiento', 'categoria_cotizacion'];
    if (!in_array($column, $allowed, true)) {
      return [];
    }
    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (!$this->table_exists($table) || !$this->column_exists($table, $column)) {
      return [];
    }
    $rows = $this->db->getCol("SELECT DISTINCT TRIM(COALESCE(`{$column}`, '')) AS val FROM `{$table}` WHERE TRIM(COALESCE(`{$column}`, '')) <> '' ORDER BY val ASC LIMIT 120");
    $out = [];
    foreach ($rows as $row) {
      $value = trim((string) $row);
      if ($value !== '') {
        $out[$value] = $value;
      }
    }
    return array_values($out);
  }

  /** @return array{url:string,status:string,id:int} */
  private function cotizacion_satisfaction_act_info(string $cotizacionId, string $legacyActId = '', string $ticketPk = ''): array
  {
    $empty = ['url' => '', 'status' => '', 'id' => 0];
    $cotizacionId = trim($cotizacionId);
    $legacyActId = trim($legacyActId);
    $ticketPk = trim($ticketPk);
    if ($cotizacionId === '' && $legacyActId === '' && $ticketPk === '') {
      return $empty;
    }

    $legacyTable = $this->db->table('jet_cct_actas_de_satisfaccion');
    $legacyIds = array_values(array_filter(array_map('trim', explode(',', $legacyActId)), static fn(string $id): bool => ctype_digit($id) && (int) $id > 0));
    $table = $this->db->table('scm_ticket_completion_acts');
    if ($this->table_exists($table)) {
      $conditions = [];
      $params = [];
      if ($cotizacionId !== '') {
        $conditions[] = "JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.source.quote_id')) = ?";
        $params[] = $cotizacionId;
      }
      if ($legacyIds !== []) {
        $conditions[] = 'legacy_act_id IN (' . implode(',', array_fill(0, count($legacyIds), '?')) . ')';
        array_push($params, ...$legacyIds);
      }
      if ($conditions !== []) {
        $where = '(' . implode(' OR ', $conditions) . ') AND status <> \'superseded\'';
        if ($ticketPk !== '' && ctype_digit($ticketPk)) {
          $where .= ' AND ticket_pk = ?';
          $params[] = (int) $ticketPk;
        }
        $row = $this->db->getRow("SELECT id, status FROM `{$table}` WHERE {$where} ORDER BY CASE status WHEN 'pending' THEN 0 WHEN 'signed' THEN 1 ELSE 2 END, COALESCE(signed_at, created_at) DESC, id DESC LIMIT 1", $params);
        if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
          return ['url' => rtrim((string) SCM_BASE_URL, '/') . '/ticket-acta.php?id=' . (int) $row['id'], 'status' => (string) $row['status'], 'id' => (int) $row['id']];
        }
      }
    }
    // Old references are not evidence that a document still exists.
    if ($legacyIds !== [] && $this->table_exists($legacyTable)) {
      foreach (array_reverse($legacyIds) as $legacyId) {
        if ($this->db->getRow("SELECT _ID FROM `{$legacyTable}` WHERE _ID = ?", [(int) $legacyId])) {
          return ['url' => self::DEFAULT_ACTA_URL . rawurlencode($legacyId), 'status' => 'legacy', 'id' => (int) $legacyId];
        }
      }
    }
    return $empty;
  }

  /** @param array<int,array<string,mixed>> $rows */
  private function render_cotizaciones_mantenimiento_cards(array $rows): string
  {
    if (empty($rows)) {
      $note = $this->maintenancePortfolioEmptyNote();
      return '<div class="scm-empty scm-empty-cards">No hay cotizaciones con los filtros actuales.' . ($note !== '' ? ' ' . esc_html($note) : '') . '</div>';
    }
    $linkedTicketCards = $this->cotizacion_linked_ticket_cards_by_rows($rows);
    $changes = (new \SCM\Modules\QuoteFee\QuoteChangeLog($this->db))->forQuotes(array_map(static fn(array $row): string => (string) ($row['_ID'] ?? ''), $rows));
    $html = '';
    foreach ($rows as $row) {
      $row['_scm_cambios'] = $changes[trim((string) ($row['_ID'] ?? ''))] ?? [];
      $html .= $this->render_cotizacion_mantenimiento_card($row, $linkedTicketCards);
    }
    return $html;
  }

  /** @param array<string,mixed> $row @param array<string,string> $linkedTicketCards */
  private function render_cotizacion_mantenimiento_card(array $row, array $linkedTicketCards = []): string
  {
    $id = trim((string) ($row['_ID'] ?? ''));
    $ticket = trim((string) ($row['id_ticket'] ?? ''));
    $inmueble = trim((string) ($row['inmueble'] ?? $row['id_inmueble'] ?? ''));
    $idInmueble = trim((string) ($row['id_inmueble'] ?? $inmueble));
    $contrato = trim((string) ($row['contrato'] ?? $row['id_contrato'] ?? ''));
    $estado = trim((string) ($row['estado'] ?? ''));
    $cotizacionAprobada = strtolower($estado) === 'aprobada';
    $seEnvio = strtolower(trim((string) ($row['se_envio'] ?? '')));
    $enviada = in_array($seEnvio, ['si', 'sí', '1', 'true', 'enviada', 'enviado'], true);
    $fechaEnvioTs = $this->parse_cotizacion_timestamp($row['fecha_envio'] ?? '');
    $diasCalendarioSinRespuesta = 0;
    if ($fechaEnvioTs > 0) {
      $sentDay = strtotime(date('Y-m-d', $fechaEnvioTs)) ?: $fechaEnvioTs;
      $todayDay = strtotime(date('Y-m-d')) ?: time();
      $diasCalendarioSinRespuesta = max(0, (int) floor(($todayDay - $sentDay) / 86400));
    }
    $fechaTs = (int) ($row['fecha'] ?? 0);
    if ($fechaTs <= 0) {
      $fechaTs = strtotime((string) ($row['cct_created'] ?? '')) ?: 0;
    }
    $fecha = $fechaTs > 0 ? date('d/m/Y', $fechaTs) : '-';
    $destinatario = trim((string) ($row['destinatario'] ?? '-'));
    $contacto = trim((string) ($row['celular_destinatario'] ?? '-'));
    $emailDestinatario = trim((string) ($row['email_destinatario'] ?? ''));
    $indicativoDestinatario = trim((string) ($row['indicativo_destinarario'] ?? '57'));
    // `coordinador` cambia con cada edición; `creador` conserva quién creó la cotización.
    $empleado = $this->maintenance_quote_first([$row['creador'] ?? '', $row['coordinador'] ?? '', '-']);
    $direccion = trim((string) ($row['direccion'] ?? '-'));
    $asuntoCaso = trim((string) ($row['asunto'] ?? $row['categoria_cotizacion'] ?? $row['tipo_mantenimiento'] ?? 'Cotizacion de mantenimiento'));
    $estadoTicket = trim((string) ($row['estado_ticket'] ?? $row['estado_caso'] ?? ''));
    $estadoAdminTicket = trim((string) ($row['estado_administrativo'] ?? $row['estado_administrativo_ticket'] ?? ''));
    $propietario = trim((string) ($row['propietario'] ?? $row['nombre_propietario'] ?? ''));
    $arrendatario = trim((string) ($row['arrendatario'] ?? $row['nombre_arrendatario'] ?? ''));
    $barrio = trim((string) ($row['barrio'] ?? ''));
    $ticketUrl = \SCM\Support\CaseLink::panelUrl($ticket);
    $cotUrl = $id !== '' ? self::signedMaintenanceQuotePublicUrl((int) $id) : '';
    $actaInfo = $this->cotizacion_satisfaction_act_info($id, trim((string) ($row['id_acta_satisfaccion'] ?? '')), $ticket);
    $orders = is_array($row['_scm_ordenes'] ?? null) ? $row['_scm_ordenes'] : [];
    $ordersHtml = empty($orders)
      ? '<div class="scm-cotizacion-orders-empty"><span aria-hidden="true">&#128203;</span><strong>Sin &oacute;rdenes registradas</strong><p>Esta cotizaci&oacute;n todav&iacute;a no tiene &oacute;rdenes de mantenimiento asociadas.</p></div>'
      : '<div class="scm-cotizacion-orders-summary"><span>Cotizaci&oacute;n #' . esc_html($id !== '' ? $id : '-') . '</span><strong>' . esc_html((string) count($orders)) . ' ' . (count($orders) === 1 ? 'orden registrada' : '&oacute;rdenes registradas') . '</strong></div><div class="scm-cotizacion-orders-list">';
    $orderDetailsHtml = '';
    $ordersHistoryHtml = empty($orders) ? '<p class="scm-case-history-empty">Sin &oacute;rdenes registradas para esta cotizaci&oacute;n.</p>' : '';
    $canRespondMaintenanceOrder = $this->maintenance_order_can_respond();
    foreach ($orders as $orderIndex => $order) {
      $orderId = trim((string) ($order['_ID'] ?? ''));
      $orderKey = $orderId !== '' ? $orderId : 'item-' . (string) $orderIndex;
      $orderState = trim((string) ($order['estado'] ?? ''));
      $orderProvider = trim((string) ($order['proveedor'] ?? ''));
      $orderActivity = trim((string) ($order['actividad'] ?? ''));
      $orderCategory = trim((string) ($order['categoria'] ?? ''));
      $orderDateTs = (int) ($order['fecha'] ?? 0);
      if ($orderDateTs <= 0) {
        $orderDateTs = strtotime((string) ($order['cct_created'] ?? '')) ?: 0;
      }
      $orderDate = $orderDateTs > 0 ? date('d/m/Y', $orderDateTs) : '-';
      $orderPending = in_array(strtolower(trim($orderState)), ['', 'esperando respuesta'], true);
      $orderResponseAttrs = ' data-order-id="' . esc_attr($orderId) . '"'
        . ' data-order-number="' . esc_attr($orderId !== '' ? $orderId : '-') . '"'
        . ' data-order-category="' . esc_attr($orderCategory) . '"'
        . ' data-order-provider="' . esc_attr($orderProvider) . '"'
        . ' data-order-version="' . esc_attr((string) ($order['cct_modified'] ?? '')) . '"'
        . ' data-order-value="' . esc_attr($this->format_cop_currency($order['valor'] ?? 0)) . '"';
      $ordersHtml .= '<article class="scm-cotizacion-order-card">'
        . '<div class="scm-cotizacion-order-card-head"><div><span>Orden de mantenimiento</span><strong>#' . esc_html($orderId !== '' ? $orderId : '-') . '</strong></div><span class="scm-cotizacion-order-state">' . esc_html($orderState !== '' ? $orderState : 'Sin estado') . '</span></div>'
        . '<div class="scm-cotizacion-order-card-body"><div><span>Proveedor</span><strong>' . esc_html($orderProvider !== '' ? $orderProvider : '-') . '</strong></div><div><span>Categor&iacute;a</span><strong>' . esc_html($orderCategory !== '' ? $orderCategory : '-') . '</strong></div><div><span>Fecha</span><strong>' . esc_html($orderDate) . '</strong></div><div><span>Valor</span><strong>' . esc_html($this->format_cop_currency($order['valor'] ?? 0)) . '</strong></div></div>'
        . '<p class="scm-cotizacion-order-activity">' . esc_html($orderActivity !== '' ? $orderActivity : 'Sin actividad registrada.') . '</p>'
        . '<div class="scm-cotizacion-order-card-actions">'
        . '<button type="button" class="scm-cotizacion-order-view" data-scm-view-cotizacion-order="' . esc_attr($orderKey) . '" aria-label="Ver detalle de la orden ' . esc_attr($orderId !== '' ? '#' . $orderId : '') . '">Ver orden <span aria-hidden="true">&rarr;</span></button>'
        . ($orderId !== '' ? '<button type="button" class="scm-cotizacion-order-view" data-scm-cotizacion-order-pdf data-order-id="' . esc_attr($orderId) . '">Generar documento para pago</button>' : '')
        . ($orderId !== '' && $this->canUseDashboardAction('quote_order_edit') && strtolower(trim($estado)) === 'aprobada' && in_array(strtolower($orderState), ['', 'esperando respuesta', 'aprobada', 'desaprobada'], true)
          ? '<button type="button" class="scm-cotizacion-order-view" data-scm-edit-cotizacion-order data-order-id="' . esc_attr($orderId) . '" data-cotizacion-id="' . esc_attr($id) . '" data-ticket-pk="' . esc_attr($ticket) . '">Editar orden</button>' : '')
        . ($orderPending && $canRespondMaintenanceOrder ? '<button type="button" class="scm-cotizacion-order-view scm-cotizacion-order-response" data-scm-respond-cotizacion-order' . $orderResponseAttrs . '>Responder orden</button>' : '')
        . '</div>'
        . '</article>';
      $ordersHistoryHtml .= '<article class="scm-case-history-item"><div class="scm-case-history-meta"><strong>Orden #' . esc_html($orderId !== '' ? $orderId : '-') . '</strong><span>' . esc_html($orderState !== '' ? $orderState : '-') . '</span></div><div class="scm-case-history-detail"><p><strong>Proveedor:</strong> ' . esc_html($orderProvider !== '' ? $orderProvider : '-') . '</p><p><strong>Actividad:</strong> ' . esc_html($orderActivity !== '' ? $orderActivity : '-') . '</p><p><strong>Valor:</strong> ' . esc_html($this->format_cop_currency($order['valor'] ?? 0)) . '</p></div></article>';
      $orderDetailsHtml .= '<template class="scm-cotizacion-order-detail-source" data-scm-cotizacion-order-detail="' . esc_attr($orderKey) . '" data-order-number="' . esc_attr($orderId !== '' ? $orderId : '-') . '">' . $this->render_cotizacion_order_detail($order, $row) . '</template>';
    }
    if (!empty($orders)) {
      $ordersHtml .= '</div>';
    }

    $saldoObra = $this->format_cop_currency($this->cotizacion_money_value($row, ['saldo_obra']));
    $saldoMateriales = $this->format_cop_currency($this->cotizacion_money_value($row, ['saldo_materiales']));
    $saldoMaquinarias = $this->format_cop_currency($this->cotizacion_money_value($row, ['saldo_maquinarias']));
    $saldoOtros = $this->format_cop_currency($this->cotizacion_money_value($row, ['saldo_otros_costo']));
    $totalObra = $this->format_cop_currency($this->cotizacion_money_value($row, ['total_mano_obra']));
    $totalMateriales = $this->format_cop_currency($this->cotizacion_money_value($row, ['total_materiales']));
    $totalMaquinarias = $this->format_cop_currency($this->cotizacion_money_value($row, ['total_maquinarias']));
    $totalOtros = $this->format_cop_currency($this->cotizacion_money_value($row, ['total_otros_costos']));
    $subtotalCotizacionValue = $this->cotizacion_money_value($row, ['total_materiales'])
      + $this->cotizacion_money_value($row, ['total_mano_obra'])
      + $this->cotizacion_money_value($row, ['total_maquinarias'])
      + $this->cotizacion_money_value($row, ['total_otros_costos']);
    $porcentajeAdmon = trim((string) ($row['porcentaje_admon'] ?? ''));
    $porcentajeSugerido = \SCM\Modules\QuoteFee\QuoteFeeSettings::suggestedPercent($this->quoteFeeConfig(), $subtotalCotizacionValue);
    $porcentajeSugeridoDetalle = \SCM\Modules\QuoteFee\QuoteFeeSettings::breakdown($this->quoteFeeConfig(), $subtotalCotizacionValue);
    // Guardado al enviar: % sugerido en ese momento y quién lo ajustó.
    $porcentajeAdmonTraza = '';
    $sugeridoGuardado = trim((string) ($row['porcentaje_admon_sugerido'] ?? ''));
    if ($sugeridoGuardado !== '') {
      $ajustadoPor = trim((string) ($row['porcentaje_admon_modificado_por_nombre'] ?? ''));
      $porcentajeAdmonTraza = ($row['porcentaje_admon_modificado'] ?? '') === 'Si'
        ? 'Sugerido ' . str_replace('.', ',', $sugeridoGuardado) . '%' . ($ajustadoPor !== '' ? ' · ajustado por ' . $ajustadoPor : ' · ajustado')
        : 'Igual al sugerido';
    }
    // Registro interno de cambios (solo panel; no va al historial que ve el cliente).
    $cambios = is_array($row['_scm_cambios'] ?? null)
      ? $row['_scm_cambios']
      : ((new \SCM\Modules\QuoteFee\QuoteChangeLog($this->db))->forQuotes([$id])[$id] ?? []);
    $cambiosHtml = '';
    // "Ver cambios" aparece cuando algún envío usó un % distinto al sugerido.
    $ajusteFrenteSugerido = false;
    foreach ($cambios as $cambio) {
      $sugeridoCambio = trim((string) ($cambio['valor_sugerido'] ?? ''));
      if ($sugeridoCambio !== '' && abs((float) $sugeridoCambio - (float) ($cambio['valor_nuevo'] ?? 0)) >= 0.005) $ajusteFrenteSugerido = true;
      $cuando = (int) ($cambio['created_at'] ?? 0) > 0 ? date('d/m/Y H:i', (int) $cambio['created_at']) : '';
      $quien = trim((string) ($cambio['empleado_nombre'] ?? ''));
      $cambiosHtml .= '<li><span>' . esc_html(\SCM\Modules\QuoteFee\QuoteChangeLog::describe($cambio)) . '</span><small>' . esc_html(trim($cuando . ($quien !== '' ? ' · ' . $quien : ''))) . '</small></li>';
    }
    $verCambiosHtml = '';
    if ($cambiosHtml !== '') {
      $cambiosHtml = '<div class="scm-cotizacion-change-log"><h4>Registro de cambios <em>Solo visible en el panel</em></h4><ul>' . $cambiosHtml . '</ul></div>';
      if ($ajusteFrenteSugerido) {
        $verCambiosHtml = '<button type="button" class="scm-case-work-btn" data-scm-cotizacion-change-log-open>Ver cambios</button>'
          . '<template data-scm-cotizacion-change-log-template>' . $cambiosHtml . '</template>';
      }
    }
    $ivaAdmonPct = trim((string) ($row['iva'] ?? ''));
    $totalAdmonValue = $this->cotizacion_money_value($row, ['total_admon']);
    $ivaAdmonValue = $this->cotizacion_money_value($row, ['iva_admon']);
    $totalAdmonMasIvaValue = $this->cotizacion_money_value($row, ['total_admon_mas_iva']);
    $totalAdmon = $this->format_cop_currency($totalAdmonValue);
    $ivaAdmon = $this->format_cop_currency($ivaAdmonValue);
    $totalAdmonMasIva = $this->format_cop_currency($totalAdmonMasIvaValue);
    $totalCotizacion = $this->format_cop_currency($this->cotizacion_money_value($row, ['total']));
    $ordenesTotal = (string) ($row['ordenes_total'] ?? count($orders));
    $nativeCotizacionHtml = $this->render_native_cotizacion_mantenimiento_view($row, $orders, true);
    $cotizacionSinResponder = in_array(strtolower($estado), ['', 'esperando respuesta'], true);
    $cotizacionPuedeResponder = $cotizacionSinResponder && $enviada;
    $cotizacionEditable = !in_array(strtolower(trim($estado)), ['desaprobada', 'desaprobado'], true);
    $canManageMaintenanceQuote = $this->canAccessDashboardTab('cotizaciones_mantenimiento')
      || $this->canAccessDashboardTab('abiertos')
      || $this->canAccessDashboardTab('postergados')
      || $this->canAccessDashboardTab('mis_tickets');
    $canQuoteEdit = $canManageMaintenanceQuote && $this->canUseDashboardAction('quote_edit');
    $canQuoteSend = $canManageMaintenanceQuote && $this->canUseDashboardAction('quote_send');
    $canQuoteRespond = $canManageMaintenanceQuote && $this->canUseDashboardAction('quote_respond');
    $canQuoteApprove = $this->canAccessDashboardTab('cotizaciones_mantenimiento') && $this->canUseDashboardAction('quote_approve');
    $canQuoteDelete = $this->canAccessDashboardTab('cotizaciones_mantenimiento') && $this->canUseDashboardAction('quote_delete');
    $canQuoteRepairFollowup = $canManageMaintenanceQuote && $this->canUseDashboardAction('quote_repair_followup');
    $canQuoteOrderView = $canManageMaintenanceQuote && $this->canUseDashboardAction('quote_order_view');
    $canQuoteOrderCreate = $canManageMaintenanceQuote && $this->canUseDashboardAction('quote_order_create');
    $canQuoteActaCreate = $canManageMaintenanceQuote && $this->canUseDashboardAction('quote_acta_create');
    $cotizacionPuedeEnviarse = $id !== '' && $canQuoteSend && $cotizacionEditable && !$enviada && $cotizacionSinResponder;
    $seguimientoReparacionesDisponible = $id !== '' && $ticket !== '' && $canQuoteRepairFollowup && $cotizacionSinResponder && $enviada && $fechaEnvioTs > 0 && $diasCalendarioSinRespuesta > 10;
    $caseDescription = 'Cotizacion de mantenimiento #' . ($id !== '' ? $id : '-') . ($ticket !== '' ? ' relacionada con el caso #' . $ticket . '.' : '.');
    if ($direccion !== '' && $direccion !== '-') {
      $caseDescription .= ' Direccion: ' . $direccion . '.';
    }
    $caseSource = '<div class="scm-case-description"><strong>Descripci&oacute;n del caso:</strong><div class="scm-case-description-content">' . esc_html($caseDescription) . '</div></div>';
    if ($ticket !== '') {
      $caseSource .= '<div class="scm-seg-wrap">' . $this->render_seguimiento_form((int) $ticket, Auth::isLoggedIn(), $cotizacionSinResponder) . '</div>';
    }
    $caseSource .= '<section class="scm-case-history"><h4>Detalle de la cotizaci&oacute;n</h4><article class="scm-case-history-item"><div class="scm-case-history-detail">';
    $caseSource .= '<p><strong>Cotizaci&oacute;n:</strong> #' . esc_html($id !== '' ? $id : '-') . '</p>';
    $caseSource .= '<p><strong>Estado cotizaci&oacute;n:</strong> ' . esc_html($estado !== '' ? $estado : 'Sin estado') . '</p>';
    $caseSource .= '<p><strong>Env&iacute;o:</strong> ' . esc_html($enviada ? 'Fue enviada' : 'Sin enviar') . '</p>';
    $caseSource .= '<p><strong>Total cotizaci&oacute;n:</strong> ' . esc_html($totalCotizacion) . '</p>';
    $caseSource .= '<p><strong>Destinatario:</strong> ' . esc_html($destinatario !== '' ? $destinatario : '-') . '</p>';
    $caseSource .= '<p><strong>Contacto:</strong> ' . esc_html($contacto !== '' ? $contacto : '-') . '</p>';
    $caseSource .= '</div></article></section>';
    $caseSource .= '<section class="scm-case-history"><h4>&Oacute;rdenes de mantenimiento</h4>' . $ordersHistoryHtml . '</section>';
    $ticketCaseButton = '';
    $linkedTicketCardHtml = $this->cotizacion_linked_ticket_card_for_row($row, $linkedTicketCards);
    $linkedTicketSource = $linkedTicketCardHtml !== ''
      ? '<template class="scm-cotizacion-linked-ticket-source">' . $linkedTicketCardHtml . '</template>'
      : '';
    if ($ticket !== '') {
      if ($linkedTicketCardHtml !== '') {
        $ticketCaseButton = '<button type="button" class="scm-case-work-btn" data-scm-open-linked-ticket-case data-ticket-pk="' . esc_attr($ticket) . '">Ver caso</button>';
      } else {
        $ticketCaseButton = '<button type="button" class="scm-case-work-btn scm-btn-case" onclick="scmOpenCase(this)"'
          . ' data-ticket="' . esc_attr($ticket) . '"'
          . ' data-ticket-pk="' . esc_attr($ticket) . '"'
          . ' data-asunto="' . esc_attr($asuntoCaso !== '' ? $asuntoCaso : 'Cotizacion de mantenimiento') . '"'
          . ' data-estado="' . esc_attr($estadoTicket !== '' ? $estadoTicket : '-') . '"'
          . ' data-admin="' . esc_attr($estadoAdminTicket !== '' ? $estadoAdminTicket : '-') . '"'
          . ' data-contrato="' . esc_attr($contrato !== '' ? '#' . ltrim($contrato, '#') : '-') . '"'
          . ' data-inmueble="' . esc_attr($inmueble !== '' ? $inmueble : '-') . '"'
          . ' data-id-inmueble-web="' . esc_attr($idInmueble !== '' ? $idInmueble : '-') . '"'
          . ' data-barrio="' . esc_attr($barrio !== '' ? $barrio : '-') . '"'
          . ' data-direccion="' . esc_attr($direccion !== '' ? $direccion : '-') . '"'
          . ' data-creado="' . esc_attr($fecha) . '"'
          . ' data-empleado="' . esc_attr($empleado !== '' ? $empleado : '-') . '"'
          . ' data-propietario="' . esc_attr($propietario) . '"'
          . ' data-arrendatario="' . esc_attr($arrendatario) . '"'
          . ' data-ticket-url="' . esc_attr($ticketUrl) . '"'
          . ' data-cotizacion-id="' . esc_attr($id) . '"'
          . ' data-cotizacion-url="' . esc_attr($cotUrl) . '"'
          . ' data-cot-estado="' . esc_attr($estado) . '"'
          . ' data-cot-fecha-envio="' . esc_attr((string) $fechaEnvioTs) . '"'
          . ' data-cot-dias-calendario="' . esc_attr((string) $diasCalendarioSinRespuesta) . '"'
          . ' data-cot-seguimiento-reparaciones-disponible="' . esc_attr($seguimientoReparacionesDisponible ? '1' : '0') . '"'
          . '>Ver caso</button>';
      }
    }

    $financing = trim((string) ($row['financiacion'] ?? ''));
    $financingLabel = $financing === 'Si' ? 'Sí' : ($financing === 'No' ? 'No' : 'Sin definir');
    // El financiamiento se configura cuando la cotización ya se envió (o ya fue respondida); antes solo se muestra si ya tiene valor.
    $quoteSent = $enviada || $fechaEnvioTs > 0 || in_array(strtolower(trim((string) ($row['estado'] ?? ''))), ['aprobada', 'desaprobada'], true);
    $financingHtml = !$quoteSent
      ? ($financing !== '' ? '<span class="scm-cotizacion-pill">Financiamiento: ' . esc_html($financingLabel) . '</span>' : '')
      : ($canManageMaintenanceQuote && $this->canUseDashboardAction('quote_financing')
      ? '<button type="button" class="scm-case-work-btn scm-cotizacion-financing-action" data-scm-save-quote-financing data-financiacion="' . esc_attr($financing) . '">Configurar financiamiento · ' . esc_html($financingLabel) . '</button>'
      : '<span class="scm-cotizacion-pill">Financiamiento: ' . esc_html($financingLabel) . '</span>');
    // Con financiación "Sí" la cotización abre el liquidador de créditos (crea la solicitud si aún no existe).
    if ($financing === 'Si' && $id !== '' && ($this->canUseDashboardAction('quote_financing') || $this->canAccessDashboardTab('credito_propietario'))) {
      $creditStatus = (new \SCM\Modules\OwnerCredits\OwnerCreditService($this->db))->statusesForQuotes([(int) $id])[(int) $id] ?? '';
      $financingHtml .= '<button type="button" class="scm-case-work-btn scm-primary-action" data-owner-credit-open data-quote-id="' . esc_attr($id) . '">Solicitar crédito · ' . esc_html(\SCM\Modules\OwnerCredits\OwnerCreditService::STATUSES[$creditStatus] ?? 'Sin evaluar') . '</button>';
    }

    return '<article class="scm-cotizacion-card card" data-cotizacion-id="' . esc_attr($id) . '" data-ticket-pk="' . esc_attr($ticket) . '" data-cot-fecha-envio="' . esc_attr((string) $fechaEnvioTs) . '" data-cot-dias-calendario="' . esc_attr((string) $diasCalendarioSinRespuesta) . '" data-cot-seguimiento-reparaciones-disponible="' . esc_attr($seguimientoReparacionesDisponible ? '1' : '0') . '">'
      . '<div class="scm-cotizacion-main"><div><span class="scm-ticket-badge badge badge-primary">#' . esc_html($id) . '</span><h3>' . esc_html($direccion !== '' ? $direccion : 'Cotizacion de mantenimiento') . '</h3><p>Caso <strong>#' . esc_html($ticket !== '' ? $ticket : '-') . '</strong> · Inmueble <strong>' . esc_html($inmueble !== '' ? $inmueble : '-') . '</strong> · Contrato <strong>' . esc_html($contrato !== '' ? $contrato : '-') . '</strong></p></div><div class="scm-cotizacion-status"><span class="scm-cotizacion-pill ' . ($enviada ? 'is-sent' : 'is-pending') . '">' . ($enviada ? 'Fue enviada' : 'Sin enviar') . '</span><span class="scm-cotizacion-pill is-state">' . esc_html($estado !== '' ? $estado : 'Sin estado') . '</span>' . (strcasecmp(trim((string) ($row['categoria_cotizacion'] ?? '')), 'Adicional') === 0 ? '<span class="scm-cotizacion-pill" title="Convive con las demás cotizaciones del caso">Adicional</span>' : '') . '</div></div>'
      . '<div class="scm-cotizacion-meta"><div><span>Fecha</span><strong>' . esc_html($fecha) . '</strong></div><div><span>Destinatario</span><strong>' . esc_html($destinatario !== '' ? $destinatario : '-') . '</strong></div><div><span>Contacto</span><strong>' . esc_html($contacto !== '' ? $contacto : '-') . '</strong></div><div><span>Creada por</span><strong>' . esc_html($empleado !== '' ? $empleado : '-') . '</strong></div><div><span>Ordenes</span><strong>' . esc_html($ordenesTotal) . '</strong></div></div>'
      . '<div class="scm-cotizacion-finance-actions"><button type="button" class="scm-case-work-btn" data-scm-cotizacion-toggle-panel="saldos" aria-expanded="false">Ver saldos</button><button type="button" class="scm-case-work-btn" data-scm-cotizacion-toggle-panel="totales" aria-expanded="false">Ver totales</button>' . $verCambiosHtml . '</div>'
      . '<div class="scm-cotizacion-finance-panel" data-scm-cotizacion-finance-panel="saldos" hidden><div class="scm-cotizacion-finance-grid"><div><span>Saldo mano de obra</span><strong>' . esc_html($saldoObra) . '</strong></div><div><span>Saldo materiales</span><strong>' . esc_html($saldoMateriales) . '</strong></div><div><span>Saldo equipos</span><strong>' . esc_html($saldoMaquinarias) . '</strong></div><div><span>Saldo otros costos</span><strong>' . esc_html($saldoOtros) . '</strong></div></div></div>'
      . '<div class="scm-cotizacion-finance-panel" data-scm-cotizacion-finance-panel="totales" hidden><div class="scm-cotizacion-finance-grid"><div><span>Total mano de obra</span><strong>' . esc_html($totalObra) . '</strong></div><div><span>Total materiales</span><strong>' . esc_html($totalMateriales) . '</strong></div><div><span>Total equipos</span><strong>' . esc_html($totalMaquinarias) . '</strong></div><div><span>Total otros costos</span><strong>' . esc_html($totalOtros) . '</strong></div><div><span>Administraci&oacute;n' . ($porcentajeAdmon !== '' ? ' ' . esc_html($porcentajeAdmon) . '%' : '') . '</span><strong>' . esc_html($totalAdmon) . '</strong>' . ($porcentajeAdmonTraza !== '' ? '<small class="scm-cotizacion-fee-trace">' . esc_html($porcentajeAdmonTraza) . '</small>' : '') . '</div><div><span>IVA admon' . ($ivaAdmonPct !== '' ? ' ' . esc_html($ivaAdmonPct) . '%' : '') . '</span><strong>' . esc_html($ivaAdmon) . '</strong></div><div><span>Total admon + IVA</span><strong>' . esc_html($totalAdmonMasIva) . '</strong></div><div class="scm-cotizacion-finance-total"><span>Total cotizaci&oacute;n</span><strong>' . esc_html($totalCotizacion) . '</strong></div></div>' . $cambiosHtml . '</div>'
      // Aviso (no acción): con los saldos en cero ya no se pueden registrar órdenes sobre esta cotización.
      . ($cotizacionAprobada && ($canQuoteOrderCreate || $canQuoteOrderView) && !$this->maintenance_order_has_balance($row) ? '<p class="scm-cotizacion-notice" role="status"><strong>Saldo agotado.</strong> Las órdenes registradas ya cubren todas las categorías de esta cotización; no se pueden añadir más órdenes.</p>' : '')
      . '<div class="scm-cotizacion-actions">'
      . $financingHtml
      . ($id !== '' ? '<button type="button" class="scm-case-work-btn" data-scm-view-cotizacion-native data-cotizacion-id="' . esc_attr($id) . '">Ver cotizaci&oacute;n</button>' : '')
      // Mismo enlace firmado que recibe el destinatario por correo/WhatsApp (vigente 180 días desde que se copia).
      . ($enviada && $cotUrl !== '' ? '<button type="button" class="scm-case-work-btn scm-cotizacion-copy-link-action" data-scm-copy-quote-link data-quote-url="' . esc_attr($cotUrl) . '">Copiar enlace directo</button>' : '')
      . ($id !== '' && $canQuoteEdit && $cotizacionEditable ? '<button type="button" class="scm-case-work-btn" data-scm-edit-cotizacion data-cotizacion-mode="edit" data-cotizacion-id="' . esc_attr($id) . '" data-ticket-pk="' . esc_attr($ticket) . '">Editar cotizaci&oacute;n</button>' : '')
      . ($cotizacionPuedeEnviarse ? '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-send-cotizacion data-cotizacion-id="' . esc_attr($id) . '" data-ticket-pk="' . esc_attr($ticket) . '" data-destinatario="' . esc_attr($destinatario !== '-' ? $destinatario : '') . '" data-email-destinatario="' . esc_attr($emailDestinatario) . '" data-celular-destinatario="' . esc_attr($contacto !== '-' ? $contacto : '') . '" data-indicativo-destinatario="' . esc_attr($indicativoDestinatario !== '' ? $indicativoDestinatario : '57') . '" data-subtotal-cotizacion="' . esc_attr((string) (int) round($subtotalCotizacionValue)) . '" data-total-cotizacion="' . esc_attr($totalCotizacion) . '" data-porcentaje-admon="' . esc_attr($porcentajeAdmon) . '" data-porcentaje-sugerido="' . esc_attr($porcentajeSugerido !== null ? (string) $porcentajeSugerido : '') . '" data-porcentaje-sugerido-detalle="' . esc_attr($porcentajeSugeridoDetalle !== null ? (string) json_encode($porcentajeSugeridoDetalle, JSON_UNESCAPED_UNICODE) : '') . '" data-iva-cotizacion="' . esc_attr($ivaAdmonPct !== '' ? $ivaAdmonPct : '19') . '" data-total-admon="' . esc_attr((string) (int) round($totalAdmonValue)) . '" data-iva-admon-valor="' . esc_attr((string) (int) round($ivaAdmonValue)) . '" data-total-admon-iva="' . esc_attr((string) (int) round($totalAdmonMasIvaValue)) . '">Enviar cotizaci&oacute;n</button>' : '')
      . $ticketCaseButton
      . ($cotizacionAprobada && $canQuoteOrderView ? '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-view-cotizacion-orders>Ver &oacute;rdenes <span class="scm-action-count">' . esc_html((string) count($orders)) . '</span></button>' : '')
      . ($cotizacionPuedeResponder && $canQuoteRespond ? '<button type="button" class="scm-case-work-btn" data-scm-cotizacion-response-standalone data-ticket-pk="' . esc_attr($ticket) . '" data-ticket="' . esc_attr($ticket) . '" data-cotizacion-id="' . esc_attr($id) . '">Responder cotizaci&oacute;n</button>' : '')
      . ($cotizacionSinResponder && $canQuoteApprove ? '<button type="button" class="scm-case-work-btn scm-primary-action scm-cotizacion-approve-action" data-scm-approve-cotizacion data-cotizacion-id="' . esc_attr($id) . '">Marcar como aprobada</button>' : '')
      . ($cotizacionSinResponder && $canQuoteDelete ? '<button type="button" class="scm-case-work-btn scm-danger-action scm-cotizacion-delete-action" data-scm-delete-cotizacion data-cotizacion-id="' . esc_attr($id) . '">Desaprobar / anular cotizaci&oacute;n</button>' : '')
      . ($seguimientoReparacionesDisponible ? '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-repair-followup-notice data-ticket-pk="' . esc_attr($ticket) . '" data-ticket="' . esc_attr($ticket) . '" data-cotizacion-id="' . esc_attr($id) . '" data-cot-dias-calendario="' . esc_attr((string) $diasCalendarioSinRespuesta) . '">Seguimiento reparaciones</button>' : '')
      . ($cotizacionAprobada && $canQuoteOrderCreate && $this->maintenance_order_has_balance($row) ? '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-add-cotizacion-order data-cotizacion-id="' . esc_attr($id) . '" data-ticket-pk="' . esc_attr($ticket) . '">A&ntilde;adir orden</button>' : '')
      . ($actaInfo['url'] !== '' && $actaInfo['status'] !== 'legacy' && $canQuoteActaCreate ? '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-manage-cotizacion-acta data-cotizacion-id="' . esc_attr($id) . '" data-ticket-pk="' . esc_attr($ticket) . '">Gestionar acta · ' . esc_html(['pending' => 'Sin firmar', 'signed' => 'Firmada', 'archived' => 'Archivada', 'cancelled' => 'Anulada'][$actaInfo['status']] ?? $actaInfo['status']) . '</button>' : '')
      . ($actaInfo['url'] !== '' && ($actaInfo['status'] === 'legacy' || !$canQuoteActaCreate) ? '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-open-iframe data-iframe-url="' . esc_attr($actaInfo['url']) . '" data-iframe-title="Acta de satisfacci&oacute;n">Ver acta' . ($actaInfo['status'] === 'pending' ? ' pendiente' : '') . '</button>' : '')
      . ($cotizacionAprobada && $canQuoteActaCreate && $actaInfo['url'] === '' ? '<button type="button" class="scm-case-work-btn scm-primary-action" data-scm-create-cotizacion-acta data-cotizacion-id="' . esc_attr($id) . '" data-ticket-pk="' . esc_attr($ticket) . '">Crear acta de cotizaci&oacute;n</button>' : '')
      // Herramienta de pruebas (solo cargo de desarrollo): deja la cotización enviada y esperando respuesta.
      . ($id !== '' && $this->canUseDashboardAction('quote_reset_dev') ? '<button type="button" class="scm-case-work-btn scm-danger-action" data-scm-reset-cotizacion-dev data-cotizacion-id="' . esc_attr($id) . '">Reiniciar (pruebas)</button>' : '')
      . '</div><div class="scm-cotizacion-orders-source" style="display:none;">' . $ordersHtml . '</div>' . $orderDetailsHtml
      . '<template class="scm-cotizacion-native-source" data-scm-cotizacion-native-view>' . $nativeCotizacionHtml . '</template>'
      . $linkedTicketSource . '<div class="scm-case-source" aria-hidden="true" style="display:none;">' . $caseSource . '</div></article>';
  }

  /** @param array<string,mixed> $order @param array<string,mixed> $quote */
  private function render_cotizacion_order_detail(array $order, array $quote, bool $forPdf = false): string
  {
    $value = static fn(string $key, string $fallback = '-'): string => trim((string) ($order[$key] ?? '')) !== '' ? trim((string) $order[$key]) : $fallback;
    $dateTs = (int) ($order['fecha'] ?? 0);
    if ($dateTs <= 0) {
      $dateTs = strtotime((string) ($order['cct_created'] ?? '')) ?: 0;
    }
    $date = $dateTs > 0 ? date('d/m/Y', $dateTs) : '-';
    $state = $value('estado', 'Esperando respuesta');
    $isPending = in_array(strtolower(trim($state)), ['', 'esperando respuesta'], true);
    $orderId = $value('_ID', '');
    $approvalLabel = strtolower($state) === 'desaprobada' ? 'Respondida por' : 'Aprobada por';
    $approvedBy = $isPending ? 'Pendiente de aprobación' : $value('autorizador', 'Sin registrar');
    $quoteTotal = \SCM\Support\MaintenanceOrderInvoice::quoteTotal($quote);
    $money = fn(mixed $amount): string => $amount === null ? 'No disponible' : $this->format_cop_currency($amount);
    $pair = static fn(string $label, string $content): string => '<div><dt>' . esc_html($label) . '</dt><dd>' . esc_html($content !== '' ? $content : '-') . '</dd></div>';
    $logo = function_exists('system_image') ? system_image('portal_logo_url', SCM_DEFAULT_PORTAL_LOGO_URL) : SCM_DEFAULT_PORTAL_LOGO_URL;

    $html = '<div class="scm-cotizacion-order-detail scm-order-invoice">';
    $html .= '<header class="scm-order-invoice-head"><div class="scm-order-invoice-brand"><img src="' . esc_attr($logo) . '" alt="SKC SuCasa Inmobiliaria"><span>SKC SuCasa Inmobiliaria</span></div><div class="scm-order-invoice-number"><span>Orden de mantenimiento</span><strong>#' . esc_html($orderId !== '' ? $orderId : '-') . '</strong><em>' . esc_html($state) . '</em></div></header>';
    $html .= '<div class="scm-order-invoice-totals"><div class="is-primary"><span>Valor de esta orden</span><strong>' . esc_html($money($order['valor'] ?? 0)) . '</strong><small>' . esc_html($value('categoria')) . '</small></div><div><span>Valor total de la cotización</span><strong>' . esc_html($money($quoteTotal)) . '</strong><small>Cotización #' . esc_html($value('id_cotizacion')) . '</small></div></div>';
    $html .= '<div class="scm-order-invoice-reference"><span>Fecha: <strong>' . esc_html($date) . '</strong></span><span>Caso: <strong>#' . esc_html($value('id_ticket')) . '</strong></span><span class="scm-order-invoice-contract">Contrato: <strong>#' . esc_html($value('contrato', $value('id_contrato'))) . '</strong> · Inmueble SIMI: <strong>' . esc_html($value('inmueble')) . '</strong></span><span>Código inmueble web: <strong>' . esc_html($value('id_inmueble')) . '</strong></span></div>';
    $html .= '<section class="scm-order-invoice-lines"><h3>Desglose por tipo de concepto</h3><div class="scm-order-invoice-table-wrap"><table><thead><tr><th scope="col">Tipo</th><th scope="col">En la cotización</th><th scope="col">En esta orden</th></tr></thead><tbody>';
    foreach (\SCM\Support\MaintenanceOrderInvoice::rows($order, $quote) as $line) {
      $html .= '<tr' . ($line['current'] ? ' class="is-current"' : '') . '><th scope="row">' . esc_html($line['label']) . '</th><td>' . esc_html($money($line['quote'])) . '</td><td>' . esc_html($money($line['order'])) . '</td></tr>';
    }
    $html .= '</tbody><tfoot><tr><th scope="row">Total</th><td>' . esc_html($money($quoteTotal)) . '</td><td>' . esc_html($money($order['valor'] ?? 0)) . '</td></tr></tfoot></table></div>';
    $html .= '<div class="scm-order-invoice-concept"><span>Concepto autorizado</span><strong>' . esc_html($value('concepto', $value('actividad'))) . '</strong><p>' . esc_html($value('actividad', 'Sin actividad registrada.')) . '</p></div></section>';
    $html .= '<div class="scm-order-invoice-columns"><section><h3>Beneficiario del pago</h3><strong class="scm-order-invoice-person">' . esc_html($value('proveedor')) . '</strong><dl>';
    $html .= $pair('Identificación', trim($value('tipo_identificacion_proveedor', '') . ' ' . $value('identificacion_proveedor')));
    $html .= $pair('Correo', $value('correo_proveedor')) . $pair('Celular', $value('celular_proveedor')) . $pair('Dirección', $value('direccion_proveedor'));
    $html .= '</dl></section><section><h3>Datos para consignar</h3><dl>';
    $html .= $pair('Titular', $value('titular_proveedor')) . $pair('Identificación', $value('identificacion_cuenta_proveedor'));
    $html .= $pair('Banco', $value('banco_proveedor')) . $pair('Tipo de cuenta', $value('tipo_cuenta_proveedor'));
    $html .= $pair('Número de cuenta', $value('cuenta_proveedor')) . $pair('Correo para pago', $value('correo_pago_proveedor'));
    $html .= '</dl></section></div>';
    $html .= '<section class="scm-order-invoice-approval"><h3>Creación y aprobación</h3><dl>';
    $creatorRole = $value('cargo_creador', 'Creador de la orden');
    $creatorPhone = $value('celular_creador', '');
    $html .= '<div><dt>Creada por</dt><dd>' . esc_html($value('creador')) . '<small>' . esc_html($creatorRole) . '</small>'
      . ($creatorPhone !== '' ? '<small>Celular: ' . esc_html($creatorPhone) . '</small>' : '') . '</dd></div>';
    $html .= $pair($approvalLabel, $approvedBy) . $pair('Coordinación', $value('coordinador'));
    $html .= '</dl></section></div>';
    $detailActions = '';
    if (!$forPdf && $orderId !== '') {
      $detailActions .= '<button type="button" class="scm-cotizacion-order-view" data-scm-cotizacion-order-pdf data-order-id="' . esc_attr($orderId) . '">Generar documento para pago</button>';
    }
    if (!$forPdf && $isPending && $this->maintenance_order_can_respond()) {
      $detailActions .= '<button type="button" class="scm-cotizacion-order-view scm-cotizacion-order-response" data-scm-respond-cotizacion-order'
        . ' data-order-id="' . esc_attr($orderId) . '"'
        . ' data-order-number="' . esc_attr($orderId !== '' ? $orderId : '-') . '"'
        . ' data-order-category="' . esc_attr($value('categoria', '')) . '"'
        . ' data-order-provider="' . esc_attr($value('proveedor', '')) . '"'
        . ' data-order-version="' . esc_attr((string) ($order['cct_modified'] ?? '')) . '"'
        . ' data-order-value="' . esc_attr($this->format_cop_currency($order['valor'] ?? 0)) . '">Responder orden</button>'
        ;
    }
    if ($detailActions !== '') {
      $html .= '<div class="scm-cotizacion-order-detail-actions">' . $detailActions . '</div>';
    }

    return $html;
  }

  /** @param array<int,array<string,mixed>> $rows @return array<string,string> */
  private function cotizacion_linked_ticket_cards_by_rows(array $rows): array
  {
    $refs = [];
    $quoteIds = [];
    foreach ($rows as $row) {
      $ref = trim((string) ($row['id_ticket'] ?? ''));
      if ($ref !== '') {
        $refs[$ref] = $ref;
      }
      $quoteId = trim((string) ($row['_ID'] ?? ''));
      if ($quoteId !== '') {
        $quoteIds[$quoteId] = $quoteId;
      }
    }
    if (empty($refs) && empty($quoteIds)) {
      return [];
    }

    $primaryByRef = $this->cotizacion_resolve_ticket_primary_keys(array_values($refs));
    $primaryByQuote = $this->cotizacion_resolve_ticket_primary_keys_by_quote_ids(array_values($quoteIds));
    $primaryKeys = array_values(array_unique(array_merge(array_values($primaryByRef), array_values($primaryByQuote))));
    if (empty($primaryKeys)) {
      return [];
    }

    try {
      $cardsByPk = $this->get_servicios_inmobiliarios_module()->renderCardsByTicketIds(
        $primaryKeys,
        [
          'ticket_url' => \SCM\Support\CaseLink::base(),
          'preventiva_url' => self::defaultPreventiveReviewUrl(),
          'correctiva_url' => self::defaultCorrectiveReviewUrl(),
          'cotizacion_url' => self::DEFAULT_COTIZACION_URL,
          'acta_url' => self::DEFAULT_ACTA_URL,
        ]
      );
    } catch (\Throwable $e) {
      return [];
    }

    $out = [];
    foreach ($primaryByRef as $ref => $pk) {
      $card = (string) ($cardsByPk[$pk] ?? '');
      if ($card !== '') {
        $out[$ref] = $card;
      }
    }
    foreach ($primaryByQuote as $quoteId => $pk) {
      $card = (string) ($cardsByPk[$pk] ?? '');
      if ($card !== '') {
        $out['cot:' . $quoteId] = $card;
      }
    }
    return $out;
  }

  /** @param array<string,mixed> $row @param array<string,string> $linkedTicketCards */
  private function cotizacion_linked_ticket_card_for_row(array $row, array $linkedTicketCards): string
  {
    $quoteId = trim((string) ($row['_ID'] ?? ''));
    if ($quoteId !== '') {
      $card = (string) ($linkedTicketCards['cot:' . $quoteId] ?? '');
      if ($card !== '') {
        return $card;
      }
    }
    $ticketRef = trim((string) ($row['id_ticket'] ?? ''));
    return $ticketRef !== '' ? (string) ($linkedTicketCards[$ticketRef] ?? '') : '';
  }

  /** @param array<int,string> $ticketRefs @return array<string,string> */
  private function cotizacion_resolve_ticket_primary_keys(array $ticketRefs): array
  {
    $table = $this->db->table('jet_cct_tickets');
    if (!$this->table_exists($table)) {
      return [];
    }

    $refs = [];
    foreach ($ticketRefs as $ref) {
      $ref = trim((string) $ref);
      if ($ref !== '') {
        $refs[$ref] = $ref;
      }
    }
    if (empty($refs)) {
      return [];
    }

    $refs = array_values($refs);
    $placeholders = implode(',', array_fill(0, count($refs), '?'));
    $where = ["CAST(`_ID` AS CHAR) IN ({$placeholders})"];
    $args = $refs;
    if ($this->column_exists($table, 'id_ticket')) {
      $where[] = "CAST(`id_ticket` AS CHAR) IN ({$placeholders})";
      $args = array_merge($args, $refs);
    }

    $rows = $this->db->getResults(
      "SELECT `_ID`, " . ($this->column_exists($table, 'id_ticket') ? '`id_ticket`' : "'' AS `id_ticket`") . " FROM `{$table}` WHERE " . implode(' OR ', $where),
      $args
    );
    if (empty($rows)) {
      return [];
    }

    $wanted = array_flip($refs);
    $out = [];
    foreach ($rows as $row) {
      $pk = trim((string) ($row['_ID'] ?? ''));
      if ($pk === '') {
        continue;
      }
      if (isset($wanted[$pk])) {
        $out[$pk] = $pk;
      }
      $logical = trim((string) ($row['id_ticket'] ?? ''));
      if ($logical !== '' && isset($wanted[$logical])) {
        $out[$logical] = $pk;
      }
    }
    return $out;
  }

  /** @param array<int,string> $quoteIds @return array<string,string> */
  private function cotizacion_resolve_ticket_primary_keys_by_quote_ids(array $quoteIds): array
  {
    $table = $this->db->table('jet_cct_tickets');
    if (!$this->table_exists($table) || !$this->column_exists($table, 'id_cotizacion_mantenimiento')) {
      return [];
    }

    $ids = [];
    foreach ($quoteIds as $id) {
      $id = trim((string) $id);
      if ($id !== '') {
        $ids[$id] = $id;
      }
    }
    if (empty($ids)) {
      return [];
    }

    $where = [];
    $args = [];
    foreach (array_values($ids) as $id) {
      $where[] = "FIND_IN_SET(?, REPLACE(TRIM(COALESCE(`id_cotizacion_mantenimiento`, '')), ' ', ''))";
      $args[] = $id;
    }
    $rows = $this->db->getResults(
      "SELECT `_ID`, `id_cotizacion_mantenimiento` FROM `{$table}` WHERE " . implode(' OR ', $where) . " ORDER BY `_ID` DESC",
      $args
    );
    if (empty($rows)) {
      return [];
    }

    $out = [];
    foreach ($rows as $row) {
      $pk = trim((string) ($row['_ID'] ?? ''));
      if ($pk === '') {
        continue;
      }
      $linked = array_filter(array_map('trim', explode(',', str_replace(' ', '', (string) ($row['id_cotizacion_mantenimiento'] ?? '')))));
      foreach ($linked as $quoteId) {
        if (isset($ids[$quoteId]) && !isset($out[$quoteId])) {
          $out[$quoteId] = $pk;
        }
      }
    }
    return $out;
  }

  /** @return array{title:string,content:string,status:int} */
  public function render_public_cotizacion_mantenimiento(int $cotizacionId): array
  {
    if ($cotizacionId <= 0) {
      return [
        'title' => 'Cotización no disponible',
        'content' => '<article class="scm-cotizacion-native-doc"><section class="scm-cotizacion-native-section"><h2>Cotización no disponible</h2><p>No se recibió un número de cotización válido.</p></section></article>',
        'status' => 400,
      ];
    }

    $table = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (!$this->table_exists($table)) {
      return [
        'title' => 'Cotización no disponible',
        'content' => '<article class="scm-cotizacion-native-doc"><section class="scm-cotizacion-native-section"><h2>Cotización no disponible</h2><p>La tabla de cotizaciones no está disponible.</p></section></article>',
        'status' => 503,
      ];
    }

    $row = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$cotizacionId]);
    if (!$row) {
      return [
        'title' => 'Cotización no encontrada',
        'content' => '<article class="scm-cotizacion-native-doc"><section class="scm-cotizacion-native-section"><h2>Cotización no encontrada</h2><p>No encontramos una cotización de mantenimiento con ese número.</p></section></article>',
        'status' => 404,
      ];
    }

    $rows = $this->attach_cotizacion_orders([$row]);
    $row = $rows[0] ?? $row;
    $orders = is_array($row['_scm_ordenes'] ?? null) ? $row['_scm_ordenes'] : [];
    $title = 'Cotización de mantenimiento #' . $cotizacionId;
    $responsePanel = $this->render_public_cotizacion_response_panel($row);
    $responseGuide = str_contains($responsePanel, 'data-public-quote-response-form')
      ? '<aside class="scm-public-quote-response-guide" aria-label="Cómo responder la cotización"><div><strong>Responde esta cotización al final de la página</strong><p>Revisa la información y, en la sección «Responder cotización», indica si la apruebas o desapruebas.</p></div><a href="#responder-cotizacion">Ir a responder</a></aside>'
      : '';

    return [
      'title' => $title,
      'content' => $responseGuide . $this->render_native_cotizacion_mantenimiento_view($row, $orders) . $responsePanel,
      'status' => 200,
    ];
  }

  /** @param array<string,mixed> $row */
  private function render_public_cotizacion_response_panel(array $row): string
  {
    $id = trim((string) ($row['_ID'] ?? ''));
    $estado = strtolower(trim((string) ($row['estado'] ?? $row['estado_respuesta_cotizacion_mantenimiento'] ?? '')));
    if ($id === '') {
      return '';
    }
    if (!in_array($estado, ['', 'esperando respuesta'], true)) {
      return '<section class="scm-cotizacion-native-section scm-public-quote-response"><h3>Respuesta registrada</h3><p>Esta cotización ya fue respondida como <strong>' . esc_html($this->cotizacion_clean_text($row['estado'] ?? $row['estado_respuesta_cotizacion_mantenimiento'] ?? '-')) . '</strong>.</p></section>';
    }
    $destinatario = $this->cotizacion_clean_text($row['destinatario'] ?? '');
    try {
      $preview = (new \SCM\Modules\OwnerCredits\OwnerCreditService($this->db))->quoteFinancingPreview((int) $id);
    } catch (\Throwable $error) {
      error_log('[public_quote_term] ' . $error->getMessage());
      $preview = ['amount' => 0.0, 'rate' => 0.0, 'effective_annual' => 0.0, 'max_term' => \SCM\Modules\OwnerCredits\OwnerCreditService::QUOTE_REQUEST_MAX_TERM, 'plans' => []];
    }
    // El propietario puede pedir hasta 12 meses; si cumple con el plazo de su contrato lo verifica el funcionario.
    $maxTerm = (int) $preview['max_term'];
    return '<section id="responder-cotizacion" tabindex="-1" class="scm-cotizacion-native-section scm-public-quote-response"><h3>Responder cotización</h3>'
      . '<p>Selecciona tu respuesta para que el equipo de SKC SuCasa Inmobiliaria pueda continuar el proceso.</p>'
      . '<form method="post" class="scm-public-quote-response-form" data-public-quote-response-form>'
      . '<input type="hidden" name="scm_public_quote_response" value="1">'
      . '<label><span>Nombre de quien responde</span><input type="text" value="' . esc_attr($destinatario) . '" readonly aria-readonly="true"></label>'
      . '<label><span>Respuesta *</span><select name="estado" required data-public-quote-response-state><option value="">Selecciona</option><option value="Aprobada">Aprobar cotización</option><option value="Desaprobada">Desaprobar cotización</option></select></label>'
      . '<label data-public-quote-response-reject hidden><span>Motivo si desapruebas <em>*</em></span><select name="motivo" disabled><option value="">Selecciona motivo</option><option value="Por costo">Por costo</option><option value="Ejecución por cuenta propia">Ejecución por cuenta propia</option></select></label>'
      . '<label data-public-quote-response-approve hidden><span>Financiación si apruebas</span><select name="financiacion" disabled><option value="">No aplica / sin respuesta</option><option value="Si">Sí</option><option value="No">No</option></select></label>'
      . '<label data-public-quote-response-term hidden><span>¿A cuántos meses? <em>*</em></span><input type="number" name="plazo_financiacion" min="1"' . ($maxTerm > 0 ? ' max="' . $maxTerm . '"' : '') . ' step="1" inputmode="numeric" placeholder="Escribe los meses" disabled>'
      . ($maxTerm > 0 ? '<small>Máximo ' . $maxTerm . ' meses. El crédito queda sujeto a estudio, verificación y aprobación.</small>' : '')
      . '<small class="scm-public-quote-response-error" data-public-quote-response-term-error role="alert" hidden></small></label>'
      . $this->render_public_quote_financing_preview($preview)
      . '<label class="is-wide"><span>Observaciones</span><textarea name="observacion" rows="4" placeholder="Agrega observaciones si deseas complementar la respuesta."></textarea></label>'
      . '<button type="submit">Guardar respuesta</button>'
      . '</form></section>';
  }

  /**
   * Simulación de la financiación en la respuesta pública: la cuota de cada plazo posible y, al elegir los meses, el
   * plan de pagos. quote-financing-preview.js la pinta con el JSON; solo se ve con financiación "Sí".
   * @param array{amount:float,rate:float,effective_annual:float,max_term:int,plans:array<int,array<string,mixed>>} $preview OwnerCreditService::quoteFinancingPreview()
   */
  private function render_public_quote_financing_preview(array $preview): string
  {
    $data = \SCM\Modules\OwnerCredits\OwnerCreditSimulator::browserPreview($preview);
    if ($data === null) return '';
    return '<div class="is-wide" data-public-quote-financing hidden>'
      . '<script type="application/json" data-public-quote-financing-data>' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . '</script>'
      . '</div>';
  }

  /**
   * Documento de la cotización. Los saldos son control interno: solo salen con $internal (vista del panel); la página
   * pública y el PDF que recibe el destinatario no los muestran.
   * @param array<string,mixed> $row @param array<int,array<string,mixed>> $orders
   */
  private function render_native_cotizacion_mantenimiento_view(array $row, array $orders, bool $internal = false): string
  {
    $id = trim((string) ($row['_ID'] ?? ''));
    $tipo = trim((string) ($row['tipo_mantenimiento'] ?? 'Mantenimiento'));
    $ticket = trim((string) ($row['id_ticket'] ?? ''));
    $fecha = $this->cotizacion_date_label($row['fecha'] ?? $row['cct_created'] ?? '');
    $fechaEnvio = $this->cotizacion_date_label($row['fecha_envio'] ?? '');
    $estado = trim((string) ($row['estado'] ?? ''));
    $logo = function_exists('system_image') ? system_image('portal_logo_url', SCM_DEFAULT_PORTAL_LOGO_URL) : SCM_DEFAULT_PORTAL_LOGO_URL;
    $revision = $this->cotizacion_revision_row($row);
    $danos = $this->cotizacion_parse_list($revision['evaluacion_de_danos'] ?? '');
    $mejorOferta = $this->cotizacion_media_items($this->cotizacion_split_media_refs($row['mejor_oferta'] ?? ''));
    $otrasOfertas = $this->cotizacion_media_items($this->cotizacion_split_media_refs($row['otras_oferta'] ?? ''));
    $materiales = $this->cotizacion_parse_list($row['items_materiales'] ?? '');
    $mano = $this->cotizacion_parse_list($row['items_mano'] ?? '');
    $equipos = $this->cotizacion_parse_list($row['items_otros_equi'] ?? '');
    $otros = $this->cotizacion_parse_list($row['items_otros_costos'] ?? '');
    $resumen = $this->cotizacion_parse_json($row['resumen_calculo_perturbacion'] ?? '');
    $totalCotizacion = $this->format_cop_currency($row['total'] ?? 0);
    $responsableCotizacion = $this->cotizacion_responsable_contact($row);
    $creadorNombre = $this->cotizacion_clean_text($row['creador'] ?? '');
    $creadorEmail = $this->cotizacion_clean_text($row['email_creador'] ?? '');
    $creadorCelular = $this->cotizacion_clean_text($row['celular_creador'] ?? '');

    $html = '<article class="scm-cotizacion-native-doc" data-cotizacion-print-title="Cotización #' . esc_attr($id) . '">';
    $html .= '<header class="scm-cotizacion-native-hero">';
    $html .= '<div class="scm-cotizacion-native-brand"><div class="scm-cotizacion-native-logo" style="background:#092859!important"><img src="' . esc_attr($logo) . '" alt="SKC SuCasa Inmobiliaria" style="background:transparent!important"></div><div class="scm-cotizacion-native-number"><span>Cotización de mantenimiento</span><strong>#' . esc_html($id !== '' ? $id : '-') . '</strong></div></div>';
    $html .= '<div class="scm-cotizacion-native-hero-bottom"><div><h2>Cotización de mantenimiento para revisión ' . esc_html($tipo !== '' ? strtolower($this->cotizacion_clean_text($tipo)) : 'de mantenimiento') . '</h2></div><div class="scm-cotizacion-native-state"><strong>' . esc_html($estado !== '' ? $this->cotizacion_clean_text($estado) : 'Sin estado') . '</strong><em>Total ' . esc_html($totalCotizacion) . '</em></div></div>';
    $html .= '</header>';

    $html .= '<section class="scm-cotizacion-native-summary"><h3>Datos de la cotización</h3><div class="scm-cotizacion-native-summary-scroll"><table><tbody>';
    $summaryFields = [
      'Fecha' => $fecha,
      'Fecha de envío' => $fechaEnvio,
      'Contrato' => (string) ($row['contrato'] ?? '-'),
      'Inmueble simi' => (string) ($row['inmueble'] ?? '-'),
      'Validez' => $this->cotizacion_days_label($row['valides_oferta'] ?? ''),
      'Duración del trabajo' => $this->cotizacion_days_label($row['duracion'] ?? ''),
      'Destinatario' => (string) ($row['destinatario'] ?? '-'),
      'Dirección' => (string) ($row['direccion'] ?? '-'),
      'Responsable de cotización' => $responsableCotizacion['nombre'] !== '' ? $responsableCotizacion['nombre'] : '-',
      'Elaboró la cotización' => $creadorNombre !== '' ? $creadorNombre : '-',
      '# Caso' => $ticket !== '' ? '#' . $ticket : '-',
      '# Código inmueble web' => trim((string) ($row['id_inmueble'] ?? '-')),
    ];
    foreach (array_chunk($summaryFields, 2, true) as $fields) {
      $html .= '<tr>';
      foreach ($fields as $label => $value) {
        $cleanValue = $this->cotizacion_clean_text($value);
        $html .= '<th scope="row">' . esc_html($label) . '</th><td' . (count($fields) === 1 ? ' colspan="3"' : '') . '>' . esc_html($cleanValue !== '' ? $cleanValue : '-') . '</td>';
      }
      $html .= '</tr>';
    }
    $html .= '</tbody></table></div></section>';
    $html .= $this->render_cotizacion_response_summary($row);

    $html .= '<section class="scm-cotizacion-native-section scm-cotizacion-native-damage-report"><div class="scm-cotizacion-native-section-title"><div><span>Informe t&eacute;cnico</span><h3>Da&ntilde;os encontrados</h3></div><strong>' . esc_html((string) count($danos)) . ' ' . (count($danos) === 1 ? 'hallazgo' : 'hallazgos') . '</strong></div>';
    if (empty($danos)) {
      $html .= '<p class="scm-cotizacion-native-empty">Sin daños registrados.</p>';
    }
    foreach ($danos as $damageIndex => $damage) {
      $damageMedia = $this->cotizacion_media_items($this->cotizacion_split_media_refs($damage['registro_foto_dano'] ?? ''));
      $areas = array_filter([
        trim((string) ($damage['area_afectada_1'] ?? '')),
        trim((string) ($damage['area_afectada_2'] ?? '')),
        trim((string) ($damage['area_afectada_3'] ?? '')),
        trim((string) ($damage['area_afectada_4'] ?? '')),
      ]);
      $areaTitle = $areas ? implode(', ', array_map(fn($area): string => $this->cotizacion_clean_text($area), $areas)) : 'Daño evaluado';
      $html .= '<article class="scm-cotizacion-damage-card">';
      $html .= '<div class="scm-cotizacion-damage-title"><div><span>Hallazgo</span><strong>#' . esc_html((string) ($damageIndex + 1)) . '</strong></div><p>' . esc_html($areaTitle) . '</p></div>';
      $html .= '<div class="scm-cotizacion-damage-head"><div><span>Índice</span><strong>' . esc_html($this->cotizacion_clean_text($damage['indice'] ?? '-')) . '</strong></div><div><span>Corresponde a</span><strong>' . esc_html($this->cotizacion_clean_text($damage['a_quien_corresponde'] ?? '-')) . '</strong></div><div><span>Nivel</span><strong>' . esc_html($this->cotizacion_clean_text($damage['nivel_dano'] ?? '-')) . '</strong></div><div><span>Tiempo de atención</span><strong>' . esc_html($this->cotizacion_clean_text($damage['tiempo_atencion'] ?? '-')) . '</strong></div></div>';
      $html .= '<div class="scm-cotizacion-native-tags">' . (empty($areas) ? '<span>-</span>' : implode('', array_map(fn($area): string => '<span>' . esc_html($this->cotizacion_clean_text($area)) . '</span>', $areas))) . '</div>';
      $html .= '<div class="scm-cotizacion-native-rich"><h4>Descripción del daño</h4>' . $this->cotizacion_rich_text($damage['descripcion_dano'] ?? '') . '<h4>Consecuencia</h4>' . $this->cotizacion_rich_text($damage['consecuencia'] ?? '') . '</div>';
      $html .= $this->render_cotizacion_media_grid($damageMedia, 'Sin registro fotográfico.');
      $html .= '</article>';
    }
    $html .= '</section>';

    $html .= '<section class="scm-cotizacion-native-section"><h3>Presupuesto</h3>';
    $html .= $this->render_cotizacion_materials_budget_rows($materiales, $row);
    $html .= '<div class="scm-cotizacion-native-material-offers"><div class="scm-cotizacion-native-section-title"><div><span>Soportes de materiales</span><h3>Ofertas de materiales</h3></div></div><div class="scm-cotizacion-native-two-col">';
    $html .= '<div><h4>Mejores ofertas</h4>' . $this->render_cotizacion_media_grid($mejorOferta, 'Sin mejor oferta adjunta.') . '</div>';
    $html .= '<div><h4>Otras ofertas</h4>' . $this->render_cotizacion_media_grid($otrasOfertas, 'No se presentó ninguna otra oferta.') . '</div>';
    $html .= '</div></div>';
    $html .= $this->render_cotizacion_budget_rows('Mano de obra', $mano, ['total_mano_obra'], $row);
    $html .= $this->render_cotizacion_budget_rows('Equipos / maquinarias', $equipos, ['total_maquinarias'], $row);
    $html .= $this->render_cotizacion_budget_rows('Otros costos', $otros, ['total_otros_costos'], $row);
    $html .= '<div class="scm-cotizacion-native-total-box">';
    $administrationLabel = 'Administración ' . esc_html((string) ($row['porcentaje_admon'] ?? '0')) . '%';
    $ivaLabel = 'IVA ' . esc_html((string) ($row['iva'] ?? '0')) . '%';
    foreach ([
      'Subtotal materiales' => $row['total_materiales'] ?? 0,
      'Mano de obra' => $row['total_mano_obra'] ?? 0,
      'Equipos' => $row['total_maquinarias'] ?? 0,
      'Otros costos' => $row['total_otros_costos'] ?? 0,
      $administrationLabel => $row['total_admon'] ?? 0,
      $ivaLabel => $row['iva_admon'] ?? 0,
    ] as $label => $value) {
      $html .= '<div><span>' . $label . '</span><strong>' . esc_html($this->format_cop_currency($value)) . '</strong></div>';
    }
    $html .= '<div class="is-grand-total"><span>Total cotización</span><strong>' . esc_html($totalCotizacion) . '</strong></div>';
    $html .= '</div></section>';

    if ($internal) {
      $html .= '<section class="scm-cotizacion-native-section scm-cotizacion-native-balances"><div class="scm-cotizacion-native-section-title"><div><span>Control financiero</span><h3>Saldos de la cotizaci&oacute;n</h3></div></div>';
      $html .= $this->render_cotizacion_balance_table($row);
      $html .= '</section>';
    }

    $html .= '<section class="scm-cotizacion-native-section"><h3>Observaciones y perturbación</h3>';
    if (trim((string) ($row['observaciones'] ?? '')) !== '') {
      $html .= '<div class="scm-cotizacion-native-note">' . $this->cotizacion_rich_text($row['observaciones']) . '</div>';
    }
    $html .= '<div class="scm-cotizacion-native-grid">';
    foreach ([
      'Perturbación sugerida' => trim((string) ($row['perturbacion'] ?? '')) . '%',
      'Bonificación sugerida' => $this->format_cop_currency($row['valor_bonificacion'] ?? 0),
      'Días calculados' => (string) ($row['dias_afectacion_calculados'] ?? '-'),
      'Área afectada' => trim((string) ($row['area_afectada'] ?? '')) !== '' ? trim((string) ($row['area_afectada'] ?? '')) . ' m2' : '-',
      'Tipo inmueble' => (string) ($row['tipo_inmueble'] ?? '-'),
      'Destinación' => (string) ($row['destinacion'] ?? '-'),
    ] as $label => $value) {
      $html .= '<div><span>' . esc_html($label) . '</span><strong>' . esc_html($this->cotizacion_clean_text($value)) . '</strong></div>';
    }
    $html .= '</div>';
    if (!empty($resumen['criterios']) && is_array($resumen['criterios'])) {
      $html .= '<h4>Criterios seleccionados</h4><ol class="scm-cotizacion-native-criteria">';
      foreach ($resumen['criterios'] as $criterion) {
        $html .= '<li>' . esc_html((string) $criterion) . '</li>';
      }
      $html .= '</ol>';
    }
    if (trim((string) ($row['justificacion_perturbacion'] ?? '')) !== '') {
      $html .= '<h4>Justificación</h4><div class="scm-cotizacion-native-note">' . $this->cotizacion_rich_text($row['justificacion_perturbacion']) . '</div>';
    }
    $html .= '</section>';

    $html .= '<section class="scm-cotizacion-native-section scm-cotizacion-native-legal"><h3>Favor tener en cuenta</h3><p>Cuando las reparaciones sean responsabilidad de los propietarios, el administrador informará la novedad. Si no se atiende dentro del plazo contractual, la administración podrá realizar la gestión y descontar el valor correspondiente del canon de arrendamiento, de acuerdo con el contrato de mandato vigente.</p></section>';
    $html .= '<footer class="scm-cotizacion-native-footer"><div><span>Responsable de cotización</span><strong>' . esc_html($responsableCotizacion['nombre'] !== '' ? $responsableCotizacion['nombre'] : '-') . '</strong><p>' . esc_html($responsableCotizacion['cargo'] !== '' ? $responsableCotizacion['cargo'] : 'Responsable de cotización') . '</p><p>Email: ' . esc_html($responsableCotizacion['email'] !== '' ? $responsableCotizacion['email'] : '-') . '</p><p>Celular: ' . esc_html($responsableCotizacion['celular'] !== '' ? $responsableCotizacion['celular'] : '-') . '</p></div><div><span>Elaboró la cotización</span><strong>' . esc_html($creadorNombre !== '' ? $creadorNombre : '-') . '</strong><p>Email: ' . esc_html($creadorEmail !== '' ? $creadorEmail : '-') . '</p><p>Celular: ' . esc_html($creadorCelular !== '' ? $creadorCelular : '-') . '</p></div><div><span>Empresa</span><strong>SKC SuCasa Inmobiliaria</strong><p>NIT 900623242-4</p><p>Cartagena de Indias - Colombia</p></div></footer>';
    return $html . '</article>';
  }

  /**
   * Lo que respondió el destinatario (estado, fecha, motivo, financiación con su plazo y observación). Solo sale cuando
   * la cotización ya tiene respuesta; el plazo vive en el crédito del propietario ligado a la cotización.
   * @param array<string,mixed> $row
   */
  private function render_cotizacion_response_summary(array $row): string
  {
    $estado = $this->cotizacion_clean_text($row['estado'] ?? $row['estado_respuesta_cotizacion_mantenimiento'] ?? '');
    if (in_array(strtolower($estado), ['', 'esperando respuesta'], true)) {
      return '';
    }
    $isRejected = in_array(strtolower($estado), ['desaprobada', 'desaprobado'], true);
    $fields = ['Respuesta' => $estado];
    $fecha = $this->cotizacion_date_label($row['fecha_respuesta'] ?? '');
    if ($fecha !== '-') {
      $fields['Fecha de respuesta'] = $fecha;
    }
    $motivo = $this->cotizacion_clean_text($row['motivo'] ?? '');
    if ($isRejected || $motivo !== '') {
      $fields['Motivo'] = $motivo !== '' ? $motivo : 'Sin motivo registrado';
    }
    if (!$isRejected) {
      $financiacion = $this->cotizacion_clean_text($row['financiacion'] ?? '');
      $isFinanced = in_array(strtolower($financiacion), ['si', 'sí'], true);
      $fields['¿Requiere financiación?'] = $isFinanced ? 'Sí' : ($financiacion !== '' ? $financiacion : 'Sin respuesta');
      if ($isFinanced) {
        $term = 0;
        try {
          $credit = (new \SCM\Modules\OwnerCredits\OwnerCreditService($this->db))->byQuote((int) ($row['_ID'] ?? 0));
          $term = (int) ($credit['requested_term'] ?? 0);
        } catch (\Throwable $error) {
          error_log('[quote_response_term] ' . $error->getMessage());
        }
        if ($term > 0) {
          $fields['Plazo solicitado'] = $term . ($term === 1 ? ' mes' : ' meses');
        }
      }
    }

    $html = '<section class="scm-cotizacion-native-section scm-cotizacion-native-response"><div class="scm-cotizacion-native-section-title"><div><span>Respuesta del destinatario</span><h3>Respuesta a la cotizaci&oacute;n</h3></div></div>';
    $html .= '<div class="scm-cotizacion-native-grid">';
    foreach ($fields as $label => $value) {
      $html .= '<div><span>' . esc_html($label) . '</span><strong>' . esc_html($value) . '</strong></div>';
    }
    $html .= '</div>';
    $observacion = trim((string) ($row['observacion_respuesta'] ?? ''));
    if ($observacion !== '') {
      // Se guarda como texto plano con saltos de línea ("Respondido por: ..." va en su propio renglón).
      $note = $observacion === strip_tags($observacion) ? '<p>' . nl2br(esc_html($observacion)) . '</p>' : $this->cotizacion_rich_text($observacion);
      $html .= '<h4>Observaci&oacute;n</h4><div class="scm-cotizacion-native-note">' . $note . '</div>';
    }
    return $html . '</section>';
  }

  private function cotizacion_date_label($raw): string
  {
    $ts = $this->parse_cotizacion_timestamp($raw);
    return $ts > 0 ? date('d-m-Y', $ts) : '-';
  }

  private function parse_cotizacion_timestamp($raw): int
  {
    $value = trim((string) $raw);
    if ($value === '') {
      return 0;
    }
    if (preg_match('/^\d{13}$/', $value)) {
      return (int) floor(((int) $value) / 1000);
    }
    if (preg_match('/^\d{10}$/', $value)) {
      return (int) $value;
    }
    $ts = strtotime($value);
    return $ts > 0 ? $ts : 0;
  }

  private function cotizacion_clean_text($value): string
  {
    $text = (string) $value;
    for ($i = 0; $i < 3; $i++) {
      $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if ($decoded === $text) {
        break;
      }
      $text = $decoded;
    }
    $text = strip_tags($text);
    $text = preg_replace('/\s+/', ' ', $text) ?: '';
    return trim($text);
  }

  /** @param array<string,mixed> $row @param array<int,string> $keys */
  private function cotizacion_first_non_empty(array $row, array $keys): string
  {
    foreach ($keys as $key) {
      if (!array_key_exists($key, $row)) {
        continue;
      }
      $value = $this->cotizacion_clean_text($row[$key]);
      if ($value !== '' && $value !== '-') {
        return $value;
      }
    }
    return '';
  }

  /**
   * Responsable de la cotización: el coordinador (quien la envía) con sus propios datos de contacto; sin coordinador,
   * quien la elaboró. "Elaboró la cotización" se muestra aparte con los datos del creador.
   * @return array{nombre:string,cargo:string,email:string,celular:string}
   */
  private function cotizacion_responsable_contact(array $row): array
  {
    $coordinator = $this->cotizacion_first_non_empty($row, ['responsable_cotizacion', 'responsable', 'coordinador']);
    if ($coordinator !== '') {
      return [
        'nombre' => $coordinator,
        'cargo' => $this->cotizacion_first_non_empty($row, ['cargo_responsable_cotizacion', 'cargo_responsable', 'cargo_coordinador']),
        'email' => $this->cotizacion_first_non_empty($row, ['email_responsable_cotizacion', 'correo_responsable_cotizacion', 'email_responsable', 'correo_responsable', 'email_coordinador', 'correo_coordinador']),
        'celular' => $this->cotizacion_first_non_empty($row, ['celular_responsable_cotizacion', 'telefono_responsable_cotizacion', 'celular_responsable', 'telefono_responsable', 'celular_coordinador', 'telefono_coordinador']),
      ];
    }
    return [
      'nombre' => $this->cotizacion_first_non_empty($row, [
        'responsable_cotizacion',
        'responsable',
        'creador',
        'coordinador',
        'id_empleado',
      ]),
      'cargo' => $this->cotizacion_first_non_empty($row, [
        'cargo_responsable_cotizacion',
        'cargo_responsable',
        'cargo_creador',
        'cargo_coordinador',
      ]),
      'email' => $this->cotizacion_first_non_empty($row, [
        'email_responsable_cotizacion',
        'correo_responsable_cotizacion',
        'email_responsable',
        'correo_responsable',
        'email_creador',
        'correo_creador',
        'email_coordinador',
        'correo_coordinador',
      ]),
      'celular' => $this->cotizacion_first_non_empty($row, [
        'celular_responsable_cotizacion',
        'telefono_responsable_cotizacion',
        'celular_responsable',
        'telefono_responsable',
        'celular_creador',
        'telefono_creador',
        'celular_coordinador',
        'telefono_coordinador',
      ]),
    ];
  }

  private function cotizacion_days_label($value): string
  {
    $text = $this->cotizacion_clean_text($value);
    if ($text === '' || $text === '-') {
      return '-';
    }
    $numeric = $this->parse_cop_number($text);
    if ($numeric === null) {
      return $text;
    }
    $days = (int) round($numeric);
    if ($days <= 0) {
      return '-';
    }
    return $days . ' ' . ($days === 1 ? 'día' : 'días');
  }

  /** @return array<string,mixed> */
  private function cotizacion_revision_row(array $row): array
  {
    $idRevision = trim((string) ($row['id_revision'] ?? ''));
    if ($idRevision === '') {
      return [];
    }
    $tipo = strtolower(trim((string) ($row['tipo_mantenimiento'] ?? '')));
    $tableName = strpos($tipo, 'prevent') !== false ? 'jet_cct_revision_preventiva' : 'jet_cct_revision_correctiva';
    $table = $this->db->table($tableName);
    if (!$this->table_exists($table)) {
      return [];
    }
    return $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$idRevision]) ?: [];
  }

  /** @return array<int,array<string,mixed>> */
  private function cotizacion_parse_list($raw): array
  {
    if (is_array($raw)) {
      $value = $raw;
    } else {
      $text = trim((string) $raw);
      if ($text === '') {
        return [];
      }
      $value = @unserialize($text, ['allowed_classes' => false]);
      if ($value === false && $text !== 'b:0;') {
        $json = json_decode($text, true);
        $value = is_array($json) ? $json : [];
      }
    }
    if (!is_array($value)) {
      return [];
    }
    $out = [];
    foreach ($value as $item) {
      if (is_array($item)) {
        $out[] = $item;
      }
    }
    return $out;
  }

  /** @return array<string,mixed> */
  private function cotizacion_parse_json($raw): array
  {
    $json = json_decode((string) $raw, true);
    return is_array($json) ? $json : [];
  }

  /** @return array<int,string> */
  private function cotizacion_split_ids($raw): array
  {
    $ids = preg_split('/[,\s]+/', trim((string) $raw)) ?: [];
    $out = [];
    foreach ($ids as $id) {
      $id = preg_replace('/\D+/', '', $id) ?: '';
      if ($id !== '') {
        $out[$id] = $id;
      }
    }
    return array_values($out);
  }

  /** @return array<int,string> */
  private function cotizacion_split_media_refs($raw): array
  {
    $parts = preg_split('/[\s,]+/', trim((string) $raw)) ?: [];
    $out = [];
    foreach ($parts as $part) {
      $part = html_entity_decode(trim((string) $part), ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if ($part === '') {
        continue;
      }
      if (
        preg_match('/^https?:\/\//i', $part)
        || str_contains($part, 'file.php?')
        || preg_match('/^[a-f0-9]{24}_[0-9]+\.[a-z0-9]{1,8}$/D', basename($part))
      ) {
        $out[$part] = $part;
        continue;
      }
      $id = preg_replace('/\D+/', '', $part) ?: '';
      if ($id !== '') {
        $out[$id] = $id;
      }
    }
    return array_values($out);
  }

  private function cotizacion_local_file_name_from_ref(string $ref): string
  {
    $ref = html_entity_decode(trim($ref), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($ref === '') {
      return '';
    }
    $basename = basename((string) parse_url($ref, PHP_URL_PATH));
    if (preg_match('/^[a-f0-9]{24}_[0-9]+\.[a-z0-9]{1,8}$/D', $basename)) {
      return $basename;
    }
    $query = (string) parse_url($ref, PHP_URL_QUERY);
    if ($query !== '') {
      parse_str($query, $params);
      $name = basename((string) ($params['n'] ?? ''));
      if (preg_match('/^[a-f0-9]{24}_[0-9]+\.[a-z0-9]{1,8}$/D', $name)) {
        return $name;
      }
    }
    if (str_contains($ref, 'file.php?') && preg_match('/[?&]n=([^&]+)/', $ref, $matches)) {
      $name = basename(rawurldecode((string) ($matches[1] ?? '')));
      if (preg_match('/^[a-f0-9]{24}_[0-9]+\.[a-z0-9]{1,8}$/D', $name)) {
        return $name;
      }
    }
    return '';
  }

  /** @param array<int,string> $ids @return array<int,array<string,string>> */
  private function cotizacion_media_items(array $ids): array
  {
    if (empty($ids)) {
      return [];
    }
    $storedFiles = \SCM\Support\StoredFileService::fromRuntime();
    $directItems = [];
    $numericIds = [];
    foreach ($ids as $ref) {
      $ref = trim((string) $ref);
      if ($ref === '') {
        continue;
      }
      if (ctype_digit($ref)) {
        $numericIds[] = $ref;
        continue;
      }
      $localName = $this->cotizacion_local_file_name_from_ref($ref);
      if ($localName !== '' && $storedFiles->pathFor($localName) === null) {
        $directItems[] = [
          'id' => '',
          'title' => $localName,
          'url' => '',
          'mime' => '',
          'missing' => '1',
        ];
        continue;
      }
      $url = $localName !== ''
        ? $storedFiles->urlFor($localName)
        : (preg_match('/^https?:\/\//i', $ref) ? $ref : $storedFiles->urlFor($ref));
      $path = (string) parse_url($url, PHP_URL_PATH);
      $title = $localName !== '' ? $localName : (basename($path) ?: 'Imagen adjunta');
      $extension = strtolower(pathinfo($localName !== '' ? $localName : $path, PATHINFO_EXTENSION));
      $mime = match ($extension) {
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        default => 'image/jpeg',
      };
      $directItems[] = [
        'id' => '',
        'title' => $title,
        'url' => $url,
        'mime' => $mime,
      ];
    }
    $posts = $this->db->table('posts');
    if (!$numericIds || !$this->table_exists($posts)) {
      return $directItems;
    }
    $placeholders = implode(',', array_fill(0, count($numericIds), '?'));
    $rows = $this->db->getResults("SELECT ID, post_title, guid, post_mime_type FROM `{$posts}` WHERE ID IN ({$placeholders})", $numericIds);
    $out = $directItems;
    foreach ($rows as $row) {
      $url = trim((string) ($row['guid'] ?? ''));
      if ($url === '') {
        continue;
      }
      $out[] = [
        'id' => (string) ($row['ID'] ?? ''),
        'title' => trim((string) ($row['post_title'] ?? 'Documento')),
        'url' => $url,
        'mime' => trim((string) ($row['post_mime_type'] ?? '')),
      ];
    }
    return $out;
  }

  /** @param array<int,array<string,string>> $items */
  private function render_cotizacion_media_grid(array $items, string $empty): string
  {
    if (empty($items)) {
      return '<p class="scm-cotizacion-native-empty">' . esc_html($empty) . '</p>';
    }
    $html = '<div class="scm-cotizacion-media-grid">';
    foreach ($items as $item) {
      $isImage = strpos(strtolower($item['mime'] ?? ''), 'image/') === 0;
      $title = $this->cotizacion_clean_text($item['title'] !== '' ? $item['title'] : 'Ver adjunto');
      if (($item['missing'] ?? '') === '1' || trim((string) ($item['url'] ?? '')) === '') {
        $html .= '<div class="scm-cotizacion-media-item is-missing"><span class="scm-cotizacion-media-file">No disponible</span><strong>' . esc_html($title !== '' ? $title : 'Adjunto no disponible') . '</strong><small>El archivo ya no está en el almacenamiento.</small></div>';
        continue;
      }
      $html .= '<a href="' . esc_attr($item['url']) . '" target="_blank" rel="noopener noreferrer" class="scm-cotizacion-media-item"' . ($isImage ? ' data-scm-lightbox="1" data-scm-lightbox-title="' . esc_attr($title !== '' ? $title : 'Imagen adjunta') . '"' : '') . '>';
      if ($isImage) {
        $html .= '<img src="' . esc_attr($item['url']) . '" alt="' . esc_attr($title !== '' ? $title : 'Imagen adjunta') . '">';
      } else {
        $html .= '<span class="scm-cotizacion-media-file">Documento</span>';
      }
      $html .= '<strong>' . esc_html($title !== '' ? $title : 'Ver adjunto') . '</strong></a>';
    }
    return $html . '</div>';
  }

  /** @param array<int,array<string,mixed>> $items @param array<string,mixed> $row */
  private function render_cotizacion_materials_budget_rows(array $items, array $row): string
  {
    $html = '<div class="scm-cotizacion-budget-block scm-cotizacion-materials-budget"><h4>Materiales</h4>';
    if (empty($items)) {
      $html .= '<p class="scm-cotizacion-native-empty">Sin items registrados.</p>';
    } else {
      $html .= '<div class="scm-cotizacion-table-wrap"><table class="scm-cotizacion-budget-table scm-cotizacion-materials-table"><thead><tr><th>Proveedor / material</th><th>Valor</th></tr></thead><tbody>';
      foreach ($items as $item) {
        $description = $this->cotizacion_first_matching_value($item, ['proveedor_materiales', 'provedor_materiales', 'descripcion_materiales', 'descipcion_materiales', 'descripcion', 'descipcion', 'material', 'referencia', 'prove']);
        $lineValue = $this->cotizacion_budget_item_total($item);
        $html .= '<tr>'
          . '<td>' . esc_html($description !== '' ? $description : '-') . '</td>'
          . '<td>' . esc_html($this->format_cop_currency($lineValue)) . '</td>'
          . '</tr>';
      }
      $html .= '</tbody></table></div>';
    }
    $html .= '<div class="scm-cotizacion-budget-subtotal"><span>Total materiales</span><strong>' . esc_html($this->format_cop_currency($this->cotizacion_money_value($row, ['total_materiales']))) . '</strong></div>';
    return $html . '</div>';
  }

  /** @param array<int,array<string,mixed>> $items @param array<int,string> $totalKeys */
  private function render_cotizacion_budget_rows(string $title, array $items, array $totalKeys, array $row): string
  {
    $html = '<div class="scm-cotizacion-budget-block"><h4>' . esc_html($title) . '</h4>';
    if (empty($items)) {
      $html .= '<p class="scm-cotizacion-native-empty">Sin items registrados.</p>';
    } else {
      $html .= '<table class="scm-cotizacion-budget-table"><thead><tr><th>Descripción / proveedor</th><th>Valor</th></tr></thead><tbody>';
      foreach ($items as $item) {
        $label = $this->cotizacion_first_matching_value($item, ['prove', 'descipcion', 'descripcion', 'actividad', 'concepto', 'detalle']);
        $value = $this->cotizacion_budget_item_total($item);
        $html .= '<tr><td>' . esc_html($label !== '' ? $this->cotizacion_clean_text($label) : '-') . '</td><td>' . esc_html($this->format_cop_currency($value)) . '</td></tr>';
      }
      $html .= '</tbody></table>';
    }
    $html .= '<div class="scm-cotizacion-budget-subtotal"><span>Total ' . esc_html(strtolower($title)) . '</span><strong>' . esc_html($this->format_cop_currency($this->cotizacion_money_value($row, $totalKeys))) . '</strong></div>';
    return $html . '</div>';
  }

  /** @param array<string,mixed> $row */
  private function render_cotizacion_balance_table(array $row): string
  {
    $rows = [
      ['Materiales', ['total_materiales'], ['saldo_materiales']],
      ['Mano de obra', ['total_mano_obra'], ['saldo_obra']],
      ['Equipos / maquinarias', ['total_maquinarias'], ['saldo_maquinarias']],
      ['Otros costos', ['total_otros_costos'], ['saldo_otros_costo']],
    ];
    $html = '<div class="scm-cotizacion-table-wrap"><table class="scm-cotizacion-balance-table"><thead><tr><th>Categor&iacute;a</th><th>Presupuesto</th><th>Saldo disponible</th></tr></thead><tbody>';
    $budgetTotal = 0.0;
    $balanceTotal = 0.0;
    foreach ($rows as [$label, $budgetKeys, $balanceKeys]) {
      $budget = $this->cotizacion_money_value($row, $budgetKeys);
      $balance = $this->cotizacion_money_value($row, $balanceKeys);
      $budgetTotal += $budget;
      $balanceTotal += $balance;
      $html .= '<tr><th scope="row">' . esc_html($label) . '</th><td>' . esc_html($this->format_cop_currency($budget)) . '</td><td>' . esc_html($this->format_cop_currency($balance)) . '</td></tr>';
    }
    $html .= '</tbody><tfoot><tr class="is-total"><th scope="row">Total</th><td>' . esc_html($this->format_cop_currency($budgetTotal)) . '</td><td>' . esc_html($this->format_cop_currency($balanceTotal)) . '</td></tr></tfoot>';
    return $html . '</table></div>';
  }

  /** @param array<string,mixed> $item @param array<int,string> $needles */
  private function cotizacion_first_matching_value(array $item, array $needles): string
  {
    foreach ($needles as $needle) {
      foreach ($item as $key => $value) {
        $keyNorm = strtolower((string) $key);
        if (strpos($keyNorm, $needle) !== false) {
          $cleanValue = $this->cotizacion_clean_text($value);
          if ($cleanValue !== '') {
            return $cleanValue;
          }
        }
      }
    }
    return '';
  }

  /** @param array<string,mixed> $item */
  private function cotizacion_budget_item_total(array $item): string
  {
    foreach (['valor_total_materiales', 'valor_total_item_mo', 'valor_total_mano', 'valor_total_otros_equi', 'valor_total_otros_costos', 'total'] as $key) {
      if (array_key_exists($key, $item) && trim((string) $item[$key]) !== '') {
        $parsed = $this->cotizacion_parse_budget_number($item[$key]);
        if ($parsed > 0) {
          return $this->cotizacion_clean_text($item[$key]);
        }
      }
    }
    foreach ([
      ['cantidad_materiales', 'valor_unitario_materiales'],
      ['cantidad_mano', 'valor_mano'],
      ['cantidad_otros_equi', 'valor_otros_equi'],
      ['cantidad_otros_costos', 'valor_otros_costos'],
    ] as [$quantityKey, $unitValueKey]) {
      if (!array_key_exists($quantityKey, $item) || !array_key_exists($unitValueKey, $item)) {
        continue;
      }
      $quantity = $this->cotizacion_parse_budget_number($item[$quantityKey]);
      $unitValue = $this->cotizacion_parse_budget_number($item[$unitValueKey]);
      if ($quantity > 0 && $unitValue > 0) {
        return (string) ($quantity * $unitValue);
      }
    }
    foreach (['valor_materiales', 'valor_mano', 'valor_otros_equi', 'valor_otros_costos', 'valor_maquinarias'] as $key) {
      if (array_key_exists($key, $item) && trim((string) $item[$key]) !== '') {
        return $this->cotizacion_clean_text($item[$key]);
      }
    }
    return $this->cotizacion_first_matching_value($item, ['valor', 'total', 'saldo']);
  }

  private function cotizacion_parse_budget_number($value): float
  {
    $raw = trim((string) $value);
    if ($raw === '') {
      return 0.0;
    }
    $normalized = preg_replace('/[^\d,.\-]/', '', $raw) ?: '';
    if ($normalized === '') {
      return 0.0;
    }
    if (str_contains($normalized, ',') && str_contains($normalized, '.')) {
      $normalized = str_replace('.', '', $normalized);
      $normalized = str_replace(',', '.', $normalized);
    } elseif (str_contains($normalized, ',')) {
      $normalized = str_replace(',', '.', $normalized);
    }
    return is_numeric($normalized) ? (float) $normalized : 0.0;
  }

  private function cotizacion_rich_text($value): string
  {
    $html = (string) $value;
    for ($i = 0; $i < 3; $i++) {
      $decoded = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if ($decoded === $html) {
        break;
      }
      $html = $decoded;
    }
    $html = strip_tags($html, '<p><br><strong><b><em><i><ul><ol><li>');
    $html = preg_replace('/<([a-z][a-z0-9]*)\b[^>]*>/i', '<$1>', $html) ?: '';
    $html = trim($html);
    return $html !== '' ? $html : '<p>-</p>';
  }

  /** @param array<string,mixed> $row @param array<int,string> $keys */
  /** Variables del % de administración sugerido (una lectura por petición). */
  private function quoteFeeConfig(): array
  {
    static $config = null;
    return $config ??= (new \SCM\Modules\QuoteFee\QuoteFeeSettings($this->db))->read();
  }

  private function cotizacion_money_value(array $row, array $keys): float
  {
    foreach ($keys as $key) {
      if (!array_key_exists($key, $row)) {
        continue;
      }
      $value = $this->parse_cop_number($row[$key]);
      if ($value !== null) {
        return $value;
      }
    }
    return 0.0;
  }

  private function parse_cop_number($value): ?float
  {
    if (is_int($value) || is_float($value)) {
      return (float) $value;
    }
    $text = trim((string) $value);
    if ($text === '' || $text === '-') {
      return null;
    }
    $text = preg_replace('/[^\d,.\-]/', '', $text) ?: '';
    if ($text === '' || $text === '-') {
      return null;
    }
    $hasComma = strpos($text, ',') !== false;
    $hasDot = strpos($text, '.') !== false;
    if ($hasComma && $hasDot) {
      $text = str_replace('.', '', $text);
      $text = str_replace(',', '.', $text);
    } elseif ($hasComma) {
      $text = str_replace(',', '.', $text);
    }
    return is_numeric($text) ? (float) $text : null;
  }

  private function format_cop_currency($value): string
  {
    $amount = $this->parse_cop_number($value);
    if ($amount === null) {
      $amount = 0.0;
    }
    return '$' . number_format((float) $amount, 0, ',', '.');
  }

  private function render_cotizaciones_mantenimiento_pagination(array $pagination): string
  {
    $page = max(1, (int) ($pagination['page'] ?? 1));
    $totalPages = max(1, (int) ($pagination['total_pages'] ?? 1));
    $total = max(0, (int) ($pagination['total'] ?? 0));
    if ($total <= 0) {
      return '';
    }
    $html = '<div class="scm-pagination-card card"><div class="scm-pagination-summary">Pagina ' . esc_html((string) $page) . ' de ' . esc_html((string) $totalPages) . ' | Total: ' . esc_html((string) $total) . '</div><div class="scm-pagination-controls">';
    foreach ([1 => '&laquo;', max(1, $page - 1) => '&lsaquo;'] as $p => $label) {
      $html .= '<button type="button" class="scm-page-btn btn btn-sm btn-outline scm-page-btn-generic" data-tab="cotizaciones_mantenimiento" data-page="' . esc_attr((string) $p) . '"' . ($page <= 1 ? ' disabled' : '') . '>' . $label . '</button>';
    }
    for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++) {
      $html .= '<button type="button" class="scm-page-btn btn btn-sm scm-page-btn-generic ' . ($i === $page ? 'btn-primary is-active' : 'btn-outline') . '" data-tab="cotizaciones_mantenimiento" data-page="' . esc_attr((string) $i) . '">' . esc_html((string) $i) . '</button>';
    }
    foreach ([min($totalPages, $page + 1) => '&rsaquo;', $totalPages => '&raquo;'] as $p => $label) {
      $html .= '<button type="button" class="scm-page-btn btn btn-sm btn-outline scm-page-btn-generic" data-tab="cotizaciones_mantenimiento" data-page="' . esc_attr((string) $p) . '"' . ($page >= $totalPages ? ' disabled' : '') . '>' . $label . '</button>';
    }
    return $html . '</div></div>';
  }

  /** @return array<string,string> */
  private function parse_pending_shell_filters(array $input, string $prefix): array
  {
    $clean = static fn($value): string => trim((string) ($value ?? ''));

    return [
      'mes' => $clean($input[$prefix . 'mes'] ?? ''),
      'anio' => $clean($input[$prefix . 'anio'] ?? date('Y')),
      'empleado' => $clean($input[$prefix . 'id_empleado'] ?? ''),
      'tuvo' => $clean($input[$prefix . 'tuvo_preventiva'] ?? ''),
      'inmueble' => $clean($input[$prefix . 'inmueble'] ?? ''),
      'propietario' => $clean($input[$prefix . 'propietario'] ?? ''),
      'arrendatario' => $clean($input[$prefix . 'arrendatario'] ?? ''),
      'contrato' => $clean($input[$prefix . 'contrato'] ?? ''),
      'id_ticket' => $clean($input[$prefix . 'caso'] ?? $input[$prefix . 'ticket'] ?? $input[$prefix . 'id_ticket'] ?? ''),
    ];
  }

  private function render_pending_preventivas_shell(array $input): string
  {
    $view = new \SCM\Modules\Pending\PendingView();
    $html = $view->renderPreventivasPanel(
      $this->parse_pending_shell_filters($input, 'spp_'),
      [],
      [],
      0,
      (string) date('Y'),
      $this->maintenancePortfolioSelect(\SCM\Modules\Pending\PublicServicesUi::INPUT)
    );

    return str_replace(
      'No hay contratos pendientes con los filtros actuales.',
      'Abre esta pestaña para cargar preventivas pendientes.',
      $html
    );
  }

  private function render_pending_servicios_publicos_shell(array $input): string
  {
    $view = new \SCM\Modules\Pending\PendingView();
    $html = $view->renderServiciosPublicosPanel(
      $this->parse_pending_shell_filters($input, 'rsp_'),
      [],
      0,
      (string) date('Y')
    );

    return str_replace(
      'No hay contratos pendientes con los filtros actuales.',
      'Abre esta pestaña para cargar servicios publicos pendientes.',
      $html
    );
  }

  private function render_ticket_completion_acts_shell(array $input): string
  {
    $view = new \SCM\Modules\TicketCompletion\CompletionView();
    $filters = [
      'estado' => 'pending',
      'caso' => trim((string) ($input['sacta_caso'] ?? '')),
      'inmueble' => trim((string) ($input['sacta_inmueble'] ?? '')),
      'contrato' => trim((string) ($input['sacta_contrato'] ?? '')),
      'firmante' => trim((string) ($input['sacta_firmante'] ?? '')),
      'page' => 1,
      'per_page' => 30,
    ];
    if (isset($input['sacta_estado']) && is_scalar($input['sacta_estado'])) {
      $filters['estado'] = trim((string) $input['sacta_estado']) ?: 'pending';
    }

    return $view->dashboardPanel(
      $filters,
      [],
      ['pending' => 0, 'signed' => 0, 'cancelled' => 0, 'all' => 0],
      0,
      ['page' => 1, 'per_page' => 30, 'total' => 0, 'total_pages' => 1],
      new \SCM\Modules\TicketCompletion\CompletionService(new \SCM\Modules\TicketCompletion\CompletionRepository($this->db), SCM_APP_SECRET, SCM_BASE_URL),
      $this->canDeleteAnyTicketCompletionActs(),
      $this->maintenancePortfolioSelect(\SCM\Modules\Pending\PublicServicesUi::INPUT)
    );
  }

  /** @return array<string,mixed> */
  private function get_web_ticket_statistics(): array
  {
    $table = $this->db->table('jet_cct_tickets');
    if (!$this->table_exists($table)) {
      return [
        'total' => 0,
        'abiertos' => 0,
        'en_proceso' => 0,
        'cerrados' => 0,
        'por_estado_comercial' => [],
        'por_estado_administrativo' => [],
      ];
    }

    if ($this->column_exists($table, 'creador_por')) {
      $creadorExpr = "LOWER(TRIM(COALESCE(`creador_por`, '')))";
      $webWhere = "({$creadorExpr} <> '' AND {$creadorExpr} <> 'funcionario')";
    } else {
      $webWhere = '0 = 1';
    }

    $estadoExpr = $this->column_exists($table, 'estado') ? "LOWER(TRIM(COALESCE(`estado`, '')))" : "''";
    $estadoAdminExpr = $this->column_exists($table, 'estado_administrativo') ? "LOWER(TRIM(COALESCE(`estado_administrativo`, '')))" : "''";
    $closedExpr = "({$estadoExpr} IN ('cerrado', 'resuelto', 'finalizado') OR {$estadoAdminExpr} IN ('cerrado', 'resuelto', 'finalizado'))";

    $row = $this->db->getRow(
      "SELECT
        COUNT(1) AS total,
        SUM(CASE WHEN {$estadoExpr} = 'nuevo' AND NOT {$closedExpr} THEN 1 ELSE 0 END) AS abiertos,
        SUM(CASE WHEN {$estadoExpr} = 'en proceso' AND NOT {$closedExpr} THEN 1 ELSE 0 END) AS en_proceso,
        SUM(CASE WHEN {$closedExpr} THEN 1 ELSE 0 END) AS cerrados
       FROM `{$table}`
       WHERE {$webWhere}"
    ) ?: [];

    $byCommercial = [];
    if ($this->column_exists($table, 'estado_comercial')) {
      $rows = $this->db->getResults(
        "SELECT TRIM(COALESCE(`estado_comercial`, 'Sin estado')) AS label, COUNT(1) AS total
         FROM `{$table}`
         WHERE {$webWhere}
         GROUP BY TRIM(COALESCE(`estado_comercial`, 'Sin estado'))
         ORDER BY total DESC, label ASC"
      );
      foreach ($rows as $item) {
        $label = trim((string) ($item['label'] ?? ''));
        $byCommercial[$label !== '' ? $label : 'Sin estado'] = (int) ($item['total'] ?? 0);
      }
    }

    $byAdmin = [];
    if ($this->column_exists($table, 'estado_administrativo')) {
      $rows = $this->db->getResults(
        "SELECT TRIM(COALESCE(`estado_administrativo`, 'Sin estado')) AS label, COUNT(1) AS total
         FROM `{$table}`
         WHERE {$webWhere}
         GROUP BY TRIM(COALESCE(`estado_administrativo`, 'Sin estado'))
         ORDER BY total DESC, label ASC"
      );
      foreach ($rows as $item) {
        $label = trim((string) ($item['label'] ?? ''));
        $byAdmin[$label !== '' ? $label : 'Sin estado'] = (int) ($item['total'] ?? 0);
      }
    }

    return [
      'total' => (int) ($row['total'] ?? 0),
      'abiertos' => (int) ($row['abiertos'] ?? 0),
      'en_proceso' => (int) ($row['en_proceso'] ?? 0),
      'cerrados' => (int) ($row['cerrados'] ?? 0),
      'por_estado_comercial' => $byCommercial,
      'por_estado_administrativo' => $byAdmin,
    ];
  }

  /**
   * Quita del runtime las acciones AJAX que el cargo no tiene en el catálogo de permisos: el JS ya trata
   * una acción ausente como no disponible (oculta o no ejecuta), y el servidor la rechaza igualmente.
   * @param array<string,string> $actions @return array<string,string>
   */
  private function filterRuntimeActionsByPermission(array $actions): array
  {
    $required = [
      'export_cases_excel' => 'case_export_excel',
      'contacts_update' => 'case_contacts_edit',
      'classify_magnitude' => 'case_magnitude_calculate',
      'crear_ticket_administrativo' => 'admin_case_create',
      'aprobar_reporte_administrativo' => 'admin_report_review',
      'desaprobar_reporte_administrativo' => 'admin_report_review',
      'public_services_liquidator_generate' => 'public_services_liquidation_generate',
      'rent_increase_letters_create' => 'rent_increase_letter_create',
      'collection_portfolio_import' => 'collection_import',
      'collection_portfolio_action' => 'collection_action',
      'canon_insurance_audit_import' => 'canon_audit_import',
      'canon_insurance_audit_observation' => 'canon_audit_edit',
      'canon_insurance_audit_link_mandate' => 'canon_audit_edit',
      'canon_insurance_audit_update_request' => 'canon_audit_edit',
      'canon_insurance_audit_update_platform_values' => 'canon_audit_edit',
      'admin_notifications_send' => 'notifications_send',
      'admin_notifications_import' => 'notifications_import',
      'admin_notifications_payment_receipts_import' => 'notifications_import',
      'admin_notifications_payment_receipts_confirm' => 'notifications_import',
      'admin_notifications_queue_delete' => 'notifications_queue_delete',
      'admin_notifications_community_save' => 'notifications_community_edit',
      'admin_notifications_community_link' => 'notifications_community_edit',
      'admin_notifications_community_catalog_add' => 'notifications_community_edit',
    ];
    foreach ($required as $actionKey => $permission) {
      if (isset($actions[$actionKey]) && !$this->canUseDashboardAction($permission)
        && !($actionKey === 'export_cases_excel' && $this->canManageDashboardPermissions())) {
        unset($actions[$actionKey]);
      }
    }
    return $actions;
  }

  /** Tarjeta KPI con el estilo de Mantenimiento: etiqueta, icono, valor y barra de color ($tone). */
  private function render_kpi_card(string $valueId, string $label, string $icon, string $tone, $value, string $dataKpi = ''): string
  {
    return '<div class="scm-kpi scm-kpi-tone-' . esc_attr($tone) . '"' . ($dataKpi !== '' ? ' data-kpi="' . esc_attr($dataKpi) . '"' : '') . '>'
      . '<div class="scm-kpi-header"><span class="scm-kpi-label">' . esc_html(mb_strtoupper($label, 'UTF-8')) . '</span><span class="material-symbols-outlined scm-kpi-icon">' . esc_html($icon) . '</span></div>'
      . '<div class="scm-kpi-value-row"><span class="scm-kpi-value" id="' . esc_attr($valueId) . '">' . esc_html((string) $value) . '</span></div>'
      . '<div class="scm-kpi-indicator"></div>'
      . '</div>';
  }

  /** Fila "Magnitud del caso" con su título; $idPrefix: 'scm-' o 'scm-<pestaña>-'. */
  private function render_magnitude_kpis(string $idPrefix, array $stats): string
  {
    $cards = [
      'critico' => ['Críticos', 'local_fire_department'],
      'alto' => ['Altos', 'warning'],
      'medio' => ['Medios', 'info'],
      'bajo' => ['Bajos', 'check_circle'],
    ];
    $html = '<div class="scm-kpis-group scm-kpis-magnitude-group" data-scm-kpi-group="magnitud">'
      . '<div class="scm-kpis-group-title"><span class="material-symbols-outlined">local_fire_department</span>Magnitud del caso</div>'
      . '<div class="scm-kpis scm-kpis-stitch scm-kpis-magnitude">';
    foreach ($cards as $key => [$label, $icon]) {
      $html .= '<div class="scm-kpi scm-kpi-magnitud scm-kpi-' . esc_attr($key) . '" data-kpi="' . esc_attr($key) . '">'
        . '<div class="scm-kpi-header"><span class="scm-kpi-label">' . esc_html(mb_strtoupper($label, 'UTF-8')) . '</span><span class="material-symbols-outlined scm-kpi-icon">' . esc_html($icon) . '</span></div>'
        . '<div class="scm-kpi-value-row"><span class="scm-kpi-value" id="' . esc_attr($idPrefix . 'kpi-magnitud-' . $key) . '">' . esc_html((string) ($stats['magnitud_' . $key] ?? 0)) . '</span></div>'
        . '<div class="scm-kpi-indicator scm-kpi-indicator-' . esc_attr($key) . '"></div>'
        . '</div>';
    }
    return $html . '</div></div>';
  }

  /**
   * KPIs de las pestañas Preventiva, Entrega, Recibo, Contractual, Contable y Certificaciones con el
   * mismo diseño de Mantenimiento: cada pestaña muestra solo los indicadores que le aplican.
   */
  private function render_generic_tab_kpis(string $tabKey, array $stats, string $prefix = ''): string
  {
    $prefix = $prefix !== '' ? $prefix : 'scm-' . $tabKey . '-';
    $cards = [['total', 'Total', 'inbox', 'navy', 'total']];
    if ($tabKey === 'entrega') {
      $cards[] = ['con-rev-entrega', 'Con revisión de entrega', 'fact_check', 'blue', 'con_revision_entrega'];
      $cards[] = ['sin-rev-entrega', 'Sin revisión de entrega', 'visibility_off', 'slate', 'sin_revision_entrega'];
      $cards[] = ['con-inventario', 'Con inventario', 'inventory_2', 'green', 'con_inventario'];
      $cards[] = ['sin-inventario', 'Sin inventario', 'inventory', 'orange', 'sin_inventario'];
    } elseif (in_array($tabKey, ['todos', 'contractual', 'servicios_publicos', 'contable', 'certificaciones', 'otros'], true)) {
      $cards[] = ['nuevo', 'Nuevo', 'fiber_new', 'blue', 'estado_nuevo'];
      $cards[] = ['en-proceso', 'En proceso', 'pending', 'orange', 'estado_en_proceso'];
    } elseif ($tabKey === 'recibo') {
      $cards[] = ['con-cita', 'Con cita', 'event_available', 'green', 'con_cita'];
      $cards[] = ['sin-cita', 'Sin cita', 'event_busy', 'orange', 'sin_cita'];
      $cards[] = ['con-rev-recibo', 'Con revisión de recibo', 'fact_check', 'blue', 'con_revision_recibo'];
      $cards[] = ['sin-rev-recibo', 'Sin revisión de recibo', 'visibility_off', 'slate', 'sin_revision_recibo'];
    } else {
      $cards[] = ['con-cotz', 'Con cotización', 'receipt_long', 'green', 'con_cotizacion'];
      $cards[] = ['sin-cotz', 'Sin cotización', 'note_add', 'orange', 'sin_cotizacion'];
      $cards[] = ['con-prev', 'Con revisión', 'fact_check', 'blue', 'con_revision'];
      $cards[] = ['sin-prev', 'Sin revisión', 'visibility_off', 'slate', 'sin_revision'];
    }
    if ($tabKey === 'preventiva') {
      $cards[] = ['danos-si', 'Con daños', 'report', 'red', 'danos_si'];
      $cards[] = ['danos-no', 'Sin daños', 'verified', 'teal', 'danos_no'];
    }

    $main = '';
    foreach ($cards as [$suffix, $label, $icon, $tone, $statKey]) {
      $main .= $this->render_kpi_card($prefix . 'kpi-' . $suffix, $label, $icon, $tone, $stats[$statKey] ?? 0, $suffix === 'total' ? 'total' : '');
    }
    // Magnitud y "¿Quién ejecuta?" solo aplican a Mantenimiento (en "Mis casos") y Preventiva.
    $withCaseRows = in_array($tabKey, ['mantenimiento', 'preventiva'], true);
    $more = ($withCaseRows ? $this->render_magnitude_kpis($prefix, $stats) : '')
      . ($withCaseRows ? $this->render_executor_kpis($prefix, $stats) : '');

    return '<div class="scm-kpis-accordion" data-scm-kpis-accordion>'
      . '<div class="scm-kpis scm-kpis-stitch scm-kpis-main" style="--scm-kpi-cols: ' . count($cards) . '">' . $main . '</div>'
      . '<div class="scm-kpis-more" id="' . esc_attr($prefix . 'kpis-more') . '">' . $more . '</div>'
      . $this->render_kpis_toggle($prefix . 'kpis-more')
      . '</div>';
  }

  /** Botón del acordeón de KPIs (celular: "Ver más"; PC: permite ocultarlos). */
  private function render_kpis_toggle(string $controls): string
  {
    return '<button type="button" class="scm-kpis-toggle" data-scm-kpis-toggle aria-expanded="false" aria-controls="' . esc_attr($controls) . '">'
      . '<span data-scm-kpis-toggle-label>Ver más indicadores</span>'
      . '<span class="material-symbols-outlined" aria-hidden="true">expand_more</span>'
      . '</button>';
  }

  /** Fila "¿Quién ejecuta?" (ver docs/ejecutado-caso.md); $idPrefix: 'scm-' o 'scm-<pestaña>-'. */
  private function render_executor_kpis(string $idPrefix, array $stats): string
  {
    $cards = [
      'inmobiliaria' => ['Inmobiliaria', 'apartment'],
      'propietario' => ['Propietario', 'person'],
      'arrendatario' => ['Arrendatario', 'key'],
      'copropiedad' => ['Copropiedad', 'domain'],
      'sin_definir' => ['Sin definir', 'help'],
    ];
    $html = '<div class="scm-kpis-executor-group"><div class="scm-kpis-executor-title"><span class="material-symbols-outlined">engineering</span>&iquest;Qui&eacute;n ejecuta?</div>'
      . '<div class="scm-kpis scm-kpis-stitch scm-kpis-executor">';
    foreach ($cards as $key => [$label, $icon]) {
      $slug = str_replace('_', '-', $key);
      $html .= '<div class="scm-kpi scm-kpi-executor-' . esc_attr($slug) . '" data-kpi="ejecuta-' . esc_attr($slug) . '">'
        . '<div class="scm-kpi-header"><span class="scm-kpi-label">' . esc_html(mb_strtoupper($label, 'UTF-8')) . '</span><span class="material-symbols-outlined scm-kpi-icon">' . esc_html($icon) . '</span></div>'
        . '<div class="scm-kpi-value-row"><span class="scm-kpi-value" id="' . esc_attr($idPrefix . 'kpi-ejecuta-' . $slug) . '">' . esc_html((string) ($stats['ejecuta_' . $key] ?? 0)) . '</span></div>'
        . '<div class="scm-kpi-indicator scm-kpi-indicator-ejecuta-' . esc_attr($slug) . '"></div>'
        . '</div>';
    }
    return $html . '</div></div>';
  }
}
