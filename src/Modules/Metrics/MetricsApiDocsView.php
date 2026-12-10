<?php

declare(strict_types=1);

namespace SCM\Modules\Metrics;

/**
 * Métricas › Contratos › API de contratos: documentación de `?reporte=contratos` de public/metrics-api.php
 * dentro del panel, con un armador de consultas (admin-api-docs.js). Nunca muestra los tokens: solo si hay alguno activo.
 */
final class MetricsApiDocsView
{
  public const SUMMARY_FIELDS = [
    ['ocupaciones.cantidad', 'Contratos entregados en el periodo'],
    ['ocupaciones.canon', 'Suma del canon mensual de esos contratos, en pesos'],
    ['ocupaciones.canon_promedio', 'Canon promedio de esos contratos, en pesos'],
    ['desocupaciones.cantidad · .canon · .canon_promedio', 'Lo mismo para los contratos recibidos en el periodo'],
    ['balance', 'Ocupaciones menos desocupaciones; positivo = crece la cartera arrendada'],
    ['indice_reposicion_pct', 'Ocupaciones por cada 100 desocupaciones (null si no hubo desocupaciones)'],
    ['canon_neto', 'Canon que entró menos canon que salió, en pesos mensuales'],
    ['inventario_arrendado_al_cierre', 'Contratos arrendados el último día del periodo (o hoy)'],
    ['por_desocupar_hoy', 'Contratos en estado Por recibir a la fecha de hoy'],
  ];

  /** [campo, significado, columna del panel] */
  public const DETAIL_FIELDS = [
    ['movimiento', 'ocupacion o desocupacion', ''],
    ['contrato', 'Número del contrato', 'Contrato'],
    ['inmueble', 'Código del inmueble', 'Inmueble'],
    ['direccion', 'Dirección del inmueble', 'Dirección'],
    ['arrendatario', 'Nombre del arrendatario', 'Arrendatario'],
    ['tipo', 'Tipo de inmueble', 'Tipo'],
    ['destinacion', 'Vivienda o Comercio', 'Destinación'],
    ['nombre_funcionario', 'Funcionario responsable (funcionario = su id)', 'Funcionario'],
    ['ingreso', 'Fecha de ocupación: entrega o, si falta, inicio del contrato', 'Fecha entrega'],
    ['egreso', 'Fecha de desocupación: recibo o, si falta, fin del contrato', ''],
    ['fecha_entrega · inicio_contrato · fecha_recibo · fin', 'Fechas tal como están en el contrato', ''],
    ['duracion_meses', 'Duración del contrato en meses', 'Duración'],
    ['dias_gracia', 'Días de gracia (dias_gracia_fuente: contrato, cierre o mandato)', 'Días de gracia'],
    ['porcentaje_derechos', 'Porcentaje de derechos inmobiliarios', '% Derechos'],
    ['porcentaje_administracion', 'Porcentaje de administración', '% Admin.'],
    ['canon', 'Canon mensual, en pesos', 'Canon'],
    ['admin', 'Valor de administración, en pesos', 'Administración'],
    ['total', 'Canon más administración, en pesos', 'Total'],
    ['estado', 'entregado, por_recibir o recibido', 'Estado actual'],
    ['estado_simi', 'Correcto, Incorrecto o Sin auditar (observaciones_simi aparte)', 'Estado SIMI'],
  ];

  public const ERRORS = [
    ['400', 'invalid_period', 'Fecha mal escrita; usar AAAA-MM o AAAA-MM-DD'],
    ['400', 'invalid_filter', 'Valor no válido en estado o auditoria_simi'],
    ['401', 'unauthorized', 'Falta el token o no es válido; revisar la cabecera X-Api-Key'],
    ['404', 'unknown_report', 'El nombre del reporte está mal escrito'],
    ['405', 'method_not_allowed', 'Se usó un método distinto de GET'],
    ['500', 'metrics_api_failed', 'Error interno; enviar a Desarrollo TI la referencia del mensaje'],
    ['503', 'not_configured', 'La API aún no tiene tokens activos en el servidor'],
  ];

