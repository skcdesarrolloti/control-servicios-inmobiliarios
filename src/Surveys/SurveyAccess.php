<?php

declare(strict_types=1);

namespace SCM\Surveys;

/**
 * Enlace firmado de la encuesta (public/encuesta.php), con su propio dominio de firma y vencimiento. Solo se le envía a quien
 * responde: el panel nunca lo muestra, para que nadie del equipo pueda responder por él. Igual en los dos paneles.
 */
final class SurveyAccess
{
  public static function reference(int $id, int $expires): string
  {
    if ($id < 1) {
      throw new \InvalidArgumentException('Encuesta inválida.');
    }
    return $id . '.' . $expires . '.' . self::signature($id, $expires);
  }

  /** Número de la encuesta si el enlace es auténtico y está vigente; 0 si no. */
  public static function verify(string $reference): int
  {
    if (preg_match('/^([1-9][0-9]{0,17})\.([0-9]{10})\.([a-f0-9]{64})$/D', $reference, $parts) !== 1) {
      return 0;
    }
    $id = (int) $parts[1];
    $expires = (int) $parts[2];
    return $expires > time() && hash_equals(self::signature($id, $expires), $parts[3]) ? $id : 0;
  }

  private static function signature(int $id, int $expires): string
  {
    return hash_hmac('sha256', 'survey_v2|' . $id . '|' . $expires, (string) SCM_APP_SECRET);
  }
}
