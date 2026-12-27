<?php

declare(strict_types=1);

namespace SCM\Modules\Metrics;

/**
 * Métricas › Documentación API externas: cómo consultar public/metrics-api.php desde otras apps, un apartado por
 * grupo del menú Métricas (Casos, Mantenimiento, Servicios públicos, Contratos, Presupuesto y ejecución).
 * Cada reporte trae un armador de consultas (admin-api-docs.js). Nunca muestra los tokens: solo cuántos hay activos.
 */
final class MetricsApiDocsView
{
  /** Vista del panel por clave del menú (data-tab-key / ?tab=). */
  public const VIEWS = [
    'api_docs_casos' => 'casos',
    'api_docs_mantenimiento' => 'mantenimiento',
    'api_docs_servicios' => 'servicios',
    'api_docs_contratos' => 'contratos',
    'api_docs_presupuesto' => 'presupuesto',
  ];

  /** [título, subtítulo, icono, reportes] */
  public const GROUPS = [
    'casos' => ['Casos', 'Indicadores de gestión de casos', 'confirmation_number', ['casos']],
    'mantenimiento' => ['Mantenimiento', 'Cotizaciones, revisiones y costos', 'build', ['cotizaciones', 'revision_preventiva', 'costo_beneficio_mantenimiento']],
    'servicios' => ['Servicios públicos', 'Revisiones de servicios públicos', 'water_drop', ['servicios_publicos']],
    'contratos' => ['Contratos', 'Ocupaciones, desocupaciones y crecimiento', 'contract', ['contratos', 'crecimiento', 'costo_entrega_recibo']],
    'presupuesto' => ['Presupuesto y ejecución', 'Metas y cumplimiento', 'query_stats', ['presupuesto', 'funcionarios']],
  ];

