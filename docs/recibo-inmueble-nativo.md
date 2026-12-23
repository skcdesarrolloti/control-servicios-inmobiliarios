# Recibo de inmueble nativo

Reemplaza los JetForm de WordPress **Añadir revision de recibo** (con su hook `anadir-revision-recibo` y el
`reporte-administrativos-unificado`) y **Añadir acta de recibo**, sus correos fijos, los escenarios de Make y las firmas
de eSignatures (plantillas «ACTA DE REVISION ANTES DE LA DESOCUPACION» y «ACTA DE RECIBO»). Código:
`src/App/Concerns/HandlesReceiptActions.php`, `src/Modules/ReceiptReview/` y la firma propia
(`DeliverySignature`, docs/firma-inventario-acta-entrega.md).

## Flujo en el caso de recibo (Acciones del caso › Complementarias)

1. **Sin inventario en el contrato**: solo sale **Crear inventario anterior** (tipo Anterior: sin cobro ni envío a firma).
2. **Con inventario**: sale **Revisión antes de la desocupación**. Compara el inmueble con ese inventario.
3. **Con la revisión hecha**: sale **Crear acta de recibo** (aunque el acta de la revisión siga pendiente de firma).
4. Con el caso cerrado los botones siguen para ver los documentos y enviarlos a firma.

Permisos: la revisión usa `delivery_review_manage` y el acta `inventory_manage` (los mismos de la entrega); el caso debe
poder abrirse (`canAccessReceipt`: acceso al caso o a la pestaña Recibo).

## Revisión antes de la desocupación (`scm_revision_recibo`)

Asistente de 4 pasos (3 si no es amoblado):

- **Datos**: fecha y hora, enlace de Drive con el registro fotográfico (obligatorio), parqueadero, depósito, arrendatario
  que entrega y delegado. Vienen llenos del contrato y del inventario.
- **Espacios**: cada espacio del inventario (también los nuevos: balcón, terraza, bodega, habitaciones 7 a 10…) con sus
  elementos: descripción, cantidad, material, estado inicial y observación del inventario, y el **estado final**
  (obligatorio). **Todo igual al inventario** copia el estado inicial; luego se cambia solo lo distinto. Cada espacio
  tiene **Observaciones encontradas** (con dictado); vacío queda «Ninguna». Los eléctricos copiados desde otro espacio
  no se repiten. Cada elemento es una fila como en el inventario: a la izquierda lo que dice el inventario (estado inicial
  en color) y a la derecha el estado final con botones Bueno / Regular / Malo.
- **Muebles** (si el inventario es amoblado): lo mismo con los muebles y enseres.
- **Cierre**: observaciones generales, servicios públicos (NIC, póliza, contrato), **resultado de la revisión**
  (glosario 648) y, si el caso tiene menos de 2 reportes, si se cobra transporte.

Los formularios de inventario, acta de entrega, revisión antes de la ocupación, revisión antes de la desocupación y acta
de recibo usan el estilo
de la revisión de servicios públicos: clase `scm-svc-look` (secciones grises, campos lila, etiquetas en mayúscula),
en `public/assets/css/inventory-form.css`.

Al guardar:

- Crea la **revisión** (`jet_cct_revision_recibo`) y su **acta** (`jet_cct_actas_revision_desocupacion`, `id_revision`).
  Las dos guardan `detalle_espacios` (JSON con todos los espacios) y las columnas de siempre: los repeaters con
  `estado_X_final` y `observaciones_encontradas_X` (`ReceiptReviewData`). La revisión guarda además `resultado_revision`.
- **Contrato**: `Por recibir`, con la revisión, el acta, el registro fotográfico y los datos del arrendatario,
  delegado, parqueadero, depósito y servicios.
- **Caso**: `En proceso`, estado administrativo `En ejecucion` (regla del flujo: el JetForm y su hook), con
  `id_revision_recibo`, `id_acta_revision_desocupacion`, `estado_rev_recibo`/`estado_acta_desocupacion = Si` y
  `resultado_revision_recibo`.
- **Ficha del inmueble** (WordPress): la revisión, el acta y los servicios.
- **Historial** del caso y del inmueble («Revision de recibo»).
- **Reporte administrativo** «Revision antes de la desocupacion» (si el caso tiene menos de 2).
- **Avisos**: Notificaciones internas › Recibos › *Revisión antes de la desocupación registrada* y correo al
  propietario con el informe y el registro fotográfico.
