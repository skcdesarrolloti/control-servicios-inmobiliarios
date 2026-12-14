# Firma del inventario y del acta de entrega por eSignatures

Reemplaza los JetForm **Enviar inventario** y **Añadir acta de entrega** y sus escenarios de Make
(`hook.us1.make.com/o4vkog…` y `hook.us1.make.com/z6o93j…`). Todo se hace desde el caso de entrega.

## Qué se va a poder hacer desde el caso

| Inventario | Acta de entrega |
| --- | --- |
| **Enviar a firma** (inventario ya guardado) | **Crear acta** (formulario nativo con borrador automático) |
| **Editar firmante** (nombre, documento, correo, celular) | **Editar acta** |
| **Reenviar** (si se editó el inventario o el firmante) | **Enviar a firma** / **Editar firmante** / **Reenviar** |
| Estado: No enviado · Enviado · Firmado (con PDF) · Anulado | igual |

- **Editar firmante** cambia el firmante en el mismo contrato de eSignatures (`POST contracts/{id}/signers/{signer}`)
  y le reenvía el enlace si cambió su correo o celular.
- **Reenviar** después de editar el inventario o el acta crea un contrato nuevo y anula el anterior (primero se crea el
  nuevo, así el documento nunca queda sin contrato). Si ya está firmado por todos, no se deja reenviar.
- Al firmar, eSignatures avisa: el registro queda **Firmado** con su PDF guardado.

## eSignatures: misma cuenta, mismo token

- Mismo `ESIGNATURES_TOKEN` que el panel comercial, en el `.env` de este panel (más `ESIGNATURES_TEST=false`).
  También van `ESIGNATURES_TEMPLATE_INVENTARIO` y `ESIGNATURES_TEMPLATE_ACTA` (ids de las plantillas nuevas).
- eSignatures tiene **un solo webhook** por cuenta y hoy apunta al panel comercial
  (`dashboard-comercial/public/esignatures-webhook.php`), que solo conoce mandatos. Se cambia para que, si el contrato
  no es de un mandato y su `metadata` empieza por `inventario:` o `acta:`, reenvíe el mismo aviso (con su firma
  `X-Signature-SHA256`) a `control-servicios-inmobiliarios/public/esignatures-webhook.php`. No hay que tocar nada en
  eSignatures.
- Columnas nuevas (con `bin/cct-add-fields.php`) en `inventario` y `actas_de_entrega`: `id_esignatures`,
  `estado_firma`, `pdf_firmado`, `fecha_firma`, `firmante_nombre`, `firmante_documento`, `firmante_correo`,
  `firmante_celular`.

## Inventario: escrito en el documento, sin imágenes

El inventario va escrito dentro del documento de eSignatures: cada espacio con su tabla (Elemento · Cantidad · Material ·
Estado · Observaciones) y, si es amoblado, su tabla de muebles y enseres; también los linderos. Se arma en el servidor con
los mismos datos del documento nativo (`InventoryPublicView`) y se envía como Markdown en `{{tabla_inventario}}` y
`{{linderos}}`. No lleva imágenes: `{{link}}` lleva a la vista pública del inventario en el panel, firmada
(`inventario.php?numero=…&expires=…&sig=…`), y `{{link-registro}}` al registro fotográfico.

## Fecha y hora de entrega (hora de Colombia)

El acta pide **fecha y hora de entrega** (campo `datetime-local`, por defecto la hora actual) y la guarda como
timestamp real en hora de Colombia (`SCM\\Modules\\DeliveryAct\\DeliveryDate`) en el acta, el contrato y su
inventario; al editar el acta se actualizan los tres. En los documentos de firma sale como
"13 de diciembre de 2026, 3:45 p. m.". Las actas del formulario de WordPress guardaban solo el día (medianoche UTC):
se muestran sin hora y sin correrse al día anterior.

## Acta de entrega nativa

Formulario en popup del caso con los campos del JetForm (glosarios 175, 1011, 1003 y 853): fecha de entrega,
parqueadero, depósito, arrendatario, delegado, observaciones, servicios (NIC/póliza, medidor, lectura inicial, fecha de
corte), acuerdos precontractuales y transporte. Viene lleno con lo del contrato y del inventario. Al guardar hace lo que
hacía el JetForm, sin el hook `entregar-inmueble`:

1. Acta en `actas_de_entrega`; historial del caso y del inmueble; contrato `Entregado` con sus datos.
2. Caso: `estado = Cerrado`, `estado_administrativo = Entregado`, `estado_acta_entrega = Si` (regla del flujo);
   caso del cliente (si hay) `Entregado`/`Cerrado`.