  /**
   * Cada reporte: título, qué responde, reglas de conteo, periodo (standard|budget|none), filtros del armador
   * [param, tipo (text|select|employee|check), etiqueta, opciones o placeholder, explicación] y campos [campo, significado].
   */
  public const REPORTS = [
    'casos' => [
      'title' => 'Casos',
      'lead' => 'Casos creados, cerrados y abiertos, con su antigüedad y el reparto por funcionario, tema y departamento.',
      'rules' => [
        'Solo cuenta los casos de los funcionarios del panel (los mismos de los filtros).',
        'Creados por fecha del caso; cerrados por la última actualización de los casos en estado Cerrado.',
        'Abiertos hoy (Nuevo y En proceso) y postergados son la foto de hoy: no dependen del periodo.',
      ],
      'period' => 'standard',
      'filters' => [
        ['funcionario', 'employee', 'Funcionario', '', 'Id del funcionario (ver reporte funcionarios)'],
        ['tema', 'text', 'Tema', 'Reparaciones locativas', 'Tema del caso, escrito exactamente como en el panel'],
        ['departamento', 'text', 'Departamento', 'Mantenimiento', 'Departamento, escrito exactamente como en el panel'],
        ['detalle', 'check', 'Incluir la lista de casos creados', '', 'Agrega data.detalle'],
      ],
      'fields' => [
        ['resumen.creados', 'Casos creados en el periodo'],
        ['resumen.creados_por_estado', 'total, nuevo, en_proceso, postergado, cerrado y otros de los creados'],
        ['resumen.cerrados_en_periodo', 'Casos cerrados en el periodo, sin importar cuándo se crearon'],
        ['resumen.balance', 'Creados menos cerrados; positivo = entran más de los que salen'],
        ['resumen.abiertos_hoy', 'Nuevos y en proceso hoy, de cualquier fecha'],
        ['resumen.abiertos_mas_30_dias', 'Abiertos hoy con más de 30 días'],
        ['resumen.postergados_hoy', 'Casos en estado Postergado hoy'],
        ['antiguedad_abiertos', 'Abiertos hoy por antigüedad: hasta_7_dias, 8_a_30_dias, 31_a_90_dias, mas_de_90_dias'],
        ['mensual[]', 'mes, creados y cerrados de cada mes'],
        ['por_funcionario[]', 'id, nombre, creados (por estado), abiertos_hoy y abiertos_mas_30_dias'],
        ['por_tema[] · por_departamento[]', 'nombre y conteo por estado de los creados'],
        ['detalle[]', 'estado, estado_administrativo, tema, departamento, funcionario, nombre_funcionario, fecha y cerrado'],
      ],
    ],
    'cotizaciones' => [
      'title' => 'Cotizaciones',
      'lead' => 'Cotizaciones de mantenimiento creadas, sin enviar y aprobadas, con su valor y la administración ganada.',
      'rules' => [
        'Creadas y sin enviar se cuentan por la fecha de la cotización.',
        'Aprobadas se cuentan por la fecha de respuesta (estado Aprobada).',
        'La administración va sin IVA.',
      ],
      'period' => 'standard',
      'filters' => [
        ['categoria', 'text', 'Categoría', 'Correctiva', 'Categoría de la cotización, escrita como en el panel'],
        ['detalle', 'check', 'Incluir la lista de cotizaciones', '', 'Agrega data.detalle'],
      ],
      'fields' => [
        ['resumen.creadas', 'cantidad, valor_total y administracion de las creadas'],
        ['resumen.sin_enviar', 'cantidad, valor_total y administracion de las creadas que no se enviaron'],
        ['resumen.aprobadas', 'cantidad, valor_total y administracion_ganada de las aprobadas'],
        ['creadas_por_estado · creadas_por_categoria', 'cantidad, valor_total y administracion por estado y por categoría'],
        ['mensual[]', 'mes con creadas, sin_enviar y aprobadas'],
        ['detalle[]', 'id, ticket, contrato, inmueble, direccion, destinatario, categoria, tipo, estado, enviada, fecha, respuesta, total y admin'],
      ],
    ],
    'revision_preventiva' => [
      'title' => 'Revisión preventiva',
      'lead' => 'Avance de las revisiones preventivas: pendientes, colas de trabajo, revisiones del periodo y sus cotizaciones.',
      'rules' => [
        'Revisiones, daños y cotizaciones se cuentan por la fecha de la revisión.',
        'Pendientes y colas (sin cita, cita sin realizar, sin enviar) son la foto de hoy.',
        'Las claves son las internas del panel (en inglés), igual que en la vista de Métricas.',
      ],
      'period' => 'standard',
      'filters' => [],
      'fields' => [
        ['pending', 'Contratos sin revisión este año: total, overdue (vencidas), month (este mes), later, without_case (sin caso)'],
        ['queues', 'sin_cita, cita_sin_realizar y sin_enviar, cada una con total y overdue'],
        ['reviews', 'total, sent, unsent, damages, no_damages, with_quote, without_quote y send_days (mediana de días hasta enviar)'],
        ['quotes', 'Cotizaciones de esas revisiones: total, aprobada, esperando, sin_enviar, desaprobada, quoted, approved_value, admin, admin_pending'],
        ['staff[]', 'Por funcionario: name, total, damages, unsent'],
        ['trend', 'Por mes (AAAA-MM): total, damages, sent'],
        ['stats', 'Cumplimiento del mes según Reportes gerenciales (null si no está disponible)'],
      ],
    ],
    'costo_beneficio_mantenimiento' => [
      'title' => 'Costo-beneficio mantenimiento',
      'lead' => 'Administración ganada en cotizaciones aprobadas frente a lo pagado en revisiones correctivas y preventivas.',
      'rules' => [
        'Ingreso: administración (sin IVA) de las cotizaciones aprobadas, por fecha de respuesta.',
        'Gasto: servicio y transporte de los reportes administrativos de correctivas y preventivas, por fecha del reporte.',
      ],
      'period' => 'standard',
      'filters' => [
        ['detalle', 'check', 'Incluir ingresos y gastos uno por uno', '', 'Agrega data.detalle.ingresos y data.detalle.gastos'],
      ],
      'fields' => [
        ['resumen.ingresos · registros_ingreso', 'Administración ganada y cuántas cotizaciones la componen'],
        ['resumen.gastos · registros_gasto', 'Total pagado y cuántos reportes lo componen'],
        ['resumen.gasto_servicio · gasto_transporte', 'Gasto separado en servicio y transporte'],
        ['resumen.gastos_por_estado', 'pagado, en_cobro y sin_cobrar'],
        ['resumen.beneficio_neto', 'Ingresos menos gastos'],
        ['resumen.relacion_ingreso_gasto', 'Ingresos ÷ gastos (null sin gastos)'],
        ['mensual[]', 'Las mismas cifras por mes'],
        ['gastos_excluidos · sin_fecha', 'Lo que no entra en la vista o no tiene fecha'],
      ],
    ],
    'servicios_publicos' => [
      'title' => 'Revisiones de servicios públicos',
      'lead' => 'Avance de las revisiones de servicios públicos, el estado de pago encontrado y los casos críticos.',
      'rules' => [
        'Revisiones, deuda y casos críticos creados se cuentan por la fecha del periodo.',
        'Pendientes, vencidas y contratos más atrasados son la foto de hoy.',
        'La deuda de un contrato revisado varias veces vale una sola vez (su saldo más reciente).',
        'Las claves son las internas del panel (en inglés), igual que en la vista de Métricas.',
      ],
      'period' => 'standard',
      'filters' => [],
      'fields' => [
        ['pending', 'base, overdue, overdue_year, overdue_old, month y unconfigured (contratos sin servicios configurados)'],
        ['aging', 'Vencidas por antigüedad: d30, d60, d90, older'],
        ['late[]', 'Los 10 contratos más atrasados: contract, address, tenant, due (fecha unix) y days'],
        ['reviews', 'total, during (durante el contrato), none, debt y por estado: al_dia, m30, m60, critico'],
        ['services', 'luz, agua y gas: label, reviewed, debt y conteo por estado'],
        ['staff[]', 'Por funcionario: name, total, critico, mora'],
        ['trend', 'Por mes (AAAA-MM): total, mora, critico'],
        ['critical', 'Casos críticos: created, open, overdue, closed del periodo y open_now, overdue_now de hoy'],
        ['stats', 'Cumplimiento del mes según Reportes gerenciales (null si no está disponible)'],
      ],
    ],
    'contratos' => [
      'title' => 'Ocupaciones y desocupaciones',
      'lead' => 'Las mismas cifras de Ocupaciones, Desocupaciones y Ocupaciones vs Desocupaciones, con el detalle de la tabla del panel.',
      'rules' => [
        'Ocupación: contrato entregado, en su fecha de entrega (o el inicio del contrato si no la tiene).',
        'Desocupación: contrato recibido, en su fecha de recibo (o el fin del contrato si no la tiene).',
        'Inventario arrendado: contratos arrendados al cierre del periodo. Desistidos y por entregar no cuentan.',
        'Los filtros de texto no distinguen mayúsculas ni tildes. El estado solo filtra ocupaciones; ni el estado ni la auditoría SIMI cambian el inventario.',
      ],
      'period' => 'standard',
      'filters' => [
        ['destinacion', 'select', 'Destinación', ['' => 'Todas', 'Vivienda' => 'Vivienda', 'Comercio' => 'Comercio'], 'Vivienda o Comercio'],
        ['estado', 'select', 'Estado actual', ['' => 'Todos', 'entregado' => 'Entregado', 'por_recibir' => 'Por recibir', 'recibido' => 'Recibido'], 'Solo filtra las ocupaciones'],
        ['auditoria_simi', 'select', 'Auditoría SIMI', ['' => 'Todas', 'correcto' => 'Correcto', 'incorrecto' => 'Incorrecto', 'pendiente' => 'Sin auditar'], 'correcto, incorrecto o pendiente'],
        ['funcionario', 'employee', 'Funcionario', '', 'Id del funcionario responsable'],
        ['tipo', 'text', 'Tipo de inmueble', 'Apartamento', 'Tipo, escrito como en el contrato'],
        ['arrendatario', 'text', 'Arrendatario', 'Parte del nombre', 'Contiene, sin tildes ni mayúsculas'],
        ['inmueble', 'text', 'Inmueble', 'Código o dirección', 'Busca en el código y en la dirección'],
        ['contrato', 'text', 'Contrato', 'Número de contrato', 'Número completo o en parte'],
        ['detalle', 'check', 'Incluir el detalle contrato por contrato', '', 'Agrega data.detalle'],
      ],
      'fields' => [
        ['resumen.ocupaciones', 'cantidad, canon (suma mensual) y canon_promedio de los contratos entregados'],
        ['resumen.desocupaciones', 'cantidad, canon y canon_promedio de los contratos recibidos'],
        ['resumen.balance', 'Ocupaciones menos desocupaciones'],
        ['resumen.indice_reposicion_pct', 'Ocupaciones por cada 100 desocupaciones (null sin desocupaciones)'],
        ['resumen.canon_neto', 'Canon que entró menos canon que salió, en pesos mensuales'],
        ['resumen.inventario_arrendado_al_cierre', 'Contratos arrendados el último día del periodo (o hoy)'],
        ['resumen.por_desocupar_hoy', 'Contratos en estado Por recibir hoy'],
        ['ocupaciones_por_destinacion · desocupaciones_por_destinacion', 'Vivienda y Comercio con cantidad, canon y canon_promedio'],
        ['mensual[]', 'mes, ocupaciones, desocupaciones, balance e inventario_al_cierre'],
        ['detalle[]', 'movimiento, contrato, inmueble, direccion, arrendatario, tipo, destinacion, gestion, funcionario, nombre_funcionario, ingreso, egreso, fecha_entrega, inicio_contrato, fecha_recibo, fin, duracion_meses, dias_gracia, dias_gracia_fuente, porcentaje_derechos, porcentaje_administracion, canon, admin, total, estado, estado_simi y observaciones_simi'],
      ],
    ],
    'crecimiento' => [
      'title' => 'Crecimiento de la empresa',
      'lead' => 'Aumentos de canon y de administración por cartas de aumento, y la cartera arrendada actual.',
      'rules' => [
        'Cada carta cuenta en su fecha. El valor anterior es la carta previa del mismo contrato o, si no hay, el nuevo ÷ (1 + %).',
        'Las claves son las internas del panel (en inglés), igual que en la vista de Métricas.',
      ],
      'period' => 'standard',
      'filters' => [],
      'fields' => [
        ['types.canon · types.admin', 'letters (cartas), increase (pesos de aumento), before, after, pct_sum, pct_count y unknown (sin valor anterior)'],
        ['trend', 'Por mes (AAAA-MM): canon, canon_increase, admin, admin_increase'],
        ['top[]', 'Los 15 mayores aumentos: type, contract, property, tenant, date (unix), before, after, increase, pct'],
        ['portfolio', 'Cartera entregada hoy: contracts, canon y admin'],
      ],
    ],
    'costo_entrega_recibo' => [
      'title' => 'Costo entrega y recibo',
      'lead' => 'Comisión y derechos de los contratos entregados frente a lo pagado en entregas y recibos.',
      'rules' => [
        'Ingreso: un mes de comisión (canon × % de administración) más los derechos (canon × % de derechos) de cada contrato, en el mes de su fecha de entrega.',
        'Gasto: servicio y transporte de los reportes de entregas y recibos, por fecha del reporte.',
      ],
      'period' => 'standard',
      'filters' => [
        ['detalle', 'check', 'Incluir ingresos y gastos uno por uno', '', 'Agrega data.detalle.ingresos y data.detalle.gastos'],
      ],
      'fields' => [
        ['resumen.ingresos · comision · derechos', 'Ingreso total y sus dos partes'],
        ['resumen.registros_ingreso', 'Contratos entregados en el periodo'],
        ['resumen.gastos · gasto_servicio · gasto_transporte', 'Lo pagado y sus dos partes'],
        ['resumen.gastos_por_estado', 'pagado, en_cobro y sin_cobrar'],
        ['resumen.beneficio_neto · relacion_ingreso_gasto', 'Ingresos menos gastos e ingresos ÷ gastos'],
        ['mensual[]', 'Las mismas cifras por mes'],
      ],
    ],
    'presupuesto' => [
      'title' => 'Presupuesto y ejecución',
      'lead' => 'Metas y ejecución de cada actividad de un funcionario, en el mes y acumulado, más el cumplimiento de su cargo.',
      'rules' => [
        'Sale de Reportes gerenciales: solo el año en curso y el anterior. Puede tardar unos segundos.',
        'Solo responde para los funcionarios del panel (reporte funcionarios).',
      ],
      'period' => 'budget',
      'filters' => [
        ['funcionario', 'employee', 'Funcionario', '', 'Obligatorio: id del funcionario'],
      ],
      'fields' => [
        ['funcionario · anio · mes · fecha_corte', 'A quién y a qué fecha corresponde'],
        ['activities[]', 'name, is_money (meta en pesos), available, month y accumulated (target, done, pct) y months (1 a 12)'],
        ['cumplimiento', 'reviews y stats (revisiones), cases y case_summary (casos al día), según el cargo'],
      ],
    ],
    'funcionarios' => [
      'title' => 'Funcionarios',
      'lead' => 'Lista de los funcionarios del panel, para saber qué id usar en los filtros y en presupuesto.',
      'rules' => ['No usa periodo ni filtros.'],
      'period' => 'none',
      'filters' => [],
      'fields' => [
        ['funcionarios[]', 'id, nombre e id_cargo'],
      ],
    ],
  ];

