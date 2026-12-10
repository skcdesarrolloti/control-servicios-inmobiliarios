# Borradores de formularios en el servidor

Los borradores del panel se guardan en la tabla `wp_scm_form_drafts`, la misma que usa el panel comercial para el ingreso
del inmueble y el mandato (las dos apps comparten base de datos). Así lo escrito se recupera en cualquier equipo.

## Cómo funciona

- Cada formulario sigue guardando su copia local en el navegador: IndexedDB con fotos y archivos, o localStorage en la
  hoja de cierre. `public/assets/js/server-drafts.js` manda la misma información **sin fotos ni archivos** a
  `public/borrador.php` (espera 1,5 s entre cambios y envía lo pendiente al salir de la página).
- Al abrir el formulario se leen las dos copias y gana la más reciente. Si empatan, gana la local, que trae las fotos.
  Si se recupera la del servidor, el aviso dice que viene de otro equipo y que las fotos hay que agregarlas de nuevo.
- Al guardar el registro se borran las dos copias. Vencen a los 30 días (en el servidor) o en el plazo propio de cada formulario.
- `borrador.php` exige sesión del panel, el encabezado `X-SCM-Draft: 1` y el mismo origen. Cada funcionario solo lee,
  guarda y borra lo suyo (`id_empleado` real, `Auth::employeeId()`). Sin sesión (enlaces firmados, página pública)
  responde 401 y la página sigue solo con la copia local.

## Formularios

| Clave local | `formulario` |
| --- | --- |
| `scm:revision-correctiva-draft:…` | `revision_correctiva` |
| `scm:revision-preventiva-draft:…` | `revision_preventiva` |
| `scm:revision-entrega-draft:…` | `revision_entrega` (revisión antes de la ocupación) |
| `scm:maintenance_quote_draft:…` | `cotizacion_mantenimiento` |
| `acta:…` | `acta` (actas de cierre de casos) |
| `scm:borrador:…` | `hoja_cierre` (hoja de cierre y su flujo) |
| `crear-caso:…` | `crear_caso` |
| (propio) | `inventario` e `inventario_respaldo`, ver `docs/inventario-nativo.md` |

`clave` es lo que sigue al prefijo; si no es corta y simple se guarda como `h:<sha256>`. `SCM\Support\FormDraftStore`
solo acepta estos formularios y su limpieza no toca los del panel comercial.

Para conectar un formulario nuevo: agregar su prefijo en `FormDraftStore::FORMS`, cargar `server-drafts.js` en la página
y usar `ScmServerDrafts.put/get/remove/pick` junto a su copia local (o `ScmPanelDrafts` / `SCMFormDraft`, que ya lo hacen).

Pruebas: `php tests/form-draft-store-check.php` y `node tests/server-drafts-check.cjs`.
