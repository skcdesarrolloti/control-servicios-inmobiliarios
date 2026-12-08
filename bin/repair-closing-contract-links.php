<?php

declare(strict_types=1);

/**
 * Repara los vínculos entre hojas de cierre, estudios y contratos de arrendamiento que quedaron incompletos porque el
 * panel comercial abría la hoja solo con el mandato (sin el estudio). Usa las mismas reglas que la hoja y "Crear
 * contrato de arrendamiento" (ClosingContractLinks) y solo completa lo vacío: nunca cambia un dato que ya existe.
 *
 *  1. Hojas no desistidas sin estudio, contrato, medio, tarea o número de solicitud: los toma del mandato, del inmueble
 *     (estudio aprobado con su contrato "No asignado" vivo), de la tarea comercial y del contrato. A una hoja ya
 *     "Realizada" no se le busca contrato por inmueble (su contrato ya tiene número): se liga en el paso 2.
 *  2. Contratos sin id_cierre o sin medio: se busca su hoja (id_cierre, la que lo apunta, la de su estudio o la de su
 *     mandato) y quedan ligados en los dos sentidos. Por el mandato solo se liga si el mandato tiene una sola hoja viva
 *     y un solo contrato, para no cruzar contratos de arrendatarios anteriores.
 *
 * Uso: php bin/repair-closing-contract-links.php            (solo muestra lo que cambiaría)
 *      php bin/repair-closing-contract-links.php --apply    (lo guarda, en una transacción)
 *      --limit=N muestra N filas de detalle (40 por defecto).
 */

use SCM\Modules\ClosingSheets\ClosingContractLinks;

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
require dirname(__DIR__) . '/bootstrap/app.php';

$options = getopt('', ['apply', 'limit:']);
$apply = array_key_exists('apply', $options);
$limit = max(0, (int) ($options['limit'] ?? 40));
$db = \SCM\Core\App::db();
$schema = new \SCM\Support\SchemaInspector($db);
$links = new ClosingContractLinks($db);
$closings = $db->table('jet_cct_cierres');
$contracts = $db->table('jet_cct_contratos_arrendamiento');
$mandates = $db->table('jet_cct_contrato_mandato');
$now = date('Y-m-d H:i:s');
$detail = [];
$totals = ['hojas_revisadas' => 0, 'hojas_completadas' => 0, 'contratos_revisados' => 0, 'contratos_ligados' => 0, 'contratos_sin_hoja' => 0, 'mandato_ambiguo' => 0];
$note = static function (string $line) use (&$detail, $limit): void {
  if (count($detail) < $limit) {
    $detail[] = $line;
  }
};
$row = static fn(string $table, mixed $id): array => ctype_digit(trim((string) $id)) && (int) $id > 0 ? ($db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [(int) $id]) ?? []) : [];

foreach ([$closings, $contracts] as $required) {
  if (!$schema->tableExists($required)) {
    fwrite(STDERR, "Falta la tabla {$required}.\n");
    exit(1);
  }
}

