<?php

namespace SCM\App;

use SCM\Core\Database;
use SCM\Core\Auth;
use SCM\Support\DashboardAlertTabs;
use SCM\Support\FuncionarioOptions;

final class SuCasaControlServiciosInmobiliarios
{
  use \SCM\App\Concerns\HandlesTicketWorkflowActions;
  use \SCM\App\Concerns\HandlesTicketCompletion;
  use \SCM\App\Concerns\HandlesCorrectiveReviewActions;
  use \SCM\App\Concerns\HandlesPreventiveReviewActions;
  use \SCM\App\Concerns\HandlesDeliveryReviewActions;
  use \SCM\App\Concerns\HandlesMaintenanceActions;
  use \SCM\App\Concerns\HandlesOwnerCredits;
  use \SCM\App\Concerns\HandlesDailyTaskReminder;
  use \SCM\App\Concerns\HandlesTools;
  use \SCM\App\Concerns\HandlesAdministrativeReports;
  use \SCM\App\Concerns\HandlesMaintenanceOrdersPanel;
  use \SCM\App\Concerns\HandlesLeaseContracts;
  use \SCM\App\Concerns\HandlesClosingSheets;
  use \SCM\App\Concerns\HandlesPublicPqrActions;
  use \SCM\App\Concerns\HandlesPanelCaseCreation;
  use \SCM\App\Concerns\HandlesAdministrativeNotifications;
  use \SCM\App\Concerns\HandlesCollectionManagement;
  use \SCM\App\Concerns\HandlesCanonInsuranceAudits;
  use \SCM\App\Concerns\HandlesCaseSurveys;
  use \SCM\App\Concerns\HandlesEmployeeSettingsTransfer;
  use \SCM\App\Concerns\HandlesRentIncreaseLetters;
  use \SCM\App\Concerns\HandlesPublicServicesLiquidator;
  use \SCM\App\Concerns\HandlesPropertyHistoryActions;
  use \SCM\App\Concerns\HandlesContractMovements;
  use \SCM\App\Concerns\HandlesContractNotes;
  use \SCM\App\Concerns\HandlesAutologinLinks;
  use \SCM\App\Concerns\HandlesContractOwnership;
  use \SCM\App\Concerns\HandlesLegalCases;
  use \SCM\App\Concerns\HandlesOrganizationManager;
  use \SCM\App\Concerns\HandlesMetricsPanels;
  use \SCM\App\Concerns\RendersPublicPqr;
  use \SCM\App\Concerns\RendersDashboard;
  use \SCM\App\Concerns\HandlesInventoryActions;
  use \SCM\App\Concerns\HandlesDeliverySignatures;
  use \SCM\App\Concerns\HandlesDeliveryActActions;
  use \SCM\App\Concerns\HandlesReceiptActions;
  use \SCM\App\Concerns\HandlesReceiptInsurer;
  use \SCM\App\Concerns\HandlesManualCaseCharges;
  use \SCM\App\Concerns\HandlesInternalWhatsAppAlerts;

  const AJAX_ACTION      = 'scm_filtrar';
  const AJAX_SEGUIMIENTO = 'scm_guardar_seguimiento';
  const AJAX_NOTA        = 'scm_guardar_nota';
  const AJAX_TICKET_RESPONSE = 'scm_responder_ticket';
  const AJAX_POSTPONE_TICKET = 'scm_postergar_ticket';
  const AJAX_STATUS_TICKETS = 'scm_filtrar_tickets_estado';
  const AJAX_MY_TICKETS = 'scm_mis_tickets';
  const AJAX_EXPORT_CASES_EXCEL = 'scm_exportar_casos_excel';
  const AJAX_COTIZACIONES_MANTENIMIENTO = 'scm_cotizaciones_mantenimiento';
  const AJAX_DELETE_COTIZACION = 'scm_eliminar_cotizacion_mantenimiento';
  const AJAX_APPROVE_COTIZACION = 'scm_aprobar_cotizacion_mantenimiento';
  const AJAX_COTIZACION_FORM_CONTEXT = 'scm_cotizacion_mantenimiento_form_context';
  const AJAX_COTIZACION_SAVE = 'scm_guardar_cotizacion_mantenimiento';
  const AJAX_COTIZACION_ORDER_CONTEXT = 'scm_cotizacion_order_context';
  const AJAX_COTIZACION_ORDER_SAVE = 'scm_cotizacion_order_save';
  const AJAX_COTIZACION_BANK_SAVE = 'scm_cotizacion_bank_save';
  const AJAX_COTIZACION_ORDER_RESPONSE = 'scm_cotizacion_order_response';
  const AJAX_COTIZACION_MANTENIMIENTO_PDF = 'scm_cotizacion_mantenimiento_pdf';
  const AJAX_COTIZACION_ORDER_PDF = 'scm_cotizacion_order_pdf';
  const AJAX_SEND_COTIZACION_MANTENIMIENTO = 'scm_enviar_cotizacion_mantenimiento';
  const AJAX_ACTIVATE_TICKET = 'scm_activar_ticket';
  const AJAX_COTIZACION_RESPONSE = 'scm_responder_cotizacion';
  const AJAX_REPAIR_FOLLOWUP_NOTICE = 'scm_seguimiento_reparaciones_cotizacion';
  const AJAX_CLOSE_TICKET = 'scm_cerrar_ticket';
  const AJAX_TICKET_COMPLETION = 'scm_ticket_acta';
  const AJAX_TICKET_COMPLETION_LIST = 'scm_ticket_actas_satisfaccion';
  const AJAX_CORRECTIVE_REVIEW = 'scm_revision_correctiva';
  const AJAX_PREVENTIVE_REVIEW = 'scm_revision_preventiva';
  const AJAX_DELIVERY_REVIEW = 'scm_revision_entrega';
  const AJAX_INVENTORY = 'scm_inventario';
  const AJAX_DELIVERY_ACT = 'scm_acta_entrega';
  const AJAX_RECEIPT_REVIEW = 'scm_revision_recibo';
  const AJAX_RECEIPT_ACT = 'scm_acta_recibo';
  const AJAX_RECEIPT_INSURER = 'scm_recibo_aseguradora';
  const AJAX_CASE_MANUAL_CHARGE = 'scm_cobro_manual';
  const AJAX_INVENTORY_DRAFT = 'scm_inventario_borrador';
  const AJAX_DELIVERY_PROCESS_LIST = 'scm_proceso_entrega_listar';
  const AJAX_INVENTORY_DUPLICATE = 'scm_inventario_duplicar';
  const AJAX_INVENTORY_VOICE = 'scm_inventario_voz';
  const AJAX_CONTACTS_UPDATE = 'scm_actualizar_contactos';
  const AJAX_TODOS           = 'scm_todos_casos';
  const AJAX_ENTREGA         = 'scm_entrega';
  const AJAX_PREVENTIVA      = 'scm_preventiva';
  const AJAX_RECIBO          = 'scm_recibo';
  const AJAX_CONTABLE        = 'scm_contable';
  const AJAX_CERTIFICACIONES = 'scm_certificaciones';
  const AJAX_CONTRACTUAL     = 'scm_contractual';
  const AJAX_SERVICIOS_PUBLICOS_CASOS = 'scm_servicios_publicos_casos';
  const AJAX_PREVENTIVAS_PENDIENTES = 'scm_preventivas_pendientes';
  const AJAX_SERVICIOS_PUBLICOS_PENDIENTES = 'scm_servicios_publicos_pendientes';
  const AJAX_REVISION_SERVICIOS_PUBLICOS = 'scm_revision_servicios_publicos';
  const AJAX_PUBLIC_SERVICES_LIQUIDATOR_SEARCH = 'scm_liquidador_servicios_publicos_buscar';
  const AJAX_PUBLIC_SERVICES_LIQUIDATOR_CALCULATE = 'scm_liquidador_servicios_publicos_calcular';
  const AJAX_PUBLIC_SERVICES_LIQUIDATOR_GENERATE = 'scm_liquidador_servicios_publicos_generar';
  const AJAX_REPORTES_ADMINISTRATIVOS_PENDIENTES = 'scm_reportes_administrativos_pendientes';
  const AJAX_ADMIN_DUE_CALENDAR = 'scm_admin_due_calendar';
  const AJAX_DASHBOARD_ALERTS = 'scm_dashboard_alerts';
  /** Alerta que ya existía: conserva su propio ajuste (`admin_due_popup_cargo_ids`) y su popup. */
  const ALERT_ADMIN_DUE = 'admin_due';
  const ALERT_REMINDER_EMAIL = 'recordatorio_correo';
  const ALERT_REMINDER_WHATSAPP = 'recordatorio_whatsapp';
  const ALERT_DUE_VIEW_ALL = 'vencimientos_ver_todos';
  const AJAX_ADMIN_DUE_CASE = 'scm_admin_due_case';
  const AJAX_ADMIN_DUE_SETTINGS_SAVE = 'scm_admin_due_settings_save';
  const AJAX_CONTRATOS_ARRENDAMIENTO = 'scm_contratos_arrendamiento';
  const AJAX_CONTRATO_RECIBIDO = 'scm_contrato_recibido';
  const AJAX_CONTRATO_ULTIMA_PREVENTIVA = 'scm_contrato_ultima_preventiva';
  const AJAX_CREAR_TICKET_ADMINISTRATIVO = 'scm_crear_ticket_administrativo';
  const AJAX_APROBAR_REPORTE_ADMINISTRATIVO = 'scm_aprobar_reporte_administrativo';
  const AJAX_DESAPROBAR_REPORTE_ADMINISTRATIVO = 'scm_desaprobar_reporte_administrativo';
  const AJAX_DAMAGE_MAGNITUDE = 'damage_magnitude_tickets';
  const AJAX_CLASSIFY_MAGNITUDE = 'scm_clasificar_magnitud';
  const AJAX_SAVE_CASE_MAGNITUDE = 'scm_guardar_magnitud_caso';
  const AJAX_EDIT_CASE_DATA = 'scm_editar_datos_caso';
  const AJAX_SAVE_PROPERTY_LOCATION = 'scm_guardar_ubicacion_inmueble';
  const AJAX_TRASLADAR_CASO = 'scm_trasladar_caso';
  const AJAX_ASIGNAR_PQR_PUBLICO = 'scm_asignar_pqr_publico';
  const AJAX_GUARDAR_CORRESPONSABLE_PQR_PUBLICO = 'scm_guardar_corresponsable_pqr_publico';
  const AJAX_GUARDAR_NOTIF_RESPONSABLE_PQR = 'scm_guardar_notif_responsable_pqr';
  const AJAX_TICKET_TOPIC_SETTINGS_SAVE = 'scm_ticket_topic_settings_save';
  const AJAX_CASE_CATALOG_SETTINGS_SAVE = 'scm_case_catalog_settings_save';
  const AJAX_FILTER_PQR_PUBLICO = 'scm_filtrar_pqr_publico';
  const AJAX_DASHBOARD_PERMISSIONS_READ = 'scm_dashboard_permissions_read';
  const AJAX_DASHBOARD_PERMISSIONS_SAVE = 'scm_dashboard_permissions_save';
  const AJAX_CALENDAR_CITA_NOTIFY = 'scm_calendar_cita_notificar';
  const AJAX_ADMIN_NOTIFICATIONS_RECIPIENTS = 'scm_admin_notifications_recipients';
  const AJAX_ADMIN_NOTIFICATIONS_PANEL = 'scm_admin_notifications_panel';
  const AJAX_ADMIN_NOTIFICATIONS_STATS = 'scm_admin_notifications_stats';
  const AJAX_ADMIN_NOTIFICATIONS_SEND = 'scm_admin_notifications_send';
  const AJAX_ADMIN_NOTIFICATIONS_IMPORT = 'scm_admin_notifications_import';
  const AJAX_ADMIN_NOTIFICATIONS_PAYMENT_RECEIPTS_IMPORT = 'scm_admin_notifications_payment_receipts_import';
  const AJAX_ADMIN_NOTIFICATIONS_QUEUE = 'scm_admin_notifications_queue';
  const AJAX_ADMIN_NOTIFICATIONS_QUEUE_DELETE = 'scm_admin_notifications_queue_delete';
  const AJAX_ADMIN_NOTIFICATIONS_QUEUE_MESSAGE = 'scm_admin_notifications_queue_message';
  const AJAX_ADMIN_NOTIFICATIONS_FILTERED_IDS = 'scm_admin_notifications_filtered_ids';
  const AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_GET = 'scm_admin_notifications_community_get';
  const AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_SAVE = 'scm_admin_notifications_community_save';
  const AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_CONTRACTS = 'scm_admin_notifications_community_contracts';
  const AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_LINK = 'scm_admin_notifications_community_link';
  const AJAX_ADMIN_NOTIFICATIONS_COMMUNITY_CATALOG_ADD = 'scm_admin_notifications_community_catalog_add';
  const AJAX_ADMIN_NOTIFICATIONS_PAYMENT_RECEIPTS_CONFIRM = 'scm_admin_notifications_payment_receipts_confirm';
  const AJAX_ADMIN_NOTIFICATIONS_QUEUE_EXPORT = 'scm_admin_notifications_queue_export';
  const AJAX_ADMIN_NOTIFICATIONS_COLLECTION = 'scm_admin_notifications_collection';
  const AJAX_ADMIN_NOTIFICATIONS_COLLECTION_OPTIONS = 'scm_admin_notifications_collection_options';
  const AJAX_ADMIN_NOTIFICATIONS_COLLECTION_QUEUE = 'scm_admin_notifications_collection_queue';
  const AJAX_ADMIN_NOTIFICATIONS_COLLECTION_LOG = 'scm_admin_notifications_collection_log';
  const AJAX_COLLECTION_PORTFOLIO_IMPORT = 'scm_collection_portfolio_import';
  const AJAX_COLLECTION_PORTFOLIO_ACTION = 'scm_collection_portfolio_action';
  const AJAX_COLLECTION_PORTFOLIO_PDF = 'scm_collection_portfolio_pdf';
  const AJAX_COLLECTION_PORTFOLIO_TIMELINE = 'scm_collection_portfolio_timeline';
  const AJAX_COLLECTION_QUEUE_MESSAGE = 'scm_collection_queue_message';
  const AJAX_INTERNAL_NOTIFICATIONS_SAVE = 'scm_internal_notifications_save';
  const AJAX_INTERNAL_EVENTS_SYNC = 'scm_internal_events_sync';
  const AJAX_PUBLIC_PQR_SETTINGS_READ = 'scm_public_pqr_settings_read';
  const AJAX_INTERNAL_NOTIFICATIONS_READ = 'scm_internal_notifications_read';
  const AJAX_METRICS_EXECUTION = 'scm_metricas_ejecucion_funcionario';
  const AJAX_DASHBOARD_HOME = 'scm_dashboard_inicio';
  const AJAX_PROPERTY_HISTORY_REPORT = 'scm_historial_inmueble_consultar';
  const AJAX_PROPERTY_HISTORY_PDF = 'scm_historial_inmueble_pdf';
  const AJAX_CONTRACT_TERMINATION_REQUESTS = 'scm_solicitudes_terminacion_contrato';
  const AJAX_CONTRACT_TERMINATION_RESPOND = 'scm_responder_terminacion_contrato';
  const AJAX_CONTRACT_REQUEST_DELETE = 'scm_eliminar_solicitud_contractual';
  const AJAX_CONTRACT_REQUEST_REOPEN = 'scm_reabrir_solicitud_contractual';
  const AJAX_CONTRACT_NON_RENEWAL_REQUESTS = 'scm_solicitudes_no_prorroga_contrato';
  const AJAX_CONTRACT_NON_RENEWAL_RESPOND = 'scm_responder_no_prorroga_contrato';
  const AJAX_CONTRACTS_ENDING_MONTHS = 'scm_contratos_por_terminar';
  const AJAX_CONTRACTS_ENDING_CREATE_RETENTION = 'scm_contratos_por_terminar_retencion';
  const AJAX_CONTRACTS_ENDING_IMPORT_PREVIEW = 'scm_contratos_por_terminar_import_preview';
  const AJAX_CONTRACTS_ENDING_IMPORT_APPLY = 'scm_contratos_por_terminar_import_apply';
  const AJAX_CONTRACTS_ENDING_RENEWAL_SAVE = 'scm_contratos_renovacion_guardar';
  const AJAX_CONTRACTS_ENDING_HISTORY = 'scm_contratos_renovacion_historial';
  const AJAX_CONTRACTS_ENDING_HISTORY_MANAGE = 'scm_contratos_historial_gestionar';
  const AJAX_CONTRACTS_ENDING_CASE = 'scm_contratos_caso';
  const AJAX_CONTRACT_RECEIPT_SETTINGS_READ = 'scm_contratos_recibo_configuracion';
  const AJAX_CONTRACT_RECEIPT_SETTINGS_SAVE = 'scm_contratos_recibo_configuracion_guardar';
  const AJAX_DASHBOARD_METRICS = 'scm_dashboard_metricas';
  const AJAX_CONTRACT_MOVEMENTS = 'scm_ocupaciones_desocupaciones';
  const AJAX_CONTRACT_SIMI_AUDIT = 'scm_auditoria_simi_contrato';
  const AJAX_CONTRACT_END_DATE = 'scm_contrato_fecha_fin';
  const AJAX_CASE_METRICS = 'scm_metricas_casos';
  const AJAX_QUOTE_METRICS = 'scm_metricas_cotizaciones';
  const AJAX_MAINTENANCE_METRICS = 'scm_metricas_mantenimiento';
  const AJAX_MAINTENANCE_COST_BENEFIT = 'scm_metricas_costo_beneficio';
  const AJAX_QUOTE_RESPONSE_DATE = 'scm_metricas_cotizacion_fecha_respuesta';
  const AJAX_QUOTE_ASSIGN_PROPERTY = 'scm_metricas_cotizacion_inmueble';
  const AJAX_QUOTE_LEDGER_UPDATE = 'scm_metricas_cotizacion_valores';
  const AJAX_QUOTE_LEDGER = 'scm_metricas_cotizaciones_auxiliar';
  const AJAX_CONTRACT_OWNERS = 'scm_funcionario_contratos';
  const AJAX_CONTRACT_OWNERS_SAVE = 'scm_funcionario_contratos_guardar';
  /** Acciones que no se conceden por defecto a cargos sin permisos configurados. */
  const SENSITIVE_DEFAULT_ACTIONS = ['maintenance_view_all', 'contract_history_manage', 'contract_owner_change', 'contract_end_date_update', 'quote_order_delete', 'case_export_excel', 'owner_credit_decide', 'owner_credit_manage', 'owner_credit_configure', 'owner_credit_accounting', 'admin_report_manage', 'admin_report_edit_values', 'admin_report_view_all', 'admin_report_payments', 'admin_report_accounts', 'market_stats_admin', 'cleaning_internal_view', 'cleaning_configure', 'quote_fee_configure', 'survey_configure', 'calendar_categories_configure', 'quote_reset_dev', 'closing_sheet_respond', 'closing_sheet_policy_configure', 'legal_case_manage', 'legal_case_send', 'legal_case_config', 'legal_case_export', 'org_manager_view', 'org_manager_manage', 'org_manager_delete', 'org_manager_transfer', 'org_manager_export'];
  /** Herramientas de pruebas: hasta guardar permisos solo las tiene el cargo de desarrollo (Asistente de Desarrollo TI). */
  const DEVELOPER_DEFAULT_ACTIONS = ['quote_reset_dev'];
  const DEVELOPER_CARGOS = ['13'];
  /** Acciones que existían antes del catálogo ampliado; las demás heredan permisos hasta guardar (applyNewDashboardActionDefaults). */
  const LEGACY_DASHBOARD_ACTION_KEYS = [
    'case_followup', 'case_schedule', 'case_note', 'case_postpone', 'case_respond', 'contract_history_manage', 'case_transfer',
    'case_activate', 'case_close', 'case_edit_magnitude', 'case_edit_data', 'case_edit_executor', 'case_completion_act',
    'corrective_review_manage', 'preventive_review_manage', 'preventive_review_send',
    'quote_manage', 'quote_create', 'quote_edit', 'quote_send', 'quote_respond', 'quote_approve', 'quote_delete',
    'quote_repair_followup', 'quote_order_view', 'quote_order_create', 'quote_order_respond', 'quote_order_delete', 'quote_acta_create',
    'contract_annexes_send', 'contract_desist', 'contract_create', 'contract_owner_change',
  ];
  const AJAX_DASHBOARD_FILTER_OPTIONS = 'scm_dashboard_filter_options';
  const AJAX_CANON_INSURANCE_AUDIT_LIST = 'scm_auditoria_canon_aseguradoras_listar';
  const AJAX_CANON_INSURANCE_AUDIT_IMPORT = 'scm_auditoria_canon_aseguradoras_importar';
  const AJAX_CANON_INSURANCE_AUDIT_OBSERVATION = 'scm_auditoria_canon_aseguradoras_observacion';
  const AJAX_CANON_INSURANCE_AUDIT_REPORT = 'scm_auditoria_canon_aseguradoras_informe';
  const AJAX_CANON_INSURANCE_AUDIT_MANDATES = 'scm_auditoria_canon_aseguradoras_mandatos';
  const AJAX_CANON_INSURANCE_AUDIT_LINK_MANDATE = 'scm_auditoria_canon_aseguradoras_vincular_mandato';
  const AJAX_CANON_INSURANCE_AUDIT_REQUESTS = 'scm_auditoria_canon_aseguradoras_solicitudes';
  const AJAX_CANON_INSURANCE_AUDIT_UPDATE_REQUEST = 'scm_auditoria_canon_aseguradoras_actualizar_solicitud';
  const AJAX_CANON_INSURANCE_AUDIT_UPDATE_PLATFORM_VALUES = 'scm_auditoria_canon_aseguradoras_actualizar_plataforma';
  const AJAX_CANON_INSURANCE_AUDIT_PURGE = 'scm_auditoria_canon_aseguradoras_borrar_pruebas';
  const AJAX_RENT_INCREASE_LETTERS_LIST = 'scm_cartas_aumento_arrendamiento_listar';
  const AJAX_RENT_INCREASE_LETTERS_CREATE = 'scm_cartas_aumento_arrendamiento_crear';
  const AJAX_MAINTENANCE_ORDERS_LIST = 'scm_ordenes_mantenimiento_listar';
  const AJAX_MAINTENANCE_ORDERS_DETAIL = 'scm_ordenes_mantenimiento_detalle';
  const AJAX_MAINTENANCE_ORDERS_DELETE = 'scm_ordenes_mantenimiento_eliminar';
  const AJAX_MAINTENANCE_ORDERS_QUOTES = 'scm_ordenes_mantenimiento_cotizaciones';
  const AJAX_LEASE_CONTRACT_VIEW = 'scm_contrato_arrendamiento_vista';
  const AJAX_LEASE_CONTRACT_SEND = 'scm_contrato_arrendamiento_enviar_anexos';
  const AJAX_LEASE_CONTRACT_DESIST = 'scm_contrato_arrendamiento_desistir';
  const AJAX_LEASE_CONTRACT_VACATE = 'scm_contrato_aviso_desocupacion';
  const AJAX_LEASE_CONTRACT_VACATE_VOID = 'scm_contrato_aviso_desocupacion_anular';
  const AJAX_VACATE_REPORT_DATA = 'scm_informe_desocupaciones_datos';
  const AJAX_VACATE_REPORT_SAVE = 'scm_informe_desocupaciones_guardar';
  const AJAX_VACATE_REPORT_SEND = 'scm_informe_desocupaciones_enviar';
  const AJAX_LEASE_CONTRACT_CREATE = 'scm_contrato_arrendamiento_crear';
  const AJAX_LEASE_CONTRACT_RESEND_ACTS = 'scm_contrato_arrendamiento_reenviar_actas';
  const AJAX_LEASE_CONTRACT_ANNEXES_OK = 'scm_contrato_arrendamiento_anexos_al_dia';
  const AJAX_CLOSING_SHEET_SAVE = 'scm_hoja_cierre_guardar';
  const AJAX_CLOSING_SHEET_LIST = 'scm_hojas_cierre_listar';
  const AJAX_CLOSING_SHEET_TENANTS = 'scm_hoja_cierre_arrendatarios';
  const AJAX_CLOSING_SHEET_TENANT_SAVE = 'scm_hoja_cierre_arrendatario_guardar';
  const AJAX_CLOSING_DOCUMENTS_UPLOAD = 'scm_documentos_cierre_subir';
  const AJAX_CLOSING_DOCUMENTS_DELETE = 'scm_documentos_cierre_eliminar';

