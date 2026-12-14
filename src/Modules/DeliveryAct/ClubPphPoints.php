<?php

declare(strict_types=1);

namespace SCM\Modules\DeliveryAct;

use SCM\Core\Database;
use SCM\Support\SchemaInspector;

/**
 * Puntos del club PPH por un cliente efectivo al entregar el inmueble. Copia del hook de JetForm
 * "asignar-puntos-efectivo-cliente" (acta de entrega), con las mismas fórmulas:
 *
 * - Membresía según los puntos que el PPH tenía antes: < límite bronce → Bronce, < plata → Plata, < oro → Oro, si no Platino.
 * - Factor = (meses / meses máx.) × (derechos / derechos máx.) × (tasa de administración / tasa máx.).
 * - Intermediación = canon × tasa de administración × factor, menos el factor de seguridad; puntos = ⌈intermediación / valor del punto⌉,
 *   multiplicados (y redondeados hacia arriba) por el porcentaje de Plata, Oro o Platino.
 * - Fondo solidario: puntos × tasa del fondo, que suma al fondo PPH y al fundador del fondo.
 * Solo se asignan si el contrato tiene `bandera = No`; después queda en `Si` para no asignarlos dos veces.
 * El hook leía el `_ID` de los parámetros sin seleccionarlo y nunca sumaba al fondo PPH: aquí sí se suma.
 */
final class ClubPphPoints
{
  public const FOUNDER_ID = 703;

  /**
   * Cálculo sin escribir nada.
   * @param array<string,mixed> $params fila de wp_jet_cct_puntos_pph
   * @return array{membresia:string,puntos:int,fondo:float,total:int}
   */
  public static function compute(float $currentPoints, array $params, float $canon, float $months, float $rights, float $adminRate): array
  {
    $n = static fn(string $key): float => is_numeric($params[$key] ?? null) ? (float) $params[$key] : 0.0;
    $membership = $currentPoints < $n('limite_bronce') ? 'Bronce' : ($currentPoints < $n('limite_plata') ? 'Plata' : ($currentPoints < $n('limite_oro') ? 'Oro' : 'Platino'));
    if ($n('meses_contrato') <= 0 || $n('derechos_inmobiliarios') <= 0 || $n('tasa_administracion') <= 0 || $n('valor_punto') <= 0) {
      throw new \DomainException('Faltan los parámetros del club PPH (meses, derechos, tasa de administración o valor del punto).');
    }
    $factor = ($months / $n('meses_contrato')) * (($rights / 100) / ($n('derechos_inmobiliarios') / 100)) * (($adminRate / 100) / ($n('tasa_administracion') / 100));
    $intermediation = ($canon * ($adminRate / 100)) * $factor;
    $adjusted = $intermediation * (1 - ($n('factor_seguridad') / 100));
    $points = (int) ceil($adjusted / $n('valor_punto'));
    $multiplier = ['Plata' => $n('porcentaje_plata'), 'Oro' => $n('porcentaje_oro'), 'Platino' => $n('porcentaje_platino')][$membership] ?? 0.0;
    if ($multiplier > 0) {
      $points = (int) ceil($points * $multiplier);
    }
    $fund = $points * ($n('tasa_fondo_solidario') / 100);
    return ['membresia' => $membership, 'puntos' => $points, 'fondo' => $fund, 'total' => (int) round($currentPoints) + $points];
  }

