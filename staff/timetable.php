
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

// Get the logged-in staff profile
$staffProfileId = (int) $_SESSION['staff_profile_id'];

// Get staff information
$stmt = $pdo->prepare("
    SELECT full_name, staff_number, department, job_title
    FROM staff_profiles
    WHERE id = ?
    LIMIT 1
");

$stmt->execute([$staffProfileId]);

$staff = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$staff) {
    exit('Staff profile not found.');
}

// Filter timetable by day
$selectedDay = $_GET['day'] ?? '';

$validDays = [
    'Monday', 'Tuesday', 'Wednesday', 'Thursday',
    'Friday', 'Saturday', 'Sunday'
];

if (!in_array($selectedDay, $validDays, true)) {
    $selectedDay = '';
}

/*
|--------------------------------------------------------------------------
| RETRIEVE STAFF TIMETABLE WITH UNIT INFORMATION
|--------------------------------------------------------------------------
| LEFT JOIN ensures existing timetable entries with NULL unit_id
| continue displaying without breaking the page.
*/

$sql = "
    SELECT
        tt.id,
        tt.day_of_week,
        tt.start_time,
        tt.end_time,
        tt.room,
        tt.class_group,
        tt.academic_year,
        tt.semester,

        c.course_name,

        cu.unit_code,
        cu.unit_name,

        sfp.full_name AS lecturer_name

    FROM staff_teaching_timetable tt

    INNER JOIN staff_course_assignments sca
        ON tt.assignment_id = sca.id

    INNER JOIN courses c
        ON sca.course_id = c.id

    INNER JOIN staff_profiles sfp
        ON sfp.id = sca.staff_id

    LEFT JOIN course_units cu
        ON tt.unit_id = cu.id
       AND cu.course_id = sca.course_id

    WHERE sca.staff_id = ?
      AND sca.assignment_status = 'Active'
      AND sfp.staff_status = 'Active'
      AND tt.schedule_status = 'Active'
";

$params = [$staffProfileId];

if ($selectedDay !== '') {
    $sql .= " AND tt.day_of_week = ?";
    $params[] = $selectedDay;
}

$sql .= "
    ORDER BY
        FIELD(
            tt.day_of_week,
            'Monday', 'Tuesday', 'Wednesday',
            'Thursday', 'Friday', 'Saturday', 'Sunday'
        ),
        tt.start_time
";

$stmt = $pdo->prepare($sql);

$stmt->execute($params);

$timetable = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Group timetable by day
$groupedTimetable = [];

foreach ($timetable as $entry) {
    $groupedTimetable[$entry['day_of_week']][] = $entry;
}

$days = [
    'Monday', 'Tuesday', 'Wednesday',
    'Thursday', 'Friday', 'Saturday', 'Sunday'
];

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Teaching Timetable | Xponent College</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    color: #263445;
}

.header {
    background: #102c50;
    color: white;
    padding: 22px 30px;
}

.header h2 {
    margin: 0 0 6px;
}

.header p {
    margin: 0;
    color: #d6dce5;
}

.container {
    max-width: 1150px;
    margin: 30px auto;
    padding: 0 20px;
}

.profile {
    background: white;
    padding: 20px;
    border-radius: 9px;
    margin-bottom: 22px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
}

.profile h3 {
    margin-top: 0;
    color: #102c50;
}

.profile p {
    margin: 7px 0;
}

.toolbar {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 25px;
    align-items: center;
}

select, button, .back-link {
    padding: 11px 16px;
    border-radius: 5px;
    border: 1px solid #ddd;
    font-size: 14px;
}

button {
    background: #d6a52b;
    color: #102c50;
    border: none;
    cursor: pointer;
    font-weight: bold;
}

.back-link {
    background: #102c50;
    color: white;
    text-decoration: none;
    border: none;
}

.day-section {
    background: white;
    margin-bottom: 22px;
    border-radius: 9px;
    overflow: hidden;
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
}

.day-heading {
    background: #102c50;
    color: white;
    padding: 15px 20px;
    font-size: 17px;
    font-weight: bold;
}

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 800px;
}

th, td {
    padding: 14px;
    text-align: left;
    border-bottom: 1px solid #eee;
}

th {
    background: #f7f8fa;
    color: #102c50;
}

tr:last-child td {
    border-bottom: none;
}

.unit-code {
    font-weight: bold;
    color: #102c50;
    white-space: nowrap;
}

