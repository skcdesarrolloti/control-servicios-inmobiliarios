# Desocupaciones: plan, avisos, copropiedad e informe

## Por qué

Las cartas de terminación y de no prórroga que entraban por Guardian (o se creaban en el panel) se contestaban, pero el contrato no salía en **Contratos por terminar** del mes en que termina. La vista de Cartera solo leía casos de **Recibo de inmuebles**, y la contractual solo la `fin_contrato` del contrato, que muchas veces no se actualiza tras una prórroga. Ejemplo real: la no prórroga del contrato 688 (caso 10830) termina el 10/12/2026 y no tenía recibo, así que no aparecía en diciembre.

## Plan de desocupaciones (`ContractVacatePlan`)

Una fila por contrato que se va a desocupar. La fecha sale de:

1. **Aviso de desocupación** registrado en Contratos de arrendamiento.
2. **Caso de Recibo de inmuebles** abierto (`fecha_terminacion_contrato`).
3. **Carta de terminación o no prórroga contestada** (estado o estado administrativo contestado, no anulada): su `fecha_terminacion_contrato` o, si no la tiene, el `fin_contrato` del contrato.

Entre aviso y recibo manda el más reciente; la carta solo manda si no hay aviso ni recibo. Las demás fuentes quedan como apoyo en la columna **Origen**. Un recibo cerrado solo cuenta si el contrato ya está recibido (explica de dónde salió).

**Imprevisto**: aviso con motivo no previsto (multa de tres cánones, permiso del propietario, mutuo acuerdo, cesión, restitución u otro) o salida más de 15 días antes del fin del contrato.

**Copropiedad**: contrato con `propiedad_horizontal = Si` o `id_copropiedad`. Se pinta en ámbar en las dos vistas de Contratos por terminar y en el informe.

Lo usan:

