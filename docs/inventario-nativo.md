# Inventario del inmueble nativo

Reemplaza los JetForm "Añadir inventario" y "Editar inventario" y la página `inventario-inmueble/` de WordPress. Guarda en
el mismo CCT `inventario` con las mismas claves de fila, así que los inventarios antiguos se ven y se editan igual.

## Dónde se usa

- **Caso de entrega**: *Acciones del caso → Complementarias → Crear o gestionar inventario*. Si el caso aún no tiene
  revisión antes de la ocupación, el formulario lo avisa (no bloquea); cuando la revisión se registre, el inventario y su
  reporte quedan enlazados a ella.
- **Actividades administrativas → Proceso de entrega**: listados de *Revisiones antes de la ocupación*, *Inventarios* y
  *Actas de entrega* (estas con la fecha de entrega, el estado de la firma y **Gestionar**, que abre el acta del caso para
  editarla o enviarla a firma; permiso de pestaña `actas_entrega`)
  (ver y editar o gestionar en popup). Filtros por contrato, inmueble SIMI y caso (número exacto), propietario, arrendatario,
  funcionario y fechas; contrato, propietario y arrendatario que falten en el registro se toman del contrato (`id_contrato`).
  En la búsqueda y los filtros de texto, `%` y `_` se buscan como texto (`Database::escapeLike`), no como comodines.
  Editar aparece con `inventory_manage` o `delivery_review_manage`.
- **Caso de recibo**: *Complementarias → Crear inventario anterior*, solo si el contrato no tiene inventario (o para seguir
  gestionando el creado desde ese caso). Queda tipo **Anterior**, sin reporte administrativo, con `incluir_anexos = No`,
  y se vincula al contrato y al caso sin cambiar `estado_administrativo`. El inventario de la entrega no se edita desde el recibo.
- **Herramientas → Duplicar inventario**: reemplaza el plugin *SKC Mapeador de Inventario*. Muestra una vista previa y copia
  los elementos hacia el contrato de otro caso. No genera reporte administrativo.
- **Documento**: `inventario.php?numero=ID`. Con sesión del panel abre directo; sin sesión exige enlace firmado (`expires` + `sig`,
  cinco años, porque va en anexos y cartas).
- **Firma**: desde el caso se envía a quien recibe (enlace personal con código), se reenvía o se anula el envío. Ver `docs/firma-inventario-acta-entrega.md`.

## Varios inventarios por contrato

Un contrato puede entregar más de un inmueble. El primer inventario es el **principal** (`contrato.id_inventario`,
`ticket.id_inventario`) y sincroniza contrato, caso y ficha del inmueble. Los siguientes solo guardan su propio registro.
Todos los creados en el panel llevan `incluir_anexos = Si` y van en los anexos; los repetidos antiguos no se envían.
Al eliminar el principal, otro inventario vigente del contrato toma su lugar.

## Copiar un inventario anterior del inmueble

Al crear un inventario, el paso **Datos** ofrece **Copiar un inventario anterior de este inmueble**: lista los del contrato
y todos los del mismo inmueble (hasta 60, los más recientes primero) buscados por su código web (`id_inmueble`) o, si no
lo traen, por su código SIMI (`inmueble`). Incluye los hechos con el formulario anterior de WordPress (desde 2023). Cada
opción dice número, fecha, tipo, categoría y contrato.

**Copiar este inventario** (`operation=previous`, `inventoryPreviousState`) carga en el formulario sus elementos, muebles,
tipo de inmueble, categoría, pisos, habitaciones y baños por piso y tipos de espacio, y reemplaza lo registrado hasta
ahora. Las partes, los servicios y los acuerdos siguen siendo los del contrato del caso; los linderos, el parqueadero y el
depósito solo se toman del anterior si en este están vacíos (mandan los del contrato o de la revisión). Se revisa y se
guarda como cualquier inventario: cobro, reporte y envío a firma normales. Solo se puede copiar un inventario de la lista
(el servidor rechaza el de otro inmueble). Para copiar a un caso de otro contrato sin pasar por el formulario está
**Herramientas › Duplicar inventario**.
## Cobro

Solo en inventarios tipo Nuevo, máximo 2 reportes por caso, categoría `Revision antes de la ocupacion`.

- Tarifa: `salario / dias_trabajo × porcentaje_smlmv_entre_rec` de `confi_sistema`. Se calcula al guardar, así sigue al salario.
- Doble si es Amoblado, tiene 2 pisos o más (`cantidad_pisos`) o tiene más de 3 habitaciones (`cantidad_habitaciones` ≥ 4,
  `InventorySchema::DOUBLE_CHARGE_ROOMS`). Si cumple varias, se duplica una sola vez. El formulario muestra el motivo.
