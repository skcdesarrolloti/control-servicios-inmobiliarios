<?php

declare(strict_types=1);

namespace SCM\Surveys;

use SCM\Core\Database;
use SCM\Support\FileRateLimiter;

/**
 * Página de la encuesta (public/encuesta.php): sin sesión, pensada para el celular y sin JavaScript. El permiso es el enlace
 * firmado, hay límite por IP y se responde una sola vez. Trata de usted. Igual en los dos paneles.
 */
final class SurveyPage
{
  private const INVALID = 'Este enlace venció o no está disponible. Gracias por su interés.';
  private const THANKS = 'Gracias. Su opinión llegó al equipo de calidad.';
  /** Cómo llama cada panel al registro y a quien atendió. */
  private const WORDS = ['comercial' => ['su tarea', 'su consultor/a'], 'inmobiliario' => ['su caso', 'quien le atendió']];

  private const ABOUT = ['entrega' => 'la entrega del inmueble, caso', 'recibo' => 'el recibo del inmueble, caso'];

  private SurveyEngine $engine;

  /** @param \Closure(array<string,mixed>):void $warn Avisa que hay una encuesta por revisar. */
  public function __construct(Database $db, private string $panel, private FileRateLimiter $limiter, private \Closure $warn, private string $css, private string $logo)
  {
    $this->engine = new SurveyEngine($db, $panel);
  }

  /**
   * @param array<string,mixed> $query
   * @param array<string,mixed> $post
   */
  public function handle(array $query, array $post, string $method, string $ip): void
  {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'none'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' https:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
      $this->page(405, null, 'Método no permitido.');
      return;
    }
    if (!$this->limiter->consume('public-survey:' . $ip, 40, 60)) {
      header('Retry-After: 60');
      $this->page(429, null, 'Espere un momento y vuelva a abrir el enlace.');
      return;
    }
    $id = SurveyAccess::verify(is_string($query['e'] ?? null) ? $query['e'] : '');
    $now = time();
    $row = $id > 0 ? $this->engine->open($id, $now) : null;
    if ($row === null) {
      $answered = $id > 0 && $this->engine->isAnswered($id);
      $this->page($answered ? 200 : 403, null, $answered ? self::THANKS : self::INVALID, $answered);
      return;
    }
    if ($method === 'POST') {
      try {
        $result = $this->engine->answer($id, $post, $now);
        if ($result !== null && $result['revisar']) $this->warn($result);
        $this->page(200, null, self::THANKS, true);
      } catch (\InvalidArgumentException $exception) {
        $this->page(422, $row, $exception->getMessage(), false, $post);
      }
      return;
    }
    $this->page(200, $row, '');
  }

  /** Un fallo del aviso no afecta la respuesta. @param array<string,mixed> $row */
  private function warn(array $row): void
  {
    try {
      ($this->warn)($row);
    } catch (\Throwable $exception) {
      error_log('[encuesta:aviso] ' . $exception->getMessage());
    }
  }

  /**
   * @param array<string,mixed>|null $row null: solo el mensaje (gracias, vencida…)
   * @param array<string,mixed> $values Lo que ya había marcado, si faltó algo.
   */
  private function page(int $status, ?array $row, string $message, bool $done = false, array $values = []): void
  {
    http_response_code($status);
    $e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
      . '<title>¿Cómo fue su atención? · SKC SuCasa Inmobiliaria</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
      . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&amp;display=swap"><link rel="stylesheet" href="' . $e($this->css) . '"></head><body>'
      . '<header class="sv-top">' . (str_starts_with($this->logo, 'https://') ? '<img src="' . $e($this->logo) . '" alt="">' : '') . '<span>SKC SuCasa Inmobiliaria</span></header><main class="sv-wrap">';
    if ($row === null) {
      echo '<section class="sv-card sv-done"><span class="sv-mark' . ($done ? '' : ' is-off') . '" aria-hidden="true">' . ($done ? '✓' : '!') . '</span><h1>' . ($done ? '¡Recibido!' : 'Encuesta no disponible') . '</h1><p role="status">' . $e($message) . '</p></section></main></body></html>';
      return;
    }
    [$record, $who] = self::WORDS[$this->panel];
    $record = self::ABOUT[(string) $row['momento']] ?? $record;
    $html = '<h1>¿Cómo fue su atención?</h1><p class="sv-lead">Son preguntas cortas sobre ' . $record . ' <strong>#' . $e($row['numero']) . '</strong>. Sus respuestas llegan al equipo de calidad y no las ve ' . $who . '. Responder es voluntario y no cambia su trámite.</p>'
      . ($message !== '' ? '<p class="sv-error" role="alert">' . $e($message) . '</p>' : '') . '<form method="post">';
    foreach (SurveyEngine::questionsOf($row) as $key => [$question, $options]) {
      $html .= '<fieldset class="sv-card"><legend>' . $e($question) . '</legend><div class="sv-options' . (count($options) <= 5 ? ' is-short' : '') . '">';
      foreach ($options as $value => $label) {
        $html .= '<label><input type="radio" name="' . $key . '" value="' . $e($value) . '" required' . (($values[$key] ?? '') === (string) $value ? ' checked' : '') . '><span>' . $e($label) . '</span></label>';
      }
      $html .= '</div></fieldset>';
    }
    echo $html . '<label class="sv-card sv-comment"><span>¿Quiere contarnos algo más? <small>(opcional)</small></span><textarea name="comentario" rows="4" maxlength="' . SurveyEngine::MAX_COMMENT . '">' . $e(is_string($values['comentario'] ?? null) ? $values['comentario'] : '') . '</textarea></label>'
      . '<button type="submit">Enviar mi opinión</button></form></main></body></html>';
  }
}
