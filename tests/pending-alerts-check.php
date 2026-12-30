<?php

declare(strict_types=1);

// Pendientes del Resumen del día: qué cartas, contratos y firmas avisan, y qué alertas nuevas hereda cada cargo. Sin base de datos.
require __DIR__ . '/../vendor/autoload.php';

use SCM\App\SuCasaControlServiciosInmobiliarios as Panel;
use SCM\Support\AlertAudience as Audience;
use SCM\Support\DashboardAlertTabs as Tabs;
use SCM\Support\PendingAlerts as Pending;

ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
date_default_timezone_set('America/Bogota');
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
  if (!$ok) throw new RuntimeException($label);
  $checks++;
  echo "PASS: {$label}\n";
};
$ts = static fn(string $date): int => (int) strtotime($date . ' 00:00:00');
$now = (int) strtotime('2026-12-29 15:00:00');
$contract = static fn(int $id, string $end, string $start = '2024-01-01'): array => ['_ID' => $id, 'contrato' => (string) (3000 + $id), 'arrendatario' => 'Luis', 'inmueble' => '501', 'direccion' => 'Calle 1', 'inicio_contrato' => $start !== '' ? $ts($start) : '', 'fin_contrato' => $end !== '' ? $ts($end) : '', 'id_empleado' => '7'];
$ids = static fn(array $rows): array => array_column($rows, '_ID');

$contracts = [
  $contract(1, '2026-12-10'),              // cumplió hace 19 días
  $contract(2, '2027-01-15'),              // cumple el año entrante, en 17 días
  $contract(3, '2027-01-29'),              // en 31 días: aún no
  $contract(4, '2026-10-29'),              // hace 61 días: ya no se insiste
  $contract(5, '2027-12-20'),              // la fecha ya se prorrogó: el aniversario sigue siendo este diciembre
  $contract(6, '2027-01-05', '2026-06-01'), // primer año
  $contract(7, '2026-12-15'),              // ya tiene carta de este año
  $contract(8, '2026-12-15'),              // la carta es del año pasado
  $contract(9, '2026-12-15'),              // ya avisó que se va
  $contract(10, ''),                       // sin fecha fin
];
$letters = [7 => $ts('2026-11-07'), 8 => $ts('2025-11-07')];
$pending = Pending::pendingLetters($contracts, $letters, ['9' => ['abierto' => true], '1' => ['abierto' => false]], $now);
$check($ids($pending) === [1, 8, 5, 2], 'avisa las cartas del aniversario, de la más atrasada a la próxima');
$check(array_column($pending, '_days') === [19, 14, 9, -17], 'cuenta los días contra el aniversario, también al cambiar de año');
$check($ids(Pending::pendingLetters([$contract(1, '2024-02-29')], [], [], (int) strtotime('2027-02-20'))) === [1], 'un 29 de febrero también tiene aniversario');

$groups = Pending::letterGroups($pending, [1 => ['la probabilidad de renovación'], 8 => [], 5 => [], 2 => []], [1, 5, 2]);
$check(array_column($groups, 'count') === [3, 1] && count($groups[0]['rows']) === 2, 'el total es del cargo y la lista solo de lo propio');
$check($groups[0]['rows'][0]['action']['id'] === 'index.php?tab=contracts_ending&ending_year=2026&ending_month=12' && str_starts_with($groups[0]['rows'][0]['meta'], 'Falta la probabilidad'), 'si falta un dato lleva al mes del contrato y lo dice');
$check($groups[1]['rows'][0]['action']['id'] === 'index.php?tab=cartas_aumento&carta_contrato=3002' && $groups[1]['rows'][0]['badge'] === 'Cumple en 17 días', 'si está completo lleva a la carta de ese contrato');

$stale = Pending::expiredContracts($contracts, ['9' => ['abierto' => true]], $now);
$check($ids($stale) === [4, 1, 7, 8, 10] && end($stale)['_days'] === null, 'por poner al día: vencidos del más viejo al más nuevo y al final los que no tienen fecha');
$check(Pending::expiredContracts([$contract(1, '2026-12-29')], [], $now) === [], 'el que termina hoy todavía no está vencido');

