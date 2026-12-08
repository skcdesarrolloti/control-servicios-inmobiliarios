<?php

declare(strict_types=1);

namespace SCM\Modules\ClosingSheets;

use SCM\Core\Database;
use SCM\Support\SchemaInspector;

/**
 * Vínculos de la hoja de cierre con su estudio de aseguradora, su contrato de arrendamiento "No asignado" y el medio
 * de la tarea comercial. Una sola regla para la hoja (crear y editar), para "Crear contrato de arrendamiento" y para
 * bin/repair-closing-contract-links.php.
 *
 * Por qué: el panel comercial abre la hoja con solo el mandato (hoja-cierre.php?id_contrato=), sin el estudio. Sin
 * estudio la hoja quedaba sin contrato, sin medio y sin número de solicitud, y el contrato no encontraba su hoja al
 * asignarlo (no se precargaba nada) ni al sugerir su responsable.
 *
 * El estudio sale del enlace, del mandato (id_estudio_aseguradora) o del último estudio aprobado del inmueble cuyo
 * contrato "No asignado" siga vivo. El contrato, del estudio o del "No asignado" vivo del inmueble. La hoja de un
 * contrato, de id_cierre, de la hoja que lo apunta, de la del mismo estudio o de la del mismo mandato sin contrato.
 */
final class ClosingContractLinks
{
  use ClosingSheetRecords;

  public const UNASSIGNED = 'no asignado';
  public const DESISTED_CONTRACT = 'desistido';

  private SchemaInspector $schema;

  public function __construct(private Database $db)
  {
    $this->schema = new SchemaInspector($db);
  }

  /** Primer texto con valor (ni vacío ni "No asignado"). @param array<int,mixed> $values */
  public static function firstText(array $values): string
  {
    foreach ($values as $value) {
      $value = trim((string) $value);
      if ($value !== '' && mb_strtolower($value, 'UTF-8') !== self::UNASSIGNED) {
        return $value;
      }
    }
    return '';
  }

  /** @param array<int,mixed> $values */
  public static function firstId(array $values): string
  {
    foreach ($values as $value) {
      $value = trim((string) $value);
      if (ctype_digit($value) && (int) $value > 0) {
        return $value;
      }
    }
    return '';
  }

  /** @param array<string,mixed> $contract */
  public static function isDesisted(array $contract): bool
  {
    return mb_strtolower(trim((string) ($contract['estado'] ?? '')), 'UTF-8') === self::DESISTED_CONTRACT;
  }

  /** @param array<string,mixed> $contract */
  public static function isUnassigned(array $contract): bool
  {
    return mb_strtolower(trim((string) ($contract['contrato'] ?? '')), 'UTF-8') === self::UNASSIGNED;
  }

  /**
   * Estudio de la hoja: el del enlace, el del mandato o el último aprobado del inmueble con su contrato "No asignado"
   * vivo (el negocio que se está cerrando).
   * @param array<string,mixed> $mandate
   */
  public function studyId(string $linked, array $mandate, string $propertyData, string $propertyPost): string
  {
    foreach ([$linked, $mandate['id_estudio_aseguradora'] ?? ''] as $candidate) {
      $id = self::firstId([$candidate]);
      if ($id !== '' && $this->row('jet_cct_estudios_aseguradoras', $id) !== []) {
        return $id;
      }
    }
    $table = $this->db->table('jet_cct_estudios_aseguradoras');
    $where = [];
    $args = [];
    foreach (['id_inmueble_data' => $propertyData, 'id_inmueble' => $propertyPost] as $column => $value) {
      if (self::firstId([$value]) !== '' && $this->schema->columnExists($table, $column)) {
        $where[] = "TRIM(COALESCE(`{$column}`, '')) = ?";
        $args[] = $value;
      }
    }
    if ($where === [] || !$this->schema->columnExists($table, 'estado')) {
      return '';
    }
    $rows = $this->db->getResults("SELECT * FROM `{$table}` WHERE (" . implode(' OR ', $where) . ") AND TRIM(COALESCE(`estado`, '')) = 'Aprobado' ORDER BY `_ID` DESC LIMIT 5", $args);
    foreach ($rows as $study) {
      if (mb_strtolower(trim((string) ($study['estado_contrato'] ?? '')), 'UTF-8') === self::DESISTED_CONTRACT) {
        continue;
      }
      $contract = $this->row('jet_cct_contratos_arrendamiento', $study['id_contrato_mandato_arrendamiento'] ?? '');
      if ($contract !== [] && self::isUnassigned($contract) && !self::isDesisted($contract)) {
        return (string) $study['_ID'];
      }
    }
    return '';
  }

