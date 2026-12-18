<?php

declare(strict_types=1);

/**
 * Layout Maestro - Header Global
 * SKC SuCasa Inmobiliaria — Control de Servicios Inmobiliarios
 *
 * Variables esperadas (opcionales con valores predeterminados):
 * @var string|null $page_title
 * @var string|null $current_page   ('metricas'|'contratos'|'tickets'|'liquidacion'|'administrativas'|'vencimientos')
 * @var string|null $user_name
 * @var string|null $user_role
 * @var string|null $user_avatar
 * @var string|null $base_url
 * @var bool|null   $standalone_function
 */

if (!defined('SCM_BASE_URL')) {
  $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
  $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
  define('SCM_BASE_URL', $protocol . $host);
}

$baseUrl = isset($base_url) && $base_url !== '' ? rtrim((string)$base_url, '/') : rtrim((string)SCM_BASE_URL, '/');

// Resolver información de usuario y cargo
$authUserName = class_exists('\SCM\Core\Auth') ? \SCM\Core\Auth::user() : '';
$authUserCargo = class_exists('\SCM\Core\Auth') ? \SCM\Core\Auth::userCargo() : '';
$authUserCargoName = class_exists('\SCM\Core\Auth') ? \SCM\Core\Auth::userCargoName() : '';

$userName = !empty($user_name) ? (string)$user_name : (!empty($authUserName) ? $authUserName : 'Royner Guardo');
$userRole = !empty($user_role) ? (string)$user_role : (!empty($authUserCargoName) ? $authUserCargoName : (!empty($authUserCargo) ? $authUserCargo : 'Administrador Operativo'));
$pageTitle = !empty($page_title) ? (string)$page_title : 'Dashboard administrativo · SKC SuCasa Inmobiliaria';

// Logo corporativo y favicon/isologo desde wp_jet_cct_confi_sistema
$logoUrl = function_exists('system_image')
  ? \system_image('portal_logo_url', defined('SCM_DEFAULT_PORTAL_LOGO_URL') ? SCM_DEFAULT_PORTAL_LOGO_URL : '')
  : (defined('SCM_DEFAULT_PORTAL_LOGO_URL') ? SCM_DEFAULT_PORTAL_LOGO_URL : 'https://sucasainmobiliaria.com.co/wp-content/uploads/2023/07/SUCASA_PNG_CALIDAD-NORMAL_5.png');

$faviconUrl = function_exists('system_image')
  ? \system_image('portal_favicon_url', defined('SCM_DEFAULT_PORTAL_FAVICON_URL') ? SCM_DEFAULT_PORTAL_FAVICON_URL : '')
  : (defined('SCM_DEFAULT_PORTAL_FAVICON_URL') ? SCM_DEFAULT_PORTAL_FAVICON_URL : 'https://sucasainmobiliaria.com.co/wp-content/uploads/2026/06/cropped-ISOLOGO-WEB.png');

$isologoUrl = function_exists('system_image')
  ? \system_image('portal_isologo_url', $faviconUrl)
  : $faviconUrl;

// Avatar oficial: usar isologo corporativo (eliminando la foto stock genérica)
$defaultAvatar = $isologoUrl !== '' ? $isologoUrl : ($baseUrl . '/assets/img/cropped-ISOLOGO-WEB.png');
$userAvatar = !empty($user_avatar) ? (string)$user_avatar : $defaultAvatar;

// Resolver notificaciones operativas recientes (casos nuevos, pendientes del área de servicios inmobiliarios)
$operationalNotifications = [];
$unreadNotifCount = 0;
if (class_exists('\SCM\Core\App')) {
  try {
    $notifDb = \SCM\Core\App::db();
    $ticketsTable = $notifDb->table('jet_cct_tickets');
    $currentEmployeeId = class_exists('\SCM\Core\Auth') ? \SCM\Core\Auth::employeeId() : '';
    $operationalTopicLowers = [];
    if (class_exists('\SCM\App\SuCasaControlServiciosInmobiliarios')) {
      foreach (\SCM\App\SuCasaControlServiciosInmobiliarios::configuredGenericTicketTabDefinitions() as $topicDef) {
        foreach ((array) ($topicDef['temas'] ?? []) as $topicValue) {
          $topicValue = mb_strtolower(trim((string) $topicValue), 'UTF-8');
          if ($topicValue !== '') {
            $operationalTopicLowers[$topicValue] = true;
          }
        }
      }
    }
    foreach ([
      'solicitud de servicios publicos' => 'solicitud de servicios públicos',
      'solicitudes de servicios publicos' => 'solicitudes de servicios públicos',
      'procesos juridicos' => 'procesos jurídicos',
      'proceso juridico' => 'proceso jurídico',
      'retencion de contrato' => 'retención de contrato',
      'revision preventiva' => 'revisión preventiva',
    ] as $plainTopic => $accentedTopic) {
      if (isset($operationalTopicLowers[$plainTopic])) {
        $operationalTopicLowers[$accentedTopic] = true;
      }
    }
    $operationalTopics = array_keys($operationalTopicLowers);
    $operationalTopicSql = '';
    $operationalTopicArgs = [];
    if ($operationalTopics !== []) {
      $operationalTopicSql = " OR LOWER(TRIM(COALESCE(`tema_ayuda`, ''))) IN (" . implode(',', array_fill(0, count($operationalTopics), '?')) . ")";
      $operationalTopicArgs = $operationalTopics;
    }

    $whereOperational = "LOWER(TRIM(COALESCE(`estado`, ''))) IN ('nuevo', 'en proceso')
      AND LOWER(TRIM(COALESCE(`estado_administrativo`, ''))) NOT IN ('cerrado', 'resuelto', 'finalizado', 'desistido')
      AND LOWER(TRIM(COALESCE(`departamento`, ''))) != 'servicio al cliente'
      AND (
        `departamento` IN ('Servicio al arrendatario', 'Servicio al propietario')
        OR LOWER(TRIM(COALESCE(`departamento`, ''))) = 'mantenimiento'
        OR LOWER(COALESCE(`tema_ayuda`, '')) LIKE '%reparacion%'
        OR LOWER(COALESCE(`tema_ayuda`, '')) LIKE '%mantenimiento%'
        {$operationalTopicSql}
      )
      AND LOWER(TRIM(COALESCE(`tema_ayuda`, ''))) NOT IN (
        'arriendo', 'captacion', 'venta', 'recaptacion', 'ruta', 'actualizacion', 'arriendo o venta', 'retoque'
      )";

    $countRes = $notifDb->getResults("SELECT COUNT(*) AS total FROM `{$ticketsTable}` WHERE {$whereOperational}", $operationalTopicArgs);
    if (!empty($countRes[0]['total'])) {
      $unreadNotifCount = (int) $countRes[0]['total'];
    }

    $recentTickets = $notifDb->getResults(
      "SELECT `_ID`, `id_ticket`, `asunto`, `departamento`, `tema_ayuda`, `estado`, `estado_administrativo`, 
              `nombre_empleado`, `id_empleado`, `cct_created`, `cct_modified`
         FROM `{$ticketsTable}`
        WHERE {$whereOperational}
        ORDER BY `_ID` DESC
        LIMIT 8",
      $operationalTopicArgs
    );

    if (is_array($recentTickets)) {
      foreach ($recentTickets as $tRow) {
        $pk = (int) ($tRow['_ID'] ?? 0);
        $logical = trim((string) ($tRow['id_ticket'] ?? '')) ?: (string) $pk;
        $subject = trim((string) ($tRow['asunto'] ?? '')) ?: ('Caso #' . $logical);
        $st = trim((string) ($tRow['estado'] ?? 'Abierto'));
        $stAdmin = trim((string) ($tRow['estado_administrativo'] ?? ''));
        $emp = trim((string) ($tRow['nombre_empleado'] ?? ''));
        $empId = trim((string) ($tRow['id_empleado'] ?? ''));
        $created = trim((string) ($tRow['cct_created'] ?? ''));
        $tema = trim((string) ($tRow['tema_ayuda'] ?? ''));
        $depto = trim((string) ($tRow['departamento'] ?? ''));

        $isMine = ($currentEmployeeId !== '' && $empId === $currentEmployeeId);
        $isUnassigned = ($empId === '' || $empId === '0');

        $timeAgo = 'Reciente';
        if ($created !== '') {
          $ts = strtotime($created);
          if ($ts > 0) {
            $diff = time() - $ts;
            if ($diff < 3600) {
              $m = max(1, (int) round($diff / 60));
              $timeAgo = "Hace {$m} min";
            } elseif ($diff < 86400) {
              $h = (int) floor($diff / 3600);
              $timeAgo = "Hace {$h}h";
            } else {
              $d = (int) floor($diff / 86400);
              $timeAgo = "Hace {$d}d";
            }
          }
        }

        $topicKey = mb_strtolower($tema, 'UTF-8');
        $deptoKey = mb_strtolower($depto, 'UTF-8');
        $subtab = 'mant';
        $icon = 'build';
        $areaLabel = 'Mantenimiento';

        if (str_contains($topicKey, 'servicios public') || str_contains($topicKey, 'servicio publico') || str_contains($topicKey, 'servicios públic') || str_contains($topicKey, 'servicio públic')) {
          // Antes que Mantenimiento: estas solicitudes llegan con departamento "Mantenimiento".
          $subtab = 'servicios_publicos';
          $icon = 'water_drop';
          $areaLabel = 'Servicios públicos';
        } elseif (str_contains($topicKey, 'reparacion') || str_contains($topicKey, 'mejora') || str_contains($topicKey, 'mantenimiento') || $deptoKey === 'mantenimiento') {
          $subtab = 'mant';
          $icon = 'build';
          $areaLabel = 'Mantenimiento';
        } elseif (str_contains($topicKey, 'preventiva')) {
          $subtab = 'preventiva';
          $icon = 'verified';
          $areaLabel = 'Preventiva';
        } elseif (str_contains($topicKey, 'entrega')) {
          $subtab = 'entrega';
          $icon = 'key';
          $areaLabel = 'Entrega';
        } elseif (str_contains($topicKey, 'recibo')) {
          $subtab = 'recibo';
          $icon = 'home_pin';
          $areaLabel = 'Recibo';
        } elseif (str_contains($topicKey, 'certificacion')) {
          $subtab = 'certificaciones';
          $icon = 'verified_user';
          $areaLabel = 'Certificaciones';
        } elseif (str_contains($topicKey, 'contable')) {
          $subtab = 'contable';
          $icon = 'receipt_long';
          $areaLabel = 'Contable';
        } elseif (str_contains($topicKey, 'juridic') || str_contains($topicKey, 'contractual') || str_contains($topicKey, 'retencion')) {
          $subtab = 'contractual';
          $icon = 'gavel';
          $areaLabel = 'Contractual';
        }

        $typeLabel = 'Nuevo';
        $badgeClass = 'bg-blue-50 text-blue-700 border-blue-200';
        if ($isUnassigned) {
          $typeLabel = 'Sin asignar';
          $badgeClass = 'bg-amber-50 text-amber-700 border-amber-200';
        } elseif ($isMine) {
          $typeLabel = 'Tu caso';
          $badgeClass = 'bg-emerald-50 text-emerald-700 border-emerald-200';
        } elseif ($stAdmin !== '') {
          $typeLabel = $stAdmin;
        }

        $operationalNotifications[] = [
          'pk' => $pk,
          'id' => $logical,
          'asunto' => $subject,
          'tema' => $tema,
          'departamento' => $depto,
          'subtab' => $subtab,
          'icon' => $icon,
          'area_label' => $areaLabel,
          'estado' => $st,
          'estado_admin' => $stAdmin,
          'empleado' => $emp,
          'is_mine' => $isMine,
          'is_unassigned' => $isUnassigned,
          'time_ago' => $timeAgo,
          'type_label' => $typeLabel,
          'badge_class' => $badgeClass,
        ];
      }
    }
  } catch (\Throwable $e) {
    $operationalNotifications = [];
  }
}
if ($unreadNotifCount === 0 && !empty($operationalNotifications)) {
  $unreadNotifCount = count($operationalNotifications);
}

$isStandalone = !empty($standalone_function);

