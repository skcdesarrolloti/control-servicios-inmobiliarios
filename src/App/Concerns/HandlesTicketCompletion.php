<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\TicketCompletion\CompletionRepository;
use SCM\Modules\TicketCompletion\CompletionService;
use SCM\Modules\TicketCompletion\CompletionView;
use SCM\Support\SchemaInspector;

trait HandlesTicketCompletion
{
  public function canAccessTicketCompletion(int $ticketId): bool
  {
    if (!Auth::isLoggedIn() || $ticketId <= 0) {
      return false;
    }
    $ticket = (new CompletionRepository($this->db))->ticket($ticketId);
    if ($this->canAccessDashboardTab('abiertos') || $this->canAccessDashboardTab('actas_satisfaccion')) {
      return true;
    }
    $employee = $this->db->getRow('SELECT id_empleado FROM `' . $this->db->table('jet_cct_funcionarios') . '` WHERE _ID = ?', [Auth::userId()]);
    return $this->canAccessDashboardTab('mis_tickets') && $employee
      && trim((string) $employee['id_empleado']) !== ''
      && trim((string) $ticket['id_empleado']) === trim((string) $employee['id_empleado']);
  }

  public function ticketCompletionDashboardTab(int $ticketId): string
  {
    if (!$this->canAccessTicketCompletion($ticketId)) { return ''; }
    return $this->canAccessDashboardTab('abiertos') ? 'abiertos' : 'mis_tickets';
  }