  /**
   * Contrato de la hoja: el del estudio (salvo desistido), el "No asignado" vivo creado por ese estudio o el
   * "No asignado" vivo del inmueble. El id del estudio se conserva aunque su fila no exista (como hacía la hoja).
   * @param array<string,mixed> $study
   */
  public function contractId(array $study, string $propertyData): string
  {
    $fromStudy = self::firstId([$study['id_contrato_mandato_arrendamiento'] ?? '']);
    if ($fromStudy !== '') {
      $contract = $this->row('jet_cct_contratos_arrendamiento', $fromStudy);
      if (!self::isDesisted($contract)) {
        return $fromStudy;
      }
    }
    $table = $this->db->table('jet_cct_contratos_arrendamiento');
    if (!$this->schema->tableExists($table)) {
      return '';
    }
    foreach (['id_estudio_aseguradora' => self::firstId([$study['_ID'] ?? '']), 'id_inmueble_data' => self::firstId([$propertyData])] as $column => $value) {
      if ($value === '' || !$this->schema->columnExists($table, $column)) {
        continue;
      }
      $id = $this->db->getVar("SELECT `_ID` FROM `{$table}` WHERE TRIM(COALESCE(`{$column}`, '')) = ? AND LOWER(TRIM(COALESCE(`contrato`, ''))) = 'no asignado'"
        . " AND LOWER(TRIM(COALESCE(`estado`, ''))) <> 'desistido' ORDER BY `_ID` DESC LIMIT 1", [$value]);
      if (self::firstId([$id]) !== '') {
        return (string) $id;
      }
    }
    return '';
  }

  /**
   * Datos que la hoja toma del estudio, la tarea comercial y el contrato (los que el formulario traía por AJAX).
   * @param array<string,mixed> $mandate
   * @return array{id_ticket:string,numero_solicitud:string,aseguradora:string,fecha_posible_entrega:string,ubicacion_llaves:string,persona_llaves:string,contacto_llaves:string,id_contrato_arrendamiento:string,medio:string}
   */
  public function closingData(string $studyId, array $mandate, string $propertyData): array
  {
    $study = $this->row('jet_cct_estudios_aseguradoras', $studyId);
    $contractId = $this->contractId($study, $propertyData);
    $contract = $this->row('jet_cct_contratos_arrendamiento', $contractId);
    $ticketId = self::firstId([$study['id_ticket'] ?? '', $mandate['id_ticket'] ?? '', $contract['id_ticket_cliente'] ?? '']);
    $ticket = $this->row('jet_cct_tickets', $ticketId);
    $s = static fn(string $key): string => trim((string) ($study[$key] ?? ''));
    return [
      'id_ticket' => $ticketId,
      'numero_solicitud' => self::firstText([$s('num_solicitud'), $contract['numero_solicitud'] ?? '']),
      'aseguradora' => self::firstText([$s('aseguradora'), $contract['aseguradora'] ?? '']),
      'fecha_posible_entrega' => $s('fecha_posible_entrega'),
      'ubicacion_llaves' => $s('ubicacion_llaves'),
      'persona_llaves' => $s('persona_llaves'),
      'contacto_llaves' => $s('contacto_llaves'),
      'id_contrato_arrendamiento' => $contractId,
      'medio' => self::firstText([$ticket['medio'] ?? '', $s('medio'), $contract['medio'] ?? '']),
    ];
  }

  /**
   * Hoja de cierre de un contrato: la de id_cierre, la que lo apunta, la de su estudio o la de su mandato que todavía
   * no tiene contrato. Entre varias, primero las que no están desistidas y la más reciente.
   * @param array<string,mixed> $contract
   * @return array<string,mixed>
   */
  public function closingFor(array $contract): array
  {
    return $this->closingWithVia($contract)[0];
  }

