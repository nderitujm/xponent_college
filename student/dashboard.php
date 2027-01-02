```php
<?php

require_once __DIR__ . '/auth.php';

// =====================================================
// SECURE OUTPUT
// =====================================================

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// =====================================================
// LOAD STUDENT PROFILE AND LATEST ENROLMENT
// =====================================================

$stmt = $pdo->prepare("
    SELECT
        sp.id AS student_profile_id,
        sp.admission_number,
        sp.date_of_birth,
        sp.gender,
        sp.address,
        sp.admission_date,
        c.course_name,
        c.course_category,
        c.duration,
        e.academic_year,
        e.intake_month,
        e.semester,
        e.enrolment_status,
        e.enrolment_date
    FROM student_profiles sp
    LEFT JOIN enrolments e
        ON e.student_id = sp.id
    LEFT JOIN courses c
        ON c.id = e.course_id
    WHERE sp.user_id = ?
    ORDER BY e.id DESC
    LIMIT 1
");

$stmt->execute([(int)$_SESSION['student_user_id']]);

$student = $stmt->fetch(PDO::FETCH_ASSOC);

// =====================================================
// STUDENT DETAILS
// =====================================================

$studentName = $studentUser['full_name'] ?? 'Student';

$initials = '';

$nameParts = preg_split('/\s+/', trim($studentName));

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

// =====================================================
// DEFAULT STATISTICS
// =====================================================

$presentCount = 0;
$absentCount = 0;
$lateCount = 0;
$excusedCount = 0;

$attendanceRate = 0;
$totalAttendance = 0;

$unreadAnnouncements = 0;

// =====================================================
// LOAD ATTENDANCE AND ANNOUNCEMENT STATISTICS
// =====================================================

if ($student && !empty($student['student_profile_id'])) {

    $studentProfileId = (int)$student['student_profile_id'];

    // ATTENDANCE STATISTICS

    $attendanceStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_records,

            SUM(
                CASE
                    WHEN attendance_status = 'Present'
                    THEN 1 ELSE 0
                END
            ) AS present_count,

            SUM(
                CASE
                    WHEN attendance_status = 'Absent'
                    THEN 1 ELSE 0
                END
            ) AS absent_count,

            SUM(
                CASE
                    WHEN attendance_status = 'Late'
                    THEN 1 ELSE 0
                END
            ) AS late_count,

            SUM(
                CASE
                    WHEN attendance_status = 'Excused'
                    THEN 1 ELSE 0
                END
            ) AS excused_count

        FROM student_attendance
        WHERE student_id = ?
    ");

    $attendanceStmt->execute([$studentProfileId]);

    $attendance = $attendanceStmt->fetch(PDO::FETCH_ASSOC);

    if ($attendance) {

        $presentCount = (int)($attendance['present_count'] ?? 0);
        $absentCount = (int)($attendance['absent_count'] ?? 0);
        $lateCount = (int)($attendance['late_count'] ?? 0);
        $excusedCount = (int)($attendance['excused_count'] ?? 0);

        $totalAttendance = $presentCount + $absentCount + $lateCount;

        if ($totalAttendance > 0) {

            $attendanceRate = (
                ($presentCount + $lateCount) / $totalAttendance
            ) * 100;

        }
    }

    // UNREAD ANNOUNCEMENTS

    $announcementStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM announcement_recipients ar
        INNER JOIN announcements a
            ON a.id = ar.announcement_id
        WHERE ar.student_id = ?
          AND ar.read_at IS NULL
          AND a.status = 'published'
          AND a.target_type IN ('students', 'both')
          AND (a.publish_at IS NULL OR a.publish_at <= NOW())
          AND (a.expires_at IS NULL OR a.expires_at > NOW())
    ");

    $announcementStmt->execute([$studentProfileId]);

    $unreadAnnouncements = (int)$announcementStmt->fetchColumn();
}

$attendanceRate = round($attendanceRate, 1);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Student Dashboard | XPONENT TECHNICAL TRAINING COLLEGE</title>

<style>

:root {
    --navy: #10243a;
    --navy-light: #193653;
    --gold: #c99a24;
    --gold-light: #e1b94f;
    --background: #f3f5f9;
    --white: #ffffff;
    --text: #26364a;
    --muted: #778397;
    --border: #e9edf3;
    --green: #16834a;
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

.dashboard-layout {
    display: flex;
    min-height: 100vh;
}

/* =====================================================
   SIDEBAR
===================================================== */

.sidebar {
    width: 255px;
    background: var(--navy);
    color: white;
    padding: 25px 18px;
    position: fixed;
    top: 0;
    left: 0;
    bottom: 0;
    display: flex;
    flex-direction: column;
    z-index: 100;
    overflow-y: auto;
}

.brand {
    padding: 5px 10px 28px;
    border-bottom: 1px solid rgba(255,255,255,.12);
}

.brand h2 {
    color: var(--gold);
    font-size: 19px;
    letter-spacing: 1px;
}

.brand p {
    font-size: 12px;
    margin-top: 6px;
    color: #d4dce7;
}

.sidebar-label {
    color: #93a4b8;
    font-size: 10px;
    font-weight: bold;
    letter-spacing: 1.5px;
    padding: 25px 12px 12px;
}

.nav-link {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 14px;
    margin-bottom: 5px;
    color: #dce5ef;
    text-decoration: none;
    border-radius: 7px;
    font-size: 13px;
    transition: .2s;
}

.nav-link:hover,
.nav-link.active {
    background: var(--gold);
    color: var(--navy);
    font-weight: bold;
}

.nav-icon {
    width: 22px;
    text-align: center;
    font-size: 16px;
    flex-shrink: 0;
}

.announcement-badge {
    background: var(--gold-light);
    color: var(--navy);
    min-width: 21px;
    height: 21px;
    padding: 0 6px;
    border-radius: 20px;
    display: inline-flex;
    justify-content: center;
    align-items: center;
    font-size: 10px;
    font-weight: bold;
    margin-left: auto;
    flex-shrink: 0;
}

.nav-link:hover .announcement-badge {
    background: var(--navy);
    color: white;
}

.sidebar-bottom {
    margin-top: auto;
    padding-top: 20px;
    border-top: 1px solid rgba(255,255,255,.12);
}

.logout-link {
    display: block;
    text-decoration: none;
    color: #ffb6b6;
    padding: 13px 14px;
    border-radius: 7px;
    font-size: 14px;
}

.logout-link:hover {
    background: rgba(255,255,255,.1);
}

/* =====================================================
   MAIN CONTENT
===================================================== */

.main-content {
    margin-left: 255px;
    width: calc(100% - 255px);
    min-width: 0;
}

/* =====================================================
   TOPBAR
===================================================== */

.topbar {
    min-height: 75px;
    background: var(--white);
    border-bottom: 1px solid var(--border);
    padding: 12px 35px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
}

.topbar-title h3 {
    color: var(--navy);
    font-size: 18px;
}

.topbar-title p {
    color: var(--muted);
    font-size: 12px;
    margin-top: 5px;
}

.topbar-profile {
    display: flex;
    align-items: center;
    gap: 12px;
}

.avatar-link {
    display: inline-flex;
    text-decoration: none;
    border-radius: 50%;
    outline-offset: 3px;
}

.avatar {
    width: 42px;
    height: 42px;
    background: var(--navy);
    color: var(--gold);
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    font-weight: bold;
    font-size: 15px;
    transition: .2s ease;
}

.avatar-link:hover .avatar {
    background: var(--gold);
    color: var(--navy);
    transform: scale(1.05);
}

.avatar-link:focus-visible {
    outline: 2px solid var(--gold);
}

.profile-info strong {
    display: block;
    font-size: 13px;
    color: var(--navy);
}

.profile-info span {
    display: block;
    font-size: 11px;
    color: var(--muted);
    margin-top: 4px;
}

/* =====================================================
   CONTENT
===================================================== */

.content {
    padding: 32px 35px;
    max-width: 1450px;
    margin: auto;
}

.welcome-section {
    background: linear-gradient(120deg, #10243a, #21476b);
    padding: 32px;
    border-radius: 12px;
    color: white;
    margin-bottom: 28px;
    position: relative;
    overflow: hidden;
}

.welcome-section:after {
    content: "";
    position: absolute;
    width: 200px;
    height: 200px;
    right: -60px;
    top: -80px;
    border: 25px solid rgba(201,154,36,.15);
    border-radius: 50%;
}

.welcome-section h1 {
    font-size: 25px;
    margin-bottom: 10px;
    position: relative;
    z-index: 1;
}

.welcome-section p {
    color: #d5e0ec;
    font-size: 14px;
    line-height: 1.7;
    position: relative;
    z-index: 1;
}

.welcome-badge {
    display: inline-block;
    background: var(--gold);
    color: var(--navy);
    padding: 7px 12px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
    margin-top: 18px;
}

/* =====================================================
   SECTION HEADINGS
===================================================== */

.section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 18px;
    gap: 12px;
}

.section-heading h2 {
    color: var(--navy);
    font-size: 18px;
}

.section-heading p {
    color: var(--muted);
    font-size: 12px;
    margin-top: 5px;
}

/* =====================================================
   ACADEMIC CARDS
===================================================== */

.academic-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 30px;
}

.academic-card {
    background: var(--white);
    padding: 22px;
    border-radius: 10px;
    border: 1px solid var(--border);
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
    min-width: 0;
    transition: .2s;
}

.academic-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 7px 18px rgba(16,36,58,.08);
}

.card-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 18px;
}

.card-icon {
    width: 42px;
    height: 42px;
    display: flex;
    justify-content: center;
    align-items: center;
    border-radius: 9px;
    background: #fff5d9;
    color: #a77a13;
    font-size: 19px;
}

.card-label {
    color: var(--muted);
    font-size: 12px;
    font-weight: bold;
    margin-bottom: 9px;
}

.card-value {
    color: var(--navy);
    font-size: 17px;
    font-weight: bold;
    overflow-wrap: anywhere;
}

.status-value {
    display: inline-block;
    background: #e5f5eb;
    color: var(--green);
    padding: 7px 12px;
    border-radius: 20px;
    font-size: 12px;
}

/* =====================================================
   ATTENDANCE
===================================================== */

.attendance-panel {
    background: white;
    padding: 25px;
    border-radius: 10px;
    border: 1px solid var(--border);
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
    margin-bottom: 30px;
}

.attendance-panel-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    margin-bottom: 22px;
}

.attendance-panel-header h2 {
    color: var(--navy);
    font-size: 17px;
}

.attendance-panel-header p {
    color: var(--muted);
    font-size: 12px;
    margin-top: 6px;
}

.attendance-view-link {
    background: var(--navy);
    color: white;
    text-decoration: none;
    padding: 10px 15px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: bold;
    transition: .2s;
}

.attendance-view-link:hover {
    background: var(--gold);
    color: var(--navy);
}

.attendance-overview {
    display: grid;
    grid-template-columns: 1.2fr repeat(4, 1fr);
    gap: 14px;
}

.attendance-rate-card {
    background: var(--navy);
    border-radius: 9px;
    padding: 20px;
    color: white;
    display: flex;
    flex-direction: column;
    justify-content: center;
}

.attendance-rate-card span {
    color: #d2deeb;
    font-size: 11px;
    margin-bottom: 10px;
}

.attendance-rate-card h3 {
    color: var(--gold);
    font-size: 29px;
    margin-bottom: 10px;
}

.attendance-progress {
    width: 100%;
    height: 7px;
    background: rgba(255,255,255,.18);
    border-radius: 20px;
    overflow: hidden;
}

.attendance-progress div {
    height: 100%;
    background: var(--gold);
    border-radius: 20px;
    width: <?= min(100, max(0, $attendanceRate)) ?>%;
}

.attendance-stat {
    background: #f8fafc;
    border: 1px solid var(--border);
    border-radius: 9px;
    padding: 18px 12px;
    text-align: center;
}

.attendance-stat .stat-icon {
    font-size: 20px;
    margin-bottom: 12px;
}

.attendance-stat h3 {
    color: var(--navy);
    font-size: 24px;
    margin-bottom: 6px;
}

.attendance-stat p {
    color: var(--muted);
    font-size: 11px;
}

.attendance-stat.present .stat-icon { color: #16834a; }
.attendance-stat.absent .stat-icon { color: #c43e46; }
.attendance-stat.late .stat-icon { color: #b17b10; }
.attendance-stat.excused .stat-icon { color: #315d9b; }

.attendance-empty {
    background: #fff8e8;
    border: 1px solid #f1dfb0;
    border-radius: 8px;
    padding: 16px;
    color: #795b17;
    font-size: 12px;
    line-height: 1.6;
    margin-top: 15px;
}

/* =====================================================
   INFORMATION PANELS
===================================================== */

.information-grid {
    display: grid;
    grid-template-columns: 1.5fr 1fr;
    gap: 20px;
    margin-bottom: 30px;
}

.panel {
    background: white;
    padding: 25px;
    border-radius: 10px;
    border: 1px solid var(--border);
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
    min-width: 0;
}

.panel h2 {
    font-size: 17px;
    color: var(--navy);
    margin-bottom: 22px;
}

.details-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
}

.detail-item {
    border-bottom: 1px solid var(--border);
    padding-bottom: 12px;
    min-width: 0;
}

.detail-item strong {
    display: block;
    color: var(--muted);
    font-size: 11px;
    margin-bottom: 8px;
}

.detail-item span {
    display: block;
    color: var(--navy);
    font-size: 13px;
    font-weight: bold;
    overflow-wrap: anywhere;
}

.course-panel {
    background: var(--navy);
    color: white;
}

.course-panel h2 { color: white; }

.course-icon {
    width: 52px;
    height: 52px;
    background: rgba(201,154,36,.16);
    color: var(--gold);
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 25px;
    margin-bottom: 18px;
}

.course-panel h3 {
    color: var(--gold);
    font-size: 17px;
    margin-bottom: 12px;
}

.course-panel p {
    color: #d4dce7;
    font-size: 13px;
    line-height: 1.8;
}

.course-meta {
    margin-top: 20px;
    padding-top: 15px;
    border-top: 1px solid rgba(255,255,255,.15);
    font-size: 12px;
    line-height: 2;
}

/* =====================================================
   QUICK ACCESS
===================================================== */

.quick-access {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 30px;
}

.quick-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 22px;
    display: flex;
    align-items: center;
    gap: 16px;
    text-decoration: none;
    transition: .2s;
    min-width: 0;
}

.quick-card:hover {
    border-color: var(--gold);
    transform: translateY(-2px);
    box-shadow: 0 5px 14px rgba(16,36,58,.06);
}

.quick-icon {
    width: 48px;
    height: 48px;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 9px;
    background: #fff5d9;
    font-size: 21px;
}

.quick-card h3 {
    color: var(--navy);
    font-size: 14px;
    margin-bottom: 6px;
}

.quick-card p {
    color: var(--muted);
    font-size: 11px;
    line-height: 1.5;
}

.quick-card p strong {
    display: block;
    color: #c43e46;
    margin-top: 6px;
}

/* =====================================================
   EMPTY STATE
===================================================== */

.empty {
    background: #fff8e8;
    border: 1px solid #f1dfb0;
    padding: 22px;
    border-radius: 9px;
    color: #795b17;
    line-height: 1.7;
    font-size: 13px;
}

/* =====================================================
   FOOTER
===================================================== */

.footer {
    padding: 25px 35px;
    text-align: center;
    color: var(--muted);
    font-size: 12px;
    border-top: 1px solid var(--border);
    background: white;
}

/* =====================================================
   MOBILE MENU
===================================================== */

.menu-toggle {
    display: none;
    background: var(--navy);
    color: white;
    border: none;
    padding: 9px 12px;
    border-radius: 5px;
    cursor: pointer;
    font-size: 18px;
}

.sidebar-overlay {
    display: none;
}

/* =====================================================
   RESPONSIVE DESIGN
===================================================== */

@media(max-width: 1200px) {

    .attendance-overview {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }

    .attendance-rate-card {
        grid-column: 1 / -1;
    }
}

@media(max-width: 1050px) {

    .academic-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .information-grid {
        grid-template-columns: 1fr;
    }
}

@media(max-width: 768px) {

    .sidebar {
        transform: translateX(-100%);
        transition: transform .3s ease;
    }

    .sidebar.open {
        transform: translateX(0);
    }

    .sidebar-overlay.show {
        display: block;
        position: fixed;
        inset: 0;
        background: rgba(0,0,0,.45);
        z-index: 90;
    }

    .main-content {
        margin-left: 0;
        width: 100%;
    }

    .topbar {
        padding: 12px 18px;
    }

    .menu-toggle {
        display: block;
    }

    .content {
        padding: 22px 18px;
    }

    .academic-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .attendance-overview {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .attendance-rate-card {
        grid-column: 1 / -1;
    }
}

@media(max-width: 520px) {

    .academic-grid,
    .quick-access,
    .details-grid {
        grid-template-columns: 1fr;
    }

    .welcome-section {
        padding: 24px;
    }

    .welcome-section h1 {
        font-size: 21px;
    }

    .profile-info {
        display: none;
    }

    .topbar-title h3 {
        font-size: 15px;
    }

    .attendance-overview {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .attendance-rate-card {
        grid-column: 1 / -1;
    }
}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="dashboard-layout">

    <!-- =================================================
         SIDEBAR
    ================================================== -->

    <aside class="sidebar" id="sidebar">

        <div class="brand">
            <h2>XPONENT TECHNICAL</h2>
            <p>Student Management Portal</p>
        </div>

        <div class="sidebar-label">MAIN MENU</div>

        <a href="dashboard.php" class="nav-link active">
            <span class="nav-icon">⌂</span>
            Dashboard
        </a>

        <a href="results.php" class="nav-link">
            <span class="nav-icon">▤</span>
            Examination Results
        </a>

        <div class="sidebar-label">ACADEMIC SERVICES</div>

        <a href="my_course.php" class="nav-link">
            <span class="nav-icon">▣</span>
            My Course
        </a>

        <a href="my_units.php" class="nav-link">
            <span class="nav-icon">▦</span>
            My Units
        </a>

        <a href="timetable.php" class="nav-link">
            <span class="nav-icon">▤</span>
            Timetable
        </a>

        <!-- LEARNING AND ASSESSMENTS -->

        <div class="sidebar-label">LEARNING &amp; ASSESSMENTS</div>

        <a href="learning_materials.php" class="nav-link">
            <span class="nav-icon">📚</span>
            Learning Materials
        </a>

        <a href="takeaway_cats.php" class="nav-link">
            <span class="nav-icon">📝</span>
            Takeaway CATs
        </a>

        <a href="online_cats.php" class="nav-link">
            <span class="nav-icon">💻</span>
            Online CATs
        </a>

        <!-- CAT RESULTS LINK REMOVED FROM SIDEBAR -->

        <!-- STUDENT SERVICES -->

        <div class="sidebar-label">STUDENT SERVICES</div>

        <a href="attendance.php" class="nav-link">
            <span class="nav-icon">◷</span>
            Attendance
        </a>

        <a href="announcements.php" class="nav-link">

            <span class="nav-icon">📢</span>

            <span style="flex:1;">Announcements</span>

            <span
                class="announcement-badge"
                id="announcementBadge"
                <?= $unreadAnnouncements <= 0 ? 'style="display:none;"' : '' ?>
            >
                <?= $unreadAnnouncements > 99 ? '99+' : $unreadAnnouncements ?>
            </span>

        </a>

        <a href="fee_statements.php" class="nav-link">
            <span class="nav-icon">▣</span>
            Fee Statements
        </a>

        <div class="sidebar-bottom">

            <a href="logout.php" class="logout-link">
                ⇥ &nbsp; Sign Out
            </a>

        </div>

    </aside>

    <div
        class="sidebar-overlay"
        id="sidebarOverlay"
        onclick="toggleSidebar()"
    ></div>

    <!-- =================================================
         MAIN CONTENT
    ================================================== -->

    <div class="main-content">

        <header class="topbar">

            <div style="display:flex; align-items:center; gap:14px;">

                <button
                    class="menu-toggle"
                    type="button"
                    onclick="toggleSidebar()"
                    aria-label="Open navigation menu"
                >
                    ☰
                </button>

                <div class="topbar-title">
                    <h3>Student Dashboard</h3>
                    <p>XPONENT TECHNICAL TRAINING COLLEGE</p>
                </div>

            </div>

            <div class="topbar-profile">

                <a
                    href="profile.php"
                    class="avatar-link"
                    title="View and manage your profile"
                    aria-label="Open My Profile"
                >
                    <div class="avatar">
                        <?= e($initials) ?>
                    </div>
                </a>

                <div class="profile-info">
                    <strong><?= e($studentName) ?></strong>
                    <span>Student Account</span>
                </div>

            </div>

        </header>

        <main class="content">

            <!-- =================================================
                 WELCOME
            ================================================== -->

            <section class="welcome-section">

                <h1>
                    Welcome back, <?= e($studentName) ?>!
                </h1>

                <p>
                    Welcome to your student portal. Access your academic
                    information, learning materials, CAT assessments,
                    examination results and other college services.
                </p>

                <span class="welcome-badge">
                    XPONENT TECHNICAL TRAINING COLLEGE STUDENT PORTAL
                </span>

            </section>

            <?php if ($student): ?>

                <!-- =================================================
                     ACADEMIC OVERVIEW
                ================================================== -->

                <div class="section-heading">
                    <div>
                        <h2>Academic Overview</h2>
                        <p>Your current enrolment information.</p>
                    </div>
                </div>

                <section class="academic-grid">

                    <div class="academic-card">
                        <div class="card-top">
                            <div class="card-icon">▤</div>
                        </div>
                        <div class="card-label">Admission Number</div>
                        <div class="card-value">
                            <?= e($student['admission_number']) ?>
                        </div>
                    </div>

                    <div class="academic-card">
                        <div class="card-top">
                            <div class="card-icon">▣</div>
                        </div>
                        <div class="card-label">Enrolled Course</div>
                        <div class="card-value">
                            <?= e($student['course_name'] ?: 'Not assigned') ?>
                        </div>
                    </div>

                    <div class="academic-card">
                        <div class="card-top">
                            <div class="card-icon">▦</div>
                        </div>
                        <div class="card-label">Academic Year</div>
                        <div class="card-value">
                            <?= e($student['academic_year'] ?: 'Not assigned') ?>
                        </div>
                    </div>

                    <div class="academic-card">
                        <div class="card-top">
                            <div class="card-icon">◷</div>
                        </div>
                        <div class="card-label">Intake Month</div>
                        <div class="card-value">
                            <?= e($student['intake_month'] ?: 'Not assigned') ?>
                        </div>
                    </div>

                    <div class="academic-card">
                        <div class="card-top">
                            <div class="card-icon">▧</div>
                        </div>
                        <div class="card-label">Semester / Term</div>
                        <div class="card-value">
                            <?= e($student['semester'] ?: 'Not assigned') ?>
                        </div>
                    </div>

                    <div class="academic-card">
                        <div class="card-top">
                            <div class="card-icon">✓</div>
                        </div>
                        <div class="card-label">Enrolment Status</div>
                        <div class="card-value">
                            <span class="status-value">
                                <?= e(ucfirst($student['enrolment_status'] ?: 'Not enrolled')) ?>
                            </span>
                        </div>
                    </div>

                </section>

                <!-- =================================================
                     ATTENDANCE OVERVIEW
                ================================================== -->

                <div class="section-heading">
                    <div>
                        <h2>Attendance Overview</h2>
                        <p>Monitor your attendance performance.</p>
                    </div>
                </div>

                <section class="attendance-panel">

                    <div class="attendance-panel-header">

                        <div>
                            <h2>Your Attendance Summary</h2>
                            <p>
                                Based on attendance records submitted by your lecturers.
                            </p>
                        </div>

                        <a href="attendance.php" class="attendance-view-link">
                            View Full Attendance →
                        </a>

                    </div>

                    <div class="attendance-overview">

                        <div class="attendance-rate-card">
                            <span>Overall Attendance Rate</span>

                            <h3>
                                <?= number_format($attendanceRate, 1) ?>%
                            </h3>

                            <div class="attendance-progress">
                                <div></div>
                            </div>
                        </div>

                        <div class="attendance-stat present">
                            <div class="stat-icon">✓</div>
                            <h3><?= $presentCount ?></h3>
                            <p>Present</p>
                        </div>

                        <div class="attendance-stat absent">
                            <div class="stat-icon">✕</div>
                            <h3><?= $absentCount ?></h3>
                            <p>Absent</p>
                        </div>

                        <div class="attendance-stat late">
                            <div class="stat-icon">◷</div>
                            <h3><?= $lateCount ?></h3>
                            <p>Late</p>
                        </div>

                        <div class="attendance-stat excused">
                            <div class="stat-icon">✓</div>
                            <h3><?= $excusedCount ?></h3>
                            <p>Excused</p>
                        </div>

                    </div>

                    <?php if ($totalAttendance === 0): ?>

                        <div class="attendance-empty">

                            <strong>No attendance records yet.</strong>

                            Your attendance summary will appear here once
                            your lecturers begin recording attendance.

                        </div>

                    <?php endif; ?>

                </section>

                <!-- =================================================
                     STUDENT INFORMATION
                ================================================== -->

                <div class="section-heading">
                    <div>
                        <h2>Student Information</h2>
                        <p>Your registered personal details.</p>
                    </div>
                </div>

                <section class="information-grid">

                    <div class="panel">

                        <h2>Personal Information</h2>

                        <div class="details-grid">

                            <div class="detail-item">
                                <strong>Full Name</strong>
                                <span><?= e($studentName) ?></span>
                            </div>

                            <div class="detail-item">
                                <strong>Email Address</strong>
                                <span><?= e($studentUser['email'] ?? 'Not provided') ?></span>
                            </div>

                            <div class="detail-item">
                                <strong>Admission Number</strong>
                                <span><?= e($student['admission_number']) ?></span>
                            </div>

                            <div class="detail-item">
                                <strong>Phone Number</strong>
                                <span><?= e($studentUser['phone'] ?? 'Not provided') ?></span>
                            </div>

                            <div class="detail-item">
                                <strong>Gender</strong>
                                <span><?= e($student['gender'] ?: 'Not provided') ?></span>
                            </div>

                            <div class="detail-item">
                                <strong>Date of Birth</strong>
                                <span><?= e($student['date_of_birth'] ?: 'Not provided') ?></span>
                            </div>

                            <div class="detail-item">
                                <strong>Admission Date</strong>
                                <span><?= e($student['admission_date'] ?: 'Not provided') ?></span>
                            </div>

                            <div class="detail-item">
                                <strong>Address</strong>
                                <span><?= e($student['address'] ?: 'Not provided') ?></span>
                            </div>

                        </div>

                    </div>

                    <!-- COURSE INFORMATION -->

                    <div class="panel course-panel">

                        <h2>My Academic Programme</h2>

                        <div class="course-icon">▣</div>

                        <h3>
                            <?= e($student['course_name'] ?: 'Course Not Assigned') ?>
                        </h3>

                        <p>
                            Your academic programme at XPONENT TECHNICAL
                            TRAINING COLLEGE.
                        </p>

                        <div class="course-meta">

                            <div>
                                <strong>Category:</strong>
                                <?= e($student['course_category'] ?: 'Not specified') ?>
                            </div>

                            <div>
                                <strong>Duration:</strong>
                                <?= e($student['duration'] ?: 'Not specified') ?>
                            </div>

                            <div>
                                <strong>Enrolment Date:</strong>
                                <?= e($student['enrolment_date'] ?: 'Not provided') ?>
                            </div>

                        </div>

                    </div>

                </section>

                <!-- =================================================
                     QUICK ACCESS
                ================================================== -->

                <div class="section-heading">
                    <div>
                        <h2>Quick Access</h2>
                        <p>Access your important student services.</p>
                    </div>
                </div>

                <section class="quick-access">

                    <a href="results.php" class="quick-card">

                        <div class="quick-icon">📊</div>

                        <div>
                            <h3>Examination Results</h3>

                            <p>
                                View your published examination results
                                and print result slips.
                            </p>
                        </div>

                    </a>

                    <a href="my_course.php" class="quick-card">

                        <div class="quick-icon">🎓</div>

                        <div>
                            <h3>My Course</h3>

                            <p>
                                View your enrolled programme, course
                                duration and academic details.
                            </p>
                        </div>

                    </a>

                    <a href="my_units.php" class="quick-card">

                        <div class="quick-icon">📚</div>

                        <div>
                            <h3>My Units</h3>

                            <p>
                                View the course units you are registered
                                to study.
                            </p>
                        </div>

                    </a>

                    <a href="learning_materials.php" class="quick-card">

                        <div class="quick-icon">📖</div>

                        <div>
                            <h3>Learning Materials</h3>

                            <p>
                                Access and download reading materials,
                                notes, presentations and other resources
                                uploaded by your lecturers.
                            </p>
                        </div>

                    </a>

                    <a href="takeaway_cats.php" class="quick-card">

                        <div class="quick-icon">📝</div>

                        <div>
                            <h3>Takeaway CATs</h3>

                            <p>
                                View and download CAT assignments provided
                                by your lecturers.
                            </p>
                        </div>

                    </a>

                    <a href="online_cats.php" class="quick-card">

                        <div class="quick-icon">💻</div>

                        <div>
                            <h3>Online CATs</h3>

                            <p>
                                View available online CAT examinations,
                                follow their instructions and submit
                                your answers online.
                            </p>
                        </div>

                    </a>

                    <a href="attendance.php" class="quick-card">

                        <div class="quick-icon">📋</div>

                        <div>
                            <h3>My Attendance</h3>

                            <p>
                                View your attendance records and monitor
                                your attendance performance.
                            </p>
                        </div>

                    </a>

                    <a href="timetable.php" class="quick-card">

                        <div class="quick-icon">📅</div>

                        <div>
                            <h3>My Timetable</h3>

                            <p>
                                View your scheduled lessons, class times,
                                rooms and lecturers.
                            </p>
                        </div>

                    </a>

                    <a href="announcements.php" class="quick-card">

                        <div class="quick-icon">📢</div>

                        <div>

                            <h3>College Announcements</h3>

                            <p>
                                Read important college notices, lecturer
                                updates, academic information and urgent
                                announcements.

                                <strong
                                    id="announcementQuickCount"
                                    <?= $unreadAnnouncements <= 0 ? 'style="display:none;"' : '' ?>
                                >
                                    You have <?= $unreadAnnouncements ?>
                                    unread announcement<?= $unreadAnnouncements === 1 ? '' : 's' ?>.
                                </strong>

                                <span
                                    id="announcementQuickEmpty"
                                    <?= $unreadAnnouncements > 0 ? 'style="display:none;"' : '' ?>
                                >
                                    You have no unread announcements.
                                </span>

                            </p>

                        </div>

                    </a>

                    <a href="fee_statements.php" class="quick-card">

                        <div class="quick-icon">💳</div>

                        <div>
                            <h3>Fee Statements</h3>

                            <p>
                                View your invoices, payments and
                                outstanding fee balance.
                            </p>
                        </div>

                    </a>

                </section>

            <?php else: ?>

                <div class="empty">

                    <strong>Student profile not found.</strong>

                    <p>
                        Your student profile has not been created yet.
                        Please contact the college administration.
                    </p>

                </div>

            <?php endif; ?>

        </main>

        <footer class="footer">

            &copy; <?= date('Y') ?>
            XPONENT TECHNICAL TRAINING COLLEGE.
            All rights reserved.

        </footer>

    </div>

</div>

<!-- =====================================================
     MOBILE SIDEBAR
===================================================== -->

<script>

function toggleSidebar() {

    const sidebar = document.getElementById('sidebar');

    const overlay = document.getElementById('sidebarOverlay');

    sidebar.classList.toggle('open');

    overlay.classList.toggle('show');

}

</script>

<!-- =====================================================
     DASHBOARD SCROLL RESTORATION
===================================================== -->

<script>

(function () {

    'use strict';

    const storageKey = 'xponent_student_dashboard_scroll';

    let restorePosition = false;

    let scrollSaveTimeout = null;

    if ('scrollRestoration' in history) {
        history.scrollRestoration = 'manual';
    }

    function saveScrollPosition() {

        try {

            sessionStorage.setItem(
                storageKey,
                String(window.scrollY)
            );

        } catch (error) {

            console.error(
                'Unable to save student dashboard scroll position:',
                error
            );

        }

    }

    function restoreScrollPosition() {

        if (!restorePosition) {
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
                    behavior: 'auto'
                });

            });

        });

    }

    function detectNavigation() {

        const navigationEntry =
            performance.getEntriesByType('navigation')[0];

        if (
            navigationEntry &&
            navigationEntry.type === 'back_forward'
        ) {

            restorePosition = true;

        } else {

            try {

                restorePosition =
                    sessionStorage.getItem(storageKey) !== null;

            } catch (error) {

                restorePosition = false;

            }

        }

    }

    detectNavigation();

    document.addEventListener('click', function (event) {

        const link = event.target.closest('a');

        if (!link) {
            return;
        }

        if (
            event.ctrlKey ||
            event.metaKey ||
            event.shiftKey ||
            event.altKey ||
            event.button !== 0
        ) {
            return;
        }

        if (link.target && link.target !== '_self') {
            return;
        }

        const href = link.getAttribute('href');

        if (
            !href ||
            href.startsWith('#') ||
            href.startsWith('javascript:')
        ) {
            return;
        }

        if (link.href.includes('logout.php')) {

            try {
                sessionStorage.removeItem(storageKey);
            } catch (error) {}

            return;
        }

        let destination;

        try {

            destination = new URL(
                link.href,
                window.location.href
            );

        } catch (error) {

            return;

        }

        if (
            destination.origin === window.location.origin &&
            destination.pathname.includes('/student/')
        ) {

            saveScrollPosition();

        }

    });

    window.addEventListener('scroll', function () {

        clearTimeout(scrollSaveTimeout);

        scrollSaveTimeout = setTimeout(function () {

            saveScrollPosition();

        }, 150);

    }, { passive: true });

    window.addEventListener('beforeunload', function () {

        saveScrollPosition();

    });

    window.addEventListener('load', function () {

        restoreScrollPosition();

    });

    window.addEventListener('pageshow', function (event) {

        if (event.persisted) {
            restorePosition = true;
        }

        restoreScrollPosition();

    });

})();

</script>

<!-- =====================================================
     LIVE ANNOUNCEMENT NOTIFICATIONS
===================================================== -->

<script>

document.addEventListener('DOMContentLoaded', function () {

    const badge = document.getElementById('announcementBadge');

    const quickCount =
        document.getElementById('announcementQuickCount');

    const quickEmpty =
        document.getElementById('announcementQuickEmpty');

    let isChecking = false;

    async function updateAnnouncementCount() {

        if (isChecking) {
            return;
        }

        isChecking = true;

        try {

            const response = await fetch(
                'unread_announcement_count.php',
                {
                    method: 'GET',
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json'
                    }
                }
            );

            if (!response.ok) {
                throw new Error(
                    'Unable to retrieve notification count.'
                );
            }

            const data = await response.json();

            if (!data.success) {
                throw new Error(
                    'Notification update was unsuccessful.'
                );
            }

            const count = Math.max(
                0,
                Number(data.unread) || 0
            );

            if (count > 0) {

                badge.textContent = count > 99 ? '99+' : count;

                badge.style.display = 'inline-flex';

                quickCount.textContent =
                    'You have ' + count +
                    ' unread announcement' +
                    (count === 1 ? '.' : 's.');

                quickCount.style.display = 'block';

                quickEmpty.style.display = 'none';

            } else {

                badge.style.display = 'none';

                quickCount.style.display = 'none';

                quickEmpty.style.display = 'inline';

            }

        } catch (error) {

            console.error(
                'Live announcement notification error:',
                error
            );

        } finally {

            isChecking = false;

        }

    }

    updateAnnouncementCount();

    setInterval(updateAnnouncementCount, 10000);

});

</script>

</body>
</html>
```