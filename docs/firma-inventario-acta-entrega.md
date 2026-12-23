# Firma del inventario y del acta de entrega (firma propia)

Reemplaza los JetForm **Enviar inventario** y **Añadir acta de entrega**, sus escenarios de Make y la primera versión con
eSignatures (que nunca llegó a usarse: ningún documento se envió por ahí). Funciona como el **acta de satisfacción** y el
**pagaré**: sin costo por documento.

## Cómo se firma

1. Desde el caso, en el inventario o en el acta: **Enviar a firma**. Se elige quién firma (arrendatario o su delegado;
   nombre, **documento obligatorio**, correo y celular) y por dónde le llega el enlace (correo, WhatsApp o
   ambos). Arriba se ven siempre los datos del arrendatario (nombre, documento, correo y celular), aunque firme el
   delegado; al cambiar «Quien firma» se llenan los del arrendatario o los del delegado del registro (y se recupera lo que
   ya se había escrito). Vale para el inventario, el acta de entrega, el acta de revisión antes de la desocupación y el
   acta de recibo. Si firma el **delegado**, lo que se escribe (nombre, documento, correo, celular) queda como delegado
   del documento y del contrato, si el contrato apunta a ese documento (`deliverySignatureSyncDelegate`), antes de tomar
   la copia que se firma; queda en el historial. Si después se edita el delegado del documento, el reenvío ofrece el del
   documento, no el firmante anterior. Si firma el arrendatario, el delegado no se toca. **El acta se envía sola al crearla** (`deliveryActSendToSign`): al delegado si tiene, si no al arrendatario del
   acta, por correo y WhatsApp, y queda en el historial. Si sus datos no sirven para firmar (p. ej. documento de menos de 4
   dígitos) el acta queda guardada igual y el mensaje dice que se envíe desde **Enviar a firma**.
2. A quien firma le llega un **enlace personal** (`entrega-firma.php?id=…&token=…`, token HMAC, vence en 30 días). Abre el
   documento completo y debajo el formulario. El documento (página de firma y PDF) es una **hoja tipo documento**, como el
   acta de satisfacción y la revisión de servicios públicos: logo, título, secciones numeradas con tablas, firmas de las
   partes, certificado de firma electrónica y huella en la misma hoja (`DeliverySignature::document`, estilos en
   `ticket-completion-document.css` + `delivery-signature.css`; el contenido sale de `InventoryPublicView`/`DeliveryActPublicView`).
   Los PDF ya firmados antes de este cambio se conservan como se generaron.
   Las vistas públicas (`inventario.php`, `acta-entrega.php`, las del botón **Ver** del caso y de los anexos) usan la
   misma hoja (`DeliverySignature::publicSheet`): estado de la firma arriba (firmado, pendiente o «Firmado» si fue en el
   proceso anterior) y, si se firmó con la firma propia, el certificado con la pista de auditoría al final.
   **Dentro de WhatsApp** (su navegador interno) se muestra un aviso con **Abrir en el navegador** (Chrome en Android con un
   enlace `intent://`, Safari en iPhone con `x-safari-https://`; si no funciona, el menú ⋮/··· › Abrir en el navegador). Si
   quien firma cierra la página para ver el código y vuelve a abrir el enlace, no pierde nada: la página dice que el código
   ya se envió (y hasta qué hora vale) y el nombre y el documento escritos quedan guardados en su teléfono
   (`data-acta-remember`, se borran al firmar). El aviso y el texto del código salen de `SCM\Support\InAppBrowser` (estilos
   `.scm-inapp` en `ticket-completion.css`), que también usa el acta de satisfacción (`ticket-acta.php`).
3. La firma va **paso a paso** (`SCM\Support\SigningSteps`, igual en el acta de satisfacción y el pagaré): 1. pide el
   código, 2. lo escribe, 3. confirma sus datos y firma. Cada paso aparece cuando termina el anterior: el código al
   pedirlo (o con «Ya tengo un código», si lo pidió en otro equipo) y la firma al escribir los 6 dígitos; al volver a
   abrir el enlace con un código vigente sigue en el paso 2. Sin JavaScript se ve todo. Pide un **código de 6 dígitos** al contacto guardado (correo, o WhatsApp con la plantilla de código del acta de
   satisfacción). Vence en 10 minutos; máximo 5 solicitudes y 5 intentos fallidos por hora. Solo se guarda su HMAC.
