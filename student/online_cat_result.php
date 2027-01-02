```php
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
        <title>CAT Result | XPONENT TECHNICAL TRAINING COLLEGE</title>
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
            <h2>CAT Result</h2>
            <p><?= e($message) ?></p>
            <a href="online_cats.php">Back to Online CATs</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// =====================================================
// VALIDATE ATTEMPT ID
// =====================================================

$attemptId = filter_var(
    $_GET['attempt_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$attemptId || $attemptId < 1) {
    showError('The CAT result could not be identified.');
}

$studentUserId = (int)$_SESSION['student_user_id'];

try {

    // =================================================
    // GET ATTEMPT AND VERIFY STUDENT OWNERSHIP
    // =================================================

    $stmt = $pdo->prepare("
        SELECT
            a.id AS attempt_id,
            a.online_cat_id,
            a.enrolment_id,
            a.attempt_number,
            a.started_at,
            a.submitted_at,
            a.total_marks,
            a.marks_obtained,
            a.attempt_status,

            oc.title,
            oc.instructions,
            oc.duration_minutes,

            cu.unit_code,
            cu.unit_name,

            c.course_name,

            en.academic_year,
            en.semester,
            en.intake_month,

            sp.user_id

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

        LIMIT 1
    ");

    $stmt->execute([
        (int)$attemptId,
        $studentUserId
    ]);

    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$result) {
        showError('This CAT result does not belong to your account.');
    }

    // =================================================
    // CHECK WHETHER ATTEMPT IS STILL IN PROGRESS
    // =================================================

    if ($result['attempt_status'] === 'in_progress') {

        $startedTimestamp = strtotime($result['started_at']);

        $deadline = null;

        if ($startedTimestamp !== false &&
            (int)$result['duration_minutes'] > 0) {

            $deadline = $startedTimestamp +
                ((int)$result['duration_minutes'] * 60);
        }

        if ($deadline !== null && time() >= $deadline) {

            header(
                'Location: submit_online_cat.php?attempt_id=' .
                (int)$attemptId
            );

            exit;
        }

        showError(
            'This CAT has not yet been submitted. Please return to your examination and submit your answers.'
        );
    }

    if (!in_array(
        $result['attempt_status'],
        ['submitted', 'marked'],
        true
    )) {
        showError('The CAT result is not available.');
    }

    // =================================================
    // GET QUESTION AND ANSWER STATISTICS
    // =================================================

    $statisticsStmt = $pdo->prepare("
        SELECT
            COUNT(q.id) AS total_questions,

            SUM(
                CASE
                    WHEN a.selected_option_id IS NOT NULL
                    THEN 1 ELSE 0
                END
            ) AS answered_questions,

            SUM(
                CASE
                    WHEN a.is_correct = 1
                    THEN 1 ELSE 0
                END
            ) AS correct_answers,

            SUM(
                CASE
                    WHEN a.is_correct = 0
                    THEN 1 ELSE 0
                END
            ) AS incorrect_answers

        FROM online_cat_questions q

        LEFT JOIN online_cat_answers a
            ON a.question_id = q.id
            AND a.attempt_id = ?

        WHERE q.online_cat_id = ?
    ");

    $statisticsStmt->execute([
        (int)$attemptId,
        (int)$result['online_cat_id']
    ]);

    $statistics = $statisticsStmt->fetch(PDO::FETCH_ASSOC);

    $totalQuestions = (int)($statistics['total_questions'] ?? 0);
    $answeredQuestions = (int)($statistics['answered_questions'] ?? 0);
    $correctAnswers = (int)($statistics['correct_answers'] ?? 0);
    $incorrectAnswers = (int)($statistics['incorrect_answers'] ?? 0);

    $unansweredQuestions = max(
        0,
        $totalQuestions - $answeredQuestions
    );

    // =================================================
    // CALCULATE RESULT
    // =================================================

    $totalMarks = (float)($result['total_marks'] ?? 0);
    $marksObtained = (float)($result['marks_obtained'] ?? 0);

    $percentage = $totalMarks > 0
        ? ($marksObtained / $totalMarks) * 100
        : 0;

    $percentage = max(0, min(100, $percentage));

    if ($percentage >= 70) {
        $performance = 'Distinction';
        $performanceClass = 'distinction';
    } elseif ($percentage >= 60) {
        $performance = 'Credit';
        $performanceClass = 'credit';
    } elseif ($percentage >= 40) {
        $performance = 'Pass';
        $performanceClass = 'pass';
    } else {
        $performance = 'Below Pass Mark';
        $performanceClass = 'fail';
    }

    $submittedDate = !empty($result['submitted_at'])
        ? date('d M Y, h:i A', strtotime($result['submitted_at']))
        : 'Not recorded';

} catch (Throwable $e) {

    error_log('Online CAT result error: ' . $e->getMessage());

    showError(
        'Your CAT result could not be loaded. Please try again or contact your lecturer.'
    );
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        CAT Result | XPONENT TECHNICAL TRAINING COLLEGE
    </title>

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
            padding: 20px;
        }

        .topbar-inner {
            max-width: 1000px;
            margin: auto;
        }

        .college-name {
            font-size: 18px;
            font-weight: bold;
            letter-spacing: .4px;
        }

        .topbar-subtitle {
            color: #e1b94f;
            font-size: 12px;
            margin-top: 6px;
        }

        .container {
            max-width: 1000px;
            margin: 30px auto;
            padding: 0 18px 40px;
        }

        .success-banner {
            background: #eaf7ef;
            border: 1px solid #b8e1c6;
            border-radius: 12px;
            padding: 23px;
            text-align: center;
            margin-bottom: 22px;
        }

        .success-icon {
            width: 55px;
            height: 55px;
            margin: 0 auto 12px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #16804a;
            color: #fff;
            font-size: 27px;
            font-weight: bold;
        }

        .success-banner h1 {
            color: #17643d;
            margin: 0 0 8px;
            font-size: 25px;
        }

        .success-banner p {
            color: #52725f;
            margin: 0;
            line-height: 1.6;
            font-size: 14px;
        }

        .exam-card {
            background: #fff;
            padding: 25px;
            border-radius: 12px;
            margin-bottom: 22px;
            box-shadow: 0 4px 18px rgba(16,36,58,.05);
        }

        .exam-card h2 {
            margin: 0 0 20px;
            color: #10243a;
            font-size: 21px;
        }

        .details-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
        }

        .detail-item {
            padding: 12px;
            background: #f7f9fb;
            border-radius: 7px;
        }

        .detail-label {
            display: block;
            color: #788494;
            font-size: 11px;
            text-transform: uppercase;
            margin-bottom: 7px;
            letter-spacing: .4px;
        }

        .detail-value {
            color: #10243a;
            font-size: 14px;
            font-weight: bold;
            line-height: 1.5;
        }

        .score-panel {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 22px;
        }

        .score-card {
            background: #fff;
            padding: 24px 15px;
            border-radius: 12px;
            text-align: center;
            box-shadow: 0 4px 18px rgba(16,36,58,.05);
        }

        .score-label {
            color: #758193;
            font-size: 12px;
            margin-bottom: 12px;
        }

        .score-value {
            font-size: 29px;
            font-weight: bold;
            color: #10243a;
        }

        .score-subtitle {
            color: #8b96a4;
            font-size: 11px;
            margin-top: 8px;
        }

        .percentage-panel {
            background: #fff;
            padding: 27px;
            border-radius: 12px;
            margin-bottom: 22px;
            box-shadow: 0 4px 18px rgba(16,36,58,.05);
        }

        .percentage-heading {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            align-items: center;
            margin-bottom: 15px;
        }

        .percentage-heading h2 {
            margin: 0;
            color: #10243a;
            font-size: 18px;
        }

        .percentage-value {
            font-size: 25px;
            font-weight: bold;
            color: #10243a;
        }

        .progress-track {
            height: 13px;
            background: #e9edf2;
            border-radius: 20px;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            width: <?= number_format($percentage, 2, '.', '') ?>%;
            background: #c99a24;
            border-radius: 20px;
        }

        .performance {
            display: inline-block;
            margin-top: 18px;
            padding: 9px 15px;
            border-radius: 20px;
            font-weight: bold;
            font-size: 13px;
        }

        .distinction {
            background: #e7f5ec;
            color: #167344;
        }

        .credit {
            background: #e7f0fb;
            color: #245d9b;
        }

        .pass {
            background: #fff4d9;
            color: #8a650d;
        }

        .fail {
            background: #fdeaea;
            color: #a93226;
        }

        .answer-summary {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
        }

        .answer-box {
            background: #f7f9fb;
            padding: 17px 10px;
            text-align: center;
            border-radius: 8px;
        }

        .answer-number {
            font-size: 23px;
            font-weight: bold;
            color: #10243a;
            margin-bottom: 7px;
        }

        .answer-label {
            color: #788494;
            font-size: 11px;
        }

        .actions {
            display: flex;
            justify-content: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-top: 25px;
        }

        .button {
            display: inline-block;
            padding: 13px 22px;
            border-radius: 7px;
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
        }

        .primary-button {
            background: #10243a;
            color: #fff;
        }

        .secondary-button {
            background: #c99a24;
            color: #10243a;
        }

        .footer-note {
            text-align: center;
            color: #8a95a4;
            font-size: 12px;
            line-height: 1.7;
            margin-top: 25px;
        }

        @media (max-width: 650px) {

            .details-grid {
                grid-template-columns: 1fr;
            }

            .score-panel {
                grid-template-columns: 1fr;
            }

            .answer-summary {
                grid-template-columns: repeat(2, 1fr);
            }

            .success-banner h1 {
                font-size: 21px;
            }

            .percentage-heading {
                align-items: flex-start;
                flex-direction: column;
            }

        }

    </style>

</head>

<body>

<header class="topbar">

    <div class="topbar-inner">

        <div class="college-name">
            XPONENT TECHNICAL TRAINING COLLEGE
        </div>

        <div class="topbar-subtitle">
            STUDENT ONLINE ASSESSMENT RESULTS
        </div>

    </div>

</header>

<main class="container">

    <section class="success-banner">

        <div class="success-icon">✓</div>

        <h1>CAT Submitted Successfully</h1>

        <p>
            Your examination has been submitted and automatically marked.
            Your result is displayed below.
        </p>

    </section>

    <!-- EXAMINATION DETAILS -->

    <section class="exam-card">

        <h2><?= e($result['title']) ?></h2>

        <div class="details-grid">

            <div class="detail-item">

                <span class="detail-label">Course</span>

                <span class="detail-value">
                    <?= e($result['course_name']) ?>
                </span>

            </div>

            <div class="detail-item">

                <span class="detail-label">Unit</span>

                <span class="detail-value">
                    <?= e($result['unit_code']) ?>
                    - <?= e($result['unit_name']) ?>
                </span>

            </div>

            <div class="detail-item">

                <span class="detail-label">Academic Year</span>

                <span class="detail-value">
                    <?= e($result['academic_year']) ?>
                </span>

            </div>

            <div class="detail-item">

                <span class="detail-label">Semester</span>

                <span class="detail-value">
                    <?= e($result['semester']) ?>
                </span>

            </div>

            <div class="detail-item">

                <span class="detail-label">Attempt Number</span>

                <span class="detail-value">
                    <?= (int)$result['attempt_number'] ?>
                </span>

            </div>

            <div class="detail-item">

                <span class="detail-label">Submission Date</span>

                <span class="detail-value">
                    <?= e($submittedDate) ?>
                </span>

            </div>

        </div>

    </section>

    <!-- SCORE CARDS -->

    <section class="score-panel">

        <div class="score-card">

            <div class="score-label">
                TOTAL MARKS
            </div>

            <div class="score-value">
                <?= number_format($totalMarks, 2) ?>
            </div>

            <div class="score-subtitle">
                Maximum available marks
            </div>

        </div>

        <div class="score-card">

            <div class="score-label">
                MARKS OBTAINED
            </div>

            <div class="score-value">
                <?= number_format($marksObtained, 2) ?>
            </div>

            <div class="score-subtitle">
                Your examination score
            </div>

        </div>

        <div class="score-card">

            <div class="score-label">
                PERCENTAGE
            </div>

            <div class="score-value">
                <?= number_format($percentage, 2) ?>%
            </div>

            <div class="score-subtitle">
                Overall CAT performance
            </div>

        </div>

    </section>

    <!-- PERFORMANCE -->

    <section class="percentage-panel">

        <div class="percentage-heading">

            <h2>Your Performance</h2>

            <span class="percentage-value">
                <?= number_format($percentage, 2) ?>%
            </span>

        </div>

        <div class="progress-track">

            <div class="progress-fill"></div>

        </div>

        <span class="performance <?= e($performanceClass) ?>">
            <?= e($performance) ?>
        </span>

    </section>

    <!-- ANSWER SUMMARY -->

    <section class="exam-card">

        <h2>Answer Summary</h2>

        <div class="answer-summary">

            <div class="answer-box">

                <div class="answer-number">
                    <?= $totalQuestions ?>
                </div>

                <div class="answer-label">
                    Total Questions
                </div>

            </div>

            <div class="answer-box">

                <div class="answer-number">
                    <?= $correctAnswers ?>
                </div>

                <div class="answer-label">
                    Correct Answers
                </div>

            </div>

            <div class="answer-box">

                <div class="answer-number">
                    <?= $incorrectAnswers ?>
                </div>

                <div class="answer-label">
                    Incorrect Answers
                </div>

            </div>

            <div class="answer-box">

                <div class="answer-number">
                    <?= $unansweredQuestions ?>
                </div>

                <div class="answer-label">
                    Unanswered Questions
                </div>

            </div>

        </div>

    </section>

    <!-- NAVIGATION -->

    <div class="actions">

        <a
            href="online_cats.php"
            class="button primary-button"
        >
            Back to Online CATs
        </a>

        <a
            href="dashboard.php"
            class="button secondary-button"
        >
            Student Dashboard
        </a>

    </div>

    <div class="footer-note">

        XPONENT TECHNICAL TRAINING COLLEGE<br>

        Online CAT results are recorded in the college assessment system.

    </div>

</main>

</body>
</html>
```