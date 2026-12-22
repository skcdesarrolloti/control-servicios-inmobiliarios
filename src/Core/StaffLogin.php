<?php

declare(strict_types=1);

namespace SCM\Core;

use SCM\Support\FileRateLimiter;

/**
 * Entrada con usuario y contraseña con su límite de intentos: la misma para login.php y para la ventana de sesión cerrada
 * (SessionController), así los intentos se cuentan juntos.
 */
final class StaffLogin
{
  private const WINDOW = 900;
  private const MAX_BY_IP = 30;
  private const MAX_BY_USER = 10;

  public function __construct(private Auth $auth, private FileRateLimiter $limiter, private string $ip) {}

  /** Segundos que faltan para poder intentar de nuevo; 0 si se puede. */
  public function retryAfter(string $user): int
  {
    return max(
      $this->limiter->retryAfter($this->ipKey(), self::MAX_BY_IP, self::WINDOW),
      $this->limiter->retryAfter($this->userKey($user), self::MAX_BY_USER, self::WINDOW)
    );
  }

  public static function limitMessage(int $seconds): string
  {
    $minutes = max(1, (int) ceil($seconds / 60));
    return sprintf('Demasiados intentos fallidos. Intenta nuevamente en %d %s.', $minutes, $minutes === 1 ? 'minuto' : 'minutos');
  }

  /** Inicia la sesión; si no se pudo, cuenta el intento. El límite se revisa antes con retryAfter(). */
  public function attempt(string $user, string $pass): bool
  {
    if ($this->auth->attempt($user, $pass)) {
      $this->limiter->clear($this->ipKey());
      $this->limiter->clear($this->userKey($user));
      return true;
    }
    $this->limiter->consume($this->ipKey(), self::MAX_BY_IP, self::WINDOW);
    $this->limiter->consume($this->userKey($user), self::MAX_BY_USER, self::WINDOW);
    return false;
  }

  private function ipKey(): string
  {
    return 'login-v2-ip|' . $this->ip;
  }

  private function userKey(string $user): string
  {
    return 'login-v2-user|' . $this->ip . '|' . strtolower($user);
  }
}
