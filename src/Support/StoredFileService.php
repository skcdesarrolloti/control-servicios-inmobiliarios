<?php

declare(strict_types=1);

namespace SCM\Support;

final class StoredFileService
{
  private string $directory;
  private string $baseUrl;
  private string $secret;
  private int $maxBytes;

  public function __construct(string $directory, string $baseUrl, string $secret, int $maxBytes)
  {
    $this->directory = rtrim($directory, '/\\');
    $this->baseUrl = rtrim($baseUrl, '/');
    $this->secret = $secret;
    $this->maxBytes = max(1024, $maxBytes);
  }

  public static function fromRuntime(): self
  {
    return new self(
      (string) SCM_UPLOAD_PATH,
      (string) SCM_BASE_URL,
      (string) SCM_APP_SECRET,
      (int) SCM_UPLOAD_MAX_BYTES
    );
  }

  /** @return string[] */
  public function storeImages(string $fieldName, int $maximumFiles = 10): array
  {
    return array_values(array_map(static fn(array $file): string => $file['url'], $this->storeImagesDetailed($fieldName, $maximumFiles)));
  }

  /** @return array<int,array{name:string,url:string,mime:string,width:int,height:int,bytes:int,sha256:string}> */
  public function storeImagesDetailed(string $fieldName, int $maximumFiles = 10): array
  {
    $stored = [];
    foreach ($this->normalizeUploadedFiles($fieldName) as $file) {
      if (count($stored) >= max(1, $maximumFiles)) {
        break;
      }
      $name = $this->storeImage($file);
      if ($name !== '') {
        $path = $this->directory . '/' . $name;
        $info = @getimagesize($path);
        $hash = @hash_file('sha256', $path);
        if (!is_array($info) || !is_string($hash)) {
          @unlink($path);
          continue;
        }
        $stored[] = [
          'name' => $name, 'url' => $this->urlFor($name),
          'mime' => (string) $info['mime'], 'width' => (int) $info[0], 'height' => (int) $info[1],
          'bytes' => (int) filesize($path), 'sha256' => $hash,
        ];
      }
    }
    return $stored;
  }

  /** @return array{name:string,url:string,mime:string,width:int,height:int,bytes:int,sha256:string}|null */
  public function storeImageDataUri(string $dataUri): ?array
  {
    $dataUri = trim($dataUri);
    if ($dataUri === '' || !preg_match('/^data:image\/(png|jpe?g|webp);base64,([a-z0-9+\/=\r\n]+)$/i', $dataUri, $matches)) {
      return null;
    }
    $binary = base64_decode(preg_replace('/\s+/', '', $matches[2]) ?: '', true);
    if (!is_string($binary) || $binary === '' || strlen($binary) > $this->maxBytes || !$this->ensureDirectory()) {
      return null;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'scm_img_');
    if (!is_string($tmp) || $tmp === '') {
      return null;
    }
    if (file_put_contents($tmp, $binary) === false) {
      @unlink($tmp);
      return null;
    }
    $info = @getimagesize($tmp);
    if (!is_array($info)) {
      @unlink($tmp);
      return null;
    }
    $mime = (string) ($info['mime'] ?? '');
    $extensionMap = [
      'image/jpeg' => 'jpg',
      'image/png' => 'png',
      'image/webp' => 'webp',
    ];
    if (!isset($extensionMap[$mime])) {
      @unlink($tmp);
      return null;
    }
    $name = $this->newName($extensionMap[$mime]);
    $target = $this->directory . '/' . $name;
    if (!@rename($tmp, $target)) {
      @unlink($tmp);
      return null;
    }
    $hash = @hash_file('sha256', $target);
    $storedInfo = @getimagesize($target);
    if (!is_array($storedInfo) || !is_string($hash)) {
      @unlink($target);
      return null;
    }
    return [
      'name' => $name,
      'url' => $this->urlFor($name),
      'mime' => (string) $storedInfo['mime'],
      'width' => (int) $storedInfo[0],
      'height' => (int) $storedInfo[1],
      'bytes' => (int) filesize($target),
      'sha256' => $hash,
    ];
  }

