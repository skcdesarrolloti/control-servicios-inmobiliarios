<?php

declare(strict_types=1);

namespace SCM\Modules\Metrics;

use DateTimeImmutable;
use DateTimeZone;

/**
 * API de solo lectura de Métricas para otras aplicaciones (public/metrics-api.php). Ver docs/api-metricas.md.
 *
 * - Autenticación: token del .env (METRICS_API_TOKENS, uno o varios separados por coma) en
 *   `Authorization: Bearer <token>` o `X-Api-Key: <token>`. Nunca por la URL, para que no quede en logs.
 * - Cada reporte reutiliza las mismas clases del panel; lo que el panel calcula en el navegador
 *   (casos, cotizaciones, contratos y costo-beneficio) aquí se resume en el servidor con las mismas reglas.
 * - Las fuentes llegan como closures para poder probar la API sin base de datos.
 */
final class MetricsApi
{
  public const REPORTS = [
    'casos' => 'Indicadores de gestión de casos (creados, cerrados, abiertos, por funcionario, tema y departamento).',
    'cotizaciones' => 'Mantenimiento › Cotizaciones creadas, sin enviar y aprobadas con su administración.',
    'revision_preventiva' => 'Mantenimiento › Avance de las revisiones preventivas.',
    'costo_beneficio_mantenimiento' => 'Mantenimiento › Correctivas y preventivas frente a la administración ganada.',
    'servicios_publicos' => 'Servicios públicos › Avance de las revisiones de servicios.',
    'contratos' => 'Contratos › Ocupaciones, desocupaciones, balance e inventario arrendado.',
    'crecimiento' => 'Contratos › Crecimiento por cartas de aumento de canon y administración.',
    'costo_entrega_recibo' => 'Contratos › Pagos de entregas y recibos frente a comisión y derechos.',
    'funcionarios' => 'Funcionarios del panel (id y nombre) para filtrar y consultar presupuestos.',
    'presupuesto' => 'Presupuesto y ejecución de un funcionario (requiere `funcionario`).',
  ];
  private const OLD_DAYS = 30;
  private const MAINTENANCE = ['revision_preventiva' => 'preventiva', 'servicios_publicos' => 'servicios', 'crecimiento' => 'crecimiento'];
  private const COST = ['costo_beneficio_mantenimiento' => 'mantenimiento', 'costo_entrega_recibo' => 'entrega_recibo'];

  private DateTimeZone $timezone;
  private DateTimeImmutable $today;
  /** @var list<string> */
  private array $tokens;

  /**
   * @param list<string>|string $tokens tokens válidos; los de menos de 32 caracteres se ignoran
   * @param array<string,\Closure> $sources casos(), cotizaciones(), contratos(), costo(scope), mantenimiento(report, fromTs, toTs, to),
   *                                        funcionarios(), presupuesto(id, cargo, year, month, cutDate)
   */
  public function __construct(array|string $tokens, private array $sources, ?DateTimeImmutable $today = null)
  {
    $this->timezone = new DateTimeZone('America/Bogota');
    $this->today = ($today ?? new DateTimeImmutable('now', $this->timezone))->setTimezone($this->timezone)->setTime(0, 0);
    $this->tokens = self::validTokens($tokens);
  }

  /** Cuántos tokens válidos hay configurados: la vista de documentación solo muestra este número. */
  public static function activeTokenCount(array|string $tokens): int
  {
    return count(self::validTokens($tokens));
  }

  /** @return list<string> */
  private static function validTokens(array|string $tokens): array
  {
    $list = is_array($tokens) ? $tokens : explode(',', $tokens);
    return array_values(array_filter(array_map('trim', $list), static fn(string $token): bool => strlen($token) >= 32));
  }