- El **acta de la revisión se envía a firma** al arrendatario (o su delegado) por correo y WhatsApp.

La **fecha y hora de la revisión** no se pide al crearla: es la hora en que se guarda, cuando termina el proceso (al
editarla sale el campo para corregirla). Las actas muestran esa fecha con la hora.

Se puede editar mientras su acta no esté firmada (actualiza la revisión, el acta y el contrato; si el acta ya estaba
enviada, se reenvía para que vea los cambios).

## Acta de recibo (`scm_acta_recibo`)

Formulario: parqueadero, depósito, arrendatario, delegado, servicios con medidor, lectura inicial (del
contrato) y **lectura final** (obligatoria), observaciones, transporte y, **al final, fecha y hora de recibo** (hora de
Colombia; antes solo fecha). Trae la hora actual y, si quien diligencia no la cambia, toma la de guardar el acta. Pide confirmación antes de guardar. Ya no pregunta si es cesión: toda acta nueva queda con `es_cesion = No` (el campo se conserva solo para las actas antiguas).

Al guardar:

- Crea el acta (`jet_cct_actas_de_recibo`) con la revisión, el acta de la revisión, el inventario y el registro
  fotográfico de la revisión.
- **Contrato**: `Recibido`, tipo `Ex`, con `fecha_recibo`, lecturas finales y datos actualizados.
- **Caso**: `Cerrado`, estado administrativo `Recibido`, `estado_acta_recibo = Si` (regla del flujo del JetForm).
- **Ficha del inmueble**: suma `recibos` y guarda el acta. El inmueble queda sin contrato ni
  arrendatario (sus campos vacíos) y se desconecta la relación arrendatario–inmueble (relación 863 de JetEngine).
- Historial del caso y del inmueble («Recibido»), **reporte** «Recibo» (si el caso tiene menos de 2).
- **Avisos**: Notificaciones internas › Recibos › *Acta de recibo registrada*, correo al propietario y correo de
  despedida al arrendatario con la imagen del **acta de hasta pronto** (se configura en el panel comercial:
  Promoción › Banner y revista; fila `acta_hasta_pronto` de `jet_cct_confi_sistema`).
- El **acta de recibo se envía a firma** al arrendatario (o su delegado).

## Cobro

La misma tarifa del inventario y la entrega (`InventoryBilling`: salario, días y `porcentaje_smlmv_entre_rec`) y el
transporte de 2 × `valor_transporte`. **Doble** si el inventario es amoblado, de 2 pisos o más o de más de 3 habitaciones
(con varias condiciones se duplica una vez). Las habitaciones son la mayor cantidad entre
el inventario (lo escrito o las que tienen elementos) y la ficha del inmueble; los pisos, `cantidad_pisos` o los pisos distintos
de sus habitaciones y baños, porque los inventarios anteriores al 10/11/2026 no traen la cantidad (`InventorySchema::roomCount`
y `floorCount`). **¿Cobrar transporte?** se responde siempre: no viene marcado, para que no quede en 0 sin decidirlo.
Máximo **2 reportes por caso**: el de la revisión y el del acta.

## Firma

`DeliverySignature::DOCS` tiene `acta_revision` y `acta_recibo` (proceso `recibo`). Se firma en `entrega-firma.php` igual
que el inventario y el acta de entrega, con la aceptación de quien **entrega** el inmueble
(`DeliverySignature::CONSENT_RECEIPT`). El WhatsApp de la invitación usa `scm_recibo_firma_v1`
(docs/crear-plantilla-whatsapp-firma-recibo.md); el código y la copia firmada, las mismas plantillas de la entrega. Al
firmar se avisa a Notificaciones internas › Recibos › *Acta de revisión o de recibo firmada*. Firmado = documento legal:
no se edita.

## Vistas

Hoja tipo documento (`DocumentSheet`), con sesión del panel por número y sin sesión con enlace firmado
(`ReceiptLinks`, `expires` + `sig`, 5 años):

