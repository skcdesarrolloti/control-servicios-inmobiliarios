# Plantillas de WhatsApp de la firma del inventario y del acta de entrega

El panel envía por WhatsApp (además del correo) el enlace para firmar y la copia firmada. Los nombres de las plantillas son
**fijos en el código** (`DeliverySignature::WHATSAPP_INVITATION_TEMPLATE` y `WHATSAPP_SIGNED_TEMPLATE`): no van en el
`.env`. Hasta que Meta las apruebe, el mensaje de WhatsApp falla en la cola y el correo sí llega.

El código de 6 dígitos para firmar no necesita plantilla nueva: usa la de autenticación del acta de satisfacción
(`scm_acta_firma_otp_v1`).

## Por qué Meta la marcaba como Autenticación

Un texto que habla de **código**, **verificación**, **número de documento** o **iniciar sesión** Meta lo clasifica como
Autenticación y rechaza la plantilla si se deja en Utilidad. Por eso el cuerpo solo habla del documento de la entrega y
del enlace para revisarlo y firmarlo (igual que la plantilla aprobada del acta de satisfacción). El código se pide
después, dentro de la página de firma.

## 1. Invitación a firmar

- Nombre exacto: `scm_entrega_firma_v1`.
- Categoría: **Utilidad** (`UTILITY`).
- Idioma: **Español (COL)** (`es_CO`).
- Tipo de variable: **Número**.
- Encabezado: ninguno. Pie de página: `SKC SuCasa Inmobiliaria`. Botones: ninguno.

### Cuerpo para copiar

```text
Hola {{1}}.

Tu proceso de entrega del inmueble {{3}} avanza: ya está disponible el documento {{2}} para que lo revises y lo firmes.

Revísalo con calma y fírmalo únicamente si estás conforme con su contenido.

Revisar y firmar: {{4}}

Este enlace es personal. No lo compartas.
```

| Variable | Qué es | Ejemplo para Meta |
| --- | --- | --- |
| `{{1}}` | Nombre de quien firma | `María Pérez` |
| `{{2}}` | Documento | `Inventario No. 603` |
| `{{3}}` | Código del inmueble | `10670` |
| `{{4}}` | Enlace personal | `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/entrega-firma.php?id=12&token=EJEMPLO_NO_VALIDO` |

## 2. Copia firmada

- Nombre exacto: `scm_entrega_firmada_v1`.
- Categoría, idioma, variables, encabezado, pie y botones: igual que la anterior.

### Cuerpo para copiar

```text
Hola {{1}}.

Confirmamos la firma del documento {{2}} del inmueble {{3}}.

Puedes descargar tu copia aquí: {{4}}

Conserva el documento para tu registro. Este enlace es personal; no lo compartas.
```

| Variable | Qué es | Ejemplo para Meta |
| --- | --- | --- |
| `{{1}}` | Nombre de quien firmó | `María Pérez` |
| `{{2}}` | Documento | `Acta de entrega No. 440` |
| `{{3}}` | Código del inmueble | `10670` |
| `{{4}}` | Enlace para descargar el PDF | `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/entrega-firma.php?id=12&token=EJEMPLO_NO_VALIDO&format=pdf` |

## Cómo crearlas en Meta (paso a paso)

Repite estos pasos para cada plantilla.

1. En **WhatsApp Manager** (la misma cuenta del acta de satisfacción y del pagaré): **Administrar plantillas** ›
   **Crear plantilla**.
2. **Categoría**: **Utilidad**. Nombre exacto. Idioma **Spanish (COL)**. **Continuar**.
3. **Tipo de variable**: Número. **Encabezado**: ninguno.
4. **Cuerpo**: pega el texto de "Cuerpo para copiar" tal cual. No le agregues negritas (`*…*`) ni frases sobre códigos,
   verificación o número de documento.
5. Llena los **ejemplos** de las variables con los de la tabla (el enlace de ejemplo con `EJEMPLO_NO_VALIDO`, nunca uno
   real).
6. **Pie de página**: `SKC SuCasa Inmobiliaria`. **Botones**: ninguno.
7. **Enviar para revisión**. Si Meta vuelve a mostrar "La categoría no coincide", revisa que el cuerpo sea exactamente el
   de arriba.
8. No hay que tocar el `.env`: apenas quede aprobada, el panel la usa.

Si una de las dos ya se había enviado con el texto anterior y Meta la rechazó o la dejó como Autenticación, elimínala en
WhatsApp Manager y créala de nuevo con este texto. Si Meta no deja reutilizar el nombre, avísale a Desarrollo para cambiar
el nombre fijo en el código (por ejemplo `scm_entrega_firma_v2`).

Prueba: envía a firma un documento de prueba a un celular autorizado y confirma que llega el WhatsApp.