- Transporte opcional: `valor_transporte × 2`.
- Al editar se recalcula; un reporte exportado o pagado no se toca.

## Autoguardado

En la tabla compartida `wp_scm_form_drafts`, la misma del panel comercial (ingreso del inmueble y mandato): una fila con
`formulario = inventario`, `clave = <caso>:<inventario>` (0 si es nuevo) e `id_empleado` real del funcionario, así que se
recupera en cualquier equipo. `datos` guarda `{revision, hash, payload}`; la copia de respaldo va en otra fila
(`inventario_respaldo`) y se renueva cada media hora. Guardar reemplaza la fila, por eso no crece como
`wp_skc_inventory_draft_versions` del plugin. Se borra al guardar el inventario y vence a los 30 días. El navegador guarda
además una copia local por si se cae la conexión.

Si ya hay borrador, el autoguardado se pausa hasta elegir Recuperar o Empezar de nuevo. Si otro dispositivo guardó después,
se pausa en lugar de sobrescribir. Mientras está en pausa (sin elegir, sin conexión o con conflicto), lo que se escribe se
guarda en este equipo en otra clave (`…:en-pausa`), que no reemplaza el borrador pendiente; al volver a abrir se ofrece la
copia más reciente de las tres (servidor, local o en pausa).

El borrador guarda la versión del inventario sobre la que se escribió (`version`, el `cct_modified`). Si al editar el
inventario ya se guardó después con otros cambios, el aviso lo dice y ofrece **Usar la versión guardada** o **Recuperar de
todas formas** (que reemplazará esos cambios al guardar). Los borradores anteriores a este cambio no traen versión y se
ofrecen como siempre. Los borradores que quedaron en la tabla anterior (`wp_scm_inventory_drafts`) se pasan
a la compartida la primera vez que se abren; cuando esa tabla quede vacía se puede eliminar.

El estado viaja como un solo JSON: un inventario amoblado supera `max_input_vars`.

## Notificaciones

**Configuración → Notificaciones internas → Entregas de inmuebles**: *Inventario registrado* (con el cobro generado),
*Inventario enviado a firma* e *Inventario firmado*. Editarlo o eliminarlo no avisa: queda en el historial del caso. Solo a los funcionarios configurados, en cola; sin destinatarios no se envía nada.

## Formulario

- Registro fotográfico: el enlace de la carpeta de Drive o **«No asignado»** (inventarios hechos antes de asignar el
  contrato). Solo un enlace real reemplaza el del contrato (`SCM\Support\PhotoRecordLink`).
- **+ Otros** en «Agregar rápido» de cada espacio: se escribe un elemento que no está y se agrega como fila, bien escrito
  (primera letra en mayúscula, como en la revisión). Al guardar el inventario, si sigue en el inventario, se agrega al
  glosario de JetEngine de ese espacio (`payload.nuevos`, `inventoryLearnOptions`) para que la próxima vez salga en la lista.
- Secciones según el tipo de inmueble (`InventorySchema::profile`), en este orden:
  - Apartamento (y apartaestudio): balcón, elementos principales, sala, cocina, patio / área de labores, habitaciones y baños
    por piso y tipo, garaje, depósito, eléctricos.
  - Casa: terraza en lugar de balcón y "Patio".
  - Local: elementos principales, sala, cocina, baños, garaje, eléctricos y bodega.
  - Oficina: elementos principales, sala, cocina, baños, garaje y eléctricos.
  - Bodega: lo mismo de la oficina, más la sección Oficina.
  Garaje y depósito aparecen cuando el paso Datos dice que tiene parqueadero o depósito. Cualquier otra sección se agrega con
  **+ Agregar espacio** (al final de las pestañas, en cualquier paso, varias a la vez) y se puede quitar si sobra; se muestra
  siempre si ya tiene filas.
- Usabilidad: preguntas cortas (Sí/No, tipo, categoría, transporte) como botones; cada Sí/No agrupa los campos que dependen de
  él; indicador "Paso X de N"; al intentar guardar se marcan en rojo los campos y pestañas que faltan y se desmarcan al
  completarlos; quitar una fila se puede deshacer. En el documento el estado sale con color (Bueno verde, Regular amarillo,
  Malo rojo).