  public const ERRORS = [
    ['400', 'invalid_period · invalid_filter · missing_employee', 'Parámetro mal escrito o faltante'],
    ['401', 'unauthorized', 'Falta el token o no es válido; revisar la cabecera X-Api-Key'],
    ['404', 'unknown_report · unknown_employee', 'Reporte o funcionario que no existe'],
    ['405', 'method_not_allowed', 'Se usó un método distinto de GET'],
    ['500', 'metrics_api_failed', 'Error interno; enviar a Desarrollo TI la referencia del mensaje'],
    ['503', 'not_configured', 'La API aún no tiene tokens activos en el servidor'],
  ];

  public static function viewFromTab(string $tab): string
  {
    return self::VIEWS[strtolower(trim($tab))] ?? 'contratos';
  }

  /**
   * Documento para el PDF (HtmlPdfRenderer + api-docs-document.css): todos los apartados o solo uno.
   * Las URL de ejemplo usan el año en curso; nunca incluye tokens.
   */
  public static function documentHtml(string $endpoint, ?string $group, string $generatedBy, ?\DateTimeImmutable $now = null): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $now = ($now ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('America/Bogota'));
    $groups = $group !== null && isset(self::GROUPS[$group]) ? [$group => self::GROUPS[$group]] : self::GROUPS;
    $year = $now->format('Y');
    $example = static function (string $report, array $config) use ($endpoint, $year): string {
      $query = ['reporte' => $report];
      if ($config['period'] === 'standard') $query['anio'] = $year;
      if ($config['period'] === 'budget') $query += ['anio' => $year, 'mes' => '1', 'funcionario' => 'ID'];
      foreach ($config['filters'] as [$param, $type]) {
        if ($type === 'check') $query[$param] = '1';
      }
      return $endpoint . '?' . http_build_query($query);
    };
    $table = static function (array $head, array $rows) use ($e): string {
      $html = '<table class="apd-table"><thead><tr>';
      foreach ($head as $cell) $html .= '<th>' . $e($cell) . '</th>';
      $html .= '</tr></thead><tbody>';
      foreach ($rows as $row) {
        $html .= '<tr><td><code>' . $e($row[0]) . '</code></td>';
        foreach (array_slice($row, 1) as $cell) $html .= '<td>' . $e($cell) . '</td>';
        $html .= '</tr>';
      }
      return $html . '</tbody></table>';
    };
    $scope = count($groups) === 1 ? (string) reset($groups)[0] : 'Todos los apartados';

