<?php

declare(strict_types=1);

namespace SCM\Modules\ContractMovements;

use SCM\Core\Database;
use SCM\Support\SchemaInspector;

/**
 * Avisos de desocupación: el funcionario registra desde Contratos de arrendamiento que el arrendatario
 * informó que va a desocupar, con la fecha prevista y el motivo. No cambia el contrato ni crea casos:
 * el aviso solo lleva el contrato a Contratos por terminar del mes y, si el motivo no estaba planeado
 * (multa, permiso del propietario, mutuo acuerdo...), lo cuenta como imprevisto en el informe.
 * Anular conserva el registro con quién, cuándo y por qué.
 */
final class ContractVacateNotices
{
  /** Motivos: `planned` = salida prevista al fin del contrato; los demás son imprevistos del mes. */
  public const REASONS = [
    'fin_contrato' => ['label' => 'Termina el contrato (salida prevista)', 'planned' => true],
    'indemnizacion' => ['label' => 'Paga la indemnización de 3 cánones', 'planned' => false],
    'permiso_propietario' => ['label' => 'El propietario autorizó la salida anticipada', 'planned' => false],
    'mutuo_acuerdo' => ['label' => 'Terminación anticipada de mutuo acuerdo', 'planned' => false],
    'cesion' => ['label' => 'Cesión del contrato a un nuevo arrendatario', 'planned' => false],
    'incumplimiento' => ['label' => 'Restitución por incumplimiento o proceso jurídico', 'planned' => false],
    'otro' => ['label' => 'Otro motivo (detallar en la observación)', 'planned' => false],
  ];

  private const ACTIVE_CONTRACT_STATES = ['entregado', 'por recibir'];

  public function __construct(private Database $db) {}

  public function table(): string
  {
    return $this->db->table('scm_contract_vacate_notices');
  }

  public static function reasonLabel(string $reason): string
  {
    return self::REASONS[$reason]['label'] ?? 'Sin motivo';
  }

  public static function isPlanned(string $reason): bool
  {
    return (bool) (self::REASONS[$reason]['planned'] ?? false);
  }

