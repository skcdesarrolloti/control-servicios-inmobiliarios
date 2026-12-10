# API de Métricas

API de **solo lectura** para que otras aplicaciones (Power BI, Excel, Google Sheets, un tablero gerencial, otro sistema) consulten los mismos indicadores del menú **Métricas** del panel de SKC SuCasa Inmobiliaria.

- **URL:** `https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/metrics-api.php`
- **Método:** `GET`
- **Formato:** JSON (UTF-8). Fechas `YYYY-MM-DD`, valores en pesos colombianos enteros, sin IVA donde se indica.
- **Dentro del panel:** Métricas › **Documentación API externas** (permiso `metricas_api_docs`, se habilita por cargo) tiene un apartado por grupo del menú (Casos, Mantenimiento, Servicios públicos, Contratos, Presupuesto y ejecución) con las reglas, los campos y un armador de consultas para copiar la URL de cada reporte. Vista: `src/Modules/Metrics/MetricsApiDocsView.php`, `public/assets/css/api-docs.css`, `public/assets/js/admin-api-docs.js`. Nunca muestra los tokens, solo cuántos hay activos. «Exportar PDF» genera en el servidor (acción `scm_metrics_api_docs_pdf`, `HtmlPdfRenderer` + `public/assets/css/api-docs-document.css`) la documentación completa o de un apartado y la muestra en un popup con Descargar.
- **Código:** `public/metrics-api.php` → `src/Modules/Metrics/MetricsApi.php`. Usa las mismas clases que el panel, así que las cifras coinciden con lo que se ve en pantalla.

## Autenticación

Cada aplicación usa su propio token, enviado en una cabecera (nunca en la URL):

```
X-Api-Key: <token>
```

o bien `Authorization: Bearer <token>`.

Los tokens se configuran en el `.env` del servidor, separados por coma (mínimo 32 caracteres cada uno):

```
METRICS_API_TOKENS=token_de_power_bi,token_del_tablero_gerencial
```

Para generar uno: `php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"`. Para revocar un acceso, se quita su token de la lista.
Sin tokens configurados la API responde `503`. La API está pensada para llamarse de servidor a servidor: no exponer el token en páginas web públicas.

## Periodo

Todos los reportes (salvo `funcionarios` y `presupuesto`) aceptan:

| Parámetro | Ejemplo | Significado |
|---|---|---|
| *(ninguno)* | | Mes en curso hasta hoy |
| `mes` | `2026-11` | Un mes completo |
| `anio` | `2026` | Un año (el año en curso llega hasta hoy) |
| `desde` / `hasta` | `2026-01` / `2026-06-15` | Rango libre; acepta `YYYY-MM` o `YYYY-MM-DD` |
| `detalle` | `1` | Agrega la lista de registros (`casos`, `cotizaciones`, `contratos`, `costo_*`) |

El periodo nunca termina después de hoy. Cada respuesta incluye `periodo.desde` y `periodo.hasta` ya resueltos, y casi todas traen un desglose `mensual`.

## Reportes (`?reporte=`)

| Reporte | Menú del panel | Filtros extra |
|---|---|---|
| `indice` | Lista de reportes disponibles | |
| `casos` | Casos | `tema`, `departamento`, `funcionario` (id) |
| `cotizaciones` | Mantenimiento › Cotizaciones | `categoria` |
| `revision_preventiva` | Mantenimiento › Revisión preventiva | |
| `costo_beneficio_mantenimiento` | Mantenimiento › Costo-beneficio | |
| `servicios_publicos` | Servicios públicos › Revisiones | |
| `contratos` | Contratos › Ocupaciones, Desocupaciones y comparativo | `funcionario`, `tipo`, `destinacion`, `estado` (`entregado`, `por_recibir`, `recibido`; solo ocupaciones), `auditoria_simi` (`correcto`, `incorrecto`, `pendiente`), `arrendatario`, `inmueble` (código o dirección), `contrato` |
| `crecimiento` | Contratos › Crecimiento de la empresa | |
| `costo_entrega_recibo` | Contratos › Costo entrega y recibo | |
| `funcionarios` | Funcionarios del panel (id, nombre, cargo) | |
| `presupuesto` | Presupuesto y ejecución | `funcionario` (obligatorio), `anio`, `mes` (1–12) |

### Qué trae cada uno