$pdo = $db->pdo();
$pdo->beginTransaction();
try {
  // 1. Hojas.
  $fill = ['id_estudio_aseguradora', 'id_contrato_arrendamiento', 'medio', 'id_ticket', 'numero_solicitud', 'aseguradora'];
  $fill = array_values(array_filter($fill, static fn(string $column): bool => $schema->columnExists($closings, $column)));
  $empty = implode(' OR ', array_map(static fn(string $column): string => "TRIM(COALESCE(`{$column}`, '')) IN ('', '0')", $fill));
  foreach ($db->getResults("SELECT * FROM `{$closings}` WHERE TRIM(COALESCE(`estado`, '')) <> 'Desistida' AND ({$empty}) ORDER BY `_ID` ASC") as $closing) {
    $totals['hojas_revisadas']++;
    $done = in_array(trim((string) ($closing['estado'] ?? '')), ['Realizada'], true);
    $mandate = $schema->tableExists($mandates) ? $row($mandates, $closing['id_contrato'] ?? '') : [];
    $propertyData = trim((string) ($closing['id_inmueble_data'] ?? ''));
    $studyId = ClosingContractLinks::firstId([$closing['id_estudio_aseguradora'] ?? ''])
      ?: ($done ? ClosingContractLinks::firstId([$mandate['id_estudio_aseguradora'] ?? '']) : $links->studyId('', $mandate, $propertyData, (string) ($closing['id_inmueble'] ?? '')));
    $data = ['id_estudio_aseguradora' => $studyId] + $links->closingData($studyId, $mandate, $propertyData);
    if ($done && $studyId === '') {
      $data['id_contrato_arrendamiento'] = '';
    }
    $changes = [];
    foreach ($fill as $column) {
      $value = trim($data[$column]);
      if (ClosingContractLinks::firstText([$closing[$column] ?? '']) === '' && $value !== '' && $value !== '0') {
        $changes[$column] = $value;
      }
    }
    if ($changes !== []) {
      $totals['hojas_completadas']++;
      $note('Hoja #' . $closing['_ID'] . ' (' . (trim((string) ($closing['estado'] ?? '')) ?: 'sin estado') . '): ' . implode(', ', array_map(static fn(string $k, string $v): string => $k . '=' . $v, array_keys($changes), $changes)));
      if ($apply) {
        $db->update($closings, $changes + ['cct_modified' => $now], ['_ID' => (int) $closing['_ID']]);
      }
    }
  }

  // 2. Contratos.
  $contractEmpty = ["TRIM(COALESCE(`id_cierre`, '')) IN ('', '0')"];
  if ($schema->columnExists($contracts, 'medio')) {
    $contractEmpty[] = "TRIM(COALESCE(`medio`, '')) = ''";
  }
  foreach ($db->getResults("SELECT * FROM `{$contracts}` WHERE LOWER(TRIM(COALESCE(`estado`, ''))) <> 'desistido' AND (" . implode(' OR ', $contractEmpty) . ") ORDER BY `_ID` DESC") as $contract) {
    $totals['contratos_revisados']++;
    [$closing, $via] = $links->closingWithVia($contract);
    if ($closing === []) {
      $totals['contratos_sin_hoja']++;
      continue;
    }
    if ($via === 'mandato') {
      $mandateId = (string) ($contract['id_contrato_mandato'] ?? '');
      $liveClosings = (int) $db->getVar("SELECT COUNT(1) FROM `{$closings}` WHERE TRIM(COALESCE(`id_contrato`, '')) = ? AND TRIM(COALESCE(`estado`, '')) <> 'Desistida'", [$mandateId]);
      $mandateContracts = (int) $db->getVar("SELECT COUNT(1) FROM `{$contracts}` WHERE TRIM(COALESCE(`id_contrato_mandato`, '')) = ? AND LOWER(TRIM(COALESCE(`estado`, ''))) <> 'desistido'", [$mandateId]);
      if ($liveClosings !== 1 || $mandateContracts !== 1) {
        $totals['mandato_ambiguo']++;
        $note('Contrato #' . $contract['_ID'] . ' (' . trim((string) ($contract['contrato'] ?? '')) . '): el mandato #' . $mandateId . ' tiene ' . $liveClosings . ' hojas y ' . $mandateContracts . ' contratos; revisar a mano.');
        continue;
      }
    }
    if ($apply) {
      $written = $links->link((int) $closing['_ID'], (int) $contract['_ID'], $now);
    } else {
      // Simulación: lo que link() escribiría, sin escribir.
      $written = ['cierre' => [], 'contrato' => []];
      if ((string) ($contract['id_cierre'] ?? '') !== (string) $closing['_ID'] && $via !== 'id_cierre') {
        $written['contrato'][] = 'id_cierre';
      }
      if (ClosingContractLinks::firstText([$contract['medio'] ?? '']) === '' && ClosingContractLinks::firstText([$closing['medio'] ?? '']) !== '') {
        $written['contrato'][] = 'medio';
      }
      if (ClosingContractLinks::firstId([$closing['id_contrato_arrendamiento'] ?? '']) === '') {
        $written['cierre'][] = 'id_contrato_arrendamiento';
      }
      if (ClosingContractLinks::firstText([$closing['medio'] ?? '']) === '' && ClosingContractLinks::firstText([$contract['medio'] ?? '']) !== '') {
        $written['cierre'][] = 'medio';
      }
    }
    if ($written['cierre'] !== [] || $written['contrato'] !== []) {
      $totals['contratos_ligados']++;
      $note('Contrato #' . $contract['_ID'] . ' (' . trim((string) ($contract['contrato'] ?? '')) . ') ↔ hoja #' . $closing['_ID'] . ' por ' . $via
        . ($written['contrato'] !== [] ? ' · contrato: ' . implode(', ', $written['contrato']) : '') . ($written['cierre'] !== [] ? ' · hoja: ' . implode(', ', $written['cierre']) : ''));
    }
  }

  $apply ? $pdo->commit() : $pdo->rollBack();
} catch (\Throwable $error) {
  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
  fwrite(STDERR, $error->getMessage() . PHP_EOL);
  exit(1);
}

echo ($apply ? 'Reparación aplicada.' : 'Simulación (nada se guardó; usa --apply para guardar).') . PHP_EOL;
foreach ($totals as $key => $value) {
  echo str_pad(str_replace('_', ' ', $key), 22) . ': ' . $value . PHP_EOL;
}
if ($detail !== []) {
  echo PHP_EOL . implode(PHP_EOL, $detail) . PHP_EOL;
}
