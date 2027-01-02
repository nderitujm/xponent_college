
<?php
require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// =====================================================
// STAFF INFORMATION
// =====================================================

$staffName   = $staffUser['full_name'] ?? 'Staff Member';
$staffNumber = $staffUser['staff_number'] ?? 'Not assigned';
$department  = $staffUser['department'] ?? 'Not specified';
$jobTitle    = $staffUser['job_title'] ?? 'Not specified';
$email       = $staffUser['email'] ?? 'Not specified';

$staffProfileId = (int)$staffUser['staff_profile_id'];

// =====================================================
// UNREAD COURSE ASSIGNMENTS
// =====================================================

$stmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM staff_course_assignments
    WHERE staff_id = ?
      AND assignment_status = 'Active'
      AND staff_viewed_at IS NULL
");
$stmt->execute([$staffProfileId]);
$newCourses = (int)$stmt->fetchColumn();

// =====================================================
// UNREAD UNIT ASSIGNMENTS
// =====================================================

$stmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM staff_course_unit_assignments scua
    INNER JOIN course_units cu
        ON cu.id = scua.course_unit_id
    WHERE scua.staff_id = ?
      AND scua.assignment_status = 'Active'
      AND cu.unit_status = 'Active'
      AND scua.staff_viewed_at IS NULL
");
$stmt->execute([$staffProfileId]);
$newUnits = (int)$stmt->fetchColumn();

// =====================================================
// UNREAD TIMETABLE ENTRIES
// =====================================================

$stmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM staff_teaching_timetable tt
    INNER JOIN staff_course_assignments sca
        ON sca.id = tt.assignment_id
    WHERE sca.staff_id = ?
      AND sca.assignment_status = 'Active'
      AND tt.schedule_status = 'Active'
      AND tt.staff_viewed_at IS NULL
");
$stmt->execute([$staffProfileId]);
$newTimetable = (int)$stmt->fetchColumn();

// =====================================================
// UNREAD ANNOUNCEMENTS
// =====================================================

$stmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM announcement_staff_recipients ar
    INNER JOIN announcements a
        ON a.id = ar.announcement_id
    WHERE ar.staff_id = ?
      AND ar.read_at IS NULL
      AND a.created_by_role = 'admin'
      AND a.target_type IN ('staff', 'both')
      AND a.status = 'published'
      AND (a.publish_at IS NULL OR a.publish_at <= NOW())
      AND (a.expires_at IS NULL OR a.expires_at > NOW())
");
$stmt->execute([$staffProfileId]);
$unreadAnnouncements = (int)$stmt->fetchColumn();

// =====================================================
// STAFF INITIALS
// =====================================================

$initials = '';

foreach (preg_split('/\s+/', trim($staffName)) as $part) {
    if ($part !== '') {
        $initials .= strtoupper(substr($part, 0, 1));
    }
}

$initials = substr($initials, 0, 2);
?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Staff Dashboard | XPONENT TECHNICAL TRAINING COLLEGE</title>
<meta name="theme-color" content="#10243a">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<link rel="stylesheet"
      href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<style>

:root {
    --navy: #10243a;
    --navy-light: #1b3b5c;
    --gold: #c99a24;
    --gold-light: #e1b94f;
    --background: #f3f6fa;
    --white: #ffffff;
    --text: #26364a;
    --muted: #788598;
    --border: #e7ebf0;
    --green: #16834a;
}

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: 'Inter', Arial, sans-serif;
    background: var(--background);
    color: var(--text);
    min-height: 100vh;
}

/* =====================================================
   HEADER
===================================================== */