4. Escribe su **nombre** exactamente como aparece, su **número de documento** (debe coincidir; se ignoran puntos, espacios
   y el tipo "CC") y acepta expresamente.
5. Al firmar se guarda la evidencia (IP, navegador, el código usado y a dónde se envió, huella del documento, HMAC) y el
   **PDF firmado** con su HMAC (la pista de auditoría muestra el código y las horas en hora de Colombia):
   el documento con un certificado de firma electrónica y pista de auditoría al final. Si no se puede generar el PDF, la
   firma no se registra.

Después: el registro queda **Firmado** (`estado_firma`, `fecha_firma`, `pdf_firmado` con el enlace al PDF), historial en el
caso ("Firma electrónica"), copia a quien firmó (enlace para descargar su PDF) y aviso por correo a quien lo envió y a los
funcionarios de **Notificaciones internas › Entregas › Inventario o acta de entrega firmado**.

Es firma electrónica con nombre, documento, verificación de contacto y aceptación expresa, igual que el acta de
satisfacción y el pagaré; no es firma digital certificada.

## Sin «No asignado»

No se envía a firma (ni el inventario ni el acta, tampoco el envío automático al crear el acta ni el reenvío) si el
**contrato**, el **inmueble SIMI** o el **registro fotográfico** (enlace de Drive) están en «No asignado» o vacíos: así no
queda firmado sin esos datos. Si el documento los tiene en «No asignado» pero su contrato (`id_contrato`) ya los tiene
asignados, al enviarlo se copian del contrato al documento (y el historial lo dice). Si aún faltan, el botón **Enviar a
firma** sale desactivado con el aviso de lo que falta y el servidor lo rechaza (`DeliverySignature::missingAssignment`,
validado en `deliverySignatureSend`, en `sign_form` y en `DeliverySignature::send`). En el acta, el envío automático deja
el acta guardada y el mensaje dice qué falta.

## Primero el inventario, después el acta

El botón **Crear acta de entrega** solo sale en el caso cuando algún inventario vigente del caso (o del contrato) ya se
envió a firma: **pendiente o firmado**. También cuenta el envío hecho con el formulario anterior de WordPress
(`se_envio = Si` sin estado de firma); un envío anulado no cuenta. Mientras tanto el botón del inventario dice "Envíalo a
firma para habilitar el acta de entrega" y, si se abre el acta, explica que falta enviar el inventario. El servidor también
lo valida al crear el acta (`DeliverySignature::wasSent`). Un caso que ya tiene acta la sigue mostrando siempre.

## Desde el caso

| Estado | Botones |
| --- | --- |
| No enviado / Anulado | **Enviar a firma** |
| Pendiente de firma | **Reenviar o cambiar firmante** · **Anular envío** (pide motivo) |
| Firmado | **Ver PDF firmado** (dentro del panel) |

- **Reenviar** crea un enlace nuevo con el contenido actual y el firmante indicado; el anterior deja de servir.
- Si el documento se **edita después de enviarlo** (inventario, acta de entrega, revisión antes de la desocupación o
  acta de recibo), al guardar se le **reenvía solo** la versión nueva a quien firma por correo y WhatsApp
  (`deliverySignatureResendAfterEdit`): el enlace anterior deja de servir, así nadie firma una copia vieja.
  Va a quien firma **según lo editado** (`DeliverySignature::receiverAfterEdit`, también lo propone el formulario de
  «Reenviar»): si se agregó o cambió el delegado, al delegado; si se quitó, al arrendatario; si se corrigió el correo o
  el celular del arrendatario, al dato nuevo. Solo si el funcionario había elegido al arrendatario teniendo ya ese mismo
  delegado, sigue firmando el arrendatario; lo que no se editó conserva lo escrito al enviar.
- Lo que el proceso copia al inventario después de enviarlo (la fecha de entrega del acta y el vínculo con la revisión,
  `DeliverySignature::SYNCED`) no cuenta como cambio: no pide reenviarlo.
- **Un inventario que ya está en un acta de entrega no se elimina** (el acta, su PDF y sus correos lo enlazan). Editarlo
  después del acta no devuelve en el contrato el arrendatario, delegado, servicios, parqueadero, depósito ni acuerdos que
  dejó el acta.
- Al enviar a firma, si no hay un correo válido ni un celular para WhatsApp, no se escribe nada (ni el delegado ni lo
  tomado del contrato). En el envío automático, un correo o celular mal escrito no impide enviarlo por el otro medio.
