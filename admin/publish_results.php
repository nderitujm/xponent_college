
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$message = '';
$messageType = '';

// Publish examination results
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !is_string($sessionToken) ||
        !hash_equals($sessionToken, $submittedToken)
    ) {
        $message = 'Invalid security token. Please refresh the page.';
        $messageType = 'error';

    } else {

        $examId = filter_input(
            INPUT_POST,
            'exam_id',
            FILTER_VALIDATE_INT
        );

        if (!$examId) {
            $message = 'Invalid examination selected.';
            $messageType = 'error';

        } else {

            try {
                $pdo->beginTransaction();

                // Lock examination while publishing
                $examStmt = $pdo->prepare("
                    SELECT id, exam_title, status
                    FROM examinations
                    WHERE id = ?
                    FOR UPDATE
                ");

                $examStmt->execute([$examId]);
                $exam = $examStmt->fetch();

                if (!$exam) {
                    throw new Exception('Examination not found.');
                }

                if ($exam['status'] === 'published') {
                    throw new Exception(
                        'These results have already been published.'
                    );
                }

                // Count registered students and students with marks
                $countStmt = $pdo->prepare("
                    SELECT
                        COUNT(*) AS total_registered,
                        SUM(
                            CASE
                                WHEN r.id IS NOT NULL THEN 1
                                ELSE 0
                            END
                        ) AS marked_students
                    FROM exam_registrations er
                    LEFT JOIN exam_results r
                        ON r.registration_id = er.id
                    WHERE er.examination_id = ?
                      AND er.registration_status = 'registered'
                ");

                $countStmt->execute([$examId]);
                $counts = $countStmt->fetch();

                $totalRegistered = (int)$counts['total_registered'];
                $markedStudents = (int)$counts['marked_students'];

                if ($totalRegistered === 0) {
                    throw new Exception(
                        'No students are registered for this examination.'
                    );
                }

                if ($markedStudents !== $totalRegistered) {
                    $missing = $totalRegistered - $markedStudents;

                    throw new Exception(
                        $missing . ' registered student(s) still have no marks. Enter all marks before publishing.'
                    );
                }

                // Publish results
                $publishStmt = $pdo->prepare("
                    UPDATE examinations
                    SET status = 'published'
                    WHERE id = ?
                ");

                $publishStmt->execute([$examId]);

                $pdo->commit();

                $message = 'Results for "' . $exam['exam_title'] .
                    '" have been published successfully.';
                $messageType = 'success';

            } catch (Exception $ex) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $message = $ex->getMessage();
                $messageType = 'error';
            }
        }
    }
}

// Load examinations
$examinations = $pdo->query("
    SELECT
        ex.id,
        ex.exam_title,
        ex.exam_type,
        ex.academic_year,
        ex.semester,
        ex.status,
        c.course_name
    FROM examinations ex
    INNER JOIN courses c ON c.id = ex.course_id
    ORDER BY ex.created_at DESC
")->fetchAll();

// Selected examination
$selectedExamId = filter_input(
    INPUT_GET,
    'exam_id',
    FILTER_VALIDATE_INT
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedExamId = filter_input(
        INPUT_POST,
        'exam_id',
        FILTER_VALIDATE_INT
    );
}

$selectedExam = null;
$results = [];

$totalRegistered = 0;
$totalMarked = 0;
$totalMissing = 0;

if ($selectedExamId) {

    $examStmt = $pdo->prepare("
        SELECT
            ex.*,
            c.course_name
        FROM examinations ex
        INNER JOIN courses c ON c.id = ex.course_id
        WHERE ex.id = ?
    ");

    $examStmt->execute([$selectedExamId]);
    $selectedExam = $examStmt->fetch();

    if ($selectedExam) {

        $resultsStmt = $pdo->prepare("
            SELECT
                er.id AS registration_id,
                sp.admission_number,
                u.full_name,
                r.marks_obtained,
                r.grade,
                r.remarks,
                ex.max_marks,
                CASE
                    WHEN r.id IS NULL THEN 'Missing'
                    ELSE 'Entered'
                END AS marks_status
            FROM exam_registrations er
            INNER JOIN student_profiles sp
                ON sp.id = er.student_id
            INNER JOIN users u
                ON u.id = sp.user_id
            CROSS JOIN examinations ex
            LEFT JOIN exam_results r
                ON r.registration_id = er.id
            WHERE er.examination_id = ?
              AND er.registration_status = 'registered'
              AND ex.id = ?
            ORDER BY u.full_name
        ");

        $resultsStmt->execute([
            $selectedExamId,
            $selectedExamId
        ]);

        $results = $resultsStmt->fetchAll();

        foreach ($results as $result) {
            $totalRegistered++;

            if ($result['marks_status'] === 'Entered') {
                $totalMarked++;
            } else {
                $totalMissing++;
            }
        }
    }
}

$completionPercentage = $totalRegistered > 0
    ? round(($totalMarked / $totalRegistered) * 100)
    : 0;

$isPublished = $selectedExam &&
    $selectedExam['status'] === 'published';

$canPublish = $selectedExam &&
    !$isPublished &&
    $totalRegistered > 0 &&
    $totalMissing === 0;
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Publish Examination Results | Xponent Global</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>
        :root {
            --publish-navy: #10243a;
            --publish-navy-light: #1b3b5c;
            --publish-gold: #c49a3a;
            --publish-gold-dark: #a77c20;
            --publish-bg: #f4f6f9;
            --publish-text: #263445;
            --publish-muted: #748094;
            --publish-border: #e4e9f0;
            --publish-green: #16834a;
            --publish-red: #c0392b;
        }

        * {
            box-sizing: border-box;
        }

        body {
            background: var(--publish-bg);
            color: var(--publish-text);
        }

        .publish-container {
            width: 100%;
            max-width: 1350px;
            margin: 30px auto;
            padding: 0 25px 40px;
        }

        /* Header */

        .page-header {
            background: linear-gradient(
                120deg,
                var(--publish-navy),
                var(--publish-navy-light)
            );
            color: #fff;
            padding: 30px;
            border-radius: 13px;
            margin-bottom: 25px;
            position: relative;
            overflow: hidden;
            box-shadow: 0 5px 18px rgba(16, 36, 58, 0.12);
        }

        .page-header::after {
            content: "";
            position: absolute;
            width: 220px;
            height: 220px;
            border: 35px solid rgba(255,255,255,0.045);
            border-radius: 50%;
            right: -55px;
            top: -100px;
        }

        .header-top {
            position: relative;
            z-index: 1;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
        }

        .header-title h1 {
            margin: 0 0 8px;
            font-size: 27px;
            color: #fff;
            font-weight: 750;
        }

        .header-title p {
            margin: 0;
            color: #d3dce8;
            font-size: 14px;
        }

        .back-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            background: rgba(255,255,255,0.1);
            color: #fff;
            padding: 11px 16px;
            border-radius: 7px;
            border: 1px solid rgba(255,255,255,0.18);
            font-size: 13px;
            font-weight: 600;
            transition: 0.2s;
        }

        .back-link:hover {
            background: var(--publish-gold);
            color: #fff;
        }

        .header-accent {
            width: 55px;
            height: 4px;
            background: var(--publish-gold);
            border-radius: 10px;
            margin-top: 18px;
        }

        /* General cards */

        .publish-card {
            background: #fff;
            padding: 26px;
            border-radius: 12px;
            border: 1px solid var(--publish-border);
            box-shadow: 0 3px 13px rgba(16,36,58,0.045);
            margin-bottom: 24px;
        }

        .section-heading {
            margin: 0 0 8px;
            color: var(--publish-navy);
            font-size: 19px;
            font-weight: 750;
        }

        .section-description {
            color: var(--publish-muted);
            font-size: 13px;
            margin: 0 0 22px;
            line-height: 1.6;
        }

        /* Alerts */

        .message {
            padding: 15px 18px;
            border-radius: 8px;
            margin-bottom: 22px;
            display: flex;
            align-items: flex-start;
            gap: 11px;
            line-height: 1.5;
            font-size: 14px;
            border: 1px solid transparent;
        }

        .message.success {
            background: #e9f7ef;
            color: #176b3b;
            border-color: #c5e9d2;
        }

        .message.error {
            background: #fff0ef;
            color: #a52a21;
            border-color: #f4ceca;
        }

        .message-icon {
            font-size: 18px;
            font-weight: bold;
        }

        /* Examination selection */

        .selection-form {
            display: flex;
            align-items: flex-end;
            gap: 15px;
            flex-wrap: wrap;
        }

        .form-group {
            flex: 1;
            min-width: 260px;
        }

        .form-group label {
            display: block;
            margin-bottom: 9px;
            font-size: 13px;
            font-weight: 700;
            color: var(--publish-navy);
        }

        .form-group select {
            width: 100%;
            padding: 13px 14px;
            border: 1px solid #d7dee8;
            border-radius: 7px;
            background: #fff;
            color: var(--publish-text);
            font-size: 14px;
            outline: none;
            transition: 0.2s;
        }

        .form-group select:focus {
            border-color: var(--publish-gold);
            box-shadow: 0 0 0 3px rgba(196,154,58,0.12);
        }

        .btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            padding: 13px 21px;
            border: none;
            border-radius: 7px;
            cursor: pointer;
            font-size: 13px;
            font-weight: 700;
            text-decoration: none;
            transition: 0.2s;
        }

        .btn-gold {
            background: var(--publish-gold);
            color: #fff;
        }

        .btn-gold:hover {
            background: var(--publish-gold-dark);
            transform: translateY(-1px);
        }

        .btn-publish {
            background: var(--publish-green);
            color: #fff;
            padding: 15px 24px;
            font-size: 14px;
        }

        .btn-publish:hover {
            background: #106b3c;
            transform: translateY(-1px);
        }

        /* Examination details */

        .exam-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            flex-wrap: wrap;
            padding-bottom: 20px;
            border-bottom: 1px solid var(--publish-border);
            margin-bottom: 20px;
        }

        .exam-heading h2 {
            color: var(--publish-navy);
            margin: 0 0 7px;
            font-size: 22px;
        }

        .exam-heading p {
            margin: 0;
            color: var(--publish-muted);
            font-size: 13px;
        }

        .exam-status {
            display: inline-flex;
            align-items: center;
            padding: 8px 13px;
            border-radius: 30px;
            background: #fff5dc;
            color: #946b16;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        .exam-status.published {
            background: #e7f6ed;
            color: #167443;
        }

        .exam-details {
            display: grid;
            grid-template-columns: repeat(5, minmax(130px, 1fr));
            gap: 14px;
        }

        .detail-item {
            background: #f7f9fc;
            border: 1px solid #edf0f4;
            padding: 15px;
            border-radius: 8px;
            min-width: 0;
        }

        .detail-label {
            display: block;
            color: var(--publish-muted);
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 700;
            margin-bottom: 7px;
        }

        .detail-value {
            color: var(--publish-navy);
            font-size: 14px;
            font-weight: 750;
            overflow-wrap: anywhere;
        }

        /* Statistics */

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
            margin: 25px 0;
        }

        .summary-box {
            background: #fff;
            border: 1px solid var(--publish-border);
            border-radius: 10px;
            padding: 19px;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .summary-icon {
            width: 46px;
            height: 46px;
            border-radius: 10px;
            display: flex;
            justify-content: center;
            align-items: center;
            font-size: 21px;
            flex-shrink: 0;
        }

        .summary-icon.blue {
            background: #eaf1fa;
            color: #285c96;
        }

        .summary-icon.green {
            background: #e7f6ed;
            color: #16834a;
        }

        .summary-icon.red {
            background: #fff0ee;
            color: #c0392b;
        }

        .summary-box h3 {
            margin: 0 0 4px;
            color: var(--publish-navy);
            font-size: 25px;
            line-height: 1.2;
        }

        .summary-box p {
            margin: 0;
            color: var(--publish-muted);
            font-size: 12px;
            font-weight: 600;
        }

        /* Progress */

        .progress-section {
            background: #f8fafc;
            padding: 19px;
            border: 1px solid var(--publish-border);
            border-radius: 9px;
            margin-bottom: 27px;
        }

        .progress-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 12px;
        }

        .progress-top strong {
            color: var(--publish-navy);
            font-size: 13px;
        }

        .progress-value {
            color: var(--publish-green);
            font-size: 13px;
            font-weight: 800;
        }

        .progress-track {
            height: 10px;
            background: #e6eaf0;
            border-radius: 20px;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            width: <?= (int)$completionPercentage ?>%;
            background: linear-gradient(90deg, #1c8c54, #49b879);
            border-radius: 20px;
            transition: width 0.4s ease;
        }

        .progress-note {
            margin: 10px 0 0;
            color: var(--publish-muted);
            font-size: 12px;
        }

        /* Table */

        .table-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 15px;
        }

        .table-heading h3 {
            margin: 0;
            color: var(--publish-navy);
            font-size: 17px;
        }

        .record-count {
            color: var(--publish-muted);
            font-size: 12px;
            font-weight: 600;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--publish-border);
            border-radius: 9px;
        }

        .results-table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
            background: #fff;
        }

        .results-table th {
            background: var(--publish-navy);
            color: #fff;
            padding: 15px 13px;
            text-align: left;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.45px;
            white-space: nowrap;
            border: none;
        }

        .results-table td {
            padding: 14px 13px;
            border-bottom: 1px solid #edf0f4;
            color: #465467;
            font-size: 13px;
            vertical-align: middle;
        }

        .results-table tbody tr:last-child td {
            border-bottom: none;
        }

        .results-table tbody tr:hover {
            background: #f8fafc;
        }

        .student-name {
            color: var(--publish-navy);
            font-weight: 700;
        }

        .admission-number {
            color: #53657c;
            font-weight: 650;
            white-space: nowrap;
        }

        .marks-value {
            color: var(--publish-navy);
            font-weight: 750;
        }

        .grade-value {
            display: inline-block;
            min-width: 32px;
            text-align: center;
            padding: 5px 9px;
            border-radius: 5px;
            background: #edf2f8;
            color: var(--publish-navy);
            font-weight: 800;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
        }

        .status-entered {
            background: #e8f6ee;
            color: #177443;
        }

        .status-missing {
            background: #fff0ee;
            color: #b52d24;
        }

        .empty-state {
            text-align: center;
            padding: 35px 15px !important;
            color: var(--publish-muted) !important;
        }

        /* Publishing panel */

        .publish-panel {
            margin-top: 25px;
            padding: 22px;
            border: 1px solid #dcece3;
            border-radius: 10px;
            background: #f4fbf6;
        }

        .publish-panel.warning {
            background: #fff8ec;
            border-color: #f0dfbd;
        }

        .publish-panel.already-published {
            background: #eef8f1;
            border-color: #cce8d5;
        }

        .publish-panel h3 {
            margin: 0 0 8px;
            color: var(--publish-navy);
            font-size: 16px;
        }

        .publish-panel p {
            color: #637184;
            font-size: 13px;
            line-height: 1.65;
            margin: 0 0 16px;
        }

        .publish-panel strong {
            color: var(--publish-navy);
        }

        .publish-confirm-form {
            margin-top: 18px;
        }

        .publish-footer {
            border-top: 1px solid var(--publish-border);
            margin-top: 25px;
            padding-top: 18px;
            color: var(--publish-muted);
            font-size: 12px;
            line-height: 1.6;
        }

        /* Responsive */

        @media (max-width: 950px) {
            .exam-details {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 700px) {
            .publish-container {
                padding: 0 13px 30px;
                margin-top: 15px;
            }

            .page-header {
                padding: 23px 19px;
            }

            .header-title h1 {
                font-size: 21px;
            }

            .publish-card {
                padding: 19px 15px;
            }

            .exam-details {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .summary-grid {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .selection-form {
                align-items: stretch;
            }

            .form-group {
                min-width: 100%;
            }

            .selection-form .btn {
                width: 100%;
            }

            .exam-heading h2 {
                font-size: 19px;
            }
        }

        @media (max-width: 420px) {
            .exam-details {
                grid-template-columns: 1fr;
            }

            .header-top {
                align-items: flex-start;
            }

            .back-link {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="publish-container">

    <!-- PAGE HEADER -->
    <div class="page-header">

        <div class="header-top">

            <div class="header-title">
                <h1>Examination Results Publishing</h1>

                <p>
                    Review examination marks, verify completion and publish
                    official student results.
                </p>

                <div class="header-accent"></div>
            </div>

            <a href="dashboard.php" class="back-link">
                &larr; Admin Dashboard
            </a>

        </div>

    </div>

    <!-- ALERT MESSAGE -->
    <?php if ($message): ?>

        <div class="message <?= e($messageType) ?>">

            <span class="message-icon">
                <?= $messageType === 'success' ? '&#10003;' : '&#9888;' ?>
            </span>

            <span><?= e($message) ?></span>

        </div>

    <?php endif; ?>


    <!-- EXAMINATION SELECTION -->
    <div class="publish-card">

        <h2 class="section-heading">
            Select Examination
        </h2>

        <p class="section-description">
            Choose an examination below to review the marks entered for
            registered students.
        </p>

        <form method="GET" class="selection-form">

            <div class="form-group">

                <label for="exam_id">
                    Examination
                </label>

                <select name="exam_id" id="exam_id" required>

                    <option value="">
                        -- Select Examination --
                    </option>

                    <?php foreach ($examinations as $exam): ?>

                        <option
                            value="<?= (int)$exam['id'] ?>"
                            <?= $selectedExamId == $exam['id'] ? 'selected' : '' ?>
                        >
                            <?= e($exam['exam_title']) ?>
                            -
                            <?= e($exam['course_name']) ?>
                            (<?= e($exam['academic_year']) ?>)
                            [<?= e($exam['status']) ?>]
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <button type="submit" class="btn btn-gold">
                <span>&#128269;</span>
                Review Results
            </button>

        </form>

    </div>


    <!-- SELECTED EXAMINATION -->
    <?php if ($selectedExam): ?>

        <div class="publish-card">

            <!-- EXAMINATION HEADING -->
            <div class="exam-heading">

                <div>
                    <h2><?= e($selectedExam['exam_title']) ?></h2>

                    <p>
                        Examination results review and publication
                    </p>
                </div>

                <span class="exam-status <?= $isPublished ? 'published' : '' ?>">

                    <?= $isPublished ? 'Published' : 'Awaiting Publication' ?>

                </span>

            </div>


            <!-- EXAMINATION DETAILS -->
            <div class="exam-details">

                <div class="detail-item">

                    <span class="detail-label">Course</span>

                    <span class="detail-value">
                        <?= e($selectedExam['course_name']) ?>
                    </span>

                </div>

                <div class="detail-item">

                    <span class="detail-label">Exam Type</span>

                    <span class="detail-value">
                        <?= e($selectedExam['exam_type']) ?>
                    </span>

                </div>

                <div class="detail-item">

                    <span class="detail-label">Academic Year</span>

                    <span class="detail-value">
                        <?= e($selectedExam['academic_year']) ?>
                    </span>

                </div>

                <div class="detail-item">

                    <span class="detail-label">Semester</span>

                    <span class="detail-value">
                        <?= e($selectedExam['semester']) ?>
                    </span>

                </div>

                <div class="detail-item">

                    <span class="detail-label">Maximum Marks</span>

                    <span class="detail-value">
                        <?= e($selectedExam['max_marks']) ?>
                    </span>

                </div>

            </div>


            <!-- SUMMARY STATISTICS -->
            <div class="summary-grid">

                <div class="summary-box">

                    <div class="summary-icon blue">
                        &#128101;
                    </div>

                    <div>
                        <h3><?= $totalRegistered ?></h3>
                        <p>Registered Students</p>
                    </div>

                </div>

                <div class="summary-box">

                    <div class="summary-icon green">
                        &#10003;
                    </div>

                    <div>
                        <h3><?= $totalMarked ?></h3>
                        <p>Marks Entered</p>
                    </div>

                </div>

                <div class="summary-box">

                    <div class="summary-icon red">
                        &#9888;
                    </div>

                    <div>
                        <h3><?= $totalMissing ?></h3>
                        <p>Missing Marks</p>
                    </div>

                </div>

            </div>


            <!-- COMPLETION PROGRESS -->
            <div class="progress-section">

                <div class="progress-top">

                    <strong>Marks Entry Completion</strong>

                    <span class="progress-value">
                        <?= $completionPercentage ?>%
                    </span>

                </div>

                <div
                    class="progress-track"
                    role="progressbar"
                    aria-valuenow="<?= $completionPercentage ?>"
                    aria-valuemin="0"
                    aria-valuemax="100"
                >

                    <div class="progress-fill"></div>

                </div>

                <p class="progress-note">
                    <?= $totalMarked ?> out of <?= $totalRegistered ?>
                    registered students have marks entered.
                </p>

            </div>


            <!-- STUDENT RESULTS TABLE -->
            <div class="table-heading">

                <h3>Student Results Review</h3>

                <span class="record-count">
                    <?= $totalRegistered ?> student record(s)
                </span>

            </div>

            <div class="table-wrapper">

                <table class="results-table">

                    <thead>

                        <tr>
                            <th>#</th>
                            <th>Admission Number</th>
                            <th>Student Name</th>
                            <th>Marks</th>
                            <th>Percentage</th>
                            <th>Grade</th>
                            <th>Remarks</th>
                            <th>Status</th>
                        </tr>

                    </thead>

                    <tbody>

                    <?php if (empty($results)): ?>

                        <tr>
                            <td colspan="8" class="empty-state">
                                No registered students found for this examination.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($results as $index => $result): ?>

                            <?php

                            $percentage = null;

                            if (
                                $result['marks_obtained'] !== null &&
                                (float)$result['max_marks'] > 0
                            ) {
                                $percentage =
                                    (
                                        (float)$result['marks_obtained'] /
                                        (float)$result['max_marks']
                                    ) * 100;
                            }

                            ?>

                            <tr>

                                <td>
                                    <?= $index + 1 ?>
                                </td>

                                <td class="admission-number">
                                    <?= e($result['admission_number']) ?>
                                </td>

                                <td class="student-name">
                                    <?= e($result['full_name']) ?>
                                </td>

                                <td class="marks-value">

                                    <?= $result['marks_obtained'] !== null
                                        ? e($result['marks_obtained'])
                                        : '-' ?>

                                </td>

                                <td>

                                    <?= $percentage !== null
                                        ? number_format($percentage, 2) . '%'
                                        : '-' ?>

                                </td>

                                <td>

                                    <?php if ($result['grade'] !== null && $result['grade'] !== ''): ?>

                                        <span class="grade-value">
                                            <?= e($result['grade']) ?>
                                        </span>

                                    <?php else: ?>

                                        -

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= e($result['remarks'] ?? '-') ?>
                                </td>

                                <td>

                                    <?php if ($result['marks_status'] === 'Entered'): ?>

                                        <span class="status-badge status-entered">
                                            &#10003; Marks Entered
                                        </span>

                                    <?php else: ?>

                                        <span class="status-badge status-missing">
                                            &#9888; Missing Marks
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>


            <!-- PUBLICATION SECTION -->

            <?php if ($isPublished): ?>

                <div class="publish-panel already-published">

                    <h3>
                        &#10003; Results Already Published
                    </h3>

                    <p>
                        These examination results have already been published.
                        They are no longer awaiting publication.
                    </p>

                </div>

            <?php elseif ($canPublish): ?>

                <div class="publish-panel">

                    <h3>
                        Ready for Publication
                    </h3>

                    <p>
                        All registered students have marks entered.
                        You can now publish the examination results.
                    </p>

                    <p>
                        <strong>Important:</strong>
                        Publishing makes the results available through the
                        student portal and prevents further mark editing.
                    </p>

                    <form
                        method="POST"
                        class="publish-confirm-form"
                        onsubmit="return confirm('Are you sure you want to publish these examination results? This will make the results available to students and lock further mark editing.');"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($_SESSION['csrf_token']) ?>"
                        >

                        <input
                            type="hidden"
                            name="exam_id"
                            value="<?= (int)$selectedExam['id'] ?>"
                        >

                        <button type="submit" class="btn btn-publish">

                            <span>&#128274;</span>

                            Publish Examination Results

                        </button>

                    </form>

                </div>

            <?php else: ?>

                <div class="publish-panel warning">

                    <h3>
                        &#9888; Publication Not Available
                    </h3>

                    <?php if ($totalRegistered === 0): ?>

                        <p>
                            No students are currently registered for this
                            examination. Results cannot be published.
                        </p>

                    <?php else: ?>

                        <p>
                            <strong><?= $totalMissing ?></strong>
                            registered student(s) still have no marks entered.
                            Complete the marks entry before publishing.
                        </p>

                    <?php endif; ?>

                </div>

            <?php endif; ?>


            <div class="publish-footer">

                <strong>Xponent Global Technical Training College</strong><br>

                Examination Results Management System.
                Ensure all marks have been reviewed before publication.

            </div>

        </div>

    <?php endif; ?>

</div>

</body>
</html>
