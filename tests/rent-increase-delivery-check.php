<?php

declare(strict_types=1);

// Envío de las cartas de aumento: una sola copia interna por carta y el estado que muestra la lista. Sin base de datos ni envíos.
require __DIR__ . '/../vendor/autoload.php';

use SCM\Modules\RentIncrease\RentIncreaseDeliveries as Deliveries;
use SCM\Modules\RentIncrease\RentIncreaseService as Service;

date_default_timezone_set('America/Bogota');
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
  if (!$ok) throw new RuntimeException($label);
  $checks++;
  echo "PASS: {$label}\n";
};

$copies = static fn(array $contacts, ?array $creator): array => (new ReflectionMethod(Service::class, 'copyEmails'))->invoke(null, $contacts, $creator);
$marked = [['id' => '10', 'email' => 'coordinacion@example.com'], ['id' => '6', 'email' => 'gerencia@example.com']];
$check($copies($marked, ['id' => '10', 'email' => 'Coordinacion@example.com']) === ['coordinacion@example.com', 'gerencia@example.com'], 'quien la hace y ya está marcado recibe una sola copia');
$check($copies($marked, ['id' => '10', 'email' => 'otro@example.com']) === ['coordinacion@example.com', 'gerencia@example.com'], 'tampoco se repite si tiene otro correo');
$check($copies($marked, ['id' => '20', 'email' => 'GERENCIA@example.com']) === ['coordinacion@example.com', 'gerencia@example.com'], 'dos funcionarios con el mismo correo reciben una');
$check($copies($marked, ['id' => '20', 'email' => 'nuevo@example.com']) === ['coordinacion@example.com', 'gerencia@example.com', 'nuevo@example.com'], 'quien la hace sin estar marcado recibe copia');
$check($copies([], ['id' => '20', 'email' => '']) === [], 'sin correo válido no hay copia');

$source = (string) file_get_contents(__DIR__ . '/../src/Modules/RentIncrease/RentIncreaseService.php');
$check(str_contains($source, '$cc = $internalQueued > 0 ? [] : $copies;') && str_contains($source, "'internal_cc'=>\$cc,"), 'la copia va en un solo correo de la carta');

$letter = ['arrendatario_celular' => '300 111 2233', 'propietario_celular' => '+57 3004445566'];
$rows = [
  ['channel' => 'email', 'role' => 'arrendatario', 'destination' => 'a@example.com', 'status' => 'sent', 'sent_at' => '2026-12-18 15:56:02', 'cc_json' => '["coordinacion@example.com","gerencia@example.com"]'],
  ['channel' => 'email', 'role' => 'propietario', 'destination' => 'p@example.com', 'status' => 'failed', 'last_error' => 'buzón lleno', 'created_at' => '2026-12-18 15:55:49', 'cc_json' => '["coordinacion@example.com"]'],
  ['channel' => 'whatsapp', 'role' => '', 'destination' => '+573001112233', 'status' => 'pending', 'created_at' => '2026-12-18 15:55:49', 'cc_json' => null],
];
$summary = Deliveries::summary($rows, $letter);
$state = array_map(static fn(array $person): array => array_column($person['channels'], 'status'), $summary);
$check($state[0] === ['Enviado', 'En cola'], 'arrendatario: correo enviado y WhatsApp en cola, reconocido por el celular');
$check($state[1] === ['Falló', 'No salió'] && str_contains($summary[1]['channels'][0]['detail'], 'buzón lleno'), 'propietario: dice que falló, por qué, y que el WhatsApp no salió');
$check($summary[2]['channels'][0]['label'] === '2 funcionarios', 'cuenta cada funcionario con copia una vez');
$moved = Deliveries::summary([['channel' => 'whatsapp', 'role' => '', 'destination' => '+573001112233', 'status' => 'sent'], ['channel' => 'whatsapp', 'role' => '', 'destination' => '+573009998877', 'status' => 'sent']], $letter);
$check($moved[0]['channels'][1]['status'] === 'Enviado' && $moved[1]['channels'][1]['status'] === 'Enviado', 'si el celular cambió después, el envío no se pierde');
$check(Deliveries::summary([], $letter) === [], 'una carta sin envíos en la cola no inventa un estado');

echo "{$checks} rent increase delivery checks passed.\n";
