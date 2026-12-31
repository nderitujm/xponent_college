
<?php

require_once __DIR__ . '/auth.php';

/*
|--------------------------------------------------------------------------
| XPONENT GLOBAL - STUDENT PROVISIONAL RESULT SLIP
|--------------------------------------------------------------------------
| CAT contribution:   30%
| Final contribution: 70%
| Multiple CAT examinations are combined.
| One result is displayed per unit, academic year and semester.
| Remarks are restricted to PASS or FAIL.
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

// Get student profile and name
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

// Get original intake and programme
$stmt = $pdo->prepare("
    SELECT
        en.intake_month,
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

$intake = trim(
    (string)($enrolmentInfo['intake_month'] ?? '')
);

$programme = $enrolmentInfo['course_name'] ?? '';

// Get college grade scales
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

// Grade calculation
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
| GET PUBLISHED CAT AND FINAL EXAMINATIONS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        ex.id AS examination_id,
        ex.unit_id,
        ex.exam_type,
        ex.academic_year,
        ex.semester,
        ex.max_marks,

        cu.unit_code,
        cu.unit_name,

        er.id AS result_id,
        er.marks_obtained

    FROM exam_registrations reg

    INNER JOIN examinations ex
        ON ex.id = reg.examination_id

    INNER JOIN course_units cu
        ON cu.id = ex.unit_id

    LEFT JOIN exam_results er
        ON er.registration_id = reg.id

    WHERE reg.student_id = ?
      AND reg.registration_status = 'registered'
      AND ex.status = 'published'
      AND ex.unit_id IS NOT NULL
      AND ex.exam_type IN ('CAT', 'Final')

    ORDER BY
        ex.academic_year ASC,
        ex.semester ASC,
        cu.unit_code ASC,
        ex.id ASC
");

$stmt->execute([$studentId]);

$examRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| GROUP EXAMINATIONS BY UNIT, YEAR AND SEMESTER
|--------------------------------------------------------------------------
*/

$unitGroups = [];

foreach ($examRecords as $record) {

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

            'cat_exam_count' => 0,
            'cat_result_count' => 0,
            'cat_marks' => 0,
            'cat_max_marks' => 0,

            'final_marks' => null,
            'final_max_marks' => 0,
            'final_found' => false
        ];
    }

    $group =& $unitGroups[$key];

    if ($record['exam_type'] === 'CAT') {

        $group['cat_exam_count']++;

        if (
            $record['result_id'] !== null &&
            $record['marks_obtained'] !== null &&
            (float)$record['max_marks'] > 0
        ) {

            $group['cat_result_count']++;

            $group['cat_marks'] +=
                (float)$record['marks_obtained'];

            $group['cat_max_marks'] +=
                (float)$record['max_marks'];
        }

    } elseif ($record['exam_type'] === 'Final') {

        if (
            $record['result_id'] !== null &&
            $record['marks_obtained'] !== null &&
            (float)$record['max_marks'] > 0
        ) {

            $group['final_found'] = true;

            $group['final_marks'] =
                (float)$record['marks_obtained'];

            $group['final_max_marks'] =
                (float)$record['max_marks'];
        }
    }

    unset($group);
}

/*
|--------------------------------------------------------------------------
| CALCULATE FINAL UNIT RESULTS
|--------------------------------------------------------------------------
*/

$stageResults = [];

$totalUnits = 0;
$passedUnits = 0;
$failedUnits = 0;

foreach ($unitGroups as $group) {

    // Final examination result must exist
    if (!$group['final_found']) {
        continue;
    }

    // All published CATs must have marks entered
    if (
        $group['cat_result_count'] !==
        $group['cat_exam_count']
    ) {
        continue;
    }

    if ((float)$group['final_max_marks'] <= 0) {
        continue;
    }

    /*
     * CAT COMPONENT: 30%
     */

    $catContribution = 0;

    if ($group['cat_max_marks'] > 0) {

        $catPercentage =
            (
                $group['cat_marks'] /
                $group['cat_max_marks']
            ) * 100;

        $catContribution = $catPercentage * 0.30;
    }

    /*
     * FINAL COMPONENT: 70%
     */

    $finalPercentage =
        (
            $group['final_marks'] /
            $group['final_max_marks']
        ) * 100;

    $finalContribution = $finalPercentage * 0.70;

    /*
     * OVERALL MARKS OUT OF 100
     */

    $overallMarks = round(
        $catContribution + $finalContribution,
        2
    );

    $overallMarks = min(100, max(0, $overallMarks));

    // Calculate grade
    $gradeDetails = getGradeDetails(
        $overallMarks,
        $gradeScales
    );

    $grade = strtoupper(
        trim((string)$gradeDetails['grade'])
    );

    /*
     * REMARKS: PASS OR FAIL ONLY
     */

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

/*
|--------------------------------------------------------------------------
| SORT STAGES AND UNITS
|--------------------------------------------------------------------------
*/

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

<title>Provisional Result Slip | Xponent Global</title>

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

.result-table th:nth-child(1),
.result-table td:nth-child(1) {
    width: 16%;
}

.result-table th:nth-child(2),
.result-table td:nth-child(2) {
    width: 44%;
}

.result-table th:nth-child(3),
.result-table td:nth-child(3) {
    width: 11%;
    text-align: center;
}

.result-table th:nth-child(4),
.result-table td:nth-child(4) {
    width: 11%;
    text-align: center;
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
        width: 39%;
    }

    .result-table th:nth-child(3),
    .result-table td:nth-child(3) {
        width: 10%;
    }

    .result-table th:nth-child(4),
    .result-table td:nth-child(4) {
        width: 12%;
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
            alt="Xponent Global Technical Training College Logo"
            class="college-logo"
        >

        <div class="college-name">
            XPONENT GLOBAL TECHNICAL TRAINING COLLEGE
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

                <?= e($intake ?: 'Not recorded') ?>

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
                have been entered and published by the college.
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

        XPONENT GLOBAL TECHNICAL TRAINING COLLEGE.

        ALL RIGHTS RESERVED.

    </footer>

</div>

</body>

</html>