  /**
   * Asigna los puntos del contrato (si corresponde) y deja el contrato con su bandera, tarjeta y nombre del PPH.
   * Devuelve un texto corto para el mensaje, o '' si no aplica.
   * @param array<string,mixed> $contract
   */
  public static function award(Database $db, SchemaInspector $schema, array $contract, int $deliveryTime, string $employeeId, string $ticketId, string $propertyId): string
  {
    $pphId = (int) preg_replace('/\D/', '', (string) ($contract['id_pph'] ?? ''));
    $contractId = (int) ($contract['_ID'] ?? 0);
    $clubTable = $db->table('jet_cct_club_pph');
    $paramsTable = $db->table('jet_cct_puntos_pph');
    if ($pphId <= 0 || $contractId <= 0 || !$schema->tableExists($clubTable) || !$schema->tableExists($paramsTable)) {
      return '';
    }
    $pph = $db->getRow("SELECT `_ID`, `total_puntos`, `tarjeta_bienvenida`, `nombre` FROM `{$clubTable}` WHERE `_ID` = ? LIMIT 1", [$pphId]);
    if (!is_array($pph)) {
      return '';
    }
    $card = trim((string) ($pph['tarjeta_bienvenida'] ?? ''));
    $name = trim((string) ($pph['nombre'] ?? ''));
    $flag = trim((string) ($contract['bandera'] ?? ''));
    $note = '';
    if ($flag === 'No') {
      $params = $db->getRow("SELECT * FROM `{$paramsTable}` ORDER BY `_ID` ASC LIMIT 1") ?: [];
      $number = static fn($value): float => is_numeric($value) ? (float) $value : 0.0;
      $current = $number($pph['total_puntos'] ?? 0);
      $result = self::compute($current, $params, $number($contract['valor_canon'] ?? 0), $number($contract['meses_contrato'] ?? 0), $number($contract['derechos_inmobiliarios'] ?? 0), $number($contract['tasa_administracion'] ?? 0));
      $db->update($clubTable, $schema->filterTableData($clubTable, ['total_puntos' => (string) $result['total'], 'membresia' => $result['membresia'], 'fecha_actividad' => $deliveryTime]), ['_ID' => $pphId]);
      $now = date('Y-m-d H:i:s');
      $history = $db->table('jet_cct_historial_puntos_pph');
      if ($schema->tableExists($history)) {
        $db->insert($history, $schema->filterTableData($history, [
          'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $now, 'cct_modified' => $now, 'fecha' => $deliveryTime, 'tipo_punto' => 'Cliente',
          'cantidad' => (string) $result['puntos'], 'efectivo' => 'Si', 'id_pph' => (string) $pphId, 'tarjeta_pph' => $card, 'nombre' => $name,
          'id_ticket' => $ticketId, 'id_inmueble' => $propertyId, 'id_contrato' => (string) $contractId,
        ]));
      }
      $funds = $db->table('jet_cct_historial_fondos_pph');
      if ($schema->tableExists($funds)) {
        $db->insert($funds, $schema->filterTableData($funds, [
          'cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $now, 'cct_modified' => $now, 'fecha' => $deliveryTime, 'tipo_punto' => 'Cliente',
          'cantidad' => (string) $result['puntos'], 'fondo' => (string) $result['fondo'], 'nombre' => $name, 'id_pph' => (string) $pphId, 'tarjeta_pph' => $card,
        ]));
      }
      if ($result['fondo'] > 0) {
        if (isset($params['_ID'])) {
          $db->update($paramsTable, ['fondo_pph' => (string) ($number($params['fondo_pph'] ?? 0) + $result['fondo'])], ['_ID' => (int) $params['_ID']]);
        }
        $founder = $db->getRow("SELECT `puntos_fondo` FROM `{$clubTable}` WHERE `_ID` = ? LIMIT 1", [self::FOUNDER_ID]);
        if (is_array($founder) && $schema->columnExists($clubTable, 'puntos_fondo')) {
          $db->update($clubTable, ['puntos_fondo' => (string) ($number($founder['puntos_fondo'] ?? 0) + $result['fondo'])], ['_ID' => self::FOUNDER_ID]);
        }
      }
      $flag = 'Si';
      $note = ' Club PPH: ' . $result['puntos'] . ' puntos para ' . ($name !== '' ? $name : 'la tarjeta ' . $card) . ' (' . $result['membresia'] . ').';
    }
    $contractTable = $db->table('jet_cct_contratos_arrendamiento');
    $update = $schema->filterTableData($contractTable, ['bandera' => $flag, 'tarjeta_pph' => $card, 'nombre_pph' => $name]);
    if ($update) {
      $db->update($contractTable, $update, ['_ID' => $contractId]);
    }
    return $note;
  }
}
