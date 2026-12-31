
<?php
require_once __DIR__ . '/auth.php';

$studentUserId = (int) $_SESSION['student_user_id'];
$studentName = $studentUser['full_name'] ?? 'Student';

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

// Validate date filters
function validDate($date)
{
    if ($date === '') {
        return '';
    }

    $parsed = DateTime::createFromFormat('Y-m-d', $date);

    return $parsed && $parsed->format('Y-m-d') === $date
        ? $date
        : '';
}

$courseFilter = filter_input(INPUT_GET, 'course_id', FILTER_VALIDATE_INT);
$courseFilter = $courseFilter && $courseFilter > 0 ? $courseFilter : '';

$startDate = validDate($_GET['start_date'] ?? '');
$endDate = validDate($_GET['end_date'] ?? '');

if ($startDate && $endDate && $startDate > $endDate) {
    [$startDate, $endDate] = [$endDate, $startDate];
}

// Get the student's profile ID
$profileStmt = $pdo->prepare("
    SELECT id
    FROM student_profiles
    WHERE user_id = ?
    LIMIT 1
");
$profileStmt->execute([$studentUserId]);
$studentProfile = $profileStmt->fetch(PDO::FETCH_ASSOC);

if (!$studentProfile) {
    die('Student profile could not be found. Please contact the administrator.');
}

$studentProfileId = (int) $studentProfile['id'];

// Get courses where this student has attendance records
$courseStmt = $pdo->prepare("
    SELECT DISTINCT
        c.id,
        c.course_name
    FROM student_attendance sa
    INNER JOIN courses c ON c.id = sa.course_id
    WHERE sa.student_id = ?
    ORDER BY c.course_name ASC
");
$courseStmt->execute([$studentProfileId]);
$courses = $courseStmt->fetchAll(PDO::FETCH_ASSOC);

// Build attendance filters
$where = [
    "sa.student_id = ?"
];

$params = [$studentProfileId];

if ($courseFilter !== '') {
    $where[] = "sa.course_id = ?";
    $params[] = $courseFilter;
}

if ($startDate !== '') {
    $where[] = "sa.attendance_date >= ?";
    $params[] = $startDate;
}

if ($endDate !== '') {
    $where[] = "sa.attendance_date <= ?";
    $params[] = $endDate;
}

$whereSql = implode(' AND ', $where);

// Retrieve attendance records
$attendanceStmt = $pdo->prepare("
    SELECT
        sa.id,
        sa.attendance_date,
        sa.attendance_status,
        sa.remarks,
        c.course_name
    FROM student_attendance sa
    INNER JOIN courses c ON c.id = sa.course_id
    WHERE $whereSql
    ORDER BY sa.attendance_date DESC, sa.id DESC
");
$attendanceStmt->execute($params);
$attendanceRecords = $attendanceStmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate attendance statistics using the selected filters
$summaryStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_records,

        SUM(
            CASE WHEN sa.attendance_status = 'Present'
            THEN 1 ELSE 0 END
        ) AS present_count,

        SUM(
            CASE WHEN sa.attendance_status = 'Absent'
            THEN 1 ELSE 0 END
        ) AS absent_count,

        SUM(
            CASE WHEN sa.attendance_status = 'Late'
            THEN 1 ELSE 0 END
        ) AS late_count,

        SUM(
            CASE WHEN sa.attendance_status = 'Excused'
            THEN 1 ELSE 0 END
        ) AS excused_count

    FROM student_attendance sa
    WHERE $whereSql
");
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);

$presentCount = (int) ($summary['present_count'] ?? 0);
$absentCount = (int) ($summary['absent_count'] ?? 0);
$lateCount = (int) ($summary['late_count'] ?? 0);
$excusedCount = (int) ($summary['excused_count'] ?? 0);

$attendanceDenominator = $presentCount + $absentCount + $lateCount;

$attendanceRate = $attendanceDenominator > 0
    ? (($presentCount + $lateCount) / $attendanceDenominator) * 100
    : 0;

$attendanceRate = round($attendanceRate, 1);

$initials = '';
$nameParts = preg_split('/\s+/', trim($studentName));

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

function statusClass($status)
{
    switch ($status) {
        case 'Present':
            return 'present';

        case 'Absent':
            return 'absent';

        case 'Late':
            return 'late';

        case 'Excused':
            return 'excused';

        default:
            return 'unknown';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Attendance | Xponent Global Technical Training College</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --white: #ffffff;
            --background: #f4f6f9;
            --text: #263445;
            --muted: #758195;
            --border: #e5eaf0;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            background: var(--background);
            color: var(--text);
        }

        a {
            text-decoration: none;
        }

        .layout {
            display: flex;
            min-height: 100vh;
        }

        /* Sidebar */

        .sidebar {
            width: 255px;
            background: var(--navy);
            color: var(--white);
            position: fixed;
            inset: 0 auto 0 0;
            height: 100vh;
            padding: 25px 17px;
            display: flex;
            flex-direction: column;
            z-index: 100;
            overflow-y: auto;
        }

        .brand {
            padding: 5px 10px 28px;
            border-bottom: 1px solid rgba(255,255,255,0.12);
            margin-bottom: 25px;
        }

        .brand h2 {
            color: var(--gold-light);
            font-size: 21px;
            letter-spacing: 1.5px;
        }

        .brand p {
            font-size: 10px;
            color: #d8e0e9;
            letter-spacing: 2px;
            margin-top: 5px;
        }

        .brand small {
            display: block;
            font-size: 10px;
            color: #b8c4d2;
            margin-top: 9px;
            line-height: 1.5;
        }

        .nav-heading {
            font-size: 10px;
            color: #a9b8c8;
            letter-spacing: 1.5px;
            margin: 15px 10px 12px;
        }

        .nav-link {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 13px 12px;
            border-radius: 7px;
            color: #dce5ef;
            font-size: 13px;
            margin-bottom: 5px;
            transition: 0.25s;
        }

        .nav-link i {
            width: 19px;
            text-align: center;
            font-size: 15px;
        }

        .nav-link:hover {
            background: rgba(255,255,255,0.09);
            color: var(--gold-light);
        }

        .nav-link.active {
            background: var(--gold);
            color: var(--navy);
            font-weight: bold;
        }

        .sidebar-bottom {
            margin-top: auto;
            padding-top: 20px;
            border-top: 1px solid rgba(255,255,255,0.12);
        }

        /* Main content */

        .main-content {
            margin-left: 255px;
            width: calc(100% - 255px);
            padding: 25px 32px;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 28px;
        }

        .topbar h2 {
            font-size: 23px;
            color: var(--navy);
        }

        .topbar p {
            color: var(--muted);
            font-size: 13px;
            margin-top: 6px;
        }

        .user-profile {
            display: flex;
            align-items: center;
            gap: 11px;
            color: var(--navy);
        }

        .avatar {
            width: 43px;
            height: 43px;
            border-radius: 50%;
            background: var(--navy);
            color: var(--gold-light);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            border: 2px solid var(--gold);
        }

        .user-profile strong {
            display: block;
            font-size: 13px;
        }

        .user-profile small {
            color: var(--muted);
            font-size: 11px;
        }

        /* Page heading */

        .page-banner {
            background: linear-gradient(120deg, var(--navy), var(--navy-light));
            padding: 26px 28px;
            border-left: 5px solid var(--gold);
            border-radius: 10px;
            color: white;
            margin-bottom: 25px;
        }

        .page-banner h1 {
            font-size: 23px;
            margin-bottom: 9px;
        }

        .page-banner p {
            color: #d4deea;
            font-size: 13px;
            line-height: 1.6;
        }

        /* Statistics */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 16px;
            margin-bottom: 27px;
        }

        .stat-card {
            background: white;
            padding: 20px;
            border-radius: 9px;
            border: 1px solid var(--border);
            border-bottom: 4px solid var(--gold);
            box-shadow: 0 3px 12px rgba(16,36,58,0.04);
        }

        .stat-card .stat-icon {
            width: 38px;
            height: 38px;
            border-radius: 8px;
            background: #f8f2e3;
            color: var(--navy);
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 14px;
            font-size: 16px;
        }

        .stat-card h3 {
            font-size: 25px;
            color: var(--navy);
            margin-bottom: 5px;
        }

        .stat-card p {
            font-size: 11px;
            color: var(--muted);
        }

        /* Filters */

        .section-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 23px;
            margin-bottom: 24px;
            box-shadow: 0 3px 12px rgba(16,36,58,0.035);
        }

        .section-title {
            color: var(--navy);
            font-size: 16px;
            font-weight: bold;
            margin-bottom: 19px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .section-title i {
            color: var(--gold);
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr) auto;
            gap: 14px;
            align-items: end;
        }

        .form-group label {
            display: block;
            font-size: 12px;
            font-weight: bold;
            color: var(--navy);
            margin-bottom: 8px;
        }

        .form-group input,
        .form-group select {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid var(--border);
            border-radius: 6px;
            font-size: 12px;
            outline: none;
            background: white;
            color: var(--text);
        }

        .form-group input:focus,
        .form-group select:focus {
            border-color: var(--gold);
        }

        .filter-actions {
            display: flex;
            gap: 8px;
        }

        .btn {
            padding: 12px 15px;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-size: 12px;
            font-weight: bold;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            white-space: nowrap;
        }

        .btn-primary {
            background: var(--navy);
            color: white;
        }

        .btn-primary:hover {
            background: var(--navy-light);
        }

        .btn-secondary {
            background: #edf0f4;
            color: var(--navy);
        }

        .btn-gold {
            background: var(--gold);
            color: var(--navy);
        }

        /* Table */

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 650px;
        }

        thead {
            background: var(--navy);
            color: white;
        }

        th {
            padding: 15px 13px;
            text-align: left;
            font-size: 11px;
            letter-spacing: 0.4px;
        }

        td {
            padding: 14px 13px;
            border-bottom: 1px solid var(--border);
            font-size: 12px;
            color: var(--text);
        }

        tbody tr:nth-child(even) {
            background: #fafbfd;
        }

        tbody tr:hover {
            background: #f5f7fa;
        }

        .status {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: bold;
        }

        .status.present {
            color: #167044;
            background: #e2f5eb;
        }

        .status.absent {
            color: #b52d35;
            background: #fde8e9;
        }

        .status.late {
            color: #946200;
            background: #fff3d5;
        }

        .status.excused {
            color: #315d9b;
            background: #e6efff;
        }

        .status.unknown {
            color: #555;
            background: #eee;
        }

        .remarks {
            color: var(--muted);
            max-width: 250px;
            line-height: 1.5;
        }

        .empty-state {
            text-align: center;
            padding: 45px 20px;
            color: var(--muted);
        }

        .empty-state i {
            font-size: 38px;
            color: var(--gold);
            margin-bottom: 15px;
        }

        .empty-state h3 {
            color: var(--navy);
            margin-bottom: 8px;
            font-size: 16px;
        }

        .empty-state p {
            font-size: 12px;
            line-height: 1.6;
        }

        .attendance-note {
            background: #fff9e9;
            border-left: 4px solid var(--gold);
            padding: 14px 17px;
            border-radius: 5px;
            color: #69531d;
            font-size: 11px;
            line-height: 1.6;
            margin-top: 20px;
        }

        .footer {
            text-align: center;
            color: var(--muted);
            font-size: 11px;
            padding: 20px 0 5px;
        }

        @media (max-width: 1150px) {
            .stats-grid {
                grid-template-columns: repeat(3, 1fr);
            }

            .filter-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 850px) {
            .sidebar {
                width: 220px;
            }

            .main-content {
                margin-left: 220px;
                width: calc(100% - 220px);
                padding: 22px;
            }
        }

        @media (max-width: 650px) {
            .sidebar {
                position: relative;
                width: 100%;
                height: auto;
                padding: 15px;
            }

            .layout {
                display: block;
            }

            .brand {
                padding-bottom: 15px;
                margin-bottom: 10px;
            }

            .sidebar nav {
                display: grid;
                grid-template-columns: repeat(2, 1fr);
                gap: 3px;
            }

            .nav-heading {
                grid-column: 1 / -1;
            }

            .sidebar-bottom {
                margin-top: 10px;
            }

            .main-content {
                margin-left: 0;
                width: 100%;
                padding: 18px 14px;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .filter-grid {
                grid-template-columns: 1fr;
            }

            .filter-actions {
                flex-wrap: wrap;
            }

            .topbar {
                align-items: flex-start;
            }

            .topbar h2 {
                font-size: 19px;
            }

            .user-profile strong {
                max-width: 110px;
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
            }

            .page-banner {
                padding: 20px;
            }

            .page-banner h1 {
                font-size: 20px;
            }

            .section-card {
                padding: 16px;
            }
        }

        @media print {
            body {
                background: white;
            }

            .sidebar,
            .topbar,
            .filter-section,
            .print-button,
            .footer {
                display: none !important;
            }

            .main-content {
                margin: 0;
                width: 100%;
                padding: 0;
            }

            .section-card,
            .stat-card {
                box-shadow: none;
                border: 1px solid #ddd;
            }

            .page-banner {
                background: white !important;
                color: black;
                border: 1px solid #ddd;
            }

            .page-banner p {
                color: #333;
            }

            .table-wrapper {
                overflow: visible;
            }

            table {
                min-width: 100%;
            }

            th {
                background: #eee !important;
                color: black !important;
            }

            tr {
                page-break-inside: avoid;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="layout">

    <!-- Sidebar -->
    <aside class="sidebar">

        <div class="brand">
            <h2>XPONENT</h2>
            <p>GLOBAL</p>
            <small>TECHNICAL TRAINING COLLEGE<br>STUDENT PORTAL</small>
        </div>

        <nav>
            <div class="nav-heading">STUDENT MENU</div>

            <a href="dashboard.php" class="nav-link">
                <i class="fas fa-th-large"></i>
                Dashboard
            </a>

            <a href="results.php" class="nav-link">
                <i class="fas fa-graduation-cap"></i>
                Examination Results
            </a>

            <a href="my_course.php" class="nav-link">
                <i class="fas fa-book"></i>
                My Course
            </a>

            <a href="my_units.php" class="nav-link">
                <i class="fas fa-book-open"></i>
                My Units
            </a>

            <a href="attendance.php" class="nav-link active">
                <i class="fas fa-clipboard-check"></i>
                Attendance
            </a>

            <a href="timetable.php" class="nav-link">
                <i class="fas fa-calendar-alt"></i>
                My Timetable
            </a>

            <a href="fee_statements.php" class="nav-link">
                <i class="fas fa-wallet"></i>
                Fee Statements
            </a>

            <a href="profile.php" class="nav-link">
                <i class="fas fa-user"></i>
                My Profile
            </a>
        </nav>

        <div class="sidebar-bottom">
            <a href="logout.php" class="nav-link">
                <i class="fas fa-sign-out-alt"></i>
                Logout
            </a>
        </div>

    </aside>

    <!-- Main content -->
    <main class="main-content">

        <div class="topbar">
            <div>
                <h2>My Attendance</h2>
                <p>View and monitor your class attendance records.</p>
            </div>

            <a href="profile.php" class="user-profile">
                <div class="avatar">
                    <?= e($initials ?: 'ST') ?>
                </div>

                <div>
                    <strong><?= e($studentName) ?></strong>
                    <small>Student Account</small>
                </div>
            </a>
        </div>

        <!-- Page banner -->
        <div class="page-banner">
            <h1><i class="fas fa-clipboard-check"></i> Attendance Overview</h1>

            <p>
                Welcome to your attendance centre. Monitor your attendance
                performance and review the records submitted by your lecturers.
            </p>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">

            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-chart-pie"></i>
                </div>
                <h3><?= number_format($attendanceRate, 1) ?>%</h3>
                <p>Attendance Rate</p>
            </div>

            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-check-circle"></i>
                </div>
                <h3><?= $presentCount ?></h3>
                <p>Present</p>
            </div>

            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-times-circle"></i>
                </div>
                <h3><?= $absentCount ?></h3>
                <p>Absent</p>
            </div>

            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-clock"></i>
                </div>
                <h3><?= $lateCount ?></h3>
                <p>Late</p>
            </div>

            <div class="stat-card">
                <div class="stat-icon">
                    <i class="fas fa-file-medical"></i>
                </div>
                <h3><?= $excusedCount ?></h3>
                <p>Excused</p>
            </div>

        </div>

        <!-- Filters -->
        <section class="section-card filter-section">

            <div class="section-title">
                <i class="fas fa-filter"></i>
                Filter Attendance Records
            </div>

            <form method="GET" action="attendance.php">

                <div class="filter-grid">

                    <div class="form-group">
                        <label for="course_id">Course</label>

                        <select name="course_id" id="course_id">
                            <option value="">All Courses</option>

                            <?php foreach ($courses as $course): ?>
                                <option
                                    value="<?= (int) $course['id'] ?>"
                                    <?= (string) $courseFilter === (string) $course['id'] ? 'selected' : '' ?>
                                >
                                    <?= e($course['course_name']) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>
                    </div>

                    <div class="form-group">
                        <label for="start_date">From Date</label>
                        <input
                            type="date"
                            name="start_date"
                            id="start_date"
                            value="<?= e($startDate) ?>"
                        >
                    </div>

                    <div class="form-group">
                        <label for="end_date">To Date</label>
                        <input
                            type="date"
                            name="end_date"
                            id="end_date"
                            value="<?= e($endDate) ?>"
                        >
                    </div>

                    <div class="filter-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-search"></i>
                            Filter
                        </button>

                        <a href="attendance.php" class="btn btn-secondary">
                            <i class="fas fa-redo"></i>
                            Reset
                        </a>
                    </div>

                </div>

            </form>

        </section>

        <!-- Attendance history -->
        <section class="section-card">

            <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:19px;">

                <div class="section-title" style="margin-bottom:0;">
                    <i class="fas fa-history"></i>
                    Attendance History
                </div>

                <button
                    type="button"
                    onclick="window.print()"
                    class="btn btn-gold print-button"
                >
                    <i class="fas fa-print"></i>
                    Print Report
                </button>

            </div>

            <div class="table-wrapper">

                <?php if (!empty($attendanceRecords)): ?>

                    <table>
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Attendance Date</th>
                                <th>Course</th>
                                <th>Status</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($attendanceRecords as $index => $record): ?>

                                <tr>
                                    <td><?= $index + 1 ?></td>

                                    <td>
                                        <?= e(date('d M Y', strtotime($record['attendance_date']))) ?>
                                    </td>

                                    <td>
                                        <strong><?= e($record['course_name']) ?></strong>
                                    </td>

                                    <td>
                                        <span class="status <?= e(statusClass($record['attendance_status'])) ?>">
                                            <?= e($record['attendance_status']) ?>
                                        </span>
                                    </td>

                                    <td class="remarks">
                                        <?= $record['remarks']
                                            ? e($record['remarks'])
                                            : '—' ?>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        </tbody>
                    </table>

                <?php else: ?>

                    <div class="empty-state">
                        <i class="fas fa-calendar-times"></i>

                        <h3>No Attendance Records Found</h3>

                        <p>
                            There are currently no attendance records matching
                            your selected filters. Please check again later
                            or contact your lecturer.
                        </p>
                    </div>

                <?php endif; ?>

            </div>

            <div class="attendance-note">
                <strong><i class="fas fa-info-circle"></i> Attendance information:</strong>
                Your attendance records are submitted by authorised college staff.
                This page is read-only, meaning you can view your records but cannot
                edit or delete them.
                Excused attendance is excluded from the attendance-rate calculation.
            </div>

        </section>

        <div class="footer">
            &copy; <?= date('Y') ?> Xponent Global Technical Training College.
            All Rights Reserved.
        </div>

    </main>

</div>

</body>
</html>