  /**
   * @param array<string,mixed> $query parámetros GET
   * @param array<string,string> $headers cabeceras en minúscula (authorization, x-api-key)
   * @return array{status:int,body:array<string,mixed>}
   */
  public function handle(string $method, array $query, array $headers): array
  {
    if ($this->tokens === []) {
      return self::fail(503, 'La API de métricas no está configurada.', 'not_configured');
    }
    if (!$this->authorized($headers)) {
      return self::fail(401, 'Token inválido o ausente.', 'unauthorized');
    }
    if (!in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
      return self::fail(405, 'Método no permitido: la API es de solo lectura (GET).', 'method_not_allowed');
    }
    $report = strtolower(trim((string) ($query['reporte'] ?? '')));
    if ($report === '' || $report === 'indice') {
      return self::ok(['reportes' => self::REPORTS, 'parametros_periodo' => ['mes' => 'YYYY-MM', 'anio' => 'YYYY', 'desde' => 'YYYY-MM-DD o YYYY-MM', 'hasta' => 'YYYY-MM-DD o YYYY-MM']]);
    }
    if (!isset(self::REPORTS[$report])) {
      return self::fail(404, 'Reporte desconocido. Consulta ?reporte=indice.', 'unknown_report');
    }
    if ($report === 'funcionarios') {
      return self::ok(['reporte' => $report, 'funcionarios' => array_values(array_map(static fn(array $e): array => ['id' => (string) $e['id'], 'nombre' => (string) $e['name'], 'id_cargo' => (string) ($e['id_cargo'] ?? '')], ($this->sources['funcionarios'])()))]);
    }
    if ($report === 'presupuesto') {
      return $this->budget($query);
    }
    try {
      $period = $this->period($query);
    } catch (\InvalidArgumentException $exception) {
      return self::fail(400, $exception->getMessage(), 'invalid_period');
    }
    $detail = in_array(strtolower((string) ($query['detalle'] ?? '')), ['1', 'si', 'sí', 'true'], true);
    try {
      $data = match (true) {
        $report === 'casos' => $this->cases($period, $query, $detail),
        $report === 'cotizaciones' => $this->quotes($period, $query, $detail),
        $report === 'contratos' => $this->contracts($period, $query, $detail),
        isset(self::COST[$report]) => $this->costBenefit(self::COST[$report], $period, $detail),
        default => ($this->sources['mantenimiento'])(self::MAINTENANCE[$report], $period['from_ts'], $period['to_ts'], $period['hasta']),
      };
    } catch (\InvalidArgumentException $exception) {
      return self::fail(400, $exception->getMessage(), 'invalid_filter');
    }
    return self::ok(['reporte' => $report, 'periodo' => ['desde' => $period['desde'], 'hasta' => $period['hasta']]] + $data);
  }

  /** @param array<string,string> $headers */
  private function authorized(array $headers): bool
  {
    $given = trim((string) ($headers['x-api-key'] ?? ''));
    if ($given === '' && preg_match('/^Bearer\s+(\S+)$/i', trim((string) ($headers['authorization'] ?? '')), $match) === 1) {
      $given = $match[1];
    }
    if ($given === '') return false;
    $valid = false;
    foreach ($this->tokens as $token) {
      $valid = hash_equals($token, $given) || $valid;
    }
    return $valid;
  }

  /**
   * `mes=YYYY-MM`, `anio=YYYY` o `desde`/`hasta` (YYYY-MM-DD o YYYY-MM). Sin nada: el mes en curso hasta hoy.
   * El periodo nunca termina después de hoy.
   * @return array{desde:string,hasta:string,from_ts:int,to_ts:int}
   */
  public function period(array $query): array
  {
    $month = trim((string) ($query['mes'] ?? ''));
    $year = trim((string) ($query['anio'] ?? ''));
    $fromRaw = trim((string) ($query['desde'] ?? ''));
    $toRaw = trim((string) ($query['hasta'] ?? ''));
    if ($month !== '') {
      $from = $this->parse($month, false, 'mes');
      $to = $from->modify('last day of this month');
    } elseif ($year !== '') {
      if (preg_match('/^\d{4}$/', $year) !== 1 || (int) $year < 2000) throw new \InvalidArgumentException('El parámetro anio debe ser un año de cuatro dígitos desde 2000.');
      $from = $this->today->setDate((int) $year, 1, 1);
      $to = $this->today->setDate((int) $year, 12, 31);
    } elseif ($fromRaw !== '' || $toRaw !== '') {
      $from = $fromRaw !== '' ? $this->parse($fromRaw, false, 'desde') : $this->today->modify('first day of this month');
      $to = $toRaw !== '' ? $this->parse($toRaw, true, 'hasta') : $this->today;
    } else {
      $from = $this->today->modify('first day of this month');
      $to = $this->today;
    }
    if ($to > $this->today) $to = $this->today;
    if ($from > $to) throw new \InvalidArgumentException('El periodo empieza después de que termina (o empieza en el futuro).');
    return ['desde' => $from->format('Y-m-d'), 'hasta' => $to->format('Y-m-d'), 'from_ts' => $from->getTimestamp(), 'to_ts' => $to->getTimestamp() + 86399];
  }

