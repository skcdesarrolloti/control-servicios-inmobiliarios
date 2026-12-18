# Revisión antes de la ocupación nativa (revisión de entrega)

Reemplaza el formulario JetForm "Añadir revisión de entrega" y la página pública `revision-de-entrega/` de WordPress.
Guarda en el mismo CCT `revision_entrega`, así que las revisiones antiguas se ven y se editan igual.

## Dónde se usa

- **Panel**: en un caso de entrega de inmueble, *Acciones del caso → Complementarias → Crear / Gestionar revisión antes
  de la ocupación*. Desde ahí se crea, se ve el informe (popup), se **edita** y se **elimina** (pide escribir ELIMINAR y
  deja historial). Un caso tiene una sola revisión.
  Es el único botón de la revisión en el caso (no sale arriba, entre los botones del encabezado). Con el caso cerrado (o
  sin permiso de gestionarla) cambia a **Ver revisión antes de la ocupación** (solo consulta, abre el informe).
- **Documentos para entrega** (encabezado del caso): abre `anexos_entrega` (la página de documentos del estudio del
  panel comercial o el enlace anterior). Si el caso no tiene anexos, abre la vista nueva del estudio de aseguradora del
  panel comercial (`estudio.php?e=`, firmada con `SCM\Support\CommercialStudyLink`), no la de WordPress.
  Los demás enlaces al estudio también abren esa vista: botones del historial y de pendientes (`HistoryLinkMap::url`),
  documentación del contrato y el portal del cliente.
- **Página propia**: `revision.php?tipo=entrega&ticket_pk=<_ID del caso>` (mismo editor, sin cargar el panel).
- **Desde WordPress**: `https://<panel>/puente-funcionario.php?accion=revision_entrega&ticket_pk=<_ID del caso>`.
- **Informe**: `revision-entrega.php?numero=ID`. Con sesión del panel abre directo; sin sesión exige el enlace firmado
  (`expires` + `sig`, 180 días) que va en los correos. Botón Imprimir con `@media print` compacto, sin sucursal y con
  "Realizado por" al final. Se ve como hoja tipo documento, igual que el inventario, el acta de entrega y el acta de
  satisfacción (`SCM\Support\DocumentSheet`, estilos `ticket-completion-document.css` + `delivery-signature.css`). El registro fotográfico (carpeta de Drive) es un botón que abre la carpeta en Google Drive en otra pestaña, con una nota que lo avisa: Drive no deja mostrar dentro de otra página las carpetas que no son públicas (salía un recuadro vacío). Al imprimir se ve la dirección. Es la excepción a la regla de previsualizar en la misma página; las fotos subidas al panel sí se ven en la página.

Los enlaces de la app (historial del caso, línea de tiempo de Entrega, documentación del contrato) ya apuntan a la vista nativa.

## Formulario

Asistente por pasos con autoguardado (también las filas agregadas) en el navegador y en el servidor, para seguir en otro equipo (ver `docs/borradores-servidor.md`): **Inmueble → Linderos → Espacios →
Servicios → Resumen**.

- Inmueble: **cantidad de pisos** (columna `piso`, numérica 1–10) y **habitaciones y baños por piso** (al crear salen
  de lo registrado en el inmueble, en el piso 1), parqueadero, depósito y enlace del registro fotográfico (el enlace de la carpeta de Drive o **«No asignado»**, que viene del contrato cuando la
  revisión se hace antes de asignarlo; se cambia después editando la revisión y solo un enlace real reemplaza el del
  contrato, `SCM\Support\PhotoRecordLink`. El botón
  "Abrir Drive de registros fotográficos" no fija la cuenta de Google con `/u/1/`: abre con la cuenta activa). El meta `piso`
  de WordPress no se usa ni se modifica (puede ser el piso donde queda el apartamento).
- Linderos: conjunto, torre, inmueble (obligatorio), parqueaderos y depósitos (solo si aplica). Conjunto y torre tienen
  el interruptor **Registrar linderos** (no todos los inmuebles los tienen): viene encendido si ya tienen datos (por
  ejemplo, del contrato) y apagado no se guardan. El inventario tiene el mismo interruptor.
