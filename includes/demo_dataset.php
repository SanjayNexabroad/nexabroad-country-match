<?php
declare(strict_types=1);

/**
 * Self-contained Country Match Demo Dataset
 *
 * Powers the B2B SaaS live interactive sandbox on index.php, report.php?demo=...,
 * and scenario-api.php without requiring a live MySQL connection.
 */

function cmd_demo_personas(): array
{
    return [
        'stem_masters' => [
            'id' => 'stem_masters',
            'label' => 'STEM Master\'s · $28k Budget',
            'badge' => 'Popular B2B Case',
            'summary' => 'Indian BTech CS graduate, 7.8 CGPA, IELTS 7.0 ready, $24k–$32k/yr budget, 1-year work experience, seeking tech job & PR pathway.',
            'answers' => [
                'citizenship' => 'India',
                'study_level' => 'masters',
                'field' => 'computer_science_ai',
                'academic_score' => '75_85',
                'language_test' => 'ielts_7_ready',
                'annual_budget' => '24000_32000',
                'study_gap' => '1_year_work',
                'visa_refusal' => 'no',
                'career_priority' => 'post_study_pr',
                'intake' => 'fall_2027',
                'preferred_country' => 'ger',
            ],
        ],
        'business_ug' => [
            'id' => 'business_ug',
            'label' => 'Business Bachelor\'s · $45k Budget',
            'badge' => 'High-Budget UG',
            'summary' => 'UAE-based CBSE student, 84% average, IELTS 6.5 ready, $40k–$50k/yr budget, prioritizing English-speaking campuses and global career ROI.',
            'answers' => [
                'citizenship' => 'India',
                'study_level' => 'bachelors',
                'field' => 'business_finance',
                'academic_score' => '75_85',
                'language_test' => 'ielts_6_5_ready',
                'annual_budget' => '40000_50000',
                'study_gap' => 'none',
                'visa_refusal' => 'no',
                'career_priority' => 'global_career_roi',
                'intake' => 'fall_2027',
                'preferred_country' => 'uk',
            ],
        ],
        'budget_first' => [
            'id' => 'budget_first',
            'label' => 'Cost-Sensitive · $15k Budget',
            'badge' => 'Risk-Audit Case',
            'summary' => 'Graduate with 68% marks, language test not started, $12k–$18k/yr ceiling, 3-year study gap, seeking affordable tuition with strong visa clarity.',
            'answers' => [
                'citizenship' => 'India',
                'study_level' => 'masters',
                'field' => 'engineering_management',
                'academic_score' => '60_74',
                'language_test' => 'not_started',
                'annual_budget' => '12000_18000',
                'study_gap' => '3_plus_years',
                'visa_refusal' => 'no',
                'career_priority' => 'affordability_roi',
                'intake' => 'spring_2027',
                'preferred_country' => 'ger',
            ],
        ],
    ];
}

