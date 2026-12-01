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

if (!isset($_SESSION['cm_csrf']) || !is_string($_SESSION['cm_csrf'])) {
    $_SESSION['cm_csrf'] = bin2hex(random_bytes(32));
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/intelligence.php';
require_once __DIR__ . '/includes/ai_advisor.php';

function cmr_escape(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cmr_usd(?int $amount): string
{
    return $amount === null ? 'Not listed' : '$' . number_format($amount);
}

function cmr_badge_class(string $status): string
{
    $s = strtolower(trim($status));
    return match (true) {
        in_array($s, ['strong match', 'feasible', 'compatible', 'standard review', 'ready'], true) => 'badge-good',
        in_array($s, ['viable alternative', 'stretch', 'conditional', 'moderate risk', 'in_progress'], true) => 'badge-warn',
        in_array($s, ['challenging / conditional', 'gap', 'high risk', 'not_started'], true) => 'badge-risk',
        default => 'badge-muted',
    };
}

$demoParam = trim((string)($_GET['demo'] ?? ''));
$uuid = trim((string)($_GET['assessment'] ?? $_SESSION['cm_assessment_uuid'] ?? ''));
$centralStudentId = trim((string)($_SESSION['cm_student_id'] ?? ''));

try {
    if ($demoParam !== '') {
        require_once __DIR__ . '/includes/demo_dataset.php';
        $allowedDemos = ['stem_masters', 'business_ug', 'budget_first', 'custom'];
        $demoKey = in_array($demoParam, $allowedDemos, true) ? $demoParam : 'stem_masters';
        $briefQuery = trim((string)($_GET['brief'] ?? ''));
        if ($demoKey === 'custom' && $briefQuery !== '') {
            $customAnswers = cmd_parse_student_brief(mb_substr($briefQuery, 0, 600));
        } else {
            $customAnswers = ($demoKey === 'custom' && is_array($_SESSION['cm_demo_custom_answers'] ?? null))
                ? $_SESSION['cm_demo_custom_answers']
                : [];
        }
        $personaId = $demoKey === 'custom' ? 'stem_masters' : $demoKey;
        $report = cmi_compile_demo_report($personaId, $customAnswers, []);
        $uuid = (string)$report['uuid'];
    } else {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $uuid)) {
            http_response_code(400);
            exit('A valid assessment reference is required. Try a live demo from index.php?demo=1 or report.php?demo=stem_masters.');
        }
        $db = getDB();
        $report = cmi_compile_report($db, $uuid, $centralStudentId, []);
        if (($report['error_code'] ?? 0) !== 0) {
            http_response_code((int)$report['error_code']);
            exit((string)$report['error_message']);
        }
    }
    $brief = cma_generate_ai_brief($report);
} catch (Throwable $exception) {
    http_response_code(500);
    exit('The report could not be generated from the saved assessment.');
}

$isDemo = !empty($report['is_demo']);

$assessment = $report['assessment'];
$profile = $report['profile'];
$dims = $profile['dimensions'];
$countries = $report['countries'];
$topCountries = $report['top_countries'];
$defaultCompareCodes = array_map(static fn(array $c): string => $c['country'], array_slice($countries, 0, 4));

