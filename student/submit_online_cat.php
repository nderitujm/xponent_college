
<?php

require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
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
        <title>CAT Submission | XPONENT TECHNICAL TRAINING COLLEGE</title>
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
            <h2>CAT Submission</h2>
            <p><?= e($message) ?></p>
            <a href="online_cats.php">Back to Online CATs</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// =====================================================
// REQUEST METHOD
// POST = MANUAL OR AUTOMATIC SUBMISSION
// GET  = AUTOMATIC DEADLINE SUBMISSION CHECK
// =====================================================

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    showError('Invalid submission request.');
}

$studentUserId = (int)$_SESSION['student_user_id'];

// =====================================================
// VALIDATE ATTEMPT ID
// =====================================================

$attemptId = filter_var(
    $_POST['attempt_id'] ?? $_GET['attempt_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$attemptId || $attemptId < 1) {
    showError('The examination attempt could not be identified.');
}

// =====================================================
// CSRF VALIDATION FOR POST REQUESTS
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['online_cat_csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !is_string($sessionToken) ||
        $sessionToken === '' ||
        !hash_equals($sessionToken, $submittedToken)
    ) {
        showError('Your session verification has expired. Please return to your CAT and try again.');
    }
}

try {

    // =================================================
    // BEGIN TRANSACTION
    // =================================================

    $pdo->beginTransaction();

    // =================================================
    // VERIFY ATTEMPT AND LOCK IT
    // =================================================

    $attemptStmt = $pdo->prepare("
        SELECT
            a.id,
            a.online_cat_id,
            a.enrolment_id,
            a.attempt_number,
            a.started_at,
            a.attempt_status,

            oc.title,
            oc.duration_minutes,
            oc.available_until,
            oc.total_marks,

            en.student_id,

            sp.user_id

        FROM online_cat_attempts a

        INNER JOIN online_cats oc
            ON oc.id = a.online_cat_id

        INNER JOIN enrolments en
            ON en.id = a.enrolment_id

        INNER JOIN student_profiles sp
            ON sp.id = en.student_id

        WHERE a.id = ?
          AND sp.user_id = ?

        LIMIT 1
        FOR UPDATE
    ");

    $attemptStmt->execute([
        (int)$attemptId,
        $studentUserId
    ]);

    $attempt = $attemptStmt->fetch(PDO::FETCH_ASSOC);

    if (!$attempt) {
        throw new RuntimeException(
            'This CAT attempt does not belong to your account.'
        );
    }

    // =================================================
    // PREVENT DUPLICATE SUBMISSION
    // =================================================

    if ($attempt['attempt_status'] !== 'in_progress') {

        $pdo->commit();

        header(
            'Location: online_cat_result.php?attempt_id=' . (int)$attemptId
        );

        exit;
    }

    if (empty($attempt['started_at'])) {
        throw new RuntimeException(
            'The examination start time could not be verified.'
        );
    }

    // =================================================
    // CALCULATE SERVER-SIDE DEADLINE
    // =================================================

    $startedTimestamp = strtotime($attempt['started_at']);

    if ($startedTimestamp === false) {
        throw new RuntimeException(
            'The examination start time is invalid.'
        );
    }

    $deadline = null;

    $durationMinutes = (int)($attempt['duration_minutes'] ?? 0);

    if ($durationMinutes > 0) {
        $deadline = $startedTimestamp + ($durationMinutes * 60);
    }

    // The CAT availability end time is also a deadline.
    // Whichever deadline comes first is enforced.

    if (!empty($attempt['available_until'])) {

        $availabilityDeadline = strtotime(
            $attempt['available_until']
        );

        if ($availabilityDeadline !== false) {

            if ($deadline === null) {
                $deadline = $availabilityDeadline;
            } else {
                $deadline = min(
                    $deadline,
                    $availabilityDeadline
                );
            }
        }
    }

    $timeExpired = (
        $deadline !== null &&
        time() >= $deadline
    );

    // =================================================
    // GET REQUEST MUST ONLY SUBMIT AN EXPIRED CAT
    // =================================================

    if (
        $_SERVER['REQUEST_METHOD'] === 'GET' &&
        !$timeExpired
    ) {
        $pdo->rollBack();

        showError(
            'Your examination time has not expired. Return to your CAT to continue answering.'
        );
    }

    // =================================================
    // GET ALL QUESTIONS AND THEIR MARKS
    // =================================================

    $questionsStmt = $pdo->prepare("
        SELECT
            id,
            question_type,
            marks
        FROM online_cat_questions
        WHERE online_cat_id = ?
        ORDER BY question_order ASC, id ASC
    ");

    $questionsStmt->execute([
        (int)$attempt['online_cat_id']
    ]);

    $questions = $questionsStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$questions) {
        throw new RuntimeException(
            'This CAT has no questions to mark.'
        );
    }

    // =================================================
    // PREPARE AUTOMATIC MARKING
    // =================================================

    $totalMarks = 0;
    $marksObtained = 0;

    $updateAnswerStmt = $pdo->prepare("
        UPDATE online_cat_answers
        SET
            marks_awarded = ?,
            is_correct = ?,
            updated_at = NOW()
        WHERE attempt_id = ?
          AND question_id = ?
    ");

    $answerStmt = $pdo->prepare("
        SELECT
            a.id,
            a.selected_option_id,
            o.id AS valid_option_id,
            o.is_correct

        FROM online_cat_answers a

        LEFT JOIN online_cat_question_options o
            ON o.id = a.selected_option_id
            AND o.question_id = a.question_id

        WHERE a.attempt_id = ?
          AND a.question_id = ?

        LIMIT 1
    ");

    // =================================================
    // MARK EVERY QUESTION
    // =================================================

    foreach ($questions as $question) {

        $questionId = (int)$question['id'];
        $questionMarks = (float)$question['marks'];

        $totalMarks += $questionMarks;

        $answerStmt->execute([
            (int)$attemptId,
            $questionId
        ]);

        $answer = $answerStmt->fetch(PDO::FETCH_ASSOC);

        // Unanswered questions receive zero marks.

        if (!$answer || empty($answer['valid_option_id'])) {
            continue;
        }

        $isCorrect = (int)$answer['is_correct'] === 1;

        $awardedMarks = $isCorrect
            ? $questionMarks
            : 0;

        $marksObtained += $awardedMarks;

        $updateAnswerStmt->execute([
            $awardedMarks,
            $isCorrect ? 1 : 0,
            (int)$attemptId,
            $questionId
        ]);
    }

    // =================================================
    // UPDATE ATTEMPT AS SUBMITTED
    // =================================================

    $submitStmt = $pdo->prepare("
        UPDATE online_cat_attempts
        SET
            total_marks = ?,
            marks_obtained = ?,
            submitted_at = NOW(),
            attempt_status = 'submitted',
            updated_at = NOW()
        WHERE id = ?
          AND attempt_status = 'in_progress'
    ");

    $submitStmt->execute([
        $totalMarks,
        $marksObtained,
        (int)$attemptId
    ]);

    if ($submitStmt->rowCount() !== 1) {
        throw new RuntimeException(
            'The CAT submission could not be completed.'
        );
    }

    // =================================================
    // COMMIT SUBMISSION
    // =================================================

    $pdo->commit();

    // =================================================
    // REDIRECT TO RESULT PAGE
    // =================================================

    header(
        'Location: online_cat_result.php?attempt_id=' . (int)$attemptId
    );

    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Online CAT submission error: ' . $e->getMessage()
    );

    showError(
        'Your CAT could not be submitted at this time. Please try again. If the problem continues, contact your lecturer.'
    );
}