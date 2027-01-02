
<?php

require_once __DIR__ . '/auth.php';

/*
|--------------------------------------------------------------------------
| XPONENT TECHNICAL TRAINING COLLEGE
| STUDENT PROVISIONAL RESULT SLIP
|--------------------------------------------------------------------------
| Results are retrieved from the new unit marks workflow.
|
| CAT contribution:   30%
| Final contribution: 70%
|
| Multiple CAT examinations are combined by the lecturer marks system.
| One result is displayed per unit, academic year and semester.
|
| ONLY PUBLISHED RESULTS ARE DISPLAYED TO STUDENTS.
|--------------------------------------------------------------------------
*/

// HTML escaping
function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Logged-in student
$userId = (int) $_SESSION['student_user_id'];

// --------------------------------------------------
// GET STUDENT PROFILE
// --------------------------------------------------

$stmt = $pdo->prepare("
    SELECT
        sp.id,
        sp.user_id,
        sp.admission_number,
        u.full_name
    FROM student_profiles sp
    INNER JOIN users u
        ON u.id = sp.user_id
    WHERE sp.user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);

$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    exit('Student profile not found. Please contact the administrator.');
}

$studentId = (int) $student['id'];
$studentName = $student['full_name'] ?? 'Student';
$admissionNumber = $student['admission_number'] ?? 'Not provided';

// --------------------------------------------------
// GET ORIGINAL INTAKE AND PROGRAMME
// --------------------------------------------------