$countriesClientData = [];
foreach ($countries as $idx => $c) {
    $countriesClientData[$c['country']] = [
        'rank' => $idx + 1,
        'country' => $c['country'],
        'display_name' => $c['display_name'],
        'score' => $c['score'],
        'tier' => $c['tier'],
        'tuition_usd' => $c['financial']['tuition_usd'],
        'living_usd' => $c['financial']['living_usd'],
        'visa_fee_usd' => $c['financial']['visa_fee_usd'],
        'annual_total_usd' => $c['financial']['annual_total_usd'],
        'funding_gap_usd' => $c['financial']['funding_gap_usd'],
        'financial_status' => cmi_humanize_key($c['financial']['status']),
        'academic_status' => $c['eligibility']['academic_status'],
        'visa_status' => $c['eligibility']['visa_status'],
        'work_permit_hours' => $c['career']['work_permit_hours'],
        'post_study_work_months' => $c['career']['post_study_work_months'],
        'avg_salary_usd' => $c['career']['avg_salary_usd'],
        'roi_years' => $c['career']['roi_years'],
        'approval_rate' => $c['facts']['approval_rate'],
        'safety_score' => $c['facts']['safety_score'],
        'women_safety_score' => $c['facts']['women_safety_score'],
        'healthcare_rating' => $c['facts']['healthcare_rating'],
        'student_satisfaction' => $c['facts']['student_satisfaction'],
        'language_required' => $c['facts']['language_required'],
        'source' => $c['provenance']['source'],
        'last_updated' => $c['provenance']['last_updated'],
    ];
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Country Match Intelligence Report | Nexabroad</title>
    <style>
        :root {
            --navy: #10233f;
            --ink: #172b49;
            --muted: #5d7087;
            --blue: #1677c8;
            --blue-dark: #0d5ea6;
            --sky: #eaf5ff;
            --line: #dce6f2;
            --surface: #ffffff;
            --page: #f5f8fc;
            --good-bg: #eaf9f0;
            --good-fg: #146c3b;
            --warn-bg: #fff6e5;
            --warn-fg: #8c5600;
            --risk-bg: #fdeeee;
            --risk-fg: #9f1d20;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            color: var(--ink);
            background: var(--page);
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; line-height: 1.55; }
        main { max-width: 1180px; margin: 0 auto; padding: 28px 20px 72px; }
        h1, h2, h3, h4 { color: var(--navy); letter-spacing: -.025em; margin: 0; }
        h1 { font-size: clamp(1.9rem, 3.6vw, 2.75rem); line-height: 1.1; margin: 8px 0 10px; }
        h2 { font-size: 1.45rem; margin-bottom: 8px; }
        h3 { font-size: 1.1rem; }
        p { margin: 0 0 10px; }
        .muted { color: var(--muted); }
        .small { font-size: .88rem; }
        .brand { color: var(--blue); font-weight: 800; letter-spacing: .09em; text-transform: uppercase; font-size: .76rem; }
        .card { background: var(--surface); border: 1px solid var(--line); border-radius: 18px; padding: 24px; box-shadow: 0 12px 28px rgba(16,35,63,.05); margin-bottom: 20px; }
        .hero { background: linear-gradient(145deg, #ffffff 0%, #eef7ff 100%); }
        .hero-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 18px; flex-wrap: wrap; }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; padding: 10px 16px; border-radius: 10px; border: 1px solid var(--line); background: #fff; color: var(--navy); font: inherit; font-size: .88rem; font-weight: 700; text-decoration: none; cursor: pointer; }
        .btn-primary { background: var(--blue); border-color: var(--blue); color: #fff; }
        .btn-primary:hover { background: var(--blue-dark); }
        .toc { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--line); }
        .toc a { font-size: .8rem; font-weight: 650; text-decoration: none; color: var(--navy); background: #fff; border: 1px solid var(--line); border-radius: 999px; padding: 5px 11px; }
        .toc a:hover { border-color: var(--blue); color: var(--blue); }
        .badge { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px; font-size: .76rem; font-weight: 750; letter-spacing: .01em; }
        .badge-good { background: var(--good-bg); color: var(--good-fg); }
        .badge-warn { background: var(--warn-bg); color: var(--warn-fg); }
        .badge-risk { background: var(--risk-bg); color: var(--risk-fg); }
        .badge-muted { background: #edf2f7; color: #475569; }
        .badge-info { background: var(--sky); color: var(--blue-dark); }
        .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        .grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
        .grid-4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
        .stat-box { padding: 14px; border-radius: 13px; background: #f7fafe; border: 1px solid #e4edf7; }
        .stat-box .label { display: block; font-size: .76rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); }
        .stat-box .val { display: block; margin-top: 4px; font-weight: 750; color: var(--navy); font-size: 1rem; }
        .stat-box .meta { display: block; margin-top: 4px; font-size: .76rem; color: var(--muted); }
        .alert { padding: 14px 16px; border-radius: 12px; border: 1px solid #f0d59b; background: #fff9eb; color: #6e4800; margin-top: 14px; }
        .alert ul { margin: 8px 0 0; padding-left: 18px; }
        .country-card { border: 1px solid var(--line); border-radius: 16px; padding: 20px; background: #fff; display: flex; flex-direction: column; gap: 10px; }
        .country-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; }
        .score-num { font-size: 2rem; font-weight: 850; color: var(--blue); line-height: 1; }
        .bar { height: 8px; background: #e6edf5; border-radius: 99px; overflow: hidden; }
        .bar span { display: block; height: 100%; background: linear-gradient(90deg, #1677c8, #3ba4e6); }
        .table-wrap { overflow-x: auto; margin-top: 12px; }
        table { width: 100%; border-collapse: collapse; font-size: .88rem; }
        th, td { text-align: left; padding: 11px 12px; border-bottom: 1px solid #e7eff7; vertical-align: top; }
        th { background: #f6fafe; color: var(--navy); font-weight: 750; white-space: nowrap; }
        .split-box { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 8px; }
        .subpanel { padding: 14px; border-radius: 12px; background: #f8fbff; border: 1px solid #e3edf7; }
        .subpanel h4 { font-size: .92rem; margin-bottom: 6px; }
        .subpanel ul { margin: 6px 0 0; padding-left: 18px; font-size: .86rem; }
        .risk-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin-top: 10px; }
        .guidance-item { padding: 14px; border-radius: 12px; border: 1px solid #e4edf7; background: #fbfdff; margin-top: 10px; }
        .roadmap { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-top: 14px; }
        .roadmap-step { padding: 16px; border-radius: 14px; border: 1px solid var(--line); background: #f8fbff; }
        .roadmap-step .phase { color: var(--blue); font-size: .76rem; font-weight: 800; text-transform: uppercase; letter-spacing: .07em; }
        .sim-controls { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin: 14px 0; }
        .field label { display: block; font-size: .82rem; font-weight: 700; color: var(--navy); margin-bottom: 5px; }
        .field input, .field select, .field textarea { width: 100%; padding: 10px 12px; border: 1px solid #c9d6e5; border-radius: 10px; font: inherit; font-size: .92rem; background: #fff; }
        .chat-box { margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--line); }
        .chat-log { max-height: 320px; overflow-y: auto; display: grid; gap: 10px; margin-bottom: 12px; }
        .chat-msg { padding: 12px 14px; border-radius: 12px; font-size: .9rem; white-space: pre-wrap; }
        .chat-msg.user { background: var(--sky); color: var(--navy); justify-self: end; max-width: 85%; }
        .chat-msg.assistant { background: #f6f9fd; border: 1px solid var(--line); color: var(--ink); }
        details { margin-top: 12px; }
        summary { cursor: pointer; font-weight: 700; color: var(--blue); font-size: .9rem; }
        .compare-picks { display: flex; flex-wrap: wrap; gap: 8px; margin: 12px 0; }
        .pick-chip { display: inline-flex; align-items: center; gap: 6px; padding: 6px 11px; border: 1px solid var(--line); border-radius: 999px; font-size: .84rem; background: #fff; cursor: pointer; }
        .delta-pos { color: var(--good-fg); font-weight: 750; }
        .delta-neg { color: var(--risk-fg); font-weight: 750; }
        .scope-footer { font-size: .84rem; color: var(--muted); border-left: 3px solid var(--blue); padding-left: 14px; }
        @media (max-width: 900px) {
            .grid-3, .grid-4, .sim-controls { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .grid-2, .split-box, .risk-grid, .roadmap { grid-template-columns: 1fr; }
        }
        @media (max-width: 600px) {
            .grid-3, .grid-4, .sim-controls { grid-template-columns: 1fr; }
        }
        @media print {
            .no-print { display: none !important; }
            body { background: #fff; }
            .card { box-shadow: none; break-inside: avoid; }
        }
    </style>
<link rel="stylesheet" href="https://nexabroad.com/widget.css" />
</head>
<body>
<main>
    <section class="card hero">
        <div class="hero-top">
            <div>
                <div class="brand">Nexabroad · Country Match Intelligence</div>
                <h1>Global Study Destination Intelligence Report</h1>
                <p class="muted">Deterministic scoring, financial feasibility, separated academic vs. visa readiness, and evidence-backed guidance across <?= count($countries) ?> active destinations.</p>
                <p class="small muted">
                    Assessment ID: <code><?= cmr_escape($uuid) ?></code> · Completed: <?= cmr_escape($assessment['completed_at'] ?? 'Recorded') ?> ·
                    Answered: <?= cmr_escape($profile['answered_count']) ?>/<?= cmr_escape($profile['total_visible_questions']) ?> questions
                </p>
            </div>
            <div class="actions no-print">
                <?php if ($isDemo): ?>
                    <a class="btn" href="index.php#live-agent">← Live Agent Console</a>
                    <a class="btn" href="report.php?demo=stem_masters">STEM Master's</a>
                    <a class="btn" href="report.php?demo=business_ug">Business UG</a>
                    <a class="btn" href="report.php?demo=budget_first">Budget-First</a>
                <?php else: ?>
                    <a class="btn" href="multi-country-form.php?q=0">Review / Edit Answers</a>
                <?php endif; ?>
                <button class="btn btn-primary" type="button" onclick="window.print()">Print / Save PDF</button>
            </div>
        </div>
        <nav class="toc no-print" aria-label="Report sections">
            <a href="#sec-1">1. Profile</a>
            <a href="#sec-2">2. Eligibility</a>
            <a href="#sec-3">3. Ranking</a>
            <a href="#sec-4">4. Financial</a>
            <a href="#sec-5">5. Academic</a>
            <a href="#sec-6">6. Visa &amp; Immigration</a>
            <a href="#sec-7">7. Career &amp; Post-Study</a>
            <a href="#sec-8">8. Comparison</a>
            <a href="#sec-9">9. Risks</a>
            <a href="#sec-10">10. Recommendation</a>
            <a href="#sec-11">11. Action Plan</a>
            <a href="#sec-scenario">What-If Simulator</a>
        </nav>
    </section>

    <!-- 1. Structured Student Profile -->
    <section class="card" id="sec-1">
        <div class="hero-top">
            <div>
                <div class="brand">Output 01</div>
                <h2>Structured Student Profile</h2>
                <p class="muted">Normalized summary of your recorded assessment inputs, separating verified answers from estimates and assumptions.</p>
            </div>
            <span class="badge badge-info">Saved Assessment Preserved</span>
        </div>

        <div class="grid-4" style="margin-top: 14px;">
            <div class="stat-box">
                <span class="label">Citizenship Rule Set</span>
                <span class="val"><?= cmr_escape($dims['citizenship']['value'] ?: 'Default') ?></span>
                <span class="meta"><?= $dims['citizenship']['assumed'] ? 'Assumption (rule fallback)' : 'Student Input' ?></span>
            </div>
            <div class="stat-box">
                <span class="label">Annual Budget (USD)</span>
                <span class="val"><?= $dims['budget']['amount'] !== null ? '$' . number_format((int)$dims['budget']['amount']) : 'Unclear' ?></span>
                <span class="meta"><?= cmr_escape(cmi_humanize_key((string)$dims['budget']['basis'])) ?> · <?= cmr_escape($dims['budget']['label']) ?></span>
            </div>
            <div class="stat-box">
                <span class="label">Target Level &amp; Field</span>
                <span class="val"><?= cmr_escape($dims['study_level']['summary']) ?></span>
                <span class="meta"><?= cmr_escape($dims['field']['summary']) ?></span>
            </div>
            <div class="stat-box">
                <span class="label">Language Readiness</span>
                <span class="val"><?= cmr_escape($dims['language']['summary']) ?></span>
                <span class="meta">Status: <?= cmr_escape(cmi_humanize_key($dims['language']['status'])) ?></span>
            </div>
            <div class="stat-box">
                <span class="label">Academic Record</span>
                <span class="val"><?= cmr_escape($dims['academic']['summary']) ?></span>
                <span class="meta">Study gap: <?= cmr_escape($dims['study_gap']['summary']) ?></span>
            </div>
            <div class="stat-box">
                <span class="label">Visa History</span>
                <span class="val"><?= cmr_escape($dims['visa_refusal']['summary']) ?></span>
                <span class="meta">Student Input</span>
            </div>
            <div class="stat-box">
                <span class="label">Career / Post-Study Goal</span>
                <span class="val"><?= cmr_escape($dims['career_goal']['summary']) ?></span>
                <span class="meta">Target intake: <?= cmr_escape($dims['intake']['summary']) ?></span>
            </div>
            <div class="stat-box">
                <span class="label">Preferred Country</span>
                <span class="val"><?= cmr_escape($dims['preferred_country'] !== '' ? strtoupper($dims['preferred_country']) : 'Open / Multi') ?></span>
                <span class="meta">Evaluated across all <?= count($countries) ?> destinations</span>
            </div>
        </div>

        <?php if ($profile['inconsistencies'] || $profile['missing_questions']): ?>
            <div class="alert">
                <strong>Clarifications &amp; Assumptions Detected</strong>
                <ul>
                    <?php foreach ($profile['inconsistencies'] as $inc): ?>
                        <li>
                            <strong><?= cmr_escape($inc['title']) ?>:</strong> <?= cmr_escape($inc['detail']) ?>
                            <?php if (!$isDemo && $inc['form_index'] !== null): ?>
                                <a class="no-print" href="multi-country-form.php?q=<?= (int)$inc['form_index'] ?>">Update answer →</a>
                            <?php elseif ($isDemo): ?>
                                <a class="no-print" href="#sec-scenario">Test in simulator →</a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                    <?php foreach (array_slice($profile['missing_questions'], 0, 5) as $mq): ?>
                        <li>
                            <strong>Unanswered:</strong> <?= cmr_escape($mq['question_text']) ?>
                            <?php if (!$isDemo): ?>
                                <a class="no-print" href="multi-country-form.php?q=<?= (int)$mq['form_index'] ?>">Answer now →</a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <details>
            <summary>View all recorded responses by category (<?= count($profile['items_by_key']) ?> fields)</summary>
            <div class="grid-2" style="margin-top: 12px;">
                <?php foreach ($profile['grouped'] as $category => $items): ?>
                    <div class="subpanel">
                        <h4><?= cmr_escape(cmi_humanize_key($category)) ?></h4>
                        <ul>
                            <?php foreach ($items as $item): ?>
                                <li>
                                    <strong><?= cmr_escape($item['question_text']) ?>:</strong>
                                    <?= cmr_escape($item['display_value']) ?>
                                    <?php if (!$isDemo): ?>
                                        <a class="small no-print" href="multi-country-form.php?q=<?= (int)$item['form_index'] ?>">[edit]</a>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            </div>
        </details>
    </section>

    <!-- 2. Country Eligibility Assessment -->
    <section class="card" id="sec-2">
        <div class="brand">Output 02</div>
        <h2>Country Eligibility Assessment</h2>
        <p class="muted">Academic admission compatibility and visa/financial readiness are evaluated independently—meeting one does not automatically satisfy the other.</p>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Destination</th>
                        <th>Overall Tier</th>
                        <th>Academic Eligibility</th>
                        <th>Visa &amp; Financial Readiness</th>
                        <th>Key Deterministic Signals</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($countries as $c): ?>
                        <tr>
                            <td><strong><?= cmr_escape($c['display_name']) ?></strong><br><span class="small muted"><?= cmr_escape($c['country']) ?></span></td>
                            <td><span class="badge <?= cmr_badge_class($c['tier']) ?>"><?= cmr_escape($c['tier']) ?></span></td>
                            <td><span class="badge <?= cmr_badge_class($c['eligibility']['academic_status']) ?>"><?= cmr_escape($c['eligibility']['academic_status']) ?></span></td>
                            <td><span class="badge <?= cmr_badge_class($c['eligibility']['visa_status']) ?>"><?= cmr_escape($c['eligibility']['visa_status']) ?></span></td>
                            <td class="small">
                                <strong>Academic:</strong> <?= cmr_escape($c['eligibility']['academic_notes'][0] ?? '') ?><br>
                                <strong>Visa/Finance:</strong> <?= cmr_escape($c['eligibility']['visa_notes'][0] ?? '') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 3. Personalised Country Suitability Ranking -->
    <section class="card" id="sec-3">
        <div class="brand">Output 03</div>
        <h2>Personalised Country Suitability Ranking</h2>
        <p class="muted">Deterministic scores computed from active <code>unified_scoring</code> rules and normalized to 0–100. Top 5 destinations are highlighted below, followed by the full transparent ranking.</p>

        <div class="grid-3" style="margin-top: 14px;">
            <?php foreach ($topCountries as $rank => $c): ?>
                <article class="country-card">
                    <div class="country-head">
                        <div>
                            <div class="brand">#<?= $rank + 1 ?> Match</div>
                            <h3><?= cmr_escape($c['display_name']) ?></h3>
                        </div>
                        <span class="badge <?= cmr_badge_class($c['tier']) ?>"><?= cmr_escape($c['tier']) ?></span>
                    </div>
                    <div class="score-num"><?= (int)$c['score'] ?><span class="small muted">/100</span></div>
                    <div class="bar"><span style="width: <?= (int)$c['score'] ?>%"></span></div>
                    <div class="small muted">Rule points: <?= (int)$c['earned'] ?> / <?= (int)$c['maximum'] ?></div>
                    <?php if ($c['categories']): ?>
                        <div class="small">
                            <strong>Top scoring drivers:</strong>
                            <ul style="margin: 4px 0 0; padding-left: 18px;">
                                <?php foreach (array_slice($c['categories'], 0, 3, true) as $cat => $pts): ?>
                                    <li><?= cmr_escape(cmi_humanize_key((string)$cat)) ?>: <?= (int)$pts ?> pts</li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <div class="small muted" style="margin-top: auto;">
                        Source: <?= cmr_escape($c['provenance']['source']) ?> · Updated: <?= cmr_escape($c['provenance']['last_updated']) ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <details>
            <summary>View complete auditable ranking for all <?= count($countries) ?> destinations</summary>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Rank</th>
                            <th>Destination</th>
                            <th>Suitability Score</th>
                            <th>Tier</th>
                            <th>Rule Points</th>
                            <th>Strongest Categories</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($countries as $idx => $c): ?>
                            <tr>
                                <td>#<?= $idx + 1 ?></td>
                                <td><strong><?= cmr_escape($c['display_name']) ?></strong></td>
                                <td><strong><?= (int)$c['score'] ?>/100</strong></td>
                                <td><span class="badge <?= cmr_badge_class($c['tier']) ?>"><?= cmr_escape($c['tier']) ?></span></td>
                                <td><?= (int)$c['earned'] ?> / <?= (int)$c['maximum'] ?></td>
                                <td class="small">
                                    <?php
                                    $catParts = [];
                                    foreach (array_slice($c['categories'], 0, 3, true) as $cat => $pts) {
                                        $catParts[] = cmi_humanize_key((string)$cat) . ' (' . (int)$pts . ')';
                                    }
                                    echo cmr_escape($catParts ? implode(', ', $catParts) : 'General rules');
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    </section>

    <!-- 4. Financial Feasibility Report -->
    <section class="card" id="sec-4">
        <div class="brand">Output 04</div>
        <h2>Financial Feasibility Report</h2>
        <p class="muted">
            Compares database average annual costs (<code>avg_tuition_usd</code> + <code>avg_living_usd</code> + <code>visa_fee_usd</code>) against your
            <?= $dims['budget']['amount'] !== null ? 'estimated annual budget of <strong>$' . number_format((int)$dims['budget']['amount']) . '</strong> (' . cmr_escape(cmi_humanize_key((string)$dims['budget']['basis'])) . ')' : 'unspecified numeric budget' ?>.
            Actual costs vary by university, city, and exchange rate.
        </p>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Destination</th>
                        <th>Avg Tuition / yr</th>
                        <th>Avg Living / yr</th>
                        <th>Visa Fee</th>
                        <th>Est. Annual Total</th>
                        <th>Est. Funding Gap</th>
                        <th>Feasibility</th>
                        <th>ROI Ref.</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($countries as $c): $f = $c['financial']; ?>
                        <tr>
                            <td><strong><?= cmr_escape($c['display_name']) ?></strong></td>
                            <td><?= cmr_escape(cmr_usd($f['tuition_usd'])) ?></td>
                            <td><?= cmr_escape(cmr_usd($f['living_usd'])) ?></td>
                            <td><?= cmr_escape(cmr_usd($f['visa_fee_usd'])) ?></td>
                            <td><strong><?= cmr_escape(cmr_usd($f['annual_total_usd'])) ?></strong></td>
                            <td><?= $f['funding_gap_usd'] === null ? 'Unknown' : ($f['funding_gap_usd'] > 0 ? '$' . number_format((int)$f['funding_gap_usd']) . '/yr' : '$0') ?></td>
                            <td><span class="badge <?= cmr_badge_class($f['status']) ?>"><?= cmr_escape(cmi_humanize_key($f['status'])) ?></span></td>
                            <td><?= $f['roi_years'] !== null ? cmr_escape($f['roi_years']) . ' yrs' : 'Not listed' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 5. Academic Compatibility Analysis -->
    <section class="card" id="sec-5">
        <div class="brand">Output 05</div>
        <h2>Academic Compatibility Analysis</h2>
        <p class="muted">Evaluates qualification recognition readiness, study gap documentation, and destination language requirements independently from visa processing.</p>
        <div class="grid-2" style="margin-top: 12px;">
            <?php foreach ($topCountries as $c): ?>
                <div class="subpanel">
                    <div class="country-head">
                        <h4><?= cmr_escape($c['display_name']) ?></h4>
                        <span class="badge <?= cmr_badge_class($c['eligibility']['academic_status']) ?>"><?= cmr_escape($c['eligibility']['academic_status']) ?></span>
                    </div>
                    <p class="small muted">
                        Language requirement: <strong><?= cmr_escape($c['facts']['language_required'] ?? 'Not listed') ?></strong>
                        <?php if (!empty($c['facts']['language_difficulty'])): ?> · Difficulty: <?= cmr_escape($c['facts']['language_difficulty']) ?><?php endif; ?>
                    </p>
                    <ul>
                        <?php foreach ($c['eligibility']['academic_notes'] as $note): ?>
                            <li><?= cmr_escape($note) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- 6. Immigration & Visa Considerations -->
    <section class="card" id="sec-6">
        <div class="brand">Output 06</div>
        <h2>Immigration &amp; Visa Considerations</h2>
        <p class="muted">Reference visa indicators and financial-proof risk signals. Historical approval rates are reference figures only and never predict individual visa outcomes.</p>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Destination</th>
                        <th>Visa Readiness</th>
                        <th>Approval Rate Ref.</th>
                        <th>Visa Fee</th>
                        <th>Key Visa Considerations</th>
                        <th>Source &amp; Verification Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($topCountries as $c): ?>
                        <tr>
                            <td><strong><?= cmr_escape($c['display_name']) ?></strong></td>
                            <td><span class="badge <?= cmr_badge_class($c['eligibility']['visa_status']) ?>"><?= cmr_escape($c['eligibility']['visa_status']) ?></span></td>
                            <td><?= isset($c['facts']['approval_rate']) ? cmr_escape($c['facts']['approval_rate']) . '%' : 'Not listed' ?></td>
                            <td><?= cmr_escape(cmr_usd($c['financial']['visa_fee_usd'])) ?></td>
                            <td class="small"><?= cmr_escape(implode(' ', $c['eligibility']['visa_notes'])) ?></td>
                            <td class="small muted"><?= cmr_escape($c['provenance']['source']) ?><br>Updated: <?= cmr_escape($c['provenance']['last_updated']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 7. Career & Post-Study Pathway Assessment -->
    <section class="card" id="sec-7">
        <div class="brand">Output 07</div>
        <h2>Career &amp; Post-Study Pathway Assessment</h2>
        <p class="muted">Legal work permissions during/after study are separated from market employment prospects, average salary references, and livability metrics.</p>
        <div class="grid-2" style="margin-top: 12px;">
            <?php foreach ($topCountries as $c): ?>
                <div class="subpanel">
                    <h4><?= cmr_escape($c['display_name']) ?></h4>
                    <div class="split-box">
                        <div>
                            <strong class="small">Legal Work Permissions (DB Fact)</strong>
                            <ul>
                                <li>During study: <?= cmr_escape($c['career']['work_permit_hours'] ?? 'Not listed') ?><?= is_numeric($c['career']['work_permit_hours']) ? ' hrs/wk' : '' ?></li>
                                <li>Post-study stay: <?= cmr_escape($c['career']['post_study_work_months'] ?? 'Not listed') ?><?= is_numeric($c['career']['post_study_work_months']) ? ' months' : '' ?></li>
                            </ul>
                        </div>
                        <div>
                            <strong class="small">Market &amp; Livability Reference</strong>
                            <ul>
                                <li>Avg. grad salary ref: <?= is_numeric($c['career']['avg_salary_usd']) ? '$' . number_format((int)$c['career']['avg_salary_usd']) : 'Not listed' ?></li>
                                <li>Safety: <?= cmr_escape($c['facts']['safety_score'] ?? 'N/A') ?> · Women safety: <?= cmr_escape($c['facts']['women_safety_score'] ?? 'N/A') ?></li>
                                <li>Healthcare: <?= cmr_escape($c['facts']['healthcare_rating'] ?? 'N/A') ?> · Satisfaction: <?= cmr_escape($c['facts']['student_satisfaction'] ?? 'N/A') ?></li>
                            </ul>
                        </div>
                    </div>
                    <p class="small muted" style="margin-top: 8px;"><?= cmr_escape($c['career']['permission_vs_prospect_note']) ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- 8. Interactive Country Comparison -->
    <section class="card" id="sec-8">
        <div class="brand">Output 08</div>
        <h2>Side-by-Side Country Comparison</h2>
        <p class="muted">Select up to 4 destinations to compare against your priorities.</p>
        <div class="compare-picks no-print" id="compare-picks">
            <?php foreach ($countries as $c): $checked = in_array($c['country'], $defaultCompareCodes, true); ?>
                <label class="pick-chip">
                    <input type="checkbox" value="<?= cmr_escape($c['country']) ?>" <?= $checked ? 'checked' : '' ?>>
                    <span><?= cmr_escape($c['display_name']) ?> (<?= (int)$c['score'] ?>)</span>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="table-wrap">
            <table id="compare-table"></table>
        </div>
    </section>

    <!-- 9. Risk Identification -->
    <section class="card" id="sec-9">
        <div class="brand">Output 09</div>
        <h2>Risk Identification &amp; Mitigation</h2>
        <p class="muted">Academic, financial, immigration, and personal risks derived from your profile plus matched entries from <code>risk_guidance</code>.</p>
        <?php foreach (array_slice($topCountries, 0, 4) as $c): ?>
            <div style="margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--line);">
                <h3><?= cmr_escape($c['display_name']) ?></h3>
                <div class="risk-grid">
                    <div class="subpanel">
                        <h4>Academic &amp; Personal Risks</h4>
                        <ul>
                            <?php
                            $apRisks = array_merge($c['risks']['academic'], $c['risks']['personal']);
                            if (!$apRisks) {
                                echo '<li>No major deterministic academic or personal flags triggered.</li>';
                            } else {
                                foreach ($apRisks as $r) {
                                    echo '<li>' . cmr_escape($r) . '</li>';
                                }
                            }
                            ?>
                        </ul>
                    </div>
                    <div class="subpanel">
                        <h4>Financial &amp; Immigration Risks</h4>
                        <ul>
                            <?php
                            $fiRisks = array_merge($c['risks']['financial'], $c['risks']['immigration']);
                            if (!$fiRisks) {
                                echo '<li>No major deterministic financial or visa flags triggered.</li>';
                            } else {
                                foreach ($fiRisks as $r) {
                                    echo '<li>' . cmr_escape($r) . '</li>';
                                }
                            }
                            ?>
                        </ul>
                    </div>
                </div>
                <?php if ($c['db_guidance']): ?>
                    <?php foreach ($c['db_guidance'] as $g): ?>
                        <div class="guidance-item">
                            <strong><?= cmr_escape($g['title']) ?></strong>
                            <?php if (!empty($g['fixability'])): ?>
                                <span class="badge badge-info" style="margin-left: 6px;">Fixability: <?= cmr_escape($g['fixability']) ?></span>
                            <?php endif; ?>
                            <p class="small" style="margin-top: 6px;"><?= cmr_escape($g['explanation']) ?></p>
                            <p class="small"><strong>Recommended action:</strong> <?= cmr_escape($g['recommended_action']) ?></p>
                            <?php if (!empty($g['evidence_needed'])): ?>
                                <p class="small muted"><strong>Evidence needed:</strong> <?= cmr_escape($g['evidence_needed']) ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>

    <!-- 10. Evidence-Backed Recommendation -->
    <section class="card" id="sec-10">
        <div class="hero-top">
            <div>
                <div class="brand">Output 10</div>
                <h2>Evidence-Backed Recommendation</h2>
            </div>
            <span class="badge badge-info"><?= $brief['mode'] === 'ai_grounded' ? 'AI-Grounded Synthesis' : 'Deterministic Advisory' ?></span>
        </div>
        <h3 style="margin-top: 8px;"><?= cmr_escape($brief['headline']) ?></h3>
        <p style="margin-top: 8px;"><?= cmr_escape($brief['executive_summary']) ?></p>
        <?php if (!empty($brief['country_rationales'])): ?>
            <div class="grid-3" style="margin-top: 12px;">
                <?php foreach ($brief['country_rationales'] as $rat): ?>
                    <div class="subpanel">
                        <h4><?= cmr_escape($rat['country'] ?? '') ?></h4>
                        <p class="small" style="margin-top: 6px;"><?= cmr_escape($rat['summary'] ?? '') ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($brief['caveats'])): ?>
            <ul class="small muted" style="margin-top: 12px;">
                <?php foreach ($brief['caveats'] as $caveat): ?>
                    <li><?= cmr_escape($caveat) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <!-- 11. Personalised Action Plan -->
    <section class="card" id="sec-11">
        <div class="brand">Output 11</div>
        <h2>Personalised Action Plan</h2>
        <p class="muted">Practical preparation roadmap tailored to your current profile readiness and top destination requirements.</p>
        <div class="roadmap">
            <?php foreach ($brief['action_plan'] as $step): ?>
                <div class="roadmap-step">
                    <div class="phase"><?= cmr_escape($step['phase'] ?? '') ?></div>
                    <h3 style="margin-top: 4px;"><?= cmr_escape($step['title'] ?? '') ?></h3>
                    <p class="small muted" style="margin-top: 6px;"><?= cmr_escape($step['detail'] ?? '') ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Interactive Hypothetical Scenario Analysis & Advisor -->
    <section class="card no-print" id="sec-scenario">
        <div class="brand">Interactive Decision Support</div>
        <h2>Hypothetical Scenario Analysis &amp; AI Advisor</h2>
        <p class="muted">Test "what-if" scenarios (budget changes, priority shifts, or language readiness) and ask follow-up questions. Your saved assessment answers remain untouched.</p>

        <div class="sim-controls">
            <div class="field">
                <label for="sim-budget">Simulated Annual Budget (USD)</label>
                <input id="sim-budget" type="number" min="1000" max="300000" step="1000" value="<?= $dims['budget']['amount'] !== null ? (int)$dims['budget']['amount'] : '' ?>" placeholder="e.g. 25000">
            </div>
            <div class="field">
                <label for="sim-priority">Priority Focus</label>
                <select id="sim-priority">
                    <option value="balanced">Balanced (Saved Weights)</option>
                    <option value="affordability">Affordability &amp; Cost Control</option>
                    <option value="career_roi">Career Outcomes &amp; ROI</option>
                    <option value="visa_safety">Visa Readiness &amp; Safety</option>
                    <option value="academics">Academic &amp; Language Fit</option>
                </select>
            </div>
            <div class="field">
                <label for="sim-language">Language Test Readiness</label>
                <select id="sim-language">
                    <option value="">Use Saved Profile</option>
                    <option value="ready">Ready (Target Score Achieved)</option>
                    <option value="in_progress">In Progress / Preparing</option>
                    <option value="not_started">Not Started Yet</option>
                </select>
            </div>
        </div>
        <div class="actions">
            <button class="btn btn-primary" type="button" id="run-sim-btn">Run Scenario Simulation</button>
            <button class="btn" type="button" id="reset-sim-btn">Reset to Baseline</button>
            <span class="small muted" id="sim-status" style="align-self: center;"></span>
        </div>

        <div class="table-wrap">
            <table id="sim-results-table"></table>
        </div>

        <div class="chat-box">
            <h3>Ask the Country Match Intelligence Advisor</h3>
            <p class="small muted">Ask about trade-offs, funding gaps, separated academic vs. visa risks, or the active scenario above.</p>
            <div class="chat-log" id="chat-log"></div>
            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                <input id="chat-input" type="text" maxlength="800" placeholder="e.g., How does Germany compare to Ireland if my budget is $22,000?" style="flex: 1 1 300px; padding: 11px 13px; border: 1px solid #c9d6e5; border-radius: 10px; font: inherit;">
                <button class="btn btn-primary" type="button" id="chat-send-btn">Ask Advisor</button>
            </div>
        </div>
    </section>

    <section class="card scope-footer">
        <strong>Scope &amp; Provenance Notice:</strong> Nexabroad Country Match Intelligence is a destination-selection and decision-support system—not a visa approval predictor, immigration lawyer, university admission authority, or employment agency. All country figures are drawn from the Nexabroad database with their recorded source and update dates; confirm official requirements directly with government immigration authorities and universities before applying.
    </section>
</main>

<script>
(() => {
    const assessmentUuid = <?= json_encode($uuid, JSON_UNESCAPED_SLASHES) ?>;
    const csrfToken = <?= json_encode($_SESSION['cm_csrf'], JSON_UNESCAPED_SLASHES) ?>;
    const countriesData = <?= json_encode($countriesClientData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const baselineCountries = Object.values(countriesData);
    const defaultCompare = <?= json_encode($defaultCompareCodes) ?>;

    function esc(v) {
        const div = document.createElement('div');
        div.textContent = v === null || v === undefined ? '' : String(v);
        return div.innerHTML;
    }

    function fmtUsd(v) {
        if (v === null || v === undefined || v === '') return 'Not listed';
        return '$' + Number(v).toLocaleString('en-US');
    }

    // 1. Side-by-side comparison matrix
    const picksContainer = document.getElementById('compare-picks');
    const compareTable = document.getElementById('compare-table');

    function renderComparison() {
        const selected = Array.from(picksContainer.querySelectorAll('input:checked')).map(el => el.value).slice(0, 4);
        const rows = selected.map(code => countriesData[code]).filter(Boolean);
        if (rows.length === 0) {
            compareTable.innerHTML = '<tbody><tr><td class="muted">Select at least one destination above to compare.</td></tr></tbody>';
            return;
        }
        const metrics = [
            ['Suitability Score', c => `<strong>${c.score}/100</strong> (${esc(c.tier)})`],
            ['Avg Tuition / yr', c => esc(fmtUsd(c.tuition_usd))],
            ['Avg Living / yr', c => esc(fmtUsd(c.living_usd))],
            ['Est. Annual Total', c => `<strong>${esc(fmtUsd(c.annual_total_usd))}</strong>`],
            ['Est. Funding Gap', c => c.funding_gap_usd === null ? 'Unknown' : (c.funding_gap_usd > 0 ? esc(fmtUsd(c.funding_gap_usd)) : '$0')],
            ['Academic Status', c => esc(c.academic_status)],
            ['Visa Readiness', c => esc(c.visa_status)],
            ['Approval Rate Ref.', c => c.approval_rate !== null && c.approval_rate !== '' ? esc(c.approval_rate) + '%' : 'Not listed'],
            ['Work Hours (Study)', c => c.work_permit_hours !== null && c.work_permit_hours !== '' ? esc(c.work_permit_hours) + ' hrs/wk' : 'Not listed'],
            ['Post-Study Work', c => c.post_study_work_months !== null && c.post_study_work_months !== '' ? esc(c.post_study_work_months) + ' months' : 'Not listed'],
            ['Avg Grad Salary Ref.', c => esc(fmtUsd(c.avg_salary_usd))],
            ['ROI Reference', c => c.roi_years ? esc(c.roi_years) + ' yrs' : 'Not listed'],
            ['Language Required', c => esc(c.language_required || 'Not listed')],
            ['Safety Score', c => esc(c.safety_score ?? 'Not listed')],
            ['Source & Updated', c => `${esc(c.source)} (${esc(c.last_updated)})`],
        ];
        const head = '<thead><tr><th>Metric</th>' + rows.map(c => `<th>${esc(c.display_name)}</th>`).join('') + '</tr></thead>';
        const body = '<tbody>' + metrics.map(([label, fn]) =>
            `<tr><th>${esc(label)}</th>` + rows.map(c => `<td>${fn(c)}</td>`).join('') + '</tr>'
        ).join('') + '</tbody>';
        compareTable.innerHTML = head + body;
    }

    picksContainer.addEventListener('change', (e) => {
        const checked = picksContainer.querySelectorAll('input:checked');
        if (checked.length > 4) {
            e.target.checked = false;
            return;
        }
        renderComparison();
    });
    renderComparison();

    // 2. Hypothetical scenario simulator & advisor chat
    const simTable = document.getElementById('sim-results-table');
    const simStatus = document.getElementById('sim-status');
    const budgetInput = document.getElementById('sim-budget');
    const prioritySelect = document.getElementById('sim-priority');
    const langSelect = document.getElementById('sim-language');
    const chatLog = document.getElementById('chat-log');
    const chatInput = document.getElementById('chat-input');
    const chatHistory = [];

    function readScenarioPayload() {
        const out = { priority_focus: prioritySelect.value };
        if (budgetInput.value.trim() !== '') out.budget_usd = Number(budgetInput.value);
        if (langSelect.value !== '') out.language_readiness = langSelect.value;
        return out;
    }

    function renderSimTable(list) {
        const top = list.slice(0, 8);
        const head = '<thead><tr><th>Rank</th><th>Destination</th><th>Scenario Score</th><th>Delta vs Baseline</th><th>Tier</th><th>Annual Cost</th><th>Funding Gap</th><th>Academic / Visa</th></tr></thead>';
        const body = '<tbody>' + top.map((c, idx) => {
            const d = Number(c.delta || 0);
            const dHtml = d > 0 ? `<span class="delta-pos">+${d}</span>` : (d < 0 ? `<span class="delta-neg">${d}</span>` : '0');
            const gap = c.funding_gap_usd === null ? 'Unknown' : (c.funding_gap_usd > 0 ? fmtUsd(c.funding_gap_usd) : '$0');
            return `<tr>
                <td>#${idx + 1}</td>
                <td><strong>${esc(c.display_name)}</strong></td>
                <td><strong>${esc(c.score)}/100</strong></td>
                <td>${dHtml}</td>
                <td>${esc(c.tier)}</td>
                <td>${esc(fmtUsd(c.annual_total_usd))}</td>
                <td>${esc(gap)}</td>
                <td class="small">${esc(c.academic_status)} / ${esc(c.visa_status)}</td>
            </tr>`;
        }).join('') + '</tbody>';
        simTable.innerHTML = head + body;
    }

    renderSimTable(baselineCountries.map(c => ({ ...c, delta: 0 })));

    async function callScenarioApi(action, extra = {}) {
        const res = await fetch('scenario-api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf: csrfToken,
                assessment: assessmentUuid,
                action,
                scenario: readScenarioPayload(),
                ...extra
            })
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            throw new Error(data.error || 'Request failed');
        }
        return data;
    }

    document.getElementById('run-sim-btn').addEventListener('click', async () => {
        simStatus.textContent = 'Recalculating deterministic scenario…';
        try {
            const data = await callScenarioApi('simulate');
            renderSimTable(data.countries || []);
            simStatus.textContent = 'Scenario updated (saved answers unchanged).';
        } catch (err) {
            simStatus.textContent = err.message;
        }
    });

    document.getElementById('reset-sim-btn').addEventListener('click', () => {
        budgetInput.value = <?= json_encode($dims['budget']['amount'] !== null ? (int)$dims['budget']['amount'] : '') ?>;
        prioritySelect.value = 'balanced';
        langSelect.value = '';
        renderSimTable(baselineCountries.map(c => ({ ...c, delta: 0 })));
        simStatus.textContent = 'Reset to saved baseline assessment.';
    });

    function appendChat(role, text) {
        const el = document.createElement('div');
        el.className = 'chat-msg ' + role;
        el.textContent = text;
        chatLog.appendChild(el);
        chatLog.scrollTop = chatLog.scrollHeight;
    }

    async function sendChat() {
        const q = chatInput.value.trim();
        if (!q) return;
        chatInput.value = '';
        appendChat('user', q);
        const btn = document.getElementById('chat-send-btn');
        btn.disabled = true;
        btn.textContent = 'Thinking…';
        try {
            const data = await callScenarioApi('ask', { question: q, history: chatHistory });
            renderSimTable(data.countries || []);
            const answer = data.advisor?.answer || 'No response available.';
            appendChat('assistant', answer);
            chatHistory.push({ role: 'user', content: q }, { role: 'assistant', content: answer });
        } catch (err) {
            appendChat('assistant', 'Unable to answer right now: ' + err.message);
        } finally {
            btn.disabled = false;
            btn.textContent = 'Ask Advisor';
        }
    }

    document.getElementById('chat-send-btn').addEventListener('click', sendChat);
    chatInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            sendChat();
        }
    });
})();
</script>
<script src="https://nexabroad.com/widget.js" defer></script>
</body>
</html>
