
<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$studentUserId = (int) $_SESSION['student_user_id'];

$days = [
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday'
];

/*
|--------------------------------------------------------------------------
| TIMETABLE TIME SLOTS
|--------------------------------------------------------------------------
*/

$timeSlots = [];

for ($hour = 7; $hour < 20; $hour++) {

    $timeSlots[] = [
        'start' => sprintf('%02d:00:00', $hour),
        'end'   => sprintf('%02d:00:00', $hour + 1),
        'label' => date('g A', strtotime(sprintf('%02d:00', $hour)))
            . ' - ' .
            date('g A', strtotime(sprintf('%02d:00', $hour + 1)))
    ];
}

/*
|--------------------------------------------------------------------------
| FETCH STUDENT TIMETABLE INCLUDING COURSE UNITS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT DISTINCT
        stt.id,
        stt.day_of_week,
        stt.start_time,
        stt.end_time,
        stt.room,
        stt.class_group,
        stt.academic_year,
        stt.semester,

        c.course_name,

        cu.unit_code,
        cu.unit_name,

        sfp.full_name AS lecturer_name,
        sfp.email AS lecturer_email

    FROM student_profiles student

    INNER JOIN enrolments en
        ON en.student_id = student.id

    INNER JOIN courses c
        ON c.id = en.course_id

    INNER JOIN staff_course_assignments sca
        ON sca.course_id = c.id
       AND sca.assignment_status = 'Active'

    INNER JOIN staff_teaching_timetable stt
        ON stt.assignment_id = sca.id

    LEFT JOIN course_units cu
        ON cu.id = stt.unit_id
       AND cu.course_id = c.id

    INNER JOIN staff_profiles sfp
        ON sfp.id = sca.staff_id

    WHERE student.user_id = ?
      AND en.enrolment_status = 'active'
      AND sca.assignment_status = 'Active'
      AND sfp.staff_status = 'Active'
      AND stt.schedule_status = 'Active'

      AND (
          stt.academic_year IS NULL
          OR stt.academic_year = ''
          OR stt.academic_year = en.academic_year
      )

      AND (
          stt.semester IS NULL
          OR stt.semester = ''
          OR stt.semester = en.semester
      )

    ORDER BY
        FIELD(
            stt.day_of_week,
            'Monday',
            'Tuesday',
            'Wednesday',
            'Thursday',
            'Friday',
            'Saturday',
            'Sunday'
        ),
        stt.start_time
");

$stmt->execute([$studentUserId]);

$timetable = $stmt->fetchAll(PDO::FETCH_ASSOC);

$studentName = $studentUser['full_name'] ?? 'Student';

$totalLessons = count($timetable);

/*
|--------------------------------------------------------------------------
| ORGANISE LESSONS BY DAY
|--------------------------------------------------------------------------
*/

$groupedTimetable = [];

foreach ($days as $day) {
    $groupedTimetable[$day] = [];
}

foreach ($timetable as $lesson) {

    $day = $lesson['day_of_week'];

    if (isset($groupedTimetable[$day])) {
        $groupedTimetable[$day][] = $lesson;
    }
}

/*
|--------------------------------------------------------------------------
| DETERMINE WHICH LESSONS OCCUPY EACH TIME SLOT
|--------------------------------------------------------------------------
*/

function getSlotLessons($lessons, $slotStart, $slotEnd)
{
    $matched = [];

    $slotStartTime = strtotime($slotStart);
    $slotEndTime = strtotime($slotEnd);

    foreach ($lessons as $lesson) {

        $lessonStart = strtotime($lesson['start_time']);
        $lessonEnd = strtotime($lesson['end_time']);

        if (
            $lessonStart < $slotEndTime &&
            $lessonEnd > $slotStartTime
        ) {
            $matched[] = $lesson;
        }
    }

    return $matched;
}

/*
|--------------------------------------------------------------------------
| GET ACADEMIC INFORMATION
|--------------------------------------------------------------------------
*/

$academicYears = [];
$semesters = [];
$classGroups = [];