- **Actividades de Cartera › Desocupaciones › Por terminar** (antes opción propia del menú; ahora es la segunda pestaña de Desocupaciones, junto a **Realizadas**, y la ve quien ve Desocupaciones; la ruta `?tab=metricas_por_terminar` y el botón de los popups siguen abriéndola): lista **todos** los contratos vigentes (Entregado o Por recibir), también los del año que viene. Cada uno va en el mes de su salida confirmada (recibo, carta contestada o aviso) o, si no la tiene, en el de su `fin_contrato` ("Sin aviso de salida"). Con un año elegido, el resumen muestra sus **doce meses** (también los vacíos) con contratos por terminar, con salida confirmada, sin aviso, copropiedad que sale y canon; tocar un mes abre su detalle. Filtro de situación (con salida / sin aviso), columna Origen, copropiedad en ámbar solo para los que salen, aviso de contratos con fecha fin vencida sin aviso (posible prórroga sin actualizar) y de contratos sin fecha fin. El Excel incluye situación, fin del contrato y estado. El acordeón "Por desocupar" (contratos Por recibir) de Desocupaciones se quitó: esos contratos salen aquí.
- **Por terminar abre en "Próximas salidas"**: este mes y todos los siguientes, también los del año que viene (no importa si seguimos en el año actual), mes a mes y con el total de cada mes. En Año también están **Vencidas sin recibir** (meses anteriores, normalmente contratos renovados sin actualizar la fecha fin), Todos los años y cada año. Tocar un mes en el resumen abre ese mes de su año.
- **Actualizar fecha fin de contratos renovados** (acción `contract_end_date_update`, en Permisos por cargo junto a Desocupaciones; sensible: hasta guardar permisos solo la tienen los cargos administradores 11, 12, 13 y 14). En Por terminar, cada contrato **sin aviso de salida** tiene el botón *Actualizar fecha fin* (popup con la fecha actual, la nueva, por defecto el próximo aniversario que no haya pasado, y un motivo opcional). *Actualizar fechas con Excel*: plantilla con los contratos sin aviso de la vista (Contrato, Inmueble, Dirección, Arrendatario, Fin actual, Nueva fecha fin), se sube (.xlsx, .xls, .csv o el mismo .xls de la plantilla, hasta 5 MB y 2.000 filas), se ve qué se actualiza y qué se omite con su motivo, y se confirma. Se omite: contrato que no está Entregado o Por recibir, con salida confirmada (recibo abierto, carta contestada o aviso), fecha no válida, anterior a la actual o al inicio, igual a la actual o repetido en el archivo. Guarda `fin_contrato` como la medianoche de Colombia (igual que JetEngine) y deja constancia en el historial del contrato y del inmueble ("Actualización de fecha fin", con la fecha anterior, la nueva y el motivo) con el `id_empleado` real (`ContractEndDates`, `ajax_handler_contract_end_date`). Después se recargan los contratos y el contrato pasa al mes de su nueva fecha.
- **Herramientas › Actualizar fechas fin** (`?tab=herramienta_fechas_fin`): la misma actualización, uno a uno y con Excel, sin pasar por Cartera. Abre en *Por revisar* (vigentes con la fecha vencida o sin fecha), con *Terminan en 60 días*, *Todos los vigentes* y un buscador por contrato, inmueble, dirección, arrendatario o propietario. Los que tienen salida confirmada se ven sin botón. No tiene permiso propio: la ve quien tiene la acción `contract_end_date_update` (`END_DATES_TAB`). Los popups son los mismos de Por terminar (`admin-contract-end-dates.js`) y la lista sale de `ContractEndDates::review()`. También se actualiza uno a uno en el liquidador de un crédito pendiente.
- **Detalle mes a mes** (Ocupaciones y Desocupaciones, realizadas y pendientes): con el año entero (o todos los años) y sin un mes elegido, el detalle va de enero a diciembre en una sola tabla, cada mes con su franja (mes y cantidad de contratos), sus contratos y su fila **Total del mes** (contratos, canon, administración y total); al pie, el **total del año** (o total general). Con un mes elegido es la tabla de siempre, por páginas. El Excel exportado lleva las mismas filas de total por mes y el total final.
- **Resumen por mes** (acordeón cerrado; se recuerda abierto): con un año elegido, sus doce meses con el total, vivienda, comercio, canon y canon promedio, más una columna con lo pendiente del mismo mes (Pendientes por entrega o Por terminar); con todos los años, un renglón por año. Tocar un mes o un año abre su detalle. Igual en Métricas › Ocupaciones / Desocupaciones.
- **Actividades de Cartera › Ocupaciones › Pendientes por entrega** (`?tab=cartera_por_entregar`; la ve quien ve Ocupaciones): contratos **Por entregar** en el mes en que se espera entregar el inmueble: `fecha_entrega` si ya se programó, si no `fecha_posible_entrega` de la hoja de cierre (`jet_cct_cierres`) y si no `inicio_contrato` (`ContractMovementsReport::pendingDeliveries`). Mientras el contrato dice "No asignado", arrendatario, dirección, canon, tipo, destinación y funcionario salen de la hoja de cierre. KPI de atrasadas (fecha prevista vencida y sigue Por entregar) y de contratos sin crear; los que no tienen ninguna fecha van en una nota aparte con su fecha de creación. No cuentan como ocupación hasta que se entregan.
- **Actividades contractuales › Contratos por terminar**: cada tarjeta muestra la salida prevista y la copropiedad, y suma los contratos que salen en el mes aunque su `fin_contrato` sea de otro mes.
- El popup **Contratos por desocupar del mes** (antes solo recibos), con los que salen en los próximos 30 días aunque sean del mes siguiente.
- El popup grande **Bloquear en copropiedad · inmuebles por salir**.
- El **Informe de cartera** (sus pendientes, imprevistos y atrasadas).

No cambia el estado de contratos ni de casos.

## Avisar desocupación

**Contratos de arrendamiento › Más › Avisar desocupación** (contratos Entregados o Por recibir). Pide fecha prevista, motivo y observación (obligatoria si el motivo es Otro). Un aviso nuevo reemplaza al vigente; anular pide confirmación y razón. Todo queda en el historial del contrato y del inmueble. Tabla de negocio: `wp_scm_contract_vacate_notices` (se crea sola).

- Permiso: **Permisos › Acciones › Contratos de arrendamiento › Avisar desocupación del contrato de arrendamiento**.
- Aviso interno: **Notificaciones internas › Contratos › Aviso de desocupación**.

## Popup de copropiedad