  /** @return array{name:string,url:string,mime:string,width:int,height:int,bytes:int,sha256:string}|null */
  public function storeExistingImagePath(string $path): ?array
  {
    $realPath = realpath($path);
    if (!is_string($realPath) || $realPath === '' || !is_file($realPath) || !is_readable($realPath)) {
      return null;
    }
    $bytes = @filesize($realPath);
    if (!is_int($bytes) || $bytes < 1 || $bytes > $this->maxBytes || !$this->ensureDirectory() || !extension_loaded('gd')) {
      return null;
    }
    $hash = @hash_file('sha256', $realPath);
    $modifiedAt = @filemtime($realPath);
    if (!is_string($hash) || !is_int($modifiedAt)) {
      return null;
    }
    $name = substr($hash, 0, 24) . '_' . $modifiedAt . '.jpg';
    $target = $this->directory . '/' . $name;
    // Already converted: skip decoding and resampling the full-size original again.
    if (is_file($target)) {
      return $this->storedImageDetails($name);
    }
    $mime = $this->detectMime($realPath);
    $source = match ($mime) {
      'image/jpeg' => @imagecreatefromjpeg($realPath),
      'image/png' => @imagecreatefrompng($realPath),
      'image/webp' => @imagecreatefromwebp($realPath),
      default => false,
    };
    if ($source === false) {
      return null;
    }

    $width = imagesx($source);
    $height = imagesy($source);
    if ($width < 1 || $height < 1) {
      imagedestroy($source);
      return null;
    }
    $ratio = min(1, 1600 / $width, 1600 / $height);
    $targetWidth = max(1, (int) round($width * $ratio));
    $targetHeight = max(1, (int) round($height * $ratio));
    $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
    if ($canvas === false) {
      imagedestroy($source);
      return null;
    }
    $white = imagecolorallocate($canvas, 255, 255, 255);
    if ($white !== false) {
      imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $white);
    }
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
    imagedestroy($source);

    if (!imagejpeg($canvas, $target, 78)) {
      imagedestroy($canvas);
      return null;
    }
    imagedestroy($canvas);

