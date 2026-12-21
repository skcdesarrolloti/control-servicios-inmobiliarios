# Encuestas de atención

Cuando se cierra un caso, a quien lo pidió le llega un enlace para contar cómo lo atendieron. Sus respuestas califican al funcionario del caso. Es el mismo sistema del panel comercial, que pregunta a sus clientes de arriendo.

## Probarla y activarla

**Configuración › Módulos › Encuestas de atención** (acción `survey_configure`):

| Estado | Qué hace |
|---|---|
| Apagada | No se le envía a nadie |
| **En prueba** (así nace, con el `id_empleado` 1) | Solo por los casos a cargo de la persona elegida. El aviso de revisión le llega solo a ella, puede ver y revisar sus propias encuestas y se puede repetir con el mismo celular |
| Activa para todos | Por los casos de todo el equipo que se cierren desde que se guarda |

También se configuran hasta dos preguntas propias de Sí o No y cuántas respuestas hacen falta para mostrar la nota de una persona (10 al inicio). El panel comercial tiene su propia activación.

## A quién se le pregunta

| Quién creó el caso | A quién |
|---|---|
| Propietario, arrendatario, copropiedad o cliente (portal o WhatsApp) | A quien lo pidió |
| Un funcionario, por una reparación o mejora | Al arrendatario |
| Un funcionario, por contable y tributaria o certificaciones | Al propietario |
| Un funcionario, por otro tema | A nadie: no se sabe a quién se atendió |

- **Entregas y recibos** de inmuebles: cuando el acta cierra el caso se les pregunta al propietario y al arrendatario, con los datos del contrato. Se encienden aparte en Configuración: en un panel ya configurado, un momento nuevo nace apagado.
- No entran las tareas comerciales ni los casos desistidos o anulados.
- Un caso se encuesta una sola vez, y a la misma persona máximo una vez cada 7 días entre los dos paneles.
- La busca y la envía `bin/queue-worker.php`: unos 10 minutos después del cierre, en horario laboral, por correo y WhatsApp, respetando los bloqueos de la ficha. Solo mira los cierres de los últimos 2 días.
- Si el caso se reabre antes, no se envía.

## Qué pregunta

Cómo califica la atención (de Excelente a Muy mala), si le respondimos a tiempo, si se resolvió lo que necesitaba (en entregas y recibos, si le explicamos con claridad el proceso y los documentos), las preguntas propias y un comentario opcional.

## Métricas › Encuestas de atención (`?tab=encuestas_atencion`)

Pestaña sensible: hasta guardar permisos solo la ven los cargos que los administran. Muestra las respuestas y pasa a **Por revisar** las de nota Mala o Muy mala y las que tienen un «No». **Calificación del equipo** suma las respuestas de los dos paneles.

- Quien atendió el caso no ve la respuesta ni la revisa (salvo en prueba).
- Cada funcionario ve su propio promedio en el menú de su nombre, **Mi calificación**, sin saber quién respondió ni qué escribió. Solo sale a quien ya se le está calificando.
- El aviso a supervisión se marca en **Notificaciones internas › Gestión del caso › Encuesta de atención por revisar**. No dice qué respondieron.

## Plantilla de WhatsApp: `scm_encuesta_atencion_v1`

Categoría **Utilidad**, idioma `es_CO`, sin encabezado, pie `SKC SuCasa Inmobiliaria`, botón con URL dinámica.

```text
Hola *{{1}}.*

Queremos saber cómo fue su atención en el caso *#{{2}}*.

Son preguntas cortas. Sus respuestas llegan al equipo de calidad y no las ve quien le atendió. Responder es voluntario.

*Construimos confianza, protegemos su patrimonio.*
```

Ejemplos: `{{1}}` Luis Prada · `{{2}}` 10245 (en una entrega o un recibo, `10245 (entrega del inmueble)`)

Botón `Responder encuesta`. URL del sitio web `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/encuesta.php?e=`. URL de muestra `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/encuesta.php?e=245.1893456000.ejemplo`.

## En el código

- `src/Surveys/` y `public/assets/css/public-survey.css` son **iguales** en `control-servicios-comerciales`: un cambio se copia tal cual en el otro. La tabla `wp_scm_surveys` es compartida y se crea sola.
- `src/Modules/CaseSurveys/`: a quién se le pregunta, el envío y las pantallas. `HandlesCaseSurveys`, `public/assets/js/admin-surveys.js` y `public/encuesta.php`.

Verificación: `php tests/case-surveys-check.php` (en memoria, sin envíos).