.header {
    background: linear-gradient(115deg, #10243a, #1b3b5c);
    color: white;
    padding: 20px 5%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    flex-wrap: wrap;
    border-bottom: 4px solid var(--gold);
    box-shadow: 0 5px 20px rgba(16,36,58,0.13);
}

.brand {
    display: flex;
    align-items: center;
    gap: 14px;
}

.brand-logo {
    width: 48px;
    height: 48px;
    border: 2px solid var(--gold);
    border-radius: 12px;
    display: flex;
    justify-content: center;
    align-items: center;
    color: var(--gold-light);
    font-size: 27px;
    font-weight: 800;
    flex-shrink: 0;
}

.brand-text h2 {
    font-size: 19px;
    letter-spacing: 1px;
    color: var(--gold-light);
    font-weight: 800;
}

.brand-text p {
    font-size: 11px;
    color: #d5dfeb;
    margin-top: 5px;
    letter-spacing: .6px;
}

.header-right {
    display: flex;
    align-items: center;
    gap: 14px;
}

.user-info {
    display: flex;
    align-items: center;
    gap: 10px;
}

.user-avatar {
    width: 39px;
    height: 39px;
    background: var(--gold);
    color: var(--navy);
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    font-weight: 800;
    font-size: 14px;
}

.user-details small {
    display: block;
    font-size: 10px;
    color: #cbd5e1;
    margin-bottom: 3px;
}

.user-details strong {
    font-size: 13px;
    color: white;
}

.logout {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: var(--gold);
    color: var(--navy);
    padding: 11px 17px;
    border-radius: 7px;
    text-decoration: none;
    font-size: 12px;
    font-weight: 800;
    transition: .25s;
}

.logout:hover {
    background: white;
    transform: translateY(-2px);
}

/* =====================================================
   MAIN CONTAINER
===================================================== */

.dashboard-container {
    max-width: 1450px;
    margin: 0 auto;
    padding: 32px 5%;
}

/* =====================================================
   QUICK NAVIGATION
===================================================== */

.quick-navigation {
    display: flex;
    align-items: center;
    gap: 9px;
    flex-wrap: wrap;
    background: white;
    border: 1px solid var(--border);
    border-radius: 9px;
    padding: 13px;
    margin-bottom: 28px;
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.quick-navigation a {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 13px;
    border-radius: 6px;
    color: var(--navy);
    text-decoration: none;
    font-size: 11px;
    font-weight: 700;
    transition: .2s;
}

.quick-navigation a:hover {
    background: #f8f2e3;
    color: #9b7011;
}

.quick-navigation a i {
    color: #ad8016;
}

/* =====================================================
   WELCOME SECTION
===================================================== */

.welcome-section {
    position: relative;
    overflow: hidden;
    background: linear-gradient(110deg, #10243a, #21486d);
    color: white;
    padding: 32px;
    border-radius: 13px;
    margin-bottom: 32px;
    box-shadow: 0 8px 24px rgba(16,36,58,0.12);
}

.welcome-section::after {
    content: '';
    position: absolute;
    width: 220px;
    height: 220px;
    right: -55px;
    top: -100px;
    border: 28px solid rgba(225,185,79,0.09);
    border-radius: 50%;
}

.welcome-content {
    position: relative;
    z-index: 1;
    max-width: 700px;
}

.welcome-label {
    display: inline-block;
    color: var(--gold-light);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 2px;
    text-transform: uppercase;
    margin-bottom: 12px;
}

.welcome-section h1 {
    font-size: 27px;
    margin-bottom: 12px;
    font-weight: 800;
}

.welcome-section p {
    color: #dce5ef;
    font-size: 13px;
    line-height: 1.8;
}

.welcome-line {
    width: 55px;
    height: 4px;
    background: var(--gold);
    border-radius: 5px;
    margin-top: 20px;
}

/* =====================================================
   SECTION BANNERS
===================================================== */

.section-banner {
    width: 100%;
    background: linear-gradient(100deg, var(--navy), var(--navy-light));
    color: white;
    padding: 15px 20px;
    margin-bottom: 19px;
    border-left: 5px solid var(--gold);
    border-bottom: 2px solid var(--gold);
    border-radius: 5px;
    display: flex;
    align-items: center;
    gap: 12px;
}

.section-banner i {
    color: var(--gold-light);
    font-size: 17px;
}

.section-banner h2 {
    font-size: 14px;
    font-weight: 800;
    letter-spacing: .7px;
}

.section-description {
    color: var(--muted);
    font-size: 12px;
    margin: -5px 0 20px;
    line-height: 1.6;
}

/* =====================================================
   PROFILE CARDS
===================================================== */

.profile-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 35px;
}

.profile-card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 21px;
    display: flex;
    align-items: center;
    gap: 15px;
    box-shadow: 0 3px 12px rgba(16,36,58,0.035);
    transition: .25s;
    min-width: 0;
}

.profile-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 9px 22px rgba(16,36,58,0.08);
    border-color: #e7d29b;
}