- Si el enlace **venció** sin firmar, el caso lo avisa para reenviarlo.
- **Firmado = documento legal**: no se edita, no se elimina, no se reenvía ni se anula (se ocultan los botones y el
  servidor lo rechaza).
- **Eliminar un inventario enviado a firma** anula el envío: el enlace de quien firma deja de servir.

## Dónde se guarda

Tabla privada `wp_scm_delivery_signatures` (la crea el panel la primera vez, como la del pagaré; no es un CCT): una fila por
envío con el firmante, los canales, la **copia del documento enviado** (`payload_json`, con su huella), el token, el
código, la evidencia y el PDF firmado (MEDIUMBLOB). Un envío reemplazado o anulado queda como `anulado` con su motivo.

En el inventario y el acta solo va el estado, en las columnas que ya existen (`bin/add-delivery-signature-fields.php`):
`estado_firma` (Enviado · Firmado · Anulado), `fecha_envio_firma`, `fecha_firma`, `pdf_firmado`, `firmante_*`,
`enviado_por` y `huella_firma`. `id_esignatures` quedó de la primera versión y no se usa.

## WhatsApp

El enlace para firmar y la copia firmada salen por correo y por WhatsApp (según lo que marque el funcionario). Las
plantillas tienen nombre fijo en el código, sin `.env`: `scm_entrega_firma_v1` (invitación) y `scm_entrega_firmada_v1`
(copia firmada), categoría **Utilidad**, `es_CO`. Su texto no habla de códigos ni de verificación para que Meta no las
pase a Autenticación. Paso a paso en `docs/crear-plantilla-whatsapp-firma-entrega.md`. El código para firmar usa la
plantilla de autenticación del acta de satisfacción (`scm_acta_firma_otp_v1`).

## Fecha y hora de entrega (hora de Colombia)

Al crear el acta, la **fecha y hora de entrega** no se pide: es la hora en que se guarda el acta, cuando termina el
proceso (lo pidió el equipo, 18/12/2026). Al editarla sale el campo `datetime-local` para corregirla. Se guarda como
timestamp real en hora de Colombia (`SCM\\Modules\\DeliveryAct\\DeliveryDate`) en el acta, el contrato y su
inventario; al editar el acta se actualizan los tres. En los documentos de firma sale como
"13 de diciembre de 2026, 3:45 p. m.". Las actas del formulario de WordPress guardaban solo el día (medianoche UTC):
se muestran sin hora y sin correrse al día anterior. El inventario también muestra su fecha con la hora en que se
guardó (`fecha`), en la grilla y en el cierre.

Acuerdos precontractuales: el acta trae marcados solo los acuerdos del contrato o del inventario que tienen texto. Un
contrato con «Propietario» marcado y sin texto no deja guardar el acta («Marcaste Acuerdos con propietario pero no
escribiste cuáles»), así que ya no sale marcado.

**Servicios públicos con datos reales** (`SCM\Modules\DeliveryAct\ServiceData`): en el acta de entrega, el acta de recibo y la revisión antes de la desocupación, cada servicio marcado debe tener su NIC, póliza o contrato y su medidor reales (al menos 3 letras o números; no 0, 00, x, xx, xxx, un mismo carácter repetido, «N/A», «no aplica», «no tiene»…) y sus lecturas (inicial en la entrega; inicial y final en el recibo) un número mayor que 0. Si el inmueble no tiene el servicio, se desmarca. El navegador avisa antes de enviar (`data-service-rule`) y el servidor lo valida igual.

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


## Cobro del acta

