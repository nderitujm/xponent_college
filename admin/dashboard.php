<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

// Dashboard statistics
$totalApplications = (int) $pdo->query(
    "SELECT COUNT(*) FROM admission_applications"
)->fetchColumn();

// Actual pending applications
$pendingApplications = (int) $pdo->query(
    "SELECT COUNT(*) FROM admission_applications
     WHERE application_status = 'pending'"
)->fetchColumn();

// Applications not yet opened by an administrator
$newApplications = (int) $pdo->query(
    "SELECT COUNT(*) FROM admission_applications
     WHERE admin_viewed_at IS NULL"
)->fetchColumn();

$totalStudents = (int) $pdo->query(
    "SELECT COUNT(*) FROM student_profiles"
)->fetchColumn();

$totalCourses = (int) $pdo->query(
    "SELECT COUNT(*) FROM courses
     WHERE course_status = 'active'"
)->fetchColumn();

// Retrieve recent applications
$recentApplications = $pdo->query(
    "SELECT
        a.id,
        a.application_number,
        a.applicant_name,
        a.email,
        a.application_status,
        a.admin_viewed_at,
        a.created_at,
        c.course_name
     FROM admission_applications a
     INNER JOIN courses c ON a.course_id = c.id
     ORDER BY a.created_at DESC
     LIMIT 10"
)->fetchAll(PDO::FETCH_ASSOC);

