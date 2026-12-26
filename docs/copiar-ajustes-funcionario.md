# Copiar ajustes entre funcionarios

Se abre en **Configuración › Avisos y responsables › Copiar ajustes**. La ven los cargos que configuran Notificaciones internas, Guardian y el recibo automático.

| Modo | Qué hace |
|---|---|
| **Copiar** | Agrega al funcionario que recibe. El otro conserva sus ajustes. |
| **Reemplazar** | Pone al funcionario que recibe en el mismo puesto de la lista y retira al anterior. En Guardian el puesto importa: el primero es el responsable del caso. |

Antes de guardar muestra la lista, con lo que ya tiene y lo que no aplica; se puede desmarcar lo que no va y pide confirmar.

## Qué pasa de un funcionario a otro

| Ajuste | Dónde se guarda | Identificador |
|---|---|---|
| Notificaciones internas | `internal_admin_notifications` | `_ID` del funcionario |
| Aviso de solicitudes nuevas de Guardian | `scm_public_pqrs_notif_responsable` | `id_empleado` |
| Corresponsables de Guardian por tema y solicitante | `scm_public_pqrs_corresponsables` | `id_empleado` |
| A quién avisa cada categoría del calendario | `categorias_calendario.roles_notificar`, compartida con el panel comercial | `id_empleado` |
| Responsable y coordinador del recibo automático | `contract_receipt_automation` (solo con Reemplazar: admite una persona) | `id_empleado` |

El calendario solo sale con la acción `calendar_categories_configure`.

## Qué no pasa

- **Pestañas, acciones y popups**: dependen del cargo. Se le asigna el cargo en Gestor organizacional › Funcionarios.
- **Casos, inmuebles, precaptaciones y retoques**: Gestor organizacional › Traslados.
- Los avisos que solo aceptan cargos marcados como **Funcionario operativo** (Permisos y popups), si el cargo de quien recibe no lo está. Los que aceptan a cualquiera están en `InternalNotificationRecipients::ALL_ACTIVE_ACTIONS`.

## Funcionamiento

- Lógica en `src/Support/EmployeeSettingsTransfer.php`, API `scm_employee_settings_transfer` y pantalla en `public/assets/js/admin-employee-settings.js`.
- El servidor vuelve a calcular la lista al guardar, en una sola transacción: si algo falla no cambia nada.
- Un funcionario inactivo sale como origen mientras tenga ajustes; quien recibe debe estar activo.
- Cada movimiento queda en `employee_settings_transfer_history` (los últimos 100) y los 10 más recientes se ven en **Últimos movimientos**.
- Al guardar, los modales de Notificaciones internas y Guardian ya abiertos en esa página se vuelven a cargar, para que un formulario viejo no deshaga la copia.
- Un ajuste nuevo que se asigne por persona se agrega en `state()`, `assigned()` y `apply()`.

Pruebas: `tests/employee-settings-transfer-check.php` y `tests/employee-settings-transfer-ui-check.cjs`.
