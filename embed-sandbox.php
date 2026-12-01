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

header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: frame-ancestors 'self' https://nexabroad.com https://*.nexabroad.com http://127.0.0.1:* http://localhost:*;");

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/intelligence.php';
require_once __DIR__ . '/includes/demo_dataset.php';

$personas = cmd_demo_personas();
$initialReport = cmi_compile_demo_report('stem_masters');
$initialCountries = array_slice($initialReport['countries'], 0, 4);
$initialDims = $initialReport['profile']['dimensions'];
$initialBrief = $initialReport['fallback_synthesis'];

function cme_esc(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Nexabroad Country Match Live Sandbox</title>
    <style>
        :root {
            --navy: #10233f;
            --ink: #172b49;
            --muted: #5b6e85;
            --blue: #1677c8;
            --blue-dark: #0d5ea6;
            --sky: #eaf5ff;
            --line: #dbe7f3;
            --good-bg: #eaf9f0;
            --good-fg: #146c3b;
            --warn-bg: #fff6e5;
            --warn-fg: #8c5600;
            --risk-bg: #fdeeee;
            --risk-fg: #9f1d20;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: transparent; color: var(--ink); line-height: 1.55; }
        .agent-console { background: #fff; border: 1px solid #cce0f2; border-radius: 20px; padding: 20px; box-shadow: 0 14px 36px rgba(16,35,63,.08); }
        .console-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding-bottom: 12px; border-bottom: 1px solid var(--line); }
        .eyebrow { color: var(--blue); font-size: .72rem; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
        h3 { margin: 2px 0 0; color: var(--navy); font-size: 1.12rem; letter-spacing: -.02em; }
        .live-dot { display: inline-flex; align-items: center; gap: 7px; font-size: .76rem; font-weight: 800; color: var(--good-fg); background: var(--good-bg); padding: 4px 10px; border-radius: 999px; white-space: nowrap; }
        .live-dot::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: #16a34a; }
        .persona-row { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
        .persona-btn { border: 1px solid var(--line); background: #f7fbff; color: var(--navy); border-radius: 999px; padding: 6px 12px; font: inherit; font-size: .79rem; font-weight: 700; cursor: pointer; }
        .persona-btn.active, .persona-btn:hover { border-color: var(--blue); background: var(--sky); color: var(--blue-dark); }
        .brief-form { display: grid; gap: 10px; margin-top: 12px; }
        .brief-form textarea { width: 100%; min-height: 70px; padding: 10px 12px; border: 1px solid #c9d6e5; border-radius: 12px; font: inherit; font-size: .88rem; resize: vertical; }
        .brief-actions { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
        .match-meta { font-size: .78rem; color: var(--muted); }
        .button { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 0 15px; border-radius: 10px; border: 1px solid transparent; text-decoration: none; font: inherit; font-weight: 750; font-size: .86rem; cursor: pointer; }
        .button-primary { background: var(--blue); color: #fff; }
        .button-primary:hover { background: var(--blue-dark); }
        .button-secondary { background: #fff; color: var(--navy); border-color: var(--line); }
        .agent-output { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--line); }
        .signal-strip { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin-bottom: 10px; }
        .signal-box { background: #f7fafe; border: 1px solid #e3edf7; border-radius: 10px; padding: 8px 10px; font-size: .78rem; }
        .signal-box strong { display: block; color: var(--muted); font-size: .67rem; text-transform: uppercase; letter-spacing: .05em; }
        .match-list { display: grid; gap: 8px; }
        .match-row { display: grid; grid-template-columns: 1fr auto; gap: 10px; align-items: center; padding: 9px 12px; border: 1px solid var(--line); border-radius: 12px; background: #fbfdff; }
        .badge { display: inline-flex; align-items: center; padding: 2px 9px; border-radius: 999px; font-size: .72rem; font-weight: 750; }
        .badge-good { background: var(--good-bg); color: var(--good-fg); }
        .badge-warn { background: var(--warn-bg); color: var(--warn-fg); }
        .badge-risk { background: var(--risk-bg); color: var(--risk-fg); }
        .agent-summary { margin-top: 10px; padding: 11px 12px; border-radius: 12px; background: #f3f9ff; border: 1px solid #d5e8fa; font-size: .84rem; }
        .footer-cta { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 12px; }
        @media (max-width: 560px) { .signal-strip { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="agent-console" id="sandbox-root">
    <div class="console-head">
        <div>
            <div class="eyebrow">Live Agent Sandbox</div>
            <h3>Nexabroad Country Match Intelligence</h3>
        </div>
        <span class="live-dot">Live Interactive</span>
    </div>

    <div class="persona-row" id="persona-row">
        <?php $first = true; foreach ($personas as $pId => $persona): ?>
            <button type="button"
                    class="persona-btn<?= $first ? ' active' : '' ?>"
                    data-persona="<?= cme_esc($pId) ?>"
                    data-summary="<?= cme_esc($persona['summary']) ?>">
                <?= cme_esc($persona['label']) ?>
            </button>
        <?php $first = false; endforeach; ?>
    </div>

    <form class="brief-form" id="quick-eval-form">
        <textarea id="student-brief-input" aria-label="Student profile brief" placeholder="Describe any student profile (e.g., Indian BTech grad, 7.6 CGPA, $22k budget, IELTS 6.5, wants AI Master's with post-study PR)..."><?= cme_esc($personas['stem_masters']['summary']) ?></textarea>
        <div class="brief-actions">
            <span class="match-meta" id="eval-status">Showing instant evaluation for selected persona.</span>
            <button class="button button-primary" type="submit" id="run-agent-btn">Run Country Match Agent</button>
        </div>
    </form>

    <div class="agent-output">
        <div class="signal-strip" id="signal-strip">
            <div class="signal-box"><strong>Est. Budget</strong><?= $initialDims['budget']['amount'] !== null ? '$' . number_format((int)$initialDims['budget']['amount']) . '/yr' : 'Unclear' ?></div>
            <div class="signal-box"><strong>Level &amp; Field</strong><?= cme_esc($initialDims['study_level']['summary']) ?></div>
            <div class="signal-box"><strong>Language</strong><?= cme_esc(ucwords(str_replace('_', ' ', $initialDims['language']['status']))) ?></div>
        </div>

        <div class="match-list" id="match-list">
            <?php foreach ($initialCountries as $idx => $c): ?>
                <div class="match-row">
                    <div>
                        <strong>#<?= $idx + 1 ?> <?= cme_esc($c['display_name']) ?></strong>
                        <div class="match-meta">
                            Annual: <?= $c['financial']['annual_total_usd'] !== null ? '$' . number_format((int)$c['financial']['annual_total_usd']) : 'N/A' ?> ·
                            Academic: <?= cme_esc($c['eligibility']['academic_status']) ?> ·
                            Visa: <?= cme_esc($c['eligibility']['visa_status']) ?>
                        </div>
                    </div>
                    <div style="text-align:right;">
                        <strong style="color:var(--blue);font-size:1rem;"><?= (int)$c['score'] ?>/100</strong><br>
                        <span class="badge <?= $c['tier'] === 'Strong Match' ? 'badge-good' : ($c['tier'] === 'Viable Alternative' ? 'badge-warn' : 'badge-risk') ?>"><?= cme_esc($c['tier']) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="agent-summary" id="agent-summary">
            <strong>Agent Synthesis:</strong> <?= cme_esc($initialBrief['headline']) ?> <?= cme_esc($initialBrief['executive_summary']) ?>
        </div>

        <div class="footer-cta">
            <a class="button button-primary" id="open-full-report-btn" href="report.php?demo=stem_masters" target="_blank" rel="noopener">Open Full 11-Section Report →</a>
            <a class="button button-secondary" href="multi-country-form.php" target="_blank" rel="noopener">Launch Full Student Intake →</a>
        </div>
    </div>
</div>
<script>
(() => {
    const csrfToken = <?= json_encode($_SESSION['cm_csrf'], JSON_UNESCAPED_SLASHES) ?>;
    const root = document.getElementById('sandbox-root');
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

    function notifyResize() {
        if (window.parent && window.parent !== window) {
            const height = Math.ceil(document.documentElement.scrollHeight);
            window.parent.postMessage({ type: 'nexabroad-cm-resize', height }, '*');
        }
    }

    if (typeof ResizeObserver !== 'undefined') {
        new ResizeObserver(notifyResize).observe(root);
    }
    window.addEventListener('load', notifyResize);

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
                        <strong style="color:var(--blue);font-size:1rem;">${esc(c.score)}/100</strong><br>
                        <span class="badge ${tierClass(c.tier)}">${esc(c.tier)}</span>
                    </div>
                </div>
            `).join('');

            const brief = data.brief || {};
            agentSummary.innerHTML = `<strong>Agent Synthesis:</strong> ${esc(brief.headline || '')} ${esc(brief.executive_summary || '')}`;
            openReportBtn.href = data.report_url || 'report.php?demo=stem_masters';
            evalStatus.textContent = 'Live evaluation ready. Open the full 11-section report to inspect all modules.';
            notifyResize();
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
</body>
</html>