// Determinar pestaña activa si no fue provista explícitamente
if (empty($current_page) || $current_page === 'tickets') {
  $tabParam = mb_strtolower(trim((string)($_GET['scm_tab'] ?? ($_GET['tab'] ?? ''))), 'UTF-8');
  $subtabParam = mb_strtolower(trim((string)($_GET['scm_subtab'] ?? ($_GET['subtab'] ?? ''))), 'UTF-8');
  if ($tabParam === 'ini') $tabParam = 'inicio';
  if ($tabParam === 'actividades_contractuales') {
    $tabParam = 'inicio';
    if ($subtabParam === '') $subtabParam = 'contracts-ending';
  }

  $sectionTabPages = ['mine' => 'mine', 'team' => 'team', 'due' => 'due', 'property_history' => 'property_history', 'contracts_ending' => 'contracts_ending', 'contract_termination' => 'contract_termination', 'contract_non_renewal' => 'contract_non_renewal', 'contract_owners' => 'contract_owners', 'casos_juridicos' => 'casos_juridicos', 'gestor_organizacional' => 'gestor_organizacional'];
  if (isset($sectionTabPages[$tabParam])) {
    $current_page = $sectionTabPages[$tabParam];
  } elseif (in_array($tabParam, ['abiertos', 'scm-panel-abiertos'], true)) {
    $current_page = 'abiertos';
  } elseif (in_array($tabParam, ['mis_tickets', 'mis-tickets', 'scm-panel-mis-tickets'], true)) {
    $current_page = 'mis_tickets';
  } elseif (in_array($tabParam, ['postergados', 'scm-panel-postergados'], true)) {
    $current_page = 'postergados';
  } elseif (in_array($tabParam, ['cerrados', 'scm-panel-cerrados'], true)) {
    $current_page = 'cerrados';
  } elseif (in_array($tabParam, ['tickets', 'ticket', 'casos'], true)) {
    $current_page = 'abiertos';
  } elseif (in_array($tabParam, ['vencimientos', 'due', 'due_calendar'], true) || ($tabParam === 'inicio' && $subtabParam === 'due')) {
    $current_page = 'due';
  } elseif ($tabParam === 'inicio' && $subtabParam === 'team') {
    $current_page = 'team';
  } elseif (in_array($tabParam, ['historial', 'historial_inmueble', 'property-history', 'scm-panel-historial-inmueble'], true) || ($tabParam === 'inicio' && in_array($subtabParam, ['property_history', 'property-history'], true))) {
    $current_page = 'property_history';
  } elseif (in_array($tabParam, ['terminacion_contrato', 'terminacion'], true) || ($tabParam === 'inicio' && in_array($subtabParam, ['contract_terminations', 'contract-termination'], true))) {
    $current_page = 'contract_termination';
  } elseif (in_array($tabParam, ['no_prorroga_contrato', 'no_prorroga'], true) || ($tabParam === 'inicio' && in_array($subtabParam, ['contract_non_renewal', 'contract-non-renewal'], true))) {
    $current_page = 'contract_non_renewal';
  } elseif ($tabParam === 'inicio' && $subtabParam === 'mine') {
    $current_page = 'mine';
  } elseif ($tabParam === 'inicio' && $subtabParam === 'contracts-ending') {
    $current_page = 'contracts_ending';
  } elseif (in_array($tabParam, ['inicio', 'home', 'resumen', 'scm-panel-inicio'], true)) {
    $current_page = 'inicio';
  } elseif (in_array($tabParam, ['notificaciones', 'scm-panel-admin-notificaciones'], true)) {
    $current_page = 'notificaciones';
  } elseif (in_array($tabParam, ['gestiones_cobro', 'scm-panel-gestiones-cobro'], true)) {
    $current_page = 'gestiones_cobro';
  } elseif (in_array($tabParam, ['cotizaciones_mantenimiento', 'cotizaciones', 'scm-panel-cotizaciones-mantenimiento'], true)) {
    $current_page = 'cotizaciones_mantenimiento';
  } elseif (in_array($tabParam, ['ordenes_mantenimiento', 'ordenes', 'scm-panel-ordenes-mantenimiento'], true)) {
    $current_page = 'ordenes_mantenimiento';
  } elseif (in_array($tabParam, ['actas_satisfaccion', 'actas', 'scm-panel-actas-satisfaccion'], true)) {
    $current_page = 'actas_satisfaccion';
  } elseif (in_array($tabParam, ['preventivas_pendientes', 'scm-panel-preventivas-pendientes'], true)) {
    $current_page = 'preventivas_pendientes';
  } elseif (in_array($tabParam, ['servicios_publicos_pendientes', 'scm-panel-servicios-publicos-pendientes'], true)) {
    $current_page = 'servicios_publicos_pendientes';
  } elseif (in_array($tabParam, ['reportes_administrativos_pendientes', 'reportes', 'scm-panel-reportes-administrativos-pendientes'], true)) {
    $current_page = 'reportes_administrativos_pendientes';
  } elseif (in_array($tabParam, ['auditoria_canon_aseguradoras', 'auditoria', 'scm-panel-auditoria-canon-aseguradoras'], true)) {
    $current_page = 'auditoria_canon_aseguradoras';
  } elseif (in_array($tabParam, ['cartas_aumento', 'scm-panel-cartas-aumento'], true)) {
    $current_page = 'cartas_aumento';
  } elseif (in_array($tabParam, ['hojas_cierre', 'hojas-cierre', 'scm-panel-hojas-cierre'], true)) {
    $current_page = 'hojas_cierre';
  } elseif (in_array($tabParam, ['revisiones_ocupacion', 'scm-panel-revisiones-ocupacion'], true)) {
    $current_page = 'revisiones_ocupacion';
  } elseif (in_array($tabParam, ['inventarios_entrega', 'scm-panel-inventarios-entrega'], true)) {
    $current_page = 'inventarios_entrega';
  } elseif (in_array($tabParam, ['actas_entrega', 'scm-panel-actas-entrega'], true)) {
    $current_page = 'actas_entrega';
  } elseif (in_array($tabParam, ['revisiones_desocupacion', 'scm-panel-revisiones-desocupacion'], true)) {
    $current_page = 'revisiones_desocupacion';
  } elseif (in_array($tabParam, ['actas_revision_desocupacion', 'scm-panel-actas-revision-desocupacion'], true)) {
    $current_page = 'actas_revision_desocupacion';
  } elseif (in_array($tabParam, ['actas_recibo', 'scm-panel-actas-recibo'], true)) {
    $current_page = 'actas_recibo';
  } elseif (in_array($tabParam, ['liquidacion', 'liquidador', 'liquidador_servicios_publicos', 'scm-panel-liquidador-servicios-publicos'], true)) {
    $current_page = 'liquidador_servicios_publicos';
  } elseif (in_array($tabParam, ['contratos', 'contratos-arrendamiento', 'contratos_arrendamiento', 'scm-panel-contratos-arrendamiento'], true)) {
    $current_page = 'contratos_arrendamiento';
  } elseif (in_array($tabParam, ['administrativas', 'actividades_administrativas', 'scm-panel-actividades-administrativas'], true)) {
    $current_page = 'administrativas';
  } elseif (in_array($tabParam, ['ocupaciones', 'desocupaciones', 'ocupaciones_vs_desocupaciones', 'metricas_por_terminar', 'metricas_aumentos', 'cartera_ocupaciones', 'cartera_desocupaciones', 'cartera_informe_desocupaciones'], true)) {
    $current_page = $tabParam;
  } elseif (in_array($tabParam, ['metricas', 'dashboard', 'metricas_casos', 'scm-panel-metricas', 'scm-panel-metricas-casos'], true)) {
    $current_page = 'dashboard';
  } elseif (in_array($tabParam, ['metricas_cotizaciones', 'cotizaciones_metricas', 'scm-panel-metricas-cotizaciones'], true)) {
    $current_page = 'metricas_cotizaciones';
  } elseif (in_array($tabParam, ['metricas_preventivas', 'scm-panel-metricas-preventivas'], true)) {
    $current_page = 'metricas_preventivas';
  } elseif (in_array($tabParam, ['metricas_costo_entrega_recibo', 'scm-panel-metricas-costo-entrega-recibo'], true)) {
    $current_page = 'metricas_costo_entrega_recibo';
  } elseif (in_array($tabParam, ['metricas_costo_beneficio', 'scm-panel-metricas-costo-beneficio'], true)) {
    $current_page = 'metricas_costo_beneficio';
  } elseif (in_array($tabParam, ['metricas_servicios_publicos', 'scm-panel-metricas-servicios-publicos'], true)) {
    $current_page = 'metricas_servicios_publicos';
  } elseif (in_array($tabParam, ['mis_presupuestos', 'scm-panel-mis-presupuestos'], true)) {
    $current_page = 'mis_presupuestos';
  } elseif (in_array($tabParam, ['presupuestos_funcionarios', 'scm-panel-presupuestos-funcionarios'], true)) {
    $current_page = 'presupuestos_funcionarios';
  } elseif (in_array($tabParam, ['metricas_crecimiento', 'crecimiento', 'scm-panel-metricas-crecimiento'], true)) {
    $current_page = 'metricas_crecimiento';
  } elseif (in_array($tabParam, ['metricas_api_docs', 'api_docs_casos', 'api_docs_mantenimiento', 'api_docs_servicios', 'api_docs_contratos', 'api_docs_presupuesto', 'scm-panel-metricas-api-docs'], true)) {
    $current_page = str_starts_with($tabParam, 'api_docs_') ? $tabParam : 'api_docs_contratos';
  } elseif (in_array($tabParam, ['credito_propietario', 'metricas_creditos', 'creditos', 'scm-panel-credito-propietario'], true)) {
    $current_page = 'credito_propietario';
  } elseif (in_array($tabParam, ['herramienta_pse', 'generar_pse', 'pse', 'scm-panel-herramienta-pse'], true)) {
    $current_page = 'herramienta_pse';
  } elseif (in_array($tabParam, ['herramienta_mora', 'calculadora_mora', 'mora', 'scm-panel-herramienta-mora'], true)) {
    $current_page = 'herramienta_mora';
  } elseif (in_array($tabParam, ['herramienta_mercado', 'calculadora_mercado', 'mercado', 'scm-panel-herramienta-mercado'], true)) {
    $current_page = 'herramienta_mercado';
  } elseif (in_array($tabParam, ['herramienta_aseo', 'calculadora_aseo', 'aseo', 'scm-panel-herramienta-aseo'], true)) {
    $current_page = 'herramienta_aseo';
  } elseif (in_array($tabParam, ['herramienta_duplicar_inventario', 'scm-panel-herramienta-duplicar-inventario'], true)) {
    $current_page = 'herramienta_duplicar_inventario';
  } elseif (in_array($tabParam, ['herramienta_ingreso_neto', 'simulador_ingreso_neto', 'ingreso_neto', 'scm-panel-herramienta-ingreso-neto'], true)) {
    $current_page = 'herramienta_ingreso_neto';
  } elseif (in_array($tabParam, ['herramienta_simulador_credito', 'simulador_credito', 'scm-panel-herramienta-simulador-credito'], true)) {
    $current_page = 'herramienta_simulador_credito';
  } else {
    $current_page = empty($tabParam) ? 'inicio' : 'abiertos';
  }
}

// Configuración y verificación de permisos para pestañas
$allowedTabsList = isset($allowed_tabs) && is_array($allowed_tabs) ? $allowed_tabs : null;

$checkTabPerm = static function (array $perms) use ($allowedTabsList): bool {
  if ($allowedTabsList === null || empty($perms)) {
    return true;
  }
  foreach ($perms as $p) {
    if (in_array($p, $allowedTabsList, true)) {
      return true;
    }
  }
  return false;
};

