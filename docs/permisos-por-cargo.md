# Permisos por cargo

Se abre en **Configuración › Permisos y popups** (una sola entrada del menú: antes Permisos y Popups y avisos eran dos). El modal tiene dos pestañas:

- **Pestañas y acciones**: las secciones del menú del header (Inicio, Gestión de casos, Actividades administrativas con sus subgrupos, cartera, contractuales, Notificaciones, Herramientas y Métricas). Cada pestaña lleva debajo, en «Acciones», los botones de su tema, como las subpestañas del panel comercial. Las acciones que no son de una pestaña tienen fila propia: **Ficha del caso**, **Registros que ve** (Mantenimiento) y **Gestor organizacional**. La ubicación de cada acción está en `dashboardActionTabMap()` y las secciones las arma `dashboardPermissionSections()` (`RendersDashboard`); una acción nueva sin ubicar sale en **Otras acciones** hasta agregarla al mapa. Ubicarla bajo una pestaña es solo visual: la acción sigue siendo independiente y funciona donde aparezca su botón aunque la pestaña esté apagada. Dentro de su pestaña se quita el prefijo «Tema: » de la etiqueta (la completa queda en el `title`).
- **Popups y avisos**: ver `docs/popups-y-avisos.md`. Los tipos de vencimiento salen en una sola tabla con dos columnas, **Atiende** y **Recordatorio**.

Detalles de cada parte:

- **Pestañas**: una por opción del menú del header (también Ocupaciones, Desocupaciones y Ocupaciones vs Desocupaciones por separado), en sus mismos grupos (Inicio, Gestión de casos, Actividades administrativas, Actividades de cartera, Actividades contractuales, Notificaciones y Métricas). La lista está en `dashboardPermissionTabs()` y los grupos en `renderDashboardPermissionsModal()`. Las claves internas `calendario_actividades` (panel Inicio), `actividades_contractuales` y `metricas` ya no se marcan: se activan si alguna de sus opciones lo está (`DERIVED_DASHBOARD_TABS`). Los permisos guardados con el formato anterior se traducen a lo que el cargo veía (`expandLegacyDashboardTabs()`) hasta que se guarden de nuevo, cuando se registra `dashboard_tab_permissions_known_keys`. Desde entonces cada opción es independiente: por ejemplo, **Casos abiertos** ya no habilita Inicio ni las solicitudes contractuales, y **Cotizaciones** ya no añade **Órdenes** si se desmarca.
- **Acciones**: el catálogo está en `dashboardActionPermissionCatalog()`. Cada acción se valida en el servidor con `canUseDashboardAction()` o `requireDashboardAction()`. `tests/dashboard-action-permissions-check.php` falla si el código exige una acción que no está en el catálogo.

- **Alertas**: los popups que ve cada cargo al entrar a Inicio. El catálogo está en `dashboardAlertCatalog()` y lo guardado en `dashboard_alert_permissions` (cargo → alertas); **Vencimientos administrativos** conserva `admin_due_popup_cargo_ids`. Las alertas nuevas nacen apagadas.

## Alertas nuevas

1. Agrega la alerta a `dashboardAlertCatalog()`.
2. Devuelve sus grupos en `ajax_handler_dashboard_alerts`: `key`, `label`, `hint`, `icon`, `count` y `rows` (`date`, `title`, `meta`, `badge`, `button`, `action`). Valida también el permiso de ver esa información.
3. Si la fila abre algo nuevo, agrega su `action.type` en `dashboardAlertActionHtml` (`admin-dashboard-runtime.js`).

Para que la alerta tenga su propio popup, el grupo lleva `popup` con el título del tema; los grupos con el mismo `popup` van juntos. `popup_note` reemplaza el subtítulo, `show_all` muestra todas las filas en lugar de las primeras 18 y `popup_action` (`label`, `tab`) agrega un botón que abre esa opción del menú; envíalo solo si el cargo tiene la pestaña.

Vencimientos sale primero y después cada tema, uno al cerrar el otro, porque Swal muestra un popup a la vez. Si el funcionario va a atender algo desde un popup, los siguientes esperan a que vuelva a Inicio. Salen al entrar a Inicio, en cada clic en Inicio y cada hora en cualquier pestaña, sin interrumpir a quien está escribiendo o tiene un popup abierto. La hora se cuenta desde la última vez que los popups pudieron salir: cargar otra pestaña no la reinicia. Cerrarlos pide confirmación.

