
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$staffProfileId = (int)($_SESSION['staff_profile_id'] ?? 0);

if ($staffProfileId <= 0) {
    exit('Staff profile not found. Please log in again.');
}

// Load only courses assigned to this staff member
$stmt = $pdo->prepare("
    SELECT c.id, c.course_name
    FROM staff_course_assignments sca
    INNER JOIN courses c ON c.id = sca.course_id
    WHERE sca.staff_id = ?
      AND sca.assignment_status = 'Active'
    ORDER BY c.course_name
");
$stmt->execute([$staffProfileId]);
$courses = $stmt->fetchAll();

$courseIds = array_map('intval', array_column($courses, 'id'));

// Report filters
$reportType = $_GET['report_type'] ?? 'daily';
if (!in_array($reportType, ['daily', 'monthly'], true)) {
    $reportType = 'daily';
}

$selectedCourseId = filter_input(
    INPUT_GET,
    'course_id',
    FILTER_VALIDATE_INT
);

if (!$selectedCourseId || !in_array((int)$selectedCourseId, $courseIds, true)) {
    $selectedCourseId = null;
}

$selectedDate = $_GET['report_date'] ?? date('Y-m-d');
$dateObject = DateTime::createFromFormat('!Y-m-d', $selectedDate);

if (!$dateObject || $dateObject->format('Y-m-d') !== $selectedDate) {
    $selectedDate = date('Y-m-d');
}

$selectedMonth = $_GET['report_month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $selectedMonth)) {
    $selectedMonth = date('Y-m');
}

// Build report date range
if ($reportType === 'daily') {
    $startDate = $selectedDate;
    $endDate = $selectedDate;
} else {
    $monthStart = DateTime::createFromFormat('!Y-m', $selectedMonth);
    $startDate = $monthStart->format('Y-m-01');
    $endDate = $monthStart->format('Y-m-t');
}

// Load report only when an assigned course is selected
$reportRows = [];
$summary = [
    'students' => 0,
    'present' => 0,
    'absent' => 0,
    'late' => 0,
    'excused' => 0
];

$totalAttendanceRecords = 0;
$overallRate = 0;
$error = '';

if (empty($courses)) {
    $error = 'No active courses have been assigned to your account.';
} elseif ($selectedCourseId !== null) {

    $stmt = $pdo->prepare("
        SELECT
            sp.id AS student_id,
            sp.admission_number,
            u.full_name,

            COUNT(sa.id) AS total_records,

            SUM(CASE
                WHEN sa.attendance_status = 'Present' THEN 1
                ELSE 0
            END) AS present_count,

            SUM(CASE
                WHEN sa.attendance_status = 'Absent' THEN 1
                ELSE 0
            END) AS absent_count,

            SUM(CASE
                WHEN sa.attendance_status = 'Late' THEN 1
                ELSE 0
            END) AS late_count,

            SUM(CASE
                WHEN sa.attendance_status = 'Excused' THEN 1
                ELSE 0
            END) AS excused_count

        FROM enrolments e

        INNER JOIN student_profiles sp
            ON sp.id = e.student_id

        INNER JOIN users u
            ON u.id = sp.user_id

        LEFT JOIN student_attendance sa
            ON sa.student_id = sp.id
            AND sa.course_id = e.course_id
            AND sa.attendance_date BETWEEN ? AND ?

        WHERE e.course_id = ?
          AND e.enrolment_status = 'active'

        GROUP BY sp.id, sp.admission_number, u.full_name

        ORDER BY u.full_name
    ");

    $stmt->execute([
        $startDate,
        $endDate,
        $selectedCourseId
    ]);

    $reportRows = $stmt->fetchAll();

    foreach ($reportRows as &$row) {

        $row['present_count'] = (int)$row['present_count'];
        $row['absent_count'] = (int)$row['absent_count'];
        $row['late_count'] = (int)$row['late_count'];
        $row['excused_count'] = (int)$row['excused_count'];
        $row['total_records'] = (int)$row['total_records'];

        $countedDays =
            $row['present_count'] +
            $row['absent_count'] +
            $row['late_count'];

        $attendedDays =
            $row['present_count'] +
            $row['late_count'];

        $row['attendance_rate'] = $countedDays > 0
            ? round(($attendedDays / $countedDays) * 100, 1)
            : null;

        $summary['present'] += $row['present_count'];
        $summary['absent'] += $row['absent_count'];
        $summary['late'] += $row['late_count'];
        $summary['excused'] += $row['excused_count'];

        $totalAttendanceRecords += $row['total_records'];
    }

    unset($row);

    $summary['students'] = count($reportRows);

    $countedTotal =
        $summary['present'] +
        $summary['absent'] +
        $summary['late'];

    $attendedTotal =
        $summary['present'] +
        $summary['late'];

    $overallRate = $countedTotal > 0
        ? round(($attendedTotal / $countedTotal) * 100, 1)
        : 0;
}

$selectedCourseName = '';

foreach ($courses as $course) {
    if ((int)$course['id'] === (int)$selectedCourseId) {
        $selectedCourseName = $course['course_name'];
        break;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Attendance Reports | Xponent College</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f2f4f8;
    color: #333;
}

.header {
    background: #102c50;
    color: white;
    padding: 20px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h2 {
    margin: 0;
    color: #d6a52b;
}

.header p {
    margin: 5px 0 0;
}

.header-links {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.header-links a {
    text-decoration: none;
    padding: 10px 15px;
    border-radius: 5px;
    font-weight: bold;
    background: #d6a52b;
    color: #102c50;
}

.container {
    max-width: 1250px;
    margin: 30px auto;
    padding: 20px;
}

.card {
    background: white;
    padding: 25px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,.06);
    margin-bottom: 25px;
}

h2, h3 {
    color: #102c50;
}

.filter-form {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
    gap: 15px;
    align-items: end;
}

.form-group label {
    display: block;
    margin-bottom: 8px;
    font-weight: bold;
    color: #102c50;
}

input, select {
    width: 100%;
    padding: 11px;
    border: 1px solid #ccc;
    border-radius: 5px;
    background: white;
}

button, .print-button {
    background: #102c50;
    color: white;
    border: none;
    padding: 12px 18px;
    border-radius: 5px;
    cursor: pointer;
    font-weight: bold;
    text-decoration: none;
}

button:hover, .print-button:hover {
    background: #d6a52b;
    color: #102c50;
}

.summary-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 15px;
}

.summary-card {
    background: #f8f9fa;
    border-left: 4px solid #d6a52b;
    padding: 18px;
    border-radius: 6px;
}

.summary-card h4 {
    margin: 0 0 10px;
    color: #666;
    font-size: 14px;
}

.summary-card p {
    margin: 0;
    color: #102c50;
    font-size: 25px;
    font-weight: bold;
}

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th, td {
    padding: 13px;
    text-align: left;
    border-bottom: 1px solid #ddd;
}

th {
    background: #102c50;
    color: white;
}

tr:hover {
    background: #f8f9fa;
}

.rate-good {
    color: #16803c;
    font-weight: bold;
}

.rate-low {
    color: #c62828;
    font-weight: bold;
}

.rate-none {
    color: #777;
}

.warning {
    background: #fff3cd;
    color: #856404;
    padding: 15px;
    border-radius: 5px;
    margin-bottom: 20px;
}

.empty-message {
    background: #f8f9fa;
    padding: 25px;
    text-align: center;
    border-radius: 5px;
    color: #777;
}

.report-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}

.dashboard-footer {
    text-align: center;
    padding: 25px;
    color: #777;
}

@media print {

    body {
        background: white;
    }

    .header,
    .filter-card,
    .header-links,
    .dashboard-footer,
    .print-button {
        display: none !important;
    }

    .container {
        max-width: 100%;
        margin: 0;
        padding: 0;
    }

    .card {
        box-shadow: none;
        border: 1px solid #ddd;
    }

    table {
        min-width: 100%;
    }

}

@media(max-width: 600px) {

    .header {
        padding: 18px;
    }

    .container {
        padding: 12px;
    }

}

</style>

</head>

<body>
    <?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div>
        <h2>XPONENT GLOBAL</h2>
        <p>Staff Attendance Reports</p>
    </div>

    <div class="header-links">
        <a href="dashboard.php">Dashboard</a>
        <a href="attendance.php">Record Attendance</a>
        <a href="my_courses.php">My Courses</a>
        <a href="logout.php">Logout</a>
    </div>

</header>


<main class="container">

    <section class="card filter-card">

        <h2>Attendance Reports</h2>

        <p>
            Generate attendance reports for your assigned courses.
        </p>

        <?php if ($error): ?>

            <div class="warning">
                <?= e($error) ?>
            </div>

        <?php else: ?>

            <form method="GET" class="filter-form">

                <div class="form-group">

                    <label for="report_type">Report Type</label>

                    <select name="report_type" id="report_type"
                            onchange="toggleDateFields()">

                        <option value="daily"
                            <?= $reportType === 'daily' ? 'selected' : '' ?>>
                            Daily Report
                        </option>

                        <option value="monthly"
                            <?= $reportType === 'monthly' ? 'selected' : '' ?>>
                            Monthly Report
                        </option>

                    </select>

                </div>


                <div class="form-group">

                    <label for="course_id">Assigned Course</label>

                    <select name="course_id" id="course_id" required>

                        <option value="">-- Select Course --</option>

                        <?php foreach ($courses as $course): ?>

                            <option
                                value="<?= (int)$course['id'] ?>"
                                <?= (int)$selectedCourseId === (int)$course['id'] ? 'selected' : '' ?>
                            >
                                <?= e($course['course_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <div class="form-group" id="daily-field">

                    <label for="report_date">Attendance Date</label>

                    <input
                        type="date"
                        name="report_date"
                        id="report_date"
                        value="<?= e($selectedDate) ?>"
                    >

                </div>


                <div class="form-group" id="monthly-field">

                    <label for="report_month">Select Month</label>

                    <input
                        type="month"
                        name="report_month"
                        id="report_month"
                        value="<?= e($selectedMonth) ?>"
                    >

                </div>


                <div class="form-group">

                    <button type="submit">
                        Generate Report
                    </button>

                </div>

            </form>

        <?php endif; ?>

    </section>


    <?php if ($selectedCourseId !== null && !$error): ?>

        <section class="card">

            <div class="report-heading">

                <div>

                    <h3><?= e($selectedCourseName) ?></h3>

                    <p>
                        <?= $reportType === 'daily'
                            ? 'Daily Attendance: ' . e($selectedDate)
                            : 'Monthly Attendance: ' . e(date('F Y', strtotime($startDate))) ?>
                    </p>

                </div>

                <button type="button" class="print-button"
                        onclick="window.print()">
                    Print Report
                </button>

            </div>

        </section>


        <section class="card">

            <h3>Attendance Summary</h3>

            <div class="summary-grid">

                <div class="summary-card">
                    <h4>Enrolled Students</h4>
                    <p><?= $summary['students'] ?></p>
                </div>

                <div class="summary-card">
                    <h4>Present</h4>
                    <p><?= $summary['present'] ?></p>
                </div>

                <div class="summary-card">
                    <h4>Absent</h4>
                    <p><?= $summary['absent'] ?></p>
                </div>

                <div class="summary-card">
                    <h4>Late</h4>
                    <p><?= $summary['late'] ?></p>
                </div>

                <div class="summary-card">
                    <h4>Excused</h4>
                    <p><?= $summary['excused'] ?></p>
                </div>

                <div class="summary-card">
                    <h4>Overall Attendance</h4>
                    <p><?= $overallRate ?>%</p>
                </div>

            </div>

        </section>


        <section class="card">

            <h3>Individual Student Attendance</h3>

            <?php if (empty($reportRows)): ?>

                <div class="empty-message">
                    No active students are enrolled in this course.
                </div>

            <?php else: ?>

                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>
                                <th>#</th>
                                <th>Admission Number</th>
                                <th>Student Name</th>
                                <th>Present</th>
                                <th>Absent</th>
                                <th>Late</th>
                                <th>Excused</th>
                                <th>Attendance Rate</th>
                                <th>Remark</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($reportRows as $index => $row): ?>

                                <?php
                                $rate = $row['attendance_rate'];

                                if ($rate === null) {
                                    $rateClass = 'rate-none';
                                    $rateText = 'No records';
                                } elseif ($rate < 75) {
                                    $rateClass = 'rate-low';
                                    $rateText = $rate . '%';
                                } else {
                                    $rateClass = 'rate-good';
                                    $rateText = $rate . '%';
                                }

                                $frequentAbsence = $row['absent_count'] >= 3;
                                ?>

                                <tr>

                                    <td><?= $index + 1 ?></td>

                                    <td>
                                        <?= e($row['admission_number']) ?>
                                    </td>

                                    <td>
                                        <?= e($row['full_name']) ?>
                                    </td>

                                    <td><?= $row['present_count'] ?></td>

                                    <td><?= $row['absent_count'] ?></td>

                                    <td><?= $row['late_count'] ?></td>

                                    <td><?= $row['excused_count'] ?></td>

                                    <td class="<?= e($rateClass) ?>">
                                        <?= e($rateText) ?>
                                    </td>

                                    <td>
                                        <?php if ($frequentAbsence): ?>
                                            <strong style="color:#c62828;">
                                                Frequent Absences
                                            </strong>
                                        <?php elseif ($row['total_records'] === 0): ?>
                                            No attendance recorded
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

                <p style="color:#777; font-size:13px; margin-top:18px;">
                    Attendance rate is calculated as
                    (Present + Late) / (Present + Absent + Late).
                    Excused records are excluded from the calculation.
                    Students with at least 3 absences in the selected
                    period are flagged for review. A rate below 75%
                    is highlighted for attention; confirm the college's
                    official attendance policy before using it as a rule.
                </p>

            <?php endif; ?>

        </section>

    <?php endif; ?>

</main>


<footer class="dashboard-footer">

    &copy; <?= date('Y') ?> Xponent Global Technical Training College.
    All Rights Reserved.

</footer>


<script>

function toggleDateFields() {

    const reportType = document.getElementById('report_type').value;

    const dailyField = document.getElementById('daily-field');
    const monthlyField = document.getElementById('monthly-field');

    if (reportType === 'daily') {

        dailyField.style.display = 'block';
        monthlyField.style.display = 'none';

    } else {

        dailyField.style.display = 'none';
        monthlyField.style.display = 'block';

    }

}

toggleDateFields();

</script>

</body>
</html>
