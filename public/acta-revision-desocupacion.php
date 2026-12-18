<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap/app.php';

use SCM\Core\App;
use SCM\Core\Auth;
use SCM\Modules\ReceiptReview\ReceiptPublicView;
use SCM\Support\DocumentSheet;
use SCM\Support\DocumentSheetPage;
use SCM\Support\ReceiptLinks;

// Acta de revisión antes de la desocupación nativa del recibo (docs/recibo-inmueble-nativo.md). Con sesión del panel abre con el número; sin sesión solo con
// el enlace firmado y vigente (expires + sig): el número solo no basta.
DocumentSheetPage::headers();
$id = (int) ($_GET['numero'] ?? $_GET['id'] ?? 0);
$title = 'Acta de revisión antes de la desocupación';
$ok = false;
$sheet = '<h1>No disponible</h1><p>No fue posible cargar el documento.</p>';
try {
  if (!Auth::isLoggedIn() && !ReceiptLinks::valid(ReceiptLinks::REVIEW_ACT, $id, (int) ($_GET['expires'] ?? 0), is_string($_GET['sig'] ?? null) ? $_GET['sig'] : '')) {
    http_response_code(403);
    $sheet = '<h1>Enlace no válido o vencido</h1><p role="alert">Solicita a la inmobiliaria un nuevo enlace para consultar este documento.</p>';
  } else {
    $row = $id > 0 ? App::db()->getRow("SELECT * FROM `" . App::db()->table('jet_cct_actas_revision_desocupacion') . "` WHERE `_ID` = ? AND COALESCE(`cct_status`, 'publish') <> 'trash' LIMIT 1", [$id]) : null;
    if (!$row) {
      http_response_code(404);
      $sheet = '<h1>No encontrado</h1><p>No encontramos este documento.</p>';
    } else {
      $view = new ReceiptPublicView();
      $title .= ' #' . $id;
      $sheet = \SCM\Modules\DeliverySignature\DeliverySignature::fromRuntime(App::db())->publicSheet('acta_revision', $id, $view->reviewAct($row));
      $ok = true;
    }
  }
} catch (Throwable $error) {
  http_response_code(500);
  error_log('[acta-revision-desocupacion] #' . $id . ': ' . $error->getMessage());
}
session_write_close();
echo DocumentSheetPage::render($title, $sheet, $ok);
