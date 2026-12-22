<?php

declare(strict_types=1);

namespace SCM\Http\Controller;

use SCM\Core\Auth;
use SCM\Core\Csrf;
use SCM\Core\StaffLogin;

/**
 * Estado de la sesión para scm-session.js (public/sesion.php): dice si sigue abierta y, si se cerró, deja entrar de nuevo desde
 * una ventana sin recargar la página. Los tokens nuevos solo se entregan si la sesión es de quien abrió la página
 * (`persona`, el `_ID` del funcionario): con otra persona, lo que estaba escrito no se puede guardar a nombre de ella.
 */
final class SessionController
{
  /** El de SuCasaControlServiciosInmobiliarios::NONCE_KEY. */
  private const NONCE_KEY = 'scm_nonce';

  public function __construct(private Csrf $csrf, private StaffLogin $login) {}

  /**
   * @param array<string,mixed> $query @param array<string,mixed> $post
   * @return array{0:int,1:array<string,mixed>} Estado HTTP y cuerpo JSON.
   */
  public function handle(string $method, array $query, array $post): array
  {
    if ($method === 'GET') {
      return [200, ['success' => true, 'data' => $this->state(self::text($query, 'persona'))]];
    }
    if ($method !== 'POST') {
      return $this->failure(405, 'Método no permitido.', '');
    }
    $owner = self::text($post, 'persona');
    $user = self::text($post, 'username');
    $retry = $this->login->retryAfter($user);
    if ($retry > 0) {
      return $this->failure(429, StaffLogin::limitMessage($retry), $owner);
    }
    if (!$this->csrf->verify('login', self::text($post, '_csrf_token'))) {
      return $this->failure(422, 'No se pudo comprobar el formulario. Intenta de nuevo.', $owner);
    }
    if (!$this->login->attempt($user, is_string($post['password'] ?? null) ? $post['password'] : '')) {
      return $this->failure(422, 'Usuario o contraseña incorrectos.', $owner);
    }
    $state = $this->state($owner);
    if (!$state['misma']) {
      return $this->failure(409, 'Entraste como ' . Auth::user() . ', pero esta página la abrió otra persona. Entra con ese usuario para continuar.', $owner);
    }
    return [200, ['success' => true, 'data' => $state]];
  }

  /** @return array<string,mixed> */
  private function state(string $owner): array
  {
    $open = Auth::isLoggedIn();
    $same = $open && $owner !== '' && hash_equals((string) Auth::userId(), $owner);
    return ['abierta' => $open, 'misma' => $same] + ($same
      ? ['tokens' => ['panel' => $this->panelToken()]]
      : ['nombre' => $open ? Auth::user() : '', 'csrf' => $this->csrf->token('login')]);
  }

  /**
   * El último token del panel, no uno nuevo: la página pregunta cada 5 minutos y Csrf solo conserva los más recientes, así
   * que crear uno cada vez dejaría sin servir los de las otras pestañas.
   */
  private function panelToken(): string
  {
    $latest = $_SESSION['scm_csrf'][self::NONCE_KEY] ?? '';
    return is_string($latest) && $latest !== '' ? $latest : $this->csrf->token(self::NONCE_KEY);
  }

  /** @return array{0:int,1:array<string,mixed>} */
  private function failure(int $status, string $message, string $owner): array
  {
    return [$status, ['success' => false, 'data' => ['message' => $message] + $this->state($owner)]];
  }

  /** @param array<string,mixed> $input */
  private static function text(array $input, string $key): string
  {
    return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
  }
}
