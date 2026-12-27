<?php

declare(strict_types=1);

namespace SCM\Modules\ServiciosInmobiliarios\Concerns;

use SCM\Core\Database;
use SCM\Modules\Pending\TicketPdfGenerator;
use SCM\Support\EmailQueue;
use SCM\Support\EmailTemplate;
use SCM\Support\SchemaInspector;

trait WorkflowCommandsConcern
{
  public function save(int $ticketPk, string $observacion, string $estadoTicket, string $estadoCotizacion, string $estadoAdministrativo, bool $cerrarTicket, array $notifyTargets = [], $evidencias = '', array $documentos = [], string $observacionCotizacion = '', string $motivoCotizacion = '', string $financiacionCotizacion = '', array $additionalEmails = [], int $financingTerm = 0): array
  {
    try { $additionalEmails = \SCM\Support\AdditionalEmailRecipients::parse($additionalEmails); }
    catch (\InvalidArgumentException $error) { return ['ok'=>'0','message'=>$error->getMessage()]; }
    $actError = \SCM\Modules\TicketCompletion\CompletionRepository::workflowError($this->db, $this->schema, $ticketPk, $cerrarTicket, $estadoAdministrativo);
    if ($actError !== '') {
      return ['ok' => '0', 'message' => $actError];
    }
    $ticketsTable      = $this->db->table('jet_cct_tickets');
    $seguimientoTable  = $this->db->table('jet_cct_seguimiento_ticket');
    $histFallbackTable = $this->db->table('jet_cct_historial_del_ticket');

    if ($ticketPk <= 0) {
      return ['ok' => '0', 'message' => 'Caso invalido.'];
    }
    if (!$this->schema->tableExists($ticketsTable)) {
      return ['ok' => '0', 'message' => 'No existe tabla de casos.'];
    }

    $ticket = $this->db->getRow(
      "SELECT * FROM `{$ticketsTable}` WHERE `_ID` = ? LIMIT 1",
      [$ticketPk]
    );
    if (!is_array($ticket)) {
      return ['ok' => '0', 'message' => 'Caso no encontrado.'];
    }
    // La respuesta de la cotización se revisa antes de guardar y avisar: si no procede, no queda el seguimiento a medias.
    if ($this->shouldSaveCotizacionResponse($estadoCotizacion)) {
      $quotes = $this->cotizacionesForResponse($ticketPk, $estadoCotizacion, $financiacionCotizacion, 0, $financingTerm);
      if ($quotes['ok'] !== '1') {
        return ['ok' => '0', 'message' => $quotes['message']];
      }
    }

    $nowTs    = time();
    $nowMysql = date('Y-m-d H:i:s', $nowTs);
    $userId   = \SCM\Core\Auth::userId();
    $userName = \SCM\Core\Auth::user();
    if ($userName === '') {
      $userName = $userId > 0 ? ('Usuario #' . $userId) : 'Visitante';
    }

    $effectiveEstadoTicket = $cerrarTicket ? 'Cerrado' : 'En proceso';

    $userInfo = $this->findFuncionario($userId);
    $employeeId = $this->employeeLogicalId($userId, $userInfo);
    $evidencias = is_array($evidencias) ? array_values(array_filter(array_map('strval', $evidencias))) : [trim((string) $evidencias)];
    $evidencias = array_values(array_filter($evidencias, static fn(string $url): bool => $url !== ''));
    $evidenciaUrl = (string) ($evidencias[0] ?? '');
    $documentos = array_values(array_filter($documentos, static function ($doc): bool {
      return is_array($doc) && trim((string) ($doc['archivo'] ?? $doc['media_archivo'] ?? '')) !== '';
    }));

    $currentSeg = isset($ticket['seguimientos']) ? (int) $ticket['seguimientos'] : 0;
    $ticketUpdate = [
      'seguimientos' => (string) ($currentSeg + 1),
      'tuvo_seguimiento' => 'Si',
      'fecha_seguimiento' => $nowTs,
      'fecha_actualizacion' => $nowTs,
      'cct_modified' => $nowMysql,
      'id_encargado_seguimiento' => $employeeId,
      'estado' => $effectiveEstadoTicket,
    ];
    if ($estadoAdministrativo !== '' && $estadoAdministrativo !== '__keep__') {
      $ticketUpdate['estado_administrativo'] = $estadoAdministrativo;
    }
    $ticketUpdate = $this->schema->filterTableData($ticketsTable, $ticketUpdate);
    if (!empty($ticketUpdate)) {
      $this->db->update($ticketsTable, $ticketUpdate, ['_ID' => $ticketPk]);
    }

    $segSaved = $this->insertSeguimientoTicket(
      $seguimientoTable,
      $ticket,
      $ticketPk,
      $observacion,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql,
      $evidenciaUrl
    );

    $histSaved = $this->insertHistorial(
      $histFallbackTable,
      $ticketPk,
      $observacion,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql,
      $effectiveEstadoTicket,
      $estadoCotizacion,
      $estadoAdministrativo,
      $evidencias,
      $documentos
    );

    $msg = 'Seguimiento guardado.';
    if ($effectiveEstadoTicket === 'Cerrado') {
      $msg .= ' Caso cerrado.';
    }
    $emailsSent = $this->notifySeguimiento($ticket, $observacion, $userName, $notifyTargets, 'seguimiento_ticket', $additionalEmails);
    if ($emailsSent > 0) {
      $msg .= ' Correos programados en cola: ' . $emailsSent . '.';
    }
    $cotRows = '0';
    if ($this->shouldSaveCotizacionResponse($estadoCotizacion)) {
      $cotResult = $this->saveCotizacionResponse(
        $ticketPk,
        $estadoCotizacion,
        $observacionCotizacion !== '' ? $observacionCotizacion : 'Ninguna',
        $motivoCotizacion,
        $financiacionCotizacion,
        $notifyTargets,
        0,
        false,
        $financingTerm
      );
      if (($cotResult['ok'] ?? '0') !== '1') {
        return $cotResult;
      }
      $cotRows = (string)($cotResult['cot_rows'] ?? '0');
      $msg .= ' Respuesta de cotizacion actualizada.';
    }

    return [
      'ok' => '1',
      'message' => $msg,
      'seg_saved' => $segSaved ? '1' : '0',
      'hist_saved' => $histSaved ? '1' : '0',
      'cot_rows' => $cotRows,
      'emails_sent' => (string)$emailsSent,
    ];
  }