.profile-icon {
    width: 43px;
    height: 43px;
    min-width: 43px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #f8f2e3;
    color: #ad8016;
    font-size: 17px;
}

.profile-details {
    min-width: 0;
}

.profile-details h3 {
    color: var(--muted);
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .7px;
    margin-bottom: 7px;
    font-weight: 700;
}

.profile-details p {
    color: var(--navy);
    font-size: 14px;
    font-weight: 800;
    overflow-wrap: anywhere;
    line-height: 1.5;
}

.status-text {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    color: var(--green) !important;
}

.status-dot {
    width: 8px;
    height: 8px;
    background: var(--green);
    border-radius: 50%;
}

/* =====================================================
   MODULE CARDS
===================================================== */

.modules-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 20px;
}

.module-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 11px;
    padding: 24px;
    display: flex;
    flex-direction: column;
    min-height: 245px;
    position: relative;
    overflow: hidden;
    transition: .3s ease;
}

.module-card::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 4px;
    background: linear-gradient(90deg, var(--navy), var(--gold));
}

.module-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 12px 28px rgba(16,36,58,0.09);
    border-color: #e4d4aa;
}

.module-icon {
    width: 48px;
    height: 48px;
    border-radius: 11px;
    background: #f8f2e3;
    color: #ad8016;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    margin-bottom: 19px;
}

.module-card h3 {
    color: var(--navy);
    font-size: 15px;
    font-weight: 800;
    margin-bottom: 10px;
}

.module-card p {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.8;
    flex-grow: 1;
}

.module-card p strong {
    display: block;
    color: #dc2626;
    margin-top: 7px;
    font-size: 11px;
}

.module-link {
    display: inline-flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    align-self: flex-start;
    margin-top: 20px;
    padding: 10px 14px;
    background: var(--navy);
    color: white;
    border-radius: 6px;
    text-decoration: none;
    font-size: 11px;
    font-weight: 800;
    transition: .25s;
}

.module-link:hover {
    background: var(--gold);
    color: var(--navy);
}

.module-link i {
    font-size: 10px;
}

/* =====================================================
   NOTIFICATION BADGES
===================================================== */

.notification-badge {
    position: absolute;
    top: 15px;
    right: 15px;
    min-width: 35px;
    height: 25px;
    padding: 0 9px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #dc2626;
    color: #ffffff;
    border: 2px solid #ffffff;
    border-radius: 50px;
    font-size: 10px;
    font-weight: 800;
    box-shadow: 0 3px 8px rgba(220, 38, 38, .25);
    z-index: 2;
}

/* =====================================================
   FOOTER
===================================================== */

.dashboard-footer {
    text-align: center;
    padding: 25px 15px;
    margin-top: 35px;
    border-top: 1px solid var(--border);
    color: var(--muted);
    font-size: 11px;
    line-height: 1.8;
}

.dashboard-footer strong {
    color: var(--navy);
}

/* =====================================================
   RESPONSIVE DESIGN
===================================================== */

@media (max-width: 1000px) {
    .profile-grid,
    .modules-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 650px) {

    .header {
        padding: 18px 5%;
    }

    .brand-text h2 {
        font-size: 16px;
    }

    .brand-text p {
        font-size: 9px;
    }

    .header-right {
        width: 100%;
        justify-content: space-between;
    }

    .dashboard-container {
        padding: 22px 4%;
    }

    .quick-navigation {
        gap: 5px;
    }

    .quick-navigation a {
        padding: 9px;
        font-size: 10px;
    }

    .welcome-section {
        padding: 25px 21px;
    }

    .welcome-section h1 {
        font-size: 22px;
    }

    .profile-grid,
    .modules-grid {
        grid-template-columns: 1fr;
        gap: 14px;
    }

    .profile-card {
        padding: 18px;
    }

    .module-card {
        min-height: 220px;
    }

    .section-banner {
        padding: 14px;
    }
}

