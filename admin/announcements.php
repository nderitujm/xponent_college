
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['announcement_csrf'])) {
    $_SESSION['announcement_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['announcement_csrf'];
$success = '';
$error = '';

$validPriorities = ['normal', 'important', 'urgent'];
$validStatuses = ['draft', 'published', 'archived'];
$validTargets = ['students', 'staff', 'both'];
$validAudiences = ['all', 'course', 'selected'];

$formData = [
    'id' => '',
    'title' => '',
    'message' => '',
    'priority' => 'normal',
    'status' => 'draft',
    'target_type' => 'students',
    'audience' => 'all',
    'course_id' => '',
    'selected_students' => [],
    'publish_at' => '',
    'expires_at' => ''
];

/* LOAD ACTIVE COURSES */
$coursesStmt = $pdo->query("
    SELECT id, course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name
");
$courses = $coursesStmt->fetchAll(PDO::FETCH_ASSOC);

/* LOAD ACTIVE STUDENTS */
$studentsStmt = $pdo->query("
    SELECT
        sp.id,
        sp.admission_number,
        u.full_name,
        u.email,
        GROUP_CONCAT(
            DISTINCT c.course_name
            ORDER BY c.course_name
            SEPARATOR ', '
        ) AS courses
    FROM student_profiles sp
    INNER JOIN users u ON u.id = sp.user_id
    INNER JOIN enrolments en
        ON en.student_id = sp.id
       AND en.enrolment_status = 'active'
    INNER JOIN courses c ON c.id = en.course_id
    WHERE u.role = 'student'
      AND u.account_status = 'active'
      AND u.email IS NOT NULL
      AND u.email <> ''
    GROUP BY sp.id, sp.admission_number, u.full_name, u.email
    ORDER BY u.full_name
");
$students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

/* CREATE STUDENT RECIPIENT RECORDS */
function createStudentRecipients(
    PDO $pdo,
    int $announcementId,
    string $audience,
    ?int $courseId,
    array $selectedStudents
) {
    $sql = "
        SELECT DISTINCT
            sp.id AS student_id,
            u.email
        FROM student_profiles sp
        INNER JOIN users u ON u.id = sp.user_id
        INNER JOIN enrolments en
            ON en.student_id = sp.id
           AND en.enrolment_status = 'active'
        WHERE u.role = 'student'
          AND u.account_status = 'active'
          AND u.email IS NOT NULL
          AND u.email <> ''
    ";

    $params = [];

    if ($audience === 'course') {
        $sql .= " AND en.course_id = ?";
        $params[] = $courseId;

    } elseif ($audience === 'selected') {

        if (empty($selectedStudents)) {
            throw new Exception('Please select at least one student.');
        }

        $placeholders = implode(
            ',',
            array_fill(0, count($selectedStudents), '?')
        );

        $sql .= " AND sp.id IN ($placeholders)";
        $params = array_merge($params, $selectedStudents);
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($recipients)) {
        throw new Exception(
            'No eligible students were found for this announcement.'
        );
    }

    if (
        $audience === 'selected' &&
        count($recipients) !== count($selectedStudents)
    ) {
        throw new Exception(
            'Some selected students are no longer active or enrolled. Please refresh your selection.'
        );
    }

    $insert = $pdo->prepare("
        INSERT INTO announcement_recipients (
            announcement_id,
            student_id,
            recipient_email
        )
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE
            recipient_email = VALUES(recipient_email)
    ");

    foreach ($recipients as $recipient) {
        $insert->execute([
            $announcementId,
            $recipient['student_id'],
            $recipient['email']
        ]);
    }
}

/* CREATE STAFF RECIPIENT RECORDS */
function createStaffRecipients(PDO $pdo, int $announcementId)
{
    /*
     * Use the staff profile email first.
     * If it is missing, use the linked user email.
     *
     * LEFT JOIN allows staff profiles without a linked user
     * account to be included when they have a profile email.
     */
    $stmt = $pdo->query("
        SELECT
            sp.id AS staff_id,
            COALESCE(
                NULLIF(TRIM(sp.email), ''),
                NULLIF(TRIM(u.email), '')
            ) AS recipient_email
        FROM staff_profiles sp
        LEFT JOIN users u ON u.id = sp.user_id
        WHERE sp.staff_status = 'Active'
          AND (
                sp.user_id IS NULL
                OR (
                    u.role = 'staff'
                    AND u.account_status = 'active'
                )
          )
          AND COALESCE(
                NULLIF(TRIM(sp.email), ''),
                NULLIF(TRIM(u.email), '')
          ) IS NOT NULL
    ");

    $staffMembers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($staffMembers)) {
        throw new Exception(
            'No active staff members with registered email addresses were found. Please check staff profiles and email addresses.'
        );
    }

    $insert = $pdo->prepare("
        INSERT INTO announcement_staff_recipients (
            announcement_id,
            staff_id,
            recipient_email
        )
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE
            recipient_email = VALUES(recipient_email)
    ");

    foreach ($staffMembers as $staff) {
        $insert->execute([
            $announcementId,
            $staff['staff_id'],
            $staff['recipient_email']
        ]);
    }
}

/* HANDLE POST ACTIONS */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $error = 'Invalid security token. Please refresh and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        /* SAVE OR UPDATE */
        if ($action === 'save') {

            $id = filter_var(
                $_POST['id'] ?? '',
                FILTER_VALIDATE_INT
            );

            $title = trim($_POST['title'] ?? '');
            $message = trim($_POST['message'] ?? '');

            $priority = strtolower(trim($_POST['priority'] ?? 'normal'));
            $status = strtolower(trim($_POST['status'] ?? 'draft'));

            $targetType = $_POST['target_type'] ?? 'students';
            $audience = $_POST['audience'] ?? 'all';

            $courseId = filter_var(
                $_POST['course_id'] ?? '',
                FILTER_VALIDATE_INT
            );

            $selectedStudents = array_values(array_unique(array_filter(
                array_map(
                    'intval',
                    $_POST['selected_students'] ?? []
                ),
                fn($value) => $value > 0
            )));

            $publishAt = trim($_POST['publish_at'] ?? '');
            $expiresAt = trim($_POST['expires_at'] ?? '');

            $formData = [
                'id' => $id ?: '',
                'title' => $title,
                'message' => $message,
                'priority' => $priority,
                'status' => $status,
                'target_type' => $targetType,
                'audience' => $audience,
                'course_id' => $courseId ?: '',
                'selected_students' => $selectedStudents,
                'publish_at' => $publishAt,
                'expires_at' => $expiresAt
            ];

            if ($title === '' || $message === '') {
                $error = 'Title and announcement message are required.';

            } elseif (!in_array($priority, $validPriorities, true)) {
                $error = 'Invalid announcement priority.';

            } elseif (!in_array($status, $validStatuses, true)) {
                $error = 'Invalid publication status.';

            } elseif (!in_array($targetType, $validTargets, true)) {
                $error = 'Invalid announcement recipient group.';

            } elseif (
                $targetType !== 'staff' &&
                !in_array($audience, $validAudiences, true)
            ) {
                $error = 'Invalid student audience selection.';

            } elseif (
                $audience === 'course' &&
                $targetType !== 'staff' &&
                !$courseId
            ) {
                $error = 'Please select a course.';

            } elseif (
                $audience === 'selected' &&
                $targetType !== 'staff' &&
                empty($selectedStudents)
            ) {
                $error = 'Please select at least one student.';

            } else {

                if ($targetType === 'staff') {
                    $audience = 'all';
                    $courseId = null;
                    $selectedStudents = [];
                }

                $publishDate = null;
                $expiryDate = null;

                try {

                    if ($publishAt !== '') {
                        $publishDate = (new DateTime($publishAt))
                            ->format('Y-m-d H:i:s');
                    }

                    if ($expiresAt !== '') {
                        $expiryDate = (new DateTime($expiresAt))
                            ->format('Y-m-d H:i:s');
                    }

                    if (
                        $publishDate &&
                        $expiryDate &&
                        strtotime($expiryDate) <= strtotime($publishDate)
                    ) {
                        throw new Exception(
                            'Expiry date must be later than the publication date.'
                        );
                    }

                    $existing = null;

                    if ($id) {

                        $check = $pdo->prepare("
                            SELECT
                                id,
                                status,
                                target_type,
                                audience,
                                course_id
                            FROM announcements
                            WHERE id = ?
                            LIMIT 1
                        ");

                        $check->execute([$id]);
                        $existing = $check->fetch(PDO::FETCH_ASSOC);

                        if (!$existing) {
                            throw new Exception('Announcement not found.');
                        }

                        /*
                         * Preserve recipient settings for announcements
                         * that have already been published or archived.
                         */
                        if (
                            in_array(
                                $existing['status'],
                                ['published', 'archived'],
                                true
                            )
                        ) {
                            $targetType = $existing['target_type'];
                            $audience = $existing['audience'];
                            $courseId = $existing['course_id'];
                            $selectedStudents = [];
                        }
                    }

                    $pdo->beginTransaction();

                    if ($id) {

                        $stmt = $pdo->prepare("
                            UPDATE announcements
                            SET
                                title = ?,
                                message_body = ?,
                                priority = ?,
                                status = ?,
                                target_type = ?,
                                audience = ?,
                                course_id = ?,
                                publish_at = ?,
                                expires_at = ?,
                                published_at = CASE
                                    WHEN ? = 'published'
                                    THEN COALESCE(published_at, NOW())
                                    ELSE NULL
                                END
                            WHERE id = ?
                        ");

                        $stmt->execute([
                            $title,
                            $message,
                            $priority,
                            $status,
                            $targetType,
                            $audience,
                            $courseId ?: null,
                            $publishDate,
                            $expiryDate,
                            $status,
                            $id
                        ]);

                        $announcementId = $id;

                    } else {

                        $stmt = $pdo->prepare("
                            INSERT INTO announcements (
                                created_by,
                                created_by_role,
                                target_type,
                                audience,
                                course_id,
                                title,
                                message_body,
                                priority,
                                status,
                                publish_at,
                                expires_at,
                                published_at
                            )
                            VALUES (
                                ?, 'admin', ?, ?, ?, ?, ?, ?, ?, ?, ?,
                                CASE
                                    WHEN ? = 'published'
                                    THEN NOW()
                                    ELSE NULL
                                END
                            )
                        ");

                        $stmt->execute([
                            $_SESSION['user_id'],
                            $targetType,
                            $audience,
                            $courseId ?: null,
                            $title,
                            $message,
                            $priority,
                            $status,
                            $publishDate,
                            $expiryDate,
                            $status
                        ]);

                        $announcementId = (int)$pdo->lastInsertId();
                    }

                    /*
                     * NEW ANNOUNCEMENT OR DRAFT:
                     * Rebuild recipient lists according to the selected
                     * recipient group.
                     */
                    if (
                        !$existing ||
                        $existing['status'] === 'draft'
                    ) {

                        $deleteStudents = $pdo->prepare("
                            DELETE FROM announcement_recipients
                            WHERE announcement_id = ?
                        ");

                        $deleteStudents->execute([$announcementId]);

                        $deleteStaff = $pdo->prepare("
                            DELETE FROM announcement_staff_recipients
                            WHERE announcement_id = ?
                        ");

                        $deleteStaff->execute([$announcementId]);

                        if (
                            $targetType === 'students' ||
                            $targetType === 'both'
                        ) {
                            createStudentRecipients(
                                $pdo,
                                $announcementId,
                                $audience,
                                $courseId ?: null,
                                $selectedStudents
                            );
                        }

                        if (
                            $targetType === 'staff' ||
                            $targetType === 'both'
                        ) {
                            createStaffRecipients(
                                $pdo,
                                $announcementId
                            );
                        }

                    } else {

                        /*
                         * REPAIR EXISTING PUBLISHED/ARCHIVED RECORDS:
                         *
                         * Do not delete existing recipients or their
                         * read tracking.
                         *
                         * Only create missing recipient records.
                         */
                        if (
                            $targetType === 'staff' ||
                            $targetType === 'both'
                        ) {
                            createStaffRecipients(
                                $pdo,
                                $announcementId
                            );
                        }
                    }

                    $pdo->commit();

                    $success = $status === 'published'
                        ? 'Announcement published/updated successfully. Recipient lists have been checked.'
                        : 'Announcement saved successfully.';

                    $formData = [
                        'id' => '',
                        'title' => '',
                        'message' => '',
                        'priority' => 'normal',
                        'status' => 'draft',
                        'target_type' => 'students',
                        'audience' => 'all',
                        'course_id' => '',
                        'selected_students' => [],
                        'publish_at' => '',
                        'expires_at' => ''
                    ];

                } catch (Throwable $exception) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    $error = $exception->getMessage();
                }
            }
        }

        /* ARCHIVE */
        elseif ($action === 'archive') {

            $id = filter_var(
                $_POST['id'] ?? '',
                FILTER_VALIDATE_INT
            );

            if (!$id) {
                $error = 'Invalid announcement selected.';

            } else {

                $stmt = $pdo->prepare("
                    UPDATE announcements
                    SET status = 'archived'
                    WHERE id = ?
                ");

                $stmt->execute([$id]);

                $success = 'Announcement archived successfully.';
            }
        }

        /* LOAD FOR EDITING */
        elseif ($action === 'edit') {

            $id = filter_var(
                $_POST['id'] ?? '',
                FILTER_VALIDATE_INT
            );

            if ($id) {

                $stmt = $pdo->prepare("
                    SELECT *
                    FROM announcements
                    WHERE id = ?
                    LIMIT 1
                ");

                $stmt->execute([$id]);
                $announcement = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($announcement) {

                    $selected = [];

                    if (
                        $announcement['audience'] === 'selected' &&
                        $announcement['target_type'] !== 'staff'
                    ) {
                        $recipientStmt = $pdo->prepare("
                            SELECT student_id
                            FROM announcement_recipients
                            WHERE announcement_id = ?
                        ");

                        $recipientStmt->execute([$id]);

                        $selected = array_map(
                            'intval',
                            $recipientStmt->fetchAll(PDO::FETCH_COLUMN)
                        );
                    }

                    $formData = [
                        'id' => $announcement['id'],
                        'title' => $announcement['title'],
                        'message' => $announcement['message_body'],
                        'priority' => $announcement['priority'],
                        'status' => $announcement['status'],
                        'target_type' => $announcement['target_type'],
                        'audience' => $announcement['audience'],
                        'course_id' => $announcement['course_id'],
                        'selected_students' => $selected,

                        'publish_at' => $announcement['publish_at']
                            ? date(
                                'Y-m-d\TH:i',
                                strtotime($announcement['publish_at'])
                            )
                            : '',

                        'expires_at' => $announcement['expires_at']
                            ? date(
                                'Y-m-d\TH:i',
                                strtotime($announcement['expires_at'])
                            )
                            : ''
                    ];

                } else {
                    $error = 'Announcement not found.';
                }
            }
        }
    }
}

/* LOAD ANNOUNCEMENTS */
$stmt = $pdo->query("
    SELECT
        a.*,
        u.full_name AS admin_name,

        (
            SELECT COUNT(*)
            FROM announcement_recipients ar
            WHERE ar.announcement_id = a.id
        ) AS student_recipients,

        (
            SELECT COUNT(*)
            FROM announcement_staff_recipients asr
            WHERE asr.announcement_id = a.id
        ) AS staff_recipients

    FROM announcements a
    LEFT JOIN users u ON u.id = a.created_by
    ORDER BY a.created_at DESC
");

$announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

$editingLocked = false;

if ($formData['id']) {
    $editingLocked = in_array(
        $formData['status'],
        ['published', 'archived'],
        true
    );
}

/* DASHBOARD COUNTS */
$totalAnnouncements = count($announcements);
$publishedCount = 0;
$draftCount = 0;
$archivedCount = 0;
$totalRecipients = 0;

foreach ($announcements as $item) {

    if ($item['status'] === 'published') {
        $publishedCount++;

    } elseif ($item['status'] === 'draft') {
        $draftCount++;

    } elseif ($item['status'] === 'archived') {
        $archivedCount++;
    }

    $totalRecipients +=
        (int)$item['student_recipients'] +
        (int)$item['staff_recipients'];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Announcements Management | Xponent College</title>

<style>
:root {
    --navy: #10243a;
    --navy-light: #1b3b5c;
    --gold: #c99a24;
    --gold-light: #e1b94f;
    --gold-pale: #fff8e8;
    --white: #ffffff;
    --background: #f4f6fa;
    --text: #253449;
    --muted: #718096;
    --border: #e5eaf1;
    --green: #16845b;
    --red: #c74747;
    --shadow: 0 8px 28px rgba(16,36,58,.07);
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: "Segoe UI", Arial, sans-serif;
    background: var(--background);
    color: var(--text);
}

button, input, select, textarea {
    font: inherit;
}

.header {
    position: relative;
    overflow: hidden;
    padding: 34px 5%;
    color: white;
    background:
        radial-gradient(circle at 85% 15%, rgba(225,185,79,.18), transparent 28%),
        linear-gradient(120deg,#0d2035,#1b3b5c 70%,#244969);
    border-bottom: 4px solid var(--gold);
}

.header::after {
    content: "";
    position: absolute;
    width: 280px;
    height: 280px;
    right: 5%;
    top: -170px;
    border: 1px solid rgba(225,185,79,.25);
    border-radius: 50%;
    box-shadow:
        0 0 0 25px rgba(225,185,79,.035),
        0 0 0 55px rgba(225,185,79,.025);
}

.header-inner {
    max-width: 1450px;
    margin: auto;
    position: relative;
    z-index: 1;
}

.brand {
    display: flex;
    align-items: center;
    gap: 14px;
}

.brand-icon {
    width: 48px;
    height: 48px;
    display: grid;
    place-items: center;
    border: 1px solid rgba(225,185,79,.7);
    border-radius: 14px;
    color: var(--gold-light);
    font-size: 23px;
    font-weight: 800;
    background: rgba(255,255,255,.06);
}

.brand-name {
    color: var(--gold-light);
    font-size: 19px;
    font-weight: 800;
    letter-spacing: 2px;
}

.brand-subtitle {
    margin-top: 4px;
    color: rgba(255,255,255,.72);
    font-size: 11px;
    letter-spacing: 1.7px;
    text-transform: uppercase;
}

.header-content {
    margin-top: 32px;
}

.header-content h1 {
    margin: 0 0 9px;
    font-size: clamp(25px,3vw,35px);
    font-weight: 750;
}

.header-content p {
    max-width: 650px;
    margin: 0;
    color: rgba(255,255,255,.73);
    line-height: 1.7;
    font-size: 14px;
}

.container {
    max-width: 1450px;
    margin: 28px auto 55px;
    padding: 0 24px;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    margin-bottom: 24px;
}

.breadcrumb {
    color: var(--muted);
    font-size: 13px;
}

.breadcrumb a {
    color: var(--navy-light);
    text-decoration: none;
    font-weight: 700;
}

.back-link {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 15px;
    border: 1px solid var(--border);
    border-radius: 9px;
    color: var(--navy);
    background: white;
    text-decoration: none;
    font-size: 13px;
    font-weight: 700;
}

.back-link:hover {
    border-color: var(--gold);
    color: #9a7010;
}

.stats-grid {
    display: grid;
    grid-template-columns: repeat(4,1fr);
    gap: 17px;
    margin-bottom: 25px;
}

.stat-card {
    position: relative;
    overflow: hidden;
    display: flex;
    align-items: center;
    gap: 15px;
    padding: 21px;
    border: 1px solid var(--border);
    border-radius: 14px;
    background: white;
    box-shadow: var(--shadow);
}

.stat-card::after {
    content: "";
    position: absolute;
    right: -24px;
    bottom: -35px;
    width: 100px;
    height: 100px;
    border-radius: 50%;
    background: rgba(201,154,36,.07);
}

.stat-icon {
    width: 47px;
    height: 47px;
    flex-shrink: 0;
    display: grid;
    place-items: center;
    border-radius: 13px;
    background: #fdf5df;
    color: #a87912;
    font-size: 21px;
}

.stat-card:nth-child(2) .stat-icon {
    background: #e8f5ef;
    color: var(--green);
}

.stat-card:nth-child(3) .stat-icon {
    background: #edf2fa;
    color: #315d91;
}

.stat-card:nth-child(4) .stat-icon {
    background: #f9eded;
    color: var(--red);
}

.stat-info {
    position: relative;
    z-index: 1;
}

.stat-info span {
    display: block;
    margin-bottom: 5px;
    color: var(--muted);
    font-size: 12px;
    font-weight: 600;
}

.stat-info strong {
    display: block;
    color: var(--navy);
    font-size: 25px;
    line-height: 1;
}

.panel {
    margin-bottom: 25px;
    padding: 27px;
    border: 1px solid var(--border);
    border-radius: 15px;
    background: white;
    box-shadow: var(--shadow);
}

.panel-heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 15px;
    margin-bottom: 24px;
}

.panel-title {
    display: flex;
    align-items: center;
    gap: 12px;
}

.panel-title-icon {
    width: 42px;
    height: 42px;
    display: grid;
    place-items: center;
    border-radius: 12px;
    background: var(--gold-pale);
    color: #a87912;
    font-size: 19px;
}

.panel-heading h2 {
    margin: 0;
    color: var(--navy);
    font-size: 19px;
}

.panel-heading p {
    margin: 5px 0 0;
    color: var(--muted);
    font-size: 12px;
}

.section-tag {
    padding: 7px 11px;
    border-radius: 30px;
    background: #f1f4f8;
    color: #64748b;
    font-size: 11px;
    font-weight: 700;
}

.alert {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 14px 16px;
    margin-bottom: 20px;
    border-radius: 10px;
    font-size: 13px;
    line-height: 1.6;
}

.alert-success {
    background: #eaf7f0;
    color: #176a48;
    border: 1px solid #ccebd9;
}

.alert-error {
    background: #fff0f0;
    color: #a63232;
    border: 1px solid #f3d0d0;
}

.locked-note {
    padding: 14px 16px;
    margin-bottom: 20px;
    border: 1px solid #ead9a8;
    border-radius: 10px;
    background: var(--gold-pale);
    color: #765817;
    font-size: 13px;
    line-height: 1.6;
}

.form-section {
    margin-bottom: 25px;
}

.form-section-heading {
    display: flex;
    align-items: center;
    gap: 10px;
    padding-bottom: 12px;
    margin-bottom: 18px;
    border-bottom: 1px solid var(--border);
    color: var(--navy);
    font-size: 14px;
    font-weight: 800;
}

.step-number {
    width: 25px;
    height: 25px;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--navy);
    color: var(--gold-light);
    font-size: 12px;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2,minmax(0,1fr));
    gap: 19px;
}

.form-group {
    min-width: 0;
    display: flex;
    flex-direction: column;
}

.form-group.full {
    grid-column: 1/-1;
}

.form-group label {
    margin-bottom: 8px;
    color: #30445d;
    font-size: 12px;
    font-weight: 750;
}

.required {
    color: var(--red);
}

input, select, textarea {
    width: 100%;
    min-height: 45px;
    padding: 11px 13px;
    border: 1px solid #dce3ec;
    border-radius: 9px;
    outline: none;
    background: white;
    color: var(--text);
    font-size: 13px;
    transition: border-color .2s,box-shadow .2s;
}

input:focus, select:focus, textarea:focus {
    border-color: var(--gold);
    box-shadow: 0 0 0 3px rgba(201,154,36,.13);
}

input:disabled, select:disabled {
    background: #f2f4f7;
    color: #64748b;
    cursor: not-allowed;
}

textarea {
    min-height: 155px;
    resize: vertical;
    line-height: 1.7;
}

select[multiple] {
    min-height: 190px;
    padding: 8px;
}

select[multiple] option {
    padding: 8px;
    border-radius: 5px;
}

.help-text {
    margin-top: 7px;
    color: var(--muted);
    font-size: 11px;
    line-height: 1.6;
}

.audience-info {
    display: flex;
    gap: 12px;
    padding: 15px 17px;
    border: 1px solid #f0dfb2;
    border-radius: 11px;
    background: linear-gradient(110deg,#fffaf0,#fffdf8);
    color: #72571c;
    font-size: 12px;
    line-height: 1.7;
}

.audience-info strong {
    display: block;
    margin-bottom: 3px;
    color: #765817;
}

.info-icon {
    flex-shrink: 0;
    font-size: 20px;
}

.form-actions {
    display: flex;
    align-items: center;
    gap: 11px;
    flex-wrap: wrap;
    padding-top: 20px;
    border-top: 1px solid var(--border);
}

.btn {
    min-height: 43px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 11px 19px;
    border: none;
    border-radius: 9px;
    cursor: pointer;
    text-decoration: none;
    font-size: 12px;
    font-weight: 800;
    transition: .2s ease;
}

.btn-primary {
    background: linear-gradient(110deg,var(--navy),var(--navy-light));
    color: white;
    box-shadow: 0 4px 12px rgba(16,36,58,.15);
}

.btn-primary:hover {
    background: linear-gradient(110deg,#a87912,var(--gold));
    color: var(--navy);
    transform: translateY(-2px);
}

.btn-secondary {
    border: 1px solid var(--border);
    background: #f7f8fa;
    color: #526174;
}

.btn-secondary:hover {
    border-color: var(--gold);
    color: var(--navy);
}

.list-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    margin-bottom: 18px;
}

.search-box {
    position: relative;
    width: min(340px,100%);
}

.search-box input {
    padding-left: 37px;
}

.search-icon {
    position: absolute;
    left: 13px;
    top: 13px;
    color: #8b98a9;
    pointer-events: none;
}

.filter-select {
    width: 180px;
}

.table-wrapper {
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 11px;
}

table {
    width: 100%;
    min-width: 1050px;
    border-collapse: collapse;
}

thead th {
    padding: 14px 15px;
    background: #f3f6fa;
    color: #52647a;
    border-bottom: 1px solid var(--border);
    text-align: left;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .7px;
    text-transform: uppercase;
    white-space: nowrap;
}

tbody td {
    padding: 16px 15px;
    border-bottom: 1px solid #edf0f4;
    vertical-align: top;
    font-size: 12px;
    line-height: 1.65;
}

tbody tr:last-child td {
    border-bottom: none;
}

tbody tr:hover {
    background: #fcfcfd;
}

.announcement-title {
    display: block;
    margin-bottom: 5px;
    color: var(--navy);
    font-size: 13px;
    font-weight: 800;
}

.announcement-message {
    max-width: 260px;
    color: #718096;
    overflow-wrap: anywhere;
}

.badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 5px 9px;
    border-radius: 30px;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .35px;
    white-space: nowrap;
}

.normal,.draft {
    background: #edf0f4;
    color: #526174;
}

.important {
    background: #fff3d6;
    color: #90670d;
}

.urgent {
    background: #ffebeb;
    color: #b53d3d;
}

.published {
    background: #e5f5ec;
    color: #17774d;
}

.archived {
    background: #e9edf2;
    color: #596779;
}

.target-students {
    background: #e8f2ff;
    color: #245d98;
}

.target-staff {
    background: #f1eaff;
    color: #6943a0;
}

.target-both {
    background: #fff2db;
    color: #8c6412;
}

.audience-text {
    display: block;
    margin-top: 7px;
    color: var(--muted);
    font-size: 11px;
}

.recipient-count {
    color: #66768a;
    line-height: 2;
    white-space: nowrap;
}

.recipient-count strong {
    color: var(--navy);
}

.date-main {
    display: block;
    color: #394b61;
    font-weight: 700;
}

.date-sub {
    display: block;
    margin-top: 5px;
    color: var(--muted);
    font-size: 11px;
}

.creator {
    color: var(--navy);
    font-weight: 700;
}

.creator-role {
    display: block;
    color: var(--muted);
    font-size: 10px;
    text-transform: uppercase;
}

.action-group {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}

.action-btn {
    padding: 7px 10px;
    border: none;
    border-radius: 7px;
    cursor: pointer;
    font-size: 11px;
    font-weight: 800;
    transition: .2s;
}

.edit-btn {
    background: #fff2d3;
    color: #86600f;
}

.edit-btn:hover {
    background: var(--gold);
    color: var(--navy);
}

.archive-btn {
    background: #ffeded;
    color: #b23e3e;
}

.archive-btn:hover {
    background: #c74747;
    color: white;
}

.empty {
    padding: 50px 20px;
    text-align: center;
    color: var(--muted);
}

.empty-icon {
    display: block;
    margin-bottom: 12px;
    color: var(--gold);
    font-size: 36px;
}

.empty strong {
    display: block;
    margin-bottom: 6px;
    color: var(--navy);
    font-size: 15px;
}

.no-results {
    display: none;
    padding: 25px;
    color: var(--muted);
    text-align: center;
}

.footer-note {
    padding: 15px;
    color: #8793a2;
    text-align: center;
    font-size: 11px;
}

@media(max-width:950px) {
    .stats-grid {
        grid-template-columns: repeat(2,1fr);
    }
}

@media(max-width:650px) {
    .header {
        padding: 25px 20px;
    }

    .header-content {
        margin-top: 25px;
    }

    .container {
        margin-top: 18px;
        padding: 0 13px;
    }

    .stats-grid {
        gap: 10px;
    }

    .stat-card {
        padding: 14px 11px;
        gap: 9px;
    }

    .stat-icon {
        width: 37px;
        height: 37px;
        font-size: 17px;
    }

    .stat-info strong {
        font-size: 21px;
    }

    .stat-info span {
        font-size: 10px;
    }

    .panel {
        padding: 18px 14px;
        border-radius: 12px;
    }

    .panel-heading {
        align-items: center;
    }

    .panel-heading h2 {
        font-size: 16px;
    }

    .form-grid {
        grid-template-columns: 1fr;
        gap: 15px;
    }

    .form-group.full {
        grid-column: auto;
    }

    .list-toolbar {
        align-items: stretch;
    }

    .search-box,.filter-select {
        width: 100%;
    }

    .form-actions .btn {
        flex: 1;
    }

    .brand-name {
        font-size: 16px;
    }

    .brand-subtitle {
        font-size: 9px;
    }
}

@media(prefers-reduced-motion:reduce) {
    *,*::before,*::after {
        scroll-behavior: auto !important;
        transition-duration: .01ms !important;
    }
}
</style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">
    <div class="header-inner">

        <div class="brand">
            <div class="brand-icon">X</div>

            <div>
                <div class="brand-name">XPONENT GLOBAL</div>
                <div class="brand-subtitle">
                    Technical Training College
                </div>
            </div>
        </div>

        <div class="header-content">
            <h1>Announcements Management</h1>

            <p>
                Create, manage and distribute important college updates
                to students and staff through their respective portals.
            </p>
        </div>

    </div>
</header>

<main class="container">

    <div class="topbar">

        <div class="breadcrumb">
            <a href="dashboard.php">Admin Dashboard</a>
            <span> / </span>
            Announcements
        </div>

        <a href="dashboard.php" class="back-link">
            <span>←</span> Back to Dashboard
        </a>

    </div>

    <!-- OVERVIEW CARDS -->
    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-icon">▤</div>

            <div class="stat-info">
                <span>Total Announcements</span>
                <strong><?= $totalAnnouncements ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">✓</div>

            <div class="stat-info">
                <span>Published</span>
                <strong><?= $publishedCount ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">◷</div>

            <div class="stat-info">
                <span>Drafts</span>
                <strong><?= $draftCount ?></strong>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon">♧</div>

            <div class="stat-info">
                <span>Total Recipients</span>
                <strong><?= $totalRecipients ?></strong>
            </div>
        </div>

    </section>

    <!-- CREATE ANNOUNCEMENT -->
    <section class="panel">

        <div class="panel-heading">

            <div class="panel-title">

                <div class="panel-title-icon">✎</div>

                <div>
                    <h2>
                        <?= $formData['id']
                            ? 'Edit Announcement'
                            : 'Create New Announcement' ?>
                    </h2>

                    <p>
                        Prepare and configure your college announcement.
                    </p>
                </div>

            </div>

            <span class="section-tag">
                <?= $formData['id'] ? 'EDIT MODE' : 'NEW ANNOUNCEMENT' ?>
            </span>

        </div>

        <?php if ($success): ?>
            <div class="alert alert-success">
                <strong>✓</strong>
                <span><?= e($success) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-error">
                <strong>!</strong>
                <span><?= e($error) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($editingLocked): ?>
            <div class="locked-note">
                <strong>Recipient settings locked:</strong>
                This announcement has already been published or archived.
                Its original recipient group cannot be changed.
                Missing staff recipient records will be checked when saved.
            </div>
        <?php endif; ?>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($csrfToken) ?>">

            <input type="hidden" name="action" value="save">

            <input
                type="hidden"
                name="id"
                value="<?= e($formData['id']) ?>">

            <?php if ($editingLocked): ?>

                <input
                    type="hidden"
                    name="target_type"
                    value="<?= e($formData['target_type']) ?>">

                <input
                    type="hidden"
                    name="audience"
                    value="<?= e($formData['audience']) ?>">

                <input
                    type="hidden"
                    name="course_id"
                    value="<?= e($formData['course_id']) ?>">

            <?php endif; ?>

            <!-- SECTION 1 -->
            <div class="form-section">

                <div class="form-section-heading">
                    <span class="step-number">1</span>
                    Announcement Details
                </div>

                <div class="form-grid">

                    <div class="form-group full">

                        <label>
                            Announcement Title
                            <span class="required">*</span>
                        </label>

                        <input
                            type="text"
                            name="title"
                            maxlength="255"
                            required
                            value="<?= e($formData['title']) ?>"
                            placeholder="Enter a clear announcement title">

                    </div>

                    <div class="form-group full">

                        <label>
                            Announcement Message
                            <span class="required">*</span>
                        </label>

                        <textarea
                            name="message"
                            required
                            placeholder="Write the full announcement message here..."><?= e($formData['message']) ?></textarea>

                        <small class="help-text">
                            Keep your message clear and informative.
                        </small>

                    </div>

                </div>

            </div>

            <!-- SECTION 2 -->
            <div class="form-section">

                <div class="form-section-heading">
                    <span class="step-number">2</span>
                    Recipient Configuration
                </div>

                <div class="form-grid">

                    <div class="form-group" id="target-group">

                        <label>Intended Recipient Group</label>

                        <?php if ($editingLocked): ?>

                            <input
                                type="text"
                                value="<?= e(ucfirst($formData['target_type'])) ?>"
                                disabled>

                        <?php else: ?>

                            <select
                                name="target_type"
                                id="target_type"
                                required>

                                <option value="students"
                                    <?= $formData['target_type'] === 'students' ? 'selected' : '' ?>>
                                    Students only
                                </option>

                                <option value="staff"
                                    <?= $formData['target_type'] === 'staff' ? 'selected' : '' ?>>
                                    Staff only
                                </option>

                                <option value="both"
                                    <?= $formData['target_type'] === 'both' ? 'selected' : '' ?>>
                                    Both students and staff
                                </option>

                            </select>

                        <?php endif; ?>

                        <small class="help-text">
                            Choose who should receive this announcement.
                        </small>

                    </div>

                    <div class="form-group" id="audience-group">

                        <label>Student Audience</label>

                        <?php if ($editingLocked): ?>

                            <input
                                type="text"
                                value="<?= e(ucfirst($formData['audience'])) ?>"
                                disabled>

                        <?php else: ?>

                            <select name="audience" id="audience">

                                <option value="all"
                                    <?= $formData['audience'] === 'all' ? 'selected' : '' ?>>
                                    All active students
                                </option>

                                <option value="course"
                                    <?= $formData['audience'] === 'course' ? 'selected' : '' ?>>
                                    Students in a specific course
                                </option>

                                <option value="selected"
                                    <?= $formData['audience'] === 'selected' ? 'selected' : '' ?>>
                                    Selected students
                                </option>

                            </select>

                        <?php endif; ?>

                        <small class="help-text">
                            This setting applies when students are included.
                        </small>

                    </div>

                    <div class="form-group" id="course-group">

                        <label>Select Course</label>

                        <?php if ($editingLocked): ?>

                            <input
                                type="text"
                                value="<?php
                                foreach ($courses as $course) {
                                    if (
                                        (int)$course['id'] ===
                                        (int)$formData['course_id']
                                    ) {
                                        echo e($course['course_name']);
                                        break;
                                    }
                                }
                                ?>"
                                disabled>

                        <?php else: ?>

                            <select name="course_id" id="course_id">

                                <option value="">Choose course</option>

                                <?php foreach ($courses as $course): ?>

                                    <option
                                        value="<?= (int)$course['id'] ?>"
                                        <?= (int)$formData['course_id'] === (int)$course['id'] ? 'selected' : '' ?>>

                                        <?= e($course['course_name']) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        <?php endif; ?>

                        <small class="help-text">
                            Only active students enrolled in this course will be selected.
                        </small>

                    </div>

                    <div class="form-group full" id="students-group">

                        <label>Select Students</label>

                        <?php if (!$editingLocked): ?>

                            <select
                                name="selected_students[]"
                                id="selected_students"
                                multiple>

                                <?php foreach ($students as $student): ?>

                                    <option
                                        value="<?= (int)$student['id'] ?>"
                                        <?= in_array(
                                            (int)$student['id'],
                                            $formData['selected_students'],
                                            true
                                        ) ? 'selected' : '' ?>>

                                        <?= e($student['full_name']) ?>
                                        (<?= e($student['admission_number']) ?>)
                                        - <?= e($student['courses']) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                            <small class="help-text">
                                Hold CTRL on Windows while clicking to select multiple students.
                            </small>

                        <?php else: ?>

                            <input
                                type="text"
                                value="Original recipients retained"
                                disabled>

                        <?php endif; ?>

                    </div>

                    <div class="form-group full">

                        <div class="audience-info">

                            <div class="info-icon">ⓘ</div>

                            <div>

                                <strong>
                                    Recipient separation and privacy
                                </strong>

                                Student messages are stored separately from
                                staff messages. Staff announcements appear
                                in the staff portal only when staff are the
                                intended recipients. Staff-created
                                announcements are restricted to students
                                in their assigned courses.

                            </div>

                        </div>

                    </div>

                </div>

            </div>

            <!-- SECTION 3 -->
            <div class="form-section">

                <div class="form-section-heading">
                    <span class="step-number">3</span>
                    Publication Settings
                </div>

                <div class="form-grid">

                    <div class="form-group">

                        <label>Announcement Priority</label>

                        <select name="priority" required>

                            <?php foreach ($validPriorities as $priority): ?>

                                <option
                                    value="<?= e($priority) ?>"
                                    <?= $formData['priority'] === $priority ? 'selected' : '' ?>>

                                    <?= e(ucfirst($priority)) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <small class="help-text">
                            Urgent announcements should be reserved for important notices.
                        </small>

                    </div>

                    <div class="form-group">

                        <label>Publication Status</label>

                        <select name="status" required>

                            <?php foreach ($validStatuses as $status): ?>

                                <option
                                    value="<?= e($status) ?>"
                                    <?= $formData['status'] === $status ? 'selected' : '' ?>>

                                    <?= e(ucfirst($status)) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <small class="help-text">
                            Draft announcements are not displayed to recipients.
                        </small>

                    </div>

                    <div class="form-group">

                        <label>Publication Date (Optional)</label>

                        <input
                            type="datetime-local"
                            name="publish_at"
                            value="<?= e($formData['publish_at']) ?>">

                        <small class="help-text">
                            Set a future date if the announcement should be scheduled.
                        </small>

                    </div>

                    <div class="form-group">

                        <label>Expiry Date (Optional)</label>

                        <input
                            type="datetime-local"
                            name="expires_at"
                            value="<?= e($formData['expires_at']) ?>">

                        <small class="help-text">
                            Leave blank if the announcement should not expire.
                        </small>

                    </div>

                </div>

            </div>

            <div class="form-actions">

                <button type="submit" class="btn btn-primary">

                    <?= $formData['id']
                        ? '✓ Update Announcement'
                        : '＋ Save Announcement' ?>

                </button>

                <?php if ($formData['id']): ?>

                    <a href="announcements.php" class="btn btn-secondary">
                        Cancel Editing
                    </a>

                <?php endif; ?>

            </div>

        </form>

    </section>

    <!-- ANNOUNCEMENT LIST -->
    <section class="panel">

        <div class="panel-heading">

            <div class="panel-title">

                <div class="panel-title-icon">▤</div>

                <div>
                    <h2>All Announcements</h2>

                    <p>
                        View and manage announcements created in the system.
                    </p>
                </div>

            </div>

            <span class="section-tag">
                <?= $totalAnnouncements ?> RECORDS
            </span>

        </div>

        <?php if (empty($announcements)): ?>

            <div class="empty">

                <span class="empty-icon">▤</span>

                <strong>No announcements yet</strong>

                Your announcements will appear here after you create them.

            </div>

        <?php else: ?>

            <div class="list-toolbar">

                <div class="search-box">

                    <span class="search-icon">⌕</span>

                    <input
                        type="search"
                        id="announcementSearch"
                        placeholder="Search announcements...">

                </div>

                <select id="statusFilter" class="filter-select">

                    <option value="">All statuses</option>
                    <option value="published">Published</option>
                    <option value="draft">Draft</option>
                    <option value="archived">Archived</option>

                </select>

            </div>

            <div class="table-wrapper">

                <table id="announcementsTable">

                    <thead>
                        <tr>
                            <th>Announcement</th>
                            <th>Recipient Group</th>
                            <th>Recipients</th>
                            <th>Priority</th>
                            <th>Status</th>
                            <th>Publication</th>
                            <th>Created By</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($announcements as $announcement): ?>

                        <tr data-status="<?= e($announcement['status']) ?>">

                            <td>

                                <span class="announcement-title">
                                    <?= e($announcement['title']) ?>
                                </span>

                                <div class="announcement-message">
                                    <?= nl2br(e($announcement['message_body'])) ?>
                                </div>

                            </td>

                            <td>

                                <span class="badge target-<?= e($announcement['target_type']) ?>">
                                    <?= e($announcement['target_type']) ?>
                                </span>

                                <span class="audience-text">
                                    Audience: <?= e($announcement['audience']) ?>
                                </span>

                            </td>

                            <td class="recipient-count">

                                <?php if (
                                    $announcement['target_type'] === 'students' ||
                                    $announcement['target_type'] === 'both'
                                ): ?>

                                    Students:
                                    <strong>
                                        <?= (int)$announcement['student_recipients'] ?>
                                    </strong>
                                    <br>

                                <?php endif; ?>

                                <?php if (
                                    $announcement['target_type'] === 'staff' ||
                                    $announcement['target_type'] === 'both'
                                ): ?>

                                    Staff:
                                    <strong>
                                        <?= (int)$announcement['staff_recipients'] ?>
                                    </strong>

                                <?php endif; ?>

                            </td>

                            <td>

                                <span class="badge <?= e($announcement['priority']) ?>">
                                    <?= e($announcement['priority']) ?>
                                </span>

                            </td>

                            <td>

                                <span class="badge <?= e($announcement['status']) ?>">
                                    <?= e($announcement['status']) ?>
                                </span>

                            </td>

                            <td>

                                <span class="date-main">

                                    <?= $announcement['publish_at']
                                        ? e(date(
                                            'd M Y, h:i A',
                                            strtotime($announcement['publish_at'])
                                        ))
                                        : 'Immediately' ?>

                                </span>

                                <span class="date-sub">

                                    Expires:

                                    <?= $announcement['expires_at']
                                        ? e(date(
                                            'd M Y',
                                            strtotime($announcement['expires_at'])
                                        ))
                                        : 'Never' ?>

                                </span>

                            </td>

                            <td>

                                <span class="creator">
                                    <?= e($announcement['admin_name'] ?: 'Unknown') ?>
                                </span>

                                <span class="creator-role">
                                    <?= e($announcement['created_by_role']) ?>
                                </span>

                            </td>

                            <td>

                                <div class="action-group">

                                    <form method="POST">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($csrfToken) ?>">

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="edit">

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= (int)$announcement['id'] ?>">

                                        <button
                                            type="submit"
                                            class="action-btn edit-btn">

                                            Edit

                                        </button>

                                    </form>

                                    <?php if ($announcement['status'] !== 'archived'): ?>

                                        <form
                                            method="POST"
                                            onsubmit="return confirm('Archive this announcement?');">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>">

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="archive">

                                            <input
                                                type="hidden"
                                                name="id"
                                                value="<?= (int)$announcement['id'] ?>">

                                            <button
                                                type="submit"
                                                class="action-btn archive-btn">

                                                Archive

                                            </button>

                                        </form>

                                    <?php endif; ?>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <div class="no-results" id="noResults">
                No announcements match your search.
            </div>

        <?php endif; ?>

    </section>

    <div class="footer-note">

        XPONENT GLOBAL TECHNICAL TRAINING COLLEGE

        <br>

        Announcement Management System

    </div>

</main>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const targetType = document.getElementById('target_type');
    const audience = document.getElementById('audience');

    const audienceGroup = document.getElementById('audience-group');
    const courseGroup = document.getElementById('course-group');
    const studentsGroup = document.getElementById('students-group');

    const courseSelect = document.getElementById('course_id');
    const studentsSelect = document.getElementById('selected_students');

    function updateRecipientFields() {

        if (!targetType || !audience) {
            return;
        }

        const target = targetType.value;
        const audienceValue = audience.value;

        const hasStudentAudience =
            target === 'students' || target === 'both';

        audienceGroup.style.display =
            hasStudentAudience ? 'flex' : 'none';

        courseGroup.style.display =
            hasStudentAudience && audienceValue === 'course'
                ? 'flex'
                : 'none';

        studentsGroup.style.display =
            hasStudentAudience && audienceValue === 'selected'
                ? 'flex'
                : 'none';

        if (courseSelect) {
            courseSelect.required =
                hasStudentAudience && audienceValue === 'course';
        }

        if (studentsSelect) {
            studentsSelect.required =
                hasStudentAudience && audienceValue === 'selected';
        }
    }

    if (targetType) {
        targetType.addEventListener(
            'change',
            updateRecipientFields
        );
    }

    if (audience) {
        audience.addEventListener(
            'change',
            updateRecipientFields
        );
    }

    updateRecipientFields();

    /* ANNOUNCEMENT SEARCH AND STATUS FILTER */

    const searchInput =
        document.getElementById('announcementSearch');

    const statusFilter =
        document.getElementById('statusFilter');

    const table =
        document.getElementById('announcementsTable');

    const noResults =
        document.getElementById('noResults');

    function filterAnnouncements() {

        if (!table) {
            return;
        }

        const searchValue = searchInput
            ? searchInput.value.toLowerCase().trim()
            : '';

        const statusValue = statusFilter
            ? statusFilter.value.toLowerCase()
            : '';

        const rows = table.querySelectorAll('tbody tr');

        let visibleCount = 0;

        rows.forEach(function (row) {

            const rowText = row.textContent.toLowerCase();
            const rowStatus = row.dataset.status;

            const matchesSearch =
                rowText.includes(searchValue);

            const matchesStatus =
                !statusValue || rowStatus === statusValue;

            const visible =
                matchesSearch && matchesStatus;

            row.style.display = visible ? '' : 'none';

            if (visible) {
                visibleCount++;
            }

        });

        if (noResults) {
            noResults.style.display =
                visibleCount === 0 ? 'block' : 'none';
        }
    }

    if (searchInput) {
        searchInput.addEventListener(
            'input',
            filterAnnouncements
        );
    }

    if (statusFilter) {
        statusFilter.addEventListener(
            'change',
            filterAnnouncements
        );
    }

});
</script>

</body>
</html>
