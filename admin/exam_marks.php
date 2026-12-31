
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

function getGrade(PDO $pdo, float $percentage)
{
    $stmt = $pdo->prepare("
        SELECT grade, grade_points, remarks
        FROM exam_grade_scales
        WHERE ? >= minimum_marks
          AND ? <= maximum_marks
        LIMIT 1
    ");

    $stmt->execute([$percentage, $percentage]);

    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// Selected examination
$examId = filter_input(INPUT_GET, 'exam_id', FILTER_VALIDATE_INT);
$examId = $examId ?: null;

// Save individual examination marks
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';
    $postExamId = filter_input(INPUT_POST, 'exam_id', FILTER_VALIDATE_INT);

    $registrationId = filter_var(
        $_POST['registration_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    $marksInput = $_POST['marks_obtained'] ?? '';
    $marksInput = is_string($marksInput) ? trim($marksInput) : '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {

        $error = 'Invalid security token. Please refresh the page.';

    } elseif (!$postExamId || !$registrationId) {

        $error = 'Invalid examination or student registration.';

    } elseif (
        $marksInput === '' ||
        !is_numeric($marksInput) ||
        !is_finite((float)$marksInput)
    ) {

        $error = 'Please enter valid examination marks.';

    } else {

        try {

            $pdo->beginTransaction();

            $check = $pdo->prepare("
                SELECT
                    er.id AS registration_id,
                    er.examination_id,
                    er.registration_status,
                    ex.max_marks,
                    ex.status AS examination_status

                FROM exam_registrations er

                INNER JOIN examinations ex
                    ON er.examination_id = ex.id

                WHERE er.id = ?
                  AND er.examination_id = ?

                FOR UPDATE
            ");

            $check->execute([
                $registrationId,
                $postExamId
            ]);

            $record = $check->fetch(PDO::FETCH_ASSOC);

            if (!$record) {
                throw new Exception('Student registration not found.');
            }

            if ($record['registration_status'] !== 'registered') {
                throw new Exception(
                    'This student is not actively registered for the examination.'
                );
            }

            if ($record['examination_status'] === 'published') {
                throw new Exception(
                    'Marks cannot be changed after examination results are published.'
                );
            }

            $marks = (float)$marksInput;
            $maximumMarks = (float)$record['max_marks'];

            if ($maximumMarks <= 0) {
                throw new Exception('Invalid examination maximum marks.');
            }

            if ($marks < 0 || $marks > $maximumMarks) {
                throw new Exception(
                    'Marks must be between 0 and ' . $maximumMarks . '.'
                );
            }

            // Grade for this individual examination.
            $percentage = ($marks / $maximumMarks) * 100;

            $grade = getGrade($pdo, $percentage);

            if (!$grade) {
                throw new Exception(
                    'No matching grade found. Check the grading scale.'
                );
            }

            // Save the raw marks for this examination.
            $save = $pdo->prepare("
                INSERT INTO exam_results
                (
                    registration_id,
                    marks_obtained,
                    grade,
                    grade_points,
                    remarks,
                    entered_by
                )

                VALUES (?, ?, ?, ?, ?, ?)

                ON DUPLICATE KEY UPDATE
                    marks_obtained = VALUES(marks_obtained),
                    grade = VALUES(grade),
                    grade_points = VALUES(grade_points),
                    remarks = VALUES(remarks),
                    entered_by = VALUES(entered_by)
            ");

            $adminId = $_SESSION['user_id'] ?? null;

            $save->execute([
                $registrationId,
                $marks,
                $grade['grade'],
                $grade['grade_points'],
                $grade['remarks'],
                $adminId
            ]);

            $pdo->commit();

            $message = 'Marks saved successfully. Examination grade: ' .
                $grade['grade'];

        } catch (PDOException $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'Exam marks database error: ' . $exception->getMessage()
            );

            $error = 'Unable to save marks. Please try again.';

        } catch (Exception $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $exception->getMessage();
        }
    }

    $examId = $postExamId ?: null;
}

// Load examinations that have not been published.
$examStmt = $pdo->query("
    SELECT
        ex.id,
        ex.exam_title,
        ex.exam_type,
        ex.academic_year,
        ex.semester,
        ex.max_marks,
        ex.status,
        ex.unit_id,
        c.course_name,
        cu.unit_code,
        cu.unit_name

    FROM examinations ex

    INNER JOIN courses c
        ON ex.course_id = c.id

    LEFT JOIN course_units cu
        ON ex.unit_id = cu.id

    WHERE ex.status != 'published'

    ORDER BY
        ex.academic_year DESC,
        ex.semester,
        c.course_name,
        cu.unit_name,
        ex.id DESC
");

$examinations = $examStmt->fetchAll(PDO::FETCH_ASSOC);

$selectedExam = null;
$students = [];
$unitResults = [];

$unitResultSummary = [
    'total_cats' => 0,
    'final_exists' => false,
    'cat_weight' => 30,
    'final_weight' => 70
];

if ($examId) {

    $selectedStmt = $pdo->prepare("
        SELECT
            ex.*,
            c.course_name,
            cu.unit_code,
            cu.unit_name

        FROM examinations ex

        INNER JOIN courses c
            ON ex.course_id = c.id

        LEFT JOIN course_units cu
            ON ex.unit_id = cu.id

        WHERE ex.id = ?
          AND ex.status != 'published'
    ");

    $selectedStmt->execute([$examId]);

    $selectedExam = $selectedStmt->fetch(PDO::FETCH_ASSOC);

    if ($selectedExam) {

        // Load students registered for the selected examination.
        $studentsStmt = $pdo->prepare("
            SELECT
                er.id AS registration_id,
                er.student_id,
                er.registration_status,
                sp.admission_number,
                u.full_name,
                res.marks_obtained,
                res.grade,
                res.remarks

            FROM exam_registrations er

            INNER JOIN student_profiles sp
                ON er.student_id = sp.id

            INNER JOIN users u
                ON sp.user_id = u.id

            LEFT JOIN exam_results res
                ON er.id = res.registration_id

            WHERE er.examination_id = ?

            ORDER BY u.full_name
        ");

        $studentsStmt->execute([$examId]);

        $students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

        /*
         * UNIT RESULT CALCULATION
         *
         * CAT component:
         * (Total CAT marks obtained / Total CAT maximum marks) * 30
         *
         * Final component:
         * (Final marks obtained / Final maximum marks) * 70
         *
         * Overall unit result:
         * CAT component + Final component
         *
         * Only CAT and Final examinations contribute.
         */

        if (!empty($selectedExam['unit_id'])) {

            $unitExamStmt = $pdo->prepare("
                SELECT
                    id,
                    exam_type,
                    max_marks

                FROM examinations

                WHERE unit_id = ?
                  AND academic_year = ?
                  AND semester = ?
                  AND exam_type IN ('CAT', 'Final')

                ORDER BY
                    CASE
                        WHEN exam_type = 'CAT' THEN 1
                        WHEN exam_type = 'Final' THEN 2
                        ELSE 3
                    END,
                    id ASC
            ");

            $unitExamStmt->execute([
                $selectedExam['unit_id'],
                $selectedExam['academic_year'],
                $selectedExam['semester']
            ]);

            $unitExaminations = $unitExamStmt->fetchAll(PDO::FETCH_ASSOC);

            $catExaminations = [];
            $finalExaminations = [];

            foreach ($unitExaminations as $unitExam) {

                if ($unitExam['exam_type'] === 'CAT') {
                    $catExaminations[] = $unitExam;
                }

                if ($unitExam['exam_type'] === 'Final') {
                    $finalExaminations[] = $unitExam;
                }
            }

            $unitResultSummary['total_cats'] = count($catExaminations);
            $unitResultSummary['final_exists'] = count($finalExaminations) === 1;

            // Retrieve marks from every CAT and Final for this unit.
            $aggregateStmt = $pdo->prepare("
                SELECT
                    er.student_id,
                    ex.id AS examination_id,
                    ex.exam_type,
                    ex.max_marks,
                    res.marks_obtained

                FROM examinations ex

                INNER JOIN exam_registrations er
                    ON er.examination_id = ex.id

                LEFT JOIN exam_results res
                    ON res.registration_id = er.id

                WHERE ex.unit_id = ?
                  AND ex.academic_year = ?
                  AND ex.semester = ?
                  AND ex.exam_type IN ('CAT', 'Final')
                  AND er.registration_status = 'registered'
            ");

            $aggregateStmt->execute([
                $selectedExam['unit_id'],
                $selectedExam['academic_year'],
                $selectedExam['semester']
            ]);

            $aggregateRows = $aggregateStmt->fetchAll(PDO::FETCH_ASSOC);

            // Prepare aggregate data for each student.
            $studentAggregate = [];

            foreach ($aggregateRows as $aggregateRow) {

                $studentId = (int)$aggregateRow['student_id'];

                if (!isset($studentAggregate[$studentId])) {

                    $studentAggregate[$studentId] = [
                        'cat_count' => 0,
                        'cat_marked' => 0,
                        'cat_obtained' => 0,
                        'cat_maximum' => 0,

                        'final_count' => 0,
                        'final_marked' => 0,
                        'final_obtained' => 0,
                        'final_maximum' => 0
                    ];
                }

                $maximum = (float)$aggregateRow['max_marks'];

                if ($aggregateRow['exam_type'] === 'CAT') {

                    $studentAggregate[$studentId]['cat_count']++;

                    $studentAggregate[$studentId]['cat_maximum'] += $maximum;

                    if ($aggregateRow['marks_obtained'] !== null) {

                        $studentAggregate[$studentId]['cat_marked']++;

                        $studentAggregate[$studentId]['cat_obtained'] +=
                            (float)$aggregateRow['marks_obtained'];
                    }

                } elseif ($aggregateRow['exam_type'] === 'Final') {

                    $studentAggregate[$studentId]['final_count']++;

                    $studentAggregate[$studentId]['final_maximum'] += $maximum;

                    if ($aggregateRow['marks_obtained'] !== null) {

                        $studentAggregate[$studentId]['final_marked']++;

                        $studentAggregate[$studentId]['final_obtained'] +=
                            (float)$aggregateRow['marks_obtained'];
                    }
                }
            }

            // Calculate overall unit results.
            foreach ($students as $student) {

                $studentId = (int)$student['student_id'];

                if (
                    $student['registration_status'] !== 'registered'
                ) {
                    continue;
                }

                $data = $studentAggregate[$studentId] ?? [
                    'cat_count' => 0,
                    'cat_marked' => 0,
                    'cat_obtained' => 0,
                    'cat_maximum' => 0,
                    'final_count' => 0,
                    'final_marked' => 0,
                    'final_obtained' => 0,
                    'final_maximum' => 0
                ];

                $catComplete = (
                    $data['cat_count'] > 0 &&
                    $data['cat_marked'] === $data['cat_count'] &&
                    $data['cat_maximum'] > 0
                );

                $finalComplete = (
                    $data['final_count'] === 1 &&
                    $data['final_marked'] === 1 &&
                    $data['final_maximum'] > 0
                );

                $catPercentage = null;
                $catContribution = null;
                $finalPercentage = null;
                $finalContribution = null;
                $overall = null;
                $overallGrade = null;
                $overallRemarks = null;

                if ($data['cat_maximum'] > 0) {

                    $catPercentage =
                        ($data['cat_obtained'] / $data['cat_maximum']) * 100;

                    $catContribution = $catPercentage * 0.30;
                }

                if ($data['final_maximum'] > 0) {

                    $finalPercentage =
                        ($data['final_obtained'] / $data['final_maximum']) * 100;

                    $finalContribution = $finalPercentage * 0.70;
                }

                if ($catComplete && $finalComplete) {

                    $overall = $catContribution + $finalContribution;

                    $overallGradeRecord = getGrade($pdo, $overall);

                    if ($overallGradeRecord) {

                        $overallGrade = $overallGradeRecord['grade'];

                        $overallRemarks = $overallGradeRecord['remarks'];
                    }
                }

                $unitResults[$studentId] = [
                    'cat_count' => $data['cat_count'],
                    'cat_marked' => $data['cat_marked'],
                    'cat_obtained' => $data['cat_obtained'],
                    'cat_maximum' => $data['cat_maximum'],
                    'cat_percentage' => $catPercentage,
                    'cat_contribution' => $catContribution,

                    'final_count' => $data['final_count'],
                    'final_marked' => $data['final_marked'],
                    'final_obtained' => $data['final_obtained'],
                    'final_maximum' => $data['final_maximum'],
                    'final_percentage' => $finalPercentage,
                    'final_contribution' => $finalContribution,

                    'overall' => $overall,
                    'grade' => $overallGrade,
                    'remarks' => $overallRemarks,
                    'complete' => ($catComplete && $finalComplete)
                ];
            }
        }
    }
}

// Examination statistics.
$totalStudents = count($students);
$registeredStudents = 0;
$withdrawnStudents = 0;
$markedStudents = 0;

foreach ($students as $student) {

    if ($student['registration_status'] === 'registered') {

        $registeredStudents++;

        if ($student['marks_obtained'] !== null) {
            $markedStudents++;
        }

    } else {

        $withdrawnStudents++;
    }
}

$pendingStudents = $registeredStudents - $markedStudents;

$completionPercentage = $registeredStudents > 0
    ? round(($markedStudents / $registeredStudents) * 100)
    : 0;

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Examination Marks | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c49a35;
            --gold-light: #f7efd9;
            --text: #263445;
            --muted: #718096;
            --border: #e5eaf0;
            --background: #f4f6f9;
            --white: #ffffff;
            --green: #16803c;
            --red: #bd2525;
        }

        * {
            box-sizing: border-box;
        }

        body {
            background: var(--background);
            color: var(--text);
        }

        .marks-container {
            width: min(1280px, calc(100% - 36px));
            margin: 35px auto 55px;
        }

        .marks-header {
            position: relative;
            overflow: hidden;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
            padding: 30px;
            margin-bottom: 25px;
            border-radius: 14px;
            background: linear-gradient(120deg, var(--navy), var(--navy-light));
            color: white;
            box-shadow: 0 8px 24px rgba(16, 36, 58, .12);
        }

        .marks-header::after {
            content: "";
            position: absolute;
            width: 220px;
            height: 220px;
            right: -75px;
            top: -110px;
            border: 30px solid rgba(196, 154, 53, .12);
            border-radius: 50%;
            pointer-events: none;
        }

        .header-content,
        .header-actions {
            position: relative;
            z-index: 1;
        }

        .header-content h1 {
            color: white;
            font-size: clamp(23px, 3vw, 30px);
            margin: 0 0 8px;
        }

        .header-content p {
            color: rgba(255,255,255,.78);
            margin: 0;
            font-size: 14px;
        }

        .btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            padding: 11px 17px;
            border: none;
            border-radius: 7px;
            cursor: pointer;
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
            transition: .2s ease;
        }

        .btn-primary {
            background: var(--navy);
            color: white;
        }

        .btn-primary:hover {
            background: var(--navy-light);
            transform: translateY(-1px);
        }

        .btn-gold {
            background: var(--gold);
            color: var(--navy);
        }

        .btn-gold:hover {
            background: #d5ae53;
            transform: translateY(-1px);
        }

        .btn-back {
            background: rgba(255,255,255,.12);
            border: 1px solid rgba(255,255,255,.3);
            color: white;
        }

        .btn-back:hover {
            background: rgba(255,255,255,.2);
        }

        .alert {
            padding: 15px 18px;
            margin-bottom: 20px;
            border-radius: 9px;
            font-size: 14px;
            line-height: 1.6;
            border-left: 4px solid transparent;
        }

        .alert-success {
            background: #e8f7ed;
            color: #17652d;
            border-left-color: #229b4d;
        }

        .alert-error {
            background: #fff0f0;
            color: #a32020;
            border-left-color: #d93030;
        }

        .panel {
            background: var(--white);
            padding: 24px;
            margin-bottom: 22px;
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(16, 36, 58, .045);
        }

        .panel-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 20px;
        }

        .panel-heading h2 {
            color: var(--navy);
            font-size: 19px;
            margin: 0;
        }

        .panel-description {
            color: var(--muted);
            font-size: 13px;
            margin: 6px 0 0;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            margin-bottom: 8px;
            color: var(--text);
            font-size: 13px;
            font-weight: 700;
        }

        select,
        input[type="number"] {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #d7dee7;
            border-radius: 7px;
            background: white;
            color: var(--text);
            font-size: 14px;
            outline: none;
            transition: border-color .2s, box-shadow .2s;
        }

        select:focus,
        input[type="number"]:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(196, 154, 53, .13);
        }

        .exam-select {
            width: 100%;
        }

        .select-actions {
            display: flex;
            justify-content: flex-end;
        }

        .exam-details-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
        }

        .detail-card {
            padding: 17px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 9px;
            min-width: 0;
        }

        .detail-label {
            display: block;
            margin-bottom: 8px;
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
        }

        .detail-value {
            display: block;
            color: var(--navy);
            font-size: 15px;
            font-weight: 750;
            overflow-wrap: anywhere;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 22px;
        }

        .stat-card {
            background: white;
            padding: 19px;
            border: 1px solid var(--border);
            border-radius: 11px;
            box-shadow: 0 3px 12px rgba(16, 36, 58, .04);
        }

        .stat-label {
            color: var(--muted);
            font-size: 12px;
            font-weight: 650;
            margin-bottom: 9px;
        }

        .stat-value {
            color: var(--navy);
            font-size: 27px;
            line-height: 1.2;
            font-weight: 800;
        }

        .stat-note {
            margin-top: 7px;
            color: var(--muted);
            font-size: 11px;
        }

        .progress-section {
            margin-top: 22px;
        }

        .progress-header {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 9px;
            font-size: 13px;
            font-weight: 700;
        }

        .progress-header span:last-child {
            color: var(--green);
        }

        .progress-track {
            height: 9px;
            width: 100%;
            background: #edf0f4;
            border-radius: 20px;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #188449, #39ad68);
            border-radius: 20px;
            transition: width .3s ease;
        }

        .status-badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
        }

        .status-registered,
        .status-marked {
            background: #e8f7ed;
            color: #17652d;
        }

        .status-withdrawn {
            background: #fff0f0;
            color: #a32020;
        }

        .status-pending {
            background: #fff5df;
            color: #956400;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--border);
            border-radius: 9px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        th,
        td {
            padding: 14px 13px;
            text-align: left;
            border-bottom: 1px solid #edf0f4;
            font-size: 13px;
            vertical-align: middle;
        }

        th {
            background: var(--navy);
            color: white;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        tbody tr {
            transition: background .15s ease;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .student-name {
            color: var(--navy);
            font-weight: 700;
        }

        .admission-number {
            color: var(--muted);
            font-weight: 600;
        }

        .marks-input {
            width: 110px !important;
            padding: 9px 10px !important;
        }

        .grade {
            font-weight: 800;
        }

        .grade-distinction {
            color: #16803c;
        }

        .grade-credit {
            color: #1769aa;
        }

        .grade-pass {
            color: #a66b00;
        }

        .grade-fail {
            color: #bd2525;
        }

        .remarks {
            color: #526174;
        }

        .empty {
            text-align: center;
            padding: 35px 20px;
            color: var(--muted);
        }

        .empty strong {
            display: block;
            margin-bottom: 6px;
            color: var(--navy);
        }

        .save-form {
            margin: 0;
        }

        .save-button {
            white-space: nowrap;
            padding: 9px 13px;
            font-size: 12px;
        }

        .grading-table {
            max-width: 650px;
            min-width: 0;
        }

        .grading-table td,
        .grading-table th {
            padding: 12px 14px;
        }

        .grading-note {
            margin-top: 13px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .calculation-note {
            padding: 17px;
            margin-bottom: 20px;
            border: 1px solid #eadbb6;
            border-radius: 9px;
            background: #fffaf0;
            color: #66501e;
            font-size: 13px;
            line-height: 1.7;
        }

        .calculation-note strong {
            color: var(--navy);
        }

        .unit-score {
            font-size: 15px;
            font-weight: 800;
            color: var(--navy);
        }

        .unit-score-pending {
            color: #956400;
            font-size: 12px;
            font-weight: 700;
        }

        .component-detail {
            display: block;
            margin-top: 4px;
            color: var(--muted);
            font-size: 11px;
        }

        .page-footer {
            text-align: center;
            padding: 18px 10px;
            color: var(--muted);
            font-size: 12px;
        }

        @media (max-width: 900px) {

            .exam-details-grid,
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {

            .marks-container {
                width: calc(100% - 22px);
                margin: 18px auto 35px;
            }

            .marks-header {
                padding: 23px 19px;
                border-radius: 11px;
            }

            .header-actions {
                width: 100%;
            }

            .header-actions .btn {
                width: 100%;
            }

            .panel {
                padding: 17px;
                margin-bottom: 16px;
            }

            .panel-heading h2 {
                font-size: 17px;
            }

            .exam-details-grid,
            .stats-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .detail-card,
            .stat-card {
                padding: 13px;
            }

            .detail-value {
                font-size: 13px;
            }

            .stat-value {
                font-size: 23px;
            }

            .select-actions .btn {
                width: 100%;
            }

            .grading-table {
                min-width: 500px;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="marks-container">

    <div class="marks-header">

        <div class="header-content">

            <h1>Examination Marks Entry</h1>

            <p>
                Enter examination marks and monitor the overall unit result.
            </p>

        </div>

        <div class="header-actions">

            <a href="dashboard.php" class="btn btn-back">
                &#8592; Back to Dashboard
            </a>

        </div>

    </div>

    <?php if ($message): ?>

        <div class="alert alert-success">
            <strong>Success:</strong>
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="alert alert-error">
            <strong>Attention:</strong>
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- EXAMINATION SELECTION -->

    <div class="panel">

        <div class="panel-heading">

            <div>

                <h2>Select Examination</h2>

                <p class="panel-description">
                    Choose a CAT, Final or another examination to enter its marks.
                </p>

            </div>

        </div>

        <form method="GET">

            <div class="form-group">

                <label for="exam_id">
                    Choose Examination
                </label>

                <select
                    name="exam_id"
                    id="exam_id"
                    class="exam-select"
                    required
                >

                    <option value="">
                        -- Select Examination --
                    </option>

                    <?php foreach ($examinations as $exam): ?>

                        <option
                            value="<?= (int)$exam['id'] ?>"
                            <?= $examId == $exam['id'] ? 'selected' : '' ?>
                        >

                            <?= e($exam['exam_title']) ?>
                            |
                            <?= e($exam['course_name']) ?>
                            |
                            <?= e($exam['unit_code'] ?? 'Legacy examination') ?>
                            |
                            <?= e($exam['exam_type']) ?>
                            |
                            <?= e($exam['academic_year']) ?>
                            |
                            <?= e($exam['semester']) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="select-actions">

                <button type="submit" class="btn btn-primary">
                    Load Examination
                </button>

            </div>

        </form>

    </div>

    <?php if ($examId && !$selectedExam): ?>

        <div class="alert alert-error">
            The selected examination could not be found, or its results have already been published.
            Please select another examination.
        </div>

    <?php endif; ?>

    <?php if ($selectedExam): ?>

        <!-- EXAMINATION DETAILS -->

        <div class="panel">

            <div class="panel-heading">

                <div>

                    <h2>Examination Details</h2>

                    <p class="panel-description">
                        Overview of the selected examination.
                    </p>

                </div>

                <span class="status-badge status-registered">
                    <?= e(ucfirst($selectedExam['status'])) ?>
                </span>

            </div>

            <div class="exam-details-grid">

                <div class="detail-card">

                    <span class="detail-label">Examination</span>

                    <span class="detail-value">
                        <?= e($selectedExam['exam_title']) ?>
                    </span>

                </div>

                <div class="detail-card">

                    <span class="detail-label">Course</span>

                    <span class="detail-value">
                        <?= e($selectedExam['course_name']) ?>
                    </span>

                </div>

                <div class="detail-card">

                    <span class="detail-label">Unit Code</span>

                    <span class="detail-value">
                        <?= e($selectedExam['unit_code'] ?? 'Legacy examination') ?>
                    </span>

                </div>

                <div class="detail-card">

                    <span class="detail-label">Unit Name</span>

                    <span class="detail-value">
                        <?= e($selectedExam['unit_name'] ?? 'Not assigned') ?>
                    </span>

                </div>

                <div class="detail-card">

                    <span class="detail-label">Academic Year</span>

                    <span class="detail-value">
                        <?= e($selectedExam['academic_year']) ?>
                    </span>

                </div>

                <div class="detail-card">

                    <span class="detail-label">Semester</span>

                    <span class="detail-value">
                        <?= e($selectedExam['semester']) ?>
                    </span>

                </div>

                <div class="detail-card">

                    <span class="detail-label">Examination Type</span>

                    <span class="detail-value">
                        <?= e($selectedExam['exam_type']) ?>
                    </span>

                </div>

                <div class="detail-card">

                    <span class="detail-label">Maximum Marks</span>

                    <span class="detail-value">
                        <?= e($selectedExam['max_marks']) ?>
                    </span>

                </div>

            </div>

        </div>

        <!-- UNIT CALCULATION EXPLANATION -->

        <?php if (!empty($selectedExam['unit_id'])): ?>

            <div class="panel">

                <div class="panel-heading">

                    <div>

                        <h2>Unit Result Calculation</h2>

                        <p class="panel-description">
                            The overall unit result combines CAT performance and the Final examination.
                        </p>

                    </div>

                </div>

                <div class="calculation-note">

                    <strong>CAT component: 30%</strong><br>

                    All CAT marks are added together and converted into a percentage.
                    That percentage contributes 30 marks towards the overall unit result.

                    <br><br>

                    <strong>Final examination component: 70%</strong><br>

                    The Final examination percentage contributes 70 marks towards the overall unit result.

                    <br><br>

                    <strong>Formula:</strong><br>

                    CAT contribution = (Total CAT marks obtained / Total CAT maximum marks) × 30

                    <br>

                    Final contribution = (Final marks obtained / Final maximum marks) × 70

                    <br>

                    Overall unit result = CAT contribution + Final contribution

                </div>

                <div class="exam-details-grid">

                    <div class="detail-card">

                        <span class="detail-label">CAT Examinations</span>

                        <span class="detail-value">
                            <?= number_format($unitResultSummary['total_cats']) ?>
                        </span>

                    </div>

                    <div class="detail-card">

                        <span class="detail-label">CAT Weight</span>

                        <span class="detail-value">30%</span>

                    </div>

                    <div class="detail-card">

                        <span class="detail-label">Final Examination</span>

                        <span class="detail-value">
                            <?= $unitResultSummary['final_exists'] ? 'Created' : 'Not created' ?>
                        </span>

                    </div>

                    <div class="detail-card">

                        <span class="detail-label">Final Weight</span>

                        <span class="detail-value">70%</span>

                    </div>

                </div>

            </div>

        <?php else: ?>

            <div class="alert alert-error">

                <strong>Legacy examination:</strong>

                This examination is not linked to a course unit.
                Its individual marks can still be entered, but it will not contribute
                to the automatic unit calculation.

            </div>

        <?php endif; ?>

        <!-- STATISTICS -->

        <div class="stats-grid">

            <div class="stat-card">

                <div class="stat-label">Registered Students</div>

                <div class="stat-value">
                    <?= number_format($registeredStudents) ?>
                </div>

                <div class="stat-note">
                    Active examination registrations
                </div>

            </div>

            <div class="stat-card">

                <div class="stat-label">Marks Entered</div>

                <div class="stat-value">
                    <?= number_format($markedStudents) ?>
                </div>

                <div class="stat-note">
                    Students with recorded marks
                </div>

            </div>

            <div class="stat-card">

                <div class="stat-label">Pending Marks</div>

                <div class="stat-value">
                    <?= number_format($pendingStudents) ?>
                </div>

                <div class="stat-note">
                    Students awaiting marks entry
                </div>

            </div>

            <div class="stat-card">

                <div class="stat-label">Withdrawn Students</div>

                <div class="stat-value">
                    <?= number_format($withdrawnStudents) ?>
                </div>

                <div class="stat-note">
                    Inactive registrations
                </div>

            </div>

        </div>

        <!-- MARKS PROGRESS -->

        <div class="panel">

            <div class="panel-heading">

                <div>

                    <h2>Marks Entry Progress</h2>

                    <p class="panel-description">
                        Completion for the currently selected examination.
                    </p>

                </div>

            </div>

            <div class="progress-section">

                <div class="progress-header">

                    <span>Completion</span>

                    <span><?= $completionPercentage ?>%</span>

                </div>

                <div class="progress-track">

                    <div
                        class="progress-fill"
                        style="width: <?= $completionPercentage ?>%;"
                    ></div>

                </div>

            </div>

        </div>

        <!-- STUDENT MARKS TABLE -->

        <div class="panel">

            <div class="panel-heading">

                <div>

                    <h2>Student Marks</h2>

                    <p class="panel-description">
                        Enter marks for this examination. The unit result is calculated separately using all CATs and the Final examination.
                    </p>

                </div>

                <span class="status-badge status-pending">
                    <?= number_format($pendingStudents) ?> Pending
                </span>

            </div>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>#</th>

                            <th>Student Name</th>

                            <th>Admission Number</th>

                            <th>Registration</th>

                            <th>Exam Marks</th>

                            <th>Exam Grade</th>

                            <th>Remarks</th>

                            <?php if (!empty($selectedExam['unit_id'])): ?>

                                <th>CAT Progress</th>

                                <th>Final Progress</th>

                                <th>Overall Unit Result</th>

                            <?php endif; ?>

                            <th>Action</th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php if (empty($students)): ?>

                        <tr>

                            <td
                                colspan="<?= !empty($selectedExam['unit_id']) ? 11 : 8 ?>"
                                class="empty"
                            >

                                <strong>No students found</strong>

                                No students are registered for this examination.

                            </td>

                        </tr>

                    <?php else: ?>

                        <?php foreach ($students as $index => $student): ?>

                            <?php

                            $gradeClass = '';

                            $gradeName = strtoupper(
                                (string)($student['grade'] ?? '')
                            );

                            if ($gradeName === 'DISTINCTION') {
                                $gradeClass = 'grade-distinction';

                            } elseif ($gradeName === 'CREDIT') {
                                $gradeClass = 'grade-credit';

                            } elseif ($gradeName === 'PASS') {
                                $gradeClass = 'grade-pass';

                            } elseif ($gradeName === 'FAIL') {
                                $gradeClass = 'grade-fail';
                            }

                            $isRegistered = (
                                $student['registration_status'] === 'registered'
                            );

                            $hasMarks = (
                                $student['marks_obtained'] !== null
                            );

                            $formId = 'save-marks-' .
                                (int)$student['registration_id'];

                            $unitResult = $unitResults[
                                (int)$student['student_id']
                            ] ?? null;

                            $unitGradeClass = '';

                            if ($unitResult && $unitResult['grade']) {

                                $unitGradeName = strtoupper(
                                    $unitResult['grade']
                                );

                                if ($unitGradeName === 'DISTINCTION') {
                                    $unitGradeClass = 'grade-distinction';

                                } elseif ($unitGradeName === 'CREDIT') {
                                    $unitGradeClass = 'grade-credit';

                                } elseif ($unitGradeName === 'PASS') {
                                    $unitGradeClass = 'grade-pass';

                                } elseif ($unitGradeName === 'FAIL') {
                                    $unitGradeClass = 'grade-fail';
                                }
                            }

                            ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td class="student-name">
                                    <?= e($student['full_name']) ?>
                                </td>

                                <td class="admission-number">
                                    <?= e($student['admission_number']) ?>
                                </td>

                                <td>

                                    <?php if ($isRegistered): ?>

                                        <span class="status-badge status-registered">
                                            Registered
                                        </span>

                                    <?php else: ?>

                                        <span class="status-badge status-withdrawn">
                                            Withdrawn
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <?php if ($isRegistered): ?>

                                        <input
                                            type="number"
                                            name="marks_obtained"
                                            form="<?= e($formId) ?>"
                                            class="marks-input"
                                            min="0"
                                            max="<?= e($selectedExam['max_marks']) ?>"
                                            step="0.01"
                                            value="<?= e($student['marks_obtained'] ?? '') ?>"
                                            placeholder="Enter marks"
                                            required
                                        >

                                    <?php else: ?>

                                        <span class="remarks">-</span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <?php if ($student['grade']): ?>

                                        <span class="grade <?= e($gradeClass) ?>">
                                            <?= e($student['grade']) ?>
                                        </span>

                                    <?php else: ?>

                                        <span class="remarks">Not graded</span>

                                    <?php endif; ?>

                                </td>

                                <td class="remarks">
                                    <?= e($student['remarks'] ?? '-') ?>
                                </td>

                                <?php if (!empty($selectedExam['unit_id'])): ?>

                                    <td>

                                        <?php if ($unitResult): ?>

                                            <strong>
                                                <?= (int)$unitResult['cat_marked'] ?>
                                                /
                                                <?= (int)$unitResult['cat_count'] ?>
                                            </strong>

                                            <span class="component-detail">
                                                CATs entered
                                            </span>

                                            <?php if ($unitResult['cat_contribution'] !== null): ?>

                                                <span class="component-detail">
                                                    Contribution:
                                                    <?= number_format(
                                                        $unitResult['cat_contribution'],
                                                        2
                                                    ) ?>/30
                                                </span>

                                            <?php endif; ?>

                                        <?php else: ?>

                                            <span class="unit-score-pending">
                                                No CAT records
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <td>

                                        <?php if ($unitResult): ?>

                                            <strong>
                                                <?= (int)$unitResult['final_marked'] ?>
                                                /
                                                <?= (int)$unitResult['final_count'] ?>
                                            </strong>

                                            <span class="component-detail">
                                                Final entered
                                            </span>

                                            <?php if ($unitResult['final_contribution'] !== null): ?>

                                                <span class="component-detail">
                                                    Contribution:
                                                    <?= number_format(
                                                        $unitResult['final_contribution'],
                                                        2
                                                    ) ?>/70
                                                </span>

                                            <?php endif; ?>

                                        <?php else: ?>

                                            <span class="unit-score-pending">
                                                No Final records
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <td>

                                        <?php if (
                                            $unitResult &&
                                            $unitResult['complete']
                                        ): ?>

                                            <span class="unit-score">
                                                <?= number_format(
                                                    $unitResult['overall'],
                                                    2
                                                ) ?>/100
                                            </span>

                                            <span class="component-detail grade <?= e($unitGradeClass) ?>">
                                                <?= e($unitResult['grade']) ?>
                                            </span>

                                            <span class="component-detail">
                                                <?= e($unitResult['remarks']) ?>
                                            </span>

                                        <?php else: ?>

                                            <span class="unit-score-pending">
                                                Pending
                                            </span>

                                            <span class="component-detail">

                                                <?php if (!$unitResult || $unitResult['cat_count'] === 0): ?>

                                                    CATs not yet available.

                                                <?php elseif (
                                                    $unitResult['cat_marked'] <
                                                    $unitResult['cat_count']
                                                ): ?>

                                                    Awaiting all CAT marks.

                                                <?php elseif ($unitResult['final_count'] === 0): ?>

                                                    Final examination not created.

                                                <?php elseif (
                                                    $unitResult['final_marked'] === 0
                                                ): ?>

                                                    Awaiting Final marks.

                                                <?php else: ?>

                                                    Awaiting complete examination marks.

                                                <?php endif; ?>

                                            </span>

                                        <?php endif; ?>

                                    </td>

                                <?php endif; ?>

                                <td>

                                    <?php if ($isRegistered): ?>

                                        <form
                                            method="POST"
                                            action="exam_marks.php?exam_id=<?= (int)$selectedExam['id'] ?>"
                                            id="<?= e($formId) ?>"
                                            class="save-form"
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

                                            <input
                                                type="hidden"
                                                name="registration_id"
                                                value="<?= (int)$student['registration_id'] ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-gold save-button"
                                            >
                                                <?= $hasMarks ? 'Update Marks' : 'Save Marks' ?>
                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <span class="remarks">-</span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    <?php endif; ?>

    <!-- GRADING SCALE -->

    <div class="panel">

        <div class="panel-heading">

            <div>

                <h2>Xponent College Grading Scale</h2>

                <p class="panel-description">
                    Reference grading bands used for examination results.
                </p>

            </div>

        </div>

        <div class="table-wrapper">

            <table class="grading-table">

                <thead>

                    <tr>
                        <th>Grade</th>
                        <th>Percentage</th>
                        <th>Remarks</th>
                    </tr>

                </thead>

                <tbody>

                    <tr>
                        <td class="grade grade-distinction">DISTINCTION</td>
                        <td>70–100%</td>
                        <td>Distinction</td>
                    </tr>

                    <tr>
                        <td class="grade grade-credit">CREDIT</td>
                        <td>60–69%</td>
                        <td>Credit</td>
                    </tr>

                    <tr>
                        <td class="grade grade-pass">PASS</td>
                        <td>40–59%</td>
                        <td>Pass</td>
                    </tr>

                    <tr>
                        <td class="grade grade-fail">FAIL</td>
                        <td>0–39%</td>
                        <td>Fail</td>
                    </tr>

                </tbody>

            </table>

        </div>

        <p class="grading-note">

            Individual examination grades are calculated from the percentage
            achieved in that examination. The overall unit grade is calculated
            from the weighted CAT and Final examination components.

        </p>

    </div>

    <div class="page-footer">

        &copy; <?= date('Y') ?> Xponent Global Technical Training College.
        All rights reserved.

    </div>

</div>

<!-- SCROLL POSITION RESTORATION -->

<script>

(function () {

    const storageKey = 'xponent_exam_marks_scroll_position';

    let shouldRestore = false;
    let scrollSaveTimeout = null;

    if ('scrollRestoration' in history) {
        history.scrollRestoration = 'manual';
    }

    function saveScrollPosition() {

        try {

            sessionStorage.setItem(
                storageKey,
                String(window.scrollY || window.pageYOffset || 0)
            );

        } catch (error) {
            // Continue if session storage is unavailable.
        }
    }

    function restoreScrollPosition() {

        if (!shouldRestore) {
            return;
        }

        let savedPosition;

        try {

            savedPosition = sessionStorage.getItem(storageKey);

        } catch (error) {

            return;
        }

        if (savedPosition === null) {
            return;
        }

        const position = parseInt(savedPosition, 10);

        if (!Number.isFinite(position) || position < 0) {
            return;
        }

        requestAnimationFrame(function () {

            requestAnimationFrame(function () {

                window.scrollTo({
                    top: position,
                    left: 0,
                    behavior: 'instant'
                });

            });

        });
    }

    try {

        const navigationEntry =
            performance.getEntriesByType('navigation')[0];

        if (
            navigationEntry &&
            navigationEntry.type === 'back_forward'
        ) {

            shouldRestore = true;

        } else if (
            sessionStorage.getItem(storageKey) !== null
        ) {

            shouldRestore = true;
        }

    } catch (error) {

        shouldRestore = false;
    }

    window.addEventListener('scroll', function () {

        clearTimeout(scrollSaveTimeout);

        scrollSaveTimeout = setTimeout(function () {
            saveScrollPosition();
        }, 150);

    }, { passive: true });

    document.addEventListener('submit', function () {

        saveScrollPosition();

    }, true);

    window.addEventListener('beforeunload', saveScrollPosition);

    window.addEventListener('load', restoreScrollPosition);

    window.addEventListener('pageshow', function (event) {

        if (event.persisted) {

            shouldRestore = true;

            restoreScrollPosition();
        }

    });

})();

</script>

</body>
</html>
