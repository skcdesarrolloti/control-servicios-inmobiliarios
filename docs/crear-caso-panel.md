# Crear casos desde el panel

El botón **Nuevo Caso** en Métricas abre un popup interno con estilos de Tailwind. Permite buscar el contrato por número, inmueble SIMI, propietario o arrendatario (nombre, identificador o documento). Devuelve hasta 30 resultados por búsqueda y guarda el `_ID` del contrato seleccionado, conservando su número y datos del inmueble.

El formulario pide título, descripción, tema, departamento, funcionario responsable y si hay adjuntos. Los únicos departamentos disponibles son `Servicio al propietario`, `Servicio al arrendatario` y `Servicio a la copropiedad`. El servidor valida las mismas opciones que muestra el popup.

Los temas permitidos son: `Reparaciones necesarias`, `Reparaciones locativas`, `Mejoras utiles`, `Reparaciones voluntarias`, `Contable y tributaria`, `Certificaciones tributarias`, `Procesos juridicos`, `Solicitud contractual`, `Solicitud de servicios publicos`, `Otros servicios`, `Reparaciones antes de la entrega`, `Reparaciones antes del recibo` y `Servicio publico critico`.

**Asignar a** muestra funcionarios con `activo = Si` de los cargos habilitados en **Configuración → Permisos → Funcionarios visibles por cargo** (`dashboard_funcionario_cargo_ids`). El responsable debe tener correo válido; el servidor también exige que pertenezca a esos cargos al guardar. El creador se resuelve entre todos los funcionarios activos por su `id_empleado`, independientemente de que su cargo aparezca en la lista de asignación.

El panel también permite el tema `Servicio publico critico`, con el mismo valor de los casos de revisión de servicios públicos. Sugiere el departamento `Servicio al arrendatario`, que puede cambiarse antes de guardar.

El caso sigue la persistencia de `PublicTicketsService` utilizada por el bot, con origen `Panel administrativo` y creador `Funcionario`. El autor del CCT y el historial del inmueble usan el `id_empleado` real del creador. La creación queda auditada en el inmueble, sin insertar una respuesta automática en `historial_del_ticket`. Las filas antiguas sin contenido, adjuntos ni actividad relacionada se omiten en la presentación del historial, conservando sus datos. La asignación usa el `id_empleado` del responsable. Solo se inicializan los estados del caso nuevo según la regla existente; no se alteran otros casos.

### Casos de copropiedad

**Buscar por → Copropiedad (nombre o NIT)** consulta `jet_cct_copropiedades` por nombre o NIT sin dígito de verificación, con un máximo de 15 resultados (`searchPanelCopropiedades`). Cada resultado trae sus contratos vinculados por `id_copropiedad` o por `nit_copropiedad`. El NIT de la ficha se compara con y sin dígito de verificación. Al seleccionar la copropiedad:

- **¿El caso es de un contrato?** Por defecto es **caso general (sin contrato)**, para temas del edificio o de zonas comunes. También se puede elegir uno de sus contratos.
- Se sugiere el departamento `Servicio a la copropiedad`.
- Sin contrato solo se puede avisar a la copropiedad. Propietario y arrendatario se habilitan al elegir un contrato. El recibo de inmuebles siempre exige contrato.
- El caso guarda `id_copropiedad`, `copropiedad`, `correo_copropiedad`, `celular_copropiedad` e `indicativo_copropiedad`, tomados de la ficha y, como respaldo, del contrato. Sin contrato usa la dirección y el barrio de la ficha y no escribe historial del inmueble.
- El servidor rechaza un contrato que no pertenezca a la copropiedad elegida.

El mismo cambio aplica a **Guardian y al portal web** (`RequesterLookupConcern::lookupCopropiedad`, compartido con el bot):

- Antes de los contratos aparece la opción **Caso general de &lt;copropiedad&gt; (sin contrato)**, con id `copropiedad:<_ID>`.
- `createTicket` la acepta solo para el perfil copropiedad y valida que coincida con el nombre o NIT consultado. Nunca acepta la ficha desde el formulario.
- El contacto del solicitante sale del contrato y, si falta, de la ficha: primero el administrador, luego el correo y el `contacto`.
- En Guardian el caso general se conserva aunque la categoría pida contrato entregado.