    $html = '<header class="apd-cover"><p class="apd-brand">SKC SuCasa Inmobiliaria</p><h1>Documentación API externas</h1>'
      . '<p class="apd-sub">' . $e($scope) . ' · Generado el ' . $e($now->format('d/m/Y H:i')) . ' por ' . $e($generatedBy) . '</p></header>';
    $html .= '<section class="apd-block"><h2>Acceso</h2><table class="apd-facts"><tbody>'
      . '<tr><th>URL</th><td><code>' . $e($endpoint) . '</code></td></tr>'
      . '<tr><th>Método</th><td><code>GET</code>; el reporte va en <code>reporte=</code></td></tr>'
      . '<tr><th>Cabecera</th><td><code>X-Api-Key: &lt;token&gt;</code> o <code>Authorization: Bearer &lt;token&gt;</code></td></tr>'
      . '<tr><th>Periodo</th><td><code>mes=AAAA-MM</code>, <code>anio=AAAA</code> o <code>desde</code>/<code>hasta</code> (AAAA-MM o AAAA-MM-DD). Sin periodo: mes en curso hasta hoy.</td></tr>'
      . '<tr><th>Formato</th><td>JSON UTF-8; fechas AAAA-MM-DD; valores en pesos enteros.</td></tr>'
      . '</tbody></table><p class="apd-note">El token lo entrega Desarrollo TI por un canal privado: no va en la URL ni en este documento. Cada aplicación tiene el suyo.</p>'
      . '<h3>Excel y Power BI</h3><ol class="apd-steps">'
      . '<li>Excel: Datos › Obtener datos › De otras fuentes › De la web. Power BI: Obtener datos › Web.</li>'
      . '<li>Elegir Avanzado y pegar la URL del reporte.</li>'
      . '<li>En Parámetros de encabezado de solicitud HTTP escribir <code>X-Api-Key</code> y, al lado, el token.</li>'
      . '<li>En Power Query abrir <code>data</code> y la lista que se necesite (<code>mensual</code>, <code>detalle</code>…) y elegir A la tabla.</li>'
      . '<li>Expandir las columnas y Cerrar y cargar. Con Actualizar se traen los datos del día.</li></ol></section>';

