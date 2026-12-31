
<?php
require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Get the authenticated staff profile ID
$staffProfileId = (int)$staffUser['staff_profile_id'];
$staffName = $staffUser['full_name'] ?? 'Staff Member';

// Generate CSRF token
if (empty($_SESSION['staff_announcement_csrf'])) {
    $_SESSION['staff_announcement_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['staff_announcement_csrf'];

$error = '';
$success = '';

// Mark an announcement as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_read'])) {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your session verification failed. Please refresh the page.';
    } else {

        $announcementId = (int)$_POST['announcement_id'];

        try {
            $stmt = $pdo->prepare("
                UPDATE announcement_staff_recipients
                SET read_at = NOW()
                WHERE announcement_id = ?
                  AND staff_id = ?
                  AND read_at IS NULL
            ");

            $stmt->execute([
                $announcementId,
                $staffProfileId
            ]);

            $success = 'Announcement marked as read successfully.';

        } catch (PDOException $e) {
            $error = 'Unable to update the announcement status.';
        }
    }
}

// Retrieve announcements addressed to this staff member.
//
// IMPORTANT:
// - Only admin-created announcements are displayed.
// - Only staff and both-audience announcements are displayed.
// - The logged-in staff member must exist in the recipient table.
// - Scheduled and expired announcements are excluded.

$stmt = $pdo->prepare("
    SELECT
        a.id,
        a.title,
        a.message_body,
        a.priority,
        a.publish_at,
        a.published_at,
        a.created_at,
        ar.read_at,
        COALESCE(
            a.published_at,
            a.publish_at,
            a.created_at
        ) AS publication_date

    FROM announcement_staff_recipients ar

    INNER JOIN announcements a
        ON a.id = ar.announcement_id

    WHERE ar.staff_id = ?

      AND a.created_by_role = 'admin'

      AND a.target_type IN ('staff', 'both')

      AND a.status = 'published'

      AND (
          a.publish_at IS NULL
          OR a.publish_at <= NOW()
      )

      AND (
          a.expires_at IS NULL
          OR a.expires_at > NOW()
      )

    ORDER BY
        COALESCE(a.published_at, a.publish_at, a.created_at) DESC,
        a.id DESC
");

$stmt->execute([$staffProfileId]);

$announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate announcement statistics
$totalAnnouncements = count($announcements);
$unreadAnnouncements = 0;
$readAnnouncements = 0;

foreach ($announcements as $announcement) {
    if (empty($announcement['read_at'])) {
        $unreadAnnouncements++;
    } else {
        $readAnnouncements++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Staff Announcements | Xponent Global Technical Training College</title>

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

        .header {
            background: linear-gradient(115deg, var(--navy), var(--navy-light));
            color: white;
            padding: 22px 5%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            border-bottom: 4px solid var(--gold);
        }

        .brand h2 {
            color: var(--gold-light);
            font-size: 19px;
            letter-spacing: 1px;
        }

        .brand p {
            color: #d5dfeb;
            font-size: 11px;
            margin-top: 5px;
        }

        .back-btn {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            padding: 11px 17px;
            background: var(--gold);
            color: var(--navy);
            border-radius: 7px;
            text-decoration: none;
            font-size: 12px;
            font-weight: 800;
            transition: .25s;
        }

        .back-btn:hover {
            background: white;
            transform: translateY(-2px);
        }

        .container {
            max-width: 1150px;
            margin: 35px auto;
            padding: 0 22px;
        }

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            color: var(--navy);
            font-size: 25px;
            margin-bottom: 9px;
        }

        .page-heading p {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
        }

        .statistics {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            margin-bottom: 28px;
        }

        .stat-card {
            background: white;
            padding: 20px;
            border: 1px solid var(--border);
            border-radius: 10px;
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .stat-icon {
            width: 43px;
            height: 43px;
            min-width: 43px;
            display: flex;
            justify-content: center;
            align-items: center;
            border-radius: 10px;
            background: #f8f2e3;
            color: #ad8016;
            font-size: 17px;
        }

        .stat-details span {
            display: block;
            color: var(--muted);
            font-size: 11px;
            margin-bottom: 5px;
        }

        .stat-details strong {
            color: var(--navy);
            font-size: 21px;
        }

        .alert {
            padding: 14px 17px;
            border-radius: 7px;
            margin-bottom: 20px;
            font-size: 13px;
        }

        .alert-error {
            background: #fde8e8;
            color: #a51d1d;
            border: 1px solid #f5c5c5;
        }

        .alert-success {
            background: #e5f6ec;
            color: #17683a;
            border: 1px solid #bde6cc;
        }

        .announcement {
            background: white;
            border: 1px solid var(--border);
            border-left: 5px solid var(--gold);
            border-radius: 10px;
            padding: 24px;
            margin-bottom: 18px;
            box-shadow: 0 3px 12px rgba(16,36,58,.04);
            transition: .25s;
        }

        .announcement:hover {
            box-shadow: 0 9px 24px rgba(16,36,58,.08);
            transform: translateY(-2px);
        }

        .announcement.unread {
            border-left-color: var(--navy-light);
            background: #fffefa;
        }

        .announcement-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 13px;
        }

        .priority {
            display: inline-flex;
            align-items: center;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .priority-normal {
            background: #e5edf5;
            color: #315577;
        }

        .priority-important {
            background: #fff1c7;
            color: #805900;
        }

        .priority-urgent {
            background: #fde2e2;
            color: #a51d1d;
        }

        .read-status {
            color: var(--green);
            font-size: 11px;
            font-weight: 700;
        }

        .unread-status {
            color: #ad8016;
            font-size: 11px;
            font-weight: 800;
        }

        .announcement h3 {
            color: var(--navy);
            font-size: 17px;
            margin-bottom: 13px;
            line-height: 1.5;
        }

        .announcement-message {
            color: #4b5b6e;
            font-size: 13px;
            line-height: 1.9;
            overflow-wrap: anywhere;
            white-space: normal;
        }

        .announcement-meta {
            border-top: 1px solid var(--border);
            margin-top: 19px;
            padding-top: 15px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .publication-date {
            color: var(--muted);
            font-size: 11px;
        }

        .publication-date i {
            margin-right: 5px;
        }

        .read-btn {
            border: none;
            cursor: pointer;
            background: var(--navy);
            color: white;
            padding: 10px 14px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
        }

        .read-btn:hover {
            background: var(--gold);
            color: var(--navy);
        }

        .already-read {
            color: var(--green);
            font-size: 11px;
            font-weight: 700;
        }

        .empty {
            background: white;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 50px 25px;
            text-align: center;
        }

        .empty-icon {
            width: 65px;
            height: 65px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 17px;
            border-radius: 50%;
            background: #f8f2e3;
            color: #ad8016;
            font-size: 25px;
        }

        .empty h3 {
            color: var(--navy);
            margin-bottom: 10px;
            font-size: 17px;
        }

        .empty p {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.7;
        }

        .footer {
            text-align: center;
            padding: 25px 15px;
            margin-top: 35px;
            border-top: 1px solid var(--border);
            color: var(--muted);
            font-size: 11px;
            line-height: 1.8;
        }

        .footer strong {
            color: var(--navy);
        }

        @media(max-width: 750px) {

            .statistics {
                grid-template-columns: 1fr;
            }

            .container {
                margin: 25px auto;
            }

            .header {
                padding: 20px;
            }

            .announcement {
                padding: 19px;
            }

            .page-heading h1 {
                font-size: 22px;
            }
        }

        @media(prefers-reduced-motion: reduce) {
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

<header class="header">

    <div class="brand">
        <h2>XPONENT GLOBAL</h2>
        <p>Staff Announcements Portal</p>
    </div>

    <a href="dashboard.php" class="back-btn">
        <i class="fas fa-arrow-left"></i>
        Back to Dashboard
    </a>

</header>

<main class="container">

    <section class="page-heading">

        <h1>
            <i class="fas fa-bullhorn"></i>
            Announcements
        </h1>

        <p>
            Welcome, <?= e($staffName) ?>.
            View important notices and updates from the college administration.
        </p>

    </section>

    <?php if ($error): ?>
        <div class="alert alert-error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="alert alert-success">
            <?= e($success) ?>
        </div>
    <?php endif; ?>

    <section class="statistics">

        <div class="stat-card">
            <div class="stat-icon">
                <i class="fas fa-bullhorn"></i>
            </div>
            <div class="stat-details">
                <span>Total Announcements</span>
                <strong><?= $totalAnnouncements ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i class="fas fa-envelope-open-text"></i>
            </div>
            <div class="stat-details">
                <span>Unread Announcements</span>
                <strong><?= $unreadAnnouncements ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">
                <i class="fas fa-check-circle"></i>
            </div>
            <div class="stat-details">
                <span>Read Announcements</span>
                <strong><?= $readAnnouncements ?></strong>
            </div>
        </div>

    </section>

    <?php if (empty($announcements)): ?>

        <div class="empty">

            <div class="empty-icon">
                <i class="fas fa-bell-slash"></i>
            </div>

            <h3>No Announcements Available</h3>

            <p>
                There are currently no active announcements addressed to your staff account.
                New announcements published by the college administration will appear here.
            </p>

        </div>

    <?php else: ?>

        <?php foreach ($announcements as $announcement): ?>

            <?php
                $priority = strtolower(
                    $announcement['priority'] ?? 'normal'
                );

                if (!in_array($priority, ['normal', 'important', 'urgent'], true)) {
                    $priority = 'normal';
                }

                $isRead = !empty($announcement['read_at']);
            ?>

            <article class="announcement <?= $isRead ? '' : 'unread' ?>">

                <div class="announcement-top">

                    <span class="priority priority-<?= e($priority) ?>">
                        <?= e(ucfirst($priority)) ?>
                    </span>

                    <?php if ($isRead): ?>

                        <span class="read-status">
                            <i class="fas fa-check-circle"></i>
                            Read
                        </span>

                    <?php else: ?>

                        <span class="unread-status">
                            <i class="fas fa-circle"></i>
                            Unread
                        </span>

                    <?php endif; ?>

                </div>

                <h3><?= e($announcement['title']) ?></h3>

                <div class="announcement-message">
                    <?= nl2br(e($announcement['message_body'])) ?>
                </div>

                <div class="announcement-meta">

                    <span class="publication-date">
                        <i class="far fa-calendar-alt"></i>
                        Published:
                        <?= e(date(
                            'd M Y, h:i A',
                            strtotime($announcement['publication_date'])
                        )) ?>
                    </span>

                    <?php if (!$isRead): ?>

                        <form method="POST">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e($csrfToken) ?>"
                            >

                            <input
                                type="hidden"
                                name="announcement_id"
                                value="<?= (int)$announcement['id'] ?>"
                            >

                            <button
                                type="submit"
                                name="mark_read"
                                value="1"
                                class="read-btn"
                            >
                                <i class="fas fa-check"></i>
                                Mark as Read
                            </button>

                        </form>

                    <?php else: ?>

                        <span class="already-read">
                            <i class="fas fa-check-double"></i>
                            Already Read
                        </span>

                    <?php endif; ?>

                </div>

            </article>

        <?php endforeach; ?>

    <?php endif; ?>

</main>

<footer class="footer">

    <strong>XPONENT GLOBAL TECHNICAL TRAINING COLLEGE</strong>

    <br>

    &copy; <?= date('Y') ?> All Rights Reserved.

    <br>

    Empowering Skills. Building Futures.

</footer>

</body>
</html>