$stmt = $pdo->prepare("
    SELECT
        en.intake_month,
        en.enrolment_date,
        c.course_name
    FROM enrolments en
    LEFT JOIN courses c
        ON c.id = en.course_id
    WHERE en.student_id = ?
    ORDER BY
        en.enrolment_date ASC,
        en.id ASC
    LIMIT 1
");

$stmt->execute([$studentId]);

$enrolmentInfo = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

$intakeRaw = trim(
    (string)($enrolmentInfo['intake_month'] ?? '')
);

$enrolmentDate = trim(
    (string)($enrolmentInfo['enrolment_date'] ?? '')
);

$programme = $enrolmentInfo['course_name'] ?? '';

$intake = 'Not recorded';

if ($intakeRaw !== '') {

    // Format: 2026-01
    $intakeDate = DateTime::createFromFormat('!Y-m', $intakeRaw);

    if ($intakeDate !== false) {

        $intake = $intakeDate->format('F Y');

    } else {

        // Format: January 2026
        $intakeDate = DateTime::createFromFormat('!F Y', $intakeRaw);

        if ($intakeDate !== false) {

            $intake = $intakeDate->format('F Y');

        } else {

            // Format: January
            $monthDate = DateTime::createFromFormat('!F', $intakeRaw);

            if ($monthDate !== false) {

                // Use the original enrolment year.
                $year = '';

                if ($enrolmentDate !== '') {

                    try {
                        $date = new DateTime($enrolmentDate);
                        $year = $date->format('Y');
                    } catch (Exception $e) {
                        $year = '';
                    }
                }

                if ($year !== '') {
                    $intake = $monthDate->format('F') . ' ' . $year;
                } else {
                    $intake = $monthDate->format('F');
                }

            } else {

                // Keep any other existing intake format unchanged.
                $intake = $intakeRaw;
            }
        }
    }
}

// --------------------------------------------------
// GET COLLEGE GRADE SCALES
// --------------------------------------------------

$stmt = $pdo->query("
    SELECT
        grade,
        minimum_marks,
        maximum_marks,
        remarks
    FROM exam_grade_scales
    ORDER BY minimum_marks ASC
");

$gradeScales = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// GRADE CALCULATION
// --------------------------------------------------

function getGradeDetails($marks, $gradeScales)
{
    $marks = round((float)$marks, 2);

    foreach ($gradeScales as $scale) {

        $minimum = (float)$scale['minimum_marks'];
        $maximum = (float)$scale['maximum_marks'];

        if ($marks >= $minimum && $marks <= $maximum) {
            return [
                'grade' => $scale['grade']
            ];
        }
    }

    return [
        'grade' => 'N/A'
    ];
}

/*
|--------------------------------------------------------------------------
| GET PUBLISHED UNIT RESULTS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        ums.id AS submission_id,
        ums.unit_id,
        ums.academic_year,
        ums.intake_month,
        ums.semester,
        ums.submission_status,
        ums.published_at,

        cu.unit_code,
        cu.unit_name,

        umi.id AS submission_item_id,
        umi.cat_average,
        umi.final_marks,
        umi.overall_marks,
        umi.grade,
        umi.remarks

    FROM unit_mark_submissions ums

    INNER JOIN unit_mark_submission_items umi
        ON umi.submission_id = ums.id

    INNER JOIN enrolments en
        ON en.id = umi.enrolment_id

    INNER JOIN course_units cu
        ON cu.id = ums.unit_id

    WHERE en.student_id = ?
      AND ums.submission_status = 'published'
      AND umi.overall_marks IS NOT NULL

    ORDER BY
        ums.academic_year ASC,
        ums.semester ASC,
        cu.unit_code ASC,
        ums.published_at ASC
");

$stmt->execute([$studentId]);

$resultRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// GROUP RESULTS BY UNIT, YEAR AND SEMESTER
// --------------------------------------------------

$unitGroups = [];

foreach ($resultRecords as $record) {

    $unitId = (int)$record['unit_id'];
    $academicYear = (string)$record['academic_year'];
    $semester = (string)$record['semester'];

    $key = $unitId . '|' . $academicYear . '|' . $semester;

    if (!isset($unitGroups[$key])) {

        $unitGroups[$key] = [
            'unit_id' => $unitId,
            'unit_code' => $record['unit_code'],
            'unit_name' => $record['unit_name'],
            'academic_year' => $academicYear,
            'semester' => $semester,
            'overall_marks' => $record['overall_marks'],
            'grade' => $record['grade'],
            'remarks' => $record['remarks'],
            'published_at' => $record['published_at']
        ];
    }
}

// --------------------------------------------------
// PREPARE STAGE RESULTS
// --------------------------------------------------

$stageResults = [];

$totalUnits = 0;
$passedUnits = 0;
$failedUnits = 0;

foreach ($unitGroups as $group) {

    $overallMarks = round(
        (float)$group['overall_marks'],
        2
    );

    $overallMarks = min(100, max(0, $overallMarks));

    /*
     * USE SAVED GRADE
     *
     * If a grade was not stored, use the college grade scale.
     */

    $grade = trim((string)($group['grade'] ?? ''));

    if ($grade === '') {

        $gradeDetails = getGradeDetails(
            $overallMarks,
            $gradeScales
        );

        $grade = $gradeDetails['grade'];
    }

    $grade = strtoupper($grade);

    // Remarks
    $remarks = ($overallMarks >= 40) ? 'PASS' : 'FAIL';

    $academicYear = $group['academic_year'];
    $semester = $group['semester'];

    $stageKey = $academicYear . '|' . $semester;

    if (!isset($stageResults[$stageKey])) {

        $stageResults[$stageKey] = [
            'academic_year' => $academicYear,
            'semester' => $semester,
            'units' => []
        ];
    }

    $stageResults[$stageKey]['units'][] = [
        'unit_code' => $group['unit_code'],
        'unit_name' => $group['unit_name'],
        'unit_count' => 1,
        'overall_marks' => $overallMarks,
        'grade' => $grade,
        'remarks' => $remarks
    ];

    $totalUnits++;

    if ($overallMarks >= 40) {
        $passedUnits++;
    } else {
        $failedUnits++;
    }
}

// --------------------------------------------------
// SORT STAGES AND UNITS
// --------------------------------------------------

$semesterNumber = function ($semester) {

    if (preg_match('/(\d+)/', (string)$semester, $matches)) {
        return (int)$matches[1];
    }

    return 0;
};

uasort($stageResults, function ($a, $b) use ($semesterNumber) {

    $yearComparison = strnatcmp(
        (string)$a['academic_year'],
        (string)$b['academic_year']
    );

    if ($yearComparison !== 0) {
        return $yearComparison;
    }

    return $semesterNumber($a['semester'])
        <=> $semesterNumber($b['semester']);
});

foreach ($stageResults as &$stage) {

    usort($stage['units'], function ($a, $b) {

        return strnatcasecmp(
            $a['unit_code'],
            $b['unit_code']
        );
    });
}

unset($stage);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Provisional Result Slip | XPONENT TECHNICAL TRAINING COLLEGE</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>

:root {
    --navy: #10243a;
    --gold: #c99a24;
    --text: #222;
    --muted: #666;
    --border: #d7d7d7;
}

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: "Times New Roman", Times, serif;
    background: #f0f2f5;
    color: #111;
    font-size: 14px;
}

/* PAGE */

.page-container {
    max-width: 1000px;
    margin: 30px auto;
    padding: 35px 45px;
    background: #fff;
    min-height: 800px;
    box-shadow: 0 3px 18px rgba(0,0,0,.08);
}

/* NAVIGATION */

.navigation {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 30px;
    font-family: Arial, sans-serif;
}

.back-link {
    text-decoration: none;
    color: var(--navy);
    font-size: 12px;
    font-weight: bold;
}

.back-link:hover {
    color: var(--gold);
}

