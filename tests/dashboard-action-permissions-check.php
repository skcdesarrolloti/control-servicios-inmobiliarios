<?php
declare(strict_types=1);
// Catálogo de acciones por cargo: herencia de acciones nuevas hasta guardar permisos, cobertura del
// catálogo y retiro de acciones AJAX del runtime. Sin base de datos ni escrituras.
require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');
require_once dirname(__DIR__) . '/src/Core/Helpers.php';

$class = \SCM\App\SuCasaControlServiciosInmobiliarios::class;
$app = (new ReflectionClass($class))->newInstanceWithoutConstructor();
$settings = (new ReflectionClass(\SCM\Core\Settings::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(\SCM\Core\App::class, 'settings'))->setValue(null, $settings);
$setSettings = static fn(array $data) => (new ReflectionProperty(\SCM\Core\Settings::class, 'data'))->setValue($settings, $data);
$invoke = static fn(string $method, ...$args) => (new ReflectionMethod($app, $method))->invoke($app, ...$args);
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
  if (!$ok) throw new RuntimeException('FAIL: ' . $label);
  $checks++;
  echo "PASS: {$label}\n";
};

$keys = $invoke('dashboardActionPermissionKeys');
$new = ['quote_financing', 'quote_order_edit', 'act_resend', 'act_cancel', 'case_contacts_edit', 'case_magnitude_calculate', 'case_export_excel',
  'admin_case_create', 'admin_report_review', 'public_services_review_save', 'public_services_liquidation_generate', 'rent_increase_letter_create',
  'collection_import', 'collection_action', 'canon_audit_import', 'canon_audit_edit',
  'notifications_send', 'notifications_import', 'notifications_queue_delete', 'notifications_community_edit'];
$check(!array_diff($new, $keys), 'catalog lists the new quote, act, administrative, collection and notification actions');
$check(!array_diff($class::LEGACY_DASHBOARD_ACTION_KEYS, $keys), 'catalog keeps every previous action');

// Toda acción que el código exige debe poder configurarse en el modal.
$used = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/src'));
foreach ($it as $file) {
  if (!$file->isFile() || $file->getExtension() !== 'php') continue;
  preg_match_all("/(?:canUseDashboardAction|requireDashboardAction)\\('([a-z_]+)'/", (string) file_get_contents($file->getPathname()), $m);
  foreach ($m[1] as $key) $used[$key] = true;
}
$check(!array_diff(array_keys($used), $keys), 'every action checked in the code is configurable: ' . implode(', ', array_diff(array_keys($used), $keys)));

// Permisos guardados antes del catálogo ampliado: las acciones nuevas conservan el comportamiento anterior.
$setSettings([
  'dashboard_action_permissions' => [
    '5' => ['quote_edit', 'case_completion_act', 'quote_order_create'],
    '6' => ['case_followup'],
    '11' => ['case_followup'],
  ],
]);
$config = $invoke('dashboardActionPermissionsConfig');
$check(!array_diff(['quote_financing', 'quote_order_edit', 'act_resend', 'act_cancel'], $config['5']), 'split actions inherit from the action they came from');
$check(!array_intersect(['quote_financing', 'quote_order_edit', 'act_resend', 'act_cancel'], $config['6']), 'split actions are not granted without the original action');
$check(in_array('notifications_send', $config['6'], true) && in_array('case_contacts_edit', $config['6'], true) && in_array('collection_import', $config['6'], true), 'actions that only required the tab stay allowed');
$check(!in_array('case_export_excel', $config['5'], true) && in_array('case_export_excel', $config['11'], true), 'Excel export stays limited to permission administrators');

// Tras guardar con el catálogo nuevo, lo guardado es la configuración real.
$setSettings([
  'dashboard_action_permissions' => ['5' => ['quote_edit']],
  'dashboard_action_permissions_known_keys' => $keys,
]);
$config = $invoke('dashboardActionPermissionsConfig');
$check(!in_array('quote_financing', $config['5'], true) && !in_array('notifications_send', $config['5'], true), 'saved permissions stop inheriting new actions');

