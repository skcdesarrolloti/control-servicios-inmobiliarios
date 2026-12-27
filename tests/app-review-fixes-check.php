<?php

declare(strict_types=1);

// Arreglos de la revisión general: contenido de los casos sin código, valores en pesos bien leídos y datos del formulario.
require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/src/Core/Helpers.php';

$check = static function (bool $condition, string $message): void {
  if (!$condition) {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
  }
  echo "OK: {$message}\n";
};
$call = static function (string $class, string $method, mixed ...$args): mixed {
  $reflection = new ReflectionClass($class);
  $target = $reflection->getMethod($method);
  $target->setAccessible(true);
  return $target->invoke($reflection->newInstanceWithoutConstructor(), ...$args);
};

foreach ([
  '<img src=x onerror=alert(1)>', '<img src=x onerror="alert(1)"', "<img/src='x'/onerror=alert(1)>",
  '<a href="java&#115;cript:alert(1)">x</a>', '<p title="a>b" onclick=alert(1)>x</p>', '<div style="background:url(javascript:1)">x</div>',
] as $attack) {
  $plain = preg_replace('/"[^"]*"/', '""', wp_kses_post($attack)) ?? '';
  $check(preg_match('/<[^>]*\son\w+\s*=/i', $plain) !== 1 && stripos(wp_kses_post($attack), 'javascript:') === false, 'se limpia ' . $attack);
}
$check(wp_kses_post('<p>Hola <b>Ana</b></p>') === '<p>Hola <b>Ana</b></p>', 'el texto con formato se conserva');
$check(str_contains(wp_kses_post('<a href="https://x.co/a?b=1" target="_blank">ver</a>'), 'href="https://x.co/a?b=1"'), 'los enlaces se conservan');
$check(str_contains(wp_kses_post('menor 3 < 5 texto'), '5 texto'), 'un «<» suelto no corta el texto');

$canon = SCM\Modules\CanonInsuranceAudit\CanonInsuranceAuditService::class;
$check($call($canon, 'databaseMoney', '1500000.00') === 1500000.0, 'canon DECIMAL no se multiplica por mil');
$check($call($canon, 'databaseMoney', '850.5') === 850500.0, 'canon con el cero perdido se completa');
$check($call($canon, 'databaseMoney', '1.500.000') === 1500000.0, 'canon con puntos de miles');

$notifications = SCM\Modules\AdministrativeNotifications\AdministrativeNotificationsService::class;
$check($call($notifications, 'formatImportMoney', '850.000') === '$850.000', 'el Excel de avisos lee 850.000 como ochocientos cincuenta mil');
$check($call($notifications, 'formatImportMoney', '1.250.000') === '$1.250.000', 'el Excel de avisos lee millones con puntos');

$context = $call(SCM\Modules\PublicServicesLiquidator\PublicServicesLiquidatorService::class, 'documentContext', ['_ID' => 9, 'fecha' => '1577836800', 'ciudad' => 'Bogotá'], ['ciudad' => 'Turbaco'], []);
$check($context['ciudad'] === 'Turbaco' && $context['_ID'] === 9 && abs((int) $context['fecha'] - time()) < 60, 'el liquidador usa lo escrito y la fecha de hoy, no las del contrato');

$creation = SCM\Modules\LeaseContracts\LeaseContractCreationService::class;
$creation::assertNotWithdrawn(['estado' => 'Activo']);
$blocked = false;
try {
  $creation::assertNotWithdrawn(['estado' => 'Desistido']);
} catch (DomainException) {
  $blocked = true;
}
$check($blocked, 'un negocio desistido no se convierte en contrato');

$portfolio = SCM\Modules\CollectionManagement\CollectionPortfolioService::class;
$check(!$call($portfolio, 'hasSiniestroContact', ['tenant_email' => 'sin correo', 'tenant_phone' => '0', 'codeudores' => [['correo' => '', 'celular' => '']]]), 'sin correo ni celular válido el aviso de siniestro no se registra');
$check($call($portfolio, 'hasSiniestroContact', ['tenant_email' => '', 'codeudores' => [['correo' => '', 'celular' => '300 555 0000']]]), 'basta el celular de un codeudor');
$check($call($portfolio, 'hasSiniestroContact', ['tenant_email' => 'qa@example.test']), 'basta el correo del arrendatario');

