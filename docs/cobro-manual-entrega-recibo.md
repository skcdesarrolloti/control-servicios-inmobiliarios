# Cobro manual en casos de entrega y de recibo

En los casos de **Entrega de inmuebles** y **Recibo de inmuebles**, *Acciones del caso › Complementarias › Cobro manual*
crea un reporte administrativo para cobrar lo que el caso no cobró solo (una visita adicional, un recibo hecho por fuera
del panel…). Código: `src/App/Concerns/HandlesManualCaseCharges.php` (acción `scm_cobro_manual`, tipo `cobro_manual` del
editor del caso en `scm-admin.js`).

- **Permiso:** `admin_report_manage` («Reportes administrativos: crear reportes desde un caso…»), el mismo del formulario
  de *Reportes administrativos*. Además el funcionario debe poder ver el caso.
- **Solo con el caso abierto:** con el caso cerrado (estado o estado administrativo Cerrado/Resuelto/Finalizado) el
  botón no sale y el servidor rechaza el cobro.
- **Qué se cobra:** en los casos de **entrega, solo transporte** (el servicio lo cobran el inventario, la revisión y el
  acta; el servidor rechaza otro cobro). En los de **recibo**, servicio y transporte, solo servicio o solo transporte.
  El servicio sugerido es la tarifa del caso
  (doble si es amoblado, de 2 pisos o más o de más de 3 habitaciones, con el inventario del contrato) y el transporte el
  configurado (`valor_transporte` × 2); los dos se pueden cambiar.
- **Tipo de reporte:** en entrega `Entrega` o `Revision antes de la ocupacion`; en recibo `Recibo` o
  `Revision antes de la desocupacion`.
- **Evidencia escrita** obligatoria: queda en la descripción del reporte («cobro manual de …») y en el historial del caso.
- **Máximo 2 reportes por caso**, como los del inventario, las revisiones y las actas: el cobro suma al contador
  `reportes` del caso (y `tuvo_reporte = Si`); con 2 el formulario no sale y el servidor lo rechaza (el contador se lee
  dentro de la transacción).
- El reporte lleva contrato, inmueble, arrendatario, sucursal, `id_contrato`, `id_inmueble` e `id_estudio_aseguradora`
  del caso, en estado Pendiente / no exportado / no pagado. No cambia el estado del caso.

El mismo reporte (`caseChargeReport`) lo usa el **recibo con la aseguradora** (docs/recibo-inmueble-nativo.md).

Pruebas: `tests/receipt-check.php` (secciones 8 y 9) y `tests/receipt-form-check.cjs`.