- Espacios: los exteriores (conjunto, torre y fachada) se registran una vez; todo lo interior (habitaciones, baños,
  sala-comedor, cocina, área de labores, garaje y patio) se registra en un bloque por piso, y cada fila guarda su piso
  (`piso_cocina`, `piso_habitacion`, …; las revisiones antiguas sin piso quedan en el piso 1). Hay una ficha por
  habitación y por baño según la cantidad de cada piso. El **tipo** es una lista (habitación: Principal,
  Secundaria, Estudio, De servicio; baño: Principal, Social, Privado, Auxiliar, De servicio). Habitación y baño de
  servicio ya no son secciones aparte: se eligen en el tipo y se guardan en `hab_ser` / `bano_ser`. Cada fila guarda
  su piso (`piso_habitacion`, `piso_bano`, …). Los tipos escritos a mano en revisiones antiguas ("#1 o Principal",
  "#2") se muestran como la opción equivalente. Chips "qué contiene" del glosario, "Marcar todo" y "Sin novedad". **+ Otros** deja escribir un elemento que no está: queda
  como chip marcado (también en el borrador) y, al guardar la revisión, se agrega al glosario de JetEngine de ese espacio
  (`DeliveryReviewForm::addGlossaryOptions`, mismo formato `value`/`label`/`is_checked`, sin repetir por mayúsculas o tildes,
  máximo 120 opciones) para que la próxima vez salga como opción. Solo se aprende lo escrito con Otros que quedó marcado.
  Lo escrito queda bien escrito (`DeliveryReviewForm::optionLabel`): primera letra en mayúscula y el resto en minúscula
  ("lamPARA de TECHO" → "Lampara de techo"); las siglas conocidas (TV, LED, PVC, USB, HDMI…) quedan en mayúscula.
  Cada **Observación** (de los espacios y de los servicios públicos) tiene un micrófono dentro del campo: se toca para
  grabar y otra vez para terminar; el servidor solo transcribe (`scm_inventario_voz` con `target=revision`, permiso de la
  revisión, el mismo servicio del dictado del inventario) y el texto se agrega a lo escrito con mayúscula inicial (reemplaza
  "Ninguna"). Sin la clave del servidor usa el reconocimiento de voz del navegador; las fichas nuevas también lo traen.
  "Quitar" deja en su lugar un aviso con **Deshacer** hasta el siguiente cambio; al quitar o recuperar una ficha de
  habitación o baño, la cantidad de ese piso (paso Inmueble) se ajusta sola.
- Servicios: agua, gas y energía solo si están activos; observaciones vacías se guardan como "Ninguna".
- Se quitaron **acuerdo de pago** (`ac_pago_*`) y **resultado de la revisión** (`resultado`); las columnas siguen en el CCT
  con los datos antiguos. Sin resultado ya no se crea el caso automático de "Daños encontrados antes de la ocupación"
  ni sus correos fijos.

## Qué actualiza (igual que JetForm)

- Caso: `id_revision_entrega`, `estado_rev_entrega = Si`, `estado_rev_correctiva = Si`, `estado = En proceso`,
  `estado_administrativo = Inspeccionado` (al crear; editar no cambia estados).
- Contrato: revisión, registro fotográfico, servicios, parqueadero/depósito, linderos, póliza/medidor y lectura inicial.
  Un servicio inactivo no borra los datos del contrato.
- Inmueble (CCT `inmuebles` y post de WordPress): parqueadero, depósito, servicios, habitaciones, baños y piso.
- Historial del caso y del inmueble al crear, editar y eliminar.
- Inventario: al registrar la revisión, los inventarios del caso que aún no tenían revisión (porque se hicieron antes)
  quedan enlazados a ella (`id_revision_entrega`) y también su reporte administrativo (`id_rev_entrega`).

## Eliminar

Pide escribir ELIMINAR. La revisión va a la papelera (`cct_status = trash`, igual que el inventario), así que sus datos
se conservan, pero ya no se lista ni abre su informe. En una transacción se desvincula del caso, del contrato, de la ficha
del inmueble y de los inventarios del caso (y sus reportes), y queda historial en el caso y en el inmueble. Después se
puede registrar una nueva revisión en el caso.

## Notificaciones y permisos

- **Configuración → Notificaciones internas → Entregas de inmuebles**: *Revisión antes de la ocupación registrada*
  (también avisa a quien la registró), *Revisión antes de la ocupación editada* y *Revisión antes de la ocupación
  eliminada* (sin botón, porque ya no abre). Correos en cola, sin destinatarios fijos.
- Permiso **Gestionar revisión antes de la ocupación (casos de entrega)** (`delivery_review_manage`). Hasta guardar la
  configuración de permisos lo tienen todos los cargos; sin el permiso solo se ve el informe.

## Columna nueva

`piso` en `revision_entrega` (pestaña *Informacion adicional del inmueble*), creada con
`php bin/cct-add-fields.php revision_entrega informacion_adicional_del_inmueble_tab piso="Piso" --aplicar`.

Pruebas: `php tests/delivery-review-check.php` y `node tests/delivery-review-wizard-check.cjs`.
