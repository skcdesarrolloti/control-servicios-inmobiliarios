<?php

declare(strict_types=1);

namespace SCM\Modules\ContractMovements;

use SCM\Core\Database;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\FuncionarioOptions;
use SCM\Support\HtmlPdfRenderer;
use SCM\Support\InternalNotificationRecipients;
use SCM\Support\SchemaInspector;
use SCM\Support\SharedButtonUrl;
use SCM\Support\SmsQueue;
use SCM\Support\StoredFileService;

/**
 * Informe de cartera (Actividades de Cartera): ocupaciones y desocupaciones del mes. El funcionario escoge el mes, escribe su informe
 * y lo envía por correo o WhatsApp a gerencia u otros funcionarios. Cada informe guarda las cifras del momento en
 * que se generó, así lo que se envió no cambia aunque luego se marquen recibidos o se registren avisos.
 * El enlace del informe va firmado (expires + sig): sin sesión del panel, el número solo no lo abre.
 */
final class VacateReportService
{
  public const INTERNAL_ACTION = 'informe_desocupaciones';
  public const WHATSAPP_TEMPLATE = 'scm_informe_cartera_v1';
  private const LINK_DAYS = 180;

  public function __construct(private Database $db) {}

  public function table(): string
  {
    return $this->db->table('scm_vacate_reports');
  }

  public function ensureSchema(): void
  {
    $schema = new SchemaInspector($this->db);
    if ($schema->tableExists($this->table())) {
      // Tabla de negocio propia (no CCT): el PDF llegó después de la primera versión del informe.
      if (!$schema->columnExists($this->table(), 'pdf_file')) {
        $this->db->pdo()->exec("ALTER TABLE `{$this->table()}` ADD COLUMN pdf_file VARCHAR(190) NOT NULL DEFAULT '' AFTER sent_json");
      }
      return;
    }
    $this->db->pdo()->exec("CREATE TABLE IF NOT EXISTS `{$this->table()}` (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      year SMALLINT UNSIGNED NOT NULL,
      month TINYINT UNSIGNED NOT NULL,
      body MEDIUMTEXT NOT NULL,
      data_json MEDIUMTEXT NOT NULL,
      created_by VARCHAR(50) NOT NULL,
      created_by_name VARCHAR(190) NOT NULL DEFAULT '',
      created_by_cargo VARCHAR(190) NOT NULL DEFAULT '',
      created_at BIGINT NOT NULL,
      sent_json MEDIUMTEXT NOT NULL,
      pdf_file VARCHAR(190) NOT NULL DEFAULT '',
      KEY report_period(year, month)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  }

  /**
   * @param array{employee_id:string,name:string,cargo?:string} $actor
   * @return array<string,mixed> el informe guardado
   */
  public function create(int $year, int $month, string $body, array $actor): array
  {
    if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
      throw new \DomainException('Selecciona un mes válido.');
    }
    $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
    if (mb_strlen($body, 'UTF-8') < 20) {
      throw new \DomainException('Escribe el informe (al menos unas líneas con el análisis del mes).');
    }
    if (trim((string) ($actor['employee_id'] ?? '')) === '') {
      throw new \DomainException('Tu usuario no tiene un id de funcionario asociado.');
    }
    $data = (new ContractVacatePlan($this->db))->month($year, $month);
    $this->ensureSchema();
    $this->db->insert($this->table(), [
      'year' => $year,
      'month' => $month,
      'body' => mb_substr($body, 0, 20000, 'UTF-8'),
      'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
      'created_by' => trim((string) $actor['employee_id']),
      'created_by_name' => mb_substr(trim((string) ($actor['name'] ?? '')), 0, 190),
      'created_by_cargo' => mb_substr(trim((string) ($actor['cargo'] ?? '')), 0, 190),
      'created_at' => time(),
      'sent_json' => '[]',
    ]);
    $report = $this->get((int) $this->db->lastInsertId()) ?? throw new \RuntimeException('No se pudo guardar el informe.');
    // El PDF sale al generar el informe; si el servicio de PDF falla, se vuelve a intentar al enviar.
    try {
      $this->pdf($report);
      $report = $this->get($report['id']) ?? $report;
    } catch (\Throwable $error) {
      error_log('[informe-desocupaciones-pdf] #' . $report['id'] . ': ' . $error->getMessage());
    }
    return $report;
  }

