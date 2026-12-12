# Registro fotográfico en Google Drive (idea pendiente)

> Estado: **pendiente, sin desarrollar** (decisión del 2026-12-12: por ahora se deja manual).

## Cómo funciona hoy

La revisión antes de la ocupación, el inventario y la creación de contrato solo guardan el enlace que pega el funcionario
en `registro_fotografico`. La app no se conecta con Google Drive (no hay API ni credenciales de Drive en este proyecto ni
en el panel comercial). El funcionario crea la carpeta, sube las fotos y comparte la carpeta a mano.

Errores típicos del proceso manual:

- Enlace equivocado o que no es de una carpeta.
- Carpeta sin compartir: la vista pública no la puede abrir y el destinatario no ve nada.
- Nombres de carpeta distintos según quién la crea.

## Opciones

1. **Dejarlo manual** (lo actual). No cuesta nada, pero depende de la persona.
2. **La app crea la carpeta y la persona sube las fotos desde Drive (recomendada).**
   - Al abrir la revisión o el inventario, la app crea la carpeta con un nombre estándar, por ejemplo
     `Contrato 859 · Inmueble 10670 · Entrega 2026-12-12`, dentro de la carpeta de registros fotográficos.
   - La deja compartida como "Cualquier persona con el enlace" y llena sola `registro_fotografico`.
   - El funcionario sube las fotos con la app de Drive del celular, que es más estable que un formulario web con
     muchas fotos pesadas.
   - Quita casi todos los errores del enlace con poco trabajo.
3. **Subir las fotos desde el caso.**
   - Se escogen las fotos en el panel, se comprimen (regla del proyecto para imágenes) y se suben a la carpeta.
   - La app puede listar las fotos y mostrarlas dentro del informe, cosa que hoy Drive impide con la carpeta embebida.
   - Es lo más trabajoso y frágil: decenas o cientos de fotos desde celular con mala señal, subidas a medias,
     reintentos y límites de tamaño del servidor.

## Requisitos para las opciones 2 y 3

- Proyecto en Google Cloud con la **API de Drive** activada.
- Una cuenta que pueda escribir en Drive:
  - **Google Workspace**: unidad compartida con una cuenta de servicio como miembro (lo más limpio).
  - **Gmail personal**: la cuenta de servicio no sirve (no tiene espacio propio); hay que autorizar la cuenta personal
    una vez (OAuth) y guardar el permiso en el servidor.
- Credenciales en el `.env` del servidor, nunca en el código.

**Por definir antes de empezar:** si el Drive de registros fotográficos es de Google Workspace o de un Gmail personal.

## Mejora pequeña posible sin conectar Drive

- Validar que el enlace sea de una carpeta (`drive.google.com/drive/folders/…`).
- Recordar en el formulario que la carpeta se comparta como "Cualquier persona con el enlace".

## Dónde tocaría

- Revisión antes de la ocupación: `src/App/Concerns/HandlesDeliveryReviewActions.php` (campo `registro_fotografico`).
- Inventario: `src/Modules/Inventory/InventoryInput.php` y `public/assets/js/admin-inventory-form.js`.
- Creación de contrato: `src/Modules/LeaseContracts/LeaseContractCreateView.php`.
- Vistas públicas: `src/Modules/DeliveryReview/DeliveryReviewPublicView.php` y `src/Modules/Inventory/InventoryPublicView.php`
  (hoy abren la carpeta en otra pestaña con un aviso; ver `docs/revision-entrega-nativa.md`).
