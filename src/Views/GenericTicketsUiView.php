<?php

namespace SCM\Views;

final class GenericTicketsUiView
{
  /** @var callable */
  private $parseTs;
  /** @var callable */
  private $formatDate;
  /** @var callable */
  private $formatDetailHtml;
  /** @var callable */
  private $buildHistoryItemButtons;
  /** @var callable */
  private $getRecordFieldMap;

  public function __construct(
    callable $parseTs,
    callable $formatDate,
    callable $formatDetailHtml,
    callable $buildHistoryItemButtons,
    callable $getRecordFieldMap
  ) {
    $this->parseTs = $parseTs;
    $this->formatDate = $formatDate;
    $this->formatDetailHtml = $formatDetailHtml;
    $this->buildHistoryItemButtons = $buildHistoryItemButtons;
    $this->getRecordFieldMap = $getRecordFieldMap;
  }

  /** @param array<int,array{url:string,label:string}> $buttons */
  public function renderCaseActionButtons(array $buttons): string
  {
    if (empty($buttons)) {
      return '';
    }
    $html = '<div class="scm-case-actions">';
    foreach ($buttons as $btn) {
      $url = (string) ($btn['url'] ?? '');
      $label = (string) ($btn['label'] ?? '');
      $cotizacionId = $this->cotizacionMantenimientoIdFromUrl($url);
      if ($cotizacionId !== '') {
        $html .= '<button type="button" class="scm-case-action-btn" data-scm-view-cotizacion-native data-cotizacion-id="' . esc_attr($cotizacionId) . '">' . esc_html($label !== '' ? $label : 'Ver cotización de mantenimiento') . '</button>';
      } elseif (strpos($url, 'revision-correctiva.php?') !== false) {
        $html .= '<button type="button" class="scm-case-action-btn" data-scm-open-iframe data-iframe-url="' . esc_url($url) . '" data-iframe-title="' . esc_attr($label !== '' ? $label : 'Revisión correctiva') . '">' . esc_html($label) . '</button>';
      } else {
        $html .= '<button type="button" class="scm-case-action-btn" data-scm-open-iframe data-iframe-url="' . esc_url($url) . '" data-iframe-title="' . esc_attr($label !== '' ? $label : 'Detalle') . '">' . esc_html($label) . '</button>';
      }
    }
    $html .= '</div>';
    return $html;
  }

  private function cotizacionMantenimientoIdFromUrl(string $url): string
  {
    $decoded = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($decoded === '' || (stripos($decoded, 'cotizacion-de-mantenimiento') === false && stripos($decoded, 'cotizacion-mantenimiento.php') === false)) {
      return '';
    }
    $query = (string) (parse_url($decoded, PHP_URL_QUERY) ?: '');
    $params = [];
    if ($query !== '') {
      parse_str($query, $params);
    }
    $id = trim((string) ($params['numero'] ?? $params['id_cotizacion'] ?? $params['id_cotizacion_mantenimiento'] ?? ''));
    if ($id === '' && preg_match('/[?&](?:numero|id_cotizacion|id_cotizacion_mantenimiento)=([^&#]+)/i', $decoded, $match)) {
      $id = rawurldecode((string) ($match[1] ?? ''));
    }
    $id = preg_replace('/\D+/', '', $id) ?? '';
    return $id;
  }

  /** @param array<int,array<string,mixed>>|mixed $items */
  public function renderHistorialBlock($items): string
  {
    static $historySeq = 0;
    $historySeq++;
    $historyListId = 'scm-history-list-generic-' . $historySeq;
    $list = \SCM\Support\TicketHistoryActivity::visible(is_array($items) ? $items : []);
    $html = '<section class="scm-case-history"><h4>Historial del caso</h4>';
    if (empty($list)) {
      return $html . '<p class="scm-case-history-empty">Sin historial registrado.</p></section>';
    }

    $perPage = 10;
    $totalItems = count($list);
    $totalPages = max(1, (int) ceil($totalItems / $perPage));

    $html .= '<div class="scm-case-history-list" id="' . esc_attr($historyListId) . '" data-current-page="1">';
    $index = 0;
    foreach ($list as $item) {
      if (!is_array($item)) {
        continue;
      }
      $index++;
      $page = (int) ceil($index / $perPage);
      $itemStyle = $page === 1 ? '' : ' style="display:none;"';

      $ts = (int) call_user_func($this->parseTs, $item['_scm_ts'] ?? $item['cct_created'] ?? $item['fecha'] ?? '');
      $date = $this->formatSpanishRecordDate($ts);
      $author = $this->recordAuthor($item);
      $detail = $this->recordDetail($item);
      if ($detail === '') {
        $detail = 'Sin detalle';
      }
      $detailHtml = (string) call_user_func($this->formatDetailHtml, $detail);
      $itemButtons = (array) call_user_func($this->buildHistoryItemButtons, $item);
      $itemType = 'reply';
      if (stripos($detail, 'nota interna') !== false || stripos($detail, 'nota privada') !== false) {
        $itemType = 'note';
      } elseif (stripos($detail, 'seguimiento') !== false) {
        $itemType = 'followup';
      }

      $html .= '<article class="scm-case-history-item scm-case-record-card" data-history-type="' . esc_attr($itemType) . '" data-timestamp="' . esc_attr((string) $ts) . '" data-page="' . esc_attr((string) $page) . '"' . $itemStyle . '>';
      $html .= '<div class="scm-case-record-head"><div class="scm-case-record-title"><span class="scm-case-record-user-icon" aria-hidden="true"></span><strong>' . esc_html($author) . '</strong></div>';
      if (!empty($itemButtons)) {
        $html .= $this->renderCaseActionButtons($itemButtons);
      }
      $html .= '</div>';
      $html .= '<div class="scm-case-history-detail scm-case-record-detail">' . $detailHtml . '</div>';
      $html .= $this->renderHistoryImages([$item['imagenes'] ?? '', $item['imagen'] ?? '', $item['evidencia'] ?? '']);
      $html .= $this->renderHistoryDocuments($item['archivos'] ?? '');
      $html .= '<div class="scm-case-record-date"><span class="scm-case-record-date-icon" aria-hidden="true"></span><strong>' . esc_html($date) . '</strong></div>';
      $html .= '</article>';
    }
    $html .= '</div>';

    if ($totalPages > 1) {
      $firstEnd = min($perPage, $totalItems);
      $html .= '<div class="scm-history-pagination">';
      $html .= '<button type="button" class="scm-history-page-btn" data-target="' . esc_attr($historyListId) . '" data-dir="prev" disabled>&lsaquo; Anterior</button>';
      $html .= '<span class="scm-history-page-status" data-target="' . esc_attr($historyListId) . '" data-total="' . esc_attr((string) $totalItems) . '" data-per-page="' . esc_attr((string) $perPage) . '">Mostrando 1-' . esc_html((string) $firstEnd) . ' de ' . esc_html((string) $totalItems) . ' | Pagina 1 de ' . esc_html((string) $totalPages) . '</span>';
      $html .= '<button type="button" class="scm-history-page-btn" data-target="' . esc_attr($historyListId) . '" data-dir="next">Siguiente &rsaquo;</button>';
      $html .= '</div>';
    }

    return $html . '</section>';
  }