.print-button {
    background: var(--navy);
    color: #fff;
    border: none;
    padding: 10px 17px;
    border-radius: 5px;
    cursor: pointer;
    font-size: 12px;
    font-weight: bold;
}

.print-button:hover {
    background: #1b3b5c;
}

/* INSTITUTION HEADER */

.institution-header {
    text-align: center;
    margin-bottom: 24px;
}

.college-logo {
    width: 105px;
    height: 105px;
    object-fit: contain;
    display: block;
    margin: 0 auto 12px;
}

.college-name {
    font-size: 19px;
    font-weight: bold;
    text-transform: uppercase;
    margin-bottom: 9px;
}

.school-name {
    font-size: 14px;
    text-transform: uppercase;
    margin-bottom: 8px;
}

.department-name {
    font-size: 14px;
    text-transform: uppercase;
    margin-bottom: 8px;
}

.programme-name {
    font-size: 14px;
    font-weight: bold;
    margin-bottom: 13px;
}

.slip-title {
    display: inline-block;
    font-size: 16px;
    font-weight: bold;
    text-decoration: underline;
    text-transform: uppercase;
    margin-top: 2px;
}

/* STUDENT DETAILS */

.student-details {
    border-top: 2px dotted #222;
    border-bottom: 2px dotted #222;
    padding: 10px 3px;
    margin-bottom: 0;
}

.student-detail-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 20px;
}

.student-detail {
    font-size: 14px;
    line-height: 1.5;
}

.student-detail strong {
    font-weight: bold;
}

.student-name-row {
    margin-top: 1px;
}

/* RESULTS TABLE */

.result-table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
}

.result-table th {
    text-align: left;
    padding: 7px 5px;
    color: #555;
    font-size: 14px;
    font-weight: bold;
    border-bottom: 1px solid #ccc;
}

.result-table td {
    padding: 6px 5px;
    font-size: 14px;
    vertical-align: top;
    border: none;
    line-height: 1.35;
}

/* DESKTOP COLUMN WIDTHS */

.result-table th:nth-child(1),
.result-table td:nth-child(1) {
    width: 16%;
}

.result-table th:nth-child(2),
.result-table td:nth-child(2) {
    width: 39%;
}

.result-table th:nth-child(3),
.result-table td:nth-child(3) {
    width: 11%;
    text-align: center;
}

.result-table th:nth-child(4),
.result-table td:nth-child(4) {
    width: 16%;
    text-align: center;
    white-space: nowrap;
}

.result-table th:nth-child(5),
.result-table td:nth-child(5) {
    width: 18%;
    text-align: center;
}

/* STAGE ROW */

.stage-row td {
    font-weight: bold;
    padding: 7px 5px;
    border-bottom: 1px solid #ccc;
    border-top: 1px solid #ccc;
    background: #fff;
}

.unit-code {
    white-space: nowrap;
}

.unit-title {
    overflow-wrap: anywhere;
}

.grade-cell {
    text-align: center;
    white-space: nowrap;
    font-weight: bold;
}

.remarks-cell {
    text-align: center;
    font-weight: bold;
}

.fail {
    font-weight: bold;
}

/* EMPTY STATE */

.empty-state {
    text-align: center;
    padding: 45px 15px;
    border: 1px dashed #bbb;
    margin-top: 20px;
}

.empty-state h3 {
    font-size: 17px;
    margin-bottom: 10px;
}

.empty-state p {
    color: #555;
    font-size: 13px;
    line-height: 1.6;
}

/* RESULT NOTE */

.result-note {
    margin-top: 25px;
    border-top: 1px solid #ccc;
    padding-top: 10px;
    font-size: 11px;
    color: #555;
    line-height: 1.5;
}

/* FOOTER */

.slip-footer {
    margin-top: 25px;
    text-align: center;
    font-size: 11px;
    color: #555;
}

/* RESPONSIVE */

@media(max-width: 650px) {

    .page-container {
        margin: 10px;
        padding: 20px 13px;
        min-height: auto;
    }

    .college-name {
        font-size: 16px;
    }

    .school-name,
    .department-name,
    .programme-name {
        font-size: 12px;
    }

    .student-detail {
        font-size: 12px;
    }

    .result-table th,
    .result-table td {
        font-size: 11px;
        padding: 6px 3px;
    }

    .result-table th:nth-child(1),
    .result-table td:nth-child(1) {
        width: 19%;
    }

    .result-table th:nth-child(2),
    .result-table td:nth-child(2) {
        width: 35%;
    }

    .result-table th:nth-child(3),
    .result-table td:nth-child(3) {
        width: 10%;
    }

    .result-table th:nth-child(4),
    .result-table td:nth-child(4) {
        width: 16%;
        text-align: center;
        white-space: nowrap;
    }

    .result-table th:nth-child(5),
    .result-table td:nth-child(5) {
        width: 20%;
    }

}