Prueba: `php tests/panel-case-copropiedad-check.php`.

### Casos de inmueble sin contrato

Para reparaciones u otras gestiones antes de firmar el contrato, **Buscar por → Inmueble sin contrato** consulta `jet_cct_inmuebles` (`PanelCaseProperties::search`, máximo 30 resultados). Busca por código web (`codigo`), dirección o propietario (nombre o documento sin puntos, por su ficha en `jet_cct_propietarios`). **No filtra por estado**, porque un inmueble en reparación previa casi nunca está publicado.

Cada resultado muestra:

- el propietario de la ficha (`jet_cct_inmuebles.id_propietario` = `jet_cct_propietarios._ID`);
- los contratos que apuntan al inmueble (`id_inmueble_data` = `_ID` o `id_inmueble` = código web). Si los hay, el resumen ofrece **Usar contrato …** para crear el caso con el contrato.

Hay tres formas de crear el caso sin contrato (`case_scope`):

| `case_scope` | Cuándo | Qué guarda el caso |
| --- | --- | --- |
| `inmueble` | Inmueble registrado (`property_id`). | `id_inmueble` (código web), `id_inmueble_data` (`_ID`), dirección, barrio, tipo de inmueble y el propietario de su ficha. Si el inmueble no tiene propietario en la ficha, se escribe a mano. Escribe historial del inmueble. |
| `propietario` | El propietario existe pero el inmueble no está registrado (`owner_id`). | El propietario de la ficha y la dirección y el barrio escritos a mano. |
| `manual` | Ni el inmueble ni el propietario están registrados. | Dirección, barrio y propietario (nombre, correo y celular) escritos a mano. |

Reglas comunes:

- **Sin `id_propietario`:** un propietario escrito a mano no guarda `id_propietario`, así **Editar datos** del caso nunca modifica la ficha de otra persona.
- **Avisos:** sin contrato no hay arrendatario. En el paso 4 solo se puede avisar al **propietario**, con los datos de su ficha o los escritos a mano, y deben tener correo y celular válidos. El servidor rechaza los avisos a arrendatario o copropiedad.
- **Etiqueta de los avisos:** el correo y el WhatsApp muestran `Sin contrato · inmueble <código>` o `Sin contrato · inmueble no registrado`.
- **Estado administrativo:** se inicializa en `Nuevo`, igual que en cualquier caso del panel.
- **Flujo del caso:** responder, revisión, cotización, orden y acta funcionan igual. Los datos de contrato y arrendatario quedan vacíos hasta vincularlos. Con correo y celular del propietario, la cotización se le puede enviar y él puede firmar el acta.
- **Recibo de inmuebles:** sigue exigiendo contrato.

El asistente recibe como contexto el código web (si está registrado) y la dirección. El borrador recupera el inmueble, el propietario o los datos escritos a mano.

### Vincular inmueble o contrato después

La ficha de un caso sin contrato muestra en **Interesados** el bloque **Inmueble y contrato**, con el botón **Vincular inmueble o contrato** (`admin-case-link.js`). La acción abre un popup interno y requiere el permiso **Vincular inmueble o contrato a un caso creado sin contrato** (`case_link_property`) en **Configuración → Permisos por cargo**. Los cargos ya configurados no lo tienen hasta que se les active.

- **Vincular inmueble registrado** (solo si el caso no tiene inmueble):
  - El caso toma el código web, el `_ID`, la dirección y el propietario de la ficha.
  - Si el inmueble no tiene propietario en la ficha, conserva el que tenía.
- **Vincular contrato:**
  - El caso toma contrato, SIMI, inmueble, sucursal, propietario y arrendatario del contrato. Los campos que el contrato trae vacíos conservan el valor del caso.
  - Si el caso ya tiene inmueble, el contrato debe ser de ese mismo inmueble, por `_ID` o por código web.
  - Si el inmueble del caso tiene contratos, se ofrecen directamente.
  - Un caso que ya tiene contrato no permite vincular otro.