// Safe output function
function e($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Administrator Dashboard | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --white: #ffffff;
            --background: #f4f6f9;
            --text: #263445;
            --muted: #778397;
            --border: #e5e9ef;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            font-family: Arial, Helvetica, sans-serif;
            color: var(--text);
            line-height: 1.6;
        }

        /* MAIN HEADER */

        .dashboard-header {
            background: linear-gradient(
                120deg,
                var(--navy),
                var(--navy-light)
            );
            color: var(--white);
            padding: 28px 5%;
            border-bottom: 5px solid var(--gold);
        }

        .header-content {
            max-width: 1400px;
            margin: auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }

        .brand-section h1 {
            margin: 0 0 8px;
            font-size: 27px;
            letter-spacing: 1px;
        }

        .brand-section p {
            margin: 0;
            color: #d5dce6;
            font-size: 14px;
        }

        .brand-highlight {
            color: var(--gold-light);
        }

        .admin-welcome {
            text-align: right;
        }

        .admin-welcome p {
            margin: 0 0 12px;
            font-size: 14px;
            color: #e1e7ef;
        }

        .admin-welcome strong {
            color: var(--gold-light);
        }

        .logout-btn {
            display: inline-block;
            padding: 10px 20px;
            color: var(--navy);
            background: var(--gold);
            border: 1px solid var(--gold);
            border-radius: 5px;
            font-weight: bold;
            font-size: 13px;
            text-decoration: none;
            transition: 0.3s;
        }

        .logout-btn:hover {
            background: var(--white);
            border-color: var(--white);
            transform: translateY(-2px);
        }

        /* MAIN CONTAINER */

        .admin-container {
            width: 92%;
            max-width: 1400px;
            margin: 35px auto;
        }

        .page-heading {
            margin-bottom: 25px;
            padding-left: 15px;
            border-left: 5px solid var(--gold);
        }

        .page-heading h2 {
            color: var(--navy);
            margin: 0 0 5px;
            font-size: 25px;
        }

        .page-heading p {
            color: var(--muted);
            margin: 0;
            font-size: 14px;
        }

        /* STATISTICS */

        .admin-cards {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 20px;
            margin-bottom: 38px;
        }

        .admin-card {
            position: relative;
            overflow: hidden;
            background: var(--white);
            padding: 24px;
            border-radius: 9px;
            border: 1px solid var(--border);
            border-bottom: 4px solid var(--gold);
            box-shadow: 0 3px 12px rgba(16, 36, 58, 0.05);
            transition: 0.3s;
        }

        .admin-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 8px 22px rgba(16, 36, 58, 0.10);
        }

        .admin-card h3 {
            margin: 0 0 14px;
            color: var(--muted);
            font-size: 14px;
            font-weight: 600;
        }

        .admin-card strong {
            color: var(--navy);
            font-size: 34px;
            display: block;
            line-height: 1.2;
        }

        .card-description {
            display: block;
            margin-top: 9px;
            color: var(--muted);
            font-size: 12px;
        }

        /* NAVIGATION SECTIONS */

        .navigation-section {
            width: 100%;
            margin-bottom: 32px;
        }

        .section-heading {
            display: flex;
            align-items: center;
            width: 100%;
            min-height: 60px;
            padding: 14px 22px;
            margin: 0 0 18px;

            background: linear-gradient(
                100deg,
                var(--navy),
                var(--navy-light)
            );

            border-left: 6px solid var(--gold);
            border-bottom: 2px solid var(--gold);
            border-radius: 5px;

            box-shadow: 0 3px 9px rgba(16, 36, 58, 0.10);
        }

        .section-heading h3 {
            margin: 0;
            color: var(--white);
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.5px;
        }

        /* NAVIGATION GRID */

        .navigation-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
        }

        .navigation-card {
            display: flex;
            align-items: center;
            gap: 13px;
            background: var(--white);
            padding: 17px;
            border: 1px solid var(--border);
            border-radius: 7px;
            text-decoration: none;
            color: var(--navy);
            font-size: 13px;
            font-weight: 600;
            min-height: 72px;
            transition: 0.25s;
        }

        .navigation-card:hover {
            border-color: var(--gold);
            background: #fffdf7;
            color: var(--navy);
            transform: translateY(-3px);
            box-shadow: 0 5px 15px rgba(16, 36, 58, 0.08);
        }

        .navigation-icon {
            width: 39px;
            height: 39px;
            min-width: 39px;
            display: flex;
            justify-content: center;
            align-items: center;
            background: #f5edda;
            color: var(--navy);
            border-radius: 7px;
            font-size: 18px;
            transition: 0.25s;
        }

        .navigation-card:hover .navigation-icon {
            background: var(--gold);
            color: var(--navy);
        }

        /* LIVE APPLICATION NOTIFICATION BADGE */

        .application-notification {
            margin-left: auto;
            min-width: 25px;
            height: 25px;
            padding: 0 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 20px;
            background: #dc3545;
            color: #ffffff;
            font-size: 11px;
            font-weight: 800;
            line-height: 1;
            box-shadow: 0 2px 7px rgba(220, 53, 69, .25);
            animation: notificationPulse 2s infinite;
            flex-shrink: 0;
        }

        .application-notification[hidden] {
            display: none !important;
        }

        @keyframes notificationPulse {
            0%, 100% {
                box-shadow: 0 0 0 0 rgba(220, 53, 69, .35);
            }

            50% {
                box-shadow: 0 0 0 6px rgba(220, 53, 69, 0);
            }
        }

        /* RECENT APPLICATIONS */

        .recent-section {
            background: var(--white);
            padding: 26px;
            border-radius: 9px;
            border: 1px solid var(--border);
            margin-top: 40px;
            box-shadow: 0 3px 12px rgba(16, 36, 58, 0.05);
        }

        .recent-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 20px;
        }

        .recent-heading h2 {
            color: var(--navy);
            font-size: 20px;
            margin: 0;
        }

        .view-all-btn {
            display: inline-block;
            background: var(--navy);
            color: var(--white);
            padding: 10px 17px;
            border-radius: 5px;
            font-size: 12px;
            font-weight: bold;
            text-decoration: none;
            transition: 0.3s;
        }

        .view-all-btn:hover {
            background: var(--gold);
            color: var(--navy);
        }

        .table-wrap {
            overflow-x: auto;
        }

        .admin-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 750px;
        }

        .admin-table th,
        .admin-table td {
            padding: 15px 13px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            font-size: 13px;
        }

        .admin-table th {
            background: var(--navy);
            color: var(--white);
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            white-space: nowrap;
        }

        .admin-table tbody tr:nth-child(even) {
            background: #fafbfd;
        }

        .admin-table tbody tr:hover {
            background: #fffdf7;
        }

        .status {
            text-transform: capitalize;
            font-weight: bold;
        }

        .status-badge {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 20px;
            background: #f5edda;
            color: #806015;
            font-size: 11px;
            font-weight: bold;
        }

        .view-btn {
            display: inline-block;
            padding: 8px 14px;
            background: var(--navy);
            color: var(--white);
            text-decoration: none;
            border-radius: 5px;
            font-size: 12px;
            font-weight: bold;
            transition: 0.3s;
        }

        .view-btn:hover {
            background: var(--gold);
            color: var(--navy);
        }

        .empty-message {
            text-align: center !important;
            padding: 30px !important;
            color: var(--muted);
        }

        /* FOOTER */

        .dashboard-footer {
            text-align: center;
            padding: 25px 15px;
            margin-top: 45px;
            color: var(--muted);
            font-size: 12px;
            border-top: 1px solid var(--border);
            background: var(--white);
        }

        .dashboard-footer strong {
            color: var(--navy);
        }

        .dashboard-footer span {
            color: var(--gold);
        }

        /* RESPONSIVE DESIGN */

        @media (max-width: 1100px) {

            .admin-cards {
                grid-template-columns: repeat(2, 1fr);
            }

            .navigation-grid {
                grid-template-columns: repeat(3, 1fr);
            }

        }

        @media (max-width: 750px) {

            .dashboard-header {
                padding: 23px 5%;
            }

            .header-content {
                align-items: flex-start;
            }

            .admin-welcome {
                text-align: left;
            }

            .navigation-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .admin-container {
                width: 94%;
            }

        }

        @media (max-width: 480px) {

            .brand-section h1 {
                font-size: 21px;
            }

            .brand-section p {
                font-size: 12px;
            }

            .admin-cards {
                grid-template-columns: repeat(2, 1fr);
                gap: 10px;
            }

            .admin-card {
                padding: 16px;
            }

            .admin-card h3 {
                font-size: 12px;
            }

            .admin-card strong {
                font-size: 26px;
            }

            .navigation-grid {
                grid-template-columns: 1fr;
            }

            .section-heading {
                min-height: 53px;
                padding: 12px 15px;
            }

            .section-heading h3 {
                font-size: 14px;
            }

            .recent-section {
                padding: 15px;
            }

            .recent-heading h2 {
                font-size: 17px;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<!-- DASHBOARD HEADER -->

<header class="dashboard-header">

    <div class="header-content">

        <div class="brand-section">

            <h1>
                <span class="brand-highlight">XPONENT</span> GLOBAL
            </h1>

            <p>Technical Training College | Administration Portal</p>

        </div>

        <div class="admin-welcome">

            <p>
                Welcome back,
                <strong>
                    <?= e($_SESSION['full_name'] ?? 'Administrator') ?>
                </strong>
            </p>

            <a href="./logout.php" class="logout-btn">
                Logout
            </a>

        </div>

    </div>

</header>

<main class="admin-container">

    <!-- PAGE INTRODUCTION -->

    <div class="page-heading">

        <h2>Administrator Dashboard</h2>

        <p>
            Manage college operations, students, staff, academics and finances.
        </p>

    </div>

    <!-- DASHBOARD STATISTICS -->

    <div class="admin-cards">

        <div class="admin-card">

            <h3>Total Applications</h3>

            <strong><?= $totalApplications ?></strong>

            <span class="card-description">
                All admission applications
            </span>

        </div>

        <div class="admin-card">

            <h3>Pending Applications</h3>

            <strong><?= $pendingApplications ?></strong>

            <span class="card-description">
                Applications awaiting review
            </span>

        </div>

        <div class="admin-card">

            <h3>Registered Students</h3>

            <strong><?= $totalStudents ?></strong>

            <span class="card-description">
                Student profiles in the system
            </span>

        </div>

        <div class="admin-card">

            <h3>Active Courses</h3>

            <strong><?= $totalCourses ?></strong>

            <span class="card-description">
                Currently available courses
            </span>

        </div>

    </div>

    <!-- GENERAL MANAGEMENT -->

    <section class="navigation-section">

        <div class="section-heading">
            <h3>General Management</h3>
        </div>

        <div class="navigation-grid">

            <a href="../index.php" class="navigation-card">
                <span class="navigation-icon">🌐</span>
                <span>View College Website</span>
            </a>

            <a href="./dashboard.php" class="navigation-card">
                <span class="navigation-icon">⌂</span>
                <span>Dashboard Overview</span>
            </a>

            <a href="announcements.php" class="navigation-card">
                <span class="navigation-icon">📢</span>
                <span>Announcements</span>
            </a>

        </div>

    </section>

    <!-- ADMISSIONS AND STUDENTS -->

    <section class="navigation-section">

        <div class="section-heading">
            <h3>Admissions & Student Management</h3>
        </div>

        <div class="navigation-grid">

            <a href="applications.php" class="navigation-card">

                <span class="navigation-icon">📋</span>

                <span>Admission Applications</span>

                <span
                    class="application-notification"
                    id="newApplicationsBadge"
                    <?= $newApplications <= 0 ? 'hidden' : '' ?>
                >
                    <?= $newApplications > 99 ? '99+' : $newApplications ?>
                </span>

            </a>

            <a href="enrolments.php" class="navigation-card">
                <span class="navigation-icon">🎓</span>
                <span>Manage Student Enrolments</span>
            </a>

            <a href="attendance.php" class="navigation-card">
                <span class="navigation-icon">📝</span>
                <span>Student Attendance</span>
            </a>

            <a href="attendance_reports.php" class="navigation-card">
                <span class="navigation-icon">📊</span>
                <span>Attendance Reports</span>
            </a>

        </div>

    </section>

    <!-- STAFF MANAGEMENT -->

    <section class="navigation-section">

        <div class="section-heading">
            <h3>Staff Management</h3>
        </div>

        <div class="navigation-grid">

            <a href="staff.php" class="navigation-card">
                <span class="navigation-icon">👥</span>
                <span>Staff Management</span>
            </a>

            <a href="staff_course_assignments.php" class="navigation-card">
                <span class="navigation-icon">📚</span>
                <span>Staff Course Assignments</span>
            </a>

            <a href="assign_unit_lecturers.php" class="navigation-card">
                <span class="navigation-icon">👨‍🏫</span>
                <span>Assign Lecturers to Units</span>
            </a>

        </div>

    </section>

    <!-- ACADEMIC MANAGEMENT -->

    <section class="navigation-section">

        <div class="section-heading">
            <h3>Academic Management</h3>
        </div>

        <div class="navigation-grid">

            <a href="course_units.php" class="navigation-card">
                <span class="navigation-icon">📖</span>
                <span>Course Units Management</span>
            </a>

            <a href="teaching_timetable.php" class="navigation-card">
                <span class="navigation-icon">🗓️</span>
                <span>Teaching Timetable</span>
            </a>

        </div>

    </section>

    <!-- FINANCIAL MANAGEMENT -->

    <section class="navigation-section">

        <div class="section-heading">
            <h3>Financial Management</h3>
        </div>

        <div class="navigation-grid">

            <a href="fee_structures.php" class="navigation-card">
                <span class="navigation-icon">💰</span>
                <span>Manage Fee Structures</span>
            </a>

            <a href="student_billing.php" class="navigation-card">
                <span class="navigation-icon">🧾</span>
                <span>Student Billing & Invoices</span>
            </a>

            <a href="record_payment.php" class="navigation-card">
                <span class="navigation-icon">💳</span>
                <span>Record Student Payments</span>
            </a>

            <a href="fee_reports.php" class="navigation-card">
                <span class="navigation-icon">📊</span>
                <span>Financial Reports</span>
            </a>

        </div>

    </section>

    <!-- EXAMINATION MANAGEMENT -->

    <section class="navigation-section">

        <div class="section-heading">
            <h3>Examinations & Results Management</h3>
        </div>

        <div class="navigation-grid">

            <a href="examinations.php" class="navigation-card">
                <span class="navigation-icon">📑</span>
                <span>Examination Management</span>
            </a>

            <a href="exam_registration.php" class="navigation-card">
                <span class="navigation-icon">✍️</span>
                <span>Student Examination Registration</span>
            </a>

            <a href="exam_marks.php" class="navigation-card">
                <span class="navigation-icon">📝</span>
                <span>Examination Marks Entry</span>
            </a>

            <a href="publish_results.php" class="navigation-card">
                <span class="navigation-icon">📤</span>
                <span>Publish Examination Results</span>
            </a>

            <a href="exam_reports.php" class="navigation-card">
                <span class="navigation-icon">📈</span>
                <span>Class Examination Reports</span>
            </a>

        </div>

    </section>

    <!-- RECENT APPLICATIONS -->

    <section class="recent-section">

        <div class="recent-heading">

            <h2>Recent Admission Applications</h2>

            <a href="applications.php" class="view-all-btn">
                View All Applications
            </a>

        </div>

        <div class="table-wrap">

            <table class="admin-table">

                <thead>

                    <tr>
                        <th>Application No.</th>
                        <th>Applicant</th>
                        <th>Course</th>
                        <th>Status</th>
                        <th>Date Submitted</th>
                        <th>Action</th>
                    </tr>

                </thead>

                <tbody>

                    <?php if ($recentApplications): ?>

                        <?php foreach ($recentApplications as $application): ?>

                            <tr>

                                <td>
                                    <?= e($application['application_number']) ?>
                                </td>

                                <td>
                                    <?= e($application['applicant_name']) ?>
                                </td>

                                <td>
                                    <?= e($application['course_name']) ?>
                                </td>

                                <td class="status">

                                    <span class="status-badge">
                                        <?= e(str_replace(
                                            '_',
                                            ' ',
                                            $application['application_status']
                                        )) ?>
                                    </span>

                                </td>

                                <td>
                                    <?= e($application['created_at']) ?>
                                </td>

                                <td>

                                    <a
                                        class="view-btn"
                                        href="view_application.php?id=<?= (int) $application['id'] ?>"
                                    >
                                        View
                                    </a>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="6" class="empty-message">
                                No applications have been submitted yet.
                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<!-- FOOTER -->

<footer class="dashboard-footer">

    <strong>XPONENT <span>GLOBAL</span></strong>

    Technical Training College

    &copy; <?= date('Y') ?>. All Rights Reserved.

</footer>

<!-- DASHBOARD SCROLL POSITION + LIVE NOTIFICATIONS -->

<script>

/*
|--------------------------------------------------------------------------
| DASHBOARD SCROLL POSITION RESTORATION
|--------------------------------------------------------------------------
*/

(function () {

    const storageKey = 'xponent_admin_dashboard_scroll';

    let restorePosition = false;

    /*
     * Prevent the browser from independently restoring the scroll
     * position. We will manage it ourselves.
     */

    if ('scrollRestoration' in history) {
        history.scrollRestoration = 'manual';
    }

    /*
     * Save the current dashboard scroll position.
     */

    function saveDashboardPosition() {

        sessionStorage.setItem(
            storageKey,
            String(window.scrollY)
        );

    }

    /*
     * Restore the previous dashboard scroll position.
     */

    function restoreDashboardPosition() {

        if (!restorePosition) {
            return;
        }

        const savedPosition = sessionStorage.getItem(storageKey);

        if (savedPosition === null) {
            return;
        }

        const scrollPosition = parseInt(savedPosition, 10);

        if (Number.isNaN(scrollPosition)) {
            return;
        }

        /*
         * Restore after the page has rendered.
         */

        requestAnimationFrame(function () {

            window.scrollTo({
                top: scrollPosition,
                left: 0,
                behavior: 'auto'
            });

        });

    }

    /*
     * Remember whether this dashboard page should restore
     * a previously saved position.
     */

    const navigationEntry = performance.getEntriesByType('navigation')[0];

    if (navigationEntry && navigationEntry.type === 'back_forward') {

        restorePosition = true;

    } else if (sessionStorage.getItem(storageKey) !== null) {

        restorePosition = true;

    }

    /*
     * Save the position when the administrator clicks an
     * internal administration link.
     */

    document.addEventListener('click', function (event) {

        const link = event.target.closest('a');

        if (!link) {
            return;
        }

        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }

        if (link.target && link.target !== '_self') {
            return;
        }

        const href = link.getAttribute('href');

        if (!href || href.startsWith('#') || href.startsWith('javascript:')) {
            return;
        }

        /*
         * Do not save the position when logging out.
         */

        if (link.href.includes('logout.php')) {
            return;
        }

        /*
         * Save position for internal administration pages.
         */

        const destination = new URL(link.href, window.location.href);

        if (
            destination.origin === window.location.origin &&
            destination.pathname.includes('/admin/')
        ) {

            saveDashboardPosition();

        }

    });

    /*
     * Also save the position before the dashboard unloads.
     * This covers navigation through forms and other methods.
     */

    window.addEventListener('beforeunload', function () {

        saveDashboardPosition();

    });

    /*
     * Restore when the dashboard finishes loading.
     */

    window.addEventListener('load', function () {

        restoreDashboardPosition();

    });

    /*
     * Save the position as the administrator scrolls.
     */

    let scrollSaveTimeout = null;

    window.addEventListener('scroll', function () {

        clearTimeout(scrollSaveTimeout);

        scrollSaveTimeout = setTimeout(function () {

            saveDashboardPosition();

        }, 150);

    }, { passive: true });

})();


/*
|--------------------------------------------------------------------------
| LIVE APPLICATION NOTIFICATION
|--------------------------------------------------------------------------
*/

async function refreshNewApplicationsBadge() {

    try {

        const response = await fetch('new_applications_count.php', {
            method: 'GET',
            headers: {
                'Accept': 'application/json'
            },
            cache: 'no-store',
            credentials: 'same-origin'
        });

        if (!response.ok) {
            return;
        }

        const data = await response.json();

        if (!data.success) {
            return;
        }

        const count = Math.max(
            0,
            parseInt(data.count, 10) || 0
        );

        const badge = document.getElementById('newApplicationsBadge');

        if (badge) {

            badge.textContent = count > 99
                ? '99+'
                : String(count);

            badge.hidden = count === 0;

        }

    } catch (error) {

        // Keep the last displayed count if the request fails.

    }

}

// Check immediately when the dashboard loads.
refreshNewApplicationsBadge();

// Refresh the badge every 10 seconds.
setInterval(refreshNewApplicationsBadge, 10000);

// Refresh when the administrator returns to the dashboard tab.
document.addEventListener('visibilitychange', function () {

    if (!document.hidden) {
        refreshNewApplicationsBadge();
    }

});

</script>

</body>
</html>