  /** @param array<int,array<string,mixed>> $items */
  public function renderRecordSection(string $title, array $items, string $sectionId = '', array $visibleFields = []): string
  {
    static $recordSectionSeq = 0;
    $recordSectionSeq++;
    $listId = 'scm-record-list-' . $recordSectionSeq;
    $sectionAttr = $sectionId !== '' ? ' id="' . esc_attr($sectionId) . '"' : '';
    $showButtons = $this->recordSectionShowsButtons($title);
    $html = '<section class="scm-case-history"' . $sectionAttr . '><h4>' . esc_html($title) . '</h4>';
    if (empty($items)) {
      return $html . '<p class="scm-case-history-empty">Sin registros.</p></section>';
    }

    $perPage = 10;
    $totalItems = count($items);
    $totalPages = max(1, (int) ceil($totalItems / $perPage));

    $html .= '<div class="scm-case-history-list" id="' . esc_attr($listId) . '" data-current-page="1">';
    $index = 0;
    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }
      $index++;
      $page = (int) ceil($index / $perPage);
      $itemStyle = $page === 1 ? '' : ' style="display:none;"';
      $ts = (int) call_user_func($this->parseTs, $item['fecha'] ?? $item['cct_created'] ?? '');
      $date = $this->formatSpanishRecordDate($ts);
      $author = $this->recordAuthor($item);
      $detail = $this->recordDetail($item);
      if ($detail === '') {
        $detail = 'Sin detalle';
      }
      $itemButtons = $showButtons ? (array) call_user_func($this->buildHistoryItemButtons, $item) : [];
      $secType = 'reply';
      if (stripos($title, 'nota') !== false) {
        $secType = 'note';
      } elseif (stripos($title, 'seguimiento') !== false) {
        $secType = 'followup';
      }
      $html .= '<article class="scm-case-history-item scm-case-record-card" data-history-type="' . esc_attr($secType) . '" data-timestamp="' . esc_attr((string) $ts) . '" data-page="' . esc_attr((string) $page) . '"' . $itemStyle . '>';
      $html .= '<div class="scm-case-record-head"><div class="scm-case-record-title"><span class="scm-case-record-user-icon" aria-hidden="true"></span><strong>' . esc_html($author) . '</strong></div>';
      if (!empty($itemButtons)) {
        $html .= $this->renderCaseActionButtons($itemButtons);
      }
      $html .= '</div>';
      $html .= '<div class="scm-case-history-detail scm-case-record-detail">' . (string) call_user_func($this->formatDetailHtml, $detail) . '</div>';
      $html .= $this->renderRecordItemFields($item, $visibleFields);
      $html .= $this->renderHistoryImages([$item['imagenes'] ?? '', $item['evidencia'] ?? '', $item['imagen'] ?? '']);
      $html .= $this->renderHistoryDocuments($item['archivos'] ?? '');
      $html .= '<div class="scm-case-record-date"><span class="scm-case-record-date-icon" aria-hidden="true"></span><strong>' . esc_html($date) . '</strong></div>';
      $html .= '</article>';
    }
    $html .= '</div>';

    if ($totalPages > 1) {
      $firstEnd = min($perPage, $totalItems);
      $html .= '<div class="scm-history-pagination">';
      $html .= '<button type="button" class="scm-history-page-btn" data-target="' . esc_attr($listId) . '" data-dir="prev" disabled>&lsaquo; Anterior</button>';
      $html .= '<span class="scm-history-page-status" data-target="' . esc_attr($listId) . '" data-total="' . esc_attr((string) $totalItems) . '" data-per-page="' . esc_attr((string) $perPage) . '">Mostrando 1-' . esc_html((string) $firstEnd) . ' de ' . esc_html((string) $totalItems) . ' | Pagina 1 de ' . esc_html((string) $totalPages) . '</span>';
      $html .= '<button type="button" class="scm-history-page-btn" data-target="' . esc_attr($listId) . '" data-dir="next">Siguiente &rsaquo;</button>';
      $html .= '</div>';
    }

    return $html . '</section>';
  }

  private function recordSectionShowsButtons(string $title): bool
  {
    return false;
  }

  private function renderHistoryImages($raw): string
  {
    $urls = $this->extractAttachmentUrls($raw);
    if (empty($urls)) {
      return '';
    }

    $html = '<div class="scm-case-history-img">';
    foreach ($urls as $url) {
      $html .= '<button type="button" class="scm-case-attachment-image-btn" data-scm-open-iframe data-iframe-url="' . esc_url($url) . '" data-iframe-title="Imagen adjunta" style="background:none;border:0;padding:0;margin:0;cursor:zoom-in;">'
        . '<img src="' . esc_url($url) . '" alt="Imagen adjunta" class="scm-record-img" loading="lazy" style="max-width:100%;max-height:220px;border-radius:4px;margin-top:6px;">'
        . '</button>';
    }
    return $html . '</div>';
  }

  private function renderHistoryDocuments($raw): string
  {
    $docs = $this->extractHistoryDocuments($raw);
    if (empty($docs)) {
      return '';
    }

    $html = '<div class="scm-case-history-docs">';
    foreach ($docs as $doc) {
      $label = trim((string) ($doc['nombre_archivo'] ?? ''));
      $url = $this->normalizeHistoryAttachmentUrl(trim((string) ($doc['archivo'] ?? $doc['media_archivo'] ?? '')));
      if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        continue;
      }
      if ($label === '') {
        $label = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'Ver documento';
      }
      $html .= '<button type="button" class="scm-case-action-btn" data-scm-open-iframe data-iframe-url="' . esc_url($url) . '" data-iframe-title="' . esc_attr($label) . '">' . esc_html($label) . '</button>';
    }
    return $html . '</div>';
  }

  /** @return array<int,string> */
  private function extractAttachmentUrls($raw): array
  {
    if (is_array($raw)) {
      $items = [];
      foreach ($raw as $entry) {
        if (is_array($entry)) {
          $items[] = $entry;
          continue;
        }
        $value = trim((string) $entry);
        if ($value === '') {
          continue;
        }
        if (preg_match('/^[aObis]:/', $value)) {
          $decoded = @unserialize($value, ['allowed_classes' => false]);
          if (is_array($decoded)) {
            $items = array_merge($items, $decoded);
            continue;
          }
        } else {
          $decoded = json_decode($value, true);
          if (is_array($decoded)) {
            $items = array_merge($items, $decoded);
            continue;
          }
        }
        $items[] = $value;
      }
    } else {
      $value = trim((string) $raw);
      if ($value === '') {
        return [];
      }
      $items = [$value];
      if (preg_match('/^[aObis]:/', $value)) {
        $decoded = @unserialize($value, ['allowed_classes' => false]);
        if (is_array($decoded)) {
          $items = $decoded;
        }
      } else {
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
          $items = $decoded;
        }
      }
    }

    $out = [];
    foreach ($items as $item) {
      $url = is_array($item) ? trim((string) ($item['url'] ?? $item['imagenes'] ?? $item['imagen'] ?? $item['evidencia'] ?? $item['archivo'] ?? $item['media_archivo'] ?? '')) : trim((string) $item);
      $url = $this->normalizeHistoryAttachmentUrl($url);
      if ($url !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
        $out[] = $url;
      }
    }
    return array_values(array_unique($out));
  }

  private function normalizeHistoryAttachmentUrl(string $url): string
  {
    $url = trim($url);
    if ($url === '') {
      return '';
    }

    if (preg_match('/^\d+$/', $url) && function_exists('wp_get_attachment_url')) {
      $attachmentUrl = (string) wp_get_attachment_url((int) $url);
      if ($attachmentUrl !== '' && filter_var($attachmentUrl, FILTER_VALIDATE_URL)) {
        return $attachmentUrl;
      }
    }
    if (preg_match('/^\d+$/', $url)) {
      $attachmentUrl = $this->resolveHistoryAttachmentUrlFromId((int) $url);
      if ($attachmentUrl !== '') {
        return $attachmentUrl;
      }
    }

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
      if (strpos($url, 'file.php?') === 0 || strpos($url, 'legacy-file.php?') === 0) {
        return rtrim((string) SCM_BASE_URL, '/') . '/' . $url;
      }
      if (strpos($url, '/file.php?') === 0 || strpos($url, '/legacy-file.php?') === 0) {
        return rtrim((string) SCM_BASE_URL, '/') . $url;
      }

      $fileName = basename((string) parse_url($url, PHP_URL_PATH));
      if ($this->isSafeLegacyAttachmentName($fileName)) {
        return rtrim((string) SCM_BASE_URL, '/') . '/legacy-file.php?n=' . rawurlencode($fileName);
      }

      return $url;
    }

    return $url;
  }

  private function resolveHistoryAttachmentUrlFromId(int $attachmentId): string
  {
    if ($attachmentId <= 0) {
      return '';
    }

    global $wpdb;
    if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
      return '';
    }

    try {
      $postsTable = (string) ($wpdb->posts ?? (($wpdb->prefix ?? 'wp_') . 'posts'));
      $url = trim((string) $wpdb->get_var($wpdb->prepare(
        "SELECT `guid` FROM `{$postsTable}` WHERE `ID` = %d AND TRIM(COALESCE(`guid`, '')) <> '' LIMIT 1",
        $attachmentId
      )));
      return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
    } catch (\Throwable $e) {
      return '';
    }
  }

  private function isSafeLegacyAttachmentName(string $fileName): bool
  {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/', $fileName)) {
      return false;
    }

    $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
    return in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx'], true);
  }

  /** @return array<int,array{nombre_archivo:string,archivo:string,media_archivo:string}> */
  private function extractHistoryDocuments($raw): array
  {
    $value = trim((string) $raw);
    if ($value === '') {
      return [];
    }
    $decoded = preg_match('/^[aObis]:/', $value) ? @unserialize($value, ['allowed_classes' => false]) : null;
    if (!is_array($decoded)) {
      $url = $this->normalizeHistoryAttachmentUrl($value);
      return filter_var($url, FILTER_VALIDATE_URL) ? [['nombre_archivo' => '', 'media_archivo' => $url, 'archivo' => $url]] : [];
    }

    $out = [];
    foreach ($decoded as $doc) {
      if (!is_array($doc)) {
        continue;
      }
      $url = $this->normalizeHistoryAttachmentUrl(trim((string) ($doc['archivo'] ?? $doc['media_archivo'] ?? '')));
      if ($url === '') {
        continue;
      }
      $out[] = [
        'nombre_archivo' => trim((string) ($doc['nombre_archivo'] ?? '')),
        'media_archivo' => $url,
        'archivo' => $url,
      ];
    }
    return $out;
  }

  /** @param array<string,mixed> $item @param array<string,string> $visibleFields */
  public function renderRecordItemFields(array $item, array $visibleFields): string
  {
    if (empty($visibleFields)) {
      return '';
    }
    $lines = '';
    foreach ($visibleFields as $field => $label) {
      $raw = $item[$field] ?? '';
      if (is_array($raw)) {
        continue;
      }
      $text = trim((string) $raw);
      if ($text === '') {
        continue;
      }
      if ($field === 'fecha' || $field === 'cct_created' || $field === 'cct_modified') {
        $ts = (int) call_user_func($this->parseTs, $text);
        if ($ts > 0) {
          $text = (string) call_user_func($this->formatDate, $ts);
        }
      }
      if ($field === 'evidencia' || $field === 'imagen' || $field === 'imagenes') {
        $url = $this->normalizeHistoryAttachmentUrl($text);
        if (filter_var($url, FILTER_VALIDATE_URL)) {
          $lines .= '<p><strong>' . esc_html((string) $label) . ':</strong></p>'
            . '<p><button type="button" class="scm-case-attachment-image-btn" data-scm-open-iframe data-iframe-url="' . esc_url($url) . '" data-iframe-title="' . esc_attr((string) $label) . '" style="background:none;border:0;padding:0;margin:0;cursor:zoom-in;">'
            . '<img src="' . esc_url($url) . '" alt="' . esc_attr((string) $label) . '" class="scm-record-img" loading="lazy" style="max-width:100%;max-height:220px;border-radius:4px;margin-top:4px;">'
            . '</button></p>';
          continue;
        }
      }
      $lines .= '<p><strong>' . esc_html((string) $label) . ':</strong> ' . esc_html($text) . '</p>';
    }
    return $lines === '' ? '' : '<div class="scm-case-history-detail">' . $lines . '</div>';
  }

  /** @param array<string,mixed> $item */
  private function recordAuthor(array $item): string
  {
    $author = trim((string) ($item['nombre'] ?? $item['funcionario'] ?? ''));
    if ($author !== '') {
      return $author;
    }
    $authorId = trim((string) ($item['id_empleado'] ?? $item['cct_author_id'] ?? ''));
    return $authorId !== '' ? ('Usuario #' . $authorId) : 'Registro';
  }

  /** @param array<string,mixed> $item */
  private function recordDetail(array $item): string
  {
    $type = trim((string) ($item['tipo_reporte'] ?? ''));
    $detail = trim((string) ($item['observacion'] ?? $item['respuesta'] ?? $item['descripcion'] ?? ''));
    if ($type !== '' && stripos($detail, $type) === false) {
      return '<strong>' . esc_html($type) . ':</strong> ' . esc_html($detail !== '' ? $detail : 'Sin detalle');
    }
    return $detail;
  }

  private function formatSpanishRecordDate(int $ts): string
  {
    if ($ts <= 0) {
      return '-';
    }
    $days = ['domingo', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado'];
    $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return $days[(int) date('w', $ts)] . ', ' . (int) date('j', $ts) . '-' . $months[(int) date('n', $ts)] . '-' . date('Y', $ts);
  }

  /** @param array<string,mixed> $record */
  public function renderSingleRecordSection(string $title, array $record, string $sectionId = ''): string
  {
    if (strtolower(trim($title)) === 'contrato') {
      return $this->renderContractRecordSection($record, $sectionId);
    }

    $sectionAttr = $sectionId !== '' ? ' id="' . esc_attr($sectionId) . '"' : '';
    $html = '<section class="scm-case-history"' . $sectionAttr . '><h4>' . esc_html($title) . '</h4>';
    if (empty($record)) {
      return $html . '<p class="scm-case-history-empty">Sin datos.</p></section>';
    }
    $fieldMap = (array) call_user_func($this->getRecordFieldMap, $title);
    $details = '';
    $printed = [];
    foreach ($fieldMap as $key => $label) {
      if (!array_key_exists($key, $record)) {
        continue;
      }
      $raw = $record[$key];
      if (is_array($raw)) {
        continue;
      }
      $text = trim((string) $raw);
      if ($text === '') {
        continue;
      }
      $printed[$key] = true;
      $details .= '<p><strong>' . esc_html((string) $label) . ':</strong> ' . esc_html($text) . '</p>';
    }
    if ($details === '') {
      foreach ($record as $key => $value) {
        if ((string) $key === '_ID' || strpos((string) $key, '_scm_') === 0 || isset($printed[(string) $key]) || is_array($value)) {
          continue;
        }
        $text = trim((string) $value);
        if ($text === '') {
          continue;
        }
        $details .= '<p><strong>' . esc_html((string) $key) . ':</strong> ' . esc_html($text) . '</p>';
      }
    }
    $html .= '<article class="scm-case-history-item"><div class="scm-case-history-detail">' . $details . '</div>';
    $baseButtons = (array) call_user_func($this->buildHistoryItemButtons, $record);
    if (in_array(strtolower(trim($title)), ['contrato', 'inmueble'], true)) {
      $baseButtons = $this->withoutInmuebleWebButtons($baseButtons);
    }
    $extraButtons = $this->singleRecordExtraButtons($title, $record);
    $itemButtons = strtolower(trim($title)) === 'inmueble'
      ? $this->mergeCaseActionButtons($extraButtons, $baseButtons)
      : $this->mergeCaseActionButtons($baseButtons, $extraButtons);
    if (!empty($itemButtons)) {
      $html .= $this->renderCaseActionButtons($itemButtons);
    }
    return $html . '</article></section>';
  }

  /** @param array<string,mixed> $record */
  private function renderContractRecordSection(array $record, string $sectionId = ''): string
  {
    $sectionAttr = $sectionId !== '' ? ' id="' . esc_attr($sectionId) . '"' : '';
    $html = '<section class="scm-case-history scm-contract-detail"' . $sectionAttr . '><h4>Contrato</h4>';
    if (empty($record)) {
      return $html . '<p class="scm-case-history-empty">Sin datos.</p></section>';
    }

    $contractId = $this->firstNonEmptyRecordValue($record, ['contrato', 'id_contrato', '_ID']);
    $propertyWeb = $this->firstNonEmptyRecordValue($record, ['codigo_inmueble_web', 'id_inmueble', 'inmueble', 'codigo']);
    $propertySimi = $this->firstNonEmptyRecordValue($record, ['inmueble', 'codigo']);
    $status = $this->firstNonEmptyRecordValue($record, ['estado', 'estado_contrato']);
    $photoUrl = $this->contractRecordUrl($this->firstNonEmptyRecordValue($record, ['registro_fotografico', 'registro_fotos', 'carpeta_drive', 'google_drive']));

    $baseButtons = $this->withoutContractRecordLeaseMandateButtons(
      $this->withoutInmuebleWebButtons((array) call_user_func($this->buildHistoryItemButtons, $record)),
      $record,
    );
    $itemButtons = $this->mergeCaseActionButtons($baseButtons, $this->singleRecordExtraButtons('Contrato', $record));
    if ($photoUrl !== '') {
      $itemButtons = $this->mergeCaseActionButtons($itemButtons, [['url' => $photoUrl, 'label' => 'Ver registro fotografico']]);
    }

    $html .= '<div class="scm-contract-card">';
    $html .= '<header class="scm-contract-head">';
    $html .= '<div class="scm-contract-title"><span class="material-symbols-outlined">description</span><div><strong>Contrato de Arrendamiento</strong><small>' . esc_html($this->contractMetaLine($propertyWeb, $propertySimi)) . '</small></div></div>';
    $html .= '<div class="scm-contract-badges">';
    if ($contractId !== '') {
      $html .= '<span class="scm-contract-code">#' . esc_html(ltrim($contractId, '#')) . '</span>';
    }
    if ($status !== '') {
      $html .= '<span class="scm-contract-status">' . esc_html($status) . '</span>';
    }
    $html .= '</div></header>';

    $html .= '<div class="scm-contract-parties">';
    $coOwners = \SCM\Modules\LeaseContracts\LeaseContractsView::coOwnersLabel($record);
    $html .= $this->renderContractPartyCard('Propietario', $coOwners !== '' ? 'Titular · ' . $coOwners : 'Titular', $record, ['propietario', 'nombre_propietario'], ['correo_propietario', 'email_propietario'], ['celular_propietario', 'telefono_propietario']);
    // Copropietarios del contrato (propietario_N…), con su participación.
    for ($i = 2; $coOwners !== '' && $i <= min(\SCM\Modules\LeaseContracts\ContractCoOwners::CONTRACT_MAX, (int) ($record['propietarios'] ?? 1)); $i++) {
      if (trim((string) ($record['propietario_' . $i] ?? '')) === '') {
        continue;
      }
      $share = trim((string) ($record['porcentaje_' . $i] ?? ''));
      $html .= $this->renderContractPartyCard('Copropietario ' . $i, 'Copropietario' . ($share !== '' ? ' · ' . str_replace('.', ',', $share) . ' %' : ''), $record, ['propietario_' . $i], ['correo_propietario_' . $i], ['celular_propietario_' . $i]);
    }
    $html .= $this->renderContractPartyCard('Arrendatario', 'Activo', $record, ['arrendatario', 'nombre_arrendatario'], ['correo_arrendatario', 'email_arrendatario'], ['celular_arrendatario', 'telefono_arrendatario']);
    $html .= '</div>';

    $html .= '<div class="scm-contract-block"><h5><span class="material-symbols-outlined">paid</span> Condiciones economicas & aseguramiento</h5><div class="scm-contract-metrics">';
    $html .= $this->renderContractMetric('Canon mensual', $this->formatContractMoney($this->firstNonEmptyRecordValue($record, ['valor_canon', 'canon', 'canon_arrendamiento'])), '');
    $html .= $this->renderContractMetric('Administracion', $this->formatContractMoney($this->firstNonEmptyRecordValue($record, ['valor_administracion', 'administracion', 'precio_admin'])), '');
    $html .= $this->renderContractMetric('Tasa admin', $this->formatContractPercent($this->firstNonEmptyRecordValue($record, ['tasa_administracion', 'porcentaje_incremento_admin'])), '');
    $html .= $this->renderContractMetric('Derechos inmob.', $this->formatContractPercent($this->firstNonEmptyRecordValue($record, ['derechos_inmobiliarios'])), '');
    $html .= $this->renderContractMetric('Aseguradora', $this->contractDisplayValue($this->firstNonEmptyRecordValue($record, ['aseguradora'])), $this->firstNonEmptyRecordValue($record, ['numero_solicitud']) !== '' ? ('Sol. ' . $this->firstNonEmptyRecordValue($record, ['numero_solicitud'])) : '');
    $html .= '</div></div>';

    $actions = $this->renderContractActionButtons($itemButtons);
    if ($actions !== '') {
      $html .= '<div class="scm-contract-block"><h5>Acceso directo a documentos & expedientes</h5>' . $actions . '</div>';
    }

    $html .= '<footer class="scm-contract-foot"><span>Contrato auditado y firmado digitalmente</span></footer>';
    return $html . '</div></section>';
  }

  private function contractMetaLine(string $propertyWeb, string $propertySimi): string
  {
    $parts = [];
    if ($propertyWeb !== '') {
      $parts[] = 'Codigo inmueble Web: ' . $propertyWeb;
    }
    if ($propertySimi !== '') {
      $parts[] = 'Inmueble SIMI: ' . $propertySimi;
    }
    return $parts !== [] ? implode(' · ', $parts) : 'Control inmobiliario';
  }

  private function contractDisplayValue(string $value): string
  {
    return $value !== '' ? $value : '-';
  }

  private function contractRecordUrl(string $value): string
  {
    $value = trim($value);
    return filter_var($value, FILTER_VALIDATE_URL) ? $value : '';
  }

  /** @param array<string,mixed> $record @param array<int,string> $nameKeys @param array<int,string> $emailKeys @param array<int,string> $phoneKeys */
  private function renderContractPartyCard(string $role, string $badge, array $record, array $nameKeys, array $emailKeys, array $phoneKeys): string
  {
    $name = $this->contractDisplayValue($this->firstNonEmptyRecordValue($record, $nameKeys));
    $email = $this->contractDisplayValue($this->firstNonEmptyRecordValue($record, $emailKeys));
    $phone = $this->contractDisplayValue($this->firstNonEmptyRecordValue($record, $phoneKeys));
    return '<article class="scm-contract-party"><div class="scm-contract-party-head"><span>' . esc_html($role) . '</span><b>' . esc_html($badge) . '</b></div><strong>' . esc_html($name) . '</strong><small>Correo: ' . esc_html($email) . '</small><small>Tel: ' . esc_html($phone) . '</small></article>';
  }

  private function renderContractMetric(string $label, string $value, string $help): string
  {
    return '<div class="scm-contract-metric"><span>' . esc_html($label) . '</span><strong>' . esc_html($this->contractDisplayValue($value)) . '</strong>' . ($help !== '' ? '<small>' . esc_html($help) . '</small>' : '') . '</div>';
  }

  private function renderContractTraceChip(string $label, string $value): string
  {
    if ($value === '') {
      return '';
    }
    return '<span class="scm-contract-trace-chip">' . esc_html($label) . ': <strong>#' . esc_html(ltrim($value, '#')) . '</strong></span>';
  }

  private function formatContractMoney(string $value): string
  {
    $value = trim($value);
    if ($value === '') {
      return '';
    }
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if ($digits === '') {
      return $value;
    }
    return '$' . number_format((int) $digits, 0, ',', '.');
  }

  private function formatContractPercent(string $value): string
  {
    $value = trim($value);
    if ($value === '') {
      return '';
    }
    return strpos($value, '%') !== false ? $value : rtrim($value, ' ') . '%';
  }

  /** @param array<int,array{url:string,label:string}> $buttons */
  private function renderContractActionButtons(array $buttons): string
  {
    if (empty($buttons)) {
      return '';
    }

    $html = '<div class="scm-contract-actions-grid">';
    foreach ($buttons as $btn) {
      $url = (string) ($btn['url'] ?? '');
      $label = (string) ($btn['label'] ?? '');
      if ($url === '' || $label === '') {
        continue;
      }
      $isPrimary = strtolower(trim($label)) === 'ver inmueble en web';
      $openNewTab = in_array(strtolower(trim($label)), ['ver inmueble en web', 'abrir carpeta google drive', 'ver registro fotografico'], true);
      if ($openNewTab) {
        $html .= '<a class="scm-contract-action' . ($isPrimary ? ' is-primary' : '') . '" href="' . esc_url($url) . '" target="_blank" rel="noopener"><span>' . esc_html($label) . '</span><span class="material-symbols-outlined">open_in_new</span></a>';
        continue;
      }
      $html .= '<button type="button" class="scm-contract-action" data-scm-open-iframe data-iframe-url="' . esc_url($url) . '" data-iframe-title="' . esc_attr($label) . '"><span>' . esc_html($label) . '</span><span class="material-symbols-outlined">arrow_forward</span></button>';
    }
    return $html . '</div>';
  }

  /**
   * @param array<string,mixed> $record
   * @return array<int,array{url:string,label:string}>
   */
  private function singleRecordExtraButtons(string $title, array $record): array
  {
    $key = strtolower(trim($title));
    $buttons = [];

    if (in_array($key, ['contrato', 'inmueble'], true)) {
      $webId = $this->firstNonEmptyRecordValue($record, ['codigo_inmueble_web', 'codigo', 'id_inmueble']);
      if ($webId !== '') {
        $buttons[] = [
          'url' => 'https://sucasainmobiliaria.com.co/inmuebles/inmueble-' . rawurlencode($webId),
          'label' => 'Ver inmueble en web',
        ];
      }
    }

    return $buttons;
  }

  /**
   * @param array<string,mixed> $record
   * @param array<int,string> $keys
   */
  private function firstNonEmptyRecordValue(array $record, array $keys): string
  {
    foreach ($keys as $key) {
      $value = trim((string) ($record[$key] ?? ''));
      if ($value !== '' && $value !== '-' && $value !== '0') {
        return $value;
      }
    }
    return '';
  }

  /**
   * @param array<int,array<string,mixed>> $buttons
   * @return array<int,array<string,mixed>>
   */
  private function withoutInmuebleWebButtons(array $buttons): array
  {
    return array_values(array_filter($buttons, static function ($button): bool {
      $label = strtolower(trim((string) ($button['label'] ?? '')));
      $url = strtolower(trim((string) ($button['url'] ?? '')));
      if (in_array($label, ['ver inmueble', 'ver inmueble en web'], true)) {
        return false;
      }
      return strpos($url, 'sucasainmobiliaria.com.co/inmueble/') === false
        && strpos($url, 'sucasainmobiliaria.com.co/inmuebles/inmueble/') === false
        && strpos($url, 'sucasainmobiliaria.com.co/inmuebles/inmueble-') === false;
    }));
  }

  /**
   * @param array<int,array<string,mixed>> $buttons
   * @param array<string,mixed> $record
   * @return array<int,array<string,mixed>>
   */
  private function withoutContractRecordLeaseMandateButtons(array $buttons, array $record): array
  {
    $mandateId = $this->firstNonEmptyRecordValue($record, ['id_contrato_mandato']);
    $leaseIds = array_filter([
      $this->firstNonEmptyRecordValue($record, ['contrato']),
      $this->firstNonEmptyRecordValue($record, ['id_contrato']),
    ], static function (string $value): bool {
      return $value !== '';
    });

    return array_values(array_filter($buttons, static function ($button) use ($leaseIds, $mandateId): bool {
      $label = strtolower(trim((string) ($button['label'] ?? '')));
      if ($label !== 'ver contrato de mandato') {
        return true;
      }

      $query = (string) (parse_url((string) ($button['url'] ?? ''), PHP_URL_QUERY) ?: '');
      $params = [];
      if ($query !== '') {
        parse_str($query, $params);
      }
      $number = trim((string) ($params['numero'] ?? ''));
      if ($number === '') {
        return true;
      }
      if ($mandateId !== '' && $number === $mandateId) {
        return true;
      }
      return !in_array($number, $leaseIds, true);
    }));
  }

  /**
   * @param array<int,array<string,mixed>> $primary
   * @param array<int,array<string,mixed>> $extra
   * @return array<int,array{url:string,label:string}>
   */
  private function mergeCaseActionButtons(array $primary, array $extra): array
  {
    $out = [];
    $seenUrls = [];
    $seenPairs = [];
    foreach (array_merge($primary, $extra) as $button) {
      $url = trim((string) ($button['url'] ?? ''));
      $label = trim((string) ($button['label'] ?? ''));
      if ($url === '' || $label === '') {
        continue;
      }
      $urlKey = $this->caseActionButtonUrlKey($url);
      $pairKey = strtolower($label . '|' . $urlKey);
      if (isset($seenUrls[$urlKey]) || isset($seenPairs[$pairKey])) {
        continue;
      }
      $seenUrls[$urlKey] = true;
      $seenPairs[$pairKey] = true;
      $out[] = ['url' => esc_url_raw($url), 'label' => $label];
    }
    return $out;
  }

  private function caseActionButtonUrlKey(string $url): string
  {
    $decoded = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parts = parse_url($decoded);
    if (!is_array($parts)) {
      return strtolower($decoded);
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = rtrim((string) ($parts['path'] ?? ''), '/');
    $query = (string) ($parts['query'] ?? '');
    if ($query !== '') {
      parse_str($query, $params);
      ksort($params);
      $query = http_build_query($params);
    }

    return strtolower($scheme . '://' . $host . $path . ($query !== '' ? '?' . $query : ''));
  }

  public function renderGenericFilterForm(string $tabKey, string $prefix, array $p, bool $showTema = false, array $temaOpts = [], array $filterOptions = [], string $baseTabKey = '', string $lockedStatusLabel = ''): string
  {
    $baseTabKey = $baseTabKey !== '' ? $baseTabKey : $tabKey;
    $lockedStatusLabel = trim($lockedStatusLabel);
    $svgSearch = '<svg width="13" height="13" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M9 3a6 6 0 100 12A6 6 0 009 3zM1 9a8 8 0 1114.32 4.906l3.387 3.387a1 1 0 01-1.414 1.414l-3.387-3.387A8 8 0 011 9z" clip-rule="evenodd"/></svg>';
    $svgClear = '<svg width="13" height="13" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>';
    ob_start();
?>
    <div class="scm-filter-card card">
      <h3>Filtros</h3>
      <form id="scm-form-<?php echo esc_attr($tabKey); ?>" autocomplete="off">
        <input type="hidden" id="<?php echo esc_attr($prefix); ?>page" name="<?php echo esc_attr($prefix); ?>page" value="<?php echo esc_attr((string) ($p['fPage'] ?? 1)); ?>">
        <?php if ($tabKey === 'mis_tickets'): ?><input type="hidden" name="scm_my_bucket" value="<?php echo esc_attr((string) ($p['_scmStatusBucket'] ?? 'active')); ?>"><input type="hidden" name="scm_my_categoria" value="<?php echo esc_attr((string) ($p['_scmMyCategory'] ?? 'mantenimiento')); ?>"><?php endif; ?>
        <div class="scm-grid">
          <?php if ($showTema): ?>
            <div class="scm-field"<?php if ($tabKey === 'mis_tickets'): ?> data-my-tickets-tema<?php if (($p['_scmMyCategory'] ?? '') !== 'todos'): ?> style="display:none"<?php endif; ?><?php endif; ?>><label for="<?php echo esc_attr($prefix); ?>tema">Tema</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>tema" name="<?php echo esc_attr($prefix); ?>tema">
                <option value="">Todos los temas</option><?php foreach ($temaOpts as $t): ?><option value="<?php echo esc_attr($t); ?>" <?php selected(strtolower((string) ($p['fTema'] ?? '')), strtolower($t)); ?>><?php echo esc_html($t); ?></option><?php endforeach; ?>
              </select></div>
          <?php endif; ?>
          <?php if (($baseTabKey !== '' ? $baseTabKey : $tabKey) === 'servicios_publicos'): $tipoSp = (string) ($p['fTipoServicioPublico'] ?? ''); ?>
            <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>tipo_servicio_publico">Tipo de caso</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>tipo_servicio_publico" name="<?php echo esc_attr($prefix); ?>tipo_servicio_publico">
                <option value="">Todos</option>
                <option value="normal" <?php selected($tipoSp, 'normal'); ?>>Solicitudes normales</option>
                <option value="critico" <?php selected($tipoSp, 'critico'); ?>>Críticos (72 h)</option>
              </select></div>
          <?php endif; ?>
          <?php /* "Mis casos" usa un formulario reducido: sin Vista, Funcionario, Asunto, Ordenar por, Atraso, Sin actualizar ni Tuvo seguimiento. */ $myCasesForm = $tabKey === 'mis_tickets'; ?>
          <?php if ($myCasesForm): ?>
          <?php elseif ($lockedStatusLabel !== ''): ?>
            <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>estado_bloqueado">Vista</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>estado_bloqueado" type="text" value="<?php echo esc_attr($lockedStatusLabel); ?>" readonly></div>
          <?php else: ?>
            <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>estado">Estado</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>estado" name="<?php echo esc_attr($prefix); ?>estado">
                <option value="">Todos</option><?php foreach (['Nuevo', 'En proceso'] as $estOpt): ?><option value="<?php echo esc_attr($estOpt); ?>" <?php selected(strtolower((string) ($p['fEstado'] ?? '')), strtolower($estOpt)); ?>><?php echo esc_html($estOpt); ?></option><?php endforeach; ?>
              </select></div>
          <?php endif; ?>
          <?= \SCM\Support\CaseFilterFields::administrativeStatus($prefix, $p, $filterOptions['estado_admin'] ?? []) ?>
          <?php if (!$myCasesForm): ?><div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>empleado">Funcionario</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>empleado" name="<?php echo esc_attr($prefix); ?>empleado">
              <option value="">Todos</option><?php foreach (($filterOptions['funcionarios'] ?? []) as $func): $fId = trim((string) ($func['id'] ?? ''));
                                                if ($fId === '') continue; ?><option value="<?php echo esc_attr($fId); ?>" <?php selected((string) ($p['fEmpleado'] ?? ''), $fId); ?>><?php echo esc_html((string) ($func['label'] ?? $fId)); ?></option><?php endforeach; ?>
            </select></div><?php endif; ?>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>inmueble">Inmueble SIMI</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>inmueble" name="<?php echo esc_attr($prefix); ?>inmueble" type="text" value="<?php echo esc_attr((string) ($p['fInmueble'] ?? '')); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>contrato">Contrato</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>contrato" name="<?php echo esc_attr($prefix); ?>contrato" type="text" value="<?php echo esc_attr((string) ($p['fContrato'] ?? '')); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>caso"># caso</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>caso" name="<?php echo esc_attr($prefix); ?>caso" type="text" value="<?php echo esc_attr((string) ($p['fCaso'] ?? '')); ?>" placeholder="Ej: 10368"></div>
          <?php if (!$myCasesForm): ?><div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>asunto">Asunto</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>asunto" name="<?php echo esc_attr($prefix); ?>asunto" type="text" value="<?php echo esc_attr((string) ($p['fAsunto'] ?? '')); ?>"></div><?php endif; ?>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>arrendatario">Arrendatario</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>arrendatario" name="<?php echo esc_attr($prefix); ?>arrendatario" type="text" value="<?php echo esc_attr((string) ($p['fArrendatario'] ?? '')); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>propietario">Propietario</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>propietario" name="<?php echo esc_attr($prefix); ?>propietario" type="text" value="<?php echo esc_attr((string) ($p['fPropietario'] ?? '')); ?>"></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>barrio">Barrio</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>barrio" name="<?php echo esc_attr($prefix); ?>barrio">
              <option value="">Todos</option><?php foreach (($filterOptions['barrios'] ?? []) as $barrioOpt): ?><option value="<?php echo esc_attr((string) $barrioOpt); ?>" <?php selected((string) ($p['fBarrio'] ?? ''), (string) $barrioOpt); ?>><?php echo esc_html((string) $barrioOpt); ?></option><?php endforeach; ?>
            </select></div>
          <?php if ($baseTabKey === 'entrega'): ?><div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>aseguradora">N&uacute;mero aseguradora</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>aseguradora" name="<?php echo esc_attr($prefix); ?>aseguradora" type="text" value="<?php echo esc_attr((string) ($p['fAseguradora'] ?? '')); ?>"></div><?php endif; ?>
          <?php if ($baseTabKey === 'entrega'): ?><div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>consultor_entrega">Consultor de entrega</label><input class="input input-bordered input-sm scm-input" id="<?php echo esc_attr($prefix); ?>consultor_entrega" name="<?php echo esc_attr($prefix); ?>consultor_entrega" type="text" value="<?php echo esc_attr((string) ($p['fConsultorEntrega'] ?? '')); ?>"></div><?php endif; ?>
          <?php if (!$myCasesForm): ?><div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>sort">Ordenar por</label><select class="select select-bordered select-sm scm-select scm-sort-select" id="<?php echo esc_attr($prefix); ?>sort" name="<?php echo esc_attr($prefix); ?>sort">
              <option value="created_desc" <?php selected((string) ($p['fSort'] ?? 'created_desc'), 'created_desc'); ?>>Fecha de creaci&oacute;n reciente</option>
              <option value="created_asc" <?php selected((string) ($p['fSort'] ?? ''), 'created_asc'); ?>>Fecha de creaci&oacute;n antigua</option>
              <option value="stale_desc" <?php selected((string) ($p['fSort'] ?? ''), 'stale_desc'); ?>>M&aacute;s tiempo sin actualizar</option>
              <option value="stale_asc" <?php selected((string) ($p['fSort'] ?? ''), 'stale_asc'); ?>>Actualizados recientemente</option>
              <option value="magnitude_desc" <?php selected((string) ($p['fSort'] ?? ''), 'magnitude_desc'); ?>>Mayor magnitud</option>
              <option value="magnitude_asc" <?php selected((string) ($p['fSort'] ?? ''), 'magnitude_asc'); ?>>Menor magnitud</option>
            </select></div><?php endif; ?>
          <div class="scm-field scm-date-range-field"><label id="<?php echo esc_attr($prefix); ?>fecha_rango_label">Fecha</label><div class="scm-date-range-control" role="group" aria-labelledby="<?php echo esc_attr($prefix); ?>fecha_rango_label"><div class="scm-date-range-part"><span>Desde</span><input id="<?php echo esc_attr($prefix); ?>fecha_desde" name="<?php echo esc_attr($prefix); ?>fecha_desde" type="date" value="<?php echo esc_attr((string) ($p['fFechaDesde'] ?? '')); ?>" aria-label="Fecha desde"></div><span class="scm-date-range-separator" aria-hidden="true">&rarr;</span><div class="scm-date-range-part"><span>Hasta</span><input id="<?php echo esc_attr($prefix); ?>fecha_hasta" name="<?php echo esc_attr($prefix); ?>fecha_hasta" type="date" value="<?php echo esc_attr((string) ($p['fFechaHasta'] ?? '')); ?>" aria-label="Fecha hasta"></div></div></div>
          <?php if ($baseTabKey === 'preventiva'): ?><div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>magnitud_caso">Magnitud caso</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>magnitud_caso" name="<?php echo esc_attr($prefix); ?>magnitud_caso">
                <option value="">Todas las magnitudes</option>
                <option value="critico" <?php selected((string) ($p['fMagnitudCaso'] ?? ''), 'critico'); ?>>Critico</option>
                <option value="alto" <?php selected((string) ($p['fMagnitudCaso'] ?? ''), 'alto'); ?>>Alto</option>
                <option value="medio" <?php selected((string) ($p['fMagnitudCaso'] ?? ''), 'medio'); ?>>Medio</option>
                <option value="bajo" <?php selected((string) ($p['fMagnitudCaso'] ?? ''), 'bajo'); ?>>Bajo</option>
              </select></div>
            <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>revision">Revision</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>revision" name="<?php echo esc_attr($prefix); ?>revision">
                <option value="">Todas</option>
                <option value="has" <?php selected((string) ($p['fRevision'] ?? ''), 'has'); ?>>Con revision</option>
                <option value="none" <?php selected((string) ($p['fRevision'] ?? ''), 'none'); ?>>Sin revision</option>
              </select></div>
            <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>perturbacion">Perturbacion</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>perturbacion" name="<?php echo esc_attr($prefix); ?>perturbacion">
                <option value="">Todas</option>
                <option value="has" <?php selected(strtolower((string) ($p['fPerturbacion'] ?? '')), 'has'); ?>>Con perturbacion</option>
                <option value="none" <?php selected(strtolower((string) ($p['fPerturbacion'] ?? '')), 'none'); ?>>Sin perturbacion</option>
              </select></div>
            <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>cotizacion">Cotizaci&oacute;n</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>cotizacion" name="<?php echo esc_attr($prefix); ?>cotizacion">
                <option value="">Todas</option>
                <option value="has" <?php selected((string) ($p['fCotizacion'] ?? ''), 'has'); ?>>Con cotizacion</option>
                <option value="none" <?php selected((string) ($p['fCotizacion'] ?? ''), 'none'); ?>>Sin cotizacion</option>
              </select></div>
            <div class="scm-field scm-cotizacion-dependent" data-cotizacion-dependent-for="<?php echo esc_attr($prefix); ?>cotizacion"><label for="<?php echo esc_attr($prefix); ?>cotizacion_enviada">Fue enviada</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>cotizacion_enviada" name="<?php echo esc_attr($prefix); ?>cotizacion_enviada">
                <option value="">Todas</option>
                <option value="si" <?php selected((string) ($p['fCotizacionEnviada'] ?? ''), 'si'); ?>>Si</option>
                <option value="no" <?php selected((string) ($p['fCotizacionEnviada'] ?? ''), 'no'); ?>>No</option>
              </select></div>
            <div class="scm-field scm-cotizacion-dependent" data-cotizacion-dependent-for="<?php echo esc_attr($prefix); ?>cotizacion"><label for="<?php echo esc_attr($prefix); ?>cotizacion_estado">Estado cotizacion</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>cotizacion_estado" name="<?php echo esc_attr($prefix); ?>cotizacion_estado">
                <option value="">Todos</option><?php foreach (($filterOptions['cotizacion_estado'] ?? []) as $cotEstadoOpt): ?><option value="<?php echo esc_attr((string) $cotEstadoOpt); ?>" <?php selected((string) ($p['fCotizacionEstado'] ?? ''), (string) $cotEstadoOpt); ?>><?php echo esc_html((string) $cotEstadoOpt); ?></option><?php endforeach; ?>
              </select></div>
          <?= \SCM\Support\CaseFilterFields::financing($prefix, $p) ?>
            <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>danos">Da&ntilde;os</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>danos" name="<?php echo esc_attr($prefix); ?>danos">
                <option value="">Todos</option>
                <option value="has" <?php selected((string) ($p['fDanos'] ?? ''), 'has'); ?>>Con da&ntilde;os</option>
                <option value="none" <?php selected((string) ($p['fDanos'] ?? ''), 'none'); ?>>Sin da&ntilde;os</option>
              </select></div><?php endif; ?>
          <?php if (!$myCasesForm): ?><?php if (in_array($baseTabKey, ['mantenimiento', 'mant', 'preventiva'], true)): ?><div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>estado_actualizacion">Estado de actualizaci&oacute;n</label><select id="<?php echo esc_attr($prefix); ?>estado_actualizacion" name="<?php echo esc_attr($prefix); ?>estado_actualizacion" class="select select-bordered select-sm scm-select">
                  <option value="">Todos</option>
                  <option value="al_dia" <?php selected(($p['fEstadoActualizacion'] ?? ''), 'al_dia'); ?>>Al d&iacute;a</option>
                  <option value="atrasado" <?php selected(($p['fEstadoActualizacion'] ?? ''), 'atrasado'); ?>>Atrasado</option>
                </select></div><?php endif; ?>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>sin_actualizar">Sin actualizar desde gestion</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>sin_actualizar" name="<?php echo esc_attr($prefix); ?>sin_actualizar">
              <option value="">Todos</option>
              <option value="1" <?php selected((string) ($p['fSinActualizar'] ?? ''), '1'); ?>>+1 dia</option>
              <option value="3" <?php selected((string) ($p['fSinActualizar'] ?? ''), '3'); ?>>+3 dias</option>
              <option value="7" <?php selected((string) ($p['fSinActualizar'] ?? ''), '7'); ?>>+7 dias</option>
            </select></div>
          <div class="scm-field"><label for="<?php echo esc_attr($prefix); ?>tuvo_seguimiento">Tuvo seguimiento</label><select class="select select-bordered select-sm scm-select" id="<?php echo esc_attr($prefix); ?>tuvo_seguimiento" name="<?php echo esc_attr($prefix); ?>tuvo_seguimiento">
              <option value="">Todos</option>
              <option value="Si" <?php selected((string) ($p['fTuvoSeguimiento'] ?? ''), 'Si'); ?>>Si</option>
              <option value="No" <?php selected((string) ($p['fTuvoSeguimiento'] ?? ''), 'No'); ?>>No</option>
            </select></div><?php endif; ?>
          <?php if ($baseTabKey === 'preventiva') echo \SCM\Support\CaseFilterFields::executor($prefix, $p); ?>
        </div>
        <div class="scm-actions">
          <button class="scm-btn-primary btn btn-primary" type="submit"><?php echo $svgSearch; ?> Filtrar</button>
          <?php if ($baseTabKey === 'preventiva'): ?><button class="scm-btn-secondary btn btn-outline scm-classify-magnitude" type="button" data-tab-key="<?php echo esc_attr($tabKey); ?>" data-revision-type="preventiva">Calcular magnitud da&ntilde;o</button><?php endif; ?>
          <button class="scm-btn-secondary btn btn-outline" type="button" id="scm-clear-<?php echo esc_attr($tabKey); ?>"><?php echo $svgClear; ?> Limpiar</button>
          <span class="scm-spinner" id="scm-spinner-<?php echo esc_attr($tabKey); ?>"><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span><span class="scm-spinner-dot"></span></span>
        </div>
      </form>
    </div>
<?php
    return (string) ob_get_clean();
  }

  /** @param array<string,int> $pagination */
  public function renderGenericPagination(string $tabKey, array $pagination): string
  {
    $page = max(1, (int) ($pagination['page'] ?? 1));
    $totalPages = max(1, (int) ($pagination['total_pages'] ?? 1));
    $total = max(0, (int) ($pagination['total'] ?? 0));
    if ($total <= 0) {
      return '';
    }
    $html = '<div class="scm-pagination-card card">';
    $html .= '<div class="scm-pagination-summary">Pagina ' . esc_html((string) $page) . ' de ' . esc_html((string) $totalPages) . ' | Total: ' . esc_html((string) $total) . '</div>';
    $html .= '<div class="scm-pagination-controls">';
    $html .= $this->renderPageBtn($tabKey, 1, '&laquo;', $page <= 1);
    $html .= $this->renderPageBtn($tabKey, $page - 1, '&lsaquo;', $page <= 1);
    $start = max(1, $page - 2);
    $end = min($totalPages, $page + 2);
    for ($i = $start; $i <= $end; $i++) {
      $html .= $this->renderPageBtn($tabKey, $i, (string) $i, false, $i === $page);
    }
    $html .= $this->renderPageBtn($tabKey, $page + 1, '&rsaquo;', $page >= $totalPages);
    $html .= $this->renderPageBtn($tabKey, $totalPages, '&raquo;', $page >= $totalPages);
    return $html . '</div></div>';
  }

  private function renderPageBtn(string $tabKey, int $page, string $label, bool $disabled = false, bool $active = false): string
  {
    $classes = ['scm-page-btn', 'btn', 'btn-sm', 'scm-page-btn-generic'];
    if ($active) {
      $classes[] = 'btn-primary';
      $classes[] = 'is-active';
    } else {
      $classes[] = 'btn-outline';
    }
    $attrs = ' type="button" class="' . esc_attr(implode(' ', $classes)) . '"';
    $attrs .= ' data-tab="' . esc_attr($tabKey) . '"';
    $attrs .= ' data-page="' . esc_attr((string) max(1, $page)) . '"';
    if ($disabled) {
      $attrs .= ' disabled';
    }
    return '<button' . $attrs . '>' . wp_kses_post($label) . '</button>';
  }
}