**También mostrar en** (`dashboard_alert_tabs`, `DashboardAlertTabs`): cada popup tiene, por cargo, un botón para elegir pestañas donde sale además de lo anterior. Sale al entrar a esa pestaña, solo con las alertas elegidas para ella y máximo una vez por hora en cada pestaña. Esa hora es propia de la pestaña (se guarda en el navegador) y no reinicia el aviso general. Se conserva la regla de que, con el popup general activo, los temas no salen.

**Popups por tema** (`ADMIN_DUE_THEME_POPUPS`): Preventivas, Servicios públicos, Mantenimiento, Contractual y Casos jurídicos. Cada uno se activa por cargo y muestra lo vencido o para hoy de los tipos que el cargo atiende, con el total del cargo en las tarjetas y en la lista solo lo asignado a quien entra. Si el cargo tiene el popup general, los temas no salen, para no repetir tareas.

La alerta **Ver todos los vencimientos en su pestaña** (`vencimientos_ver_todos`) hace que la pestaña Vencimientos muestre todos los tipos, con sus filtros y totales, aunque el cargo no los atienda ni tenga esas pestañas. No cambia el popup ni el recordatorio diario, y no abre ningún popup por sí sola.

La pestaña Vencimientos también lista, con su filtro, las **Preventivas pendientes** y los **Servicios públicos pendientes** que el popup solo resume. Con todos los filtros marcados, su tarjeta **En control** es igual al globo del menú: lo vencido más todas las revisiones de servicios públicos pendientes, aunque aún no venzan. Con **Ver todos**, el globo cuenta lo mismo que la pestaña desde que carga la página, y el popup sigue con lo que atiende el cargo.

En el popup de Vencimientos, las tarjetas por tipo son las que el cargo atiende (un tipo desmarcado no aparece, uno marcado sin pendientes sale en 0). La lista **Casos con mayor tiempo de atraso** muestra solo los asignados a quien entra: el `id_empleado` del caso, igual que Mis casos, o el responsable directo cuando no hay caso (anexos de contrato, casos jurídicos). Los totales siguen siendo los del cargo.

## Cotizaciones, órdenes, actas y preventivas: Mi portafolio

En **Acciones › Cotizaciones, órdenes, actas y preventivas: qué registros ve** está `maintenance_view_all`:

- **Sin el permiso** el funcionario solo ve **Mi portafolio**: cotizaciones y órdenes que realizó, creó o coordina (`id_empleado`, `cct_author_id`, `id_coordinador`), actas que hizo o de casos a su cargo, y preventivas de casos asignados a él. El filtro **Ver** sale fijo en *Mi portafolio*.
- **Con el permiso** (y los administradores de permisos) ve todo y el filtro **Ver** permite elegir *Todos los funcionarios* o *Mi portafolio* (`scm_portafolio=mio`, resuelto en `maintenanceOwnRecordsEmployeeId()`).

**Dentro de un caso no aplica**: quien puede abrir el caso ve sus cotizaciones, órdenes y acta aunque sean de otro funcionario (`canViewCaseQuotes()`, la misma regla con la que el panel abre casos). Los botones de cada acción siguen con su propio permiso. Al abrir una cotización puntual se busca por número exacto (`scmqt_cotizacion_exact`), y las listas vacías avisan que el cargo solo ve su portafolio.

El servidor impone la regla en las listas aunque se manipule el formulario. Es un permiso sensible: los cargos nuevos nacen sin él.

## Reportes administrativos: crear, editar y ver

Antes eran un solo permiso; ahora son tres, todos sensibles:

- `admin_report_manage`: **crear** reportes (*Crear reporte administrativo*, *Añadir transporte por visita* y **Cobro manual** del caso), a nombre propio o de otro funcionario.
- `admin_report_edit_values`: **editar** servicio y transporte de reportes sin exportar ni pagar. Sin `admin_report_view_all`, solo los propios.
- `admin_report_view_all`: **ver** los reportes y cuentas de cobro de otros funcionarios. Crear la cuenta de cobro de otro exige además `admin_report_manage`.

Hasta guardar los permisos, los dos nuevos los hereda quien ya tenía `admin_report_manage`.

## Contratos por desocupar

