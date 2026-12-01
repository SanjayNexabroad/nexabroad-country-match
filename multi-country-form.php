<?php
declare(strict_types=1);

// Secure Country Match questionnaire foundation.
// Database credentials remain in the shared configuration, never in this file.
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

if (!isset($_SESSION['multi_country_answers']) || !is_array($_SESSION['multi_country_answers'])) {
    $_SESSION['multi_country_answers'] = [];
}
if (!isset($_SESSION['cm_csrf']) || !is_string($_SESSION['cm_csrf'])) {
    $_SESSION['cm_csrf'] = bin2hex(random_bytes(32));
}

function cm_make_uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function cm_escape(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cm_find_or_create_assessment(mysqli $db, string $uuid, string $centralStudentId = ''): array
{
    $find = $db->prepare('SELECT id, status, current_order, student_id FROM cm_assessments WHERE assessment_uuid = ? LIMIT 1');
    if (!$find) {
        throw new RuntimeException('Assessment lookup unavailable.');
    }
    $find->bind_param('s', $uuid);
    $find->execute();
    $result = $find->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $find->close();
    if ($row) {
        $linkedStudent = trim((string)($row['student_id'] ?? ''));
        if ($centralStudentId !== '' && $linkedStudent === '') {
            $attach = $db->prepare("UPDATE cm_assessments SET student_id = ? WHERE id = ? AND (student_id IS NULL OR student_id = '')");
            if ($attach) { $attach->bind_param('si', $centralStudentId, $row['id']); $attach->execute(); $attach->close(); $linkedStudent = $centralStudentId; }
        }
        return [(int)$row['id'], (string)$row['status'], (int)$row['current_order'], $linkedStudent];
    }

    $status = 'in_progress';
    if ($centralStudentId !== '') {
        $create = $db->prepare('INSERT INTO cm_assessments (assessment_uuid, status, student_id) VALUES (?, ?, ?)');
    } else {
        $create = $db->prepare('INSERT INTO cm_assessments (assessment_uuid, status) VALUES (?, ?)');
    }
    if (!$create) {
        throw new RuntimeException('Assessment creation unavailable.');
    }
    if ($centralStudentId !== '') { $create->bind_param('sss', $uuid, $status, $centralStudentId); }
    else { $create->bind_param('ss', $uuid, $status); }
    if (!$create->execute()) {
        $create->close();
        throw new RuntimeException('Assessment creation failed.');
    }
    $id = (int)$create->insert_id;
    $create->close();
    return [$id, $status, 0, $centralStudentId];
}

function cm_load_saved_answers(mysqli $db, int $assessmentId): array
{
    $answers = [];
    $stmt = $db->prepare('SELECT question_key, answer_json FROM cm_assessment_answers WHERE assessment_id = ?');
    if (!$stmt) {
        throw new RuntimeException('Saved-answer lookup unavailable.');
    }
    $stmt->bind_param('i', $assessmentId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($result && ($row = $result->fetch_assoc())) {
        $answers[(string)$row['question_key']] = (string)$row['answer_json'];
    }
    $stmt->close();
    return $answers;
}

function cm_save_answer(mysqli $db, int $assessmentId, string $key, int $order, string $answerJson): void
{
    $stmt = $db->prepare('INSERT INTO cm_assessment_answers (assessment_id, question_key, question_order, answer_json) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE question_order = VALUES(question_order), answer_json = VALUES(answer_json), answered_at = CURRENT_TIMESTAMP');
    if (!$stmt) {
        throw new RuntimeException('Answer storage unavailable.');
    }
    $stmt->bind_param('isis', $assessmentId, $key, $order, $answerJson);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Answer storage failed.');
    }
    $stmt->close();
}

function cm_update_assessment(mysqli $db, int $assessmentId, int $total, int $currentOrder, string $status = 'in_progress'): void
{
    $stmt = $db->prepare('UPDATE cm_assessments SET total_questions = ?, current_order = ?, status = ? WHERE id = ?');
    if (!$stmt) {
        throw new RuntimeException('Assessment update unavailable.');
    }
    $stmt->bind_param('iisi', $total, $currentOrder, $status, $assessmentId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Assessment update failed.');
    }
    $stmt->close();
}

function cm_complete_assessment(mysqli $db, int $assessmentId, int $total): void
{
    $stmt = $db->prepare('UPDATE cm_assessments SET total_questions = ?, current_order = ?, status = \'completed\', submitted_at = CURRENT_TIMESTAMP, completed_at = CURRENT_TIMESTAMP WHERE id = ?');
    if (!$stmt) {
        throw new RuntimeException('Assessment completion unavailable.');
    }
    $stmt->bind_param('iii', $total, $total, $assessmentId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Assessment completion failed.');
    }
    $stmt->close();
}

function cm_redirect(int $index): never
{
    header('Location: multi-country-form.php?q=' . $index, true, 303);
    exit;
}

function cm_sync_central_assessment(?PDO $pdo, int $studentDbId, string $publicStudentId, string $assessmentUuid, string $status, string $linkedStudentId): void
{
    if (!$pdo || $studentDbId < 1 || $publicStudentId === '' || $linkedStudentId !== $publicStudentId) return;
    try { nx_sync_countrymatch_assessment($pdo, $studentDbId, $publicStudentId, $assessmentUuid, $status); } catch (Throwable $exception) { /* Product flow remains available if central logging is unavailable. */ }
}

$cmCentralStudent = (string)($_SESSION['cm_student_id'] ?? '');
$cmCentralStudentDbId = (int)($_SESSION['cm_student_db_id'] ?? 0);
$cmParentPdo = null;
$cmBridgeFile = dirname(__DIR__, 2) . '/private_config/central-identity.php';
if ($cmCentralStudentDbId > 0 && $cmCentralStudent !== '' && is_file($cmBridgeFile)) {
    require_once $cmBridgeFile;
    try { $cmParentPdo = nx_parent_pdo(); } catch (Throwable $exception) { $cmParentPdo = null; }
}

$questions = [];
$loadError = false;
$assessmentUuid = (string)($_SESSION['cm_assessment_uuid'] ?? '');
$assessmentId = 0;
$assessmentStatus = 'in_progress';
$assessmentCurrentOrder = 0;
$assessmentStudentId = '';
$persistenceError = false;
try {
    $config = __DIR__ . '/includes/config.php';
    $database = __DIR__ . '/includes/db.php';
    if (!is_file($config) || !is_file($database)) {
        throw new RuntimeException('Application dependencies are not installed.');
    }
    require_once $config;
    require_once $database;
    $db = getDB();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('Database connection unavailable.');
    }

    $questionStmt = $db->prepare(
        "SELECT id, question_key, question_text, field_type, category, display_order
         FROM citizenship_questions
         WHERE target_country = 'Multi' AND is_active = 1
         ORDER BY display_order, id"
    );
    if (!$questionStmt) {
        throw new RuntimeException('Question query unavailable.');
    }
    $questionStmt->execute();
    $questionResult = $questionStmt->get_result();
    while ($row = $questionResult->fetch_assoc()) {
        $row['options'] = [];
        $questions[] = $row;
    }
    $questionStmt->close();

    $optionStmt = $db->prepare(
        "SELECT question_key, option_value, option_label
         FROM citizenship_question_options
         WHERE question_key = ?
         ORDER BY display_order, id"
    );
    if (!$optionStmt) {
        throw new RuntimeException('Option query unavailable.');
    }
    foreach ($questions as &$question) {
        $key = (string)$question['question_key'];
        $optionStmt->bind_param('s', $key);
        $optionStmt->execute();
        $result = $optionStmt->get_result();
        while ($option = $result->fetch_assoc()) {
            $question['options'][] = $option;
        }
    }
    unset($question);
    $optionStmt->close();

    if (!preg_match('/^[a-f0-9-]{36}$/i', $assessmentUuid)) {
        $assessmentUuid = cm_make_uuid();
        $_SESSION['cm_assessment_uuid'] = $assessmentUuid;
    }
    [$assessmentId, $assessmentStatus, $assessmentCurrentOrder, $assessmentStudentId] = cm_find_or_create_assessment($db, $assessmentUuid, $cmCentralStudent);
    $savedAnswers = cm_load_saved_answers($db, $assessmentId);
    $_SESSION['multi_country_answers'] = array_replace($savedAnswers, $_SESSION['multi_country_answers']);
} catch (Throwable $exception) {
    // Do not expose SQL paths or exception details to visitors.
    $loadError = true;
}

