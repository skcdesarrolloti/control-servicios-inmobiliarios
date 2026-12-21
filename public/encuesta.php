<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap/app.php';

// Encuesta de atención de quien pidió un caso (SCM\Surveys, compartido con el panel comercial).
(new \SCM\Surveys\SurveyPage(
  $scmDb,
  \SCM\Modules\CaseSurveys\CaseSurveys::PANEL,
  new \SCM\Support\FileRateLimiter(SCM_STORAGE_PATH . '/data/rate-limits'),
  static function (array $survey) use ($scmDb): void {
    (new \SCM\Modules\CaseSurveys\CaseSurveys($scmDb))->warn($survey);
  },
  rtrim((string) SCM_BASE_URL, '/') . '/assets/css/public-survey.css?v=' . rawurlencode((string) SCM_VERSION),
  system_image('portal_logo_url')
))->handle($_GET, $_POST, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