  /**
   * @return array<string,string>
   */
  public function saveTicketResponse(int $ticketPk, string $respuesta, string $estadoAdministrativo, bool $cerrarTicket, array $notifyTargets = [], $imagenes = '', array $documentos = [], string $estadoCotizacion = '__keep__', string $observacionCotizacion = '', string $motivoCotizacion = '', string $financiacionCotizacion = '', bool $generarActaNoAccesoPreventiva = false, int $targetCotizacionId = 0, array $additionalEmails = [], bool $confirmedPendingActClose = false, int $financingTerm = 0): array
  {
    try { $additionalEmails = \SCM\Support\AdditionalEmailRecipients::parse($additionalEmails); }
    catch (\InvalidArgumentException $error) { return ['ok'=>'0','message'=>$error->getMessage()]; }
    $pendingAct = $cerrarTicket
      ?\SCM\Modules\TicketCompletion\CompletionRepository::pendingActForClose($this->db, $this->schema, $ticketPk)
      : null;
    if ($pendingAct && !$confirmedPendingActClose) {
      return [
        'ok' => '0',
        'code' => 'pending_act_close',
        'act_id' => (string) (int) $pendingAct['id'],
        'message' => 'Este caso tiene el acta #' . (int) $pendingAct['id'] . ' pendiente de firma.',
      ];
    }
    $actError = \SCM\Modules\TicketCompletion\CompletionRepository::workflowError($this->db, $this->schema, $ticketPk, $cerrarTicket, $estadoAdministrativo, false, $pendingAct !== null && $confirmedPendingActClose);
    if ($actError !== '') {
      return ['ok' => '0', 'message' => $actError];
    }
    $ticketsTable = $this->db->table('jet_cct_tickets');
    $histTable    = $this->db->table('jet_cct_historial_del_ticket');
    if ($ticketPk <= 0 || !$this->schema->tableExists($ticketsTable) || !$this->schema->tableExists($histTable)) {
      return ['ok' => '0', 'message' => 'No se pudo preparar la respuesta.'];
    }

    $ticket = $this->db->getRow("SELECT * FROM `{$ticketsTable}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]);
    if (!is_array($ticket)) {
      return ['ok' => '0', 'message' => 'Caso no encontrado.'];
    }
    if ($this->shouldSaveCotizacionResponse($estadoCotizacion)) {
      $quotes = $this->cotizacionesForResponse($ticketPk, $estadoCotizacion, $financiacionCotizacion, $targetCotizacionId, $financingTerm);
      if ($quotes['ok'] !== '1') {
        return ['ok' => '0', 'message' => $quotes['message']];
      }
    }

    $nowTs = time();
    $nowMysql = date('Y-m-d H:i:s', $nowTs);
    $userId = \SCM\Core\Auth::userId();
    $userName = \SCM\Core\Auth::user() ?: ($userId > 0 ? ('Usuario #' . $userId) : 'Sistema');
    $userInfo = $this->findFuncionario($userId);
    $employeeId = $this->employeeLogicalId($userId, $userInfo);
    $logicalTicket = trim((string)($ticket['id_ticket'] ?? ''));
    if ($logicalTicket === '') {
      $logicalTicket = (string)$ticketPk;
    }

    $imagenes = is_array($imagenes) ? array_values(array_filter(array_map('strval', $imagenes))) : [trim((string) $imagenes)];
    $imagenes = array_values(array_filter($imagenes, static fn(string $url): bool => $url !== ''));
    $documentos = array_values(array_filter($documentos, static function ($doc): bool {
      return is_array($doc) && trim((string) ($doc['archivo'] ?? $doc['media_archivo'] ?? '')) !== '';
    }));

    $generatedNoAccessNotice = null;
    $ticketForNoAccessNotice = $ticket;
    $attemptNoAccessNotice = 0;
    if ($generarActaNoAccesoPreventiva) {
      if (strcasecmp(trim($estadoAdministrativo), 'En espera de respuesta') !== 0) {
        return ['ok' => '0', 'message' => 'Para generar esta comunicacion selecciona el estado administrativo "En espera de respuesta".'];
      }
      if (!$this->isPreventivaTicket($ticket)) {
        return ['ok' => '0', 'message' => 'Esta comunicacion solo aplica para casos de revision preventiva.'];
      }
      $attemptNoAccessNotice = $this->nextPreventivaNoAccessAttempt($ticketPk, (string) ($ticket['archivos'] ?? ''));
      $tenantDisplayName = $this->resolveTicketTenantDisplayName($ticket);
      $ticketForNoAccessNotice = array_merge($ticket, $this->preventivaNoAccessCreatorData($userName, $userInfo), [
        'arrendatario' => $tenantDisplayName,
        '_scm_arrendatario_nombre_resuelto' => $tenantDisplayName,
        '_scm_no_access_attempt' => $attemptNoAccessNotice,
      ]);
      try {
        $generatedNoAccessNotice = (new TicketPdfGenerator())->generatePreventivaNoAccessNotice($ticketPk, $ticketForNoAccessNotice, $attemptNoAccessNotice);
        $url = trim((string) ($generatedNoAccessNotice['url'] ?? ''));
        if ($url === '') {
          throw new \RuntimeException('El PDF no retorno URL valida.');
        }
        $documentos[] = [
          'nombre_archivo' => (string) ($generatedNoAccessNotice['title'] ?? ('Comunicacion preventiva por no autorizacion de acceso #' . $attemptNoAccessNotice)),
          'media_archivo' => $url,
          'archivo' => $url,
        ];
      } catch (\Throwable $exception) {
        return ['ok' => '0', 'message' => 'No se pudo generar la comunicacion preventiva: ' . $exception->getMessage()];
      }
    }

    $histPayload = [
      'cct_status' => 'publish',
      'id_ticket' => $ticketPk,
      'fecha' => $nowTs,
      'nombre' => $userName,
      'correo' => (string)($userInfo['correo'] ?? $ticket['correo_empleado'] ?? ''),
      'celular' => (string)($userInfo['celular'] ?? $ticket['celular_empleado'] ?? ''),
      'respuesta' => $respuesta,
      'cct_author_id' => $employeeId,
      'cct_created' => $nowMysql,
      'cct_modified' => $nowMysql,
      'id_empleado' => $employeeId,
      'fue_editada' => 'No',
    ];
    if (count($imagenes) === 1) {
      $histPayload['imagen'] = $imagenes[0];
    } elseif (count($imagenes) > 1) {
      $histPayload['imagen'] = serialize($imagenes);
    }
    if (!empty($documentos)) {
      $histPayload['archivos'] = serialize($documentos);
    }
    $histPayload = $this->schema->filterTableData($histTable, $histPayload);
    if (empty($histPayload) || !$this->db->insert($histTable, $histPayload)) {
      return ['ok' => '0', 'message' => 'No se pudo guardar el historial.'];
    }

    $newEstado = $cerrarTicket ? 'Cerrado' : 'En proceso';
    $ticketUpdate = [
      'fecha_actualizacion' => $nowTs,
      'cct_modified' => $nowMysql,
      'estado' => $newEstado,
    ];
    if ($estadoAdministrativo !== '' && $estadoAdministrativo !== '__keep__') {
      $ticketUpdate['estado_administrativo'] = $estadoAdministrativo;
    }
    if (!empty($documentos)) {
      $ticketDocs = $this->ticketDocumentsFromRaw($ticket['archivos'] ?? '');
      foreach ($documentos as $doc) {
        $url = trim((string) ($doc['archivo'] ?? $doc['media_archivo'] ?? ''));
        if ($url === '') {
          continue;
        }
        $ticketDocs[] = [
          'nombre_archivo' => trim((string) ($doc['nombre_archivo'] ?? 'Documento')),
          'media_archivo' => $url,
          'archivo' => $url,
        ];
      }
      $ticketUpdate['archivos'] = serialize($this->uniqueTicketDocuments($ticketDocs));
    }
    if ($generatedNoAccessNotice !== null) {
      $noticeUrl = trim((string) ($generatedNoAccessNotice['url'] ?? ''));
      $ticketUpdate['acta_no_acceso_preventiva'] = $noticeUrl;
      $ticketUpdate['pdf_no_acceso_preventiva'] = $noticeUrl;
    }
    $ticketUpdate = $this->schema->filterTableData($ticketsTable, $ticketUpdate);
    if (!empty($ticketUpdate)) {
      $this->db->update($ticketsTable, $ticketUpdate, ['_ID' => $ticketPk]);
    }
    if ($pendingAct && $cerrarTicket) {
      (new \SCM\Modules\TicketCompletion\CompletionRepository($this->db, $this->schema))->audit(
        $ticketPk,
        'Caso cerrado manualmente con el acta #' . (int) $pendingAct['id'] . ' pendiente de firma. El acta sigue vigente: si el destinatario la firma, el caso quedará cerrado con el acta.',
        $userName,
        (string) $employeeId
      );
    }

    $responseDelivery = $generatedNoAccessNotice === null
      ? $this->notifyTicketResponse($ticket, $logicalTicket, $respuesta, $userName, $newEstado, $notifyTargets, $additionalEmails, (string) $employeeId)
      : ['email' => 0, 'whatsapp' => 0];
    $sent = $responseDelivery['email'];
    $noticeSent = 0;
    $noticeWhatsappSent = 0;
    if ($generatedNoAccessNotice !== null) {
      $noticeDelivery = $this->notifyPreventivaNoAccessNotice($ticketForNoAccessNotice, $logicalTicket, $generatedNoAccessNotice, $attemptNoAccessNotice, $userName, in_array('none', $notifyTargets, true) ? [] : $additionalEmails);
      $noticeSent = (int) ($noticeDelivery['email'] ?? 0);
      $noticeWhatsappSent = (int) ($noticeDelivery['whatsapp'] ?? 0);
    }
    $cotRows = '0';
    $extraMessage = '';
    if ($this->shouldSaveCotizacionResponse($estadoCotizacion)) {
      $cotResult = $this->saveCotizacionResponse(
        $ticketPk,
        $estadoCotizacion,
        $observacionCotizacion !== '' ? $observacionCotizacion : 'Ninguna',
        $motivoCotizacion,
        $financiacionCotizacion,
        $notifyTargets,
        $targetCotizacionId,
        false,
        $financingTerm
      );
      if (($cotResult['ok'] ?? '0') !== '1') {
        return $cotResult;
      }
      $cotRows = (string)($cotResult['cot_rows'] ?? '0');
      $extraMessage = ' Respuesta de cotizacion actualizada.';
    }
    return [
      'ok' => '1',
      'message' => 'Respuesta guardada.'
        . ($generatedNoAccessNotice !== null ? ' Comunicacion preventiva #' . $attemptNoAccessNotice . ' generada y anexada.' : '')
        . $extraMessage
        . (($sent + $noticeSent) > 0 ? ' Correos programados en cola: ' . ($sent + $noticeSent) . '.' : ' Sin correos programados.')
        . (($noticeWhatsappSent + $responseDelivery['whatsapp']) > 0 ? ' WhatsApp programados en cola: ' . ($noticeWhatsappSent + $responseDelivery['whatsapp']) . '.' : ''),
      'emails_sent' => (string)($sent + $noticeSent),
      'whatsapp_sent' => (string)($noticeWhatsappSent + $responseDelivery['whatsapp']),
      'cot_rows' => $cotRows,
      'no_access_attempt' => (string)$attemptNoAccessNotice,
      'no_access_notice_url' => $generatedNoAccessNotice !== null ? (string)($generatedNoAccessNotice['url'] ?? '') : '',
    ];
  }

  /**
   * Genera la comunicacion de seguimiento de reparaciones para cotizaciones enviadas
   * que siguen sin respuesta despues de 10 dias calendario.
   *
   * @return array<string,string>
   */
  public function generateRepairFollowupNotice(int $ticketPk, int $cotizacionId, string $observacion = ''): array
  {
    $ticketsTable = $this->db->table('jet_cct_tickets');
    $histTable = $this->db->table('jet_cct_historial_del_ticket');
    $cotTable = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if (
      $ticketPk <= 0
      || $cotizacionId <= 0
      || !$this->schema->tableExists($ticketsTable)
      || !$this->schema->tableExists($histTable)
      || !$this->schema->tableExists($cotTable)
    ) {
      return ['ok' => '0', 'message' => 'No se pudo preparar el seguimiento de reparaciones.'];
    }

    $ticket = $this->db->getRow("SELECT * FROM `{$ticketsTable}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]);
    if (!is_array($ticket)) {
      return ['ok' => '0', 'message' => 'Caso no encontrado.'];
    }

    $cotizacion = $this->fetchCotizacion($cotTable, (string) $cotizacionId);
    if (!is_array($cotizacion)) {
      return ['ok' => '0', 'message' => 'Cotizacion no encontrada.'];
    }
    if (!$this->cotizacionBelongsToTicket($ticket, $cotizacion, $ticketPk, $cotizacionId)) {
      return ['ok' => '0', 'message' => 'La cotizacion seleccionada no pertenece a este caso.'];
    }

    $estadoActual = strtolower(trim((string) ($cotizacion['estado'] ?? $cotizacion['estado_respuesta_cotizacion_mantenimiento'] ?? $cotizacion['estado_respuesta'] ?? '')));
    if (!in_array($estadoActual, ['', 'esperando respuesta'], true)) {
      return ['ok' => '0', 'message' => 'Solo se puede generar seguimiento si la cotizacion aun esta esperando respuesta.'];
    }

    if (!$this->cotizacionWasSent($cotizacion)) {
      return ['ok' => '0', 'message' => 'La cotizacion seleccionada no registra envio.'];
    }

    $sentTs = $this->cotizacionSentTimestamp($cotizacion);
    if ($sentTs <= 0) {
      return ['ok' => '0', 'message' => 'La cotizacion no tiene fecha de envio valida.'];
    }
    $elapsedDays = $this->elapsedCalendarDays($sentTs);
    if ($elapsedDays <= 10) {
      return ['ok' => '0', 'message' => 'La cotizacion aun no supera los 10 dias calendario desde su envio.'];
    }

    $nowTs = time();
    $nowMysql = date('Y-m-d H:i:s', $nowTs);
    $userId = \SCM\Core\Auth::userId();
    $userName = \SCM\Core\Auth::user() ?: ($userId > 0 ? ('Usuario #' . $userId) : 'Sistema');
    $userInfo = $this->findFuncionario($userId);
    $employeeId = $this->employeeLogicalId($userId, $userInfo);
    $attempt = $this->nextRepairFollowupAttempt($ticketPk, $cotizacionId, (string) ($ticket['archivos'] ?? ''));
    $logicalTicket = trim((string) ($ticket['id_ticket'] ?? ''));
    if ($logicalTicket === '') {
      $logicalTicket = (string) $ticketPk;
    }

    $ticketForNotice = array_merge($ticket, $this->preventivaNoAccessCreatorData($userName, $userInfo), [
      '_scm_repair_followup_attempt' => $attempt,
    ]);
    try {
      $notice = (new TicketPdfGenerator())->generateRepairFollowupNotice($ticketPk, $ticketForNotice, $cotizacion, $elapsedDays, $attempt);
      $url = trim((string) ($notice['url'] ?? ''));
      if ($url === '') {
        throw new \RuntimeException('El PDF no retorno URL valida.');
      }
    } catch (\Throwable $exception) {
      return ['ok' => '0', 'message' => 'No se pudo generar la comunicacion de seguimiento: ' . $exception->getMessage()];
    }

    $doc = [
      'nombre_archivo' => (string) ($notice['title'] ?? ('Seguimiento de reparaciones cotizacion #' . $cotizacionId)),
      'media_archivo' => (string) ($notice['url'] ?? ''),
      'archivo' => (string) ($notice['url'] ?? ''),
    ];
    $histText = trim($observacion);
    if ($histText === '') {
      $histText = 'Se genera seguimiento de reparaciones de la cotizacion #' . $cotizacionId . ' por no recibir respuesta despues de ' . $elapsedDays . ' dias calendario.';
    }
    $histSaved = $this->insertHistorial(
      $histTable,
      $ticketPk,
      $histText,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql,
      (string) ($ticket['estado'] ?? 'En proceso'),
      '__keep__',
      '__keep__',
      '',
      [$doc]
    );
    if (!$histSaved) {
      return ['ok' => '0', 'message' => 'No se pudo guardar el historial del seguimiento.'];
    }
    $propertyHistorySaved = $this->insertRepairFollowupPropertyHistory(
      $ticket,
      $cotizacion,
      $doc,
      $histText,
      $userName,
      $employeeId,
      $nowTs,
      $nowMysql,
      $ticketPk,
      $cotizacionId
    );

    $ticketDocs = $this->ticketDocumentsFromRaw($ticket['archivos'] ?? '');
    $ticketDocs[] = $doc;
    $ticketUpdate = [
      'archivos' => serialize($this->uniqueTicketDocuments($ticketDocs)),
      'fecha_actualizacion' => $nowTs,
      'cct_modified' => $nowMysql,
      'tuvo_seguimiento' => 'Si',
      'fecha_seguimiento' => $nowTs,
      'id_encargado_seguimiento' => $employeeId,
    ];
    if (isset($ticket['seguimientos'])) {
      $ticketUpdate['seguimientos'] = (string) ((int) $ticket['seguimientos'] + 1);
    }
    $ticketUpdate = $this->schema->filterTableData($ticketsTable, $ticketUpdate);
    if (!empty($ticketUpdate)) {
      $this->db->update($ticketsTable, $ticketUpdate, ['_ID' => $ticketPk]);
    }

    $delivery = $this->notifyRepairFollowupNotice($ticketForNotice, $cotizacion, $logicalTicket, $notice, $attempt, $elapsedDays, $userName);
    $emailSent = (int) ($delivery['email'] ?? 0);
    $whatsappSent = (int) ($delivery['whatsapp'] ?? 0);

    return [
      'ok' => '1',
      'message' => 'Seguimiento de reparaciones #' . $attempt . ' generado y anexado.'
        . ($propertyHistorySaved ? ' Reporte del inmueble creado.' : '')
        . ($emailSent > 0 ? ' Correos programados en cola: ' . $emailSent . '.' : ' Sin correos programados.')
        . ($whatsappSent > 0 ? ' WhatsApp programados en cola: ' . $whatsappSent . '.' : ''),
      'emails_sent' => (string) $emailSent,
      'whatsapp_sent' => (string) $whatsappSent,
      'attempt' => (string) $attempt,
      'notice_url' => (string) ($notice['url'] ?? ''),
      'elapsed_days' => (string) $elapsedDays,
      'property_history_saved' => $propertyHistorySaved ? '1' : '0',
    ];
  }

  /** @param array<string,mixed> $ticket @param array<string,mixed> $cotizacion @param array<string,string> $doc */
  private function insertRepairFollowupPropertyHistory(array $ticket, array $cotizacion, array $doc, string $histText, string $userName, string $employeeId, int $nowTs, string $nowMysql, int $ticketPk, int $cotizacionId): bool
  {
    $histTable = $this->db->table('jet_cct_historial_del_inmueble');
    if (!$this->schema->tableExists($histTable)) {
      return false;
    }

    $logicalTicket = $this->firstNonEmpty([$ticket['id_ticket'] ?? '', $ticketPk]);
    $propertyId = $this->firstNonEmpty([
      $ticket['id_inmueble'] ?? '',
      $cotizacion['id_inmueble'] ?? '',
      $ticket['inmueble'] ?? '',
      $cotizacion['inmueble'] ?? '',
    ]);
    $propertyDataId = $this->firstNonEmpty([
      $ticket['id_inmueble_data'] ?? '',
      $cotizacion['id_inmueble_data'] ?? '',
      $propertyId,
    ]);
    if ($propertyId === '' && $propertyDataId === '') {
      return false;
    }

    $detail = $histText !== ''
      ? $histText
      : 'Se genera seguimiento de reparaciones de la cotizacion #' . $cotizacionId . '.';
    $documents = serialize([$doc]);
    $payload = [
      'cct_status' => 'publish',
      'cct_author_id' => $employeeId,
      'cct_created' => $nowMysql,
      'cct_modified' => $nowMysql,
      'id_ticket' => $logicalTicket,
      'id_inmueble' => $propertyId,
      'id_inmueble_data' => $propertyDataId,
      'id_empleado' => $employeeId,
      'fecha' => $nowTs,
      'tipo_reporte' => 'Seguimiento de reparaciones',
      'tipo_de_reporte_his' => 'Seguimiento de reparaciones',
      'observacion' => $detail,
      'observacion_his' => $detail,
      'funcionario' => $userName,
      'reporte_realizado_por_his' => $userName,
      'id_cotizacion_mantenimiento' => (string) $cotizacionId,
      'archivos' => $documents,
    ];
    $payload = $this->schema->filterTableData($histTable, $payload);
    return !empty($payload) && $this->db->insert($histTable, $payload);
  }

  /** @param array<string,mixed> $ticket @param array<string,mixed> $cotizacion */
  private function cotizacionBelongsToTicket(array $ticket, array $cotizacion, int $ticketPk, int $cotizacionId): bool
  {
    $quoteIds = $this->splitIds((string) ($ticket['id_cotizacion_mantenimiento'] ?? ''));
    if (in_array((string) $cotizacionId, $quoteIds, true)) {
      return true;
    }

    $ticketRefs = array_values(array_filter(array_map('strval', [
      $ticketPk,
      $ticket['id_ticket'] ?? '',
    ]), static fn(string $value): bool => trim($value) !== ''));
    $quoteTicket = trim((string) ($cotizacion['id_ticket'] ?? ''));
    return $quoteTicket !== '' && in_array($quoteTicket, $ticketRefs, true);
  }

  /** @param array<string,mixed> $cotizacion */
  private function cotizacionWasSent(array $cotizacion): bool
  {
    foreach (['se_envio', 'fue_enviada_cotizacion_mantenimiento', 'fue_enviada'] as $field) {
      $value = strtolower(trim((string) ($cotizacion[$field] ?? '')));
      if (in_array($value, ['si', 'sí', '1', 'true', 'enviada', 'enviado', 'fue enviada'], true)) {
        return true;
      }
    }
    return $this->cotizacionSentTimestamp($cotizacion) > 0;
  }

  /** @param array<string,mixed> $cotizacion */
  private function cotizacionSentTimestamp(array $cotizacion): int
  {
    foreach (['fecha_envio', 'fecha_envio_cotizacion_mantenimiento', 'fecha_enviada', 'fecha_envio_correo'] as $field) {
      $ts = $this->parseFlexibleTimestamp($cotizacion[$field] ?? '');
      if ($ts > 0) {
        return $ts;
      }
    }
    return 0;
  }

  private function parseFlexibleTimestamp($value): int
  {
    $text = trim((string) $value);
    if ($text === '') {
      return 0;
    }
    if (preg_match('/^\d{13}$/', $text)) {
      return (int) floor(((int) $text) / 1000);
    }
    if (preg_match('/^\d{10}$/', $text)) {
      return (int) $text;
    }
    $ts = strtotime($text);
    return $ts > 0 ? $ts : 0;
  }

  private function elapsedCalendarDays(int $fromTs): int
  {
    if ($fromTs <= 0) {
      return 0;
    }
    $today = new \DateTimeImmutable('today');
    $from = (new \DateTimeImmutable('@' . $fromTs))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    $fromDay = $from->setTime(0, 0, 0);
    if ($fromDay > $today) {
      return 0;
    }
    return (int) $fromDay->diff($today)->days;
  }

  private function nextRepairFollowupAttempt(int $ticketPk, int $cotizacionId, string $rawTicketDocuments): int
  {
    $count = 0;
    foreach ($this->ticketDocumentsFromRaw($rawTicketDocuments) as $doc) {
      $text = $this->normalizePreventivaNoAccessText(implode(' ', [
        (string) ($doc['nombre_archivo'] ?? ''),
        (string) ($doc['archivo'] ?? $doc['media_archivo'] ?? ''),
      ]));
      if ($this->looksLikeRepairFollowupNotice($text, $cotizacionId)) {
        $count++;
        $count = max($count, $this->preventivaNoAccessAttemptNumber($text));
      }
    }

    $histTable = $this->db->table('jet_cct_historial_del_ticket');
    if (
      $this->schema->tableExists($histTable)
      && $this->schema->columnExists($histTable, 'id_ticket')
      && $this->schema->columnExists($histTable, 'respuesta')
    ) {
      $rows = $this->db->getResults("SELECT * FROM `{$histTable}` WHERE `id_ticket` = ?", [$ticketPk]);
      foreach (is_array($rows) ? $rows : [] as $row) {
        if (!is_array($row)) {
          continue;
        }
        $text = $this->normalizePreventivaNoAccessText(implode(' ', [
          (string) ($row['respuesta'] ?? ''),
          (string) ($row['observacion'] ?? ''),
          (string) ($row['descripcion'] ?? ''),
          (string) ($row['archivos'] ?? ''),
        ]));
        if ($this->looksLikeRepairFollowupNotice($text, $cotizacionId)) {
          $count++;
          $count = max($count, $this->preventivaNoAccessAttemptNumber($text));
        }
      }
    }

    return $count + 1;
  }

  private function looksLikeRepairFollowupNotice(string $text, int $cotizacionId): bool
  {
    if (strpos($text, 'seguimiento de reparaciones') === false && strpos($text, 'seguimiento reparaciones') === false) {
      return false;
    }
    if ($cotizacionId <= 0) {
      return true;
    }
    return strpos($text, 'cotizacion #' . $cotizacionId) !== false
      || strpos($text, 'cotizacion_' . $cotizacionId) !== false
      || strpos($text, 'cotizacion ' . $cotizacionId) !== false
      || strpos($text, (string) $cotizacionId) !== false;
  }

  /** @param array<string,mixed> $ticket */
  private function isPreventivaTicket(array $ticket): bool
  {
    $hayPreventiva = trim((string) ($ticket['id_revision_preventiva'] ?? '')) !== '';
    $texto = strtolower(trim((string) (($ticket['tema_ayuda'] ?? '') . ' ' . ($ticket['asunto'] ?? '') . ' ' . ($ticket['descripcion'] ?? ''))));
    return $hayPreventiva || strpos($texto, 'preventiva') !== false;
  }

  private function nextPreventivaNoAccessAttempt(int $ticketPk, string $rawTicketDocuments): int
  {
    $count = 0;
    foreach ($this->ticketDocumentsFromRaw($rawTicketDocuments) as $doc) {
      $label = $this->normalizePreventivaNoAccessText((string) ($doc['nombre_archivo'] ?? ''));
      $url = $this->normalizePreventivaNoAccessText((string) ($doc['archivo'] ?? $doc['media_archivo'] ?? ''));
      if ($this->looksLikePreventivaNoAccessNotice($label . ' ' . $url)) {
        $count++;
        $count = max($count, $this->preventivaNoAccessAttemptNumber($label));
      }
    }

    $histTable = $this->db->table('jet_cct_historial_del_ticket');
    if (
      $this->schema->tableExists($histTable)
      && $this->schema->columnExists($histTable, 'id_ticket')
      && $this->schema->columnExists($histTable, 'respuesta')
    ) {
      $rows = $this->db->getResults("SELECT * FROM `{$histTable}` WHERE `id_ticket` = ?", [$ticketPk]);
      $historyCount = 0;
      foreach (is_array($rows) ? $rows : [] as $row) {
        if (!is_array($row)) {
          continue;
        }
        $text = $this->normalizePreventivaNoAccessText(implode(' ', [
          (string) ($row['respuesta'] ?? ''),
          (string) ($row['observacion'] ?? ''),
          (string) ($row['descripcion'] ?? ''),
          (string) ($row['nombre'] ?? ''),
          (string) ($row['estado_administrativo'] ?? ''),
          (string) ($row['estado_admin_ticket'] ?? ''),
          (string) ($row['estado_admin'] ?? ''),
        ]));
        if ($this->looksLikePreventivaNoAccessNotice($text) || $this->looksLikePreventivaNoAccessLegacyAttempt($text)) {
          $historyCount++;
          $historyCount = max($historyCount, $this->preventivaNoAccessAttemptNumber($text));
        }
      }
      $count = max($count, $historyCount);
    }

    return $count + 1;
  }

  /** @param array<string,mixed> $userInfo @return array<string,string> */
  private function preventivaNoAccessCreatorData(string $userName, array $userInfo): array
  {
    $name = $this->firstNonEmpty([
      $userInfo['nombre'] ?? '',
      $userInfo['nombre_empleado'] ?? '',
      $userInfo['empleado'] ?? '',
      $userInfo['nombre_funcionario'] ?? '',
      $userName,
    ]);
    $phone = $this->firstNonEmpty([
      $userInfo['celular'] ?? '',
      $userInfo['celular_empleado'] ?? '',
      $userInfo['telefono'] ?? '',
      $userInfo['whatsapp'] ?? '',
    ]);
    $email = $this->firstNonEmpty([
      $userInfo['correo'] ?? '',
      $userInfo['correo_empleado'] ?? '',
      $userInfo['email'] ?? '',
    ]);
    $cargo = $this->firstNonEmpty([
      $userInfo['nombre_cargo'] ?? '',
      $userInfo['cargo'] ?? '',
      $userInfo['cargo_funcionario'] ?? '',
      $this->cargoNameById((string) ($userInfo['id_cargo'] ?? '')),
      'Control Servicios Inmobiliarios',
    ]);

    return [
      'nombre_creador_ticket' => $name !== '' ? $name : 'Funcionario',
      'celular_creador_ticket' => $phone,
      'correo_creador_ticket' => $email,
      'cargo_creador_ticket' => $cargo,
    ];
  }

  private function cargoNameById(string $cargoId): string
  {
    $cargoId = trim($cargoId);
    if ($cargoId === '') {
      return '';
    }
    $table = $this->db->table('jet_cct_cargos');
    if (!$this->schema->tableExists($table) || !$this->schema->columnExists($table, '_ID') || !$this->schema->columnExists($table, 'nombre_cargo')) {
      return '';
    }
    return trim((string) ($this->db->getVar("SELECT `nombre_cargo` FROM `{$table}` WHERE `_ID` = ? LIMIT 1", [$cargoId]) ?? ''));
  }

  private function normalizePreventivaNoAccessText(string $text): string
  {
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = strtr($text, [
      'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
      'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
    ]);
    return strtolower($text);
  }

  private function looksLikePreventivaNoAccessNotice(string $text): bool
  {
    return strpos($text, 'preventiva') !== false
      && (
        strpos($text, 'no autorizacion') !== false
        || strpos($text, 'no permitir acceso') !== false
        || strpos($text, 'no acceso') !== false
      );
  }

  private function looksLikePreventivaNoAccessLegacyAttempt(string $text): bool
  {
    $hasWaitingState = strpos($text, 'en espera de respuesta') !== false;
    $hasAccessSignal = strpos($text, 'autorizacion') !== false
      || strpos($text, 'autoriza') !== false
      || strpos($text, 'acceso') !== false
      || strpos($text, 'coordinar') !== false
      || strpos($text, 'visita') !== false
      || strpos($text, 'no responde') !== false
      || strpos($text, 'sin respuesta') !== false;

    return $hasWaitingState || $hasAccessSignal;
  }

  private function preventivaNoAccessAttemptNumber(string $text): int
  {
    if (preg_match('/(?:#|no\\.?|numero)\\s*(\\d{1,3})/i', $text, $match)) {
      $number = max(0, (int) $match[1]);
      return $number <= 50 ? $number : 0;
    }
    return 0;
  }

  /** @param mixed $raw @return array<int,array{nombre_archivo:string,media_archivo:string,archivo:string}> */
  private function ticketDocumentsFromRaw($raw): array
  {
    if (is_array($raw)) {
      $items = $raw;
    } else {
      $text = trim((string) $raw);
      if ($text === '') {
        return [];
      }
      $decoded = preg_match('/^[aObis]:/', $text) ? @unserialize($text, ['allowed_classes' => false]) : null;
      $items = is_array($decoded) ? $decoded : [$text];
    }

    $out = [];
    foreach ($items as $item) {
      $url = is_array($item) ? trim((string) ($item['archivo'] ?? $item['media_archivo'] ?? $item['url'] ?? '')) : trim((string) $item);
      if ($url === '') {
        continue;
      }
      $label = is_array($item) ? trim((string) ($item['nombre_archivo'] ?? $item['titulo'] ?? '')) : '';
      if ($label === '') {
        $label = 'Documento';
      }
      $out[] = ['nombre_archivo' => $label, 'media_archivo' => $url, 'archivo' => $url];
    }
    return $out;
  }

  /** @param array<int,array{nombre_archivo:string,media_archivo:string,archivo:string}> $documents */
  private function uniqueTicketDocuments(array $documents): array
  {
    $seen = [];
    $out = [];
    foreach ($documents as $doc) {
      $url = trim((string) ($doc['archivo'] ?? $doc['media_archivo'] ?? ''));
      if ($url === '' || isset($seen[$url])) {
        continue;
      }
      $seen[$url] = true;
      $out[] = [
        'nombre_archivo' => trim((string) ($doc['nombre_archivo'] ?? 'Documento')),
        'media_archivo' => $url,
        'archivo' => $url,
      ];
    }
    return $out;
  }

  /**
   * @return array<string,string>
   */
  public function postponeTicket(int $ticketPk, string $observacion, array $notifyTargets = [], $evidencias = '', array $documentos = []): array
  {
    $actError = \SCM\Modules\TicketCompletion\CompletionRepository::workflowError($this->db, $this->schema, $ticketPk, true);
    if ($actError !== '') {
      return ['ok' => '0', 'message' => $actError];
    }
    $ticketsTable = $this->db->table('jet_cct_tickets');
    $seguimientoTable = $this->db->table('jet_cct_seguimiento_ticket');
    $histTable = $this->db->table('jet_cct_historial_del_ticket');
    if ($ticketPk <= 0 || !$this->schema->tableExists($ticketsTable) || !$this->schema->tableExists($histTable)) {
      return ['ok' => '0', 'message' => 'No se pudo preparar la postergacion.'];
    }

    $ticket = $this->db->getRow("SELECT * FROM `{$ticketsTable}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]);
    if (!is_array($ticket)) {
      return ['ok' => '0', 'message' => 'Caso no encontrado.'];
    }

    $nowTs = time();
    $nowMysql = date('Y-m-d H:i:s', $nowTs);
    $userId = \SCM\Core\Auth::userId();
    $userName = \SCM\Core\Auth::user() ?: ($userId > 0 ? ('Usuario #' . $userId) : 'Sistema');
    $userInfo = $this->findFuncionario($userId);
    $employeeId = $this->employeeLogicalId($userId, $userInfo);
    $histObservacion = 'Caso postergado: ' . $observacion;

    $evidencias = is_array($evidencias) ? array_values(array_filter(array_map('strval', $evidencias))) : [trim((string) $evidencias)];
    $evidencias = array_values(array_filter($evidencias, static fn(string $url): bool => $url !== ''));
    $evidenciaUrl = (string) ($evidencias[0] ?? '');
    $documentos = array_values(array_filter($documentos, static function ($doc): bool {
      return is_array($doc) && trim((string) ($doc['archivo'] ?? $doc['media_archivo'] ?? '')) !== '';
    }));

    $histSaved = $this->insertHistorial(
      $histTable,
      $ticketPk,
      $histObservacion,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql,
      'En proceso',
      '__keep__',
      'Postergado',
      $evidencias,
      $documentos
    );
    if (!$histSaved) {
      return ['ok' => '0', 'message' => 'No se pudo guardar el historial de postergacion.'];
    }

    $currentSeg = isset($ticket['seguimientos']) ? (int) $ticket['seguimientos'] : 0;
    $ticketUpdate = [
      'seguimientos' => (string) ($currentSeg + 1),
      'tuvo_seguimiento' => 'Si',
      'fecha_seguimiento' => $nowTs,
      'fecha_actualizacion' => $nowTs,
      'cct_modified' => $nowMysql,
      'id_encargado_seguimiento' => $employeeId,
      'estado' => 'En proceso',
      'estado_administrativo' => 'Postergado',
      'estado_admin_ticket' => 'Postergado',
      'estado_admin' => 'Postergado',
    ];
    $ticketUpdate = $this->schema->filterTableData($ticketsTable, $ticketUpdate);
    if (!empty($ticketUpdate)) {
      $this->db->update($ticketsTable, $ticketUpdate, ['_ID' => $ticketPk]);
    }

    $segSaved = $this->insertSeguimientoTicket(
      $seguimientoTable,
      $ticket,
      $ticketPk,
      $histObservacion,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql,
      $evidenciaUrl
    );

    $sent = $this->notifySeguimiento($ticket, $histObservacion, $userName, $notifyTargets, 'postergar_ticket');
    return [
      'ok' => '1',
      'message' => 'Caso postergado.' . ($sent > 0 ? ' Correos programados en cola: ' . $sent . '.' : ' Sin correos programados.'),
      'seg_saved' => $segSaved ? '1' : '0',
      'hist_saved' => '1',
      'emails_sent' => (string)$sent,
    ];
  }

  /**
   * @return array<string,string>
   */
  public function activateTicket(int $ticketPk, string $motivo): array
  {
    $actError = \SCM\Modules\TicketCompletion\CompletionRepository::workflowError($this->db, $this->schema, $ticketPk, false, 'Nuevo', true);
    if ($actError !== '') {
      return ['ok' => '0', 'message' => $actError];
    }
    $ticketsTable = $this->db->table('jet_cct_tickets');
    $seguimientoTable = $this->db->table('jet_cct_seguimiento_ticket');
    $histTable = $this->db->table('jet_cct_historial_del_ticket');
    if ($ticketPk <= 0 || !$this->schema->tableExists($ticketsTable) || !$this->schema->tableExists($histTable)) {
      return ['ok' => '0', 'message' => 'No se pudo preparar la activacion.'];
    }

    $ticket = $this->db->getRow("SELECT * FROM `{$ticketsTable}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]);
    if (!is_array($ticket)) {
      return ['ok' => '0', 'message' => 'Caso no encontrado.'];
    }

    $nowTs = time();
    $nowMysql = date('Y-m-d H:i:s', $nowTs);
    $userId = \SCM\Core\Auth::userId();
    $userName = \SCM\Core\Auth::user() ?: ($userId > 0 ? ('Usuario #' . $userId) : 'Sistema');
    $userInfo = $this->findFuncionario($userId);
    $employeeId = $this->employeeLogicalId($userId, $userInfo);
    $histObservacion = 'Caso activado: ' . $motivo;

    $histSaved = $this->insertHistorial(
      $histTable,
      $ticketPk,
      $histObservacion,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql,
      'En proceso',
      '__keep__',
      'Nuevo'
    );
    if (!$histSaved) {
      return ['ok' => '0', 'message' => 'No se pudo guardar el historial de activacion.'];
    }

    $currentSeg = isset($ticket['seguimientos']) ? (int) $ticket['seguimientos'] : 0;
    $ticketUpdate = [
      'seguimientos' => (string) ($currentSeg + 1),
      'tuvo_seguimiento' => 'Si',
      'fecha_seguimiento' => $nowTs,
      'fecha_actualizacion' => $nowTs,
      'cct_modified' => $nowMysql,
      'id_encargado_seguimiento' => $employeeId,
      'estado' => 'En proceso',
      'estado_administrativo' => 'Nuevo',
      'estado_admin_ticket' => 'Nuevo',
      'estado_admin' => 'Nuevo',
    ];
    $ticketUpdate = $this->schema->filterTableData($ticketsTable, $ticketUpdate);
    if (!empty($ticketUpdate)) {
      $this->db->update($ticketsTable, $ticketUpdate, ['_ID' => $ticketPk]);
    }

    $segSaved = $this->insertSeguimientoTicket(
      $seguimientoTable,
      $ticket,
      $ticketPk,
      $histObservacion,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql
    );

    return [
      'ok' => '1',
      'message' => 'Caso activado.',
      'seg_saved' => $segSaved ? '1' : '0',
      'hist_saved' => '1',
      'emails_sent' => '0',
    ];
  }

  /**
   * Inserta un registro en el historial del caso (jet_cct_historial_del_ticket).
   * Se usa para registrar acciones automáticas como un traslado de caso.
   */
  public function addSeguimientoEntry(array $ticket, int $ticketPk, string $observacion): bool
  {
    $histTable = $this->db->table('jet_cct_historial_del_ticket');
    $nowTs    = time();
    $nowMysql = date('Y-m-d H:i:s', $nowTs);
    $userId   = \SCM\Core\Auth::userId();
    $userName = \SCM\Core\Auth::user();
    if ($userName === '') {
      $userName = $userId > 0 ? ('Usuario #' . $userId) : 'Sistema';
    }
    $userInfo   = $this->findFuncionario($userId);
    $employeeId = $this->employeeLogicalId($userId, $userInfo);

    return $this->insertHistorial(
      $histTable,
      $ticketPk,
      $observacion,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql,
      'Trasladado',
      '__keep__',
      'Trasladado'
    );
  }

  private function insertSeguimientoTicket(string $seguimientoTable, array $ticket, int $ticketPk, string $observacion, int $userId, string $employeeId, string $userName, int $nowTs, string $nowMysql, string $evidenciaUrl = ''): bool
  {
    if (!$this->schema->tableExists($seguimientoTable)) {
      return false;
    }

    $payload = [
      'cct_status' => 'publish',
      'id_ticket' => $this->firstNonEmpty([$ticket['id_ticket'] ?? '', $ticketPk]),
      'fecha' => $nowTs,
      'nombre' => $userName,
      'observacion' => $observacion,
      'cct_author_id' => $employeeId,
      'cct_created' => $nowMysql,
      'cct_modified' => $nowMysql,
      'id_coordinador' => $employeeId,
      'id_empleado' => $this->ticketEmployeeId($ticket, $employeeId),
    ];
    if ($evidenciaUrl !== '') {
      $payload['evidencia'] = $evidenciaUrl;
    }

    $payload = $this->schema->filterTableData($seguimientoTable, $payload);
    if (empty($payload)) {
      return false;
    }

    return $this->db->insert($seguimientoTable, $payload);
  }

  /**
   * Cotizaciones del caso que se pueden responder ahora, o el motivo por el que no.
   * @return array{ok:string,message:string,ticket:array<string,mixed>,ids:list<string>}
   */
  private function cotizacionesForResponse(int $ticketPk, string $estado, string $financiacion, int $targetCotizacionId, int $financingTerm): array
  {
    $fail = static fn(string $message): array => ['ok' => '0', 'message' => $message, 'ticket' => [], 'ids' => []];
    $ticketsTable = $this->db->table('jet_cct_tickets');
    $cotTable = $this->db->table('jet_cct_cotizacion_mantenimiento');
    if ($ticketPk <= 0 || !$this->schema->tableExists($ticketsTable) || !$this->schema->tableExists($cotTable)) {
      return $fail('No se pudo preparar la respuesta de cotizacion.');
    }
    $ticket = $this->db->getRow("SELECT * FROM `{$ticketsTable}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]);
    if (!is_array($ticket)) {
      return $fail('Caso no encontrado.');
    }
    $cotIds = $this->splitIds((string)($ticket['id_cotizacion_mantenimiento'] ?? ''));
    if (empty($cotIds)) {
      return $fail('Este caso no tiene cotizacion asociada.');
    }
    if ($targetCotizacionId > 0) {
      $target = (string) $targetCotizacionId;
      if (!in_array($target, $cotIds, true)) {
        $targetCotizacion = $this->fetchCotizacion($cotTable, $target);
        if (!is_array($targetCotizacion) || !$this->cotizacionBelongsToTicket($ticket, $targetCotizacion, $ticketPk, $targetCotizacionId)) {
          return $fail('La cotizacion seleccionada no pertenece a este caso.');
        }
      }
      $cotIds = [$target];
    }
    $pendingCotIds = [];
    foreach ($cotIds as $cotId) {
      $cotizacionActual = $this->fetchCotizacion($cotTable, (string) $cotId);
      if (!is_array($cotizacionActual)) {
        continue;
      }
      $estadoActual = strtolower(trim((string) ($cotizacionActual['estado'] ?? $cotizacionActual['estado_respuesta_cotizacion_mantenimiento'] ?? '')));
      if (in_array($estadoActual, ['', 'esperando respuesta'], true)) {
        $pendingCotIds[] = (string) $cotId;
      }
    }
    if (empty($pendingCotIds)) {
      return $fail('Solo se puede cambiar una cotizacion sin estado o en Esperando respuesta.');
    }
    $cotIds = $pendingCotIds;
    // Con financiación "Sí" se elige a cuántos meses (hasta el máximo del propietario).
    if ($estado === 'Aprobada' && strtolower(trim($financiacion)) === 'si') {
      try {
        (new \SCM\Modules\OwnerCredits\OwnerCreditService($this->db, null, $this->schema))->assertQuoteTerm((int) $cotIds[0], $financingTerm);
      } catch (\DomainException $error) {
        return $fail($error->getMessage());
      }
    }
    return ['ok' => '1', 'message' => '', 'ticket' => $ticket, 'ids' => $cotIds];
  }

  private function shouldSaveCotizacionResponse(string $estadoCotizacion): bool
  {
    return in_array(trim($estadoCotizacion), ['Aprobada', 'Desaprobada'], true);
  }

  private function insertCotizacionResponseTicketHistory(array $ticket, int $ticketPk, array $cotIds, string $estado, string $observacion, string $motivo, string $financiacion, int $userId, string $employeeId, string $userName, int $nowTs, string $nowMysql): bool
  {
    $histTable = $this->db->table('jet_cct_historial_del_ticket');
    if (!$this->schema->tableExists($histTable)) {
      return false;
    }

    $quoteLabel = '';
    $cotIds = array_values(array_filter(array_map('strval', $cotIds), static fn(string $id): bool => trim($id) !== ''));
    if (!empty($cotIds)) {
      $quoteLabel = ' #' . implode(', #', $cotIds);
    }

    $detail = 'Respuesta de cotizacion de mantenimiento' . $quoteLabel . ': ' . $estado . '.';
    $cleanObservation = trim(wp_strip_all_tags($observacion));
    if ($cleanObservation !== '' && strcasecmp($cleanObservation, 'Ninguna') !== 0 && strcasecmp($cleanObservation, 'No aplica') !== 0) {
      $detail .= ' Observacion: ' . $cleanObservation . '.';
    }
    $motivo = trim($motivo);
    if ($estado === 'Desaprobada' && $motivo !== '' && strcasecmp($motivo, 'No aplica') !== 0) {
      $detail .= ' Motivo: ' . $motivo . '.';
    }
    $financiacion = trim($financiacion);
    if ($estado === 'Aprobada' && $financiacion !== '' && strcasecmp($financiacion, 'No aplica / sin respuesta') !== 0) {
      $detail .= ' Financiacion: ' . $financiacion . '.';
    }

    return $this->insertHistorial(
      $histTable,
      $ticketPk,
      $detail,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql,
      (string) ($ticket['estado'] ?? '__keep__'),
      $estado,
      '__keep__'
    );
  }

  /**
   * @return array<string,string>
   */
  public function saveCotizacionResponse(int $ticketPk, string $estado, string $observacion, string $motivo, string $financiacion, array $notifyTargets = [], int $targetCotizacionId = 0, bool $writeTicketHistory = true, int $financingTerm = 0): array
  {
    $quotes = $this->cotizacionesForResponse($ticketPk, $estado, $financiacion, $targetCotizacionId, $financingTerm);
    if ($quotes['ok'] !== '1') {
      return ['ok' => '0', 'message' => $quotes['message']];
    }
    $ticketsTable = $this->db->table('jet_cct_tickets');
    $cotTable = $this->db->table('jet_cct_cotizacion_mantenimiento');
    $ticket = $quotes['ticket'];
    $cotIds = $quotes['ids'];

    $nowTs = time();
    $nowMysql = date('Y-m-d H:i:s', $nowTs);
    $userId = \SCM\Core\Auth::userId();
    $userName = \SCM\Core\Auth::user() ?: ($userId > 0 ? ('Usuario #' . $userId) : 'Sistema');
    $userInfo = $this->findFuncionario($userId);
    $employeeId = $this->employeeLogicalId($userId, $userInfo);
    $cotUpdate = [
      'estado' => $estado,
      'estado_respuesta_cotizacion_mantenimiento' => $estado,
      'fecha_respuesta' => $nowTs,
      'observacion_respuesta' => $observacion,
      'motivo' => $motivo,
      'financiacion' => $financiacion,
      'tuvo_seguimiento' => 'Si',
      'fecha_seguimiento' => $nowTs,
      'cct_modified' => $nowMysql,
      // Quien creó la cotización no cambia al responderla: quién registró la respuesta queda en los historiales.
    ];
    $cotUpdate = $this->schema->filterTableData($cotTable, $cotUpdate);
    $updated = $this->updateCotizacionesByIds($cotTable, $cotIds, $cotUpdate);

    $ticketUpdate = [
      'estado_respuesta_cotizacion_mantenimiento' => $estado,
      'fecha_respuesta_cotizacion_mantenimiento' => $nowTs,
      'fecha_actualizacion' => $nowTs,
      'cct_modified' => $nowMysql,
      'id_encargado_seguimiento' => $employeeId,
    ];
    $ticketUpdate = $this->schema->filterTableData($ticketsTable, $ticketUpdate);
    if (!empty($ticketUpdate)) {
      $this->db->update($ticketsTable, $ticketUpdate, ['_ID' => $ticketPk]);
    }
    \SCM\Support\CurrentQuote::syncTicket($this->db, $ticketPk);

    $ticketHistorySaved = $writeTicketHistory
      ? $this->insertCotizacionResponseTicketHistory($ticket, $ticketPk, $cotIds, $estado, $observacion, $motivo, $financiacion . (strtolower(trim($financiacion)) === 'si' && $financingTerm > 0 ? ' a ' . $financingTerm . ' meses' : ''), $userId, $employeeId, $userName, $nowTs, $nowMysql)
      : false;
    $propertyHistorySaved = $this->insertHistorialInmuebleCotizacion($ticket, $estado, $observacion, $motivo, $nowTs, $nowMysql);
    $notifications = ['email' => 0, 'whatsapp' => 0];
    foreach ($cotIds as $cotId) {
      $cotRow = $this->fetchCotizacion($cotTable, $cotId);
      $queued = $this->notifyCotizacionResponse($ticket, is_array($cotRow) ? $cotRow : [], $estado, $observacion);
      $notifications['email'] += $queued['email'];
      $notifications['whatsapp'] += $queued['whatsapp'];
    }
    // Financiación "Sí" abre la solicitud en el liquidador de créditos; "No" anula la pendiente.
    // Va después de avisar la respuesta para que sus notificaciones queden detrás en la cola.
    if ($updated > 0 && in_array(strtolower(trim($financiacion)), ['si', 'no'], true)) {
      $credits = new \SCM\Modules\OwnerCredits\OwnerCreditService($this->db, null, $this->schema);
      foreach ($cotIds as $cotId) {
        $credits->syncFromQuote((int) $cotId, $financiacion, ['employee_id' => (string) $employeeId, 'name' => $userName], strtolower(trim($financiacion)) === 'si' ? $financingTerm : 0);
      }
    }
    return [
      'ok' => '1',
      'message' => 'Respuesta de cotizacion guardada. Correos en cola: ' . $notifications['email'] . '. WhatsApp en cola: ' . $notifications['whatsapp'] . '.',
      'cot_rows' => (string)$updated,
      'emails_sent' => (string)$notifications['email'],
      'whatsapp_sent' => (string)$notifications['whatsapp'],
      'hist_ticket_saved' => $ticketHistorySaved ? '1' : '0',
      'hist_inmueble_saved' => $propertyHistorySaved ? '1' : '0',
    ];
  }

  /**
   * @return array<string,string>
   */
  public function closeTicket(int $ticketPk, string $motivo = ''): array
  {
    $actError = \SCM\Modules\TicketCompletion\CompletionRepository::workflowError($this->db, $this->schema, $ticketPk, true);
    if ($actError !== '') {
      return ['ok' => '0', 'message' => $actError];
    }
    $ticketsTable = $this->db->table('jet_cct_tickets');
    $seguimientoTable = $this->db->table('jet_cct_seguimiento_ticket');
    $histTable = $this->db->table('jet_cct_historial_del_ticket');
    if ($ticketPk <= 0 || !$this->schema->tableExists($ticketsTable)) {
      return ['ok' => '0', 'message' => 'No se pudo cerrar el caso.'];
    }
    $motivo = trim($motivo);
    if ($motivo === '') {
      return ['ok' => '0', 'message' => 'El mensaje de cierre es obligatorio.'];
    }

    $ticket = $this->db->getRow("SELECT * FROM `{$ticketsTable}` WHERE `_ID` = ? LIMIT 1", [$ticketPk]);
    if (!is_array($ticket)) {
      return ['ok' => '0', 'message' => 'Caso no encontrado.'];
    }

    $nowTs = time();
    $nowMysql = date('Y-m-d H:i:s', $nowTs);
    $userId = \SCM\Core\Auth::userId();
    $userName = \SCM\Core\Auth::user() ?: ($userId > 0 ? ('Usuario #' . $userId) : 'Sistema');
    $userInfo = $this->findFuncionario($userId);
    $employeeId = $this->employeeLogicalId($userId, $userInfo);
    $histObservacion = 'Caso cerrado: ' . $motivo;
    $ticketUpdate = [
      'estado' => 'Cerrado',
      'estado_administrativo' => 'Finalizado',
      'tuvo_seguimiento' => 'Si',
      'fecha_seguimiento' => $nowTs,
      'fecha_actualizacion' => $nowTs,
      'cct_modified' => $nowMysql,
      'id_encargado_seguimiento' => $employeeId,
    ];
    if (isset($ticket['seguimientos'])) {
      $ticketUpdate['seguimientos'] = (string) ((int) $ticket['seguimientos'] + 1);
    }
    $ticketUpdate = $this->schema->filterTableData($ticketsTable, $ticketUpdate);
    if (empty($ticketUpdate)) {
      return ['ok' => '0', 'message' => 'No hay columnas disponibles para cerrar el caso.'];
    }

    $histSaved = false;
    if ($this->schema->tableExists($histTable)) {
      $histSaved = $this->insertHistorial(
        $histTable,
        $ticketPk,
        $histObservacion,
        $userId,
        $employeeId,
        $userName,
        $nowTs,
        $nowMysql,
        'Cerrado',
        '__keep__',
        'Finalizado'
      );
    }
    if (!$histSaved) {
      return ['ok' => '0', 'message' => 'No se pudo guardar el historial de cierre.'];
    }

    $this->db->update($ticketsTable, $ticketUpdate, ['_ID' => $ticketPk]);
    $segSaved = $this->insertSeguimientoTicket(
      $seguimientoTable,
      $ticket,
      $ticketPk,
      $histObservacion,
      $userId,
      $employeeId,
      $userName,
      $nowTs,
      $nowMysql
    );
    return [
      'ok' => '1',
      'message' => 'Caso cerrado y mensaje guardado.',
      'seg_saved' => $segSaved ? '1' : '0',
      'hist_saved' => '1',
    ];
  }

  /**
   * Envía (o encola) notificaciones de traslado de caso.
   *
   * @param array<string,mixed> $ticket
   * @param string[] $notifyTargets  destinatarios adicionales (solicitante, arrendatario, etc.)
   */
  public function notifyTrasladoCaso(
    array  $ticket,
    string $newEmpNombre,
    string $newEmpCorreo,
    string $oldEmpNombre,
    string $oldEmpCorreo,
    string $userName,
    array  $notifyTargets = [],
    bool   $notifyOldEmp  = true,
    bool   $notifyNewEmp  = true,
    string $newEmpCelular = '',
    string $newEmpId = ''
  ): int {
    $logicalTicket = $this->firstNonEmpty([$ticket['id_ticket'] ?? '', $ticket['_ID'] ?? '']);
    $subject   = 'Traslado del caso #' . $logicalTicket;
    $sent      = 0;
    $fecha     = date('Y-m-d H:i');
    $targets = $this->normalizeTargets($notifyTargets);
    $copies = in_array('admin', $targets, true) && !in_array('none', $targets, true) ? $this->adminNotificationEmails('trasladar_caso') : [];
    // Cada correo lleva el enlace firmado del caso para su destinatario (nunca la página de tickets anterior). El nuevo
    // responsable recibe su enlace individual con inicio de sesión solo si el correo no lleva copias.
    $caseButton = fn(string $role): string => EmailTemplate::buttons([['url' => $this->caseEmailUrl($ticket, $logicalTicket, $role), 'label' => 'Ver caso']]);
    $ticketPk  = (int) ($ticket['_ID'] ?? 0);
    $botones   = $caseButton('empleado');
    $newEmpButton = $copies === [] && $ticketPk > 0 && trim($newEmpId) !== ''
      ? EmailTemplate::buttons([['url' => \SCM\Support\PublicCaseAccess::staffUrl($ticketPk, $newEmpId), 'label' => 'Ver caso']])
      : $botones;

    $baseVars = [
      'id_ticket'        => EmailTemplate::e($logicalTicket),
      'empleado_anterior' => EmailTemplate::e($oldEmpNombre ?: 'N/A'),
      'empleado_nuevo'   => EmailTemplate::e($newEmpNombre ?: 'N/A'),
      'usuario'          => EmailTemplate::e($userName),
      'fecha'            => EmailTemplate::e($fecha),
      'botones'          => $botones,
    ];

    // Notificar empleado anterior
    if ($this->queue instanceof EmailQueue && $notifyOldEmp && $oldEmpCorreo !== '' && filter_var($oldEmpCorreo, FILTER_VALIDATE_EMAIL)) {
      $html = EmailTemplate::renderNamed('traslado_caso', array_merge($baseVars, [
        'destinatario'      => EmailTemplate::e($oldEmpNombre ?: 'funcionario'),
        'mensaje_principal' => 'Te informamos que el caso ha sido trasladado a otro funcionario.',
      ]));
      $sent += $this->sendMailToUnique($oldEmpCorreo, $subject, $html, ['internal_action' => 'trasladar_caso', 'internal_cc' => $copies, 'source_module' => 'trasladar_caso', 'meta' => ['event' => 'trasladar_caso', 'id_ticket' => $logicalTicket]]);
    }

    // Notificar empleado nuevo
    if ($this->queue instanceof EmailQueue && $notifyNewEmp && $newEmpCorreo !== '' && filter_var($newEmpCorreo, FILTER_VALIDATE_EMAIL)) {
      $html = EmailTemplate::renderNamed('traslado_caso', array_merge($baseVars, [
        'destinatario'      => EmailTemplate::e($newEmpNombre ?: 'funcionario'),
        'mensaje_principal' => 'Se te ha asignado un nuevo caso.',
        'botones'           => $newEmpButton,
      ]));
      $sent += $this->sendMailToUnique($newEmpCorreo, $subject, $html, ['internal_action' => 'trasladar_caso', 'internal_cc' => $copies, 'source_module' => 'trasladar_caso', 'meta' => ['event' => 'trasladar_caso', 'id_ticket' => $logicalTicket]]);
    }

    // Notificar destinatarios adicionales seleccionados
    $targets = $this->normalizeTargets($notifyTargets);
    if ($this->queue instanceof EmailQueue && !in_array('none', $targets, true) && !empty($targets)) {
      $ticketWithNewEmp = array_merge($ticket, [
        'id_empleado'      => $ticket['id_empleado'] ?? '',
        'correo_empleado'  => $newEmpCorreo,
        'nombre_empleado'  => $newEmpNombre,
        'empleado'         => $newEmpNombre,
      ]);
      foreach ($this->emailRecipientsForTargets($ticketWithNewEmp, $targets, [$oldEmpCorreo, $newEmpCorreo], 'trasladar_caso') as $recipient) {
        if ($sent > 0 && $recipient['role'] === 'admin') continue;
        $html = EmailTemplate::renderNamed('traslado_caso', array_merge($baseVars, [
          'destinatario'      => EmailTemplate::e($recipient['name'] ?: 'cliente'),
          'mensaje_principal' => 'Te informamos que el caso ha sido trasladado a un nuevo funcionario.',
          'botones'           => $caseButton((string) ($recipient['role'] ?? '')),
        ]));
        $sent += $this->sendMailToUnique($recipient['email'], $subject, $html, ['internal_action' => 'trasladar_caso', 'internal_cc' => $recipient['internal_cc'] ?? [], 'source_module' => 'trasladar_caso', 'meta' => ['event' => 'trasladar_caso', 'id_ticket' => $logicalTicket]]);
      }
    }

    if ($notifyNewEmp && trim($newEmpCelular) !== '') {
      try {
        $tipo = $this->firstNonEmpty([
          $ticket['tipo_pqrs'] ?? '',
          $ticket['tema_ayuda'] ?? '',
          $ticket['asunto'] ?? '',
          'Caso',
        ]);
        $destinationName = $newEmpNombre !== '' ? $newEmpNombre : 'Funcionario';
        $previousName = $oldEmpNombre !== '' ? $oldEmpNombre : 'Sin asignar';
        $message = "Hola {$destinationName}.\n\n";
        $message .= "Se trasladó a tu gestión: Caso #{$logicalTicket}.\n\n";
        $message .= "*Tipo:* {$tipo}\n";
        $message .= "*Responsable anterior:* {$previousName}\n\n";
        $message .= "Consulta los detalles en el botón.";

        $smsQueue = new \SCM\Support\SmsQueue($this->db);
        $ok = $smsQueue->enqueue($newEmpCelular, $destinationName, $message, [
          'source_module' => 'case_transfer_funcionario',
          'campaign_tag' => 'pqr_trasladada_funcionario',
          'categoria_mensaje' => 'informacion',
          'id_funcionario' => is_numeric($newEmpId) ? (int) $newEmpId : 0,
          'id_ticket' => $logicalTicket,
          'tipo_solicitud' => $tipo,
          'responsable_anterior' => $previousName,
          'dedupe_key' => 'pqr_trasladada_funcionario:' . $logicalTicket . ':' . ($newEmpId !== '' ? $newEmpId : $destinationName),
          'template_name' => 'pqr_trasladada_funcionario_v1',
          'template_language' => 'es_CO',
          'template_components' => [
            [
              'type' => 'body',
              'parameters' => [
                ['type' => 'text', 'text' => $destinationName],
                ['type' => 'text', 'text' => 'Caso #' . $logicalTicket],
                ['type' => 'text', 'text' => $tipo],
                ['type' => 'text', 'text' => $previousName],
              ],
            ],
            [
              // Plantilla compartida con el panel comercial: botón https://sucasainmobiliaria.com.co/{{1}} con el enlace
              // individual del nuevo responsable (inicia su sesión y abre el caso).
              'type' => 'button',
              'sub_type' => 'url',
              'index' => '0',
              'parameters' => [
                ['type' => 'text', 'text' => \SCM\Support\SharedButtonUrl::caseSuffix((int) ($ticket['_ID'] ?? 0), $newEmpId)],
              ],
            ],
          ],
        ]);
        if (!$ok) {
          $detail = trim($smsQueue->lastError());
          error_log('control-servicios-inmobiliarios: no se pudo encolar WhatsApp de traslado del caso #' . $logicalTicket . ($detail !== '' ? ': ' . $detail : ''));
        }
      } catch (\Throwable $exception) {
        error_log('control-servicios-inmobiliarios: error preparando WhatsApp de traslado del caso #' . $logicalTicket . ': ' . $exception->getMessage());
      }
    }

    return $sent;
  }

  /**
   * @return array<string,string>
   */
}