/* PRINT */

@media print {

    @page {
        size: A4 portrait;
        margin: 15mm 13mm;
    }

    body {
        background: #fff;
        font-family: "Times New Roman", Times, serif;
        font-size: 12px;
    }

    .page-container {
        width: 100%;
        max-width: none;
        min-height: auto;
        margin: 0;
        padding: 0;
        box-shadow: none;
    }

    .navigation {
        display: none !important;
    }

    .institution-header {
        margin-top: 0;
    }

    .college-logo {
        width: 95px;
        height: 95px;
    }

    .result-table {
        page-break-inside: auto;
    }

    .result-table tr {
        page-break-inside: avoid;
        page-break-after: auto;
    }

    .stage-row {
        page-break-after: avoid;
    }

    .result-note,
    .slip-footer {
        page-break-inside: avoid;
    }

    .result-table th,
    .result-table td {
        color: #000 !important;
    }

    .grade-cell {
        white-space: nowrap !important;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="page-container">

    <!-- NAVIGATION -->

    <div class="navigation">

        <a href="dashboard.php" class="back-link">
            <i class="fas fa-arrow-left"></i>
            Back to Student Dashboard
        </a>

        <button
            type="button"
            class="print-button"
            onclick="window.print()"
        >
            <i class="fas fa-print"></i>
            Print Result Slip
        </button>

    </div>

    <!-- COLLEGE HEADER -->

    <header class="institution-header">

        <img
            src="/xponent_college/assets/images/dccp-africa-logo.webp"
            alt="XPONENT TECHNICAL TRAINING COLLEGE Logo"
            class="college-logo"
        >

        <div class="college-name">
            XPONENT TECHNICAL TRAINING COLLEGE
        </div>

        <div class="school-name">
            SCHOOL OF TECHNICAL AND PROFESSIONAL STUDIES
        </div>

        <div class="department-name">
            ACADEMIC DEPARTMENT
        </div>

        <div class="programme-name">
            <?= e($programme ?: 'Student Academic Programme') ?>
        </div>

        <div class="slip-title">
            PROVISIONAL RESULT SLIP
        </div>

    </header>

    <!-- STUDENT INFORMATION -->

    <section class="student-details">

        <div class="student-detail-row">

            <div class="student-detail">

                <strong>REGISTRATION NO.</strong>

                <?= e($admissionNumber) ?>

            </div>

            <div class="student-detail">

                <strong>INTAKE:</strong>

                <?= e($intake) ?>

            </div>

        </div>

        <div class="student-name-row">

            <div class="student-detail">

                <strong>NAME:</strong>

                <?= e(strtoupper($studentName)) ?>

            </div>

        </div>

    </section>

    <!-- RESULTS -->

    <?php if (empty($stageResults)): ?>

        <div class="empty-state">

            <h3>No Published Unit Results Yet</h3>

            <p>
                Your consolidated unit results will appear here
                once the required CAT and Final examination results
                have been entered, approved and published by the college.
            </p>

        </div>

    <?php else: ?>

        <table class="result-table">

            <thead>

                <tr>

                    <th>Unit Code</th>
                    <th>Unit Title</th>
                    <th>Unit(s)</th>
                    <th>Grade</th>
                    <th>Remarks</th>

                </tr>

            </thead>

            <tbody>

            <?php foreach ($stageResults as $stage): ?>

                <tr class="stage-row">

                    <td colspan="5">

                        Stage:

                        <?= e($stage['academic_year']) ?>

                        -

                        <?= e($stage['semester']) ?>

                    </td>

                </tr>

                <?php foreach ($stage['units'] as $unit): ?>

                    <tr>

                        <td class="unit-code">
                            <?= e($unit['unit_code']) ?>
                        </td>

                        <td class="unit-title">
                            <?= e($unit['unit_name']) ?>
                        </td>

                        <td>
                            <?= (int)$unit['unit_count'] ?>
                        </td>

                        <td class="grade-cell">
                            <?= e($unit['grade']) ?>
                        </td>

                        <td class="remarks-cell">
                            <?= e($unit['remarks']) ?>
                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php endforeach; ?>

            </tbody>

        </table>

    <?php endif; ?>

    <!-- RESULT NOTE -->

    <div class="result-note">

        <strong>NOTE:</strong>

        This is a provisional academic result slip.
        Results are subject to verification and approval
        by the college administration.

    </div>

    <!-- FOOTER -->

    <footer class="slip-footer">

        &copy; <?= date('Y') ?>

        XPONENT TECHNICAL TRAINING COLLEGE.

        ALL RIGHTS RESERVED.

    </footer>

</div>

</body>

</html>
