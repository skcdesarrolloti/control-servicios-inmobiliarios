<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\App;
use SCM\Core\Auth;
use SCM\Support\EmployeeSettingsTransfer;

/** Configuración › Avisos y responsables › Copiar ajustes: copiar o reemplazar los ajustes por persona de un funcionario. */
trait HandlesEmployeeSettingsTransfer
{
  public function ajax_handler_employee_settings_transfer(): void
  {
    $this->verifyCsrf();
    // Los mismos cargos que configuran Notificaciones internas, Guardian y el recibo automático.
    if (!$this->canManageInternalNotificationSettings() || !$this->canManagePublicPqrSettings() || !$this->canManageContractReceiptSettings()) {
      $this->jsonFail('No tienes permiso para copiar ajustes entre funcionarios.');
      return;
    }
    $service = new EmployeeSettingsTransfer($this->db, App::settings(), $this->internalNotificationActionCatalog(), $this->canUseDashboardAction('calendar_categories_configure'));
    $input = wp_unslash($_POST);
    $from = trim((string) ($input['origen'] ?? ''));
    $to = trim((string) ($input['destino'] ?? ''));
    $mode = (string) ($input['modo'] ?? '');
    try {
      switch ((string) ($input['mode'] ?? '')) {
        case 'preview':
          $plan = $service->preview($from, $to, $mode);
          $result = ['items' => $plan['items'], 'advertencias' => $plan['advertencias'], 'origen' => $plan['origen']['nombre'], 'destino' => $plan['destino']['nombre']];
          break;
        case 'apply':
          $keys = json_decode((string) ($input['ajustes'] ?? ''), true);
          $result = $service->apply($from, $to, $mode, is_array($keys) ? $keys : [], ['id' => trim((string) Auth::employeeId()), 'nombre' => trim((string) Auth::user())], time());
          $result += ['people' => $service->people(), 'history' => $service->history()];
          break;
        default:
          $result = ['people' => $service->people(), 'history' => $service->history()];
      }
    } catch (\InvalidArgumentException $error) {
      $this->jsonFail($error->getMessage());
      return;
    } catch (\Throwable $error) {
      error_log('[copiar-ajustes] ' . $error->getMessage());
      $this->jsonFail('No se pudieron copiar los ajustes. No se guardó ningún cambio.');
      return;
    }
    $this->jsonOk($result);
  }
}
