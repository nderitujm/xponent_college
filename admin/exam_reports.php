<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

// Escape output
function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// --------------------------------------------------
// INITIALISE VARIABLES
// --------------------------------------------------

$submissions = [];
$selectedSubmission = null;
$students = [];

$submissionId = filter_input(
    INPUT_GET,
    'submission_id',
    FILTER_VALIDATE_INT
);

$totalRegistered = 0;
$totalMarked = 0;
$totalPassed = 0;
$totalFailed = 0;
$totalPercentage = 0;
$classAverage = 0;
$passRate = 0;
$pendingStudents = 0;
$completionRate = 0;

$isPublished = false;

// --------------------------------------------------
// LOAD UNIT MARK SUBMISSIONS
// --------------------------------------------------

$stmt = $pdo->query("
    SELECT
        ums.id,
        ums.unit_id,
        ums.lecturer_staff_id,
        ums.academic_year,
        ums.intake_month,
        ums.semester,
        ums.submission_status,
        ums.submitted_at,
        ums.reviewed_at,
        ums.published_at,

        cu.unit_code,
        cu.unit_name,

        c.course_name,

        u.full_name AS lecturer_name,

        COUNT(umi.id) AS student_count

    FROM unit_mark_submissions ums

    INNER JOIN course_units cu
        ON cu.id = ums.unit_id

    INNER JOIN courses c
        ON c.id = cu.course_id

    LEFT JOIN staff_profiles staff
        ON staff.id = ums.lecturer_staff_id

    LEFT JOIN users u
        ON u.id = staff.user_id

    LEFT JOIN unit_mark_submission_items umi
        ON umi.submission_id = ums.id

    GROUP BY
        ums.id,
        ums.unit_id,
        ums.lecturer_staff_id,
        ums.academic_year,
        ums.intake_month,
        ums.semester,
        ums.submission_status,
        ums.submitted_at,
        ums.reviewed_at,
        ums.published_at,
        cu.unit_code,
        cu.unit_name,
        c.course_name,
        u.full_name

    ORDER BY
        ums.academic_year DESC,
        ums.id DESC
");

$submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// LOAD SELECTED SUBMISSION
// --------------------------------------------------

if ($submissionId && $submissionId > 0) {

    $stmt = $pdo->prepare("
        SELECT
            ums.*,

            cu.unit_code,
            cu.unit_name,

            c.course_name,

            u.full_name AS lecturer_name

        FROM unit_mark_submissions ums

        INNER JOIN course_units cu
            ON cu.id = ums.unit_id

        INNER JOIN courses c
            ON c.id = cu.course_id

        LEFT JOIN staff_profiles staff
            ON staff.id = ums.lecturer_staff_id

        LEFT JOIN users u
            ON u.id = staff.user_id

        WHERE ums.id = ?

        LIMIT 1
    ");

    $stmt->execute([$submissionId]);

    $selectedSubmission = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($selectedSubmission) {

        $isPublished =
            $selectedSubmission['submission_status'] === 'published';

        // --------------------------------------------------
        // LOAD STUDENT RESULTS ONLY AFTER PUBLICATION
        // --------------------------------------------------

        if ($isPublished) {

            $stmt = $pdo->prepare("
                SELECT

                    umi.id AS submission_item_id,

                    sp.admission_number,

                    u.full_name,

                    umi.cat_average,

                    umi.final_marks,

                    umi.final_max_marks,

                    umi.overall_marks,

                    umi.grade,

                    umi.remarks,

                    (
                        SELECT COUNT(*)
                        FROM unit_mark_cat_scores cs
                        WHERE cs.submission_item_id = umi.id
                    ) AS cat_count,

                    (
                        SELECT GROUP_CONCAT(
                            CONCAT(
                                'CAT ',
                                cs.cat_number,
                                ': ',
                                FORMAT(cs.marks_obtained, 2),
                                '/',
                                FORMAT(cs.max_marks, 2)
                            )
                            ORDER BY cs.cat_number
                            SEPARATOR '; '
                        )
                        FROM unit_mark_cat_scores cs
                        WHERE cs.submission_item_id = umi.id
                    ) AS cat_details

                FROM unit_mark_submission_items umi

                INNER JOIN enrolments en
                    ON en.id = umi.enrolment_id

                INNER JOIN student_profiles sp
                    ON sp.id = en.student_id

                INNER JOIN users u
                    ON u.id = sp.user_id

                WHERE umi.submission_id = ?

                ORDER BY u.full_name ASC
            ");

            $stmt->execute([$submissionId]);

            $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // --------------------------------------------------
            // CALCULATE CLASS STATISTICS
            // --------------------------------------------------

            $totalRegistered = count($students);

            foreach ($students as &$student) {

                $student['percentage'] = null;
                $student['performance'] = 'Not Marked';

                if ($student['overall_marks'] !== null) {

                    $percentage = (float)$student['overall_marks'];

                    $student['percentage'] = $percentage;

                    $student['performance'] =
                        $percentage < 40 ? 'FAIL' : 'PASS';

                    $totalMarked++;

                    $totalPercentage += $percentage;

                    if ($percentage < 40) {

                        $totalFailed++;

                    } else {

                        $totalPassed++;
                    }
                }
            }

            unset($student);

            if ($totalMarked > 0) {

                $classAverage =
                    $totalPercentage / $totalMarked;

                $passRate =
                    ($totalPassed / $totalMarked) * 100;
            }

            $pendingStudents =
                $totalRegistered - $totalMarked;

            $completionRate = $totalRegistered > 0
                ? ($totalMarked / $totalRegistered) * 100
                : 0;
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Unit Examination Reports | Xponent Global</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c49a3a;
            --gold-dark: #a77c20;
            --background: #f4f6f9;
            --text: #29384a;
            --muted: #788598;
            --border: #e5eaf0;
            --green: #16834a;
            --red: #c0392b;
            --orange: #b7791f;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            font-family: Arial, Helvetica, sans-serif;
            color: var(--text);
        }

        .container {
            width: 100%;
            max-width: 1380px;
            margin: 30px auto;
            padding: 0 25px 40px;
        }

        /* HEADER */

        .page-header {
            background: linear-gradient(
                120deg,
                var(--navy),
                var(--navy-light)
            );
            padding: 30px;
            border-radius: 13px;
            color: #fff;
            margin-bottom: 25px;
            position: relative;
            overflow: hidden;
            box-shadow: 0 5px 18px rgba(16,36,58,0.12);
        }

        .page-header::after {
            content: "";
            position: absolute;
            width: 230px;
            height: 230px;
            border: 35px solid rgba(255,255,255,0.045);
            border-radius: 50%;
            right: -65px;
            top: -110px;
        }

        .header-content {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
            position: relative;
            z-index: 1;
        }

        .header-title h1 {
            color: #fff;
            font-size: 25px;
            margin: 0 0 9px;
            font-weight: 750;
        }

        .header-title p {
            color: #d3dce8;
            font-size: 13px;
            margin: 0;
        }

        .header-line {
            width: 55px;
            height: 4px;
            background: var(--gold);
            border-radius: 10px;
            margin-top: 18px;
        }

        .back-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 11px 17px;
            color: #fff;
            text-decoration: none;
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.18);
            border-radius: 7px;
            font-size: 13px;
            font-weight: 650;
            transition: 0.2s;
        }

        .back-link:hover {
            background: var(--gold);
            color: #fff;
        }

        /* PANELS */

        .panel {
            background: #fff;
            padding: 25px;
            border-radius: 11px;
            border: 1px solid var(--border);
            margin-bottom: 23px;
            box-shadow: 0 3px 13px rgba(16,36,58,0.045);
        }

        .section-title {
            color: var(--navy);
            font-size: 18px;
            margin: 0 0 8px;
            font-weight: 750;
        }

        .section-description {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
            margin: 0 0 22px;
        }

        /* SELECTION */

        .selection-form {
            display: flex;
            align-items: flex-end;
            gap: 15px;
            flex-wrap: wrap;
        }

        .form-group {
            flex: 1;
            min-width: 250px;
        }

        .form-group label {
            display: block;
            margin-bottom: 9px;
            color: var(--navy);
            font-size: 13px;
            font-weight: 700;
        }

        select {
            width: 100%;
            padding: 13px 14px;
            border: 1px solid #d8dee7;
            border-radius: 7px;
            background: #fff;
            color: var(--text);
            font-size: 13px;
            outline: none;
        }

        select:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(196,154,58,0.12);
        }

        /* BUTTONS */

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 13px 20px;
            border: none;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            transition: 0.2s;
        }

        .btn-gold {
            background: var(--gold);
            color: #fff;
        }

        .btn-gold:hover {
            background: var(--gold-dark);
            transform: translateY(-1px);
        }

        .btn-navy {
            background: var(--navy);
            color: #fff;
        }

        .btn-navy:hover {
            background: var(--navy-light);
        }

        /* UNIT INFORMATION */

        .exam-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
            padding-bottom: 20px;
            margin-bottom: 20px;
            border-bottom: 1px solid var(--border);
        }

        .exam-heading h2 {
            margin: 0 0 7px;
            color: var(--navy);
            font-size: 21px;
        }

        .exam-heading p {
            color: var(--muted);
            font-size: 13px;
            margin: 0;
        }

        .publication-badge {
            display: inline-block;
            padding: 8px 13px;
            border-radius: 30px;
            background: #fff4dc;
            color: #956c17;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .publication-badge.published {
            background: #e8f6ee;
            color: var(--green);
        }

        .publication-badge.returned {
            background: #fff0ee;
            color: var(--red);
        }

        .publication-badge.approved {
            background: #eaf1fa;
            color: #285c96;
        }

        .exam-details {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
        }

        .detail-box {
            padding: 16px;
            border: 1px solid #edf0f4;
            background: #f8fafc;
            border-radius: 8px;
            min-width: 0;
        }

        .detail-label {
            display: block;
            color: var(--muted);
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin-bottom: 7px;
        }

        .detail-value {
            color: var(--navy);
            font-size: 14px;
            font-weight: 750;
            overflow-wrap: anywhere;
        }

        /* SUMMARY */

        .summary-heading {
            margin: 28px 0 15px;
            color: var(--navy);
            font-size: 18px;
        }

        .summary {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }

        .summary-card {
            background: #fff;
            padding: 19px;
            border: 1px solid var(--border);
            border-radius: 10px;
            display: flex;
            align-items: center;
            gap: 14px;
            box-shadow: 0 3px 10px rgba(16,36,58,0.035);
        }

        .summary-icon {
            width: 45px;
            height: 45px;
            flex-shrink: 0;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 21px;
            font-weight: bold;
        }

        .icon-blue {
            background: #eaf1fa;
            color: #285c96;
        }

        .icon-green {
            background: #e8f6ee;
            color: var(--green);
        }

        .icon-red {
            background: #fff0ee;
            color: var(--red);
        }

        .icon-gold {
            background: #fff5df;
            color: #a77c20;
        }

        .icon-purple {
            background: #f0ebfa;
            color: #7652a5;
        }

        .icon-teal {
            background: #e6f5f4;
            color: #187b75;
        }

        .summary-content {
            min-width: 0;
        }

        .summary-card h4 {
            margin: 0 0 5px;
            color: var(--muted);
            font-size: 11px;
            font-weight: 700;
        }

        .summary-card strong {
            font-size: 24px;
            color: var(--navy);
            line-height: 1.2;
        }

        /* PROGRESS */

        .progress-panel {
            padding: 19px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 9px;
            margin-bottom: 27px;
        }

        .progress-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 12px;
        }

        .progress-header strong {
            font-size: 13px;
            color: var(--navy);
        }

        .progress-percent {
            color: var(--green);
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
            width: <?= (int)round($completionRate) ?>%;
            background: linear-gradient(90deg, #18824d, #4ab77c);
            border-radius: 20px;
        }

        .progress-panel p {
            color: var(--muted);
            font-size: 12px;
            margin: 10px 0 0;
        }

        /* TABLE */

        .table-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }

        .table-heading h3 {
            color: var(--navy);
            font-size: 17px;
            margin: 0;
        }

        .record-count {
            color: var(--muted);
            font-size: 12px;
            font-weight: 650;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--border);
            border-radius: 9px;
        }

        table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
            background: #fff;
        }

        th {
            background: var(--navy);
            color: #fff;
            padding: 15px 12px;
            text-align: left;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            white-space: nowrap;
        }

        td {
            padding: 14px 12px;
            border-bottom: 1px solid #edf0f4;
            text-align: left;
            color: #526074;
            font-size: 13px;
            vertical-align: middle;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        .student-name {
            color: var(--navy);
            font-weight: 700;
        }

        .admission-number {
            font-weight: 650;
            white-space: nowrap;
        }

        .marks {
            color: var(--navy);
            font-weight: 750;
            white-space: nowrap;
        }

        .grade-badge {
            display: inline-block;
            min-width: 32px;
            padding: 5px 9px;
            text-align: center;
            border-radius: 5px;
            background: #edf2f8;
            color: var(--navy);
            font-weight: 800;
        }

        .performance-badge {
            display: inline-flex;
            align-items: center;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .pass {
            color: #167443;
            background: #e8f6ee;
        }

        .fail {
            color: #b52d24;
            background: #fff0ee;
        }

        .pending {
            color: #956c17;
            background: #fff5df;
        }

        .empty-state {
            text-align: center;
            padding: 35px 15px;
            color: var(--muted);
        }

        .cat-details {
            min-width: 180px;
            max-width: 260px;
            white-space: normal;
            line-height: 1.6;
            font-size: 11px;
        }

        /* REPORT ACTIONS */

        .report-actions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
            margin-top: 22px;
            padding-top: 20px;
            border-top: 1px solid var(--border);
        }

        .report-note {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.5;
        }

        .report-footer {
            margin-top: 24px;
            padding-top: 17px;
            border-top: 1px solid var(--border);
            color: var(--muted);
            font-size: 11px;
            line-height: 1.6;
        }

        /* RESPONSIVE */

        @media (max-width: 850px) {

            .summary {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .exam-details {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {

            .container {
                padding: 0 13px 30px;
                margin-top: 15px;
            }

            .page-header {
                padding: 23px 18px;
            }

            .header-title h1 {
                font-size: 20px;
            }

            .panel {
                padding: 19px 15px;
            }

            .summary {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .exam-details {
                grid-template-columns: 1fr;
            }

            .form-group {
                min-width: 100%;
            }

            .selection-form .btn {
                width: 100%;
            }

            .report-actions {
                align-items: stretch;
            }

            .report-actions .btn {
                width: 100%;
            }
        }

        /* PRINT */

        @media print {

            body {
                background: #fff !important;
                color: #000;
            }

            .page-header,
            .selection-panel,
            .no-print {
                display: none !important;
            }

            .container {
                max-width: none;
                width: 100%;
                padding: 0;
                margin: 0;
            }

            .panel {
                box-shadow: none;
                border: 1px solid #ddd;
                padding: 15px;
                margin-bottom: 12px;
            }

            .summary {
                grid-template-columns: repeat(3, 1fr);
                gap: 8px;
            }

            .summary-card {
                box-shadow: none;
                border: 1px solid #ddd;
                padding: 10px;
            }

            .summary-icon {
                display: none;
            }

            .summary-card strong {
                font-size: 17px;
            }

            .summary-card h4 {
                font-size: 10px;
            }

            .exam-details {
                grid-template-columns: repeat(3, 1fr);
            }

            .detail-box {
                padding: 9px;
            }

            .table-wrapper {
                overflow: visible;
                border: none;
            }

            table {
                min-width: 0;
                width: 100%;
            }

            th {
                background: var(--navy) !important;
                color: white !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                padding: 8px 5px;
            }

            td {
                padding: 7px 5px;
                font-size: 9px;
            }

            tr {
                break-inside: avoid;
            }

            .progress-panel {
                break-inside: avoid;
            }

            @page {
                size: landscape;
                margin: 12mm;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="container">

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div class="header-content">

            <div class="header-title">

                <h1>Unit Examination Reports</h1>

                <p>
                    Academic performance analysis and published unit results
                </p>

                <div class="header-line"></div>

            </div>

            <a href="dashboard.php" class="back-link no-print">
                &larr; Admin Dashboard
            </a>

        </div>

    </div>


    <!-- SUBMISSION SELECTION -->

    <div class="panel selection-panel">

        <h3 class="section-title">
            Generate Unit Examination Report
        </h3>

        <p class="section-description">
            Select a unit marks submission to view its publication
            status and academic performance report.
        </p>

        <form method="GET" class="selection-form">

            <div class="form-group">

                <label for="submission_id">
                    Choose Unit Submission
                </label>

                <select
                    name="submission_id"
                    id="submission_id"
                    required
                >

                    <option value="">
                        -- Select Unit Submission --
                    </option>

                    <?php foreach ($submissions as $submission): ?>

                        <option
                            value="<?= (int)$submission['id'] ?>"
                            <?= $submissionId == $submission['id'] ? 'selected' : '' ?>
                        >

                            <?= e($submission['unit_code']) ?>
                            -
                            <?= e($submission['unit_name']) ?>

                            |
                            <?= e($submission['academic_year']) ?>

                            |
                            <?= e($submission['semester']) ?>

                            |
                            <?= e(ucfirst($submission['submission_status'])) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <button type="submit" class="btn btn-gold">

                <span>&#128269;</span>

                Generate Report

            </button>

        </form>

        <?php if (empty($submissions)): ?>

            <p class="section-description" style="margin-top:18px;">
                No unit marks submissions have been recorded yet.
            </p>

        <?php endif; ?>

    </div>


    <?php if ($submissionId && !$selectedSubmission): ?>

        <div class="panel">

            <h3 class="section-title">
                Submission Not Found
            </h3>

            <p class="section-description">
                The selected unit marks submission could not be found.
                Please select another submission.
            </p>

        </div>


    <?php elseif ($selectedSubmission): ?>


        <!-- UNIT INFORMATION -->

        <div class="panel">

            <div class="exam-heading">

                <div>

                    <h2>
                        <?= e($selectedSubmission['unit_code']) ?>
                        -
                        <?= e($selectedSubmission['unit_name']) ?>
                    </h2>

                    <p>
                        Unit examination details and class information
                    </p>

                </div>

                <span class="publication-badge <?= e($selectedSubmission['submission_status']) ?>">

                    <?= e(strtoupper($selectedSubmission['submission_status'])) ?>

                </span>

            </div>


            <div class="exam-details">

                <div class="detail-box">

                    <span class="detail-label">Course</span>

                    <span class="detail-value">
                        <?= e($selectedSubmission['course_name']) ?>
                    </span>

                </div>

                <div class="detail-box">

                    <span class="detail-label">Unit Code</span>

                    <span class="detail-value">
                        <?= e($selectedSubmission['unit_code']) ?>
                    </span>

                </div>

                <div class="detail-box">

                    <span class="detail-label">Lecturer</span>

                    <span class="detail-value">
                        <?= e($selectedSubmission['lecturer_name'] ?? 'Not available') ?>
                    </span>

                </div>

                <div class="detail-box">

                    <span class="detail-label">Academic Year</span>

                    <span class="detail-value">
                        <?= e($selectedSubmission['academic_year']) ?>
                    </span>

                </div>

                <div class="detail-box">

                    <span class="detail-label">Intake</span>

                    <span class="detail-value">
                        <?= e($selectedSubmission['intake_month'] ?: 'Not specified') ?>
                    </span>

                </div>

                <div class="detail-box">

                    <span class="detail-label">Semester</span>

                    <span class="detail-value">
                        <?= e($selectedSubmission['semester']) ?>
                    </span>

                </div>

                <div class="detail-box">

                    <span class="detail-label">Submission Date</span>

                    <span class="detail-value">
                        <?= $selectedSubmission['submitted_at']
                            ? e(date(
                                'd M Y',
                                strtotime($selectedSubmission['submitted_at'])
                            ))
                            : 'Not submitted' ?>
                    </span>

                </div>

                <div class="detail-box">

                    <span class="detail-label">Publication Date</span>

                    <span class="detail-value">
                        <?= $selectedSubmission['published_at']
                            ? e(date(
                                'd M Y',
                                strtotime($selectedSubmission['published_at'])
                            ))
                            : 'Not published' ?>
                    </span>

                </div>

                <div class="detail-box">

                    <span class="detail-label">Students</span>

                    <span class="detail-value">

                        <?= $isPublished
                            ? $totalRegistered
                            : 'Hidden until publication' ?>

                    </span>

                </div>

            </div>

        </div>


        <?php if ($isPublished): ?>


            <!-- CLASS PERFORMANCE SUMMARY -->

            <h3 class="summary-heading">
                Class Performance Summary
            </h3>

            <div class="summary">

                <div class="summary-card">

                    <div class="summary-icon icon-blue">
                        &#128101;
                    </div>

                    <div class="summary-content">

                        <h4>Students Registered</h4>

                        <strong>
                            <?= $totalRegistered ?>
                        </strong>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon icon-teal">
                        &#9998;
                    </div>

                    <div class="summary-content">

                        <h4>Students Marked</h4>

                        <strong>
                            <?= $totalMarked ?>
                        </strong>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon icon-green">
                        &#10003;
                    </div>

                    <div class="summary-content">

                        <h4>Students Passed</h4>

                        <strong>
                            <?= $totalPassed ?>
                        </strong>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon icon-red">
                        &#10007;
                    </div>

                    <div class="summary-content">

                        <h4>Students Failed</h4>

                        <strong>
                            <?= $totalFailed ?>
                        </strong>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon icon-purple">
                        &#128202;
                    </div>

                    <div class="summary-content">

                        <h4>Class Average</h4>

                        <strong>
                            <?= number_format($classAverage, 2) ?>%
                        </strong>

                    </div>

                </div>


                <div class="summary-card">

                    <div class="summary-icon icon-gold">
                        &#128200;
                    </div>

                    <div class="summary-content">

                        <h4>Pass Rate</h4>

                        <strong>
                            <?= number_format($passRate, 2) ?>%
                        </strong>

                    </div>

                </div>

            </div>


            <!-- MARKS COMPLETION -->

            <div class="progress-panel">

                <div class="progress-header">

                    <strong>
                        Published Unit Marks Completion
                    </strong>

                    <span class="progress-percent">
                        <?= number_format($completionRate, 1) ?>%
                    </span>

                </div>

                <div
                    class="progress-track"
                    role="progressbar"
                    aria-valuenow="<?= (int)round($completionRate) ?>"
                    aria-valuemin="0"
                    aria-valuemax="100"
                >

                    <div class="progress-fill"></div>

                </div>

                <p>

                    <?= $totalMarked ?> of <?= $totalRegistered ?>
                    students have calculated overall marks.

                    <?php if ($pendingStudents > 0): ?>

                        <?= $pendingStudents ?> student(s) have no overall mark.

                    <?php else: ?>

                        All students have overall marks.

                    <?php endif; ?>

                </p>

            </div>


            <!-- INDIVIDUAL STUDENT RESULTS -->

            <div class="panel">

                <div class="table-heading">

                    <h3>
                        Individual Student Performance
                    </h3>

                    <span class="record-count">
                        <?= $totalRegistered ?> student record(s)
                    </span>

                </div>


                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>

                                <th>No.</th>

                                <th>Admission Number</th>

                                <th>Student Name</th>

                                <th>Number of CATs</th>

                                <th>CAT Average</th>

                                <th>Final Examination</th>

                                <th>Overall Marks / 100</th>

                                <th>Grade</th>

                                <th>Remarks</th>

                                <th>Performance</th>

                            </tr>

                        </thead>

                        <tbody>

                        <?php if (empty($students)): ?>

                            <tr>

                                <td colspan="10" class="empty-state">

                                    No student marks are available for this unit.

                                </td>

                            </tr>

                        <?php else: ?>

                            <?php foreach ($students as $index => $student): ?>

                                <tr>

                                    <td>
                                        <?= $index + 1 ?>
                                    </td>

                                    <td class="admission-number">

                                        <?= e($student['admission_number']) ?>

                                    </td>

                                    <td class="student-name">

                                        <?= e($student['full_name']) ?>

                                    </td>

                                    <td>

                                        <?= (int)$student['cat_count'] ?>

                                    </td>

                                    <td class="marks">

                                        <?= $student['cat_average'] !== null
                                            ? number_format(
                                                (float)$student['cat_average'],
                                                2
                                            ) . '%'
                                            : '-' ?>

                                    </td>

                                    <td class="marks">

                                        <?php if ($student['final_marks'] !== null): ?>

                                            <?= number_format(
                                                (float)$student['final_marks'],
                                                2
                                            ) ?>

                                            /

                                            <?= number_format(
                                                (float)$student['final_max_marks'],
                                                2
                                            ) ?>

                                        <?php else: ?>

                                            -

                                        <?php endif; ?>

                                    </td>

                                    <td class="marks">

                                        <?= $student['overall_marks'] !== null
                                            ? number_format(
                                                (float)$student['overall_marks'],
                                                2
                                            )
                                            : '-' ?>

                                    </td>

                                    <td>

                                        <?php if (
                                            !empty($student['grade'])
                                        ): ?>

                                            <span class="grade-badge">

                                                <?= e($student['grade']) ?>

                                            </span>

                                        <?php else: ?>

                                            -

                                        <?php endif; ?>

                                    </td>

                                    <td>

                                        <?= e(
                                            $student['remarks'] ?: (
                                                $student['overall_marks'] !== null
                                                    ? (
                                                        (float)$student['overall_marks'] >= 40
                                                            ? 'PASS'
                                                            : 'FAIL'
                                                    )
                                                    : 'Not marked'
                                            )
                                        ) ?>

                                    </td>

                                    <td>

                                        <?php if ($student['performance'] === 'PASS'): ?>

                                            <span class="performance-badge pass">
                                                &#10003; PASS
                                            </span>

                                        <?php elseif ($student['performance'] === 'FAIL'): ?>

                                            <span class="performance-badge fail">
                                                &#10007; FAIL
                                            </span>

                                        <?php else: ?>

                                            <span class="performance-badge pending">
                                                PENDING
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                                <?php if (!empty($student['cat_details'])): ?>

                                    <tr>

                                        <td></td>

                                        <td colspan="9" class="cat-details">

                                            <strong>CAT breakdown:</strong>

                                            <?= e($student['cat_details']) ?>

                                        </td>

                                    </tr>

                                <?php endif; ?>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>


                <!-- REPORT ACTIONS -->

                <div class="report-actions">

                    <div class="report-note">

                        <strong>Report Information</strong><br>

                        Overall marks are calculated using the CAT
                        contribution and final examination contribution.
                        Only published results are displayed.

                    </div>

                    <button
                        type="button"
                        class="btn btn-navy no-print"
                        onclick="window.print()"
                    >

                        <span>&#128424;</span>

                        Print Class Report

                    </button>

                </div>


                <div class="report-footer">

                    <strong>XPONENT GLOBAL TECHNICAL TRAINING COLLEGE</strong><br>

                    Unit Examination Reports and Academic Performance Management.

                </div>

            </div>


        <?php else: ?>


            <!-- UNPUBLISHED SUBMISSION -->

            <div class="panel">

                <h3 class="section-title">
                    Results Not Yet Published
                </h3>

                <p class="section-description">

                    This unit marks submission currently has the status:

                    <strong>
                        <?= e(strtoupper($selectedSubmission['submission_status'])) ?>
                    </strong>.

                    Student marks and class performance statistics will
                    become available in this report after the administrator
                    publishes the approved results.

                </p>

                <?php if (!empty($selectedSubmission['admin_comments'])): ?>

                    <div class="detail-box">

                        <span class="detail-label">
                            Administrator Comments
                        </span>

                        <span class="detail-value">
                            <?= nl2br(e($selectedSubmission['admin_comments'])) ?>
                        </span>

                    </div>

                <?php endif; ?>

            </div>


        <?php endif; ?>


    <?php else: ?>


        <!-- INITIAL STATE -->

        <div class="panel">

            <h3 class="section-title">
                Unit Examination Report
            </h3>

            <p class="section-description">

                Select a unit marks submission above to generate its
                academic performance report.

                Published submissions will display individual student
                results, grades, remarks and class statistics.

            </p>

        </div>


    <?php endif; ?>


    <a href="dashboard.php" class="back-link no-print">

        &larr; Back to Dashboard

    </a>

</div>

</body>
</html>