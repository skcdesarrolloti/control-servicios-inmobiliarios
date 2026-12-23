# Cobro manual en casos de entrega, de recibo, de mantenimiento y de preventiva

En los casos de **Entrega de inmuebles**, **Recibo de inmuebles**, **Mantenimiento** y **Preventiva** (ver abajo), *Acciones del caso › Complementarias › Cobro manual*
crea un reporte administrativo para cobrar lo que el caso no cobró solo (una visita adicional, un recibo hecho por fuera
del panel…). Código: `src/App/Concerns/HandlesManualCaseCharges.php` (acción `scm_cobro_manual`, tipo `cobro_manual` del
editor del caso en `scm-admin.js`).

- **Permiso:** `admin_report_manage` («Crear reportes y cobros manuales desde un caso», en *Reportes Administrativos*), el mismo del formulario
  de *Reportes administrativos*. Además el funcionario debe poder ver el caso.
- **Entrega y recibo, el botón sale siempre** (con el permiso). Con el **servicio ya cobrado**, el caso **cerrado**
  (estado o estado administrativo Cerrado/Resuelto/Finalizado) o los 2 reportes gastados, el formulario es **solo de
  transporte** (`only_transport`) y el servidor rechaza el servicio:
  - Si un reporte con servicio quedó con transporte 0, propone ese transporte (tipo y funcionario del reporte) y lo dice en la
    descripción («que faltó en el reporte #…»). Si no, es el transporte de otra visita.
  - Queda **a nombre del funcionario que hizo la visita**, máximo **2 de solo transporte por caso**. No suma al contador
    `reportes`, para no gastar el cobro del acta que aún falte, y el caso cerrado no cambia su `fecha_actualizacion` (la usa
    la encuesta de atención).
  - El formulario lleva cuántos transportes había (`transportes_cobrados`) y el reporte sin transporte
    (`reporte_sin_transporte`): un envío repetido no cobra dos veces.
- **Recibido con la aseguradora** (`recibido_con_aseguradora = Si`): también deja cobrar servicio aunque haya servicio cobrado
  y el caso esté cerrado, hasta los 2 reportes. Regla: `AdministrativeReportsService::manualChargeState()`.
- **Mantenimiento y preventiva** también se cobran con el caso cerrado (ver abajo).
- **Qué se cobra:** en los casos de **entrega, solo transporte** (el servicio lo cobran el inventario, la revisión y el
  acta; el servidor rechaza otro cobro). En los de **recibo**, servicio y transporte, solo servicio o solo transporte.
  El servicio sugerido es la tarifa del caso
  (doble si es amoblado, de 2 pisos o más o de más de 3 habitaciones, con el inventario del contrato) y el transporte el
  configurado (`valor_transporte` × 2); los dos se pueden cambiar.
- **Tipo de reporte:** en entrega `Entrega` o `Revision antes de la ocupacion`; en recibo `Recibo` o
  `Revision antes de la desocupacion`.
- **Evidencia escrita** obligatoria: queda en la descripción del reporte («cobro manual de …») y en el historial del caso.
- **Máximo 2 reportes por caso**, como los del inventario, las revisiones y las actas: el cobro suma al contador
  `reportes` del caso (y `tuvo_reporte = Si`); con 2 ya no se cobra servicio, solo transporte (el contador se lee
  dentro de la transacción).
- El reporte lleva contrato, inmueble, arrendatario, sucursal, `id_contrato`, `id_inmueble` e `id_estudio_aseguradora`
  del caso, en estado Pendiente / no exportado / no pagado. No cambia el estado del caso.

## Mantenimiento y preventiva: transporte por visita no atendida

En mantenimiento la revisión correctiva no cobra: el reporte (tarifa + transporte de ida y vuelta) se crea solo al guardar
la **cotización**, y el de la preventiva al guardar la **revisión**. Si el funcionario fue y no lo atendieron no hay nada
de eso, y el transporte se registra con *Cobro manual* en el caso (pestañas Mantenimiento y Preventiva, caso abierto o cerrado, mismo permiso):

- **Solo transporte**: propone `valor_transporte` × 2 y se puede cambiar. Tipo `Revision correctiva` o `Revision preventiva`
  (los que cuenta el costo-beneficio de mantenimiento); se propone el del caso.
- **Funcionario que hizo la visita** obligatorio: propone el asignado al caso. El reporte y su pago quedan a su nombre
  (`id_empleado`, `creador`); quien lo registra queda en `cct_author_id` y en el historial del caso.
- **Máximo 2 transportes por visita por caso.** Se cuentan los reportes de solo transporte del caso, también los de
  *Añadir transporte por visita* de Reportes administrativos; el cobro de la cotización no cuenta.
- La revisión preventiva o la cotización posterior crea su cobro aparte: no toma ni modifica un reporte de solo transporte
  (`AdministrativeReportsService::transportOnlySql()`).

### Servicio de una correctiva sin cotización

Cuando la reparación no lleva cotización (por ejemplo, le corresponde a administración), el servicio de la revisión nunca se
cobraría. Si el caso (abierto o cerrado) tiene revisión correctiva y no tiene cotización ni otro reporte con servicio, *Cobro manual*
ofrece además **servicio y transporte** o **solo servicio**:

- Propone la tarifa de mantenimiento (la misma de la cotización) y a quien hizo la revisión; el tipo es `Revision correctiva`.
- Se cobra **una sola vez** por caso y no gasta el máximo de visitas. El motivo va en la evidencia y en el historial.
- El reporte guarda `id_revision_correctiva`: si después se cotiza esa revisión, la cotización lo reconoce, no crea otro
  cobro ni cambia su valor o su evidencia.
- Un reporte hecho en *Reportes administrativos › Crear reporte administrativo* no queda ligado a la revisión: una
  cotización posterior sí podría cobrar otra vez.

El mismo reporte (`caseChargeReport`) lo usa el **recibo con la aseguradora** (docs/recibo-inmueble-nativo.md).

Pruebas: `tests/receipt-check.php` (secciones 8, 9 y 10), `tests/receipt-form-check.cjs` y
`tests/maintenance-report-transport-check.php`.