  /**
   * PDF del informe (las cifras guardadas al generarlo). Lo crea una vez y lo reutiliza en cada envío.
   * @param array<string,mixed> $report
   * @return array{path:string,url:string,name:string}
   */
  public function pdf(array $report): array
  {
    $files = StoredFileService::fromRuntime();
    $name = self::pdfName($report);
    $stored = (string) ($report['pdf_file'] ?? '');
    if ($stored !== '' && ($path = $files->pathFor($stored)) !== null) {
      return ['path' => $path, 'url' => $files->urlFor($stored), 'name' => $name];
    }
    $logoPath = dirname(__DIR__, 3) . '/public/assets/img/cropped-ISOLOGO-WEB.png';
    $logo = is_readable($logoPath) ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath)) : '';
    $bytes = HtmlPdfRenderer::render(VacateReportDocument::render($report, $logo), 'Informe de cartera · ' . (string) ($report['data']['periodo'] ?? ''), [
      'stylesheets' => [VacateReportDocument::stylesheetPath()],
      'external_fonts' => false, 'body_class' => 'vr-pdf', 'wrapper_class' => 'vr-pdf-root', 'container_class' => 'vr-pdf-page',
      'allow_fallback' => false,
    ]);
    if ($bytes === null) {
      throw new \DomainException('No se pudo generar el PDF del informe. Verifica el servicio de PDF e intenta nuevamente.');
    }
    $url = $files->storePdfBytes($bytes);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $stored = basename((string) ($query['n'] ?? ''));
    $path = $files->pathFor($stored);
    if ($stored === '' || $path === null) {
      throw new \RuntimeException('No se pudo guardar el PDF del informe.');
    }
    $this->ensureSchema();
    $this->db->update($this->table(), ['pdf_file' => $stored], ['id' => (int) $report['id']]);
    return ['path' => $path, 'url' => $url, 'name' => $name];
  }

  /** @param array<string,mixed> $report Nombre del adjunto: Informe-cartera-diciembre-2026.pdf */
  public static function pdfName(array $report): string
  {
    $period = (string) ($report['data']['periodo'] ?? ((int) ($report['month'] ?? 0) . '-' . (int) ($report['year'] ?? 0)));
    $slug = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', str_replace(' de ', ' ', $period)), '-');
    return 'Informe-cartera-' . ($slug !== '' ? $slug : (string) ($report['id'] ?? '')) . '.pdf';
  }

  /** @return array<string,mixed>|null */
  public function get(int $id): ?array
  {
    if ($id <= 0 || !(new SchemaInspector($this->db))->tableExists($this->table())) {
      return null;
    }
    $row = $this->db->getRow("SELECT * FROM `{$this->table()}` WHERE `id` = ? LIMIT 1", [$id]);
    return is_array($row) ? self::decode($row) : null;
  }

  /** @return list<array<string,mixed>> Informes recientes, el más nuevo primero (sin las tablas). */
  public function recent(int $limit = 24): array
  {
    if (!(new SchemaInspector($this->db))->tableExists($this->table())) {
      return [];
    }
    $rows = $this->db->getResults("SELECT * FROM `{$this->table()}` ORDER BY `id` DESC LIMIT " . max(1, min(100, $limit)));
    $files = null;
    return array_map(static function (array $row) use (&$files): array {
      $report = self::decode($row);
      $pdfUrl = '';
      if ($report['pdf_file'] !== '') {
        $files ??= StoredFileService::fromRuntime();
        $pdfUrl = $files->urlFor($report['pdf_file']);
      }
      return [
        'id' => $report['id'], 'periodo' => $report['data']['periodo'] ?? '', 'year' => $report['year'], 'month' => $report['month'],
        'totales' => $report['data']['totales'] ?? [], 'por' => $report['created_by_name'], 'creado' => date('d/m/Y H:i', $report['created_at']),
        'envios' => $report['sent'], 'url' => self::panelUrl($report['id']), 'pdf_url' => $pdfUrl,
      ];
    }, $rows);
  }

  /** @param array<string,mixed> $row @return array<string,mixed> */
  private static function decode(array $row): array
  {
    $data = json_decode((string) ($row['data_json'] ?? ''), true);
    $sent = json_decode((string) ($row['sent_json'] ?? ''), true);
    return [
      'id' => (int) $row['id'], 'year' => (int) $row['year'], 'month' => (int) $row['month'], 'body' => (string) $row['body'],
      'data' => is_array($data) ? $data : [], 'sent' => is_array($sent) ? $sent : [],
      'created_by' => (string) $row['created_by'], 'created_by_name' => (string) $row['created_by_name'],
      'created_by_cargo' => (string) $row['created_by_cargo'], 'created_at' => (int) $row['created_at'],
      'pdf_file' => (string) ($row['pdf_file'] ?? ''),
    ];
  }

  /**
   * Envía el informe a los funcionarios escogidos. Los correos llevan el PDF adjunto y el enlace firmado; el WhatsApp usa la
   * plantilla scm_informe_cartera_v1 con el PDF como documento del encabezado y botón de URL dinámica.
   *
   * @param list<int> $recipientIds _ID de jet_cct_funcionarios (activo = Si)
   * @param list<string> $channels email | whatsapp
   * @param array{employee_id:string,name:string} $actor
   * @return array{email:int,whatsapp:int,skipped:list<string>}
   */
  public function send(int $id, array $recipientIds, array $channels, array $actor): array
  {
    $report = $this->get($id) ?? throw new \DomainException('Informe no encontrado.');
    $channels = array_values(array_intersect(['email', 'whatsapp'], $channels));
    if ($channels === []) {
      throw new \DomainException('Escoge al menos un canal: correo o WhatsApp.');
    }
    $wanted = array_fill_keys(array_map('intval', $recipientIds), true);
    $people = array_values(array_filter(self::staff($this->db), static fn(array $person): bool => isset($wanted[(int) $person['id']])));
    if ($people === []) {
      throw new \DomainException('Escoge al menos un funcionario activo.');
    }
    // El PDF viaja adjunto en el correo y como documento del WhatsApp: sin PDF no se envía.
    $pdf = $this->pdf($report);
    $url = self::signedUrl($id);
    $totals = (array) ($report['data']['totales'] ?? []);
    $period = (string) ($report['data']['periodo'] ?? '');
    $sender = trim((string) ($actor['name'] ?? '')) ?: 'Cartera';
    $out = ['email' => 0, 'whatsapp' => 0, 'skipped' => []];
    $stamp = time();

    if (in_array('email', $channels, true)) {
      $emails = [];
      foreach ($people as $person) {
        if (filter_var($person['email'], FILTER_VALIDATE_EMAIL)) {
          $emails[strtolower($person['email'])] = strtolower($person['email']);
        } else {
          $out['skipped'][] = $person['name'] . ' (sin correo)';
        }
      }
      if ($emails !== []) {
        $subject = 'Informe de cartera · ' . $period;
        $body = '<p style="margin:0 0 14px;line-height:1.65;"><b>' . EmailTemplate::e($sender) . '</b> compartió el informe de cartera (ocupaciones y desocupaciones) de <b>' . EmailTemplate::e($period) . '</b>.</p>'
          . '<table role="presentation" style="border-collapse:collapse;margin:0 0 16px;">'
          . (isset($totals['ocupaciones']) ? self::emailRow('Ocupaciones', (string) $totals['ocupaciones']) : '')
          . self::emailRow('Desocupaciones realizadas', (string) ($totals['realizadas'] ?? 0))
          . self::emailRow('Pendientes por desocupar', (string) ($totals['pendientes'] ?? 0))
          . (isset($totals['proximas']) ? self::emailRow('Próximas salidas confirmadas (meses siguientes)', (string) $totals['proximas']) : '')
          . self::emailRow('Imprevistos', (string) ($totals['imprevistos'] ?? 0))
          . self::emailRow('Pendientes en copropiedad', (string) ($totals['con_copropiedad'] ?? 0))
          . '</table>'
          . '<p style="margin:0 0 6px;line-height:1.65;white-space:pre-line;">' . EmailTemplate::e(mb_substr($report['body'], 0, 1200, 'UTF-8')) . (mb_strlen($report['body'], 'UTF-8') > 1200 ? '…' : '') . '</p>'
          . '<p style="margin:12px 0 0;line-height:1.65;color:#475569;">El informe completo va adjunto en PDF (' . EmailTemplate::e($pdf['name']) . ').</p>'
          . '<p style="margin:16px 0 0;text-align:center;">' . EmailTemplate::buttons([['url' => $url, 'label' => 'Ver informe en línea']]) . '</p>';
        $out['email'] = (new EmailQueue($this->db))->enqueue(array_values($emails), $subject, EmailTemplate::render($subject, $body), [
          'source_module' => 'informe_desocupaciones',
          'internal_cc' => [],
          'destination_name' => 'Equipo interno',
          'payload' => ['attachments' => [['path' => $pdf['path'], 'name' => $pdf['name']]]],
          'dedupe_key' => 'informe_desocupaciones_' . $id . '_' . $stamp,
          'meta' => ['report_id' => $id, 'internal_action' => self::INTERNAL_ACTION],
        ]);
      }
    }

    if (in_array('whatsapp', $channels, true)) {
      $queue = new SmsQueue($this->db);
      foreach ($people as $person) {
        if ($person['phone'] === '') {
          $out['skipped'][] = $person['name'] . ' (sin celular)';
          continue;
        }
        $ok = $queue->enqueue($person['phone'], $person['name'], 'Informe de cartera de ' . $period . ': ' . $url, [
          'source_module' => 'informe_desocupaciones',
          'campaign_tag' => 'informe_desocupaciones',
          'categoria_mensaje' => 'informacion',
          'ticket_url' => $url,
          'button_url_mode' => 'dynamic_suffix',
          'dedupe_key' => 'informe_desocupaciones_ws_' . $id . '_' . $person['id'] . '_' . $stamp,
          'template_name' => self::WHATSAPP_TEMPLATE,
          'template_language' => 'es_CO',
          'template_components' => [
            ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => ['link' => $pdf['url'], 'filename' => $pdf['name']]]]],
            ['type' => 'body', 'parameters' => [
              ['type' => 'text', 'text' => $person['name']],
              ['type' => 'text', 'text' => $sender],
              ['type' => 'text', 'text' => $period],
              ['type' => 'text', 'text' => (string) ($totals['ocupaciones'] ?? 0)],
              ['type' => 'text', 'text' => (string) ($totals['realizadas'] ?? 0)],
              ['type' => 'text', 'text' => (string) ($totals['pendientes'] ?? 0)],
              ['type' => 'text', 'text' => (string) ($totals['imprevistos'] ?? 0)],
            ]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => SharedButtonUrl::suffix($url)]]],
          ],
        ]);
        if ($ok) {
          $out['whatsapp']++;
        } else {
          $out['skipped'][] = $person['name'] . ' (WhatsApp no encolado)';
        }
      }
    }

    if ($out['email'] + $out['whatsapp'] > 0) {
      $sent = $report['sent'];
      $sent[] = [
        'at' => date('d/m/Y H:i', $stamp), 'by' => $sender, 'channels' => $channels,
        'to' => array_map(static fn(array $person): string => $person['name'], $people),
      ];
      $this->db->update($this->table(), ['sent_json' => json_encode($sent, JSON_UNESCAPED_UNICODE)], ['id' => $id]);
    }
    return $out;
  }

  private static function emailRow(string $label, string $value): string
  {
    return '<tr><td style="padding:4px 14px 4px 0;color:#475569;">' . EmailTemplate::e($label) . '</td><td style="padding:4px 0;font-weight:700;">' . EmailTemplate::e($value) . '</td></tr>';
  }

  /**
   * Funcionarios activos (activo = Si) que pueden recibir el informe, con los sugeridos del evento interno marcados.
   * @return list<array{id:int,name:string,cargo:string,email:string,phone:string,suggested:bool}>
   */
  public static function staff(Database $db): array
  {
    $suggested = array_fill_keys(InternalNotificationRecipients::idsForAction($db, self::INTERNAL_ACTION), true);
    $out = [];
    foreach (FuncionarioOptions::activeFuncionarios($db, new SchemaInspector($db), 'primary', true) as $row) {
      $id = (int) ($row['id'] ?? 0);
      if ($id <= 0) continue;
      $out[] = [
        'id' => $id,
        'name' => trim((string) ($row['name'] ?? '')) ?: 'Funcionario #' . $id,
        'cargo' => trim((string) ($row['cargo'] ?? '')),
        'email' => strtolower(trim((string) ($row['email'] ?? ''))),
        'phone' => trim((string) ($row['phone'] ?? '')),
        'suggested' => isset($suggested[$id]),
      ];
    }
    usort($out, static fn(array $a, array $b): int => [!$a['suggested'], $a['name']] <=> [!$b['suggested'], $b['name']]);
    return $out;
  }

  public static function baseUrl(): string
  {
    return (defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') : '') . '/informe-desocupaciones.php';
  }

  /** Enlace para el panel (con sesión abre sin firma). */
  public static function panelUrl(int $id): string
  {
    return self::baseUrl() . '?numero=' . $id;
  }

  public static function signedUrl(int $id, ?int $expires = null): string
  {
    $expires = $expires !== null && $expires > time() ? $expires : time() + self::LINK_DAYS * 86400;
    return self::panelUrl($id) . '&expires=' . $expires . '&sig=' . rawurlencode(self::signature($id, $expires));
  }

  public static function signature(int $id, int $expires): string
  {
    return hash_hmac('sha256', 'informe-desocupaciones|' . $id . '|' . $expires, (string) SCM_APP_SECRET);
  }

  public static function signatureValid(int $id, int $expires, string $signature): bool
  {
    return $id > 0 && $expires > time() && trim($signature) !== '' && hash_equals(self::signature($id, $expires), trim($signature));
  }
}
