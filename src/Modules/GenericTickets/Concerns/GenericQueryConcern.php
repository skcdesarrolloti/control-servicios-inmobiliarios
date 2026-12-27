<?php

declare(strict_types=1);

namespace SCM\Modules\GenericTickets\Concerns;

use SCM\Core\Auth;
use SCM\Support\HistoryLinkMap;
use SCM\Support\TimelineMaps\CertificacionesTimelineMap;
use SCM\Support\TimelineMaps\ContableTimelineMap;
use SCM\Support\TimelineMaps\ContractualTimelineMap;
use SCM\Support\TimelineMaps\EntregaTimelineMap;
use SCM\Support\TimelineMaps\PreventivaTimelineMap;
use SCM\Support\TimelineMaps\ReciboTimelineMap;

trait GenericQueryConcern
{
  public function parse_params_generic(array $input, string $prefix): array
  {
    $clean = static function ($v): string {
      return sanitize_text_field((string) ($v ?? ''));
    };
    $singleDate = $clean($input[$prefix . 'fecha'] ?? '');
    $dateFrom = $clean($input[$prefix . 'fecha_desde'] ?? '');
    $dateTo = $clean($input[$prefix . 'fecha_hasta'] ?? '');
    if ($singleDate !== '' && $dateFrom === '' && $dateTo === '') {
      $dateFrom = $singleDate;
      $dateTo = $singleDate;
    }
    if ($dateFrom !== '' || $dateTo !== '') {
      $singleDate = '';
    }

    return [
      'fEstado' => $clean($input[$prefix . 'estado'] ?? ''),
      'fFinanciacion' => $clean($input[$prefix . 'cotizacion'] ?? '') === 'has' ? $clean($input[$prefix . 'financiacion'] ?? '') : '',
      'fEstadoAdmin' => $clean($input[$prefix . 'estado_admin'] ?? ''),
      // El filtro "Origen de solicitud" se retiró de los tabs: un enlace viejo no debe filtrar a escondidas.
      'fOrigen' => '',
      'fBusqueda' => $clean($input[$prefix . 'busqueda'] ?? ''),
      'fInmueble' => $clean($input[$prefix . 'inmueble'] ?? ''),
      'fContrato' => $clean($input[$prefix . 'contrato'] ?? ''),
      'fCaso' => $clean($input[$prefix . 'caso'] ?? $input[$prefix . 'ticket'] ?? $input[$prefix . 'id_ticket'] ?? ''),
      'fEmpleado' => $clean($input[$prefix . 'empleado'] ?? $input[$prefix . 'id_empleado'] ?? ''),
      'fAsunto' => $clean($input[$prefix . 'asunto'] ?? ''),
      'fArrendatario' => $clean($input[$prefix . 'arrendatario'] ?? ''),
      'fPropietario' => $clean($input[$prefix . 'propietario'] ?? ''),
      'fBarrio' => $clean($input[$prefix . 'barrio'] ?? ''),
      'fAseguradora' => $clean($input[$prefix . 'aseguradora'] ?? ''),
      'fConsultorEntrega' => $clean($input[$prefix . 'consultor_entrega'] ?? ''),
      'fFecha' => $singleDate,
      'fFechaDesde' => $dateFrom,
      'fFechaHasta' => $dateTo,
      'fCotizacion' => $clean($input[$prefix . 'cotizacion'] ?? ''),
      'fCotizacionEstado' => $clean($input[$prefix . 'cotizacion_estado'] ?? ''),
      'fCotizacionEnviada' => $clean($input[$prefix . 'cotizacion_enviada'] ?? ''),
      'fRevision' => $clean($input[$prefix . 'revision'] ?? ''),
      'fDanos' => $clean($input[$prefix . 'danos'] ?? ''),
      'fMagnitud' => $clean($input[$prefix . 'magnitud'] ?? ''),
      'fMagnitudCaso' => $clean($input[$prefix . 'magnitud_caso'] ?? ''),
      // "¿Quién ejecuta?" solo aplica en Mantenimiento y Preventiva; en otras pestañas no filtra.
      'fEjecutado' => $prefix === 'scmpv_' ? $clean($input[$prefix . 'ejecutado'] ?? '') : '',
      '_scmExecutorKpis' => $prefix === 'scmpv_',
      'fPerturbacion' => $clean($input[$prefix . 'perturbacion'] ?? ''),
      'fEstadoActualizacion' => $clean($input[$prefix . 'estado_actualizacion'] ?? ''),
      'fSinActualizar' => $clean($input[$prefix . 'sin_actualizar'] ?? ''),
      'fTuvoSeguimiento' => $clean($input[$prefix . 'tuvo_seguimiento'] ?? ''),
      'fSort' => $this->normalize_generic_sort($clean($input[$prefix . 'sort'] ?? '')),
      'fTema' => $clean($input[$prefix . 'tema'] ?? ''),
      // Pestaña Servicios públicos: separa las solicitudes normales de los casos críticos de 72 h.
      'fTipoServicioPublico' => in_array($tipoSp = $clean($input[$prefix . 'tipo_servicio_publico'] ?? ''), ['normal', 'critico'], true) ? $tipoSp : '',
      'fPage' => max(1, (int) $clean($input[$prefix . 'page'] ?? '1')),
      'fPerPage' => max(10, min(100, (int) $clean($input[$prefix . 'per_page'] ?? '10'))),
    ];
  }

