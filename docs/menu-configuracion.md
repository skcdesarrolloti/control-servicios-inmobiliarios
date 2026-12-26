# Menú Configuración

El menú **Configuración** del encabezado (`#global-config-dropdown-menu` en `includes/header.php`) tiene cinco entradas, como el panel comercial:

| Entrada | Pestañas |
|---|---|
| Permisos y popups | Su propio modal (ver `docs/permisos-por-cargo.md`) |
| Avisos y responsables | Notificaciones internas · Guardian · Copiar ajustes (ver `docs/copiar-ajustes-funcionario.md`) |
| Casos | Vencimientos · Temas de casos · Temas de ayuda · Casos jurídicos |
| Módulos | Calendario · Honorarios de cotización · Hoja de cierre · Créditos a propietarios · Calculadora de aseo · Encuestas de atención |
| Guías | Tipos de actas · Guías del sistema |

## Cómo funciona

Cada sección sigue siendo su propio modal, con su guardado y su permiso. `public/assets/js/admin-config-groups.js`:

1. Al abrir un grupo, hace clic en el botón de la primera sección permitida. Esos botones siguen en el menú, ocultos, dentro de `[data-scm-config-sources]`. Así los permisos los siguen ocultando (regla CSS del runtime, `hidden` o `style.display`), y `includes/footer.php` y cada módulo los siguen escuchando como antes.
2. Cuando el modal aparece, le monta arriba la barra de pestañas del grupo (`[data-scm-cfg-group-bar]`).
3. Al cambiar de pestaña, cierra el modal actual con su propio botón de cerrar y abre el siguiente. Si el módulo pide confirmar cambios sin guardar y el funcionario cancela, se queda en la pestaña actual.
4. Si el modal se cierra (X, Esc o Cancelar), deja de seguir el grupo y quita la barra.

Para que el cambio de pestaña no se vea como cerrar y abrir, mientras el grupo está abierto todas las secciones usan el mismo tamaño y lugar (`.scm-cfg-framed`), sin animación de entrada. Si la siguiente tarda en llegar, un marco con las pestañas y «Cargando…» (`[data-scm-cfg-stage]`) ocupa su lugar. Prueba: `tests/config-groups-ui-check.cjs`.

Un grupo sin ninguna sección permitida no sale en el menú. Las pestañas que el cargo no tiene no aparecen.

## Agregar una sección

1. Agrégala a `$scmConfigSections` en `includes/header.php`. Si tiene permiso, el último valor es el atributo que el runtime oculta (por ejemplo `data-quote-fee-settings`).
2. Agrégala a un grupo en `$scmConfigGroups`.
3. En `admin-config-groups.js`, agrega a `SECTIONS` cómo encontrar su modal abierto y cómo cerrarlo (`classModal`, `ciaModal` o `swalModal`).
4. Si se abre con un evento y no con un botón, agrega su caso en el `switch` de acciones de `includes/footer.php`.
