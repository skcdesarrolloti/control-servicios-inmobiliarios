# Popups y avisos

Se configura en **Configuración › Permisos y popups**, pestaña **Popups y avisos** (el mismo modal de los permisos por cargo).

## Interruptor general

**Los popups automáticos están apagados para todos** mientras se rediseñan. Se encienden con la casilla «Mostrar los popups
automáticos», arriba en esa misma pestaña (`popups_enabled` en `dashboard_popup_general`, apagado por defecto). Apagado no
sale ninguno, ni en Inicio ni en las pestañas; lo marcado por cargo se conserva. No afecta la pestaña Vencimientos, Mis
actividades ni el recordatorio diario por correo o WhatsApp. Lo que sigue aplica cuando está encendido.

## Qué popup ve cada cargo

| Popup | Sale si |
|---|---|
| Vencimientos administrativos (general) | La casilla está marcada y el cargo atiende algún tipo de vencimiento («Vencimientos que atiende»). |
| Casos atrasados | La casilla está marcada y el cargo ve Mis casos. Mantenimiento y preventivas que pasaron los días hábiles sin actualizar (Configurar vencimientos); los de la persona o, con «Todo lo del cargo» y Casos abiertos, los del equipo. |
| Popups por tema | La casilla está marcada y el cargo atiende ese tema. Si el popup general sale en ese mismo momento (Inicio o la misma pestaña), no se repiten. |
| Créditos a propietarios | La casilla está marcada y el cargo ve Créditos a propietarios. Sin estas casillas, los créditos salen dentro del popup general. |
| Contratos por desocupar | La casilla está marcada y hay contratos por recibir en el mes o con salida confirmada en los próximos 30 días. |

«También mostrar en» agrega pestañas donde el popup sale al entrar.

## Si todo está apagado

La configuración estuvo guardada con todo vacío en todos los cargos (también «Atiende»), así que no salía ningún popup y
Vencimientos estaba vacío. Mientras no se guarde **Permisos y popups** de nuevo, eso cuenta como sin configurar: cada
cargo ve un popup por tema según sus pestañas, con el general apagado para que no se junten. El correo y el WhatsApp
diario siguen apagados. Al guardar (`dashboard_popups_configured`) manda lo marcado, también si se apaga todo.

Los popups salen uno detrás de otro («Pendiente 1 de N»): al cerrar uno con la X sale el otro. La confirmación al cerrar sale solo en el
último. **Ir a atender** abre la pestaña de ese pendiente y **Ver caso** abre el caso; los demás popups esperan.

Sin configurar, cada popup sale también al entrar a la pestaña donde se atiende (cotizaciones, órdenes, preventivas,
servicios públicos, solicitudes contractuales, contratos, casos jurídicos, créditos, desocupaciones, Mis casos y Casos
abiertos), con solo lo de esa pestaña y con la frecuencia del cargo. Si llega con el botón amarillo del popup, no se repite.

## Cómo salen (por cargo)

- **Qué muestran:** lo asignado a la persona más lo del cargo sin responsable, o todo lo del cargo. Los conteos siempre
  son del cargo.
- **Cada cuánto:** al entrar a Inicio y cada 1, 2 o 4 horas; solo al entrar a Inicio; o una vez al día.
- **Al cerrar:** con confirmación, directo, o directo con «No mostrar más hoy» (se guarda en ese navegador).
- **Solo en horario laboral:** fuera del horario general no sale ningún popup automático.
- **Recordatorio diario incluye:** lo asignado (más lo sin responsable) o todo lo del cargo.

Un cargo sin guardar se comporta como antes: lista lo asignado, cada hora, con confirmación al cerrar.

## Horarios generales

- Horario laboral (desde, hasta y días), para los cargos con «Solo en horario laboral».
- Recordatorio diario por correo o WhatsApp: hora y días. Nunca sale en festivo y, si el proceso estuvo caído, sale como
  máximo tres horas después de la hora elegida. Incluye también preventivas y servicios públicos pendientes.

## Piezas

- `src/Support/DashboardPopupSettings.php`: valores por defecto, saneo, horario del recordatorio y alcance de las listas.
- Ajustes: `dashboard_popup_behavior` (por cargo) y `dashboard_popup_general`.
- `tests/dashboard-popup-settings-check.php`.
