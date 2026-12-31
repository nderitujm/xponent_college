
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$message = '';
$error = '';

// Preserve form values after validation errors
$formData = [
    'course_id' => '',
    'unit_id' => '',
    'exam_title' => '',
    'exam_type' => 'CAT',
    'academic_year' => '',
    'semester' => '',
    'exam_date' => '',
    'max_marks' => '100',
    'pass_mark' => '40'
];

// Allowed examination periods
$allowedPeriods = [
    'Semester 1',
    'Semester 2',
    'Semester 3',
    'Term 1',
    'Term 2',
    'Term 3'
];

$allowedTypes = [
    'CAT',
    'Assignment',
    'Practical',
    'Midterm',
    'Final',
    'Supplementary'
];

$allowedStatuses = [
    'draft',
    'open',
    'closed',
    'published'
];

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {

        $error = 'Invalid security token. Please refresh the page and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        /*
        |--------------------------------------------------------------------------
        | CREATE EXAMINATION
        |--------------------------------------------------------------------------
        */

        if ($action === 'create') {

            $courseId = filter_var(
                $_POST['course_id'] ?? '',
                FILTER_VALIDATE_INT
            );

            $unitId = filter_var(
                $_POST['unit_id'] ?? '',
                FILTER_VALIDATE_INT
            );

            $examTitle = trim($_POST['exam_title'] ?? '');
            $examType = $_POST['exam_type'] ?? '';
            $academicYear = trim($_POST['academic_year'] ?? '');
            $semester = trim($_POST['semester'] ?? '');
            $examDate = trim($_POST['exam_date'] ?? '');
            $maxMarks = $_POST['max_marks'] ?? '';
            $passMark = $_POST['pass_mark'] ?? '';

            $formData = [
                'course_id' => $courseId ?: '',
                'unit_id' => $unitId ?: '',
                'exam_title' => $examTitle,
                'exam_type' => $examType,
                'academic_year' => $academicYear,
                'semester' => $semester,
                'exam_date' => $examDate,
                'max_marks' => $maxMarks,
                'pass_mark' => $passMark
            ];

            if (
                !$courseId ||
                !$unitId ||
                $examTitle === '' ||
                $academicYear === '' ||
                !in_array($semester, $allowedPeriods, true) ||
                !in_array($examType, $allowedTypes, true)
            ) {

                $error = 'Please complete all required fields correctly.';

            } elseif (
                !is_numeric($maxMarks) ||
                !is_numeric($passMark) ||
                !is_finite((float)$maxMarks) ||
                !is_finite((float)$passMark) ||
                (float)$maxMarks <= 0 ||
                (float)$passMark < 0 ||
                (float)$passMark > (float)$maxMarks ||
                (float)$maxMarks > 9999.99
            ) {

                $error = 'Enter valid marks. The pass mark cannot exceed maximum marks.';

            } elseif (
                strlen($examTitle) > 150 ||
                strlen($academicYear) > 20 ||
                strlen($semester) > 50
            ) {

                $error = 'One or more fields exceed the allowed length.';

            } elseif (
                $examDate !== '' &&
                (
                    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $examDate) ||
                    !DateTime::createFromFormat('!Y-m-d', $examDate) ||
                    DateTime::createFromFormat('!Y-m-d', $examDate)->format('Y-m-d') !== $examDate
                )
            ) {

                $error = 'Please enter a valid examination date.';

            } else {

                try {

                    $pdo->beginTransaction();

                    /*
                    |--------------------------------------------------------------------------
                    | VERIFY COURSE
                    |--------------------------------------------------------------------------
                    */

                    $courseStmt = $pdo->prepare("
                        SELECT id
                        FROM courses
                        WHERE id = ?
                          AND course_status = 'active'
                        FOR UPDATE
                    ");

                    $courseStmt->execute([$courseId]);

                    if (!$courseStmt->fetch(PDO::FETCH_ASSOC)) {

                        throw new Exception(
                            'The selected course is not available.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | VERIFY COURSE UNIT
                    |--------------------------------------------------------------------------
                    */

                    $unitStmt = $pdo->prepare("
                        SELECT
                            id,
                            course_id,
                            unit_code,
                            unit_name,
                            semester
                        FROM course_units
                        WHERE id = ?
                          AND course_id = ?
                          AND semester = ?
                          AND unit_status = 'Active'
                        FOR UPDATE
                    ");

                    $unitStmt->execute([
                        $unitId,
                        $courseId,
                        $semester
                    ]);

                    $unit = $unitStmt->fetch(PDO::FETCH_ASSOC);

                    if (!$unit) {

                        throw new Exception(
                            'The selected unit does not belong to the selected course and semester, or it is not active.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | PREVENT DUPLICATE FINAL EXAMINATION
                    |--------------------------------------------------------------------------
                    |
                    | CAT examinations can be created more than once.
                    |
                    | Only one Final examination is allowed for each:
                    | Unit + Academic Year + Semester.
                    |
                    */

                    if ($examType === 'Final') {

                        $duplicateStmt = $pdo->prepare("
                            SELECT id
                            FROM examinations
                            WHERE unit_id = ?
                              AND exam_type = 'Final'
                              AND academic_year = ?
                              AND semester = ?
                            LIMIT 1
                            FOR UPDATE
                        ");

                        $duplicateStmt->execute([
                            $unitId,
                            $academicYear,
                            $semester
                        ]);

                        if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {

                            throw new Exception(
                                'A Final examination already exists for this unit, academic year and semester.'
                            );
                        }
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | INSERT EXAMINATION
                    |--------------------------------------------------------------------------
                    */

                    $stmt = $pdo->prepare("
                        INSERT INTO examinations
                        (
                            course_id,
                            unit_id,
                            exam_title,
                            exam_type,
                            academic_year,
                            semester,
                            exam_date,
                            max_marks,
                            pass_mark,
                            status,
                            created_by
                        )
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?)
                    ");

                    $adminId = $_SESSION['user_id'] ?? null;

                    $stmt->execute([
                        $courseId,
                        $unitId,
                        $examTitle,
                        $examType,
                        $academicYear,
                        $semester,
                        $examDate !== '' ? $examDate : null,
                        $maxMarks,
                        $passMark,
                        $adminId
                    ]);

                    $newExamId = (int)$pdo->lastInsertId();

                    /*
                    |--------------------------------------------------------------------------
                    | AUTOMATICALLY REGISTER ACTIVE STUDENTS
                    |--------------------------------------------------------------------------
                    |
                    | Students must match:
                    | - Selected course
                    | - Academic year
                    | - Semester
                    | - Active enrolment
                    |
                    | Your unique_exam_student index prevents duplicates.
                    |
                    */

                    $registrationStmt = $pdo->prepare("
                        INSERT IGNORE INTO exam_registrations
                        (
                            examination_id,
                            student_id,
                            registration_status
                        )
                        SELECT
                            ?,
                            en.student_id,
                            'registered'
                        FROM enrolments en
                        WHERE en.course_id = ?
                          AND en.academic_year = ?
                          AND en.semester = ?
                          AND en.enrolment_status = 'active'
                    ");

                    $registrationStmt->execute([
                        $newExamId,
                        $courseId,
                        $academicYear,
                        $semester
                    ]);

                    $registeredCount = $registrationStmt->rowCount();

                    $pdo->commit();

                    header(
                        'Location: examinations.php?created=1&registered=' .
                        $registeredCount
                    );
                    exit;

                } catch (PDOException $ex) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log(
                        'Examination creation error: ' . $ex->getMessage()
                    );

                    $error = 'Unable to create the examination. Please try again.';

                } catch (Exception $ex) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    $error = $ex->getMessage();
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | UPDATE EXAMINATION STATUS
        |--------------------------------------------------------------------------
        */

        elseif ($action === 'update_status') {

            $examId = filter_var(
                $_POST['exam_id'] ?? '',
                FILTER_VALIDATE_INT
            );

            $newStatus = $_POST['status'] ?? '';

            if (
                !$examId ||
                !in_array($newStatus, $allowedStatuses, true)
            ) {

                $error = 'Invalid examination or status.';

            } else {

                try {

                    $stmt = $pdo->prepare("
                        UPDATE examinations
                        SET status = ?
                        WHERE id = ?
                    ");

                    $stmt->execute([
                        $newStatus,
                        $examId
                    ]);

                    header('Location: examinations.php?updated=1');
                    exit;

                } catch (PDOException $ex) {

                    error_log(
                        'Examination status update error: ' . $ex->getMessage()
                    );

                    $error = 'Unable to update examination status.';
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| SUCCESS MESSAGES
|--------------------------------------------------------------------------
*/

if (isset($_GET['created'])) {

    $registeredCount = max(
        0,
        (int)($_GET['registered'] ?? 0)
    );

    $message = 'Examination created successfully. ' .
        $registeredCount .
        ' student(s) automatically registered.';

} elseif (isset($_GET['updated'])) {

    $message = 'Examination status updated successfully.';
}

/*
|--------------------------------------------------------------------------
| LOAD ACTIVE COURSES
|--------------------------------------------------------------------------
*/

$courses = $pdo->query("
    SELECT
        id,
        course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| LOAD ACTIVE COURSE UNITS
|--------------------------------------------------------------------------
*/

$units = $pdo->query("
    SELECT
        id,
        course_id,
        unit_code,
        unit_name,
        semester
    FROM course_units
    WHERE unit_status = 'Active'
    ORDER BY course_id, semester, unit_name
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| LOAD EXAMINATIONS
|--------------------------------------------------------------------------
*/

$examinations = $pdo->query("
    SELECT
        ex.id,
        ex.course_id,
        ex.unit_id,
        ex.exam_title,
        ex.exam_type,
        ex.academic_year,
        ex.semester,
        ex.exam_date,
        ex.max_marks,
        ex.pass_mark,
        ex.status,
        ex.created_at,

        c.course_name,

        cu.unit_code,
        cu.unit_name

    FROM examinations ex

    INNER JOIN courses c
        ON c.id = ex.course_id

    LEFT JOIN course_units cu
        ON cu.id = ex.unit_id

    ORDER BY ex.created_at DESC, ex.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| LOAD STUDENT REGISTRATION COUNTS
|--------------------------------------------------------------------------
*/

$registrationCounts = [];

$registrationCountStmt = $pdo->query("
    SELECT
        examination_id,
        COUNT(*) AS total_registrations,

        SUM(
            CASE
                WHEN registration_status = 'registered'
                THEN 1
                ELSE 0
            END
        ) AS active_registrations

    FROM exam_registrations

    GROUP BY examination_id
");

foreach (
    $registrationCountStmt->fetchAll(PDO::FETCH_ASSOC) as $row
) {

    $registrationCounts[(int)$row['examination_id']] = [
        'total' => (int)$row['total_registrations'],
        'active' => (int)$row['active_registrations']
    ];
}

/*
|--------------------------------------------------------------------------
| DASHBOARD STATISTICS
|--------------------------------------------------------------------------
*/

$totalExaminations = count($examinations);

$draftExaminations = 0;
$openExaminations = 0;
$closedExaminations = 0;
$publishedExaminations = 0;

foreach ($examinations as $exam) {

    if ($exam['status'] === 'draft') {
        $draftExaminations++;

    } elseif ($exam['status'] === 'open') {
        $openExaminations++;

    } elseif ($exam['status'] === 'closed') {
        $closedExaminations++;

    } elseif ($exam['status'] === 'published') {
        $publishedExaminations++;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Examination Management | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        :root {
            --exam-navy: #142b4a;
            --exam-navy-light: #203f65;
            --exam-gold: #d6a52b;
            --exam-bg: #f4f6fa;
            --exam-white: #ffffff;
            --exam-text: #263445;
            --exam-muted: #718096;
            --exam-border: #e2e8f0;
            --exam-green: #16834a;
            --exam-red: #c0392b;
            --exam-shadow: 0 5px 20px rgba(20, 43, 74, 0.07);
        }

        * {
            box-sizing: border-box;
        }

        body {
            background: var(--exam-bg);
            color: var(--exam-text);
            font-family: Arial, Helvetica, sans-serif;
        }

        .exam-container {
            width: min(1450px, 95%);
            margin: 35px auto 55px;
        }

        /* PAGE HEADER */

        .exam-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
            margin-bottom: 28px;
            padding: 27px 30px;
            background: linear-gradient(
                120deg,
                var(--exam-navy),
                var(--exam-navy-light)
            );
            border-radius: 13px;
            color: white;
            box-shadow: var(--exam-shadow);
        }

        .exam-header-content {
            flex: 1;
        }

        .exam-eyebrow {
            display: block;
            color: var(--exam-gold);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 9px;
        }

        .exam-header h1 {
            margin: 0 0 9px;
            color: white;
            font-size: clamp(23px, 3vw, 31px);
            font-weight: 800;
        }

        .exam-header p {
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
            background: var(--exam-gold);
            color: var(--exam-navy);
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

        /* STATISTICS */

        .exam-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 17px;
            margin-bottom: 25px;
        }

        .exam-stat {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 20px;
            background: var(--exam-white);
            border: 1px solid var(--exam-border);
            border-radius: 11px;
            box-shadow: var(--exam-shadow);
            min-width: 0;
        }

        .stat-icon {
            width: 45px;
            height: 45px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #edf2f8;
            color: var(--exam-navy);
            border-radius: 10px;
            font-size: 21px;
            font-weight: bold;
        }

        .stat-info small {
            display: block;
            margin-bottom: 5px;
            color: var(--exam-muted);
            font-size: 12px;
            font-weight: 600;
        }

        .stat-info strong {
            display: block;
            color: var(--exam-navy);
            font-size: 24px;
            line-height: 1;
        }

        /* NOTIFICATIONS */

        .exam-alert {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 15px 18px;
            margin-bottom: 20px;
            border-radius: 8px;
            font-size: 14px;
            line-height: 1.5;
        }

        .exam-alert.success {
            color: #17633a;
            background: #e5f5eb;
            border: 1px solid #c5e8d1;
        }

        .exam-alert.error {
            color: #992e2e;
            background: #fff0f0;
            border: 1px solid #f0cccc;
        }

        .alert-icon {
            font-weight: 900;
            font-size: 17px;
        }

        /* PANELS */

        .exam-panel {
            background: var(--exam-white);
            padding: 27px;
            border-radius: 12px;
            margin-bottom: 25px;
            border: 1px solid var(--exam-border);
            box-shadow: var(--exam-shadow);
        }

        .panel-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            margin-bottom: 23px;
            padding-bottom: 17px;
            border-bottom: 1px solid var(--exam-border);
        }

        .panel-heading h2 {
            margin: 0 0 7px;
            color: var(--exam-navy);
            font-size: 19px;
            font-weight: 800;
        }

        .panel-heading p {
            margin: 0;
            color: var(--exam-muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .panel-tag {
            display: inline-block;
            padding: 7px 11px;
            background: #f1f4f8;
            color: var(--exam-navy);
            border-radius: 20px;
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        /* FORM */

        .exam-form {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 21px;
        }

        .exam-form .full-width {
            grid-column: 1 / -1;
        }

        .form-group {
            min-width: 0;
        }

        .exam-form label {
            display: block;
            margin-bottom: 8px;
            color: #34445a;
            font-size: 13px;
            font-weight: 700;
        }

        .required {
            color: var(--exam-red);
        }

        .exam-form input,
        .exam-form select {
            width: 100%;
            min-height: 45px;
            padding: 11px 13px;
            border: 1px solid #d5dce6;
            border-radius: 7px;
            background: #fff;
            color: var(--exam-text);
            font-size: 14px;
            outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .exam-form input:focus,
        .exam-form select:focus {
            border-color: var(--exam-gold);
            box-shadow: 0 0 0 3px rgba(214, 165, 43, 0.14);
        }

        .exam-form input::placeholder {
            color: #a0a9b6;
        }

        .exam-form select:disabled {
            background: #f1f3f6;
            color: #999;
            cursor: not-allowed;
        }

        .form-help {
            display: block;
            margin-top: 6px;
            color: var(--exam-muted);
            font-size: 11px;
            line-height: 1.5;
        }

        .exam-btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            min-height: 44px;
            padding: 12px 22px;
            background: var(--exam-navy);
            color: white;
            border: none;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s ease;
        }

        .exam-btn:hover {
            background: var(--exam-gold);
            color: var(--exam-navy);
            transform: translateY(-1px);
        }

        /* EMPTY COURSE NOTICE */

        .no-courses {
            padding: 25px;
            background: #fff9e9;
            border: 1px solid #f0dfad;
            border-radius: 9px;
            color: #765a16;
            font-size: 14px;
            line-height: 1.6;
        }

        /* TABLE */

        .table-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 15px;
        }

        .table-top p {
            margin: 0;
            color: var(--exam-muted);
            font-size: 13px;
        }

        .exam-table-wrapper {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--exam-border);
            border-radius: 9px;
        }

        .exam-table {
            width: 100%;
            min-width: 1350px;
            border-collapse: collapse;
            background: white;
        }

        .exam-table th,
        .exam-table td {
            padding: 14px 13px;
            border-bottom: 1px solid #edf0f4;
            text-align: left;
            font-size: 12px;
            vertical-align: middle;
        }

        .exam-table th {
            background: var(--exam-navy);
            color: white;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.35px;
            white-space: nowrap;
        }

        .exam-table tbody tr {
            transition: background 0.15s ease;
        }

        .exam-table tbody tr:hover {
            background: #f8fafc;
        }

        .exam-table tbody tr:last-child td {
            border-bottom: none;
        }

        .exam-table td {
            color: #465568;
        }

        .exam-title-cell {
            color: var(--exam-navy) !important;
            font-weight: 800;
            min-width: 170px;
        }

        .course-cell {
            min-width: 150px;
            font-weight: 600;
        }

        .marks-cell {
            font-weight: 700;
            color: var(--exam-navy) !important;
        }

        .unit-cell {
            min-width: 180px;
        }

        /* STATUS BADGES */

        .status-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            text-transform: capitalize;
            white-space: nowrap;
        }

        .status-draft {
            color: #795b13;
            background: #fff3cd;
        }

        .status-open {
            color: #12633b;
            background: #dff5e8;
        }

        .status-closed {
            color: #9a3434;
            background: #fce5e5;
        }

        .status-published {
            color: #2055a0;
            background: #e3edff;
        }

        .status-form {
            display: flex;
            align-items: center;
            gap: 7px;
            min-width: 190px;
        }

        .status-form select {
            flex: 1;
            min-width: 100px;
            padding: 8px 9px;
            border: 1px solid #d5dce6;
            border-radius: 6px;
            background: white;
            color: var(--exam-text);
            font-size: 11px;
            outline: none;
        }

        .status-form select:focus {
            border-color: var(--exam-gold);
        }

        .status-form button {
            padding: 9px 12px;
            border: none;
            border-radius: 6px;
            background: var(--exam-navy);
            color: white;
            font-size: 11px;
            font-weight: 800;
            cursor: pointer;
            transition: 0.2s;
        }

        .status-form button:hover {
            background: var(--exam-gold);
            color: var(--exam-navy);
        }

        /* EMPTY TABLE */

        .empty-state {
            padding: 45px 20px !important;
            text-align: center !important;
        }

        .empty-state-icon {
            display: block;
            margin-bottom: 12px;
            font-size: 32px;
        }

        .empty-state strong {
            display: block;
            margin-bottom: 7px;
            color: var(--exam-navy);
            font-size: 15px;
        }

        .empty-state span {
            color: var(--exam-muted);
            font-size: 12px;
        }

        /* FOOTER */

        .exam-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            padding: 17px 3px;
            color: var(--exam-muted);
            font-size: 12px;
        }

        .exam-footer a {
            color: var(--exam-navy);
            font-weight: 800;
            text-decoration: none;
        }

        .exam-footer a:hover {
            color: #b58a32;
        }

        /* RESPONSIVENESS */

        @media (max-width: 950px) {
            .exam-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 650px) {
            .exam-container {
                width: 94%;
                margin: 20px auto 35px;
            }

            .exam-header {
                padding: 22px 19px;
                align-items: flex-start;
            }

            .dashboard-btn {
                width: 100%;
            }

            .exam-stats {
                gap: 10px;
            }

            .exam-stat {
                padding: 14px 11px;
                gap: 10px;
            }

            .stat-icon {
                width: 36px;
                height: 36px;
                font-size: 17px;
            }

            .stat-info small {
                font-size: 10px;
            }

            .stat-info strong {
                font-size: 20px;
            }

            .exam-panel {
                padding: 19px 15px;
            }

            .panel-heading {
                flex-direction: column;
            }

            .exam-form {
                grid-template-columns: 1fr;
                gap: 17px;
            }

            .exam-form .full-width {
                grid-column: auto;
            }

            .exam-btn {
                width: 100%;
            }

            .exam-footer {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        @media (max-width: 380px) {
            .exam-stats {
                grid-template-columns: 1fr;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="exam-container">

    <!-- PAGE HEADER -->
    <header class="exam-header">

        <div class="exam-header-content">

            <span class="exam-eyebrow">
                XPONENT GLOBAL TECHNICAL TRAINING COLLEGE
            </span>

            <h1>Examination Management</h1>

            <p>
                Create examinations, assign academic periods and manage examination statuses.
            </p>

        </div>

        <a href="dashboard.php" class="dashboard-btn">
            &#8592; Admin Dashboard
        </a>

    </header>

    <!-- NOTIFICATIONS -->

    <?php if ($message): ?>

        <div class="exam-alert success">
            <span class="alert-icon">&#10003;</span>
            <span><?= e($message) ?></span>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="exam-alert error">
            <span class="alert-icon">&#9888;</span>
            <span><?= e($error) ?></span>
        </div>

    <?php endif; ?>

    <!-- STATISTICS -->

    <section class="exam-stats">

        <div class="exam-stat">

            <div class="stat-icon">&#9776;</div>

            <div class="stat-info">
                <small>Total Examinations</small>
                <strong><?= number_format($totalExaminations) ?></strong>
            </div>

        </div>

        <div class="exam-stat">

            <div class="stat-icon">&#9998;</div>

            <div class="stat-info">
                <small>Draft Examinations</small>
                <strong><?= number_format($draftExaminations) ?></strong>
            </div>

        </div>

        <div class="exam-stat">

            <div class="stat-icon">&#128197;</div>

            <div class="stat-info">
                <small>Open Examinations</small>
                <strong><?= number_format($openExaminations) ?></strong>
            </div>

        </div>

        <div class="exam-stat">

            <div class="stat-icon">&#10003;</div>

            <div class="stat-info">
                <small>Published Examinations</small>
                <strong><?= number_format($publishedExaminations) ?></strong>
            </div>

        </div>

    </section>

    <!-- CREATE EXAMINATION -->

    <section class="exam-panel">

        <div class="panel-heading">

            <div>
                <h2>Create New Examination</h2>

                <p>
                    Select a course, semester and specific course unit before creating an examination.
                </p>
            </div>

            <span class="panel-tag">NEW EXAMINATION</span>

        </div>

        <?php if (empty($courses)): ?>

            <div class="no-courses">
                <strong>No active courses available.</strong><br>
                Activate a course before creating an examination.
            </div>

        <?php elseif (empty($units)): ?>

            <div class="no-courses">
                <strong>No active course units available.</strong><br>
                Add active course units before creating examinations.
            </div>

        <?php else: ?>

            <form method="POST" class="exam-form">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['csrf_token']) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="create"
                >

                <!-- COURSE -->

                <div class="form-group">

                    <label for="course_id">
                        Select Course <span class="required">*</span>
                    </label>

                    <select
                        name="course_id"
                        id="course_id"
                        required
                    >

                        <option value="">
                            -- Select Course --
                        </option>

                        <?php foreach ($courses as $course): ?>

                            <option
                                value="<?= (int)$course['id'] ?>"
                                <?= (string)$formData['course_id'] === (string)$course['id'] ? 'selected' : '' ?>
                            >
                                <?= e($course['course_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <!-- SEMESTER -->

                <div class="form-group">

                    <label for="semester">
                        Semester / Term <span class="required">*</span>
                    </label>

                    <select
                        name="semester"
                        id="semester"
                        required
                    >

                        <option value="">
                            -- Select Semester / Term --
                        </option>

                        <?php foreach ($allowedPeriods as $period): ?>

                            <option
                                value="<?= e($period) ?>"
                                <?= $formData['semester'] === $period ? 'selected' : '' ?>
                            >
                                <?= e($period) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <!-- COURSE UNIT -->

                <div class="form-group">

                    <label for="unit_id">
                        Course Unit <span class="required">*</span>
                    </label>

                    <select
                        name="unit_id"
                        id="unit_id"
                        required
                        disabled
                    >

                        <option value="">
                            -- Select Course and Semester First --
                        </option>

                        <?php foreach ($units as $unit): ?>

                            <option
                                value="<?= (int)$unit['id'] ?>"
                                data-course="<?= (int)$unit['course_id'] ?>"
                                data-semester="<?= e($unit['semester']) ?>"
                            >
                                <?= e($unit['unit_code']) ?> -
                                <?= e($unit['unit_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <span class="form-help">
                        Only active units belonging to the selected course and semester will appear.
                    </span>

                </div>

                <!-- EXAM TYPE -->

                <div class="form-group">

                    <label for="exam_type">
                        Examination Type <span class="required">*</span>
                    </label>

                    <select
                        name="exam_type"
                        id="exam_type"
                        required
                    >

                        <?php foreach ($allowedTypes as $type): ?>

                            <option
                                value="<?= e($type) ?>"
                                <?= $formData['exam_type'] === $type ? 'selected' : '' ?>
                            >
                                <?= e($type === 'Final' ? 'Final Examination' : $type) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <span class="form-help">
                        Multiple CAT examinations are allowed. Only one Final examination is allowed per unit and academic period.
                    </span>

                </div>

                <!-- EXAMINATION TITLE -->

                <div class="form-group">

                    <label for="exam_title">
                        Examination Title <span class="required">*</span>
                    </label>

                    <input
                        type="text"
                        name="exam_title"
                        id="exam_title"
                        maxlength="150"
                        placeholder="e.g. Database Systems CAT 1"
                        value="<?= e($formData['exam_title']) ?>"
                        required
                    >

                </div>

                <!-- ACADEMIC YEAR -->

                <div class="form-group">

                    <label for="academic_year">
                        Academic Year <span class="required">*</span>
                    </label>

                    <input
                        type="text"
                        name="academic_year"
                        id="academic_year"
                        maxlength="20"
                        placeholder="e.g. 2027"
                        value="<?= e($formData['academic_year']) ?>"
                        required
                    >

                </div>

                <!-- EXAMINATION DATE -->

                <div class="form-group">

                    <label for="exam_date">
                        Examination Date
                    </label>

                    <input
                        type="date"
                        name="exam_date"
                        id="exam_date"
                        value="<?= e($formData['exam_date']) ?>"
                    >

                    <span class="form-help">
                        Leave blank if the examination date has not been scheduled.
                    </span>

                </div>

                <!-- MAXIMUM MARKS -->

                <div class="form-group">

                    <label for="max_marks">
                        Maximum Marks <span class="required">*</span>
                    </label>

                    <input
                        type="number"
                        name="max_marks"
                        id="max_marks"
                        min="0.01"
                        max="9999.99"
                        step="0.01"
                        value="<?= e($formData['max_marks']) ?>"
                        required
                    >

                </div>

                <!-- PASS MARK -->

                <div class="form-group">

                    <label for="pass_mark">
                        Pass Mark <span class="required">*</span>
                    </label>

                    <input
                        type="number"
                        name="pass_mark"
                        id="pass_mark"
                        min="0"
                        max="9999.99"
                        step="0.01"
                        value="<?= e($formData['pass_mark']) ?>"
                        required
                    >

                    <span class="form-help">
                        The pass mark must not exceed the maximum marks.
                    </span>

                </div>

                <!-- SUBMIT -->

                <div class="full-width">

                    <button type="submit" class="exam-btn">
                        + Create Examination
                    </button>

                </div>

            </form>

        <?php endif; ?>

    </section>

    <!-- EXAMINATION LIST -->

    <section class="exam-panel">

        <div class="panel-heading">

            <div>
                <h2>Existing Examinations</h2>

                <p>
                    View all examinations and update their current status.
                </p>
            </div>

            <span class="panel-tag">
                <?= number_format($totalExaminations) ?> RECORDS
            </span>

        </div>

        <div class="table-top">

            <p>
                Showing <?= number_format($totalExaminations) ?> examination record(s).
            </p>

            <p>
                Manage each examination using the status controls.
            </p>

        </div>

        <div class="exam-table-wrapper">

            <table class="exam-table">

                <thead>

                    <tr>
                        <th>#</th>
                        <th>Examination</th>
                        <th>Course</th>
                        <th>Course Unit</th>
                        <th>Type</th>
                        <th>Academic Year</th>
                        <th>Semester</th>
                        <th>Date</th>
                        <th>Maximum Marks</th>
                        <th>Pass Mark</th>
                        <th>Registered Students</th>
                        <th>Status</th>
                        <th>Update Status</th>
                    </tr>

                </thead>

                <tbody>

                    <?php if (empty($examinations)): ?>

                        <tr>

                            <td colspan="13" class="empty-state">

                                <span class="empty-state-icon">
                                    &#128203;
                                </span>

                                <strong>No examinations found</strong>

                                <span>
                                    Create your first examination using the form above.
                                </span>

                            </td>

                        </tr>

                    <?php else: ?>

                        <?php foreach ($examinations as $index => $exam): ?>

                            <?php

                            $statusClass = 'status-draft';

                            if ($exam['status'] === 'open') {
                                $statusClass = 'status-open';

                            } elseif ($exam['status'] === 'closed') {
                                $statusClass = 'status-closed';

                            } elseif ($exam['status'] === 'published') {
                                $statusClass = 'status-published';
                            }

                            $registeredStudents =
                                $registrationCounts[(int)$exam['id']]['active'] ?? 0;

                            ?>

                            <tr>

                                <td>
                                    <?= $index + 1 ?>
                                </td>

                                <td class="exam-title-cell">
                                    <?= e($exam['exam_title']) ?>
                                </td>

                                <td class="course-cell">
                                    <?= e($exam['course_name']) ?>
                                </td>

                                <td class="unit-cell">

                                    <?php if (!empty($exam['unit_id'])): ?>

                                        <strong>
                                            <?= e($exam['unit_code']) ?>
                                        </strong>

                                        <br>

                                        <?= e($exam['unit_name']) ?>

                                    <?php else: ?>

                                        <span style="color:#999">
                                            Legacy examination
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= e($exam['exam_type']) ?>
                                </td>

                                <td>
                                    <?= e($exam['academic_year']) ?>
                                </td>

                                <td>
                                    <?= e($exam['semester']) ?>
                                </td>

                                <td>

                                    <?= !empty($exam['exam_date'])
                                        ? e(date('d M Y', strtotime($exam['exam_date'])))
                                        : 'Not set' ?>

                                </td>

                                <td class="marks-cell">
                                    <?= e($exam['max_marks']) ?>
                                </td>

                                <td class="marks-cell">
                                    <?= e($exam['pass_mark']) ?>
                                </td>

                                <td class="marks-cell">
                                    <?= number_format($registeredStudents) ?>
                                </td>

                                <td>

                                    <span class="status-badge <?= e($statusClass) ?>">
                                        <?= e($exam['status']) ?>
                                    </span>

                                </td>

                                <td>

                                    <form method="POST" class="status-form">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="update_status"
                                        >

                                        <input
                                            type="hidden"
                                            name="exam_id"
                                            value="<?= (int)$exam['id'] ?>"
                                        >

                                        <select name="status">

                                            <?php foreach ($allowedStatuses as $status): ?>

                                                <option
                                                    value="<?= e($status) ?>"
                                                    <?= $exam['status'] === $status ? 'selected' : '' ?>
                                                >
                                                    <?= ucfirst($status) ?>
                                                </option>

                                            <?php endforeach; ?>

                                        </select>

                                        <button type="submit">
                                            Update
                                        </button>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- FOOTER -->

    <footer class="exam-footer">

        <span>
            &copy; <?= date('Y') ?> Xponent Global Technical Training College.
            All rights reserved.
        </span>

        <a href="dashboard.php">
            Back to Admin Dashboard &rarr;
        </a>

    </footer>

</div>

<script>

/*
|--------------------------------------------------------------------------
| FILTER COURSE UNITS
|--------------------------------------------------------------------------
|
| Show only units matching the selected course and semester.
|
*/

(function () {

    const courseSelect = document.getElementById('course_id');
    const semesterSelect = document.getElementById('semester');
    const unitSelect = document.getElementById('unit_id');

    if (!courseSelect || !semesterSelect || !unitSelect) {
        return;
    }

    const allUnitOptions = Array.from(
        unitSelect.querySelectorAll('option[data-course]')
    );

    function filterUnits() {

        const courseId = courseSelect.value;
        const semester = semesterSelect.value;

        const previousValue = unitSelect.value;

        unitSelect.innerHTML = '';

        const matchingUnits = allUnitOptions.filter(function (option) {

            return option.dataset.course === courseId &&
                   option.dataset.semester === semester;

        });

        const placeholder = document.createElement('option');

        placeholder.value = '';

        if (!courseId || !semester) {

            placeholder.textContent =
                '-- Select Course and Semester First --';

        } else if (matchingUnits.length === 0) {

            placeholder.textContent =
                '-- No Active Units Found --';

        } else {

            placeholder.textContent =
                '-- Select Course Unit --';
        }

        unitSelect.appendChild(placeholder);

        matchingUnits.forEach(function (option) {

            unitSelect.appendChild(
                option.cloneNode(true)
            );

        });

        if (
            matchingUnits.some(function (option) {
                return option.value === previousValue;
            })
        ) {

            unitSelect.value = previousValue;

        } else {

            unitSelect.value = '';
        }

        unitSelect.disabled = matchingUnits.length === 0;
    }

    courseSelect.addEventListener('change', filterUnits);

    semesterSelect.addEventListener('change', filterUnits);

    // Restore correct unit options after a validation error.
    filterUnits();

})();


/*
|--------------------------------------------------------------------------
| SCROLL POSITION RESTORATION
|--------------------------------------------------------------------------
*/

(function () {

    const storageKey = 'xponent_examinations_scroll_position';

    let shouldRestore = false;

    try {
        shouldRestore = sessionStorage.getItem(storageKey) !== null;
    } catch (error) {
        shouldRestore = false;
    }

    if (shouldRestore) {

        window.addEventListener('load', function () {

            try {

                const savedPosition = sessionStorage.getItem(storageKey);

                if (savedPosition !== null) {

                    window.scrollTo(
                        0,
                        parseInt(savedPosition, 10) || 0
                    );

                    sessionStorage.removeItem(storageKey);
                }

            } catch (error) {
                // Ignore unavailable session storage.
            }

        });

    }

    document.addEventListener('submit', function () {

        try {

            sessionStorage.setItem(
                storageKey,
                String(window.scrollY)
            );

        } catch (error) {
            // Ignore unavailable session storage.
        }

    });

    window.addEventListener('beforeunload', function () {

        try {

            sessionStorage.setItem(
                storageKey,
                String(window.scrollY)
            );

        } catch (error) {
            // Ignore unavailable session storage.
        }

    });

    window.addEventListener('pageshow', function (event) {

        if (event.persisted) {

            try {

                const savedPosition = sessionStorage.getItem(storageKey);

                if (savedPosition !== null) {

                    window.scrollTo(
                        0,
                        parseInt(savedPosition, 10) || 0
                    );
                }

            } catch (error) {
                // Ignore unavailable session storage.
            }
        }

    });

})();

</script>

</body>
</html>
