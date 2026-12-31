
<?php

require_once __DIR__ . '/auth.php';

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

// Get student profile
$stmt = $pdo->prepare("
    SELECT id, admission_number, user_id
    FROM student_profiles
    WHERE user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    exit('Student profile not found. Please contact the administrator.');
}

$studentId = (int) $student['id'];
$studentName = $studentUser['full_name'] ?? 'Student';

// Student initials
$nameParts = preg_split('/\s+/', trim($studentName));
$initials = '';

foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(substr($part, 0, 1));
}

// Selected announcement
$selectedId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$announcement = null;
$announcementError = '';

// Load a selected announcement only if the student is its recipient
if ($selectedId && $selectedId > 0) {

    $stmt = $pdo->prepare("
        SELECT
            a.id,
            a.title,
            a.message_body,
            a.priority,
            a.created_by_role,
            a.published_at,
            a.publish_at,
            a.created_at,
            u.full_name AS sender_name,
            c.course_name,
            ar.read_at

        FROM announcement_recipients ar

        INNER JOIN announcements a
            ON a.id = ar.announcement_id

        LEFT JOIN users u
            ON u.id = a.created_by

        LEFT JOIN courses c
            ON c.id = a.course_id

        WHERE ar.announcement_id = ?
          AND ar.student_id = ?
          AND a.status = 'published'
          AND a.target_type IN ('students', 'both')
          AND (a.publish_at IS NULL OR a.publish_at <= NOW())
          AND (a.expires_at IS NULL OR a.expires_at >= NOW())

        LIMIT 1
    ");

    $stmt->execute([$selectedId, $studentId]);
    $announcement = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($announcement) {

        // Mark this announcement as read
        if (empty($announcement['read_at'])) {

            $update = $pdo->prepare("
                UPDATE announcement_recipients
                SET read_at = NOW()
                WHERE announcement_id = ?
                  AND student_id = ?
                  AND read_at IS NULL
            ");

            $update->execute([$selectedId, $studentId]);

            $announcement['read_at'] = date('Y-m-d H:i:s');
        }

    } else {

        $announcementError = 'This announcement is unavailable or you are not an authorised recipient.';
    }
}

// Load announcements addressed to this student
$stmt = $pdo->prepare("
    SELECT
        a.id,
        a.title,
        a.message_body,
        a.priority,
        a.created_by_role,
        a.published_at,
        a.publish_at,
        a.created_at,
        u.full_name AS sender_name,
        c.course_name,
        ar.read_at

    FROM announcement_recipients ar

    INNER JOIN announcements a
        ON a.id = ar.announcement_id

    LEFT JOIN users u
        ON u.id = a.created_by

    LEFT JOIN courses c
        ON c.id = a.course_id

    WHERE ar.student_id = ?
      AND a.status = 'published'
      AND a.target_type IN ('students', 'both')
      AND (a.publish_at IS NULL OR a.publish_at <= NOW())
      AND (a.expires_at IS NULL OR a.expires_at >= NOW())

    ORDER BY
        (ar.read_at IS NULL) DESC,
        COALESCE(a.published_at, a.publish_at, a.created_at) DESC,
        a.id DESC
");

$stmt->execute([$studentId]);
$announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Statistics
$totalAnnouncements = count($announcements);
$unreadAnnouncements = 0;
$readAnnouncements = 0;

foreach ($announcements as $item) {

    if (empty($item['read_at'])) {
        $unreadAnnouncements++;
    } else {
        $readAnnouncements++;
    }
}

// Format date
function announcementDate($date)
{
    if (!$date) {
        return 'Date unavailable';
    }

    return date('d M Y, h:i A', strtotime($date));
}

// Priority styling
function priorityClass($priority)
{
    switch (strtolower((string)$priority)) {
        case 'urgent':
            return 'priority-urgent';

        case 'important':
            return 'priority-important';

        default:
            return 'priority-normal';
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Announcements | Xponent Global Student Portal</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>

:root {
    --navy: #10243a;
    --navy-light: #193653;
    --navy-dark: #0b1929;
    --gold: #c99a24;
    --gold-light: #e1b94f;
    --background: #f3f5f9;
    --white: #ffffff;
    --text: #26364a;
    --muted: #778397;
    --border: #e9edf3;
    --green: #16834a;
    --red: #c43e46;
    --blue: #315d9b;
}

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: var(--background);
    color: var(--text);
}

.announcement-container {
    max-width: 1450px;
    margin: auto;
    padding: 30px 35px;
}

/* TOP NAVIGATION */

.top-navigation {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 25px;
}

.back-link {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    text-decoration: none;
    color: var(--navy);
    font-size: 13px;
    font-weight: bold;
    transition: .2s;
}

.back-link:hover {
    color: var(--gold);
}

.top-profile {
    display: flex;
    align-items: center;
    gap: 11px;
    text-decoration: none;
}

.avatar {
    width: 42px;
    height: 42px;
    border-radius: 50%;
    background: var(--navy);
    color: var(--gold-light);
    border: 2px solid var(--gold);
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 14px;
    font-weight: bold;
}

.profile-info strong {
    display: block;
    font-size: 12px;
    color: var(--navy);
}

.profile-info small {
    display: block;
    font-size: 10px;
    color: var(--muted);
    margin-top: 4px;
}

/* PAGE HEADER */

.page-header {
    background: linear-gradient(
        120deg,
        var(--navy-dark),
        var(--navy-light)
    );
    padding: 30px;
    border-radius: 11px;
    border-left: 5px solid var(--gold);
    color: white;
    margin-bottom: 25px;
    position: relative;
    overflow: hidden;
}

.page-header::after {
    content: "";
    position: absolute;
    width: 190px;
    height: 190px;
    right: -50px;
    top: -85px;
    border: 24px solid rgba(201,154,36,.15);
    border-radius: 50%;
}

.page-header-content {
    position: relative;
    z-index: 1;
}

.page-header h1 {
    font-size: 25px;
    margin-bottom: 10px;
}

.page-header p {
    color: #d5e0ec;
    font-size: 13px;
    line-height: 1.7;
    max-width: 700px;
}

.header-badge {
    display: inline-block;
    background: var(--gold);
    color: var(--navy);
    padding: 7px 12px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: bold;
    margin-top: 17px;
    letter-spacing: .4px;
}

/* STUDENT INFORMATION */

.student-info {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 22px 25px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    margin-bottom: 25px;
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.student-info-left {
    display: flex;
    align-items: center;
    gap: 16px;
}

.student-icon {
    width: 48px;
    height: 48px;
    border-radius: 9px;
    background: #fff5d9;
    color: #a77a13;
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 20px;
}

.student-info h3 {
    color: var(--navy);
    font-size: 14px;
    margin-bottom: 6px;
}

.student-info p {
    color: var(--muted);
    font-size: 12px;
}

.student-info p strong {
    color: var(--navy);
}

.student-label {
    font-size: 10px;
    color: var(--muted);
    margin-bottom: 5px;
}

/* STATISTICS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 17px;
    margin-bottom: 27px;
}

.stat-card {
    background: white;
    padding: 21px;
    border: 1px solid var(--border);
    border-bottom: 4px solid var(--gold);
    border-radius: 9px;
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
    transition: .2s;
}

.stat-card:hover {
    transform: translateY(-3px);
}

.stat-icon {
    width: 40px;
    height: 40px;
    border-radius: 8px;
    background: #fff5d9;
    color: #a77a13;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 14px;
    font-size: 17px;
}

.stat-card h3 {
    color: var(--navy);
    font-size: 25px;
    margin-bottom: 6px;
}

.stat-card p {
    color: var(--muted);
    font-size: 11px;
}

/* CONTENT CARD */

.content-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 25px;
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
    margin-bottom: 25px;
}

.content-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

.content-title h2 {
    color: var(--navy);
    font-size: 17px;
    margin-bottom: 6px;
}

.content-title p {
    color: var(--muted);
    font-size: 12px;
}

/* FILTERS */

.filter-bar {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

.filter-btn {
    border: 1px solid var(--border);
    background: #fff;
    color: var(--muted);
    padding: 9px 14px;
    border-radius: 5px;
    font-size: 11px;
    font-weight: bold;
    cursor: pointer;
    transition: .2s;
}

.filter-btn:hover,
.filter-btn.active {
    background: var(--navy);
    color: white;
    border-color: var(--navy);
}

.search-box {
    margin-left: auto;
    position: relative;
    min-width: 220px;
}

.search-box i {
    position: absolute;
    left: 12px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    font-size: 12px;
}

.search-box input {
    width: 100%;
    border: 1px solid var(--border);
    border-radius: 5px;
    padding: 10px 12px 10px 34px;
    font-size: 11px;
    outline: none;
}

.search-box input:focus {
    border-color: var(--gold);
}

/* ANNOUNCEMENT LIST */

.announcement-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.announcement-item {
    display: flex;
    align-items: flex-start;
    gap: 15px;
    padding: 19px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: #fff;
    transition: .2s;
}

.announcement-item:hover {
    border-color: #d9bd70;
    background: #fffdf8;
    transform: translateY(-2px);
}

.announcement-item.unread {
    border-left: 4px solid var(--gold);
    background: #fffdf7;
}

.announcement-icon {
    width: 43px;
    height: 43px;
    min-width: 43px;
    border-radius: 9px;
    background: #fff5d9;
    color: #a77a13;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 17px;
}

.announcement-main {
    flex: 1;
    min-width: 0;
}

.announcement-top {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 8px;
}

.announcement-title {
    color: var(--navy);
    font-size: 14px;
    font-weight: bold;
    text-decoration: none;
    line-height: 1.5;
}

.announcement-title:hover {
    color: #a77a13;
}

.announcement-preview {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.7;
    margin-bottom: 11px;
    overflow-wrap: anywhere;
}

.announcement-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    color: var(--muted);
    font-size: 10px;
}

.announcement-meta span {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}

.announcement-meta i {
    color: var(--gold);
}

.announcement-side {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 10px;
    min-width: 85px;
}

.read-label {
    font-size: 10px;
    font-weight: bold;
    color: var(--green);
}

.unread-label {
    font-size: 10px;
    font-weight: bold;
    color: #a77a13;
}

.open-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    text-decoration: none;
    color: white;
    background: var(--navy);
    padding: 9px 12px;
    border-radius: 5px;
    font-size: 10px;
    font-weight: bold;
    transition: .2s;
}

.open-link:hover {
    background: var(--navy-light);
}

/* PRIORITY */

.priority {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 9px;
    font-weight: bold;
    text-transform: uppercase;
}

.priority-normal {
    background: #edf1f5;
    color: #58677a;
}

.priority-important {
    background: #fff1d4;
    color: #936100;
}

.priority-urgent {
    background: #fde8e9;
    color: var(--red);
}

.new-badge {
    background: var(--gold);
    color: var(--navy);
    padding: 4px 7px;
    border-radius: 4px;
    font-size: 9px;
    font-weight: bold;
}

/* DETAILS VIEW */

.detail-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 28px;
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.detail-back {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: var(--navy);
    font-size: 12px;
    font-weight: bold;
    text-decoration: none;
    margin-bottom: 25px;
}

.detail-back:hover {
    color: var(--gold);
}

.detail-title {
    font-size: 23px;
    line-height: 1.4;
    color: var(--navy);
    margin: 15px 0;
    overflow-wrap: anywhere;
}

.detail-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 17px;
    color: var(--muted);
    font-size: 11px;
    padding-bottom: 20px;
    border-bottom: 1px solid var(--border);
}

.detail-meta span {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}

.detail-meta i {
    color: var(--gold);
}

.detail-message {
    color: var(--text);
    font-size: 13px;
    line-height: 1.9;
    padding: 25px 0;
    overflow-wrap: anywhere;
}

.detail-message p {
    margin-bottom: 12px;
}

.detail-message a {
    color: #315d9b;
    overflow-wrap: anywhere;
}

.detail-footer {
    padding-top: 18px;
    border-top: 1px solid var(--border);
    color: var(--green);
    font-size: 11px;
    font-weight: bold;
}

/* EMPTY STATE */

.empty-message {
    text-align: center;
    padding: 55px 20px;
    background: #fafbfd;
    border: 1px dashed #d7dee8;
    border-radius: 9px;
}

.empty-icon {
    width: 65px;
    height: 65px;
    border-radius: 50%;
    background: #fff5d9;
    color: #a77a13;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 25px;
    margin: 0 auto 18px;
}

.empty-message h3 {
    color: var(--navy);
    font-size: 17px;
    margin-bottom: 10px;
}

.empty-message p {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.7;
    max-width: 480px;
    margin: auto;
}

.error-message {
    padding: 17px;
    border-radius: 7px;
    background: #fde8e9;
    border: 1px solid #f3c5c8;
    color: #a52d36;
    font-size: 12px;
    line-height: 1.7;
}

/* FOOTER */

.footer {
    text-align: center;
    color: var(--muted);
    font-size: 11px;
    padding: 25px 0 5px;
}

/* RESPONSIVE */

@media(max-width: 850px) {

    .stats-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .announcement-item {
        flex-wrap: wrap;
    }

    .announcement-side {
        width: 100%;
        flex-direction: row;
        align-items: center;
        justify-content: space-between;
        padding-left: 58px;
    }

}

@media(max-width: 650px) {

    .announcement-container {
        padding: 20px 14px;
    }

    .page-header {
        padding: 23px;
    }

    .page-header h1 {
        font-size: 21px;
    }

    .student-info {
        align-items: flex-start;
        flex-direction: column;
    }

    .content-card,
    .detail-card {
        padding: 16px;
    }

    .top-profile .profile-info {
        display: none;
    }

    .search-box {
        margin-left: 0;
        width: 100%;
    }

    .detail-title {
        font-size: 19px;
    }

}

@media(max-width: 420px) {

    .stats-grid {
        grid-template-columns: 1fr 1fr;
        gap: 10px;
    }

    .stat-card {
        padding: 15px;
    }

    .stat-card h3 {
        font-size: 21px;
    }

    .announcement-item {
        padding: 13px;
    }

    .announcement-side {
        padding-left: 0;
    }

}

/* PRINT */

@media print {

    body {
        background: white;
    }

    .announcement-container {
        max-width: 100%;
        padding: 0;
    }

    .top-navigation,
    .filter-bar,
    .announcement-side,
    .detail-back,
    .footer {
        display: none !important;
    }

    .page-header {
        background: white !important;
        color: black;
        border: 1px solid #ccc;
    }

    .page-header p {
        color: #333;
    }

    .detail-card,
    .content-card,
    .student-info,
    .stat-card {
        box-shadow: none;
        border: 1px solid #ccc;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="announcement-container">

    <!-- TOP NAVIGATION -->

    <div class="top-navigation">

        <?php if ($announcement): ?>

            <a href="announcements.php" class="back-link">
                <i class="fas fa-arrow-left"></i>
                Back to Announcements
            </a>

        <?php else: ?>

            <a href="dashboard.php" class="back-link">
                <i class="fas fa-arrow-left"></i>
                Back to Student Dashboard
            </a>

        <?php endif; ?>

        <a href="profile.php" class="top-profile">

            <div class="avatar">
                <?= e($initials ?: 'ST') ?>
            </div>

            <div class="profile-info">
                <strong><?= e($studentName) ?></strong>
                <small>Student Account</small>
            </div>

        </a>

    </div>


    <!-- PAGE HEADER -->

    <section class="page-header">

        <div class="page-header-content">

            <h1>
                <i class="fas fa-bullhorn"></i>
                College Announcements
            </h1>

            <p>
                Stay informed about important college updates,
                academic notices, course announcements and
                messages from your lecturers.
            </p>

            <span class="header-badge">
                XPONENT GLOBAL STUDENT PORTAL
            </span>

        </div>

    </section>


    <!-- STUDENT INFORMATION -->

    <section class="student-info">

        <div class="student-info-left">

            <div class="student-icon">
                <i class="fas fa-user-graduate"></i>
            </div>

            <div>

                <div class="student-label">STUDENT NAME</div>

                <h3><?= e($studentName) ?></h3>

                <p>
                    Admission Number:
                    <strong><?= e($student['admission_number']) ?></strong>
                </p>

            </div>

        </div>

        <div>

            <div class="student-label">ANNOUNCEMENT ACCESS</div>

            <strong style="color:var(--navy); font-size:12px;">
                Student Notifications
            </strong>

        </div>

    </section>


    <?php if (!$announcement): ?>


        <!-- ANNOUNCEMENT STATISTICS -->

        <section class="stats-grid">

            <div class="stat-card">

                <div class="stat-icon">
                    <i class="fas fa-bullhorn"></i>
                </div>

                <h3><?= $totalAnnouncements ?></h3>

                <p>Total Announcements</p>

            </div>


            <div class="stat-card">

                <div class="stat-icon">
                    <i class="fas fa-envelope"></i>
                </div>

                <h3><?= $unreadAnnouncements ?></h3>

                <p>Unread Announcements</p>

            </div>


            <div class="stat-card">

                <div class="stat-icon">
                    <i class="fas fa-envelope-open"></i>
                </div>

                <h3><?= $readAnnouncements ?></h3>

                <p>Read Announcements</p>

            </div>

        </section>


        <!-- ANNOUNCEMENT INBOX -->

        <section class="content-card">

            <div class="content-header">

                <div class="content-title">

                    <h2>
                        <i class="fas fa-inbox"
                           style="color:var(--gold);"></i>
                        My Announcements
                    </h2>

                    <p>
                        Official messages addressed to you by the college
                        administration and your lecturers.
                    </p>

                </div>

            </div>


            <?php if (empty($announcements)): ?>

                <div class="empty-message">

                    <div class="empty-icon">
                        <i class="fas fa-bell-slash"></i>
                    </div>

                    <h3>No Announcements Yet</h3>

                    <p>
                        You currently have no announcements.
                        New college notices and course updates
                        will appear here when they are published.
                    </p>

                </div>

            <?php else: ?>


                <!-- FILTERS -->

                <div class="filter-bar">

                    <button
                        type="button"
                        class="filter-btn active"
                        data-filter="all"
                    >
                        All (<?= $totalAnnouncements ?>)
                    </button>

                    <button
                        type="button"
                        class="filter-btn"
                        data-filter="unread"
                    >
                        Unread (<?= $unreadAnnouncements ?>)
                    </button>

                    <button
                        type="button"
                        class="filter-btn"
                        data-filter="read"
                    >
                        Read (<?= $readAnnouncements ?>)
                    </button>

                    <div class="search-box">

                        <i class="fas fa-search"></i>

                        <input
                            type="text"
                            id="announcementSearch"
                            placeholder="Search announcements..."
                        >

                    </div>

                </div>


                <!-- ANNOUNCEMENT LIST -->

                <div class="announcement-list" id="announcementList">

                    <?php foreach ($announcements as $item): ?>

                        <?php

                        $isUnread = empty($item['read_at']);

                        $displayDate = $item['published_at']
                            ?: ($item['publish_at'] ?: $item['created_at']);

                        $senderName = $item['sender_name']
                            ?: (
                                $item['created_by_role'] === 'staff'
                                ? 'Lecturer'
                                : 'College Administration'
                            );

                        $preview = trim(
                            preg_replace(
                                '/\s+/',
                                ' ',
                                strip_tags($item['message_body'])
                            )
                        );

                        ?>

                        <article
                            class="announcement-item <?= $isUnread ? 'unread' : '' ?>"
                            data-status="<?= $isUnread ? 'unread' : 'read' ?>"
                            data-search="<?= e(strtolower(
                                $item['title'] . ' ' .
                                $preview . ' ' .
                                $senderName . ' ' .
                                ($item['course_name'] ?? '')
                            )) ?>"
                        >

                            <div class="announcement-icon">

                                <i class="fas fa-bullhorn"></i>

                            </div>


                            <div class="announcement-main">

                                <div class="announcement-top">

                                    <a
                                        href="announcements.php?id=<?= (int)$item['id'] ?>"
                                        class="announcement-title"
                                    >
                                        <?= e($item['title']) ?>
                                    </a>

                                    <?php if ($isUnread): ?>

                                        <span class="new-badge">
                                            NEW
                                        </span>

                                    <?php endif; ?>

                                    <span class="priority <?= e(priorityClass($item['priority'])) ?>">
                                        <?= e($item['priority']) ?>
                                    </span>

                                </div>


                                <div class="announcement-preview">

                                    <?= e(mb_strimwidth(
                                        $preview,
                                        0,
                                        190,
                                        '...'
                                    )) ?>

                                </div>


                                <div class="announcement-meta">

                                    <span>
                                        <i class="fas fa-user"></i>
                                        <?= e($senderName) ?>
                                    </span>

                                    <?php if (!empty($item['course_name'])): ?>

                                        <span>
                                            <i class="fas fa-book"></i>
                                            <?= e($item['course_name']) ?>
                                        </span>

                                    <?php endif; ?>

                                    <span>
                                        <i class="fas fa-calendar"></i>
                                        <?= e(announcementDate($displayDate)) ?>
                                    </span>

                                </div>

                            </div>


                            <div class="announcement-side">

                                <?php if ($isUnread): ?>

                                    <span class="unread-label">
                                        <i class="fas fa-circle"></i>
                                        Unread
                                    </span>

                                <?php else: ?>

                                    <span class="read-label">
                                        <i class="fas fa-check-circle"></i>
                                        Read
                                    </span>

                                <?php endif; ?>


                                <a
                                    href="announcements.php?id=<?= (int)$item['id'] ?>"
                                    class="open-link"
                                >
                                    Open
                                    <i class="fas fa-arrow-right"></i>
                                </a>

                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>


                <div
                    id="noSearchResults"
                    class="empty-message"
                    style="display:none; margin-top:15px;"
                >

                    <div class="empty-icon">
                        <i class="fas fa-search"></i>
                    </div>

                    <h3>No Matching Announcements</h3>

                    <p>
                        Try searching with a different keyword.
                    </p>

                </div>


            <?php endif; ?>

        </section>


    <?php else: ?>


        <!-- ANNOUNCEMENT DETAILS -->

        <section class="detail-card">

            <a href="announcements.php" class="detail-back">

                <i class="fas fa-arrow-left"></i>
                Back to All Announcements

            </a>


            <div>

                <span class="priority <?= e(priorityClass($announcement['priority'])) ?>">
                    <?= e($announcement['priority']) ?> PRIORITY
                </span>

            </div>


            <h2 class="detail-title">
                <?= e($announcement['title']) ?>
            </h2>


            <div class="detail-meta">

                <span>
                    <i class="fas fa-user"></i>

                    <?= e(
                        $announcement['sender_name']
                        ?: (
                            $announcement['created_by_role'] === 'staff'
                            ? 'Lecturer'
                            : 'College Administration'
                        )
                    ) ?>

                </span>


                <?php if (!empty($announcement['course_name'])): ?>

                    <span>
                        <i class="fas fa-book"></i>
                        <?= e($announcement['course_name']) ?>
                    </span>

                <?php endif; ?>


                <span>
                    <i class="fas fa-calendar"></i>

                    <?= e(announcementDate(
                        $announcement['published_at']
                        ?: (
                            $announcement['publish_at']
                            ?: $announcement['created_at']
                        )
                    )) ?>

                </span>

            </div>


            <div class="detail-message">

                <?= nl2br(e($announcement['message_body'])) ?>

            </div>


            <div class="detail-footer">

                <i class="fas fa-check-circle"></i>

                You have read this announcement.

            </div>

        </section>


    <?php endif; ?>


    <!-- FOOTER -->

    <footer class="footer">

        &copy; <?= date('Y') ?>
        Xponent Global Technical Training College.
        All Rights Reserved.

    </footer>

</div>


<script>

// Announcement filters
const filterButtons = document.querySelectorAll('.filter-btn');
const announcementItems = document.querySelectorAll('.announcement-item');
const searchInput = document.getElementById('announcementSearch');
const noSearchResults = document.getElementById('noSearchResults');

let currentFilter = 'all';

function filterAnnouncements() {

    if (!announcementItems.length) {
        return;
    }

    const searchTerm = searchInput
        ? searchInput.value.toLowerCase().trim()
        : '';

    let visibleCount = 0;

    announcementItems.forEach(function(item) {

        const status = item.dataset.status;
        const searchText = item.dataset.search || '';

        const matchesFilter =
            currentFilter === 'all' ||
            currentFilter === status;

        const matchesSearch =
            searchText.includes(searchTerm);

        const visible = matchesFilter && matchesSearch;

        item.style.display = visible ? 'flex' : 'none';

        if (visible) {
            visibleCount++;
        }

    });

    if (noSearchResults) {
        noSearchResults.style.display =
            visibleCount === 0 ? 'block' : 'none';
    }

}

filterButtons.forEach(function(button) {

    button.addEventListener('click', function() {

        filterButtons.forEach(function(btn) {
            btn.classList.remove('active');
        });

        this.classList.add('active');

        currentFilter = this.dataset.filter;

        filterAnnouncements();

    });

});

if (searchInput) {

    searchInput.addEventListener('input', filterAnnouncements);

}

</script>

</body>
</html>