.unit-name {
    font-size: 12px;
    color: #778397;
    margin-top: 5px;
}

.no-unit {
    color: #b7791f;
    font-size: 12px;
    font-style: italic;
}

.empty {
    background: white;
    padding: 35px;
    text-align: center;
    border-radius: 8px;
}

.print-btn {
    background: #d6a52b;
}

@media print {

    body {
        background: white;
    }

    .header {
        background: white;
        color: black;
        border-bottom: 2px solid #102c50;
    }

    .header p {
        color: black;
    }

    .toolbar {
        display: none;
    }

    .container {
        margin: 15px auto;
    }

    .day-section, .profile {
        box-shadow: none;
        border: 1px solid #ddd;
        break-inside: avoid;
    }

    .day-heading {
        background: #eee;
        color: black;
    }

    th {
        background: #eee;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="header">

    <h2>My Teaching Timetable</h2>

    <p>Xponent Global Technical Training College</p>

</div>

<div class="container">

    <div class="profile">

        <h3>Staff Information</h3>

        <p>
            <strong>Name:</strong>
            <?= e($staff['full_name']) ?>
        </p>

        <p>
            <strong>Staff Number:</strong>
            <?= e($staff['staff_number']) ?>
        </p>

        <p>
            <strong>Department:</strong>
            <?= e($staff['department']) ?>
        </p>

        <p>
            <strong>Job Title:</strong>
            <?= e($staff['job_title']) ?>
        </p>

    </div>

    <div class="toolbar">

        <form method="GET">

            <select name="day">

                <option value="">All Teaching Days</option>

                <?php foreach ($days as $day): ?>

                    <option
                        value="<?= e($day) ?>"
                        <?= $selectedDay === $day ? 'selected' : '' ?>
                    >

                        <?= e($day) ?>

                    </option>

                <?php endforeach; ?>

            </select>

            <button type="submit">Filter</button>

        </form>

        <button
            class="print-btn"
            type="button"
            onclick="window.print()"
        >

            Print Timetable

        </button>

        <a href="dashboard.php" class="back-link">

            Back to Dashboard

        </a>

    </div>

    <?php if (empty($timetable)): ?>

        <div class="empty">

            <h3>No Teaching Timetable Available</h3>

            <p>
                Your administrator has not assigned any active
                teaching sessions yet.
            </p>

        </div>

    <?php else: ?>

        <?php foreach ($days as $day): ?>

            <?php if (!empty($groupedTimetable[$day])): ?>

                <div class="day-section">

                    <div class="day-heading">

                        <?= e($day) ?>

                    </div>

                    <div class="table-wrapper">

                        <table>

                            <thead>

                                <tr>

                                    <th>Time</th>
                                    <th>Unit Code</th>
                                    <th>Unit Name</th>
                                    <th>Course</th>
                                    <th>Class Group</th>
                                    <th>Room</th>
                                    <th>Academic Year</th>
                                    <th>Semester / Term</th>

                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($groupedTimetable[$day] as $entry): ?>

                                    <tr>

                                        <td>

                                            <?= e(date(
                                                'h:i A',
                                                strtotime($entry['start_time'])
                                            )) ?>

                                            -

                                            <?= e(date(
                                                'h:i A',
                                                strtotime($entry['end_time'])
                                            )) ?>

                                        </td>

                                        <td class="unit-code">

                                            <?php if (!empty($entry['unit_code'])): ?>

                                                <?= e($entry['unit_code']) ?>

                                            <?php else: ?>

                                                <span class="no-unit">
                                                    Not assigned
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                        <td>

                                            <?php if (!empty($entry['unit_name'])): ?>

                                                <?= e($entry['unit_name']) ?>

                                            <?php else: ?>

                                                <span class="no-unit">
                                                    Not assigned
                                                </span>

                                            <?php endif; ?>

                                        </td>

                                        <td>
                                            <?= e($entry['course_name']) ?>
                                        </td>

                                        <td>
                                            <?= e($entry['class_group'] ?: 'Not specified') ?>
                                        </td>

                                        <td>
                                            <?= e($entry['room']) ?>
                                        </td>

                                        <td>
                                            <?= e($entry['academic_year'] ?: 'Not specified') ?>
                                        </td>

                                        <td>
                                            <?= e($entry['semester'] ?: 'Not specified') ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                </div>

            <?php endif; ?>

        <?php endforeach; ?>

    <?php endif; ?>

</div>

</body>

</html>
