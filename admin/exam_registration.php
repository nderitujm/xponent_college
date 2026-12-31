
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Selected examination
$examId = filter_input(INPUT_GET, 'exam_id', FILTER_VALIDATE_INT);

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';
    $postExamId = filter_input(INPUT_POST, 'exam_id', FILTER_VALIDATE_INT);
    $action = $_POST['action'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {
        $error = 'Invalid security token. Refresh the page and try again.';

    } elseif (!$postExamId) {
        $error = 'Please select a valid examination.';

    } else {

        try {
            // Only draft or open examinations can receive registrations
            $examStmt = $pdo->prepare("
                SELECT id, course_id, academic_year, semester, status
                FROM examinations
                WHERE id = ?
                  AND status IN ('draft', 'open')
            ");

            $examStmt->execute([$postExamId]);
            $exam = $examStmt->fetch();

            if (!$exam) {

                $error = 'Examination not found or registration is closed.';

            } else {

                if ($action === 'register_one') {

                    $studentId = filter_var(
                        $_POST['student_id'] ?? '',
                        FILTER_VALIDATE_INT
                    );

                    if (!$studentId) {

                        $error = 'Please select a student.';

                    } else {

                        // Confirm that the student is eligible
                        $eligibility = $pdo->prepare("
                            SELECT sp.id
                            FROM student_profiles sp

                            INNER JOIN enrolments en
                                ON en.student_id = sp.id

                            WHERE sp.id = ?
                              AND en.course_id = ?
                              AND en.academic_year = ?
                              AND en.enrolment_status = 'active'
                              AND (
                                  ? = 'Full Course'
                                  OR en.semester = ?
                              )
                            LIMIT 1
                        ");

                        $eligibility->execute([
                            $studentId,
                            $exam['course_id'],
                            $exam['academic_year'],
                            $exam['semester'],
                            $exam['semester']
                        ]);

                        if (!$eligibility->fetch()) {

                            $error = 'This student is not eligible for the selected examination.';

                        } else {

                            $insert = $pdo->prepare("
                                INSERT IGNORE INTO exam_registrations
                                    (examination_id, student_id)
                                VALUES (?, ?)
                            ");

                            $insert->execute([
                                $postExamId,
                                $studentId
                            ]);

                            if ($insert->rowCount() > 0) {
                                $message = 'Student registered successfully.';
                            } else {
                                $message = 'This student is already registered for the examination.';
                            }
                        }
                    }

                } elseif ($action === 'register_all') {

                    // Register all eligible active students
                    $insertAll = $pdo->prepare("
                        INSERT IGNORE INTO exam_registrations
                            (examination_id, student_id)

                        SELECT ?, sp.id

                        FROM student_profiles sp

                        INNER JOIN enrolments en
                            ON en.student_id = sp.id

                        WHERE en.course_id = ?
                          AND en.academic_year = ?
                          AND en.enrolment_status = 'active'
                          AND (
                              ? = 'Full Course'
                              OR en.semester = ?
                          )
                    ");

                    $insertAll->execute([
                        $postExamId,
                        $exam['course_id'],
                        $exam['academic_year'],
                        $exam['semester'],
                        $exam['semester']
                    ]);

                    $registeredCount = $insertAll->rowCount();

                    $message = $registeredCount .
                        ' student(s) registered successfully. Existing registrations were skipped.';

                } else {

                    $error = 'Invalid registration action.';
                }
            }

        } catch (PDOException $ex) {

            error_log('Exam registration error: ' . $ex->getMessage());
            $error = 'An error occurred while processing registrations.';
        }
    }

    $examId = $postExamId;
}

// Load examinations
$examsStmt = $pdo->query("
    SELECT
        ex.id,
        ex.exam_title,
        ex.exam_type,
        ex.academic_year,
        ex.semester,
        ex.status,
        c.course_name

    FROM examinations ex

    INNER JOIN courses c
        ON ex.course_id = c.id

    WHERE ex.status IN ('draft', 'open')

    ORDER BY ex.id DESC
");

$examinations = $examsStmt->fetchAll();

// Load selected examination
$selectedExam = null;
$eligibleStudents = [];
$registrations = [];

if ($examId) {

    $selectedStmt = $pdo->prepare("
        SELECT
            ex.*,
            c.course_name

        FROM examinations ex

        INNER JOIN courses c
            ON ex.course_id = c.id

        WHERE ex.id = ?
          AND ex.status IN ('draft', 'open')
    ");

    $selectedStmt->execute([$examId]);
    $selectedExam = $selectedStmt->fetch();

    if ($selectedExam) {

        // Find eligible students
        $eligibleStmt = $pdo->prepare("
            SELECT DISTINCT
                sp.id,
                sp.admission_number,
                u.full_name

            FROM student_profiles sp

            INNER JOIN users u
                ON sp.user_id = u.id

            INNER JOIN enrolments en
                ON en.student_id = sp.id

            WHERE en.course_id = ?
              AND en.academic_year = ?
              AND en.enrolment_status = 'active'
              AND (
                  ? = 'Full Course'
                  OR en.semester = ?
              )

            ORDER BY u.full_name
        ");

        $eligibleStmt->execute([
            $selectedExam['course_id'],
            $selectedExam['academic_year'],
            $selectedExam['semester'],
            $selectedExam['semester']
        ]);

        $eligibleStudents = $eligibleStmt->fetchAll();

        // Load existing registrations
        $registrationStmt = $pdo->prepare("
            SELECT
                er.id,
                er.registration_status,
                er.registered_at,
                sp.admission_number,
                u.full_name

            FROM exam_registrations er

            INNER JOIN student_profiles sp
                ON er.student_id = sp.id

            INNER JOIN users u
                ON sp.user_id = u.id

            WHERE er.examination_id = ?

            ORDER BY u.full_name
        ");

        $registrationStmt->execute([$examId]);
        $registrations = $registrationStmt->fetchAll();
    }
}

// Registration statistics
$eligibleCount = count($eligibleStudents);
$registeredCount = count($registrations);
$pendingCount = max(0, $eligibleCount - $registeredCount);

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Examination Registration | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>
        :root {
            --reg-navy: #142b4a;
            --reg-navy-light: #203f65;
            --reg-gold: #d6a52b;
            --reg-bg: #f4f6fa;
            --reg-white: #ffffff;
            --reg-text: #29384a;
            --reg-muted: #718096;
            --reg-border: #e2e8f0;
            --reg-green: #16834a;
            --reg-red: #c0392b;
            --reg-shadow: 0 5px 20px rgba(20, 43, 74, 0.07);
        }

        * {
            box-sizing: border-box;
        }

        body {
            background: var(--reg-bg);
            color: var(--reg-text);
            font-family: Arial, Helvetica, sans-serif;
        }

        .exam-container {
            width: min(1400px, 95%);
            margin: 35px auto 55px;
        }

        /* HEADER */

        .reg-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 20px;
            padding: 27px 30px;
            margin-bottom: 25px;
            color: white;
            background: linear-gradient(
                120deg,
                var(--reg-navy),
                var(--reg-navy-light)
            );
            border-radius: 13px;
            box-shadow: var(--reg-shadow);
        }

        .reg-header-content {
            flex: 1;
        }

        .reg-eyebrow {
            display: block;
            color: var(--reg-gold);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
            margin-bottom: 9px;
        }

        .reg-header h1 {
            margin: 0 0 9px;
            color: white;
            font-size: clamp(23px, 3vw, 31px);
            font-weight: 800;
        }

        .reg-header p {
            margin: 0;
            color: #dce5ef;
            font-size: 14px;
            line-height: 1.6;
        }

        .dashboard-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 12px 18px;
            color: var(--reg-navy);
            background: var(--reg-gold);
            border-radius: 7px;
            font-size: 13px;
            font-weight: 800;
            text-decoration: none;
            transition: 0.2s ease;
            white-space: nowrap;
        }

        .dashboard-btn:hover {
            background: #edbd4b;
            transform: translateY(-2px);
        }

        /* ALERTS */

        .reg-alert {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 15px 18px;
            margin-bottom: 20px;
            border-radius: 8px;
            font-size: 14px;
            line-height: 1.5;
        }

        .reg-alert.success {
            color: #17633a;
            background: #e5f5eb;
            border: 1px solid #c5e8d1;
        }

        .reg-alert.error {
            color: #992e2e;
            background: #fff0f0;
            border: 1px solid #f0cccc;
        }

        .alert-icon {
            font-weight: 900;
            font-size: 17px;
        }

        /* PANELS */

        .panel {
            padding: 26px;
            margin-bottom: 24px;
            background: var(--reg-white);
            border: 1px solid var(--reg-border);
            border-radius: 12px;
            box-shadow: var(--reg-shadow);
        }

        .panel-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 15px;
            padding-bottom: 17px;
            margin-bottom: 22px;
            border-bottom: 1px solid var(--reg-border);
        }

        .panel-heading h2 {
            margin: 0 0 7px;
            color: var(--reg-navy);
            font-size: 19px;
            font-weight: 800;
        }

        .panel-heading p {
            margin: 0;
            color: var(--reg-muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .panel-tag {
            display: inline-block;
            padding: 7px 11px;
            color: var(--reg-navy);
            background: #f1f4f8;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        /* EXAM SELECTOR */

        .exam-selector {
            display: flex;
            align-items: flex-end;
            gap: 15px;
        }

        .form-group {
            flex: 1;
            min-width: 0;
        }

        .form-group label {
            display: block;
            margin-bottom: 8px;
            color: #34445a;
            font-size: 13px;
            font-weight: 700;
        }

        .form-group select {
            width: 100%;
            min-height: 46px;
            padding: 11px 13px;
            color: var(--reg-text);
            background: white;
            border: 1px solid #d5dce6;
            border-radius: 7px;
            font-size: 13px;
            outline: none;
            transition: 0.2s;
        }

        .form-group select:focus {
            border-color: var(--reg-gold);
            box-shadow: 0 0 0 3px rgba(214, 165, 43, 0.14);
        }

        /* BUTTONS */

        .btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            min-height: 43px;
            padding: 11px 17px;
            border: none;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 800;
            text-decoration: none;
            cursor: pointer;
            transition: 0.2s ease;
        }

        .btn-primary {
            background: var(--reg-navy);
            color: white;
        }

        .btn-primary:hover {
            background: var(--reg-navy-light);
            transform: translateY(-1px);
        }

        .btn-gold {
            background: var(--reg-gold);
            color: var(--reg-navy);
        }

        .btn-gold:hover {
            background: #edbd4b;
            transform: translateY(-1px);
        }

        .btn:focus-visible,
        .dashboard-btn:focus-visible {
            outline: 3px solid rgba(214, 165, 43, 0.5);
            outline-offset: 3px;
        }

        /* EXAM DETAILS */

        .exam-details-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
        }

        .detail-item {
            padding: 16px;
            background: #f7f9fc;
            border: 1px solid #e9edf3;
            border-radius: 8px;
            min-width: 0;
        }

        .detail-item small {
            display: block;
            margin-bottom: 8px;
            color: var(--reg-muted);
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
        }

        .detail-item strong {
            display: block;
            color: var(--reg-navy);
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        /* STATISTICS */

        .registration-stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 15px;
            margin-top: 20px;
        }

        .registration-stat {
            padding: 17px;
            background: #f7f9fc;
            border: 1px solid var(--reg-border);
            border-radius: 9px;
        }

        .registration-stat small {
            display: block;
            margin-bottom: 7px;
            color: var(--reg-muted);
            font-size: 12px;
            font-weight: 700;
        }

        .registration-stat strong {
            color: var(--reg-navy);
            font-size: 25px;
        }

        .registration-stat.registered strong {
            color: var(--reg-green);
        }

        .registration-stat.pending strong {
            color: #b17b17;
        }

        /* REGISTRATION ACTIONS */

        .registration-action {
            padding: 20px;
            background: #f8fafc;
            border: 1px solid var(--reg-border);
            border-radius: 9px;
            margin-bottom: 17px;
        }

        .registration-action h3 {
            margin: 0 0 8px;
            color: var(--reg-navy);
            font-size: 15px;
        }

        .registration-action p {
            margin: 0 0 16px;
            color: var(--reg-muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .registration-action form {
            margin: 0;
        }

        .registration-divider {
            display: flex;
            align-items: center;
            gap: 13px;
            margin: 21px 0;
            color: var(--reg-muted);
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .registration-divider::before,
        .registration-divider::after {
            content: "";
            height: 1px;
            flex: 1;
            background: var(--reg-border);
        }

        .single-registration-form {
            display: flex;
            align-items: flex-end;
            gap: 15px;
        }

        /* EMPTY STATES */

        .empty-notice {
            padding: 22px;
            color: #765a16;
            background: #fff9e9;
            border: 1px solid #f0dfad;
            border-radius: 8px;
            font-size: 13px;
            line-height: 1.7;
        }

        /* TABLE */

        .table-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 15px;
        }

        .table-top p {
            margin: 0;
            color: var(--reg-muted);
            font-size: 12px;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--reg-border);
            border-radius: 9px;
        }

        table {
            width: 100%;
            min-width: 750px;
            border-collapse: collapse;
            background: white;
        }

        th,
        td {
            padding: 14px 13px;
            text-align: left;
            border-bottom: 1px solid #edf0f4;
            font-size: 12px;
            vertical-align: middle;
        }

        th {
            color: white;
            background: var(--reg-navy);
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            white-space: nowrap;
        }

        tbody tr {
            transition: background 0.15s;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        td {
            color: #465568;
        }

        .student-name {
            color: var(--reg-navy);
            font-weight: 800;
        }

        .admission-number {
            font-weight: 700;
        }

        .registration-status {
            display: inline-flex;
            padding: 6px 10px;
            color: #17633a;
            background: #e5f5eb;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            text-transform: capitalize;
        }

        .empty {
            padding: 40px 20px;
            text-align: center;
        }

        .empty-icon {
            display: block;
            margin-bottom: 12px;
            font-size: 32px;
        }

        .empty strong {
            display: block;
            margin-bottom: 7px;
            color: var(--reg-navy);
            font-size: 15px;
        }

        .empty span {
            color: var(--reg-muted);
            font-size: 12px;
        }

        /* FOOTER */

        .reg-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            padding: 17px 3px;
            color: var(--reg-muted);
            font-size: 12px;
        }

        .reg-footer a {
            color: var(--reg-navy);
            font-weight: 800;
            text-decoration: none;
        }

        .reg-footer a:hover {
            color: #b58a32;
        }

        /* RESPONSIVE */

        @media (max-width: 950px) {
            .exam-details-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 650px) {
            .exam-container {
                width: 94%;
                margin: 20px auto 35px;
            }

            .reg-header {
                padding: 22px 19px;
                align-items: flex-start;
            }

            .dashboard-btn {
                width: 100%;
            }

            .panel {
                padding: 19px 15px;
            }

            .exam-selector,
            .single-registration-form {
                flex-direction: column;
                align-items: stretch;
            }

            .exam-selector .btn,
            .single-registration-form .btn {
                width: 100%;
            }

            .registration-stats {
                gap: 9px;
            }

            .registration-stat {
                padding: 12px 9px;
            }

            .registration-stat small {
                font-size: 10px;
            }

            .registration-stat strong {
                font-size: 21px;
            }

            .exam-details-grid {
                grid-template-columns: 1fr 1fr;
                gap: 9px;
            }

            .detail-item {
                padding: 12px;
            }

            .detail-item strong {
                font-size: 12px;
            }

            .reg-footer {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        @media (max-width: 380px) {
            .exam-details-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="exam-container">

    <!-- PAGE HEADER -->
    <header class="reg-header">

        <div class="reg-header-content">

            <span class="reg-eyebrow">
                XPONENT GLOBAL TECHNICAL TRAINING COLLEGE
            </span>

            <h1>Examination Registration</h1>

            <p>
                Manage student examination registrations and monitor eligible candidates.
            </p>

        </div>

        <a href="dashboard.php" class="dashboard-btn">
            &#8592; Admin Dashboard
        </a>

    </header>

    <!-- ALERTS -->
    <?php if ($message): ?>
        <div class="reg-alert success">
            <span class="alert-icon">&#10003;</span>
            <span><?= e($message) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="reg-alert error">
            <span class="alert-icon">&#9888;</span>
            <span><?= e($error) ?></span>
        </div>
    <?php endif; ?>

    <!-- EXAMINATION SELECTOR -->
    <section class="panel">

        <div class="panel-heading">
            <div>
                <h2>Select Examination</h2>
                <p>Choose an examination to manage its student registrations.</p>
            </div>

            <span class="panel-tag">
                <?= count($examinations) ?> AVAILABLE
            </span>
        </div>

        <?php if (empty($examinations)): ?>

            <div class="empty-notice">
                <strong>No examinations available.</strong><br>
                There are currently no draft or open examinations available for registration.
                Create an examination or change its status to make it available here.
            </div>

        <?php else: ?>

            <form method="GET" class="exam-selector">

                <div class="form-group">

                    <label for="exam_id">Choose Examination</label>

                    <select name="exam_id" id="exam_id" required>

                        <option value="">-- Select Examination --</option>

                        <?php foreach ($examinations as $exam): ?>

                            <option
                                value="<?= (int)$exam['id'] ?>"
                                <?= $examId == $exam['id'] ? 'selected' : '' ?>
                            >
                                <?= e($exam['exam_title']) ?>
                                |
                                <?= e($exam['course_name']) ?>
                                |
                                <?= e($exam['academic_year']) ?>
                                |
                                <?= e($exam['semester']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <button type="submit" class="btn btn-primary">
                    Load Examination &#8594;
                </button>

            </form>

        <?php endif; ?>

    </section>

    <?php if ($examId && !$selectedExam): ?>

        <div class="reg-alert error">
            <span class="alert-icon">&#9888;</span>
            <span>
                The selected examination could not be found or is no longer open for registration.
                Please select another examination.
            </span>
        </div>

    <?php endif; ?>

    <?php if ($selectedExam): ?>

        <!-- EXAMINATION DETAILS -->
        <section class="panel">

            <div class="panel-heading">

                <div>
                    <h2>Examination Details</h2>
                    <p>Information about the selected examination.</p>
                </div>

                <span class="panel-tag">
                    <?= e(strtoupper($selectedExam['status'])) ?>
                </span>

            </div>

            <div class="exam-details-grid">

                <div class="detail-item">
                    <small>Examination</small>
                    <strong><?= e($selectedExam['exam_title']) ?></strong>
                </div>

                <div class="detail-item">
                    <small>Course</small>
                    <strong><?= e($selectedExam['course_name']) ?></strong>
                </div>

                <div class="detail-item">
                    <small>Academic Year</small>
                    <strong><?= e($selectedExam['academic_year']) ?></strong>
                </div>

                <div class="detail-item">
                    <small>Semester / Term</small>
                    <strong><?= e($selectedExam['semester']) ?></strong>
                </div>

            </div>

            <!-- REGISTRATION STATISTICS -->
            <div class="registration-stats">

                <div class="registration-stat">
                    <small>Eligible Students</small>
                    <strong><?= $eligibleCount ?></strong>
                </div>

                <div class="registration-stat registered">
                    <small>Registered Students</small>
                    <strong><?= $registeredCount ?></strong>
                </div>

                <div class="registration-stat pending">
                    <small>Not Yet Registered</small>
                    <strong><?= $pendingCount ?></strong>
                </div>

            </div>

        </section>

        <!-- REGISTER STUDENTS -->
        <section class="panel">

            <div class="panel-heading">

                <div>
                    <h2>Register Students</h2>
                    <p>
                        Register all eligible students or select individual students.
                    </p>
                </div>

                <span class="panel-tag">
                    REGISTRATION ACTIONS
                </span>

            </div>

            <?php if (empty($eligibleStudents)): ?>

                <div class="empty-notice">
                    <strong>No eligible students found.</strong><br>
                    Check that students have active enrolments for this course,
                    academic year and semester.
                </div>

            <?php else: ?>

                <!-- REGISTER ALL -->
                <div class="registration-action">

                    <h3>Register All Eligible Students</h3>

                    <p>
                        Automatically register all students with active enrolments
                        matching this examination's course, academic year and semester.
                        Students already registered will be skipped.
                    </p>

                    <form method="POST"
                          onsubmit="return confirm('Are you sure you want to register all eligible students for this examination?');">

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

                        <input
                            type="hidden"
                            name="action"
                            value="register_all"
                        >

                        <button
                            type="submit"
                            class="btn btn-gold"
                            <?= $pendingCount === 0 ? 'disabled' : '' ?>
                        >
                            &#10003; Register All Eligible Students
                        </button>

                    </form>

                    <?php if ($pendingCount === 0): ?>
                        <p style="margin:12px 0 0;color:#16834a;">
                            All eligible students are already registered.
                        </p>
                    <?php endif; ?>

                </div>

                <div class="registration-divider">
                    OR REGISTER INDIVIDUALLY
                </div>

                <!-- REGISTER ONE -->
                <div class="registration-action">

                    <h3>Register Individual Student</h3>

                    <p>
                        Select a student from the list of eligible students.
                    </p>

                    <form method="POST" class="single-registration-form">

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

                        <input
                            type="hidden"
                            name="action"
                            value="register_one"
                        >

                        <div class="form-group">

                            <label for="student_id">Select Student</label>

                            <select name="student_id" id="student_id" required>

                                <option value="">-- Select Student --</option>

                                <?php foreach ($eligibleStudents as $student): ?>

                                    <option value="<?= (int)$student['id'] ?>">
                                        <?= e($student['full_name']) ?>
                                        -
                                        <?= e($student['admission_number']) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <button type="submit" class="btn btn-primary">
                            Register Student
                        </button>

                    </form>

                </div>

            <?php endif; ?>

        </section>

        <!-- REGISTERED STUDENTS -->
        <section class="panel">

            <div class="panel-heading">

                <div>
                    <h2>Registered Students</h2>
                    <p>
                        List of students currently registered for this examination.
                    </p>
                </div>

                <span class="panel-tag">
                    <?= $registeredCount ?> REGISTERED
                </span>

            </div>

            <div class="table-top">

                <p>
                    Total registered students: <strong><?= $registeredCount ?></strong>
                </p>

                <p>
                    Examination: <?= e($selectedExam['exam_title']) ?>
                </p>

            </div>

            <div class="table-wrapper">

                <table>

                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student Name</th>
                            <th>Admission Number</th>
                            <th>Registration Status</th>
                            <th>Registration Date</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($registrations)): ?>

                        <tr>
                            <td colspan="5" class="empty">

                                <span class="empty-icon">&#128203;</span>

                                <strong>No students registered yet.</strong>

                                <span>
                                    Registered students will appear here.
                                </span>

                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($registrations as $index => $registration): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td class="student-name">
                                    <?= e($registration['full_name']) ?>
                                </td>

                                <td class="admission-number">
                                    <?= e($registration['admission_number']) ?>
                                </td>

                                <td>
                                    <span class="registration-status">
                                        <?= e($registration['registration_status']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= !empty($registration['registered_at'])
                                        ? e(date('d M Y, h:i A', strtotime($registration['registered_at'])))
                                        : 'Not available' ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    <?php endif; ?>

    <!-- FOOTER -->
    <footer class="reg-footer">

        <span>
            &copy; <?= date('Y') ?> Xponent Global Technical Training College.
            All rights reserved.
        </span>

        <a href="dashboard.php">
            Back to Admin Dashboard &#8594;
        </a>

    </footer>

</div>

</body>
</html>
