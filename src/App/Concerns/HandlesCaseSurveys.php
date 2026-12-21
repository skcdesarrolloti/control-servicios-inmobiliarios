<?php

declare(strict_types=1);

namespace SCM\App\Concerns;

use SCM\Core\Auth;
use SCM\Modules\CaseSurveys\CaseSurveys;
use SCM\Modules\CaseSurveys\CaseSurveysView;
use SCM\Surveys\SurveyEngine;
use SCM\Surveys\SurveySettings;

/** Métricas › Encuestas de atención (listado, calificación y revisión) y su configuración. */
trait HandlesCaseSurveys
{
  public function ajax_handler_case_surveys(): void
  {
    $this->verifyCsrf();
    if (!$this->canAccessDashboardTab('encuestas_atencion')) {
      $this->jsonFail('No tienes permiso para ver las encuestas de atención.');
    }
    $engine = new SurveyEngine($this->db, CaseSurveys::PANEL);
    $input = wp_unslash($_POST);
    $me = trim(Auth::employeeId());
    $now = time();
    try {
      if (($input['mode'] ?? '') === 'review') {
        $engine->review((int) ($input['id'] ?? 0), (string) ($input['decision'] ?? ''), (string) ($input['nota'] ?? ''), $me, $now);
      }
      $scores = ($input['ca_vista'] ?? '') === 'calificacion' ? $engine->scores((int) ($input['ca_dias'] ?? 90), (string) ($input['ca_panel'] ?? ''), $now) : null;
      $this->jsonOk(['html' => CaseSurveysView::render($engine->listing($input, $me, $now), $scores)]);
    } catch (\InvalidArgumentException $error) {
      $this->jsonFail($error->getMessage());
    } catch (\Throwable $error) {
      error_log('[encuestas-atencion] ' . $error->getMessage());
      $this->jsonFail('No se pudieron cargar las encuestas.');
    }
  }

  /** Mi calificación (menú del usuario): solo lo de quien tiene la sesión, en promedio y sin decir quién respondió. */
  public function ajax_handler_my_survey_score(): void
  {
    $this->verifyCsrf();
    try {
      $this->jsonOk((new SurveyEngine($this->db, CaseSurveys::PANEL))->own(trim(Auth::employeeId()), time()));
    } catch (\Throwable $error) {
      error_log('[encuestas-atencion:mi-calificacion] ' . $error->getMessage());
      $this->jsonFail('No se pudo cargar tu calificación.');
    }
  }

  /** Configuración › Encuestas de atención: apagada, en prueba con un funcionario o activa, y sus preguntas propias. */
  public function ajax_handler_case_survey_settings(): void
  {
    $this->verifyCsrf();
    $this->requireDashboardAction('survey_configure', 'Tu cargo no tiene permiso para configurar las encuestas de atención.');
    try {
      if ((string) ($_POST['mode'] ?? '') === 'save') {
        $input = json_decode(wp_unslash((string) ($_POST['settings'] ?? '')), true);
        if (!is_array($input)) throw new \InvalidArgumentException('No se recibió la configuración.');
        $saved = SurveySettings::save($this->db, CaseSurveys::PANEL, $input, trim(Auth::employeeId()), time());
        $message = ['apagada' => 'Encuesta apagada: no se le envía a nadie.', 'prueba' => 'Encuesta en prueba, solo con el funcionario elegido.', 'activa' => 'Encuesta activa para todos, desde ahora.'][$saved->mode()];
        $this->jsonOk(['html' => CaseSurveysView::settingsForm($saved->view($this->db)), 'message' => $message]);
      }
      $this->jsonOk(['html' => CaseSurveysView::settingsForm(SurveySettings::load($this->db, CaseSurveys::PANEL)->view($this->db))]);
    } catch (\InvalidArgumentException $error) {
      $this->jsonFail($error->getMessage());
    } catch (\Throwable $error) {
      error_log('[encuestas-atencion:config] ' . $error->getMessage());
      $this->jsonFail('No se pudo guardar la configuración de las encuestas.');
    }
  }
}
