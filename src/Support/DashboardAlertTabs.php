<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * "También mostrar en": pestañas en las que un popup de alerta sale al entrar, por cargo y por alerta.
 * Se guardan con las claves de Permisos › Pestañas; el runtime compara con la opción del menú (`tab`).
 */
final class DashboardAlertTabs
{
  public const SETTING = 'dashboard_alert_tabs';

  /** Pestañas cuyo permiso se llama distinto a su opción del menú (includes/header.php). */
  private const MENU_TAB_BY_PERMISSION = [
    'mi_calendario' => 'mine',
    'calendario_equipo' => 'team',
    'vencimientos' => 'due',
    'historial_inmueble' => 'property_history',
    'contratos_por_terminar' => 'contracts_ending',
    'solicitudes_terminacion' => 'contract_termination',
    'solicitudes_no_prorroga' => 'contract_non_renewal',
    'funcionario_contratos' => 'contract_owners',
    'metricas_casos' => 'dashboard',
    'metricas_ocupaciones' => 'ocupaciones',
    'metricas_desocupaciones' => 'desocupaciones',
    'metricas_ocupaciones_vs' => 'ocupaciones_vs_desocupaciones',
  ];

  /** Pestañas donde se atiende cada alerta: ahí también sale mientras no se configure otra cosa. */
  private const DEFAULT_TABS = [
    'casos_atrasados' => ['mis_tickets', 'abiertos'],
    'tema_preventivas' => ['preventivas_pendientes'],
    'tema_servicios_publicos' => ['servicios_publicos_pendientes'],
    'tema_mantenimiento' => ['cotizaciones_mantenimiento', 'ordenes_mantenimiento'],
    'tema_contractual' => ['solicitudes_terminacion', 'solicitudes_no_prorroga', 'contratos_arrendamiento'],
    'tema_juridicos' => ['casos_juridicos'],
    'credito_solicitudes' => ['credito_propietario'],
    'credito_contabilidad' => ['credito_propietario'],
    'contratos_por_desocupar' => ['contratos_por_terminar', 'cartera_desocupaciones'],
    'copropiedad_por_salir' => ['cartera_desocupaciones'],
    'cartas_aumento_sin_enviar' => ['cartas_aumento'],
    'firmas_pendientes' => PendingAlerts::SIGNATURE_TABS,
    'contratos_por_actualizar' => ['contratos_por_terminar'],
    'hojas_cierre_pendientes' => ['hojas_cierre'],
    'pagares_sin_firmar' => ['credito_propietario'],
  ];

  /**
   * @param list<string> $alerts alertas activas del cargo
   * @param list<string> $tabs pestañas del cargo
   * @return array<string,list<string>> alerta => pestañas
   */
  public static function defaults(array $alerts, array $tabs): array
  {
    $byAlert = [];
    foreach ($alerts as $alert) {
      $own = array_values(array_intersect(self::DEFAULT_TABS[$alert] ?? [], $tabs));
      if ($own !== []) $byAlert[$alert] = $own;
    }
    return $byAlert;
  }

  /**
   * En la pestaña donde se atienden unos tipos, el popup trae solo esos; en otra pestaña elegida a mano, todo el tema.
   * @param list<string> $types tipos del tema
   * @param array<string,list<string>> $typesByTab permiso de pestaña => tipos
   * @return list<string>
   */
  public static function typesForMenuTab(string $menuTab, array $types, array $typesByTab): array
  {
    foreach ($typesByTab as $permission => $tabTypes) {
      if ((self::MENU_TAB_BY_PERMISSION[$permission] ?? $permission) !== $menuTab) continue;
      $own = array_values(array_intersect($types, $tabTypes));
      return $own !== [] ? $own : $types;
    }
    return $types;
  }

  /**
   * @param mixed $raw
   * @param list<string> $cargos
   * @param list<string> $alerts
   * @param list<string> $tabs
   * @return array<string,array<string,list<string>>> cargo => alerta => pestañas
   */
  public static function sanitize($raw, array $cargos, array $alerts, array $tabs): array
  {
    $clean = [];
    foreach (is_array($raw) ? $raw : [] as $cargo => $byAlert) {
      $cargo = trim((string) $cargo);
      if (!in_array($cargo, $cargos, true) || !is_array($byAlert)) continue;
      foreach ($byAlert as $alert => $selected) {
        $alert = (string) $alert;
        if (!in_array($alert, $alerts, true) || !is_array($selected)) continue;
        $valid = array_values(array_unique(array_intersect(array_map('strval', $selected), $tabs)));
        if ($valid !== []) $clean[$cargo][$alert] = $valid;
      }
    }
    ksort($clean);
    return $clean;
  }

  /**
   * @param array<string,list<string>> $byAlert alerta => pestañas del cargo
   * @param list<string> $activeAlerts solo salen las que el cargo tiene activas
   * @return array<string,list<string>> opción del menú => alertas que salen al entrar
   */
  public static function byMenuTab(array $byAlert, array $activeAlerts): array
  {
    $map = [];
    foreach ($byAlert as $alert => $tabs) {
      if (!in_array((string) $alert, $activeAlerts, true)) continue;
      foreach ($tabs as $tab) {
        $map[self::MENU_TAB_BY_PERMISSION[$tab] ?? $tab][] = (string) $alert;
      }
    }
    return $map;
  }

  /** @param list<string> $labels nombres de las pestañas elegidas */
  public static function summary(array $labels): string
  {
    if ($labels === []) return 'También en: ninguna pestaña';
    return 'También en: ' . (count($labels) === 1 ? $labels[0] : count($labels) . ' pestañas');
  }
}