  public function ensureSchema(): void
  {
    if ((new SchemaInspector($this->db))->tableExists($this->table())) {
      return;
    }
    if ($this->db->pdo()->inTransaction()) {
      throw new \RuntimeException('Prepara el esquema de avisos de desocupación antes de registrar.');
    }
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table()}` (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      contract_id BIGINT UNSIGNED NOT NULL,
      contrato VARCHAR(50) NOT NULL DEFAULT '',
      vacate_date DATE NOT NULL,
      reason VARCHAR(40) NOT NULL,
      note TEXT NOT NULL,
      status VARCHAR(20) NOT NULL DEFAULT 'activo',
      created_by VARCHAR(50) NOT NULL,
      created_by_name VARCHAR(190) NOT NULL DEFAULT '',
      created_at BIGINT NOT NULL,
      voided_by VARCHAR(50) NOT NULL DEFAULT '',
      voided_by_name VARCHAR(190) NOT NULL DEFAULT '',
      voided_at BIGINT NOT NULL DEFAULT 0,
      void_reason TEXT NULL,
      KEY contract_notices(contract_id, status),
      KEY notice_dates(status, vacate_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  }

  /** @return list<array<string,mixed>> Avisos activos de todos los contratos (para el plan de desocupaciones). */
  public function active(): array
  {
    if (!(new SchemaInspector($this->db))->tableExists($this->table())) {
      return [];
    }
    return $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `status` = 'activo' ORDER BY `id` ASC");
  }

  /** @return list<array<string,mixed>> Avisos del contrato, el más reciente primero (incluye anulados). */
  public function forContract(int $contractId): array
  {
    if ($contractId <= 0 || !(new SchemaInspector($this->db))->tableExists($this->table())) {
      return [];
    }
    return $this->db->getResults("SELECT * FROM `{$this->table()}` WHERE `contract_id` = ? ORDER BY `id` DESC LIMIT 30", [$contractId]);
  }

  /**
   * Registra el aviso. Un contrato tiene un solo aviso activo: uno nuevo reemplaza al anterior (queda anulado con la razón).
   *
   * @param array<string,mixed> $contract fila del contrato
   * @param array{employee_id:string,name:string} $actor
   * @return array{id:int,replaced:int}
   */
  public function create(array $contract, string $date, string $reason, string $note, array $actor): array
  {
    $contractId = (int) ($contract['_ID'] ?? 0);
    if ($contractId <= 0) {
      throw new \DomainException('Contrato no encontrado.');
    }
    if (!in_array(mb_strtolower(trim((string) ($contract['estado'] ?? '')), 'UTF-8'), self::ACTIVE_CONTRACT_STATES, true)) {
      throw new \DomainException('Solo se avisa la desocupación de contratos Entregados o Por recibir.');
    }
    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($date), new \DateTimeZone('America/Bogota'));
    if (!$parsed || $parsed->format('Y-m-d') !== trim($date)) {
      throw new \DomainException('Indica una fecha prevista de desocupación válida.');
    }
    $today = new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota'));
    if ($parsed < $today->modify('-60 days') || $parsed > $today->modify('+2 years')) {
      throw new \DomainException('La fecha prevista debe estar entre los últimos 60 días y los próximos dos años.');
    }
    if (!isset(self::REASONS[$reason])) {
      throw new \DomainException('Selecciona el motivo de la desocupación.');
    }
    $note = trim($note);
    if ($reason === 'otro' && $note === '') {
      throw new \DomainException('Detalla el motivo en la observación.');
    }
    $employeeId = trim((string) ($actor['employee_id'] ?? ''));
    if ($employeeId === '') {
      throw new \DomainException('Tu usuario no tiene un id de funcionario asociado.');
    }

    $this->ensureSchema();
    $now = time();
    $pdo = $this->db->pdo();
    $owns = !$pdo->inTransaction();
    if ($owns) {
      $pdo->beginTransaction();
    }
    try {
      $previous = $this->db->getResults("SELECT `id` FROM `{$this->table()}` WHERE `contract_id` = ? AND `status` = 'activo' FOR UPDATE", [$contractId]);
      foreach ($previous as $row) {
        $this->db->update($this->table(), [
          'status' => 'anulado', 'voided_by' => $employeeId, 'voided_by_name' => (string) ($actor['name'] ?? ''),
          'voided_at' => $now, 'void_reason' => 'Reemplazado por un nuevo aviso de desocupación.',
        ], ['id' => (int) $row['id']]);
      }
      $this->db->insert($this->table(), [
        'contract_id' => $contractId,
        'contrato' => mb_substr(trim((string) ($contract['contrato'] ?? '')), 0, 50),
        'vacate_date' => $parsed->format('Y-m-d'),
        'reason' => $reason,
        'note' => mb_substr($note, 0, 1000),
        'status' => 'activo',
        'created_by' => $employeeId,
        'created_by_name' => mb_substr((string) ($actor['name'] ?? ''), 0, 190),
        'created_at' => $now,
      ]);
      $id = (int) $this->db->lastInsertId();
      if ($owns) {
        $pdo->commit();
      }
    } catch (\Throwable $error) {
      if ($owns && $pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $error;
    }
    return ['id' => $id, 'replaced' => count($previous)];
  }

  /**
   * Anula un aviso activo (la confirmación la pide el panel). Devuelve el aviso como estaba.
   *
   * @param array{employee_id:string,name:string} $actor
   * @return array<string,mixed>
   */
  public function void(int $noticeId, string $reason, array $actor, int $contractId = 0): array
  {
    $reason = trim($reason);
    if ($reason === '') {
      throw new \DomainException('Indica por qué se anula el aviso.');
    }
    if (!(new SchemaInspector($this->db))->tableExists($this->table())) {
      throw new \DomainException('Aviso no encontrado.');
    }
    $notice = $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `id` = ? LIMIT 1", [$noticeId]);
    if (!is_array($notice) || ($contractId > 0 && (int) ($notice['contract_id'] ?? 0) !== $contractId)) {
      throw new \DomainException('Aviso no encontrado en este contrato.');
    }
    if ((string) ($notice['status'] ?? '') !== 'activo') {
      throw new \DomainException('El aviso ya estaba anulado.');
    }
    $this->db->update($this->table(), [
      'status' => 'anulado',
      'voided_by' => trim((string) ($actor['employee_id'] ?? '')),
      'voided_by_name' => mb_substr((string) ($actor['name'] ?? ''), 0, 190),
      'voided_at' => time(),
      'void_reason' => mb_substr($reason, 0, 1000),
    ], ['id' => $noticeId]);
    return $notice;
  }
}