- **Registros del caso:** las revisiones (correctiva y preventiva), cotizaciones, órdenes y actas de satisfacción del caso (por `id_ticket`) se completan **solo en sus columnas vacías**. Las columnas son `id_contrato`, `contrato`, `id_inmueble`, `inmueble`, `direccion`, `id_propietario`, `id_arrendatario` y `sucursal`.
- **Confirmación e historial:** pide confirmación antes de guardar. Deja una entrada en el historial del caso y en el del inmueble con el `id_empleado` real del funcionario. No cambia estados del caso.

Endpoints: `scm_panel_case_link_state`, `scm_panel_case_link_search` y `scm_panel_case_link`.

Pruebas: `php tests/panel-case-no-contract-check.php` y `node tests/panel-case-no-contract-ui-check.cjs`.

Después de seleccionar un contrato se pregunta **¿Quieres preparar la información del caso con el asistente?**. **Sí, usar el asistente** muestra sus herramientas y el formulario; **No, completar manualmente** muestra el formulario habitual. Antes de responder, los demás pasos permanecen ocultos y deshabilitados. Si cambia la búsqueda, se requiere seleccionar nuevamente el contrato y responder la pregunta.

## Asistente después de seleccionar contrato

El apartado opcional **Asistente para preparar el caso** aparece encima de los datos cuando se elige usar el asistente. Admite texto pegado de correos o WhatsApp y hasta 4 capturas JPG/PNG/WebP (5 MB por imagen, 12 MB en total y 16 megapíxeles). Se pueden subir con **Adjuntar captura** o pegar con Ctrl+V dentro de esa sección o con **Pegar (Ctrl+V)**.

**Analizar solicitud** genera una propuesta de título, descripción, tema y departamento. **Completar formulario** la aplica, conservando el responsable, los destinatarios y la selección de adjuntos. **Deshacer autocompletado** restaura los campos anteriores. El funcionario revisa y guarda el caso con el flujo habitual. Los temas y departamentos generados se validan contra las opciones reales del formulario; los valores desconocidos requieren selección manual.

El texto y las imágenes se envían a MiniMax solo al pulsar Analizar. Las capturas del asistente son fuentes privadas temporales: se validan y, si GD está disponible, se convierten a JPEG y se reducen a 2400 px de lado mayor antes del envío. No se guardan en el servidor ni se agregan a los adjuntos públicos del caso; sí se conservan temporalmente en el borrador local descrito abajo. Para conservar una evidencia del caso, agrégala expresamente en **Adjunta las evidencias**. El texto original y las capturas tampoco se incluyen al guardar el caso. Solo se envía al modelo contexto mínimo del contrato (número, SIMI y dirección), no su ficha completa ni contactos. Cambiar el contrato descarta las fuentes, propuestas y solicitudes pendientes del asistente.

La integración usa la API compatible con OpenAI de MiniMax, sin necesitar un servidor MCP. Configura en el `.env` privado **del servidor que ejecuta PHP**:

```dotenv
PANEL_CASE_AI_ENABLED=true
MINIMAX_API_KEY="CLAVE_PRIVADA_DE_TU_CUENTA"
MINIMAX_API_HOST=https://api.minimax.io
MINIMAX_MODEL=MiniMax-M3
```

La clave nunca se devuelve al navegador ni se escribe en Git. Usa la clave y región de la misma cuenta; para cuentas de China continental el host permitido es `https://api.minimaxi.com`. También se admite `MiniMax-M3.1-Flash-Preview` si tu cuenta lo tiene habilitado. Los modelos M2.x no se admiten en este flujo de capturas. PHP debe tener cURL, Fileinfo y mbstring; GD permite comprimir las capturas. Si falta configuración o acceso al modelo, el formulario sigue funcionando manualmente y muestra el motivo. El servidor permite 6 análisis por funcionario cada 5 minutos y 60 por hora entre todos los usuarios, con un máximo de 45 segundos por llamada y sin reintentos automáticos de consumo.

