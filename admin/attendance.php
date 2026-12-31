
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Generate CSRF token
if (empty($_SESSION['attendance_csrf_token'])) {
    $_SESSION['attendance_csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';

// Load active courses
$stmt = $pdo->query("
    SELECT id, course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name
");

$courses = $stmt->fetchAll();

// Read selected course and date
$courseId = filter_input(INPUT_GET, 'course_id', FILTER_VALIDATE_INT);
$attendanceDate = $_GET['attendance_date'] ?? date('Y-m-d');

if (!is_string($attendanceDate) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $attendanceDate)) {
    $attendanceDate = date('Y-m-d');
}

$dateObject = DateTime::createFromFormat('!Y-m-d', $attendanceDate);

if (!$dateObject || $dateObject->format('Y-m-d') !== $attendanceDate) {
    $attendanceDate = date('Y-m-d');
}

// Save attendance
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['attendance_csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !is_string($sessionToken) ||
        !hash_equals($sessionToken, $submittedToken)
    ) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } else {

        $postedCourseId = filter_var(
            $_POST['course_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $postedDate = $_POST['attendance_date'] ?? '';
        $attendanceRecords = $_POST['attendance'] ?? [];
        $remarksRecords = $_POST['remarks'] ?? [];

        $validStatuses = ['Present', 'Absent', 'Late', 'Excused'];

        $postedDateObject = is_string($postedDate)
            ? DateTime::createFromFormat('!Y-m-d', $postedDate)
            : false;

        if (
            !$postedCourseId ||
            !$postedDateObject ||
            $postedDateObject->format('Y-m-d') !== $postedDate
        ) {
            $error = 'Please select a valid course and attendance date.';
        } elseif (!is_array($attendanceRecords) || !is_array($remarksRecords)) {
            $error = 'Invalid attendance information submitted.';
        } else {

            // Confirm that the selected course is active
            $stmt = $pdo->prepare("
                SELECT id
                FROM courses
                WHERE id = ?
                  AND course_status = 'active'
                LIMIT 1
            ");

            $stmt->execute([$postedCourseId]);

            if (!$stmt->fetch()) {
                $error = 'The selected course does not exist or is inactive.';
            } else {

                // Load only students actively enrolled in this course
                $stmt = $pdo->prepare("
                    SELECT DISTINCT sp.id
                    FROM student_profiles sp
                    INNER JOIN enrolments en
                        ON en.student_id = sp.id
                    WHERE en.course_id = ?
                      AND en.enrolment_status = 'active'
                    ORDER BY sp.id
                ");

                $stmt->execute([$postedCourseId]);
                $eligibleIds = array_map(
                    'intval',
                    $stmt->fetchAll(PDO::FETCH_COLUMN)
                );

                $submittedIds = array_map(
                    'intval',
                    array_keys($attendanceRecords)
                );

                // Reject records for students outside this course
                $invalidIds = array_diff($submittedIds, $eligibleIds);

                if (!empty($invalidIds)) {
                    $error = 'Some submitted students are not enrolled in this course.';
                } elseif (empty($eligibleIds)) {
                    $error = 'There are no active students enrolled in this course.';
                } else {

                    try {
                        $pdo->beginTransaction();

                        $saveStmt = $pdo->prepare("
                            INSERT INTO student_attendance (
                                student_id,
                                course_id,
                                attendance_date,
                                attendance_status,
                                remarks,
                                recorded_by
                            )
                            VALUES (?, ?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE
                                course_id = VALUES(course_id),
                                attendance_status = VALUES(attendance_status),
                                remarks = VALUES(remarks),
                                recorded_by = VALUES(recorded_by)
                        ");

                        $savedCount = 0;
                        $adminId = isset($_SESSION['user_id'])
                            ? (int)$_SESSION['user_id']
                            : null;

                        foreach ($eligibleIds as $studentId) {

                            $status = $attendanceRecords[$studentId] ?? null;

                            if (!in_array($status, $validStatuses, true)) {
                                throw new RuntimeException(
                                    'Invalid attendance status submitted.'
                                );
                            }

                            $remark = $remarksRecords[$studentId] ?? '';

                            if (!is_string($remark)) {
                                $remark = '';
                            }

                            $remark = trim($remark);

                            if (strlen($remark) > 255) {
                                throw new RuntimeException(
                                    'A remark exceeds the 255-character limit.'
                                );
                            }

                            $saveStmt->execute([
                                $studentId,
                                $postedCourseId,
                                $postedDate,
                                $status,
                                $remark !== '' ? $remark : null,
                                $adminId
                            ]);

                            $savedCount++;
                        }

                        $pdo->commit();

                        // Refresh the form using the saved course and date
                        header(
                            'Location: attendance.php?course_id=' .
                            $postedCourseId .
                            '&attendance_date=' .
                            urlencode($postedDate) .
                            '&saved=1'
                        );
                        exit;

                    } catch (Throwable $exception) {

                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        error_log(
                            'Attendance saving error: ' . $exception->getMessage()
                        );

                        $error = 'Attendance could not be saved. Please check the submitted records and try again.';
                    }
                }
            }
        }
    }

    // Keep submitted selection after validation errors
    $courseId = $postedCourseId ?: null;

    if (
        isset($postedDate) &&
        is_string($postedDate) &&
        preg_match('/^\d{4}-\d{2}-\d{2}$/', $postedDate)
    ) {
        $attendanceDate = $postedDate;
    }
}

// Success message after saving
if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $message = 'Attendance records saved successfully.';
}

// Load students and existing attendance for selected course/date
$students = [];

if ($courseId) {

    $stmt = $pdo->prepare("
        SELECT
            sp.id AS student_id,
            sp.admission_number,
            u.full_name,
            sa.attendance_status,
            sa.remarks
        FROM student_profiles sp
        INNER JOIN users u
            ON u.id = sp.user_id
        INNER JOIN enrolments en
            ON en.student_id = sp.id
        LEFT JOIN student_attendance sa
            ON sa.student_id = sp.id
           AND sa.attendance_date = ?
        WHERE en.course_id = ?
          AND en.enrolment_status = 'active'
        ORDER BY u.full_name ASC
    ");

    $stmt->execute([$attendanceDate, $courseId]);
    $students = $stmt->fetchAll();
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Student Attendance | Xponent College</title>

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
            max-width: 1150px;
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

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
        }

        select,
        input[type="date"],
        input[type="text"] {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccc;
            border-radius: 5px;
            background: white;
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 18px;
            align-items: end;
        }

        button,
        .back-link {
            display: inline-block;
            padding: 12px 20px;
            border: none;
            border-radius: 5px;
            background: #142d4e;
            color: white;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
        }

        .success {
            padding: 13px;
            background: #d1e7dd;
            color: #0f5132;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .error {
            padding: 13px;
            background: #f8d7da;
            color: #842029;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 750px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 12px;
            border-bottom: 1px solid #ddd;
            text-align: left;
        }

        th {
            background: #142d4e;
            color: white;
        }

        .attendance-form select {
            min-width: 120px;
        }

        .attendance-form input[type="text"] {
            min-width: 150px;
        }

        .save-button {
            margin-top: 20px;
            background: #b68a20;
            color: #142d4e;
            font-weight: bold;
        }

        .back-link {
            margin-top: 10px;
            background: #666;
        }

        @media (max-width: 600px) {
            .container {
                padding: 10px;
            }

            .panel {
                padding: 15px;
            }
        }
    </style>
</head>

<body>
<?php require_once __DIR__ . '/../includes/preloader.php'; ?>
<header>
    <h2>XPONENT GLOBAL TECHNICAL TRAINING COLLEGE</h2>
    <p>Student Attendance Management</p>
</header>

<div class="container">

    <?php if ($message): ?>
        <div class="success"><?= e($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="panel">
        <h3>Select Course and Attendance Date</h3>

        <form method="GET">
            <div class="filter-grid">

                <div>
                    <label for="course_id">Course</label>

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
                    <label for="attendance_date">Attendance Date</label>

                    <input
                        type="date"
                        name="attendance_date"
                        id="attendance_date"
                        value="<?= e($attendanceDate) ?>"
                        required
                    >
                </div>

                <div>
                    <button type="submit">Load Students</button>
                </div>

            </div>
        </form>
    </div>

    <?php if ($courseId): ?>

        <div class="panel">
            <h3>Record Student Attendance</h3>

            <p>
                <strong>Date:</strong>
                <?= e(date('d M Y', strtotime($attendanceDate))) ?>
            </p>

            <?php if (empty($students)): ?>

                <p>No active students are enrolled in this course.</p>

            <?php else: ?>

                <form method="POST" class="attendance-form">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($_SESSION['attendance_csrf_token']) ?>"
                    >

                    <input
                        type="hidden"
                        name="course_id"
                        value="<?= (int)$courseId ?>"
                    >

                    <input
                        type="hidden"
                        name="attendance_date"
                        value="<?= e($attendanceDate) ?>"
                    >

                    <div class="table-wrapper">
                        <table>

                            <thead>
                                <tr>
                                    <th>No.</th>
                                    <th>Admission Number</th>
                                    <th>Student Name</th>
                                    <th>Attendance Status</th>
                                    <th>Remarks</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php foreach ($students as $index => $student): ?>

                                    <tr>
                                        <td><?= $index + 1 ?></td>

                                        <td>
                                            <?= e($student['admission_number']) ?>
                                        </td>

                                        <td>
                                            <?= e($student['full_name']) ?>
                                        </td>

                                        <td>
                                            <select
                                                name="attendance[<?= (int)$student['student_id'] ?>]"
                                                required
                                            >
                                                <?php
                                                $currentStatus =
                                                    $student['attendance_status'] ?? 'Present';
                                                ?>

                                                <option value="Present"
                                                    <?= $currentStatus === 'Present' ? 'selected' : '' ?>>
                                                    Present
                                                </option>

                                                <option value="Absent"
                                                    <?= $currentStatus === 'Absent' ? 'selected' : '' ?>>
                                                    Absent
                                                </option>

                                                <option value="Late"
                                                    <?= $currentStatus === 'Late' ? 'selected' : '' ?>>
                                                    Late
                                                </option>

                                                <option value="Excused"
                                                    <?= $currentStatus === 'Excused' ? 'selected' : '' ?>>
                                                    Excused
                                                </option>
                                            </select>
                                        </td>

                                        <td>
                                            <input
                                                type="text"
                                                name="remarks[<?= (int)$student['student_id'] ?>]"
                                                maxlength="255"
                                                value="<?= e($student['remarks'] ?? '') ?>"
                                                placeholder="Optional remarks"
                                            >
                                        </td>
                                    </tr>

                                <?php endforeach; ?>

                            </tbody>
                        </table>
                    </div>

                    <button type="submit" class="save-button">
                        Save Attendance Records
                    </button>

                </form>

            <?php endif; ?>
        </div>

    <?php endif; ?>

    <a href="dashboard.php" class="back-link">
        Back to Dashboard
    </a>

</div>

</body>
</html>