// Herramientas › Actualizar fechas fin no tiene permiso propio: sigue a la acción de actualizar la fecha fin.
$setSettings(['dashboard_action_permissions' => ['5' => ['contract_end_date_update'], '6' => ['quote_edit']], 'dashboard_action_permissions_known_keys' => $keys,
  'dashboard_tab_permissions' => ['5' => ['mis_tickets'], '6' => ['mis_tickets', 'herramienta_fechas_fin']], 'dashboard_tab_permissions_known_keys' => array_keys($invoke('dashboardPermissionTabs'))]);
$check(in_array('herramienta_fechas_fin', $invoke('dashboardTabsForCargo', '5'), true), 'whoever can update end dates sees the tool');
$check(!in_array('herramienta_fechas_fin', $invoke('dashboardTabsForCargo', '6'), true) && !in_array('herramienta_fechas_fin', $invoke('dashboardTabsForCargo', '99'), true), 'without that action the tool is not shown');
$setSettings(['dashboard_action_permissions' => ['5' => ['quote_edit']], 'dashboard_action_permissions_known_keys' => $keys]);

// Reportes administrativos: editar valores y ver los de otros se separaron de crear; nadie gana ni pierde accesos.
$split = ['admin_report_edit_values', 'admin_report_view_all'];
$beforeSplit = array_values(array_diff($keys, $split));
$setSettings([
  'dashboard_action_permissions' => ['5' => ['admin_report_manage'], '6' => ['case_followup'], '11' => ['case_followup']],
  'dashboard_action_permissions_known_keys' => $beforeSplit,
]);
$config = $invoke('dashboardActionPermissionsConfig');
$check(!array_diff($split, $config['5']), 'report permissions inherit from the combined one');
$check(!array_intersect($split, $config['6']) && !array_intersect($split, $config['11']), 'nobody gains the split report permissions, not even permission administrators');
$check(!array_intersect($split, $invoke('dashboardActionsForCargo', '13')), 'an unconfigured administrator does not gain them either');
$setSettings(['dashboard_action_permissions' => ['5' => ['admin_report_manage']], 'dashboard_action_permissions_known_keys' => $keys]);
$check(!array_intersect($split, $invoke('dashboardActionPermissionsConfig')['5']), 'after saving, creating reports alone does not edit values or show others');

// El runtime no entrega al navegador acciones AJAX que el cargo no puede usar.
$_SESSION['scm_user_cargo'] = '5';
$runtime = $invoke('filterRuntimeActionsByPermission', ['admin_notifications_send' => 'a', 'collection_portfolio_import' => 'b', 'mant' => 'c', 'export_cases_excel' => 'd']);
$check(!isset($runtime['admin_notifications_send']) && !isset($runtime['collection_portfolio_import']) && !isset($runtime['export_cases_excel']) && isset($runtime['mant']), 'runtime drops disallowed AJAX actions and keeps the rest');
$setSettings([
  'dashboard_action_permissions' => ['5' => ['quote_edit', 'notifications_send']],
  'dashboard_action_permissions_known_keys' => $keys,
]);
$runtime = $invoke('filterRuntimeActionsByPermission', ['admin_notifications_send' => 'a']);
$check(isset($runtime['admin_notifications_send']), 'runtime keeps allowed AJAX actions');