// Keep the existing product rule: the USA-specific visa-office question is shown only for USA.
$preferredCountry = (string)($_SESSION['multi_country_answers']['preferred_country'] ?? '');
if ($preferredCountry !== 'usa') {
    $questions = array_values(array_filter(
        $questions,
        static fn(array $question): bool => (string)$question['question_key'] !== 'visa_office'
    ));
}

if (!$loadError && $assessmentId > 0) {
    try {
        cm_update_assessment($db, $assessmentId, count($questions), $assessmentCurrentOrder, $assessmentStatus);
        cm_sync_central_assessment($cmParentPdo, $cmCentralStudentDbId, $cmCentralStudent, $assessmentUuid, 'started', $assessmentStudentId);
    } catch (Throwable $exception) {
        $persistenceError = true;
    }
}

$hasRequestedIndex = array_key_exists('q', $_GET);
$index = filter_input(INPUT_GET, 'q', FILTER_VALIDATE_INT);
$index = is_int($index) && $index >= 0 ? $index : 0;
if (!$hasRequestedIndex && $assessmentStatus === 'in_progress') {
    $index = max(0, $assessmentCurrentOrder);
}
$errors = [];
$wasCompleted = $assessmentStatus === 'completed';
$completed = (isset($_GET['completed']) && $_GET['completed'] === '1') || ($wasCompleted && !$hasRequestedIndex);