- **casos** — `resumen`: creados en el periodo (y por estado), cerrados en el periodo, balance, abiertos hoy, abiertos con más de 30 días, postergados. Además `antiguedad_abiertos`, `mensual`, `por_funcionario`, `por_tema`, `por_departamento`. Solo cuenta los funcionarios del panel. Los abiertos son la foto de hoy, no dependen del periodo.
- **cotizaciones** — `resumen.creadas` y `sin_enviar` (por fecha de la cotización) y `aprobadas` con `administracion_ganada` (por fecha de respuesta). También por estado, por categoría y `mensual`.
- **revision_preventiva** — pendientes y colas actuales (sin cita, cita sin realizar, sin enviar), revisiones del periodo (enviadas, con daños, con cotización), cotizaciones derivadas, funcionarios y tendencia mensual (`trend`), y el cumplimiento del mes según Reportes (`stats`).
- **servicios_publicos** — pendientes y vencidos, antigüedad, contratos más atrasados (`late`), revisiones del periodo por estado de pago (al día, 30, 60 días, crítico) y servicio, deuda encontrada, casos críticos, funcionarios y tendencia.
- **contratos** — ocupaciones y desocupaciones (cantidad, canon total y promedio), balance, índice de reposición, canon neto, inventario arrendado al cierre, contratos por desocupar hoy, por destinación y `mensual` con el inventario al cierre de cada mes. Los filtros de texto buscan "contiene" sin mayúsculas ni tildes, como en el panel; `estado` solo filtra ocupaciones y `auditoria_simi` mueve ocupaciones y desocupaciones, pero ninguno cambia el inventario. Con `detalle=1`, cada fila trae las columnas de la tabla del panel: fechas (entrega, inicio, recibo, fin), `duracion_meses`, `dias_gracia` y su fuente, `porcentaje_derechos`, `porcentaje_administracion`, `canon`, `admin`, `total`, `estado_simi` y `observaciones_simi`, además de tipo, destinación, funcionario, dirección, arrendatario e inmueble.
- **crecimiento** — cartas de aumento de canon y administración del periodo: incremento en pesos, valores antes/después, top de aumentos y cartera actual (`portfolio`).
- **costo_beneficio_mantenimiento** / **costo_entrega_recibo** — ingresos, gastos (servicio, transporte y por estado de pago), beneficio neto y relación ingreso/gasto, con desglose mensual.
- **presupuesto** — metas y ejecución de cada actividad del funcionario (mes y acumulado) más el cumplimiento de su cargo; sale de Reportes gerenciales, solo año en curso y anterior. Puede tardar unos segundos.

> Los reportes `revision_preventiva`, `servicios_publicos` y `crecimiento` devuelven las claves internas del panel (en inglés), tal como las usa la vista de Métricas.

## Ejemplos

```bash
# Casos de noviembre de 2026
curl -H "X-Api-Key: $TOKEN" \
  "https://sucasainmobiliaria.com.co/control-servicios-inmobiliarios/public/metrics-api.php?reporte=casos&mes=2026-11"

# Ocupaciones vs desocupaciones del año, solo vivienda
curl -H "X-Api-Key: $TOKEN" \
  ".../metrics-api.php?reporte=contratos&anio=2026&destinacion=Vivienda"

# Presupuesto de un funcionario en octubre
curl -H "X-Api-Key: $TOKEN" ".../metrics-api.php?reporte=presupuesto&funcionario=2871&anio=2026&mes=10"
```

**Power BI / Excel:** Obtener datos › Web › Avanzado: URL con los parámetros y, en *Parámetros de encabezado de solicitud HTTP*, `X-Api-Key` con el token.

Respuesta correcta (recortada):

```json
{
  "success": true,
  "generado": "2026-12-10T14:25:32-05:00",
  "data": {
    "reporte": "casos",
    "periodo": { "desde": "2026-12-01", "hasta": "2026-12-10" },
    "resumen": { "creados": 30, "cerrados_en_periodo": 33, "balance": -3, "abiertos_hoy": 233, "abiertos_mas_30_dias": 164 },
    "mensual": [{ "mes": "2026-12", "creados": 30, "cerrados": 33 }]
  }
}
```

## Errores

`{"success": false, "message": "...", "data": {"error_code": "..."}}`

| HTTP | `error_code` | Causa |
|---|---|---|
| 400 | `invalid_period`, `invalid_filter`, `missing_employee` | Parámetro mal escrito o faltante |
| 401 | `unauthorized` | Token ausente o inválido |
| 404 | `unknown_report`, `unknown_employee` | Reporte o funcionario inexistente |
| 405 | `method_not_allowed` | Solo se acepta `GET` |
| 500 | `metrics_api_failed` | Error interno; el mensaje trae una referencia para buscar en el log `[metrics-api:<ref>]` |
| 503 | `not_configured` | No hay `METRICS_API_TOKENS` en el servidor |
