<?php

declare(strict_types=1);

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
  if (str_starts_with($class, 'SCM\\')) {
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) require_once $file;
  }
});

use SCM\Modules\AdministrativeReports\AdministrativeReportsService as Service;
use SCM\Modules\AdministrativeReports\AdministrativeReportsView as View;
use SCM\Modules\AdministrativeReports\BillingAccountDocument;

$app = (string) file_get_contents($root . '/src/App/SuCasaControlServiciosInmobiliarios.php');
$router = (string) file_get_contents($root . '/src/Http/Api/AuthenticatedActionRouter.php');
$handlers = (string) file_get_contents($root . '/src/App/Concerns/HandlesAdministrativeReports.php');
$dashboard = (string) file_get_contents($root . '/src/App/Concerns/RendersDashboard.php');
$runtime = (string) file_get_contents($root . '/public/assets/js/admin-dashboard-runtime.js');
$script = (string) file_get_contents($root . '/public/assets/js/admin-administrative-reports.js');
$tailwind = (string) file_get_contents($root . '/tailwind.services.config.js');
$service = (string) file_get_contents($root . '/src/Modules/AdministrativeReports/AdministrativeReportsService.php');

$view = new View();
$item = Service::present([
  '_ID' => '15', 'fecha' => '1735689600', 'categoria' => 'Mantenimiento correctivo', 'valor_mantenimiento' => '0', 'valor_revision' => '30933',
  'valor_otro' => '', 'transporte' => '8000', 'valor' => '38933', 'id_ticket' => '9665', 'contrato' => '791', 'inmueble' => '10635',
  'arrendatario' => 'Ana <b>Pérez</b>', 'descripcion' => "Evidencia <a href='https://sucasainmobiliaria.com.co/x?id=1' target='_blank'>Ver reporte</a>",
  'id_empleado' => '42', 'exportado' => 'No', 'fue_pagado' => 'No',
]);
$own = ['items' => [$item], 'summary' => Service::summarize([$item]), 'counts' => ['no_exportados' => 1, 'en_cobro' => 0, 'pagados' => 0]];
$ownHtml = $view->ownResults($own, 'no_exportados', true, [], true);
$readOnlyHtml = $view->ownResults($own, 'no_exportados', false, [], true);
$account = [
  'id' => 7, 'numero' => 'CC-000007', 'id_empleado' => '42', 'funcionario' => 'Ana Funcionaria', 'documento' => '123', 'fecha_creacion' => '2026-10-20 10:00:00',
  'fecha' => '2026-10-20', 'fecha_inicio' => '2026-10-01', 'fecha_fin' => '2026-10-15', 'servicio' => 30933, 'transporte' => 8000, 'total' => 38933,
  'cantidad' => 1, 'pagada' => false, 'report_ids' => [15], 'reportes' => [$item],
];
$excel = BillingAccountDocument::excel($account, ['nombre' => 'Ana Funcionaria', 'documento' => '123', 'correo' => 'ana@example.com']);
$panel = $view->panel(['mis_reportes', 'cuentas'], '<div id="sra_panel"></div>', [], '42', ['manage' => false]);

