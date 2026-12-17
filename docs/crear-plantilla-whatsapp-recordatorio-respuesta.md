# Crear la plantilla de WhatsApp del recordatorio por falta de respuesta

Se usa en los recordatorios automáticos que se reenvían cada N días hábiles a quien no ha respondido:

- comunicaciones de Casos jurídicos;
- cotizaciones de mantenimiento;
- constancias preventivas por no autorización.

Ver `docs/recordatorios-sin-respuesta.md`.

Mientras Meta no la apruebe, el WhatsApp del recordatorio quedará **Fallido** en la cola. El correo sale igual.

## Pasos en Meta

1. Entra a Meta Business Suite: **Administrador de WhatsApp → Plantillas de mensajes → Crear plantilla**. Elige la misma cuenta de WhatsApp que usa el panel.
2. Completa los datos generales:
   - Categoría: **Utilidad** (`UTILITY`).
   - Nombre exacto: `scm_recordatorio_respuesta_v1`.
   - Idioma: **Español (Colombia)** (`es_CO`).
   - Tipo de variables: **Número** (`{{1}}`, `{{2}}`…).
3. Encabezado: ninguno.
4. Cuerpo: pega el texto de abajo tal cual.
5. Pie de página: `SKC SuCasa Inmobiliaria`.
6. Botón:
   - Tipo: **Visitar sitio web**, con URL **dinámica**.
   - Texto: `Ver y responder`.
   - URL: `https://sucasainmobiliaria.com.co/{{1}}`.
   - Ejemplo: `https://sucasainmobiliaria.com.co/cotizacion-mantenimiento.php?numero=1234&expires=1893456000&sig=ejemplo`.
7. Llena los ejemplos de las variables con la tabla de abajo y envía la plantilla a revisión.
8. Espera a que quede **Activa**. Desde ese momento los recordatorios también salen por WhatsApp.

## Cuerpo para copiar

```text
Hola {{1}}.

SKC SuCasa Inmobiliaria te recuerda que seguimos esperando tu respuesta sobre {{2}}, que te enviamos el {{3}}.

Puedes consultarla y responder desde el botón. Si ya respondiste, por favor omite este mensaje.

Atentamente,
{{4}}
```

## Ejemplos de variables

| Variable | Contenido | Ejemplo |
| --- | --- | --- |
| 1 | Nombre de quien debe responder | María Pérez |
| 2 | Qué está pendiente y su referencia | la cotización de mantenimiento #1234 (caso #5678) |
| 3 | Fecha del envío original | 10 de diciembre de 2026 |
| 4 | Firma de quien envió el original | Royner Guardo - Asistente de Desarrollo TI - Cel. 3015232054 |

El botón lleva a la página donde la persona puede responder:

- la comunicación, con su botón **Responder**;
- la cotización, para aprobarla o desaprobarla;
- el caso, en las constancias preventivas.

La definición completa está en `docs/whatsapp-recordatorio-respuesta-template.json`.
