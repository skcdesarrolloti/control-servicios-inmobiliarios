<?php

declare(strict_types=1);

// Historial del inmueble: el código de uno puede ser el número interno de otro, y el campo `inmueble` de los contratos trae
// números de un sistema anterior. Ningún contrato ajeno sale como propio (SKC 3.1.8, caso 12237).

require dirname(__DIR__) . '/vendor/autoload.php';

use SCM\App\Concerns\HandlesPropertyHistoryActions;
use SCM\Core\Database;

$check = static function (bool $condition, string $message): void {
  if (!$condition) throw new RuntimeException($message);
};

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE wp_jet_cct_inmuebles (_ID INTEGER PRIMARY KEY, codigo TEXT, barrio TEXT)');
$pdo->exec('CREATE TABLE wp_jet_cct_contratos_arrendamiento (_ID INTEGER PRIMARY KEY, contrato TEXT, id_inmueble TEXT, id_inmueble_data TEXT, inmueble TEXT, arrendatario TEXT, estado TEXT, fecha TEXT)');
$pdo->exec("INSERT INTO wp_jet_cct_inmuebles VALUES (12237, '74273', 'Zona Norte'), (20280, '12237', 'Crespo'), (10936, '35188', 'Manga'), (11065, '40129', 'Bosque')");
$pdo->exec("INSERT INTO wp_jet_cct_contratos_arrendamiento VALUES (612, '715', '12237', '20280', '10240', 'A', 'Entregado', '1700000612'), (756, '827', '35188', '10936', '20280', 'B', 'Entregado', '1700000756'), (715, '792', '40129', '11065', '', 'C', 'Entregado', '1700000715'), (800, '900', '35188', '20280', '', 'D', 'Entregado', '1700000800')");
$pdo->exec('CREATE TABLE wp_jet_cct_tickets (_ID INTEGER PRIMARY KEY, id_inmueble TEXT, contrato TEXT, id_contrato TEXT, asunto TEXT, fecha TEXT)');
// El 3 tiene el número interno 715: es del contrato 792, no del 715.
$pdo->exec("INSERT INTO wp_jet_cct_tickets VALUES (1, '12237', '715', '612', 'Suyo', '1700000001'), (2, '', '715', '', 'Sin inmueble', '1700000002'), (3, '40129', '792', '715', 'De otro', '1700000003'), (4, '35188', '715', '', 'Número repetido', '1700000004')");

$panel = new class(new Database($pdo)) {
  use HandlesPropertyHistoryActions;
  public function __construct(private Database $db) {}
  private function table_exists(string $table): bool { return (bool) $this->db->getVar("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]); }
  private function column_exists(string $table, string $column): bool { return in_array($column, array_column($this->db->getResults("PRAGMA table_info(`{$table}`)"), 'name'), true); }
  private function jsonFail(string $message): never { throw new RuntimeException($message); }
  private function metrics_execution_clean_text(mixed $value): string { return trim(strip_tags((string) $value)); }
  private function format_cop_currency(mixed $value): string { return (string) $value; }
};
$payload = new ReflectionMethod($panel, 'property_history_payload');
$numbers = static fn(array $data): array => array_column($data['contracts'], 'number');

$byCode = $payload->invoke($panel, '', '12237');
$check($byCode['property']['barrio'] === 'Crespo', 'El código manda sobre el número interno.');
$check($numbers($byCode) === ['715'], 'El 827 es del 35188 y el 792, del 40129: ' . implode(', ', $numbers($byCode)));
$last = end($byCode['sections']);
$check($last['key'] === 'por_confirmar' && $last['count'] === 1, 'El 900 se contradice: va aparte.');

$byContract = $payload->invoke($panel, '715', '');
$check($byContract['property']['codigo'] === '12237', 'El contrato 715 es del 12237.');
$check($numbers($byContract) === ['715'], 'Buscar el contrato 715 no trae el que tiene ese número interno: ' . implode(', ', $numbers($byContract)));

$check($byContract['counts']['tickets'] === 2, 'Buscar por contrato no trae casos de otros inmuebles: ' . $byContract['counts']['tickets']);
$check($payload->invoke($panel, '715', '12237')['property']['codigo'] === '12237', 'Contrato y código que sí corresponden.');
try {
  $payload->invoke($panel, '715', '35188');
  $check(false, 'Un contrato con el código de otro inmueble debía avisar.');
} catch (RuntimeException $error) {
  $check(str_contains($error->getMessage(), '12237'), $error->getMessage());
}

$other = dirname(__DIR__, 2) . '/control-servicios-comerciales/src/Support/PropertyIdentity.php';
if (is_file($other)) {
  $same = static fn(string $file): string => str_replace("\r\n", "\n", (string) file_get_contents($file));
  $check($same($other) === $same(dirname(__DIR__) . '/src/Support/PropertyIdentity.php'), 'PropertyIdentity debe ser igual en los dos paneles.');
}

echo "Historial del inmueble: OK\n";
