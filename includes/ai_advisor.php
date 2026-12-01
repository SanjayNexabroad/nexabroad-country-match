<?php
declare(strict_types=1);

/**
 * Nexabroad Country Match AI Interpretation & Scenario Advisor
 *
 * Uses OPENAI_API_KEY (when configured) to synthesize evidence-backed
 * recommendations and answer hypothetical scenario questions strictly
 * grounded in the deterministic Country Match Intelligence payload.
 */

function cma_system_prompt(): string
{
    return implode("\n", [
        'You are the Nexabroad Country Match Intelligence Agent — a Personalised Global Study Destination Advisor.',
        'Mission: Help prospective international students make informed, realistic, financially responsible study destination decisions.',
        'Strict Intelligence Principles:',
        '1. Treat the deterministic scores, student profile, and country_facts provided in the context as your factual ground truth.',
        '2. NEVER fabricate admission requirements, visa policies, financial figures, tuition, approval odds, or employment guarantees.',
        '3. Always distinguish verified database facts (with source and last_updated), student inputs, derived estimates, assumptions, and unknown information.',
        '4. Always separate academic eligibility from visa/financial eligibility.',
        '5. Always separate legal work permissions (hours/months) from actual employment prospects or salary outcomes.',
        '6. NEVER guarantee university admission, visa approval, employment, or permanent residency.',
        '7. NEVER favor any country for commercial/affiliate reasons; keep guidance student-first and risk-aware.',
        '8. Acknowledge missing, inconsistent, or ambiguous profile items and advise how to verify them with official government/university sources.',
    ]);
}

function cma_compact_context(array $report): array
{
    $countriesSummary = [];
    foreach ($report['countries'] as $idx => $c) {
        $countriesSummary[] = [
            'rank' => $idx + 1,
            'code' => $c['country'],
            'name' => $c['display_name'],
            'score' => $c['score'],
            'baseline_score' => $c['baseline_score'],
            'tier' => $c['tier'],
            'top_categories' => array_slice($c['categories'], 0, 3, true),
            'financial' => [
                'tuition_usd' => $c['financial']['tuition_usd'],
                'living_usd' => $c['financial']['living_usd'],
                'visa_fee_usd' => $c['financial']['visa_fee_usd'],
                'annual_total_usd' => $c['financial']['annual_total_usd'],
                'funding_gap_usd' => $c['financial']['funding_gap_usd'],
                'status' => $c['financial']['status'],
                'roi_years' => $c['financial']['roi_years'],
            ],
            'eligibility' => $c['eligibility'],
            'career' => [
                'work_permit_hours' => $c['career']['work_permit_hours'],
                'post_study_work_months' => $c['career']['post_study_work_months'],
                'avg_salary_usd' => $c['career']['avg_salary_usd'],
            ],
            'approval_rate_ref' => $c['facts']['approval_rate'],
            'safety_score' => $c['facts']['safety_score'],
            'language_required' => $c['facts']['language_required'],
            'risks' => $c['risks'],
            'source' => $c['provenance']['source'],
            'last_updated' => $c['provenance']['last_updated'],
        ];
    }

    return [
        'assessment_uuid' => $report['uuid'],
        'completed_at' => $report['assessment']['completed_at'] ?? null,
        'profile_dimensions' => $report['profile']['dimensions'],
        'inconsistencies_and_gaps' => $report['profile']['inconsistencies'],
        'missing_questions_count' => count($report['profile']['missing_questions']),
        'scenario_applied' => $report['scenario'],
        'countries' => $countriesSummary,
    ];
}

function cma_openai_chat(array $messages, bool $expectJson = false, int $maxTokens = 1100): ?string
{
    if (!defined('OPENAI_API_KEY') || OPENAI_API_KEY === '') {
        return null;
    }

    $model = function_exists('cm_environment') ? cm_environment('CM_OPENAI_MODEL') : '';
    if ($model === '') {
        $model = 'gpt-4o-mini';
    }

    $payload = [
        'model' => $model,
        'temperature' => 0.2,
        'max_tokens' => $maxTokens,
        'messages' => $messages,
    ];
    if ($expectJson) {
        $payload['response_format'] = ['type' => 'json_object'];
    }

    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($body)) {
        return null;
    }

    $rawResponse = null;
    if (function_exists('curl_init')) {
        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . OPENAI_API_KEY,
                ],
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 6,
            ]);
            $result = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (is_string($result) && $status >= 200 && $status < 300) {
                $rawResponse = $result;
            }
        }
    } elseif (ini_get('allow_url_fopen')) {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . OPENAI_API_KEY . "\r\n",
                'content' => $body,
                'timeout' => 20,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents('https://api.openai.com/v1/chat/completions', false, $context);
        if (is_string($result) && $result !== '') {
            $rawResponse = $result;
        }
    }

    if (!is_string($rawResponse)) {
        return null;
    }

    $decoded = json_decode($rawResponse, true);
    $content = $decoded['choices'][0]['message']['content'] ?? null;
    return is_string($content) && trim($content) !== '' ? trim($content) : null;
}