3. Inmueble `Arrendado` (CCT y ficha de WordPress) y despublicación "Arrendado por nosotros".
4. Estudio de aseguradora `estado_contrato = Entregado`.
5. Reporte administrativo (antes `reporte-administrativos-unificado`, tipo `entrega`) si el caso tiene menos de 2.
6. Puntos PPH (`asignar-puntos-efectivo-cliente`) si el contrato tiene club PPH y `bandera = No`.
7. Meses del contrato (`crear-meses-contratos`): `mes_revision_servicios` (+3 meses) y `mes_preventiva` (+1 año).
8. Correo al propietario (en cola) y aviso interno por **Notificaciones internas** (en lugar de la lista fija de copias).

## Tablas dinámicas

El panel arma las tablas solo con lo que aplica (sin filas "No aplica"), en Markdown:

- `{{datos}}`: fecha (y hora en el acta), contrato, inmueble, tipo de inmueble, destinación, barrio, dirección,
  categoría y tipo de inventario (solo inventario), depósito, parqueadero (sus filas solo si tiene), arrendatario,
  delegado (sus filas solo si hay) y arrendador. Barrio, destinación y tipo salen del registro o, si no los tiene, del
  inmueble, el contrato o el caso (`deliverySignatureExtra`).
- `{{servicios}}`: solo los servicios con datos (NIC/póliza/contrato, medidor; en el acta también lectura inicial y fecha
  de corte).
- `{{acuerdos}}`: solo los acuerdos escritos; si no hay, "Ninguno".

Se siguen enviando los campos sueltos de las plantillas viejas (`{{contrato}}`, `{{luz}}`…), que solo se usan si la
plantilla los tiene.

## Plantillas en eSignatures (editadas el 13/12/2026)

- **Inventario** (`1ec80a35…`): 1) `{{datos}}`; 2) enlaces, `2.2) Linderos` → `{{linderos}}` y
  `2.3) Inventario del inmueble` → `{{tabla_inventario}}`; 3) `{{observaciones}}`; 4) `{{servicios}}`;
  5) `{{acuerdos}}`; declaración para arrendatario o delegado; arrendador `SKC SuCasa Inmobiliaria`.
- **Acta** (`4aee1926…`): 1) `{{datos}}`; 2) `{{servicios}}` y la nota de fechas de corte; 3) observaciones;
  4) garantía de servicios; 5) documentos (5.1 registro, 5.2 inventario); 6) `{{acuerdos}}`. Se corrigió la numeración
  repetida.
- Cada campo de tabla va solo en su línea y sin negrita.

## Decisiones tomadas

- **Firmantes**: primero el arrendatario, o el delegado si el documento tiene delegado (se puede editar: rol, nombre,
  documento, correo, celular). Después, con firma automática, **el funcionario que lo envía** (su correo es el del
  panel; si no es usuario de eSignatures el contrato se crea sin dueño y se anota en el log).
- **Plantillas nuevas** (ids por defecto en `DeliverySignature::DOCS`, se pueden cambiar con
  `ESIGNATURES_TEMPLATE_INVENTARIO` / `ESIGNATURES_TEMPLATE_ACTA`): inventario `1ec80a35-5183-4790-87ee-70663ee58e98`,
  acta `4aee1926-e49c-47c9-b0de-acdd3a46b2cc`. Solo se envían los campos que la plantilla tiene.
- **Cobro del acta**: reporte administrativo categoría **Entrega**, solo si el caso tiene menos de 2 reportes (como el
  hook `reporte-administrativos-unificado`). Tarifa: la misma base del inventario (`InventoryBilling::fee`: salario /
  días de trabajo × porcentaje) sin duplicar, más transporte opcional (`valor_transporte` × 2). *Supuesto: ajustar si
  la tarifa de la entrega es otra.*

## Acta de entrega nativa (`HandlesDeliveryActActions`)

Botón **Crear acta de entrega / Gestionar acta de entrega** en los casos de entrega (permiso `inventory_manage`). Sigue
visible con el caso cerrado si ya hay acta, igual que el del inventario, para poder enviarla o reenviarla a firma.

Al crear (en una transacción), como hacía el JetForm y sus hooks:

- acta con `cct_author_id` = `id_empleado` real, arrendador `SKC SuCasa Inmobiliaria`, vínculos a inventario y revisión;
- contrato **Entregado** con los datos del acta (servicios, parqueadero, depósito, delegado, acuerdos) e `id_acta_entrega`;
- caso **Cerrado** · `estado_administrativo` **Entregado** · `estado_acta_entrega` Si (regla del flujo de entrega);
  caso del cliente (`id_ticket_cliente`) Entregado y cerrado, con su historial;