  private function parse(string $value, bool $endOfMonth, string $name): DateTimeImmutable
  {
    if (preg_match('/^\d{4}-\d{2}$/', $value) === 1) {
      $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value . '-01', $this->timezone);
      if ($date && $date->format('Y-m') === $value) return $endOfMonth ? $date->modify('last day of this month') : $date;
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
      $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->timezone);
      if ($date && $date->format('Y-m-d') === $value) return $date;
    }
    throw new \InvalidArgumentException("El parámetro {$name} debe tener el formato YYYY-MM-DD o YYYY-MM.");
  }

  /** @return array<string,mixed> */
  private function cases(array $period, array $query, bool $detail): array
  {
    $snapshot = ($this->sources['casos'])();
    $dict = (array) $snapshot['dictionaries'];
    $names = (array) $snapshot['funcionarios'];
    $filters = ['tema' => trim((string) ($query['tema'] ?? '')), 'departamento' => trim((string) ($query['departamento'] ?? '')), 'funcionario' => trim((string) ($query['funcionario'] ?? ''))];
    $rows = [];
    foreach ((array) $snapshot['rows'] as $values) {
      $row = [
        'estado' => $dict['estado'][$values[0]] ?? '', 'estado_administrativo' => $dict['estado_administrativo'][$values[1]] ?? '',
        'tema' => $dict['tema'][$values[2]] ?? '', 'departamento' => $dict['departamento'][$values[3]] ?? '',
        'funcionario' => (string) $values[4], 'fecha' => $values[5], 'cerrado' => $values[6],
      ];
      foreach ($filters as $key => $value) {
        if ($value !== '' && $row[$key] !== $value) continue 2;
      }
      $row['dias'] = $row['fecha'] ? max(0, (int) $this->today->diff(new DateTimeImmutable($row['fecha'], $this->timezone))->days) : null;
      $rows[] = $row;
    }
    $in = fn(?string $date): bool => $date !== null && $date >= $period['desde'] && $date <= $period['hasta'];
    $created = array_values(array_filter($rows, fn(array $r): bool => $in($r['fecha'])));
    $closed = array_values(array_filter($rows, fn(array $r): bool => $in($r['cerrado'])));
    $open = array_values(array_filter($rows, static fn(array $r): bool => in_array($r['estado'], ['Nuevo', 'En proceso'], true)));
    $old = static fn(array $list): int => count(array_filter($list, static fn(array $r): bool => (int) $r['dias'] > self::OLD_DAYS));

    $createdBy = [];
    $openBy = [];
    foreach ($created as $row) $createdBy[$row['funcionario']][] = $row;
    foreach ($open as $row) $openBy[$row['funcionario']][] = $row;
    $byEmployee = [];
    foreach (array_unique(array_merge(array_keys($createdBy), array_keys($openBy))) as $id) {
      $id = (string) $id;
      $byEmployee[] = [
        'id' => $id,
        'nombre' => (string) ($names[$id]['name'] ?? ('Funcionario ' . $id)),
        'creados' => self::tally($createdBy[$id] ?? []),
        'abiertos_hoy' => count($openBy[$id] ?? []),
        'abiertos_mas_30_dias' => $old($openBy[$id] ?? []),
      ];
    }
    usort($byEmployee, static fn(array $a, array $b): int => [$b['abiertos_hoy'], $b['creados']['total'], $a['nombre']] <=> [$a['abiertos_hoy'], $a['creados']['total'], $b['nombre']]);

    $aging = ['hasta_7_dias' => 0, '8_a_30_dias' => 0, '31_a_90_dias' => 0, 'mas_de_90_dias' => 0];
    foreach ($open as $row) {
      $days = (int) $row['dias'];
      $aging[$days <= 7 ? 'hasta_7_dias' : ($days <= 30 ? '8_a_30_dias' : ($days <= 90 ? '31_a_90_dias' : 'mas_de_90_dias'))]++;
    }
    $monthly = [];
    foreach ($this->months($period) as $month) {
      $monthly[$month] = ['mes' => $month, 'creados' => 0, 'cerrados' => 0];
    }
    foreach ($created as $row) $monthly[substr($row['fecha'], 0, 7)]['creados']++;
    foreach ($closed as $row) $monthly[substr($row['cerrado'], 0, 7)]['cerrados']++;

    $out = [
      'filtros' => array_filter($filters),
      'resumen' => [
        'creados' => count($created),
        'creados_por_estado' => self::tally($created),
        'cerrados_en_periodo' => count($closed),
        'balance' => count($created) - count($closed),
        'abiertos_hoy' => count($open),
        'abiertos_mas_30_dias' => $old($open),
        'postergados_hoy' => count(array_filter($rows, static fn(array $r): bool => $r['estado'] === 'Postergado')),
      ],
      'antiguedad_abiertos' => $aging,
      'mensual' => array_values($monthly),
      'por_funcionario' => $byEmployee,
      'por_tema' => self::groupTally($created, 'tema'),
      'por_departamento' => self::groupTally($created, 'departamento'),
      'nota' => 'Solo cuenta los casos de los funcionarios del panel; cerrados_en_periodo usa la última actualización de los casos cerrados. Los abiertos hoy no dependen del periodo.',
    ];
    if ($detail) {
      $out['detalle'] = array_map(static function (array $r) use ($names): array {
        unset($r['dias']);
        return $r + ['nombre_funcionario' => (string) ($names[$r['funcionario']]['name'] ?? '')];
      }, $created);
    }
    return $out;
  }

  /** @param list<array<string,mixed>> $rows @return array<string,mixed> */
  private static function tally(array $rows): array
  {
    $counts = ['total' => count($rows), 'nuevo' => 0, 'en_proceso' => 0, 'postergado' => 0, 'cerrado' => 0, 'otros' => 0];
    $keys = ['Nuevo' => 'nuevo', 'En proceso' => 'en_proceso', 'Postergado' => 'postergado', 'Cerrado' => 'cerrado'];
    foreach ($rows as $row) $counts[$keys[$row['estado']] ?? 'otros']++;
    return $counts;
  }

  /** @return list<array<string,mixed>> */
  private static function groupTally(array $rows, string $key): array
  {
    $groups = [];
    foreach ($rows as $row) $groups[$row[$key]][] = $row;
    $out = [];
    foreach ($groups as $value => $list) $out[] = ['nombre' => $value === '' ? 'Sin ' . $key : (string) $value] + self::tally($list);
    usort($out, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);
    return $out;
  }

  /** @return array<string,mixed> */
  private function quotes(array $period, array $query, bool $detail): array
  {
    $rows = self::objects(($this->sources['cotizaciones'])());
    $category = trim((string) ($query['categoria'] ?? ''));
    if ($category !== '') $rows = array_values(array_filter($rows, static fn(array $r): bool => (string) $r['categoria'] === $category));
    $in = fn($date): bool => is_string($date) && $date >= $period['desde'] && $date <= $period['hasta'];
    $created = array_values(array_filter($rows, fn(array $r): bool => $in($r['fecha'])));
    $unsent = array_values(array_filter($created, static fn(array $r): bool => empty($r['enviada'])));
    $approved = array_values(array_filter($rows, fn(array $r): bool => $r['estado'] === 'Aprobada' && $in($r['respuesta'])));
    $sum = static fn(array $list): array => ['cantidad' => count($list), 'valor_total' => array_sum(array_map(static fn(array $r): int => (int) $r['total'], $list)), 'administracion' => array_sum(array_map(static fn(array $r): int => (int) $r['admin'], $list))];

    $monthly = [];
    foreach ($this->months($period) as $month) $monthly[$month] = ['mes' => $month, 'creadas' => [], 'sin_enviar' => [], 'aprobadas' => []];
    foreach ($created as $row) $monthly[substr($row['fecha'], 0, 7)]['creadas'][] = $row;
    foreach ($unsent as $row) $monthly[substr($row['fecha'], 0, 7)]['sin_enviar'][] = $row;
    foreach ($approved as $row) $monthly[substr($row['respuesta'], 0, 7)]['aprobadas'][] = $row;
    $byState = [];
    foreach ($created as $row) $byState[(string) $row['estado'] ?: 'Sin estado'][] = $row;
    $byCategory = [];
    foreach ($created as $row) $byCategory[(string) $row['categoria'] ?: 'Sin categoría'][] = $row;

    $out = [
      'filtros' => array_filter(['categoria' => $category]),
      'resumen' => [
        'creadas' => $sum($created),
        'sin_enviar' => $sum($unsent),
        'aprobadas' => ['cantidad' => count($approved), 'valor_total' => $sum($approved)['valor_total'], 'administracion_ganada' => $sum($approved)['administracion']],
      ],
      'creadas_por_estado' => array_map($sum, $byState),
      'creadas_por_categoria' => array_map($sum, $byCategory),
      'mensual' => array_values(array_map(static fn(array $m): array => ['mes' => $m['mes'], 'creadas' => $sum($m['creadas']), 'sin_enviar' => $sum($m['sin_enviar']), 'aprobadas' => $sum($m['aprobadas'])], $monthly)),
      'nota' => 'Creadas y sin enviar por fecha de la cotización; aprobadas por fecha de respuesta. La administración va sin IVA.',
    ];
    if ($detail) {
      $keep = ['id', 'ticket', 'contrato', 'inmueble', 'direccion', 'destinatario', 'categoria', 'tipo', 'estado', 'enviada', 'fecha', 'respuesta', 'total', 'admin'];
      $byId = [];
      foreach (array_merge($created, $approved) as $row) $byId[$row['id']] = array_intersect_key($row, array_flip($keep));
      $out['detalle'] = array_values($byId);
    }
    return $out;
  }

  /** @return array<string,mixed> */
  private function contracts(array $period, array $query, bool $detail): array
  {
    $snapshot = ($this->sources['contratos'])();
    $rows = self::objects($snapshot);
    $text = static fn(string $key): string => trim((string) ($query[$key] ?? ''));
    $filters = ['funcionario' => $text('funcionario'), 'tipo' => $text('tipo'), 'destinacion' => $text('destinacion')];
    // Texto libre como en el panel: contiene, sin mayúsculas ni tildes; el inmueble busca también en la dirección.
    $search = ['arrendatario' => self::fold($text('arrendatario')), 'inmueble' => self::fold($text('inmueble')), 'contrato' => self::fold($text('contrato'))];
    $rows = array_values(array_filter($rows, static function (array $r) use ($filters, $search): bool {
      foreach ($filters as $key => $value) {
        if ($value !== '' && (string) $r[$key] !== $value) return false;
      }
      if ($search['arrendatario'] !== '' && !str_contains(self::fold((string) $r['arrendatario']), $search['arrendatario'])) return false;
      if ($search['inmueble'] !== '' && !str_contains(self::fold((string) $r['inmueble']), $search['inmueble']) && !str_contains(self::fold((string) $r['direccion']), $search['inmueble'])) return false;
      return $search['contrato'] === '' || str_contains(self::fold((string) $r['contrato']), $search['contrato']);
    }));
    // Igual que en el panel: el estado actual solo filtra ocupaciones y la auditoría SIMI mueve ocupaciones y
    // desocupaciones; el inventario arrendado no depende de ninguno de los dos.
    $state = str_replace(' ', '_', self::fold($text('estado')));
    if ($state !== '' && !in_array($state, ['entregado', 'por_recibir', 'recibido'], true)) {
      throw new \InvalidArgumentException('El filtro estado acepta entregado, por_recibir o recibido.');
    }
    $simi = self::fold($text('auditoria_simi'));
    $simiStates = ['correcto' => 'Correcto', 'incorrecto' => 'Incorrecto', 'pendiente' => ''];
    if ($simi !== '' && !isset($simiStates[$simi])) {
      throw new \InvalidArgumentException('El filtro auditoria_simi acepta correcto, incorrecto o pendiente.');
    }
    $simiOk = static fn(array $r): bool => $simi === '' || (string) ($r['estado_simi'] ?? '') === $simiStates[$simi];
    $in = fn($date): bool => is_string($date) && $date >= $period['desde'] && $date <= $period['hasta'];
    $occupied = array_values(array_filter($rows, fn(array $r): bool => $in($r['ingreso']) && ($state === '' || $r['estado'] === $state) && $simiOk($r)));
    $vacated = array_values(array_filter($rows, fn(array $r): bool => $r['estado'] === 'recibido' && $in($r['egreso']) && $simiOk($r)));
    $sum = static fn(array $list): array => ['cantidad' => count($list), 'canon' => $canon = array_sum(array_map(static fn(array $r): int => (int) $r['canon'], $list)), 'canon_promedio' => $list ? (int) round($canon / count($list)) : 0];
    $stock = static fn(string $iso): int => count(array_filter($rows, static fn(array $r): bool => $r['ingreso'] && $r['ingreso'] <= $iso && !($r['estado'] === 'recibido' && (!$r['egreso'] || $r['egreso'] <= $iso))));
    $byDestination = static function (array $list) use ($sum): array {
      $groups = [];
      foreach ($list as $row) $groups[(string) $row['destinacion'] ?: 'Sin destinación'][] = $row;
      return array_map($sum, $groups);
    };

    $monthly = [];
    foreach ($this->months($period) as $month) {
      $end = (new DateTimeImmutable($month . '-01', $this->timezone))->modify('last day of this month')->format('Y-m-d');
      $o = array_filter($occupied, static fn(array $r): bool => str_starts_with($r['ingreso'], $month));
      $d = array_filter($vacated, static fn(array $r): bool => str_starts_with($r['egreso'], $month));
      $monthly[] = ['mes' => $month, 'ocupaciones' => $sum($o), 'desocupaciones' => $sum($d), 'balance' => count($o) - count($d), 'inventario_al_cierre' => $stock(min($end, $period['hasta']))];
    }
    $so = $sum($occupied);
    $sd = $sum($vacated);
    $out = [
      'filtros' => array_filter($filters + ['estado' => $state, 'auditoria_simi' => $simi, 'arrendatario' => $text('arrendatario'), 'inmueble' => $text('inmueble'), 'contrato' => $text('contrato')]),
      'resumen' => [
        'ocupaciones' => $so,
        'desocupaciones' => $sd,
        'balance' => $so['cantidad'] - $sd['cantidad'],
        'indice_reposicion_pct' => $sd['cantidad'] ? (int) round($so['cantidad'] / $sd['cantidad'] * 100) : null,
        'canon_neto' => $so['canon'] - $sd['canon'],
        'inventario_arrendado_al_cierre' => $stock($period['hasta']),
        'por_desocupar_hoy' => count(array_filter($rows, static fn(array $r): bool => $r['estado'] === 'por_recibir')),
      ],
      'ocupaciones_por_destinacion' => $byDestination($occupied),
      'desocupaciones_por_destinacion' => $byDestination($vacated),
      'mensual' => $monthly,
      'nota' => 'Ocupación: fecha de entrega (o inicio del contrato). Desocupación: contrato recibido en su fecha de recibo (o fin del contrato). Inventario: contratos arrendados al cierre.',
    ];
    if ($detail) {
      $names = (array) ($snapshot['funcionarios'] ?? []);
      // Mismas columnas del detalle de Ocupaciones/Desocupaciones del panel.
      $map = static fn(string $kind): \Closure => static fn(array $r): array => [
        'movimiento' => $kind,
        'id' => $r['id'],
        'contrato' => $r['contrato'],
        'estado' => $r['estado'],
        'ingreso' => $r['ingreso'],
        'egreso' => $r['egreso'],
        'fecha_entrega' => $r['entrega'] ?? null,
        'inicio_contrato' => $r['inicio'] ?? null,
        'fecha_recibo' => $r['recibo'] ?? null,
        'fin' => $r['fin'],
        'duracion_meses' => $r['meses'] ?? null,
        'dias_gracia' => $r['dias_gracia'] ?? null,
        'dias_gracia_fuente' => (string) ($r['dias_gracia_fuente'] ?? ''),
        'porcentaje_derechos' => $r['derechos'] ?? null,
        'porcentaje_administracion' => $r['tasa_admin'] ?? null,
        'canon' => (int) $r['canon'],
        'admin' => (int) $r['admin'],
        'total' => (int) $r['canon'] + (int) $r['admin'],
        'tipo' => $r['tipo'],
        'destinacion' => $r['destinacion'],
        'gestion' => $r['gestion'],
        'funcionario' => $r['funcionario'],
        'nombre_funcionario' => (string) ($names[$r['funcionario']] ?? ''),
        'direccion' => $r['direccion'],
        'arrendatario' => $r['arrendatario'],
        'inmueble' => $r['inmueble'],
        'estado_simi' => (string) ($r['estado_simi'] ?? '') ?: 'Sin auditar',
        'observaciones_simi' => (string) ($r['obs_simi'] ?? ''),
      ];
      $out['detalle'] = array_merge(array_map($map('ocupacion'), $occupied), array_map($map('desocupacion'), $vacated));
    }
    return $out;
  }

  /** @return array<string,mixed> */
  private function costBenefit(string $scope, array $period, bool $detail): array
  {
    $data = ($this->sources['costo'])($scope);
    $in = fn($date): bool => is_string($date) && $date >= $period['desde'] && $date <= $period['hasta'];
    $income = [];
    if ($data['income_source'] === 'contratos') {
      foreach ($data['contracts'] as $values) {
        $row = array_combine($data['contract_columns'], $values);
        if (!$in($row['entrega'])) continue;
        $commission = (int) round($row['canon'] * $row['tasa'] / 100);
        $rights = (int) round($row['canon'] * $row['derechos'] / 100);
        $income[] = ['id' => $row['id'], 'contrato' => $row['contrato'], 'inmueble' => $row['inmueble'], 'fecha' => $row['entrega'], 'canon' => (int) $row['canon'], 'comision' => $commission, 'derechos' => $rights, 'ingreso' => $commission + $rights];
      }
    } else {
      foreach ($data['income'] as $values) {
        $row = array_combine($data['income_columns'], $values);
        if ($in($row['fecha'])) $income[] = ['id' => $row['id'], 'ticket' => $row['ticket'], 'contrato' => $row['contrato'], 'inmueble' => $row['inmueble'], 'tipo' => $row['tipo'], 'fecha' => $row['fecha'], 'total' => (int) $row['total'], 'ingreso' => (int) $row['admin']];
      }
    }
    $expense = [];
    foreach ($data['expense'] as $values) {
      $row = array_combine($data['expense_columns'], $values);
      if ($in($row['fecha'])) $expense[] = $row;
    }
    $summary = static function (array $income, array $expense): array {
      $in = array_sum(array_column($income, 'ingreso'));
      $out = array_sum(array_map(static fn(array $r): int => (int) $r['total'], $expense));
      $states = ['pagado' => 0, 'en_cobro' => 0, 'sin_cobrar' => 0];
      foreach ($expense as $row) $states[$row['estado']] = ($states[$row['estado']] ?? 0) + (int) $row['total'];
      return [
        'registros_ingreso' => count($income), 'ingresos' => $in,
        'registros_gasto' => count($expense), 'gastos' => $out,
        'gasto_servicio' => array_sum(array_map(static fn(array $r): int => (int) $r['servicio'], $expense)),
        'gasto_transporte' => array_sum(array_map(static fn(array $r): int => (int) $r['transporte'], $expense)),
        'gastos_por_estado' => $states,
        'beneficio_neto' => $in - $out, 'relacion_ingreso_gasto' => $out > 0 ? round($in / $out, 2) : null,
      ];
    };
    $monthly = [];
    foreach ($this->months($period) as $month) {
      $monthly[] = ['mes' => $month] + $summary(
        array_filter($income, static fn(array $r): bool => str_starts_with($r['fecha'], $month)),
        array_filter($expense, static fn(array $r): bool => str_starts_with($r['fecha'], $month))
      );
    }
    $resumen = $summary($income, $expense);
    if ($data['income_source'] === 'contratos') {
      $resumen += ['comision' => array_sum(array_column($income, 'comision')), 'derechos' => array_sum(array_column($income, 'derechos'))];
    }
    $out = [
      'fuente_ingreso' => $data['income_source'],
      'resumen' => $resumen,
      'mensual' => $monthly,
      'gastos_excluidos' => $data['excluded'],
      'sin_fecha' => $data['undated'],
      'nota' => ($data['income_source'] === 'contratos'
        ? 'Ingreso: un mes de comisión (canon × % de administración) más los derechos de cada contrato, en el mes de su fecha de entrega. '
        : 'Ingreso: administración (sin IVA) de las cotizaciones aprobadas, por fecha de respuesta. ') . $data['expense_note'],
    ];
    if ($detail) {
      $out['detalle'] = ['ingresos' => $income, 'gastos' => $expense];
    }
    return $out;
  }

  /** @param array<string,mixed> $query @return array{status:int,body:array<string,mixed>} */
  private function budget(array $query): array
  {
    $id = trim((string) ($query['funcionario'] ?? ''));
    if ($id === '') {
      return self::fail(400, 'Indica el id del funcionario en `funcionario` (consulta ?reporte=funcionarios).', 'missing_employee');
    }
    $employee = null;
    foreach (($this->sources['funcionarios'])() as $candidate) {
      if ((string) $candidate['id'] === $id) $employee = $candidate;
    }
    if ($employee === null) {
      return self::fail(404, 'El funcionario no está entre los funcionarios del panel.', 'unknown_employee');
    }
    $currentYear = (int) $this->today->format('Y');
    $year = (int) ($query['anio'] ?? $currentYear);
    if ($year < $currentYear - 1 || $year > $currentYear) {
      return self::fail(400, 'Reportes solo entrega el año en curso y el anterior.', 'invalid_period');
    }
    $lastMonth = $year === $currentYear ? (int) $this->today->format('n') : 12;
    $month = max(1, min($lastMonth, (int) ($query['mes'] ?? $lastMonth)));
    $lastDay = $this->today->setDate($year, $month, 1)->modify('last day of this month');
    $cut = ($lastDay > $this->today ? $this->today : $lastDay)->format('Y-m-d');
    $report = ($this->sources['presupuesto'])($id, (string) ($employee['id_cargo'] ?? ''), $year, $month, $cut);
    return self::ok(['reporte' => 'presupuesto', 'funcionario' => ['id' => $id, 'nombre' => (string) $employee['name']], 'anio' => $year, 'mes' => $month, 'fecha_corte' => $cut] + $report);
  }

  /** Minúsculas sin tildes, como `fold()` de admin-contract-movements.js (sin iconv: translitera distinto en cada servidor). */
  private static function fold(string $value): string
  {
    return trim(strtr(mb_strtolower($value, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']));
  }

  /** @return list<string> meses YYYY-MM del periodo */
  private function months(array $period): array
  {
    $out = [];
    $cursor = new DateTimeImmutable(substr($period['desde'], 0, 7) . '-01', $this->timezone);
    $last = substr($period['hasta'], 0, 7);
    while ($cursor->format('Y-m') <= $last && count($out) < 240) {
      $out[] = $cursor->format('Y-m');
      $cursor = $cursor->modify('+1 month');
    }
    return $out;
  }

  /** @param array{columns:list<string>,rows:list<list<mixed>>} $snapshot @return list<array<string,mixed>> */
  private static function objects(array $snapshot): array
  {
    return array_map(static fn(array $values): array => array_combine($snapshot['columns'], $values), (array) $snapshot['rows']);
  }

  /** @return array{status:int,body:array<string,mixed>} */
  private static function ok(array $data): array
  {
    return ['status' => 200, 'body' => ['success' => true, 'generado' => (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('c'), 'data' => $data]];
  }

  /** @return array{status:int,body:array<string,mixed>} */
  private static function fail(int $status, string $message, string $code): array
  {
    return ['status' => $status, 'body' => ['success' => false, 'message' => $message, 'data' => ['error_code' => $code]]];
  }
}