$document = static fn(int $id, string $state, string $created): array => ['_ID' => $id, 'estado_firma' => $state, 'cct_created' => $created, 'id_ticket' => 90 + $id, 'arrendatario' => 'Luis', 'inmueble' => 'No asignado', 'direccion' => 'Calle 1', 'creador' => 'Ana'];
$documents = [$document(1, '', '2026-12-09 10:00:00'), $document(2, 'Enviado', '2026-12-28 23:00:00'), $document(3, 'Enviado', '2026-12-29 08:00:00'), $document(4, 'Anulado', '2026-12-28 08:00:00')];
$config = ['label' => 'Inventarios sin firma', 'one' => 'Inventario', 'icon' => 'inventory_2'];
$group = Pending::signatureGroup('inventarios_entrega', $config, $documents, [2 => $now - 60, 3 => $now + 60], [1, 2, 3, 4], true, $now);
$check($group['hint'] === '2 sin enviar · 2 por firmar', 'separa lo que no se ha enviado de lo que espera la firma');
$check(array_column($group['rows'], 'badge') === ['Sin enviar a firma · 20 días', 'Enlace vencido · 1 día', 'Enviado, sin firmar · hoy', 'Firma anulada · 1 día'], 'dice el estado de cada firma y avisa el enlace vencido');
$check($group['rows'][0]['action'] === ['type' => 'case', 'id' => 91] && !str_contains($group['rows'][0]['meta'], 'No asignado'), 'abre el caso y no muestra un inmueble sin asignar');
$check(!isset(Pending::signatureGroup('x', $config, $documents, [], [1], false, $now)['rows'][0]['action']), 'sin permiso para el caso no hay botón');

// Quién hace, quién envía y quién supervisa: el cargo 8 cotiza y no envía; el 3 envía.
$can = ['3' => ['quote_send'], '8' => [], '7' => ['quote_send'], '18' => []];
$as = static fn(string $role, string $employee, string $cargo): Audience => new Audience($role, $employee, $cargo, ['30' => '3', '80' => '8', '70' => '7', '180' => '18'], static fn(string $c, string $action): bool => in_array($action, $can[$c] ?? [], true));
$quotes = array_map(static fn(string $owner): array => ['responsable_actual' => $owner], ['30', '80', '', '70', '999']);
$owners = static fn(Audience $who, string $type): array => array_column($who->rows($type, $quotes), 'responsable_actual');
$check($owners($as('hace', '30', '3'), 'cotizacion_sin_enviar') === ['30', '80', '', '999'], 'a quien envía le sale lo suyo, lo de quien no puede enviar, lo de quien ya no está y lo que no tiene dueño');
$check($owners($as('hace', '80', '8'), 'cotizacion_sin_enviar') === [], 'a quien no puede enviarla no le sale aunque el caso sea suyo');
$check($owners($as('hace', '80', '8'), 'terminacion_contrato_pendiente') === ['80', ''], 'una tarea sin permiso propio le sale a su responsable');
$check(count($owners($as('supervisa', '70', '7'), 'cotizacion_sin_enviar')) === 5 && $owners($as('direccion', '70', '7'), 'cotizacion_sin_enviar') === ['70'], 'quien supervisa ve todo y dirección lista solo lo suyo');
$check($as('hace', '80', '8')->count(5, []) === 0 && $as('direccion', '70', '7')->count(5, []) === 5, 'sin nada que hacer el tema no sale; dirección ve el total');

$waiting = [['_ID' => 1, 'estado_firma' => '', 'cct_created' => '2026-12-26 10:00:00'], ['_ID' => 2, 'estado_firma' => '', 'cct_created' => '2026-12-27 10:00:00'], ['_ID' => 3, 'estado_firma' => 'Enviado', '_sent' => $now - 86400, 'cct_created' => '2026-12-01 10:00:00'], ['_ID' => 4, 'estado_firma' => 'Enviado', '_sent' => $now - 4 * 86400, 'cct_created' => '2026-12-01 10:00:00']];
$check($ids(Pending::waiting($waiting, 3, $now)) === [1, 4], 'a quien supervisa le salen a los tres días: desde el envío o, sin enviar, desde que se hizo');
$check(count(Pending::waiting($waiting, 0, $now)) === 4, 'con cero días le salen de una vez');

$inherited = static fn(array $tabs): array => (new ReflectionMethod(Panel::class, 'pendingAlertsForTabs'))->invoke(null, $tabs);
$check($inherited(['actas_recibo', 'mis_tickets']) === ['firmas_pendientes'], 'basta ver un documento para recibir las firmas');
$check($inherited(['mis_tickets']) === [], 'un cargo sin esas pestañas no hereda nada');
$check(Tabs::defaults(['firmas_pendientes', 'cartas_aumento_sin_enviar'], ['actas_entrega', 'cartas_aumento']) === ['firmas_pendientes' => ['actas_entrega'], 'cartas_aumento_sin_enviar' => ['cartas_aumento']], 'cada aviso sale también donde se atiende');

$collect = (new ReflectionMethod(Panel::class, 'collectAlertGroups'));
$check($collect->invoke(null, ['uno' => static fn(): array => [['key' => 'a']], 'dos' => static fn(): array => throw new RuntimeException('x'), 'tres' => static fn(): array => [['key' => 'b']]]) === [[['key' => 'a'], ['key' => 'b']], ['dos']], 'un tema que falla no tumba los demás');

echo "{$checks} pending alert checks passed.\n";