- inmueble Arrendado (CCT y ficha de WordPress: entregas +1, actualizaciones +1, servicios, parqueadero…), registro en
  despublicaciones, historial del inmueble, estudio de aseguradora Entregado;
- reporte de la entrega (arriba);
- **Club PPH** (`ClubPphPoints`, hook `asignar-puntos-efectivo-cliente`): puntos del referidor, membresía, historial,
  fondo solidario. Corrige el error del hook original, que no sumaba el fondo porque no leía el `_ID` de la tabla de
  parámetros. Si faltan los parámetros del club, la entrega sigue y se avisa;
- **Meses del contrato** (`ContractMonths`, hook `crear-meses-contratos`): `mes_revision_servicios` (+3 meses) y
  `mes_preventiva` (+1 año) desde la fecha de entrega.

Después se encolan el aviso interno **Acta de entrega registrada** (Notificaciones internas › Entregas) y el correo al
propietario (inmueble entregado, con revisión, inventario, registro fotográfico y portal). Editar el acta actualiza el
contrato y los meses, avisa con **Acta de entrega editada** y, si ya estaba enviada a firma, marca que hay que reenviarla.
El hook `entregar-inmueble` ya no existe y no se portó.

## Puesta en marcha

1. En el `.env` de este panel: `ESIGNATURES_TOKEN` (el mismo del panel comercial) y `ESIGNATURES_TEST=false`
   (o `true` para pruebas).
2. Columnas de firma: `php bin/add-delivery-signature-fields.php` (muestra el plan) y luego con `--aplicar`.
   Pestañas: `--pestana-inventario=` (por defecto la de complementarios) y `--pestana-acta=` (por defecto sin pestaña).
3. El webhook de la cuenta de eSignatures debe ser el del panel comercial (`dashboard-comercial/public/esignatures-webhook.php`,
   no el de WordPress). En su `.env`: `INMOBILIARIO_URL` con la URL pública de este panel, para reenviar los avisos del
   webhook (`/esignatures-webhook.php`).
4. Configuración › Notificaciones internas › Entregas: funcionarios para **Acta de entrega registrada** y **editada**.

## Pruebas

`php tests/delivery-signature-check.php`: documento del inventario y del acta, envío, reenvío, editar firmante, webhook,
puntos PPH, meses, validaciones y la creación completa del acta sobre SQLite.

## Vista nativa del acta

`acta-entrega.php?numero=ID` (`SCM\Modules\DeliveryAct\DeliveryActPublicView`) reemplaza la página `acta-de-entrega/` de
WordPress en el botón **Ver** del caso, los anexos y la documentación del contrato, el historial y la línea de tiempo de
Entrega, y en los correos (botón **Ver acta de entrega**). Con sesión abre directo; sin sesión exige enlace firmado
(`expires` + `sig`, cinco años como el del inventario, porque va en los anexos). Muestra fecha y hora de entrega, partes,
parqueadero y depósito, enlaces al inventario (misma pestaña) y al registro fotográfico (Drive, otra pestaña con aviso),
servicios con lectura inicial y fecha de corte, observaciones, acuerdos escritos, sello "Firmada electrónicamente" y las
firmas con "Acta de entrega realizada por" al final; sin sucursal. Imprime con los estilos del inventario (`@media print`).
Botón **Copiar vínculo** en el listado del caso.

Las actas del formulario de WordPress guardaban el día a medianoche UTC o a medianoche de Colombia: las dos se muestran
sin hora.

## Documentos firmados, eliminación y avisos

- **Firmado = documento legal**: un inventario o acta con estado *Firmado* no se edita ni se elimina (se ocultan Editar y
  Eliminar en el caso y en Proceso de entrega, y el servidor lo rechaza).
- **Eliminar un inventario enviado a firma** primero anula su contrato en eSignatures; si no se puede anular (sin token o
  eSignatures no responde) no se elimina. Queda *Anulado* en la papelera y el aviso de anulación que llega después no deja
  historial de "reenviar".
- **Notificaciones internas › Entregas**: *Inventario o acta de entrega firmado* (`entrega_documento_firmado`, con el PDF
  firmado) y *Inventario o acta de entrega rechazado o anulado* (`entrega_documento_anulado`, para corregir y reenviar).
  Las encola el webhook; sin funcionarios configurados no se envía nada.
