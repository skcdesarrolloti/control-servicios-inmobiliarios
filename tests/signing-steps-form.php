<?php

declare(strict_types=1);

// HTML del formulario de firma con código (acta de satisfacción) para tests/signing-steps-check.cjs.
require dirname(__DIR__) . '/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
  if (!str_starts_with($class, 'SCM\\')) return;
  $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
  if (is_file($file)) require $file;
});
echo (new \SCM\Modules\TicketCompletion\CompletionView())->signingForm(['id' => 5, 'payload_hash' => str_repeat('a', 64), '_closes_case' => true], ['signer' => ['name' => 'ARMANDO ACOSTA MIRANDA']], 'csrf', '', [], ['whatsapp' => 'WhatsApp: ***7013', 'email' => 'Correo: a***@gmail.com']);
