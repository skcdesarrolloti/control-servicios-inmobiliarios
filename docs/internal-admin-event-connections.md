# Conexiones de Notificaciones internas administrativas

Los siete eventos que estaban pendientes están conectados a `shared-notifications`.
Se conservan los funcionarios seleccionados en `internal_admin_notifications`.
Una acción vacía desactiva sus avisos. Se validan funcionarios activos y correo;
el autor no se incorpora automáticamente. Si el correo tiene actores externos,
los internos reciben CC; en un aviso exclusivamente interno, uno queda en Para
y los demás en CC.

| Evento | Momento y destinatarios |
| --- | --- |
| Agregar nota | Después de guardar la nota, solo a internos configurados. Nunca comparte la nota con clientes. |
| Trasladar caso | Copias del traslado al seleccionar administración; usa `trasladar_caso`, no el evento general. Conserva los avisos existentes al responsable. |
| Postergar caso | Copias al seleccionar administración; usa `postergar_ticket`, no seguimiento. Conserva la regla existente de estado Postergado. |
| Agendar cita | Aviso interno cuando existe una cita guardada y vinculada al historial de un caso. |
| Cita realizada | Aviso interno cuando esa cita pasa a realizada. Una reapertura y nueva realización son una nueva gestión. |
| Comunicación por no autorización | CC del correo con el documento por falta de acceso. Si falta correo válido del arrendatario, genera un aviso solo interno. Conserva el WhatsApp existente. |
| Acta preventiva | CC de las cartas de ofrecimiento al crear el caso con administración marcada, junto con las copias del evento de creación. También avisa al enviar la revisión preventiva realizada desde JetForm. |

Los ofrecimientos conservan el documento correspondiente a cada actor. Las
revisiones realizadas se reconocen en `jet_cct_revision_preventiva` cuando
`se_envio = Si`; un borrador no genera un aviso de acta enviada.

Calendario y JetForm guardan datos fuera del panel. `InternalAdminExternalEvents`
observa sus registros confirmados; no modifica esos registros ni sus correos
propios. El panel sincroniza antes/después de crear o completar eventos de
calendario, y cada minuto mientras está visible. También se ejecuta desde
`bin/queue-worker.php` y `bin/warm-dashboard-performance.php`.
Para continuar con el panel cerrado, el cron debe ejecutar uno de esos comandos;
el worker genérico de shared-notifications solo transporta mensajes ya encolados.

La primera sincronización registra la situación actual como punto de partida:
no manda avisos del historial. El estado se guarda en la configuración bajo
`internal_admin_external_event_state`, separado de la selección de destinatarios.
Un bloqueo evita escaneos simultáneos. Estado y encolado comparten transacción;
un fallo no marca el evento como procesado. Las claves de deduplicación usan
el registro fuente y la generación de la gestión. Una configuración vacía no
acumula avisos históricos para enviarlos al seleccionar funcionarios después.

## Entregas, recibos y créditos: un aviso por documento y momento

Los grupos **Entregas de inmuebles** y **Recibos de inmuebles** están en el orden del
proceso (1 · revisión, 2 · inventario o revisión, 3 · enviado a firma, 4 · firmado, …) y
cada documento tiene su aviso propio de **enviado a firma** y de **firmado**
(`DeliverySignature::DOCS[*]['sent_event'|'signed_event']`):

| Documento | Enviado a firma | Firmado |
| --- | --- | --- |
| Inventario | `inventario_enviado_firma` | `inventario_firmado` |
| Acta de entrega | `acta_entrega_enviada_firma` | `acta_entrega_firmada` |
| Acta de revisión antes de la desocupación | `acta_revision_enviada_firma` | `acta_revision_firmada` |
| Acta de recibo | `acta_recibo_enviada_firma` | `acta_recibo_firmada` |

«Registrado» (crear la revisión, el inventario o el acta) es otro aviso: guardar el
inventario no lo envía a firma; el acta de entrega, la revisión antes de la desocupación
(con su acta) y el acta de recibo sí se envían solas al guardarlas, y ese envío sale en
«… enviada a firma». El reenvío o cambio de firmante también avisa. Los casos de recibo
(automático y desde el panel) quedaron al inicio de Recibos.

En **Créditos a propietarios**, las listas por tipo (inmueble, reparaciones, libre
inversión) reciben solo la solicitud y la decisión. Los documentos finales (carta de
aprobación, pagarés firmados y plan de pagos, adjuntos) van a
`credito_propietario_documentos` para los tres tipos. «Pagaré firmado» trae el PDF adjunto.

`credito_propietario_contrato_termina` avisa cuando un contrato que respalda un crédito aprobado tiene salida confirmada
(`ContractVacatePlan`) o ya se recibió, y quedan cuotas después de esa fecha. Lo encola
`bin/send-daily-task-reminder.php` en días hábiles desde las 9:00 a. m., una vez por contrato y fecha (evento
`salida_contrato` en el historial del crédito). Mientras no se guarde su lista, hereda las tres de solicitud y decisión.

Los eventos combinados anteriores (`entrega_documento_firmado`, `recibo_documento_firmado`)
ya no existen. Mientras no se guarde Notificaciones internas, los eventos nuevos heredan sus
funcionarios (`InternalNotificationRecipients::LEGACY_FALLBACKS`): los firmados, de la lista
combinada; los documentos del crédito, de la unión de las tres listas y la del pagaré. Al
guardar quedan escritos (aunque vacíos) y dejan de heredar. Los «enviado a firma» son nuevos
y arrancan vacíos. Prueba: `tests/internal-notification-split-check.php`.

Validación: `tests/internal-admin-connected-events-check.php` cubre los siete
eventos, privacidad, CC, historial real, borradores, duplicados, fallos y reintentos
con tablas temporales y proveedor inerte. `tests/internal-admin-events-calendar-check.cjs`
comprueba ambas rutas del calendario y su política de errores sin acceder a la red.
No se envían mensajes reales durante las pruebas.