Reporte administrativo categoría **Entrega**, solo si el caso tiene menos de 2 reportes (como el
hook `reporte-administrativos-unificado`). Tarifa: la misma base del inventario (`InventoryBilling::fee`: salario /
días de trabajo × porcentaje), **doble** con las mismas reglas del inventario (Amoblado, 2 pisos o más o más de 3
habitaciones, una sola vez; los datos salen del inventario del contrato y del inmueble: la mayor cantidad de habitaciones, ver
Cobro en `docs/recibo-inmueble-nativo.md`), más transporte (`valor_transporte` × 2; se responde Sí o No, sin valor marcado). El formulario del acta muestra el valor y el motivo del doble. La tarifa de la entrega es la misma del inventario
(confirmado el 17/12/2026).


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
propietario (inmueble entregado, con revisión, inventario, registro fotográfico y portal). También se avisa al
**consultor de entrega del caso** (`consultor_entrega`, con su correo y celular del caso) por correo y WhatsApp (plantilla
de avisos generales `scm_notificacion_general_v1`): el inmueble que cerró ya se entregó, con el arrendatario, la fecha y el
enlace del acta (`deliveryActConsultantNotice`). No se le avisa si él mismo registró el acta, ni se le repite el correo si
ya está configurado en **Acta de entrega registrada**. Editar el acta actualiza el
contrato y los meses (no envía aviso interno: queda en el historial) y, si ya estaba enviada a firma, marca que hay que reenviarla.
El hook `entregar-inmueble` ya no existe y no se portó.

## Firmados en el proceso anterior

`php bin/firmas-anteriores.php` (muestra) / `--aplicar` (marca) deja `estado_firma = Firmado` en lo enviado antes de la
firma propia: inventarios **Nuevo** con `se_envio = Si` (los **Anterior** no se tocan) y actas hechas con el formulario de
WordPress (antes del 13/12/2026, que las enviaba al crearlas). Solo toma registros publicados sin estado de firma ni envío
propio, y guarda la lista de lo marcado en `storage/data/firmas-anteriores-*.json`. Se aplicó el 17/12/2026: 383
inventarios (#1 a #607) y 413 actas (#1 a #442).

Desde el 18/12/2026 un inventario solo se marca si ya tiene acta de entrega (del caso o del contrato): sin ella la
entrega no terminó y no hay constancia de la firma. `--corregir` dejó en **No enviado** los 4 inventarios marcados sin
acta (#159, #173, #229, #462) y se pueden enviar a firma (`estado_firma = No enviado` explícito: con `se_envio = Si` y
sin estado contarían como enviados). Lista: `storage/data/firmas-anteriores-20261218-084135.json`. En el panel salen **Firmado (proceso anterior)**
(`DeliverySignature::signedBefore`): no se editan ni eliminan, no se pueden enviar a firma y no tienen PDF firmado ni
certificado en el panel.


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


## Puesta en marcha

1. Nada que instalar: la tabla `wp_scm_delivery_signatures` se crea sola al primer uso. Las columnas de estado ya existen.
2. Configuración › Notificaciones internas › Entregas: cada documento tiene solo tres avisos:
   registrado, enviado a firma y firmado (la revisión antes de la ocupación no se firma: solo registrada). Editar o
   eliminar un documento no avisa; queda en el historial del caso.
3. Crear en Meta las dos plantillas de WhatsApp (arriba); los nombres ya están fijos en el código.
4. Ya no se usan `ESIGNATURES_TOKEN`, `ESIGNATURES_TEST` ni `ESIGNATURES_TEMPLATE_*` en este panel. En el panel comercial,
   el reenvío del webhook de eSignatures para `inventario:`/`acta:` queda sin uso (`INMOBILIARIO_URL` sigue sirviendo para
   sus otras funciones, como las hojas de cierre).

## Pruebas

`php tests/delivery-signature-check.php`: firmante, huella, envío, edición y reenvío, código, firma, PDF, certificado,
anulación, bloqueo del firmado, acta nativa completa y su vista, sobre SQLite con mensajes y PDF falsos.
`php tests/inventory-flow-check.php`: el inventario firmado no se edita ni se elimina; eliminar uno enviado anula el envío.

## Casos de prueba para practicar

`php bin/entregas-prueba.php crear` arma 2 juegos completos (inmueble de prueba con ficha de WordPress en borrador, caso
del cliente de Royner Guardo, estudio aprobado, contrato "Por entregar" y caso de entrega de Libia Correa Rivera), con
"PRUEBA" en asuntos y nombres y los contactos de Royner para recibir enlaces y códigos. `ver` muestra lo creado y lo que el
proceso generó; `borrar --confirmar` borra todo eso (revisiones, inventarios, actas, cobros, historiales, firmas y
borradores). Sin `storage/data/entregas-prueba.json` los encuentra por su marca de prueba.

## Recibo

La misma firma propia sirve para el acta de la revisión antes de la desocupación (`acta_revision`) y el acta de recibo
(`acta_recibo`), que firma el arrendatario que entrega el inmueble: docs/recibo-inmueble-nativo.md.
