<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * A quién le sale cada pendiente de los popups y del Resumen del día, según el papel de su cargo
 * (Configuración › Popups y avisos › Papel del cargo):
 * - hace: solo lo que puede resolver. Lo suyo y lo que no tiene responsable; si la tarea pide un permiso (enviar una
 *   cotización, enviar un contrato) y quien lleva el caso no lo tiene, le sale a quien sí lo tiene.
 * - supervisa: la lista completa del equipo.
 * - direccion: los totales, y en la lista solo lo suyo.
 */
final class AlertAudience
{
  /** Tareas que pide un permiso: no le sirven a quien lleva el caso si no puede hacerlas. tipo => acción */
  public const TASK_ACTIONS = [
    'cotizacion_sin_enviar' => 'quote_send',
    'cotizacion_enviada_sin_respuesta' => 'quote_send',
    'contrato_anexos_sin_enviar' => 'contract_annexes_send',
    'preventiva_sin_enviar' => 'preventive_review_send',
    'preventiva_pendiente' => 'preventive_review_manage',
    'ticket_preventiva_sin_cita' => 'preventive_review_manage',
    'preventiva_cita_sin_realizar' => 'preventive_review_manage',
    'servicios_publicos_critico' => 'public_services_review_save',
    'servicios_publicos_pendientes' => 'public_services_review_save',
  ];

  /**
   * @param array<string,string> $employees funcionarios activos: id_empleado => cargo
   * @param \Closure(string,string):bool $cargoCan (cargo, acción)
   */
  public function __construct(private string $role, private string $employeeId, private string $cargo, private array $employees, private \Closure $cargoCan)
  {
  }

  public function supervises(): bool
  {
    return $this->role === 'supervisa';
  }

  public function directs(): bool
  {
    return $this->role === 'direccion';
  }

  /** Hace la tarea, no la mira de lejos. */
  public function does(): bool
  {
    return !$this->supervises() && !$this->directs();
  }

  public function isActive(string $employeeId): bool
  {
    return isset($this->employees[$employeeId]);
  }

  /**
   * Las filas que ve la persona. `responsable_actual` y `sin_responsable` los pone adminDueMarkAssigned.
   * @param list<array<string,mixed>> $items @return list<array<string,mixed>>
   */
  public function rows(string $type, array $items): array
  {
    if ($this->supervises()) return array_values($items);
    $action = $this->directs() ? '' : (self::TASK_ACTIONS[$type] ?? '');
    if ($action !== '' && !($this->cargoCan)($this->cargo, $action)) return [];
    return array_values(array_filter($items, function (array $item) use ($action): bool {
      $owner = trim((string) ($item['responsable_actual'] ?? ''));
      if ($owner !== '' && $owner === $this->employeeId) return true;
      if ($this->directs()) return false;
      if ($owner === '') return true;
      return $action !== '' && !$this->employeeCan($owner, $action);
    }));
  }

  /**
   * Total que se anuncia: a quien hace, lo que le toca; a quien supervisa o dirige, todo. Cero = el tema no sale.
   * @param list<array<string,mixed>> $rows
   */
  public function count(int $total, array $rows): int
  {
    return $this->does() ? count($rows) : $total;
  }

  private function employeeCan(string $employeeId, string $action): bool
  {
    return $this->isActive($employeeId) && ($this->cargoCan)($this->employees[$employeeId], $action);
  }
}
