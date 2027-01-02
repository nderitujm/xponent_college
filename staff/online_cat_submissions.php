
<?php

require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$staffProfileId = (int)($staffUser['staff_profile_id'] ?? 0);

if ($staffProfileId <= 0) {
    exit('Your staff profile could not be identified.');
}

// =====================================================
// CSRF PROTECTION
// =====================================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

$message = '';
$messageType = 'success';

// =====================================================
// HANDLE ATTEMPT MARKING
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        empty($_POST['csrf_token']) ||
        !hash_equals($csrfToken, $_POST['csrf_token'])
    ) {
        $message = 'Invalid security token. Please refresh the page and try again.';
        $messageType = 'error';

    } elseif (($_POST['action'] ?? '') === 'mark_attempt') {

        $attemptId = (int)($_POST['attempt_id'] ?? 0);
        $catId = (int)($_POST['cat_id'] ?? 0);

        if ($attemptId <= 0 || $catId <= 0) {

            $message = 'Invalid CAT submission selected.';
            $messageType = 'error';

        } else {

            try {

                $pdo->beginTransaction();

                // Confirm that this CAT belongs to the logged-in lecturer.
                $stmt = $pdo->prepare("
                    SELECT
                        a.id AS attempt_id,
                        a.online_cat_id,
                        a.attempt_status,
                        c.title,
                        c.lecturer_staff_id
                    FROM online_cat_attempts a
                    INNER JOIN online_cats c
                        ON c.id = a.online_cat_id
                    WHERE a.id = ?
                      AND a.online_cat_id = ?
                      AND c.lecturer_staff_id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute([
                    $attemptId,
                    $catId,
                    $staffProfileId
                ]);

                $attempt = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$attempt) {
                    throw new Exception(
                        'The selected submission was not found or you are not authorised to mark it.'
                    );
                }

                if ($attempt['attempt_status'] === 'in_progress') {
                    throw new Exception(
                        'This CAT has not yet been submitted by the student.'
                    );
                }

                // Retrieve all answers and their corresponding questions.
                $stmt = $pdo->prepare("
                    SELECT
                        a.id AS answer_id,
                        a.question_id,
                        a.selected_option_id,
                        a.answer_text,
                        q.marks AS question_marks,
                        q.question_type,
                        o.is_correct
                    FROM online_cat_answers a
                    INNER JOIN online_cat_questions q
                        ON q.id = a.question_id
                    LEFT JOIN online_cat_question_options o
                        ON o.id = a.selected_option_id
                    WHERE a.attempt_id = ?
                      AND q.online_cat_id = ?
                ");

                $stmt->execute([
                    $attemptId,
                    $catId
                ]);

                $answers = $stmt->fetchAll(PDO::FETCH_ASSOC);

                // Automatically calculate objective question marks.
                $updateObjective = $pdo->prepare("
                    UPDATE online_cat_answers
                    SET
                        marks_awarded = ?,
                        is_correct = ?,
                        updated_at = NOW()
                    WHERE id = ?
                      AND attempt_id = ?
                ");

                foreach ($answers as $answer) {

                    if ($answer['selected_option_id'] !== null) {

                        $correct = (int)($answer['is_correct'] ?? 0) === 1;

                        $marksAwarded = $correct
                            ? (float)$answer['question_marks']
                            : 0;

                        $updateObjective->execute([
                            $marksAwarded,
                            $correct ? 1 : 0,
                            (int)$answer['answer_id'],
                            $attemptId
                        ]);
                    }
                }

                // Manually awarded marks for written answers, if any.
                $manualMarks = $_POST['marks'] ?? [];

                $updateWritten = $pdo->prepare("
                    UPDATE online_cat_answers
                    SET
                        marks_awarded = ?,
                        is_correct = ?,
                        updated_at = NOW()
                    WHERE id = ?
                      AND attempt_id = ?
                ");

                foreach ($answers as $answer) {

                    $answerId = (int)$answer['answer_id'];

                    $hasWrittenAnswer =
                        $answer['selected_option_id'] === null &&
                        trim((string)($answer['answer_text'] ?? '')) !== '';

                    if (!$hasWrittenAnswer) {
                        continue;
                    }

                    if (!array_key_exists($answerId, $manualMarks)) {
                        continue;
                    }

                    $awarded = $manualMarks[$answerId];

                    if (!is_numeric($awarded)) {
                        throw new Exception(
                            'Invalid marks entered for one of the written answers.'
                        );
                    }

                    $awarded = (float)$awarded;
                    $maximum = (float)$answer['question_marks'];

                    if ($awarded < 0 || $awarded > $maximum) {
                        throw new Exception(
                            'Marks awarded cannot be negative or exceed the question maximum.'
                        );
                    }

                    $isCorrect = ($maximum > 0 && $awarded >= $maximum) ? 1 : 0;

                    $updateWritten->execute([
                        $awarded,
                        $isCorrect,
                        $answerId,
                        $attemptId
                    ]);
                }

                // Calculate the student's total marks.
                $stmt = $pdo->prepare("
                    SELECT COALESCE(SUM(marks_awarded), 0)
                    FROM online_cat_answers
                    WHERE attempt_id = ?
                ");

                $stmt->execute([$attemptId]);

                $totalMarks = (float)$stmt->fetchColumn();

                // Confirm the final marks and mark the attempt.
                $stmt = $pdo->prepare("
                    UPDATE online_cat_attempts
                    SET
                        marks_obtained = ?,
                        attempt_status = 'marked',
                        updated_at = NOW()
                    WHERE id = ?
                      AND online_cat_id = ?
                ");

                $stmt->execute([
                    $totalMarks,
                    $attemptId,
                    $catId
                ]);

                $pdo->commit();

                header(
                    'Location: online_cat_submissions.php?cat_id=' .
                    $catId .
                    '&attempt_id=' .
                    $attemptId .
                    '&marked=1'
                );
                exit;

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $message = $exception->getMessage();
                $messageType = 'error';
            }
        }
    }
}

// =====================================================
// SUCCESS MESSAGE
// =====================================================

if (isset($_GET['marked'])) {
    $message = 'The CAT submission has been marked and the results saved successfully.';
    $messageType = 'success';
}

// =====================================================
// LOAD LECTURER'S ONLINE CATS
// =====================================================

$stmt = $pdo->prepare("
    SELECT
        c.id,
        c.title,
        c.cat_number,
        c.academic_year,
        c.intake_month,
        c.semester,
        c.total_marks,
        c.cat_status,
        cu.unit_code,
        cu.unit_name,
        co.course_name
    FROM online_cats c
    INNER JOIN course_units cu
        ON cu.id = c.unit_id
    INNER JOIN courses co
        ON co.id = cu.course_id
    WHERE c.lecturer_staff_id = ?
    ORDER BY
        c.created_at DESC,
        c.id DESC
");

$stmt->execute([$staffProfileId]);

$onlineCats = $stmt->fetchAll(PDO::FETCH_ASSOC);

// =====================================================
// SELECTED CAT
// =====================================================

$selectedCatId = (int)($_GET['cat_id'] ?? 0);

$selectedCat = null;

foreach ($onlineCats as $cat) {
    if ((int)$cat['id'] === $selectedCatId) {
        $selectedCat = $cat;
        break;
    }
}

// =====================================================
// LOAD STUDENT SUBMISSIONS
// =====================================================

$submissions = [];

if ($selectedCat) {

    $stmt = $pdo->prepare("
        SELECT
            a.id AS attempt_id,
            a.attempt_number,
            a.started_at,
            a.submitted_at,
            a.marks_obtained,
            a.attempt_status,

            sp.admission_number,
            u.full_name,
            u.email

        FROM online_cat_attempts a

        INNER JOIN enrolments en
            ON en.id = a.enrolment_id

        INNER JOIN student_profiles sp
            ON sp.id = en.student_id

        INNER JOIN users u
            ON u.id = sp.user_id

        WHERE a.online_cat_id = ?

        ORDER BY
            a.submitted_at DESC,
            a.id DESC
    ");

    $stmt->execute([$selectedCatId]);

    $submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// =====================================================
// SELECTED STUDENT ATTEMPT
// =====================================================

$selectedAttemptId = (int)($_GET['attempt_id'] ?? 0);

$selectedAttempt = null;
$attemptQuestions = [];
$optionsByQuestion = [];

if ($selectedCat && $selectedAttemptId > 0) {

    $stmt = $pdo->prepare("
        SELECT
            a.id AS attempt_id,
            a.attempt_number,
            a.started_at,
            a.submitted_at,
            a.marks_obtained,
            a.attempt_status,

            sp.admission_number,
            u.full_name,
            u.email,

            c.title AS cat_title,
            c.total_marks,
            c.cat_number

        FROM online_cat_attempts a

        INNER JOIN enrolments en
            ON en.id = a.enrolment_id

        INNER JOIN student_profiles sp
            ON sp.id = en.student_id

        INNER JOIN users u
            ON u.id = sp.user_id

        INNER JOIN online_cats c
            ON c.id = a.online_cat_id

        WHERE a.id = ?
          AND a.online_cat_id = ?
          AND c.lecturer_staff_id = ?
        LIMIT 1
    ");

    $stmt->execute([
        $selectedAttemptId,
        $selectedCatId,
        $staffProfileId
    ]);

    $selectedAttempt = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($selectedAttempt) {

        // Load all questions, including unanswered questions.
        $stmt = $pdo->prepare("
            SELECT
                q.id AS question_id,
                q.question_text,
                q.question_type,
                q.marks,
                q.question_order,
                q.explanation,

                a.id AS answer_id,
                a.selected_option_id,
                a.answer_text,
                a.marks_awarded,
                a.is_correct,

                selected_option.option_text AS selected_option_text

            FROM online_cat_questions q

            LEFT JOIN online_cat_answers a
                ON a.question_id = q.id
               AND a.attempt_id = ?

            LEFT JOIN online_cat_question_options selected_option
                ON selected_option.id = a.selected_option_id

            WHERE q.online_cat_id = ?

            ORDER BY q.question_order ASC, q.id ASC
        ");

        $stmt->execute([
            $selectedAttemptId,
            $selectedCatId
        ]);

        $attemptQuestions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Load all options for the CAT questions.
        $questionIds = array_map(
            'intval',
            array_column($attemptQuestions, 'question_id')
        );

        if (!empty($questionIds)) {

            $placeholders = implode(
                ',',
                array_fill(0, count($questionIds), '?')
            );

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    question_id,
                    option_text,
                    is_correct,
                    option_order
                FROM online_cat_question_options
                WHERE question_id IN ($placeholders)
                ORDER BY question_id ASC, option_order ASC
            ");

            $stmt->execute($questionIds);

            $allOptions = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($allOptions as $option) {
                $optionsByQuestion[(int)$option['question_id']][] = $option;
            }
        }
    }
}

// =====================================================
// SUMMARY STATISTICS
// =====================================================

$totalSubmissions = count($submissions);
$submittedCount = 0;
$markedCount = 0;
$pendingCount = 0;

foreach ($submissions as $submission) {

    if ($submission['attempt_status'] === 'submitted') {
        $submittedCount++;
    }

    if ($submission['attempt_status'] === 'marked') {
        $markedCount++;
    }

    if ($submission['attempt_status'] === 'in_progress') {
        $pendingCount++;
    }
}

$pageTitle = 'Online CAT Submissions';

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        Online CAT Submissions | XPONENT TECHNICAL TRAINING COLLEGE
    </title>

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css"
    >

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --background: #f4f6f9;
            --white: #ffffff;
            --text: #243247;
            --muted: #718096;
            --border: #e2e8f0;
            --green: #16834a;
            --red: #c0392b;
            --blue: #2563eb;
            --orange: #c47a13;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font-family: 'Inter', sans-serif;
            font-size: 14px;
        }

        .page-wrapper {
            max-width: 1500px;
            margin: auto;
            padding: 28px;
        }

        .page-header {
            background: linear-gradient(
                120deg,
                var(--navy),
                var(--navy-light)
            );
            color: white;
            padding: 27px;
            border-radius: 14px;
            margin-bottom: 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
        }

        .page-header h1 {
            margin: 0 0 8px;
            font-size: 24px;
            font-weight: 800;
        }

        .page-header p {
            margin: 0;
            color: #d9e2ed;
            line-height: 1.6;
        }

        .header-icon {
            width: 60px;
            height: 60px;
            border-radius: 14px;
            background: rgba(255,255,255,.12);
            color: var(--gold-light);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 27px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 11px 16px;
            border: none;
            border-radius: 7px;
            text-decoration: none;
            font-weight: 700;
            font-size: 12px;
            cursor: pointer;
            transition: .2s;
        }

        .btn-primary {
            background: var(--gold);
            color: var(--navy);
        }

        .btn-primary:hover {
            background: var(--gold-light);
        }

        .btn-dark {
            background: var(--navy);
            color: white;
        }

        .btn-dark:hover {
            background: var(--navy-light);
        }

        .btn-outline {
            border: 1px solid var(--border);
            color: var(--navy);
            background: white;
        }

        .btn-outline:hover {
            background: #f1f5f9;
        }

        .alert {
            padding: 14px 17px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-weight: 600;
        }

        .alert-success {
            background: #e8f7ef;
            color: #176b3c;
            border: 1px solid #bce8ce;
        }

        .alert-error {
            background: #fff0ef;
            color: #a52b22;
            border: 1px solid #f3c5c1;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
            margin-bottom: 23px;
        }

        .stat-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 19px;
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .stat-icon {
            width: 44px;
            height: 44px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
        }

        .stat-icon.gold {
            background: #fff6dc;
            color: #a77808;
        }

        .stat-icon.blue {
            background: #eaf1ff;
            color: var(--blue);
        }

        .stat-icon.green {
            background: #e8f7ef;
            color: var(--green);
        }

        .stat-icon.orange {
            background: #fff1df;
            color: var(--orange);
        }

        .stat-card p {
            margin: 0 0 5px;
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
        }

        .stat-card h3 {
            margin: 0;
            font-size: 23px;
            color: var(--navy);
        }

        .panel {
            background: white;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 22px;
            margin-bottom: 22px;
        }

        .panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .panel-header h2 {
            margin: 0;
            color: var(--navy);
            font-size: 17px;
            font-weight: 800;
        }

        .panel-header p {
            margin: 6px 0 0;
            color: var(--muted);
            font-size: 12px;
        }

        .filter-form {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        select,
        input[type="number"] {
            width: 100%;
            padding: 10px 11px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            background: white;
            color: var(--text);
            font-family: inherit;
            font-size: 13px;
        }

        .filter-form select {
            min-width: 280px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th {
            background: #f5f7fa;
            color: var(--navy);
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .4px;
            text-align: left;
            padding: 13px 12px;
            border-bottom: 1px solid var(--border);
        }

        td {
            padding: 13px 12px;
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
            font-size: 12px;
        }

        tr:last-child td {
            border-bottom: none;
        }

        .student-name {
            color: var(--navy);
            font-weight: 800;
            margin-bottom: 4px;
        }

        .sub-text {
            color: var(--muted);
            font-size: 11px;
        }

        .badge {
            display: inline-block;
            padding: 6px 9px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .badge-submitted {
            background: #fff1df;
            color: #a65d00;
        }

        .badge-marked {
            background: #e7f7ed;
            color: #14733e;
        }

        .badge-progress {
            background: #eaf1ff;
            color: #2457a6;
        }

        .badge-correct {
            background: #e7f7ed;
            color: #14733e;
        }

        .badge-incorrect {
            background: #fff0ef;
            color: #a52b22;
        }

        .question-card {
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 18px;
            margin-bottom: 17px;
            background: white;
        }

        .question-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 12px;
        }

        .question-number {
            color: var(--gold);
            font-weight: 800;
            font-size: 12px;
        }

        .question-marks {
            color: var(--navy);
            background: #fff6dc;
            padding: 6px 10px;
            border-radius: 6px;
            font-weight: 800;
            font-size: 11px;
        }

        .question-text {
            color: var(--navy);
            font-weight: 700;
            line-height: 1.7;
            margin-bottom: 14px;
        }

        .option {
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 7px;
            margin-bottom: 8px;
            font-size: 12px;
            line-height: 1.5;
        }

        .option.selected {
            border-color: var(--blue);
            background: #f0f5ff;
        }

        .option.correct {
            border-color: #9bd7b4;
            background: #edfaf2;
        }

        .option-label {
            font-weight: 800;
            margin-right: 7px;
        }

        .answer-box {
            background: #f7f9fc;
            border: 1px solid var(--border);
            padding: 13px;
            border-radius: 8px;
            margin-top: 12px;
        }

        .answer-box strong {
            color: var(--navy);
        }

        .mark-field {
            max-width: 160px;
            margin-top: 12px;
        }

        .mark-field label {
            display: block;
            font-size: 11px;
            font-weight: 800;
            color: var(--navy);
            margin-bottom: 6px;
        }

        .attempt-summary {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
            margin-bottom: 18px;
        }

        .summary-item {
            background: #f7f9fc;
            padding: 14px;
            border-radius: 8px;
        }

        .summary-item span {
            display: block;
            color: var(--muted);
            font-size: 11px;
            margin-bottom: 6px;
        }

        .summary-item strong {
            color: var(--navy);
            font-size: 14px;
        }

        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: var(--muted);
        }

        .empty-state i {
            font-size: 35px;
            color: #cbd5e1;
            margin-bottom: 12px;
        }

        .empty-state h3 {
            color: var(--navy);
            margin: 0 0 8px;
        }

        .action-row {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        .section-note {
            background: #fff8e7;
            border-left: 4px solid var(--gold);
            padding: 13px;
            border-radius: 5px;
            color: #72530d;
            font-size: 12px;
            line-height: 1.6;
            margin-bottom: 18px;
        }

        @media (max-width: 950px) {

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .table-wrapper {
                overflow-x: auto;
            }

            table {
                min-width: 750px;
            }

        }

        @media (max-width: 600px) {

            .page-wrapper {
                padding: 13px;
            }

            .page-header {
                padding: 20px;
            }

            .page-header h1 {
                font-size: 19px;
            }

            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 9px;
            }

            .stat-card {
                padding: 12px;
                gap: 9px;
            }

            .stat-card h3 {
                font-size: 19px;
            }

            .stat-icon {
                width: 35px;
                height: 35px;
                font-size: 14px;
            }

            .panel {
                padding: 15px;
            }

            .attempt-summary {
                grid-template-columns: 1fr;
            }

            .filter-form,
            .filter-form select {
                width: 100%;
            }

        }

    </style>

</head>

<body>

<div class="page-wrapper">

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div>

            <h1>
                <i class="fas fa-file-circle-check"></i>
                Online CAT Submissions
            </h1>

            <p>
                Review student attempts, inspect submitted answers
                and manage Online CAT marks.
            </p>

        </div>

        <div class="action-row">

            <a href="manage_online_cats.php" class="btn btn-primary">
                <i class="fas fa-list-check"></i>
                Manage Online CATs
            </a>

            <a href="dashboard.php" class="btn btn-outline">
                <i class="fas fa-arrow-left"></i>
                Dashboard
            </a>

        </div>

    </div>

    <?php if ($message !== ''): ?>

        <div class="alert alert-<?= e($messageType) ?>">

            <i class="fas fa-info-circle"></i>

            <?= e($message) ?>

        </div>

    <?php endif; ?>

    <?php if ($selectedCat): ?>

        <!-- SUBMISSION STATISTICS -->

        <div class="stats-grid">

            <div class="stat-card">

                <div class="stat-icon gold">
                    <i class="fas fa-users"></i>
                </div>

                <div>
                    <p>Total Attempts</p>
                    <h3><?= $totalSubmissions ?></h3>
                </div>

            </div>

            <div class="stat-card">

                <div class="stat-icon orange">
                    <i class="fas fa-clock"></i>
                </div>

                <div>
                    <p>Awaiting Marking</p>
                    <h3><?= $submittedCount ?></h3>
                </div>

            </div>

            <div class="stat-card">

                <div class="stat-icon green">
                    <i class="fas fa-check-circle"></i>
                </div>

                <div>
                    <p>Marked</p>
                    <h3><?= $markedCount ?></h3>
                </div>

            </div>

            <div class="stat-card">

                <div class="stat-icon blue">
                    <i class="fas fa-hourglass-half"></i>
                </div>

                <div>
                    <p>In Progress</p>
                    <h3><?= $pendingCount ?></h3>
                </div>

            </div>

        </div>

    <?php endif; ?>

    <!-- CAT SELECTION -->

    <div class="panel">

        <div class="panel-header">

            <div>

                <h2>
                    <i class="fas fa-book-open"></i>
                    Select Online CAT
                </h2>

                <p>
                    Choose an Online CAT to view its student submissions.
                </p>

            </div>

        </div>

        <?php if (empty($onlineCats)): ?>

            <div class="empty-state">

                <i class="fas fa-file-circle-xmark"></i>

                <h3>No Online CATs Found</h3>

                <p>
                    You have not created any Online CATs yet.
                </p>

                <a href="online_cats.php" class="btn btn-primary">
                    <i class="fas fa-plus"></i>
                    Create Online CAT
                </a>

            </div>

        <?php else: ?>

            <form method="GET" class="filter-form">

                <select name="cat_id" required>

                    <option value="">Select an Online CAT</option>

                    <?php foreach ($onlineCats as $cat): ?>

                        <option
                            value="<?= (int)$cat['id'] ?>"
                            <?= $selectedCatId === (int)$cat['id'] ? 'selected' : '' ?>
                        >

                            <?= e($cat['unit_code']) ?>
                            -
                            CAT <?= (int)$cat['cat_number'] ?>
                            |
                            <?= e($cat['title']) ?>
                            |
                            <?= e($cat['academic_year']) ?>
                            <?= e($cat['semester']) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

                <button type="submit" class="btn btn-primary">

                    <i class="fas fa-search"></i>
                    View Submissions

                </button>

            </form>

        <?php endif; ?>

    </div>

    <?php if ($selectedCat): ?>

        <!-- SELECTED CAT INFORMATION -->

        <div class="panel">

            <div class="panel-header">

                <div>

                    <h2>
                        <?= e($selectedCat['unit_code']) ?>
                        - CAT <?= (int)$selectedCat['cat_number'] ?>
                    </h2>

                    <p>
                        <?= e($selectedCat['title']) ?>
                        |
                        <?= e($selectedCat['unit_name']) ?>
                        |
                        <?= e($selectedCat['course_name']) ?>
                    </p>

                </div>

                <span class="badge badge-marked">

                    <?= e($selectedCat['cat_status']) ?>

                </span>

            </div>

            <div class="attempt-summary">

                <div class="summary-item">

                    <span>Academic Year</span>

                    <strong>
                        <?= e($selectedCat['academic_year']) ?>
                    </strong>

                </div>

                <div class="summary-item">

                    <span>Intake</span>

                    <strong>
                        <?= e($selectedCat['intake_month'] ?: 'Not specified') ?>
                    </strong>

                </div>

                <div class="summary-item">

                    <span>Semester</span>

                    <strong>
                        <?= e($selectedCat['semester']) ?>
                    </strong>

                </div>

            </div>

        </div>

        <!-- STUDENT SUBMISSIONS TABLE -->

        <div class="panel">

            <div class="panel-header">

                <div>

                    <h2>
                        <i class="fas fa-users"></i>
                        Student Submissions
                    </h2>

                    <p>
                        Select a submission to inspect the student's answers.
                    </p>

                </div>

            </div>

            <?php if (empty($submissions)): ?>

                <div class="empty-state">

                    <i class="fas fa-inbox"></i>

                    <h3>No Student Attempts</h3>

                    <p>
                        No students have started this Online CAT yet.
                    </p>

                </div>

            <?php else: ?>

                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>

                                <th>#</th>

                                <th>Student</th>

                                <th>Admission Number</th>

                                <th>Attempt</th>

                                <th>Submitted At</th>

                                <th>Marks</th>

                                <th>Status</th>

                                <th>Action</th>

                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($submissions as $index => $submission): ?>

                                <tr>

                                    <td>
                                        <?= $index + 1 ?>
                                    </td>

                                    <td>

                                        <div class="student-name">
                                            <?= e($submission['full_name']) ?>
                                        </div>

                                        <div class="sub-text">
                                            <?= e($submission['email']) ?>
                                        </div>

                                    </td>

                                    <td>
                                        <?= e($submission['admission_number']) ?>
                                    </td>

                                    <td>
                                        <?= (int)$submission['attempt_number'] ?>
                                    </td>

                                    <td>

                                        <?= $submission['submitted_at']
                                            ? e(date('d M Y, h:i A', strtotime($submission['submitted_at'])))
                                            : 'Not submitted' ?>

                                    </td>

                                    <td>

                                        <?php if ($submission['marks_obtained'] !== null): ?>

                                            <strong>
                                                <?= number_format((float)$submission['marks_obtained'], 2) ?>
                                                /
                                                <?= number_format((float)$selectedCat['total_marks'], 2) ?>
                                            </strong>

                                        <?php else: ?>

                                            <span class="sub-text">Not marked</span>

                                        <?php endif; ?>

                                    </td>

                                    <td>

                                        <?php

                                        $statusClass = 'badge-progress';

                                        if ($submission['attempt_status'] === 'submitted') {
                                            $statusClass = 'badge-submitted';
                                        } elseif ($submission['attempt_status'] === 'marked') {
                                            $statusClass = 'badge-marked';
                                        }

                                        ?>

                                        <span class="badge <?= e($statusClass) ?>">

                                            <?= e(str_replace('_', ' ', $submission['attempt_status'])) ?>

                                        </span>

                                    </td>

                                    <td>

                                        <a
                                            href="?cat_id=<?= (int)$selectedCatId ?>&attempt_id=<?= (int)$submission['attempt_id'] ?>"
                                            class="btn btn-dark"
                                        >

                                            <i class="fas fa-eye"></i>
                                            Review

                                        </a>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </div>

        <!-- SELECTED ATTEMPT REVIEW -->

        <?php if ($selectedAttempt): ?>

            <div class="panel">

                <div class="panel-header">

                    <div>

                        <h2>
                            <i class="fas fa-user-check"></i>
                            Student Answer Review
                        </h2>

                        <p>
                            <?= e($selectedAttempt['full_name']) ?>
                            |
                            <?= e($selectedAttempt['admission_number']) ?>
                        </p>

                    </div>

                    <a
                        href="?cat_id=<?= (int)$selectedCatId ?>"
                        class="btn btn-outline"
                    >

                        <i class="fas fa-arrow-left"></i>
                        Back to Submissions

                    </a>

                </div>

                <div class="attempt-summary">

                    <div class="summary-item">

                        <span>Student</span>

                        <strong>
                            <?= e($selectedAttempt['full_name']) ?>
                        </strong>

                    </div>

                    <div class="summary-item">

                        <span>Attempt Number</span>

                        <strong>
                            <?= (int)$selectedAttempt['attempt_number'] ?>
                        </strong>

                    </div>

                    <div class="summary-item">

                        <span>Submission Status</span>

                        <strong>
                            <?= e(str_replace('_', ' ', $selectedAttempt['attempt_status'])) ?>
                        </strong>

                    </div>

                    <div class="summary-item">

                        <span>Submitted At</span>

                        <strong>

                            <?= $selectedAttempt['submitted_at']
                                ? e(date('d M Y, h:i A', strtotime($selectedAttempt['submitted_at'])))
                                : 'Not submitted' ?>

                        </strong>

                    </div>

                    <div class="summary-item">

                        <span>Marks Obtained</span>

                        <strong>

                            <?= $selectedAttempt['marks_obtained'] !== null
                                ? number_format((float)$selectedAttempt['marks_obtained'], 2)
                                : 'Not marked' ?>

                        </strong>

                    </div>

                    <div class="summary-item">

                        <span>Maximum Marks</span>

                        <strong>
                            <?= number_format((float)$selectedAttempt['total_marks'], 2) ?>
                        </strong>

                    </div>

                </div>

                <?php if ($selectedAttempt['attempt_status'] === 'in_progress'): ?>

                    <div class="section-note">

                        <i class="fas fa-info-circle"></i>

                        This student has not submitted this attempt.
                        Answers can be inspected, but the attempt cannot
                        be marked until it is submitted.

                    </div>

                <?php else: ?>

                    <div class="section-note">

                        <i class="fas fa-info-circle"></i>

                        Review the student's answers below. Objective
                        questions are automatically marked using the
                        correct options saved by the lecturer.

                        Written answers, where present, can be awarded
                        marks manually.

                    </div>

                <?php endif; ?>

                <?php if (empty($attemptQuestions)): ?>

                    <div class="empty-state">

                        <i class="fas fa-circle-exclamation"></i>

                        <h3>No Questions Found</h3>

                        <p>
                            No questions were found for this CAT attempt.
                        </p>

                    </div>

                <?php else: ?>

                    <form method="POST">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($csrfToken) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="mark_attempt"
                        >

                        <input
                            type="hidden"
                            name="cat_id"
                            value="<?= (int)$selectedCatId ?>"
                        >

                        <input
                            type="hidden"
                            name="attempt_id"
                            value="<?= (int)$selectedAttemptId ?>"
                        >

                        <?php foreach ($attemptQuestions as $index => $question): ?>

                            <?php

                            $questionId = (int)$question['question_id'];

                            $questionOptions = $optionsByQuestion[$questionId] ?? [];

                            $hasAnswer = $question['answer_id'] !== null;

                            $isWrittenAnswer =
                                $hasAnswer &&
                                $question['selected_option_id'] === null &&
                                trim((string)($question['answer_text'] ?? '')) !== '';

                            ?>

                            <div class="question-card">

                                <div class="question-top">

                                    <span class="question-number">

                                        QUESTION <?= $index + 1 ?>

                                    </span>

                                    <span class="question-marks">

                                        <?= number_format((float)$question['marks'], 2) ?>
                                        Marks

                                    </span>

                                </div>

                                <div class="question-text">

                                    <?= nl2br(e($question['question_text'])) ?>

                                </div>

                                <?php if ($question['question_type'] === 'multiple_choice' || $question['question_type'] === 'true_false'): ?>

                                    <?php foreach ($questionOptions as $optionIndex => $option): ?>

                                        <?php

                                        $isSelected =
                                            $hasAnswer &&
                                            (int)$question['selected_option_id'] === (int)$option['id'];

                                        $isCorrect = (int)$option['is_correct'] === 1;

                                        $optionClass = 'option';

                                        if ($isSelected) {
                                            $optionClass .= ' selected';
                                        }

                                        if ($isCorrect) {
                                            $optionClass .= ' correct';
                                        }

                                        ?>

                                        <div class="<?= e($optionClass) ?>">

                                            <span class="option-label">

                                                <?= chr(65 + $optionIndex) ?>.

                                            </span>

                                            <?= e($option['option_text']) ?>

                                            <?php if ($isSelected): ?>

                                                <span class="badge badge-progress">
                                                    Student's Answer
                                                </span>

                                            <?php endif; ?>

                                            <?php if ($isCorrect): ?>

                                                <span class="badge badge-correct">
                                                    Correct Answer
                                                </span>

                                            <?php endif; ?>

                                        </div>

                                    <?php endforeach; ?>

                                    <div class="answer-box">

                                        <strong>Student's response:</strong>

                                        <?php if ($hasAnswer && $question['selected_option_text'] !== null): ?>

                                            <?= e($question['selected_option_text']) ?>

                                        <?php else: ?>

                                            <span class="sub-text">
                                                No answer submitted.
                                            </span>

                                        <?php endif; ?>

                                        <br><br>

                                        <strong>Marks awarded:</strong>

                                        <?= $question['marks_awarded'] !== null
                                            ? number_format((float)$question['marks_awarded'], 2)
                                            : 'Not calculated' ?>

                                        <?php if ($question['is_correct'] !== null): ?>

                                            <br><br>

                                            <?php if ((int)$question['is_correct'] === 1): ?>

                                                <span class="badge badge-correct">
                                                    Correct
                                                </span>

                                            <?php else: ?>

                                                <span class="badge badge-incorrect">
                                                    Incorrect
                                                </span>

                                            <?php endif; ?>

                                        <?php endif; ?>

                                    </div>

                                <?php else: ?>

                                    <div class="answer-box">

                                        <strong>Student's written answer:</strong>

                                        <p>
                                            <?= $hasAnswer
                                                ? nl2br(e($question['answer_text']))
                                                : 'No answer submitted.' ?>
                                        </p>

                                    </div>

                                <?php endif; ?>

                                <?php if ($isWrittenAnswer && $selectedAttempt['attempt_status'] !== 'in_progress'): ?>

                                    <div class="mark-field">

                                        <label>
                                            Award Marks (Maximum
                                            <?= number_format((float)$question['marks'], 2) ?>)
                                        </label>

                                        <input
                                            type="number"
                                            name="marks[<?= (int)$question['answer_id'] ?>]"
                                            min="0"
                                            max="<?= e($question['marks']) ?>"
                                            step="0.01"
                                            value="<?= e($question['marks_awarded'] ?? 0) ?>"
                                        >

                                    </div>

                                <?php endif; ?>

                            </div>

                        <?php endforeach; ?>

                        <?php if ($selectedAttempt['attempt_status'] !== 'in_progress'): ?>

                            <div class="action-row">

                                <button
                                    type="submit"
                                    class="btn btn-primary"
                                    onclick="return confirm('Save the marks for this CAT attempt?');"
                                >

                                    <i class="fas fa-check-circle"></i>

                                    <?= $selectedAttempt['attempt_status'] === 'marked'
                                        ? 'Update Marks'
                                        : 'Save Marks and Mark Attempt' ?>

                                </button>

                                <a
                                    href="?cat_id=<?= (int)$selectedCatId ?>"
                                    class="btn btn-outline"
                                >

                                    Cancel

                                </a>

                            </div>

                        <?php endif; ?>

                    </form>

                <?php endif; ?>

            </div>

        <?php elseif ($selectedAttemptId > 0): ?>

            <div class="alert alert-error">

                The selected student attempt could not be found.

            </div>

        <?php endif; ?>

    <?php endif; ?>

</div>

</body>
</html>