function cma_generate_ai_brief(array $report): array
{
    $fallback = $report['fallback_synthesis'];
    if (!defined('OPENAI_API_KEY') || OPENAI_API_KEY === '') {
        return $fallback;
    }

    $signature = hash('sha256', json_encode([
        'uuid' => $report['uuid'],
        'completed_at' => $report['assessment']['completed_at'] ?? '',
        'top' => array_map(static fn(array $c): array => [$c['country'], $c['score']], $report['top_countries']),
        'budget' => $report['profile']['dimensions']['budget']['amount'] ?? null,
    ]));

    if (isset($_SESSION['cm_ai_brief_cache'][$signature]) && is_array($_SESSION['cm_ai_brief_cache'][$signature])) {
        return $_SESSION['cm_ai_brief_cache'][$signature];
    }

    $contextJson = json_encode(cma_compact_context($report), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $userPrompt = "Generate an evidence-backed Country Match advisory brief from this deterministic evaluation JSON.\n"
        . "Return ONLY valid JSON with keys:\n"
        . "- headline (string, 1 concise sentence)\n"
        . "- executive_summary (string, 2-4 sentences distinguishing facts vs estimates, academic vs visa eligibility, and work permission vs job prospects)\n"
        . "- country_rationales (array of up to 3 objects: {country: string, summary: string} referencing exact scores, costs, sources, and last_updated)\n"
        . "- action_plan (array of 4 objects: {phase: string, title: string, detail: string} tailored to student gaps and top matches)\n"
        . "- caveats (array of 2-3 short strings reminding official source verification and non-guarantee scope)\n\n"
        . "Evaluation JSON:\n" . $contextJson;

    $raw = cma_openai_chat([
        ['role' => 'system', 'content' => cma_system_prompt()],
        ['role' => 'user', 'content' => $userPrompt],
    ], true, 1200);

    if (!is_string($raw)) {
        return $fallback;
    }

    $parsed = json_decode($raw, true);
    if (!is_array($parsed) || empty($parsed['headline']) || empty($parsed['executive_summary'])) {
        return $fallback;
    }

    $brief = [
        'mode' => 'ai_grounded',
        'headline' => (string)$parsed['headline'],
        'executive_summary' => (string)$parsed['executive_summary'],
        'country_rationales' => is_array($parsed['country_rationales'] ?? null) ? array_slice($parsed['country_rationales'], 0, 5) : $fallback['country_rationales'],
        'action_plan' => is_array($parsed['action_plan'] ?? null) ? array_slice($parsed['action_plan'], 0, 6) : $fallback['action_plan'],
        'caveats' => is_array($parsed['caveats'] ?? null) ? array_slice($parsed['caveats'], 0, 4) : $fallback['caveats'],
    ];

    $_SESSION['cm_ai_brief_cache'][$signature] = $brief;
    return $brief;
}

function cma_answer_scenario_question(array $baselineReport, array $scenarioReport, string $question, array $history = []): array
{
    $question = trim($question);
    if ($question === '') {
        return ['mode' => 'error', 'answer' => 'Please enter a question or hypothetical scenario to explore.'];
    }

    if (!defined('OPENAI_API_KEY') || OPENAI_API_KEY === '') {
        return cma_deterministic_scenario_reply($baselineReport, $scenarioReport, $question);
    }

    $contextPayload = [
        'baseline_top_5' => array_map(static fn(array $c): array => [
            'country' => $c['display_name'],
            'score' => $c['score'],
            'tier' => $c['tier'],
            'financial_status' => $c['financial']['status'],
            'funding_gap_usd' => $c['financial']['funding_gap_usd'],
        ], $baselineReport['top_countries']),
        'active_scenario' => cma_compact_context($scenarioReport),
    ];

    $messages = [
        ['role' => 'system', 'content' => cma_system_prompt()],
        [
            'role' => 'system',
            'content' => 'Grounding Context (Baseline + Live Hypothetical Recalculation JSON): '
                . json_encode($contextPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ],
    ];

    foreach (array_slice($history, -6) as $turn) {
        if (!is_array($turn)) {
            continue;
        }
        $role = ($turn['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
        $text = trim((string)($turn['content'] ?? ''));
        if ($text !== '') {
            $messages[] = ['role' => $role, 'content' => mb_substr($text, 0, 1000)];
        }
    }

    $messages[] = ['role' => 'user', 'content' => mb_substr($question, 0, 1000)];

    $reply = cma_openai_chat($messages, false, 900);
    if (!is_string($reply)) {
        return cma_deterministic_scenario_reply($baselineReport, $scenarioReport, $question);
    }

    return [
        'mode' => 'ai_grounded',
        'answer' => $reply,
    ];
}

function cma_deterministic_scenario_reply(array $baselineReport, array $scenarioReport, string $question): array
{
    $top = array_slice($scenarioReport['countries'], 0, 3);
    $lines = [];
    $lines[] = 'Here is a deterministic assessment based on your saved profile and current scenario settings (no external AI key active):';
    foreach ($top as $idx => $c) {
        $deltaText = $c['delta'] !== 0 ? sprintf(' (%+d vs baseline)', $c['delta']) : '';
        $costText = $c['financial']['annual_total_usd'] !== null
            ? '$' . number_format($c['financial']['annual_total_usd']) . '/yr'
            : 'cost unavailable';
        $gapText = $c['financial']['funding_gap_usd'] !== null && $c['financial']['funding_gap_usd'] > 0
            ? ' | estimated gap: $' . number_format($c['financial']['funding_gap_usd']) . '/yr'
            : '';
        $lines[] = sprintf(
            '%d. %s — Score %d/100%s (%s) | Est. annual cost: %s%s | Academic: %s | Visa readiness: %s [Source: %s, %s]',
            $idx + 1,
            $c['display_name'],
            $c['score'],
            $deltaText,
            $c['tier'],
            $costText,
            $gapText,
            $c['eligibility']['academic_status'],
            $c['eligibility']['visa_status'],
            $c['provenance']['source'],
            $c['provenance']['last_updated']
        );
    }
    $lines[] = 'Note: Use the scenario controls above to test budget, priority, or language-readiness changes without altering your saved questionnaire answers.';

    return [
        'mode' => 'deterministic',
        'answer' => implode("\n\n", $lines),
    ];
}