- Pisos: con varios pisos las pestañas se agrupan como en la revisión antes de la ocupación: **Piso 1, Piso 2…** con sus
  áreas comunes (elementos principales, sala, cocina, patio, balcón, terraza, oficina; una pestaña por piso que solo
  muestra y agrega las filas de ese piso, sin elegir el piso en cada fila) y sus habitaciones y baños, y al final
  **General** (garaje, depósito, bodega, eléctricos, otros, baño de emergencia). Los muebles también guardan su piso.
  Las pestañas de cada piso van en un recuadro con su nombre y el paso abierto lleva una franja azul oscuro con el piso.
  Con varios pisos se indica cuántas habitaciones y baños hay en cada piso. Cada uno guarda su piso (`piso_habitacion_*`,
  `piso_bano_*`) y su tipo (`tipos_espacios`, JSON). En las áreas comunes cada fila guarda su piso (`piso_<sufijo>` dentro de la fila).
  Un inventario nuevo toma de la revisión antes de la ocupación del ticket (`inventoryReviewRooms`) el piso y el tipo de cada
  habitación y baño, y con eso las cantidades por piso; así no queda todo en el Piso 1. Un borrador que ya existía conserva lo
  que tenía (se corrige en Datos o con «Empezar de nuevo»).
- Tipo de negocio y destinación no se editan: salen como dato fijo y se guardan del inmueble, del caso o del contrato
  (`inventoryBusinessFields`); editar el inventario los conserva y «Copiar un inventario anterior» no los trae.
- Botones de cada sección: **+ Fila** y **Dictar** (y en Muebles **+ Mueble o enser** y **Dictar**) van debajo de las filas,
  donde el funcionario termina de llenar. El campo **Observaciones** de cada fila tiene su propio micrófono: graba, transcribe
  (`ajax_handler_inventory_voice` con `solo_texto=1`, que devuelve solo el texto sin interpretar filas; si el servidor no
  responde usa el reconocimiento de voz del navegador) y lo pone en esa observación con la primera letra en mayúscula.
- Eléctricos: lo que se registra como eléctrico en cualquier sección (tomas, interruptores, lámparas, apliques…, comparado
  con el glosario 668 en singular o plural) se copia solo a Elementos eléctricos al guardar, con el lugar donde está. Esas
  copias llevan `origen_electricos` en la fila y se recalculan en cada edición; a mano solo se agrega lo que no está en ninguna
  sección (contador, caja de fusibles). El glosario 668 tiene: teléfonos, citófonos, interruptores, tomas, rosetas, contador
  luz, caja de fusibles, lámparas, apliques, plafón, luminarias, ojo de buey, bombillos, extractores, circuitos eléctricos y
  timbre (los seis últimos agregados el 2026-12-17). Un eléctrico con otro nombre se reconoce agregándolo a ese glosario.
- Sugerencias: glosarios más lo aprendido de los últimos 150 inventarios Nuevo (`storage/data/inventory-suggestions.json`, semanal).
- Observaciones aprendidas: por cada elemento se guardan hasta 8 observaciones usadas al menos dos veces (sin "Ninguna", "N/A"…,
  y uniendo variantes con errores de digitación, pero no cantidades distintas). Se ofrecen como lista del campo Observaciones:
  no se llenan solas. Al entrar al campo con "Ninguna" queda seleccionado para escribir encima; escribir el elemento actualiza la lista.
  Un archivo de sugerencias anterior (sin `observations`) se recalcula solo.
- Los campos de fila (elemento, cantidad, material, observaciones) usan una lista propia (`data-suggest` → `.scm-inv-suggest`),
  no la del navegador: esa se filtraba por el valor ya escrito y, con "Madera" puesto, no mostraba nada. Al tocar el campo salen
  todas las opciones (la actual con ✓), al escribir se filtran y se eligen con un toque o con flechas + Enter. Los materiales
  también se agrupan sin variantes de tilde u ortografía. Una fila nueva solo trae el elemento: cantidad, material, estado y observación
  vacíos (se eligen al tocar el campo; la observación vacía se guarda como "Ninguna"). El **estado es obligatorio** (el
  servidor ya no supone "Bueno"; «Todo en Bueno» lo llena rápido). **Siguiente**, «Ir al cierre» y las pestañas no dejan avanzar
  si en el paso (o en los que se saltan) falta algo obligatorio: se queda ahí, dice qué falta y lo marca. La revisión antes de la
  ocupación hace lo mismo, también al saltar con las pestañas.
- La lista tiene estos grupos: "Más usados para este elemento" (lo aprendido), "Ya usados en este inventario" (materiales u
  observaciones escritos en otras filas de cualquier espacio, sin repetir) y, en Material, "Otros materiales" (los aprendidos de
  cualquier elemento y una lista base), así siempre hay opciones; Cantidad ofrece 1 a 10, "Todo el espacio", "Un juego"… Va en el `body` con posición fija: se abre hacia
  abajo o hacia arriba según el espacio, mide como máximo 320 px, se desplaza por dentro y sigue al campo al desplazar la página. En tablet y celular, cuando el teclado achica la pantalla
  (o se gira el equipo) la lista se reubica en el área visible (`visualViewport`) en vez de cerrarse, así sale apenas se toca el campo.