    foreach ($groups as [$title, $subtitle, , $reports]) {
      $html .= '<section class="apd-group"><h2 class="apd-group-title">' . $e($title) . ' <small>' . $e($subtitle) . '</small></h2>';
      foreach ($reports as $report) {
        $config = self::REPORTS[$report];
        $html .= '<article class="apd-report"><h3>' . $e($config['title']) . ' <code>reporte=' . $e($report) . '</code></h3>'
          . '<p class="apd-lead">' . $e($config['lead']) . '</p><ul class="apd-rules">';
        foreach ($config['rules'] as $rule) $html .= '<li>' . $e($rule) . '</li>';
        $html .= '</ul><p class="apd-label">Ejemplo</p><pre class="apd-code">' . $e($example($report, $config)) . '</pre>';
        if ($config['filters'] !== []) {
          $html .= '<p class="apd-label">Filtros</p>' . $table(['Filtro', 'Uso'], array_map(static fn(array $f): array => [$f[0], $f[4]], $config['filters']));
        }
        $html .= '<p class="apd-label">Qué devuelve (dentro de data)</p>' . $table(['Campo', 'Significado'], $config['fields']) . '</article>';
      }
      $html .= '</section>';
    }

    $html .= '<section class="apd-block apd-errors"><h2>Errores</h2><p class="apd-lead">Si algo falla, la respuesta trae "success": false, un message en español y un error_code.</p>'
      . $table(['HTTP', 'error_code', 'Causa'], self::ERRORS) . '</section>';
    return $html;
  }

  /**
   * @param string $endpoint URL completa de metrics-api.php
   * @param int $activeTokens tokens válidos en METRICS_API_TOKENS (nunca los tokens mismos)
   * @param list<array{id:string,name:string}> $employees funcionarios del panel para los filtros
   */
  public function render(string $endpoint, int $activeTokens, array $employees, string $initialView = 'contratos'): string
  {
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $icon = static fn(string $name): string => '<span class="material-symbols-outlined" aria-hidden="true">' . $name . '</span>';
    $initialView = isset(self::GROUPS[$initialView]) ? $initialView : 'contratos';
    usort($employees, static fn(array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
    $menuKeys = array_flip(self::VIEWS);
    ob_start();
?>
    <section class="scm-cm scm-apidoc" data-scm-api-docs data-endpoint="<?= $e($endpoint) ?>" data-initial-view="<?= $e($initialView) ?>" aria-labelledby="scm-apidoc-title">
      <header class="scm-cm-head">
        <div class="scm-cm-head-copy">
          <p class="scm-cm-kicker">Métricas · Integraciones</p>
          <h1 id="scm-apidoc-title">Documentación API externas</h1>
          <p class="scm-cm-subtitle">Las cifras del menú Métricas en formato JSON, para Excel, Power BI u otra aplicación. Mismas reglas que el panel; solo lectura.</p>
        </div>
        <div class="scm-cm-head-actions">
          <?php if ($activeTokens > 0): ?>
            <span class="scm-apidoc-status is-on"><?= $icon('check_circle') ?>API activa · <?= $activeTokens ?> <?= $activeTokens === 1 ? 'token' : 'tokens' ?></span>
          <?php else: ?>
            <span class="scm-apidoc-status is-off"><?= $icon('error') ?>Sin token configurado</span>
          <?php endif; ?>
          <button type="button" class="scm-cm-btn" data-scm-api-docs-pdf><?= $icon('picture_as_pdf') ?><span>Exportar PDF</span></button>
        </div>
      </header>

      <div class="scm-apidoc-modal" data-scm-api-docs-modal hidden>
        <div class="scm-apidoc-modal-box" role="dialog" aria-modal="true" aria-labelledby="scm-apidoc-modal-title">
          <header class="scm-apidoc-modal-head">
            <h2 id="scm-apidoc-modal-title"><?= $icon('picture_as_pdf') ?>Exportar PDF</h2>
            <label class="scm-apidoc-modal-scope"><span>Contenido</span>
              <select data-scm-api-docs-pdf-scope>
                <option value="">Todos los apartados</option>
                <?php foreach (self::GROUPS as $key => [$title]): ?><option value="<?= $e($key) ?>">Solo <?= $e($title) ?></option><?php endforeach; ?>
              </select>
            </label>
            <a class="scm-cm-btn" data-scm-api-docs-pdf-download hidden><?= $icon('download') ?><span>Descargar</span></a>
            <button type="button" class="scm-apidoc-modal-close" data-scm-api-docs-pdf-close aria-label="Cerrar"><?= $icon('close') ?></button>
          </header>
          <div class="scm-apidoc-modal-body" data-scm-api-docs-pdf-body></div>
        </div>
      </div>

      <nav class="scm-apidoc-tabs" role="tablist" aria-label="Apartados de la API">
        <?php foreach (self::GROUPS as $key => [$title, $subtitle, $groupIcon]): ?>
          <button type="button" role="tab" class="scm-apidoc-tab" data-scm-api-docs-view="<?= $e($key) ?>" data-tab-key="<?= $e($menuKeys[$key]) ?>" aria-selected="<?= $key === $initialView ? 'true' : 'false' ?>"><?= $icon($groupIcon) ?><span><strong><?= $e($title) ?></strong><small><?= $e($subtitle) ?></small></span></button>
        <?php endforeach; ?>
      </nav>

      <div class="scm-apidoc-grid">
        <article class="scm-apidoc-card">
          <h2><?= $icon('link') ?>Acceso</h2>
          <dl class="scm-apidoc-facts">
            <div><dt>URL</dt><dd><code><?= $e($endpoint) ?></code><button type="button" class="scm-apidoc-copy" data-scm-api-docs-copy="<?= $e($endpoint) ?>" title="Copiar URL"><?= $icon('content_copy') ?></button></dd></div>
            <div><dt>Método</dt><dd><code>GET</code> · el reporte va en <code>reporte=</code></dd></div>
            <div><dt>Cabecera</dt><dd><code>X-Api-Key: &lt;token&gt;</code> <small>o <code>Authorization: Bearer &lt;token&gt;</code></small></dd></div>
            <div><dt>Periodo</dt><dd><code>mes=AAAA-MM</code> · <code>anio=AAAA</code> · <code>desde</code>/<code>hasta</code> <small>sin periodo: mes en curso</small></dd></div>
            <div><dt>Formato</dt><dd>JSON UTF-8 · fechas <code>AAAA-MM-DD</code> · pesos enteros</dd></div>
          </dl>
          <p class="scm-apidoc-note"><?= $icon('lock') ?>El token lo entrega Desarrollo TI por un canal privado. No va en la URL ni en páginas públicas; cada aplicación tiene el suyo y se puede desactivar por separado.</p>
          <?php if ($activeTokens === 0): ?>
            <p class="scm-apidoc-note is-warn"><?= $icon('warning') ?><span>Mientras no haya un token en <code>METRICS_API_TOKENS</code> (archivo <code>.env</code> del servidor), la API responde 503.</span></p>
          <?php endif; ?>
        </article>

        <article class="scm-apidoc-card">
          <h2><?= $icon('table_view') ?>Excel y Power BI</h2>
          <ol class="scm-apidoc-steps">
            <li><strong>Excel:</strong> Datos › Obtener datos › De otras fuentes › De la web. <strong>Power BI:</strong> Obtener datos › Web.</li>
            <li>Elegir <em>Avanzado</em> y pegar la URL armada en el reporte que necesites.</li>
            <li>En <em>Parámetros de encabezado de solicitud HTTP</em> escribir <code>X-Api-Key</code> y, al lado, el token.</li>
            <li>En Power Query abrir <code>data</code> y luego la lista que necesites (<code>mensual</code>, <code>detalle</code>…) y elegir <em>A la tabla</em>.</li>
            <li>Expandir las columnas y <em>Cerrar y cargar</em>. Con <em>Actualizar</em> se traen los datos del día.</li>
          </ol>
        </article>
      </div>

      <?php foreach (self::GROUPS as $groupKey => [$groupTitle, , , $reports]): ?>
        <div class="scm-apidoc-view" data-scm-api-docs-panel="<?= $e($groupKey) ?>" role="tabpanel" <?= $groupKey === $initialView ? '' : 'hidden' ?>>
          <?php if (count($reports) > 1): ?>
            <p class="scm-apidoc-jump"><?= $e($groupTitle) ?>:
              <?php foreach ($reports as $report): ?><a href="#scm-apidoc-<?= $e($report) ?>"><?= $e(self::REPORTS[$report]['title']) ?></a><?php endforeach; ?>
            </p>
          <?php endif; ?>
          <?php foreach ($reports as $report): ?>
            <?= $this->reportCard($report, $employees, $e, $icon) ?>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>

      <article class="scm-apidoc-card">
        <h2><?= $icon('report') ?>Errores</h2>
        <p class="scm-apidoc-lead">Si algo falla, la respuesta trae <code>"success": false</code>, un <code>message</code> en español y un <code>error_code</code>.</p>
        <div class="scm-apidoc-table-wrap"><table class="scm-apidoc-table">
          <thead><tr><th>HTTP</th><th>error_code</th><th>Causa</th></tr></thead>
          <tbody><?php foreach (self::ERRORS as [$status, $code, $cause]): ?><tr><td><span class="scm-apidoc-http is-<?= $e($status[0]) ?>xx"><?= $e($status) ?></span></td><td><code><?= $e($code) ?></code></td><td><?= $e($cause) ?></td></tr><?php endforeach; ?></tbody>
        </table></div>
      </article>
    </section>
<?php
    return (string) ob_get_clean();
  }

  private function reportCard(string $report, array $employees, \Closure $e, \Closure $icon): string
  {
    $config = self::REPORTS[$report];
    $today = new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota'));
    $month = $today->format('Y-m');
    $year = (int) $today->format('Y');
    $employeeOptions = static function (string $empty) use ($employees, $e): string {
      $html = $empty === '' ? '' : '<option value="">' . $e($empty) . '</option>';
      foreach ($employees as $employee) $html .= '<option value="' . $e($employee['id']) . '">' . $e($employee['name']) . '</option>';
      return $html;
    };
    ob_start();
?>
    <article class="scm-apidoc-card scm-apidoc-report" id="scm-apidoc-<?= $e($report) ?>" data-scm-api-docs-builder data-report="<?= $e($report) ?>">
      <header class="scm-apidoc-report-head">
        <div>
          <h2><?= $e($config['title']) ?> <small>reporte=<?= $e($report) ?></small></h2>
          <p class="scm-apidoc-lead"><?= $e($config['lead']) ?></p>
        </div>
      </header>
      <ul class="scm-apidoc-defs"><?php foreach ($config['rules'] as $rule): ?><li><?= $e($rule) ?></li><?php endforeach; ?></ul>

      <div class="scm-apidoc-split">
        <div>
          <h3>Arma tu consulta</h3>
          <div class="scm-apidoc-form">
            <?php if ($config['period'] === 'standard'): ?>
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
            <?php elseif ($config['period'] === 'budget'): ?>
              <label><span>Año</span><select data-api-field="anio"><option value="<?= $year ?>"><?= $year ?></option><option value="<?= $year - 1 ?>"><?= $year - 1 ?></option></select></label>
              <label><span>Mes</span><select data-api-field="mes"><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>"<?= $m === (int) $today->format('n') ? ' selected' : '' ?>><?= $m ?></option><?php endfor; ?></select></label>
            <?php endif; ?>
            <?php foreach ($config['filters'] as [$param, $type, $label, $options]): ?>
              <?php if ($type === 'check'): ?>
                <label class="scm-apidoc-check"><input type="checkbox" data-api-field="<?= $e($param) ?>" data-api-param="<?= $e($param) ?>" checked><span><?= $e($label) ?></span></label>
              <?php elseif ($type === 'select'): ?>
                <label><span><?= $e($label) ?></span><select data-api-field="<?= $e($param) ?>" data-api-param="<?= $e($param) ?>"><?php foreach ($options as $value => $text): ?><option value="<?= $e($value) ?>"><?= $e($text) ?></option><?php endforeach; ?></select></label>
              <?php elseif ($type === 'employee'): ?>
                <label><span><?= $e($label) ?></span><select data-api-field="<?= $e($param) ?>" data-api-param="<?= $e($param) ?>"><?= $employeeOptions($config['period'] === 'budget' ? '' : 'Todos') ?></select></label>
              <?php else: ?>
                <label><span><?= $e($label) ?></span><input type="text" data-api-field="<?= $e($param) ?>" data-api-param="<?= $e($param) ?>" placeholder="<?= $e($options) ?>"></label>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
          <div class="scm-apidoc-output">
            <div class="scm-apidoc-output-head"><strong>URL</strong><button type="button" class="scm-cm-btn scm-cm-btn-ghost" data-scm-api-docs-copy-target="url"><?= $icon('content_copy') ?><span>Copiar URL</span></button></div>
            <pre class="scm-apidoc-code" data-scm-api-docs-out="url"></pre>
            <div class="scm-apidoc-output-head"><strong>curl</strong><button type="button" class="scm-cm-btn scm-cm-btn-ghost" data-scm-api-docs-copy-target="curl"><?= $icon('content_copy') ?><span>Copiar comando</span></button></div>
            <pre class="scm-apidoc-code" data-scm-api-docs-out="curl"></pre>
          </div>
          <?php if ($config['filters'] !== []): ?>
            <div class="scm-apidoc-table-wrap"><table class="scm-apidoc-table">
              <thead><tr><th>Filtro</th><th>Uso</th></tr></thead>
              <tbody><?php foreach ($config['filters'] as [$param, , , , $help]): ?><tr><td><code><?= $e($param) ?></code></td><td><?= $e($help) ?></td></tr><?php endforeach; ?></tbody>
            </table></div>
          <?php endif; ?>
        </div>
        <div>
          <h3>Qué devuelve <small>dentro de data</small></h3>
          <div class="scm-apidoc-table-wrap"><table class="scm-apidoc-table">
            <thead><tr><th>Campo</th><th>Significado</th></tr></thead>
            <tbody><?php foreach ($config['fields'] as [$field, $meaning]): ?><tr><td><code><?= $e($field) ?></code></td><td><?= $e($meaning) ?></td></tr><?php endforeach; ?></tbody>
          </table></div>
        </div>
      </div>
    </article>
<?php
    return (string) ob_get_clean();
  }
}