- `revision-recibo.php?numero=`: informe con el estado inicial y final de cada elemento y lo encontrado.
- `acta-revision-desocupacion.php?numero=`: el acta que se firma (lo encontrado por espacio), con el estado de la firma y
  el certificado.
- `acta-recibo.php?numero=`: el acta de recibo con las lecturas inicial y final, estado de la firma y certificado.

Las tres leen también los registros del formulario anterior de WordPress (sin `detalle_espacios`, desde sus columnas).
El historial, la línea de tiempo del recibo y la documentación del contrato ya abren estas vistas.

## Actividades administrativas › Proceso de recibo

Tres listados, como los de Proceso de entrega (`DeliveryProcessView::RECEIPT_KINDS`, mismo
`scm_proceso_entrega_listar` con `kind`): **Revisiones antes de la desocupación** (`revisiones_desocupacion`), **Actas de
revisión** (`actas_revision_desocupacion`) y **Actas de recibo** (`actas_recibo`). Filtros por número, caso, contrato,
inmueble SIMI, partes, funcionario, fechas y, en las actas, firma. Cada fila: **Ver**, **Copiar vínculo** (enlace firmado)
y **Gestionar** (abre en el caso la revisión con su acta o el acta de recibo). Permisos: Permisos › Actividades
administrativas › Proceso de recibo; mientras no se guarden, los ve quien ve los casos de recibo.

## Enlaces dentro de los documentos

En las vistas del recibo, del acta de entrega y del inventario, los enlaces a otros documentos (inventario, revisión,
acta de la revisión) **abren en otra pestaña**, para no perder el documento que se está viendo (lo pidió el equipo).

**Servicios públicos con datos reales** (`SCM\Modules\DeliveryAct\ServiceData`): en el acta de entrega, el acta de recibo y la revisión antes de la desocupación, cada servicio marcado debe tener su NIC, póliza o contrato y su medidor reales (al menos 3 letras o números; no 0, 00, x, xx, xxx, un mismo carácter repetido, «N/A», «no aplica», «no tiene»…) y sus lecturas (inicial en la entrega; inicial y final en el recibo) un número mayor que 0. Si el inmueble no tiene el servicio, se desmarca. El navegador avisa antes de enviar (`data-service-rule`) y el servidor lo valida igual.

## Después del recibo: el inmueble vuelve a promoción y avisos

- **Por publicar** (`receiptBackToPromotion`): recibido, el inmueble que estaba Arrendado u Ocupado (o sin
  estado) queda `Por publicar` en el CCT `inmuebles` y en el post (meta `estado`, con `por-publicar-origen` = Recibido y
  `fecha-recibido`), con su historial («quedó por publicar»). Sale en el panel comercial › Inmuebles › Pendientes por
  publicar, donde se publica de nuevo (como republicación) o se le cambia el estado. Uno vendido, desistido, vetado o
  No publicar no cambia. Vale para el acta de recibo y para el recibo con la aseguradora.
- **Avisos internos** (*Acta de recibo registrada* y, en la entrega, *Acta de entrega registrada*): cada funcionario
  configurado recibe el correo y, si tiene celular, un WhatsApp (sin el cobro: ese solo va en el mensaje de quien
  registra) con la plantilla de avisos generales
  (`scm_notificacion_general_v1`: nombre, mensaje y firma `Nombre - Cargo - Cel.`), en la cola compartida
  (`HandlesInternalWhatsAppAlerts`). Sin funcionarios configurados en Notificaciones internas no sale ningún aviso.

## Recibo con la aseguradora (acta manual)

Cuando el inmueble lo recibe la aseguradora (restitución), el acta se firma en físico. En el caso de recibo, *Acciones del
caso › Complementarias › Recibo con la aseguradora* (mientras el caso no esté cerrado ni tenga acta de recibo; permiso
`inventory_manage`) registra lo que se hizo. Código: `src/App/Concerns/HandlesReceiptInsurer.php` (acción
`scm_recibo_aseguradora`, tipo `recibo_aseguradora` del editor del caso).

- **No exige la revisión antes de la desocupación**; si el caso la tiene, el acta queda enlazada a ella y a su acta.
- Pide: aseguradora (por defecto la del contrato), **fotos o PDF del acta manual** (hasta 10; recuadro con elegir,
  arrastrar o pegar, sin el input nativo a la vista; las fotos se comprimen en el navegador y en el servidor;
  `StoredFileService`, enlace firmado `file.php`), observaciones, qué se cobra y, al final, fecha y hora de recibo.
