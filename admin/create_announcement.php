
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$adminId = (int)($_SESSION['user_id'] ?? 0);

$errors = [];
$success = '';

$title = '';
$messageBody = '';
$audience = 'all';
$courseId = '';
$priority = 'normal';
$expiresAt = '';

// Load active courses
$courseStmt = $pdo->query("
    SELECT id, course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name ASC
");

$courses = $courseStmt->fetchAll(PDO::FETCH_ASSOC);

// Load active enrolled students for selection
$studentStmt = $pdo->query("
    SELECT DISTINCT
        sp.id AS student_id,
        sp.admission_number,
        u.full_name,
        u.email,
        c.course_name

    FROM student_profiles sp

    INNER JOIN users u
        ON u.id = sp.user_id

    INNER JOIN enrolments en
        ON en.student_id = sp.id

    INNER JOIN courses c
        ON c.id = en.course_id

    WHERE u.role = 'student'
      AND u.account_status = 'active'
      AND en.enrolment_status = 'active'

    ORDER BY u.full_name ASC
");

$students = $studentStmt->fetchAll(PDO::FETCH_ASSOC);

// Process form
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) ||
        !hash_equals($_SESSION['csrf_token'], $token)) {

        $errors[] = 'Invalid security token. Refresh the page and try again.';
    }

    $title = trim($_POST['title'] ?? '');
    $messageBody = trim($_POST['message_body'] ?? '');
    $audience = $_POST['audience'] ?? 'all';
    $courseId = $_POST['course_id'] ?? '';
    $priority = $_POST['priority'] ?? 'normal';
    $expiresAt = trim($_POST['expires_at'] ?? '');

    $selectedStudents = $_POST['student_ids'] ?? [];

    if ($title === '' || mb_strlen($title) > 255) {
        $errors[] = 'Enter an announcement title of up to 255 characters.';
    }

    if ($messageBody === '') {
        $errors[] = 'Enter the announcement message.';
    }

    if (!in_array($audience, ['all', 'course', 'selected'], true)) {
        $errors[] = 'Select a valid announcement audience.';
    }

    if (!in_array($priority, ['normal', 'important', 'urgent'], true)) {
        $errors[] = 'Select a valid announcement priority.';
    }

    $validatedCourseId = null;

    if ($audience === 'course') {

        $validatedCourseId = filter_var(
            $courseId,
            FILTER_VALIDATE_INT
        );

        if (!$validatedCourseId) {
            $errors[] = 'Select a course for this announcement.';
        } else {
            $checkCourse = $pdo->prepare("
                SELECT id
                FROM courses
                WHERE id = ?
                  AND course_status = 'active'
                LIMIT 1
            ");

            $checkCourse->execute([$validatedCourseId]);

            if (!$checkCourse->fetchColumn()) {
                $errors[] = 'The selected course is unavailable.';
            }
        }
    }

    if ($audience === 'selected') {

        if (!is_array($selectedStudents) || empty($selectedStudents)) {
            $errors[] = 'Select at least one student.';
        } else {
            $selectedStudents = array_values(array_unique(array_filter(
                array_map('intval', $selectedStudents),
                fn($id) => $id > 0
            )));

            if (empty($selectedStudents)) {
                $errors[] = 'Select valid students.';
            }
        }
    }

    $expiryDateTime = null;

    if ($expiresAt !== '') {
        $expiry = DateTime::createFromFormat('Y-m-d\TH:i', $expiresAt);

        if (!$expiry || $expiry->format('Y-m-d\TH:i') !== $expiresAt) {
            $errors[] = 'Enter a valid expiry date and time.';
        } elseif ($expiry <= new DateTime()) {
            $errors[] = 'The expiry date must be in the future.';
        } else {
            $expiryDateTime = $expiry->format('Y-m-d H:i:s');
        }
    }

    if (empty($errors)) {

        try {

            $pdo->beginTransaction();

            // Determine recipients
            if ($audience === 'all') {

                $recipientStmt = $pdo->query("
                    SELECT DISTINCT
                        sp.id AS student_id,
                        u.email

                    FROM student_profiles sp

                    INNER JOIN users u
                        ON u.id = sp.user_id

                    INNER JOIN enrolments en
                        ON en.student_id = sp.id

                    WHERE u.role = 'student'
                      AND u.account_status = 'active'
                      AND en.enrolment_status = 'active'
                      AND u.email IS NOT NULL
                      AND u.email <> ''
                ");

                $recipients = $recipientStmt->fetchAll(PDO::FETCH_ASSOC);

            } elseif ($audience === 'course') {

                $recipientStmt = $pdo->prepare("
                    SELECT DISTINCT
                        sp.id AS student_id,
                        u.email

                    FROM student_profiles sp

                    INNER JOIN users u
                        ON u.id = sp.user_id

                    INNER JOIN enrolments en
                        ON en.student_id = sp.id

                    WHERE en.course_id = ?
                      AND en.enrolment_status = 'active'
                      AND u.role = 'student'
                      AND u.account_status = 'active'
                      AND u.email IS NOT NULL
                      AND u.email <> ''
                ");

                $recipientStmt->execute([$validatedCourseId]);

                $recipients = $recipientStmt->fetchAll(PDO::FETCH_ASSOC);

            } else {

                $placeholders = implode(
                    ',',
                    array_fill(0, count($selectedStudents), '?')
                );

                $recipientStmt = $pdo->prepare("
                    SELECT DISTINCT
                        sp.id AS student_id,
                        u.email

                    FROM student_profiles sp

                    INNER JOIN users u
                        ON u.id = sp.user_id

                    INNER JOIN enrolments en
                        ON en.student_id = sp.id

                    WHERE sp.id IN ($placeholders)
                      AND en.enrolment_status = 'active'
                      AND u.role = 'student'
                      AND u.account_status = 'active'
                      AND u.email IS NOT NULL
                      AND u.email <> ''
                ");

                $recipientStmt->execute($selectedStudents);

                $recipients = $recipientStmt->fetchAll(PDO::FETCH_ASSOC);

                if (count($recipients) !== count($selectedStudents)) {
                    throw new RuntimeException(
                        'One or more selected students are no longer eligible recipients.'
                    );
                }
            }

            if (empty($recipients)) {
                throw new RuntimeException(
                    'No eligible students with email addresses were found for this announcement.'
                );
            }

            // Save announcement
            $insertAnnouncement = $pdo->prepare("
                INSERT INTO announcements (
                    created_by,
                    created_by_role,
                    audience,
                    course_id,
                    title,
                    message_body,
                    priority,
                    status,
                    publish_at,
                    expires_at,
                    published_at
                ) VALUES (
                    ?, 'admin', ?, ?, ?, ?, ?, 'published',
                    NOW(), ?, NOW()
                )
            ");

            $insertAnnouncement->execute([
                $adminId,
                $audience,
                $validatedCourseId,
                $title,
                $messageBody,
                $priority,
                $expiryDateTime
            ]);

            $announcementId = (int)$pdo->lastInsertId();

            // Save recipient records.
            // Email delivery will be handled by the SMTP mailer.
            $insertRecipient = $pdo->prepare("
                INSERT INTO announcement_recipients (
                    announcement_id,
                    student_id,
                    recipient_email,
                    email_status
                ) VALUES (?, ?, ?, 'pending')
            ");

            foreach ($recipients as $recipient) {

                $insertRecipient->execute([
                    $announcementId,
                    (int)$recipient['student_id'],
                    $recipient['email']
                ]);
            }

            $pdo->commit();

            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            header('Location: announcements.php?created=1');
            exit;

        } catch (Throwable $ex) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $errors[] = $ex instanceof RuntimeException
                ? $ex->getMessage()
                : 'Unable to publish the announcement. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Create Announcement | Xponent College</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
:root {
    --navy: #10243a;
    --navy-light: #1b3b5c;
    --gold: #c99a24;
    --gold-light: #e1b94f;
    --background: #f4f6f9;
    --text: #263445;
    --muted: #718096;
    --border: #e5eaf0;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--background);
    color: var(--text);
    font-family: 'Inter', sans-serif;
}

.container {
    width: min(1050px, 94%);
    margin: 35px auto;
}

.header {
    background: linear-gradient(120deg, var(--navy), var(--navy-light));
    color: white;
    padding: 27px 30px;
    border-radius: 15px;
    border-bottom: 4px solid var(--gold);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    flex-wrap: wrap;
}

.header h1 {
    margin: 0 0 7px;
    font-size: 24px;
}

.header p {
    margin: 0;
    font-size: 13px;
    color: #d5dfeb;
}

.btn {
    border: none;
    border-radius: 8px;
    padding: 12px 17px;
    font-weight: 700;
    font-size: 13px;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 8px;
}

.btn-gold {
    background: var(--gold);
    color: var(--navy);
}

.btn-gold:hover {
    background: var(--gold-light);
}

.btn-light {
    background: white;
    color: var(--navy);
}

.form-card {
    background: white;
    margin-top: 25px;
    padding: 30px;
    border-radius: 13px;
    box-shadow: 0 4px 18px rgba(16,36,58,.06);
}

.section-title {
    background: linear-gradient(100deg, var(--navy), var(--navy-light));
    color: white;
    padding: 14px 18px;
    border-left: 5px solid var(--gold);
    border-bottom: 2px solid var(--gold);
    border-radius: 7px;
    font-size: 14px;
    margin: 5px 0 22px;
}

.form-group {
    margin-bottom: 21px;
}

label {
    display: block;
    margin-bottom: 9px;
    color: var(--navy);
    font-weight: 700;
    font-size: 13px;
}

input,
select,
textarea {
    width: 100%;
    padding: 13px 14px;
    border: 1px solid #dce3eb;
    border-radius: 8px;
    font-family: inherit;
    font-size: 13px;
    outline: none;
    background: white;
    color: var(--text);
}

input:focus,
select:focus,
textarea:focus {
    border-color: var(--gold);
    box-shadow: 0 0 0 3px rgba(201,154,36,.12);
}

textarea {
    min-height: 190px;
    resize: vertical;
    line-height: 1.7;
}

.hint {
    color: var(--muted);
    font-size: 11px;
    margin-top: 7px;
    line-height: 1.6;
}

.grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 18px;
}

.audience-panel {
    background: #f8fafc;
    border: 1px solid var(--border);
    padding: 18px;
    border-radius: 10px;
    margin-bottom: 20px;
}

.student-list {
    max-height: 300px;
    overflow-y: auto;
    border: 1px solid var(--border);
    background: white;
    border-radius: 8px;
    padding: 10px;
}

.student-option {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 11px 8px;
    border-bottom: 1px solid #edf0f4;
}

.student-option:last-child {
    border-bottom: none;
}

.student-option input {
    width: auto;
    margin-top: 3px;
    accent-color: var(--gold);
}

.student-option label {
    margin: 0;
    font-weight: 500;
    line-height: 1.5;
    cursor: pointer;
}

.student-option small {
    display: block;
    color: var(--muted);
    font-size: 11px;
}

.alert {
    background: #fde8e8;
    color: #b42318;
    border-radius: 8px;
    padding: 13px 16px;
    margin: 20px 0;
    font-size: 13px;
}

.notice {
    background: #fff8e7;
    border-left: 4px solid var(--gold);
    padding: 14px 16px;
    border-radius: 7px;
    font-size: 12px;
    line-height: 1.7;
    margin-bottom: 23px;
    color: #69501a;
}

.form-actions {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 28px;
}

@media(max-width: 650px) {
    .grid {
        grid-template-columns: 1fr;
    }

    .form-card {
        padding: 20px;
    }

    .header {
        padding: 22px;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <div>
            <h1><i class="fas fa-bullhorn"></i> Create Announcement</h1>
            <p>Compose and publish a notice to students at Xponent College.</p>
        </div>

        <a href="announcements.php" class="btn btn-light">
            <i class="fas fa-arrow-left"></i> Back
        </a>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert">
            <strong>Please correct the following:</strong>
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="POST" class="form-card">

        <input type="hidden"
               name="csrf_token"
               value="<?= e($_SESSION['csrf_token']) ?>">

        <div class="section-title">
            <i class="fas fa-edit"></i> Announcement Details
        </div>

        <div class="form-group">
            <label for="title">Announcement Title *</label>

            <input type="text"
                   id="title"
                   name="title"
                   maxlength="255"
                   required
                   value="<?= e($title) ?>"
                   placeholder="Enter announcement title">
        </div>

        <div class="form-group">
            <label for="message_body">Announcement Message *</label>

            <textarea id="message_body"
                      name="message_body"
                      required
                      placeholder="Write your announcement here..."><?= e($messageBody) ?></textarea>

            <div class="hint">
                Write a clear message. The same announcement will appear in the student portal and be sent by email.
            </div>
        </div>

        <div class="grid">

            <div class="form-group">
                <label for="priority">Priority *</label>

                <select name="priority" id="priority" required>
                    <option value="normal" <?= $priority === 'normal' ? 'selected' : '' ?>>
                        Normal
                    </option>

                    <option value="important" <?= $priority === 'important' ? 'selected' : '' ?>>
                        Important
                    </option>

                    <option value="urgent" <?= $priority === 'urgent' ? 'selected' : '' ?>>
                        Urgent
                    </option>
                </select>
            </div>

            <div class="form-group">
                <label for="expires_at">Expiry Date (Optional)</label>

                <input type="datetime-local"
                       name="expires_at"
                       id="expires_at"
                       value="<?= e($expiresAt) ?>">

                <div class="hint">
                    After this date, the announcement will no longer appear as an active notice.
                </div>
            </div>

        </div>

        <div class="section-title">
            <i class="fas fa-users"></i> Select Announcement Audience
        </div>

        <div class="form-group">
            <label for="audience">Who should receive this announcement? *</label>

            <select name="audience" id="audience" required>
                <option value="all" <?= $audience === 'all' ? 'selected' : '' ?>>
                    All Active Students
                </option>

                <option value="course" <?= $audience === 'course' ? 'selected' : '' ?>>
                    Students in a Specific Course
                </option>

                <option value="selected" <?= $audience === 'selected' ? 'selected' : '' ?>>
                    Selected Students
                </option>
            </select>
        </div>

        <div class="audience-panel"
             id="coursePanel"
             style="<?= $audience === 'course' ? '' : 'display:none;' ?>">

            <div class="form-group" style="margin-bottom:0;">
                <label for="course_id">Select Course</label>

                <select name="course_id" id="course_id">
                    <option value="">-- Choose Course --</option>

                    <?php foreach ($courses as $course): ?>
                        <option value="<?= (int)$course['id'] ?>"
                            <?= (string)$courseId === (string)$course['id'] ? 'selected' : '' ?>>
                            <?= e($course['course_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

        </div>

        <div class="audience-panel"
             id="studentPanel"
             style="<?= $audience === 'selected' ? '' : 'display:none;' ?>">

            <label>Select Students</label>

            <input type="text"
                   id="studentSearch"
                   placeholder="Search by student name or admission number..."
                   style="margin-bottom:12px;">

            <div class="student-list">

                <?php foreach ($students as $student): ?>

                    <div class="student-option"
                         data-search="<?= e(strtolower(
                             $student['full_name'] . ' ' .
                             $student['admission_number'] . ' ' .
                             $student['course_name']
                         )) ?>">

                        <input type="checkbox"
                               name="student_ids[]"
                               value="<?= (int)$student['student_id'] ?>"
                               id="student_<?= (int)$student['student_id'] ?>"
                               <?= in_array(
                                   (int)$student['student_id'],
                                   array_map('intval', (array)($_POST['student_ids'] ?? [])),
                                   true
                               ) ? 'checked' : '' ?>>

                        <label for="student_<?= (int)$student['student_id'] ?>">
                            <?= e($student['full_name']) ?>

                            <small>
                                <?= e($student['admission_number']) ?>
                                &bull;
                                <?= e($student['course_name']) ?>
                            </small>
                        </label>

                    </div>

                <?php endforeach; ?>

                <?php if (empty($students)): ?>
                    <p class="hint">No active enrolled students were found.</p>
                <?php endif; ?>

            </div>

            <div class="hint">
                Only active students with an active enrolment and a valid email address can receive announcements.
            </div>
        </div>

        <div class="notice">
            <strong><i class="fas fa-info-circle"></i> Publishing information</strong><br>
            Publishing will immediately make this announcement available to its selected student recipients. Email notifications will be queued for delivery through the college SMTP mail service.
        </div>

        <div class="form-actions">

            <a href="announcements.php" class="btn btn-light">
                Cancel
            </a>

            <button type="submit" class="btn btn-gold">
                <i class="fas fa-paper-plane"></i>
                Publish Announcement
            </button>

        </div>

    </form>

</div>

<script>
const audienceSelect = document.getElementById('audience');
const coursePanel = document.getElementById('coursePanel');
const studentPanel = document.getElementById('studentPanel');
const courseSelect = document.getElementById('course_id');

function updateAudiencePanels() {
    const value = audienceSelect.value;

    coursePanel.style.display = value === 'course' ? 'block' : 'none';
    studentPanel.style.display = value === 'selected' ? 'block' : 'none';

    courseSelect.required = value === 'course';
}

audienceSelect.addEventListener('change', updateAudiencePanels);
updateAudiencePanels();

// Search students
document.getElementById('studentSearch').addEventListener('input', function () {
    const search = this.value.toLowerCase().trim();

    document.querySelectorAll('.student-option').forEach(function (item) {
        item.style.display = item.dataset.search.includes(search)
            ? 'flex'
            : 'none';
    });
});
</script>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

</body>
</html>