// Orden solicitado:
// 1. Inicio (Dropdown: Resumen, Mi Calendario, Calendario Equipo, Vencimientos)
// 2. Gestión de Casos & Tickets (Dropdown: Tickets Abiertos, Mis Tickets, Tickets Postergados, Tickets Cerrados)
// 3. Actividades Administrativas (Dropdown: Gestiones de Cobro, Cotizaciones, Actas, Preventivas, Servicios Públicos, Liquidación, Reportes, Auditoría, Cartas Aumento, Créditos › Propietarios)
// 4. Actividades contractuales (Dropdown: Contratos por terminar, Terminación, No prórroga, Funcionario de contratos)
// 5. Notificaciones
// 6. Herramientas (Dropdown: Generar PSE, Calculadora de mora, Calculadora de mercado, Calculadora de aseo)
// 7. Métricas (Dropdown: Casos · Mantenimiento › Cotizaciones · Contratos › Ocupaciones, Desocupaciones, Ocupaciones vs Desocupaciones)
$rawNavItems = [
  'inicio' => [
    'type' => 'dropdown',
    'key' => 'inicio',
    'label' => 'Inicio',
    'icon' => 'home',
    'children' => [
      'inicio' => [
        'key' => 'inicio',
        'label' => 'Inicio (Resumen general)',
        'description' => 'Agenda de hoy y accesos rápidos',
        'panel_id' => 'scm-panel-inicio',
        'url' => $baseUrl . '/index.php?tab=ini',
        'icon' => 'dashboard',
        'perms' => [],
      ],
      'mine' => [
        'key' => 'mine',
        'label' => 'Mi calendario',
        'description' => 'Tus casos y tareas agendadas',
        'panel_id' => 'scm-panel-inicio',
        'subtab' => 'mine',
        'url' => $baseUrl . '/index.php?tab=mine',
        'icon' => 'calendar_today',
        'perms' => ['mi_calendario'],
      ],
      'team' => [
        'key' => 'team',
        'label' => 'Calendario equipo',
        'description' => 'Agenda de casos de todo el equipo',
        'panel_id' => 'scm-panel-inicio',
        'subtab' => 'team',
        'url' => $baseUrl . '/index.php?tab=team',
        'icon' => 'groups',
        'perms' => ['calendario_equipo'],
      ],
      'due' => [
        'key' => 'due',
        'label' => 'Vencimientos',
        'description' => 'Casos y tareas próximos a vencer',
        'panel_id' => 'scm-panel-inicio',
        'subtab' => 'due',
        'url' => $baseUrl . '/index.php?tab=due',
        'icon' => 'calendar_month',
        'perms' => ['vencimientos'],
      ],
    ],
  ],
  'tickets' => [
    'type' => 'dropdown',
    'key' => 'tickets',
    'label' => 'Gestión de Casos',
    'icon' => 'confirmation_number',
    'children' => [
      'abiertos' => [
        'key' => 'abiertos',
        'label' => 'Casos Abiertos',
        'description' => 'Casos en curso de todas las áreas',
        'panel_id' => 'scm-panel-abiertos',
        'url' => $baseUrl . '/index.php?tab=abiertos',
        'icon' => 'inbox',
        'perms' => ['abiertos'],
      ],
      'mis_tickets' => [
        'key' => 'mis_tickets',
        'label' => 'Mis Casos',
        'description' => 'Casos asignados a ti',
        'panel_id' => 'scm-panel-mis-tickets',
        'url' => $baseUrl . '/index.php?tab=mis_tickets',
        'icon' => 'assignment_ind',
        'perms' => ['mis_tickets'],
      ],
      'postergados' => [
        'key' => 'postergados',
        'label' => 'Casos Postergados',
        'description' => 'Casos en espera de retomarse',
        'panel_id' => 'scm-panel-postergados',
        'url' => $baseUrl . '/index.php?tab=postergados',
        'icon' => 'hourglass_empty',
        'perms' => ['postergados'],
      ],
      'cerrados' => [
        'key' => 'cerrados',
        'label' => 'Casos Cerrados',
        'description' => 'Casos resueltos y finalizados',
        'panel_id' => 'scm-panel-cerrados',
        'url' => $baseUrl . '/index.php?tab=cerrados',
        'icon' => 'task_alt',
        'perms' => ['cerrados'],
      ],
    ],
  ],
  'administrativas' => [
    'type' => 'dropdown',
    'key' => 'administrativas',
    'label' => 'Actividades Administrativas',
    'icon' => 'folder_shared',
    'children' => [
      'cotizaciones_mantenimiento' => [
        'key' => 'cotizaciones_mantenimiento',
        'label' => 'Cotizaciones de Mantenimiento',
        'description' => 'Presupuestos de reparaciones y mejoras',
        'group' => 'Mantenimiento',
        'group_icon' => 'build',
        'group_description' => 'Cotizaciones, órdenes, actas y preventivas',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-cotizaciones-mantenimiento',
        'admin_activity_key' => 'cotizaciones_mantenimiento',
        'url' => $baseUrl . '/index.php?tab=cotizaciones_mantenimiento',
        'icon' => 'request_quote',
        'perms' => ['cotizaciones_mantenimiento'],
      ],
      'ordenes_mantenimiento' => [
        'key' => 'ordenes_mantenimiento',
        'label' => 'Órdenes de Mantenimiento',
        'description' => 'Trabajos aprobados en ejecución',
        'group' => 'Mantenimiento',
        'group_icon' => 'build',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-ordenes-mantenimiento',
        'admin_activity_key' => 'ordenes_mantenimiento',
        'url' => $baseUrl . '/index.php?tab=ordenes_mantenimiento',
        'icon' => 'engineering',
        'perms' => ['ordenes_mantenimiento'],
      ],
      'actas_satisfaccion' => [
        'key' => 'actas_satisfaccion',
        'label' => 'Actas de Satisfacción',
        'description' => 'Recibido a satisfacción de los trabajos',
        'group' => 'Mantenimiento',
        'group_icon' => 'build',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-actas-satisfaccion',
        'admin_activity_key' => 'actas_satisfaccion',
        'url' => $baseUrl . '/index.php?tab=actas_satisfaccion',
        'icon' => 'assignment_turned_in',
        'perms' => ['actas_satisfaccion'],
      ],
      'preventivas_pendientes' => [
        'key' => 'preventivas_pendientes',
        'label' => 'Revisión Preventiva',
        'description' => 'Visitas preventivas a los inmuebles',
        'group' => 'Mantenimiento',
        'group_icon' => 'build',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-preventivas-pendientes',
        'admin_activity_key' => 'preventivas_pendientes',
        'url' => $baseUrl . '/index.php?tab=preventivas_pendientes',
        'icon' => 'pending_actions',
        'perms' => ['preventivas_pendientes'],
      ],
      'revisiones_ocupacion' => [
        'key' => 'revisiones_ocupacion',
        'label' => 'Revisiones antes de la Ocupación',
        'description' => 'Revisiones de los casos de entrega',
        'group' => 'Proceso de Entrega',
        'group_icon' => 'key',
        'group_description' => 'Revisiones, inventarios y actas de entrega',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-revisiones-ocupacion',
        'admin_activity_key' => 'revisiones_ocupacion',
        'url' => $baseUrl . '/index.php?tab=revisiones_ocupacion',
        'icon' => 'key',
        'perms' => ['revisiones_ocupacion'],
      ],
      'inventarios_entrega' => [
        'key' => 'inventarios_entrega',
        'label' => 'Inventarios',
        'description' => 'Inventarios de los inmuebles entregados',
        'group' => 'Proceso de Entrega',
        'group_icon' => 'key',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-inventarios-entrega',
        'admin_activity_key' => 'inventarios_entrega',
        'url' => $baseUrl . '/index.php?tab=inventarios_entrega',
        'icon' => 'inventory_2',
        'perms' => ['inventarios_entrega'],
      ],
      'actas_entrega' => [
        'key' => 'actas_entrega',
        'label' => 'Actas de entrega',
        'description' => 'Actas de entrega y su firma',
        'group' => 'Proceso de Entrega',
        'group_icon' => 'key',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-actas-entrega',
        'admin_activity_key' => 'actas_entrega',
        'url' => $baseUrl . '/index.php?tab=actas_entrega',
        'icon' => 'assignment_turned_in',
        'perms' => ['actas_entrega'],
      ],
      'revisiones_desocupacion' => [
        'key' => 'revisiones_desocupacion',
        'label' => 'Revisiones antes de la Desocupación',
        'description' => 'Revisiones de los casos de recibo',
        'group' => 'Proceso de Recibo',
        'group_icon' => 'assignment_return',
        'group_description' => 'Revisiones, actas de revisión y actas de recibo',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-revisiones-desocupacion',
        'admin_activity_key' => 'revisiones_desocupacion',
        'url' => $baseUrl . '/index.php?tab=revisiones_desocupacion',
        'icon' => 'fact_check',
        'perms' => ['revisiones_desocupacion'],
      ],
      'actas_revision_desocupacion' => [
        'key' => 'actas_revision_desocupacion',
        'label' => 'Actas de revisión',
        'description' => 'Lo encontrado en la revisión y su firma',
        'group' => 'Proceso de Recibo',
        'group_icon' => 'assignment_return',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-actas-revision-desocupacion',
        'admin_activity_key' => 'actas_revision_desocupacion',
        'url' => $baseUrl . '/index.php?tab=actas_revision_desocupacion',
        'icon' => 'rule',
        'perms' => ['actas_revision_desocupacion'],
      ],
      'actas_recibo' => [
        'key' => 'actas_recibo',
        'label' => 'Actas de recibo',
        'description' => 'Actas de recibo y su firma',
        'group' => 'Proceso de Recibo',
        'group_icon' => 'assignment_return',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-actas-recibo',
        'admin_activity_key' => 'actas_recibo',
        'url' => $baseUrl . '/index.php?tab=actas_recibo',
        'icon' => 'assignment_turned_in',
        'perms' => ['actas_recibo'],
      ],
      'servicios_publicos_pendientes' => [
        'key' => 'servicios_publicos_pendientes',
        'label' => 'Revisiones de Servicios Públicos',
        'description' => 'Revisión de recibos y consumos',
        'group' => 'Servicios Públicos',
        'group_icon' => 'water_drop',
        'group_description' => 'Revisiones y liquidación de servicios',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-servicios-publicos-pendientes',
        'admin_activity_key' => 'servicios_publicos_pendientes',
        'url' => $baseUrl . '/index.php?tab=servicios_publicos_pendientes',
        'icon' => 'receipt_long',
        'perms' => ['servicios_publicos_pendientes'],
      ],
      'liquidador_servicios_publicos' => [
        'key' => 'liquidador_servicios_publicos',
        'label' => 'Liquidador de Servicios',
        'description' => 'Liquidación de servicios entre las partes',
        'group' => 'Servicios Públicos',
        'group_icon' => 'water_drop',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-liquidador-servicios-publicos',
        'admin_activity_key' => 'liquidador_servicios_publicos',
        'url' => $baseUrl . '/index.php?tab=liquidador_servicios_publicos',
        'icon' => 'calculate',
        'perms' => ['liquidador_servicios_publicos'],
      ],
      'reportes_administrativos_pendientes' => [
        'key' => 'reportes_administrativos_pendientes',
        'label' => 'Reportes Administrativos',
        'description' => 'Reportes administrativos pendientes',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-reportes-administrativos-pendientes',
        'admin_activity_key' => 'reportes_administrativos_pendientes',
        'url' => $baseUrl . '/index.php?tab=reportes_administrativos_pendientes',
        'icon' => 'summarize',
        'perms' => ['reportes_administrativos_pendientes'],
      ],
      'cartas_aumento' => [
        'key' => 'cartas_aumento',
        'label' => 'Cartas de Aumento',
        'description' => 'Cartas de incremento del canon',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-cartas-aumento',
        'admin_activity_key' => 'cartas_aumento',
        'url' => $baseUrl . '/index.php?tab=cartas_aumento',
        'icon' => 'mail',
        'perms' => ['cartas_aumento'],
      ],
      'hojas_cierre' => [
        'key' => 'hojas_cierre',
        'label' => 'Hojas de Cierre',
        'description' => 'Revisión de servicios y respuesta',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-hojas-cierre',
        'admin_activity_key' => 'hojas_cierre',
        'url' => $baseUrl . '/index.php?tab=hojas_cierre',
        'icon' => 'handshake',
        'perms' => ['hojas_cierre'],
      ],
      'property_history' => [
        'key' => 'property_history',
        'label' => 'Historial inmueble',
        'description' => 'Trazabilidad de casos por inmueble',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-historial-inmueble',
        'admin_activity_key' => 'historial_inmueble',
        'url' => $baseUrl . '/index.php?tab=historial_inmueble',
        'icon' => 'history',
        'perms' => ['historial_inmueble'],
      ],
      // Grupo Créditos: hoy solo propietarios; otros actores (arrendatarios, proveedores…) serán opciones hermanas.
      'credito_propietario' => [
        'key' => 'credito_propietario',
        'group' => 'Créditos',
        'group_icon' => 'payments',
        'group_description' => 'Créditos otorgados por actor',
        'label' => 'Propietarios',
        'description' => 'Créditos preaprobados a propietarios',
        'panel_id' => 'scm-panel-credito-propietario',
        'url' => $baseUrl . '/index.php?tab=credito_propietario',
        'icon' => 'real_estate_agent',
        'perms' => ['credito_propietario'],
      ],
    ],
  ],
  // Cartera reuses the administrative activities panel; only the menu grouping changes.
  'cartera' => [
    'type' => 'dropdown',
    'key' => 'cartera',
    'label' => 'Actividades de Cartera',
    'icon' => 'account_balance_wallet',
    'children' => [
      'gestiones_cobro' => [
        'key' => 'gestiones_cobro',
        'label' => 'Gestiones de Cobro',
        'description' => 'Seguimiento a la cartera en mora',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-gestiones-cobro',
        'admin_activity_key' => 'gestiones_cobro',
        'url' => $baseUrl . '/index.php?tab=gestiones_cobro',
        'icon' => 'payments',
        'perms' => ['gestiones_cobro'],
      ],
      'auditoria_canon_aseguradoras' => [
        'key' => 'auditoria_canon_aseguradoras',
        'label' => 'Auditoría Canon y Aseguradoras',
        'description' => 'Cruce del canon con las aseguradoras',
        'panel_id' => 'scm-panel-actividades-administrativas',
        'admin_sub_target' => 'scm-panel-auditoria-canon-aseguradoras',
        'admin_activity_key' => 'auditoria_canon_aseguradoras',
        'url' => $baseUrl . '/index.php?tab=auditoria_canon_aseguradoras',
        'icon' => 'verified_user',
        'perms' => ['auditoria_canon_aseguradoras'],
      ],
      'cartera_ocupaciones' => [
        'key' => 'cartera_ocupaciones',
        'label' => 'Ocupaciones',
        'description' => 'Contratos nuevos por periodo',
        'panel_id' => 'scm-panel-movimientos-contratos',
        'subtab' => 'ocupaciones',
        'url' => $baseUrl . '/index.php?tab=cartera_ocupaciones',
        'icon' => 'login',
        'perms' => ['cartera_ocupaciones'],
      ],
      'cartera_desocupaciones' => [
        'key' => 'cartera_desocupaciones',
        'label' => 'Desocupaciones',
        'description' => 'Contratos terminados por periodo',
        'panel_id' => 'scm-panel-movimientos-contratos',
        'subtab' => 'desocupaciones',
        'url' => $baseUrl . '/index.php?tab=cartera_desocupaciones',
        'icon' => 'logout',
        'perms' => ['cartera_desocupaciones'],
      ],
      'metricas_por_terminar' => [
        'key' => 'metricas_por_terminar',
        'label' => 'Contratos por terminar',
        'description' => 'Casos de recibo por fecha de terminación',
        'panel_id' => 'scm-panel-movimientos-contratos',
        'subtab' => 'por_terminar',
        'url' => $baseUrl . '/index.php?tab=metricas_por_terminar',
        'icon' => 'event_busy',
        'perms' => ['metricas_por_terminar'],
      ],
      'metricas_aumentos' => [
        'key' => 'metricas_aumentos',
        'label' => 'Aumentos',
        'description' => 'Contratos con aumento por mes y año',
        'panel_id' => 'scm-panel-movimientos-contratos',
        'subtab' => 'aumentos',
        'url' => $baseUrl . '/index.php?tab=metricas_aumentos',
        'icon' => 'price_change',
        'perms' => ['metricas_aumentos'],
      ],
      'cartera_informe_desocupaciones' => [
        'key' => 'cartera_informe_desocupaciones',
        'label' => 'Informe de cartera',
        'description' => 'Ocupaciones, desocupaciones e imprevistos del mes',
        'panel_id' => 'scm-panel-informe-desocupaciones',
        'url' => $baseUrl . '/index.php?tab=cartera_informe_desocupaciones',
        'icon' => 'summarize',
        'perms' => ['cartera_informe_desocupaciones'],
      ],
    ],
  ],
  'contractuales' => [
    'type' => 'dropdown',
    'key' => 'contractuales',
    'label' => 'Actividades contractuales',
    'icon' => 'contract',
    'children' => [
      'contratos_arrendamiento' => [
        'key' => 'contratos_arrendamiento',
        'label' => 'Contratos de arrendamiento',
        'description' => 'Consulta y anexos de los contratos',
        'panel_id' => 'scm-panel-contratos-arrendamiento',
        'url' => $baseUrl . '/index.php?tab=contratos_arrendamiento',
        'icon' => 'description',
        'perms' => ['contratos_arrendamiento'],
      ],
      'contracts_ending' => [
        'key' => 'contracts_ending',
        'label' => 'Contratos por terminar',
        'description' => 'Contratos próximos a vencer',
        'panel_id' => 'scm-panel-actividades-contractuales',
        'subtab' => 'contracts-ending',
        'url' => $baseUrl . '/index.php?tab=contracts_ending',
        'icon' => 'event_upcoming',
        'perms' => ['contratos_por_terminar'],
      ],
      'contract_termination' => [
        'key' => 'contract_termination',
        'label' => 'Solicitudes de terminación de contrato',
        'description' => 'Avisos de terminación recibidos',
        'panel_id' => 'scm-panel-actividades-contractuales',
        'subtab' => 'contract-termination',
        'url' => $baseUrl . '/index.php?tab=contract_termination',
        'icon' => 'assignment_late',
        'perms' => ['solicitudes_terminacion'],
      ],
      'contract_non_renewal' => [
        'key' => 'contract_non_renewal',
        'label' => 'Solicitudes de no prórroga de contrato',
        'description' => 'Avisos de no renovación al vencimiento',
        'panel_id' => 'scm-panel-actividades-contractuales',
        'subtab' => 'contract-non-renewal',
        'url' => $baseUrl . '/index.php?tab=contract_non_renewal',
        'icon' => 'event_busy',
        'perms' => ['solicitudes_no_prorroga'],
      ],
      'contract_owners' => [
        'key' => 'contract_owners',
        'label' => 'Funcionario de contratos',
        'description' => 'Responsable asignado a cada contrato',
        'panel_id' => 'scm-panel-funcionario-contratos',
        'url' => $baseUrl . '/index.php?tab=contract_owners',
        'icon' => 'manage_accounts',
        'perms' => ['funcionario_contratos'],
      ],
      'casos_juridicos' => [
        'key' => 'casos_juridicos',
        'label' => 'Casos jurídicos',
        'description' => 'Expedientes y comunicaciones a terceros',
        'panel_id' => 'scm-panel-casos-juridicos',
        'url' => $baseUrl . '/index.php?tab=casos_juridicos',
        'icon' => 'gavel',
        'perms' => ['casos_juridicos'],
      ],
      // Todo funcionario lo ve (Mi gestión); el resto depende de los permisos por acción org_manager_*.
      'gestor_organizacional' => [
        'key' => 'gestor_organizacional',
        'label' => 'Gestor organizacional',
        'description' => 'Áreas, cargos, políticas y mi gestión',
        'panel_id' => 'scm-panel-gestor-organizacional',
        'url' => $baseUrl . '/index.php?tab=gestor_organizacional',
        'icon' => 'account_tree',
        'perms' => ['gestor_organizacional'],
      ],
    ],
  ],
  'notificaciones' => [
    'type' => 'link',
    'key' => 'notificaciones',
    'label' => 'Notificaciones',
    'panel_id' => 'scm-panel-admin-notificaciones',
    'url' => $baseUrl . '/index.php?tab=notificaciones',
    'icon' => 'notifications',
    'perms' => ['notificaciones'],
  ],
  'herramientas' => [
    'type' => 'dropdown',
    'key' => 'herramientas',
    'label' => 'Herramientas',
    'icon' => 'construction',
    'children' => [
      'herramienta_pse' => [
        'key' => 'herramienta_pse',
        'label' => 'Generar PSE',
        'description' => 'Archivos planos de recaudo PSE',
        'panel_id' => 'scm-panel-herramienta-pse',
        'url' => $baseUrl . '/index.php?tab=herramienta_pse',
        'icon' => 'payments',
        'perms' => ['herramienta_pse'],
      ],
      'herramienta_mora' => [
        'key' => 'herramienta_mora',
        'label' => 'Calculadora de mora',
        'description' => 'Intereses por canon vs. cláusula penal',
        'panel_id' => 'scm-panel-herramienta-mora',
        'url' => $baseUrl . '/index.php?tab=herramienta_mora',
        'icon' => 'gavel',
        'perms' => ['herramienta_mora'],
      ],
      'herramienta_mercado' => [
        'key' => 'herramienta_mercado',
        'label' => 'Calculadora de mercado',
        'description' => 'Precio por m² de venta y arriendo',
        'panel_id' => 'scm-panel-herramienta-mercado',
        'url' => $baseUrl . '/index.php?tab=herramienta_mercado',
        'icon' => 'query_stats',
        'perms' => ['herramienta_mercado'],
      ],
      'herramienta_aseo' => [
        'key' => 'herramienta_aseo',
        'label' => 'Calculadora de aseo',
        'description' => 'Cotización del servicio de aseo',
        'panel_id' => 'scm-panel-herramienta-aseo',
        'url' => $baseUrl . '/index.php?tab=herramienta_aseo',
        'icon' => 'cleaning_services',
        'perms' => ['herramienta_aseo'],
      ],
      'herramienta_duplicar_inventario' => [
        'key' => 'herramienta_duplicar_inventario',
        'label' => 'Duplicar inventario',
        'description' => 'Copia un inventario hacia otro contrato',
        'panel_id' => 'scm-panel-herramienta-duplicar-inventario',
        'url' => $baseUrl . '/index.php?tab=herramienta_duplicar_inventario',
        'icon' => 'content_copy',
        'perms' => ['herramienta_duplicar_inventario'],
      ],
      'herramienta_ingreso_neto' => [
        'key' => 'herramienta_ingreso_neto',
        'label' => 'Simulador de ingreso neto',
        'description' => 'Ingreso neto del propietario y crédito preaprobado',
        'panel_id' => 'scm-panel-herramienta-ingreso-neto',
        'url' => $baseUrl . '/index.php?tab=simulador_ingreso_neto',
        'icon' => 'savings',
        'perms' => ['herramienta_ingreso_neto'],
      ],
      'herramienta_simulador_credito' => [
        'key' => 'herramienta_simulador_credito',
        'label' => 'Simulador de crédito',
        'description' => 'Cuota y plan de pagos según valor, plazo y tasa',
        'panel_id' => 'scm-panel-herramienta-simulador-credito',
        'url' => $baseUrl . '/index.php?tab=simulador_credito',
        'icon' => 'calculate',
        'perms' => ['herramienta_simulador_credito'],
      ],
    ],
  ],
  'metricas' => [
    'type' => 'dropdown',
    'key' => 'metricas',
    'label' => 'Métricas',
    'icon' => 'query_stats',
    'children' => [
      'dashboard' => [
        'key' => 'dashboard',
        'group' => 'Casos',
        'label' => 'Casos',
        'description' => 'Indicadores de gestión de casos',
        'panel_id' => 'scm-panel-metricas-casos',
        'url' => $baseUrl . '/index.php?tab=dashboard',
        'icon' => 'confirmation_number',
        'perms' => ['metricas_casos'],
      ],
      'metricas_cotizaciones' => [
        'key' => 'metricas_cotizaciones',
        'group' => 'Mantenimiento',
        'group_icon' => 'build',
        'group_description' => 'Cotizaciones, revisiones y costos',
        'label' => 'Cotizaciones',
        'description' => 'Cotizaciones enviadas y aprobadas',
        'panel_id' => 'scm-panel-metricas-cotizaciones',
        'url' => $baseUrl . '/index.php?tab=metricas_cotizaciones',
        'icon' => 'request_quote',
        'perms' => ['metricas_cotizaciones'],
      ],
      'metricas_preventivas' => [
        'key' => 'metricas_preventivas',
        'group' => 'Mantenimiento',
        'group_icon' => 'build',
        'label' => 'Revisión preventiva',
        'description' => 'Avance de las revisiones preventivas',
        'panel_id' => 'scm-panel-metricas-preventivas',
        'url' => $baseUrl . '/index.php?tab=metricas_preventivas',
        'icon' => 'pending_actions',
        'perms' => ['metricas_preventivas'],
      ],
      'metricas_costo_beneficio' => [
        'key' => 'metricas_costo_beneficio',
        'group' => 'Mantenimiento',
        'group_icon' => 'build',
        'label' => 'Costo-beneficio mantenimiento',
        'description' => 'Correctivas y preventivas frente a ingresos',
        'panel_id' => 'scm-panel-metricas-costo-beneficio',
        'url' => $baseUrl . '/index.php?tab=metricas_costo_beneficio',
        'icon' => 'balance',
        'perms' => ['metricas_costo_beneficio'],
      ],
      'metricas_servicios_publicos' => [
        'key' => 'metricas_servicios_publicos',
        'group' => 'Servicios públicos',
        'group_icon' => 'water_drop',
        'group_description' => 'Revisiones de servicios públicos',
        'label' => 'Revisiones de servicios públicos',
        'description' => 'Avance de las revisiones de servicios',
        'panel_id' => 'scm-panel-metricas-servicios-publicos',
        'url' => $baseUrl . '/index.php?tab=metricas_servicios_publicos',
        'icon' => 'receipt_long',
        'perms' => ['metricas_servicios_publicos'],
      ],
      'ocupaciones' => [
        'key' => 'ocupaciones',
        'group' => 'Contratos',
        'group_icon' => 'contract',
        'group_description' => 'Ocupaciones, desocupaciones y crecimiento',
        'label' => 'Ocupaciones',
        'description' => 'Contratos nuevos por periodo',
        'panel_id' => 'scm-panel-movimientos-contratos',
        'subtab' => 'ocupaciones',
        'url' => $baseUrl . '/index.php?tab=ocupaciones',
        'icon' => 'login',
        'perms' => ['metricas_ocupaciones'],
      ],
      'desocupaciones' => [
        'key' => 'desocupaciones',
        'group' => 'Contratos',
        'group_icon' => 'contract',
        'label' => 'Desocupaciones',
        'description' => 'Contratos terminados por periodo',
        'panel_id' => 'scm-panel-movimientos-contratos',
        'subtab' => 'desocupaciones',
        'url' => $baseUrl . '/index.php?tab=desocupaciones',
        'icon' => 'logout',
        'perms' => ['metricas_desocupaciones'],
      ],
      'ocupaciones_vs_desocupaciones' => [
        'key' => 'ocupaciones_vs_desocupaciones',
        'group' => 'Contratos',
        'group_icon' => 'contract',
        'label' => 'Ocupaciones vs Desocupaciones',
        'description' => 'Comparativo de entradas y salidas',
        'panel_id' => 'scm-panel-movimientos-contratos',
        'subtab' => 'comparativo',
        'url' => $baseUrl . '/index.php?tab=ocupaciones_vs_desocupaciones',
        'icon' => 'compare_arrows',
        'perms' => ['metricas_ocupaciones_vs'],
      ],
      'metricas_crecimiento' => [
        'key' => 'metricas_crecimiento',
        'group' => 'Contratos',
        'group_icon' => 'contract',
        'label' => 'Crecimiento de la empresa',
        'description' => 'Evolución del número de contratos',
        'panel_id' => 'scm-panel-metricas-crecimiento',
        'url' => $baseUrl . '/index.php?tab=metricas_crecimiento',
        'icon' => 'trending_up',
        'perms' => ['metricas_crecimiento'],
      ],
      'metricas_costo_entrega_recibo' => [
        'key' => 'metricas_costo_entrega_recibo',
        'group' => 'Contratos',
        'group_icon' => 'contract',
        'label' => 'Costo entrega y recibo',
        'description' => 'Pagos frente a ingresos por contratos',
        'panel_id' => 'scm-panel-metricas-costo-entrega-recibo',
        'url' => $baseUrl . '/index.php?tab=metricas_costo_entrega_recibo',
        'icon' => 'key',
        'perms' => ['metricas_costo_entrega_recibo'],
      ],
      'mis_presupuestos' => [
        'key' => 'mis_presupuestos',
        'group' => 'Presupuesto y ejecución',
        'group_icon' => 'query_stats',
        'group_description' => 'Metas y cumplimiento',
        'label' => 'Mis presupuestos y ejecuciones',
        'description' => 'Cómo vas frente a tus metas',
        'panel_id' => 'scm-panel-mis-presupuestos',
        'url' => $baseUrl . '/index.php?tab=mis_presupuestos',
        'icon' => 'query_stats',
        'perms' => ['mis_presupuestos'],
      ],
      'presupuestos_funcionarios' => [
        'key' => 'presupuestos_funcionarios',
        'group' => 'Presupuesto y ejecución',
        'group_icon' => 'query_stats',
        'label' => 'Presupuesto y ejecución de funcionario',
        'description' => 'Consulta las metas de cada funcionario',
        'panel_id' => 'scm-panel-presupuestos-funcionarios',
        'url' => $baseUrl . '/index.php?tab=presupuestos_funcionarios',
        'icon' => 'groups',
        'perms' => ['presupuestos_funcionarios'],
      ],
      // Enlace externo (no abre un panel): public/reportes-gerenciales.php firma el enlace con el funcionario de la
      // sesión al hacer clic y abre el tablero en otra pestaña; lo que ve allá depende de su cargo.
      'reportes_gerenciales' => [
        'key' => 'reportes_gerenciales',
        'group' => 'Reportes gerenciales',
        'group_icon' => 'analytics',
        'label' => 'Reportes gerenciales',
        'description' => 'Tablero gerencial (se abre en otra pestaña)',
        'panel_id' => '',
        'url' => $baseUrl . '/reportes-gerenciales.php',
        'icon' => 'analytics',
        'perms' => ['reportes_gerenciales'],
        'external' => true,
      ],
      // Un solo panel (MetricsApiDocsView): cada opción abre su apartado con data-tab-key.
      'api_docs_casos' => [
        'key' => 'api_docs_casos',
        'group' => 'Documentación API externas',
        'group_icon' => 'api',
        'group_description' => 'Consulta las métricas desde otras apps',
        'label' => 'Casos',
        'description' => 'API de indicadores de casos',
        'panel_id' => 'scm-panel-metricas-api-docs',
        'url' => $baseUrl . '/index.php?tab=api_docs_casos',
        'icon' => 'confirmation_number',
        'perms' => ['metricas_api_docs'],
      ],
      'api_docs_mantenimiento' => [
        'key' => 'api_docs_mantenimiento',
        'group' => 'Documentación API externas',
        'group_icon' => 'api',
        'label' => 'Mantenimiento',
        'description' => 'Cotizaciones, revisión preventiva y costo-beneficio',
        'panel_id' => 'scm-panel-metricas-api-docs',
        'url' => $baseUrl . '/index.php?tab=api_docs_mantenimiento',
        'icon' => 'build',
        'perms' => ['metricas_api_docs'],
      ],
      'api_docs_servicios' => [
        'key' => 'api_docs_servicios',
        'group' => 'Documentación API externas',
        'group_icon' => 'api',
        'label' => 'Servicios públicos',
        'description' => 'Revisiones de servicios públicos',
        'panel_id' => 'scm-panel-metricas-api-docs',
        'url' => $baseUrl . '/index.php?tab=api_docs_servicios',
        'icon' => 'water_drop',
        'perms' => ['metricas_api_docs'],
      ],
      'api_docs_contratos' => [
        'key' => 'api_docs_contratos',
        'group' => 'Documentación API externas',
        'group_icon' => 'api',
        'label' => 'Contratos',
        'description' => 'Ocupaciones, desocupaciones y crecimiento',
        'panel_id' => 'scm-panel-metricas-api-docs',
        'url' => $baseUrl . '/index.php?tab=api_docs_contratos',
        'icon' => 'contract',
        'perms' => ['metricas_api_docs'],
      ],
      'api_docs_presupuesto' => [
        'key' => 'api_docs_presupuesto',
        'group' => 'Documentación API externas',
        'group_icon' => 'api',
        'label' => 'Presupuesto y ejecución',
        'description' => 'Metas y cumplimiento por funcionario',
        'panel_id' => 'scm-panel-metricas-api-docs',
        'url' => $baseUrl . '/index.php?tab=api_docs_presupuesto',
        'icon' => 'query_stats',
        'perms' => ['metricas_api_docs'],
      ],
    ],
  ],
];