// Pestañas: una por opción del menú; los permisos guardados antes se traducen a lo que el cargo veía.
$tabKeys = array_keys($invoke('dashboardPermissionTabs'));
$check(!array_intersect(['calendario_actividades', 'metricas'], $tabKeys) && !array_diff(['mi_calendario', 'calendario_equipo', 'vencimientos', 'historial_inmueble', 'contratos_por_terminar', 'solicitudes_terminacion', 'solicitudes_no_prorroga', 'funcionario_contratos', 'metricas_casos', 'metricas_ocupaciones', 'metricas_desocupaciones', 'metricas_ocupaciones_vs'], $tabKeys) && !in_array('metricas_contratos', $tabKeys, true), 'each menu option has its own tab permission');
$setSettings(['dashboard_tab_permissions' => ['5' => ['abiertos', 'metricas', 'contratos_arrendamiento', 'cotizaciones_mantenimiento'], '6' => ['mis_tickets']]]);
$_SESSION['scm_user_cargo'] = '5';
$tabs = $invoke('currentDashboardAllowedTabs');
$check(!array_diff(['mi_calendario', 'calendario_equipo', 'vencimientos', 'historial_inmueble', 'solicitudes_terminacion', 'funcionario_contratos', 'metricas_casos', 'metricas_crecimiento', 'ordenes_mantenimiento'], $tabs), 'legacy permissions keep every option the cargo used to see');
$check(!array_diff(['calendario_actividades', 'actividades_contractuales', 'metricas'], $tabs), 'grouped panels stay enabled through their options');
$check(!array_intersect(['metricas_costo_entrega_recibo', 'metricas_costo_beneficio'], $tabs), 'legacy metrics permission does not reveal what each employee bills');
$check(!in_array('presupuestos_funcionarios', $tabs, true), 'legacy metrics permission does not reveal other employees budgets');
$_SESSION['scm_user_cargo'] = '6';
$tabs = $invoke('currentDashboardAllowedTabs');
$check(in_array('mi_calendario', $tabs, true) && !in_array('metricas_casos', $tabs, true) && !in_array('funcionario_contratos', $tabs, true), 'legacy cargo without metrics or contracts does not gain them');
$setSettings([
  'dashboard_tab_permissions' => ['5' => ['abiertos', 'vencimientos', 'metricas_cotizaciones']],
  'dashboard_tab_permissions_known_keys' => $tabKeys,
]);
$_SESSION['scm_user_cargo'] = '5';
$tabs = $invoke('currentDashboardAllowedTabs');
$check(in_array('vencimientos', $tabs, true) && !in_array('mi_calendario', $tabs, true) && !in_array('solicitudes_terminacion', $tabs, true) && !in_array('metricas_casos', $tabs, true), 'saved permissions keep each option separate: Casos abiertos no longer grants Inicio or contract requests');
$check(in_array('calendario_actividades', $tabs, true) && in_array('metricas', $tabs, true) && !in_array('actividades_contractuales', $tabs, true), 'grouped panels follow only the options that were checked');
$setSettings([
  'dashboard_tab_permissions' => ['5' => ['abiertos', 'cotizaciones_mantenimiento']],
  'dashboard_tab_permissions_known_keys' => $tabKeys,
]);
$check(!in_array('ordenes_mantenimiento', $invoke('currentDashboardAllowedTabs'), true), 'unchecking Órdenes is respected after saving');
$knownBeforeCostBenefit = array_values(array_diff($tabKeys, ['metricas_costo_beneficio']));
$setSettings(['dashboard_tab_permissions' => ['5' => ['metricas_cotizaciones'], '13' => ['abiertos']], 'dashboard_tab_permissions_known_keys' => $knownBeforeCostBenefit]);
$_SESSION['scm_user_cargo'] = '13';
$check(in_array('metricas_costo_beneficio', $invoke('currentDashboardAllowedTabs'), true), 'permission admins see cost-benefit until permissions are saved with it');
$_SESSION['scm_user_cargo'] = '5';
$check(!in_array('metricas_costo_beneficio', $invoke('currentDashboardAllowedTabs'), true), 'quote metrics access alone does not reveal cost-benefit');
$setSettings(['dashboard_tab_permissions' => ['5' => ['metricas_cotizaciones'], '13' => ['abiertos']], 'dashboard_tab_permissions_known_keys' => $tabKeys]);
$_SESSION['scm_user_cargo'] = '13';
$check(!in_array('metricas_costo_beneficio', $invoke('currentDashboardAllowedTabs'), true), 'unchecking cost-benefit is respected after saving');
$_SESSION['scm_user_cargo'] = '5';
$setSettings(['dashboard_tab_permissions' => ['5' => ['metricas_contratos']], 'dashboard_tab_permissions_known_keys' => $tabKeys]);
$tabs = $invoke('currentDashboardAllowedTabs');
$check(!array_diff(['metricas_ocupaciones', 'metricas_desocupaciones', 'metricas_ocupaciones_vs', 'metricas_contratos'], $tabs), 'the former single occupancy option becomes its three views');
$setSettings(['dashboard_tab_permissions' => ['5' => ['metricas_desocupaciones']], 'dashboard_tab_permissions_known_keys' => $tabKeys]);
$tabs = $invoke('currentDashboardAllowedTabs');
$check(in_array('metricas_contratos', $tabs, true) && !in_array('metricas_ocupaciones', $tabs, true), 'each occupancy view is its own permission and still opens the shared panel');

echo "{$checks} dashboard action permission checks passed.\n";