- Dictado: el micrófono lo permite `Permissions-Policy: microphone=(self)` en `public/.htaccess` (antes estaba en `()` y el
  navegador lo bloqueaba siempre). Requiere `MINIMAX_API_KEY` en el `.env` del servidor (la misma del asistente de crear caso). Con el plan de suscripción
  se usa `MiniMax-M3.1-Flash`; se cambia con `MINIMAX_INVENTORY_MODEL`. El navegador envía WAV porque MiniMax no acepta webm.
  El audio no se guarda. Mientras graba se ve una animación de "Escuchando…" (con el dictado del navegador también el texto en vivo);
  al terminar, las filas se agregan solas a la tabla, se editan ahí mismo y el aviso trae "Deshacer". Si no se entiende ningún
  elemento lo dice. Si falla la transcripción, ofrece el dictado del navegador.

## Permisos

Acciones `inventory_manage` e `inventory_delete`. Pestañas `revisiones_ocupacion` e `inventarios_entrega` (hasta guardar permisos
las ve quien ve casos de entrega) y `herramienta_duplicar_inventario` (hay que activarla por cargo).

## Columnas nuevas

```bash
php bin/cct-add-fields.php inventario informacion_adicional_del_inmueble_tab cantidad_pisos="Cantidad de pisos" --aplicar
php bin/cct-add-fields.php inventario complementarios_tab incluir_anexos="Incluir en anexos del contrato" id_reporte_administrativo="Reporte administrativo" --aplicar
php bin/cct-add-fields.php inventario inventario balcon:repeater="Balcón" terraza:repeater="Terraza" deposito_inventario:repeater="Depósito" bodega:repeater="Bodega" oficina:repeater="Oficina" --aplicar
php bin/cct-add-fields.php inventario muebles_enseres_tab balcon_muebles:repeater="Balcón (muebles)" terraza_muebles:repeater="Terraza (muebles)" deposito_inventario_muebles:repeater="Depósito (muebles)" bodega_muebles:repeater="Bodega (muebles)" oficina_muebles:repeater="Oficina (muebles)" --aplicar
php bin/cct-add-fields.php inventario informacion_adicional_del_inmueble_tab tipos_espacios:textarea="Tipo de cada habitación y baño" --aplicar
```

Pruebas: `php tests/inventory-public-check.php`, `php tests/inventory-flow-check.php` y `node tests/inventory-form-check.cjs`.

## Muebles y enseres (Amoblado)

- No hay pestaña aparte: cada espacio muestra, debajo de sus elementos, el bloque "Muebles y enseres" con su propio
  "+ Mueble o enser" y dictado. El contador de la pestaña suma elementos y muebles. Si es "No amoblado" el bloque no sale
  y los muebles no se guardan.
- Campos por fila: descripción, cantidad, estado y observaciones. Es la estructura del repeater `<espacio>_muebles`
  (`descripcion_*`, `cantidad_*`, `estado_*`, `observaciones_*`); no tiene material ni marca. En los inventarios
  amoblados reales (1.055 filas revisadas) la marca, el color y el material se escriben dentro de la descripción
  ("Nevera M/Mabe 2 puertas", "Cucharas metálicas") y muchos enseres no tienen marca, así que no se agregan columnas.
- La descripción es un área de texto que crece: los inventarios anteriores traen listas de varias líneas y un input
  las juntaba en una sola al editar. El informe respeta esos saltos de línea (`white-space: pre-line`).
- Las claves antiguas de JetForm `texto_cantidad_*`, `ninguna_*` y `estado_*_final_muebles` no se usan en ningún módulo.
- "Agregar rápido" de muebles: `InventorySuggestions` aprende hasta 24 muebles por espacio de los últimos 150 inventarios
  amoblados (de cualquier tipo). De cada línea de las listas antiguas toma el nombre corto: sin la cantidad inicial, sin
  encabezados terminados en ":", hasta la primera cifra o "C/", "M/", "con", "marca"…, máximo tres palabras y sin colores ni
  tamaños al final. Une plurales y tildes ("Ollas"/"Olla", "Sofa"/"Sofá") y solo sugiere lo que aparece al menos dos veces.
  El botón agrega la fila con cantidad vacía. El bloque también tiene "Todo en Bueno".

## Diseño adaptable

- El popup del inventario y de la revisión antes de la ocupación usa hasta 1280 px de ancho.
- Las filas de elementos se acomodan al ancho real del popup (container query `scm-inv`), no al de la pantalla:
  tabla completa desde 880 px, dos líneas por fila en tablet (elemento, cantidad y material / estado y observaciones)
  y tarjeta en celular (menos de 560 px). La cantidad siempre deja leer valores como "Todo el espacio".
- `tests/inventory-form-check.cjs` y `tests/delivery-review-wizard-check.cjs` comprueban 1366, 1024, 768 y 390/380 px.