foreach ($timetable as $lesson) {

    if (!empty($lesson['academic_year'])) {
        $academicYears[] = $lesson['academic_year'];
    }

    if (!empty($lesson['semester'])) {
        $semesters[] = $lesson['semester'];
    }

    if (!empty($lesson['class_group'])) {
        $classGroups[] = $lesson['class_group'];
    }
}

$academicYears = array_unique($academicYears);
$semesters = array_unique($semesters);
$classGroups = array_unique($classGroups);

$academicYear = implode(', ', $academicYears);
$semester = implode(', ', $semesters);
$program = implode(', ', $classGroups);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Timetable | Xponent Global</title>

<style>

:root {
    --navy: #10243a;
    --gold: #c99a24;
    --background: #f3f5f9;
    --white: #ffffff;
    --text: #26364a;
    --muted: #778397;
    --border: #d6dce5;
    --line: #9da6b2;
}

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: Arial, sans-serif;
    background: var(--background);
    color: var(--text);
}

/* HEADER */

.header {
    background: var(--navy);
    color: white;
    padding: 22px 35px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h2 {
    color: var(--gold);
    font-size: 21px;
}

.header p {
    color: #d4dce7;
    font-size: 12px;
    margin-top: 5px;
}

.back-link {
    background: var(--gold);
    color: var(--navy);
    text-decoration: none;
    padding: 11px 17px;
    border-radius: 6px;
    font-size: 13px;
    font-weight: bold;
}

.back-link:hover {
    background: white;
}

/* MAIN CONTAINER */

.container {
    max-width: 1600px;
    margin: 30px auto;
    padding: 20px;
}

.intro {
    background: white;
    padding: 25px;
    border-radius: 10px;
    margin-bottom: 25px;
    border: 1px solid var(--border);
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.intro h1 {
    color: var(--navy);
    font-size: 23px;
    margin-bottom: 10px;
}

.intro p {
    color: var(--muted);
    line-height: 1.7;
    font-size: 14px;
}

.lesson-count {
    display: inline-block;
    margin-top: 15px;
    background: #fff5d9;
    color: #8c6715;
    padding: 8px 13px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

/* PRINT BUTTON */

.print-button {
    background: var(--navy);
    color: white;
    border: none;
    padding: 11px 18px;
    border-radius: 6px;
    cursor: pointer;
    font-weight: bold;
    margin-bottom: 20px;
}

.print-button:hover {
    background: #1b3d60;
}

/* TIMETABLE WRAPPER */

.timetable-wrapper {
    width: 100%;
    overflow-x: auto;
    background: white;
    border: 1px solid var(--border);
    border-radius: 8px;
}

/* TIMETABLE */

.timetable {
    width: 100%;
    min-width: 1450px;
    border-collapse: collapse;
    table-layout: fixed;
    background: white;
}

.timetable th,
.timetable td {
    border: 1px solid var(--line);
    padding: 8px 5px;
    text-align: center;
    vertical-align: middle;
    overflow-wrap: anywhere;
}

/* COLLEGE HEADING */

.timetable .institution-heading {
    background: white;
    color: #111;
    font-size: 17px;
    font-weight: bold;
    text-transform: uppercase;
    padding: 12px 8px;
}

/* NEW LOGO AREA */

.institution-brand {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8px;
    width: 100%;
}

.institution-logo {
    display: block;
    width: 90px;
    height: 90px;
    object-fit: contain;
    object-position: center;
}

.institution-name {
    display: block;
    font-size: 17px;
    font-weight: 800;
    color: #111;
    line-height: 1.4;
    text-align: center;
}

.timetable .semester-heading {
    background: white;
    color: #111;
    font-size: 16px;
    font-weight: bold;
    text-transform: uppercase;
    padding: 8px;
}

.timetable .campus-heading {
    background: white;
    color: #111;
    font-size: 15px;
    font-weight: bold;
    text-transform: uppercase;
    padding: 8px;
}

.timetable .department-heading {
    background: white;
    color: #111;
    font-size: 15px;
    font-weight: bold;
    text-transform: uppercase;
    padding: 8px;
}

.timetable .column-heading {
    background: var(--navy);
    color: white;
    font-size: 11px;
    font-weight: bold;
    white-space: nowrap;
}

.timetable .day-heading {
    width: 85px;
    background: #e9edf3;
    color: var(--navy);
    font-size: 11px;
    font-weight: bold;
    text-transform: uppercase;
}

.timetable .type-heading {
    width: 85px;
    background: #f5f7fa;
    color: var(--navy);
    font-size: 10px;
    font-weight: bold;
    text-align: left;
    padding-left: 8px;
}

.timetable .lesson-cell {
    font-size: 11px;
    font-weight: 600;
    color: #26364a;
    min-width: 80px;
    height: 32px;
}

.timetable .lesson-cell:not(:empty) {
    background: #fff8e8;
}

.timetable .program-cell {
    background: #fff5d9;
    color: var(--navy);
    font-weight: bold;
    font-size: 12px;
    min-width: 95px;
}

/* UNIT CODE AND UNIT NAME ROW */

.timetable .unit-row td {
    border-top: 2px solid var(--line);
}

.timetable .unit-row td.lesson-cell {
    padding: 0;
    vertical-align: middle;
    background-color: #fff8e8;
}

.unit-content {
    position: relative;
    display: flex;
    flex-direction: column;
    width: 100%;
    min-height: 74px;
    height: 100%;
    background-color: #fff8e8;
}

.unit-content::after {
    content: "";
    position: absolute;
    left: 0;
    right: 0;
    top: 50%;
    height: 1px;
    background: var(--line);
    z-index: 2;
    pointer-events: none;
}

.unit-code-area {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 37px;
    height: 37px;
    flex: 1;
    padding: 3px 5px;
    font-size: 11px;
    font-weight: bold;
    color: var(--navy);
    overflow-wrap: anywhere;
}

.unit-name-area {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 37px;
    height: 37px;
    flex: 1;
    padding: 5px;
    font-size: 10px;
    font-weight: 600;
    color: #26364a;
    line-height: 1.3;
    width: 100%;
    overflow-wrap: anywhere;
}

.unit-item {
    position: relative;
    display: flex;
    flex-direction: column;
    width: 100%;
}

.unit-item + .unit-item {
    border-top: 1px dashed var(--line);
    margin-top: 5px;
    padding-top: 5px;
}

/* DAY SEPARATOR */

.timetable .day-separator td {
    border-bottom: 2px solid #68778a;
}

/* NO TIMETABLE */

.no-lessons {
    background: white;
    padding: 35px 20px;
    text-align: center;
    border: 1px solid var(--border);
    border-radius: 8px;
}

.no-lessons h2 {
    color: var(--navy);
    font-size: 20px;
    margin-bottom: 12px;
}

.no-lessons p {
    color: var(--muted);
    font-size: 14px;
    line-height: 1.7;
}

/* FOOTER */

.footer {
    background: white;
    border-top: 1px solid var(--border);
    padding: 25px;
    text-align: center;
    color: var(--muted);
    font-size: 12px;
}

/* SMALL SCREENS */

@media(max-width: 650px) {

    .header {
        padding: 18px;
    }

    .container {
        padding: 12px;
    }

    .intro {
        padding: 20px;
    }

    .institution-logo {
        width: 75px;
        height: 75px;
    }

    .institution-name {
        font-size: 14px;
    }

}

/* PRINT */

@media print {

    @page {
        size: A3 landscape;
        margin: 8mm;
    }

    body {
        background: white;
    }

    .header {
        display: none;
    }

    .container {
        max-width: 100%;
        margin: 0;
        padding: 0;
    }

    .intro {
        padding: 8px;
        margin-bottom: 10px;
        box-shadow: none;
    }

    .intro h1 {
        font-size: 16px;
    }

    .intro p {
        font-size: 10px;
    }

    .lesson-count {
        font-size: 10px;
        margin-top: 5px;
    }

    .print-button,
    .footer {
        display: none;
    }

    .timetable-wrapper {
        overflow: visible;
        border: none;
    }

    .timetable {
        min-width: 100%;
        width: 100%;
    }

    .timetable th,
    .timetable td {
        padding: 5px 3px;
        font-size: 9px;
    }

    .timetable .institution-heading {
        font-size: 14px;
        padding: 6px;
    }

    /* LOGO PRINT SETTINGS */

    .institution-brand {
        gap: 4px;
    }

    .institution-logo {
        width: 65px;
        height: 65px;
        object-fit: contain;
    }

    .institution-name {
        font-size: 14px;
    }

    .timetable .semester-heading,
    .timetable .campus-heading,
    .timetable .department-heading {
        font-size: 12px;
    }

    .timetable .column-heading {
        font-size: 8px;
    }

    .timetable .lesson-cell {
        font-size: 8px;
    }

    .timetable .unit-row td.lesson-cell {
        padding: 0;
    }

    .unit-content {
        min-height: 65px;
    }

    .unit-content::after {
        top: 50%;
        height: 1px;
        background: #777;
    }

    .unit-code-area {
        font-size: 9px;
        min-height: 32px;
        height: 32px;
        padding: 3px;
    }

    .unit-name-area {
        font-size: 8px;
        min-height: 33px;
        height: 33px;
        padding: 3px;
    }

    * {
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div>
        <h2>XPONENT GLOBAL</h2>
        <p>Student Management Portal</p>
    </div>

    <a href="dashboard.php" class="back-link">
        ← Back to Dashboard
    </a>

</header>

<main class="container">

    <section class="intro">

        <h1>My Class Timetable</h1>

        <p>
            Welcome, <?= e($studentName) ?>.
            Your timetable below is automatically generated
            from your active course enrolments and scheduled lessons.
        </p>

        <span class="lesson-count">
            Total Scheduled Lessons: <?= $totalLessons ?>
        </span>

    </section>

    <button class="print-button" onclick="window.print()">
        Print Timetable
    </button>

    <?php if ($totalLessons > 0): ?>

        <div class="timetable-wrapper">

            <table class="timetable">

                <colgroup>

                    <col style="width: 95px;">
                    <col style="width: 85px;">
                    <col style="width: 85px;">

                    <?php foreach ($timeSlots as $slot): ?>
                        <col style="width: 85px;">
                    <?php endforeach; ?>

                </colgroup>

                <thead>

                    <!-- COLLEGE LOGO AND NAME -->

                    <tr>
                        <th colspan="<?= count($timeSlots) + 3 ?>"
                            class="institution-heading">

                            <div class="institution-brand">

                                <img
                                    src="../assets/images/dccp-africa-logo.webp"
                                    alt="Xponent Global Technical Training College Logo"
                                    class="institution-logo"
                                    width="90"
                                    height="90"
                                >

                                <span class="institution-name">
                                    XPONENT GLOBAL TECHNICAL TRAINING COLLEGE
                                </span>

                            </div>

                        </th>
                    </tr>

                    <tr>
                        <th colspan="<?= count($timeSlots) + 3 ?>"
                            class="semester-heading">

                            STUDENT CLASS TIMETABLE

                        </th>
                    </tr>

                    <tr>
                        <th colspan="<?= count($timeSlots) + 3 ?>"
                            class="campus-heading">

                            ACADEMIC YEAR:
                            <?= e($academicYear ?: 'Not specified') ?>

                        </th>
                    </tr>

                    <tr>
                        <th colspan="<?= count($timeSlots) + 3 ?>"
                            class="department-heading">

                            SEMESTER / TERM:
                            <?= e($semester ?: 'Not specified') ?>

                        </th>
                    </tr>

                    <tr>

                        <th class="column-heading">PROGRAM</th>

                        <th class="column-heading">DAY</th>

                        <th class="column-heading">DETAILS</th>

                        <?php foreach ($timeSlots as $slot): ?>

                            <th class="column-heading">
                                <?= e($slot['label']) ?>
                            </th>

                        <?php endforeach; ?>

                    </tr>

                </thead>

                <tbody>

                    <?php foreach ($days as $day): ?>

                        <?php
                        $dayLessons = $groupedTimetable[$day];
                        ?>

                        <tr class="unit-row">

                            <?php if ($day === $days[0]): ?>

                                <td rowspan="<?= count($days) * 3 ?>"
                                    class="program-cell">

                                    <?= e($program ?: 'PROGRAM') ?>

                                </td>

                            <?php endif; ?>

                            <td rowspan="3" class="day-heading">
                                <?= e($day) ?>
                            </td>

                            <td class="type-heading">
                                UNIT CODE / COURSE
                            </td>

                            <?php foreach ($timeSlots as $slot): ?>

                                <?php
                                $slotLessons = getSlotLessons(
                                    $dayLessons,
                                    $slot['start'],
                                    $slot['end']
                                );
                                ?>

                                <td class="lesson-cell">

                                    <div class="unit-content">

                                        <?php if (!empty($slotLessons)): ?>

                                            <?php foreach ($slotLessons as $lesson): ?>

                                                <?php
                                                $unitCode = trim($lesson['unit_code'] ?? '');
                                                $unitName = trim($lesson['unit_name'] ?? '');
                                                ?>

                                                <div class="unit-item">

                                                    <div class="unit-code-area">
                                                        <?= e($unitCode ?: '-') ?>
                                                    </div>

                                                    <div class="unit-name-area">
                                                        <?= e(
                                                            $unitName !== ''
                                                                ? $unitName
                                                                : $lesson['course_name']
                                                        ) ?>
                                                    </div>

                                                </div>

                                            <?php endforeach; ?>

                                        <?php else: ?>

                                            <div class="unit-code-area"></div>

                                            <div class="unit-name-area"></div>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            <?php endforeach; ?>

                        </tr>

                        <tr>

                            <td class="type-heading">
                                VENUE
                            </td>

                            <?php foreach ($timeSlots as $slot): ?>

                                <?php
                                $slotLessons = getSlotLessons(
                                    $dayLessons,
                                    $slot['start'],
                                    $slot['end']
                                );
                                ?>

                                <td class="lesson-cell">

                                    <?php foreach ($slotLessons as $index => $lesson): ?>

                                        <?php if ($index > 0): ?>
                                            <hr style="margin:5px 0;border:0;border-top:1px solid #ccc;">
                                        <?php endif; ?>

                                        <?= e($lesson['room'] ?: 'Not specified') ?>

                                    <?php endforeach; ?>

                                </td>

                            <?php endforeach; ?>

                        </tr>

                        <tr class="day-separator">

                            <td class="type-heading">
                                LECTURER
                            </td>

                            <?php foreach ($timeSlots as $slot): ?>

                                <?php
                                $slotLessons = getSlotLessons(
                                    $dayLessons,
                                    $slot['start'],
                                    $slot['end']
                                );
                                ?>

                                <td class="lesson-cell">

                                    <?php foreach ($slotLessons as $index => $lesson): ?>

                                        <?php if ($index > 0): ?>
                                            <hr style="margin:5px 0;border:0;border-top:1px solid #ccc;">
                                        <?php endif; ?>

                                        <?= e($lesson['lecturer_name']) ?>

                                    <?php endforeach; ?>

                                </td>

                            <?php endforeach; ?>

                        </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>

        </div>

    <?php else: ?>

        <section class="no-lessons">

            <h2>No Timetable Available</h2>

            <p>
                There are currently no active timetable entries
                matching your course enrolment.

                Please contact the college administration
                if you believe this is incorrect.
            </p>

        </section>

    <?php endif; ?>

</main>

<footer class="footer">

    &copy; <?= date('Y') ?> Xponent Global Technical Training College.
    All rights reserved.

</footer>

</body>
</html>
