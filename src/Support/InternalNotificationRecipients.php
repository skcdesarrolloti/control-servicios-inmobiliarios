<?php

declare(strict_types=1);

namespace SCM\Support;

use SCM\Core\App;
use SCM\Core\Database;
use SCM\Core\Settings;

final class InternalNotificationRecipients
{
  public const SETTINGS_KEY = 'internal_admin_notifications';

  /** Eventos que aceptan a cualquier funcionario activo; los demás, solo a los cargos marcados como Funcionario operativo. */
  public const ALL_ACTIVE_ACTIONS = ['servicios_publicos_critico', 'servicios_publicos_pago_reportado', 'servicios_publicos_critico_calendario', 'contrato_recibo_automatico', 'contrato_recibo_manual', 'contrato_no_salida', 'nuevo_caso_panel', 'hoja_cierre_creada', 'hoja_cierre_por_responder', 'hoja_cierre_respondida', 'negocio_desistido', 'aviso_desocupacion', 'informe_desocupaciones'];

  /**
   * Eventos que salieron de dividir uno anterior: mientras la configuración no se guarde con el evento nuevo, reciben a
   * los funcionarios del anterior (o de la unión de varios), para que nadie deje de recibir lo que ya le llegaba. Al
   * guardar Notificaciones internas el evento nuevo queda escrito (aunque sea vacío) y deja de heredar.
   */
  public const LEGACY_FALLBACKS = [
    'inventario_firmado' => ['entrega_documento_firmado'],
    'acta_entrega_firmada' => ['entrega_documento_firmado'],
    'acta_revision_firmada' => ['recibo_documento_firmado'],
    'acta_recibo_firmada' => ['recibo_documento_firmado'],
    'credito_propietario_documentos' => ['credito_propietario_solicitado', 'credito_propietario_cotizacion', 'credito_propietario_libre_inversion', 'credito_propietario_pagare_firmado'],
    'credito_propietario_contrato_termina' => ['credito_propietario_solicitado', 'credito_propietario_cotizacion', 'credito_propietario_libre_inversion'],
  ];

  /**
   * Configuración con los eventos nuevos que aún no se han guardado llenos desde sus eventos anteriores.
   * @param array<mixed> $settings @return array<mixed>
   */
  public static function withLegacyFallbacks(array $settings): array
  {
    foreach (self::LEGACY_FALLBACKS as $action => $legacyActions) {
      if (array_key_exists($action, $settings)) {
        continue;
      }
      $ids = [];
      foreach ($legacyActions as $legacy) {
        foreach ((array) ($settings[$legacy] ?? []) as $id) {
          $id = (string) ((int) $id);
          if ($id !== '0') $ids[$id] = $id;
        }
      }
      if ($ids !== []) $settings[$action] = array_values($ids);
    }
    return $settings;
  }

  /** @return int[] */
  public static function idsForAction(Database $db, string $action): array
  {
    $actionKey = self::sanitizeActionKey($action);
    if ($actionKey === '') {
      return [];
    }

    $raw = self::settings($db)->get(self::SETTINGS_KEY, []);
    $settings = self::withLegacyFallbacks(is_array($raw) ? $raw : []);
    $ids = [];
    foreach ((array) ($settings[$actionKey] ?? []) as $id) {
      $id = (int) $id;
      if ($id > 0) {
        $ids[$id] = $id;
      }
    }

    return array_values($ids);
  }

  /** @return string[] */
  public static function emailsForAction(Database $db, string $action): array
  {
    $emails = [];
    foreach (self::contactsForAction($db, $action) as $funcionario) {
      $email = trim((string) ($funcionario['email'] ?? ''));
      if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $emails[strtolower($email)] = strtolower($email);
      }
    }

    return array_values($emails);
  }

  /** @return array<int,array<string,string>> */
  public static function contactsForAction(Database $db, string $action): array
  {
    $selectedIds = self::idsForAction($db, $action);
    if ($selectedIds === []) {
      return [];
    }

    $selected = array_fill_keys(array_map('strval', $selectedIds), true);
    $contacts = [];
    foreach (FuncionarioOptions::panelFuncionarios($db, new SchemaInspector($db), 'primary', in_array($action, ['contrato_recibo_automatico', 'contrato_recibo_manual', 'contrato_no_salida', 'nuevo_caso_panel', 'hoja_cierre_creada', 'hoja_cierre_por_responder', 'hoja_cierre_respondida', 'negocio_desistido', 'aviso_desocupacion', 'informe_desocupaciones'], true) ? [] : null, in_array($action, ['nuevo_caso_panel','nota_ticket','trasladar_caso','postergar_ticket','agendar_cita','cita_realizada','comunicacion_no_acceso','acta_preventiva'], true)) as $funcionario) {
      $id = (string) ((int) ($funcionario['id'] ?? 0));
      if ($id === '0' || !isset($selected[$id])) {
        continue;
      }
      $contacts[] = $funcionario;
    }

    return $contacts;
  }

  private static function sanitizeActionKey(string $action): string
  {
    return preg_replace('/[^a-z0-9_]/', '', strtolower(trim($action))) ?: '';
  }

  private static function settings(Database $db): Settings
  {
    try {
      return App::settings();
    } catch (\Throwable $exception) {
      return new Settings($db, true);
    }
  }
}
