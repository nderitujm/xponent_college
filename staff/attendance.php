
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

// Identify logged-in staff
$staffProfileId = (int)($_SESSION['staff_profile_id'] ?? 0);
$staffUserId = (int)($_SESSION['staff_user_id'] ?? 0);

if ($staffProfileId <= 0 || $staffUserId <= 0) {
    exit('Staff session information is missing. Please log in again.');
}

// Generate CSRF token
if (empty($_SESSION['attendance_csrf'])) {
    $_SESSION['attendance_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['attendance_csrf'];

$success = '';
$error = '';

// Get courses assigned to this staff member
$stmt = $pdo->prepare("
    SELECT
        c.id,
        c.course_name
    FROM staff_course_assignments sca
    INNER JOIN courses c ON c.id = sca.course_id
    WHERE sca.staff_id = ?
      AND sca.assignment_status = 'Active'
    ORDER BY c.course_name
");

$stmt->execute([$staffProfileId]);
$assignedCourses = $stmt->fetchAll();

$assignedCourseIds = array_map(
    'intval',
    array_column($assignedCourses, 'id')
);

// Selected course and attendance date
$selectedCourseId = filter_input(
    INPUT_GET,
    'course_id',
    FILTER_VALIDATE_INT
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedCourseId = filter_input(
        INPUT_POST,
        'course_id',
        FILTER_VALIDATE_INT
    );
}

$selectedDate = $_GET['attendance_date'] ?? date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedDate = $_POST['attendance_date'] ?? date('Y-m-d');
}

// Validate date
$dateObject = DateTime::createFromFormat('!Y-m-d', $selectedDate);

if (
    !$dateObject ||
    $dateObject->format('Y-m-d') !== $selectedDate
) {
    $selectedDate = date('Y-m-d');
}

// Confirm that the selected course belongs to this staff member
$validCourse = (
    $selectedCourseId &&
    in_array((int)$selectedCourseId, $assignedCourseIds, true)
);

// Save attendance
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        // Verify CSRF token
        $submittedToken = $_POST['csrf_token'] ?? '';

        if (
            !is_string($submittedToken) ||
            !hash_equals($csrfToken, $submittedToken)
        ) {
            throw new Exception('Invalid security token. Please refresh the page.');
        }

        if (!$validCourse) {
            throw new Exception('You are not authorised to record attendance for this course.');
        }

        if (!isset($_POST['attendance']) || !is_array($_POST['attendance'])) {
            throw new Exception('No attendance records were submitted.');
        }

        // Get only active students enrolled in this assigned course
        $stmt = $pdo->prepare("
            SELECT sp.id
            FROM enrolments e
            INNER JOIN student_profiles sp
                ON sp.id = e.student_id
            WHERE e.course_id = ?
              AND e.enrolment_status = 'active'
        ");

        $stmt->execute([$selectedCourseId]);
        $validStudentIds = array_map(
            'intval',
            $stmt->fetchAll(PDO::FETCH_COLUMN)
        );

        if (empty($validStudentIds)) {
            throw new Exception('There are no active students enrolled in this course.');
        }

        $allowedStatuses = [
            'Present',
            'Absent',
            'Late',
            'Excused'
        ];

        $attendanceData = $_POST['attendance'];
        $remarksData = $_POST['remarks'] ?? [];

        $pdo->beginTransaction();

        $saveStmt = $pdo->prepare("
            INSERT INTO student_attendance
            (
                student_id,
                course_id,
                attendance_date,
                attendance_status,
                remarks,
                recorded_by
            )
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                attendance_status = VALUES(attendance_status),
                remarks = VALUES(remarks),
                recorded_by = VALUES(recorded_by)
        ");

        $savedCount = 0;

        foreach ($validStudentIds as $studentId) {

            $status = $attendanceData[$studentId] ?? '';

            if (!in_array($status, $allowedStatuses, true)) {
                throw new Exception('Invalid attendance status submitted.');
            }

            $remarks = '';

            if (is_array($remarksData)) {
                $remarks = trim(
                    (string)($remarksData[$studentId] ?? '')
                );
            }

            $remarks = substr($remarks, 0, 255);

            $saveStmt->execute([
                $studentId,
                $selectedCourseId,
                $selectedDate,
                $status,
                $remarks !== '' ? $remarks : null,
                $staffUserId
            ]);

            $savedCount++;
        }

        $pdo->commit();

        $success = "Attendance saved successfully for {$savedCount} students.";

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Staff attendance error: ' . $e->getMessage());

        $error = $e instanceof Exception
            ? $e->getMessage()
            : 'An unexpected error occurred while saving attendance.';
    }
}

// Load students and existing attendance
$students = [];

if ($validCourse) {

    $stmt = $pdo->prepare("
        SELECT
            sp.id AS student_id,
            sp.admission_number,
            u.full_name,
            sa.attendance_status,
            sa.remarks

        FROM enrolments e

        INNER JOIN student_profiles sp
            ON sp.id = e.student_id

        INNER JOIN users u
            ON u.id = sp.user_id

        LEFT JOIN student_attendance sa
            ON sa.student_id = sp.id
            AND sa.course_id = e.course_id
            AND sa.attendance_date = ?

        WHERE e.course_id = ?
          AND e.enrolment_status = 'active'

        ORDER BY u.full_name
    ");

    $stmt->execute([
        $selectedDate,
        $selectedCourseId
    ]);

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
            font-family: Arial, sans-serif;
            background: #f2f4f8;
            color: #333;
        }

        .header {
            background: #102c50;
            color: white;
            padding: 20px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .header h2 {
            margin: 0;
            color: #d6a52b;
        }

        .header p {
            margin: 5px 0 0;
        }

        .header-links {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .header-links a {
            text-decoration: none;
            padding: 10px 15px;
            border-radius: 5px;
            font-weight: bold;
            background: #d6a52b;
            color: #102c50;
        }

        .container {
            max-width: 1200px;
            margin: 30px auto;
            padding: 20px;
        }

        .page-card {
            background: white;
            padding: 25px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
            margin-bottom: 25px;
        }

        h2, h3 {
            color: #102c50;
        }

        .filter-form {
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
            align-items: end;
        }

        .form-group {
            flex: 1;
            min-width: 200px;
        }

        label {
            display: block;
            margin-bottom: 8px;
            font-weight: bold;
            color: #102c50;
        }

        input, select {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccc;
            border-radius: 5px;
            background: white;
            font-size: 14px;
        }

        button, .button {
            background: #102c50;
            color: white;
            border: none;
            padding: 12px 20px;
            border-radius: 5px;
            cursor: pointer;
            text-decoration: none;
            font-weight: bold;
        }

        button:hover, .button:hover {
            background: #d6a52b;
            color: #102c50;
        }

        .success {
            background: #d4edda;
            color: #155724;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .error {
            background: #f8d7da;
            color: #721c24;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 750px;
        }

        th, td {
            padding: 13px;
            text-align: left;
            border-bottom: 1px solid #ddd;
        }

        th {
            background: #102c50;
            color: white;
        }

        tr:hover {
            background: #f8f9fa;
        }

        .status-select {
            min-width: 130px;
        }

        .remarks-input {
            min-width: 160px;
        }

        .save-button {
            margin-top: 20px;
            background: #d6a52b;
            color: #102c50;
        }

        .save-button:hover {
            background: #102c50;
            color: white;
        }

        .empty-message {
            padding: 25px;
            text-align: center;
            color: #777;
            background: #f8f9fa;
            border-radius: 5px;
        }

        .dashboard-footer {
            text-align: center;
            padding: 25px;
            color: #777;
        }

        @media(max-width: 600px) {

            .header {
                padding: 18px;
            }

            .container {
                padding: 12px;
            }

            .filter-form {
                display: block;
            }

            .form-group {
                margin-bottom: 15px;
            }

        }

    </style>

</head>

<body>
    <?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div>
        <h2>XPONENT GLOBAL</h2>
        <p>Staff Management Portal</p>
    </div>

    <div class="header-links">
        <a href="dashboard.php">Dashboard</a>
        <a href="my_courses.php">My Courses</a>
        <a href="logout.php">Logout</a>
    </div>

</header>


<main class="container">

    <section class="page-card">

        <h2>Student Attendance</h2>

        <p>
            Select one of your assigned courses and an attendance date
            to view and record student attendance.
        </p>

        <?php if ($success): ?>
            <div class="success">
                <?= e($success) ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <?php if (empty($assignedCourses)): ?>

            <div class="empty-message">
                No active courses have been assigned to your account.
                Please contact the administrator.
            </div>

        <?php else: ?>

            <form method="GET" class="filter-form">

                <div class="form-group">

                    <label for="course_id">Select Course</label>

                    <select name="course_id" id="course_id" required>

                        <option value="">-- Select Course --</option>

                        <?php foreach ($assignedCourses as $course): ?>

                            <option
                                value="<?= (int)$course['id'] ?>"
                                <?= (int)$selectedCourseId === (int)$course['id'] ? 'selected' : '' ?>
                            >
                                <?= e($course['course_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <div class="form-group">

                    <label for="attendance_date">Attendance Date</label>

                    <input
                        type="date"
                        name="attendance_date"
                        id="attendance_date"
                        value="<?= e($selectedDate) ?>"
                        max="<?= date('Y-m-d') ?>"
                        required
                    >

                </div>

                <button type="submit">
                    Load Students
                </button>

            </form>

        <?php endif; ?>

    </section>


    <?php if ($validCourse): ?>

        <section class="page-card">

            <h3>Class Attendance Register</h3>

            <p>
                Attendance Date:
                <strong><?= e($selectedDate) ?></strong>
            </p>

            <?php if (empty($students)): ?>

                <div class="empty-message">
                    No active students are enrolled in this course.
                </div>

            <?php else: ?>

                <form method="POST">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="course_id"
                        value="<?= (int)$selectedCourseId ?>"
                    >

                    <input
                        type="hidden"
                        name="attendance_date"
                        value="<?= e($selectedDate) ?>"
                    >

                    <div class="table-wrapper">

                        <table>

                            <thead>

                                <tr>
                                    <th>#</th>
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
                                                class="status-select"
                                                required
                                            >

                                                <?php
                                                $currentStatus = $student['attendance_status'] ?? 'Present';
                                                ?>

                                                <?php foreach (
                                                    ['Present', 'Absent', 'Late', 'Excused']
                                                    as $status
                                                ): ?>

                                                    <option
                                                        value="<?= e($status) ?>"
                                                        <?= $currentStatus === $status ? 'selected' : '' ?>
                                                    >
                                                        <?= e($status) ?>
                                                    </option>

                                                <?php endforeach; ?>

                                            </select>

                                        </td>

                                        <td>

                                            <input
                                                type="text"
                                                name="remarks[<?= (int)$student['student_id'] ?>]"
                                                class="remarks-input"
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

                    <button
                        type="submit"
                        class="save-button"
                        onclick="return confirm('Save attendance for this class and date?');"
                    >
                        Save Attendance
                    </button>

                </form>

            <?php endif; ?>

        </section>

    <?php endif; ?>

</main>


<footer class="dashboard-footer">

    &copy; <?= date('Y') ?> Xponent Global Technical Training College.
    All Rights Reserved.

</footer>

</body>
</html>
