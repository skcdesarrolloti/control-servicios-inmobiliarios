# Plantilla de WhatsApp: firma del recibo

El acta de la revisión antes de la desocupación y el acta de recibo se envían a firma al arrendatario que entrega el
inmueble (o a su delegado) por correo y WhatsApp (docs/recibo-inmueble-nativo.md). El WhatsApp de la invitación usa su
propia plantilla, porque la de la entrega dice «Tu proceso de entrega…». La copia firmada usa la misma de la entrega
(`scm_entrega_firmada_v1`), que no nombra el proceso. El nombre está fijo en el código
(`DeliverySignature::WHATSAPP_RECEIPT_INVITATION_TEMPLATE`): no va en el `.env`.

## Invitación a firmar

- Nombre exacto: `scm_recibo_firma_v1`.
- Categoría: **Utilidad** (`UTILITY`).
- Idioma: **Español (COL)** (`es_CO`).
- Tipo de variable: **Número**.
- Encabezado: ninguno. Pie de página: `SKC SuCasa Inmobiliaria`. Botones: ninguno.

### Cuerpo para copiar

```text
Hola {{1}}.

Tu proceso de recibo del inmueble {{3}} avanza: ya está disponible el documento {{2}} para que lo revises y lo firmes.

Revísalo con calma y fírmalo únicamente si estás conforme con su contenido.

Revisar y firmar: {{4}}

Este enlace es personal. No lo compartas.
```

| Variable | Qué es | Ejemplo para Meta |
| --- | --- | --- |
| `{{1}}` | Nombre de quien firma | `María Pérez` |
| `{{2}}` | Documento | `Acta de recibo No. 211` |
| `{{3}}` | Código del inmueble | `10670` |
| `{{4}}` | Enlace personal | `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/entrega-firma.php?id=12&token=EJEMPLO_NO_VALIDO` |

La definición para la API está en `whatsapp-recibo-firma-template.json`.

## Cómo crearla en Meta (paso a paso)

1. En **WhatsApp Manager** (la misma cuenta de la firma de entregas): **Administrar plantillas** › **Crear plantilla**.
2. **Categoría**: **Utilidad**. Nombre exacto `scm_recibo_firma_v1`. Idioma **Spanish (COL)**. **Continuar**.
3. **Tipo de variable**: Número. **Encabezado**: ninguno.
4. **Cuerpo**: pega el texto de "Cuerpo para copiar" tal cual. No le agregues negritas ni frases sobre códigos o
   verificación (Meta la pasaría a Autenticación).
5. Llena los **ejemplos** de las variables con los de la tabla (el enlace de ejemplo con `EJEMPLO_NO_VALIDO`).
6. **Pie de página**: `SKC SuCasa Inmobiliaria`. Sin botones.
7. **Enviar** y esperar la aprobación (suele tardar minutos). Si Meta la reclasifica como Marketing o Autenticación,
   revisa que el cuerpo sea idéntico al de arriba y vuelve a enviarla.

Mientras no esté aprobada, la invitación por WhatsApp no sale; por correo sí. El código de 6 dígitos y la copia firmada
usan las plantillas que ya están aprobadas.