  public function ajax_handler_ticket_completion(): void
  {
    $this->verifyCsrf();
    $ticketId = (int) ($_POST['ticket_pk'] ?? 0);
    try {
      $sourceFlow = trim((string) ($_POST['source_flow'] ?? '')) === 'approved_quote'
        ? ['flow' => 'approved_quote', 'quote_id' => trim((string) ($_POST['source_cotizacion_id'] ?? $_POST['id_cotizacion'] ?? ''))]
        : [];
      if ((int) ($_POST['act_id'] ?? 0) > 0 && in_array((string) ($_POST['operation'] ?? 'read'), ['read', 'update', 'resend', 'cancel', 'archive', 'delete'], true)) {
        $existingRepo = new CompletionRepository($this->db);
        $existingAct = $existingRepo->act((int) ($_POST['act_id'] ?? 0));
        if ((int) $existingAct['ticket_pk'] !== $ticketId) throw new \DomainException('El acta no pertenece al caso seleccionado.');
        $existingService = new CompletionService($existingRepo, SCM_APP_SECRET, SCM_BASE_URL);
        $existingSource = $existingService->payload($existingAct)['source'] ?? [];
        $sourceFlow = ($existingSource['flow'] ?? '') === 'approved_quote' ? $existingSource : [];
      }
      if (($sourceFlow['flow'] ?? '') === 'approved_quote') {
        if (!$this->canUseDashboardAction('quote_acta_create')) {
          $this->jsonFail('No tienes permiso para crear actas de cotización.');
        }
      } elseif (!$this->canUseDashboardAction('case_completion_act')) {
        $this->jsonFail('No tienes permiso para gestionar actas del caso.');
      }
      if (!$this->canAccessTicketCompletion($ticketId)) {
        http_response_code(403);
        $this->jsonFail('No tienes permiso para gestionar el acta de este caso.');
      }
      $repo = new CompletionRepository($this->db);
      $repo->requireSchema();
      $service = new CompletionService($repo, SCM_APP_SECRET, SCM_BASE_URL);
      $operation = (string) ($_POST['operation'] ?? 'read');
      $actor = $this->ticketCompletionActor();
      $result = [];
      if (in_array($operation, ['create', 'update'], true)) {
        $input = $_POST;
        $items = is_array($input['items'] ?? null) ? $input['items'] : [];
        $receivedPhotos = 0;
        foreach ($_FILES as $uploadField => $upload) {
          if (preg_match('/^acta_(?:item|damage)_photos_\d+$/D', (string) $uploadField)) {
            $receivedPhotos += count(array_filter((array) ($upload['name'] ?? []), static fn($name): bool => trim((string) $name) !== ''));
          }
        }
        // PHP descarta sin error los archivos que pasan de max_file_uploads: no guardar un acta incompleta.
        $sentPhotos = (int) ($_POST['acta_photo_count'] ?? 0);
        if ($sentPhotos > $receivedPhotos) {
          throw new \DomainException('El servidor recibió ' . $receivedPhotos . ' de ' . $sentPhotos . ' fotos. Guarda el acta con máximo ' . max(1, (int) ini_get('max_file_uploads')) . ' fotos nuevas y agrega las demás con Editar acta.');
        }
        $storedPhotos = [];
        $storedBytes = 0;
        $actId = (int) ($_POST['act_id'] ?? 0);
        $oldPhotoNames = [];
        $allowedDamagePhotos = [];
        $allowedSolutionPhotos = [];
        $photoKey = static function (array $photo): string {
          return implode('|', [
            (string) ($photo['name'] ?? ''),
            (string) ($photo['mime'] ?? ''),
            (string) ($photo['width'] ?? ''),
            (string) ($photo['height'] ?? ''),
            (string) ($photo['bytes'] ?? ''),
            (string) ($photo['sha256'] ?? ''),
          ]);
        };
        $allowDamagePhoto = static function (array $photo) use (&$allowedDamagePhotos, $photoKey): void {
          $allowedDamagePhotos[$photoKey($photo)] = $photo;
        };
        $allowSolutionPhoto = static function (array $photo) use (&$allowedSolutionPhotos, $photoKey): void {
          $allowedSolutionPhotos[$photoKey($photo)] = $photo;
        };
        $trackOldPhoto = static function (array $photo) use (&$oldPhotoNames): void {
          if (trim((string) ($photo['name'] ?? '')) !== '') { $oldPhotoNames[] = (string) $photo['name']; }
        };
        $keptPostedPhotos = static function (mixed $postedPhotos, array $allowedPhotos) use ($photoKey): array {
          $kept = [];
          if (!is_array($postedPhotos)) {
            return [];
          }
          foreach ($postedPhotos as $postedPhoto) {
            if (!is_array($postedPhoto)) { continue; }
            $key = $photoKey($postedPhoto);
            if (isset($allowedPhotos[$key])) { $kept[] = $allowedPhotos[$key]; }
          }
          return $kept;
        };
        $allowExistingPhoto = static function (array $photo) use ($allowSolutionPhoto): void { $allowSolutionPhoto($photo); };
        $allowExistingDamagePhoto = static function (array $photo) use ($allowDamagePhoto): void { $allowDamagePhoto($photo); };
        $allowLegacySuggestedPhoto = static function (array $photo) use ($allowDamagePhoto): void { $allowDamagePhoto($photo); };
        $verifiedExistingPhoto = function (array $postedPhoto): ?array {
          $name = (string) ($postedPhoto['name'] ?? '');
          if (!preg_match('/^[a-f0-9]{24}_[0-9]+\.jpg$/D', $name)) {
            return null;
          }
          $path = $this->storedFiles()->pathFor($name);
          if ($path === null) {
            return null;
          }
          $info = @getimagesize($path);
          $hash = @hash_file('sha256', $path);
          $bytes = @filesize($path);
          if (!is_array($info) || !is_string($hash) || !is_int($bytes) || ($info['mime'] ?? '') !== 'image/jpeg') {
            return null;
          }
          if (
            ($postedPhoto['mime'] ?? '') !== 'image/jpeg'
            || (int) ($postedPhoto['width'] ?? 0) !== (int) $info[0]
            || (int) ($postedPhoto['height'] ?? 0) !== (int) $info[1]
            || (int) ($postedPhoto['bytes'] ?? 0) !== $bytes
            || !hash_equals($hash, (string) ($postedPhoto['sha256'] ?? ''))
          ) {
            return null;
          }
          return [
            'name' => $name,
            'mime' => 'image/jpeg',
            'width' => (int) $info[0],
            'height' => (int) $info[1],
            'bytes' => $bytes,
            'sha256' => $hash,
          ];
        };
        $verifySuggestedPhotos = function (array $photos, \Closure $allow) use ($verifiedExistingPhoto): void {
          foreach ($photos as $suggestedPhoto) {
            if (!is_array($suggestedPhoto)) { continue; }
            $verifiedPhoto = $verifiedExistingPhoto($suggestedPhoto);
            if ($verifiedPhoto !== null) { $allow($verifiedPhoto); }
          }
        };
        $verifyOldPhotos = function (array $photos, \Closure $allow) use ($trackOldPhoto): void {
          foreach ($photos as $oldPhoto) {
            if (!is_array($oldPhoto)) { continue; }
            $allow($oldPhoto);
            $trackOldPhoto($oldPhoto);
          }
        };
        if (in_array($operation, ['create', 'update'], true)) {
          foreach ((array) ($service->context($ticketId, $sourceFlow)['suggested_items'] ?? []) as $suggestedItem) {
            $verifySuggestedPhotos((array) ($suggestedItem['damage_photos'] ?? []), $allowExistingDamagePhoto);
            $verifySuggestedPhotos((array) ($suggestedItem['photos'] ?? []), $allowLegacySuggestedPhoto);
          }
        }
        if ($operation === 'update') {
          $existingAct = $repo->act($actId);
          if ((int) $existingAct['ticket_pk'] !== $ticketId || !in_array($existingAct['status'], ['pending', 'signed'], true)) {
            throw new \DomainException('Solo se puede editar el acta activa, pendiente o firmada, de este caso.');
          }
          $oldPayload = $service->payload($existingAct);
          foreach ((array) ($oldPayload['items'] ?? []) as $oldItem) {
            foreach ((array) ($oldItem['damage_photos'] ?? []) as $oldDamagePhoto) {
              if (is_array($oldDamagePhoto)) {
                $allowExistingDamagePhoto($oldDamagePhoto);
                $trackOldPhoto($oldDamagePhoto);
              }
            }
            $verifyOldPhotos((array) ($oldItem['photos'] ?? []), $allowExistingPhoto);
          }
        }
        foreach ($items as $index => &$item) {
          if (!is_array($item)) { continue; }
          $keptDamagePhotos = $keptPostedPhotos($item['damage_photos'] ?? [], $allowedDamagePhotos);
          $keptPhotos = $keptPostedPhotos($item['photos'] ?? [], $allowedSolutionPhotos);
          unset($item['photos']);
          unset($item['damage_photos']);
          if (!preg_match('/^\d+$/D', (string) $index)) { continue; }
          $item['damage_photos'] = $keptDamagePhotos;
          $item['photos'] = $keptPhotos;
          if (is_array($item['corrective'] ?? null)) {
            unset($item['corrective']['registro_foto_dano'], $item['corrective']['existing_fotos']);
          }
          $damageField = 'acta_damage_photos_' . $index;
          $damageNames = $_FILES[$damageField]['name'] ?? [];
          $damageNames = is_array($damageNames) ? array_values(array_filter($damageNames, static fn($name): bool => trim((string) $name) !== '')) : [];
          if ($damageNames) {
            if (!is_array($item['corrective'] ?? null)) {
              throw new \DomainException('El registro fotográfico del daño no es válido.');
            }
            $damageUploads = $this->handleImageUploadsDetailed($damageField, count($damageNames));
            if (count($damageUploads) !== count($damageNames)) {
              $this->storedFiles()->deleteStoredImages(array_merge($storedPhotos, $damageUploads));
              throw new \DomainException('No se pudieron procesar las fotos del daño.');
            }
            $storedPhotos = array_merge($storedPhotos, $damageUploads);
            $refs = [];
            foreach ($damageUploads as $photo) {
              $refs[] = $photo['url'];
              $item['damage_photos'][] = [
                'name' => $photo['name'], 'mime' => $photo['mime'], 'width' => $photo['width'],
                'height' => $photo['height'], 'bytes' => $photo['bytes'], 'sha256' => $photo['sha256'],
              ];
              $storedBytes += (int) $photo['bytes'];
            }
            if ($storedBytes > 8000000) {
              $this->storedFiles()->deleteStoredImages($storedPhotos);
              throw new \DomainException('Las fotos del acta superan 8 MB después de comprimir.');
            }
            $item['corrective']['registro_foto_dano'] = implode(',', $refs);
          }
          $field = 'acta_item_photos_' . $index;
          $names = $_FILES[$field]['name'] ?? [];
          $names = is_array($names) ? array_values(array_filter($names, static fn($name): bool => trim((string) $name) !== '')) : [];
          if (!$names) { continue; }
          $photos = $this->handleImageUploadsDetailed($field, count($names));
          if (count($photos) !== count($names)) {
            $this->storedFiles()->deleteStoredImages(array_merge($storedPhotos, $photos));
            throw new \DomainException('No se pudieron procesar todas las fotos. Usa imágenes JPG, PNG o WebP de máximo ' . (int) floor(SCM_UPLOAD_MAX_BYTES / 1048576) . ' MB cada una.');
          }
          foreach ($photos as $photo) {
            if ($photo['mime'] !== 'image/jpeg' || $photo['width'] > 1600 || $photo['height'] > 1600 || $photo['bytes'] > 1500000) {
              $this->storedFiles()->deleteStoredImages(array_merge($storedPhotos, $photos));
              throw new \DomainException('Una foto no pudo comprimirse por debajo de 1,5 MB y 1600 px. Prueba con otra imagen.');
            }
            $storedBytes += (int) $photo['bytes'];
            if ($storedBytes > 8000000) {
              $this->storedFiles()->deleteStoredImages(array_merge($storedPhotos, $photos));
              throw new \DomainException('Las fotos del acta superan 8 MB después de comprimir. Retira algunas evidencias.');
            }
          }
          $storedPhotos = array_merge($storedPhotos, $photos);
          $item['photos'] = array_merge($item['photos'], array_map(static fn(array $photo): array => [
            'name' => $photo['name'], 'mime' => $photo['mime'], 'width' => $photo['width'], 'height' => $photo['height'],
            'bytes' => $photo['bytes'], 'sha256' => $photo['sha256'],
          ], $photos));
        }
        unset($item);
        $input['items'] = $items;
        try {
          $result = $operation === 'update'
            ? $service->update($actId, $ticketId, $input, $actor)
            : $service->create($ticketId, $input, $actor);
          if ($operation === 'update' && $oldPhotoNames) {
            $newPayload = $service->payload($repo->act((int) $result['act_id']));
            $keptNames = [];
            foreach ((array) ($newPayload['items'] ?? []) as $newItem) {
              foreach ((array) ($newItem['damage_photos'] ?? []) as $photo) {
                if (is_array($photo) && trim((string) ($photo['name'] ?? '')) !== '') { $keptNames[(string) $photo['name']] = true; }
              }
              foreach ((array) ($newItem['photos'] ?? []) as $photo) {
                if (is_array($photo) && trim((string) ($photo['name'] ?? '')) !== '') { $keptNames[(string) $photo['name']] = true; }
              }
            }
            $removedPhotos = array_map(static fn(string $name): array => ['name' => $name], array_values(array_diff($oldPhotoNames, array_keys($keptNames))));
            if ($removedPhotos) { $this->storedFiles()->deleteStoredImages($repo->unreferencedActPhotos($removedPhotos)); }
          }
          $result['redirect_url'] = $service->dashboardUrlForTicket($repo->ticket($ticketId), 'pending');
        }
        catch (\Throwable $error) { $this->storedFiles()->deleteStoredImages($storedPhotos); throw $error; }
      } elseif (in_array($operation, ['resend', 'cancel', 'archive', 'delete'], true)) {
        $id = (int) ($_POST['act_id'] ?? 0);
        if ((int) $repo->act($id)['ticket_pk'] !== $ticketId) {
          throw new \DomainException('El acta no pertenece al caso seleccionado.');
        }
        if (in_array($operation, ['archive', 'delete'], true) && !$this->canUseDashboardAction('act_archive')) {
          throw new \DomainException('Tu cargo no tiene permiso para archivar o eliminar actas.');
        }
        if ($operation === 'resend') {
          if (!$this->canUseDashboardAction('act_resend')) throw new \DomainException('Tu cargo no tiene permiso para reenviar actas.');
          $result = $service->resend($id);
        } elseif ($operation === 'cancel') {
          if (!$this->canUseDashboardAction('act_cancel')) throw new \DomainException('Tu cargo no tiene permiso para anular actas.');
          $service->cancel($id, (string) ($_POST['reason'] ?? ''), $actor);
          $result = ['message' => 'Acta anulada. Puedes generar una nueva versión; el caso sigue abierto.'];
        } elseif ($operation === 'archive') {
          $service->archive($id, (string) ($_POST['reason'] ?? ''), $actor);
          $result = ['message' => 'Acta archivada. Salió de pendientes, el caso sigue abierto y no se generó cobro.'];
        } else {
          $service->deleteRetired($id, $actor, $this->canDeleteAnyTicketCompletionActs());
          $result = ['message' => 'Acta eliminada permanentemente. No se cerró el caso ni se generó cobro.'];
        }
      } elseif ($operation !== 'read') {
        throw new \DomainException('Operación de acta no válida.');
      }
      $view = new CompletionView(fn(int $index, array $item): string => $this->correctiveReviewActaItem($index, $item));
      $this->jsonOk($result + ['html' => $view->panel($service->context($ticketId, $sourceFlow), $service, $operation === 'read' ? (int) ($_POST['act_id'] ?? 0) : 0, true, $this->canDeleteAnyTicketCompletionActs())]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  public function ajax_handler_ticket_completion_list(): void
  {
    $this->verifyCsrf();
    try {
      if (!$this->canAccessDashboardTab('actas_satisfaccion')) {
        http_response_code(403);
        $this->jsonFail('No tienes permiso para consultar actas de satisfacción.');
      }
      $repo = new CompletionRepository($this->db);
      $service = new CompletionService($repo, SCM_APP_SECRET, SCM_BASE_URL);
      $operation = (string) ($_POST['operation'] ?? '');
      $actor = $this->ticketCompletionActor();
      $canDeleteAny = $this->canDeleteAnyTicketCompletionActs();
      if ($operation !== '' && !$this->canUseDashboardAction('act_archive')) {
        throw new \DomainException('Tu cargo no tiene permiso para archivar o eliminar actas.');
      }
      if ($operation === 'archive') {
        $id = (int) ($_POST['act_id'] ?? 0);
        $service->archive($id, (string) ($_POST['reason'] ?? ''), $actor);
      } elseif ($operation === 'delete') {
        $id = (int) ($_POST['act_id'] ?? 0);
        $service->deleteRetired($id, $actor, $canDeleteAny);
      } elseif ($operation !== '') {
        throw new \DomainException('Operación de acta no válida.');
      }
      $data = $service->dashboardList($_POST, $this->maintenanceOwnRecordsEmployeeId());
      $view = new CompletionView();
      $message = $operation === 'archive'
        ? 'Acta archivada. Salió de pendientes, el caso sigue abierto y no se generó cobro.'
        : ($operation === 'delete' ? 'Acta eliminada permanentemente. No se cerró el caso ni se generó cobro.' : '');
      $this->jsonOk([
        'table_html' => $view->dashboardTable($data['items'], $service, $data['pagination'], $canDeleteAny, $this->maintenancePortfolioEmptyNote()),
        'kpis_html' => $view->dashboardKpis($data['stats'], (string) ($data['filters']['estado'] ?? 'pending')),
        'count' => (string) $data['count'],
        'message' => $message,
      ]);
    } catch (\DomainException $error) {
      $this->jsonFail($error->getMessage());
    }
  }

  /** @return array{user_id:int,employee_id:string,name:string,cargo:string,email:string,phone:string} */
  private function ticketCompletionActor(): array
  {
    $userId = Auth::userId();
    $actor = ['user_id' => $userId, 'employee_id' => (string) $userId, 'name' => Auth::user(), 'cargo' => 'Funcionario', 'email' => '', 'phone' => ''];
    if ($userId <= 0) {
      return $actor;
    }

    $schema = new SchemaInspector($this->db);
    $table = $this->db->table('jet_cct_funcionarios');
    if (!$schema->tableExists($table)) {
      return $actor;
    }

    $nameColumn = $schema->detectFirstExistingColumn($table, ['nombre', 'name', 'display_name']);
    $emailColumn = $schema->detectFirstExistingColumn($table, ['correo', 'correo_dian', 'email']);
    $phoneColumn = $schema->detectFirstExistingColumn($table, ['celular', 'celular_empleado', 'telefono', 'whatsapp']);
    $roleColumn = $schema->detectFirstExistingColumn($table, ['rol', 'gestion', 'cargo']);
    $employeeColumn = $schema->detectFirstExistingColumn($table, ['id_empleado']);
    $cargoColumn = $schema->detectFirstExistingColumn($table, ['id_cargo']);
    $cargoTable = $this->db->table('jet_cct_cargos');
    $hasCargoNames = $cargoColumn !== '' && $schema->tableExists($cargoTable) && $schema->columnExists($cargoTable, 'nombre_cargo');

    $select = [
      $employeeColumn !== '' ? "TRIM(COALESCE(f.`{$employeeColumn}`, '')) AS employee_id" : "'' AS employee_id",
      $nameColumn !== '' ? "TRIM(COALESCE(f.`{$nameColumn}`, '')) AS name" : "'' AS name",
      $emailColumn !== '' ? "TRIM(COALESCE(f.`{$emailColumn}`, '')) AS email" : "'' AS email",
      $phoneColumn !== '' ? "TRIM(COALESCE(f.`{$phoneColumn}`, '')) AS phone" : "'' AS phone",
      $roleColumn !== '' ? "TRIM(COALESCE(f.`{$roleColumn}`, '')) AS role_name" : "'' AS role_name",
      $hasCargoNames ? "TRIM(COALESCE(c.`nombre_cargo`, '')) AS cargo_name" : "'' AS cargo_name",
    ];
    $join = $hasCargoNames ? " LEFT JOIN `{$cargoTable}` c ON TRIM(COALESCE(f.`{$cargoColumn}`, '')) = CAST(c.`_ID` AS CHAR)" : '';
    $row = $this->db->getRow('SELECT ' . implode(', ', $select) . " FROM `{$table}` f{$join} WHERE f.`_ID` = ? LIMIT 1", [$userId]);
    if (!is_array($row)) {
      return $actor;
    }

    $actor['employee_id'] = trim((string) ($row['employee_id'] ?? '')) ?: $actor['employee_id'];
    $actor['name'] = trim((string) ($row['name'] ?? '')) ?: $actor['name'];
    $actor['email'] = trim((string) ($row['email'] ?? ''));
    $actor['phone'] = trim((string) ($row['phone'] ?? ''));
    $actor['cargo'] = trim((string) ($row['cargo_name'] ?? '')) ?: (trim((string) ($row['role_name'] ?? '')) ?: $actor['cargo']);
    return $actor;
  }

  private function canDeleteAnyTicketCompletionActs(): bool
  {
    return in_array(Auth::userCargo(), $this->dashboardPermissionAdminCargos(), true);
  }
}
