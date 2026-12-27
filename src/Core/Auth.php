<?php

namespace SCM\Core;

/**
 * Autenticación basada en sesiones PHP.
 * Autentica contra la tabla wp_jet_cct_funcionarios del sistema.
 */
final class Auth
{
  private Database $db;
  private bool $allowLegacyPasswords;

  public function __construct(Database $db, bool $allowLegacyPasswords = false)
  {
    $this->db = $db;
    $this->allowLegacyPasswords = $allowLegacyPasswords;
  }

  /**
   * Intenta autenticar con usuario (user_others_apss) y contraseña (pass_others_apss).
   * Solo funcionarios con activo = 'Si' pueden ingresar.
   */
  public function attempt(string $user, string $pass): bool
  {
    if ($user === '' || $pass === '') {
      return false;
    }

    $table = $this->db->table('jet_cct_funcionarios');
    $row = $this->db->getRow(
      "SELECT `_ID`, `id_empleado`, `nombre`, `rol`, `user_others_apss`, `pass_others_apss`,
              TRIM(COALESCE(`id_cargo`, '')) AS id_cargo
         FROM `{$table}`
        WHERE `user_others_apss` = ?
          AND `activo` = 'Si'
        LIMIT 1",
      [$user]
    );

    if (!is_array($row) || $row === []) {
      return false;
    }

    $storedPass = (string) ($row['pass_others_apss'] ?? '');

    $passwordInfo = password_get_info($storedPass);
    $isHashed = ($passwordInfo['algoName'] ?? 'unknown') !== 'unknown';
    $passwordOk = $isHashed && password_verify($pass, $storedPass);

    if (!$isHashed && $this->allowLegacyPasswords && hash_equals($storedPass, $pass)) {
      $passwordOk = true;
    }

    if (!$passwordOk) {
      return false;
    }

    $this->startSessionFromFuncionario($row, $user);

    return true;
  }

  public function loginByEmployeeId(string $employeeId): bool
  {
    $employeeId = trim($employeeId);
    if ($employeeId === '' || strlen($employeeId) > 80) {
      return false;
    }

    $table = $this->db->table('jet_cct_funcionarios');
    $row = $this->db->getRow(
      "SELECT `_ID`, `id_empleado`, `nombre`, `rol`, `user_others_apss`,
              TRIM(COALESCE(`id_cargo`, '')) AS id_cargo
         FROM `{$table}`
        WHERE `id_empleado` = ?
          AND `activo` = 'Si'
        LIMIT 1",
      [$employeeId]
    );

    if (!is_array($row) || $row === []) {
      return false;
    }

    $this->startSessionFromFuncionario($row, (string) ($row['user_others_apss'] ?? $employeeId));
    return true;
  }

  /** @param array<string,mixed> $row */
  private function startSessionFromFuncionario(array $row, string $login): void
  {
    session_regenerate_id(true);
    // Si entra otra persona, las pestañas que dejó abiertas la anterior ya no pueden guardar a nombre de ella.
    if (!empty($_SESSION['scm_logged_in']) && (int) ($_SESSION['scm_user_id'] ?? 0) !== (int) $row['_ID']) {
      unset($_SESSION['scm_csrf'], $_SESSION['scm_csrf_pool']);
    }
    $_SESSION['scm_logged_in']  = true;
    $_SESSION['scm_user_id']    = (int) $row['_ID'];
    $_SESSION['scm_employee_id'] = trim((string) ($row['id_empleado'] ?? ''));
    $_SESSION['scm_user']       = trim((string) ($row['nombre'] ?? $login));
    $_SESSION['scm_user_login'] = $login;
    $_SESSION['scm_user_rol']   = (string) ($row['rol'] ?? '');
    $_SESSION['scm_user_cargo'] = trim((string) ($row['id_cargo'] ?? ''));
    $_SESSION['scm_user_cargo_nombre'] = $this->resolveCargoName($_SESSION['scm_user_cargo']);
    $_SESSION['scm_last_activity'] = time();
  }

  private function resolveCargoName(string $cargoId): string
  {
    $cargoId = trim($cargoId);
    if ($cargoId === '') {
      return '';
    }
    if (!ctype_digit($cargoId)) {
      return $cargoId;
    }
    try {
      $table = $this->db->table('jet_cct_cargos');
      $cargoName = trim((string) ($this->db->getVar("SELECT TRIM(COALESCE(`nombre_cargo`, '')) FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$cargoId]) ?? ''));
      return $cargoName !== '' ? $cargoName : $cargoId;
    } catch (\Throwable $e) {
      return $cargoId;
    }
  }

  public function logout(): void
  {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
      $params = session_get_cookie_params();
      setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'],
      ]);
    }
    session_destroy();
  }

