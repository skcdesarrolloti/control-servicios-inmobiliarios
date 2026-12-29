<?php
declare(strict_types=1);
// Dentro de un caso, quien puede abrirlo ve sus cotizaciones y órdenes aunque sean de otro funcionario; en las listas
// generales sigue Mi portafolio, y abrir una cotización por número nunca trae otra parecida.
require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function wp_unslash($v) { return $v; }

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn() => time());
$orderColumns = 'id_cotizacion,id_ticket,fecha,estado,proveedor,valor,actividad,categoria,concepto,direccion,creador,coordinador,autorizador,contrato,id_contrato,inmueble,id_inmueble,sucursal,tipo_identificacion_proveedor,identificacion_proveedor,correo_proveedor,celular_proveedor,direccion_proveedor,titular_proveedor,identificacion_cuenta_proveedor,tipo_cuenta_proveedor,cuenta_proveedor,banco_proveedor,correo_pago_proveedor,cct_created,cct_modified';
$pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY, id_ticket TEXT, id_empleado TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_cotizacion_mantenimiento (_ID INTEGER PRIMARY KEY, id_ticket TEXT, id_empleado TEXT, cct_author_id TEXT, id_coordinador TEXT, estado TEXT, se_envio TEXT, total TEXT, fecha TEXT, cct_created TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_ordenes (_ID INTEGER PRIMARY KEY, ' . $orderColumns . ')');
$pdo->exec("INSERT INTO wp_jet_cct_tickets VALUES (10379,'10379','2871'),(200,'200','9')");
$pdo->exec("INSERT INTO wp_jet_cct_cotizacion_mantenimiento (_ID,id_ticket,id_empleado,cct_author_id,id_coordinador,estado) VALUES (530,'10379','2871','1','2871','Aprobada'),(53,'200','9','9','9','Aprobada'),(531,'','2871','1','2871','')");
$pdo->exec("INSERT INTO wp_jet_cct_ordenes (_ID,id_cotizacion,id_ticket) VALUES (624,'530','10379'),(714,'530','10379')");

final class CaseQuotesResponse extends RuntimeException { public function __construct(public bool $ok, public array $data) { parent::__construct(''); } }
$app = new class(new \SCM\Core\Database($pdo)) {
  use \SCM\App\Concerns\HandlesMaintenanceActions, \SCM\App\Concerns\RendersDashboard;
  public array $tabs = [];
  public array $actions = [];
  public function __construct(private \SCM\Core\Database $db) {}
  private function verifyCsrf(): void {}
  private function canAccessDashboardTab(string $tab): bool { return in_array($tab, $this->tabs, true); }
  private function canUseDashboardAction(string $action): bool { return in_array($action, $this->actions, true); }
  private function canOpenAdminDueCase(): bool { return $this->canAccessDashboardTab('cotizaciones_mantenimiento') || $this->canUseDashboardAction('case_respond'); }
  private function canViewAllMaintenanceRecords(): bool { return $this->canUseDashboardAction('maintenance_view_all'); }
  private function maintenanceOwnRecordsCondition(array $columns): ?array {
    if ($this->canViewAllMaintenanceRecords()) return null;
    return ['(' . implode(' OR ', array_map(static fn($c) => "TRIM(COALESCE({$c}, '')) = ?", $columns)) . ')', array_fill(0, count($columns), \SCM\Core\Auth::employeeId())];
  }
  private function table_exists(string $table): bool { return true; }
  private function render_cotizaciones_mantenimiento_cards(array $rows): string { return implode(',', array_map(static fn($r) => $r['_ID'] . ':' . count($r['_scm_ordenes']), $rows)); }
  private function render_cotizaciones_mantenimiento_pagination(array $p): string { return ''; }
  private function format_cop_currency($v): string { return (string) $v; }
  private function jsonOk(array $data): never { throw new CaseQuotesResponse(true, $data); }
  private function jsonFail(string $message): never { throw new CaseQuotesResponse(false, ['message' => $message]); }
};
$ask = static function (string $employee, array $tabs, array $actions, array $post) use ($app): string {
  $_SESSION = ['scm_logged_in' => true, 'scm_user_id' => 5, 'scm_employee_id' => $employee, 'scm_last_activity' => time(), 'scm_active_checked_at' => time()];
  [$app->tabs, $app->actions, $_POST] = [$tabs, $actions, $post];
  try { $app->ajax_handler_cotizaciones_mantenimiento(); } catch (CaseQuotesResponse $r) { return $r->ok ? (string) $r->data['cards'] : 'ERROR ' . $r->data['message']; }
  return 'sin respuesta';
};
$same = static function (string $expected, string $got, string $label): void { if ($expected !== $got) throw new RuntimeException("{$label}: esperado [{$expected}], llegó [{$got}]"); echo "PASS: {$label}\n"; };
$quotes = ['cotizaciones_mantenimiento'];

$same('530:2', $ask('9', $quotes, [], ['scmqt_ticket_exact' => '10379']), 'el caso muestra la cotización y las órdenes de otro funcionario');
$same('53:0', $ask('9', $quotes, [], []), 'la lista general sigue en Mi portafolio');
$same('53:0', $ask('9', $quotes, [], ['scmqt_cotizacion' => '53']), 'el filtro por número de la lista no salta Mi portafolio');
$same('530:2', $ask('9', $quotes, [], ['scmqt_cotizacion_exact' => '530']), 'abre la cotización puntual del caso');
$same('53:0', $ask('1', $quotes, ['maintenance_view_all'], ['scmqt_cotizacion_exact' => '53']), 'la 53 no trae la 530 ni la 531');
$same('530:2', $ask('2871', ['mis_tickets'], [], ['scmqt_ticket_exact' => '10379']), 'quien tiene el caso asignado la ve sin la pestaña de cotizaciones');
$same('ERROR No tienes permiso para ver las cotizaciones de este caso.', $ask('77', ['mis_tickets'], [], ['scmqt_ticket_exact' => '10379']), 'quien no puede abrir el caso recibe el aviso de permiso');
$same('ERROR No tienes permiso para ver esta cotización: es de otro funcionario.', $ask('9', $quotes, [], ['scmqt_cotizacion_exact' => '531']), 'sin caso manda Mi portafolio y lo dice');
$same('ERROR No tienes permiso para ver esta pestaña.', $ask('77', ['mis_tickets'], [], []), 'la lista general exige la pestaña');
$same('ERROR No tienes permiso para ver las cotizaciones de este caso.', $ask('2871', ['mis_tickets'], [], ['scmqt_ticket_exact' => '10379', 'scmqt_cotizacion_exact' => '53']), 'no se cruza el caso propio con la cotización de otro');
