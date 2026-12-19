<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\DeliveryAct\DeliveryDate;
use SCM\Modules\DeliverySignature\DeliverySignature;
use SCM\Modules\Inventory\InventoryBilling;
use SCM\Support\ReceiptLinks;
use SCM\Support\SchemaInspector;
use SCM\Support\StoredFileService;

/**
 * Recibo con la aseguradora (acta manual): cuando el inmueble lo recibe la aseguradora (restitución), el acta se hace en
 * físico. Desde el caso de recibo se registra lo que se hizo: aseguradora, fecha y hora de recibo, observaciones y las
 * fotos o el PDF del acta manual. Queda como el acta de recibo del caso (jet_cct_actas_de_recibo, recibido_con_aseguradora
 * = Si, acta_manual con los archivos) ya firmada en físico, y hace lo mismo que el acta de recibo nativa: el caso se
 * cierra como Recibido, el contrato queda Recibido/Ex con la fecha de recibo, el inmueble sin el arrendatario; cobra
 * servicio y transporte, solo servicio o solo transporte (máximo 2 reportes por caso) y avisa por dentro, al propietario
 * y al arrendatario. No exige la revisión antes de la desocupación; si la hay, queda enlazada.
 * Ver docs/recibo-inmueble-nativo.md.
 */
trait HandlesReceiptInsurer
{
  private static int $receiptInsurerMaxFiles = 10;
  /** Guarda los archivos del acta manual (las pruebas lo reemplazan: en CLI no hay subidas reales). @var (\Closure(): list<array<string,string>>)|null */
  private ?\Closure $receiptInsurerFileStore = null;