  public static function isLoggedIn(): bool
  {
    if (empty($_SESSION['scm_logged_in'])) {
      return false;
    }

    $now = time();
    $lastActivity = (int) ($_SESSION['scm_last_activity'] ?? $now);
    $idleTimeout = defined('SCM_SESSION_IDLE_TIMEOUT')
      ? max(14400, (int) SCM_SESSION_IDLE_TIMEOUT)
      : 28800;
    if ($lastActivity > 0 && ($now - $lastActivity) > $idleTimeout) {
      foreach (array_keys($_SESSION) as $key) {
        if (str_starts_with((string) $key, 'scm_')) {
          unset($_SESSION[$key]);
        }
      }
      return false;
    }

    if (!self::employeeStillActive($now)) {
      foreach (array_keys($_SESSION) as $key) {
        if (str_starts_with((string) $key, 'scm_')) {
          unset($_SESSION[$key]);
        }
      }
      return false;
    }

    $_SESSION['scm_last_activity'] = $now;
    return true;
  }

  /**
   * Un funcionario desactivado pierde la sesión en máximo un minuto (se consulta una vez por minuto).
   * Si la base de datos no responde, la sesión sigue: una falla no debe sacar a todo el mundo.
   */
  private static function employeeStillActive(int $now): bool
  {
    $userId = (int) ($_SESSION['scm_user_id'] ?? 0);
    if ($userId <= 0 || $now - (int) ($_SESSION['scm_active_checked_at'] ?? 0) < 60) {
      return true;
    }
    try {
      $db = App::db();
      $row = $db->getRow("SELECT CASE WHEN `activo` = 'Si' THEN 1 ELSE 0 END AS vigente FROM `{$db->table('jet_cct_funcionarios')}` WHERE `_ID` = ? LIMIT 1", [$userId]);
    } catch (\Throwable $error) {
      return true;
    }
    if (is_array($row) && array_key_exists('vigente', $row) && (int) $row['vigente'] !== 1) {
      return false;
    }
    $_SESSION['scm_active_checked_at'] = $now;
    return true;
  }

  /** Devuelve el nombre completo del funcionario autenticado. */
  public static function user(): string
  {
    return (string) ($_SESSION['scm_user'] ?? '');
  }

  /** Devuelve el login (user_others_apss) del funcionario autenticado. */
  public static function userLogin(): string
  {
    return (string) ($_SESSION['scm_user_login'] ?? '');
  }

  /** Devuelve el _ID del funcionario autenticado. */
  public static function userId(): int
  {
    return (int) ($_SESSION['scm_user_id'] ?? 0);
  }

  /** Devuelve el id_empleado real del funcionario autenticado. */
  public static function employeeId(): string
  {
    $employeeId = trim((string) ($_SESSION['scm_employee_id'] ?? ''));
    if ($employeeId !== '') {
      return $employeeId;
    }

    $userId = static::userId();
    if ($userId <= 0) {
      return '';
    }

    try {
      $db = App::db();
      $table = $db->table('jet_cct_funcionarios');
      $row = $db->getRow("SELECT TRIM(COALESCE(`id_empleado`, '')) AS id_empleado FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$userId]);
      $employeeId = trim((string) ($row['id_empleado'] ?? ''));
      if ($employeeId !== '') {
        $_SESSION['scm_employee_id'] = $employeeId;
      }
      return $employeeId;
    } catch (\Throwable $exception) {
      return '';
    }
  }

  /** Devuelve el rol del funcionario autenticado. */
  public static function userRol(): string
  {
    return (string) ($_SESSION['scm_user_rol'] ?? '');
  }

  /** Devuelve el id_cargo del funcionario autenticado. */
  public static function userCargo(): string
  {
    return (string) ($_SESSION['scm_user_cargo'] ?? '');
  }

  /** Devuelve el nombre descriptivo del cargo del funcionario autenticado. */
  public static function userCargoName(): string
  {
    $cached = trim((string) ($_SESSION['scm_user_cargo_nombre'] ?? ''));
    if ($cached !== '') {
      return $cached;
    }

    $cargoId = trim((string) ($_SESSION['scm_user_cargo'] ?? ''));
    if ($cargoId === '') {
      return '';
    }
    if (!ctype_digit($cargoId)) {
      $_SESSION['scm_user_cargo_nombre'] = $cargoId;
      return $cargoId;
    }

    try {
      $db = App::db();
      $table = $db->table('jet_cct_cargos');
      $cargoName = trim((string) ($db->getVar("SELECT TRIM(COALESCE(`nombre_cargo`, '')) FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$cargoId]) ?? ''));
      if ($cargoName !== '') {
        $_SESSION['scm_user_cargo_nombre'] = $cargoName;
        return $cargoName;
      }
    } catch (\Throwable $exception) {
      return $cargoId;
    }

    return $cargoId;
  }

  /** Redirige a login si no está autenticado. */
  public static function requireLogin(string $loginUrl = '/login.php'): void
  {
    if (!static::isLoggedIn()) {
      header('Location: ' . $loginUrl);
      exit;
    }
  }
}