MiniMax documenta imágenes y texto en [la API multimodal compatible con OpenAI](https://platform.minimax.io/docs/api-reference/text-openai-api). Consulta [Token Plan](https://platform.minimax.io/subscribe/token-plan) para confirmar los modelos y la cuota de tu cuenta; MiniMax orienta este plan al uso individual interactivo y recomienda pago por uso para producción.

## Adjuntos

La barra de adjuntos usa botones **Adjuntar imagen**, **Pegar (Ctrl+V)** y **Adjuntar documento**, con los controles nativos de archivos ocultos. Las capturas se pueden pegar con **Ctrl+V** dentro del popup después de seleccionar el contrato y responder cómo completar el caso, o con el botón Pegar cuando el navegador permita leer el portapapeles. Se muestran miniaturas con botón **Quitar**, se agregan junto a los archivos seleccionados y comparten sus límites y validaciones. Pegar una imagen activa automáticamente la opción de adjuntos. Elegir **No** limpia las capturas y los archivos seleccionados.

- Hasta 10 archivos, máximo 10 MB por archivo (o el límite menor configurado) y 25 MB en total.
- Imágenes JPG, PNG y WebP de hasta 16 megapíxeles, validadas antes de guardar y comprimidas por `StoredFileService` cuando GD está disponible.
- Documentos PDF validados por extensión y MIME real.
- URLs firmadas de almacenamiento, imágenes en `imagenes` y documentos serializados en `archivos`, compatibles con las vistas existentes.
- Un archivo rechazado impide crear el caso; los archivos guardados se eliminan si falla la transacción.

## Protección y recuperación del borrador

El popup no se cierra al pulsar fuera ni con Escape. Los botones explícitos de cerrar y cancelar guardan primero el borrador; si el navegador rechaza el almacenamiento, muestran el error y mantienen el popup abierto. Esto también evita cierres al cancelar el selector de archivos.

El autoguardado usa IndexedDB en este navegador, con una clave opaca por funcionario y caducidad de 24 horas. Conserva contrato, campos, destinatarios, elección del asistente, texto fuente, capturas y documentos. Al reabrir o recargar recupera el borrador y vuelve a consultar el contrato antes de habilitar los pasos siguientes. No se sincroniza con otros equipos y depende de que el navegador permita almacenar datos; cerrar el sistema abruptamente puede perder el último cambio aún pendiente.

**Descartar borrador** pide confirmación dentro del popup. Crear correctamente el caso elimina el borrador. La recuperación conserva el identificador de solicitud para que un reintento después de perder la respuesta no duplique el caso ni sus avisos. El CSRF se obtiene nuevamente del servidor.

## Correos y consulta

El responsable recibe siempre el correo de asignación y, al activar las plantillas, WhatsApp oficial. Las copias se configuran en **Notificaciones internas → Gestión del caso → Crear caso desde el panel** (`internal_admin_notifications.nuevo_caso_panel`) y reciben ambos canales cuando tienen datos válidos. Se excluyen funcionarios inactivos y se deduplican los correos y celulares por caso. No hay destinatarios fijos ni envíos directos.

En el paso **Notifica a los interesados** se pueden marcar propietario, arrendatario y/o copropiedad. Ninguno viene marcado. Sus datos se resuelven exclusivamente en el servidor: primero desde el contrato, y los campos vacíos desde la ficha relacionada por `id_propietario`, `id_arrendatario` o `id_copropiedad`. Para copropiedades se admite `contacto` como teléfono de la ficha. No se aceptan direcciones ni teléfonos arbitrarios desde el navegador. Se exige correo y celular válidos de cada interesado seleccionado y, con WhatsApp activo, del responsable.

El correo externo incluye título, tema, contrato, responsable y descripción. WhatsApp incluye los seis datos indicados en las plantillas de abajo. Ambos canales incluyen **Ver caso**, con enlace firmado válido por 30 días. Los destinatarios elegidos quedan registrados en los metadatos de la cola. La pantalla final muestra los contadores de correo y WhatsApp **encolados**; la entrega se consulta en la cola y sus intentos.

Los mensajes se encolan en `shared-notifications`, con `source_module = nuevo_caso_panel`, deduplicación por caso y destino y metadatos del contrato, creador y responsable. WhatsApp usa `whatsapp_official`. La inicialización de la cola ocurre antes de la transacción para evitar DDL durante el guardado. Caso, historiales, correos y WhatsApp se confirman juntos; una falla al encolar revierte todo.

Al crear el caso, el mismo popup muestra la confirmación, los contadores y el **Detalle de los avisos de WhatsApp** por destinatario. El popup del caso se abre únicamente al pulsar **Aceptar**, después de cerrar la confirmación, y no repite el aviso dentro de la ficha. Si dos o más destinatarios comparten celular se envía un solo mensaje a ese número y se explica en el resumen. Las copias internas sin celular válido también se indican. El contador representa destinos únicos encolados, no personas ni confirmaciones de entrega. No se cambia el estado administrativo al abrir el caso.

Los enlaces nuevos usan `?scm_case=ID.VENCIMIENTO.DESTINATARIO.FIRMA`, con HMAC SHA-256 específico que también protege el destinatario (`funcionario`, `propietario`, `arrendatario` o `copropiedad`). Con sesión activa se vuelve a `?scm_case=ID` y se abre el popup nativo, conservando sus permisos: responsable, copias activas configuradas o usuarios con permiso de Métricas. Sin sesión (también si expiró), el enlace firmado abre la vista pública de solo lectura. Cambiar el ID, destinatario o firma impide el acceso; el enlace vencido no permite acceso público. Los enlaces firmados anteriores de tres partes siguen funcionando como consulta pública genérica, sin acceso de funcionarios. Un enlace anterior que solo tenga el número del caso sigue enviando al login y conserva el caso de destino, sin permitir consulta pública por número.

**Autologin del funcionario.** Los mensajes individuales a funcionarios (WhatsApp `scm_caso_asignado_v1` del panel y del recibo, y correos individuales del bot Guardian) usan `?scm_case=ID.VENCIMIENTO.funcionario.ID_EMPLEADO.FIRMA` (`PublicCaseAccess::staffReference()`). La firma ata caso, vencimiento (30 días) y `id_empleado`; al abrirlo sin sesión, `public/caso.php` inicia la sesión de ese funcionario activo (`Auth::loginByEmployeeId`) y abre el caso en el panel para responder. Si ya hay sesión, abre el panel con esa sesión. Si el funcionario no está activo, solo ve la consulta pública. No se usa en el correo del panel al responsable porque lleva copias internas: ahí se mantiene el enlace de funcionario sin autologin con el botón **Acceso funcionarios**. El bot Guardian firma estos enlaces con `CONTROL_SERVICIOS_CASE_LINK_SECRET`, que debe ser igual al `APP_SECRET` del panel, y `CONTROL_SERVICIOS_PANEL_URL` (la `APP_URL` del panel). La vista antigua de WordPress (`/ticket/?id_ticket=`) ya no se envía desde la creación de casos del panel ni desde Guardian.

La vista adapta el subtítulo al destinatario y solo muestra **Acceso funcionarios** en enlaces firmados para funcionarios. Propietarios, arrendatarios y copropiedades no reciben ese botón. Usa Poppins y el logo y favicon configurados en la configuración central del sistema mediante `system_image()`.

La vista pública muestra título, estado, tema, contrato, SIMI, dirección, fecha, descripción y las evidencias originales del caso. Usa el mismo lenguaje visual Tailwind del popup, permite previsualizar imágenes y PDF dentro de la página y tiene impresión A4 compacta. El responsable aparece en el cierre. También muestra el **Historial del caso** (`PublicCaseData::history()`): las últimas 100 entradas de `jet_cct_historial_del_ticket` en orden cronológico, con autor, fecha, texto plano y adjuntos de la lista permitida. Las respuestas de actores se resaltan en naranja. El historial no tiene marca de visibilidad, así que **toda entrada del historial es visible para quien tenga el enlace**, incluidas las notas de gestión y traslados. No publica sucursal, datos de contacto (ni el correo y celular guardados en el historial), estado administrativo ni acciones internas. Usa una lista explícita de campos y adjuntos de almacenamiento firmado o medios corporativos públicos; nunca reutiliza el HTML administrativo. No se modifica el caso al consultar. `public/caso.php` también permite abrir directamente la misma referencia firmada. La creación, búsqueda y opciones del panel continúan exigiendo sesión, CSRF y permiso de Métricas.

Cada formulario genera un identificador de solicitud. El servidor guarda el resultado bajo bloqueo en `storage/data/panel-case-receipts`; reintentos de la misma solicitud recuperan el caso creado sin repetir correos. Al guardar se invalidan y actualizan las métricas.

## Respuestas del caso

**Actor desde la vista pública.** Con un enlace de solicitante, propietario, arrendatario o copropiedad, y el caso sin cerrar, la vista muestra **Responder el caso**. Admite texto de máximo 3000 caracteres, 5 fotos (comprimidas al guardarse) y 3 PDF, con máximo 10 MB por archivo y 20 MB en total. Usa CSRF de un solo uso y permite 6 respuestas por hora por caso e IP. `PublicCaseReply` guarda la respuesta en `jet_cct_historial_del_ticket` con el nombre del actor según el enlace firmado, como `Nombre (Propietario)`, sin funcionario autor (`cct_author_id = 0`). No cambia `estado` ni `estado_administrativo`. Los enlaces de funcionario y los casos cerrados no muestran el formulario, pero sí el historial.

`CaseReplyNotifications::notifyActorReply()` avisa al responsable asignado y a las copias del evento **Respuesta de un actor en la vista pública** (`respuesta_caso_actor`) en Notificaciones internas. Cada uno recibe un correo individual sin copias, con la respuesta y el botón **Responder en el panel** con autologin. Con la plantilla de respuestas activa, también recibe WhatsApp.

**Funcionario desde el panel.** El correo de respuesta y el de seguimiento ya no enlazan a `/ticket/?id_ticket=`: cada destinatario recibe la vista pública de su rol (solicitante, propietario o arrendatario). El funcionario y las copias reciben el enlace de funcionario sin autologin, porque esos correos llevan copias. Con la plantilla activa, `notifyPanelResponse()` envía WhatsApp a los actores marcados que tengan celular y al responsable asignado cuando responde otra persona. Las copias internas y los correos adicionales siguen solo por correo.

Ambos sentidos usan `scm_caso_respuesta_v1`, que se activa con `reply_enabled = true` en `panel_case_notifications` cuando Meta la apruebe. Ver [crear-plantilla-whatsapp-respuesta-caso.md](crear-plantilla-whatsapp-respuesta-caso.md).

## Plantillas de WhatsApp

En WhatsApp Manager crea estas dos plantillas para la misma cuenta de WhatsApp Business usada por el worker. Categoría propuesta: **Utilidad**; idioma: **Español (Colombia)**, código `es_CO`. Usa variables **numéricas/posicionales**, no variables con nombre. No agregues encabezado, archivos, pie de página ni respuestas rápidas. La categoría final y aprobación las decide Meta.

### Consultor y copias internas: `scm_caso_asignado_v1`

Texto del cuerpo:

```text
Hola {{1}}.
Se registró el caso #{{2}} para gestión.
Título: {{3}}.
Tema: {{4}}.
Contrato: {{5}}.
Responsable asignado: {{6}}.
Consulta los detalles en el panel de SKC SuCasa Inmobiliaria.
```

Agrega exactamente un botón **Visitar sitio web**, URL **dinámica**, texto **Ver caso**, con esta URL (usa la base real del despliegue si cambia):

```text
https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/?scm_case={{1}}
```

El parámetro del botón es ahora el token completo `ID.VENCIMIENTO.DESTINATARIO.FIRMA`, **no solamente el número del caso**. El código lo genera y sustituye automáticamente en `{{1}}`, sin cambiar la URL base ni la estructura de las plantillas ya configuradas. Para el ejemplo que pide Meta, copia un enlace firmado de un correo de caso nuevo; los correos ya incluyen ese enlace aunque WhatsApp todavía no esté activo. Con sesión abre el panel; sin sesión, la vista pública correspondiente. No construyas una firma manual ni uses un enlace con solo el número como ejemplo de acceso público.

### Propietario, arrendatario y copropiedad: `scm_caso_registrado_v1`

Texto del cuerpo:

```text
Hola {{1}}.
Te informamos que se registró el caso #{{2}}.
Título: {{3}}.
Tema: {{4}}.
Contrato: {{5}}.
Responsable asignado: {{6}}.
Este aviso corresponde a la gestión de tu contrato con SKC SuCasa Inmobiliaria.
```

Agrega el mismo botón **Ver caso**, URL dinámica `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/?scm_case={{1}}`. El nombre confirmado en Meta es `scm_caso_registrado_v1`; no se requiere crear una versión v2. Ambas plantillas deben tener seis variables de cuerpo y el botón dinámico, porque el código envía esos componentes. Su estructura e idioma deben coincidir con lo aprobado en Meta.

Las dos plantillas reciben las mismas seis variables y en este orden:

| Variable | Contenido | Ejemplo para Meta |
| --- | --- | --- |
| `{{1}}` | Nombre del destinatario | María Pérez |
| `{{2}}` | Número interno del caso | 10945 |
| `{{3}}` | Título | Revisar fuga en cocina |
| `{{4}}` | Tema | Reparaciones necesarias |
| `{{5}}` | Número de contrato | 801 |
| `{{6}}` | Consultor asignado | Carlos López |

La activación, los nombres de plantillas y el idioma se administran internamente en la configuración `panel_case_notifications`, leída por `PanelCaseNotifications::config()`. Los nombres predeterminados son `scm_caso_asignado_v1` y `scm_caso_registrado_v1`, con idioma `es_CO`. El apartado de edición de plantillas se retiró de **Notificaciones internas administrativas**; los valores previamente guardados, incluida la activación, se conservan. Guardar los destinatarios internos no cambia esta configuración. Si no existe configuración previa, WhatsApp sigue desactivado hasta que el administrador técnico establezca `enabled = true` después de aprobar ambas plantillas. En Notificaciones internas permanece el evento **Crear caso desde el panel** para configurar las copias. No se consulta ni cambia la cuenta de Meta desde el panel. El proveedor `whatsapp_official` y el worker compartido deben estar activos. Esta activación se aplica a casos nuevos, no reenvía los ya creados.

## Verificación

```powershell
php tests/panel-case-creation-check.php
php tests/panel-case-history-check.php
php tests/panel-case-login-check.php
php tests/panel-case-no-contract-check.php
node tests/panel-case-no-contract-ui-check.cjs
node tests/panel-case-attachments-check.cjs
node tests/panel-case-modal-check.cjs
node tests/panel-case-draft-ui-check.cjs
node tests/panel-case-settings-check.cjs
php tests/panel-case-ai-check.php
node tests/panel-case-ai-uploads-check.cjs
node tests/panel-case-ai-ui-check.cjs
php tests/public-case-check.php
node tests/public-case-ui-check.cjs
```

La prueba `tests/panel-case-settings-check.cjs` verifica el modal real, la ausencia de controles de plantillas y el guardado de copias y recibos sin enviar cambios a la configuración interna de WhatsApp. La prueba del servicio usa tablas temporales y proveedores inertes para comprobar ambos canales, las variables, los destinatarios, la deduplicación y la reversión de fallos sin enviar mensajes reales.

Las pruebas de IA verifican el contrato como requisito, fuentes privadas, límites y MIME real, compresión, formato de respuesta, listas de opciones, revisión/aplicación/deshacer, fallos de cuota, descarte al cambiar de contrato, móvil, confirmación con el detalle de avisos y apertura del caso solo después de aceptar. Usan respuestas simuladas y cargas multipart locales; no consumen cuota de MiniMax ni envían mensajes reales.

`panel-case-draft-ui-check.cjs` comprueba la pregunta del asistente, controles de archivos, protección frente a clic fuera/Escape/cancelar selector, recuperación de archivos al reabrir y recargar, separación por funcionario, limpieza tras crear y confirmación al descartar.

`public-case-check.php` verifica las firmas, destinatarios, compatibilidad anterior, vencimiento y lista pública de campos/adjuntos. `public-case-ui-check.cjs` levanta un servidor en localhost con registros temporales y secreto de prueba: recorre las cuatro vistas por destinatario, logo/Poppins, intentos de cambiar el destinatario, retorno al panel con sesión, enlaces antiguos al login, rechazos sin firma, sesión vencida, previsualizaciones, móvil e impresión de un caso representativo en una página A4. Genera capturas y PDF de prueba en `output/public-case`.

La prueba de base de datos usa tablas temporales de la conexión y proveedores de correo y WhatsApp simulados. La prueba de adjuntos levanta un servidor PHP solo en localhost y limpia sus archivos. La prueba de navegador requiere Playwright y Edge; genera capturas de escritorio y móvil en `output/panel-case`.

Para regenerar los estilos: `tailwindcss -i resources/css/tailwind-admin.css -o public/assets/css/tailwind-admin.css --minify`.