Activar por cargo en **Permisos por cargo › Alertas › Contratos › Bloquear en copropiedad · inmuebles por salir**. Lista los inmuebles en propiedad horizontal que salen en los próximos 30 días (o ya debían salir este mes) para hacer el bloqueo en el programa contable. Solo avisa: no registra nada.

## Informe de cartera

**Actividades de Cartera › Informe de cartera** (permiso de pestaña `cartera_informe_desocupaciones`). El funcionario escoge el mes, revisa la vista previa: **ocupaciones** y **desocupaciones realizadas** con la tabla completa de Cartera › Ocupaciones / Desocupaciones (fecha, contrato, inmueble, dirección, arrendatario, tipo, destinación, funcionario, duración, días de gracia o permanencia, % derechos, % administración, canon, administración, total, estado, estado y observaciones SIMI, con totales y el resumen de vivienda y comercio), pendientes por desocupar con fecha, **próximas salidas confirmadas** de los meses siguientes (también del año que viene, agrupadas por mes con su canon, para tenerlas en cuenta en pagos y facturación; el correo trae su cantidad), imprevistos y atrasadas de los 90 días anteriores, escribe su análisis sobre un borrador con las cifras y genera el informe. Al generarlo se guardan las cifras de ese momento (`wp_scm_vacate_reports`) y se crea el **PDF** del informe con `HtmlPdfRenderer` (el mismo servicio de las actas; CSS `public/assets/css/vacate-report.css` con la fuente local Noto Sans). Si el servicio de PDF no responde, el informe se guarda igual y el PDF se intenta de nuevo al enviarlo; sin PDF no se envía. Luego lo envía por correo (con el PDF **adjunto** y un botón al enlace en línea) y/o WhatsApp (con el PDF como **documento** del mensaje) a los funcionarios que escoja: salen marcados los de **Notificaciones internas › Contratos › Informe de cartera (destinatarios sugeridos)**, por ejemplo gerencia.

El informe se abre en `public/informe-desocupaciones.php`: con sesión del panel abre directo; sin sesión exige el enlace firmado (`expires` + `sig`, 180 días). No muestra sucursal, cierra con **Realizado por** y tiene impresión compacta.

## Plantilla de WhatsApp `scm_informe_cartera_v1`

Mientras Meta no la apruebe, los WhatsApp del informe fallan en la cola; los correos salen igual. Definición para la API: `docs/whatsapp-informe-cartera-template.json`.

1. Meta Business Suite › **Administrador de WhatsApp › Plantillas de mensajes › Crear plantilla** (la misma cuenta del panel).
2. Categoría: **Utilidad**.
3. Nombre: `scm_informe_cartera_v1`.
4. Idioma: **Español (COL)**.
5. Tipo de variables: **Número**.
6. Encabezado: **Documento**. Meta pide un PDF de muestra: sube cualquier PDF (por ejemplo, uno generado desde el panel). El panel envía el PDF real de cada informe.
7. Cuerpo (tal cual, con sus saltos de línea):

```text
Hola {{1}}.

{{2}} te compartió el informe de cartera de {{3}}.

Ocupaciones: {{4}}.
Desocupaciones realizadas: {{5}}.
Pendientes por desocupar: {{6}}.
Imprevistos: {{7}}.

Adjuntamos el informe en PDF. También puedes consultarlo en el botón.
```

   Ejemplos: `{{1}}` Gerente General · `{{2}}` Coordinadora de Cartera · `{{3}}` diciembre de 2026 · `{{4}}` 5 · `{{5}}` 3 · `{{6}}` 9 · `{{7}}` 2.

8. Pie de página: `SKC SuCasa Inmobiliaria`.
9. Botón **Visitar sitio web**: texto `Ver informe`, URL **Dinámica** `https://sucasainmobiliaria.com.co/{{1}}`, ejemplo `control-servicios-inmobiliarios/public/informe-desocupaciones.php?numero=7&expires=1797000000&sig=0a1b2c`.
10. Enviar a revisión. Cuando Meta la apruebe, el panel la usa sola.

## Verificación

```sh
php tests/contract-vacate-plan-check.php
node tests/contracts-ending-metric-check.cjs
node tests/vacate-report-ui-check.cjs
node tests/contracts-ending-ui-check.cjs
```