if (!$loadError && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf'] ?? '');
    if (!hash_equals((string)$_SESSION['cm_csrf'], $postedToken)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    }

    $postedIndex = filter_var($_POST['q_index'] ?? null, FILTER_VALIDATE_INT);
    if (!is_int($postedIndex) || !isset($questions[$postedIndex])) {
        $errors[] = 'That question is no longer available.';
    }

    if (!$errors) {
        $question = $questions[$postedIndex];
        $key = (string)$question['question_key'];
        $fieldType = (string)$question['field_type'];
        $allowed = array_map(
            static fn(array $option): string => (string)$option['option_value'],
            $question['options']
        );
        $rawAnswer = $_POST['answer'] ?? null;

        if ($fieldType === 'multi_select') {
            $answer = is_array($rawAnswer) ? array_values(array_unique(array_map('strval', $rawAnswer))) : [];
            if (count($answer) === 0 || count($answer) > 20 || array_diff($answer, $allowed)) {
                $errors[] = 'Please choose valid options for this question.';
            } else {
                $_SESSION['multi_country_answers'][$key] = json_encode($answer, JSON_UNESCAPED_UNICODE);
            }
        } elseif (in_array($fieldType, ['text', 'textarea', 'number'], true)) {
            $answer = is_string($rawAnswer) ? trim($rawAnswer) : '';
            if ($answer === '' || mb_strlen($answer) > 500) {
                $errors[] = 'Please provide a valid answer.';
            } else {
                $_SESSION['multi_country_answers'][$key] = $answer;
            }
        } else {
            $answer = is_string($rawAnswer) ? trim($rawAnswer) : '';
            if ($answer === '' || !in_array($answer, $allowed, true)) {
                $errors[] = 'Please choose one of the available options.';
            } else {
                $_SESSION['multi_country_answers'][$key] = $answer;
            }
        }

        if (!$errors && !$persistenceError && $assessmentId > 0) {
            try {
                $answerJson = (string)($_SESSION['multi_country_answers'][$key] ?? '');
                $nextStatus = $wasCompleted ? 'completed' : 'in_progress';
                cm_save_answer($db, $assessmentId, $key, $postedIndex + 1, $answerJson);
                cm_update_assessment($db, $assessmentId, count($questions), $postedIndex + 1, $nextStatus);
                cm_sync_central_assessment($cmParentPdo, $cmCentralStudentDbId, $cmCentralStudent, $assessmentUuid, $nextStatus, $assessmentStudentId);
            } catch (Throwable $exception) {
                $persistenceError = true;
                $errors[] = 'Your answer could not be saved. Please try again.';
            }
        }

        if (!$errors) {
            $nextIndex = $postedIndex + 1;
            if ($nextIndex < count($questions)) {
                cm_redirect($nextIndex);
            }
            try {
                if (!$persistenceError && $assessmentId > 0) {
                    cm_complete_assessment($db, $assessmentId, count($questions));
                    $assessmentStatus = 'completed';
                    cm_sync_central_assessment($cmParentPdo, $cmCentralStudentDbId, $cmCentralStudent, $assessmentUuid, 'completed', $assessmentStudentId);
                }
            } catch (Throwable $exception) {
                $errors[] = 'Your assessment was saved, but completion could not be recorded yet.';
            }
            if (!$errors) {
                header('Location: multi-country-form.php?q=' . $postedIndex . '&completed=1', true, 303);
                exit;
            }
        }
        $index = $postedIndex;
    }
}

