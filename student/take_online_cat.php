```php
<?php
date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/auth.php';

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function isAjaxSaveRequest()
{
    return $_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_POST['action'] ?? '') === 'save_answer';
}

function jsonResponse($success, $message = '', $extra = [])
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code(200);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    echo json_encode(
        array_merge(
            [
                'success' => (bool)$success,
                'message' => (string)$message
            ],
            $extra
        ),
        JSON_UNESCAPED_UNICODE
    );

    exit;
}

function showError($message)
{
    http_response_code(400);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Online CAT | XPONENT TECHNICAL TRAINING COLLEGE</title>

        <style>
            * {
                box-sizing: border-box;
            }

            body {
                margin: 0;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
                font-family: Arial, sans-serif;
                background: #f3f5f8;
                color: #263445;
            }

            .message-card {
                width: 100%;
                max-width: 520px;
                padding: 35px;
                background: #fff;
                border-radius: 14px;
                box-shadow: 0 8px 30px rgba(16,36,58,.10);
                text-align: center;
            }

            h2 {
                color: #10243a;
            }

            p {
                line-height: 1.7;
                color: #586575;
            }

            a {
                display: inline-block;
                margin-top: 20px;
                padding: 13px 22px;
                background: #10243a;
                color: #fff;
                text-decoration: none;
                border-radius: 7px;
                font-weight: bold;
            }
        </style>
    </head>

    <body>
        <div class="message-card">
            <h2>Online CAT</h2>
            <p><?= e($message) ?></p>
            <a href="online_cats.php">Back to Online CATs</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

/* =====================================================
   STUDENT SESSION
===================================================== */

$studentUserId = (int)($_SESSION['student_user_id'] ?? 0);

if ($studentUserId < 1) {
    if (isAjaxSaveRequest()) {
        jsonResponse(false, 'Your student session has expired. Please log in again.');
    }

    showError('Your student session has expired. Please log in again.');
}

$csrfToken = $_SESSION['online_cat_csrf_token'] ?? '';

if (!$csrfToken) {
    if (isAjaxSaveRequest()) {
        jsonResponse(false, 'Your security session has expired. Return to the CAT list and try again.');
    }

    showError('Your session verification is unavailable. Please return to the CAT list and try again.');
}

/* =====================================================
   GET ATTEMPT ID
===================================================== */

$attemptId = filter_var(
    $_POST['attempt_id'] ?? $_GET['attempt_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$attemptId || $attemptId < 1) {
    if (isAjaxSaveRequest()) {
        jsonResponse(false, 'The examination attempt could not be identified.');
    }

    showError('The examination attempt could not be identified.');
}

/* =====================================================
   LOAD AND VERIFY EXAMINATION ATTEMPT
===================================================== */

try {

    $attemptStmt = $pdo->prepare("
        SELECT
            a.id AS attempt_id,
            a.online_cat_id,
            a.enrolment_id,
            a.attempt_number,
            a.started_at,
            a.attempt_status,

            oc.title,
            oc.instructions,
            oc.total_marks,
            oc.duration_minutes,
            oc.available_until,
            oc.cat_status,

            cu.unit_code,
            cu.unit_name,

            c.course_name,

            en.academic_year,
            en.semester,
            en.intake_month

        FROM online_cat_attempts a

        INNER JOIN online_cats oc
            ON oc.id = a.online_cat_id

        INNER JOIN course_units cu
            ON cu.id = oc.unit_id

        INNER JOIN courses c
            ON c.id = cu.course_id

        INNER JOIN enrolments en
            ON en.id = a.enrolment_id

        INNER JOIN student_profiles sp
            ON sp.id = en.student_id

        WHERE a.id = ?
          AND sp.user_id = ?
          AND en.enrolment_status = 'active'

        LIMIT 1
    ");

    $attemptStmt->execute([
        (int)$attemptId,
        $studentUserId
    ]);

    $attempt = $attemptStmt->fetch(PDO::FETCH_ASSOC);

    if (!$attempt) {
        if (isAjaxSaveRequest()) {
            jsonResponse(false, 'This CAT attempt could not be verified for your account.');
        }

        showError('This examination attempt does not belong to your account or your enrolment is no longer active.');
    }

    if ($attempt['attempt_status'] !== 'in_progress') {
        if (isAjaxSaveRequest()) {
            jsonResponse(false, 'This CAT attempt is no longer active.');
        }

        showError('This CAT attempt has already been submitted or completed.');
    }

    if (empty($attempt['started_at'])) {
        if (isAjaxSaveRequest()) {
            jsonResponse(false, 'The examination start time could not be verified.');
        }

        showError('The examination start time could not be verified. Please contact your lecturer.');
    }

    /* =================================================
       CALCULATE EXAMINATION END TIME
    ================================================= */

    $timezone = new DateTimeZone('Africa/Nairobi');

    $startedDate = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $attempt['started_at'],
        $timezone
    );

    if (!$startedDate) {
        $startedDate = new DateTimeImmutable(
            $attempt['started_at'],
            $timezone
        );
    }

    $durationMinutes = (int)($attempt['duration_minutes'] ?? 0);

    $endTimestamp = null;

    if ($durationMinutes > 0) {
        $endTimestamp = $startedDate
            ->modify('+' . $durationMinutes . ' minutes')
            ->getTimestamp();
    }

    /* =================================================
       AJAX: SAVE STUDENT ANSWER
    ================================================= */

    if (isAjaxSaveRequest()) {

        $submittedToken = $_POST['csrf_token'] ?? '';

        if (
            !is_string($submittedToken) ||
            !hash_equals($csrfToken, $submittedToken)
        ) {
            jsonResponse(false, 'Session verification failed. Refresh the CAT page and try again.');
        }

        if ($endTimestamp !== null && time() >= $endTimestamp) {
            jsonResponse(false, 'The examination time has expired. Your CAT must now be submitted.');
        }

        $questionId = filter_var(
            $_POST['question_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $optionId = filter_var(
            $_POST['option_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$questionId || $questionId < 1) {
            jsonResponse(false, 'Invalid question.');
        }

        if (!$optionId || $optionId < 1) {
            jsonResponse(false, 'Please select a valid answer.');
        }

        /* Verify question belongs to this CAT. */

        $validQuestionStmt = $pdo->prepare("
            SELECT id
            FROM online_cat_questions
            WHERE id = ?
              AND online_cat_id = ?
            LIMIT 1
        ");

        $validQuestionStmt->execute([
            (int)$questionId,
            (int)$attempt['online_cat_id']
        ]);

        if (!$validQuestionStmt->fetchColumn()) {
            jsonResponse(false, 'The selected question does not belong to this CAT.');
        }

        /* Verify option belongs to selected question. */

        $validOptionStmt = $pdo->prepare("
            SELECT id
            FROM online_cat_question_options
            WHERE id = ?
              AND question_id = ?
            LIMIT 1
        ");

        $validOptionStmt->execute([
            (int)$optionId,
            (int)$questionId
        ]);

        if (!$validOptionStmt->fetchColumn()) {
            jsonResponse(false, 'The selected answer option is invalid.');
        }

        /* Save or update answer. */

        $pdo->beginTransaction();

        try {

            $existingAnswerStmt = $pdo->prepare("
                SELECT id
                FROM online_cat_answers
                WHERE attempt_id = ?
                  AND question_id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $existingAnswerStmt->execute([
                (int)$attemptId,
                (int)$questionId
            ]);

            $existingAnswerId = $existingAnswerStmt->fetchColumn();

            if ($existingAnswerId) {

                $updateAnswerStmt = $pdo->prepare("
                    UPDATE online_cat_answers
                    SET
                        selected_option_id = ?,
                        answer_text = NULL,
                        marks_awarded = NULL,
                        is_correct = NULL,
                        updated_at = NOW()
                    WHERE id = ?
                      AND attempt_id = ?
                ");

                $updateAnswerStmt->execute([
                    (int)$optionId,
                    (int)$existingAnswerId,
                    (int)$attemptId
                ]);

            } else {

                $insertAnswerStmt = $pdo->prepare("
                    INSERT INTO online_cat_answers (
                        attempt_id,
                        question_id,
                        selected_option_id,
                        answer_text,
                        created_at,
                        updated_at
                    )
                    VALUES (?, ?, ?, NULL, NOW(), NOW())
                ");

                $insertAnswerStmt->execute([
                    (int)$attemptId,
                    (int)$questionId,
                    (int)$optionId
                ]);
            }

            $pdo->commit();

        } catch (Throwable $saveError) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $saveError;
        }

        jsonResponse(true, 'Answer saved successfully.');
    }

    /* =================================================
       ALLOW ONLY NORMAL GET REQUESTS AFTER AJAX
    ================================================= */

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        showError('Invalid examination request.');
    }

    /* =================================================
       CHECK EXAMINATION TIME
    ================================================= */

    if ($endTimestamp !== null && time() >= $endTimestamp) {
        header('Location: submit_online_cat.php?attempt_id=' . (int)$attemptId);
        exit;
    }

    /* =================================================
       LOAD QUESTIONS
    ================================================= */

    $questionsStmt = $pdo->prepare("
        SELECT
            id,
            question_text,
            question_type,
            marks,
            question_order
        FROM online_cat_questions
        WHERE online_cat_id = ?
        ORDER BY question_order ASC, id ASC
    ");

    $questionsStmt->execute([
        (int)$attempt['online_cat_id']
    ]);

    $questions = $questionsStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$questions) {
        showError('There are no questions available in this CAT. Please contact your lecturer.');
    }

    /* =================================================
       LOAD QUESTION OPTIONS
    ================================================= */

    $optionsStmt = $pdo->prepare("
        SELECT
            id,
            question_id,
            option_text,
            option_order
        FROM online_cat_question_options
        WHERE question_id = ?
        ORDER BY option_order ASC, id ASC
    ");

    $optionsByQuestion = [];

    foreach ($questions as $question) {

        $optionsStmt->execute([
            (int)$question['id']
        ]);

        $optionsByQuestion[(int)$question['id']] =
            $optionsStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /* =================================================
       LOAD PREVIOUSLY SAVED ANSWERS
    ================================================= */

    $savedStmt = $pdo->prepare("
        SELECT
            question_id,
            selected_option_id
        FROM online_cat_answers
        WHERE attempt_id = ?
    ");

    $savedStmt->execute([
        (int)$attemptId
    ]);

    $savedAnswers = [];

    foreach ($savedStmt->fetchAll(PDO::FETCH_ASSOC) as $answer) {

        if ($answer['selected_option_id'] !== null) {
            $savedAnswers[(int)$answer['question_id']] =
                (int)$answer['selected_option_id'];
        }
    }

    $totalQuestions = count($questions);

    $totalQuestionMarks = 0;

    foreach ($questions as $question) {
        $totalQuestionMarks += (float)$question['marks'];
    }

    $savedCount = count($savedAnswers);

} catch (Throwable $e) {

    error_log(
        'Online CAT take page error: ' . $e->getMessage()
    );

    if (isAjaxSaveRequest()) {
        jsonResponse(
            false,
            'Answer could not be saved. Server error: ' . $e->getMessage()
        );
    }

    showError(
        'The examination could not be loaded. Please try again or contact your lecturer.'
    );
}

/* =====================================================
   TIMER CONFIGURATION
===================================================== */

$remainingSeconds = null;

if ($endTimestamp !== null) {
    $remainingSeconds = max(0, $endTimestamp - time());
}

$questionsJson = json_encode(
    array_map(
        function ($question) {
            return (int)$question['id'];
        },
        $questions
    ),
    JSON_UNESCAPED_UNICODE
);

if ($questionsJson === false) {
    $questionsJson = '[]';
}

?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title><?= e($attempt['title']) ?> | Online CAT</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f3f5f8;
    color: #263445;
}

.topbar {
    background: #10243a;
    color: #fff;
    padding: 18px 25px;
}

.topbar-inner {
    max-width: 1100px;
    margin: auto;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
}

.college-name {
    font-size: 17px;
    font-weight: bold;
    letter-spacing: .4px;
}

.exam-label {
    color: #e1b94f;
    font-size: 12px;
    margin-top: 5px;
}

.timer-box {
    background: #1b3b5c;
    border: 1px solid #c99a24;
    padding: 12px 18px;
    border-radius: 9px;
    text-align: center;
    min-width: 130px;
}

.timer-label {
    display: block;
    font-size: 11px;
    color: #e1b94f;
    margin-bottom: 5px;
}

#timer {
    font-size: 23px;
    font-weight: bold;
    letter-spacing: 1px;
}

#timer.warning {
    color: #ffb5a9;
}

.container {
    max-width: 1100px;
    margin: 25px auto;
    padding: 0 18px 40px;
}

.exam-header {
    background: #fff;
    padding: 25px;
    border-radius: 12px;
    box-shadow: 0 4px 18px rgba(16,36,58,.06);
    margin-bottom: 22px;
}

.exam-header h1 {
    margin: 0 0 12px;
    color: #10243a;
    font-size: 25px;
}

.exam-details {
    display: flex;
    flex-wrap: wrap;
    gap: 12px 25px;
    color: #637083;
    font-size: 13px;
    margin-top: 15px;
}

.exam-details strong {
    color: #10243a;
}

.instructions {
    margin-top: 18px;
    padding: 15px;
    background: #fff8e8;
    border-left: 4px solid #c99a24;
    border-radius: 5px;
    line-height: 1.7;
    color: #5e4a20;
    font-size: 14px;
}

.progress-card {
    background: #fff;
    padding: 18px 22px;
    border-radius: 10px;
    margin-bottom: 20px;
}

.progress-heading {
    display: flex;
    justify-content: space-between;
    gap: 15px;
    font-size: 13px;
    margin-bottom: 10px;
    color: #536174;
}

.progress-track {
    height: 9px;
    background: #e9edf2;
    border-radius: 20px;
    overflow: hidden;
}

.progress-fill {
    height: 100%;
    width: 0;
    background: #c99a24;
    transition: width .2s ease;
}

.question-card {
    display: none;
    background: #fff;
    border-radius: 12px;
    padding: 25px;
    margin-bottom: 18px;
    box-shadow: 0 4px 18px rgba(16,36,58,.05);
}

.question-card.active {
    display: block;
}

.question-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 17px;
}

.question-number {
    font-weight: bold;
    color: #10243a;
    font-size: 15px;
}

.question-marks {
    background: #fff4d9;
    color: #8a650d;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.question-text {
    font-size: 16px;
    line-height: 1.7;
    font-weight: 600;
    color: #263445;
    margin-bottom: 20px;
    white-space: pre-wrap;
}

.option {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 13px 15px;
    border: 1px solid #e2e7ed;
    border-radius: 8px;
    margin-bottom: 10px;
    cursor: pointer;
    transition: .2s;
    line-height: 1.6;
}

.option:hover {
    border-color: #c99a24;
    background: #fffaf0;
}

.option.selected {
    border-color: #c99a24;
    background: #fff8e8;
}

.option input {
    margin-top: 4px;
    accent-color: #10243a;
    flex-shrink: 0;
}

.option-text {
    font-size: 14px;
}

.save-status {
    font-size: 12px;
    margin-top: 12px;
    color: #687789;
    min-height: 17px;
    overflow-wrap: anywhere;
}

.save-status.saved {
    color: #16804a;
}

.save-status.error {
    color: #c0392b;
}

.navigation-panel {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-top: 25px;
}

.nav-button {
    border: 0;
    padding: 13px 23px;
    border-radius: 7px;
    background: #10243a;
    color: #fff;
    font-weight: bold;
    cursor: pointer;
    min-width: 120px;
}

.nav-button:hover {
    background: #1b3b5c;
}

.nav-button:disabled {
    opacity: .4;
    cursor: not-allowed;
}

.question-position {
    font-size: 13px;
    color: #647184;
    font-weight: bold;
}

.question-navigation {
    background: #fff;
    padding: 18px;
    border-radius: 10px;
    margin-bottom: 20px;
}

.question-navigation h3 {
    margin: 0 0 12px;
    font-size: 14px;
    color: #10243a;
}

.question-dots {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.question-dot {
    width: 37px;
    height: 37px;
    border: 1px solid #dce2e9;
    border-radius: 7px;
    background: #fff;
    color: #536174;
    font-weight: bold;
    cursor: pointer;
}

.question-dot.current {
    background: #10243a;
    color: #fff;
    border-color: #10243a;
}

.question-dot.answered {
    border-color: #c99a24;
    background: #fff4d9;
    color: #805d0d;
}

.question-dot.current.answered {
    background: #10243a;
    color: #fff;
}

.bottom-panel {
    background: #fff;
    padding: 22px;
    border-radius: 12px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    flex-wrap: wrap;
    box-shadow: 0 4px 18px rgba(16,36,58,.05);
}

.answer-summary {
    font-size: 13px;
    color: #647184;
    line-height: 1.6;
}

.submit-button {
    border: 0;
    padding: 14px 25px;
    border-radius: 7px;
    background: #c99a24;
    color: #10243a;
    font-weight: bold;
    font-size: 14px;
    cursor: pointer;
}

.submit-button:hover {
    background: #e1b94f;
}

.submit-button:disabled {
    opacity: .6;
    cursor: not-allowed;
}

.warning {
    color: #c0392b !important;
}

@media (max-width: 650px) {

    .topbar-inner {
        align-items: flex-start;
        flex-direction: column;
    }

    .timer-box {
        width: 100%;
    }

    .exam-header,
    .question-card {
        padding: 19px;
    }

    .exam-header h1 {
        font-size: 21px;
    }

    .bottom-panel {
        align-items: stretch;
        flex-direction: column;
    }

    .submit-button {
        width: 100%;
    }

    .navigation-panel {
        flex-wrap: wrap;
    }

    .nav-button {
        flex: 1;
    }

}

</style>

</head>

<body>

<header class="topbar">

    <div class="topbar-inner">

        <div>
            <div class="college-name">
                XPONENT TECHNICAL TRAINING COLLEGE
            </div>

            <div class="exam-label">
                STUDENT ONLINE ASSESSMENT
            </div>
        </div>

        <div class="timer-box">
            <span class="timer-label">TIME REMAINING</span>

            <span id="timer">
                <?= $remainingSeconds !== null
                    ? gmdate('H:i:s', $remainingSeconds)
                    : 'NO LIMIT' ?>
            </span>
        </div>

    </div>

</header>

<main class="container">

    <section class="exam-header">

        <h1><?= e($attempt['title']) ?></h1>

        <div class="exam-details">

            <span>
                <strong>Course:</strong>
                <?= e($attempt['course_name']) ?>
            </span>

            <span>
                <strong>Unit:</strong>
                <?= e($attempt['unit_code']) ?> -
                <?= e($attempt['unit_name']) ?>
            </span>

            <span>
                <strong>Academic Year:</strong>
                <?= e($attempt['academic_year']) ?>
            </span>

            <span>
                <strong>Semester:</strong>
                <?= e($attempt['semester']) ?>
            </span>

            <span>
                <strong>Attempt:</strong>
                <?= (int)$attempt['attempt_number'] ?>
            </span>

            <span>
                <strong>Questions:</strong>
                <?= (int)$totalQuestions ?>
            </span>

            <span>
                <strong>Total Marks:</strong>
                <?= e($attempt['total_marks']) ?>
            </span>

        </div>

        <?php if (!empty($attempt['instructions'])): ?>

            <div class="instructions">
                <strong>Instructions:</strong><br>
                <?= nl2br(e($attempt['instructions'])) ?>
            </div>

        <?php endif; ?>

        <div class="instructions">
            Your answers are saved automatically when you select them.
            Wait for the saved confirmation before leaving the examination.
            Your question and scroll position are also remembered in this browser tab.
        </div>

    </section>

    <section class="progress-card">

        <div class="progress-heading">

            <strong>Examination Progress</strong>

            <span id="progressText">
                <?= (int)$savedCount ?> of <?= (int)$totalQuestions ?> answered
            </span>

        </div>

        <div class="progress-track">
            <div class="progress-fill" id="progressFill"></div>
        </div>

    </section>

    <section class="question-navigation">

        <h3>Question Navigation</h3>

        <div class="question-dots" id="questionDots">

            <?php foreach ($questions as $index => $question): ?>

                <?php
                $dotQuestionId = (int)$question['id'];
                $dotAnswered = isset($savedAnswers[$dotQuestionId]);
                ?>

                <button
                    type="button"
                    class="question-dot"
                    data-go-to="<?= (int)$index ?>"
                    title="Question <?= (int)($index + 1) ?>"
                >
                    <?= (int)($index + 1) ?>
                </button>

            <?php endforeach; ?>

        </div>

    </section>

    <form
        id="submitForm"
        method="POST"
        action="submit_online_cat.php"
    >

        <input
            type="hidden"
            name="attempt_id"
            value="<?= (int)$attemptId ?>"
        >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($csrfToken) ?>"
        >

        <?php foreach ($questions as $index => $question): ?>

            <?php
            $questionId = (int)$question['id'];
            $questionOptions = $optionsByQuestion[$questionId] ?? [];
            $selectedOption = $savedAnswers[$questionId] ?? 0;
            ?>

            <section
                class="question-card"
                id="question-<?= $questionId ?>"
                data-question-id="<?= $questionId ?>"
                data-index="<?= (int)$index ?>"
            >

                <div class="question-top">

                    <span class="question-number">
                        Question <?= (int)($index + 1) ?> of <?= (int)$totalQuestions ?>
                    </span>

                    <span class="question-marks">
                        <?= e($question['marks']) ?> Marks
                    </span>

                </div>

                <div class="question-text">
                    <?= e($question['question_text']) ?>
                </div>

                <?php if (!$questionOptions): ?>

                    <p class="warning">
                        No answer options have been added to this question.
                        Please contact your lecturer.
                    </p>

                <?php else: ?>

                    <?php foreach ($questionOptions as $option): ?>

                        <?php
                        $optionId = (int)$option['id'];
                        $isSelected = ((int)$selectedOption === $optionId);
                        ?>

                        <label class="option <?= $isSelected ? 'selected' : '' ?>">

                            <input
                                type="radio"
                                name="question_<?= $questionId ?>"
                                value="<?= $optionId ?>"
                                data-question-id="<?= $questionId ?>"
                                <?= $isSelected ? 'checked' : '' ?>
                            >

                            <span class="option-text">
                                <?= e($option['option_text']) ?>
                            </span>

                        </label>

                    <?php endforeach; ?>

                <?php endif; ?>

                <div
                    class="save-status <?= $selectedOption ? 'saved' : '' ?>"
                    id="status-<?= $questionId ?>"
                >
                    <?= $selectedOption
                        ? 'Previously saved answer'
                        : 'Not answered yet' ?>
                </div>

                <div class="navigation-panel">

                    <button
                        type="button"
                        class="nav-button previous-button"
                    >
                        Previous
                    </button>

                    <span class="question-position">
                        <?= (int)($index + 1) ?> / <?= (int)$totalQuestions ?>
                    </span>

                    <button
                        type="button"
                        class="nav-button next-button"
                    >
                        Next
                    </button>

                </div>

            </section>

        <?php endforeach; ?>

        <section class="bottom-panel">

            <div class="answer-summary">

                <strong id="answeredSummary">
                    <?= (int)$savedCount ?> of <?= (int)$totalQuestions ?>
                    questions answered
                </strong>

                <br>

                Review your answers before submitting.

            </div>

            <button
                type="submit"
                class="submit-button"
                id="submitButton"
            >
                Submit CAT
            </button>

        </section>

    </form>

</main>

<script>

/* =====================================================
   JAVASCRIPT CONFIGURATION
===================================================== */

const csrfToken = <?= json_encode($csrfToken) ?>;
const attemptId = <?= (int)$attemptId ?>;
const totalQuestions = <?= (int)$totalQuestions ?>;
const questionIds = <?= $questionsJson ?>;

let remainingSeconds = <?= $remainingSeconds === null
    ? 'null'
    : (int)$remainingSeconds ?>;

let submissionStarted = false;
let pendingSaves = 0;
let currentQuestionIndex = 0;

const answeredQuestions = new Set(
    <?= json_encode(array_map('intval', array_keys($savedAnswers))) ?>
);

const saveQueues = {};
const saveFailures = new Set();

/* =====================================================
   SCROLL POSITION STORAGE
===================================================== */

const storagePrefix = 'xponent_cat_' + attemptId + '_';

const activeQuestionKey = storagePrefix + 'active_question';
const pageScrollKey = storagePrefix + 'page_scroll';

let scrollSaveTimer = null;

function storageGet(key) {

    try {
        return sessionStorage.getItem(key);
    } catch (error) {
        return null;
    }

}

function storageSet(key, value) {

    try {
        sessionStorage.setItem(key, String(value));
    } catch (error) {
        console.warn('Could not save CAT position:', error);
    }

}

function questionScrollKey(questionId) {

    return storagePrefix + 'scroll_question_' + questionId;

}

function readScrollPosition(key) {

    const value = storageGet(key);

    if (value === null) {
        return null;
    }

    const number = Number(value);

    if (!Number.isFinite(number) || number < 0) {
        return null;
    }

    return number;

}

function saveCurrentPosition() {

    if (!questionIds.length) {
        return;
    }

    const questionId = Number(
        questionIds[currentQuestionIndex]
    );

    if (!questionId) {
        return;
    }

    const position = Math.max(
        0,
        window.scrollY || window.pageYOffset || 0
    );

    storageSet(activeQuestionKey, currentQuestionIndex);
    storageSet(pageScrollKey, position);
    storageSet(questionScrollKey(questionId), position);

}

window.addEventListener('scroll', function() {

    if (scrollSaveTimer !== null) {
        clearTimeout(scrollSaveTimer);
    }

    scrollSaveTimer = setTimeout(function() {

        scrollSaveTimer = null;
        saveCurrentPosition();

    }, 120);

}, {
    passive: true
});

if ('scrollRestoration' in history) {

    try {
        history.scrollRestoration = 'manual';
    } catch (error) {
        console.warn('Browser scroll restoration setting unavailable.');
    }

}

/* =====================================================
   QUESTION ELEMENTS
===================================================== */

const questionCards = Array.from(
    document.querySelectorAll('.question-card')
);

const questionDots = Array.from(
    document.querySelectorAll('.question-dot')
);

/* =====================================================
   UPDATE PROGRESS
===================================================== */

function updateProgress() {

    const answered = answeredQuestions.size;

    const percentage = totalQuestions > 0
        ? (answered / totalQuestions) * 100
        : 0;

    document.getElementById('progressFill').style.width =
        percentage + '%';

    document.getElementById('progressText').textContent =
        answered + ' of ' + totalQuestions + ' answered';

    document.getElementById('answeredSummary').textContent =
        answered + ' of ' + totalQuestions + ' questions answered';

    questionDots.forEach(function(dot, index) {

        const questionId = Number(questionIds[index]);

        dot.classList.toggle(
            'answered',
            answeredQuestions.has(questionId)
        );

    });

}

/* =====================================================
   SHOW QUESTION AND RESTORE ITS SCROLL POSITION
===================================================== */

function showQuestion(index, restorePosition = false) {

    if (index < 0 || index >= questionCards.length) {
        return;
    }

    if (scrollSaveTimer !== null) {

        clearTimeout(scrollSaveTimer);
        scrollSaveTimer = null;

    }

    if (questionCards.length > 0) {
        saveCurrentPosition();
    }

    currentQuestionIndex = index;

    questionCards.forEach(function(card, cardIndex) {

        card.classList.toggle(
            'active',
            cardIndex === index
        );

    });

    questionDots.forEach(function(dot, dotIndex) {

        dot.classList.toggle(
            'current',
            dotIndex === index
        );

    });

    const currentCard = questionCards[index];

    const previousButton =
        currentCard.querySelector('.previous-button');

    const nextButton =
        currentCard.querySelector('.next-button');

    previousButton.disabled = index === 0;

    nextButton.disabled =
        index === questionCards.length - 1;

    const questionId = Number(questionIds[index]);

    const savedPosition = readScrollPosition(
        questionScrollKey(questionId)
    );

    let targetPosition = 0;

    if (savedPosition !== null) {

        targetPosition = savedPosition;

    } else if (restorePosition) {

        const lastPagePosition = readScrollPosition(pageScrollKey);

        if (lastPagePosition !== null) {
            targetPosition = lastPagePosition;
        }

    }

    requestAnimationFrame(function() {

        window.scrollTo({
            top: targetPosition,
            left: 0,
            behavior: 'instant'
        });

        saveCurrentPosition();

    });

}

/* =====================================================
   RESTORE LAST QUESTION AFTER REFRESH
===================================================== */

function getRememberedQuestionIndex() {

    const savedIndex = storageGet(activeQuestionKey);

    if (savedIndex === null) {
        return 0;
    }

    const index = Number(savedIndex);

    if (
        !Number.isInteger(index) ||
        index < 0 ||
        index >= questionCards.length
    ) {
        return 0;
    }

    return index;

}

/* =====================================================
   ANSWER SAVING
===================================================== */

function saveAnswer(questionId, optionId) {

    if (submissionStarted) {
        return Promise.resolve(false);
    }

    const statusElement = document.getElementById(
        'status-' + questionId
    );

    statusElement.textContent = 'Saving answer...';
    statusElement.className = 'save-status';

    saveFailures.delete(Number(questionId));

    pendingSaves++;

    const previousRequest =
        saveQueues[questionId] || Promise.resolve();

    const currentRequest = previousRequest
        .catch(function() {})
        .then(async function() {

            const formData = new FormData();

            formData.append('action', 'save_answer');
            formData.append('attempt_id', attemptId);
            formData.append('question_id', questionId);
            formData.append('option_id', optionId);
            formData.append('csrf_token', csrfToken);

            const response = await fetch(
                'take_online_cat.php?attempt_id=' + attemptId,
                {
                    method: 'POST',
                    body: formData,
                    credentials: 'same-origin',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                }
            );

            const responseText = await response.text();

            let data;

            try {

                data = JSON.parse(responseText);

            } catch (error) {

                throw new Error(
                    'The server returned an invalid response: ' +
                    responseText.substring(0, 350)
                );

            }

            if (!response.ok) {

                throw new Error(
                    'HTTP ' + response.status + ': ' +
                    (data.message || 'Server request failed.')
                );

            }

            if (!data.success) {

                throw new Error(
                    data.message || 'The answer could not be saved.'
                );

            }

            answeredQuestions.add(Number(questionId));

            statusElement.textContent =
                'Answer saved successfully.';

            statusElement.className =
                'save-status saved';

            updateProgress();

            return true;

        })
        .catch(function(error) {

            saveFailures.add(Number(questionId));

            console.error(
                'Online CAT answer-saving error:',
                error
            );

            statusElement.textContent =
                error.message || 'The answer could not be saved.';

            statusElement.className =
                'save-status error';

            return false;

        })
        .finally(function() {

            pendingSaves--;

        });

    saveQueues[questionId] = currentRequest;

    return currentRequest;

}

/* =====================================================
   ANSWER SELECTION
===================================================== */

document.querySelectorAll('input[type="radio"]').forEach(function(input) {

    input.addEventListener('change', function() {

        if (submissionStarted) {
            return;
        }

        const questionId = Number(this.dataset.questionId);
        const optionId = Number(this.value);

        const questionCard = document.getElementById(
            'question-' + questionId
        );

        questionCard.querySelectorAll('.option').forEach(function(label) {

            label.classList.remove('selected');

        });

        this.closest('.option').classList.add('selected');

        saveAnswer(questionId, optionId);

        saveCurrentPosition();

    });

});

/* =====================================================
   PREVIOUS AND NEXT BUTTONS
===================================================== */

questionCards.forEach(function(card, index) {

    const previousButton =
        card.querySelector('.previous-button');

    const nextButton =
        card.querySelector('.next-button');

    previousButton.addEventListener('click', function() {

        if (index > 0) {
            showQuestion(index - 1);
        }

    });

    nextButton.addEventListener('click', function() {

        if (index < questionCards.length - 1) {
            showQuestion(index + 1);
        }

    });

});

/* =====================================================
   QUESTION NUMBER NAVIGATION
===================================================== */

questionDots.forEach(function(dot) {

    dot.addEventListener('click', function() {

        const index = Number(this.dataset.goTo);

        showQuestion(index);

    });

});

/* =====================================================
   INITIAL PAGE SETUP
===================================================== */

updateProgress();

const rememberedQuestionIndex =
    getRememberedQuestionIndex();

showQuestion(rememberedQuestionIndex, true);

/* =====================================================
   COUNTDOWN TIMER
===================================================== */

function formatTime(seconds) {

    seconds = Math.max(0, seconds);

    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const secs = seconds % 60;

    return [
        String(hours).padStart(2, '0'),
        String(minutes).padStart(2, '0'),
        String(secs).padStart(2, '0')
    ].join(':');

}

/* =====================================================
   WAIT FOR ALL ANSWER SAVES
===================================================== */

function waitForPendingSaves() {

    return new Promise(function(resolve) {

        function check() {

            if (pendingSaves <= 0) {
                resolve();
                return;
            }

            setTimeout(check, 150);

        }

        check();

    });

}

/* =====================================================
   SUBMIT EXAMINATION
===================================================== */

async function submitExamination(automatic = false) {

    if (submissionStarted) {
        return;
    }

    if (!automatic) {

        const unanswered =
            totalQuestions - answeredQuestions.size;

        let confirmationMessage =
            'Are you sure you want to submit this CAT?';

        if (unanswered > 0) {

            confirmationMessage =
                'You have ' + unanswered +
                ' unanswered question(s). Are you sure you want to submit?';

        }

        if (!confirm(confirmationMessage)) {
            return;
        }

    }

    const button = document.getElementById('submitButton');

    button.disabled = true;
    button.textContent = 'Checking saved answers...';

    await waitForPendingSaves();

    if (saveFailures.size > 0 && !automatic) {

        button.disabled = false;
        button.textContent = 'Submit CAT';

        alert(
            'Some answers have not been saved. ' +
            'Please revisit the affected questions, select your answers again, ' +
            'and wait for the saved confirmation before submitting.'
        );

        const failedQuestionId =
            Array.from(saveFailures)[0];

        const failedIndex =
            questionIds.indexOf(failedQuestionId);

        if (failedIndex >= 0) {
            showQuestion(failedIndex);
        }

        return;

    }

    saveCurrentPosition();

    submissionStarted = true;

    button.textContent = 'Submitting CAT...';

    document.getElementById('submitForm').submit();

}

/* =====================================================
   AUTOMATIC SUBMISSION WHEN TIME EXPIRES
===================================================== */

if (remainingSeconds !== null) {

    const timerElement =
        document.getElementById('timer');

    timerElement.textContent =
        formatTime(remainingSeconds);

    if (remainingSeconds <= 300) {
        timerElement.classList.add('warning');
    }

    const timerInterval = setInterval(function() {

        remainingSeconds--;

        timerElement.textContent =
            formatTime(remainingSeconds);

        if (remainingSeconds <= 300) {
            timerElement.classList.add('warning');
        }

        if (remainingSeconds <= 0) {

            clearInterval(timerInterval);

            alert(
                'Your examination time has expired. ' +
                'Your CAT will now be submitted.'
            );

            submitExamination(true);

        }

    }, 1000);

}

/* =====================================================
   MANUAL SUBMISSION
===================================================== */

document.getElementById('submitForm').addEventListener(
    'submit',
    function(event) {

        if (submissionStarted) {
            return;
        }

        event.preventDefault();

        submitExamination(false);

    }
);

/* =====================================================
   SAVE POSITION BEFORE REFRESH OR LEAVING
===================================================== */

window.addEventListener('beforeunload', function(event) {

    if (scrollSaveTimer !== null) {

        clearTimeout(scrollSaveTimer);
        scrollSaveTimer = null;

    }

    saveCurrentPosition();

    if (!submissionStarted) {

        event.preventDefault();
        event.returnValue = '';

    }

});

</script>

</body>
</html>
```