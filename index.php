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
require_once __DIR__ . '/includes/intelligence.php';
require_once __DIR__ . '/includes/demo_dataset.php';

$questionnaireReady = is_file(__DIR__ . '/multi-country-form.php');
$assessmentHref = $questionnaireReady ? 'multi-country-form.php' : '#assessment-unavailable';

$personas = cmd_demo_personas();
$initialReport = cmi_compile_demo_report('stem_masters');
$initialCountries = array_slice($initialReport['countries'], 0, 4);
$initialDims = $initialReport['profile']['dimensions'];
$initialBrief = $initialReport['fallback_synthesis'];

$countries = [
    ['code' => 'USA', 'name' => 'United States'],
    ['code' => 'GER', 'name' => 'Germany'],
    ['code' => 'IRE', 'name' => 'Ireland'],
    ['code' => 'UK', 'name' => 'United Kingdom'],
    ['code' => 'CAN', 'name' => 'Canada'],
    ['code' => 'AUS', 'name' => 'Australia'],
    ['code' => 'NZ', 'name' => 'New Zealand'],
    ['code' => 'FRA', 'name' => 'France'],
    ['code' => 'NED', 'name' => 'Netherlands'],
    ['code' => 'SGP', 'name' => 'Singapore'],
    ['code' => 'SWE', 'name' => 'Sweden'],
    ['code' => 'FIN', 'name' => 'Finland'],
    ['code' => 'DEN', 'name' => 'Denmark'],
    ['code' => 'MYS', 'name' => 'Malaysia'],
    ['code' => 'ITA', 'name' => 'Italy'],
    ['code' => 'KOR', 'name' => 'South Korea'],
    ['code' => 'UAE', 'name' => 'United Arab Emirates'],
];

