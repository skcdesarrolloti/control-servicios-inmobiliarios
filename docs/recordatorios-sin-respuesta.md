# Recordatorios por falta de respuesta

Funcionan como los de las plataformas de firma electrónica. Mientras alguien no responda, se le reenvía un aviso cada N días hábiles, con copia a los funcionarios elegidos. Se detienen solos cuando responde.

## Dónde se programan

| Pendiente | Dónde | A quién le llega | Se da por respondido cuando |
| --- | --- | --- | --- |
| Comunicación de un caso jurídico | Nueva comunicación › **Recordatorio si no responde**, o en la comunicación enviada › **Recordatorios** | Cada destinatario "Para" (un recordatorio por persona) | Responde con el botón **Responder** del enlace, alguien registra su respuesta marcando "Detener recordatorios" o se cierra el caso |
| Cotización de mantenimiento enviada | Tarjeta de la cotización y popup del caso › **Recordatorio si no responde** | El destinatario de la cotización (quien aprueba) | La cotización deja de estar "Esperando respuesta": aprobada o desaprobada por el enlace, el panel o una cotización nueva. También si se cierra el caso |
| Constancia preventiva por no autorización | Recuadro "Constancias preventivas" del caso, después de la primera constancia | El arrendatario | Se registra la revisión preventiva, el caso sale de "En espera de respuesta" o se cierra |

En cada recordatorio se elige:

- cada cuántos días hábiles (3 por defecto, máximo 15);
- cuántos recordatorios como máximo (3 por defecto, hasta 10);
- los canales (correo y WhatsApp);
- los funcionarios en copia.

Las copias propuestas salen de **Notificaciones internas › Gestión del caso › Recordatorios por falta de respuesta**.

## Cómo se envían

- **Cron.** El cron existente de `bin/send-daily-task-reminder.php` (cada 15 minutos) llama a `processFollowupReminders()`; `bin/queue-worker.php` también. No hay que crear otro cron.
- **Horario.** Solo envía en días hábiles de Colombia (sin domingos ni festivos), entre las 9:00 a. m. y las 6:00 p. m.
- **Primer envío.** Sale N días hábiles después del envío original. Si esa fecha ya pasó, sale en la siguiente ejecución.
- **Verificación previa.** Antes de cada envío se pregunta al origen si todavía se espera respuesta. Así no se le recuerda a quien ya respondió, aunque nadie lo haya detenido a mano.
- **Por la cola compartida.** Todo sale por `shared-notifications`. El correo va a quien debe responder, con las copias en CC. Las respuestas por correo llegan a quien envió el original (Reply-To).
- **WhatsApp.** Usa la plantilla `scm_recordatorio_respuesta_v1`; ver `docs/crear-plantilla-whatsapp-recordatorio-respuesta.md`.
- **Sin duplicados.** Cada envío lleva su `dedupe_key` (`followup:{id}:{número}`), así que dos ejecuciones del cron no duplican.
- **Al agotarse.** Cuando se envía el último recordatorio sin respuesta, queda "Sin respuesta". Quien lo programó y las copias reciben un correo para gestionarlo por otra vía.

## Detener a mano

En el popup del recordatorio hay dos acciones:

- **Ya respondió**: para cuando contestó por teléfono o en persona.
- **Detener recordatorio**: pide el motivo.

Las dos quedan en la bitácora del recordatorio y en el historial del caso. **Cambiar frecuencia o copias** reprograma el recordatorio sin perder los envíos ya hechos.

Permiso: **Permisos por cargo › Acciones del caso › Programar y detener recordatorios por falta de respuesta** (`followup_reminder_manage`).

## Botón Responder de la comunicación

`public/comunicacion-caso.php` muestra un formulario **Responder**, que publica en `public/comunicacion-caso-respuesta.php`. Esa página exige la misma firma con vencimiento del enlace.

Al responder:

- La respuesta queda en la línea de tiempo del caso como "Respuesta recibida", con canal "Enlace de la comunicación".
- Se detiene el recordatorio de esa persona.
- Se avisa por correo a quien envió la comunicación, con copia a los funcionarios del recordatorio.

Límites: 5.000 caracteres por respuesta y 5 respuestas por destinatario cada 24 horas. Por ahora no admite adjuntos.

## Datos

Las tablas son propias y se crean solas:

- `scm_followup_reminders`: una fila por persona y pendiente, con `source` (`legal`, `cotizacion`, `preventiva`) y `source_key`.
- `scm_followup_reminder_log`: la bitácora.

Estados: `activo`, `respondido`, `detenido`, `agotado` (sin respuesta) y `cerrado`.

Para sumar otro pendiente, implementar `FollowupReminderSource` (`check`, `link`, `record`) y registrarlo en `HandlesFollowupReminders::followupReminderSources()`.

## Verificación

`php tests/followup-reminders-check.php` prueba las reglas con SQLite y una cola simulada:

- días hábiles;
- programación y reprogramación;
- horario;
- verificación previa;
- copias;
- agotamiento;
- respuesta desde el enlace.