$filteredNavItems = [];
foreach ($rawNavItems as $k => $item) {
  if ($item['type'] === 'link') {
    if ($checkTabPerm($item['perms'])) {
      $filteredNavItems[$k] = $item;
    }
  } elseif ($item['type'] === 'dropdown') {
    $allowedChildren = [];
    foreach ($item['children'] as $ck => $child) {
      if ($checkTabPerm($child['perms'])) {
        $allowedChildren[$ck] = $child;
      }
    }
    if (!empty($allowedChildren)) {
      $item['children'] = $allowedChildren;
      $filteredNavItems[$k] = $item;
    }
  }
}
?>
<!DOCTYPE html>
<html lang="es" class="h-full bg-[#f8f9ff]">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></title>
  <link rel="icon" href="<?php echo htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8'); ?>" sizes="32x32">

  <!-- Fuentes e Iconos -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200&display=swap" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">

  <?php
  $tailwindCssPath = dirname(__DIR__) . '/public/assets/css/tailwind-admin.css';
  $tailwindCssVer = (defined('SCM_VERSION') ? SCM_VERSION : '2.0.0') . '-' . (file_exists($tailwindCssPath) ? (string) filemtime($tailwindCssPath) : '0');
  // Las utilidades sp- se recompilan con cada pantalla nueva: la versión sigue al archivo para no servir uno viejo en caché.
  $servicesCssPath = dirname(__DIR__) . '/public/assets/css/tailwind-services.css';
  $servicesCssVer = (defined('SCM_VERSION') ? SCM_VERSION : '2.0.0') . '-' . (file_exists($servicesCssPath) ? (string) filemtime($servicesCssPath) : '0');
  ?>
  <link rel="stylesheet" href="<?php echo htmlspecialchars($baseUrl . '/assets/css/tailwind-admin.css?v=' . $tailwindCssVer, ENT_QUOTES, 'UTF-8'); ?>">
  <link rel="stylesheet" href="<?php echo htmlspecialchars($baseUrl . '/assets/css/tailwind-services.css?v=' . $servicesCssVer, ENT_QUOTES, 'UTF-8'); ?>">
  <link rel="stylesheet" href="<?php echo htmlspecialchars($baseUrl . '/assets/css/property-history-report.css?v=' . SCM_VERSION, ENT_QUOTES, 'UTF-8'); ?>">

  <style>
    @font-face {
      font-family: 'Material Symbols Outlined';
      font-style: normal;
      font-weight: 100 700;
      src: url(https://fonts.gstatic.com/s/materialsymbolsoutlined/v374/kJF1BvYX7BgnkSrUwT8OhrdQw4oELdPIeeII9v6oDMzByHX9rA6RzaxHMPdY43zj-jCxv3fzvRNU22ZXGJpEpjC_1v-p_4MrImHCIJIZrDCvHOej.woff2) format('woff2');
      font-display: swap;
    }

    body {
      font-family: 'Poppins', sans-serif;
      background-color: #f8f9ff;
      color: #0b1c30;
    }

    .material-symbols-outlined,
    [class*="material-symbols-"],
    #scm-app .material-symbols-outlined,
    #scm-app [class*="material-symbols-"] {
      font-family: 'Material Symbols Outlined' !important;
      font-weight: normal !important;
      font-style: normal !important;
      font-size: 20px;
      line-height: 1;
      letter-spacing: normal;
      text-transform: none;
      display: inline-block;
      white-space: nowrap;
      word-wrap: normal;
      direction: ltr;
      -webkit-font-feature-settings: 'liga' 1 !important;
      font-feature-settings: 'liga' 1 !important;
      -webkit-font-smoothing: antialiased;
      vertical-align: middle;
    }

    /* Loader moderno inmediato para evitar círculos negros */
    .scm-panel-loader {
      position: fixed !important;
      inset: 0 !important;
      z-index: 999999 !important;
      display: grid !important;
      place-items: center !important;
      min-height: 100vh !important;
      background: rgba(15, 30, 54, 0.5) !important;
      -webkit-backdrop-filter: blur(4px) !important;
      backdrop-filter: blur(4px) !important;
      transition: opacity 0.2s ease !important;
    }
    .scm-panel-loader[hidden] {
      display: none !important;
    }
    .scm-panel-loader-card {
      display: flex !important;
      flex-direction: column !important;
      align-items: center !important;
      width: min(90vw, 360px) !important;
      padding: 28px 24px !important;
      border: 1px solid #e2e8f0 !important;
      border-radius: 1.25rem !important;
      background: #ffffff !important;
      color: #0f172a !important;
      text-align: center !important;
      box-shadow: 0 20px 40px -10px rgba(15, 30, 54, 0.2) !important;
    }
    .scm-panel-loader-icon {
      display: grid !important;
      place-items: center !important;
      width: 52px !important;
      height: 52px !important;
      margin-bottom: 14px !important;
      border-radius: 1rem !important;
      background: #eff4ff !important;
      color: #0f1e36 !important;
    }
    .scm-panel-loader-icon svg {
      width: 32px !important;
      height: 32px !important;
      fill: none !important;
      stroke: currentColor !important;
      stroke-linecap: round !important;
      stroke-width: 2.5 !important;
      animation: scm-spin 0.8s linear infinite !important;
    }
    .scm-panel-loader-icon circle {
      opacity: 0.2 !important;
      fill: none !important;
      stroke: currentColor !important;
    }
    .scm-panel-loader-icon path {
      fill: none !important;
      stroke: currentColor !important;
    }
    @keyframes scm-spin {
      to { transform: rotate(360deg); }
    }

    /* Estilo sutil de scrollbars para mantener diseño limpio */
    ::-webkit-scrollbar {
      width: 6px;
      height: 6px;
    }
    ::-webkit-scrollbar-track {
      background: #f1f5f9;
    }
    ::-webkit-scrollbar-thumb {
      background: #cbd5e1;
      border-radius: 9999px;
    }
    ::-webkit-scrollbar-thumb:hover {
      background: #94a3b8;
    }
  </style>
  <?php
  $modernUiCssPath = dirname(__DIR__) . '/public/assets/css/modern-ui.css';
  $modernUiCssVer = (defined('SCM_VERSION') ? SCM_VERSION : '2.0.0') . '-' . (file_exists($modernUiCssPath) ? (string) filemtime($modernUiCssPath) : '0');
  ?>
  <link rel="stylesheet" href="<?php echo htmlspecialchars($baseUrl . '/assets/css/modern-ui.css?v=' . $modernUiCssVer, ENT_QUOTES, 'UTF-8'); ?>">
