
<?php

require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$studentUserId = (int) $_SESSION['student_user_id'];

$studentName = $studentUser['full_name'] ?? 'Student';

/*
|--------------------------------------------------------------------------
| Retrieve active course units and their assigned lecturers
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT DISTINCT
        en.academic_year,

        c.course_name,

        cu.id AS unit_id,
        cu.unit_code,
        cu.unit_name,
        cu.description,
        cu.semester,

        (
            SELECT GROUP_CONCAT(
                DISTINCT CONCAT_WS(
                    ' — ',
                    NULLIF(TRIM(sfp.full_name), ''),
                    NULLIF(TRIM(sfp.email), '')
                )
                SEPARATOR '\n'
            )
            FROM staff_course_unit_assignments scua

            INNER JOIN staff_profiles sfp
                ON sfp.id = scua.staff_id

            WHERE scua.course_unit_id = cu.id
              AND scua.assignment_status = 'Active'

        ) AS lecturers

    FROM student_profiles sp

    INNER JOIN enrolments en
        ON en.student_id = sp.id

    INNER JOIN courses c
        ON c.id = en.course_id

    INNER JOIN course_units cu
        ON cu.course_id = c.id

    WHERE sp.user_id = ?
      AND en.enrolment_status = 'active'
      AND cu.unit_status = 'Active'

    ORDER BY
        en.academic_year ASC,
        cu.semester ASC,
        cu.unit_code ASC
");

$stmt->execute([$studentUserId]);

$units = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Group units by academic year and semester
|--------------------------------------------------------------------------
*/

$stages = [];

foreach ($units as $unit) {

    $academicYear = $unit['academic_year'] ?: 'Not specified';

    $semester = $unit['semester'] ?: 'Not specified';

    $stageKey = $academicYear . '|' . $semester;

    if (!isset($stages[$stageKey])) {

        $stages[$stageKey] = [
            'academic_year' => $academicYear,
            'semester' => $semester,
            'course_name' => $unit['course_name'],
            'units' => []
        ];
    }

    // Avoid displaying the same unit twice in a stage.
    $stages[$stageKey]['units'][$unit['unit_id']] = $unit;
}

/*
|--------------------------------------------------------------------------
| Prepare stage numbering
|--------------------------------------------------------------------------
*/

$stageNumber = 1;

$totalUnits = 0;

