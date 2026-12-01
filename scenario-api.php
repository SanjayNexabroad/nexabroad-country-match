<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('nexa_countrymatch');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/intelligence.php';
require_once __DIR__ . '/includes/ai_advisor.php';
require_once __DIR__ . '/includes/demo_dataset.php';

function cms_json_error(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cms_json_error(405, 'Method not allowed.');
}

$rawBody = file_get_contents('php://input');
$payload = is_string($rawBody) ? json_decode($rawBody, true) : null;
if (!is_array($payload)) {
    cms_json_error(400, 'Invalid JSON request.');
}

$csrf = (string)($payload['csrf'] ?? '');
$sessionCsrf = (string)($_SESSION['cm_csrf'] ?? '');
if ($sessionCsrf === '' || !hash_equals($sessionCsrf, $csrf)) {
    cms_json_error(403, 'Session expired. Please reload the page.');
}

$action = (string)($payload['action'] ?? 'simulate');
$rawScenario = is_array($payload['scenario'] ?? null) ? $payload['scenario'] : [];
$scenario = [];

if (isset($rawScenario['budget_usd']) && $rawScenario['budget_usd'] !== '' && $rawScenario['budget_usd'] !== null) {
    $budgetVal = filter_var($rawScenario['budget_usd'], FILTER_VALIDATE_INT);
    if ($budgetVal !== false && $budgetVal >= 1000 && $budgetVal <= 300000) {
        $scenario['budget_usd'] = $budgetVal;
    }
}

$allowedPriorities = ['balanced', 'affordability', 'career_roi', 'visa_safety', 'academics'];
$priorityFocus = (string)($rawScenario['priority_focus'] ?? 'balanced');
$scenario['priority_focus'] = in_array($priorityFocus, $allowedPriorities, true) ? $priorityFocus : 'balanced';

$allowedLang = ['', 'ready', 'in_progress', 'not_started'];
$langReadiness = (string)($rawScenario['language_readiness'] ?? '');
if (in_array($langReadiness, $allowedLang, true) && $langReadiness !== '') {
    $scenario['language_readiness'] = $langReadiness;
}

function cms_format_countries(array $countries): array
{
    return array_map(static function (array $c): array {
        return [
            'country' => $c['country'],
            'display_name' => $c['display_name'],
            'score' => $c['score'],
            'baseline_score' => $c['baseline_score'],
            'delta' => $c['delta'],
            'tier' => $c['tier'],
            'annual_total_usd' => $c['financial']['annual_total_usd'],
            'funding_gap_usd' => $c['financial']['funding_gap_usd'],
            'financial_status' => $c['financial']['status'],
            'academic_status' => $c['eligibility']['academic_status'],
            'visa_status' => $c['eligibility']['visa_status'],
            'post_study_work_months' => $c['career']['post_study_work_months'],
            'work_permit_hours' => $c['career']['work_permit_hours'],
            'avg_salary_usd' => $c['career']['avg_salary_usd'],
            'approval_rate' => $c['facts']['approval_rate'],
            'source' => $c['provenance']['source'],
            'last_updated' => $c['provenance']['last_updated'],
        ];
    }, $countries);
}

try {
    if ($action === 'quick_eval') {
        $briefText = trim((string)($payload['brief'] ?? ''));
        $personaId = trim((string)($payload['persona'] ?? 'stem_masters'));
        $customAnswers = [];
        $demoKey = $personaId;

        if ($briefText !== '') {
            $customAnswers = cmd_parse_student_brief($briefText);
            $_SESSION['cm_demo_custom_answers'] = $customAnswers;
            $demoKey = 'custom';
        }

        $report = cmi_compile_demo_report($personaId, $customAnswers, $scenario);
        $brief = cma_generate_ai_brief($report);

        $reportUrl = 'report.php?demo=' . urlencode($demoKey);
        if ($briefText !== '') {
            $reportUrl .= '&brief=' . urlencode(mb_substr($briefText, 0, 600));
        }

        echo json_encode([
            'ok' => true,
            'demo_key' => $demoKey,
            'report_url' => $reportUrl,
            'profile_dimensions' => $report['profile']['dimensions'],
            'inconsistencies' => $report['profile']['inconsistencies'],
            'countries' => cms_format_countries($report['countries']),
            'brief' => $brief,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $uuid = trim((string)($payload['assessment'] ?? $_SESSION['cm_assessment_uuid'] ?? ''));
    $isDemoRef = str_starts_with($uuid, 'demo-');

    if ($isDemoRef) {
        $demoKey = substr($uuid, 5);
        $customAnswers = ($demoKey === 'custom' && is_array($_SESSION['cm_demo_custom_answers'] ?? null))
            ? $_SESSION['cm_demo_custom_answers']
            : [];
        $personaId = $demoKey === 'custom' ? 'stem_masters' : $demoKey;
        $baseline = cmi_compile_demo_report($personaId, $customAnswers, []);
        $simulated = $scenario ? cmi_compile_demo_report($personaId, $customAnswers, $scenario) : $baseline;
    } else {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $uuid)) {
            cms_json_error(400, 'A valid assessment reference is required.');
        }
        $centralStudentId = trim((string)($_SESSION['cm_student_id'] ?? ''));
        $db = getDB();
        $baseline = cmi_compile_report($db, $uuid, $centralStudentId, []);
        if (($baseline['error_code'] ?? 0) !== 0) {
            cms_json_error((int)$baseline['error_code'], (string)$baseline['error_message']);
        }
        $simulated = $scenario ? cmi_compile_report($db, $uuid, $centralStudentId, $scenario) : $baseline;
    }

    $response = [
        'ok' => true,
        'scenario' => $scenario,
        'effective_budget_usd' => $simulated['profile']['dimensions']['budget']['amount'],
        'countries' => cms_format_countries($simulated['countries']),
    ];

    if ($action === 'ask') {
        $question = trim((string)($payload['question'] ?? ''));
        $history = is_array($payload['history'] ?? null) ? $payload['history'] : [];
        $response['advisor'] = cma_answer_scenario_question($baseline, $simulated, $question, $history);
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    cms_json_error(500, 'Scenario evaluation could not be completed right now.');
}
