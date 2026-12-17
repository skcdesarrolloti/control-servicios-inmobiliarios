# Plantillas de WhatsApp de la firma del inventario y del acta de entrega

Son opcionales: sin ellas, el enlace para firmar y la copia firmada llegan por **correo**. Con ellas aprobadas y
configuradas, el formulario **Enviar a firma** del caso muestra también la casilla **WhatsApp**.

El código de 6 dígitos para firmar no necesita plantilla nueva: usa la de autenticación del acta de satisfacción
(`scm_acta_firma_otp_v1`).

## 1. Invitación a firmar

Le llega a quien recibe el inmueble cuando el funcionario lo envía (o reenvía) a firma.

- Nombre exacto: `scm_entrega_firma_v1`.
- Categoría: **Utilidad** (`UTILITY`).
- Idioma: **Español (Colombia)** (`es_CO`).
- Variables: **numéricas**.
- Encabezado: ninguno.
- Pie de página: `SKC SuCasa Inmobiliaria`.
- Botones: ninguno (el enlace va dentro del texto).

### Cuerpo para copiar

```text
Hola {{1}}.

Te enviamos {{2}} del inmueble {{3}} para que lo revises y lo firmes electrónicamente.

Firma únicamente si estás de acuerdo con su contenido. Para firmar necesitarás tu nombre, tu número de documento y un código que te enviaremos al abrir el enlace.

Revisar y firmar: {{4}}

Este enlace es personal. No lo compartas.
```

### Ejemplos de las variables (los pide Meta)

| Variable | Qué es | Ejemplo |
| --- | --- | --- |
| `{{1}}` | Nombre de quien firma | `María Pérez` |
| `{{2}}` | Documento | `el inventario No. 603` |
| `{{3}}` | Código del inmueble | `10670` |
| `{{4}}` | Enlace personal | `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/entrega-firma.php?id=12&token=EJEMPLO_NO_VALIDO` |

## 2. Copia firmada

Le llega a quien firmó, apenas firma.

- Nombre exacto: `scm_entrega_firmada_v1`.
- Categoría, idioma, variables, encabezado, pie y botones: igual que la anterior.

### Cuerpo para copiar

```text
Hola {{1}}.

Confirmamos que firmaste {{2}} del inmueble {{3}}.

Descarga tu copia firmada aquí: {{4}}

Conserva el documento para tu registro. Este enlace es personal; no lo compartas.
```

### Ejemplos de las variables

| Variable | Qué es | Ejemplo |
| --- | --- | --- |
| `{{1}}` | Nombre de quien firmó | `María Pérez` |
| `{{2}}` | Documento | `el acta de entrega No. 440` |
| `{{3}}` | Código del inmueble | `10670` |
| `{{4}}` | Enlace para descargar el PDF | `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/entrega-firma.php?id=12&token=EJEMPLO_NO_VALIDO&format=pdf` |

## Cómo crearlas en Meta (paso a paso)

Repite estos pasos para cada una de las dos plantillas.

1. Entra a **Meta Business Suite** (business.facebook.com) con la cuenta de la empresa y abre **WhatsApp Manager**
   (Configuración del negocio › Cuentas › Cuentas de WhatsApp › la cuenta de SuCasa › **WhatsApp Manager**). Debe ser la
   misma cuenta que usan las plantillas del acta de satisfacción y del pagaré.
2. En el menú de la izquierda: **Administrar plantillas** (Message templates) › **Crear plantilla**.
3. **Categoría**: elige **Utilidad**. No elijas Marketing.
4. **Nombre**: escribe el nombre exacto (`scm_entrega_firma_v1` o `scm_entrega_firmada_v1`), en minúsculas y con guiones
   bajos.
5. **Idioma**: **Español (COL)**. Si solo aparece "Español", elígelo y anota el código que muestra Meta: si no es `es_CO`,
   hay que configurarlo (último paso).
6. Pulsa **Continuar**.
7. **Encabezado**: déjalo en **Ninguno**.
8. **Cuerpo**: pega el texto de "Cuerpo para copiar" tal cual, con las variables `{{1}}` a `{{4}}` (si Meta pregunta el
   tipo de variable, elige **Número**).
9. Debajo del cuerpo aparecen los campos de **ejemplo** de cada variable: llénalos con los ejemplos de la tabla. Usa el
   enlace de ejemplo con `EJEMPLO_NO_VALIDO`, nunca un enlace real.
10. **Pie de página**: `SKC SuCasa Inmobiliaria`.
11. **Botones**: ninguno.
12. Pulsa **Enviar** (Submit). Meta la revisa; normalmente tarda de minutos a unas horas. El estado debe quedar en
    **Activa – Calidad pendiente** o **Aprobada**.
13. Cuando las dos estén aprobadas, agrega al `.env` del servidor de este panel (`control-servicios-inmobiliarios`):

    ```dotenv
    SCM_ENTREGA_WHATSAPP_INVITATION_TEMPLATE=scm_entrega_firma_v1
    SCM_ENTREGA_WHATSAPP_SIGNED_TEMPLATE=scm_entrega_firmada_v1
    ```

    Si Meta las aprobó con otro idioma distinto de `es_CO`, el idioma se toma de `SCM_ACTA_WHATSAPP_LANGUAGE`, que es el
    mismo de las plantillas del acta de satisfacción: deben coincidir.
14. Prueba: envía a firma un documento de prueba marcando **WhatsApp** a un celular autorizado y confirma que llega.

Si Meta rechaza una plantilla, no se envía por otra: el enlace sigue saliendo por correo y el intento queda en la cola.