$checks = [
  'type says transport or manual without changing the stored category' => $item['tipo'] === 'Mantenimiento correctivo'
    && Service::present(['categoria' => 'Recibo', 'valor' => '8000', 'transporte' => '8000', 'valor_revision' => '0'])['tipo'] === 'Recibo transporte'
    && Service::present(['categoria' => 'Revision correctiva', 'valor' => '8000', 'transporte' => '8000', 'valor_revision' => '22967'])['servicio'] === 0
    && Service::typeLabel(['categoria' => 'Transporte', 'valor' => '8000', 'transporte' => '8000']) === 'Transporte'
    && Service::typeLabel(['categoria' => 'Revision correctiva', 'valor' => '30967', 'transporte' => '8000', 'descripcion' => 'Contrato #1: cobro manual de servicio y transporte sin cotización']) === 'Revision correctiva manual'
    && Service::typeLabel(['categoria' => 'Recibo', 'valor' => '64767', 'transporte' => '8000', 'descripcion' => 'Contrato #1: Se recibe el inmueble con la aseguradora El Libertador (acta manual). Cobro de servicio y transporte.']) === 'Recibo manual'
    && Service::typeLabel(['categoria' => 'Recibo', 'valor' => '64767', 'transporte' => '8000', 'descripcion' => 'Acta de recibo']) === 'Recibo'
    && Service::typeLabel(['categoria' => 'Recibo', 'valor' => '0', 'transporte' => '0']) === 'Recibo',
  'service value falls back to the first column with money' => $item['servicio'] === 30933 && $item['total'] === 38933,
  'service column follows the category' => Service::serviceColumn('Mantenimiento') === 'valor_mantenimiento' && Service::serviceColumn('Otro cobro') === 'valor_otro' && Service::serviceColumn('Revision preventiva') === 'valor_revision',
  'money parsing ignores separators' => Service::money('$1.200.000') === 1200000 && Service::money('') === 0 && Service::money('30933.00') === 30933 && Service::money('1,200,000') === 1200000,
  'report ids parse JSON and legacy text' => Service::parseIds('["12","13",12]') === [12, 13] && Service::parseIds('12, 15 y 18') === [12, 15, 18],
  'summary counts services and transports' => Service::summarize([$item])['servicio_count'] === 1 && Service::summarize([$item])['transporte'] === 8000,
  'own list escapes HTML and keeps evidence links in the panel viewer' => str_contains($ownHtml, 'Ana &lt;b&gt;Pérez&lt;/b&gt;') && str_contains($ownHtml, 'data-ar-open-url="https://sucasainmobiliaria.com.co/x?id=1"') && !str_contains($ownHtml, 'target='),
  'own list offers cuenta de cobro and value editing only when allowed' => str_contains($ownHtml, 'data-ar-create-account') && str_contains($ownHtml, 'data-ar-save-values') && !str_contains($readOnlyHtml, 'data-ar-save-values'),
  'cases open inside the panel' => str_contains($ownHtml, 'data-ar-ticket="9665"'),
  'panel shows only permitted tabs' => str_contains($panel, 'data-ar-tab="mis_reportes"') && str_contains($panel, 'data-ar-tab="cuentas"') && !str_contains($panel, 'data-ar-tab="pendientes"') && !str_contains($panel, 'data-ar-tab="consolidado"'),
  'panel without tabs explains the missing permission' => str_contains($view->panel([], '', [], '42', []), 'Permisos'),
  'excel neutralizes formulas and includes totals' => str_contains($excel, 'TOTALES') && str_contains($excel, '$38.933') && str_contains($excel, 'ana@example.com'),
  'cuenta PDF uses the corporate name and legal entity' => str_contains(BillingAccountDocument::html($account, ['nombre' => 'Ana Funcionaria', 'documento' => '123']), 'SKC SuCasa Inmobiliaria')
    && str_contains(BillingAccountDocument::html($account, []), Service::COMPANY_NIT),
  'cuenta PDF avoids cutting rows and signature when printing' => str_contains(BillingAccountDocument::html($account, []), 'page-break-inside:avoid'),
  'permission catalog lists the new actions' => str_contains($app, "'admin_report_own'") && str_contains($app, "'admin_report_pending_view'") && str_contains($app, "'admin_report_payments'") && str_contains($app, "'admin_report_accounts'") && str_contains($app, "'admin_report_manage'"),
  'payments, accounts and management are sensitive defaults' => (bool) preg_match("/SENSITIVE_DEFAULT_ACTIONS = \[[^\]]*'admin_report_manage', 'admin_report_edit_values', 'admin_report_view_all', 'admin_report_payments', 'admin_report_accounts'/", $app),
  'trait is registered' => str_contains($app, 'use \\SCM\\App\\Concerns\\HandlesAdministrativeReports;'),
  'every endpoint is routed to an existing handler' => (static function () use ($router, $handlers, $script): bool {
    preg_match_all("/'(scm_admin_reports_[a-z_]+)' => '([a-z_]+)'/", $router, $routes, PREG_SET_ORDER);
    preg_match_all('/"(scm_admin_reports_[a-z_]+)"/', $script, $used);
    $routed = array_column($routes, 2, 1);
    foreach ($routed as $handler) if (!str_contains($handlers, 'public function ' . $handler . '()')) return false;
    foreach (array_unique($used[1]) as $action) if (!isset($routed[$action])) return false;
    return count($routed) === 13;
  })(),
  'every handler checks CSRF and its permission' => substr_count($handlers, '$this->adminReportsRequire(') === 10 && str_contains($handlers, "private function adminReportsAccount(): array\n  {\n    \$this->verifyCsrf();"),
  'other employees reports require their own permission' => str_contains($handlers, "if (!\$this->canUseDashboardAction(\$action)) \$this->jsonFail('Solo puedes trabajar con tus propios reportes.');") && substr_count($handlers, "adminReportsEmployee('admin_report_view_all')") === 1 && substr_count($handlers, "adminReportsEmployee('admin_report_manage')") === 3,
  'creating, editing and viewing others are separate' => (static function () use ($view, $own): bool {
    $staff = [['id' => '42', 'label' => 'Ana'], ['id' => '43', 'label' => 'Luis']];
    $create = $view->panel(['mis_reportes'], '', $staff, '42', ['manage' => true, 'view_all' => false]);
    $see = $view->panel(['mis_reportes'], '', $staff, '42', ['manage' => false, 'view_all' => true]);
    $filters = static fn(string $html): string => substr($html, (int) strpos($html, 'data-ar-filters="own"'));
    $other = $view->ownResults($own, 'no_exportados', true, [], false, false);
    return str_contains($create, 'data-ar-open-report="proceso"') && !str_contains($filters($create), 'name="employee"')
      && !str_contains($see, 'data-ar-open-report') && str_contains($filters($see), 'name="employee"')
      && !str_contains($other, 'data-ar-create-account') && !str_contains($other, 'data-ar-check') && str_contains($other, 'data-ar-save-values');
  })(),
  'editing without seeing others is limited to own reports' => (static function () use ($root): bool {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $columns = ['_ID', 'id_empleado', 'categoria', 'valor', 'transporte', 'valor_revision', 'exportado', 'fue_pagado'];
    $pdo->exec('CREATE TABLE wp_jet_cct_reportes_administrativos (_ID INTEGER PRIMARY KEY, id_empleado, categoria, valor, transporte, valor_revision, exportado, fue_pagado)');
    $pdo->exec("INSERT INTO wp_jet_cct_reportes_administrativos VALUES (1, '42', 'Revision correctiva', '100', '0', '100', 'No', 'No'), (2, '43', 'Revision correctiva', '100', '0', '100', 'No', 'No')");
    $db = new \SCM\Core\Database($pdo, 'wp_');
    $service = new Service($db);
    $schema = (new ReflectionProperty($service, 'schema'))->getValue($service);
    (new ReflectionProperty($schema, 'tableExistsCache'))->setValue($schema, ['wp_jet_cct_reportes_administrativos' => true]);
    (new ReflectionProperty($schema, 'tableColumnsCache'))->setValue($schema, ['wp_jet_cct_reportes_administrativos' => $columns]);
    $service->updateValues(1, 200, 50, '42');
    $service->updateValues(2, 300, 0);
    foreach (['42', ''] as $employee) {
      try { $service->updateValues(2, 999, 0, $employee); return false; } catch (DomainException) {}
    }
    return (int) $db->getVar('SELECT valor FROM wp_jet_cct_reportes_administrativos WHERE _ID = 1') === 250 && (int) $db->getVar('SELECT valor FROM wp_jet_cct_reportes_administrativos WHERE _ID = 2') === 300;
  })(),
  'manual charge state: service charged, transport missing or received with the insurer' => Service::manualChargeState([], false) === ''
    && Service::manualChargeState([['valor' => '8000', 'transporte' => '8000']], false) === '' && Service::manualChargeState([['valor' => '64767', 'transporte' => '8000']], false) === 'cobrado'
    && Service::manualChargeState([['valor' => '', 'valor_revision' => '56767']], false) === 'transporte' && Service::manualChargeState([['valor' => '56767', 'transporte' => '0'], ['valor' => '8000', 'transporte' => '8000']], false) === 'cobrado' && Service::manualChargeState([['valor' => '56767', 'transporte' => '0']], true) === 'aseguradora'
    && Service::manualChargeState([['valor' => '1'], ['valor' => '1']], true) === 'transporte' && Service::manualChargeState([['valor' => '3', 'transporte' => '1'], ['valor' => '3', 'transporte' => '1']], true) === 'cobrado',
  'consolidated shows reports without an account, read only' => (static function () use ($view): bool {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $table = 'wp_jet_cct_reportes_administrativos';
    $columns = ['_ID', 'id_empleado', 'creador', 'categoria', 'valor', 'transporte', 'exportado', 'fue_pagado'];
    $pdo->exec("CREATE TABLE {$table} (_ID INTEGER PRIMARY KEY, id_empleado, creador, categoria, valor, transporte, exportado, fue_pagado)");
    $pdo->exec("INSERT INTO {$table} VALUES (1, '42', 'Ana', 'Recibo', '8000', '8000', 'No', 'No'), (2, '43', 'Luis', 'Entrega', '64767', '8000', NULL, NULL), (3, '42', 'Ana', 'Recibo', '100', '0', 'Si', 'No'), (4, '42', 'Ana', 'Recibo', '100', '0', 'Si', 'Si'), (5, '42', 'Ana', 'Recibo', '100', '0', 'No', 'Si')");
    $db = new \SCM\Core\Database($pdo, 'wp_');
    $service = new Service($db);
    $schema = (new ReflectionProperty($service, 'schema'))->getValue($service);
    (new ReflectionProperty($schema, 'tableExistsCache'))->setValue($schema, [$table => true, 'wp_jet_cct_funcionarios' => false]);
    (new ReflectionProperty($schema, 'tableColumnsCache'))->setValue($schema, [$table => $columns]);
    $data = $service->consolidated('sin_cuenta', [], 1);
    $html = $view->consolidatedResults($data, 'sin_cuenta', 0);
    $luis = $service->consolidated('sin_cuenta', ['funcionario' => '43'], 1);
    $unpaid = $service->consolidated('no_pagados', [], 1);
    return $data['counts'] === ['sin_cuenta' => 2, 'no_pagados' => 1, 'pagados' => 1] && array_column($data['items'], 'id') === [2, 1] && $data['summary']['total'] === 72767
      && array_column($luis['items'], 'id') === [2] && array_column($unpaid['items'], 'id') === [3]
      && !str_contains($html, 'data-ar-state=') && !str_contains($view->consolidatedResults($service->consolidated('no_pagados', [], 1), 'no_pagados', 0), 'sin_cuenta') && str_contains($html, 'Sin cuenta</span>') && !str_contains($html, 'data-ar-pay-report') && !str_contains($html, 'data-ar-check')
      && str_contains($view->consolidatedResults($unpaid, 'no_pagados', 0), 'data-ar-pay-report="3"')
      && $service->markReportsPaid([1, 2, 3]) === 1;
  })(),
  'cuenta totals come from the database, not the browser' => str_contains($service, "AND COALESCE(`exportado`, '') <> 'Si' AND COALESCE(`fue_pagado`, '') <> 'Si' FOR UPDATE") && !str_contains($handlers, "\$_POST['total_general']"),
  'reports are tied to the real employee id' => str_contains($handlers, 'Auth::employeeId()') && str_contains($service, "'cct_author_id' => \$actorEmployee"),
  'dashboard renders the panel and loads the script' => str_contains($dashboard, '$this->renderAdministrativeReportsPanel(') && str_contains($dashboard, 'assets/js/admin-administrative-reports.js'),
  'runtime loads the active tab when the panel opens' => str_contains($runtime, 'scm:load-admin-reports') && str_contains($script, 'scm:load-admin-reports'),
  'tailwind scans the new view and script' => str_contains($tailwind, 'AdministrativeReportsView.php') && str_contains($tailwind, 'admin-administrative-reports.js'),
  'destructive-like actions ask for confirmation' => substr_count($script, 'confirmAction(') >= 5,
];

$failed = [];
foreach ($checks as $label => $ok) {
  if (!$ok) $failed[] = $label;
}

if ($failed) {
  fwrite(STDERR, "Administrative reports checks failed:\n- " . implode("\n- ", $failed) . "\n");
  exit(1);
}

echo 'Administrative reports checks passed: ' . count($checks) . PHP_EOL;
