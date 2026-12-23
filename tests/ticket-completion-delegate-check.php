<?php

declare(strict_types=1);

/** php tests/ticket-completion-delegate-check.php — delegado que firma el acta de satisfacción. No usa la base de datos. */
use SCM\Core\Database;
use SCM\Modules\TicketCompletion\CompletionDocument as Document;
use SCM\Modules\TicketCompletion\CompletionPolicy as Policy;
use SCM\Modules\TicketCompletion\CompletionRepository as Repository;
use SCM\Modules\TicketCompletion\CompletionService as Service;
use SCM\Modules\TicketCompletion\CompletionView as View;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/Core/Autoloader.php';
\SCM\Core\Autoloader::register(dirname(__DIR__) . '/src');

$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
  if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
  $checks++;
  echo 'PASS: ' . $label . PHP_EOL;
};
$rejects = static function (callable $fn, string $needle, string $label) use ($assert): void {
  try { $fn(); } catch (DomainException $error) { $assert(str_contains($error->getMessage(), $needle), $label . ' → ' . $error->getMessage()); return; }
  $assert(false, $label);
};

$pdo = new class('sqlite::memory:') extends PDO {
  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    if (str_contains($query, 'information_schema.TABLES')) $query = "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1";
    return parent::prepare($query, $options);
  }
};
$service = new Service(new Repository(new Database($pdo, 'wp_')), str_repeat('s', 40), 'https://example.test');
$build = new ReflectionMethod(Service::class, 'payloadFromInput');
$ticket = ['_ID' => 5, 'id_ticket' => '11335', 'inmueble' => '100', 'direccion' => 'Calle 1', 'contrato' => '900', 'tipo_inmueble' => 'Apartamento'];
$context = [
  'contacts' => [
    'propietario' => ['name' => 'Ana Pérez', 'email' => 'ana@example.test', 'phone' => '+573001112233', 'label' => 'Propietario', 'available' => true],
    'arrendatario' => ['name' => 'Luis Ruiz', 'email' => '', 'phone' => '', 'label' => 'Arrendatario', 'available' => false],
    'copropiedad' => ['name' => '', 'email' => '', 'phone' => '', 'label' => 'Copropiedad', 'available' => false],
  ],
  'transport_max' => null, 'transport_base' => null, 'fee' => null, 'fee_config' => [], 'source_flow' => ['flow' => 'ticket_solution', 'quote_id' => ''],
];
$actor = ['id' => '7', 'name' => 'Carlos Prueba', 'position' => 'Asistente'];
$make = static fn(array $input): array => $build->invoke($service, 5, $ticket, $context, $input + [
  'executor' => 'propietario', 'channels' => ['email'], 'items' => [['damage' => 'Fuga', 'solution' => 'Tubo nuevo']], 'observations' => 'Bien', 'confirm' => '1',
], $actor, null, 1790000000);
$delegateInput = ['signer_role' => 'arrendatario', 'signer_delegate' => '1', 'signer_name' => 'Marta Gil', 'signer_document' => '1.045.678', 'signer_email' => 'marta@example.test', 'signer_phone' => ''];

$rejects(static fn() => $make(['signer_delegate' => '0'] + $delegateInput), 'firmante necesita nombre', 'sin delegado, el titular sin contacto no puede firmar');
$payload = $make($delegateInput);
$signer = $payload['signer'];
$assert(!empty($signer['delegate']) && $signer['name'] === 'Marta Gil' && $signer['document'] === '1.045.678' && $signer['contact_name'] === 'Luis Ruiz' && $signer['email'] === 'marta@example.test', 'el delegado firma aunque el titular no tenga correo ni celular');
$rejects(static fn() => $make(['signer_role' => 'copropiedad'] + $delegateInput), 'a la que representa', 'sin nombre del titular no hay delegado');
$rejects(static fn() => $make(['signer_name' => 'LUIS RUIZ'] + $delegateInput), 'no el del titular', 'el delegado no puede ser el mismo titular');
$rejects(static fn() => $make(['signer_document' => ''] + $delegateInput), 'documento del delegado', 'el documento del delegado es obligatorio');
$rejects(static fn() => $make(['signer_document' => '<b>1</b>'] + $delegateInput), 'documento del delegado', 'documento con símbolos no permitido');
$rejects(static fn() => $make(['signer_email' => ''] + $delegateInput), '', 'el delegado necesita su propio contacto');
$rejects(static fn() => $make(['signer_role' => 'propietario', 'signer_email' => null] + $delegateInput), '', 'nunca se usa el correo del titular para el delegado');
$holder = $make(['signer_role' => 'propietario', 'signer_name' => 'Ana Pérez', 'signer_email' => 'ana@example.test', 'signer_phone' => '+573001112233']);
$assert(!isset($holder['signer']['delegate'], $holder['signer']['document']) && !$holder['signer']['custom_email'], 'sin delegado el acta se guarda igual que antes');