$total = count($questions);
$current = $questions[$index] ?? null;
if ($current && $index >= $total) {
    $index = max(0, $total - 1);
    $current = $questions[$index] ?? null;
}
$progress = $total > 0 && $current ? (int)round((($index + 1) / $total) * 100) : 0;
$answeredCount = count($_SESSION['multi_country_answers']);
$remainingCount = max(0, $total - $answeredCount);
$categoryLabel = trim((string)($current['category'] ?? ''));
$csrf = cm_escape($_SESSION['cm_csrf']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Country Match Assessment | Nexabroad</title>
    <style>
        :root { font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; color: #10233f; background: #f4f8fc; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: radial-gradient(circle at top right, #eaf5ff 0, #f4f8fc 42%, #f8fbfe 100%); }
        main { max-width: 860px; margin: 0 auto; padding: 24px 18px 56px; }
        .assessment-shell { display: grid; gap: 16px; }
        .topbar, .question-card { background: rgba(255,255,255,.96); border: 1px solid #dce6f2; border-radius: 22px; box-shadow: 0 18px 42px rgba(16,35,63,.08); }
        .topbar { padding: 18px 20px; position: sticky; top: 12px; z-index: 5; backdrop-filter: blur(10px); }
        .topbar-row { display: flex; justify-content: space-between; align-items: center; gap: 14px; }
        .brand { color: #1677c8; font-weight: 850; letter-spacing: .08em; text-transform: uppercase; font-size: .76rem; }
        .save-state { color: #5f748b; font-size: .84rem; white-space: nowrap; }
        .progress-track { height: 9px; background: #e5edf5; border-radius: 999px; overflow: hidden; margin-top: 15px; }
        .progress-track span { display: block; height: 100%; width: <?= cm_escape($progress) ?>%; background: linear-gradient(90deg, #1677c8, #35a7e6); border-radius: inherit; transition: width .25s ease; }
        .progress-meta { display: flex; justify-content: space-between; gap: 12px; margin-top: 9px; color: #60728a; font-size: .84rem; }
        .question-card { padding: clamp(22px, 5vw, 42px); }
        .eyebrow { color: #1677c8; font-size: .78rem; font-weight: 850; letter-spacing: .1em; text-transform: uppercase; }
        h1 { margin: 8px 0 0; font-size: clamp(1.65rem, 4vw, 2.45rem); line-height: 1.15; }
        .question-context { display: flex; flex-wrap: wrap; gap: 8px; margin: 12px 0 26px; color: #60728a; font-size: .9rem; }
        .context-pill { border-radius: 999px; background: #eef7ff; color: #176da9; padding: 6px 10px; font-weight: 700; }
        .question-help { color: #60728a; line-height: 1.55; margin: 0 0 22px; }
        .option-list { display: grid; gap: 11px; }
        label.option { display: flex; align-items: flex-start; gap: 13px; min-height: 54px; padding: 15px 16px; border: 1px solid #d7e3ef; border-radius: 15px; background: #fff; cursor: pointer; transition: border-color .15s ease, background .15s ease, box-shadow .15s ease, transform .15s ease; }
        label.option:hover { border-color: #1677c8; background: #f6fbff; transform: translateY(-1px); }
        label.option:has(input:checked), label.option.selected { border-color: #1677c8; background: #edf7ff; box-shadow: 0 0 0 3px rgba(22,119,200,.12); }
        label.option input { width: 20px; height: 20px; margin: 1px 0 0; accent-color: #1677c8; flex: 0 0 auto; }
        .option-copy { line-height: 1.45; font-weight: 650; }
        .field-label { display: block; color: #60728a; font-size: .86rem; margin: -10px 0 10px; }
        textarea, input[type="text"], input[type="number"] { width: 100%; padding: 15px 16px; border: 1px solid #c9d6e5; border-radius: 14px; font: inherit; font-size: 1rem; background: #fff; transition: border-color .15s ease, box-shadow .15s ease; }
        textarea { min-height: 132px; resize: vertical; }
        textarea:focus, input:focus { outline: none; border-color: #1677c8; box-shadow: 0 0 0 4px rgba(22,119,200,.12); }
        .error { margin: 14px 0; padding: 13px 15px; border-radius: 12px; background: #fff1f1; color: #9d2020; border: 1px solid #f0caca; }
        .notice { padding: 18px; background: #fff7e6; color: #7a4b00; border: 1px solid #f0d59b; border-radius: 12px; }
        .form-actions { display: flex; justify-content: space-between; align-items: center; gap: 14px; margin-top: 28px; }
        .back-link { color: #55708c; font-weight: 750; text-decoration: none; padding: 12px 4px; }
        .back-link:hover { color: #1677c8; }
        button { border: 0; border-radius: 13px; padding: 14px 22px; background: #1677c8; color: #fff; font: inherit; font-weight: 800; cursor: pointer; box-shadow: 0 8px 18px rgba(22,119,200,.2); }
        button:hover { background: #0f67b0; }
        .completion { text-align: center; padding: 24px 0 8px; }
        .completion p { color: #60728a; line-height: 1.65; }
        .completion a { color: #1677c8; font-weight: 800; }
        @media (max-width: 620px) {
            main { padding: 12px 12px 38px; }
            .topbar { top: 6px; padding: 15px; border-radius: 17px; }
            .question-card { padding: 24px 18px; border-radius: 17px; }
            .topbar-row { align-items: flex-start; flex-direction: column; gap: 5px; }
            .save-state { white-space: normal; }
            .form-actions { align-items: stretch; flex-direction: column-reverse; }
            button, .back-link { width: 100%; text-align: center; }
        }
    </style>
<link rel="stylesheet" href="https://nexabroad.com/widget.css" />
</head>
<body>
<main>
    <div class="assessment-shell">
        <?php if ($loadError): ?>
            <section class="question-card"><div class="brand">Nexabroad</div><div class="notice">The assessment database is being connected securely. The questionnaire is not available yet.</div></section>
        <?php elseif ($completed): ?>
            <section class="question-card completion">
                <div class="brand">Nexabroad</div>
                <div class="eyebrow">Assessment complete</div>
                <h1>Your Country Match is ready</h1>
                <p>Your answers have been saved securely. Review the destinations matched to your profile in your report.</p>
                <p><a href="report.php?assessment=<?= cm_escape($assessmentUuid) ?>">View your Country Match report</a></p>
            </section>
        <?php elseif (!$current): ?>
            <section class="question-card"><div class="brand">Nexabroad</div><div class="notice">The assessment questions are not available for this session yet.</div></section>
        <?php else: ?>
            <section class="topbar" aria-label="Assessment progress">
                <div class="topbar-row">
                    <div class="brand">Nexabroad · Country Match</div>
                    <div class="save-state" aria-live="polite">✓ Your progress saves automatically</div>
                </div>
                <div class="progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= cm_escape($progress) ?>" aria-label="Assessment progress"><span></span></div>
                <div class="progress-meta"><span>Question <?= cm_escape($index + 1) ?> of <?= cm_escape($total) ?></span><span><?= cm_escape($answeredCount) ?> answered · <?= cm_escape($remainingCount) ?> remaining</span></div>
            </section>

            <section class="question-card">
                <?php foreach ($errors as $error): ?><div class="error" role="alert"><?= cm_escape($error) ?></div><?php endforeach; ?>
                <?php $type = (string)$current['field_type']; $key = (string)$current['question_key']; $saved = $_SESSION['multi_country_answers'][$key] ?? ''; $savedValues = $type === 'multi_select' ? (json_decode((string)$saved, true) ?: []) : [(string)$saved]; ?>
                <div class="eyebrow">Your profile</div>
                <h1><?= cm_escape($current['question_text']) ?></h1>
                <div class="question-context">
                    <?php if ($categoryLabel !== ''): ?><span class="context-pill"><?= cm_escape(ucwords(str_replace('_', ' ', $categoryLabel))) ?></span><?php endif; ?>
                    <?php if ($type === 'multi_select'): ?><span>Select all that apply</span><?php else: ?><span>Choose one answer</span><?php endif; ?>
                </div>
                <p class="question-help">Take your time. You can go back and change an earlier answer.</p>
                <form method="post" action="multi-country-form.php?q=<?= cm_escape($index) ?>" novalidate>
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="q_index" value="<?= cm_escape($index) ?>">
                    <?php if (in_array($type, ['text', 'textarea', 'number'], true)): ?>
                        <label class="field-label" for="answer-field">Your answer</label>
                        <?php if ($type === 'textarea'): ?>
                            <textarea id="answer-field" name="answer" rows="5" maxlength="500" required><?= cm_escape($saved) ?></textarea>
                        <?php else: ?>
                            <input id="answer-field" type="<?= $type === 'number' ? 'number' : 'text' ?>" name="answer" value="<?= cm_escape($saved) ?>" maxlength="500" required>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="option-list" role="group" aria-label="Answer options">
                            <?php foreach ($current['options'] as $option): $value = (string)$option['option_value']; $checked = in_array($value, $savedValues, true); ?>
                                <label class="option<?= $checked ? ' selected' : '' ?>">
                                    <input type="<?= $type === 'multi_select' ? 'checkbox' : 'radio' ?>" name="<?= $type === 'multi_select' ? 'answer[]' : 'answer' ?>" value="<?= cm_escape($value) ?>" <?= $checked ? 'checked' : '' ?> <?= $type === 'multi_select' ? '' : 'required' ?> aria-label="<?= cm_escape($option['option_label']) ?>">
                                    <span class="option-copy"><?= cm_escape($option['option_label']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div class="form-actions">
                        <div>
                            <?php if ($index > 0): ?><a class="back-link" href="multi-country-form.php?q=<?= cm_escape($index - 1) ?>">← Back</a><?php endif; ?>
                            <?php if ($wasCompleted): ?><a class="back-link" style="margin-left: 14px;" href="report.php?assessment=<?= cm_escape($assessmentUuid) ?>">Return to Report</a><?php endif; ?>
                        </div>
                        <button type="submit"><?= $index + 1 < $total ? 'Save and continue' : 'Finish assessment' ?></button>
                    </div>
                </form>
            </section>
        <?php endif; ?>
    </div>
</main>
<script>
(() => {
    document.querySelectorAll('label.option input').forEach((input) => {
        const sync = () => {
            if (input.type === 'radio') {
                document.querySelectorAll('label.option input[name="' + CSS.escape(input.name) + '"]').forEach((other) => {
                    other.closest('label.option')?.classList.toggle('selected', other.checked);
                });
            } else {
                input.closest('label.option')?.classList.toggle('selected', input.checked);
            }
        };
        input.addEventListener('change', sync);
        if (input.type === 'radio') {
            input.addEventListener('change', () => {
                const form = input.form;
                if (!form || form.dataset.autoAdvancing === '1') return;
                form.dataset.autoAdvancing = '1';
                const button = form.querySelector('button[type="submit"]');
                if (button) {
                    button.disabled = true;
                    button.textContent = 'Saving…';
                }
                window.setTimeout(() => {
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.submit();
                    }
                }, 220);
            });
        }
        sync();
    });
})();
</script>
<script src="https://nexabroad.com/widget.js" defer></script>
</body>
</html>