- Crea el **acta de recibo** del caso (`jet_cct_actas_de_recibo`) con `recibido_con_aseguradora = Si`, `aseguradora`,
  `acta_manual` (JSON con los archivos), `es_cesion = No` y `estado_firma = Firmado` (firmada en físico: no se envía a
  firma; en el caso sale «Firmada en físico (acta manual con la aseguradora)» y en el listado «Acta manual con la
  aseguradora»).
- Hace lo mismo que el acta de recibo: el caso **Cerrado / Recibido**, el contrato **Recibido / Ex** con `fecha_recibo`,
  la ficha del inmueble suma el recibo y queda sin el contrato ni el arrendatario (se quita la relación 863), historial.
- **Cobro** (`caseChargeReport`, reporte «Recibo»): servicio y transporte, solo servicio o solo transporte, con la tarifa
  del caso. Cuenta para el máximo de 2 reportes; si el caso ya tiene 2, no cobra.
- Avisos: Notificaciones internas › Recibos › *Acta de recibo registrada*, correo al propietario (inmueble recibido) y
  al arrendatario (acta de hasta pronto).
- La vista del acta (`acta-recibo.php`) muestra la sección **Acta manual firmada con la aseguradora**: las fotos y el PDF
  en la misma página (el PDF se carga con `fetch` y se muestra en un visor de la página, porque `file.php` lo sirve
  aislado y el navegador no lo pinta en un marco; la página permite `connect-src 'self'` y `frame-src blob:`). Al
  imprimir, las fotos salen pequeñas y el PDF como enlace.
- Campos: `php bin/add-receipt-fields.php --aplicar` (aplicado el 18/12/2026; respaldo en `storage/data/cct-backups`).

El cobro manual de servicio y/o transporte en entrega y recibo está en `docs/cobro-manual-entrega-recibo.md`.
## Firmados en el proceso anterior

Las 237 actas de revisión y 197 actas de recibo hechas en WordPress se marcaron con
`php bin/firmas-anteriores.php --aplicar` (17/12/2026) como «Firmado (proceso anterior)», sin botón de enviar a firma.
Lista: `storage/data/firmas-anteriores-20261217-232603.json`.

Corrección (18/12/2026): un acta de revisión solo cuenta como firmada en el proceso anterior si su caso ya tiene acta de
recibo; sin ella el recibo no terminó (por ejemplo los casos 11335 y 11684, en proceso). `--corregir` dejó en
**No enviado** las 39 actas de revisión sin acta de recibo, que se pueden enviar a firma. Lista:
`storage/data/firmas-anteriores-20261218-084135.json`.
## Columnas nuevas

`bin/add-receipt-fields.php` (con `CctFieldInstaller`; aplicado el 17/12/2026): `detalle_espacios` (texto largo) y
`resultado_revision` en la revisión; `detalle_espacios` y los campos de la firma en el acta de la revisión; los campos de
la firma y `es_cesion` en el acta de recibo.

## Pruebas

`php tests/receipt-check.php` (flujo completo sobre SQLite) y `node tests/receipt-form-check.cjs` (formularios en el
navegador).

## Validaciones y ayudas (revisión de diciembre de 2026)

- La revisión, el acta de recibo y el recibo con la aseguradora solo se crean en un **caso de recibo abierto**
  (`receiptRequireOpenCase`): un caso cerrado sin acta o de otro tema no deja el contrato Recibido ni genera cobro.
- La revisión y el acta no tienen columna `servicios_publicos`: al editar, los servicios marcados se deducen de los que
  tienen número o medidor (`receiptServices`); antes salían desmarcados y guardar borraba sus datos.
- El celular del arrendatario y del delegado debe tener 10 dígitos (le llega el enlace de firma por WhatsApp).
- En el navegador, el acta avisa el primer dato que falta o está mal escrito **antes** de la confirmación, y la
  confirmación dice a quién se le envía a firma. Si la lectura final es menor que la inicial sale un aviso suave.
- Ya no se pregunta si es cesión (ver «Acta de recibo»).