// Un funcionario desactivado pierde la sesión; si la base falla, la sesión sigue.
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE wp_jet_cct_funcionarios (_ID INTEGER PRIMARY KEY, activo TEXT)");
$pdo->exec("INSERT INTO wp_jet_cct_funcionarios VALUES (7, 'Si'), (8, 'No')");
$appDb = new ReflectionProperty(SCM\Core\App::class, 'db');
$appDb->setAccessible(true);
$appDb->setValue(null, new SCM\Core\Database($pdo));
$session = static function (int $id, int $checkedAt = 0): bool {
  $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => $id, 'scm_last_activity' => time(), 'scm_login_at' => time(), 'scm_active_checked_at' => $checkedAt, 'otra' => 1];
  return SCM\Core\Auth::isLoggedIn();
};
$check($session(7), 'un funcionario activo sigue con la sesión');
$check($session(8, time()), 'se consulta máximo una vez por minuto');
$check(!$session(8) && $_SESSION === ['otra' => 1], 'un funcionario desactivado pierde la sesión del panel');
$pdo->exec('DROP TABLE wp_jet_cct_funcionarios');
$check($session(8), 'una falla de la base de datos no saca a nadie');

// Carta de aumento: exige fecha fin y probabilidad registrada para esa misma fecha.
$pdo->sqliteCreateFunction('DATABASE', static fn(): string => 'main');
$rentDb = new SCM\Core\Database($pdo);
$pdo->exec('CREATE TABLE wp_scm_contract_renewal (contract_id INTEGER, end_ts INTEGER, probability REAL)');
$pdo->exec('INSERT INTO wp_scm_contract_renewal VALUES (1, 1800000000, 0), (2, 1700000000, 80), (3, 1800000000, NULL)');
$pdo->exec("CREATE TABLE wp_jet_cct_contratos_arrendamiento (_ID INTEGER, estado TEXT, fin_contrato TEXT)");
$pdo->exec("INSERT INTO wp_jet_cct_contratos_arrendamiento VALUES (1,'Entregado','1800000000'),(2,'Entregado','1800000000'),(3,'Entregado','1800000000'),(4,'Entregado','')");
$rent = new SCM\Modules\RentIncrease\RentIncreaseService($rentDb);
$pdo->exec("ATTACH ':memory:' AS information_schema");
$pdo->exec('CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT)');
$pdo->exec("INSERT INTO information_schema.TABLES VALUES ('main', 'wp_scm_contract_renewal'), ('main', 'wp_jet_cct_contratos_arrendamiento')");
$contracts = $rentDb->getResults('SELECT * FROM wp_jet_cct_contratos_arrendamiento');
$probability = ['la probabilidad de renovación'];
$check($rent->missingRenewalData($contracts) === [1 => [], 2 => $probability, 3 => $probability, 4 => ['la fecha fin', ...$probability]], 'la carta pide fecha fin y probabilidad de esa fecha; 0 % es válido');
foreach ([3 => 'falta la probabilidad de renovación', 4 => 'falta la fecha fin y la probabilidad'] as $id => $expected) {
  $error = '';
  try { $rent->createLetter(['type' => 'canon', 'contract_id' => $id, 'fecha' => date('Y-m-d'), 'canon' => '1000000']); } catch (DomainException $exception) { $error = $exception->getMessage(); }
  $check(str_contains($error, $expected), 'el servidor bloquea la carta: ' . $expected);
}
$table = (new SCM\Modules\RentIncrease\RentIncreaseView())->renderTable([['_ID' => 3, 'contrato' => 'C3', 'fin_contrato' => '1800000000', '_missing_renewal' => $probability], ['_ID' => 1, 'contrato' => 'C1', '_missing_renewal' => []]], 'contracts');
$check(substr_count($table, 'data-missing="la probabilidad de renovación"') === 2 && str_contains($table, 'data-end-month="2027-01"') && substr_count($table, 'Falta la probabilidad') === 1, 'la lista muestra qué falta y solo bloquea ese contrato');

$source = static fn(string $file): string => (string) file_get_contents(dirname(__DIR__) . '/src/App/Concerns/' . $file);
$check(preg_match("/reset_imports'\\) \\{\\s+if \\(!\\\$this->canManageDashboardPermissions/", $source('HandlesCollectionManagement.php')) === 1, 'solo un administrador limpia las pruebas de la 1380');
foreach (['HandlesCollectionManagement.php' => ['ajax_handler_collection_portfolio_pdf', 'collection_action'], 'HandlesAdministrativeNotifications.php' => ['ajax_handler_admin_notifications_collection', 'collection_action'], 'HandlesPublicPqrActions.php' => ['ajax_handler_asignar_pqr_publico', 'case_transfer']] as $file => [$handler, $action]) {
  $body = substr($source($file), (int) strpos($source($file), 'function ' . $handler . '('), 400);
  $check(str_contains($body, "requireDashboardAction('" . $action . "'"), $handler . ' exige permiso');
}
