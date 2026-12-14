<?php

declare(strict_types=1);

$env = static function (string $key, ?string $default = null): ?string {
  $value = getenv($key);
  return $value === false ? $default : $value;
};

$envBool = static function (string $key, bool $default = false) use ($env): bool {
  $value = $env($key);
  if ($value === null) {
    return $default;
  }
  return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
};

return [
  'environment' => $env('APP_ENV', 'production'),
  'debug' => $envBool('APP_DEBUG', false),
  'secure_cookies' => $envBool('APP_SECURE_COOKIES', true),
  'session_idle_timeout' => max(14400, (int) $env('SESSION_IDLE_TIMEOUT', '28800')),
  'timezone' => $env('APP_TIMEZONE', 'America/Bogota'),
  'base_url' => $env('APP_URL', ''),
  'app_secret' => $env('APP_SECRET', ''),
  // Panel comercial (dashboard-comercial): los casos de retención se gestionan allá. Su secreto firma los enlaces a sus
  // tareas; si no se configura, se usa APP_SECRET (los dos paneles comparten el mismo).
  'commercial_url' => rtrim((string) $env('COMMERCIAL_URL', 'https://sucasainmobiliaria.com.co/dashboard-comercial/public'), '/'),
  'commercial_app_secret' => $env('COMMERCIAL_APP_SECRET', ''),
  'acta_autologin_secret' => $env('ACTA_AUTOLOGIN_SECRET', ''),
  // Manual Digital SKC (guía de uso para funcionarios): el botón «Ver guía» del encabezado abre la guía de la pestaña
  // actual y entra con ACTA_AUTOLOGIN_SECRET (el manual usa el mismo secreto).
  'manual_url' => rtrim((string) $env('MANUAL_URL', 'https://sucasainmobiliaria.com.co/manual-digital-skc'), '/'),
  'manual_token' => $env('MANUAL_TOKEN', ''),
  // Secreto compartido solo con el bot de WhatsApp para la API de créditos (public/owner-credit-bot.php).
  'owner_credit_bot_secret' => $env('OWNER_CREDIT_BOT_SECRET', ''),
  // Tokens de la API de solo lectura de Métricas (public/metrics-api.php), separados por coma: uno por app que consulta.
  'metrics_api_tokens' => $env('METRICS_API_TOKENS', ''),
  // Firma del inventario y del acta de entrega por eSignatures: la misma cuenta y el mismo token del contrato de mandato
  // (panel comercial). El token es secreto: solo en el .env. ESIGNATURES_TEST=true envía contratos de prueba.
  // Las plantillas se pueden cambiar sin tocar el código (docs/firma-inventario-acta-esignatures.md).
  'esignatures_token' => $env('ESIGNATURES_TOKEN', ''),
  'esignatures_test' => $envBool('ESIGNATURES_TEST', false),
  'esignatures_template_inventario' => $env('ESIGNATURES_TEMPLATE_INVENTARIO', ''),
  'esignatures_template_acta' => $env('ESIGNATURES_TEMPLATE_ACTA', ''),

  'db_host' => $env('DB_HOST', ''),
  'db_port' => (int) $env('DB_PORT', '3306'),
  'db_name' => $env('DB_DATABASE', ''),
  'db_user' => $env('DB_USERNAME', ''),
  'db_pass' => $env('DB_PASSWORD', ''),
  'db_prefix' => $env('DB_PREFIX', 'wp_'),
  'db_charset' => $env('DB_CHARSET', 'utf8mb4'),

  'sla_risk_days' => (int) $env('SLA_RISK_DAYS', '8'),
  'sla_overdue_days' => (int) $env('SLA_OVERDUE_DAYS', '15'),
  'default_per_page' => (int) $env('DEFAULT_PER_PAGE', '10'),

  'preventiva_url' => $env('PREVENTIVA_URL', ''),
  'correctiva_url' => $env('CORRECTIVA_URL', ''),
  'cotizacion_url' => $env('COTIZACION_URL', ''),
  'group_comercial' => $env('GROUP_COMERCIAL', ''),
  'shared_notifications_path' => $env('SHARED_NOTIFICATIONS_PATH', ''),
  'allow_legacy_passwords' => $envBool('AUTH_ALLOW_LEGACY_PASSWORDS', false),

  'upload_max_bytes' => (int) $env('UPLOAD_MAX_BYTES', '10485760'),
  'upload_max_files' => (int) $env('UPLOAD_MAX_FILES', '10'),

  'cliente_notifications_override' => [
    'enabled' => $envBool('CLIENTE_NOTIFICATION_OVERRIDE_ENABLED', false),
    'email' => $env('CLIENTE_NOTIFICATION_OVERRIDE_EMAIL', ''),
    'whatsapp' => $env('CLIENTE_NOTIFICATION_OVERRIDE_WHATSAPP', ''),
    'name' => $env('CLIENTE_NOTIFICATION_OVERRIDE_NAME', ''),
  ],
];