@media (prefers-reduced-motion: reduce) {
    *,
    *::before,
    *::after {
        transition-duration: .01ms !important;
        animation-duration: .01ms !important;
    }
}

</style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<!-- =====================================================
     HEADER
===================================================== -->

<header class="header">

    <div class="brand">

        <div class="brand-logo">X</div>

        <div class="brand-text">
            <h2>XPONENT TECHNICAL</h2>
            <p>Staff Management Portal</p>
        </div>

    </div>

    <div class="header-right">

        <div class="user-info">

            <div class="user-avatar">
                <?= e($initials ?: 'S') ?>
            </div>

            <div class="user-details">
                <small>WELCOME BACK</small>
                <strong><?= e($staffName) ?></strong>
            </div>

        </div>

        <a href="logout.php" class="logout">
            <i class="fas fa-sign-out-alt"></i>
            Logout
        </a>

    </div>

</header>

<main class="dashboard-container">

    <!-- =================================================
         QUICK NAVIGATION
    ================================================== -->

    <nav class="quick-navigation">

        <a href="dashboard.php">
            <i class="fas fa-home"></i>
            Dashboard
        </a>

        <a href="profile.php">
            <i class="fas fa-user"></i>
            My Profile
        </a>

        <a href="my_courses.php">
            <i class="fas fa-book-open"></i>
            My Courses
        </a>

        <a href="my_units.php">
            <i class="fas fa-book"></i>
            My Units
        </a>

        <a href="learning_materials.php">
            <i class="fas fa-folder-open"></i>
            Learning Materials
        </a>

        <a href="create_online_cat.php">
            <i class="fas fa-laptop"></i>
            Create Online CAT
        </a>

        <a href="manage_online_cats.php">
            <i class="fas fa-tasks"></i>
            Manage Online CATs
        </a>

        <a href="online_cat_submissions.php">
            <i class="fas fa-clipboard-check"></i>
            CAT Submissions
        </a>

        <a href="examination_marks.php">
            <i class="fas fa-file-alt"></i>
            Examination Marks
        </a>

        <a href="timetable.php">
            <i class="fas fa-clock"></i>
            Timetable
        </a>

        <a href="announcements.php">
            <i class="fas fa-bullhorn"></i>
            Announcements
        </a>

    </nav>

    <!-- =================================================
         WELCOME
    ================================================== -->

    <section class="welcome-section">

        <div class="welcome-content">

            <span class="welcome-label">Staff Portal</span>

            <h1>Welcome, <?= e($staffName) ?>!</h1>

            <p>
                Welcome to the XPONENT TECHNICAL TRAINING COLLEGE
                Staff Management Portal. Access your employment
                information, assigned courses, teaching units,
                learning materials, assessments and authorised
                academic responsibilities from one central location.
            </p>

            <div class="welcome-line"></div>

        </div>

    </section>

    <!-- =================================================
         EMPLOYMENT INFORMATION
    ================================================== -->

    <div class="section-banner">
        <i class="fas fa-id-card"></i>
        <h2>MY EMPLOYMENT INFORMATION</h2>
    </div>

    <p class="section-description">
        Your registered staff details and employment information.
    </p>

    <section class="profile-grid">

        <div class="profile-card">
            <div class="profile-icon">
                <i class="fas fa-user"></i>
            </div>
            <div class="profile-details">
                <h3>Full Name</h3>
                <p><?= e($staffName) ?></p>
            </div>
        </div>

        <div class="profile-card">
            <div class="profile-icon">
                <i class="fas fa-id-badge"></i>
            </div>
            <div class="profile-details">
                <h3>Staff Number</h3>
                <p><?= e($staffNumber) ?></p>
            </div>
        </div>

        <div class="profile-card">
            <div class="profile-icon">
                <i class="fas fa-building"></i>
            </div>
            <div class="profile-details">
                <h3>Department</h3>
                <p><?= e($department) ?></p>
            </div>
        </div>

        <div class="profile-card">
            <div class="profile-icon">
                <i class="fas fa-briefcase"></i>
            </div>
            <div class="profile-details">
                <h3>Job Title</h3>
                <p><?= e($jobTitle) ?></p>
            </div>
        </div>

        <div class="profile-card">
            <div class="profile-icon">
                <i class="fas fa-envelope"></i>
            </div>
            <div class="profile-details">
                <h3>Email Address</h3>
                <p><?= e($email) ?></p>
            </div>
        </div>

        <div class="profile-card">
            <div class="profile-icon">
                <i class="fas fa-shield-alt"></i>
            </div>
            <div class="profile-details">
                <h3>Account Status</h3>
                <p class="status-text">
                    <span class="status-dot"></span>
                    Active
                </p>
            </div>
        </div>

    </section>

    <!-- =================================================
         STAFF SERVICES
    ================================================== -->

    <div class="section-banner">
        <i class="fas fa-th-large"></i>
        <h2>STAFF SERVICES & ACADEMIC MODULES</h2>
    </div>

    <p class="section-description">
        Select a module below to access your authorised staff services.
    </p>

    <section class="modules-grid">

        <!-- MY PROFILE -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-user-circle"></i>
            </div>

            <h3>My Profile</h3>

            <p>
                View your personal details, contact information
                and employment information registered with the college.
            </p>

            <a href="profile.php" class="module-link">
                View My Profile
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- MY COURSES -->

        <div class="module-card">

            <?php if ($newCourses > 0): ?>
                <span class="notification-badge">NEW</span>
            <?php endif; ?>

            <div class="module-icon">
                <i class="fas fa-book-open"></i>
            </div>

            <h3>My Courses</h3>

            <p>
                View the courses assigned to you by the college
                administrator and access your teaching responsibilities.
            </p>

            <a href="my_courses.php" class="module-link">
                View My Courses
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- MY UNITS -->

        <div class="module-card">

            <?php if ($newUnits > 0): ?>
                <span class="notification-badge">NEW</span>
            <?php endif; ?>

            <div class="module-icon">
                <i class="fas fa-book"></i>
            </div>

            <h3>My Units</h3>

            <p>
                View your assigned course units, unit codes,
                descriptions and academic semesters.
            </p>

            <a href="my_units.php" class="module-link">
                View My Units
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- LEARNING MATERIALS -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-folder-open"></i>
            </div>

            <h3>Learning Materials</h3>

            <p>
                Upload and manage lecture notes, reading materials,
                revision resources, presentations and other learning
                documents for your assigned units.
            </p>

            <a href="learning_materials.php" class="module-link">
                Manage Learning Materials
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- TAKEAWAY CATS -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-file-pdf"></i>
            </div>

            <h3>Takeaway CATs</h3>

            <p>
                Upload downloadable CAT assessments and instructions
                for students. Manage the assessment documents for
                your assigned units.
            </p>

            <a href="takeaway_cats.php" class="module-link">
                Manage Takeaway CATs
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- CREATE ONLINE CAT -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-laptop"></i>
            </div>

            <h3>Create Online CAT</h3>

            <p>
                Prepare online CAT assessments with multiple-choice
                and true-or-false questions. Set marks, duration
                and assessment availability.
            </p>

            <a href="create_online_cat.php" class="module-link">
                Create Online CAT
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- MANAGE ONLINE CATS -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-tasks"></i>
            </div>

            <h3>Manage Online CATs</h3>

            <p>
                View your created online CATs, check their academic
                periods and assessment details, publish draft CATs
                and close published assessments.
            </p>

            <a href="manage_online_cats.php" class="module-link">
                Manage Online CATs
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- ONLINE CAT SUBMISSIONS -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-clipboard-check"></i>
            </div>

            <h3>Online CAT Submissions</h3>

            <p>
                View student online CAT attempts, inspect answers,
                review automatically awarded marks and manage
                assessment submissions.
            </p>

            <a href="online_cat_submissions.php" class="module-link">
                View Submissions
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- STUDENT ATTENDANCE -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-calendar-check"></i>
            </div>

            <h3>Student Attendance</h3>

            <p>
                Record and monitor attendance for students
                enrolled in your assigned courses.
            </p>

            <a href="attendance.php" class="module-link">
                Manage Attendance
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- ATTENDANCE REPORTS -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-chart-bar"></i>
            </div>

            <h3>Attendance Reports</h3>

            <p>
                View attendance statistics, student attendance
                percentages and records of frequent absences.
            </p>

            <a href="attendance_reports.php" class="module-link">
                View Reports
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- EXAMINATION MARKS -->

        <div class="module-card">

            <div class="module-icon">
                <i class="fas fa-file-alt"></i>
            </div>

            <h3>Examination Marks</h3>

            <p>
                Enter and update examination marks for students
                registered in examinations under your assigned courses.
                Online CAT marks are also incorporated into the CAT results.
            </p>

            <a href="examination_marks.php" class="module-link">
                Manage Examination Marks
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- TEACHING TIMETABLE -->

        <div class="module-card">

            <?php if ($newTimetable > 0): ?>
                <span class="notification-badge">NEW</span>
            <?php endif; ?>

            <div class="module-icon">
                <i class="fas fa-clock"></i>
            </div>

            <h3>Teaching Timetable</h3>

            <p>
                View your weekly teaching timetable, scheduled classes,
                classrooms, academic years and semesters.
            </p>

            <a href="timetable.php" class="module-link">
                View My Timetable
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

        <!-- ANNOUNCEMENTS -->

        <div class="module-card">

            <?php if ($unreadAnnouncements > 0): ?>

                <span class="notification-badge"
                      id="announcementBadge">
                    <?= $unreadAnnouncements > 99 ? '99+' : $unreadAnnouncements ?>
                </span>

            <?php else: ?>

                <span class="notification-badge"
                      id="announcementBadge"
                      style="display:none;">
                </span>

            <?php endif; ?>

            <div class="module-icon">
                <i class="fas fa-bullhorn"></i>
            </div>

            <h3>Announcements</h3>

            <p>
                Read important college announcements, urgent notices
                and updates published by the administration.

                <strong id="announcementUnreadText"
                    <?= $unreadAnnouncements <= 0 ? 'style="display:none;"' : '' ?>>

                    You have <?= $unreadAnnouncements ?> unread
                    announcement<?= $unreadAnnouncements === 1 ? '' : 's' ?>.

                </strong>

                <span id="announcementNoUnreadText"
                    <?= $unreadAnnouncements > 0 ? 'style="display:none;"' : '' ?>>

                    You have no unread announcements.

                </span>
            </p>

            <a href="announcements.php" class="module-link">
                View Announcements
                <i class="fas fa-arrow-right"></i>
            </a>

        </div>

    </section>