  // Guía – Correspondencias de Daños
  const AJAX_GUIDE_GCD_READ = 'scm_guide_gcd_read';
  const AJAX_GUIDE_GCD_SAVE = 'scm_guide_gcd_save';
  const AJAX_GUIDE_GCD_DEL  = 'scm_guide_gcd_del';

  // Guía – Banco de Respuestas
  const AJAX_GUIDE_GRT_READ = 'scm_guide_grt_read';
  const AJAX_GUIDE_GRT_SAVE = 'scm_guide_grt_save';
  const AJAX_GUIDE_GRT_DEL  = 'scm_guide_grt_del';

  // Guía – Artículos Código Civil
  const AJAX_GUIDE_GAC_READ = 'scm_guide_gac_read';
  const AJAX_GUIDE_GAC_SAVE = 'scm_guide_gac_save';
  const AJAX_GUIDE_GAC_DEL  = 'scm_guide_gac_del';
  const AJAX_GUIDE_GAC_CATS = 'scm_guide_gac_cats';

  const NONCE_KEY            = 'scm_nonce';

  const DEFAULT_PREVENTIVA_URL = 'revision-preventiva.php?numero=';
  const DEFAULT_ENTREGA_URL = 'revision-entrega.php?numero=';
  const DEFAULT_CORRECTIVA_URL = 'revision-correctiva.php?numero=';
  const DEFAULT_COTIZACION_URL = 'cotizacion-mantenimiento.php?numero=';
  const DEFAULT_ACTA_URL = 'https://sucasainmobiliaria.com.co/acta-de-satisfaccion/?numero=';

  /** API propia del calendario (public/calendar-api.php); ya no se usa calendario-actividades. */
  public static function calendarApiUrl(): string
  {
    return rtrim((string) (defined('SCM_BASE_URL') ? SCM_BASE_URL : ''), '/') . '/calendar-api.php?action=';
  }

  private Database $db;
  private array $tableExistsCache = [];
  private array $columnExistsCache = [];
  private $serviciosInmobiliariosModule = null;
  private $genericTicketsModule = null;
  private $seguimientoService = null;
  private ?\SCM\Support\SchemaInspector $schemaInspector = null;
  private ?\SCM\Support\StoredFileService $storedFiles = null;

  public function __construct(Database $db)
  {
    $this->db = $db;
  }

  private static function h(string $s): string
  {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
  }

  /** @return array<string,array<string,mixed>> */
  public static function defaultGenericTicketTabDefinitions(): array
  {
    return [
      'entrega' => ['label' => 'Entrega de Inmuebles', 'temas' => ['Entrega', 'Entrega de inmuebles', 'Entrega de inmueble', 'Entregas de inmuebles'], 'prefix' => 'scmeg_'],
      'preventiva' => ['label' => 'Revisiones Preventiva', 'temas' => ['Revision preventiva', 'Revision preventivas', 'Revisiones preventiva', 'Revisiones preventivas'], 'prefix' => 'scmpv_'],
      'recibo' => ['label' => 'Recibo de Inmuebles', 'temas' => ['Recibo de inmuebles', 'Recibo de inmueble', 'Recibos de inmuebles'], 'prefix' => 'scmrc_'],
      'contable' => ['label' => 'Contable y Tributaria', 'temas' => ['Contable y tributaria', 'Contable y tributario', 'Contabilidad tributaria'], 'prefix' => 'scmco_'],
      'certificaciones' => ['label' => 'Certificaciones Tributarias', 'temas' => ['Certificaciones tributarias', 'Certificacion tributaria', 'Certificado tributario', 'Certificados tributarios'], 'prefix' => 'scmcr_'],
      'contractual' => ['label' => 'Contractual', 'temas' => ['Procesos juridicos', 'Proceso juridico', 'Solicitud contractual', 'Solicitudes contractuales', 'No prorroga de contrato', 'Terminacion de contrato', 'Retencion de contrato', 'Otros servicios'], 'prefix' => 'scmct_'],
      'servicios_publicos' => ['label' => 'Servicios Públicos', 'temas' => self::PUBLIC_SERVICES_TICKET_TOPICS, 'prefix' => 'scmsp_'],
    ];
  }

  /** Temas de la pestaña Servicios públicos; ya no se mezclan con Contractual ni con Mantenimiento. */
  public const PUBLIC_SERVICES_TICKET_TOPICS = ['Solicitud de servicios publicos', 'Solicitudes de servicios publicos', \SCM\Modules\Pending\PublicServicesCriticalTicket::TOPIC];

  /**
   * Temas (en minúscula, con y sin tilde) de la pestaña Servicios públicos, para sacarlos del
   * universo de Mantenimiento: esas solicitudes llegan con departamento "Mantenimiento".
   * @return array<int,string>
   */
  public static function publicServicesTicketTopicsLower(): array
  {
    $topics = (array) (self::configuredGenericTicketTabDefinitions()['servicios_publicos']['temas'] ?? self::PUBLIC_SERVICES_TICKET_TOPICS);
    $out = [];
    foreach ($topics as $topic) {
      $lower = mb_strtolower(trim((string) $topic), 'UTF-8');
      if ($lower === '') {
        continue;
      }
      $out[$lower] = true;
      $out[strtr($lower, ['publicos' => 'públicos', 'publico' => 'público', 'critico' => 'crítico'])] = true;
    }
    return array_keys($out);
  }

  /** @param array<string,array<string,mixed>> $defaults @return array<string,array<string,mixed>> */
  public static function configuredGenericTicketTabDefinitions(array $defaults = []): array
  {
    $defaults = $defaults !== [] ? $defaults : self::defaultGenericTicketTabDefinitions();
    $raw = [];
    if (class_exists('\SCM\Core\App')) {
      try {
        $stored = \SCM\Core\App::settings()->get('ticket_topic_tabs', []);
        if (is_array($stored)) {
          $raw = $stored;
        }
      } catch (\Throwable $e) {
        $raw = [];
      }
    }

    $out = $defaults;
    foreach ($defaults as $key => $definition) {
      $configured = self::sanitizeTicketTopicList($raw[$key] ?? null);
      if ($configured !== []) {
        $out[$key]['temas'] = $configured;
      } else {
        $out[$key]['temas'] = self::sanitizeTicketTopicList($definition['temas'] ?? []);
      }
    }

    // Configuraciones guardadas antes de existir la pestaña Servicios públicos tenían sus temas en
    // Contractual: se mueven para que un caso no salga en las dos pestañas.
    if (isset($out['servicios_publicos']) && self::sanitizeTicketTopicList($raw['servicios_publicos'] ?? null) === []) {
      $moved = array_map(static fn(string $topic): string => mb_strtolower($topic, 'UTF-8'), $out['servicios_publicos']['temas']);
      foreach ($out as $key => $definition) {
        if ($key === 'servicios_publicos') {
          continue;
        }
        $kept = array_values(array_filter((array) $definition['temas'], static fn(string $topic): bool => !in_array(mb_strtolower($topic, 'UTF-8'), $moved, true)));
        if ($kept !== []) {
          $out[$key]['temas'] = $kept;
        }
      }
    }

    return $out;
  }

  /** @param mixed $raw @return array<int,string> */
  public static function sanitizeTicketTopicList($raw): array
  {
    if (is_string($raw)) {
      $raw = preg_split('/\r\n|\r|\n|,/', $raw) ?: [];
    }
    if (!is_array($raw)) {
      return [];
    }

    $out = [];
    $seen = [];
    foreach ($raw as $item) {
      if (is_array($item)) {
        continue;
      }
      $value = trim((string) $item);
      $value = preg_replace('/\s+/u', ' ', $value) ?: $value;
      if ($value === '') {
        continue;
      }
      $key = mb_strtolower($value, 'UTF-8');
      if (!isset($seen[$key])) {
        $seen[$key] = true;
        $out[] = $value;
      }
    }

    return $out;
  }

  /** @return array<int,string> */
  /** El calendario completo del equipo: con la opción "Calendario equipo" o un cargo administrador. */
  public function calendarTeamAccess(): bool
  {
    return in_array((string) Auth::userCargo(), $this->dashboardPermissionAdminCargos(), true)
      || $this->canAccessDashboardTab('calendario_equipo');
  }

  private function dashboardPermissionAdminCargos(): array
  {
    return ['11', '12', '13', '14'];
  }

  /** @return array<string,string> */
  private function dashboardPermissionTabs(): array
  {
    // Una pestaña por opción del menú del header. "calendario_actividades", "actividades_contractuales" y
    // "metricas" ya no se configuran: se derivan de sus opciones (dashboardPermissionCompatibilityTabs).
    return [
      'mi_calendario' => 'Mi calendario',
      'calendario_equipo' => 'Calendario equipo',
      'vencimientos' => 'Vencimientos',
      'historial_inmueble' => 'Historial inmueble',
      'abiertos' => 'Casos abiertos',
      'postergados' => 'Casos postergados',
      'cerrados' => 'Casos cerrados',
      'mis_tickets' => 'Mis casos',
      'cotizaciones_mantenimiento' => 'Cotizaciones de Mantenimiento',
      'ordenes_mantenimiento' => 'Órdenes de Mantenimiento',
      'actas_satisfaccion' => 'Actas de Satisfacción',
      'notificaciones' => 'Notificaciones',
      'gestiones_cobro' => 'Gestiones de Cobro',
      'preventivas_pendientes' => 'Revisión Preventiva',
      'contratos_arrendamiento' => 'Contratos de arrendamiento',
      'contratos_por_terminar' => 'Contratos por terminar',
      'solicitudes_terminacion' => 'Solicitudes de terminación de contrato',
      'solicitudes_no_prorroga' => 'Solicitudes de no prórroga de contrato',
      'funcionario_contratos' => 'Funcionario de contratos',
      'casos_juridicos' => 'Casos jurídicos',
      'servicios_publicos_pendientes' => 'Revisiones de Servicios Públicos',
      'liquidador_servicios_publicos' => 'Liquidador de Servicios',
      'reportes_administrativos_pendientes' => 'Reportes Administrativos',
      'auditoria_canon_aseguradoras' => 'Auditoría Canon y Aseguradoras',
      'cartas_aumento' => 'Cartas de Aumento',
      'hojas_cierre' => 'Hojas de Cierre',
      'revisiones_ocupacion' => 'Revisiones antes de la ocupación',
      'inventarios_entrega' => 'Inventarios',
      'actas_entrega' => 'Actas de entrega',
      'revisiones_desocupacion' => 'Revisiones antes de la desocupación',
      'actas_revision_desocupacion' => 'Actas de revisión antes de la desocupación',
      'actas_recibo' => 'Actas de recibo',
      'metricas_casos' => 'Casos',
      'metricas_cotizaciones' => 'Cotizaciones',
      'metricas_preventivas' => 'Revisión preventiva',
      'metricas_costo_entrega_recibo' => 'Costo entrega y recibo',
      'metricas_costo_beneficio' => 'Costo-beneficio mantenimiento',
      'metricas_servicios_publicos' => 'Revisiones de servicios públicos',
      'metricas_ocupaciones' => 'Ocupaciones',
      'metricas_desocupaciones' => 'Desocupaciones',
      'metricas_ocupaciones_vs' => 'Ocupaciones vs Desocupaciones',
      'cartera_ocupaciones' => 'Ocupaciones (realizadas y pendientes por entrega)',
      'cartera_desocupaciones' => 'Desocupaciones (realizadas y por terminar)',
      'metricas_aumentos' => 'Aumentos',
      'cartera_informe_desocupaciones' => 'Informe de cartera',
      'metricas_crecimiento' => 'Crecimiento de la empresa',
      'metricas_api_docs' => 'Documentación API externas',
      'mis_presupuestos' => 'Mis presupuestos y ejecuciones',
      'reportes_gerenciales' => 'Reportes gerenciales',
      'presupuestos_funcionarios' => 'Presupuesto y ejecución de funcionario',
      'encuestas_atencion' => 'Encuestas de atención',
      'credito_propietario' => 'Créditos a propietarios',
      'herramienta_pse' => 'Generar PSE',
      'herramienta_mora' => 'Calculadora de mora',
      'herramienta_mercado' => 'Calculadora de mercado',
      'herramienta_aseo' => 'Calculadora de aseo',
      'herramienta_duplicar_inventario' => 'Duplicar inventario',
      'herramienta_ingreso_neto' => 'Simulador de ingreso neto del propietario',
      'herramienta_simulador_credito' => 'Simulador de crédito',
    ];
  }

  /** Opción del menú que no se configura por cargo: Mi gestión es de todos (HandlesOrganizationManager). */
  public const ORG_MANAGER_TAB = 'gestor_organizacional';
  /** Herramientas › Actualizar fechas fin: tampoco se configura aparte, la ve quien tiene la acción contract_end_date_update. */
  public const END_DATES_TAB = 'herramienta_fechas_fin';

  /** Vistas que muestran lo que cobra cada funcionario. */
  private const COST_METRIC_TABS = ['metricas_costo_entrega_recibo', 'metricas_costo_beneficio'];

  /** Opciones que, si alguna está permitida, habilitan el panel o la verificación agrupada. */
  private const DERIVED_DASHBOARD_TABS = [
    'calendario_actividades' => ['mi_calendario', 'calendario_equipo', 'vencimientos'],
    'actividades_contractuales' => ['contratos_por_terminar', 'solicitudes_terminacion', 'solicitudes_no_prorroga'],
    'metricas' => ['metricas_casos', 'metricas_cotizaciones', 'metricas_preventivas', 'metricas_costo_entrega_recibo', 'metricas_costo_beneficio', 'metricas_servicios_publicos', 'metricas_ocupaciones', 'metricas_desocupaciones', 'metricas_ocupaciones_vs', 'metricas_crecimiento', 'metricas_api_docs'],
    // Panel compartido de ocupaciones y desocupaciones (una consulta para todas sus vistas), también desde Actividades de cartera.
    'metricas_contratos' => ['metricas_ocupaciones', 'metricas_desocupaciones', 'metricas_ocupaciones_vs', 'metricas_por_terminar', 'metricas_aumentos', 'cartera_ocupaciones', 'cartera_desocupaciones'],
  ];

  private function canManageDashboardPermissions(): bool
  {
    return in_array(Auth::userCargo(), $this->dashboardPermissionAdminCargos(), true);
  }

  private function canManagePublicPqrSettings(): bool
  {
    return in_array(Auth::userCargo(), $this->dashboardPermissionAdminCargos(), true);
  }

  private function canManageContractReceiptSettings(): bool
  {
    return in_array(Auth::userCargo(), $this->dashboardPermissionAdminCargos(), true);
  }

  private function canManageInternalNotificationSettings(): bool
  {
    return in_array(Auth::userCargo(), $this->dashboardPermissionAdminCargos(), true);
  }

