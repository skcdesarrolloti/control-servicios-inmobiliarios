<?php

declare(strict_types=1);

namespace SCM\Modules\OwnerCredits;

/**
 * Fechas fin de los contratos que respaldan un crédito pendiente. El plazo y la cobertura salen de `fin_contrato`: si un
 * contrato se renovó y nadie actualizó la fecha, el liquidador le quita meses (o lo deja sin cuotas). Aquí se marca cuál
 * hay que revisar antes de decidir; la fecha se guarda con la misma acción de Desocupaciones › Por terminar.
 */
final class OwnerCreditEndDates
{
  /** Un contrato que termina en estos días se avisa para confirmar si se renueva. */
  public const SOON_DAYS = 60;

  /**
   * @param list<array{id:int,contrato:string,inmueble:string,estado:string,end_ts:int,main:bool}> $contracts
   * @param array<string,array<string,mixed>> $exits salidas confirmadas (ContractVacatePlan::byContract)
   * @return list<array{id:int,contrato:string,inmueble:string,main:bool,end:string,state:string,detail:string,review:bool,editable:bool}>
   */
  public static function rows(array $contracts, array $exits, int $todayTs): array
  {
    $today = date('Y-m-d', $todayTs);
    $soon = date('Y-m-d', (int) strtotime('+' . self::SOON_DAYS . ' days', $todayTs));
    $rows = [];
    foreach ($contracts as $contract) {
      $active = strtolower(trim($contract['estado'])) === 'entregado';
      $end = $contract['end_ts'] > 0 ? date('Y-m-d', $contract['end_ts']) : '';
      $exit = $exits[(string) $contract['id']] ?? null;
      $exit = is_array($exit) && !empty($exit['abierto']) ? $exit : null;
      [$state, $detail] = match (true) {
        $exit !== null => ['salida', 'Salida confirmada el ' . self::dmy((string) ($exit['fin'] ?? '')) . (($exit['origen_label'] ?? '') !== '' ? ' (' . $exit['origen_label'] . ')' : '') . ': no cuentes con su canon después de esa fecha.'],
        $end === '' => ['sin_fecha', 'No tiene fecha fin: no suma meses al plazo. Escríbela para calcular bien.'],
        $active && $end < $today => ['vencida', 'La fecha ya pasó y el contrato sigue Entregado: no suma meses al plazo. Si se renovó, actualízala.'],
        $end <= $soon => ['proxima', 'Termina pronto: confirma si se renueva antes de decidir.'],
        default => ['ok', 'Al día.'],
      };
      $rows[] = ['id' => $contract['id'], 'contrato' => $contract['contrato'], 'inmueble' => $contract['inmueble'], 'main' => $contract['main'], 'end' => $end,
        'state' => $state, 'detail' => $detail, 'review' => $state !== 'ok', 'editable' => $active && $exit === null];
    }
    return $rows;
  }

  /** Contratos del liquidador: el principal y los demás del propietario. @param array<string,mixed> $work OwnerCreditService::workspace() */
  public static function contractsOf(array $work): array
  {
    $main = $work['contract'];
    $contracts = [];
    if ((int) $main['id'] > 0) {
      $contracts[] = ['id' => (int) $main['id'], 'contrato' => (string) $main['code'], 'inmueble' => (string) ($work['credit']['property'] ?? ''), 'estado' => (string) $main['estado'], 'end_ts' => (int) ($main['fin_saved_ts'] ?? $main['fin_ts']), 'main' => true];
    }
    foreach ((array) ($work['evaluation']['other_contracts'] ?? []) as $row) {
      $contracts[] = ['id' => (int) $row['id'], 'contrato' => (string) $row['contrato'], 'inmueble' => (string) ($row['inmueble'] ?? ''), 'estado' => (string) ($row['estado'] ?? ''), 'end_ts' => (int) ($row['end_ts'] ?? 0), 'main' => false];
    }
    return $contracts;
  }

  public static function dmy(string $iso): string
  {
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) === 1 ? $m[3] . '/' . $m[2] . '/' . $m[1] : 'fecha por confirmar';
  }
}