</head>

<body class="min-h-full flex flex-col bg-[#f8f9ff] text-on-surface antialiased <?php echo $isStandalone ? 'scm-standalone-mode' : ''; ?>">

  <!-- ========================================== -->
  <!-- HEADER MAESTRO FIJO (APP SHELL)             -->
  <!-- ========================================== -->
  <header class="fixed top-0 left-0 right-0 z-50 bg-white/95 backdrop-blur-md border-b border-slate-200/90 shadow-[0_1px_8px_rgba(15,30,54,0.04)]" data-scm-header>
    <div class="w-full px-4 sm:px-6 lg:px-8">

      <!-- Fila 1: Marca, Búsqueda Global y Perfil (Altura 64px) -->
      <div class="h-16 flex items-center justify-between gap-4 scm-header-top" data-scm-header-top>

        <!-- Logotipo Oficial SuCasa & Branding Corporativo (Alto Contraste Stitch UI) -->
        <div class="flex items-center gap-3 shrink-0">
          <a href="<?php echo htmlspecialchars($baseUrl . '/index.php', ENT_QUOTES, 'UTF-8'); ?>" class="flex items-center gap-2.5 group focus:outline-none focus:ring-2 focus:ring-[#0f1e36] rounded-xl p-1 transition-all" title="SKC SuCasa Inmobiliaria — Control Operativo">
            <div class="w-9 h-9 rounded-xl bg-[#0f1e36] flex items-center justify-center shrink-0 shadow-sm overflow-hidden p-1 group-hover:bg-[#162846] transition-colors">
              <img
                src="<?php echo htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8'); ?>"
                alt="SKC SuCasa Inmobiliaria"
                class="w-7 h-7 object-contain"
                onerror="this.onerror=null; this.style.display='none'; if(this.nextElementSibling) this.nextElementSibling.style.display='block';"
              >
              <svg class="w-5 h-5 hidden" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                <path d="M12 3L2 12H6V20H10V14H14V20H18V12H22L12 3Z" fill="#38bdf8"/>
                <path d="M12 7L7 11.5V18H9V13H15V18H17V11.5L12 7Z" fill="#ffffff"/>
              </svg>
            </div>
            <div class="flex flex-col scm-header-brand-text">
              <span class="text-[17px] font-extrabold tracking-tight text-[#0f172a] leading-none">SuCasa</span>
              <span class="text-[9px] font-bold uppercase tracking-wider text-slate-500 leading-none mt-1">Dashboard Administrativo</span>
            </div>
          </a>
        </div>

        <div class="flex-1" aria-hidden="true"></div>

        <!-- Acciones Rápidas & Perfil de Funcionario -->
        <div class="flex items-center gap-2 sm:gap-3 shrink-0 scm-header-actions" data-scm-header-actions>

          <!-- Botón de Acción Principal: + Nuevo Caso -->
          <button
            type="button"
            id="btn-global-nuevo-ticket"
            title="Nuevo caso"
            onclick="window.dispatchEvent(new CustomEvent('scm:open-nuevo-ticket'))"
            class="flex items-center gap-1.5 px-3 sm:px-4 py-2 rounded-xl bg-[#0f1e36] text-white hover:bg-[#162846] font-semibold text-xs sm:text-sm shadow-sm hover:shadow transition-all active:scale-[0.98]"
          >
            <span class="material-symbols-outlined text-[18px]">add</span>
            <span class="scm-header-label">Nuevo Caso</span>
          </button>

          <!-- Nota en el historial del contrato de arrendamiento -->
          <button
            type="button"
            id="btn-global-nota-contrato"
            onclick="window.dispatchEvent(new CustomEvent('scm:open-contract-note'))"
            title="Añadir nota al contrato de arrendamiento"
            class="scm-header-note-btn flex items-center gap-1.5 px-3 sm:px-4 py-2 rounded-xl font-semibold text-xs sm:text-sm transition-all active:scale-[0.98]"
          >
            <span class="material-symbols-outlined text-[18px]">note_add</span>
            <span class="scm-header-label">Añadir nota al contrato</span>
          </button>

          <!-- Crédito a propietario sin cotización (liquidador de créditos); se oculta sin el permiso owner_credit_manage -->
          <button
            type="button"
            id="btn-global-nuevo-credito"
            data-owner-credit-new
            title="Registrar una solicitud de crédito de un propietario"
            class="scm-header-note-btn flex items-center gap-1.5 px-3 sm:px-4 py-2 rounded-xl font-semibold text-xs sm:text-sm transition-all active:scale-[0.98]"
          >
            <span class="material-symbols-outlined text-[18px]">payments</span>
            <span class="scm-header-label">Solicitud de crédito</span>
          </button>

          <?php
            // «Ver guía»: abre en el Manual Digital SKC la guía de la pestaña actual, con el autologin del funcionario.
            $scmManualUrl = \SCM\Support\ManualLink::url(
              defined('SCM_MANUAL_URL') ? (string) SCM_MANUAL_URL : '',
              'inmobiliario',
              is_string($_GET['tab'] ?? null) ? (string) $_GET['tab'] : '',
              is_string($_GET['subtab'] ?? null) ? (string) $_GET['subtab'] : '',
              \SCM\Core\Auth::employeeId(),
              defined('SCM_MANUAL_TOKEN') ? (string) SCM_MANUAL_TOKEN : '',
              \SCM\Core\Auth::user()
            );
          ?>
          <?php if ($scmManualUrl !== ''): ?>
            <a
              href="<?php echo htmlspecialchars($scmManualUrl, ENT_QUOTES, 'UTF-8'); ?>"
              target="_blank"
              rel="noopener"
              data-scm-manual-link
              title="Ver la guía de uso de esta pantalla"
              class="p-2 sm:px-3 sm:py-2 rounded-xl text-slate-600 hover:text-slate-900 hover:bg-slate-100 border border-transparent hover:border-slate-200 transition-colors flex items-center gap-1 text-xs sm:text-sm font-medium"
            >
              <span class="material-symbols-outlined text-[20px]">menu_book</span>
              <span class="scm-header-label">Ver guía</span>
            </a>
            <script>
              // La pestaña cambia con la dirección: al hacer clic se toma la actual.
              document.addEventListener('click', function (event) {
                var link = event.target.closest('[data-scm-manual-link]');
                if (!link) return;
                var current = new URLSearchParams(window.location.search);
                var url = new URL(link.href);
                if (current.get('tab')) {
                  url.searchParams.set('tab', current.get('tab'));
                  if (current.get('subtab')) { url.searchParams.set('subtab', current.get('subtab')); } else { url.searchParams.delete('subtab'); }
                }
                link.href = url.toString();
              });
            </script>
          <?php endif; ?>

          <!-- Menú Desplegable Configuración Operativa -->
          <div class="relative" id="global-config-menu-container">
            <button
              type="button"
              id="btn-global-configuracion"
              title="Configuración operativa"
              class="p-2 sm:px-3 sm:py-2 rounded-xl text-slate-600 hover:text-slate-900 hover:bg-slate-100 border border-transparent hover:border-slate-200 transition-colors flex items-center gap-1 text-xs sm:text-sm font-medium focus:outline-none"
              aria-haspopup="true"
              aria-expanded="false"
            >
              <span class="material-symbols-outlined text-[20px]">settings</span>
              <span class="scm-header-label">Configuración</span>
              <span class="material-symbols-outlined text-[16px] text-slate-400 scm-header-config-chevron">expand_more</span>
            </button>
            <div
              id="global-config-dropdown-menu"
              class="hidden absolute right-0 mt-2 w-72 bg-white rounded-xl shadow-xl border border-slate-200/90 py-1.5 z-50 drop-shadow-xl"
              role="menu"
            >
              <div class="px-3.5 py-1.5 border-b border-slate-100">
                <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Configuración Operativa</p>
              </div>
              <div class="p-1 flex flex-col gap-0.5">
                <button
                  type="button"
                  data-scm-config-action="permissions"
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">lock</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Permisos del Panel</span>
                    <span class="scm-nav-item-desc">Vistas, acciones y cargos visibles</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="popup-settings"
                  data-scm-config-requires-permissions
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">notifications_active</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Popups y avisos</span>
                    <span class="scm-nav-item-desc">Qué popups ve cada cargo, cuándo y el recordatorio diario</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="due-settings"
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">calendar_month</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Configurar Vencimientos</span>
                    <span class="scm-nav-item-desc">Plazos y alertas de vencimiento de casos</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="ticket-topic-settings"
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">tab</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Temas de Casos</span>
                    <span class="scm-nav-item-desc">Temas que alimentan cada pestaña operativa</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="case-catalog-settings"
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">category</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Temas de ayuda</span>
                    <span class="scm-nav-item-desc">Catálogo para clasificar los casos</span>
                  </span>
                </button>
                <!-- Categorías del calendario: nombre, color, a quién notificar y visibles en el panel; se oculta sin calendar_categories_configure -->
                <button
                  type="button"
                  data-scm-config-action="calendar-category-settings"
                  data-calendar-category-settings
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">event_note</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Categorías del calendario</span>
                    <span class="scm-nav-item-desc">Nombre, color y a quién se avisa al agendar</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="notifications"
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">notifications</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Notificaciones Internas</span>
                    <span class="scm-nav-item-desc">Eventos y funcionarios que reciben avisos</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="guardian-settings"
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">shield_person</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Configuración de Guardian</span>
                    <span class="scm-nav-item-desc">Responsables descargados desde Guardian</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="owner-credit-settings"
                  data-owner-credit-settings
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">payments</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Créditos a propietarios</span>
                    <span class="scm-nav-item-desc">Tasa, plazos y condiciones del crédito</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="legal-case-settings"
                  data-legal-case-settings
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">gavel</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Casos jurídicos</span>
                    <span class="scm-nav-item-desc">Tipos de caso y plantillas de comunicación</span>
                  </span>
                </button>
                <!-- Calculadora de aseo: salario, márgenes, insumos, transporte y tramos; se oculta sin cleaning_configure -->
                <button
                  type="button"
                  data-scm-config-action="cleaning-settings"
                  data-cleaning-settings
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">cleaning_services</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Calculadora de aseo</span>
                    <span class="scm-nav-item-desc">Salario, márgenes, insumos y transporte</span>
                  </span>
                </button>
                <!-- Configuración hoja de cierre: políticas y archivos obligatorios de la lista de chequeo; se oculta sin closing_sheet_policy_configure -->
                <button
                  type="button"
                  data-scm-config-action="closing-policy-settings"
                  data-closing-policy-settings
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">gpp_maybe</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Configuración hoja de cierre</span>
                    <span class="scm-nav-item-desc">Políticas y archivos obligatorios de la lista de chequeo</span>
                  </span>
                </button>
                <!-- Honorarios de cotización: variables del % de administración sugerido; se oculta sin quote_fee_configure -->
                <button
                  type="button"
                  data-scm-config-action="quote-fee-settings"
                  data-quote-fee-settings
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">percent</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Honorarios de cotización</span>
                    <span class="scm-nav-item-desc">Variables del % de administración sugerido</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="actas-guide"
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">description</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Tipos de Actas</span>
                    <span class="scm-nav-item-desc">Guía de los tipos de actas</span>
                  </span>
                </button>
                <button
                  type="button"
                  data-scm-config-action="guide"
                  class="flex items-center gap-2.5 w-full text-left px-3 py-2 rounded-lg text-xs text-slate-700 hover:bg-slate-100 hover:text-slate-900 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[18px] text-slate-500">menu_book</span>
                  <span class="scm-nav-item-text">
                    <span class="scm-nav-item-label">Guías del Sistema</span>
                    <span class="scm-nav-item-desc">Manuales de uso del panel</span>
                  </span>
                </button>
              </div>
            </div>
          </div>

          <!-- Notificaciones con Indicador Activo & Menú Desplegable -->
          <div class="relative" id="global-notifications-menu-container">
            <button
              type="button"
              id="btn-global-notificaciones"
              title="Notificaciones operativas"
              class="relative p-2 rounded-xl text-slate-600 hover:text-slate-900 hover:bg-slate-100 border border-transparent hover:border-slate-200 transition-colors focus:outline-none"
              aria-haspopup="true"
              aria-expanded="false"
            >
              <span class="material-symbols-outlined text-[22px]">notifications</span>
              <?php if ($unreadNotifCount > 0): ?>
                <span class="absolute top-1.5 right-1.5 w-2 h-2 rounded-full bg-amber-500 ring-2 ring-white animate-pulse"></span>
              <?php endif; ?>
            </button>

            <!-- Menú Flotante de Notificaciones Operativas -->
            <div
              id="global-notifications-dropdown-menu"
              class="hidden absolute right-0 mt-2 w-80 sm:w-96 bg-white rounded-2xl shadow-xl border border-slate-200/90 py-0 z-50 drop-shadow-xl overflow-hidden"
              role="menu"
            >
              <div class="px-4 py-3 bg-slate-50/80 border-b border-slate-100 flex items-center justify-between">
                <div class="flex items-center gap-2">
                  <span class="material-symbols-outlined text-[18px] text-slate-600">notifications_active</span>
                  <p class="text-xs font-bold text-slate-800 tracking-tight">Notificaciones Operativas</p>
                </div>
                <?php if ($unreadNotifCount > 0): ?>
                  <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-100 text-blue-800">
                    <?php echo $unreadNotifCount; ?> casos activos
                  </span>
                <?php endif; ?>
              </div>

              <div class="max-h-[380px] overflow-y-auto divide-y divide-slate-100/80">
                <?php if (!empty($operationalNotifications)): ?>
                  <?php foreach ($operationalNotifications as $notif): ?>
                    <button
                      type="button"
                      data-scm-notif-ticket="<?php echo htmlspecialchars((string)$notif['pk'], ENT_QUOTES, 'UTF-8'); ?>"
                      data-scm-notif-logical="<?php echo htmlspecialchars((string)$notif['id'], ENT_QUOTES, 'UTF-8'); ?>"
                      data-scm-notif-is-mine="<?php echo $notif['is_mine'] ? '1' : '0'; ?>"
                      data-scm-notif-subtab="<?php echo htmlspecialchars((string)$notif['subtab'], ENT_QUOTES, 'UTF-8'); ?>"
                      class="w-full text-left p-3 hover:bg-slate-50 transition-colors flex items-start gap-3 group focus:outline-none focus:bg-slate-50"
                      role="menuitem"
                    >
                      <div class="w-8 h-8 rounded-xl bg-slate-100 border border-slate-200 flex items-center justify-center shrink-0 mt-0.5 group-hover:border-blue-300 group-hover:bg-blue-50 transition-colors">
                        <span class="material-symbols-outlined text-[18px] text-slate-500 group-hover:text-blue-600"><?php echo htmlspecialchars($notif['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                      </div>
                      <div class="flex-1 min-w-0">
                        <div class="flex items-center justify-between gap-1.5 mb-1">
                          <div class="flex items-center gap-1.5 min-w-0">
                            <span class="text-[11px] font-bold text-slate-900 shrink-0">
                              Caso #<?php echo htmlspecialchars($notif['id'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <span class="text-[10px] font-medium text-slate-400 truncate">
                              • <?php echo htmlspecialchars($notif['area_label'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                          </div>
                          <span class="shrink-0 text-[10px] font-semibold px-1.5 py-0.5 rounded border <?php echo $notif['badge_class']; ?>">
                            <?php echo htmlspecialchars($notif['type_label'], ENT_QUOTES, 'UTF-8'); ?>
                          </span>
                        </div>
                        <p class="text-xs text-slate-600 line-clamp-2 leading-relaxed mb-1.5 font-medium">
                          <?php echo htmlspecialchars($notif['asunto'], ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                        <div class="flex items-center justify-between text-[10px] text-slate-400">
                          <span class="truncate max-w-[150px]">
                            <?php echo htmlspecialchars($notif['empleado'] !== '' ? $notif['empleado'] : 'Sin asignar', ENT_QUOTES, 'UTF-8'); ?>
                          </span>
                          <span class="font-medium shrink-0"><?php echo htmlspecialchars($notif['time_ago'], ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                      </div>
                    </button>
                  <?php endforeach; ?>
                <?php else: ?>
                  <div class="p-6 text-center">
                    <span class="material-symbols-outlined text-[36px] text-slate-300 mb-2">done_all</span>
                    <p class="text-xs font-semibold text-slate-700">Sin notificaciones operativas</p>
                    <p class="text-[11px] text-slate-400 mt-0.5">Todos los casos están al día o gestionados.</p>
                  </div>
                <?php endif; ?>
              </div>

              <div class="p-2 bg-slate-50/80 border-t border-slate-100 flex items-center justify-between">
                <a
                  href="<?php echo htmlspecialchars($baseUrl . '/index.php?tab=abiertos', ENT_QUOTES, 'UTF-8'); ?>"
                  data-panel-target="scm-panel-abiertos"
                  data-tab-key="abiertos"
                  class="nav-tab-pill w-full text-center py-1.5 px-3 rounded-xl text-xs font-bold text-[#0f1e36] hover:bg-white hover:shadow-xs border border-transparent hover:border-slate-200 transition-all"
                >
                  Ver todos los casos abiertos →
                </a>
              </div>
            </div>
          </div>

          <div class="h-6 w-px bg-slate-200 scm-header-divider"></div>

          <!-- Perfil de Usuario & Menú Desplegable -->
          <div class="relative" id="user-profile-menu-container">
            <button
              type="button"
              id="user-profile-button"
              title="<?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?>"
              class="flex items-center gap-2 p-1 pl-1.5 rounded-xl hover:bg-slate-100 transition-colors focus:outline-none"
              aria-haspopup="true"
              aria-expanded="false"
            >
              <div class="w-8 h-8 rounded-full bg-slate-100 ring-1 ring-slate-200 flex items-center justify-center p-1 shrink-0 shadow-2xs overflow-hidden">
                <img
                  src="<?php echo htmlspecialchars($userAvatar, ENT_QUOTES, 'UTF-8'); ?>"
                  alt="<?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?>"
                  class="w-6 h-6 object-contain"
                  onerror="this.onerror=null; this.src='https://sucasainmobiliaria.com.co/wp-content/uploads/2026/06/cropped-ISOLOGO-WEB.png';"
                >
              </div>
              <div class="flex flex-col text-left scm-header-user-text">
                <span class="text-xs font-semibold text-slate-900 leading-tight"><?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?></span>
                <span class="text-[10px] font-medium text-slate-500 leading-tight"><?php echo htmlspecialchars($userRole, ENT_QUOTES, 'UTF-8'); ?></span>
              </div>
              <span class="material-symbols-outlined text-[18px] text-slate-400 scm-header-user-chevron">expand_more</span>
            </button>

            <!-- Menú Flotante de Usuario (Cerrar sesión) -->
            <div
              id="user-dropdown-menu"
              class="hidden absolute right-0 mt-2 w-56 bg-white rounded-xl shadow-lg border border-slate-200 py-1.5 z-50"
              role="menu"
            >
              <div class="px-4 py-2 border-b border-slate-100 scm-header-user-fallback">
                <p class="text-xs font-semibold text-slate-900"><?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?></p>
                <p class="text-[10px] text-slate-500"><?php echo htmlspecialchars($userRole, ENT_QUOTES, 'UTF-8'); ?></p>
              </div>
              <a
                href="<?php echo htmlspecialchars($baseUrl . '/index.php?tab=mis_tickets', ENT_QUOTES, 'UTF-8'); ?>"
                data-panel-target="scm-panel-mis-tickets"
                data-tab-key="mis_tickets"
                class="nav-tab-pill flex items-center gap-2 px-4 py-2 text-xs text-slate-700 hover:bg-slate-50 transition-colors"
                role="menuitem"
              >
                <span class="material-symbols-outlined text-[16px] text-slate-500">assignment_ind</span>
                Mis Casos Asignados
              </a>
              <?php
              // Consultas personales, cada una según su pestaña. Mis políticas, Mis funciones y Mis actividades abren un popup
              // propio sobre la vista actual (data-scm-my-view, ver includes/footer.php); el enlace sirve si el panel no está
              // en la página. Mis presupuestos sigue abriendo su panel.
              $userMenuLinks = [
                ['perms' => ['gestor_organizacional'], 'icon' => 'policy', 'label' => 'Mis políticas', 'url' => $baseUrl . '/index.php?tab=gestor_organizacional&mi_vista=politicas', 'attrs' => ['data-scm-my-view' => 'politicas']],
                ['perms' => ['gestor_organizacional'], 'icon' => 'checklist', 'label' => 'Mis funciones', 'url' => $baseUrl . '/index.php?tab=gestor_organizacional&mi_vista=funciones', 'attrs' => ['data-scm-my-view' => 'funciones']],
                ['perms' => ['vencimientos'], 'icon' => 'calendar_month', 'label' => 'Mis actividades', 'url' => $baseUrl . '/index.php?tab=due&mi_vista=actividades', 'attrs' => ['data-scm-my-view' => 'actividades']],
                ['perms' => ['mis_presupuestos'], 'icon' => 'query_stats', 'label' => 'Mis presupuestos', 'url' => $baseUrl . '/index.php?tab=mis_presupuestos', 'attrs' => ['data-panel-target' => 'scm-panel-mis-presupuestos', 'data-tab-key' => 'mis_presupuestos']],
              ];
              foreach ($userMenuLinks as $link):
                if (!$checkTabPerm($link['perms'])) continue;
                $attrs = '';
                foreach ($link['attrs'] as $name => $value) {
                  $attrs .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
                }
              ?>
              <a
                href="<?php echo htmlspecialchars($link['url'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo $attrs; ?>
                class="<?php echo isset($link['attrs']['data-panel-target']) ? 'nav-tab-pill ' : ''; ?>flex items-center gap-2 px-4 py-2 text-xs text-slate-700 hover:bg-slate-50 transition-colors"
                role="menuitem"
              >
                <span class="material-symbols-outlined text-[16px] text-slate-500"><?php echo htmlspecialchars($link['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                <?php echo htmlspecialchars($link['label'], ENT_QUOTES, 'UTF-8'); ?>
              </a>
              <?php endforeach; ?>
              <form method="post" action="<?php echo htmlspecialchars($baseUrl . '/logout.php', ENT_QUOTES, 'UTF-8'); ?>" class="m-0 p-0 border-t border-slate-100">
                <?php
                if (class_exists('\SCM\Core\App') && method_exists('\SCM\Core\App', 'csrf')) {
                  echo \SCM\Core\App::csrf()->field('logout');
                }
                ?>
                <button
                  type="submit"
                  class="w-full text-left flex items-center gap-2 px-4 py-2 text-xs text-rose-700 hover:bg-rose-50 transition-colors font-medium"
                  role="menuitem"
                >
                  <span class="material-symbols-outlined text-[16px] text-rose-500">logout</span>
                  Cerrar sesión
                </button>
              </form>
            </div>
          </div>

        </div>
      </div>

      <!-- Fila 2: Subnavegación Horizontal por Píldoras (Altura 48px) -->
      <?php
      $navLinkAttrs = static function (string $key, array $item): string {
        // Enlace externo (Reportes gerenciales): otra pestaña y sin panel, así el puente de píldoras no lo intercepta.
        if (!empty($item['external'])) {
          return 'href="' . htmlspecialchars((string) $item['url'], ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer"';
        }
        $attrs = 'href="' . htmlspecialchars((string) $item['url'], ENT_QUOTES, 'UTF-8') . '"'
          . ' data-tab-key="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '"'
          . ' data-panel-target="' . htmlspecialchars((string) $item['panel_id'], ENT_QUOTES, 'UTF-8') . '"';
        foreach (['subtab' => 'data-subtab-target', 'admin_sub_target' => 'data-admin-sub-target', 'admin_activity_key' => 'data-admin-activity-key'] as $field => $attribute) {
          if (!empty($item[$field])) {
            $attrs .= ' ' . $attribute . '="' . htmlspecialchars((string) $item[$field], ENT_QUOTES, 'UTF-8') . '"';
          }
        }
        return $attrs;
      };
      ?>
      <div class="h-12 flex items-center overflow-x-visible no-scrollbar border-t border-slate-100" data-scm-nav-row>
        <button type="button" class="scm-nav-toggle" data-scm-nav-toggle aria-expanded="false" aria-controls="scm-nav-mobile">
          <span class="material-symbols-outlined" aria-hidden="true">menu</span>
          <span>Menú</span>
          <span class="material-symbols-outlined scm-nav-toggle-chevron" aria-hidden="true">expand_more</span>
        </button>
        <nav class="flex items-center gap-1.5 py-1" aria-label="Pestañas principales del sistema" data-scm-main-nav data-scm-current-tab="<?php echo htmlspecialchars((string) $current_page, ENT_QUOTES, 'UTF-8'); ?>">
          <?php foreach ($filteredNavItems as $tabKey => $tab): ?>
            <?php if ($tab['type'] === 'dropdown'): ?>
              <?php
              $isChildActive = in_array($current_page, array_keys($tab['children']), true);
              $parentClass = $isChildActive
                ? 'bg-[#0f1e36] text-white font-semibold shadow-xs'
                : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100 font-medium';
              ?>
              <div class="relative scm-nav-dropdown" data-scm-nav-dropdown>
                <button
                  type="button"
                  class="nav-tab-pill nav-tab-dropdown-btn flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs transition-all whitespace-nowrap <?php echo $parentClass; ?>"
                  aria-haspopup="true"
                  aria-expanded="<?php echo $isChildActive ? 'true' : 'false'; ?>"
                >
                  <span class="material-symbols-outlined text-[16px] <?php echo $isChildActive ? 'text-white' : 'text-slate-500'; ?>"><?php echo htmlspecialchars($tab['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                  <span><?php echo htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                  <span class="material-symbols-outlined text-[15px] <?php echo $isChildActive ? 'text-white' : 'text-slate-400'; ?> transition-transform scm-dropdown-chevron">expand_more</span>
                </button>
                <div class="scm-dropdown-menu absolute left-0 top-full pt-1.5 hidden z-50 min-w-[280px] drop-shadow-xl" data-scm-dropdown-menu>
                  <div class="bg-white rounded-xl shadow-lg border border-slate-200/90 py-1.5 px-1.5 flex flex-col gap-0.5">
                    <?php
                    // Las opciones con `group` se agrupan en una opción con submenú lateral (hover/foco);
                    // si el grupo se llama igual que la opción, se muestra como enlace directo.
                    $dropdownSections = [];
                    foreach ($tab['children'] as $sectionKey => $sectionChild) {
                      $sectionGroup = (string) ($sectionChild['group'] ?? '');
                      $isSubmenu = $sectionGroup !== '' && $sectionGroup !== (string) $sectionChild['label'];
                      $lastSection = $dropdownSections === [] ? null : array_key_last($dropdownSections);
                      if ($isSubmenu && $lastSection !== null && $dropdownSections[$lastSection]['group'] === $sectionGroup) {
                        $dropdownSections[$lastSection]['children'][$sectionKey] = $sectionChild;
                        continue;
                      }
                      $dropdownSections[] = [
                        'group' => $isSubmenu ? $sectionGroup : '',
                        'icon' => (string) ($sectionChild['group_icon'] ?? 'folder'),
                        'description' => (string) ($sectionChild['group_description'] ?? ''),
                        'children' => [$sectionKey => $sectionChild],
                      ];
                    }
                    ?>
                    <?php foreach ($dropdownSections as $dropdownSection): ?>
                      <?php if ($dropdownSection['group'] !== ''): $isSectionActive = in_array($current_page, array_keys($dropdownSection['children']), true); ?>
                        <div class="scm-dropdown-sub" data-scm-dropdown-sub>
                          <button type="button" class="scm-dropdown-sub-trigger<?php echo $isSectionActive ? ' is-active' : ''; ?>" aria-haspopup="true">
                            <span class="material-symbols-outlined" aria-hidden="true"><?php echo htmlspecialchars($dropdownSection['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <span class="scm-nav-item-text">
                              <span class="scm-nav-item-label"><?php echo htmlspecialchars($dropdownSection['group'], ENT_QUOTES, 'UTF-8'); ?></span>
                              <?php if ($dropdownSection['description'] !== ''): ?><span class="scm-nav-item-desc"><?php echo htmlspecialchars($dropdownSection['description'], ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                            </span>
                            <span class="material-symbols-outlined scm-dropdown-sub-chevron" aria-hidden="true">chevron_right</span>
                          </button>
                          <div class="scm-dropdown-submenu" role="menu" aria-label="<?php echo htmlspecialchars($dropdownSection['group'], ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="bg-white rounded-xl shadow-lg border border-slate-200/90 py-1.5 px-1.5 flex flex-col gap-0.5">
                      <?php endif; ?>
                    <?php foreach ($dropdownSection['children'] as $childKey => $child): ?>
                      <?php
                      $isSubActive = ($current_page === $childKey);
                      $subClass = $isSubActive
                        ? 'bg-[#0f1e36] text-white font-semibold'
                        : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900 font-medium';
                      ?>
                      <?php if (!empty($child['external'])): ?>
                      <a
                        <?php echo $navLinkAttrs($childKey, $child); ?>
                        class="nav-tab-dropdown-item scm-nav-external flex items-center gap-2.5 px-3 py-2 rounded-lg text-xs transition-all whitespace-nowrap text-slate-700 font-medium"
                      >
                        <span class="material-symbols-outlined text-[18px] text-slate-500"><?php echo htmlspecialchars($child['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <span class="scm-nav-item-text">
                          <span class="scm-nav-item-label"><?php echo htmlspecialchars($child['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                          <?php if (!empty($child['description'])): ?><span class="scm-nav-item-desc"><?php echo htmlspecialchars($child['description'], ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                        </span>
                        <span class="material-symbols-outlined text-[15px] text-slate-400 ml-auto" aria-hidden="true">open_in_new</span>
                      </a>
                      <?php continue; endif; ?>
                      <a
                        href="<?php echo htmlspecialchars($child['url'], ENT_QUOTES, 'UTF-8'); ?>"
                        data-tab-key="<?php echo htmlspecialchars($childKey, ENT_QUOTES, 'UTF-8'); ?>"
                        data-panel-target="<?php echo htmlspecialchars($child['panel_id'], ENT_QUOTES, 'UTF-8'); ?>"
                        <?php if (!empty($child['subtab'])): ?>data-subtab-target="<?php echo htmlspecialchars($child['subtab'], ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>
                        <?php if (!empty($child['admin_sub_target'])): ?>data-admin-sub-target="<?php echo htmlspecialchars($child['admin_sub_target'], ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>
                        <?php if (!empty($child['admin_activity_key'])): ?>data-admin-activity-key="<?php echo htmlspecialchars($child['admin_activity_key'], ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>
                        class="nav-tab-pill nav-tab-dropdown-item flex items-center gap-2.5 px-3 py-2 rounded-lg text-xs transition-all whitespace-nowrap <?php echo $subClass; ?>"
                        <?php if ($isSubActive): ?>aria-current="page"<?php endif; ?>
                      >
                        <span class="material-symbols-outlined text-[18px] <?php echo $isSubActive ? 'text-white' : 'text-slate-500'; ?>"><?php echo htmlspecialchars($child['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <span class="scm-nav-item-text">
                          <span class="scm-nav-item-label"><?php echo htmlspecialchars($child['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                          <?php if (!empty($child['description'])): ?><span class="scm-nav-item-desc"><?php echo htmlspecialchars($child['description'], ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                        </span>
                      </a>
                    <?php endforeach; ?>
                      <?php if ($dropdownSection['group'] !== ''): ?>
                            </div>
                          </div>
                        </div>
                      <?php endif; ?>
                    <?php endforeach; ?>
                  </div>
                </div>
              </div>
            <?php else: ?>
              <?php
              $isActive = ($current_page === $tabKey);
              $activeClass = $isActive
                ? 'bg-[#0f1e36] text-white font-semibold shadow-xs'
                : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100 font-medium';
              ?>
              <a
                href="<?php echo htmlspecialchars($tab['url'], ENT_QUOTES, 'UTF-8'); ?>"
                data-tab-key="<?php echo htmlspecialchars($tabKey, ENT_QUOTES, 'UTF-8'); ?>"
                data-panel-target="<?php echo htmlspecialchars($tab['panel_id'], ENT_QUOTES, 'UTF-8'); ?>"
                <?php if (isset($tab['subtab'])): ?>data-subtab-target="<?php echo htmlspecialchars($tab['subtab'], ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>
                class="nav-tab-pill flex items-center gap-1.5 px-3.5 py-1.5 rounded-full text-xs transition-all whitespace-nowrap <?php echo $activeClass; ?>"
                <?php if ($isActive): ?>aria-current="page"<?php endif; ?>
              >
                <span class="material-symbols-outlined text-[16px] <?php echo $isActive ? 'text-white' : 'text-slate-500'; ?>"><?php echo htmlspecialchars($tab['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                <span><?php echo htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8'); ?></span>
              </a>
            <?php endif; ?>
          <?php endforeach; ?>
        </nav>
      </div>

    </div>

    <!-- Menú para pantallas angostas: mismas opciones y atributos que las píldoras -->
    <nav class="scm-nav-mobile" id="scm-nav-mobile" data-scm-nav-mobile aria-label="Menú principal" hidden>
      <?php foreach ($filteredNavItems as $tabKey => $tab): ?>
        <?php if ($tab['type'] === 'link'): $isActive = $current_page === $tabKey; ?>
          <a <?php echo $navLinkAttrs($tabKey, $tab); ?> class="nav-tab-pill nav-tab-dropdown-item scm-nav-mobile-link<?php echo $isActive ? ' is-active' : ''; ?>"<?php if ($isActive): ?> aria-current="page"<?php endif; ?>>
            <span class="material-symbols-outlined" aria-hidden="true"><?php echo htmlspecialchars($tab['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
            <span><?php echo htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8'); ?></span>
          </a>
        <?php else: $groupActive = isset($tab['children'][$current_page]); ?>
          <details class="scm-nav-mobile-group"<?php echo $groupActive ? ' open' : ''; ?>>
            <summary>
              <span class="material-symbols-outlined" aria-hidden="true"><?php echo htmlspecialchars($tab['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
              <span><?php echo htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8'); ?></span>
              <span class="material-symbols-outlined scm-nav-mobile-chevron" aria-hidden="true">expand_more</span>
            </summary>
            <div class="scm-nav-mobile-items">
              <?php $lastMobileGroup = ''; ?>
              <?php foreach ($tab['children'] as $childKey => $child): ?>
                <?php
                $mobileGroup = (string) ($child['group'] ?? '');
                if ($mobileGroup !== '' && $mobileGroup !== (string) $child['label'] && $mobileGroup !== $lastMobileGroup):
                  $lastMobileGroup = $mobileGroup;
                ?>
                  <span class="scm-nav-mobile-subhead"><?php echo htmlspecialchars($mobileGroup, ENT_QUOTES, 'UTF-8'); ?></span>
                <?php endif; ?>
                <?php $isSubActive = $current_page === $childKey; ?>
                <a <?php echo $navLinkAttrs($childKey, $child); ?> class="<?php echo empty($child['external']) ? 'nav-tab-pill ' : ''; ?>nav-tab-dropdown-item scm-nav-mobile-link<?php echo $isSubActive ? ' is-active' : ''; ?><?php echo ($mobileGroup !== '' && $mobileGroup !== (string) $child['label']) ? ' is-nested' : ''; ?>"<?php if ($isSubActive): ?> aria-current="page"<?php endif; ?>>
                  <span class="material-symbols-outlined" aria-hidden="true"><?php echo htmlspecialchars($child['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                  <span><?php echo htmlspecialchars($child['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          </details>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
    <script>
      (function () {
        var toggle = document.querySelector('[data-scm-nav-toggle]');
        var panel = document.querySelector('[data-scm-nav-mobile]');
        if (!toggle || !panel) return;
        function setOpen(open) {
          panel.hidden = !open;
          toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
          toggle.classList.toggle('is-open', open);
        }
        toggle.addEventListener('click', function () { setOpen(panel.hidden); });
        panel.addEventListener('click', function (event) {
          var link = event.target.closest('a');
          if (!link) return;
          panel.querySelectorAll('.scm-nav-mobile-link').forEach(function (item) {
            item.classList.toggle('is-active', item === link);
          });
          setOpen(false);
        });
        document.addEventListener('click', function (event) {
          if (!panel.hidden && !panel.contains(event.target) && !toggle.contains(event.target)) setOpen(false);
        });
        document.addEventListener('keydown', function (event) {
          if (event.key === 'Escape' && !panel.hidden) { setOpen(false); toggle.focus(); }
        });

        // El ancho del header depende de los permisos, del funcionario y de la fuente: se mide el
        // contenido real y se aplica el primer nivel de compactación en el que cabe.
        var header = toggle.closest('[data-scm-header]');
        var topRow = header.querySelector('[data-scm-header-top]');
        var navRow = header.querySelector('[data-scm-nav-row]');
        var nav = header.querySelector('[data-scm-main-nav]');
        function firstFittingLevel(prefix, maxLevel, fits) {
          for (var level = 0; level <= maxLevel; level++) {
            for (var step = 1; step <= maxLevel; step++) {
              header.classList.toggle(prefix + step, step <= level);
            }
            if (fits()) return level;
          }
          return maxLevel + 1;
        }
        function fitHeader() {
          firstFittingLevel('scm-top-fit-', 5, function () { return topRow.scrollWidth <= topRow.clientWidth; });
          header.classList.remove('scm-nav-collapsed');
          var navLevel = firstFittingLevel('scm-nav-fit-', 3, function () { return nav.offsetWidth <= navRow.clientWidth; });
          var collapsed = navLevel > 3;
          header.classList.toggle('scm-nav-collapsed', collapsed);
          if (!collapsed && !panel.hidden) setOpen(false);
        }
        var fitFrame = 0;
        function scheduleFit() {
          if (fitFrame) return;
          fitFrame = window.requestAnimationFrame(function () { fitFrame = 0; fitHeader(); });
        }
        fitHeader();
        // Los permisos pueden ocultar botones en tiempo de ejecución y cambiar el ancho de las filas.
        if (window.ResizeObserver) {
          var fitObserver = new ResizeObserver(scheduleFit);
          [header, nav, header.querySelector('[data-scm-header-actions]')].forEach(function (element) { fitObserver.observe(element); });
        } else {
          window.addEventListener('resize', scheduleFit);
        }
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(scheduleFit);
        window.addEventListener('load', scheduleFit);
      })();
    </script>
  </header>

  <!-- ========================================== -->
  <!-- CONTENEDOR PRINCIPAL DEL LAYOUT             -->
  <!-- ========================================== -->
  <main class="flex-1 w-full px-4 sm:px-6 lg:px-8 pt-32 pb-12 transition-all">

    <?php if ($isStandalone): ?>
      <div class="mb-4 p-3.5 rounded-xl bg-blue-50 border border-blue-200 text-blue-900 text-xs flex items-center justify-between" role="status">
        <div class="flex items-center gap-2">
          <span class="material-symbols-outlined text-blue-600 text-[18px]">verified_user</span>
          <span><strong>Función protegida activa:</strong> Vista ejecutada con credenciales verificadas.</span>
        </div>
        <a href="<?php echo htmlspecialchars($baseUrl . '/index.php', ENT_QUOTES, 'UTF-8'); ?>" class="font-semibold text-blue-700 hover:underline">Ir al panel completo →</a>
      </div>
    <?php endif; ?>