    return $this->storedImageDetails($name);
  }

  /** @param array<int,array{name?:string,url?:string}> $files */
  public function deleteStoredImages(array $files): void
  {
    foreach ($files as $file) {
      $name = basename((string) ($file['name'] ?? ''));
      if (preg_match('/^[a-f0-9]{24}_[0-9]+\.[a-z0-9]{1,8}$/D', $name)) {
        $path = $this->directory . '/' . $name;
        if (is_file($path)) { @unlink($path); }
      }
    }
  }

  /** @param string[] $titles @return array<int,array{nombre_archivo:string,archivo:string,media_archivo:string}> */
  public function storeDocuments(string $fieldName, array $titles = [], int $maximumFiles = 10): array
  {
    $stored = [];
    foreach ($this->normalizeUploadedFiles($fieldName) as $index => $file) {
      if (count($stored) >= max(1, $maximumFiles)) {
        break;
      }
      $name = $this->storeDocument($file);
      if ($name === '') {
        continue;
      }
      $url = $this->urlFor($name);
      $stored[] = [
        'nombre_archivo' => trim(strip_tags(stripslashes((string) ($titles[$index] ?? '')))),
        'media_archivo' => $url,
        'archivo' => $url,
      ];
    }
    return $stored;
  }

  /**
   * Un archivo de $_FILES: las fotos (JPG, PNG, WebP) se reducen y comprimen como las evidencias; PDF, Word, Excel y los
   * demás documentos permitidos se guardan tal cual.
   * @param array<string,mixed> $file @return array{name:string,url:string,mime:string,bytes:int,sha256:string}|null
   */
  public function storeUploadedFile(array $file): ?array
  {
    if (!$this->isAcceptableUpload($file)) {
      return null;
    }
    $image = in_array($this->detectMime((string) $file['tmp_name']), ['image/jpeg', 'image/png', 'image/webp'], true);
    $name = $image ? $this->storeImage($file) : $this->storeDocument($file);
    if ($name === '') {
      return null;
    }
    $path = $this->directory . '/' . $name;
    $hash = @hash_file('sha256', $path);
    $mime = $this->detectMime($path);
    if ($mime !== 'application/pdf' && str_ends_with($name, '.pdf')) {
      $mime = 'application/pdf';
    }
    return ['name' => $name, 'url' => $this->urlFor($name), 'mime' => $mime,'bytes' => (int) filesize($path), 'sha256' => is_string($hash) ? $hash : ''];
  }

  /**
   * Guarda un PDF que no llegó como subida (el documento firmado que se descarga de eSignatures, cuyo enlace vence a los
   * 3 días) y devuelve su enlace firmado (file.php). Igual que en el panel comercial.
   */
  public function storePdfBytes(string $bytes): string
  {
    if (strncmp($bytes, '%PDF', 4) !== 0) {
      throw new \InvalidArgumentException('El archivo no es un PDF.');
    }
    if (!$this->ensureDirectory()) {
      throw new \RuntimeException('No se pudo crear el directorio de archivos.');
    }
    $name = $this->newName('pdf');
    if (file_put_contents($this->directory . '/' . $name, $bytes, LOCK_EX) === false) {
      throw new \RuntimeException('No se pudo guardar el PDF.');
    }
    return $this->urlFor($name);
  }

  public function urlFor(string $name): string
  {
    $name = basename($name);
    return $this->baseUrl . '/file.php?n=' . rawurlencode($name)
      . '&s=' . rawurlencode($this->signature($name));
  }

  public function isValidSignature(string $name, string $signature): bool
  {
    $name = basename($name);
    return $name !== '' && $signature !== '' && hash_equals($this->signature($name), $signature);
  }

  public function pathFor(string $name): ?string
  {
    $name = basename($name);
    if ($name === '' || !$this->isAllowedStoredName($name)) {
      return null;
    }
    $path = $this->directory . '/' . $name;
    return is_file($path) ? $path : null;
  }

  private function isAllowedStoredName(string $name): bool
  {
    return preg_match('/^[a-f0-9]{24}_[0-9]+\.[a-z0-9]{1,8}$/', $name) === 1
      || preg_match('/^acta-terminacion-contrato-[a-z0-9-]+\.pdf$/', $name) === 1;
  }

  /** @return array{name:string,url:string,mime:string,width:int,height:int,bytes:int,sha256:string}|null */
  private function storedImageDetails(string $name): ?array
  {
    $path = $this->pathFor($name);
    if ($path === null) {
      return null;
    }
    $info = @getimagesize($path);
    $hash = @hash_file('sha256', $path);
    $bytes = @filesize($path);
    if (!is_array($info) || !is_string($hash) || !is_int($bytes) || $bytes < 1) {
      return null;
    }
    return [
      'name' => basename($name),
      'url' => $this->urlFor($name),
      'mime' => (string) $info['mime'],
      'width' => (int) $info[0],
      'height' => (int) $info[1],
      'bytes' => $bytes,
      'sha256' => $hash,
    ];
  }

  /** @param array<string,mixed> $file */
  private function storeImage(array $file): string
  {
    if (!$this->isAcceptableUpload($file)) {
      return '';
    }

    $mime = $this->detectMime((string) $file['tmp_name']);
    $extensionMap = [
      'image/jpeg' => 'jpg',
      'image/png' => 'png',
      'image/gif' => 'gif',
      'image/webp' => 'webp',
      'image/bmp' => 'bmp',
      'image/x-ms-bmp' => 'bmp',
      'image/heic' => 'heic',
      'image/heif' => 'heif',
      'image/tiff' => 'tiff',
    ];
    if (!isset($extensionMap[$mime]) || !$this->ensureDirectory()) {
      return '';
    }

    $tmpName = (string) $file['tmp_name'];
    if ($mime === 'image/gif' || !extension_loaded('gd')) {
      return $this->moveUpload($tmpName, $extensionMap[$mime]);
    }

    $source = match ($mime) {
      'image/jpeg' => @imagecreatefromjpeg($tmpName),
      'image/png' => @imagecreatefrompng($tmpName),
      'image/webp' => @imagecreatefromwebp($tmpName),
      default => false,
    };
    if ($source === false) {
      return $this->moveUpload($tmpName, $extensionMap[$mime]);
    }

    $width = imagesx($source);
    $height = imagesy($source);
    if ($width > 1600 || $height > 1600) {
      $ratio = min(1600 / $width, 1600 / $height);
      $canvas = imagecreatetruecolor((int) round($width * $ratio), (int) round($height * $ratio));
      if ($canvas !== false) {
        imagecopyresampled(
          $canvas,
          $source,
          0,
          0,
          0,
          0,
          imagesx($canvas),
          imagesy($canvas),
          $width,
          $height
        );
        imagedestroy($source);
        $source = $canvas;
      }
    }

    $name = $this->newName('jpg');
    $saved = imagejpeg($source, $this->directory . '/' . $name, 78);
    imagedestroy($source);
    return $saved ? $name : '';
  }

  /** @param array<string,mixed> $file */
  private function storeDocument(array $file): string
  {
    if (!$this->isAcceptableUpload($file) || !$this->ensureDirectory()) {
      return '';
    }

    $mime = $this->detectMime((string) $file['tmp_name']);
    $originalExtension = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    $allowed = [
      'pdf' => ['application/pdf'],
      'doc' => ['application/msword'],
      'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
      'xls' => ['application/vnd.ms-excel'],
      'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
      'txt' => ['text/plain'],
      'csv' => ['text/csv', 'text/plain', 'application/csv'],
      'jpg' => ['image/jpeg'],
      'jpeg' => ['image/jpeg'],
      'png' => ['image/png'],
      'gif' => ['image/gif'],
      'webp' => ['image/webp'],
    ];
    $valid = isset($allowed[$originalExtension]) && in_array($mime, $allowed[$originalExtension], true);
    if (!$valid && $originalExtension === 'pdf') {
      $valid = $this->hasPdfHeader((string) $file['tmp_name']);
    }
    if (!$valid) {
      return '';
    }

    return $this->moveUpload((string) $file['tmp_name'], $originalExtension === 'jpeg' ? 'jpg' : $originalExtension);
  }

  /** @param array<string,mixed> $file */
  private function isAcceptableUpload(array $file): bool
  {
    return (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
      && (string) ($file['tmp_name'] ?? '') !== ''
      && (int) ($file['size'] ?? 0) > 0
      && (int) ($file['size'] ?? 0) <= $this->maxBytes
      && is_uploaded_file((string) $file['tmp_name']);
  }

  private function moveUpload(string $tmpName, string $extension): string
  {
    $name = $this->newName($extension);
    return move_uploaded_file($tmpName, $this->directory . '/' . $name) ? $name : '';
  }

  private function newName(string $extension): string
  {
    return bin2hex(random_bytes(12)) . '_' . time() . '.' . $extension;
  }

  /**
   * Algunos sistemas de facturación (p. ej. Surtigas) anteponen saltos de línea a la cabecera: finfo ya no lo reconoce
   * como PDF, pero los lectores sí, porque buscan `%PDF-` dentro de los primeros 1024 bytes.
   */
  private function hasPdfHeader(string $path): bool
  {
    $head = @file_get_contents($path, false, null, 0, 1024);
    return is_string($head) && str_contains($head, '%PDF-');
  }

  private function detectMime(string $path): string
  {
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    return (string) $finfo->file($path);
  }

  private function ensureDirectory(): bool
  {
    return is_dir($this->directory)
      || (mkdir($this->directory, 0750, true) && is_dir($this->directory));
  }

  private function signature(string $name): string
  {
    return hash_hmac('sha256', 'stored-file|' . $name, $this->secret);
  }

  /** @return array<int,array{name:string,type:string,tmp_name:string,error:int,size:int}> */
  private function normalizeUploadedFiles(string $fieldName): array
  {
    $file = $_FILES[$fieldName] ?? null;
    if (!is_array($file) || !isset($file['name'])) {
      return [];
    }
    if (!is_array($file['name'])) {
      return [[
        'name' => (string) $file['name'],
        'type' => (string) ($file['type'] ?? ''),
        'tmp_name' => (string) ($file['tmp_name'] ?? ''),
        'error' => (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE),
        'size' => (int) ($file['size'] ?? 0),
      ]];
    }

    $normalized = [];
    foreach ($file['name'] as $index => $name) {
      $normalized[] = [
        'name' => (string) $name,
        'type' => (string) ($file['type'][$index] ?? ''),
        'tmp_name' => (string) ($file['tmp_name'][$index] ?? ''),
        'error' => (int) ($file['error'][$index] ?? UPLOAD_ERR_NO_FILE),
        'size' => (int) ($file['size'][$index] ?? 0),
      ];
    }
    return $normalized;
  }
}