function cmd_parse_student_brief(string $brief): array
{
    $text = strtolower(trim($brief));
    $answers = cmd_demo_personas()['stem_masters']['answers'];

    // Budget extraction
    if (preg_match('/(\d+(?:\.\d+)?)\s*k/i', $text, $m)) {
        $amt = (int)round((float)$m[1] * 1000);
        $answers['annual_budget'] = (string)max(5000, min(200000, $amt));
    } elseif (preg_match('/\$?\s*(\d[\d,]{3,})/', $text, $m)) {
        $amt = (int)str_replace(',', '', $m[1]);
        if ($amt >= 4000) {
            $answers['annual_budget'] = (string)min(200000, $amt);
        }
    }

    // Study level
    if (preg_match('/(bachelor|undergrad|ug\b|12th|high school)/i', $text)) {
        $answers['study_level'] = 'bachelors';
    } elseif (preg_match('/(phd|doctorate)/i', $text)) {
        $answers['study_level'] = 'phd';
    } elseif (preg_match('/(master|msc|mba|ms\b|postgrad|pg\b|btech|engineering grad)/i', $text)) {
        $answers['study_level'] = 'masters';
    }

    // Field
    if (preg_match('/(business|finance|mba|marketing|management|commerce|econ)/i', $text)) {
        $answers['field'] = 'business_finance';
    } elseif (preg_match('/(health|nursing|medicine|bio|pharma)/i', $text)) {
        $answers['field'] = 'healthcare_life_sciences';
    } elseif (preg_match('/(data|ai|computer|cs\b|software|it\b|tech|cyber|engineer)/i', $text)) {
        $answers['field'] = 'computer_science_ai';
    }

    // Language
    if (preg_match('/(no ielts|not started|haven\'t taken|without ielts|no test)/i', $text)) {
        $answers['language_test'] = 'not_started';
    } elseif (preg_match('/(preparing|planning|retake|5\.5|6\.0)/i', $text)) {
        $answers['language_test'] = 'in_progress';
    } elseif (preg_match('/(ielts|toefl|pte|7\.|8\.|6\.5|ready|90|100)/i', $text)) {
        $answers['language_test'] = 'ielts_7_ready';
    }

    // Gap & refusal
    if (preg_match('/(refusal|rejected|denied)/i', $text)) {
        $answers['visa_refusal'] = 'yes_prior_refusal';
    }
    if (preg_match('/([3-9]|4|5)\+?\s*year.*gap|long gap/i', $text)) {
        $answers['study_gap'] = '3_plus_years';
    } elseif (preg_match('/no gap|fresh/i', $text)) {
        $answers['study_gap'] = 'none';
    }

    // Priority
    if (preg_match('/(cheap|low cost|afford|scholarship|budget)/i', $text)) {
        $answers['career_priority'] = 'affordability_roi';
    } elseif (preg_match('/(pr\b|settle|work|stay back|post[- ]study)/i', $text)) {
        $answers['career_priority'] = 'post_study_pr';
    } elseif (preg_match('/(salary|roi|top uni|rank)/i', $text)) {
        $answers['career_priority'] = 'global_career_roi';
    }

    return $answers;
}

