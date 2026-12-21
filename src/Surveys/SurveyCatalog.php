<?php

declare(strict_types=1);

namespace SCM\Surveys;

/**
 * Encuesta de atención de los dos paneles: en qué momentos se pregunta, a quién y qué.
 *
 * Todo src/Surveys es IGUAL en control-servicios-comerciales y control-servicios-inmobiliarios (comparten la base de datos):
 * un cambio aquí se copia tal cual en el otro. Cada panel solo decide cuándo capturar y por dónde enviar (QualitySurvey en el
 * comercial, CaseSurveys en el inmobiliario).
 */
final class SurveyCatalog
{
  public const PANELS = ['comercial' => 'Comercial', 'inmobiliario' => 'Inmobiliario'];
  public const AUDIENCES = ['cliente' => 'Cliente', 'propietario' => 'Propietario', 'arrendatario' => 'Arrendatario', 'copropiedad' => 'Copropiedad', 'tercero' => 'Tercero'];

  /** Momento => [panel, nombre, a quién se le pregunta]. */
  public const MOMENTS = [
    'cierre' => ['comercial', 'Se cierra una tarea de arriendo', 'Al cliente, también si desistió.'],
    'postergacion' => ['comercial', 'Se posterga una tarea de arriendo', 'Al cliente.'],
    'caso' => ['inmobiliario', 'Se cierra un caso', 'A quien lo pidió: propietario, arrendatario, copropiedad o tercero.'],
    'entrega' => ['inmobiliario', 'Se entrega un inmueble', 'Al propietario y al arrendatario, cuando el acta de entrega cierra el caso.'],
    'recibo' => ['inmobiliario', 'Se recibe un inmueble', 'Al propietario y al arrendatario, cuando el acta de recibo cierra el caso.'],
  ];

  public const SCORE = ['5' => 'Excelente', '4' => 'Buena', '3' => 'Regular', '2' => 'Mala', '1' => 'Muy mala'];
  public const YES_NO = ['si' => 'Sí', 'no' => 'No', 'na' => 'No aplica o no lo recuerdo'];
  public const SOLVED = ['si' => 'Sí', 'parte' => 'En parte', 'no' => 'No'];
  public const OUTCOMES = [
    'skc' => 'Arrendé con SKC SuCasa', 'directo' => 'Arrendé directamente con el propietario', 'otra' => 'Arrendé con otra inmobiliaria', 'externo' => 'Arrendé por otro medio',
    'busca' => 'Sigo buscando', 'pausa' => 'Aplacé la búsqueda', 'desiste' => 'Dejé de buscar', 'desconocido' => 'Prefiero no responder',
  ];
  public const REASONS = [
    'precio' => 'El precio o las condiciones económicas', 'inventario' => 'La ubicación o las características de los inmuebles', 'requisitos' => 'Los documentos o los requisitos',
    'servicio' => 'La atención o el seguimiento', 'personal' => 'Una decisión personal o un cambio de fecha', 'propietario' => 'Una decisión del propietario', 'otro' => 'Otro motivo', 'desconocido' => 'Prefiero no responder',
  ];
  public const INFLUENCE = ['positiva' => 'A favor', 'neutral' => 'No influyó', 'negativa' => 'En contra', 'na' => 'No sé o prefiero no responder'];
  /** Conclusión de quien revisa. */
  public const FINDINGS = ['corroborada' => 'Sí hubo una falla nuestra', 'descartada' => 'No hubo falla', 'inconclusa' => 'No se puede saber'];

  /** Nombre corto de cada pregunta en el panel. */
  public const LABELS = ['nota' => 'Atención', 'respuesta' => 'Respondimos a tiempo', 'resuelto' => 'Se resolvió', 'claridad' => 'Explicamos el proceso', 'resultado' => 'Cómo va su búsqueda', 'pausa' => 'Acordó la pausa', 'motivo' => 'Qué influyó más',
    'opciones' => 'Opciones acordes', 'seguimiento' => 'Estuvimos pendientes', 'influencia' => 'Cómo influyó la atención'];

  public const MAX_EXTRA = 2;

  /**
   * Preguntas de una encuesta: clave => [pregunta, opciones]. La nota y «a tiempo» van en todas, para poder comparar. Los
   * motivos salen en un orden distinto en cada encuesta, para que el primero no gane solo por estar arriba.
   * @param list<string> $extra Las propias del momento (Configuración): van como x0, x1 y se responden Sí o No.
   * @return array<string,array{0:string,1:array<int|string,string>}>
   */
  public static function questions(string $moment, int $seed = 0, array $extra = []): array
  {
    $score = ['nota' => ['¿Cómo califica la atención que recibió?', self::SCORE]];
    $onTime = ['respuesta' => ['¿Le respondimos a tiempo?', self::YES_NO]];
    if ((self::MOMENTS[$moment][0] ?? '') === 'comercial') {
      $last = array_intersect_key(self::REASONS, ['otro' => 1, 'desconocido' => 1]);
      $reasons = array_diff_key(self::REASONS, $last);
      $turn = $seed % count($reasons);
      $questions = $score + ['resultado' => ['¿Cómo va su búsqueda de inmueble?', self::OUTCOMES]]
        + ($moment === 'postergacion' ? ['pausa' => ['¿Acordó con nosotros retomar la búsqueda más adelante?', self::YES_NO]] : [])
        + ['motivo' => ['¿Qué influyó más en su decisión?', array_slice($reasons, $turn, null, true) + array_slice($reasons, 0, $turn, true) + $last]]
        + $onTime
        + ['opciones' => ['¿Le ofrecimos inmuebles acordes con lo que pidió?', self::YES_NO], 'seguimiento' => ['¿Estuvimos pendientes de usted después de enviarle opciones?', self::YES_NO],
          'influencia' => ['¿Cómo influyó nuestra atención en su decisión?', self::INFLUENCE]];
    } elseif (in_array($moment, ['entrega', 'recibo'], true)) {
      $questions = $score + $onTime + ['claridad' => ['¿Le explicamos con claridad el proceso y los documentos?', self::YES_NO]];
    } else {
      $questions = $score + $onTime + ['resuelto' => ['¿Se resolvió lo que necesitaba?', self::SOLVED]];
    }
    foreach (array_slice($extra, 0, self::MAX_EXTRA) as $index => $text) {
      $questions['x' . $index] = [$text, self::YES_NO];
    }
    return $questions;
  }
}
