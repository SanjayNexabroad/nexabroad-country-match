<?php
declare(strict_types=1);

/**
 * Nexabroad Country Match Intelligence Engine
 *
 * Deterministic, reproducible evaluation layer producing the 11 structured
 * outputs and supporting non-destructive hypothetical scenario simulations.
 */

function cmi_json_value(string $value): mixed
{
    $decoded = json_decode($value, true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
}

function cmi_values(mixed $value): array
{
    if (is_array($value)) {
        return array_values(array_filter(array_map('strval', $value), static fn(string $item): bool => trim($item) !== ''));
    }
    $value = trim((string)$value);
    return $value === '' ? [] : [$value];
}

function cmi_rule(array $rules, string $questionKey, string $optionValue, string $country): ?array
{
    $specific = $rules[$questionKey][$optionValue][$country] ?? null;
    if (is_array($specific)) {
        return $specific;
    }
    $generic = $rules[$questionKey][$optionValue]['*'] ?? null;
    return is_array($generic) ? $generic : null;
}

function cmi_humanize_key(string $key): string
{
    $label = ucwords(str_replace(['_', '-'], ' ', trim($key)));
    return $label !== '' ? $label : 'General';
}

function cmi_parse_budget_usd(string $rawText): array
{
    $text = strtolower(trim($rawText));
    if ($text === '') {
        return ['amount' => null, 'basis' => 'unknown', 'note' => 'No budget information provided.'];
    }

    if (preg_match('/(\d+(?:\.\d+)?)\s*k\s*[-–to]+\s*(\d+(?:\.\d+)?)\s*k/i', $text, $m)) {
        $low = (float)$m[1] * 1000;
        $high = (float)$m[2] * 1000;
        return [
            'amount' => (int)round(($low + $high) / 2),
            'min' => (int)$low,
            'max' => (int)$high,
            'basis' => 'derived_estimate',
            'note' => 'Midpoint estimated from selected budget range.',
        ];
    }

    if (preg_match('/(\d[\d,]{2,})\s*[-–_to]+\s*(\d[\d,]{2,})/i', $text, $m)) {
        $low = (float)str_replace(',', '', $m[1]);
        $high = (float)str_replace(',', '', $m[2]);
        if ($low > 0 && $high >= $low) {
            return [
                'amount' => (int)round(($low + $high) / 2),
                'min' => (int)$low,
                'max' => (int)$high,
                'basis' => 'derived_estimate',
                'note' => 'Midpoint estimated from selected budget range.',
            ];
        }
    }

    if (preg_match('/(?:under|below|less|up_to|upto|<)\D*(\d+(?:\.\d+)?)\s*k?/i', $text, $m)) {
        $val = (float)$m[1];
        if (str_contains($text, 'k') || $val < 500) {
            $val *= 1000;
        }
        return [
            'amount' => (int)round($val * 0.85),
            'max' => (int)round($val),
            'basis' => 'assumption',
            'note' => 'Conservative estimate (85% of stated upper ceiling).',
        ];
    }

    if (preg_match('/(?:above|over|more|plus|\+|>)\D*(\d+(?:\.\d+)?)\s*k?/i', $text, $m)) {
        $val = (float)$m[1];
        if (str_contains($text, 'k') || $val < 500) {
            $val *= 1000;
        }
        return [
            'amount' => (int)round($val * 1.1),
            'min' => (int)round($val),
            'basis' => 'assumption',
            'note' => 'Estimated above stated minimum threshold.',
        ];
    }

    if (preg_match('/(\d+(?:\.\d+)?)\s*k/i', $text, $m)) {
        return [
            'amount' => (int)round((float)$m[1] * 1000),
            'basis' => 'student_input',
            'note' => 'Parsed from student budget figure.',
        ];
    }

    if (preg_match('/(\d[\d,]{2,})/', $text, $m)) {
        $val = (int)str_replace(',', '', $m[1]);
        if ($val >= 500) {
            return [
                'amount' => $val,
                'basis' => 'student_input',
                'note' => 'Parsed from student budget figure.',
            ];
        }
    }

    return ['amount' => null, 'basis' => 'unknown', 'note' => 'Budget answer "' . $rawText . '" could not be mapped to a numeric USD amount.'];
}

function cmi_load_assessment_dataset(mysqli $db, string $uuid, string $centralStudentId): array
{
    $assessmentStmt = $db->prepare('SELECT id, status, total_questions, current_order, completed_at, submitted_at, student_id FROM cm_assessments WHERE assessment_uuid = ? LIMIT 1');
    if (!$assessmentStmt) {
        throw new RuntimeException('Assessment query unavailable.');
    }
    $assessmentStmt->bind_param('s', $uuid);
    $assessmentStmt->execute();
    $assessment = $assessmentStmt->get_result()->fetch_assoc();
    $assessmentStmt->close();

    if (!$assessment || (string)$assessment['status'] !== 'completed') {
        return ['error_code' => 404, 'error_message' => 'This assessment is not completed yet.'];
    }

    $linkedStudentId = trim((string)($assessment['student_id'] ?? ''));
    if ($linkedStudentId !== '' && $linkedStudentId !== $centralStudentId) {
        return ['error_code' => 403, 'error_message' => 'This report belongs to another Nexabroad student account.'];
    }

    $assessmentId = (int)$assessment['id'];
    $answerStmt = $db->prepare('SELECT question_key, answer_json, question_order FROM cm_assessment_answers WHERE assessment_id = ? ORDER BY question_order, id');
    if (!$answerStmt) {
        throw new RuntimeException('Answer query unavailable.');
    }
    $answerStmt->bind_param('i', $assessmentId);
    $answerStmt->execute();
    $answerResult = $answerStmt->get_result();
    $answers = [];
    while ($row = $answerResult->fetch_assoc()) {
        $answers[(string)$row['question_key']] = [
            'value' => cmi_json_value((string)$row['answer_json']),
            'raw' => (string)$row['answer_json'],
            'order' => (int)$row['question_order'],
        ];
    }
    $answerStmt->close();

    $questions = [];
    $questionMeta = [];
    $questionResult = $db->query("SELECT id, question_key, question_text, field_type, category, display_order FROM citizenship_questions WHERE target_country = 'Multi' AND is_active = 1 ORDER BY display_order, id");
    if (!$questionResult) {
        throw new RuntimeException('Question metadata unavailable.');
    }
    while ($row = $questionResult->fetch_assoc()) {
        $qKey = (string)$row['question_key'];
        $questionMeta[$qKey] = (string)$row['field_type'];
        $questions[] = $row;
    }

    $optionValues = [];
    $optionLabels = [];
    $optionResult = $db->query('SELECT question_key, option_value, option_label FROM citizenship_question_options ORDER BY question_key, display_order, id');
    if ($optionResult) {
        while ($row = $optionResult->fetch_assoc()) {
            $qKey = (string)$row['question_key'];
            $optVal = (string)$row['option_value'];
            $optionValues[$qKey][] = $optVal;
            $optionLabels[$qKey][$optVal] = (string)$row['option_label'];
        }
    }

    $countryRows = [];
    $countryResult = $db->query('SELECT country, display_name, approval_rate, avg_tuition_usd, avg_living_usd, post_study_work_months, visa_fee_usd, work_permit_hours, safety_score, avg_salary_usd, healthcare_rating, student_satisfaction, language_required, language_difficulty, roi_years, women_safety_score, source, last_updated FROM country_facts WHERE is_active = 1 ORDER BY display_order, country');
    if (!$countryResult) {
        throw new RuntimeException('Country facts unavailable.');
    }
    while ($row = $countryResult->fetch_assoc()) {
        $countryRows[(string)$row['country']] = $row;
    }
    if (!$countryRows) {
        throw new RuntimeException('No active country facts are available.');
    }

    $citizenships = [];
    $citizenshipResult = $db->query("SELECT DISTINCT citizenship FROM unified_scoring WHERE is_active = 1 AND citizenship <> '' ORDER BY citizenship");
    if ($citizenshipResult) {
        while ($row = $citizenshipResult->fetch_assoc()) {
            $citizenships[] = (string)$row['citizenship'];
        }
    }
    $rawCitizenship = (string)($answers['citizenship']['value'] ?? '');
    $citizenship = $rawCitizenship;
    $citizenshipAssumed = false;
    if (!in_array($citizenship, $citizenships, true)) {
        $citizenship = count($citizenships) > 0 ? $citizenships[0] : '';
        $citizenshipAssumed = true;
    }

    $countryCodes = array_keys($countryRows);
    $placeholders = implode(',', array_fill(0, count($countryCodes), '?'));
    $ruleSql = "SELECT question_key, option_value, target_country, points, category FROM unified_scoring WHERE is_active = 1 AND citizenship = ? AND (target_country IS NULL OR target_country IN ($placeholders))";
    $ruleStmt = $db->prepare($ruleSql);
    if (!$ruleStmt) {
        throw new RuntimeException('Scoring rules unavailable.');
    }
    $types = 's' . str_repeat('s', count($countryCodes));
    $ruleStmt->bind_param($types, ...array_merge([$citizenship], $countryCodes));
    $ruleStmt->execute();
    $ruleResult = $ruleStmt->get_result();
    $rules = [];
    while ($row = $ruleResult->fetch_assoc()) {
        $target = $row['target_country'] === null ? '*' : (string)$row['target_country'];
        $rules[(string)$row['question_key']][(string)$row['option_value']][$target] = [
            'points' => (int)$row['points'],
            'category' => (string)$row['category'],
        ];
    }
    $ruleStmt->close();

    $riskRowsByCountry = [];
    $riskStmt = $db->prepare('SELECT risk_key, title, explanation, recommended_action, evidence_needed, fixability, target_country FROM risk_guidance ORDER BY display_order, id');
    if ($riskStmt) {
        $riskStmt->execute();
        $riskResult = $riskStmt->get_result();
        while ($row = $riskResult->fetch_assoc()) {
            $riskRowsByCountry[(string)$row['target_country']][] = $row;
        }
        $riskStmt->close();
    }

    return [
        'error_code' => 0,
        'uuid' => $uuid,
        'assessment' => $assessment,
        'answers' => $answers,
        'questions' => $questions,
        'question_meta' => $questionMeta,
        'option_values' => $optionValues,
        'option_labels' => $optionLabels,
        'country_rows' => $countryRows,
        'rules' => $rules,
        'citizenship' => $citizenship,
        'citizenship_raw' => $rawCitizenship,
        'citizenship_assumed' => $citizenshipAssumed,
        'risk_guidance' => $riskRowsByCountry,
    ];
}

function cmi_build_student_profile(array $dataset, array $scenario = []): array
{
    $questions = $dataset['questions'];
    $answers = $dataset['answers'];
    $optionLabels = $dataset['option_labels'];

    $preferredCountry = (string)($answers['preferred_country']['value'] ?? '');
    $visibleQuestions = [];
    foreach ($questions as $idx => $q) {
        $qKey = (string)$q['question_key'];
        if ($qKey === 'visa_office' && strtolower($preferredCountry) !== 'usa') {
            continue;
        }
        $visibleQuestions[] = ['form_index' => count($visibleQuestions), 'question' => $q];
    }

    $grouped = [];
    $itemsByKey = [];
    $missingQuestions = [];

    foreach ($visibleQuestions as $entry) {
        $q = $entry['question'];
        $formIndex = $entry['form_index'];
        $qKey = (string)$q['question_key'];
        $category = trim((string)($q['category'] ?? 'general')) ?: 'general';
        $hasAnswer = isset($answers[$qKey]);
        $rawValues = $hasAnswer ? cmi_values($answers[$qKey]['value']) : [];

        $displayLabels = [];
        foreach ($rawValues as $val) {
            $displayLabels[] = $optionLabels[$qKey][$val] ?? cmi_humanize_key($val);
        }

        if (!$hasAnswer || count($rawValues) === 0) {
            $missingQuestions[] = [
                'question_key' => $qKey,
                'question_text' => (string)$q['question_text'],
                'category' => $category,
                'form_index' => $formIndex,
            ];
        }

        $item = [
            'question_key' => $qKey,
            'question_text' => (string)$q['question_text'],
            'category' => $category,
            'field_type' => (string)$q['field_type'],
            'form_index' => $formIndex,
            'raw_values' => $rawValues,
            'display_value' => $displayLabels ? implode(', ', $displayLabels) : 'Not provided',
            'is_answered' => count($rawValues) > 0,
        ];
        $grouped[$category][] = $item;
        $itemsByKey[$qKey] = $item;
    }

    $findFirstMatching = static function (array $needles) use ($itemsByKey): ?array {
        foreach ($itemsByKey as $key => $item) {
            $haystack = strtolower($key . ' ' . $item['category'] . ' ' . $item['question_text']);
            foreach ($needles as $needle) {
                if (str_contains($haystack, $needle)) {
                    return $item;
                }
            }
        }
        return null;
    };

    $budgetItem = $findFirstMatching(['budget', 'funding', 'tuition_budget', 'annual_budget', 'financial_capacity']);
    $budgetRaw = $budgetItem ? implode(' ', $budgetItem['raw_values']) : '';
    $budgetLabel = $budgetItem ? $budgetItem['display_value'] : '';
    $budgetParsed = cmi_parse_budget_usd($budgetRaw !== '' ? $budgetRaw : $budgetLabel);
    if ($budgetParsed['amount'] === null && $budgetLabel !== '' && $budgetLabel !== 'Not provided') {
        $budgetParsed = cmi_parse_budget_usd($budgetLabel);
    }

    if (isset($scenario['budget_usd']) && is_numeric($scenario['budget_usd']) && (int)$scenario['budget_usd'] > 0) {
        $budgetParsed = [
            'amount' => (int)$scenario['budget_usd'],
            'basis' => 'scenario_override',
            'note' => 'Hypothetical scenario budget override (saved assessment preserved).',
        ];
    }

    $languageItem = $findFirstMatching(['english', 'ielts', 'toefl', 'language_test', 'proficiency', 'language']);
    $academicItem = $findFirstMatching(['gpa', 'percentage', 'grade', 'cgpa', 'academic_score', 'marks']);
    $studyLevelItem = $findFirstMatching(['study_level', 'degree_level', 'program_level', 'target_degree', 'level']);
    $fieldItem = $findFirstMatching(['field', 'major', 'discipline', 'subject', 'course', 'stream']);
    $gapItem = $findFirstMatching(['gap', 'study_gap', 'break']);
    $refusalItem = $findFirstMatching(['refusal', 'rejection', 'visa_history', 'denied']);
    $workPriorityItem = $findFirstMatching(['post_study', 'work', 'pr', 'settlement', 'career', 'employment']);
    $intakeItem = $findFirstMatching(['intake', 'timeline', 'start_date', 'when']);

    $languageStatus = 'unknown';
    $languageSummary = $languageItem ? $languageItem['display_value'] : 'Not specified';
    if (!empty($scenario['language_readiness']) && in_array($scenario['language_readiness'], ['ready', 'in_progress', 'not_started'], true)) {
        $languageStatus = (string)$scenario['language_readiness'];
        $languageSummary .= ' (Scenario: ' . cmi_humanize_key($languageStatus) . ')';
    } elseif ($languageItem && $languageItem['is_answered']) {
        $langText = strtolower($languageItem['display_value'] . ' ' . implode(' ', $languageItem['raw_values']));
        if (preg_match('/(yes|ready|completed|ielts|toefl|pte|native|exempt|high|7\.|8\.|6\.5|90|100)/', $langText)) {
            $languageStatus = 'ready';
        } elseif (preg_match('/(plan|soon|preparing|retake|progress|6\.0|5\.5)/', $langText)) {
            $languageStatus = 'in_progress';
        } elseif (preg_match('/(no|none|not_taken|not_started|beginner|low)/', $langText)) {
            $languageStatus = 'not_started';
        } else {
            $languageStatus = 'in_progress';
        }
    }

    $inconsistencies = [];
    if ($dataset['citizenship_assumed']) {
        $inconsistencies[] = [
            'type' => 'assumption',
            'title' => 'Citizenship rule set assumed',
            'detail' => $dataset['citizenship_raw'] === ''
                ? 'Citizenship was not recorded in the saved answers; scoring defaulted to "' . $dataset['citizenship'] . '".'
                : 'Recorded citizenship "' . $dataset['citizenship_raw'] . '" has no dedicated rule set; defaulted to "' . $dataset['citizenship'] . '".',
            'form_index' => $itemsByKey['citizenship']['form_index'] ?? 0,
        ];
    }
    if ($budgetParsed['amount'] === null) {
        $inconsistencies[] = [
            'type' => 'missing',
            'title' => 'Numeric annual budget unclear',
            'detail' => 'Financial feasibility uses estimated USD comparisons. Specify or simulate an annual USD budget for exact funding-gap checks.',
            'form_index' => $budgetItem['form_index'] ?? null,
        ];
    }
    if ($languageStatus === 'unknown') {
        $inconsistencies[] = [
            'type' => 'missing',
            'title' => 'Language readiness not clearly identified',
            'detail' => 'No verified English or destination language readiness answer was matched; academic admission checks assume proof will be required.',
            'form_index' => $languageItem['form_index'] ?? null,
        ];
    }

    return [
        'grouped' => $grouped,
        'items_by_key' => $itemsByKey,
        'answered_count' => count($answers),
        'total_visible_questions' => count($visibleQuestions),
        'missing_questions' => $missingQuestions,
        'inconsistencies' => $inconsistencies,
        'dimensions' => [
            'citizenship' => [
                'value' => $dataset['citizenship'],
                'raw' => $dataset['citizenship_raw'],
                'assumed' => $dataset['citizenship_assumed'],
            ],
            'preferred_country' => $preferredCountry,
            'budget' => $budgetParsed + [
                'label' => $budgetLabel ?: 'Not specified',
                'form_index' => $budgetItem['form_index'] ?? null,
            ],
            'language' => [
                'status' => $languageStatus,
                'summary' => $languageSummary,
                'form_index' => $languageItem['form_index'] ?? null,
            ],
            'academic' => [
                'summary' => $academicItem ? $academicItem['display_value'] : 'Not specified',
                'raw' => $academicItem ? implode(' ', $academicItem['raw_values']) : '',
                'form_index' => $academicItem['form_index'] ?? null,
            ],
            'study_level' => [
                'summary' => $studyLevelItem ? $studyLevelItem['display_value'] : 'Not specified',
                'raw' => $studyLevelItem ? implode(' ', $studyLevelItem['raw_values']) : '',
                'form_index' => $studyLevelItem['form_index'] ?? null,
            ],
            'field' => [
                'summary' => $fieldItem ? $fieldItem['display_value'] : 'Not specified',
                'form_index' => $fieldItem['form_index'] ?? null,
            ],
            'study_gap' => [
                'summary' => $gapItem ? $gapItem['display_value'] : 'Not specified',
                'raw' => $gapItem ? implode(' ', $gapItem['raw_values']) : '',
            ],
            'visa_refusal' => [
                'summary' => $refusalItem ? $refusalItem['display_value'] : 'Not specified',
                'raw' => $refusalItem ? implode(' ', $refusalItem['raw_values']) : '',
            ],
            'career_goal' => [
                'summary' => $workPriorityItem ? $workPriorityItem['display_value'] : 'Not specified',
            ],
            'intake' => [
                'summary' => $intakeItem ? $intakeItem['display_value'] : 'Not specified',
            ],
        ],
    ];
}

function cmi_priority_multiplier(string $category, string $priorityFocus): float
{
    $cat = strtolower($category);
    return match ($priorityFocus) {
        'affordability' => (str_contains($cat, 'financ') || str_contains($cat, 'cost') || str_contains($cat, 'budget') || str_contains($cat, 'roi')) ? 1.45 : 1.0,
        'career_roi' => (str_contains($cat, 'career') || str_contains($cat, 'work') || str_contains($cat, 'employ') || str_contains($cat, 'post') || str_contains($cat, 'roi')) ? 1.45 : 1.0,
        'visa_safety' => (str_contains($cat, 'visa') || str_contains($cat, 'immig') || str_contains($cat, 'safety') || str_contains($cat, 'approval')) ? 1.45 : 1.0,
        'academics' => (str_contains($cat, 'academ') || str_contains($cat, 'educat') || str_contains($cat, 'lang')) ? 1.45 : 1.0,
        default => 1.0,
    };
}

function cmi_evaluate_countries(array $dataset, array $profile, array $scenario = []): array
{
    $answers = $dataset['answers'];
    $rules = $dataset['rules'];
    $questionMeta = $dataset['question_meta'];
    $optionValues = $dataset['option_values'];
    $countryRows = $dataset['country_rows'];
    $riskGuidance = $dataset['risk_guidance'];

    $priorityFocus = (string)($scenario['priority_focus'] ?? 'balanced');
    $budgetUsd = $profile['dimensions']['budget']['amount'];
    $languageStatus = $profile['dimensions']['language']['status'];
    $refusalRaw = strtolower((string)$profile['dimensions']['visa_refusal']['raw']);
    $gapRaw = strtolower((string)$profile['dimensions']['study_gap']['raw']);
    $academicRaw = strtolower((string)$profile['dimensions']['academic']['raw']);

    $hasPriorRefusal = $refusalRaw !== '' && (bool)preg_match('/(yes|refus|reject|denied|1\+|multiple)/', $refusalRaw);
    $hasLongGap = $gapRaw !== '' && (bool)preg_match('/(3|4|5|more|above|long|over_2)/', $gapRaw);
    $hasLowAcademic = $academicRaw !== '' && (bool)preg_match('/(below|low|under_55|under_60|2\.0|2\.5|third|pass)/', $academicRaw);

    $results = [];
    foreach ($countryRows as $country => $facts) {
        $baseEarned = 0;
        $baseMaximum = 0;
        $weightedEarned = 0.0;
        $weightedMax = 0.0;
        $categories = [];
        $categoryMax = [];
        $auditTrail = [];

        foreach ($answers as $questionKey => $answer) {
            $values = cmi_values($answer['value']);
            if (!$values || !isset($rules[$questionKey])) {
                continue;
            }
            $candidateOptions = array_values(array_unique(array_merge($optionValues[$questionKey] ?? [], $values)));
            $isMulti = ($questionMeta[$questionKey] ?? '') === 'multi_select';

            if ($isMulti) {
                foreach ($candidateOptions as $option) {
                    $rule = cmi_rule($rules, $questionKey, $option, $country);
                    if ($rule) {
                        $pts = max(0, (int)$rule['points']);
                        $baseMaximum += $pts;
                        $cat = (string)$rule['category'];
                        $mult = cmi_priority_multiplier($cat, $priorityFocus);
                        $weightedMax += $pts * $mult;
                        $categoryMax[$cat] = ($categoryMax[$cat] ?? 0) + $pts;
                    }
                }
                foreach ($values as $value) {
                    $rule = cmi_rule($rules, $questionKey, $value, $country);
                    if ($rule) {
                        $pts = (int)$rule['points'];
                        $cat = (string)$rule['category'];
                        $mult = cmi_priority_multiplier($cat, $priorityFocus);
                        $baseEarned += $pts;
                        $weightedEarned += $pts * $mult;
                        $categories[$cat] = ($categories[$cat] ?? 0) + $pts;
                        $auditTrail[] = [
                            'question_key' => $questionKey,
                            'value' => $value,
                            'category' => $cat,
                            'points' => $pts,
                        ];
                    }
                }
            } else {
                $best = null;
                foreach ($candidateOptions as $option) {
                    $rule = cmi_rule($rules, $questionKey, $option, $country);
                    if ($rule && ($best === null || (int)$rule['points'] > (int)$best['points'])) {
                        $best = $rule;
                    }
                }
                $actual = cmi_rule($rules, $questionKey, $values[0], $country);
                if ($best) {
                    $pts = max(0, (int)$best['points']);
                    $cat = (string)$best['category'];
                    $mult = cmi_priority_multiplier($cat, $priorityFocus);
                    $baseMaximum += $pts;
                    $weightedMax += $pts * $mult;
                    $categoryMax[$cat] = ($categoryMax[$cat] ?? 0) + $pts;
                }
                if ($actual) {
                    $pts = (int)$actual['points'];
                    $cat = (string)$actual['category'];
                    $mult = cmi_priority_multiplier($cat, $priorityFocus);
                    $baseEarned += $pts;
                    $weightedEarned += $pts * $mult;
                    $categories[$cat] = ($categories[$cat] ?? 0) + $pts;
                    $auditTrail[] = [
                        'question_key' => $questionKey,
                        'value' => $values[0],
                        'category' => $cat,
                        'points' => $pts,
                    ];
                }
            }
        }

        $baseScore = $baseMaximum > 0 ? max(0, min(100, (int)round(($baseEarned / $baseMaximum) * 100))) : 0;

        // Financial calculations (strictly from country_facts DB values)
        $tuition = is_numeric($facts['avg_tuition_usd']) ? (int)$facts['avg_tuition_usd'] : null;
        $living = is_numeric($facts['avg_living_usd']) ? (int)$facts['avg_living_usd'] : null;
        $visaFee = is_numeric($facts['visa_fee_usd']) ? (int)$facts['visa_fee_usd'] : 0;
        $annualCost = ($tuition !== null && $living !== null) ? ($tuition + $living) : null;
        $firstYearOutlay = $annualCost !== null ? ($annualCost + $visaFee) : null;

        $fundingGap = null;
        $financialStatus = 'unknown';
        $financialReason = 'Annual cost or student budget figure is unavailable.';
        if ($annualCost !== null && $budgetUsd !== null) {
            $fundingGap = max(0, $annualCost - $budgetUsd);
            if ($budgetUsd >= $annualCost * 1.05) {
                $financialStatus = 'feasible';
                $financialReason = 'Estimated annual cost fits within stated/simulated budget with a buffer.';
            } elseif ($budgetUsd >= $annualCost * 0.85) {
                $financialStatus = 'stretch';
                $financialReason = 'Within 15% of estimated annual cost; requires scholarship, loan, or tighter city selection.';
            } else {
                $financialStatus = 'gap';
                $financialReason = 'Estimated annual cost exceeds stated/simulated budget by $' . number_format($fundingGap) . '.';
            }
        }

        // Apply deterministic scenario budget adjustment ONLY in scenarioScore when budget_usd is simulated
        $scenarioScore = $weightedMax > 0 ? max(0, min(100, (int)round(($weightedEarned / $weightedMax) * 100))) : $baseScore;
        if (!empty($scenario['budget_usd']) && $annualCost !== null && $budgetUsd !== null) {
            if ($financialStatus === 'feasible') {
                $scenarioScore = min(100, $scenarioScore + 5);
            } elseif ($financialStatus === 'gap') {
                $scenarioScore = max(0, $scenarioScore - 8);
            }
        }
        if (!empty($scenario['language_readiness'])) {
            if ($scenario['language_readiness'] === 'ready') {
                $scenarioScore = min(100, $scenarioScore + 4);
            } elseif ($scenario['language_readiness'] === 'not_started') {
                $scenarioScore = max(0, $scenarioScore - 5);
            }
        }

        // Separate Academic Eligibility from Visa/Financial Eligibility
        $langRequired = trim((string)($facts['language_required'] ?? ''));
        $langDifficulty = strtolower(trim((string)($facts['language_difficulty'] ?? '')));
        $academicNotes = [];
        $academicStatus = 'Compatible';
        if ($hasLowAcademic) {
            $academicStatus = 'Conditional';
            $academicNotes[] = 'Reported academic score band may require pathway/foundation entry or less selective institutions.';
        }
        if ($hasLongGap) {
            $academicStatus = 'Conditional';
            $academicNotes[] = 'Extended study gap requires documented work, training, or academic continuity explanation.';
        }
        if ($languageStatus === 'not_started') {
            $academicStatus = 'Conditional';
            $academicNotes[] = 'Language proficiency proof (' . ($langRequired ?: 'institutional standard') . ') is not yet completed.';
        } elseif ($languageStatus === 'unknown') {
            $academicNotes[] = 'Language readiness unverified; universities require proof of ' . ($langRequired ?: 'instruction language') . '.';
        }
        if (str_contains($langDifficulty, 'high') || str_contains($langDifficulty, 'hard')) {
            $academicNotes[] = 'Destination has higher local language demand (' . ($langRequired ?: 'local + English') . ') for daily life or specific tracks.';
        }
        if (!$academicNotes) {
            $academicNotes[] = 'No deterministic academic blockers detected in recorded responses; verify program-specific entry prerequisites.';
        }

        $approvalRate = is_numeric($facts['approval_rate']) ? (float)$facts['approval_rate'] : null;
        $visaNotes = [];
        $visaStatus = 'Standard Review';
        if ($financialStatus === 'gap') {
            $visaStatus = 'High Risk';
            $visaNotes[] = 'Financial proof gap of ~$' . number_format((int)$fundingGap) . '/yr may block visa financial-capacity verification.';
        } elseif ($financialStatus === 'stretch') {
            $visaStatus = 'Moderate Risk';
            $visaNotes[] = 'Tight financial margin; liquid proof of funds / sanctioned education loan documentation is critical.';
        } elseif ($financialStatus === 'unknown') {
            $visaNotes[] = 'Financial proof sufficiency cannot be verified until a clear annual budget is supplied.';
        }
        if ($hasPriorRefusal) {
            $visaStatus = 'High Risk';
            $visaNotes[] = 'Prior visa refusal requires full disclosure and addressing earlier refusal grounds.';
        }
        if ($approvalRate !== null && $approvalRate < 65) {
            if ($visaStatus === 'Standard Review') {
                $visaStatus = 'Moderate Risk';
            }
            $visaNotes[] = 'Historical reference approval rate (' . $approvalRate . '%) indicates stricter documentation scrutiny.';
        }
        if (!$visaNotes) {
            $visaNotes[] = 'No major deterministic financial or refusal flags found; official embassy rules still apply.';
        }

        // Risks across 4 dimensions + DB risk_guidance
        $dbRisks = [];
        foreach (($riskGuidance[$country] ?? []) as $row) {
            if (isset($answers[(string)$row['risk_key']])) {
                $dbRisks[] = $row;
            }
            if (count($dbRisks) >= 4) {
                break;
            }
        }

        $structuredRisks = [
            'academic' => $academicStatus !== 'Compatible' ? $academicNotes : [],
            'financial' => in_array($financialStatus, ['gap', 'stretch', 'unknown'], true) ? [$financialReason] : [],
            'immigration' => $visaStatus !== 'Standard Review' ? $visaNotes : [],
            'personal' => [],
        ];
        $safetyScore = is_numeric($facts['safety_score']) ? (float)$facts['safety_score'] : null;
        $womenSafety = is_numeric($facts['women_safety_score']) ? (float)$facts['women_safety_score'] : null;
        if ($safetyScore !== null && $safetyScore < 6.5) {
            $structuredRisks['personal'][] = 'Lower safety index (' . $safetyScore . '/10) in reference dataset; check campus city safety.';
        }
        if (str_contains($langDifficulty, 'high') || str_contains($langDifficulty, 'hard')) {
            $structuredRisks['personal'][] = 'Local language adaptation needed outside English-taught classrooms.';
        }

        arsort($categories);

        $tier = 'Challenging / Conditional';
        if ($scenarioScore >= 70 && $financialStatus !== 'gap' && $visaStatus !== 'High Risk') {
            $tier = 'Strong Match';
        } elseif ($scenarioScore >= 50) {
            $tier = 'Viable Alternative';
        }

        $results[] = [
            'country' => $country,
            'display_name' => (string)$facts['display_name'],
            'score' => $scenarioScore,
            'baseline_score' => $baseScore,
            'delta' => $scenarioScore - $baseScore,
            'earned' => $baseEarned,
            'maximum' => $baseMaximum,
            'tier' => $tier,
            'categories' => $categories,
            'category_max' => $categoryMax,
            'audit_trail' => $auditTrail,
            'facts' => $facts,
            'financial' => [
                'tuition_usd' => $tuition,
                'living_usd' => $living,
                'visa_fee_usd' => $visaFee,
                'annual_total_usd' => $annualCost,
                'first_year_total_usd' => $firstYearOutlay,
                'student_budget_usd' => $budgetUsd,
                'funding_gap_usd' => $fundingGap,
                'status' => $financialStatus,
                'reason' => $financialReason,
                'roi_years' => $facts['roi_years'],
            ],
            'eligibility' => [
                'academic_status' => $academicStatus,
                'academic_notes' => $academicNotes,
                'visa_status' => $visaStatus,
                'visa_notes' => $visaNotes,
            ],
            'career' => [
                'work_permit_hours' => $facts['work_permit_hours'],
                'post_study_work_months' => $facts['post_study_work_months'],
                'avg_salary_usd' => $facts['avg_salary_usd'],
                'roi_years' => $facts['roi_years'],
                'permission_vs_prospect_note' => 'Work permit hours and post-study months reflect legal authorization rules, not guaranteed job offers or salary outcomes.',
            ],
            'risks' => $structuredRisks,
            'db_guidance' => $dbRisks,
            'provenance' => [
                'source' => trim((string)($facts['source'] ?? '')) ?: 'Nexabroad internal country_facts table (source label missing)',
                'last_updated' => trim((string)($facts['last_updated'] ?? '')) ?: 'Date not recorded',
            ],
        ];
    }

    usort($results, static fn(array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['display_name'], $b['display_name']));
    return $results;
}

function cmi_build_fallback_synthesis(array $profile, array $countries): array
{
    $top = array_slice($countries, 0, 3);
    $strongMatches = array_values(array_filter($countries, static fn(array $c): bool => $c['tier'] === 'Strong Match'));
    $viableAlts = array_values(array_filter($countries, static fn(array $c): bool => $c['tier'] === 'Viable Alternative'));

    $topNames = array_map(static fn(array $c): string => $c['display_name'] . ' (' . $c['score'] . '/100)', $top);
    $headline = $topNames
        ? 'Top deterministic matches: ' . implode(', ', $topNames) . '.'
        : 'Assessment scored across active destinations.';

    $rationale = [];
    foreach ($top as $rank => $c) {
        $topCats = array_slice(array_keys($c['categories']), 0, 2);
        $catText = $topCats ? implode(' and ', array_map('cmi_humanize_key', $topCats)) : 'overall rule alignment';
        $rationale[] = [
            'country' => $c['display_name'],
            'summary' => sprintf(
                '#%d %s (%d/100 · %s): Strongest alignment in %s. Financial status: %s. Academic status: %s; Visa readiness: %s. Source: %s (updated %s).',
                $rank + 1,
                $c['display_name'],
                $c['score'],
                $c['tier'],
                $catText,
                cmi_humanize_key($c['financial']['status']),
                $c['eligibility']['academic_status'],
                $c['eligibility']['visa_status'],
                $c['provenance']['source'],
                $c['provenance']['last_updated']
            ),
        ];
    }

    $actionPlan = [];
    if ($profile['inconsistencies']) {
        $actionPlan[] = [
            'phase' => 'Immediate (Week 1–2)',
            'title' => 'Resolve profile gaps & clarify assumptions',
            'detail' => 'Review missing or estimated items (such as numeric USD budget or language readiness) in the questionnaire so financial and academic checks use verified inputs.',
        ];
    } else {
        $actionPlan[] = [
            'phase' => 'Immediate (Week 1–2)',
            'title' => 'Shortlist 2–3 target destinations & verify official portals',
            'detail' => 'Confirm program-specific entry prerequisites and current embassy financial thresholds directly on official government and university websites.',
        ];
    }

    $actionPlan[] = [
        'phase' => 'Near-Term (Month 1–2)',
        'title' => 'Prepare academic & language evidence',
        'detail' => 'Compile transcripts, degree certificates, and schedule/finalize required language tests (' . ($profile['dimensions']['language']['summary'] ?: 'IELTS/TOEFL or destination equivalent') . ').',
    ];
    $actionPlan[] = [
        'phase' => 'Funding & Visa Prep (Month 2–4)',
        'title' => 'Build verifiable financial documentation',
        'detail' => 'Align liquid savings, education loans, or scholarship applications with the highest first-year outlay among your shortlisted destinations, keeping a contingency buffer.',
    ];
    $actionPlan[] = [
        'phase' => 'Application & Transition (Month 4+)',
        'title' => 'Submit applications & track visa timelines',
        'detail' => 'Apply to balanced university tiers (reach/target/safe) before priority scholarship deadlines, and initiate visa documentation strictly after receiving official admission offers.',
    ];

    return [
        'mode' => 'deterministic',
        'headline' => $headline,
        'executive_summary' => sprintf(
            'Evaluated %d active destinations using deterministic scoring rules (%d strong match(es), %d viable alternative(s)). Academic compatibility and visa/financial readiness are assessed separately; final admission and visa decisions remain solely with universities and immigration authorities.',
            count($countries),
            count($strongMatches),
            count($viableAlts)
        ),
        'country_rationales' => $rationale,
        'action_plan' => $actionPlan,
        'caveats' => [
            'Country cost, salary, approval-rate, and post-study figures come from the Nexabroad country_facts dataset and should be re-verified against official government portals before applying.',
            'Suitability scores do not guarantee university admission, visa approval, employment, or permanent residency.',
        ],
    ];
}

function cmi_compile_from_dataset(array $dataset, array $scenario = []): array
{
    if (($dataset['error_code'] ?? 0) !== 0) {
        return $dataset;
    }

    $profile = cmi_build_student_profile($dataset, $scenario);
    $countries = cmi_evaluate_countries($dataset, $profile, $scenario);
    $fallbackSynthesis = cmi_build_fallback_synthesis($profile, $countries);

    return [
        'error_code' => 0,
        'uuid' => $dataset['uuid'],
        'is_demo' => (bool)($dataset['is_demo'] ?? false),
        'assessment' => $dataset['assessment'],
        'profile' => $profile,
        'countries' => $countries,
        'top_countries' => array_slice($countries, 0, 5),
        'scenario' => $scenario,
        'fallback_synthesis' => $fallbackSynthesis,
        'generated_at' => gmdate('Y-m-d H:i:s') . ' UTC',
    ];
}

function cmi_compile_report(mysqli $db, string $uuid, string $centralStudentId, array $scenario = []): array
{
    $dataset = cmi_load_assessment_dataset($db, $uuid, $centralStudentId);
    return cmi_compile_from_dataset($dataset, $scenario);
}

function cmi_compile_demo_report(string $personaId = 'stem_masters', array $customAnswers = [], array $scenario = []): array
{
    require_once __DIR__ . '/demo_dataset.php';
    $dataset = cmd_build_demo_dataset($personaId, $customAnswers);
    return cmi_compile_from_dataset($dataset, $scenario);
}
