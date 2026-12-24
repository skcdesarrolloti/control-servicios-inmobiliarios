# Panel comercial: correcciones del simulador de ingreso neto

Para aplicar en la PC donde está la versión actual de `dashboard-comercial`. Antes de empezar: `git pull` y árbol limpio.
Los cambios de referencia son del commit `72ccb56e` de `control-servicios-inmobiliarios`
(`git show 72ccb56e`). **No copiar los archivos completos**: el panel comercial tiene nombres y partes propias.

## Texto para pegarle a Claude en esa PC

> En este proyecto (panel comercial) corrige el simulador de ingreso neto del propietario siguiendo
> `docs/instrucciones-panel-comercial-ingreso-neto.md` de `control-servicios-inmobiliarios` y su commit `72ccb56e`.
> Adapta cada cambio a los archivos de aquí, sin copiar archivos completos ni tocar otras herramientas. Agrega las
> pruebas de la lista, córrelas y muéstrame el resultado antes de subir.

## Archivos equivalentes

| Servicios inmobiliarios | Panel comercial |
|---|---|
| `src/Modules/Tools/OwnerPreapprovalService.php` | `src/Commercial/CommercialOwnerPreapprovalService.php` |
| `src/Modules/Tools/OwnerPreapprovalPdf.php` | `src/Commercial/CommercialOwnerPreapprovalPdf.php` |
| `src/Modules/Tools/OwnerPreapprovalView.php` | `src/Views/CommercialToolsView.php` |
| `public/assets/js/owner-net-income.js` | `public/assets/js/commercial-tools.js` |
| `tests/owner-preapproval-check.php` | `tests/Unit/CommercialOwnerPreapprovalTest.php` |

Los nombres salen de una copia del 22/12/2026: si algo cambió, buscar por la función.

## Qué corregir

1. **Plazo máximo.** Hoy es `duración − margen` (24 meses ofrece 22 cuotas).
   - `settings()`: agregar `max_term` (por defecto 10, de 1 a 60) y `min_remaining_months` (por defecto 3, de 0 a 60),
     leídos de `owner_credit_settings`.
   - `estimate()`: `'term' => $longest > 0 ? min($settings['max_term'], max(0, $longest - $settings['term_margin_months'])) : null`.
   - Vista: pasar `data-max-term` y `data-min-remaining`. JS (`preState`): el mismo tope.
   - PDF: cuando el tope recorta el plazo, decir «con un máximo de N cuotas».
2. **Condiciones que faltan.** Una función en PHP y la misma en JS (`pendingConditions`). Por inmueble:
   - sin póliza de servicios públicos;
   - sin garantía inmobiliaria;
   - contrato **nuevo** de menos de 12 meses;
   - contrato **vigente** al que le quedan menos de `min_remaining_months`, o con la fecha fin vencida.
3. **«Preaprobado» solo si no falta nada.** Si falta algo, el resumen y el PDF dicen «Crédito estimado hasta» y listan lo
   que falta; el WhatsApp dice «podrías acceder a un crédito de hasta…» y también lo lista.
4. **Contratos vigentes** (`addSource`). La etiqueta es «Meses que le quedan al contrato» con su fecha fin, y no se les
   exige el mínimo de 12 meses.
5. **Fecha fin vencida o vacía.** No suponer 12 meses: usar la opción `0`, dejar el plazo en «Según vigencia» y avisar.
   La fecha se corrige en Servicios inmobiliarios › Herramientas › Actualizar fechas fin.
6. **Créditos vigentes.** Guardar la cantidad en la herramienta y advertir en el resumen, el WhatsApp y el PDF que su saldo
   se descuenta. Limpiarla al cambiar de propietario o de modo.
7. **Textos.** Explicación corta del paso 2, y «Es el ingreso neto de N meses. Lo confirma el estudio del crédito».

No cambian las tarifas ni la fórmula del ingreso neto y del valor del crédito.

## Pruebas

| Caso | Debe salir |
|---|---|
| Contrato de 24 meses | Hasta 10 cuotas |
| Contrato vigente con 8 meses, póliza y garantía | Hasta 6 cuotas, sin advertencias |
| Contrato nuevo de 8 meses | Falta: mínimo 12 meses |
| Contrato vigente con fecha vencida | «Según vigencia», «Crédito estimado» y el aviso de la fecha |
| Inmueble sin póliza | Ni el WhatsApp ni el PDF dicen que está preaprobado |
| Propietario con un crédito vigente | Resumen, WhatsApp y PDF avisan que se descuenta el saldo |

Con el tope, el margen y la vigencia mínima de fábrica (10, 2 y 3 meses).