  public function ajax_handler_receipt_insurer(): void
  {
    $this->verifyCsrf();
    if (!$this->canUseDashboardAction('inventory_manage')) {
      $this->jsonFail('No tienes permiso para registrar el recibo con la aseguradora.');
    }
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    $operation = trim((string) ($_POST['operation'] ?? 'read'));
    try {
      if (!$this->canAccessReceipt($ticketId)) {
        http_response_code(403);
        $this->jsonFail('No tienes permiso para gestionar el recibo de este caso.');
      }
      $context = $this->receiptContext($ticketId);
      $result = [];
      if ($operation === 'create') {
        $result = $this->receiptInsurerCreate($context);
        $context = $this->receiptContext($ticketId);
      } elseif ($operation !== 'read') {
        throw new \DomainException('Operación del recibo con la aseguradora no válida.');
      }
      $this->jsonOk($result + ['html' => $this->renderReceiptInsurerPanel($context)]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  /** Archivos del acta manual guardados en el acta de recibo. @param array<string,mixed> $row @return list<array{url:string,mime:string,name:string}> */
  public static function receiptInsurerFiles(array $row): array
  {
    $files = json_decode((string) ($row['acta_manual'] ?? ''), true);
    if (!is_array($files)) return [];
    $out = [];
    foreach ($files as $file) {
      $url = is_array($file) ? trim((string) ($file['url'] ?? '')) : '';
      if ($url !== '' && preg_match('#^(https?://|/)#i', $url) === 1) {
        $out[] = ['url' => $url, 'mime' => (string) ($file['mime'] ?? ''), 'name' => (string) ($file['name'] ?? '')];
      }
    }
    return $out;
  }

  /** @param array<string,mixed> $context */
  private function renderReceiptInsurerPanel(array $context): string
  {
    $h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    $wrap = static fn(string $inner): string => '<div class="scm-acta scm-corrective-review scm-preventive-review scm-delivery-act">' . $inner . '</div>';
    if ($context['acts'] !== []) {
      $act = (array) $context['acts'][0];
      $id = (int) $act['_ID'];
      $manual = strcasecmp(trim((string) ($act['recibido_con_aseguradora'] ?? '')), 'Si') === 0;
      return $wrap('<section class="scm-corrective-existing"><h3>Recibo del caso</h3><article><div class="scm-corrective-existing-info">'
        . '<strong>Acta de recibo #' . $h((string) $id) . ($manual ? ' · con la aseguradora' . (trim((string) ($act['aseguradora'] ?? '')) !== '' ? ' ' . $h($act['aseguradora']) : '') : '') . '</strong>'
        . '<span>Recibo: ' . $h((DeliveryDate::long($act['fecha_recibo'] ?? '') ?: DeliveryDate::long($act['fecha'] ?? '')) ?: '-') . ' · ' . $h((string) ($act['creador'] ?? '')) . '</span>'
        . ($manual ? '<span>Acta manual con ' . count(self::receiptInsurerFiles($act)) . ' archivo(s), firmada en físico.</span>' : '<span>Este caso ya tiene acta de recibo: no se registra otro recibo.</span>')
        . '</div><div class="scm-corrective-existing-actions"><button type="button" class="scm-acta-button scm-acta-secondary" data-scm-open-iframe data-iframe-url="' . $h(ReceiptLinks::url(ReceiptLinks::ACT, $id)) . '" data-iframe-title="Acta de recibo #' . $h((string) $id) . '">Ver</button></div></article>'
        . '<span data-corrective-review-message aria-live="polite"></span></section>');
    }
    $contract = $context['contract'];
    $ticket = $context['ticket'];
    $reports = (int) ($ticket['reportes'] ?? 0);
    $insurer = $this->correctiveReviewFirstText([$contract['aseguradora'] ?? '']);
    $amounts = $this->receiptAmounts($context, false);
    $transport = InventoryBilling::transport($this->inventoryConfig());
    $choice = static fn(string $value, string $label, bool $checked): string => '<label><input type="radio" name="cobro" value="' . $value . '" required' . ($checked ? ' checked' : '') . '><span>' . $label . '</span></label>';
    $charge = $reports >= self::$manualChargeMaxReports
      ? '<p class="scm-prev-warning">El caso ya tiene ' . $reports . ' reportes administrativos, el máximo: este recibo no genera cobro.</p>'
      : '<fieldset class="scm-prev-block scm-delivery-toggle"><legend>¿Qué se cobra? *</legend><div class="scm-prev-choice" role="radiogroup" aria-label="Qué se cobra">'
        . $choice('servicio_transporte', 'Servicio y transporte', true) . $choice('servicio', 'Solo servicio', false) . $choice('transporte', 'Solo transporte', false) . '</div>'
        . '<p class="scm-prev-muted">Servicio ' . $h($this->format_cop_currency($amounts['servicio'])) . ($amounts['doble'] ? ' (doble: ' . $h(implode(', ', $amounts['motivos'])) . ')' : '') . ' · transporte ' . $h($this->format_cop_currency($transport)) . '. Reporte «Recibo»; el caso lleva ' . $reports . ' de ' . self::$manualChargeMaxReports . '.</p></fieldset>';
    $review = $context['reviews'] !== [] ? (array) array_reverse($context['reviews'])[0] : [];
    $form = '<form class="scm-svc-look scm-receipt-insurer" data-receipt-insurer-form autocomplete="off" novalidate>'
      . '<input type="hidden" name="ticket_pk" value="' . $h((string) ($ticket['_ID'] ?? '')) . '">'
      . '<h3>Recibo con la aseguradora (acta manual)</h3>'
      . '<p class="scm-inv-hint">Registra el recibo que se hizo con la aseguradora y el acta firmada en físico. Al guardar, el caso queda cerrado como <strong>Recibido</strong>, el contrato como Recibido / Ex y el inmueble sin el arrendatario; se crea el cobro y se avisa por dentro, al propietario y al arrendatario.'
      . ($review !== [] ? ' Queda enlazada la revisión antes de la desocupación #' . $h((string) $review['_ID']) . '.' : '') . '</p>'
      . '<div class="scm-delivery-grid"><label class="scm-delivery-field"><span>Aseguradora *</span><input type="text" name="aseguradora" maxlength="120" required value="' . $h($insurer) . '" placeholder="Nombre de la aseguradora"></label></div>'
      . '<fieldset class="scm-prev-block"><legend>Acta manual *</legend>'
      . '<div class="scm-file-drop" data-insurer-drop tabindex="0" role="group" aria-label="Fotos o PDF del acta manual">'
      . '<input type="file" name="acta_manual[]" accept="image/jpeg,image/png,image/webp,application/pdf" multiple data-insurer-files hidden>'
      . '<span class="material-symbols-outlined" aria-hidden="true">upload_file</span>'
      . '<p><strong>Sube las fotos o el PDF del acta firmada</strong><br>Arrastra los archivos aquí, pega una foto con Ctrl+V o elígelos. Hasta ' . self::$receiptInsurerMaxFiles . ' archivos; las fotos se comprimen solas.</p>'
      . '<div class="scm-file-drop-actions"><button type="button" class="scm-acta-button scm-acta-secondary" data-insurer-pick>Elegir fotos o PDF</button></div></div>'
      . '<ul class="scm-file-list" data-insurer-list aria-live="polite"></ul></fieldset>'
      . '<div class="scm-delivery-obs"><label class="scm-prev-observation"><span>Observaciones del recibo</span><textarea name="observaciones" rows="3" maxlength="3000" placeholder="Ninguna"></textarea></label></div>'
      . $charge
      . '<fieldset class="scm-prev-block"><legend>Fecha y hora de recibo</legend><div class="scm-delivery-grid"><label class="scm-delivery-field"><span>Fecha y hora de recibo (hora de Colombia) *</span><input type="datetime-local" name="fecha_recibo" required value="' . $h(DeliveryDate::input('')) . '"></label></div></fieldset>'
      . '<div class="scm-acta-actions"><button type="submit" class="scm-acta-button">Registrar recibo con la aseguradora</button><span data-corrective-review-message aria-live="polite"></span></div></form>';
    return $wrap($form);
  }

  /**
   * Fotos (JPG, PNG, WebP: se comprimen) o PDF del acta manual, guardados con enlace firmado (file.php).
   * @return list<array{url:string,mime:string,name:string}>
   */
  private function receiptInsurerStoreFiles(): array
  {
    $raw = $_FILES['acta_manual'] ?? null;
    if (!is_array($raw) || !isset($raw['name'])) return [];
    $files = [];
    foreach ((array) $raw['name'] as $i => $name) {
      if ((int) (((array) $raw['error'])[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
      $files[] = ['name' => (string) $name, 'type' => (string) (((array) $raw['type'])[$i] ?? ''), 'tmp_name' => (string) (((array) $raw['tmp_name'])[$i] ?? ''), 'error' => (int) (((array) $raw['error'])[$i] ?? 0), 'size' => (int) (((array) $raw['size'])[$i] ?? 0)];
    }
    if (count($files) > self::$receiptInsurerMaxFiles) {
      throw new \DomainException('Sube máximo ' . self::$receiptInsurerMaxFiles . ' archivos del acta manual.');
    }
    $storage = StoredFileService::fromRuntime();
    $stored = [];
    foreach ($files as $file) {
      $saved = $file['error'] === UPLOAD_ERR_OK ? $storage->storeUploadedFile($file) : null;
      $mime = (string) ($saved['mime'] ?? '');
      if ($saved === null || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
        if ($saved !== null) $storage->deleteStoredImages([$saved]);
        $storage->deleteStoredImages($stored);
        throw new \DomainException('No se pudo guardar «' . $file['name'] . '»: sube fotos JPG, PNG o WebP, o un PDF, de máximo ' . (int) round(SCM_UPLOAD_MAX_BYTES / 1048576) . ' MB.');
      }
      $stored[] = ['name' => (string) $saved['name'], 'url' => (string) $saved['url'], 'mime' => $mime, 'title' => mb_substr($file['name'], 0, 120)];
    }
    return $stored;
  }

  /** @param array<string,mixed> $context @return array{message:string,review_id:string} */
  private function receiptInsurerCreate(array $context): array
  {
    if ($context['acts'] !== []) {
      throw new \DomainException('Este caso ya tiene el acta de recibo #' . $context['acts'][0]['_ID'] . ': no se registra otro recibo.');
    }
    $this->receiptRequireOpenCase($context);
    $ticket = $context['ticket'];
    $contract = $context['contract'];
    $this->correctiveReviewValidateContext($ticket, $contract, $context['property']);
    $timezone = (string) ($GLOBALS['scmConfig']['timezone'] ?? 'America/Bogota');
    $date = DeliveryDate::parse(is_scalar($_POST['fecha_recibo'] ?? null) ? (string) $_POST['fecha_recibo'] : '', $timezone);
    if ($date === null) throw new \DomainException('Falta la fecha y hora de recibo.');
    $insurer = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['aseguradora'] ?? ''))), 0, 120, 'UTF-8');
    if ($insurer === '') throw new \DomainException('Escribe el nombre de la aseguradora.');
    $reportsNow = (int) ($ticket['reportes'] ?? 0);
    $mode = (string) ($_POST['cobro'] ?? '');
    if ($reportsNow < self::$manualChargeMaxReports && !in_array($mode, ['servicio_transporte', 'servicio', 'transporte'], true)) {
      throw new \DomainException('Elige qué se cobra: servicio y transporte, solo servicio o solo transporte.');
    }
    $observations = mb_substr(trim((string) ($_POST['observaciones'] ?? '')), 0, 3000, 'UTF-8');
    $schema = new SchemaInspector($this->db);
    $table = $this->db->table('jet_cct_actas_de_recibo');
    if (!$schema->tableExists($table)) throw new \DomainException('No existe la tabla de actas de recibo.');
    $files = $this->receiptInsurerFileStore !== null ? ($this->receiptInsurerFileStore)() : $this->receiptInsurerStoreFiles();
    if ($files === []) throw new \DomainException('Sube las fotos o el PDF del acta manual firmada.');

    $actor = $this->ticketCompletionActor();
    $employeeId = $this->correctiveReviewFirstText([$actor['employee_id'] ?? '', Auth::userId()]);
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);
    $review = $context['reviews'] !== [] ? (array) array_reverse($context['reviews'])[0] : [];
    $reviewAct = $review !== [] ? $this->receiptReviewActOf($context, (int) $review['_ID']) : [];
    $defaults = $this->receiptDefaults($context);
    $party = array_intersect_key($defaults, array_flip(['arrendatario', 'cedula_arrendatario', 'correo_arrendatario', 'celular_arrendatario', 'tiene_delegado', 'delegado', 'cedula_delegado', 'correo_delegado', 'celular_delegado', 'servicios_publicos', 'luz', 'agua', 'gas', 'medidor_luz', 'medidor_agua', 'medidor_gas', 'lectura_inicial_luz', 'lectura_inicial_agua', 'lectura_inicial_gas', 'tiene_parqueadero', 'tipo_parqueadero', 'parqueaderos', 'numero_parqueadero', 'tiene_deposito', 'depositos']));
    $columns = $party + [
      'fecha_recibo' => (string) $date, 'es_cesion' => 'No', 'observaciones' => $observations !== '' ? $observations : 'Ninguna',
      'recibido_con_aseguradora' => 'Si', 'aseguradora' => $insurer,
      'acta_manual' => json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
    $base = $this->receiptRecordBase($context, $actor, $employeeId) + ['cct_status' => 'publish', 'cct_author_id' => $employeeId, 'cct_created' => $nowSql, 'cct_modified' => $nowSql, 'fecha' => (string) $now];
    // Firmada en físico con la aseguradora: no se envía a firma (estado Firmado, sin envío propio).
    $links = [
      'id_revision_recibo' => (string) ($review['_ID'] ?? ''), 'id_acta_revision' => (string) ($reviewAct['_ID'] ?? ''),
      'registro_fotografico' => $this->correctiveReviewFirstText([$review['registro_fotografico'] ?? '', $contract['registro_fotografico'] ?? '']),
      'estado_firma' => DeliverySignature::SIGNED, 'fecha_firma' => (string) $date, 'firmante_nombre' => $insurer, 'firmante_rol' => 'ASEGURADORA (ACTA MANUAL)',
    ];
    $postId = (int) $this->correctiveReviewDigits($base['id_inmueble']);
    $pdo = $this->db->pdo();
    $note = '';
    $toPublish = false;
    try {
      $pdo->beginTransaction();
      $insert = $schema->filterTableData($table, $base + $columns + $links);
      if (!$this->db->insert($table, $insert)) throw new \DomainException('No fue posible guardar el recibo con la aseguradora.');
      $actId = (int) $this->db->lastInsertId();
      $this->receiptActApply($schema, $context, $actId, $columns, $now, $nowSql, true);
      $toPublish = $this->receiptReceived($schema, $context, $actId, $columns, $postId, $now);
      $this->receiptHistory($schema, $context, $actor, $employeeId, $now, 'Se registró el recibo del inmueble con la aseguradora ' . $insurer . ' (acta manual #' . $actId . ', ' . count($files) . ' archivo(s)). Se cerró el caso como inmueble recibido.', ['id_acta_recibo' => (string) $actId], 'Recibido', 'Su inmueble ha sido recibido con la aseguradora.');
      if ($reportsNow < self::$manualChargeMaxReports) {
        $amounts = $this->receiptAmounts($context, false);
        if ($mode !== 'transporte' && $amounts['base'] <= 0) {
          throw new \DomainException('No se pudo calcular la tarifa. Revisa salario, días de trabajo y porcentaje en la configuración del sistema.');
        }
        $service = $mode === 'transporte' ? 0 : $amounts['servicio'];
        $transport = $mode === 'servicio' ? 0 : InventoryBilling::transport($this->inventoryConfig());
        $what = self::caseChargeWhat($mode);
        $reportId = $this->caseChargeReport($schema, $context, self::$receiptActReportCategory, 'Se recibe el inmueble con la aseguradora ' . $insurer . ' (acta manual). Cobro de ' . $what . '.' . ($amounts['doble'] && $service > 0 ? ' Cobro doble: ' . implode(', ', $amounts['motivos']) . '.' : ''), $service, $transport, ['id_acta_recibo' => (string) $actId], $actor, $employeeId, $now, false);
        if ($reportId > 0) $note = ' Reporte administrativo #' . $reportId . ' por ' . $this->format_cop_currency($service + $transport) . ' (' . $what . ').';
      } else {
        $note = ' Sin cobro: el caso ya tenía ' . $reportsNow . ' reportes.';
      }
      if ($toPublish) $note .= ' El inmueble quedó Por publicar en el panel comercial.';
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      StoredFileService::fromRuntime()->deleteStoredImages($files);
      if ($error instanceof \DomainException) throw $error;
      error_log('[recibo-aseguradora] caso #' . ($ticket['_ID'] ?? '') . ': ' . $error->getMessage());
      throw new \DomainException('No fue posible guardar el recibo con la aseguradora.');
    }
    $saved = $this->db->getRow("SELECT * FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$actId]) ?: $insert + ['_ID' => $actId];
    $actButton = ['url' => ReceiptLinks::signed(ReceiptLinks::ACT, $actId), 'label' => 'Ver acta de recibo'];
    $this->receiptNotify('acta_recibo_creada', $saved, $ticket, $actor, 'registró el recibo con la aseguradora ' . $insurer . ' (acta manual #' . $actId . '): el inmueble fue recibido', $toPublish ? 'El inmueble quedó Por publicar en el panel comercial.' : '', [$actButton], 'Inmueble #' . trim((string) ($saved['inmueble'] ?? '')) . ' recibido con la aseguradora del contrato #' . trim((string) ($saved['contrato'] ?? '')));
    $this->receiptOwnerEmail('recibo', $saved, $ticket, $actButton);
    $this->receiptTenantEmail($saved, $ticket);
    return ['message' => 'Recibo con la aseguradora registrado (acta de recibo #' . $actId . '). El caso quedó cerrado como Recibido.' . $note, 'review_id' => (string) $actId];
  }
}