  /**
   * @param string $endpoint URL completa de metrics-api.php
   * @param int $activeTokens tokens válidos en METRICS_API_TOKENS (nunca los tokens mismos)
   * @param list<array{id:string,name:string}> $employees funcionarios del panel para el filtro
   */
  public function render(string $endpoint, int $activeTokens, array $employees): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $icon = static fn(string $name): string => '<span class="material-symbols-outlined" aria-hidden="true">' . $name . '</span>';
    $today = new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota'));
    $month = $today->format('Y-m');
    $year = (int) $today->format('Y');
    usort($employees, static fn(array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
    ob_start();
?>
    <section class="scm-cm scm-apidoc" data-scm-api-docs data-endpoint="<?= $e($endpoint) ?>" aria-labelledby="scm-apidoc-title">
      <header class="scm-cm-head">
        <div class="scm-cm-head-copy">
          <p class="scm-cm-kicker">Contratos de arrendamiento · Integraciones</p>
          <h1 id="scm-apidoc-title">API de contratos</h1>
          <p class="scm-cm-subtitle">Las mismas cifras de Ocupaciones, Desocupaciones y Ocupaciones vs Desocupaciones en formato JSON, para Excel, Power BI u otra aplicación. Solo lectura.</p>
        </div>
        <div class="scm-cm-head-actions">
          <?php if ($activeTokens > 0): ?>
            <span class="scm-apidoc-status is-on"><?= $icon('check_circle') ?>API activa · <?= $activeTokens ?> <?= $activeTokens === 1 ? 'token' : 'tokens' ?></span>
          <?php else: ?>
            <span class="scm-apidoc-status is-off"><?= $icon('error') ?>Sin token configurado</span>
          <?php endif; ?>
        </div>
      </header>

      <div class="scm-apidoc-grid">
        <article class="scm-apidoc-card">
          <h2><?= $icon('link') ?>Acceso</h2>
          <dl class="scm-apidoc-facts">
            <div><dt>URL</dt><dd><code data-scm-api-docs-endpoint><?= $e($endpoint) ?></code><button type="button" class="scm-apidoc-copy" data-scm-api-docs-copy="<?= $e($endpoint) ?>" title="Copiar URL"><?= $icon('content_copy') ?></button></dd></div>
            <div><dt>Método</dt><dd><code>GET</code></dd></div>
            <div><dt>Reporte</dt><dd><code>reporte=contratos</code></dd></div>
            <div><dt>Cabecera</dt><dd><code>X-Api-Key: &lt;token&gt;</code> <small>o <code>Authorization: Bearer &lt;token&gt;</code></small></dd></div>
            <div><dt>Formato</dt><dd>JSON UTF-8 · fechas <code>AAAA-MM-DD</code> · pesos enteros</dd></div>
          </dl>
          <p class="scm-apidoc-note"><?= $icon('lock') ?>El token lo entrega Desarrollo TI por un canal privado. No va en la URL ni en páginas públicas; cada aplicación tiene el suyo y se puede desactivar por separado.</p>
          <?php if ($activeTokens === 0): ?>
            <p class="scm-apidoc-note is-warn"><?= $icon('warning') ?>Mientras no haya un token en <code>METRICS_API_TOKENS</code> (archivo <code>.env</code> del servidor), la API responde 503.</p>
          <?php endif; ?>
        </article>

        <article class="scm-apidoc-card">
          <h2><?= $icon('lightbulb') ?>Qué se cuenta</h2>
          <ul class="scm-apidoc-defs">
            <li><strong>Ocupación</strong> · contrato entregado, en su fecha de entrega (o el inicio del contrato si no la tiene).</li>
            <li><strong>Desocupación</strong> · contrato recibido, en su fecha de recibo (o el fin del contrato si no la tiene).</li>
            <li><strong>Inventario arrendado</strong> · contratos arrendados al cierre del periodo.</li>
            <li>Los desistidos y los que siguen por entregar no cuentan: nunca ocuparon el inmueble.</li>
          </ul>
        </article>
      </div>

      <article class="scm-apidoc-card scm-apidoc-builder" data-scm-api-docs-builder>
        <h2><?= $icon('tune') ?>Arma tu consulta</h2>
        <p class="scm-apidoc-lead">Elige el periodo y los filtros: la URL se arma sola, lista para copiar en Excel, Power BI o curl.</p>
        <div class="scm-apidoc-form">
          <label><span>Periodo</span>
            <select data-api-field="periodo">
              <option value="actual">Mes en curso</option>
              <option value="mes">Un mes</option>
              <option value="anio" selected>Un año</option>
              <option value="rango">Rango de meses</option>
            </select>
          </label>
          <label data-api-period="mes" hidden><span>Mes</span><input type="month" data-api-field="mes" value="<?= $month ?>" max="<?= $month ?>"></label>
          <label data-api-period="anio"><span>Año</span><select data-api-field="anio"><?php for ($y = $year; $y >= 2015; $y--): ?><option value="<?= $y ?>"><?= $y ?></option><?php endfor; ?></select></label>
          <label data-api-period="rango" hidden><span>Desde</span><input type="month" data-api-field="desde" value="<?= $year ?>-01" max="<?= $month ?>"></label>
          <label data-api-period="rango" hidden><span>Hasta</span><input type="month" data-api-field="hasta" value="<?= $month ?>" max="<?= $month ?>"></label>
          <label><span>Destinación</span><select data-api-field="destinacion"><option value="">Todas</option><option>Vivienda</option><option>Comercio</option></select></label>
          <label><span>Estado actual</span><select data-api-field="estado"><option value="">Todos</option><option value="entregado">Entregado</option><option value="por_recibir">Por recibir</option><option value="recibido">Recibido</option></select></label>
          <label><span>Auditoría SIMI</span><select data-api-field="auditoria_simi"><option value="">Todas</option><option value="correcto">Correcto</option><option value="incorrecto">Incorrecto</option><option value="pendiente">Sin auditar</option></select></label>
          <label><span>Funcionario</span><select data-api-field="funcionario"><option value="">Todos</option><?php foreach ($employees as $employee): ?><option value="<?= $e($employee['id']) ?>"><?= $e($employee['name']) ?></option><?php endforeach; ?></select></label>
          <label><span>Tipo de inmueble</span><input type="text" data-api-field="tipo" placeholder="Apartamento, Casa, Local…"></label>
          <label><span>Arrendatario</span><input type="text" data-api-field="arrendatario" placeholder="Parte del nombre"></label>
          <label><span>Inmueble</span><input type="text" data-api-field="inmueble" placeholder="Código o dirección"></label>
          <label><span>Contrato</span><input type="text" data-api-field="contrato" placeholder="Número de contrato"></label>
          <label class="scm-apidoc-check"><input type="checkbox" data-api-field="detalle" checked><span>Incluir el detalle contrato por contrato</span></label>
        </div>
        <div class="scm-apidoc-output">
          <div class="scm-apidoc-output-head"><strong>URL</strong><button type="button" class="scm-cm-btn scm-cm-btn-ghost" data-scm-api-docs-copy-target="url"><?= $icon('content_copy') ?><span>Copiar URL</span></button></div>
          <pre class="scm-apidoc-code" data-scm-api-docs-out="url"></pre>
          <div class="scm-apidoc-output-head"><strong>curl</strong><button type="button" class="scm-cm-btn scm-cm-btn-ghost" data-scm-api-docs-copy-target="curl"><?= $icon('content_copy') ?><span>Copiar comando</span></button></div>
          <pre class="scm-apidoc-code" data-scm-api-docs-out="curl"></pre>
        </div>
        <p class="scm-apidoc-hint">Los filtros de texto no distinguen mayúsculas ni tildes. El estado actual solo filtra las ocupaciones, como en el panel; ni el estado ni la auditoría SIMI cambian el inventario arrendado.</p>
      </article>

      <div class="scm-apidoc-grid">
        <article class="scm-apidoc-card">
          <h2><?= $icon('summarize') ?>Resumen del periodo <small>data.resumen</small></h2>
          <div class="scm-apidoc-table-wrap"><table class="scm-apidoc-table">
            <thead><tr><th>Campo</th><th>Significado</th></tr></thead>
            <tbody><?php foreach (self::SUMMARY_FIELDS as [$field, $meaning]): ?><tr><td><code><?= $e($field) ?></code></td><td><?= $e($meaning) ?></td></tr><?php endforeach; ?></tbody>
          </table></div>
          <p class="scm-apidoc-hint">También trae <code>ocupaciones_por_destinacion</code> y <code>desocupaciones_por_destinacion</code> (Vivienda y Comercio) y <code>mensual</code>: una fila por mes con ocupaciones, desocupaciones, balance e inventario al cierre.</p>
        </article>

        <article class="scm-apidoc-card">
          <h2><?= $icon('table_view') ?>Excel y Power BI</h2>
          <ol class="scm-apidoc-steps">
            <li><strong>Excel:</strong> Datos › Obtener datos › De otras fuentes › De la web. <strong>Power BI:</strong> Obtener datos › Web.</li>
            <li>Elegir <em>Avanzado</em> y pegar la URL armada arriba.</li>
            <li>En <em>Parámetros de encabezado de solicitud HTTP</em> escribir <code>X-Api-Key</code> y, al lado, el token.</li>
            <li>En Power Query abrir <code>data</code> y luego <code>detalle</code> (o <code>mensual</code>) y elegir <em>A la tabla</em>.</li>
            <li>Expandir las columnas y <em>Cerrar y cargar</em>. Con <em>Actualizar</em> se traen los datos del día.</li>
          </ol>
        </article>
      </div>

      <article class="scm-apidoc-card">
        <h2><?= $icon('view_list') ?>Detalle contrato por contrato <small>data.detalle · con detalle=1</small></h2>
        <p class="scm-apidoc-lead">Una fila por cada ocupación y cada desocupación del periodo, con las columnas de la tabla del panel. Un contrato que entró y salió en el mismo periodo aparece dos veces.</p>
        <div class="scm-apidoc-table-wrap"><table class="scm-apidoc-table">
          <thead><tr><th>Campo</th><th>Significado</th><th>Columna del panel</th></tr></thead>
          <tbody><?php foreach (self::DETAIL_FIELDS as [$field, $meaning, $column]): ?><tr><td><code><?= $e($field) ?></code></td><td><?= $e($meaning) ?></td><td><?= $column === '' ? '<span class="scm-apidoc-muted">—</span>' : $e($column) ?></td></tr><?php endforeach; ?></tbody>
        </table></div>
      </article>

      <div class="scm-apidoc-grid">
        <article class="scm-apidoc-card">
          <h2><?= $icon('report') ?>Errores</h2>
          <p class="scm-apidoc-lead">Si algo falla, la respuesta trae <code>"success": false</code>, un <code>message</code> en español y un <code>error_code</code>.</p>
          <div class="scm-apidoc-table-wrap"><table class="scm-apidoc-table">
            <thead><tr><th>HTTP</th><th>error_code</th><th>Causa</th></tr></thead>
            <tbody><?php foreach (self::ERRORS as [$status, $code, $cause]): ?><tr><td><span class="scm-apidoc-http is-<?= $e($status[0]) ?>xx"><?= $e($status) ?></span></td><td><code><?= $e($code) ?></code></td><td><?= $e($cause) ?></td></tr><?php endforeach; ?></tbody>
          </table></div>
        </article>

        <article class="scm-apidoc-card">
          <h2><?= $icon('add_chart') ?>Otros reportes de contratos</h2>
          <p class="scm-apidoc-lead">Con el mismo token y los mismos parámetros de periodo:</p>
          <ul class="scm-apidoc-defs">
            <li><code>reporte=crecimiento</code> · aumentos de canon y administración por cartas de aumento, con el incremento en pesos y la cartera actual.</li>
            <li><code>reporte=costo_entrega_recibo</code> · comisión y derechos de los contratos entregados frente a lo pagado en entregas y recibos.</li>
            <li><code>reporte=funcionarios</code> · ids y nombres de los funcionarios para el filtro.</li>
          </ul>
        </article>
      </div>
    </section>
<?php
    return (string) ob_get_clean();
  }
}
