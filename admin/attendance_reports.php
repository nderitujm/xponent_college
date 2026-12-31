
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Load all courses, including inactive courses for historical reports
$stmt = $pdo->query("
    SELECT id, course_name
    FROM courses
    ORDER BY course_name
");

$courses = $stmt->fetchAll();

// Read filters
$courseId = filter_input(INPUT_GET, 'course_id', FILTER_VALIDATE_INT);

$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? date('Y-m-d');

$error = '';
$students = [];
$selectedCourse = null;

// Validate dates
$startObject = is_string($startDate)
    ? DateTime::createFromFormat('!Y-m-d', $startDate)
    : false;

$endObject = is_string($endDate)
    ? DateTime::createFromFormat('!Y-m-d', $endDate)
    : false;

if (
    !$startObject ||
    $startObject->format('Y-m-d') !== $startDate ||
    !$endObject ||
    $endObject->format('Y-m-d') !== $endDate
) {
    $error = 'Please select valid attendance dates.';
} elseif ($startDate > $endDate) {
    $error = 'The start date cannot be later than the end date.';
} elseif ($courseId && $courseId > 0) {

    // Confirm selected course exists
    $stmt = $pdo->prepare("
        SELECT id, course_name
        FROM courses
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->execute([$courseId]);
    $selectedCourse = $stmt->fetch();

    if (!$selectedCourse) {
        $error = 'The selected course could not be found.';
    } else {

        // Load students who have enrolled in the selected course
        // and summarize their attendance within the selected dates.
        $stmt = $pdo->prepare("
            SELECT
                sp.id AS student_id,
                sp.admission_number,
                u.full_name,

                COUNT(sa.id) AS total_records,

                COALESCE(SUM(
                    CASE
                        WHEN sa.attendance_status = 'Present'
                        THEN 1 ELSE 0
                    END
                ), 0) AS present_count,

                COALESCE(SUM(
                    CASE
                        WHEN sa.attendance_status = 'Absent'
                        THEN 1 ELSE 0
                    END
                ), 0) AS absent_count,

                COALESCE(SUM(
                    CASE
                        WHEN sa.attendance_status = 'Late'
                        THEN 1 ELSE 0
                    END
                ), 0) AS late_count,

                COALESCE(SUM(
                    CASE
                        WHEN sa.attendance_status = 'Excused'
                        THEN 1 ELSE 0
                    END
                ), 0) AS excused_count

            FROM student_profiles sp

            INNER JOIN users u
                ON u.id = sp.user_id

            LEFT JOIN student_attendance sa
                ON sa.student_id = sp.id
               AND sa.course_id = ?
               AND sa.attendance_date BETWEEN ? AND ?

            WHERE EXISTS (
                SELECT 1
                FROM enrolments en
                WHERE en.student_id = sp.id
                  AND en.course_id = ?
            )

            GROUP BY
                sp.id,
                sp.admission_number,
                u.full_name

            ORDER BY u.full_name ASC
        ");

        $stmt->execute([
            $courseId,
            $startDate,
            $endDate,
            $courseId
        ]);

        $students = $stmt->fetchAll();
    }
}

// Summary calculations
$totalStudents = count($students);
$totalPresent = 0;
$totalAbsent = 0;
$totalLate = 0;
$totalExcused = 0;
$totalAttendanceRecords = 0;
$totalExpectedSessions = 0;
$overallAttendanceRate = 0;

foreach ($students as &$student) {

    $present = (int)$student['present_count'];
    $absent = (int)$student['absent_count'];
    $late = (int)$student['late_count'];
    $excused = (int)$student['excused_count'];

    $attended = $present + $late;

    // Excused sessions are excluded from the percentage denominator.
    $countedSessions = $present + $absent + $late;

    $student['attendance_percentage'] = $countedSessions > 0
        ? ($attended / $countedSessions) * 100
        : 0;

    $totalPresent += $present;
    $totalAbsent += $absent;
    $totalLate += $late;
    $totalExcused += $excused;

    $totalAttendanceRecords += (int)$student['total_records'];
    $totalExpectedSessions += $countedSessions;
}

unset($student);

$totalAttended = $totalPresent + $totalLate;

if ($totalExpectedSessions > 0) {
    $overallAttendanceRate =
        ($totalAttended / $totalExpectedSessions) * 100;
}

// Number of students below 75% attendance
$lowAttendanceCount = 0;

foreach ($students as $student) {
    if (
        (int)$student['total_records'] > 0 &&
        $student['attendance_percentage'] < 75
    ) {
        $lowAttendanceCount++;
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
            background: #f4f6f9;
            font-family: Arial, sans-serif;
            color: #263238;
        }

        header {
            background: #142d4e;
            color: white;
            padding: 20px 30px;
        }

        header h2 {
            margin: 0;
        }

        .container {
            max-width: 1250px;
            margin: 30px auto;
            padding: 20px;
        }

        .panel {
            background: white;
            padding: 22px;
            border-radius: 8px;
            margin-bottom: 22px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }

        h3 {
            color: #142d4e;
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 18px;
            align-items: end;
        }

        label {
            display: block;
            font-weight: bold;
            margin-bottom: 7px;
        }

        select,
        input[type="date"] {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccc;
            border-radius: 5px;
            background: white;
        }

        button,
        .back-link {
            display: inline-block;
            padding: 12px 18px;
            border: none;
            border-radius: 5px;
            background: #142d4e;
            color: white;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
        }

        .summary {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 15px;
            margin-bottom: 25px;
        }

        .summary-card {
            background: white;
            padding: 20px;
            border-radius: 8px;
            border-left: 5px solid #d4a62a;
            box-shadow: 0 2px 8px rgba(0,0,0,0.05);
        }

        .summary-card h4 {
            margin: 0 0 10px;
            color: #666;
            font-size: 14px;
        }

        .summary-card strong {
            color: #142d4e;
            font-size: 24px;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 950px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid #ddd;
        }

        th {
            background: #142d4e;
            color: white;
        }

        .good {
            color: #198754;
            font-weight: bold;
        }

        .warning {
            color: #b7791f;
            font-weight: bold;
        }

        .low {
            color: #dc3545;
            font-weight: bold;
        }

        .error {
            background: #f8d7da;
            color: #842029;
            padding: 14px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .report-heading {
            line-height: 1.8;
        }

        .print-button {
            margin-top: 15px;
        }

        .back-link {
            background: #666;
            margin-top: 10px;
        }

        @media print {
            body {
                background: white;
            }

            header,
            .filter-panel,
            .no-print {
                display: none !important;
            }

            .container {
                max-width: none;
                margin: 0;
                padding: 0;
            }

            .panel,
            .summary-card {
                box-shadow: none;
                border: 1px solid #ddd;
                break-inside: avoid;
            }

            .table-wrapper {
                overflow: visible;
            }

            table {
                min-width: 0;
                font-size: 9px;
            }

            th,
            td {
                padding: 7px;
            }

            th {
                background: #142d4e !important;
                color: white !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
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

<header>
    <h2>XPONENT GLOBAL TECHNICAL TRAINING COLLEGE</h2>
    <p>Student Attendance Reports</p>
</header>

<div class="container">

    <?php if ($error): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="panel filter-panel">
        <h3>Generate Attendance Report</h3>

        <form method="GET">

            <div class="filter-grid">

                <div>
                    <label for="course_id">Select Course</label>

                    <select name="course_id" id="course_id" required>
                        <option value="">-- Select Course --</option>

                        <?php foreach ($courses as $course): ?>
                            <option
                                value="<?= (int)$course['id'] ?>"
                                <?= $courseId == $course['id'] ? 'selected' : '' ?>
                            >
                                <?= e($course['course_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="start_date">Start Date</label>

                    <input
                        type="date"
                        name="start_date"
                        id="start_date"
                        value="<?= e($startDate) ?>"
                        required
                    >
                </div>

                <div>
                    <label for="end_date">End Date</label>

                    <input
                        type="date"
                        name="end_date"
                        id="end_date"
                        value="<?= e($endDate) ?>"
                        required
                    >
                </div>

                <div>
                    <button type="submit">Generate Report</button>
                </div>

            </div>

        </form>
    </div>

    <?php if ($selectedCourse && !$error): ?>

        <div class="panel report-heading">

            <h3>Attendance Report</h3>

            <strong>College:</strong>
            XPONENT GLOBAL TECHNICAL TRAINING COLLEGE
            <br>

            <strong>Course:</strong>
            <?= e($selectedCourse['course_name']) ?>
            <br>

            <strong>Reporting Period:</strong>
            <?= e(date('d M Y', strtotime($startDate))) ?>
            to
            <?= e(date('d M Y', strtotime($endDate))) ?>
            <br>

            <strong>Report Generated:</strong>
            <?= e(date('d M Y H:i')) ?>

        </div>

        <h3>Attendance Summary</h3>

        <div class="summary">

            <div class="summary-card">
                <h4>Students Enrolled</h4>
                <strong><?= $totalStudents ?></strong>
            </div>

            <div class="summary-card">
                <h4>Attendance Records</h4>
                <strong><?= $totalAttendanceRecords ?></strong>
            </div>

            <div class="summary-card">
                <h4>Present</h4>
                <strong><?= $totalPresent ?></strong>
            </div>

            <div class="summary-card">
                <h4>Absent</h4>
                <strong><?= $totalAbsent ?></strong>
            </div>

            <div class="summary-card">
                <h4>Late</h4>
                <strong><?= $totalLate ?></strong>
            </div>

            <div class="summary-card">
                <h4>Excused</h4>
                <strong><?= $totalExcused ?></strong>
            </div>

            <div class="summary-card">
                <h4>Overall Attendance Rate</h4>
                <strong><?= number_format($overallAttendanceRate, 2) ?>%</strong>
            </div>

            <div class="summary-card">
                <h4>Below 75% Attendance</h4>
                <strong><?= $lowAttendanceCount ?></strong>
            </div>

        </div>

        <div class="panel">

            <h3>Individual Student Attendance</h3>

            <div class="table-wrapper">

                <table>

                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Admission Number</th>
                            <th>Student Name</th>
                            <th>Present</th>
                            <th>Absent</th>
                            <th>Late</th>
                            <th>Excused</th>
                            <th>Recorded Sessions</th>
                            <th>Attendance Rate</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (empty($students)): ?>

                        <tr>
                            <td colspan="9">
                                No students have been enrolled in this course.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($students as $index => $student): ?>

                            <?php
                            $rate = $student['attendance_percentage'];

                            $rateClass = 'good';

                            if ((int)$student['total_records'] > 0 && $rate < 75) {
                                $rateClass = 'low';
                            } elseif ((int)$student['total_records'] > 0 && $rate < 85) {
                                $rateClass = 'warning';
                            }
                            ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>
                                    <?= e($student['admission_number']) ?>
                                </td>

                                <td>
                                    <?= e($student['full_name']) ?>
                                </td>

                                <td><?= (int)$student['present_count'] ?></td>

                                <td><?= (int)$student['absent_count'] ?></td>

                                <td><?= (int)$student['late_count'] ?></td>

                                <td><?= (int)$student['excused_count'] ?></td>

                                <td><?= (int)$student['total_records'] ?></td>

                                <td class="<?= $rateClass ?>">
                                    <?php if ((int)$student['total_records'] > 0): ?>
                                        <?= number_format($rate, 2) ?>%
                                    <?php else: ?>
                                        No records
                                    <?php endif; ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <div class="no-print">
                <button
                    type="button"
                    class="print-button"
                    onclick="window.print()"
                >
                    Print Attendance Report
                </button>
            </div>

        </div>

    <?php endif; ?>

    <a href="dashboard.php" class="back-link no-print">
        Back to Dashboard
    </a>

</div>

</body>
</html>
