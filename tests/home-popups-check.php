<?php

declare(strict_types=1);

// Popups de Inicio: configuración guardada con todo apagado, casos atrasados y contratos que salen en 30 días.
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Support/ColombiaBusinessCalendar.php';

use SCM\App\SuCasaControlServiciosInmobiliarios as Panel;
use SCM\Modules\ContractMovements\ContractVacatePlan;
use SCM\Support\DashboardAlertTabs as Tabs;
use SCM\Support\DashboardPopupSettings as Popups;

ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
  if (!$ok) throw new RuntimeException($label);
  $checks++;
  echo "PASS: {$label}\n";
};

$off = ['dashboard_due_type_permissions' => ['3' => [], '13' => []], 'dashboard_alert_permissions' => ['3' => [], '13' => []], 'admin_due_popup_cargo_ids' => []];
$check(Popups::savedAllOff($off), 'todo vacío en todos los cargos cuenta como sin configurar');
$check(!Popups::savedAllOff($off + [Popups::CONFIGURED_SETTING => true]), 'apagar todo y guardar desde el formulario nuevo se respeta');
$check(!Popups::savedAllOff(['dashboard_alert_permissions' => ['3' => ['tema_juridicos'], '13' => []]] + $off), 'con un popup marcado manda lo guardado');
$check(!Popups::savedAllOff(['dashboard_due_type_permissions' => ['3' => ['cotizacion_sin_enviar']]] + $off), 'con un vencimiento marcado manda lo guardado');
$check(!Popups::savedAllOff(['admin_due_popup_cargo_ids' => ['13']] + $off), 'con el popup general marcado manda lo guardado');
$check(!Popups::savedAllOff([]), 'una instalación nueva conserva sus valores de siempre');

$tabs = Tabs::defaults(['tema_mantenimiento', 'casos_atrasados', 'tema_juridicos'], ['mis_tickets', 'cotizaciones_mantenimiento', 'vencimientos']);
$check($tabs === ['tema_mantenimiento' => ['cotizaciones_mantenimiento'], 'casos_atrasados' => ['mis_tickets']], 'cada popup sale también en las pestañas del cargo donde se atiende');
$byTab = ['cotizaciones_mantenimiento' => ['cotizacion_sin_enviar'], 'solicitudes_terminacion' => ['terminacion_contrato_pendiente']];
$check(Tabs::typesForMenuTab('cotizaciones_mantenimiento', ['cotizacion_sin_enviar', 'orden_mantenimiento_sin_respuesta'], $byTab) === ['cotizacion_sin_enviar'], 'en Cotizaciones no salen las órdenes');
$check(Tabs::typesForMenuTab('contract_termination', ['terminacion_contrato_pendiente', 'otro'], $byTab) === ['terminacion_contrato_pendiente'], 'reconoce la pestaña por su nombre del menú');
$check(Tabs::typesForMenuTab('due', ['a', 'b'], $byTab) === ['a', 'b'], 'en una pestaña elegida a mano sale el tema completo');

$panel = (new ReflectionClass(Panel::class))->newInstanceWithoutConstructor();
$groups = static fn(array $rows, bool $team, bool $open): array => (new ReflectionMethod(Panel::class, 'overdueCaseGroups'))->invoke($panel, $rows, $team, $open);
$case = static fn(int $id, string $topic): array => ['_ID' => $id, 'id_ticket' => '', 'asunto' => 'Fuga', 'tema_ayuda' => $topic, 'id_inmueble' => '501', 'direccion' => 'Calle 1', 'nombre_empleado' => 'Ana', 'cct_modified' => '2026-01-05 15:00:00', 'cct_created' => null];
$rows = [$case(1, 'Reparaciones'), $case(2, 'Revisión preventiva'), $case(3, 'Revision preventiva anual')];
$mine = $groups($rows, false, true);
$check(array_column($mine, 'count') === [1, 2] && array_unique(array_column($mine, 'popup')) === ['Casos atrasados'], 'mantenimiento y preventivas salen en el mismo popup, cada uno con su total');
$check($mine[0]['rows'][0]['action'] === ['type' => 'case', 'id' => 1] && str_starts_with($mine[0]['rows'][0]['title'], 'Caso #1 · ') && str_ends_with($mine[0]['rows'][0]['badge'], 'días hábiles sin actualizar'), 'cada caso trae su número, sus días y cómo abrirlo');
$check($mine[0]['popup_action']['tab'] === 'mis_tickets' && !str_contains($mine[0]['rows'][0]['meta'], 'Ana'), 'lo propio lleva a Mis casos');
$team = $groups($rows, true, false);
$check($team[0]['popup_action']['tab'] === 'abiertos' && str_contains($team[0]['rows'][0]['meta'], 'Ana') && !isset($team[0]['rows'][0]['action']), 'lo del equipo dice de quién es; sin permiso no hay botón para abrir el caso');
$check($groups([], false, true) === [], 'sin casos atrasados no hay popup');

$entry = static fn(string $contract, string $end, bool $open = true): array => ['contrato' => $contract, 'fin' => $end, 'abierto' => $open, 'copropiedad' => '', 'arrendatario' => 'Luis', 'inmueble' => '9', 'direccion' => '', 'origen_label' => 'Aviso', 'imprevisto_motivo' => ''];
$today = new DateTimeImmutable('2026-12-21', new DateTimeZone('America/Bogota'));
$next = ContractVacatePlan::moveOutAlertGroups([$entry('20', '2027-01-15'), $entry('21', '2027-01-05'), $entry('22', '2027-01-21'), $entry('23', '2027-01-06', false)], [], $today);
$check(count($next) === 1 && $next[0]['key'] === 'contratos_proximos' && array_column($next[0]['rows'], 'date') === ['05/01/2027', '15/01/2027'], 'a fin de mes avisa lo que sale en los próximos 30 días, en orden, sin lo cerrado ni lo lejano');

echo "{$checks} home popup checks passed.\n";
