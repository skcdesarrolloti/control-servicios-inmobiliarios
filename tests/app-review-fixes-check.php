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