function cmi_esc(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="canonical" href="https://nexabroad.com/country-match">
    <title>Nexabroad Country Match Intelligence | B2B Study Destination AI Agent</title>
    <meta name="description" content="Try Nexabroad's Country Match Intelligence Agent live. Built for study-abroad agencies, counsellors, and institutions to deliver deterministic + AI destination guidance.">
    <style>
        :root {
            --navy: #10233f;
            --ink: #172b49;
            --muted: #5b6e85;
            --blue: #1677c8;
            --blue-dark: #0d5ea6;
            --sky: #eaf5ff;
            --line: #dbe7f3;
            --surface: #ffffff;
            --page: #f5f8fc;
            --good-bg: #eaf9f0;
            --good-fg: #146c3b;
            --warn-bg: #fff6e5;
            --warn-fg: #8c5600;
            --risk-bg: #fdeeee;
            --risk-fg: #9f1d20;
            --shadow: 0 20px 55px rgba(16, 35, 63, .10);
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body { margin: 0; background: var(--page); color: var(--ink); line-height: 1.6; }
        a { color: inherit; }
        .shell { width: min(1180px, calc(100% - 40px)); margin: 0 auto; }
        .site-header { position: sticky; top: 0; z-index: 10; background: rgba(255,255,255,.94); backdrop-filter: blur(14px); border-bottom: 1px solid rgba(219,231,243,.9); }
        .nav { min-height: 74px; display: flex; align-items: center; justify-content: space-between; gap: 20px; }
        .brand { display: inline-flex; align-items: center; gap: 10px; text-decoration: none; font-weight: 800; letter-spacing: -.02em; color: var(--navy); }
        .brand-mark { width: 34px; height: 34px; border-radius: 11px; display: grid; place-items: center; color: #fff; background: linear-gradient(135deg, #1677c8, #5eb4f0); font-size: .92rem; }
        .brand small { display: block; color: var(--muted); font-size: .68rem; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
        .nav-links { display: flex; align-items: center; gap: 22px; color: #425872; font-size: .92rem; font-weight: 550; }
        .nav-links a { text-decoration: none; }
        .nav-links a:hover, .footer-links a:hover { color: var(--blue); }
        .nav-actions { display: flex; align-items: center; gap: 10px; }
        .button { display: inline-flex; align-items: center; justify-content: center; min-height: 43px; padding: 0 17px; border-radius: 11px; border: 1px solid transparent; text-decoration: none; font: inherit; font-weight: 750; font-size: .9rem; cursor: pointer; transition: transform .15s ease, background .15s ease; }
        .button:hover { transform: translateY(-1px); }
        .button-primary { background: var(--blue); color: #fff; box-shadow: 0 10px 20px rgba(22,119,200,.22); }
        .button-primary:hover { background: var(--blue-dark); }
        .button-secondary { background: #fff; color: var(--navy); border-color: var(--line); }
        .eyebrow { color: var(--blue); font-size: .75rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        h1, h2, h3, h4 { color: var(--navy); letter-spacing: -.03em; line-height: 1.1; margin: 0; }
        h1 { font-size: clamp(2.25rem, 4.4vw, 3.6rem); margin-top: 12px; }
        h2 { font-size: clamp(1.8rem, 3.4vw, 2.65rem); }
        h3 { font-size: 1.15rem; }
        .hero { padding: 54px 0 60px; background: radial-gradient(circle at 82% 10%, #dff1ff 0, rgba(223,241,255,0) 42%), linear-gradient(180deg, #fff 0%, var(--page) 100%); }
        .hero-grid { display: grid; grid-template-columns: minmax(0, .92fr) minmax(0, 1.08fr); gap: 34px; align-items: start; }
        .hero-copy { margin: 18px 0 0; color: var(--muted); font-size: 1.06rem; }
        .hero-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 24px; }
        .pill-row { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 20px; }
        .pill { padding: 6px 11px; border-radius: 999px; background: #fff; border: 1px solid var(--line); font-size: .8rem; font-weight: 650; color: #445a73; }
        .agent-console { background: #fff; border: 1px solid #cce0f2; border-radius: 22px; padding: 22px; box-shadow: var(--shadow); }
        .console-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding-bottom: 14px; border-bottom: 1px solid var(--line); }
        .live-dot { display: inline-flex; align-items: center; gap: 7px; font-size: .78rem; font-weight: 800; color: var(--good-fg); background: var(--good-bg); padding: 4px 10px; border-radius: 999px; }
        .live-dot::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: #16a34a; }
        .persona-row { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
        .persona-btn { border: 1px solid var(--line); background: #f7fbff; color: var(--navy); border-radius: 999px; padding: 6px 12px; font: inherit; font-size: .8rem; font-weight: 700; cursor: pointer; }
        .persona-btn.active, .persona-btn:hover { border-color: var(--blue); background: var(--sky); color: var(--blue-dark); }
        .brief-form { display: grid; gap: 10px; margin-top: 12px; }
        .brief-form textarea { width: 100%; min-height: 76px; padding: 11px 13px; border: 1px solid #c9d6e5; border-radius: 12px; font: inherit; font-size: .9rem; resize: vertical; }
        .brief-actions { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
        .agent-output { margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--line); }
        .signal-strip { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin: 10px 0 12px; }
        .signal-box { background: #f7fafe; border: 1px solid #e3edf7; border-radius: 10px; padding: 8px 10px; font-size: .78rem; }
        .signal-box strong { display: block; color: var(--muted); font-size: .68rem; text-transform: uppercase; letter-spacing: .05em; }
        .match-list { display: grid; gap: 8px; }
        .match-row { display: grid; grid-template-columns: 1fr auto; gap: 10px; align-items: center; padding: 10px 12px; border: 1px solid var(--line); border-radius: 12px; background: #fbfdff; }
        .match-meta { font-size: .78rem; color: var(--muted); }
        .badge { display: inline-flex; align-items: center; padding: 2px 9px; border-radius: 999px; font-size: .72rem; font-weight: 750; }
        .badge-good { background: var(--good-bg); color: var(--good-fg); }
        .badge-warn { background: var(--warn-bg); color: var(--warn-fg); }
        .badge-risk { background: var(--risk-bg); color: var(--risk-fg); }
        .agent-summary { margin-top: 12px; padding: 12px; border-radius: 12px; background: #f3f9ff; border: 1px solid #d5e8fa; font-size: .85rem; }
        .section { padding: 72px 0; }
        .section-heading { max-width: 720px; margin-bottom: 28px; }
        .section-heading p { margin: 12px 0 0; color: var(--muted); font-size: 1.02rem; }
        .feature-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; }
        .card { background: var(--surface); border: 1px solid var(--line); border-radius: 20px; padding: 24px; box-shadow: 0 10px 26px rgba(16,35,63,.045); }
        .icon { width: 40px; height: 40px; display: grid; place-items: center; border-radius: 12px; background: var(--sky); color: var(--blue); font-weight: 850; margin-bottom: 16px; }
        .card p { margin: 8px 0 0; color: var(--muted); font-size: .95rem; }
        .destination-section { background: #eef7ff; }
        .country-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; }
        .country-card { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 15px 16px; }
        .country-card strong { display: block; color: var(--navy); }
        .country-card span { color: var(--muted); font-size: .75rem; letter-spacing: .08em; }
        .b2b-box { display: grid; grid-template-columns: 1.2fr .8fr; gap: 24px; align-items: center; padding: 30px; border-radius: 22px; background: linear-gradient(125deg, #10233f 0%, #173a69 100%); color: #fff; }
        .b2b-box h2, .b2b-box p { color: #fff; }
        .b2b-box p { opacity: .88; margin-top: 10px; }
        .b2b-card { background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.18); border-radius: 16px; padding: 20px; }
        .b2b-card ul { margin: 10px 0 0; padding-left: 18px; font-size: .9rem; }
        .footer { padding: 30px 0 42px; border-top: 1px solid var(--line); background: #fff; }
        .footer-row { display: flex; align-items: center; justify-content: space-between; gap: 20px; flex-wrap: wrap; }
        .footer-copy { color: var(--muted); font-size: .85rem; }
        .footer-links { display: flex; gap: 18px; color: #536981; font-size: .85rem; }
        .footer-links a { text-decoration: none; }
        @media (max-width: 960px) {
            .nav-links { display: none; }
            .hero-grid, .feature-grid, .b2b-box { grid-template-columns: 1fr; }
            .country-grid { grid-template-columns: repeat(3, 1fr); }
        }
        @media (max-width: 600px) {
            .signal-strip, .country-grid { grid-template-columns: repeat(2, 1fr); }
        }
    </style>
<link rel="stylesheet" href="https://nexabroad.com/widget.css" />
</head>
<body>
<header class="site-header">
    <div class="shell nav">
        <a class="brand" href="index.php">
            <span class="brand-mark" aria-hidden="true">N</span>
            <span><small>Nexabroad AI Suite</small>Country Match Intelligence</span>
        </a>
        <nav class="nav-links" aria-label="Primary navigation">
            <a href="#live-agent">Live Agent Sandbox</a>
            <a href="#capabilities">11-Module Output</a>
            <a href="#destinations">17 Destinations</a>
            <a href="#b2b-saas">For Agencies &amp; SaaS</a>
        </nav>
        <div class="nav-actions">
            <a class="button button-secondary" href="report.php?demo=stem_masters">Sample 11-Part Report</a>
            <a class="button button-primary" href="<?= cmi_esc($assessmentHref) ?>">Student Intake Flow</a>
        </div>
    </div>
</header>

<main>
    <section class="hero" id="live-agent">
        <div class="shell hero-grid">
            <div>
                <div class="eyebrow">B2B International Education Decision AI</div>
                <h1>Experience the Country Match AI Agent live—just like our Lead &amp; Booking Agent.</h1>
                <p class="hero-copy">Built by Nexabroad for education agencies, counsellors, and universities. Test any student profile in seconds and inspect how the agent combines deterministic eligibility &amp; financial rules with grounded AI reasoning across 17 study destinations.</p>
                <div class="hero-actions">
                    <a class="button button-primary" id="open-full-report-btn" href="report.php?demo=stem_masters">Open Full 11-Section Report →</a>
                    <a class="button button-secondary" href="<?= cmi_esc($assessmentHref) ?>">Try 33-Question Student Flow</a>
                </div>
                <div class="pill-row">
                    <span class="pill">Deterministic Rules + AI</span>
                    <span class="pill">Academic vs. Visa Separated</span>
                    <span class="pill">What-If Budget Simulator</span>
                    <span class="pill">Source &amp; Date Audited</span>
                </div>
            </div>

            <aside class="agent-console" aria-label="Live Country Match Intelligence Agent Sandbox">
                <div class="console-head">
                    <div>
                        <div class="eyebrow">Live Agent Sandbox</div>
                        <h3 style="margin-top:2px;">Country Match Intelligence Agent</h3>
                    </div>
                    <span class="live-dot">Live Interactive</span>
                </div>

                <div class="persona-row" id="persona-row">
                    <?php $first = true; foreach ($personas as $pId => $persona): ?>
                        <button type="button"
                                class="persona-btn<?= $first ? ' active' : '' ?>"
                                data-persona="<?= cmi_esc($pId) ?>"
                                data-summary="<?= cmi_esc($persona['summary']) ?>">
                            <?= cmi_esc($persona['label']) ?>
                        </button>
                    <?php $first = false; endforeach; ?>
                </div>

                <form class="brief-form" id="quick-eval-form">
                    <textarea id="student-brief-input" placeholder="Describe any student profile (e.g., Indian BTech grad, 7.6 CGPA, $22k budget, IELTS 6.5, wants AI Master's with post-study PR)..."><?= cmi_esc($personas['stem_masters']['summary']) ?></textarea>
                    <div class="brief-actions">
                        <span class="match-meta" id="eval-status">Showing instant evaluation for selected persona.</span>
                        <button class="button button-primary" type="submit" id="run-agent-btn">Run Country Match Agent</button>
                    </div>
                </form>

                <div class="agent-output" id="agent-output">
                    <div class="signal-strip" id="signal-strip">
                        <div class="signal-box"><strong>Est. Budget</strong><?= $initialDims['budget']['amount'] !== null ? '$' . number_format((int)$initialDims['budget']['amount']) . '/yr' : 'Unclear' ?></div>
                        <div class="signal-box"><strong>Level &amp; Field</strong><?= cmi_esc($initialDims['study_level']['summary']) ?></div>
                        <div class="signal-box"><strong>Language</strong><?= cmi_esc(ucwords(str_replace('_', ' ', $initialDims['language']['status']))) ?></div>
                    </div>

                    <div class="match-list" id="match-list">
                        <?php foreach ($initialCountries as $idx => $c): ?>
                            <div class="match-row">
                                <div>
                                    <strong>#<?= $idx + 1 ?> <?= cmi_esc($c['display_name']) ?></strong>
                                    <div class="match-meta">
                                        Annual: <?= $c['financial']['annual_total_usd'] !== null ? '$' . number_format((int)$c['financial']['annual_total_usd']) : 'N/A' ?> ·
                                        Academic: <?= cmi_esc($c['eligibility']['academic_status']) ?> ·
                                        Visa: <?= cmi_esc($c['eligibility']['visa_status']) ?>
                                    </div>
                                </div>
                                <div style="text-align:right;">
                                    <strong style="color:var(--blue);font-size:1.05rem;"><?= (int)$c['score'] ?>/100</strong><br>
                                    <span class="badge <?= $c['tier'] === 'Strong Match' ? 'badge-good' : ($c['tier'] === 'Viable Alternative' ? 'badge-warn' : 'badge-risk') ?>"><?= cmi_esc($c['tier']) ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="agent-summary" id="agent-summary">
                        <strong>Agent Synthesis:</strong> <?= cmi_esc($initialBrief['headline']) ?> <?= cmi_esc($initialBrief['executive_summary']) ?>
                    </div>
                </div>
            </aside>
        </div>
    </section>

    <section class="section" id="capabilities">
        <div class="shell">
            <div class="section-heading">
                <div class="eyebrow">Why Agencies Subscribe to Country Match</div>
                <h2>Every assessment delivers an auditable 11-module intelligence report.</h2>
                <p>Instead of generic chatbot opinions or commission-biased spreadsheets, your counsellors and prospective students get reproducible scoring, separated eligibility vs. visa checks, and live what-if simulation.</p>
            </div>
            <div class="feature-grid">
                <article class="card">
                    <div class="icon">01</div>
                    <h3>Deterministic + AI Grounding</h3>
                    <p>Eligibility, tuition/living gaps, and 0–100 suitability scores run on deterministic rules; AI translates verified facts into clear guidance without fabricating policy.</p>
                </article>
                <article class="card">
                    <div class="icon">02</div>
                    <h3>Academic vs. Visa Separation</h3>
                    <p>Separates academic admission compatibility from visa financial readiness, and separates legal work permissions from actual job-market guarantees.</p>
                </article>
                <article class="card">
                    <div class="icon">03</div>
                    <h3>Live What-If Scenario Engine</h3>
                    <p>Students and counsellors test budget changes, priority shifts, or language-readiness improvements live without overwriting saved assessment records.</p>
                </article>
            </div>
        </div>
    </section>

    <section class="section destination-section" id="destinations">
        <div class="shell">
            <div class="section-heading">
                <div class="eyebrow">17 Supported Study Destinations</div>
                <h2>Structured country intelligence with source &amp; update provenance.</h2>
                <p>Each destination tracks tuition, living costs, visa fees, approval reference, work-permit hours, post-study stay months, safety, and ROI indicators.</p>
            </div>
            <div class="country-grid">
                <?php foreach ($countries as $country): ?>
                    <article class="country-card"><strong><?= cmi_esc($country['name']) ?></strong><span><?= cmi_esc($country['code']) ?></span></article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="section" id="b2b-saas">
        <div class="shell">
            <div class="b2b-box">
                <div>
                    <div class="eyebrow" style="color:#8cd0ff;">Nexabroad B2B SaaS Stack</div>
                    <h2>Pair Country Match with Nexabroad's Lead &amp; Booking AI Agent.</h2>
                    <p>Capture international education leads with the Lead &amp; Booking AI Agent on your site, qualify them instantly with Country Match Intelligence, and hand counsellors an 11-section decision dossier ready for conversion.</p>
                    <div class="hero-actions">
                        <a class="button button-primary" href="report.php?demo=stem_masters">Inspect Full 11-Module Report</a>
                        <a class="button button-secondary" href="<?= cmi_esc($assessmentHref) ?>">Launch Guided Student Intake</a>
                    </div>
                </div>
                <div class="b2b-card">
                    <strong>Included in Country Match SaaS</strong>
                    <ul>
                        <li>Embeddable intake &amp; central student identity handoff</li>
                        <li>11-part printable &amp; shareable student intelligence report</li>
                        <li>Interactive 4-country comparison &amp; What-If simulator</li>
                        <li>Risk guidance engine with fixability &amp; evidence checklists</li>
                        <li>Zero-hallucination AI advisor grounded in your DB rules</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>
</main>

<footer class="footer">
    <div class="shell footer-row">
        <div class="footer-copy">© <?= date('Y') ?> Nexabroad · Country Match Intelligence SaaS. Decision-support only—not a visa or admission guarantee.</div>
        <div class="footer-links">
            <a href="#live-agent">Live Sandbox</a>
            <a href="report.php?demo=stem_masters">Demo Report</a>
            <a href="<?= cmi_esc($assessmentHref) ?>">Student Intake</a>
        </div>
    </div>
</footer>

<script>
(() => {
    const csrfToken = <?= json_encode($_SESSION['cm_csrf'], JSON_UNESCAPED_SLASHES) ?>;
    const personaButtons = document.querySelectorAll('.persona-btn');
    const briefInput = document.getElementById('student-brief-input');
    const evalStatus = document.getElementById('eval-status');
    const signalStrip = document.getElementById('signal-strip');
    const matchList = document.getElementById('match-list');
    const agentSummary = document.getElementById('agent-summary');
    const openReportBtn = document.getElementById('open-full-report-btn');
    const runBtn = document.getElementById('run-agent-btn');

    let activePersona = 'stem_masters';
    let useCustomBrief = false;

    function esc(v) {
        const d = document.createElement('div');
        d.textContent = v === null || v === undefined ? '' : String(v);
        return d.innerHTML;
    }

    function fmtUsd(v) {
        return v === null || v === undefined ? 'N/A' : '$' + Number(v).toLocaleString('en-US');
    }

    function tierClass(tier) {
        if (tier === 'Strong Match') return 'badge-good';
        if (tier === 'Viable Alternative') return 'badge-warn';
        return 'badge-risk';
    }

    async function runQuickEval(payload) {
        evalStatus.textContent = 'Running deterministic scoring + AI synthesis…';
        runBtn.disabled = true;
        try {
            const res = await fetch('scenario-api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf: csrfToken, action: 'quick_eval', ...payload })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) throw new Error(data.error || 'Evaluation failed');

            const dims = data.profile_dimensions || {};
            const budgetVal = dims.budget?.amount ? fmtUsd(dims.budget.amount) + '/yr' : 'Unclear';
            const levelVal = dims.study_level?.summary || 'Master\'s';
            const langVal = (dims.language?.status || 'unknown').replace(/_/g, ' ');

            signalStrip.innerHTML = `
                <div class="signal-box"><strong>Est. Budget</strong>${esc(budgetVal)}</div>
                <div class="signal-box"><strong>Level &amp; Field</strong>${esc(levelVal)}</div>
                <div class="signal-box"><strong>Language</strong>${esc(langVal)}</div>
            `;

            const top4 = (data.countries || []).slice(0, 4);
            matchList.innerHTML = top4.map((c, idx) => `
                <div class="match-row">
                    <div>
                        <strong>#${idx + 1} ${esc(c.display_name)}</strong>
                        <div class="match-meta">Annual: ${esc(fmtUsd(c.annual_total_usd))} · Academic: ${esc(c.academic_status)} · Visa: ${esc(c.visa_status)}</div>
                    </div>
                    <div style="text-align:right;">
                        <strong style="color:var(--blue);font-size:1.05rem;">${esc(c.score)}/100</strong><br>
                        <span class="badge ${tierClass(c.tier)}">${esc(c.tier)}</span>
                    </div>
                </div>
            `).join('');

            const brief = data.brief || {};
            agentSummary.innerHTML = `<strong>Agent Synthesis:</strong> ${esc(brief.headline || '')} ${esc(brief.executive_summary || '')}`;
            openReportBtn.href = data.report_url || 'report.php?demo=stem_masters';
            evalStatus.textContent = 'Live evaluation ready. Open the full 11-section report to explore details & What-If simulator.';
        } catch (err) {
            evalStatus.textContent = err.message;
        } finally {
            runBtn.disabled = false;
        }
    }

    personaButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            personaButtons.forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            activePersona = btn.dataset.persona;
            useCustomBrief = false;
            briefInput.value = btn.dataset.summary || '';
            runQuickEval({ persona: activePersona });
        });
    });

    briefInput.addEventListener('input', () => {
        useCustomBrief = true;
        personaButtons.forEach((b) => b.classList.remove('active'));
    });

    document.getElementById('quick-eval-form').addEventListener('submit', (e) => {
        e.preventDefault();
        if (useCustomBrief && briefInput.value.trim() !== '') {
            runQuickEval({ brief: briefInput.value.trim(), persona: activePersona });
        } else {
            runQuickEval({ persona: activePersona });
        }
    });
})();
</script>
<script src="https://nexabroad.com/widget.js" defer></script>
</body>
</html>