  /** @return array<string,array{label:string,items:array<string,array{label:string,description:string,channel:string}>}> */
  private function internalNotificationActionCatalog(): array
  {
    return [
      'cobranza' => [
        'label' => 'Cobranza',
        'items' => [
          'gestion_cobro' => [
            'label' => 'Gestión de cobro',
            'description' => 'Cuando se registra una gestión desde el módulo de Gestiones de cobro.',
            'channel' => 'Email interno',
          ],
          'cobro_prejuridico' => [
            'label' => 'Cobro prejurídico',
            'description' => 'Cuando se genera y envía la carta prejurídica desde Gestiones de cobro.',
            'channel' => 'Email interno',
          ],
          'contrato_siniestro' => [
            'label' => 'Contrato marcado como siniestro',
            'description' => 'Cuando un contrato se marca manualmente como siniestro desde Gestiones de cobro.',
            'channel' => 'Email interno',
          ],
        ],
      ],
      'gestion_caso' => [
        'label' => 'Gestión del caso',
        'items' => [
          'nuevo_caso_panel' => [
            'label' => 'Crear caso desde el panel',
            'description' => 'Copias del aviso de creación. El responsable asignado siempre recibe correo y, al activar las plantillas de Crear casos, WhatsApp.',
            'channel' => 'Correo y WhatsApp oficial configurable en cola',
          ],
          'respuesta_ticket' => [
            'label' => 'Responder caso',
            'description' => 'Cuando un funcionario responde un caso.',
            'channel' => 'Email interno en cola',
          ],
          \SCM\Support\CaseReplyNotifications::INTERNAL_ACTION => [
            'label' => 'Respuesta de un actor en la vista pública',
            'description' => 'Cuando el propietario, arrendatario, copropiedad o solicitante responde desde el enlace del caso. El funcionario asignado siempre recibe el aviso; aquí se agregan copias. Cada uno recibe su correo y, al activar la plantilla de respuestas, WhatsApp con enlace que abre su sesión.',
            'channel' => 'Correo y WhatsApp oficial configurable en cola',
          ],
          'seguimiento_ticket' => [
            'label' => 'Agregar seguimiento',
            'description' => 'Cuando se registra un seguimiento en el caso.',
            'channel' => 'Email interno en cola',
          ],
          'nota_ticket' => [
            'label' => 'Agregar nota',
            'description' => 'Cuando se guarda una nota. Solo avisa a los funcionarios seleccionados; no se comparte con clientes.',
            'channel' => 'Email interno en cola',
          ],
          'trasladar_caso' => [
            'label' => 'Trasladar caso',
            'description' => 'Copias del traslado al seleccionar notificar a administración. Usa estos destinatarios y no los avisos generales.',
            'channel' => 'Email interno en cola',
          ],
          'postergar_ticket' => [
            'label' => 'Postergar caso',
            'description' => 'Copias al postergar un caso y seleccionar notificar a administración.',
            'channel' => 'Email interno en cola',
          ],
          'encuesta_por_revisar' => [
            'label' => 'Encuesta de atención por revisar',
            'description' => 'Cuando alguien responde la encuesta de su caso con una mala nota o una queja. No dice qué respondió: se ve en Métricas › Encuestas de atención. Quien atendió el caso nunca lo recibe.',
            'channel' => 'Email interno en cola',
          ],
          'gestion_caso_admin' => [
            'label' => 'Avisos administrativos generales',
            'description' => 'Destinatarios internos usados cuando una acción del caso solicite notificar a administración y no tenga un evento más específico.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'agenda' => [
        'label' => 'Citas y calendario',
        'items' => [
          'agendar_cita' => [
            'label' => 'Agendar cita',
            'description' => 'Aviso interno al guardar una cita vinculada al historial de un caso. Se sincroniza desde el calendario y el cron del panel.',
            'channel' => 'Email interno en cola',
          ],
          'cita_realizada' => [
            'label' => 'Cita realizada',
            'description' => 'Aviso interno al confirmar como realizada una cita del caso. Se sincroniza desde el calendario y el cron del panel.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'servicios_publicos' => [
        'label' => 'Servicios públicos',
        'items' => [
          'servicios_publicos_critico' => ['label'=>'Revisión crítica · 72 horas','description'=>'Revisión, acta y caso Servicio publico critico con vencimiento a las 72 horas; el seleccionado recibe el recordatorio en el calendario del panel. También se informa al creador y al arrendatario.','channel'=>'WhatsApp oficial, email en cola y calendario'],
          'acta_servicios_publicos' => [
            'label' => 'Acta de servicios públicos',
            'description' => 'Cuando se genera una revisión nativa de servicios públicos y sus actas.',
            'channel' => 'Email interno',
          ],
          'liquidador_servicios_publicos' => [
            'label' => 'Liquidador de servicios públicos',
            'description' => 'Cuando se generan ordenes de reembolso desde el liquidador de servicios publicos.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'contratos' => [
        'label' => 'Contratos',
        'items' => [
          'terminacion_contrato' => [
            'label' => 'Solicitudes de terminación de contrato',
            'description' => 'Al responder se genera el acta y se cierra el caso. Marca Funcionario configurado en la respuesta y elige correo o WhatsApp. Los destinatarios internos se seleccionan aquí.',
            'channel' => 'Correo; WhatsApp opcional al responder',
          ],
          'no_prorroga_contrato' => [
            'label' => 'Solicitudes de no prórroga de contrato',
            'description' => 'Al responder se genera el acta y se cierra el caso. Marca Funcionario configurado en la respuesta y elige correo o WhatsApp. Los destinatarios internos se seleccionan aquí.',
            'channel' => 'Correo; WhatsApp opcional al responder',
          ],
          'retencion_contrato_ticket' => [
            'label' => 'Caso comercial de retención de contrato',
            'description' => 'Cuando terminación o no prórroga crea un caso comercial de retención. Sus correos y los WhatsApp al solicitante y consultor son independientes del aviso con acta.',
            'channel' => 'Email interno en cola',
          ],
          'contrato_no_salida' => [
            'label' => 'No salida del inmueble',
            'description' => 'Recordatorios programados cuando se reporta que el arrendatario no realizará la salida.',
            'channel' => 'Email interno en cola',
          ],
          'hoja_cierre_creada' => [
            'label' => 'Hoja de cierre creada',
            'description' => 'Cuando un funcionario crea la hoja de cierre de negocio de un mandato, para la revisión de servicios públicos. Reemplaza los correos fijos del formulario de WordPress.',
            'channel' => 'Email interno en cola',
          ],
          'hoja_cierre_por_responder' => [
            'label' => 'Hoja de cierre por responder',
            'description' => 'Cuando se registra la revisión de servicios públicos antes de la ocupación (o se corrige una hoja no aprobada). Cada funcionario recibe su enlace para aprobar o no aprobar la hoja sin iniciar sesión.',
            'channel' => 'Email interno en cola',
          ],
          'hoja_cierre_respondida' => [
            'label' => 'Hoja de cierre respondida',
            'description' => 'Cuando una hoja de cierre queda aprobada o no aprobada, con la observación. Quien hizo la hoja siempre recibe el aviso.',
            'channel' => 'Email interno en cola',
          ],
          'contrato_arrendamiento_creado' => [
            'label' => 'Contrato de arrendamiento creado',
            'description' => 'Cuando se crea un contrato desde un registro "No asignado". Incluye el acta de notificación de ingreso y la carta a la copropiedad si aplica.',
            'channel' => 'Email interno en cola',
          ],
          'negocio_desistido' => [
            'label' => 'Negocio desistido (hoja de cierre)',
            'description' => 'Cuando se desiste el negocio desde la hoja de cierre: el contrato No asignado queda desistido y el inmueble vuelve a En borrador para revisarlo y publicarlo. Quien hizo la hoja siempre recibe el aviso. Reemplaza los correos fijos del formulario de WordPress "Desistir negocio".',
            'channel' => 'Email interno en cola',
          ],
          'aviso_desocupacion' => [
            'label' => 'Aviso de desocupación',
            'description' => 'Cuando un funcionario registra o anula desde Contratos de arrendamiento que el arrendatario va a desocupar, con la fecha prevista, el motivo y si el inmueble está en copropiedad.',
            'channel' => 'Email interno en cola',
          ],
          'informe_desocupaciones' => [
            'label' => 'Informe de cartera (destinatarios sugeridos)',
            'description' => 'Funcionarios que salen marcados al enviar el informe mensual de cartera (ocupaciones y desocupaciones) desde Actividades de Cartera (por ejemplo, gerencia). Quien envía puede quitar o agregar funcionarios y escoger correo o WhatsApp.',
            'channel' => 'Correo y WhatsApp en cola',
          ],
          'contrato_desistido' => [
            'label' => 'Contrato de arrendamiento desistido',
            'description' => 'Cuando se marca un contrato como desistido desde Contratos de arrendamiento, con el motivo y la observación.',
            'channel' => 'Email interno en cola',
          ],
          'anexos_contrato_arrendamiento' => [
            'label' => 'Envío de anexos del contrato de arrendamiento',
            'description' => 'Copia de cada correo enviado al propietario, arrendatario y codeudores con sus anexos desde Contratos de arrendamiento, y un resumen con todas las actas de bienvenida.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'casos_juridicos' => [
        'label' => 'Casos jurídicos',
        'items' => [
          'caso_juridico_fecha_limite' => [
            'label' => 'Fecha límite de casos jurídicos',
            'description' => 'Copia del recordatorio que recibe el responsable del caso tres días antes de la fecha límite y cuando se cumple.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'creditos_propietarios' => [
        'label' => 'Créditos a propietarios',
        'items' => [
          'credito_propietario_solicitado' => [
            'label' => '1 · Solicitud y decisión · créditos de inmueble',
            'description' => 'Créditos de servicios públicos o cuotas de administración: avisa cuando se registra la solicitud (en el panel o por Guardian) y cuando se aprueba, se rechaza o se anula después de aprobado. No lleva los documentos finales: esos van en «Documentos del crédito aprobado». También recibe las solicitudes de las otras dos listas mientras no tengan funcionarios. El WhatsApp se activa en la configuración de créditos.',
            'channel' => 'Email y WhatsApp en cola',
          ],
          'credito_propietario_cotizacion' => [
            'label' => '1 · Solicitud y decisión · reparaciones y mantenimiento',
            'description' => 'Créditos de reparaciones y mantenimiento (los que nacen de una cotización con financiación Sí y los registrados en el panel o por Guardian): avisa cuando se registra la solicitud y cuando se aprueba, se rechaza o se anula después de aprobado. No lleva los documentos finales. El WhatsApp se activa en la configuración de créditos.',
            'channel' => 'Email y WhatsApp en cola',
          ],
          'credito_propietario_libre_inversion' => [
            'label' => '1 · Solicitud y decisión · libre inversión',
            'description' => 'Créditos de libre inversión (registrados en el panel o por Guardian): avisa cuando se registra la solicitud y cuando se aprueba, se rechaza o se anula después de aprobado. No lleva los documentos finales. El WhatsApp se activa en la configuración de créditos.',
            'channel' => 'Email y WhatsApp en cola',
          ],
          'credito_propietario_pagare_firmado' => [
            'label' => '2 · Pagaré firmado',
            'description' => 'Cuando un propietario firma desde su enlace el pagaré en blanco y la carta de instrucciones (una sola vez por persona). El correo trae adjunto el PDF del pagaré firmado.',
            'channel' => 'Email interno en cola',
          ],
          'credito_propietario_documentos' => [
            'label' => '3 · Documentos del crédito aprobado',
            'description' => 'Cuando se le envía (o reenvía) al propietario la respuesta del crédito aprobado: el correo trae adjuntos la carta de aprobación, los pagarés firmados y las condiciones con el plan de pagos. Sale para los tres tipos de crédito. También avisa si ese crédito se anula después. Para quien deba archivar o contabilizar los documentos (por ejemplo, contabilidad). Con el WhatsApp a funcionarios activo, también los recibe por WhatsApp.',
            'channel' => 'Email con adjuntos y WhatsApp en cola',
          ],
          'credito_propietario_contrato_termina' => [
            'label' => '4 · Contrato que termina con crédito vigente',
            'description' => 'Cuando un contrato que respalda un crédito aprobado tiene salida confirmada (aviso de desocupación, caso de recibo o carta contestada), o ya se recibió, y todavía quedan cuotas. Un aviso por contrato y fecha, en días hábiles desde las 9:00 a. m. Para quien aprueba los créditos, contabilidad y quien descuenta las cuotas. Mientras no se guarde esta lista, reciben los de solicitud y decisión.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'cartas_aumento' => [
        'label' => 'Cartas de aumento',
        'items' => [
          'carta_aumento_canon' => [
            'label' => 'Carta de aumento de canon',
            'description' => 'Cuando se genera una carta de aumento de canon desde Actividades administrativas. Quien la genera siempre recibe copia; marcarlo aquí no la repite.',
            'channel' => 'Email interno en cola',
          ],
          'carta_aumento_administracion' => [
            'label' => 'Carta de aumento de administración',
            'description' => 'Cuando se genera una carta de aumento de administración desde Actividades administrativas. Quien la genera siempre recibe copia; marcarlo aquí no la repite.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'mantenimiento' => [
        'label' => 'Mantenimiento',
        'items' => [
          'acta_enviada' => [
            'label' => 'Acta enviada o reenviada a firma',
            'description' => 'Cuando se envía, reenvía o vuelve a enviar tras editar un acta de solución o satisfacción para firma. Es un aviso aparte: no incluye el enlace personal del firmante.',
            'channel' => 'Email interno en cola',
          ],
          'acta_firmada' => [
            'label' => 'Acta firmada',
            'description' => 'Al firmar un acta de solución o satisfacción se avisa al creador original y a los funcionarios seleccionados aquí.',
            'channel' => 'Email y WhatsApp en cola',
          ],
          'revision_correctiva_creada' => [
            'label' => 'Revisión correctiva creada',
            'description' => 'Cuando se registra una revisión correctiva desde el panel.',
            'channel' => 'Email interno en cola',
          ],
          'ticket_administrativo_creado' => [
            'label' => 'Caso administrativo creado',
            'description' => 'Cuando se crea un caso administrativo nativo y se marca notificación a administración.',
            'channel' => 'Email interno en cola',
          ],
          'orden_mantenimiento_creada' => [
            'label' => 'Orden de mantenimiento creada',
            'description' => 'Cuando se crea una orden desde una cotización aprobada.',
            'channel' => 'Email interno en cola',
          ],
          'respuesta_cotizacion_mantenimiento' => [
            'label' => 'Respuesta de cotización',
            'description' => 'Al responder una cotización se avisa al creador y a los funcionarios seleccionados aquí.',
            'channel' => 'Email y WhatsApp en cola',
          ],
          'respuesta_orden_mantenimiento' => [
            'label' => 'Respuesta de orden de mantenimiento',
            'description' => 'Cuando una orden de mantenimiento se aprueba o se desaprueba.',
            'channel' => 'Email interno en cola',
          ],
          'cotizacion_mantenimiento_guardada' => [
            'label' => 'Cotización de mantenimiento guardada',
            'description' => 'Cuando se crea, edita o agrega una nota de cotización de mantenimiento desde el panel.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'entregas' => [
        'label' => 'Entregas de inmuebles (en el orden del proceso)',
        'items' => [
          'revision_entrega_creada' => [
            'label' => '1 · Revisión antes de la ocupación registrada',
            'description' => 'Cuando se registra la revisión antes de la ocupación de un caso de entrega desde el panel. También se avisa a quien la registró. No se envía a firma.',
            'channel' => 'Email interno en cola',
          ],
          'inventario_creado' => [
            'label' => '2 · Inventario registrado',
            'description' => 'Cuando se guarda un inventario desde un caso de entrega (o el inventario anterior desde un caso de recibo). Incluye el cobro administrativo, si lo hubo. Guardarlo no lo envía a firma: eso es «Inventario enviado a firma».',
            'channel' => 'Email interno en cola',
          ],
          'inventario_enviado_firma' => [
            'label' => '3 · Inventario enviado a firma',
            'description' => 'Cuando un funcionario envía o reenvía el inventario a quien recibe el inmueble (botones «Enviar a firma» y «Reenviar o cambiar firmante»). Dice a quién se envió y por qué medio. Todavía no está firmado.',
            'channel' => 'Email interno en cola',
          ],
          'inventario_firmado' => [
            'label' => '4 · Inventario firmado',
            'description' => 'Cuando quien recibe el inmueble firma el inventario desde su enlace. El correo trae el botón al PDF firmado. Quien lo envió a firma también recibe el aviso.',
            'channel' => 'Email interno en cola',
          ],
          'acta_entrega_creada' => [
            'label' => '5 · Acta de entrega registrada (inmueble entregado)',
            'description' => 'Cuando se registra el acta de entrega: el caso se cierra como Entregado, el inmueble queda Arrendado y se genera el cobro de la entrega. Cada funcionario recibe el correo y, si tiene celular, un WhatsApp. Al guardarla se envía sola a firma: ese envío avisa en «Acta de entrega enviada a firma». Además, el consultor de entrega del caso recibe siempre su aviso por correo y WhatsApp (no hace falta agregarlo aquí).',
            'channel' => 'Correo y WhatsApp en cola',
          ],
          'acta_entrega_enviada_firma' => [
            'label' => '6 · Acta de entrega enviada a firma',
            'description' => 'Cuando el acta de entrega sale a firma de quien recibe el inmueble: sola al registrarla, o al reenviarla o cambiar el firmante. Dice a quién se envió y por qué medio. Todavía no está firmada.',
            'channel' => 'Email interno en cola',
          ],
          'acta_entrega_firmada' => [
            'label' => '7 · Acta de entrega firmada',
            'description' => 'Cuando quien recibe el inmueble firma el acta de entrega desde su enlace. El correo trae el botón al PDF firmado. Quien la envió a firma también recibe el aviso.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'recibos' => [
        'label' => 'Recibos de inmuebles (en el orden del proceso)',
        'items' => [
          'contrato_recibo_automatico' => [
            'label' => '1 · Caso de recibo automático · 15 días',
            'description' => 'Cuando el sistema crea el caso de recibo antes de la fecha fin del contrato, con el aviso previo de la revisión antes de la desocupación.',
            'channel' => 'Email interno en cola',
          ],
          'contrato_recibo_manual' => [
            'label' => '1 · Caso de recibo creado desde el panel',
            'description' => 'Cuando un funcionario crea un caso con tema Recibo de inmuebles desde Crear nuevo caso o desde Contratos, con el aviso previo de la revisión antes de la desocupación.',
            'channel' => 'Email interno en cola',
          ],
          'revision_recibo_creada' => [
            'label' => '2 · Revisión antes de la desocupación registrada',
            'description' => 'Cuando se guarda la revisión antes de la desocupación (con su cobro administrativo). Al guardarla se crea su acta de revisión y se envía sola a firma al arrendatario: ese envío avisa en «Acta de revisión enviada a firma».',
            'channel' => 'Email interno en cola',
          ],
          'acta_revision_enviada_firma' => [
            'label' => '3 · Acta de revisión enviada a firma',
            'description' => 'Cuando el acta de la revisión antes de la desocupación sale a firma del arrendatario (o su delegado): sola al registrar la revisión, o al reenviarla o cambiar el firmante. Dice a quién se envió y por qué medio. Todavía no está firmada.',
            'channel' => 'Email interno en cola',
          ],
          'acta_revision_firmada' => [
            'label' => '4 · Acta de revisión firmada',
            'description' => 'Cuando el arrendatario (o su delegado) firma el acta de la revisión antes de la desocupación desde su enlace. Quien la envió a firma también recibe el aviso.',
            'channel' => 'Email interno en cola',
          ],
          'acta_recibo_creada' => [
            'label' => '5 · Acta de recibo registrada (inmueble recibido)',
            'description' => 'Cuando se registra el acta de recibo (o el recibo con la aseguradora): el caso se cierra como Recibido, el contrato queda Recibido, el inmueble queda Por publicar en el panel comercial y se genera el cobro del recibo. Cada funcionario recibe el correo y, si tiene celular, un WhatsApp. Al guardarla se envía sola a firma: ese envío avisa en «Acta de recibo enviada a firma».',
            'channel' => 'Correo y WhatsApp en cola',
          ],
          'acta_recibo_enviada_firma' => [
            'label' => '6 · Acta de recibo enviada a firma',
            'description' => 'Cuando el acta de recibo sale a firma del arrendatario (o su delegado): sola al registrarla, o al reenviarla o cambiar el firmante. Dice a quién se envió y por qué medio. Todavía no está firmada.',
            'channel' => 'Email interno en cola',
          ],
          'acta_recibo_firmada' => [
            'label' => '7 · Acta de recibo firmada',
            'description' => 'Cuando el arrendatario (o su delegado) firma el acta de recibo desde su enlace. Quien la envió a firma también recibe el aviso.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
      'preventivas' => [
        'label' => 'Preventivas',
        'items' => [
          'crear_ticket_preventiva' => [
            'label' => 'Crear caso preventivo',
            'description' => 'Cuando se crea un caso administrativo de revisión preventiva.',
            'channel' => 'Email interno en cola',
          ],
          'comunicacion_no_acceso' => [
            'label' => 'Comunicación por no autorización',
            'description' => 'Recibe CC del correo con la comunicación por no acceso. Si no hay correo del arrendatario, el aviso es solo interno.',
            'channel' => 'Email interno en cola',
          ],
          'revision_preventiva_creada' => [
            'label' => 'Revisión preventiva creada',
            'description' => 'Cuando se registra una revisión preventiva desde el panel (reemplaza los correos fijos del formulario de WordPress).',
            'channel' => 'Email interno en cola',
          ],
          'revision_preventiva_enviada' => [
            'label' => 'Revisión preventiva enviada',
            'description' => 'Cuando se envía el informe de la revisión preventiva al propietario y al arrendatario (reemplaza los correos fijos del formulario "Enviar revisión preventiva").',
            'channel' => 'Email interno en cola',
          ],
          'acta_preventiva' => [
            'label' => 'Acta preventiva',
            'description' => 'CC de los ofrecimientos al crear el caso y marcar administración; aviso interno al enviar la revisión preventiva realizada. Las revisiones externas se sincronizan por el panel y su cron.',
            'channel' => 'Email interno en cola',
          ],
        ],
      ],
    ];
  }

  /** @return array<string,array<int,string>> */
  private function internalNotificationSettingsConfig(): array
  {
    $raw = \SCM\Core\App::settings()->get('internal_admin_notifications', []);
    return $this->sanitizeInternalNotificationSettings(\SCM\Support\InternalNotificationRecipients::withLegacyFallbacks(is_array($raw) ? $raw : []));
  }

  /** @param array<mixed> $raw @return array<string,array<int,string>> */
  private function sanitizeInternalNotificationSettings(array $raw): array
  {
    $validActions = [];
    foreach ($this->internalNotificationActionCatalog() as $group) {
      foreach ((array) ($group['items'] ?? []) as $actionKey => $_item) {
        $validActions[(string) $actionKey] = true;
      }
    }

    $validFuncionarioIds = [];
    foreach ($this->internalNotificationFuncionarioOptions() as $funcionario) {
      $id = trim((string) ($funcionario['id'] ?? ''));
      if ($id !== '') {
        $validFuncionarioIds[$id] = true;
      }
    }
    $allActiveIds = array_fill_keys(array_column($this->internalNotificationFuncionarioOptions(true), 'id'), true);

    $out = [];
    foreach ($raw as $action => $ids) {
      $actionKey = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $action)) ?: '';
      if ($actionKey === '' || !isset($validActions[$actionKey])) {
        continue;
      }
      $selected = [];
      foreach ((array) $ids as $id) {
        $idKey = trim((string) ((int) $id));
        $allowed = in_array($actionKey, \SCM\Support\InternalNotificationRecipients::ALL_ACTIVE_ACTIONS, true) ? $allActiveIds : $validFuncionarioIds;
        if ($idKey !== '' && $idKey !== '0' && isset($allowed[$idKey])) {
          $selected[$idKey] = $idKey;
        }
      }
      $out[$actionKey] = array_values($selected);
    }
    ksort($out);
    return $out;
  }

  /** @return array<int,array{id:string,label:string,name:string,email:string,phone:string,cargo:string}> */
  private function internalNotificationFuncionarioOptions(bool $allActive = false): array
  {
    $out = [];
    $rows = \SCM\Support\FuncionarioOptions::panelFuncionarios(
      $this->db,
      new \SCM\Support\SchemaInspector($this->db),
      'primary',
      $allActive ? [] : null
    );
    foreach ($rows as $row) {
      $id = (string) ((int) ($row['id'] ?? 0));
      if ($id === '0') {
        continue;
      }
      $name = trim((string) ($row['name'] ?? ''));
      $email = trim((string) ($row['email'] ?? ''));
      $phone = trim((string) ($row['phone'] ?? ''));
      $cargo = trim((string) ($row['cargo'] ?? ''));
      $employee = trim((string) ($row['employee_id'] ?? ''));
      $parts = [$name !== '' ? $name : ('Funcionario #' . $id), $cargo];
      if ($email !== '') {
        $parts[] = $email;
      }
      if ($employee !== '') {
        $parts[] = 'Empleado ' . $employee;
      }
      $out[] = [
        'id' => $id,
        'label' => implode(' · ', $parts),
        'name' => $name !== '' ? $name : ('Funcionario #' . $id),
        'email' => $email,
        'phone' => $phone,
        'cargo' => $cargo,
      ];
    }

    return $out;
  }

  /** @return int[] */
  private function internalNotificationRecipientsForAction(string $action): array
  {
    $actionKey = preg_replace('/[^a-z0-9_]/', '', strtolower($action)) ?: '';
    if ($actionKey === '') {
      return [];
    }
    $settings = $this->internalNotificationSettingsConfig();
    return array_values(array_unique(array_filter(array_map('intval', $settings[$actionKey] ?? []), static fn(int $id): bool => $id > 0)));
  }

  private function canManageCanonInsuranceAuditCleanup(): bool
  {
    return in_array(Auth::userCargo(), ['11', '13', '14'], true);
  }

  /** @return array<string,array<int,string>> */
  private function dashboardPermissionsConfig(): array
  {
    $raw = \SCM\Core\App::settings()->get('dashboard_tab_permissions', []);
    $raw = is_array($raw) ? $raw : [];
    $knownTabs = \SCM\Core\App::settings()->get('dashboard_tab_permissions_known_keys', null);
    $knownTabs = is_array($knownTabs) ? array_map('strval', $knownTabs) : [];
    // Permisos guardados antes de separar las opciones del menú: se traducen a lo que el cargo veía.
    if (!is_array(\SCM\Core\App::settings()->get('dashboard_tab_permissions_known_keys', null))) {
      foreach ($raw as $cargo => $tabs) {
        $raw[$cargo] = $this->expandLegacyDashboardTabs((array) $tabs);
      }
    }
    // "Ocupaciones y desocupaciones" se guardó un tiempo como una sola opción; ahora son tres.
    foreach ($raw as $cargo => $tabs) {
      if (in_array('metricas_contratos', (array) $tabs, true)) {
        $raw[$cargo] = array_merge((array) $tabs, ['metricas_ocupaciones', 'metricas_desocupaciones', 'metricas_ocupaciones_vs']);
      }
      // Créditos a propietarios se guardó primero como "metricas_creditos".
      if (in_array('metricas_creditos', (array) $raw[$cargo], true)) {
        $raw[$cargo] = array_merge((array) $raw[$cargo], ['credito_propietario']);
      }
      // Estas opciones de cartera son nuevas: mientras no se guarden permisos que las conozcan, las ve quien ya tiene Actividades de cartera.
      foreach (['cartera_ocupaciones', 'cartera_desocupaciones', 'metricas_aumentos', 'cartera_informe_desocupaciones'] as $newCarteraTab) {
        if (!in_array($newCarteraTab, $knownTabs, true) && array_intersect(['gestiones_cobro', 'auditoria_canon_aseguradoras'], (array) $raw[$cargo]) !== []) {
          $raw[$cargo] = array_merge((array) $raw[$cargo], [$newCarteraTab]);
        }
      }
      // Proceso de entrega es nuevo: mientras no se guarden permisos que lo conozcan, lo ve quien ve los casos de entrega.
      foreach (['revisiones_ocupacion', 'inventarios_entrega', 'actas_entrega'] as $deliveryTab) {
        if (!in_array($deliveryTab, $knownTabs, true) && in_array('entrega', (array) $raw[$cargo], true)) {
          $raw[$cargo] = array_merge((array) $raw[$cargo], [$deliveryTab]);
        }
      }
      // Proceso de recibo es nuevo: mientras no se guarden permisos que lo conozcan, lo ve quien ve los casos de recibo.
      foreach (['revisiones_desocupacion', 'actas_revision_desocupacion', 'actas_recibo'] as $receiptTab) {
        if (!in_array($receiptTab, $knownTabs, true) && in_array('recibo', (array) $raw[$cargo], true)) {
          $raw[$cargo] = array_merge((array) $raw[$cargo], [$receiptTab]);
        }
      }
      // Hojas de cierre es nueva: mientras no se guarden permisos que la conozcan, la ve quien ve contratos o servicios.
      if (!in_array('hojas_cierre', $knownTabs, true) && array_intersect(['contratos_arrendamiento', 'servicios_publicos_pendientes'], (array) $raw[$cargo]) !== []) {
        $raw[$cargo] = array_merge((array) $raw[$cargo], ['hojas_cierre']);
      }
      // El simulador de ingreso neto es nuevo: mientras no se guarden permisos que lo conozcan, lo ve quien ve Créditos.
      if (!in_array('herramienta_ingreso_neto', $knownTabs, true) && in_array('credito_propietario', (array) $raw[$cargo], true)) {
        $raw[$cargo] = array_merge((array) $raw[$cargo], ['herramienta_ingreso_neto']);
      }
      // El simulador de crédito es nuevo: mientras no se guarden permisos que lo conozcan, lo ve quien ve Créditos o el simulador de ingreso neto.
      if (!in_array('herramienta_simulador_credito', $knownTabs, true) && array_intersect(['credito_propietario', 'herramienta_ingreso_neto'], (array) $raw[$cargo]) !== []) {
        $raw[$cargo] = array_merge((array) $raw[$cargo], ['herramienta_simulador_credito']);
      }
      // Reportes gerenciales es nuevo: mientras no se guarden permisos que lo conozcan, lo ve quien ve Mis presupuestos
      // (lo que muestra Reportes depende del cargo, en su Configuración › Visibilidad por cargo).
      if (!in_array('reportes_gerenciales', $knownTabs, true) && in_array('mis_presupuestos', (array) $raw[$cargo], true)) {
        $raw[$cargo] = array_merge((array) $raw[$cargo], ['reportes_gerenciales']);
      }
      // Las vistas de costo, el presupuesto de otros funcionarios y las encuestas de atención son sensibles: mientras no se guarden permisos que las conozcan, solo las ven quienes administran permisos.
      if (in_array((string) $cargo, $this->dashboardPermissionAdminCargos(), true)) {
        $raw[$cargo] = array_merge((array) $raw[$cargo], array_diff([...self::COST_METRIC_TABS, 'presupuestos_funcionarios', 'encuestas_atencion'], $knownTabs));
      }
    }
    return $this->sanitizeDashboardPermissions($raw);
  }

  /**
   * Traduce permisos de pestañas guardados con el formato anterior: aplica las reglas que entonces se
   * aplicaban siempre y reparte las pestañas agrupadas en las opciones del menú que habilitaban.
   * @param array<int,mixed> $tabs @return array<int,string>
   */
  private function expandLegacyDashboardTabs(array $tabs): array
  {
    $selected = [];
    foreach ($tabs as $tab) {
      $tabKey = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $tab)) ?: '';
      if ($tabKey !== '') $selected[$tabKey] = $tabKey;
    }
    if (!isset($selected['cartas_aumento'])) {
      foreach (['contratos_arrendamiento', 'auditoria_canon_aseguradoras', 'reportes_administrativos_pendientes', 'notificaciones'] as $relatedTab) {
        if (isset($selected[$relatedTab])) {
          $selected['cartas_aumento'] = 'cartas_aumento';
          break;
        }
      }
    }
    if (isset($selected['cotizaciones_mantenimiento'])) $selected['ordenes_mantenimiento'] = 'ordenes_mantenimiento';
    if (isset($selected['servicios_publicos_pendientes'])) $selected['liquidador_servicios_publicos'] = 'liquidador_servicios_publicos';
    // Antes todos los cargos tenían Inicio y las solicitudes contractuales (calendario_actividades se concedía siempre).
    // Historial inmueble vivía en Inicio; ahora está en Actividades administrativas pero se conserva el acceso.
    foreach (array_merge(self::DERIVED_DASHBOARD_TABS['calendario_actividades'], self::DERIVED_DASHBOARD_TABS['actividades_contractuales'], ['historial_inmueble']) as $tabKey) {
      $selected[$tabKey] = $tabKey;
    }
    if (isset($selected['contratos_arrendamiento'])) $selected['funcionario_contratos'] = 'funcionario_contratos';
    if (isset($selected['metricas'])) {
      foreach (array_diff(self::DERIVED_DASHBOARD_TABS['metricas'], self::COST_METRIC_TABS) as $tabKey) $selected[$tabKey] = $tabKey;
    }
    unset($selected['calendario_actividades'], $selected['metricas']);
    return array_values($selected);
  }

  /** @return array<string,array{label:string,items:array<string,string>}> */
  private function dashboardActionPermissionCatalog(): array
  {
    return [
      'casos' => [
        'label' => 'Acciones del caso',
        'items' => [
          'case_followup' => 'Agregar seguimiento',
          'case_schedule' => 'Agendar cita del caso',
          'case_note' => 'Agregar nota',
          'case_postpone' => 'Postergar caso',
          'case_respond' => 'Responder caso',
          'contract_history_manage' => 'Editar y anular historial contractual',
          'case_transfer' => 'Trasladar caso',
          'case_activate' => 'Activar caso',
          'case_close' => 'Cerrar caso',
          'case_edit_magnitude' => 'Editar magnitud del caso',
          'case_edit_data' => 'Editar datos del caso (asunto, tema, prioridad, departamento)',
          'case_edit_executor' => 'Editar quién ejecuta el caso (Ejecutado por)',
          'case_completion_act' => 'Acta de solución y firma',
          'act_resend' => 'Reenviar acta para firma',
          'act_cancel' => 'Anular acta de satisfacción',
          'act_archive' => 'Archivar y eliminar actas de satisfacción',
          'corrective_review_manage' => 'Gestionar revisión correctiva (casos de mantenimiento)',
          'preventive_review_manage' => 'Gestionar revisión preventiva (casos preventivos)',
          'preventive_review_send' => 'Enviar revisión preventiva al propietario y arrendatario',
          'delivery_review_manage' => 'Gestionar revisión antes de la ocupación (casos de entrega)',
          'inventory_manage' => 'Crear, editar y enviar a firma inventarios y actas de entrega (casos de entrega)',
          'inventory_delete' => 'Eliminar inventarios',
          'case_contacts_edit' => 'Editar datos de contacto de arrendatario y propietario',
          'case_link_property' => 'Vincular inmueble o contrato a un caso creado sin contrato',
          'case_magnitude_calculate' => 'Calcular magnitud del daño (botón de los filtros)',
          'case_export_excel' => 'Exportar casos a Excel',
        ],
      ],
      'cotizaciones' => [
        'label' => 'Cotizaciones y órdenes de mantenimiento',
        'items' => [
          'quote_manage' => 'Gestionar cotizaciones del caso',
          'quote_create' => 'Añadir cotización',
          'quote_edit' => 'Editar cotización',
          'quote_financing' => 'Cambiar financiamiento de la cotización',
          'quote_send' => 'Enviar cotización',
          'quote_fee_configure' => 'Configurar honorarios de cotización (% de administración sugerido)',
          'quote_respond' => 'Responder cotización',
          'quote_approve' => 'Marcar cotización como aprobada',
          'quote_delete' => 'Desaprobar/anular cotización',
          'quote_repair_followup' => 'Seguimiento de reparaciones',
          'quote_order_view' => 'Ver órdenes de cotización',
          'quote_order_create' => 'Añadir orden de mantenimiento',
          'quote_order_edit' => 'Editar orden de mantenimiento',
          'quote_order_respond' => 'Responder orden de mantenimiento',
          'quote_order_delete' => 'Eliminar orden de mantenimiento',
          'quote_acta_create' => 'Crear acta de cotización',
          'quote_reset_dev' => 'Reiniciar cotización a enviada sin respuesta (pruebas de desarrollo)',
        ],
      ],
      'mantenimiento_alcance' => [
        'label' => 'Cotizaciones, órdenes, actas y preventivas: qué registros ve',
        'items' => [
          'maintenance_view_all' => 'Ver los de todos los funcionarios y elegir Todos / Mi portafolio en los filtros (sin este permiso solo ve Mi portafolio: lo que realizó, coordina o de casos a su cargo)',
        ],
      ],
      'administrativas' => [
        'label' => 'Actividades administrativas',
        'items' => [
          'admin_case_create' => 'Crear caso administrativo o preventivo (contratos y vencimientos)',
          'admin_report_review' => 'Aprobar o desaprobar reportes administrativos',
          'admin_report_pending_view' => 'Reportes administrativos: ver la pestaña Por aprobar',
          'admin_report_own' => 'Reportes administrativos: ver mis reportes y crear mis cuentas de cobro',
          'admin_report_manage' => 'Reportes administrativos: crear reportes y cobros manuales desde un caso',
          'admin_report_edit_values' => 'Reportes administrativos: editar los valores de los reportes',
          'admin_report_view_all' => 'Reportes administrativos: ver los reportes y cuentas de cobro de otros funcionarios',
          'admin_report_payments' => 'Reportes administrativos: consolidado de pagos (marcar reportes como pagados)',
          'admin_report_accounts' => 'Reportes administrativos: ver todas las cuentas de cobro y marcarlas como pagadas',
          'public_services_review_save' => 'Guardar revisión de servicios públicos',
          'public_services_liquidation_generate' => 'Generar liquidación de servicios públicos',
          'rent_increase_letter_create' => 'Generar cartas de aumento',
        ],
      ],
      'creditos' => [
        'label' => 'Créditos a propietarios',
        'items' => [
          'owner_credit_decide' => 'Aprobar o rechazar créditos (liquidador)',
          'owner_credit_manage' => 'Crear créditos manuales, marcarlos como pagados o anularlos',
          'owner_credit_configure' => 'Configurar variables y avisos de créditos',
          'owner_credit_accounting' => 'Marcar créditos como ingresados a contabilidad',
        ],
      ],
      'calendario' => [
        'label' => 'Calendario',
        'items' => [
          'calendar_categories_configure' => 'Configurar categorías del calendario (nombre, color, a quién notificar y visibles en el panel)',
        ],
      ],
      'herramientas' => [
        'label' => 'Herramientas',
        'items' => [
          'market_stats_admin' => 'Calculadora de mercado: estadística completa y tabla de control de inmuebles',
          'cleaning_internal_view' => 'Calculadora de aseo: ver costos, márgenes, utilidades y PDF internos (inmobiliaria y funcionario)',
          'cleaning_configure' => 'Calculadora de aseo: configurar salario, márgenes, insumos, transporte y tramos',
        ],
      ],
      'cartera' => [
        'label' => 'Actividades de cartera',
        'items' => [
          'collection_import' => 'Importar cartera',
          'collection_action' => 'Registrar gestiones de cobro',
          'canon_audit_import' => 'Importar archivos de auditoría de canon y aseguradoras',
          'canon_audit_edit' => 'Registrar observaciones, solicitudes y mandatos de auditoría',
        ],
      ],
      'encuestas' => [
        'label' => 'Encuestas de atención',
        'items' => [
          'survey_configure' => 'Configurar las encuestas de atención: apagarlas, probarlas con un funcionario o activarlas para todos',
        ],
      ],
      'notificaciones' => [
        'label' => 'Notificaciones',
        'items' => [
          'notifications_send' => 'Enviar notificaciones',
          'notifications_import' => 'Importar bases y recibos de pago',
          'notifications_queue_delete' => 'Eliminar mensajes de la cola',
          'notifications_community_edit' => 'Editar comunidades y catálogo',
        ],
      ],
      'contratos' => [
        'label' => 'Contratos de arrendamiento',
        'items' => [
          'contract_annexes_send' => 'Enviar anexos del contrato de arrendamiento',
          'contract_desist' => 'Marcar contrato de arrendamiento como desistido',
          'contract_vacate_notice' => 'Avisar desocupación del contrato de arrendamiento (y anular el aviso)',
          'contract_end_date_update' => 'Actualizar la fecha fin de contratos renovados (en Herramientas › Actualizar fechas fin, Desocupaciones › Por terminar y el liquidador de créditos)',
          'contract_create' => 'Crear contrato de arrendamiento (contratos No asignado)',
          'contract_owner_change' => 'Cambiar funcionario responsable del contrato',
          'contract_documents_manage' => 'Subir y eliminar documentos en la carpeta del contrato (contratos de arrendamiento)',
          'closing_sheet_create' => 'Añadir hoja de cierre de negocio',
          'closing_sheet_edit' => 'Editar hoja de cierre de negocio',
          'closing_sheet_review' => 'Hacer la revisión de servicios públicos antes de la ocupación (hoja de cierre)',
          'closing_sheet_respond' => 'Aprobar o no aprobar hojas de cierre',
          'closing_sheet_desist' => 'Desistir negocio desde la hoja de cierre (contrato No asignado, estudio, inmueble y caso de entrega)',
          'closing_sheet_policy_configure' => 'Configuración hoja de cierre: políticas y archivos obligatorios de la lista de chequeo (Configuración)',
        ],
      ],
      'casos_juridicos' => [
        'label' => 'Casos jurídicos',
        'items' => [
          'legal_case_manage' => 'Crear y gestionar casos jurídicos (partes, notas, documentos y estados)',
          'legal_case_send' => 'Enviar comunicaciones a terceros desde un caso jurídico',
          'legal_case_config' => 'Configurar tipos y plantillas de casos jurídicos',
          'legal_case_export' => 'Exportar a PDF casos y comunicaciones',
        ],
      ],
      // Mi gestión (y la gestión de los cargos propios y a cargo) la tiene todo funcionario, sin permiso.
      'gestor_organizacional' => [
        'label' => 'Gestor organizacional',
        'items' => [
          'org_manager_view' => 'Gestor organizacional: ver áreas, cargos, políticas, procesos, funciones, compensaciones y funcionarios, la gestión de cualquier cargo, el historial y quién confirmó la lectura de cada política',
          'org_manager_manage' => 'Gestor organizacional: crear y editar registros y publicar nuevas versiones de políticas',
          'org_manager_delete' => 'Gestor organizacional: eliminar registros y desactivar funcionarios',
          'org_manager_transfer' => 'Gestor organizacional: trasladar inmuebles, precaptaciones, retoques y tickets entre funcionarios',
          'org_manager_export' => 'Gestor organizacional: exportar las políticas a PDF',
        ],
      ],
    ];
  }

  /** @return array<int,string> */
  private function dashboardActionPermissionKeys(): array
  {
    $keys = [];
    foreach ($this->dashboardActionPermissionCatalog() as $group) {
      foreach (array_keys((array) ($group['items'] ?? [])) as $key) {
        $keys[] = (string) $key;
      }
    }
    return $keys;
  }

  /** @return array<string,array<int,string>> */
  private function dashboardActionPermissionsConfig(): array
  {
    $raw = \SCM\Core\App::settings()->get('dashboard_action_permissions', []);
    $permissions = $this->sanitizeDashboardActionPermissions(is_array($raw) ? $raw : []);
    if (!\SCM\Core\App::settings()->get('contract_history_permissions_configured', false)) {
      $permissions['11'] = array_values(array_unique(array_merge($permissions['11'] ?? array_values(array_diff($this->dashboardActionPermissionKeys(), self::DEVELOPER_DEFAULT_ACTIONS)), ['contract_history_manage'])));
    }
    // Mientras no se guarden los permisos con la nueva opción, la preventiva hereda la correctiva
    // para no ocultar el botón a cargos que ya la gestionaban con el formulario de WordPress.
    if (!\SCM\Core\App::settings()->get('preventive_review_permissions_configured', false)) {
      foreach ($permissions as $cargo => $actions) {
        if (in_array('corrective_review_manage', $actions, true) && !in_array('preventive_review_manage', $actions, true)) {
          $permissions[$cargo][] = 'preventive_review_manage';
        }
      }
    }
    // El envío de anexos reemplaza el formulario de WordPress: hasta guardar permisos lo conservan todos los cargos.
    if (!\SCM\Core\App::settings()->get('contract_annexes_permissions_configured', false)) {
      foreach ($permissions as $cargo => $actions) {
        $permissions[$cargo] = array_values(array_unique(array_merge($actions, ['contract_annexes_send'])));
      }
    }
    // Desistir y crear contratos llegaron después; los conservan todos los cargos hasta que se guarden con estas opciones.
    if (!\SCM\Core\App::settings()->get('contract_lifecycle_permissions_configured', false)) {
      foreach ($permissions as $cargo => $actions) {
        $permissions[$cargo] = array_values(array_unique(array_merge($actions, ['contract_desist', 'contract_create'])));
      }
    }
    // "Editar ejecutado" se separó de "Editar datos del caso": hasta guardar permisos lo hereda de ese permiso.
    if (!\SCM\Core\App::settings()->get('case_executor_permissions_configured', false)) {
      foreach ($permissions as $cargo => $actions) {
        if (in_array('case_edit_data', $actions, true) && !in_array('case_edit_executor', $actions, true)) {
          $permissions[$cargo][] = 'case_edit_executor';
        }
      }
    }
    // Cambiar el responsable de un contrato es sensible: hasta que se configure, solo los cargos administradores.
    if (!\SCM\Core\App::settings()->get('contract_owner_permissions_configured', false)) {
      foreach ($this->dashboardPermissionAdminCargos() as $cargo) {
        $base = $permissions[$cargo] ?? array_values(array_diff($this->dashboardActionPermissionKeys(), self::SENSITIVE_DEFAULT_ACTIONS));
        $permissions[$cargo] = array_values(array_unique(array_merge($base, ['contract_owner_change'])));
      }
    }
    return $this->applyNewDashboardActionDefaults($permissions);
  }

  /**
   * Acciones agregadas al catálogo después de la última vez que se guardaron los permisos: cada cargo
   * conserva lo que podía hacer antes (heredando de la acción de la que se separó o, si antes solo se
   * exigía la pestaña, quedando permitida). Al guardar permisos se fija la lista y deja de heredarse.
   * @param array<string,array<int,string>> $permissions @return array<string,array<int,string>>
   */
  private function applyNewDashboardActionDefaults(array $permissions): array
  {
    $known = \SCM\Core\App::settings()->get('dashboard_action_permissions_known_keys', null);
    $known = is_array($known) ? array_map('strval', $known) : self::LEGACY_DASHBOARD_ACTION_KEYS;
    $newKeys = array_values(array_diff($this->dashboardActionPermissionKeys(), $known));
    if (!$newKeys) {
      return $permissions;
    }
    $inherits = [
      'quote_financing' => ['quote_edit'],
      'quote_order_edit' => ['quote_order_create'],
      'act_resend' => ['case_completion_act', 'quote_acta_create'],
      'act_cancel' => ['case_completion_act', 'quote_acta_create'],
      // Se separaron de «crear reportes, editar valores y ver reportes de otros funcionarios».
      'admin_report_edit_values' => ['admin_report_manage'],
      'admin_report_view_all' => ['admin_report_manage'],
    ];
    $adminCargos = $this->dashboardPermissionAdminCargos();
    foreach ($permissions as $cargo => $actions) {
      foreach ($newKeys as $key) {
        if (in_array($key, $actions, true)) continue;
        if (in_array($key, self::DEVELOPER_DEFAULT_ACTIONS, true)) {
          $grant = in_array((string) $cargo, self::DEVELOPER_CARGOS, true);
        } elseif (isset($inherits[$key])) {
          // Con lo concedido hasta aquí: la acción de origen también puede ser nueva para el cargo.
          $grant = (bool) array_intersect($inherits[$key], $permissions[$cargo]);
        } elseif (in_array($key, self::SENSITIVE_DEFAULT_ACTIONS, true)) {
          $grant = in_array((string) $cargo, $adminCargos, true);
        } else {
          $grant = true;
        }
        if ($grant) $permissions[$cargo][] = $key;
      }
    }
    // Cargos administradores sin configurar: conservan las acciones sensibles nuevas (antes solo ellos las tenían).
    foreach ($adminCargos as $cargo) {
      if (array_key_exists($cargo, $permissions)) continue;
      $sensitiveNew = array_values(array_filter(
        array_intersect($newKeys, self::SENSITIVE_DEFAULT_ACTIONS),
        static fn(string $key): bool => !isset($inherits[$key]) || (bool) array_intersect($inherits[$key], $newKeys)
      ));
      if (!in_array($cargo, self::DEVELOPER_CARGOS, true)) $sensitiveNew = array_values(array_diff($sensitiveNew, self::DEVELOPER_DEFAULT_ACTIONS));
      if ($sensitiveNew) {
        $permissions[$cargo] = array_values(array_unique(array_merge(array_values(array_diff($this->dashboardActionPermissionKeys(), self::SENSITIVE_DEFAULT_ACTIONS)), $sensitiveNew)));
      }
    }
    return $permissions;
  }

  /** @param array<mixed> $raw @return array<string,array<int,string>> */
  private function sanitizeDashboardActionPermissions(array $raw): array
  {
    $validActions = $this->dashboardActionPermissionKeys();
    $out = [];
    foreach ($raw as $cargo => $actions) {
      $cargoKey = trim((string) $cargo);
      if ($cargoKey === '') {
        continue;
      }
      $selected = [];
      foreach ((array) $actions as $action) {
        $actionKey = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $action)) ?: '';
        if ($actionKey !== '' && in_array($actionKey, $validActions, true)) {
          $selected[$actionKey] = $actionKey;
        }
      }
      $out[$cargoKey] = array_values($selected);
    }
    ksort($out);
    return $out;
  }

  /**
   * Alertas que se activan por cargo en Permisos por cargo › Alertas. Para crear una: agrégala aquí y devuelve sus grupos
   * en ajax_handler_dashboard_alerts. Nacen apagadas: cada cargo las activa.
   * @return list<array{label:string,items:array<string,array{label:string,hint:string}>}>
   */
  private function dashboardAlertCatalog(): array
  {
    return [
      ['label' => 'Popup general', 'items' => [
        self::ALERT_ADMIN_DUE => ['label' => 'Vencimientos administrativos', 'hint' => 'Popup al entrar al panel con todos los vencimientos que atiende el cargo. Sale si el cargo atiende algún tipo de vencimiento.'],
      ]],
      ['label' => 'Casos', 'items' => [
        'casos_atrasados' => ['label' => 'Casos atrasados', 'hint' => 'Casos de mantenimiento y preventivas asignados a la persona que pasaron los días hábiles sin actualizar. Con «Todo lo del cargo» y Casos abiertos, los de todo el equipo. Requiere ver Mis casos.'],
      ]],
      ['label' => 'Popups por tema', 'items' => $this->adminDueThemeAlertCatalog()],
      ['label' => 'Créditos a propietarios', 'items' => [
        'credito_solicitudes' => ['label' => 'Solicitudes de crédito', 'hint' => 'Solicitudes sin aprobar ni rechazar. Requiere ver Créditos a propietarios.'],
        'credito_contabilidad' => ['label' => 'Créditos sin ingresar a contabilidad', 'hint' => 'Créditos con la respuesta enviada y sin marcar. Requiere ver Créditos a propietarios.'],
        'pagares_sin_firmar' => ['label' => 'Pagarés sin firmar', 'hint' => 'Pagarés enviados al propietario que siguen sin firma. Requiere ver Créditos a propietarios.'],
      ]],
      ['label' => 'Firmas', 'items' => [
        'firmas_pendientes' => ['label' => 'Inventarios y actas sin firma', 'hint' => 'Inventarios y actas de entrega, revisión, recibo y satisfacción sin enviar a firma o enviados y sin firmar. Cada cargo ve los documentos de sus pestañas.'],
      ]],
      ['label' => 'Contratos', 'items' => [
        'cartas_aumento_sin_enviar' => ['label' => 'Cartas de aumento sin enviar', 'hint' => 'Contratos que cumplen el año en 30 días, o lo cumplieron hace menos de 60, sin su carta de aumento de canon. Requiere ver Cartas de aumento.'],
        'contratos_por_actualizar' => ['label' => 'Contratos por poner al día', 'hint' => 'Contratos entregados con la fecha fin vencida o vacía y sin aviso de salida. Requiere ver Contratos por terminar.'],
        'hojas_cierre_pendientes' => ['label' => 'Hojas de cierre por revisar o responder', 'hint' => 'Hojas de cierre que esperan la revisión de servicios o la aprobación. Requiere ver Hojas de cierre.'],
        'contratos_por_desocupar' => ['label' => 'Contratos por desocupar del mes', 'hint' => 'Popup propio con los contratos que se desocupan en el mes: casos de recibo, cartas de terminación o no prórroga contestadas y avisos de desocupación, más los que salen en los próximos 30 días. Esta casilla basta para verlo.'],
        'copropiedad_por_salir' => ['label' => 'Bloquear en copropiedad · inmuebles por salir', 'hint' => 'Popup grande con los inmuebles en propiedad horizontal que se desocupan en los próximos 30 días (o ya debían salir este mes), para bloquearlos en el programa contable. Solo avisa.'],
      ]],
      ['label' => 'Pestaña Vencimientos', 'items' => [
        self::ALERT_DUE_VIEW_ALL => ['label' => 'Ver todos los vencimientos en su pestaña', 'hint' => 'La pestaña Vencimientos muestra todos los tipos para conocer el total, aunque no los atienda. El popup y el recordatorio siguen con lo marcado.'],
      ]],
      ['label' => 'Recordatorio diario · 9:00 a. m.', 'items' => [
        self::ALERT_REMINDER_EMAIL => ['label' => 'Por correo', 'hint' => 'Lunes a sábado, sin festivos, con las tareas vencidas o que vencen hoy en el calendario del cargo.'],
        self::ALERT_REMINDER_WHATSAPP => ['label' => 'Por WhatsApp', 'hint' => 'Mismo resumen por WhatsApp, con la plantilla scm_recordatorio_tareas_v1.'],
      ]],
    ];
  }

  /** Alertas que ya existían cuando los cargos se guardaron sin registrar la lista conocida. */
  private const LEGACY_DASHBOARD_ALERT_KEYS = [
    'casos_atrasados', 'tema_preventivas', 'tema_servicios_publicos', 'tema_mantenimiento', 'tema_contractual', 'tema_juridicos',
    'credito_solicitudes', 'credito_contabilidad', 'contratos_por_desocupar', 'copropiedad_por_salir',
    self::ALERT_ADMIN_DUE, self::ALERT_DUE_VIEW_ALL, self::ALERT_REMINDER_EMAIL, self::ALERT_REMINDER_WHATSAPP,
  ];
  private const ALERT_KNOWN_KEYS_SETTING = 'dashboard_alert_permissions_known_keys';

  /** Pestañas que habilitan cada alerta de pendientes: basta con ver una. */
  private const PENDING_ALERT_TABS = [
    'cartas_aumento_sin_enviar' => ['cartas_aumento'],
    'firmas_pendientes' => \SCM\Support\PendingAlerts::SIGNATURE_TABS,
    'contratos_por_actualizar' => ['contratos_por_terminar'],
    'hojas_cierre_pendientes' => ['hojas_cierre'],
    'pagares_sin_firmar' => ['credito_propietario'],
  ];

  /** @param list<string> $tabs pestañas del cargo @return list<string> */
  private static function pendingAlertsForTabs(array $tabs): array
  {
    return array_keys(array_filter(self::PENDING_ALERT_TABS, static fn(array $any): bool => array_intersect($any, $tabs) !== []));
  }

  /** Alertas agregadas después de lo último guardado: se heredan de las pestañas del cargo hasta que alguien guarde. @return list<string> */
  private function newDashboardAlertKeys(): array
  {
    $known = \SCM\Core\App::settings()->get(self::ALERT_KNOWN_KEYS_SETTING, null);
    $known = is_array($known) ? array_map('strval', $known) : self::LEGACY_DASHBOARD_ALERT_KEYS;
    return array_values(array_diff(array_keys(self::PENDING_ALERT_TABS), $known));
  }

  /** @return array<string,list<string>> cargo => alertas activas */
  private function dashboardAlertPermissions(): array
  {
    if (\SCM\Support\DashboardPopupSettings::savedAllOff(\SCM\Core\App::settings()->all())) return $this->defaultDashboardAlertPermissions ??= $this->dashboardAlertDefaults();
    $saved = $this->sanitizeDashboardAlertPermissions(\SCM\Core\App::settings()->get('dashboard_alert_permissions', []));
    $new = $this->newDashboardAlertKeys();
    if ($new === []) return $saved;
    foreach ($saved as $cargo => $keys) {
      $inherited = array_intersect($new, self::pendingAlertsForTabs($this->dashboardTabsForCargo((string) $cargo)));
      $saved[$cargo] = array_values(array_unique(array_merge($keys, $inherited)));
    }
    return $saved;
  }

  /** @var array<string,list<string>>|null */
  private ?array $defaultDashboardAlertPermissions = null;

  /**
   * Sin configurar: un popup por tema según las pestañas del cargo. El general queda apagado para no juntarlos en uno
   * solo, y los recordatorios por correo y WhatsApp también: esos envían mensajes y solo los activa una persona.
   * @return array<string,list<string>>
   */
  private function dashboardAlertDefaults(): array
  {
    $defaults = [];
    foreach ($this->getDashboardCargoOptions() as $option) {
      $cargo = trim((string) ($option['id'] ?? ''));
      if ($cargo === '') continue;
      $tabs = $this->dashboardTabsForCargo($cargo);
      $can = static fn(string ...$any): bool => array_intersect($any, $tabs) !== [];
      $types = $this->adminDueAllowedTypes(static fn(string $tab): bool => $can($tab), in_array('case_respond', $this->dashboardActionsForCargo($cargo), true));
      $keys = $can('mis_tickets') ? ['casos_atrasados'] : [];
      foreach (self::ADMIN_DUE_THEME_POPUPS as $key => $theme) {
        if (array_intersect($theme['types'], $types) !== []) $keys[] = $key;
      }
      if ($can('credito_propietario')) array_push($keys, 'credito_solicitudes', 'credito_contabilidad');
      if ($can('cartera_desocupaciones', 'metricas_desocupaciones', 'contratos_por_terminar')) $keys[] = 'contratos_por_desocupar';
      if ($can('cartera_desocupaciones')) $keys[] = 'copropiedad_por_salir';
      array_push($keys, ...self::pendingAlertsForTabs($tabs));
      $defaults[$cargo] = $keys;
    }
    return $defaults;
  }

  /** @param mixed $raw @return array<string,list<string>> */
  private function sanitizeDashboardAlertPermissions($raw): array
  {
    $keys = [];
    foreach ($this->dashboardAlertCatalog() as $group) $keys += $group['items'];
    unset($keys[self::ALERT_ADMIN_DUE]);
    $cargos = array_flip(array_map(static fn(array $cargo): string => trim((string) ($cargo['id'] ?? '')), $this->getDashboardCargoOptions()));
    $clean = [];
    foreach (is_array($raw) ? $raw : [] as $cargo => $selected) {
      $cargo = trim((string) $cargo);
      if (!isset($cargos[$cargo]) || !is_array($selected)) continue;
      $clean[$cargo] = array_values(array_unique(array_filter(array_map('strval', $selected), static fn(string $key): bool => isset($keys[$key]))));
    }
    ksort($clean);
    return $clean;
  }

  /** Alertas de popup del cargo actual; el recordatorio diario no es un popup. @return list<string> */
  private function dashboardAlertKeysForCurrentCargo(): array
  {
    return $this->dashboardPopupGeneral()['popups_enabled'] ? $this->dashboardSummaryKeysForCurrentCargo() : [];
  }

  /** Resumen del día en Inicio: las mismas alertas del cargo. No interrumpe, así que sale aunque los popups estén apagados. @return list<string> */
  private function dashboardSummaryKeysForCurrentCargo(): array
  {
    return array_values(array_diff($this->dashboardAlertPermissions()[trim((string) Auth::userCargo())] ?? [], [self::ALERT_REMINDER_EMAIL, self::ALERT_REMINDER_WHATSAPP, self::ALERT_DUE_VIEW_ALL]));
  }

  /** Alertas que son popups: las únicas que pueden salir también en otras pestañas. @return list<string> */
  private function dashboardPopupAlertKeys(): array
  {
    $keys = [];
    foreach ($this->dashboardAlertCatalog() as $group) $keys = array_merge($keys, array_map('strval', array_keys($group['items'])));
    return array_values(array_diff($keys, [self::ALERT_REMINDER_EMAIL, self::ALERT_REMINDER_WHATSAPP, self::ALERT_DUE_VIEW_ALL]));
  }

  /** @param mixed $raw @return array<string,array<string,list<string>>> cargo => alerta => pestañas */
  private function sanitizeDashboardAlertTabs($raw): array
  {
    $cargos = array_map(static fn(array $cargo): string => trim((string) ($cargo['id'] ?? '')), $this->getDashboardCargoOptions());
    return DashboardAlertTabs::sanitize($raw, $cargos, $this->dashboardPopupAlertKeys(), array_keys($this->dashboardPermissionTabs()));
  }

  /** @return array<string,array<string,list<string>>> */
  private function dashboardAlertTabs(): array
  {
    if (\SCM\Support\DashboardPopupSettings::savedAllOff(\SCM\Core\App::settings()->all())) {
      $byCargo = [];
      foreach ($this->dashboardAlertPermissions() as $cargo => $alerts) {
        $byCargo[$cargo] = DashboardAlertTabs::defaults($alerts, $this->dashboardTabsForCargo((string) $cargo));
      }
      return array_filter($byCargo);
    }
    $saved = $this->sanitizeDashboardAlertTabs(\SCM\Core\App::settings()->get(DashboardAlertTabs::SETTING, []));
    $new = $this->newDashboardAlertKeys();
    if ($new === []) return $saved;
    foreach ($this->dashboardAlertPermissions() as $cargo => $alerts) {
      $own = DashboardAlertTabs::defaults(array_values(array_intersect($new, $alerts)), $this->dashboardTabsForCargo((string) $cargo));
      if ($own !== []) $saved[$cargo] = ($saved[$cargo] ?? []) + $own;
    }
    return $saved;
  }

  /** @return array<string,list<string>> opción del menú => alertas activas del cargo que salen al entrar */
  private function dashboardAlertsByMenuTabForCurrentCargo(): array
  {
    $active = $this->dashboardAlertKeysForCurrentCargo();
    if ($this->shouldShowAdminDuePopup()) $active[] = self::ALERT_ADMIN_DUE;
    return DashboardAlertTabs::byMenuTab($this->dashboardAlertTabs()[trim((string) Auth::userCargo())] ?? [], $active);
  }

  /** Configuración › Popups y avisos, por cargo. @return array<string,array<string,mixed>> */
  private function dashboardPopupBehaviorMap(): array
  {
    $names = [];
    foreach ($this->getDashboardCargoOptions() as $cargo) $names[trim((string) ($cargo['id'] ?? ''))] = (string) ($cargo['name'] ?? '');
    unset($names['']);
    $saved = \SCM\Support\DashboardPopupSettings::sanitizeCargos(\SCM\Core\App::settings()->get(\SCM\Support\DashboardPopupSettings::CARGO_SETTING, []), array_map('strval', array_keys($names)));
    return \SCM\Support\DashboardPopupSettings::withRoles($saved, $names);
  }

  /** @return array{popups_enabled:bool,work_start:string,work_end:string,work_days:list<int>,reminder_hour:int,reminder_days:list<int>} */
  private function dashboardPopupGeneral(): array
  {
    return \SCM\Support\DashboardPopupSettings::sanitizeGeneral(\SCM\Core\App::settings()->get(\SCM\Support\DashboardPopupSettings::GENERAL_SETTING, []));
  }

  /** @return array<int,string> */
  private function adminDuePopupCargoIdsConfig(): array
  {
    $raw = \SCM\Core\App::settings()->get('admin_due_popup_cargo_ids', null);
    if ($raw === null) {
      return $this->dashboardPermissionAdminCargos();
    }
    return $this->sanitizeAdminDuePopupCargoIds($raw);
  }

  /** @param mixed $raw @return array<int,string> */
  private function sanitizeAdminDuePopupCargoIds($raw): array
  {
    $validCargoIds = [];
    foreach ($this->getDashboardCargoOptions() as $cargo) {
      $id = trim((string) ($cargo['id'] ?? ''));
      if ($id !== '') {
        $validCargoIds[$id] = true;
      }
    }

    $selected = [];
    foreach (FuncionarioOptions::sanitizeCargoIds($raw) as $cargoId) {
      if (isset($validCargoIds[$cargoId])) {
        $selected[$cargoId] = $cargoId;
      }
    }

    return array_values($selected);
  }

  private function shouldShowAdminDuePopup(): bool
  {
    // Interruptor general: apagado, no sale ningún popup automático a nadie.
    if (!$this->dashboardPopupGeneral()['popups_enabled']) {
      return false;
    }
    $cargo = trim((string) Auth::userCargo());
    if ($cargo === '' || !in_array($cargo, $this->adminDuePopupCargoIdsConfig(), true)) {
      return false;
    }
    // Basta con que el cargo atienda algún tipo de vencimiento (antes exigía ver cotizaciones o preventivas).
    return $this->adminDueTypesForCurrentCargo() !== [];
  }

  /** @param mixed $raw @return array<int,string> */
  private function sanitizeDashboardFuncionarioCargoIds($raw): array
  {
    $validCargoIds = [];
    foreach ($this->getDashboardCargoOptions() as $cargo) {
      $id = trim((string) ($cargo['id'] ?? ''));
      if ($id !== '') {
        $validCargoIds[$id] = true;
      }
    }

    $selected = [];
    foreach (FuncionarioOptions::sanitizeCargoIds($raw) as $cargoId) {
      if (isset($validCargoIds[$cargoId])) {
        $selected[$cargoId] = $cargoId;
      }
    }

    return $selected !== [] ? array_values($selected) : FuncionarioOptions::defaultPanelCargoIds();
  }

  /** @param array<mixed> $raw @return array<string,array<int,string>> */
  private function sanitizeDashboardPermissions(array $raw): array
  {
    $validTabs = array_keys($this->dashboardPermissionTabs());
    $out = [];
    foreach ($raw as $cargo => $tabs) {
      $cargoKey = trim((string) $cargo);
      if ($cargoKey === '') {
        continue;
      }
      $selected = [];
      foreach ((array) $tabs as $tab) {
        $tabKey = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $tab)) ?: '';
        if ($tabKey !== '' && in_array($tabKey, $validTabs, true)) {
          $selected[$tabKey] = $tabKey;
        }
      }
      $out[$cargoKey] = array_values($selected);
    }
    ksort($out);
    return $out;
  }

  /** @return array<int,string> */
  public function currentAllowedTabs(): array
  {
    return $this->currentDashboardAllowedTabs();
  }

  public function userCanAccessTab(string $tab): bool
  {
    return $this->canAccessDashboardTab($tab);
  }

  /** @return array<int,string> */
  private function currentDashboardAllowedTabs(): array
  {
    return $this->dashboardTabsForCargo((string) Auth::userCargo());
  }

  /** Pestañas de un cargo, con o sin sesión (el recordatorio diario corre sin usuario). @return array<int,string> */
  private function dashboardTabsForCargo(string $cargo): array
  {
    $permissions = $this->dashboardPermissionsConfig();
    $allTabs = array_keys($this->dashboardPermissionTabs());
    $endDates = in_array('contract_end_date_update', $this->dashboardActionsForCargo($cargo), true) ? [self::END_DATES_TAB] : [];
    if ($cargo === '' || !array_key_exists($cargo, $permissions)) {
      return $this->dashboardPermissionCompatibilityTabs(array_merge($allTabs, $endDates));
    }
    $allowed = !empty($permissions[$cargo]) ? $permissions[$cargo] : ['mis_tickets'];
    return $this->dashboardPermissionCompatibilityTabs(array_merge($allowed, $endDates));
  }

  private function canAccessDashboardTab(string $tab): bool
  {
    $tab = preg_replace('/[^a-z0-9_]/', '', strtolower($tab)) ?: '';
    return $tab !== '' && in_array($tab, $this->currentDashboardAllowedTabs(), true);
  }

  /** @param array<int,string> $allowed @return array<int,string> */
  private function dashboardPermissionCompatibilityTabs(array $allowed): array
  {
    $selected = [];
    foreach ($allowed as $tab) {
      $tabKey = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $tab)) ?: '';
      if ($tabKey !== '') {
        $selected[$tabKey] = $tabKey;
      }
    }
    // Gestor organizacional: todo funcionario ve Mi gestión; lo demás depende de los permisos por acción (org_manager_*).
    $selected[self::ORG_MANAGER_TAB] = self::ORG_MANAGER_TAB;
    // Paneles agrupados (Inicio, Actividades contractuales, Métricas): se habilitan si alguna de sus opciones lo está.
    foreach (self::DERIVED_DASHBOARD_TABS as $derivedTab => $sourceTabs) {
      foreach ($sourceTabs as $sourceTab) {
        if (isset($selected[$sourceTab])) {
          $selected[$derivedTab] = $derivedTab;
          break;
        }
      }
    }
    return array_values($selected);
  }

  /** @return array<int,string> */
  private function currentDashboardAllowedActions(): array
  {
    return $this->dashboardActionsForCargo((string) Auth::userCargo());
  }

  /** @return array<int,string> */
  private function dashboardActionsForCargo(string $cargo): array
  {
    $permissions = $this->dashboardActionPermissionsConfig();
    $allActions = $this->dashboardActionPermissionKeys();
    if ($cargo === '' || !array_key_exists($cargo, $permissions)) {
      return array_values(array_diff($allActions, self::SENSITIVE_DEFAULT_ACTIONS));
    }
    return !empty($permissions[$cargo]) ? $permissions[$cargo] : [];
  }

  /** Permiso para abrir la hoja de cierre desde su página propia (hoja-cierre.php). */
  public function canOpenClosingSheet(bool $creating): bool
  {
    return $this->canUseDashboardAction($creating ? 'closing_sheet_create' : 'closing_sheet_edit');
  }

  /** Carpeta de documentos del contrato (documentos-contrato.php): subir y eliminar. */
  public function canManageContractDocuments(): bool
  {
    return $this->canUseDashboardAction('contract_documents_manage');
  }

  /** Permisos de la hoja de cierre para sus páginas propias (revisión de servicios, ver y responder). */
  public function canUseClosingSheetAction(string $action): bool
  {
    return str_starts_with($action, 'closing_sheet_') && $this->canUseDashboardAction($action);
  }

  /** Permiso para abrir una acción de cotización desde su página propia (cotizacion.php). */
  public function canOpenQuoteFunction(string $pageAction): bool
  {
    $map = ['crear' => 'quote_create', 'editar' => 'quote_edit', 'enviar' => 'quote_send', 'orden' => 'quote_order_create'];
    return isset($map[$pageAction]) && $this->canUseDashboardAction($map[$pageAction]);
  }

  private function canUseDashboardAction(string $action): bool
  {
    $action = preg_replace('/[^a-z0-9_]/', '', strtolower($action)) ?: '';
    return $action !== '' && in_array($action, $this->currentDashboardAllowedActions(), true);
  }

  /**
   * Mantenimiento (cotizaciones, órdenes, actas y preventivas): sin 'maintenance_view_all' el funcionario solo ve los
   * registros que realizó o coordina. Devuelve null cuando ve todos; '' si no se pudo resolver su id_empleado.
   */
  private function maintenanceOwnRecordsEmployeeId(): ?string
  {
    if ($this->canViewAllMaintenanceRecords()) {
      // Quien ve todo puede elegir en los filtros "Mi portafolio" para quedarse solo con lo suyo.
      $choice = strtolower(trim((string) ($_POST['scm_portafolio'] ?? $_GET['scm_portafolio'] ?? '')));
      return $choice === 'mio' ? trim(Auth::employeeId()) : null;
    }
    return trim(Auth::employeeId());
  }

  private function canViewAllMaintenanceRecords(): bool
  {
    return $this->canManageDashboardPermissions() || $this->canUseDashboardAction('maintenance_view_all');
  }

  /**
   * Selector "Ver" de los filtros de cotizaciones, órdenes, actas y preventivas: Todos o Mi portafolio.
   * Sin permiso de ver todo queda fijo en Mi portafolio (el servidor lo impone de todas formas).
   */
  public function maintenancePortfolioSelect(string $class): string
  {
    if (!$this->canViewAllMaintenanceRecords()) {
      return '<select class="' . esc_attr($class) . '" disabled title="Tu cargo solo ve los registros que realizaste, coordinas o de casos a tu cargo."><option>Mi portafolio</option></select>';
    }
    return '<select class="' . esc_attr($class) . '" name="scm_portafolio" title="Mi portafolio: lo que realizaste, coordinas o de casos a tu cargo."><option value="todos">Todos los funcionarios</option><option value="mio">Mi portafolio</option></select>';
  }

  /** @param array<int,string> $columns Columnas SQL ya calificadas (ej. "c.`id_empleado`"). @return array{0:string,1:array<int,string>}|null */
  private function maintenanceOwnRecordsCondition(array $columns): ?array
  {
    $employeeId = $this->maintenanceOwnRecordsEmployeeId();
    if ($employeeId === null) {
      return null;
    }
    if ($employeeId === '' || $columns === []) {
      return ['1=0', []];
    }
    $parts = array_map(static fn(string $column): string => "TRIM(CAST(COALESCE({$column}, '') AS CHAR)) = ?", $columns);
    return ['(' . implode(' OR ', $parts) . ')', array_fill(0, count($columns), $employeeId)];
  }

  /** Aviso de las listas vacías cuando el cargo solo ve Mi portafolio; '' si puede ver todo. */
  private function maintenancePortfolioEmptyNote(): string
  {
    return $this->canViewAllMaintenanceRecords()
      ? ''
      : 'Tu cargo no tiene permiso para ver los registros de otros funcionarios: aquí solo salen los de tu portafolio.';
  }

  /** Corta la petición si el cargo no tiene la acción del catálogo de permisos. */
  private function requireDashboardAction(string $action, string $message = 'Tu cargo no tiene permiso para esta acción.'): void
  {
    if (!$this->canUseDashboardAction($action)) {
      $this->jsonFail($message);
    }
  }

  /** @return array<int,array<string,string>> */
  private function getDashboardCargoOptions(): array
  {
    $cargos = [];
    foreach ($this->dashboardPermissionAdminCargos() as $cargo) {
      $cargos[$cargo] = ['id' => $cargo, 'label' => 'Cargo ' . $cargo, 'name' => 'Cargo ' . $cargo, 'total' => ''];
    }
    $table = $this->db->table('jet_cct_funcionarios');
    if ($this->table_exists($table) && $this->column_exists($table, 'id_cargo')) {
      $cargoTable = $this->db->table('jet_cct_cargos');
      $hasCargoNames = $this->table_exists($cargoTable)
        && $this->column_exists($cargoTable, '_ID')
        && $this->column_exists($cargoTable, 'nombre_cargo');
      $nameSelect = $hasCargoNames ? "TRIM(COALESCE(c.`nombre_cargo`, ''))" : "''";
      $joinSql = $hasCargoNames
        ? " LEFT JOIN `{$cargoTable}` c ON TRIM(COALESCE(f.`id_cargo`, '')) = CAST(c.`_ID` AS CHAR)"
        : '';
      $rows = $this->db->getResults(
        "SELECT TRIM(COALESCE(f.`id_cargo`, '')) AS id_cargo,
                {$nameSelect} AS nombre_cargo,
                COUNT(*) AS total
           FROM `{$table}` f
           {$joinSql}
          WHERE TRIM(COALESCE(f.`id_cargo`, '')) <> ''
          GROUP BY TRIM(COALESCE(f.`id_cargo`, '')), {$nameSelect}
          ORDER BY CAST(TRIM(COALESCE(f.`id_cargo`, '')) AS UNSIGNED), TRIM(COALESCE(f.`id_cargo`, ''))"
      );
      foreach ($rows as $row) {
        $cargo = trim((string) ($row['id_cargo'] ?? ''));
        if ($cargo === '') {
          continue;
        }
        $total = (int) ($row['total'] ?? 0);
        $name = trim((string) ($row['nombre_cargo'] ?? ''));
        $displayName = $name !== '' ? $name : 'Cargo ' . $cargo;
        $cargos[$cargo] = [
          'id' => $cargo,
          'name' => $displayName,
          'label' => $displayName . ($total > 0 ? ' (' . $total . ')' : ''),
          'total' => (string) $total,
        ];
      }
    }
    ksort($cargos, SORT_NATURAL);
    return array_values($cargos);
  }

  private static function sanitizeUrl(string $url): string
  {
    return filter_var($url, FILTER_SANITIZE_URL) ?: $url;
  }

  public static function defaultPreventiveReviewUrl(): string
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    return ($base !== '' ? $base . '/' : '') . self::DEFAULT_PREVENTIVA_URL;
  }

  public static function preventiveReviewPublicUrl(int $reviewId): string
  {
    return self::defaultPreventiveReviewUrl() . rawurlencode((string) $reviewId);
  }

  public static function signedPreventiveReviewPublicUrl(int $reviewId, ?int $expires = null): string
  {
    $expires = $expires && $expires > time() ? $expires : (time() + 180 * 86400);
    return self::preventiveReviewPublicUrl($reviewId)
      . '&expires=' . rawurlencode((string) $expires)
      . '&sig=' . rawurlencode(self::preventiveReviewPublicSignature($reviewId, $expires));
  }

  public static function preventiveReviewPublicSignature(int $reviewId, int $expires): string
  {
    return hash_hmac('sha256', 'revision-preventiva|' . $reviewId . '|' . $expires, (string) SCM_APP_SECRET);
  }

  public static function preventiveReviewPublicSignatureValid(int $reviewId, int $expires, string $signature): bool
  {
    if ($reviewId <= 0 || $expires <= time() || trim($signature) === '') {
      return false;
    }
    return hash_equals(self::preventiveReviewPublicSignature($reviewId, $expires), trim($signature));
  }

  public static function defaultDeliveryReviewUrl(): string
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    return ($base !== '' ? $base . '/' : '') . self::DEFAULT_ENTREGA_URL;
  }

  public static function deliveryReviewPublicUrl(int $reviewId): string
  {
    return self::defaultDeliveryReviewUrl() . rawurlencode((string) $reviewId);
  }

  public static function signedDeliveryReviewPublicUrl(int $reviewId, ?int $expires = null): string
  {
    $expires = $expires && $expires > time() ? $expires : (time() + 180 * 86400);
    return self::deliveryReviewPublicUrl($reviewId)
      . '&expires=' . rawurlencode((string) $expires)
      . '&sig=' . rawurlencode(self::deliveryReviewPublicSignature($reviewId, $expires));
  }

  public static function deliveryReviewPublicSignature(int $reviewId, int $expires): string
  {
    return hash_hmac('sha256', 'revision-entrega|' . $reviewId . '|' . $expires, (string) SCM_APP_SECRET);
  }

  public static function deliveryReviewPublicSignatureValid(int $reviewId, int $expires, string $signature): bool
  {
    if ($reviewId <= 0 || $expires <= time() || trim($signature) === '') {
      return false;
    }
    return hash_equals(self::deliveryReviewPublicSignature($reviewId, $expires), trim($signature));
  }

  public static function inventoryPublicUrl(int $inventoryId): string
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    return ($base !== '' ? $base . '/' : '') . 'inventario.php?numero=' . rawurlencode((string) $inventoryId);
  }

  /** Enlace para destinatarios sin sesión. Va en anexos y cartas del contrato, por eso dura cinco años. */
  public static function signedInventoryPublicUrl(int $inventoryId, ?int $expires = null): string
  {
    $expires = $expires && $expires > time() ? $expires : (time() + 1825 * 86400);
    return self::inventoryPublicUrl($inventoryId)
      . '&expires=' . rawurlencode((string) $expires)
      . '&sig=' . rawurlencode(self::inventoryPublicSignature($inventoryId, $expires));
  }

  public static function inventoryPublicSignature(int $inventoryId, int $expires): string
  {
    return hash_hmac('sha256', 'inventario|' . $inventoryId . '|' . $expires, (string) SCM_APP_SECRET);
  }

  public static function inventoryPublicSignatureValid(int $inventoryId, int $expires, string $signature): bool
  {
    if ($inventoryId <= 0 || $expires <= time() || trim($signature) === '') {
      return false;
    }
    return hash_equals(self::inventoryPublicSignature($inventoryId, $expires), trim($signature));
  }

  /** Vista nativa del acta de entrega (reemplaza la página acta-de-entrega de WordPress). */
  public static function deliveryActPublicUrl(int $actId): string
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    return ($base !== '' ? $base . '/' : '') . 'acta-entrega.php?numero=' . rawurlencode((string) $actId);
  }

  /** Enlace para destinatarios sin sesión. Va en los anexos del contrato, por eso dura cinco años, como el del inventario. */
  public static function signedDeliveryActPublicUrl(int $actId, ?int $expires = null): string
  {
    $expires = $expires && $expires > time() ? $expires : (time() + 1825 * 86400);
    return self::deliveryActPublicUrl($actId)
      . '&expires=' . rawurlencode((string) $expires)
      . '&sig=' . rawurlencode(self::deliveryActPublicSignature($actId, $expires));
  }

  public static function deliveryActPublicSignature(int $actId, int $expires): string
  {
    return hash_hmac('sha256', 'acta-entrega|' . $actId . '|' . $expires, (string) SCM_APP_SECRET);
  }

  public static function deliveryActPublicSignatureValid(int $actId, int $expires, string $signature): bool
  {
    if ($actId <= 0 || $expires <= time() || trim($signature) === '') {
      return false;
    }
    return hash_equals(self::deliveryActPublicSignature($actId, $expires), trim($signature));
  }

  public static function defaultCorrectiveReviewUrl(): string
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    return ($base !== '' ? $base . '/' : '') . self::DEFAULT_CORRECTIVA_URL;
  }

  public static function correctiveReviewPublicUrl(int $reviewId): string
  {
    return self::defaultCorrectiveReviewUrl() . rawurlencode((string) $reviewId);
  }

  public static function signedCorrectiveReviewPublicUrl(int $reviewId, ?int $expires = null): string
  {
    $expires = $expires && $expires > time() ? $expires : (time() + 180 * 86400);
    $signature = self::correctiveReviewPublicSignature($reviewId, $expires);
    return self::correctiveReviewPublicUrl($reviewId)
      . '&expires=' . rawurlencode((string) $expires)
      . '&sig=' . rawurlencode($signature);
  }

  public static function correctiveReviewPublicSignature(int $reviewId, int $expires): string
  {
    return hash_hmac('sha256', $reviewId . '|' . $expires, (string) SCM_APP_SECRET);
  }

  public static function correctiveReviewPublicSignatureValid(int $reviewId, int $expires, string $signature): bool
  {
    if ($reviewId <= 0 || $expires <= time() || trim($signature) === '') {
      return false;
    }
    return hash_equals(self::correctiveReviewPublicSignature($reviewId, $expires), trim($signature));
  }

  public static function defaultMaintenanceQuoteUrl(): string
  {
    $base = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '';
    return ($base !== '' ? $base . '/' : '') . self::DEFAULT_COTIZACION_URL;
  }

  public static function maintenanceQuotePublicUrl(int $quoteId): string
  {
    return self::defaultMaintenanceQuoteUrl() . rawurlencode((string) $quoteId);
  }

  public static function signedMaintenanceQuotePublicUrl(int $quoteId, ?int $expires = null): string
  {
    $expires = $expires && $expires > time() ? $expires : (time() + 180 * 86400);
    $signature = self::maintenanceQuotePublicSignature($quoteId, $expires);
    return self::maintenanceQuotePublicUrl($quoteId)
      . '&expires=' . rawurlencode((string) $expires)
      . '&sig=' . rawurlencode($signature);
  }

  public static function maintenanceQuotePublicSignature(int $quoteId, int $expires): string
  {
    return hash_hmac('sha256', 'cotizacion_mantenimiento|' . $quoteId . '|' . $expires, (string) SCM_APP_SECRET);
  }

  public static function maintenanceQuotePublicSignatureValid(int $quoteId, int $expires, string $signature): bool
  {
    if ($quoteId <= 0 || $expires <= time() || trim($signature) === '') {
      return false;
    }
    return hash_equals(self::maintenanceQuotePublicSignature($quoteId, $expires), trim($signature));
  }

  private function normalizePropertyLocationInput(string $raw): string
  {
    $raw = trim($raw);
    if ($raw === '') {
      return '';
    }

    $coords = $this->extractCoordinatesFromLocationInput($raw);
    if (is_array($coords)) {
      $lat = rtrim(rtrim(number_format((float) $coords['lat'], 7, '.', ''), '0'), '.');
      $lng = rtrim(rtrim(number_format((float) $coords['lng'], 7, '.', ''), '0'), '.');
      return 'https://www.google.com/maps?q=' . $lat . ',' . $lng;
    }

    return trim(self::sanitizeUrl($raw));
  }

  private function extractCoordinatesFromLocationInput(string $value): ?array
  {
    $value = trim($value);
    if ($value === '') {
      return null;
    }

    if (preg_match('#maps\.app\.goo\.gl|goo\.gl/maps#i', $value)) {
      $resolvedUrl = $this->resolveRedirectUrl($value);
      if ($resolvedUrl !== '') {
        $value = $resolvedUrl;
      }
    }

    $decoded = rawurldecode($value);
    $patterns = [
      '/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/i',
      '/[?&](?:q|ll|query|destination|marker)=(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/i',
      '/[?&]mlat=(-?\d+(?:\.\d+)?).*?[?&]mlon=(-?\d+(?:\.\d+)?)/i',
      '/#map=\d+\/(-?\d+(?:\.\d+)?)\/(-?\d+(?:\.\d+)?)/i',
      '/(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/',
    ];

    foreach ($patterns as $pattern) {
      if (!preg_match($pattern, $decoded, $matches)) {
        continue;
      }

      $lat = isset($matches[1]) ? (float) str_replace(',', '.', (string) $matches[1]) : null;
      $lng = isset($matches[2]) ? (float) str_replace(',', '.', (string) $matches[2]) : null;
      if ($lat === null || $lng === null) {
        continue;
      }
      if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        continue;
      }

      return ['lat' => $lat, 'lng' => $lng];
    }

    return null;
  }

  private function resolveRedirectUrl(string $url): string
  {
    if (!function_exists('wp_remote_head') || !function_exists('wp_remote_retrieve_header')) {
      return '';
    }

    $response = wp_remote_head($url, ['redirection' => 5, 'timeout' => 8]);
    if (is_wp_error($response)) {
      return '';
    }

    $location = wp_remote_retrieve_header($response, 'location');
    return is_string($location) ? trim($location) : '';
  }

  private function maybeInsertPropertyLocationHistory(array $property, string $propertyCode, string $mapsLocation): void
  {
    $coords = $this->extractCoordinatesFromLocationInput($mapsLocation);
    if (!is_array($coords)) {
      return;
    }

    $historyTable = $this->db->table('skc_ubicacion_inmuebles_mapa');
    if (!$this->table_exists($historyTable)) {
      return;
    }

    $payload = [
      'codigo_inmueble' => $propertyCode,
      'latitud' => (float) $coords['lat'],
      'longitud' => (float) $coords['lng'],
      'fuente' => 'manual',
      'google_maps_url' => $mapsLocation,
      'created_by' => function_exists('get_current_user_id') ? (int) get_current_user_id() : 0,
      'cct_created' => function_exists('current_time') ? current_time('mysql') : date('Y-m-d H:i:s'),
    ];

    $optionalColumns = [
      'barrio' => trim((string) ($property['barrio'] ?? '')),
      'ruta' => trim((string) ($property['ruta'] ?? '')),
      'precision_metros' => 0,
      'notas' => 'Actualizado desde popup de caso',
      'page_url' => isset($_SERVER['REQUEST_URI']) ? self::sanitizeUrl((string) $_SERVER['REQUEST_URI']) : '',
      'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_USER_AGENT'])) : '',
    ];

    foreach ($optionalColumns as $column => $value) {
      if ($this->column_exists($historyTable, $column)) {
        $payload[$column] = $value;
      }
    }

    $this->db->insert($historyTable, $payload);
  }

  private function verifyCsrf(): void
  {
    $nonce = (string)($_POST['nonce'] ?? '');
    if (!\SCM\Core\App::csrf()->verify(self::NONCE_KEY, $nonce, false)) {
      http_response_code(403);
      header('Content-Type: application/json; charset=UTF-8');
      header('X-SCM-Auth: csrf-expired');
      echo json_encode([
        'success' => false,
        'data' => [
          'message' => 'La verificación de seguridad venció. Vuelve a intentarlo o recarga la página.',
          'code' => 'CSRF_EXPIRED',
        ],
      ]);
      exit;
    }
  }

  private function jsonOk(array $data): void
  {
    if (ob_get_level() > 0) {
      ob_end_clean();
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
  }

  private function jsonFail(string $message, array $extra = []): void
  {
    if (ob_get_level() > 0) {
      ob_end_clean();
    }
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'data' => ['message' => $message] + $extra], JSON_UNESCAPED_UNICODE);
    exit;
  }

  private function storedFiles(): \SCM\Support\StoredFileService
  {
    if (!$this->storedFiles instanceof \SCM\Support\StoredFileService) {
      $this->storedFiles = \SCM\Support\StoredFileService::fromRuntime();
    }
    return $this->storedFiles;
  }

  private function handleImageUpload(string $fieldName): string
  {
    $uploads = $this->storedFiles()->storeImages($fieldName, 1);
    return (string) ($uploads[0] ?? '');
  }

  /** @return string[] */
  private function handleImageUploads(string $fieldName, int $maxFiles = 10): array
  {
    return $this->storedFiles()->storeImages($fieldName, $maxFiles);
  }

  /** @return array<int,array{name:string,url:string,mime:string,width:int,height:int,bytes:int,sha256:string}> */
  private function handleImageUploadsDetailed(string $fieldName, int $maxFiles = 10): array
  {
    return $this->storedFiles()->storeImagesDetailed($fieldName, $maxFiles);
  }

  /** @param string[] $titles @return array<int,array{nombre_archivo:string,archivo:string,media_archivo:string}> */
  private function handleDocumentUploads(string $fieldName, array $titles = [], int $maxFiles = 10): array
  {
    return $this->storedFiles()->storeDocuments($fieldName, $titles, $maxFiles);
  }
  private function get_servicios_inmobiliarios_module()
  {
    if ($this->serviciosInmobiliariosModule instanceof \SCM\Modules\ServiciosInmobiliarios\ServiciosInmobiliariosModule) {
      return $this->serviciosInmobiliariosModule;
    }

    $schema = new \SCM\Support\SchemaInspector($this->db);
    $parser = new \SCM\Support\TimestampParser();
    $dateFormatter = new \SCM\Support\DateFormatter();
    $ticketsRepo = new \SCM\Repositories\TicketsRepository($this->db, $schema, $parser);

    $slaRisk    = 8;
    $slaOverdue = 15;
    $kpiRules   = [];
    $metrics = new \SCM\Metrics\ServiciosInmobiliariosMetricsService($parser, $slaRisk, $slaOverdue, $kpiRules);
    $timelineEngine = new \SCM\Timeline\TimelineEngine($parser);
    $presenter = new \SCM\Modules\ServiciosInmobiliarios\ServiciosInmobiliariosTablePresenter($dateFormatter, $parser, $timelineEngine, [$this, 'render_seguimiento_form']);
    $filters = new \SCM\Modules\ServiciosInmobiliarios\ServiciosInmobiliariosFilters();

    $this->serviciosInmobiliariosModule = new \SCM\Modules\ServiciosInmobiliarios\ServiciosInmobiliariosModule(
      $ticketsRepo,
      $filters,
      $metrics,
      $presenter
    );

    return $this->serviciosInmobiliariosModule;
  }

  private function get_generic_tickets_module()
  {
    if ($this->genericTicketsModule instanceof \SCM\Modules\GenericTickets\GenericTicketsModule) {
      return $this->genericTicketsModule;
    }

    $this->genericTicketsModule = new \SCM\Modules\GenericTickets\GenericTicketsModule($this, $this->db);
    return $this->genericTicketsModule;
  }

  private function get_seguimiento_service()
  {
    if ($this->seguimientoService instanceof \SCM\Modules\ServiciosInmobiliarios\SeguimientoService) {
      return $this->seguimientoService;
    }

    $schema = new \SCM\Support\SchemaInspector($this->db);
    $this->seguimientoService = new \SCM\Modules\ServiciosInmobiliarios\SeguimientoService($this->db, $schema);
    $this->seguimientoService->setQueue(new \SCM\Support\EmailQueue($this->db));
    return $this->seguimientoService;
  }

  private function get_pending_controller(): \SCM\Modules\Pending\PendingController
  {
    $repo = new \SCM\Modules\Pending\PendingRepository($this->db);
    $service = new \SCM\Modules\Pending\PendingService($repo);
    $view = new \SCM\Modules\Pending\PendingView();
    return new \SCM\Modules\Pending\PendingController($service, $view);
  }

  public function table_exists($table)
  {
    if (array_key_exists($table, $this->tableExistsCache)) {
      return (bool)$this->tableExistsCache[$table];
    }
    if ($this->schemaInspector === null) {
      $this->schemaInspector = new \SCM\Support\SchemaInspector($this->db);
    }
    $ok = $this->schemaInspector->tableExists((string)$table);
    $this->tableExistsCache[$table] = $ok;
    return $ok;
  }

  public function column_exists($table, $column)
  {
    $key = $table . '::' . $column;
    if (array_key_exists($key, $this->columnExistsCache)) {
      return (bool)$this->columnExistsCache[$key];
    }
    if ($this->schemaInspector === null) {
      $this->schemaInspector = new \SCM\Support\SchemaInspector($this->db);
    }
    $ok = $this->schemaInspector->columnExists((string)$table, (string)$column);
    $this->columnExistsCache[$key] = $ok;
    return $ok;
  }

  public function detect_first_existing_column($table, array $candidates): string
  {
    foreach ($candidates as $candidate) {
      if ($this->column_exists($table, $candidate)) {
        return $candidate;
      }
    }
    return '';
  }

  /** @return array<int,array{codigo:string,pais:string,label:string}> */
  private function getIndicativoOptions(): array
  {
    $table = $this->db->table('jet_cct_paises');
    if (!$this->table_exists($table) || !$this->column_exists($table, 'codigo') || !$this->column_exists($table, 'pais')) {
      return [['codigo' => '+57', 'pais' => 'Colombia', 'label' => '+57 Colombia']];
    }

    $rows = $this->db->getResults(
      "SELECT TRIM(COALESCE(`codigo`, '')) AS codigo, TRIM(COALESCE(`pais`, '')) AS pais FROM `{$table}` WHERE TRIM(COALESCE(`codigo`, '')) <> '' ORDER BY CASE WHEN TRIM(COALESCE(`codigo`, '')) = '+57' THEN 0 ELSE 1 END, pais ASC LIMIT 300"
    );

    $seen = [];
    $out = [];
    foreach ($rows as $row) {
      $codigo = trim((string)($row['codigo'] ?? ''));
      $pais = trim((string)($row['pais'] ?? ''));
      if ($codigo === '') {
        continue;
      }
      if ($codigo[0] !== '+') {
        $codigo = '+' . ltrim($codigo, '+');
      }
      if (isset($seen[$codigo])) {
        continue;
      }
      $seen[$codigo] = true;
      $label = $codigo . ($pais !== '' ? (' ' . $pais) : '');
      $out[] = ['codigo' => $codigo, 'pais' => $pais, 'label' => $label];
    }

    return !empty($out) ? $out : [['codigo' => '+57', 'pais' => 'Colombia', 'label' => '+57 Colombia']];
  }

  public function parse_unix_ts($value)
  {
    if ($value === null || $value === '') {
      return 0;
    }
    if (is_numeric($value)) {
      $ts = (int)$value;
      if ($ts > 9999999999) {
        $ts = (int)floor($ts / 1000);
      }
      return $ts > 0 ? $ts : 0;
    }
    $ts = strtotime((string)$value);
    return $ts === false ? 0 : (int)$ts;
  }

  public function format_date($ts)
  {
    $ref = (int)$ts;
    if ($ref <= 0) {
      return '';
    }
    return date('d/m/Y', $ref);
  }

  public function format_date_time($ts)
  {
    $ref = (int)$ts;
    if ($ref <= 0) {
      return '';
    }
    return date('d/m/Y H:i', $ref);
  }

  public function estado_badge($estado, $prefix = 'scm')
  {
    $label = trim((string)$estado);
    $low = strtolower($label);
    $cls = 'badge-neutral';
    if ($low === 'nuevo' || $low === 'abierto') {
      $cls = 'badge-success';
    } elseif ($low === 'en proceso') {
      $cls = 'badge-warning';
    } elseif ($low === 'en espera de respuesta' || $low === 'postergado' || $low === 'postergada' || $low === 'postergados') {
      $cls = 'badge-info';
    } elseif ($low === 'cerrado' || $low === 'cerrada' || $low === 'cerrados' || $low === 'resuelto' || $low === 'finalizado') {
      $cls = 'badge-error';
    } elseif ($low === 'cancelado' || $low === 'vencido') {
      $cls = 'badge-error';
    }
    return '<span class="badge ' . self::h($cls) . ' badge-sm">' . self::h($label !== '' ? $label : '-') . '</span>';
  }

  public function render_seguimiento_form($ticketPk, bool $canSeguimiento, bool $hasCotizacion = false): string
  {
    $view = new \SCM\Views\SeguimientoFormView();
    return $view->render((int) $ticketPk, $canSeguimiento, $hasCotizacion && $this->canUseDashboardAction('quote_respond'));
  }

  private function parse_params_generic(array $input, string $prefix): array
  {
    return $this->get_generic_tickets_module()->parse_params_generic($input, $prefix);
  }

  private function run_query_generic(array $temas, array $p, array $config = [], bool $includeRows = true): array
  {
    return $this->get_generic_tickets_module()->run_query_generic($temas, $p, $config, $includeRows);
  }

  /** @param array<int,string> $categories @return array<string,int> */
  private function my_tickets_category_counts(array $categories, string $employeeId, string $excludedDepartment = ''): array
  {
    return $this->get_generic_tickets_module()->my_tickets_category_counts($categories, $employeeId, $excludedDepartment);
  }

  private function render_generic_cards(array $rows, array $config, string $tabKey, string $statusBucket = ''): string
  {
    return $this->get_generic_tickets_module()->render_generic_cards($rows, $config, $tabKey, $statusBucket);
  }

  private function render_generic_filter_form(string $tabKey, string $prefix, array $p, bool $showTema = false, array $temaOpts = [], array $filterOptions = [], string $baseTabKey = '', string $lockedStatusLabel = ''): string
  {
    return $this->get_generic_tickets_module()->render_generic_filter_form($tabKey, $prefix, $p, $showTema, $temaOpts, $filterOptions, $baseTabKey, $lockedStatusLabel);
  }

  /** @return array<string,array<string,mixed>> */
  private function get_generic_tab_definitions(): array
  {
    return self::configuredGenericTicketTabDefinitions();
  }

  /** @return array<string,array<string,string>> */
  private function get_status_bucket_definitions(): array
  {
    return [
      'postergados' => ['label' => 'Postergados', 'locked_label' => 'Postergados'],
      'cerrados' => ['label' => 'Cerrados', 'locked_label' => 'Cerrados'],
    ];
  }

  /** @return array<string,array<string,mixed>> */
  private function get_status_topic_definitions(): array
  {
    $generic = $this->get_generic_tab_definitions();
    return [
      // Todas las categorías juntas; es la única con filtro por tema.
      'todos' => ['label' => 'Todos', 'base' => 'todos', 'kind' => 'generic', 'temas' => []],
      'mantenimiento' => [
        'label' => 'Mantenimiento',
        'base' => 'mantenimiento',
        'kind' => 'maintenance',
        'temas' => \SCM\Repositories\TicketsRepository::MAINTENANCE_TOPICS,
      ],
      'preventiva' => ['label' => 'Preventiva', 'base' => 'preventiva', 'kind' => 'generic', 'temas' => $generic['preventiva']['temas']],
      'entrega' => ['label' => 'Entrega', 'base' => 'entrega', 'kind' => 'generic', 'temas' => $generic['entrega']['temas']],
      'recibo' => ['label' => 'Recibo', 'base' => 'recibo', 'kind' => 'generic', 'temas' => $generic['recibo']['temas']],
      'contractual' => ['label' => 'Contractual', 'base' => 'contractual', 'kind' => 'generic', 'temas' => $generic['contractual']['temas']],
      'servicios_publicos' => ['label' => 'Servicios públicos', 'base' => 'servicios_publicos', 'kind' => 'generic', 'temas' => $generic['servicios_publicos']['temas']],
      'contable' => ['label' => 'Contable', 'base' => 'contable', 'kind' => 'generic', 'temas' => $generic['contable']['temas']],
      'certificaciones' => ['label' => 'Certificaciones', 'base' => 'certificaciones', 'kind' => 'generic', 'temas' => $generic['certificaciones']['temas']],
    ];
  }

  private function status_dom_key(string $bucketKey, string $topicKey): string
  {
    return preg_replace('/[^a-z0-9_-]/', '', strtolower($bucketKey . '-' . $topicKey)) ?: 'status';
  }

  private function status_prefix(string $bucketKey, string $topicKey): string
  {
    $bucketCode = $bucketKey === 'cerrados' ? 'c' : 'p';
    $topicCode = preg_replace('/[^a-z0-9_]/', '', strtolower(str_replace('-', '_', $topicKey))) ?: 'topic';
    return 'scms_' . $bucketCode . '_' . $topicCode . '_';
  }

  private function normalize_status_bucket(string $bucketKey): string
  {
    $bucketKey = preg_replace('/[^a-z0-9_-]/', '', strtolower($bucketKey)) ?: '';
    return isset($this->get_status_bucket_definitions()[$bucketKey]) ? $bucketKey : '';
  }

  private function normalize_status_topic(string $topicKey): string
  {
    $topicKey = preg_replace('/[^a-z0-9_-]/', '', strtolower($topicKey)) ?: '';
    return isset($this->get_status_topic_definitions()[$topicKey]) ? $topicKey : '';
  }

  /**
   * @param array<string,string> $bucketDefs
   * @param array<string,array<string,mixed>> $topicDefs
   * @param array<string,string> $config
   * @param array<string,mixed> $maintenanceFilterOptions
   * @return array<string,array<string,array<string,mixed>>>
   */
  private function build_status_bucket_results(array $bucketDefs, array $topicDefs, array $config, array $maintenanceFilterOptions, bool $hydrateRows = true): array
  {
    $out = [];
    foreach ($bucketDefs as $bucketKey => $_bucketDef) {
      $out[$bucketKey] = [];
      foreach ($topicDefs as $topicKey => $_topicDef) {
        $out[$bucketKey][$topicKey] = $this->build_status_topic_result($bucketKey, $topicKey, $config, $_GET, $maintenanceFilterOptions, $hydrateRows);
      }
    }
    return $out;
  }

  private function render_lazy_tickets_placeholder(string $message = 'Selecciona esta vista para cargar casos.'): string
  {
    return '<div class="scm-empty scm-lazy-empty"><p>' . esc_html($message) . '</p></div>';
  }

  private function render_lazy_filter_form(string $domKey, string $prefix): string
  {
    return '<div class="scm-filter-card card">'
      . '<form id="scm-form-' . esc_attr($domKey) . '" autocomplete="off">'
      . '<input type="hidden" name="' . esc_attr($prefix) . 'page" value="1">'
      . '<div class="scm-empty scm-lazy-empty"><p>Los filtros se cargarán con esta vista.</p></div>'
      . '<span class="scm-spinner" id="scm-spinner-' . esc_attr($domKey) . '"></span>'
      . '</form></div>';
  }

  /**
   * @param array<string,string> $config
   * @param array<string,mixed> $input
   * @param array<string,mixed> $maintenanceFilterOptions
   * @return array<string,mixed>
   */
  private function build_status_topic_result(string $bucketKey, string $topicKey, array $config, array $input, array $maintenanceFilterOptions, bool $hydrateRows = true): array
  {
    $bucketDefs = $this->get_status_bucket_definitions();
    $topicDefs = $this->get_status_topic_definitions();
    if (!isset($bucketDefs[$bucketKey], $topicDefs[$topicKey])) {
      return [
        'dom_key' => $this->status_dom_key($bucketKey, $topicKey),
        'prefix' => $this->status_prefix($bucketKey, $topicKey),
        'count' => 0,
        'cards' => '<div class="scm-empty"><p>No se encontraron casos.</p></div>',
        'pagination' => '',
        'form' => '',
        'stats' => ['total' => 0],
      ];
    }

    $def = $topicDefs[$topicKey];
    $domKey = $this->status_dom_key($bucketKey, $topicKey);
    $prefix = $this->status_prefix($bucketKey, $topicKey);
    $lockedStatusLabel = (string) ($bucketDefs[$bucketKey]['locked_label'] ?? '');
    $kind = (string) ($def['kind'] ?? 'generic');

    if ($kind === 'maintenance') {
      $module = $this->get_servicios_inmobiliarios_module();
      $params = $module->parseParams($input, $prefix);
      if (!$hydrateRows) {
        return [
          'dom_key' => $domKey,
          'prefix' => $prefix,
          'params' => $params,
          'count' => 0,
          'cards' => $this->render_lazy_tickets_placeholder(),
          'pagination' => '',
          'form' => $this->render_lazy_filter_form($domKey, $prefix),
          'stats' => ['total' => 0],
          'loaded' => false,
        ];
      }
      $result = $module->run($params, $config, $bucketKey);
      $stats = is_array($result['stats'] ?? null) ? $result['stats'] : [];
      $maintenanceFilterOptions['estado_admin'] = $result['admin_status_options'] ?? [];
      return [
        'dom_key' => $domKey,
        'prefix' => $prefix,
        'params' => $params,
        'count' => (int) ($stats['total'] ?? 0),
        'cards' => (string) ($result['tbody'] ?? ''),
        'pagination' => (string) ($result['pagination_html'] ?? ''),
        'form' => $this->render_status_maintenance_filter_form($domKey, $prefix, $params, $maintenanceFilterOptions, $lockedStatusLabel, true, $bucketKey),
        'stats' => $stats,
        'loaded' => true,
      ];
    }

    $params = $this->parse_params_generic($input, $prefix);
    $params['_scmStatusBucket'] = $bucketKey;
    $isAllTopics = $topicKey === 'todos';
    if ($isAllTopics) {
      $params['_scmMyCategory'] = 'todos_panel';
    }
    $temas = is_array($def['temas'] ?? null) ? $def['temas'] : [];
    $baseTabKey = (string) ($def['base'] ?? $topicKey);
    if (!$hydrateRows) {
      return [
        'dom_key' => $domKey,
        'prefix' => $prefix,
        'params' => $params,
        'count' => 0,
        'cards' => $this->render_lazy_tickets_placeholder(),
        'pagination' => '',
        'form' => $this->render_lazy_filter_form($domKey, $prefix),
        'stats' => ['total' => 0],
        'loaded' => false,
      ];
    }
    $result = $this->run_query_generic($temas, $params, $config, $hydrateRows);
    $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
    $stats = is_array($result['stats'] ?? null) ? $result['stats'] : [];
    $pagination = is_array($result['pagination'] ?? null) ? $result['pagination'] : ['page' => 1, 'total_pages' => 1, 'total' => 0];
    $filterOptions = $this->get_generic_tickets_module()->get_generic_filter_options($temas);
    $filterOptions['estado_admin'] = $result['admin_status_options'] ?? [];
    $topicOptions = $isAllTopics
      ? $this->get_servicios_inmobiliarios_module()->getTicketTopicOptionsExceptDepartment('Servicio al cliente')
      : [];

    return [
      'dom_key' => $domKey,
      'prefix' => $prefix,
      'params' => $params,
      'count' => (int) ($stats['total'] ?? 0),
      'cards' => $hydrateRows ? $this->render_generic_cards($rows, $config, $baseTabKey, $bucketKey) : $this->render_lazy_tickets_placeholder(),
      'pagination' => $hydrateRows ? $this->get_generic_tickets_module()->render_generic_pagination($domKey, $pagination) : '',
      'form' => $this->render_generic_filter_form($domKey, $prefix, $params, $isAllTopics, $topicOptions, $filterOptions, $baseTabKey, $lockedStatusLabel),
      'stats' => $stats,
      'loaded' => $hydrateRows,
    ];
  }

  private function render_status_maintenance_filter_form(string $domKey, string $prefix, array $p, array $filterOptions, string $lockedStatusLabel, bool $allowExport = false, string $statusBucket = ''): string
  {
    ob_start();
?>
    <div class="scm-filter-card card">
      <h3>Filtros</h3>
      <form id="scm-form-<?php echo esc_attr($domKey); ?>" autocomplete="off">
        <input type="hidden" id="<?php echo esc_attr($prefix); ?>page" name="<?php echo esc_attr($prefix); ?>page" value="<?php echo esc_attr((string)($p['fPage'] ?? 1)); ?>">
        <div class="scm-grid">
          <?= \SCM\Support\CaseFilterFields::administrativeStatus($prefix, $p, $filterOptions['estado_admin'] ?? []) ?>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>estado_bloqueado">Vista</label><input id="<?php echo esc_attr($prefix); ?>estado_bloqueado" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr($lockedStatusLabel); ?>" readonly></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>sort">Ordenar por</label><select id="<?php echo esc_attr($prefix); ?>sort" name="<?php echo esc_attr($prefix); ?>sort" class="select select-bordered select-sm scm-select scm-sort-select">
              <option value="created_desc" <?php selected((string) ($p['fSort'] ?? 'created_desc'), 'created_desc'); ?>>Fecha de creaci&oacute;n reciente</option>
              <option value="created_asc" <?php selected((string) ($p['fSort'] ?? ''), 'created_asc'); ?>>Fecha de creaci&oacute;n antigua</option>
              <option value="stale_desc" <?php selected((string) ($p['fSort'] ?? ''), 'stale_desc'); ?>>M&aacute;s tiempo sin actualizar</option>
              <option value="stale_asc" <?php selected((string) ($p['fSort'] ?? ''), 'stale_asc'); ?>>Actualizados recientemente</option>
              <option value="magnitude_desc" <?php selected((string) ($p['fSort'] ?? ''), 'magnitude_desc'); ?>>Mayor magnitud</option>
              <option value="magnitude_asc" <?php selected((string) ($p['fSort'] ?? ''), 'magnitude_asc'); ?>>Menor magnitud</option>
            </select></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>id_empleado">Funcionario</label><select id="<?php echo esc_attr($prefix); ?>id_empleado" name="<?php echo esc_attr($prefix); ?>id_empleado" class="select select-bordered select-sm scm-select">
              <option value="">Todos</option><?php foreach (($filterOptions["funcionarios"] ?? []) as $func): $fId = trim((string)($func["id"] ?? ""));
                                                if ($fId === "") continue; ?>
                <option value="<?php echo esc_attr($fId); ?>" <?php selected(($p["fEmpleado"] ?? ""), $fId); ?>><?php echo esc_html((string)($func["label"] ?? $fId)); ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>inmueble">Inmueble SIMI</label><input id="<?php echo esc_attr($prefix); ?>inmueble" name="<?php echo esc_attr($prefix); ?>inmueble" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($p['fInmueble'] ?? '')); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>contrato">Contrato</label><input id="<?php echo esc_attr($prefix); ?>contrato" name="<?php echo esc_attr($prefix); ?>contrato" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($p["fContrato"] ?? "")); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>caso"># caso</label><input id="<?php echo esc_attr($prefix); ?>caso" name="<?php echo esc_attr($prefix); ?>caso" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($p["fCaso"] ?? "")); ?>" placeholder="Ej: 10368"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>asunto">Asunto</label><input id="<?php echo esc_attr($prefix); ?>asunto" name="<?php echo esc_attr($prefix); ?>asunto" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($p["fAsunto"] ?? "")); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>arrendatario">Arrendatario</label><input id="<?php echo esc_attr($prefix); ?>arrendatario" name="<?php echo esc_attr($prefix); ?>arrendatario" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($p["fArrendatario"] ?? "")); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>propietario">Propietario</label><input id="<?php echo esc_attr($prefix); ?>propietario" name="<?php echo esc_attr($prefix); ?>propietario" class="input input-bordered input-sm scm-input" type="text" value="<?php echo esc_attr((string)($p["fPropietario"] ?? "")); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>barrio">Barrio</label><select id="<?php echo esc_attr($prefix); ?>barrio" name="<?php echo esc_attr($prefix); ?>barrio" class="select select-bordered select-sm scm-select">
              <option value="">Todos</option><?php foreach (($filterOptions["barrios"] ?? []) as $barrioOpt): ?><option value="<?php echo esc_attr((string)$barrioOpt); ?>" <?php selected((string)($p["fBarrio"] ?? ""), (string)$barrioOpt); ?>><?php echo esc_html((string)$barrioOpt); ?></option><?php endforeach; ?>
            </select></div>
          <div class="scm-field scm-date-range-field"><label id="<?php echo esc_attr($prefix); ?>fecha_rango_label">Fecha</label><div class="scm-date-range-control" role="group" aria-labelledby="<?php echo esc_attr($prefix); ?>fecha_rango_label"><div class="scm-date-range-part"><span>Desde</span><input id="<?php echo esc_attr($prefix); ?>fecha_desde" name="<?php echo esc_attr($prefix); ?>fecha_desde" type="date" value="<?php echo esc_attr((string)($p["fFechaDesde"] ?? "")); ?>" aria-label="Fecha desde"></div><span class="scm-date-range-separator" aria-hidden="true">&rarr;</span><div class="scm-date-range-part"><span>Hasta</span><input id="<?php echo esc_attr($prefix); ?>fecha_hasta" name="<?php echo esc_attr($prefix); ?>fecha_hasta" type="date" value="<?php echo esc_attr((string)($p["fFechaHasta"] ?? "")); ?>" aria-label="Fecha hasta"></div></div></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>magnitud_caso">Magnitud caso</label><select id="<?php echo esc_attr($prefix); ?>magnitud_caso" name="<?php echo esc_attr($prefix); ?>magnitud_caso" class="select select-bordered select-sm scm-select">
              <option value="">Todas las magnitudes</option>
              <option value="critico" <?php selected(($p['fMagnitudCaso'] ?? ''), 'critico'); ?>>Cr&iacute;tico</option>
              <option value="alto" <?php selected(($p['fMagnitudCaso'] ?? ''), 'alto'); ?>>Alto</option>
              <option value="medio" <?php selected(($p['fMagnitudCaso'] ?? ''), 'medio'); ?>>Medio</option>
              <option value="bajo" <?php selected(($p['fMagnitudCaso'] ?? ''), 'bajo'); ?>>Bajo</option>
            </select></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>revision">Revisi&oacute;n</label><select id="<?php echo esc_attr($prefix); ?>revision" name="<?php echo esc_attr($prefix); ?>revision" class="select select-bordered select-sm scm-select">
              <option value="">Todas</option>
              <option value="has" <?php selected(($p['fRevision'] ?? ''), 'has'); ?>>Con revisi&oacute;n</option>
              <option value="none" <?php selected(($p['fRevision'] ?? ''), 'none'); ?>>Sin revisi&oacute;n</option>
            </select></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>perturbacion">Perturbaci&oacute;n</label><select id="<?php echo esc_attr($prefix); ?>perturbacion" name="<?php echo esc_attr($prefix); ?>perturbacion" class="select select-bordered select-sm scm-select">
              <option value="">Todas</option>
              <option value="has" <?php selected(strtolower((string) ($p['fPerturbacion'] ?? '')), 'has'); ?>>Con perturbaci&oacute;n</option>
              <option value="none" <?php selected(strtolower((string) ($p['fPerturbacion'] ?? '')), 'none'); ?>>Sin perturbaci&oacute;n</option>
            </select></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>cotizacion">Cotizaci&oacute;n</label><select id="<?php echo esc_attr($prefix); ?>cotizacion" name="<?php echo esc_attr($prefix); ?>cotizacion" class="select select-bordered select-sm scm-select">
              <option value="">Todas</option>
              <option value="has" <?php selected(($p['fCotizacion'] ?? ''), 'has'); ?>>Con cotizaci&oacute;n</option>
              <option value="none" <?php selected(($p['fCotizacion'] ?? ''), 'none'); ?>>Sin cotizaci&oacute;n</option>
            </select></div>
          <div class="scm-field scm-cotizacion-dependent" data-cotizacion-dependent-for="<?php echo esc_attr($prefix); ?>cotizacion"><label for="<?php echo esc_attr($prefix); ?>cotizacion_enviada">Fue enviada</label><select id="<?php echo esc_attr($prefix); ?>cotizacion_enviada" name="<?php echo esc_attr($prefix); ?>cotizacion_enviada" class="select select-bordered select-sm scm-select">
              <option value="">Todas</option>
              <option value="si" <?php selected(($p['fCotizacionEnviada'] ?? ''), 'si'); ?>>S&iacute;</option>
              <option value="no" <?php selected(($p['fCotizacionEnviada'] ?? ''), 'no'); ?>>No</option>
            </select></div>
          <div class="scm-field scm-cotizacion-dependent" data-cotizacion-dependent-for="<?php echo esc_attr($prefix); ?>cotizacion"><label for="<?php echo esc_attr($prefix); ?>cotizacion_estado">Estado cotizaci&oacute;n</label><select id="<?php echo esc_attr($prefix); ?>cotizacion_estado" name="<?php echo esc_attr($prefix); ?>cotizacion_estado" class="select select-bordered select-sm scm-select">
              <option value="">Todos</option><?php foreach (($filterOptions["cotizacion_estado"] ?? []) as $cotEstadoOpt): ?><option value="<?php echo esc_attr((string)$cotEstadoOpt); ?>" <?php selected((string)($p["fCotizacionEstado"] ?? ""), (string)$cotEstadoOpt); ?>><?php echo esc_html((string)$cotEstadoOpt); ?></option><?php endforeach; ?>
            </select></div>
          <?= \SCM\Support\CaseFilterFields::financing($prefix, $p) ?>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>estado_actualizacion">Estado de actualizaci&oacute;n</label><select id="<?php echo esc_attr($prefix); ?>estado_actualizacion" name="<?php echo esc_attr($prefix); ?>estado_actualizacion" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option>
                  <option value="al_dia" <?php selected(($p['fEstadoActualizacion'] ?? ''), 'al_dia'); ?>>Al d&iacute;a</option>
                  <option value="atrasado" <?php selected(($p['fEstadoActualizacion'] ?? ''), 'atrasado'); ?>>Atrasado</option>
                </select></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>sin_actualizar">Sin actualizar desde gesti&oacute;n</label><select id="<?php echo esc_attr($prefix); ?>sin_actualizar" name="<?php echo esc_attr($prefix); ?>sin_actualizar" class="select select-bordered select-sm scm-select">
              <option value="">Todos</option>
              <option value="1" <?php selected(($p['fSinActualizar'] ?? ''), '1'); ?>>+1 d&iacute;a</option>
              <option value="3" <?php selected(($p['fSinActualizar'] ?? ''), '3'); ?>>+3 d&iacute;as</option>
              <option value="7" <?php selected(($p['fSinActualizar'] ?? ''), '7'); ?>>+7 d&iacute;as</option>
            </select></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>tuvo_seguimiento">Tuvo seguimiento</label><select id="<?php echo esc_attr($prefix); ?>tuvo_seguimiento" name="<?php echo esc_attr($prefix); ?>tuvo_seguimiento" class="select select-bordered select-sm scm-select">
              <option value="">Todos</option>
              <option value="Si" <?php selected(($p['fTuvoSeguimiento'] ?? ''), 'Si'); ?>>Si</option>
              <option value="No" <?php selected(($p['fTuvoSeguimiento'] ?? ''), 'No'); ?>>No</option>
            </select></div>
          <?php echo \SCM\Support\CaseFilterFields::executor($prefix, $p); ?>
        </div>
        <div class="scm-actions">
          <button class="scm-btn-primary btn btn-primary" type="submit">Filtrar</button>
          <?php if ($allowExport && ($this->canManageDashboardPermissions() || $this->canUseDashboardAction('case_export_excel'))): ?>
            <button class="scm-btn-secondary btn btn-outline" type="button" data-scm-export-cases data-scm-export-topic="mantenimiento" data-scm-export-bucket="<?php echo esc_attr($statusBucket); ?>"><i class="fas fa-file-excel" aria-hidden="true"></i> Exportar Excel</button>
          <?php endif; ?>
          <button class="scm-btn-secondary btn btn-outline" type="button" id="scm-clear-<?php echo esc_attr($domKey); ?>">Limpiar</button>
          <span class="scm-spinner" id="scm-spinner-<?php echo esc_attr($domKey); ?>"><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span></span>
        </div>
      </form>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /**
   * @param array<string,string> $bucketDef
   * @param array<string,array<string,mixed>> $topicDefs
   * @param array<string,array<string,mixed>> $bucketResults
   */
  private function render_status_bucket_panel(string $bucketKey, array $bucketDef, array $topicDefs, array $bucketResults): string
  {
    ob_start();
    $activeTopicKey = '';
    foreach ($topicDefs as $topicKey => $_topicDef) {
      $data = is_array($bucketResults[$topicKey] ?? null) ? $bucketResults[$topicKey] : [];
      if ($topicKey !== 'todos' && (int)($data['count'] ?? 0) > 0) {
        $activeTopicKey = $topicKey;
        break;
      }
    }
    if ($activeTopicKey === '') {
      $keys = array_keys($topicDefs);
      $activeTopicKey = isset($topicDefs['mantenimiento']) ? 'mantenimiento' : (string)($keys[0] ?? '');
    }
?>
    <div class="scm-status-bucket" data-status-bucket="<?php echo esc_attr($bucketKey); ?>">
      <div class="scm-status-subtabs" role="tablist" aria-label="<?php echo esc_attr((string)($bucketDef['label'] ?? 'Casos')); ?>">
        <?php foreach ($topicDefs as $topicKey => $topicDef):
          $domKey = $this->status_dom_key($bucketKey, $topicKey);
          $isActive = $topicKey === $activeTopicKey; ?>
          <button class="scm-status-topic-tab<?php echo $isActive ? ' active' : ''; ?>" type="button" data-status-target="<?php echo esc_attr($domKey); ?>" data-status-bucket="<?php echo esc_attr($bucketKey); ?>" data-status-topic="<?php echo esc_attr($topicKey); ?>">
            <?php echo esc_html((string)($topicDef['label'] ?? $topicKey)); ?>
          </button>
        <?php endforeach; ?>
      </div>
      <?php foreach ($topicDefs as $topicKey => $topicDef):
        $domKey = $this->status_dom_key($bucketKey, $topicKey);
        $data = is_array($bucketResults[$topicKey] ?? null) ? $bucketResults[$topicKey] : [];
        $isActive = $topicKey === $activeTopicKey; ?>
        <div class="scm-status-topic-panel<?php echo $isActive ? ' active' : ''; ?>" id="scm-status-panel-<?php echo esc_attr($domKey); ?>" data-status-key="<?php echo esc_attr($domKey); ?>" data-status-bucket="<?php echo esc_attr($bucketKey); ?>" data-status-topic="<?php echo esc_attr($topicKey); ?>" data-scm-loaded="<?php echo !empty($data['loaded']) ? '1' : '0'; ?>">
          <div class="scm-status-topic-head">
            <div>
              <h3><?php echo esc_html((string)($topicDef['label'] ?? $topicKey)); ?></h3>
              <p><?php echo esc_html((string)($bucketDef['label'] ?? 'Casos')); ?></p>
            </div>
            <span class="scm-status-count"><strong id="scm-<?php echo esc_attr($domKey); ?>-count"><?php echo esc_html((string)($data['count'] ?? 0)); ?></strong> casos</span>
          </div>
          <?php echo (string)($data['form'] ?? ''); ?>
          <div class="scm-cards-wrap">
            <div class="scm-ticket-cards" id="scm-status-cards-<?php echo esc_attr($domKey); ?>"><?php echo (string)($data['cards'] ?? ''); ?></div>
          </div>
          <div class="scm-pagination" id="scm-status-pagination-<?php echo esc_attr($domKey); ?>"><?php echo (string)($data['pagination'] ?? ''); ?></div>
        </div>
      <?php endforeach; ?>
    </div>
<?php
    return (string) ob_get_clean();
  }

}
