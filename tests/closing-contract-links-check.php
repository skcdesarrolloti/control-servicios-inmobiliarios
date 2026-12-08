<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use SCM\Core\Database;
use SCM\Modules\ClosingSheets\ClosingContractLinks;

$check = static function (bool $condition, string $message): void {
  if (!$condition) {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
  }
  echo "OK: {$message}\n";
};

final class ClosingLinksTestPdo extends PDO
{
  public function __construct()
  {
    parent::__construct('sqlite::memory:');
    $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  }

  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    if (str_contains($query, 'information_schema.TABLES')) $query = "SELECT 1 FROM sqlite_master WHERE type='table' AND name=? LIMIT 1";
    if (preg_match('/^DESCRIBE `([^`]+)`/', $query, $m)) $query = "SELECT name FROM pragma_table_info('{$m[1]}')";
    return parent::prepare(str_replace([' FOR UPDATE', 'AS UNSIGNED'], ['', 'AS INTEGER'], $query), $options);
  }

  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
  {
    $stmt = $this->prepare($query);
    $stmt->execute();
    if ($fetchMode !== null) $stmt->setFetchMode($fetchMode, ...$fetchModeArgs);
    return $stmt;
  }
}

$pdo = new ClosingLinksTestPdo();
$db = new Database($pdo, 'wp_');
$table = static function (string $name, array $columns) use ($pdo): void {
  $pdo->exec("CREATE TABLE {$name}(_ID INTEGER PRIMARY KEY AUTOINCREMENT, " . implode(', ', array_map(static fn(string $c): string => '"' . $c . '" TEXT', $columns)) . ')');
};
$cct = ['cct_status', 'cct_author_id', 'cct_created', 'cct_modified'];
$table('wp_jet_cct_estudios_aseguradoras', array_merge($cct, ['estado', 'estado_contrato', 'id_inmueble', 'id_inmueble_data', 'id_ticket', 'num_solicitud', 'aseguradora', 'medio', 'id_contrato_mandato_arrendamiento', 'fecha_posible_entrega', 'ubicacion_llaves', 'persona_llaves', 'contacto_llaves']));
$table('wp_jet_cct_contratos_arrendamiento', array_merge($cct, ['contrato', 'estado', 'id_inmueble', 'id_inmueble_data', 'id_estudio_aseguradora', 'id_cierre', 'id_contrato_mandato', 'id_ticket_cliente', 'medio', 'numero_solicitud', 'aseguradora']));
$table('wp_jet_cct_cierres', array_merge($cct, ['estado', 'id_contrato', 'id_contrato_arrendamiento', 'id_estudio_aseguradora', 'id_ticket', 'medio', 'numero_solicitud', 'aseguradora']));
$table('wp_jet_cct_tickets', array_merge($cct, ['medio']));

// Inmueble 13037 (post 151187): un estudio viejo desistido, uno aprobado cuyo contrato ya se desistió y el aprobado
// actual con su contrato "No asignado" vivo. La tarea comercial no tiene medio; el estudio sí.
$db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID' => 600, 'estado' => 'Aprobado', 'estado_contrato' => 'Desistido', 'id_inmueble' => '151187', 'id_inmueble_data' => '13037', 'id_contrato_mandato_arrendamiento' => '870']);
$db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID' => 610, 'estado' => 'Aprobado', 'id_inmueble' => '151187', 'id_inmueble_data' => '13037', 'id_contrato_mandato_arrendamiento' => '875']);
$db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID' => 629, 'estado' => 'Aprobado', 'id_inmueble' => '151187', 'id_inmueble_data' => '13037', 'id_ticket' => '10999', 'num_solicitud' => '12485586',
  'aseguradora' => 'El Libertador', 'medio' => 'Aviso', 'id_contrato_mandato_arrendamiento' => '880', 'ubicacion_llaves' => 'Portería']);
$db->insert('wp_jet_cct_estudios_aseguradoras', ['_ID' => 640, 'estado' => 'Esperando respuesta', 'id_inmueble' => '151187', 'id_inmueble_data' => '13037']);
$db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => 875, 'contrato' => 'No asignado', 'estado' => 'Desistido', 'id_inmueble_data' => '13037', 'id_estudio_aseguradora' => '610']);
$db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => 880, 'contrato' => 'No asignado', 'estado' => 'Por entregar', 'id_inmueble_data' => '13037', 'id_estudio_aseguradora' => '629', 'id_ticket_cliente' => '10999', 'medio' => '', 'numero_solicitud' => '12485586']);
$db->insert('wp_jet_cct_tickets', ['_ID' => 10999, 'medio' => '']);