  /**
   * closingFor() y la vía por la que se encontró: id_cierre, contrato, estudio o mandato ('' si no hay hoja).
   * @param array<string,mixed> $contract
   * @return array{0:array<string,mixed>,1:string}
   */
  public function closingWithVia(array $contract): array
  {
    $table = $this->db->table('jet_cct_cierres');
    if (!$this->schema->tableExists($table)) {
      return [[], ''];
    }
    $linked = $this->row('jet_cct_cierres', $contract['id_cierre'] ?? '');
    if ($linked !== [] && trim((string) ($linked['estado'] ?? '')) !== ClosingSheetWorkflow::DESISTED) {
      return [$linked, 'id_cierre'];
    }
    $order = " ORDER BY CASE WHEN TRIM(COALESCE(`estado`, '')) = 'Desistida' THEN 1 ELSE 0 END, `_ID` DESC LIMIT 1";
    $searches = [['contrato', 'id_contrato_arrendamiento', self::firstId([$contract['_ID'] ?? '']), '']];
    $searches[] = ['estudio', 'id_estudio_aseguradora', self::firstId([$contract['id_estudio_aseguradora'] ?? '']), ''];
    // Por el mandato solo una hoja sin contrato (o con este): el mandato puede tener hojas de contratos anteriores.
    $searches[] = ['mandato', 'id_contrato', self::firstId([$contract['id_contrato_mandato'] ?? '']), " AND TRIM(COALESCE(`id_contrato_arrendamiento`, '')) IN ('', ?)"];
    foreach ($searches as [$via, $column, $value, $extra]) {
      if ($value === '' || !$this->schema->columnExists($table, $column)) {
        continue;
      }
      $args = $extra === '' ? [$value] : [$value, (string) ($contract['_ID'] ?? '')];
      $row = $this->db->getRow("SELECT * FROM `{$table}` WHERE TRIM(COALESCE(`{$column}`, '')) = ?{$extra}{$order}", $args);
      if (is_array($row)) {
        return [$row, $via];
      }
    }
    return [$linked, $linked !== [] ? 'id_cierre' : ''];
  }

  /**
   * Deja la hoja y el contrato apuntándose y completa lo que les falte (nunca cambia lo que ya tienen, salvo un
   * id_cierre que apunta a una hoja desistida o inexistente). Devuelve las columnas escritas en cada uno.
   * @param array<string,mixed> $extraClosing datos de la hoja que se completan si están vacíos (medio, estudio…)
   * @return array{cierre:list<string>,contrato:list<string>}
   */
  public function link(int $closingId, int $contractId, string $nowSql, array $extraClosing = []): array
  {
    $out = ['cierre' => [], 'contrato' => []];
    $closing = $this->row('jet_cct_cierres', $closingId);
    $contract = $this->row('jet_cct_contratos_arrendamiento', $contractId);
    if ($closing === [] || $contract === []) {
      return $out;
    }
    $closingData = [];
    $fill = ['id_contrato_arrendamiento' => (string) $contractId] + $extraClosing + [
      'id_estudio_aseguradora' => (string) ($contract['id_estudio_aseguradora'] ?? ''),
      'medio' => (string) ($contract['medio'] ?? ''),
      'numero_solicitud' => (string) ($contract['numero_solicitud'] ?? ''),
      'aseguradora' => (string) ($contract['aseguradora'] ?? ''),
    ];
    foreach ($fill as $column => $value) {
      if (self::firstText([$closing[$column] ?? '']) === '' && self::firstText([$value]) !== '') {
        $closingData[$column] = self::firstText([$value]);
      }
    }
    $contractData = [];
    $current = $this->row('jet_cct_cierres', $contract['id_cierre'] ?? '');
    if ((string) ($contract['id_cierre'] ?? '') !== (string) $closingId && ($current === [] || trim((string) ($current['estado'] ?? '')) === ClosingSheetWorkflow::DESISTED)) {
      $contractData['id_cierre'] = (string) $closingId;
    }
    foreach (['id_contrato_mandato' => $closing['id_contrato'] ?? '', 'medio' => $closingData['medio'] ?? $closing['medio'] ?? '', 'id_ticket_cliente' => $closing['id_ticket'] ?? '',
      'id_estudio_aseguradora' => $closingData['id_estudio_aseguradora'] ?? $closing['id_estudio_aseguradora'] ?? ''] as $column => $value) {
      if (self::firstText([$contract[$column] ?? '']) === '' && self::firstText([$value]) !== '') {
        $contractData[$column] = self::firstText([$value]);
      }
    }
    $closingData = $this->schema->filterTableData($this->db->table('jet_cct_cierres'), $closingData);
    $contractData = $this->schema->filterTableData($this->db->table('jet_cct_contratos_arrendamiento'), $contractData);
    if ($closingData !== []) {
      $this->update('jet_cct_cierres', $closingId, $closingData + ['cct_modified' => $nowSql]);
    }
    if ($contractData !== []) {
      $this->update('jet_cct_contratos_arrendamiento', $contractId, $contractData + ['cct_modified' => $nowSql]);
    }
    return ['cierre' => array_keys($closingData), 'contrato' => array_keys($contractData)];
  }
}