  public function run_query_generic(array $temas, array $p, array $config = [], bool $includeRows = true): array
  {
    $tabla = $this->db->table('jet_cct_tickets');

    if (!$this->table_exists($tabla)) {
      return ['rows' => [], 'stats' => ['total' => 0, 'abiertos' => 0, 'cerrados' => 0], 'pagination' => ['page' => 1, 'per_page' => 10, 'total' => 0, 'total_pages' => 1]];
    }

    $where = [];
    $args = [];

    if (!empty($temas)) {
      $where[] = $this->generic_topic_where_sql($temas, $args);
    }

    if (!empty($p['fTema'])) {
      $where[] = 'CONVERT(`tema_ayuda` USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci';
      $args[] = $p['fTema'];
    }

    $tipoServicioPublico = (string) ($p['fTipoServicioPublico'] ?? '');
    if ($tipoServicioPublico !== '') {
      $criticalTopics = [\SCM\Modules\Pending\PublicServicesCriticalTicket::TOPIC, 'Servicio público crítico'];
      $where[] = "LOWER(TRIM(COALESCE(`tema_ayuda`, ''))) " . ($tipoServicioPublico === 'critico' ? 'IN' : 'NOT IN') . ' (?, ?)';
      foreach ($criticalTopics as $topic) {
        $args[] = mb_strtolower($topic, 'UTF-8');
      }
    }

    $myCategory = trim((string) ($p['_scmMyCategory'] ?? ''));
    if ($myCategory !== '') {
      $where[] = $this->my_tickets_category_where_sql($tabla, $myCategory, $args);
    }

    $excludedDepartment = trim((string) ($p['_scmExcludeDepartamento'] ?? ''));
    if ($excludedDepartment !== '' && $this->column_exists($tabla, 'departamento')) {
      $where[] = "LOWER(TRIM(COALESCE(`departamento`, ''))) <> ?";
      $args[] = mb_strtolower($excludedDepartment, 'UTF-8');
    }

    $statusBucket = strtolower(trim((string) ($p['_scmStatusBucket'] ?? 'active')));
    if (!in_array($statusBucket, ['active', 'postergados', 'cerrados', 'all'], true)) {
      $statusBucket = 'active';
    }

    if ($statusBucket === 'postergados') {
      $col = $this->detect_first_existing_column($tabla, ['estado_administrativo', 'estado_admin_ticket', 'estado_admin']);
      if ($col !== '') {
        $where[] = "LOWER(TRIM(COALESCE(`{$col}`, ''))) IN (?, ?, ?, ?)";
        $args[] = 'postergado';
        $args[] = 'postergada';
        $args[] = 'postergados';
        $args[] = 'en espera de respuesta';
        $where[] = "LOWER(TRIM(COALESCE(`estado`, ''))) NOT IN (?, ?, ?)";
        $args[] = 'cerrado';
        $args[] = 'resuelto';
        $args[] = 'finalizado';
      } else {
        $where[] = '1 = 0';
      }
    } elseif ($statusBucket === 'cerrados') {
      $closedValues = ['cerrado', 'resuelto', 'finalizado'];
      $closedWhere = ["LOWER(TRIM(COALESCE(`estado`, ''))) IN (?, ?, ?)"];
      foreach ($closedValues as $value) {
        $args[] = $value;
      }
      $adminCol = $this->detect_first_existing_column($tabla, ['estado_admin_ticket', 'estado_administrativo', 'estado_admin']);
      if ($adminCol !== '') {
        $closedWhere[] = "LOWER(TRIM(COALESCE(`{$adminCol}`, ''))) IN (?, ?, ?)";
        foreach ($closedValues as $value) {
          $args[] = $value;
        }
      }
      $where[] = '(' . implode(' OR ', $closedWhere) . ')';
    } elseif ($statusBucket === 'active') {
      $where[] = 'LOWER(TRIM(COALESCE(`estado`, \'\'))) IN (?, ?)';
      $args[] = 'nuevo';
      $args[] = 'en proceso';

      $adminCol = $this->detect_first_existing_column($tabla, ['estado_admin_ticket', 'estado_administrativo', 'estado_admin']);
      if ($adminCol !== '') {
        $where[] = "LOWER(TRIM(COALESCE(`{$adminCol}`, ''))) NOT IN (?, ?, ?, ?, ?, ?, ?, ?)";
        $args[] = 'postergado';
        $args[] = 'postergada';
        $args[] = 'postergados';
        $args[] = 'en espera de respuesta';
        $args[] = 'cerrado';
        $args[] = 'resuelto';
        $args[] = 'finalizado';
        $args[] = 'desistido';
      }

      if (!empty($p['fEstado'])) {
        $estadoFilter = strtolower(trim((string) $p['fEstado']));
        if (in_array($estadoFilter, ['nuevo', 'en proceso'], true)) {
          $where[] = 'LOWER(TRIM(COALESCE(`estado`, \'\'))) = ?';
          $args[] = $estadoFilter;
        }
      }
      if (!empty($p['fEstadoAdmin'])) {
        $col = $this->detect_first_existing_column($tabla, ['estado_admin_ticket', 'estado_administrativo', 'estado_admin']);
        if ($col !== '') {
          $where[] = "CONVERT(`{$col}` USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci";
          $args[] = $p['fEstadoAdmin'];
        }
      }
    } else {
      if (!empty($p['fEstado'])) {
        $where[] = 'CONVERT(`estado` USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci';
        $args[] = $p['fEstado'];
      }
      if (!empty($p['fEstadoAdmin'])) {
        $col = $this->detect_first_existing_column($tabla, ['estado_admin_ticket', 'estado_administrativo', 'estado_admin']);
        if ($col !== '') {
          $where[] = "CONVERT(`{$col}` USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci";
          $args[] = $p['fEstadoAdmin'];
        }
      }
    }

    $origenFilter = strtolower(trim((string) ($p['fOrigen'] ?? '')));
    if (in_array($origenFilter, ['web', 'interno'], true)) {
      $webExpr = $this->generic_web_origin_expression($tabla);
      $where[] = $origenFilter === 'web' ? $webExpr : "NOT ({$webExpr})";
    }

    if (!empty($p['fInmueble'])) {
      $term = '%' . $this->db->escapeLike($p['fInmueble']) . '%';
      $parts = [];
      foreach (['id_inmueble', 'inmueble', 'numero_inmueble'] as $candidate) {
        if ($this->column_exists($tabla, $candidate)) {
          $parts[] = "`{$candidate}` LIKE ?";
          $args[] = $term;
        }
      }
      if (!empty($parts)) {
        $where[] = '(' . implode(' OR ', $parts) . ')';
      }
    }

    if (!empty($p['fCaso'])) {
      $term = '%' . $this->db->escapeLike((string) $p['fCaso']) . '%';
      $parts = ["CAST(`_ID` AS CHAR) LIKE ?"];
      $args[] = $term;
      foreach (['id_ticket', 'ticket_id', 'numero_ticket'] as $candidate) {
        if ($this->column_exists($tabla, $candidate)) {
          $parts[] = "CAST(`{$candidate}` AS CHAR) LIKE ?";
          $args[] = $term;
        }
      }
      $where[] = '(' . implode(' OR ', $parts) . ')';
    }

    if (!empty($p['fContrato'])) {
      $term = '%' . $this->db->escapeLike((string) $p['fContrato']) . '%';
      if ($this->column_exists($tabla, 'contrato')) {
        $where[] = 'CAST(`contrato` AS CHAR) LIKE ?';
        $args[] = $term;
      }
    }
    if (!empty($p['fAsunto'])) {
      $col = $this->detect_first_existing_column($tabla, ['asunto', 'descripcion']);
      if ($col !== '') {
        $where[] = "`{$col}` LIKE ?";
        $args[] = '%' . $this->db->escapeLike($p['fAsunto']) . '%';
      }
    }
    if (!empty($p['fArrendatario'])) {
      $col = $this->detect_first_existing_column($tabla, ['arrendatario', 'nombre_arrendatario', 'nombre']);
      if ($col !== '') {
        $where[] = "`{$col}` LIKE ?";
        $args[] = '%' . $this->db->escapeLike($p['fArrendatario']) . '%';
      }
    }
    if (!empty($p['fPropietario'])) {
      $col = $this->detect_first_existing_column($tabla, ['propietario', 'nombre_propietario']);
      if ($col !== '') {
        $where[] = "`{$col}` LIKE ?";
        $args[] = '%' . $this->db->escapeLike($p['fPropietario']) . '%';
      }
    }
    if (!empty($p['fBarrio']) && $this->column_exists($tabla, 'barrio')) {
      $where[] = '`barrio` LIKE ?';
      $args[] = '%' . $this->db->escapeLike($p['fBarrio']) . '%';
    }
    if (!empty($p['fAseguradora'])) {
      $col = $this->detect_first_existing_column($tabla, ['numero_aseguradora', 'aseguradora']);
      if ($col !== '') {
        $where[] = "`{$col}` LIKE ?";
        $args[] = '%' . $this->db->escapeLike($p['fAseguradora']) . '%';
      }
    }
    if (!empty($p['fConsultorEntrega'])) {
      $col = $this->detect_first_existing_column($tabla, ['consultor_entrega']);
      if ($col !== '') {
        $where[] = "`{$col}` LIKE ?";
        $args[] = '%' . $this->db->escapeLike($p['fConsultorEntrega']) . '%';
      }
    }

    if (!empty($p['fEmpleado'])) {
      $empCols = [];
      foreach (['id_empleado', 'empleado'] as $candidate) {
        if ($this->column_exists($tabla, $candidate)) {
          $empCols[] = $candidate;
        }
      }
      if (!empty($empCols)) {
        $empWhere = [];
        foreach ($empCols as $empCol) {
          $empWhere[] = "TRIM(COALESCE(`{$empCol}`, '')) = ?";
          $args[] = $p['fEmpleado'];
        }
        $where[] = '(' . implode(' OR ', $empWhere) . ')';
      } else {
        $where[] = '1 = 0';
      }
    }

    if (!empty($p['fFecha'])) {
      $tsStart = strtotime((string) $p['fFecha'] . ' 00:00:00');
      $tsEnd = strtotime((string) $p['fFecha'] . ' 23:59:59');
      if ($tsStart !== false && $tsEnd !== false && $tsStart > 0 && $tsEnd > 0) {
        $where[] = 'COALESCE(fecha, 0) BETWEEN ? AND ?';
        $args[] = (int) $tsStart;
        $args[] = (int) $tsEnd;
      }
    } else {
      if (!empty($p['fFechaDesde'])) {
        $ts = strtotime($p['fFechaDesde'] . ' 00:00:00');
        if ($ts !== false && $ts > 0) {
          $where[] = 'COALESCE(fecha, 0) >= ?';
          $args[] = (int) $ts;
        }
      }

      if (!empty($p['fFechaHasta'])) {
        $ts = strtotime($p['fFechaHasta'] . ' 23:59:59');
        if ($ts !== false && $ts > 0) {
          $where[] = 'COALESCE(fecha, 0) <= ?';
          $args[] = (int) $ts;
        }
      }
    }
    if (!empty($p['fCotizacion'])) {
      $cotExistsExpr = $this->generic_cotizacion_exists_expression($tabla);
      if ($p['fCotizacion'] === 'has') {
        $where[] = $cotExistsExpr;
      } elseif ($p['fCotizacion'] === 'none') {
        $where[] = "NOT ({$cotExistsExpr})";
      }
    }
    // Estado y envío se evalúan sobre la cotización vigente del caso, no sobre cualquiera ni sobre el ticket.
    $cotCurrentCond = \SCM\Support\CurrentQuote::filterCondition(
      $this->generic_executor_column_check(),
      $this->generic_cotizacion_exists_expression($tabla),
      $this->db->table('jet_cct_cotizacion_mantenimiento'),
      (string) ($p['fCotizacionEstado'] ?? ''),
      (string) ($p['fCotizacionEnviada'] ?? ''),
      '?',
      $args
    );
    if ($cotCurrentCond !== null) {
      $where[] = $cotCurrentCond;
    }
    $magnitudCasoFilter = (string) (!empty($p['fMagnitudCaso']) ? $p['fMagnitudCaso'] : ($p['fMagnitud'] ?? ''));

    if ($magnitudCasoFilter !== '' && $this->column_exists($tabla, 'magnitud_caso')) {
      $where[] = "LOWER(TRIM(COALESCE(`magnitud_caso`, ''))) = ?";
      $args[] = strtolower(trim($magnitudCasoFilter));
    }
    $ejecutadoFilter = strtolower(trim((string) ($p['fEjecutado'] ?? '')));
    if (\SCM\Support\CaseExecutorSql::isKey($ejecutadoFilter)) {
      $where[] = \SCM\Support\CaseExecutorSql::filterCondition($this->generic_executor_column_check(), $tabla, $this->db->table('jet_cct_cotizacion_mantenimiento'), "`{$tabla}`", $ejecutadoFilter);
    }
    if (!empty($p['fPerturbacion'])) {
      $cotTabla = $this->db->table('jet_cct_cotizacion_mantenimiento');
      if ($this->table_exists($cotTabla)) {
        $cotIdCol = $this->detect_first_existing_column($tabla, ['id_cotizacion_mantenimiento', 'id_cotizacion']);
        if ($this->column_exists($cotTabla, 'perturbacion')) {
          $ticketIdCol = $this->detect_first_existing_column($tabla, ['id_ticket']);
          $perturbacionFilter = strtolower(trim((string) $p['fPerturbacion']));
          $isConFilter = in_array($perturbacionFilter, ['has', 'si', 'sí', 'con'], true);
          $isSinFilter = in_array($perturbacionFilter, ['none', 'no', 'sin'], true);
          $pertExpr = "LOWER(TRIM(COALESCE(cot_filter.perturbacion, '')))";
          $condExpr = '';
          if ($isConFilter) {
            $condExpr = "(TRIM(COALESCE(cot_filter.perturbacion, '')) <> '' AND {$pertExpr} NOT IN ('0', 'no', 'false', 'null'))";
          } elseif ($isSinFilter) {
            $condExpr = "(TRIM(COALESCE(cot_filter.perturbacion, '')) = '' OR {$pertExpr} IN ('0', 'no', 'false', 'null'))";
          }
          if ($condExpr === '') {
            $condExpr = "(TRIM(COALESCE(cot_filter.perturbacion, '')) <> '')";
          }
          $existsByCotId = '';
          if ($cotIdCol !== '') {
            $existsByCotId = "EXISTS (
              SELECT 1
              FROM `{$cotTabla}` cot_filter
              WHERE CAST(NULLIF(TRIM(COALESCE(`{$tabla}`.`{$cotIdCol}`, '')), '') AS UNSIGNED) = cot_filter._ID
                AND {$condExpr}
            )";
          }
          $existsByTicket = '';
          if ($ticketIdCol !== '' && $this->column_exists($cotTabla, 'id_ticket')) {
            $existsByTicket = "EXISTS (
              SELECT 1
              FROM `{$cotTabla}` cot_filter
              WHERE TRIM(COALESCE(cot_filter.id_ticket, '')) <> ''
                AND TRIM(COALESCE(cot_filter.id_ticket, '')) = TRIM(COALESCE(`{$tabla}`.`{$ticketIdCol}`, ''))
                AND {$condExpr}
            )";
          }
          if ($existsByCotId !== '' && $existsByTicket !== '') {
            $where[] = "({$existsByCotId} OR {$existsByTicket})";
          } elseif ($existsByCotId !== '') {
            $where[] = $existsByCotId;
          } elseif ($existsByTicket !== '') {
            $where[] = $existsByTicket;
          }
        }
      }
    }
    $updateFilter = \SCM\Support\CaseUpdateStatus::filterSql((string) ($p['fEstadoActualizacion'] ?? ''), '', '?');
    if ($updateFilter !== null) {
      $where[] = $updateFilter[0];
      array_push($args, ...$updateFilter[1]);
    }
    if (!empty($p['fSinActualizar']) && is_numeric($p['fSinActualizar'])) {
      $days = max(0, (int) $p['fSinActualizar']);
      if ($days > 0) {
        $where[] = '(UNIX_TIMESTAMP() - COALESCE(NULLIF(fecha_actualizacion, 0), fecha, 0)) >= ?';
        $args[] = $days * 86400;
      }
    }
    if (!empty($p['fTuvoSeguimiento'])) {
      $seg = strtolower(trim((string) $p['fTuvoSeguimiento']));
      if (in_array($seg, ['si', 'no'], true) && $this->column_exists($tabla, 'tuvo_seguimiento')) {
        $where[] = "LOWER(TRIM(COALESCE(`tuvo_seguimiento`, ''))) = ?";
        $args[] = $seg;
      }
    }
    if (!empty($p['fRevision'])) {
      $revisionFilter = strtolower(trim((string) $p['fRevision']));
      $revisionCols = [];
      foreach (['id_revision_preventiva', 'id_revision_correctiva', 'id_revision_entrega', 'id_revision_recibo'] as $rc) {
        if ($this->column_exists($tabla, $rc)) {
          $revisionCols[] = $rc;
        }
      }
      if (!empty($revisionCols)) {
        $parts = [];
        foreach ($revisionCols as $rc) {
          $parts[] = "TRIM(COALESCE(`{$rc}`, '')) <> ''";
        }
        $revHasExpr = '(' . implode(' OR ', $parts) . ')';
        if ($revisionFilter === 'has') {
          $where[] = $revHasExpr;
        } elseif ($revisionFilter === 'none') {
          $where[] = 'NOT ' . $revHasExpr;
        }
      }
    }
    if (!empty($p['fDanos'])) {
      $damageFilter = strtolower(trim((string) $p['fDanos']));
      $damageCond = '';
      if (in_array($damageFilter, ['has', 'si', 'sí', 'con'], true)) {
        $damageCond = "LOWER(TRIM(COALESCE(prev_filter.encontro_danos, ''))) IN ('si', 'sí', '1', 'true', 'yes', 'con danos')";
      } elseif (in_array($damageFilter, ['none', 'no', 'sin'], true)) {
        $damageCond = "LOWER(TRIM(COALESCE(prev_filter.encontro_danos, ''))) IN ('no', '0', 'false', 'sin danos')";
      }

      if ($damageCond !== '') {
        $prevTabla = $this->db->table('jet_cct_revision_preventiva');
        if (
          $this->table_exists($prevTabla)
          && $this->column_exists($tabla, 'id_revision_preventiva')
          && $this->column_exists($prevTabla, '_ID')
          && $this->column_exists($prevTabla, 'encontro_danos')
        ) {
          $where[] = "EXISTS (
            SELECT 1
            FROM `{$prevTabla}` prev_filter
            WHERE FIND_IN_SET(CAST(prev_filter._ID AS CHAR), REPLACE(COALESCE(`{$tabla}`.`id_revision_preventiva`, ''), ' ', '')) > 0
              AND {$damageCond}
          )";
        } elseif ($this->column_exists($tabla, 'se_encontraron_danos')) {
          if (in_array($damageFilter, ['has', 'si', 'sí', 'con'], true)) {
            $where[] = "LOWER(TRIM(COALESCE(`se_encontraron_danos`, ''))) IN ('si', 'sí', '1', 'true', 'yes', 'con danos')";
          } elseif (in_array($damageFilter, ['none', 'no', 'sin'], true)) {
            $where[] = "LOWER(TRIM(COALESCE(`se_encontraron_danos`, ''))) IN ('no', '0', 'false', 'sin danos')";
          }
        } elseif ($this->column_exists($tabla, 'encontro_danos')) {
          if (in_array($damageFilter, ['has', 'si', 'sí', 'con'], true)) {
            $where[] = "LOWER(TRIM(COALESCE(`encontro_danos`, ''))) IN ('si', 'sí', '1', 'true', 'yes', 'con danos')";
          } elseif (in_array($damageFilter, ['none', 'no', 'sin'], true)) {
            $where[] = "LOWER(TRIM(COALESCE(`encontro_danos`, ''))) IN ('no', '0', 'false', 'sin danos')";
          }
        }
      }
    }

    if (!empty($p['fBusqueda'])) {
      $likeVal = '%' . $this->db->escapeLike($p['fBusqueda']) . '%';
      $searchCols = [];
      foreach (['_ID', 'asunto', 'descripcion', 'direccion', 'barrio', 'nombre', 'correo', 'id_ticket'] as $col) {
        if ($this->column_exists($tabla, $col)) {
          $searchCols[] = $col === '_ID' ? "CAST(`_ID` AS CHAR) LIKE ?" : "`{$col}` LIKE ?";
          $args[] = $likeVal;
        }
      }
      if (!empty($searchCols)) {
        $where[] = '(' . implode(' OR ', $searchCols) . ')';
      }
    }

    if (in_array($statusBucket, ['postergados', 'cerrados'], true) && !empty($p['fEstadoAdmin'])) {
      $column = $this->detect_first_existing_column($tabla, ['estado_admin_ticket', 'estado_administrativo', 'estado_admin']);
      if ($column !== '') { $where[] = "LOWER(TRIM(COALESCE(`{$column}`, ''))) = ?"; $args[] = mb_strtolower(trim($p['fEstadoAdmin']), 'UTF-8'); }
    }
    $financing = strtolower(trim((string) ($p['fFinanciacion'] ?? '')));
    if (($p['fCotizacion'] ?? '') === 'has' && in_array($financing, ['si', 'no', 'pending'], true)) {
      $quoteTable = $this->db->table('jet_cct_cotizacion_mantenimiento');
      if ($this->table_exists($quoteTable) && $this->column_exists($quoteTable, 'financiacion')) {
        $where[] = \SCM\Support\QuotationFinancingFilter::condition($this->generic_cotizacion_exists_expression($tabla));
        $args[] = $financing === 'pending' ? '' : $financing;
      } else { $where[] = '0 = 1'; }
    }
    $whereStr = !empty($where) ? implode(' AND ', $where) : '1 = 1';
    $adminOptions = [];
    $adminColumn = $this->detect_first_existing_column($tabla, ['estado_admin_ticket', 'estado_administrativo', 'estado_admin']);
    if ($adminColumn !== '') {
      $adminOptions = $this->db->getCol("SELECT DISTINCT TRIM(`{$adminColumn}`) FROM `{$tabla}` WHERE {$whereStr} AND TRIM(COALESCE(`{$adminColumn}`, '')) <> '' ORDER BY 1", $args);
    }
    $countSql = "SELECT COUNT(*) FROM `{$tabla}` WHERE {$whereStr}";
    $total = (int) $this->db->getVar($countSql, $args);

    $revCols = [];
    foreach (['id_revision_preventiva', 'id_revision_correctiva', 'id_revision_entrega', 'id_revision_recibo'] as $rc) {
      if ($this->column_exists($tabla, $rc)) {
        $revCols[] = $rc;
      }
    }
    $revExpr = '0';
    if (!empty($revCols)) {
      $parts = [];
      foreach ($revCols as $rc) {
        $parts[] = "TRIM(COALESCE(`{$rc}`, '')) <> ''";
      }
      $revExpr = '(' . implode(' OR ', $parts) . ')';
    }
    $cotExpr = $this->generic_cotizacion_exists_expression($tabla);
    $staleExpr = "AVG((UNIX_TIMESTAMP() - COALESCE(NULLIF(`fecha_actualizacion`, 0), `fecha`, UNIX_TIMESTAMP())) / 3600)";
    $firstExpr = "AVG((COALESCE(NULLIF(`fecha_actualizacion`, 0), `fecha`) - COALESCE(`fecha`, 0)) / 3600)";
    $magnitudDanoExpr = $this->column_exists($tabla, 'magnitud_caso')
      ? "LOWER(TRIM(COALESCE(`magnitud_caso`, '')))"
      : "''";
    $prevTabla = $this->db->table('jet_cct_revision_preventiva');
    if (
      $this->table_exists($prevTabla)
      && $this->column_exists($tabla, 'id_revision_preventiva')
      && $this->column_exists($prevTabla, '_ID')
      && $this->column_exists($prevTabla, 'encontro_danos')
    ) {
      $danosValueParts = [];
      if ($this->column_exists($tabla, 'se_encontraron_danos')) {
        $danosValueParts[] = "NULLIF(`se_encontraron_danos`, '')";
      }
      if ($this->column_exists($tabla, 'encontro_danos')) {
        $danosValueParts[] = "NULLIF(`encontro_danos`, '')";
      }
      $danosValueParts[] = "(
          SELECT COALESCE(prev_stats.encontro_danos, '')
          FROM `{$prevTabla}` prev_stats
          WHERE FIND_IN_SET(CAST(prev_stats._ID AS CHAR), REPLACE(COALESCE(`{$tabla}`.`id_revision_preventiva`, ''), ' ', '')) > 0
          ORDER BY prev_stats._ID DESC
          LIMIT 1
        )";
      $danosValueParts[] = "''";
      $danosExpr = "LOWER(TRIM(COALESCE(
        " . implode(",\n        ", $danosValueParts) . "
      )))";
    } else {
      $danosExpr = $this->column_exists($tabla, 'se_encontraron_danos')
        ? "LOWER(TRIM(COALESCE(`se_encontraron_danos`, '')))"
        : ($this->column_exists($tabla, 'encontro_danos') ? "LOWER(TRIM(COALESCE(`encontro_danos`, '')))" : "''");
    }
    $revEntregaExpr = $this->column_exists($tabla, 'id_revision_entrega') ? "TRIM(COALESCE(`id_revision_entrega`, '')) <> ''" : '0';
    $invEntregaExpr = $this->column_exists($tabla, 'id_inventario_entrega') ? "TRIM(COALESCE(`id_inventario_entrega`, '')) <> ''" : '0';
    $revReciboExpr = $this->column_exists($tabla, 'id_revision_recibo') ? "TRIM(COALESCE(`id_revision_recibo`, '')) <> ''" : '0';
    $calActTable = 'calendario_actividades';
    $conCitaExpr = $this->table_exists($calActTable)
      ? "EXISTS (SELECT 1 FROM `{$calActTable}` WHERE `id_ticket` = `{$tabla}`.`_ID`)"
      : '0';
    $aggSql = "SELECT
        SUM(CASE WHEN {$cotExpr} THEN 1 ELSE 0 END) AS con_cotizacion,
        SUM(CASE WHEN {$revExpr} THEN 1 ELSE 0 END) AS con_revision,
        SUM(CASE WHEN {$revEntregaExpr} THEN 1 ELSE 0 END) AS con_revision_entrega,
        SUM(CASE WHEN {$invEntregaExpr} THEN 1 ELSE 0 END) AS con_inventario,
        SUM(CASE WHEN {$revReciboExpr} THEN 1 ELSE 0 END) AS con_revision_recibo,
        SUM(CASE WHEN {$conCitaExpr} THEN 1 ELSE 0 END) AS con_cita,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(`estado`, ''))) = 'nuevo' THEN 1 ELSE 0 END) AS estado_nuevo,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(`estado`, ''))) = 'en proceso' THEN 1 ELSE 0 END) AS estado_en_proceso,
        SUM(CASE WHEN {$magnitudDanoExpr} = 'critico' THEN 1 ELSE 0 END) AS magnitud_critico,
        SUM(CASE WHEN {$magnitudDanoExpr} = 'alto' THEN 1 ELSE 0 END) AS magnitud_alto,
        SUM(CASE WHEN {$magnitudDanoExpr} = 'medio' THEN 1 ELSE 0 END) AS magnitud_medio,
        SUM(CASE WHEN {$magnitudDanoExpr} = 'bajo' THEN 1 ELSE 0 END) AS magnitud_bajo,
        SUM(CASE WHEN {$danosExpr} IN ('si', 'sí', '1', 'true', 'yes') THEN 1 ELSE 0 END) AS danos_si,
        SUM(CASE WHEN {$danosExpr} IN ('no', '0', 'false') THEN 1 ELSE 0 END) AS danos_no,
        {$staleExpr} AS avg_stale_h,
        {$firstExpr} AS avg_first_h
      FROM `{$tabla}` WHERE {$whereStr}";
    $agg = $this->db->getRow($aggSql, $args);
    $executorCounts = empty($p['_scmExecutorKpis']) ? [] : \SCM\Support\CaseExecutorSql::counts($this->db, $this->generic_executor_column_check(), $tabla, $this->db->table('jet_cct_cotizacion_mantenimiento'), "`{$tabla}`", "`{$tabla}`", $whereStr, $args);

    $perPage = max(10, min(100, (int) ($p['fPerPage'] ?? 10)));
    $page = max(1, (int) ($p['fPage'] ?? 1));
    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
      $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $rows = [];
    if ($includeRows) {
      $orderBy = $this->generic_order_by_sql($tabla, (string) ($p['fSort'] ?? 'created_desc'));
      $sql = "SELECT * FROM `{$tabla}` WHERE {$whereStr} ORDER BY {$orderBy} LIMIT ? OFFSET ?";
      $queryArgs = array_merge($args, [$perPage, $offset]);

      $rows = $this->db->getResults($sql, $queryArgs);
      $rows = $this->enrich_ticket_rows_with_related_data($rows);
      $rows = $this->attach_historial_rows($rows);
      $rows = $this->enrich_generic_case_details($rows);
    }

    $conCot = (int) ($agg['con_cotizacion'] ?? 0);
    $conRev = (int) ($agg['con_revision'] ?? 0);
    $conRevEntrega = (int) ($agg['con_revision_entrega'] ?? 0);
    $conInventario = (int) ($agg['con_inventario'] ?? 0);
    $conRevRecibo = (int) ($agg['con_revision_recibo'] ?? 0);
    $conCita = (int) ($agg['con_cita'] ?? 0);
    $estadoNuevo = (int) ($agg['estado_nuevo'] ?? 0);
    $estadoEnProceso = (int) ($agg['estado_en_proceso'] ?? 0);
    $avgStale = isset($agg['avg_stale_h']) ? (float) $agg['avg_stale_h'] : 0.0;
    $avgFirst = isset($agg['avg_first_h']) ? (float) $agg['avg_first_h'] : 0.0;
    $abiertos = $statusBucket === 'cerrados' ? 0 : $total;
    $cerrados = $statusBucket === 'cerrados' ? $total : 0;

    return [
      'rows' => $rows,
      'admin_status_options' => $adminOptions,
      'stats' => $executorCounts + [
        'total' => $total,
        'abiertos' => $abiertos,
        'cerrados' => $cerrados,
        'con_cotizacion' => $conCot,
        'sin_cotizacion' => max(0, $total - $conCot),
        'con_revision' => $conRev,
        'sin_revision' => max(0, $total - $conRev),
        'con_revision_entrega' => $conRevEntrega,
        'sin_revision_entrega' => max(0, $total - $conRevEntrega),
        'con_inventario' => $conInventario,
        'sin_inventario' => max(0, $total - $conInventario),
        'con_revision_recibo' => $conRevRecibo,
        'sin_revision_recibo' => max(0, $total - $conRevRecibo),
        'con_cita' => $conCita,
        'sin_cita' => max(0, $total - $conCita),
        'estado_nuevo' => $estadoNuevo,
        'estado_en_proceso' => $estadoEnProceso,
        'avg_first_h' => $avgFirst,
        'avg_stale_h' => $avgStale,
        'magnitud_critico' => (int) ($agg['magnitud_critico'] ?? 0),
        'magnitud_alto' => (int) ($agg['magnitud_alto'] ?? 0),
        'magnitud_medio' => (int) ($agg['magnitud_medio'] ?? 0),
        'magnitud_bajo' => (int) ($agg['magnitud_bajo'] ?? 0),
        'danos_si' => (int) ($agg['danos_si'] ?? 0),
        'danos_no' => (int) ($agg['danos_no'] ?? 0),
      ],
      'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages],
    ];
  }

  private function generic_executor_column_check(): \Closure
  {
    return fn(string $table, string $column): bool => $this->table_exists($table) && $this->column_exists($table, $column);
  }

  private function normalize_generic_sort(string $sort): string
  {
    $sort = strtolower(trim($sort));
    return in_array($sort, ['created_desc', 'created_asc', 'stale_desc', 'stale_asc', 'magnitude_desc', 'magnitude_asc'], true)
      ? $sort
      : 'created_desc';
  }

  private function generic_order_by_sql(string $tabla, string $sort): string
  {
    $sort = $this->normalize_generic_sort($sort);
    $createdExpr = $this->column_exists($tabla, 'fecha')
      ? 'COALESCE(NULLIF(`fecha`, 0), 0)'
      : '0';
    $updatedExpr = $this->column_exists($tabla, 'fecha_actualizacion')
      ? "COALESCE(NULLIF(`fecha_actualizacion`, 0), {$createdExpr})"
      : $createdExpr;
    $magnitudeExpr = $this->column_exists($tabla, 'magnitud_caso')
      ? "CASE LOWER(TRIM(COALESCE(`magnitud_caso`, ''))) WHEN 'critico' THEN 4 WHEN 'crítico' THEN 4 WHEN 'alto' THEN 3 WHEN 'medio' THEN 2 WHEN 'bajo' THEN 1 ELSE 0 END"
      : '0';
    $fallback = $this->column_exists($tabla, '_ID') ? '`_ID` DESC' : $createdExpr . ' DESC';

    return match ($sort) {
      'created_asc' => "{$createdExpr} ASC, {$fallback}",
      'stale_desc' => "{$updatedExpr} ASC, {$createdExpr} DESC, {$fallback}",
      'stale_asc' => "{$updatedExpr} DESC, {$createdExpr} DESC, {$fallback}",
      'magnitude_desc' => "{$magnitudeExpr} DESC, {$updatedExpr} ASC, {$createdExpr} DESC, {$fallback}",
      'magnitude_asc' => "{$magnitudeExpr} ASC, {$updatedExpr} ASC, {$createdExpr} DESC, {$fallback}",
      default => "{$createdExpr} DESC, {$fallback}",
    };
  }

  private function generic_web_origin_expression(string $tabla): string
  {
    if (!$this->column_exists($tabla, 'creador_por')) {
      return '0 = 1';
    }
    $creadorExpr = "LOWER(TRIM(COALESCE(`creador_por`, '')))";
    return "({$creadorExpr} <> '' AND {$creadorExpr} <> 'funcionario')";
  }

  /**
   * Pestañas de "Mis casos": 'mantenimiento' usa el mismo universo que la pestaña Mantenimiento
   * (departamento o temas de reparación), las demás los temas configurados de su pestaña y
   * 'otros' lo que no cae en ninguna, para que ningún caso asignado quede sin mostrarse.
   * @param array<int,mixed> $args
   */
  private function my_tickets_category_where_sql(string $tabla, string $category, array &$args): string
  {
    $maintenanceSql = function (array &$args) use ($tabla): string {
      $topics = \SCM\Repositories\TicketsRepository::MAINTENANCE_TOPICS;
      $parts = [];
      if ($this->column_exists($tabla, 'departamento')) {
        $parts[] = "LOWER(TRIM(COALESCE(`departamento`, ''))) = ?";
        $args[] = 'mantenimiento';
      }
      $parts[] = "LOWER(TRIM(COALESCE(`tema_ayuda`, ''))) IN (" . implode(',', array_fill(0, count($topics), '?')) . ')';
      foreach ($topics as $topic) {
        $args[] = $topic;
      }
      $parts[] = "LOWER(COALESCE(`tema_ayuda`, '')) LIKE ?";
      $args[] = '%reparacion%';
      $parts[] = "LOWER(COALESCE(`tema_ayuda`, '')) LIKE ?";
      $args[] = '%mantenimiento%';
      // Igual que la pestaña Mantenimiento: servicios públicos tiene su propia pestaña.
      $publicServicesTopics = \SCM\App\SuCasaControlServiciosInmobiliarios::publicServicesTicketTopicsLower();
      $exclude = '';
      if ($publicServicesTopics !== []) {
        $exclude = " AND LOWER(TRIM(COALESCE(`tema_ayuda`, ''))) NOT IN (" . implode(',', array_fill(0, count($publicServicesTopics), '?')) . ')';
        foreach ($publicServicesTopics as $topic) {
          $args[] = $topic;
        }
      }
      return '((' . implode(' OR ', $parts) . ')' . $exclude . ')';
    };
    $defs = \SCM\App\SuCasaControlServiciosInmobiliarios::configuredGenericTicketTabDefinitions();

    if ($category === 'todos') {
      return '1 = 1';
    }
    if ($category === 'mantenimiento') {
      return $maintenanceSql($args);
    }
    // "Todos" del panel: los casos de cualquier pestaña más los que no caen en ninguna, sin sumar
    // los propios de Servicio al cliente (se atienden en otro panel).
    if ($category === 'todos_panel') {
      if (!$this->column_exists($tabla, 'departamento')) {
        return '1 = 1';
      }
      $parts = ["LOWER(TRIM(COALESCE(`departamento`, ''))) <> ?"];
      $args[] = 'servicio al cliente';
      $parts[] = $maintenanceSql($args);
      foreach ($defs as $def) {
        $parts[] = $this->generic_topic_where_sql((array) ($def['temas'] ?? []), $args);
      }
      return '(' . implode(' OR ', $parts) . ')';
    }
    if (isset($defs[$category])) {
      return $this->generic_topic_where_sql((array) ($defs[$category]['temas'] ?? []), $args);
    }
    if ($category === 'otros') {
      $known = [$maintenanceSql($args)];
      foreach ($defs as $def) {
        $known[] = $this->generic_topic_where_sql((array) ($def['temas'] ?? []), $args);
      }
      return 'NOT (' . implode(' OR ', $known) . ')';
    }
    return '1 = 0';
  }

  /**
   * Cuántos casos del funcionario hay en cada pestaña de "Mis casos", contando solo los que
   * aparecen en Abiertos, Postergados o Cerrados (los desistidos abiertos no salen en ninguna).
   * @param array<int,string> $categories
   * @return array<string,int>
   */
  public function my_tickets_category_counts(array $categories, string $employeeId, string $excludedDepartment = ''): array
  {
    $counts = array_fill_keys($categories, 0);
    $tabla = $this->db->table('jet_cct_tickets');
    if ($categories === [] || $employeeId === '' || !$this->table_exists($tabla)) {
      return $counts;
    }

    $selects = [];
    $args = [];
    foreach (array_values($categories) as $i => $category) {
      $selects[] = 'SUM(CASE WHEN ' . $this->my_tickets_category_where_sql($tabla, (string) $category, $args) . " THEN 1 ELSE 0 END) AS c{$i}";
    }

    $where = [];
    $empWhere = [];
    foreach (['id_empleado', 'empleado'] as $candidate) {
      if ($this->column_exists($tabla, $candidate)) {
        $empWhere[] = "TRIM(COALESCE(`{$candidate}`, '')) = ?";
        $args[] = $employeeId;
      }
    }
    if ($empWhere === []) {
      return $counts;
    }
    $where[] = '(' . implode(' OR ', $empWhere) . ')';

    if ($excludedDepartment !== '' && $this->column_exists($tabla, 'departamento')) {
      $where[] = "LOWER(TRIM(COALESCE(`departamento`, ''))) <> ?";
      $args[] = mb_strtolower($excludedDepartment, 'UTF-8');
    }

    // Unión de los tres estados de run_query_generic: cerrados, postergados y abiertos no desistidos.
    $estadoExpr = "LOWER(TRIM(COALESCE(`estado`, '')))";
    $visible = ["{$estadoExpr} IN ('cerrado', 'resuelto', 'finalizado')"];
    $adminCol = $this->detect_first_existing_column($tabla, ['estado_admin_ticket', 'estado_administrativo', 'estado_admin']);
    $postCol = $this->detect_first_existing_column($tabla, ['estado_administrativo', 'estado_admin_ticket', 'estado_admin']);
    if ($adminCol !== '') {
      $adminExpr = "LOWER(TRIM(COALESCE(`{$adminCol}`, '')))";
      $visible[] = "{$adminExpr} IN ('cerrado', 'resuelto', 'finalizado')";
      $visible[] = "({$estadoExpr} IN ('nuevo', 'en proceso') AND {$adminExpr} <> 'desistido')";
    } else {
      $visible[] = "{$estadoExpr} IN ('nuevo', 'en proceso')";
    }
    if ($postCol !== '') {
      $visible[] = "LOWER(TRIM(COALESCE(`{$postCol}`, ''))) IN ('postergado', 'postergada', 'postergados', 'en espera de respuesta')";
    }
    $where[] = '(' . implode(' OR ', $visible) . ')';

    $row = $this->db->getRow('SELECT ' . implode(', ', $selects) . " FROM `{$tabla}` WHERE " . implode(' AND ', $where), $args);
    foreach (array_values($categories) as $i => $category) {
      $counts[$category] = (int) ($row["c{$i}"] ?? 0);
    }
    return $counts;
  }

  /**
   * @param array<int,string> $temas
   * @param array<int,mixed> $args
   */
  private function generic_topic_where_sql(array $temas, array &$args): string
  {
    $variants = $this->generic_topic_variants($temas);
    if (empty($variants)) {
      return '1 = 0';
    }

    $temaPhs = implode(',', array_fill(0, count($variants), '?'));
    foreach ($variants as $tema) {
      $args[] = $tema;
    }

    return "LOWER(TRIM(CONVERT(`tema_ayuda` USING utf8mb4) COLLATE utf8mb4_unicode_ci)) IN ({$temaPhs})";
  }

  /**
   * @param array<int,string> $temas
   * @return array<int,string>
   */
  private function generic_topic_variants(array $temas): array
  {
    $aliases = [
      'entrega de inmuebles' => ['Entrega de inmueble', 'Entregas de inmuebles'],
      'entrega de inmueble' => ['Entrega de inmuebles', 'Entregas de inmuebles'],
      'revision preventiva' => ['Revision preventivas', 'Revisiones preventiva', 'Revisiones preventivas'],
      'revisiones preventiva' => ['Revision preventiva', 'Revision preventivas', 'Revisiones preventivas'],
      'recibo de inmuebles' => ['Recibo de inmueble', 'Recibos de inmuebles'],
      'recibo de inmueble' => ['Recibo de inmuebles', 'Recibos de inmuebles'],
      'contable y tributaria' => ['Contable y tributario', 'Contabilidad tributaria'],
      'certificaciones tributarias' => ['Certificacion tributaria', 'Certificado tributario', 'Certificados tributarios'],
      'procesos juridicos' => ['Proceso juridico'],
      'solicitud contractual' => ['Solicitudes contractuales'],
      'solicitud de servicios publicos' => ['Solicitudes de servicios publicos'],
      'no prorroga de contrato' => ['No prorroga contrato', 'No prorrogacion de contrato'],
      'terminacion de contrato' => ['Terminacion contrato'],
      'retencion de contrato' => ['Retencion contrato'],
    ];

    $out = [];
    foreach ($temas as $tema) {
      $value = trim((string) $tema);
      if ($value === '') {
        continue;
      }
      $out[mb_strtolower($value, 'UTF-8')] = true;
      $key = $this->generic_topic_key($value);
      foreach (($aliases[$key] ?? []) as $alias) {
        $out[mb_strtolower($alias, 'UTF-8')] = true;
      }
    }

    return array_keys($out);
  }

  private function generic_topic_key(string $value): string
  {
    $value = mb_strtolower(trim($value), 'UTF-8');
    $value = strtr($value, [
      'á' => 'a',
      'é' => 'e',
      'í' => 'i',
      'ó' => 'o',
      'ú' => 'u',
      'ü' => 'u',
      'ñ' => 'n',
    ]);
    $value = preg_replace('/\s+/u', ' ', $value) ?: $value;
    return trim($value);
  }

  private function generic_cotizacion_exists_expression(string $tabla): string
  {
    $cotTabla = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (!$this->table_exists($cotTabla)) {
      return '0 = 1';
    }

    $joinParts = [];
    $cotCol = $this->detect_first_existing_column($tabla, ['id_cotizacion_mantenimiento', 'id_cotizacion']);
    if ($cotCol !== '' && $this->column_exists($cotTabla, '_ID')) {
      $joinParts[] = "FIND_IN_SET(CAST(cot_exists.`_ID` AS CHAR), REPLACE(COALESCE(`{$tabla}`.`{$cotCol}`, ''), ' ', '')) > 0";
    }
    if ($this->column_exists($cotTabla, 'id_ticket')) {
      $joinParts[] = "(TRIM(COALESCE(cot_exists.`id_ticket`, '')) <> '' AND TRIM(COALESCE(cot_exists.`id_ticket`, '')) = CAST(`{$tabla}`.`_ID` AS CHAR))";
      if ($this->column_exists($tabla, 'id_ticket')) {
        $joinParts[] = "(TRIM(COALESCE(`{$tabla}`.`id_ticket`, '')) <> '' AND TRIM(COALESCE(cot_exists.`id_ticket`, '')) <> '' AND TRIM(COALESCE(cot_exists.`id_ticket`, '')) = TRIM(COALESCE(`{$tabla}`.`id_ticket`, '')))";
      }
    }

    if (empty($joinParts)) {
      return '0 = 1';
    }

    return "EXISTS (SELECT 1 FROM `{$cotTabla}` cot_exists WHERE " . implode(' OR ', $joinParts) . ')';
  }

  /**
   * @param array<int,array<string,mixed>> $rows
   * @return array<int,array<string,mixed>>
   */
}