function cmd_build_demo_dataset(string $personaId = 'stem_masters', array $customAnswers = []): array
{
    $personas = cmd_demo_personas();
    $persona = $personas[$personaId] ?? $personas['stem_masters'];
    $rawAnswers = $customAnswers ?: $persona['answers'];

    $questions = [
        ['id' => 1, 'question_key' => 'citizenship', 'question_text' => 'What is your country of citizenship?', 'field_type' => 'select', 'category' => 'personal', 'display_order' => 1],
        ['id' => 2, 'question_key' => 'study_level', 'question_text' => 'What degree level are you planning to pursue?', 'field_type' => 'select', 'category' => 'academic', 'display_order' => 2],
        ['id' => 3, 'question_key' => 'field', 'question_text' => 'What is your primary target field of study?', 'field_type' => 'select', 'category' => 'academic', 'display_order' => 3],
        ['id' => 4, 'question_key' => 'academic_score', 'question_text' => 'What is your latest academic grade band?', 'field_type' => 'select', 'category' => 'academic', 'display_order' => 4],
        ['id' => 5, 'question_key' => 'language_test', 'question_text' => 'What is your English / instruction language test readiness?', 'field_type' => 'select', 'category' => 'language', 'display_order' => 5],
        ['id' => 6, 'question_key' => 'annual_budget', 'question_text' => 'What is your estimated annual budget (tuition + living in USD)?', 'field_type' => 'select', 'category' => 'financial', 'display_order' => 6],
        ['id' => 7, 'question_key' => 'study_gap', 'question_text' => 'Do you have any gap since your last completed qualification?', 'field_type' => 'select', 'category' => 'academic', 'display_order' => 7],
        ['id' => 8, 'question_key' => 'visa_refusal', 'question_text' => 'Have you had any previous student or visitor visa refusal?', 'field_type' => 'select', 'category' => 'immigration', 'display_order' => 8],
        ['id' => 9, 'question_key' => 'career_priority', 'question_text' => 'What matters most in your study destination decision?', 'field_type' => 'select', 'category' => 'career', 'display_order' => 9],
        ['id' => 10, 'question_key' => 'intake', 'question_text' => 'When are you targeting to start your program?', 'field_type' => 'select', 'category' => 'preferences', 'display_order' => 10],
        ['id' => 11, 'question_key' => 'preferred_country', 'question_text' => 'Which destination are you currently leaning toward (if any)?', 'field_type' => 'select', 'category' => 'preferences', 'display_order' => 11],
    ];

    $optionLabels = [
        'citizenship' => ['India' => 'India'],
        'study_level' => ['bachelors' => 'Bachelor\'s Degree', 'masters' => 'Master\'s Degree', 'phd' => 'PhD / Doctorate'],
        'field' => ['computer_science_ai' => 'Computer Science & AI', 'business_finance' => 'Business & Finance', 'engineering_management' => 'Engineering & Management', 'healthcare_life_sciences' => 'Healthcare & Life Sciences'],
        'academic_score' => ['75_85' => '75%–85% / 7.5–8.5 CGPA', '60_74' => '60%–74% / 6.0–7.4 CGPA', 'below_60' => 'Below 60%'],
        'language_test' => ['ielts_7_ready' => 'IELTS 7.0+ / Equivalent Ready', 'ielts_6_5_ready' => 'IELTS 6.5 / Equivalent Ready', 'in_progress' => 'Preparing / Score In Progress', 'not_started' => 'Not Started Yet'],
        'annual_budget' => ['12000_18000' => '$12,000 – $18,000 / yr', '24000_32000' => '$24,000 – $32,000 / yr', '40000_50000' => '$40,000 – $50,000 / yr'],
        'study_gap' => ['none' => 'No gap', '1_year_work' => '1 year (relevant work)', '3_plus_years' => '3+ years gap'],
        'visa_refusal' => ['no' => 'No prior refusals', 'yes_prior_refusal' => 'Yes — prior visa refusal'],
        'career_priority' => ['post_study_pr' => 'Post-study work & settlement pathways', 'global_career_roi' => 'Global brand & salary ROI', 'affordability_roi' => 'Low cost & fast ROI'],
        'intake' => ['spring_2027' => 'Spring 2027', 'fall_2027' => 'Fall 2027'],
        'preferred_country' => ['ger' => 'Germany', 'uk' => 'United Kingdom', 'usa' => 'United States', 'ire' => 'Ireland', 'can' => 'Canada'],
    ];

    $optionValues = [];
    foreach ($optionLabels as $qKey => $opts) {
        $optionValues[$qKey] = array_keys($opts);
    }
    $questionMeta = [];
    foreach ($questions as $q) {
        $questionMeta[$q['question_key']] = $q['field_type'];
    }

    $answers = [];
    $order = 1;
    foreach ($rawAnswers as $qKey => $val) {
        $answers[$qKey] = [
            'value' => $val,
            'raw' => (string)$val,
            'order' => $order++,
        ];
    }

    $countrySpecs = [
        ['GER', 'Germany', 88, 1800, 12200, 18, 85, 20, 8.1, 58000, '8.7/10', '8.5/10', 'English (German A2/B1 helpful)', 'Moderate', 1.6, 8.0],
        ['IRE', 'Ireland', 89, 18500, 14500, 24, 70, 20, 8.3, 56000, '8.1/10', '8.4/10', 'English (IELTS 6.5)', 'Low', 2.3, 8.2],
        ['CAN', 'Canada', 64, 22000, 15000, 36, 110, 24, 8.2, 54000, '8.4/10', '8.2/10', 'English / French', 'Low', 2.7, 8.1],
        ['NED', 'Netherlands', 90, 17500, 14200, 12, 240, 16, 8.4, 55000, '8.8/10', '8.6/10', 'English (IELTS 6.5)', 'Moderate', 2.4, 8.3],
        ['UK', 'United Kingdom', 87, 24500, 15500, 24, 630, 20, 7.7, 50000, '8.2/10', '8.3/10', 'English (IELTS 6.5)', 'Low', 3.1, 7.6],
        ['SWE', 'Sweden', 85, 15000, 12800, 12, 145, 20, 8.5, 52000, '8.9/10', '8.4/10', 'English (IELTS 6.5)', 'Moderate', 2.2, 8.5],
        ['FIN', 'Finland', 86, 13500, 11500, 24, 380, 30, 8.8, 49000, '8.9/10', '8.5/10', 'English (Finnish helpful)', 'High', 2.1, 8.7],
        ['FRA', 'France', 82, 9500, 13200, 24, 110, 20, 7.4, 47000, '8.7/10', '8.0/10', 'English / French B2', 'High', 2.0, 7.2],
        ['AUS', 'Australia', 68, 28500, 17500, 24, 1050, 24, 8.1, 57000, '8.6/10', '8.3/10', 'English (IELTS 6.5)', 'Low', 3.4, 8.0],
        ['NZ', 'New Zealand', 76, 23500, 14500, 36, 450, 20, 8.6, 48000, '8.4/10', '8.3/10', 'English (IELTS 6.5)', 'Low', 3.1, 8.5],
        ['USA', 'United States', 72, 34000, 18000, 36, 535, 20, 7.1, 78000, '7.5/10', '8.4/10', 'English (IELTS/TOEFL)', 'Low', 2.9, 7.1],
        ['SGP', 'Singapore', 91, 27000, 15000, 12, 90, 16, 9.2, 58000, '9.0/10', '8.5/10', 'English (IELTS 6.5)', 'Low', 2.8, 9.1],
        ['DEN', 'Denmark', 84, 16000, 14500, 36, 320, 20, 8.6, 55000, '8.8/10', '8.4/10', 'English (Danish helpful)', 'Moderate', 2.3, 8.6],
        ['ITA', 'Italy', 78, 4500, 11000, 12, 60, 20, 7.3, 38000, '8.3/10', '7.9/10', 'English / Italian helpful', 'High', 1.9, 7.1],
        ['KOR', 'South Korea', 83, 9000, 10500, 24, 80, 20, 8.5, 40000, '8.9/10', '8.0/10', 'English / Korean TOPIK', 'High', 2.1, 8.2],
        ['MYS', 'Malaysia', 88, 7000, 6500, 12, 250, 20, 7.5, 26000, '7.9/10', '7.9/10', 'English (IELTS 6.0)', 'Low', 2.2, 7.3],
        ['UAE', 'United Arab Emirates', 90, 18000, 13500, 12, 450, 15, 9.0, 44000, '8.5/10', '8.1/10', 'English (IELTS 6.0)', 'Low', 2.6, 8.9],
    ];

    $countryRows = [];
    foreach ($countrySpecs as $s) {
        $countryRows[$s[0]] = [
            'country' => $s[0],
            'display_name' => $s[1],
            'approval_rate' => $s[2],
            'avg_tuition_usd' => $s[3],
            'avg_living_usd' => $s[4],
            'post_study_work_months' => $s[5],
            'visa_fee_usd' => $s[6],
            'work_permit_hours' => $s[7],
            'safety_score' => $s[8],
            'avg_salary_usd' => $s[9],
            'healthcare_rating' => $s[10],
            'student_satisfaction' => $s[11],
            'language_required' => $s[12],
            'language_difficulty' => $s[13],
            'roi_years' => $s[14],
            'women_safety_score' => $s[15],
            'source' => 'Nexabroad Reference Demo Dataset (connect DB for live country_facts)',
            'last_updated' => '2026-12-01',
        ];
    }

    // Build deterministic scoring rules across key dimensions so persona changes meaningfully shift rankings
    $rules = [];
    $addRule = static function (string $qKey, string $opt, string $country, int $pts, string $cat) use (&$rules): void {
        $rules[$qKey][$opt][$country] = ['points' => $pts, 'category' => $cat];
    };

    $lowCost = ['GER', 'ITA', 'MYS', 'KOR', 'FRA', 'FIN'];
    $midCost = ['SWE', 'DEN', 'NED', 'IRE', 'UAE', 'CAN', 'NZ'];
    $highCost = ['UK', 'AUS', 'SGP', 'USA'];
    $techHubs = ['GER', 'IRE', 'USA', 'CAN', 'NED', 'SGP', 'SWE', 'FIN'];
    $bizHubs = ['UK', 'USA', 'SGP', 'FRA', 'NED', 'IRE', 'AUS', 'UAE'];
    $englishNative = ['UK', 'IRE', 'CAN', 'AUS', 'NZ', 'USA', 'SGP'];

    foreach (array_keys($countryRows) as $code) {
        // Budget fit
        $isLow = in_array($code, $lowCost, true);
        $isMid = in_array($code, $midCost, true);
        $addRule('annual_budget', '12000_18000', $code, $isLow ? 25 : ($isMid ? 10 : 3), 'affordability');
        $addRule('annual_budget', '24000_32000', $code, $isLow ? 24 : ($isMid ? 22 : 11), 'affordability');
        $addRule('annual_budget', '40000_50000', $code, $isLow ? 20 : ($isMid ? 22 : 24), 'affordability');

        // Field fit
        $addRule('field', 'computer_science_ai', $code, in_array($code, $techHubs, true) ? 20 : 12, 'career_outcomes');
        $addRule('field', 'business_finance', $code, in_array($code, $bizHubs, true) ? 20 : 11, 'career_outcomes');
        $addRule('field', 'engineering_management', $code, in_array($code, ['GER', 'SWE', 'NED', 'CAN', 'UK', 'USA'], true) ? 19 : 12, 'career_outcomes');
        $addRule('field', 'healthcare_life_sciences', $code, in_array($code, ['AUS', 'CAN', 'UK', 'IRE', 'NZ', 'GER'], true) ? 19 : 11, 'career_outcomes');

        // Career priority
        $psw = (int)$countryRows[$code]['post_study_work_months'];
        $roi = (float)$countryRows[$code]['roi_years'];
        $addRule('career_priority', 'post_study_pr', $code, $psw >= 24 ? 22 : ($psw >= 18 ? 17 : 10), 'post_study_work');
        $addRule('career_priority', 'global_career_roi', $code, in_array($code, ['USA', 'UK', 'GER', 'IRE', 'SGP', 'CAN', 'AUS'], true) ? 22 : 12, 'career_outcomes');
        $addRule('career_priority', 'affordability_roi', $code, $roi <= 2.2 ? 22 : ($roi <= 2.8 ? 14 : 8), 'affordability');

        // Language readiness
        $isEng = in_array($code, $englishNative, true);
        $addRule('language_test', 'ielts_7_ready', $code, 16, 'academic_fit');
        $addRule('language_test', 'ielts_6_5_ready', $code, $isEng ? 15 : 14, 'academic_fit');
        $addRule('language_test', 'in_progress', $code, 10, 'academic_fit');
        $addRule('language_test', 'not_started', $code, $isEng ? 5 : 7, 'academic_fit');

        // Academic score & Visa
        $addRule('academic_score', '75_85', $code, 16, 'academic_fit');
        $addRule('academic_score', '60_74', $code, in_array($code, ['USA', 'SGP', 'UK'], true) ? 9 : 13, 'academic_fit');
        $addRule('visa_refusal', 'no', $code, (int)$countryRows[$code]['approval_rate'] >= 80 ? 15 : 10, 'visa_safety');
        $addRule('visa_refusal', 'yes_prior_refusal', $code, (int)$countryRows[$code]['approval_rate'] >= 85 ? 8 : 3, 'visa_safety');
        $addRule('study_gap', 'none', $code, 10, 'academic_fit');
        $addRule('study_gap', '1_year_work', $code, 9, 'academic_fit');
        $addRule('study_gap', '3_plus_years', $code, in_array($code, ['GER', 'UK', 'FRA'], true) ? 6 : 4, 'academic_fit');
    }

    $riskGuidance = [];
    foreach (array_keys($countryRows) as $code) {
        $riskGuidance[$code] = [
            [
                'risk_key' => 'annual_budget',
                'title' => 'Verify liquid proof-of-funds requirement',
                'explanation' => 'Embassy financial checks require verified liquid savings or sanctioned education loans covering tuition plus living expenses.',
                'recommended_action' => 'Compare your net liquid funds against official embassy proof-of-funds thresholds before submitting visa documents.',
                'evidence_needed' => 'Bank balance statements, education loan sanction letter, or blocked account confirmation.',
                'fixability' => 'High (with advance planning)',
            ],
            [
                'risk_key' => 'language_test',
                'title' => 'Program & visa language proficiency alignment',
                'explanation' => 'Conditional offers or unverified test scores can delay admission and CAS/visa issuance.',
                'recommended_action' => 'Complete IELTS/TOEFL/TestDaF well before priority intake deadlines.',
                'evidence_needed' => 'Official test score report meeting university and immigration minimums.',
                'fixability' => 'High (6–8 weeks prep)',
            ],
        ];
    }

    return [
        'error_code' => 0,
        'uuid' => 'demo-' . $personaId,
        'is_demo' => true,
        'persona' => $persona,
        'assessment' => [
            'id' => 0,
            'status' => 'completed',
            'total_questions' => count($questions),
            'current_order' => count($questions),
            'completed_at' => gmdate('Y-m-d H:i:s') . ' (Demo)',
            'submitted_at' => gmdate('Y-m-d H:i:s') . ' (Demo)',
            'student_id' => '',
        ],
        'answers' => $answers,
        'questions' => $questions,
        'question_meta' => $questionMeta,
        'option_values' => $optionValues,
        'option_labels' => $optionLabels,
        'country_rows' => $countryRows,
        'rules' => $rules,
        'citizenship' => 'India',
        'citizenship_raw' => 'India',
        'citizenship_assumed' => false,
        'risk_guidance' => $riskGuidance,
    ];
}