$assert(Policy::signerLabel($signer) === 'Delegado del arrendatario' && Policy::signerLabel(['role' => 'propietario']) === Policy::ROLES['propietario'] && Policy::signerLabel(['role' => 'copropiedad', 'delegate' => true]) === 'Delegado de la copropiedad', 'nombre de la calidad en la que firma');
$assert(Policy::delegateNote($signer) === ' (delegado del arrendatario, en nombre de Luis Ruiz)' && Policy::delegateNote($holder['signer']) === '', 'nota para historial y avisos');
$note = (new ReflectionMethod(Service::class, 'customDestinationNote'))->invoke($service, $payload);
$assert($note === ' Firma Marta Gil (delegado del arrendatario, en nombre de Luis Ruiz).', 'el historial dice quién firma y por quién');

$act = ['id' => 9, 'status' => 'pending', 'payload_hash' => str_repeat('a', 64), 'created_at' => 1790000000, 'signed_at' => 0, 'signed_json' => ''];
$pending = Document::render($act, $payload);
$assert(str_contains($pending, 'Delegado del arrendatario en nombre de <strong>Luis Ruiz</strong>') && str_contains($pending, '1.045.678'), 'el acta pendiente dice que firma un delegado');
$signedAct = ['status' => 'signed', 'signed_at' => 1790000500, 'signed_json' => json_encode(['name' => 'Marta Gil', 'document' => '', 'strokes' => [], 'consent_text' => 'Acepto', 'ip' => ''])] + $act;
$signed = Document::render($signedAct, $payload);
$assert(str_contains($signed, '<p>Delegado del arrendatario</p>') && str_contains($signed, 'En nombre de: Luis Ruiz') && str_contains($signed, 'Documento: 1.045.678'), 'el acta firmada (y su PDF) muestra delegado, titular y documento');
$signedHolder = Document::render($signedAct, $holder);
$assert(!str_contains($signedHolder, 'En nombre de') && !str_contains($signedHolder, 'Documento: ') && str_contains($signedHolder, '<p>' . Policy::ROLES['propietario'] . '</p>'), 'un acta sin delegado se ve igual que antes');
$form = (new View())->signingForm($act, $payload, 'csrf');
$assert(str_contains($form, 'Firmas como <strong>delegado del arrendatario</strong>') && !str_contains((new View())->signingForm($act, $holder, 'csrf'), 'Firmas como'), 'el delegado lee en nombre de quién firma');

$json = json_encode($payload, JSON_THROW_ON_ERROR);
$stored = ['ticket_pk' => 5, 'payload_json' => $json, 'payload_hash' => hash('sha256', $json), 'expires_at' => 1999999999, 'cancellation_reason' => '', 'updated_at' => 0, 'token_nonce' => 'n'] + $act;
$panelContext = $context + ['ticket' => $ticket + ['estado' => 'En proceso', 'estado_administrativo' => 'En ejecucion', 'ejecutado' => 'Propietario'], 'acts' => [$stored], 'suggested_items' => [], 'damage_review' => 'correctiva'];
$edit = (new View())->panel($panelContext, $service, 9, false);
$assert(str_contains($edit, '<option value="1" selected>Sí, firma un delegado') && preg_match('/value="arrendatario"[^>]*selected\s*>/', $edit) === 1 && str_contains($edit, 'data-acta-signer-email value="marta@example.test"') && str_contains($edit, 'data-acta-signer-document value="1.045.678" required'), 'editar el acta trae el delegado con sus datos');
$record = (new View())->panel($panelContext, $service);
$assert(str_contains($record, 'Delegado del arrendatario en nombre de Luis Ruiz · Documento 1.045.678'), 'el caso muestra el delegado del acta enviada');
if (isset($argv[1])) file_put_contents($argv[1], $edit . $record . $pending . $signed);

$view = (string) file_get_contents(dirname(__DIR__) . '/src/Modules/TicketCompletion/CompletionView.php');
$assert(!str_contains($view, 'cambiar el firmante?') && str_contains($view, 'poner o quitar un delegado, usa <strong>Editar acta</strong>'), 'el texto ya no manda a anular para cambiar quién firma');
echo $checks . " comprobaciones del delegado pasaron.\n";