</main>

<!-- =====================================================
     FOOTER
===================================================== -->

<footer class="dashboard-footer">

    <strong>XPONENT TECHNICAL TRAINING COLLEGE</strong>

    <br>

    &copy; <?= date('Y') ?> All Rights Reserved.

    <br>

    Empowering Skills. Building Futures.

</footer>

<!-- =====================================================
     DASHBOARD SCROLL POSITION RESTORATION
===================================================== -->

<script>

(function () {

    'use strict';

    const storageKey = 'xponent_staff_dashboard_scroll';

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
                'Unable to save dashboard scroll position:',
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
            } catch (error) {
                console.error(error);
            }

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
            destination.pathname.includes('/staff/')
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

    window.addEventListener(
        'beforeunload',
        saveScrollPosition
    );

    window.addEventListener(
        'load',
        restoreScrollPosition
    );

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

    const badge =
        document.getElementById('announcementBadge');

    const unreadText =
        document.getElementById('announcementUnreadText');

    const noUnreadText =
        document.getElementById('announcementNoUnreadText');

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

                badge.textContent =
                    count > 99 ? '99+' : count;

                badge.style.display = 'flex';

                unreadText.textContent =
                    'You have ' + count +
                    ' unread announcement' +
                    (count === 1 ? '.' : 's.');

                unreadText.style.display = 'block';

                noUnreadText.style.display = 'none';

            } else {

                badge.style.display = 'none';

                unreadText.style.display = 'none';

                noUnreadText.style.display = 'inline';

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