El popup **Contratos por desocupar** (alerta `contratos_por_desocupar`) lista los casos de **Recibo de inmuebles** cuya `fecha_terminacion_contrato` cae en el mes en curso (`ContractReceiptCases`), separados en **Por recibir** (caso abierto) y **Ya cerrados**. La casilla del cargo basta para verlo, porque cartera lo necesita sin acceso a contratos ni métricas.

**Actividades de cartera › Contratos por terminar** (`metricas_por_terminar`) usa los mismos casos, pero solo los que faltan por recibir: caso abierto y contrato que no figure como recibido. Abre en el mes en curso.

**Actividades de cartera › Aumentos** (`metricas_aumentos`) lista las cartas de aumento por su fecha (`ContractIncreases`), con el valor anterior y el nuevo, y abre en el mes en curso. `valor_canon` del contrato no cambia con la carta, por eso los valores salen de ella. Las cartas antiguas no guardan el valor anterior: se toma el de la carta previa o se calcula con el porcentaje, marcado como *calculado*.

Actividades de cartera también ofrece **Ocupaciones** y **Desocupaciones** (`cartera_ocupaciones`, `cartera_desocupaciones`): son las mismas vistas de Métricas con su propio permiso, para que cartera las vea sin tener Métricas.

Estas cuatro opciones están en el grupo Actividades de cartera. Hasta que se guarden los permisos, las ve quien ya tiene Gestiones de Cobro o Auditoría Canon y Aseguradoras.

## Recordatorio diario

En **Alertas › Recordatorio diario** se activa por cargo el correo y el WhatsApp. Sale de lunes a sábado, sin festivos, desde las 9:00 a. m. de Colombia, con las tareas del calendario de vencimientos de ese cargo que ya vencieron o vencen hoy. Quien no tiene tareas no recibe nada.

## Vencimientos por cargo

En **Alertas** cada cargo tiene dos grupos con los 13 tipos de vencimiento (`adminDueTypeLabels()`):

- **Vencimientos que atiende** (`dashboard_due_type_permissions`): decide el calendario, sus filtros, el contador y el popup. El tipo también exige la pestaña en `ADMIN_DUE_TYPES_BY_TAB`. Los resúmenes del popup siguen a sus tipos: *Preventivas pendientes* a los de preventivas y *Servicios públicos pendientes* a *Servicios críticos*.
- **Tipos que entran en el recordatorio diario** (`dashboard_due_reminder_types`): recorta lo anterior solo para el correo y el WhatsApp, que siguen siendo un único mensaje al día por funcionario.

Un cargo que nunca se ha guardado conserva todos los tipos de sus pestañas. Al guardar, lo desmarcado queda desmarcado, y un tipo nuevo nace apagado para los cargos ya guardados.

Producción corre el worker global `shared-notifications/worker-hostinger.php`, que solo entrega la cola: hace falta un cron propio cada 15 minutos con `bin/send-daily-task-reminder.php` (`bin/queue-worker.php` también lo ejecuta, si se llega a usar). Solo envía una vez al día y después de las 12:00 m. ya no sale. La plantilla de WhatsApp es `scm_recordatorio_tareas_v1` (`docs/whatsapp-recordatorio-tareas-template.json`).

## Acciones nuevas

Cuando se agrega una acción al catálogo, los cargos conservan lo que podían hacer antes hasta que alguien guarde los permisos:

- Si la acción se separó de otra (por ejemplo, **Cambiar financiamiento** de **Editar cotización**), la heredan los cargos que tenían la acción original. Ese mapa está en `applyNewDashboardActionDefaults()`.
- Si antes solo se exigía la pestaña, queda permitida.
- Las acciones sensibles (`SENSITIVE_DEFAULT_ACTIONS`) solo las conservan los cargos administradores.

Al guardar permisos se registra `dashboard_action_permissions_known_keys` y desde ahí lo guardado es la configuración real. Si agregas una acción, añádela al catálogo y a `dashboardActionTabMap()` (bajo la pestaña de su tema); `LEGACY_DASHBOARD_ACTION_KEYS` no se modifica.

## Botones en el panel

- El runtime del panel no incluye las acciones AJAX que el cargo no tiene (`filterRuntimeActionsByPermission()`).
- `admin-dashboard-runtime.js` oculta con una regla CSS los botones de esas acciones, también los que se dibujan después.
- El servidor rechaza la petición aunque el botón aparezca.