foreach ($stages as $key => $stage) {

    $stages[$key]['stage_number'] = $stageNumber++;

    $stages[$key]['unit_count'] = count($stage['units']);

    $totalUnits += $stages[$key]['unit_count'];

    $stages[$key]['units'] = array_values($stage['units']);
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Units | Xponent Global</title>

<style>

:root {
    --navy: #10243a;
    --gold: #c99a24;
    --background: #f3f5f9;
    --white: #ffffff;
    --text: #26364a;
    --muted: #778397;
    --border: #e9edf3;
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
    max-width: 1200px;
    margin: 30px auto;
    padding: 20px;
}

/* INTRODUCTION */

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

.unit-count {
    display: inline-block;

    margin-top: 15px;

    background: #fff5d9;
    color: #8c6715;

    padding: 8px 13px;

    border-radius: 20px;

    font-size: 12px;
    font-weight: bold;
}

/* STAGE TABLE */

.table-section {
    background: white;

    border: 1px solid var(--border);

    border-radius: 10px;

    overflow: hidden;

    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.table-heading {
    padding: 20px 23px;

    border-bottom: 1px solid var(--border);
}

.table-heading h2 {
    color: var(--navy);
    font-size: 17px;
    margin-bottom: 6px;
}

.table-heading p {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.6;
}

.table-responsive {
    width: 100%;
    overflow-x: auto;
}

.stage-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 650px;
}

.stage-table th {
    background: #f5f7fa;

    color: var(--navy);

    padding: 15px 18px;

    text-align: left;

    font-size: 12px;

    text-transform: uppercase;

    letter-spacing: .4px;

    border-bottom: 1px solid var(--border);
}

.stage-table td {
    padding: 17px 18px;

    border-bottom: 1px solid var(--border);

    font-size: 13px;

    color: var(--text);

    vertical-align: middle;
}

.stage-table tbody tr.stage-row:hover {
    background: #fafbfd;
}

.stage-number {
    display: inline-flex;

    width: 30px;
    height: 30px;

    align-items: center;
    justify-content: center;

    background: #fff5d9;

    color: #8c6715;

    border-radius: 50%;

    font-weight: bold;

    font-size: 12px;
}

.stage-name {
    color: var(--navy);
    font-weight: bold;
}

.stage-course {
    color: var(--muted);
    font-size: 11px;
    margin-top: 5px;
}

.unit-total {
    display: inline-block;

    background: #edf3fa;

    color: #315d91;

    padding: 7px 11px;

    border-radius: 20px;

    font-size: 12px;

    font-weight: bold;
}

/* VIEW UNITS BUTTON */

.view-units-btn {
    background: var(--navy);

    color: white;

    border: none;

    border-radius: 5px;

    padding: 10px 15px;

    cursor: pointer;

    font-size: 12px;

    font-weight: bold;

    transition: .2s;
}

.view-units-btn:hover {
    background: var(--gold);
    color: var(--navy);
}

.view-units-btn .arrow {
    display: inline-block;
    margin-left: 7px;
    transition: transform .2s;
}

.view-units-btn.active .arrow {
    transform: rotate(180deg);
}

/* EXPANDED UNIT DETAILS */

.units-detail-row {
    display: none;
}

.units-detail-row.show {
    display: table-row;
}

.units-detail-cell {
    background: #f8fafc;
    padding: 20px !important;
}

.units-detail-container {
    border: 1px solid var(--border);

    border-radius: 7px;

    background: white;

    overflow: hidden;
}

.units-detail-heading {
    padding: 14px 17px;

    background: #f3f6fa;

    color: var(--navy);

    font-size: 13px;

    font-weight: bold;

    border-bottom: 1px solid var(--border);
}

.units-list {
    width: 100%;
    border-collapse: collapse;
}

.units-list th {
    background: white;

    color: var(--muted);

    font-size: 11px;

    padding: 12px 15px;

    text-align: left;

    border-bottom: 1px solid var(--border);
}

.units-list td {
    padding: 14px 15px;

    font-size: 12px;

    border-bottom: 1px solid var(--border);

    line-height: 1.6;

    vertical-align: top;
}

.units-list tr:last-child td {
    border-bottom: none;
}

.unit-code {
    display: inline-block;

    background: #fff5d9;

    color: #8c6715;

    padding: 6px 9px;

    border-radius: 4px;

    font-size: 11px;

    font-weight: bold;

    white-space: nowrap;
}

.unit-title {
    color: var(--navy);
    font-weight: bold;
}

.unit-description {
    color: var(--muted);

    margin-top: 5px;

    line-height: 1.6;

    max-width: 350px;

    overflow-wrap: anywhere;
}

.lecturer-info {
    background: #f3f6fa;

    border-left: 3px solid var(--gold);

    border-radius: 4px;

    padding: 9px 11px;

    margin-bottom: 7px;

    line-height: 1.7;

    overflow-wrap: anywhere;
}

.lecturer-info:last-child {
    margin-bottom: 0;
}

.lecturer-info a {
    color: #315d91;
    text-decoration: none;
}

.lecturer-info a:hover {
    text-decoration: underline;
}

.no-lecturer {
    color: var(--muted);

    font-size: 11px;

    background: #f8f9fb;

    padding: 9px;

    border-radius: 4px;
}

/* EMPTY STATE */

.empty-state {
    background: white;

    padding: 40px 25px;

    border-radius: 10px;

    text-align: center;

    border: 1px solid var(--border);
}

.empty-state h2 {
    color: var(--navy);
    font-size: 20px;
    margin-bottom: 12px;
}

.empty-state p {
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

/* MOBILE */

@media(max-width: 600px) {

    .header {
        padding: 18px;
    }

    .container {
        padding: 12px;
        margin-top: 15px;
    }

    .intro {
        padding: 20px;
    }

    .table-heading {
        padding: 17px;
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

        <h1>My Course Units</h1>

        <p>

            Welcome, <?= e($studentName) ?>.

            Below are the active course units available under
            your current enrolment.

            Select View Units to see the individual units
            and their assigned lecturers for each semester.

        </p>

        <span class="unit-count">

            Total Units: <?= $totalUnits ?>

        </span>

    </section>

    <?php if (!empty($stages)): ?>

        <section class="table-section">

            <div class="table-heading">

                <h2>My Registered Course Units</h2>

                <p>
                    Your course units are organised by academic year
                    and semester. Select View Units to see the details.
                </p>

            </div>

            <div class="table-responsive">

                <table class="stage-table">

                    <thead>

                        <tr>

                            <th style="width: 80px;">
                                Stage
                            </th>

                            <th>
                                Academic Year / Semester
                            </th>

                            <th>
                                Course
                            </th>

                            <th>
                                Total Units
                            </th>

                            <th>
                                Action
                            </th>

                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($stages as $key => $stage): ?>

                            <?php
                            $stageId = 'stage_' . $stage['stage_number'];
                            ?>

                            <tr class="stage-row">

                                <td>

                                    <span class="stage-number">

                                        <?= e($stage['stage_number']) ?>

                                    </span>

                                </td>

                                <td>

                                    <div class="stage-name">

                                        <?= e($stage['semester']) ?>

                                    </div>

                                    <div class="stage-course">

                                        Academic Year:
                                        <?= e($stage['academic_year']) ?>

                                    </div>

                                </td>

                                <td>

                                    <?= e($stage['course_name']) ?>

                                </td>

                                <td>

                                    <span class="unit-total">

                                        <?= (int) $stage['unit_count'] ?>
                                        Units

                                    </span>

                                </td>

                                <td>

                                    <button
                                        type="button"
                                        class="view-units-btn"
                                        data-target="<?= e($stageId) ?>"
                                        onclick="toggleUnits(this)"
                                    >

                                        View Units

                                        <span class="arrow">▼</span>

                                    </button>

                                </td>

                            </tr>

                            <tr
                                class="units-detail-row"
                                id="<?= e($stageId) ?>"
                            >

                                <td
                                    colspan="5"
                                    class="units-detail-cell"
                                >

                                    <div class="units-detail-container">

                                        <div class="units-detail-heading">

                                            <?= e($stage['semester']) ?>

                                            —

                                            <?= e($stage['academic_year']) ?>

                                            Course Units

                                        </div>

                                        <div class="table-responsive">

                                            <table class="units-list">

                                                <thead>

                                                    <tr>

                                                        <th>
                                                            Unit Code
                                                        </th>

                                                        <th>
                                                            Unit Name / Description
                                                        </th>

                                                        <th>
                                                            Assigned Lecturer(s)
                                                        </th>

                                                    </tr>

                                                </thead>

                                                <tbody>

                                                    <?php foreach ($stage['units'] as $unit): ?>

                                                        <tr>

                                                            <td>

                                                                <span class="unit-code">

                                                                    <?= e($unit['unit_code']) ?>

                                                                </span>

                                                            </td>

                                                            <td>

                                                                <div class="unit-title">

                                                                    <?= e($unit['unit_name']) ?>

                                                                </div>

                                                                <div class="unit-description">

                                                                    <?= !empty($unit['description'])
                                                                        ? nl2br(e($unit['description']))
                                                                        : 'No unit description provided.' ?>

                                                                </div>

                                                            </td>

                                                            <td>

                                                                <?php if (!empty($unit['lecturers'])): ?>

                                                                    <?php

                                                                    $lecturers = explode(
                                                                        "\n",
                                                                        $unit['lecturers']
                                                                    );

                                                                    ?>

                                                                    <?php foreach ($lecturers as $lecturer): ?>

                                                                        <?php

                                                                        $parts = explode(
                                                                            ' — ',
                                                                            $lecturer,
                                                                            2
                                                                        );

                                                                        $lecturerName = $parts[0] ?? '';

                                                                        $lecturerEmail = $parts[1] ?? '';

                                                                        ?>

                                                                        <div class="lecturer-info">

                                                                            <strong>

                                                                                <?= e($lecturerName) ?>

                                                                            </strong>

                                                                            <?php if (!empty($lecturerEmail)): ?>

                                                                                <br>

                                                                                <a href="mailto:<?= e($lecturerEmail) ?>">

                                                                                    <?= e($lecturerEmail) ?>

                                                                                </a>

                                                                            <?php endif; ?>

                                                                        </div>

                                                                    <?php endforeach; ?>

                                                                <?php else: ?>

                                                                    <div class="no-lecturer">

                                                                        No lecturer assigned yet.

                                                                    </div>

                                                                <?php endif; ?>

                                                            </td>

                                                        </tr>

                                                    <?php endforeach; ?>

                                                </tbody>

                                            </table>

                                        </div>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        </section>

    <?php else: ?>

        <section class="empty-state">

            <h2>No Course Units Available</h2>

            <p>

                No active course units were found under your current
                enrolment.

                Please contact the college administration
                if you believe this is incorrect.

            </p>

        </section>

    <?php endif; ?>

</main>

<footer class="footer">

    &copy; <?= date('Y') ?>
    Xponent Global Technical Training College.

    All rights reserved.

</footer>

<script>

function toggleUnits(button) {

    const targetId = button.getAttribute('data-target');

    const detailRow = document.getElementById(targetId);

    if (!detailRow) {
        return;
    }

    const isOpen = detailRow.classList.contains('show');

    if (isOpen) {

        detailRow.classList.remove('show');

        button.classList.remove('active');

        button.innerHTML = 'View Units <span class="arrow">▼</span>';

    } else {

        detailRow.classList.add('show');

        button.classList.add('active');

        button.innerHTML = 'Hide Units <span class="arrow">▼</span>';

    }

}

</script>

</body>
</html>