$links = new ClosingContractLinks($db);
$check($links->studyId('', [], '13037', '151187') === '629', 'without the study in the link, the approved study of the property with a live unassigned contract is taken');
$check($links->studyId('', ['id_estudio_aseguradora' => '610'], '13037', '151187') === '610', 'the study of the mandate comes before the property search');
$check($links->studyId('', [], '', '') === '' && $links->studyId('', [], '99999', '') === '', 'nothing is guessed without a property or for a property without an approved study');

$data = $links->closingData('629', [], '13037');
$check($data['id_contrato_arrendamiento'] === '880' && $data['id_ticket'] === '10999' && $data['numero_solicitud'] === '12485586' && $data['ubicacion_llaves'] === 'Portería', 'the closing data come from the study and its contract');
$check($data['medio'] === 'Aviso', 'a task with an empty medium falls back to the study medium');
$check($links->contractId(['_ID' => '610', 'id_contrato_mandato_arrendamiento' => '875'], '13037') === '880', 'a desisted contract is replaced by the live unassigned contract of the property');
$check($links->contractId(['_ID' => '999', 'id_contrato_mandato_arrendamiento' => '4242'], '') === '4242', 'the study contract id is kept even if its row is missing (as before)');

// Hoja creada desde el mandato: queda ligada en los dos sentidos y el contrato hereda el medio.
$db->insert('wp_jet_cct_cierres', ['_ID' => 50, 'estado' => 'En verificacion de servicios', 'id_contrato' => '636', 'id_contrato_arrendamiento' => '880', 'id_estudio_aseguradora' => '629', 'id_ticket' => '10999', 'medio' => 'Aviso']);
$written = $links->link(50, 880, '2026-12-07 10:00:00');
$contract = $db->getRow('SELECT * FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 880');
$check($contract['id_cierre'] === '50' && $contract['medio'] === 'Aviso' && $contract['id_contrato_mandato'] === '636' && in_array('id_cierre', $written['contrato'], true), 'the unassigned contract points to its closing sheet and gets its medium and mandate');
$check($links->closingFor($contract)['_ID'] === 50, 'the contract finds its closing sheet through id_cierre');

// Una hoja posterior no le quita el vínculo a una hoja viva; sí a una desistida.
$db->insert('wp_jet_cct_cierres', ['_ID' => 51, 'estado' => 'Aprobada', 'id_contrato' => '636', 'id_contrato_arrendamiento' => '880']);
$links->link(51, 880, '2026-12-07 10:05:00');
$check((string) $db->getVar('SELECT id_cierre FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 880') === '50', 'a live closing sheet link is never overwritten');
$db->update('wp_jet_cct_cierres', ['estado' => 'Desistida'], ['_ID' => 50]);
$links->link(51, 880, '2026-12-07 10:06:00');
$closing51 = $db->getRow('SELECT * FROM wp_jet_cct_cierres WHERE _ID = 51');
$check((string) $db->getVar('SELECT id_cierre FROM wp_jet_cct_contratos_arrendamiento WHERE _ID = 880') === '51' && $closing51['medio'] === 'Aviso' && $closing51['numero_solicitud'] === '12485586', 'a desisted closing sheet is replaced and the new sheet gets the contract medium and request number');

// Contrato sin id_cierre de una hoja que solo tiene el mandato: se encuentra por el mandato, pero no la de otro contrato.
$db->insert('wp_jet_cct_contratos_arrendamiento', ['_ID' => 890, 'contrato' => 'No asignado', 'estado' => 'Por entregar', 'id_contrato_mandato' => '700']);
$db->insert('wp_jet_cct_cierres', ['_ID' => 60, 'estado' => 'Realizada', 'id_contrato' => '700', 'id_contrato_arrendamiento' => '777']);
$check($links->closingFor(['_ID' => 890, 'id_contrato_mandato' => '700']) === [], 'a closing sheet of another contract of the same mandate is not taken');
$db->insert('wp_jet_cct_cierres', ['_ID' => 61, 'estado' => 'Aprobada', 'id_contrato' => '700', 'id_contrato_arrendamiento' => '']);
$check(($links->closingFor(['_ID' => 890, 'id_contrato_mandato' => '700'])['_ID'] ?? 0) === 61, 'a closing sheet of the mandate without contract is found');

echo "Closing contract links checks passed.\n";
