
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$staffUserId = (int)($_SESSION['staff_user_id'] ?? 0);
$staffProfileId = (int)($_SESSION['staff_profile_id'] ?? 0);

if ($staffUserId <= 0 || $staffProfileId <= 0) {
    exit('Staff session not found. Please log in again.');
}

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';

// Load examinations belonging to actively assigned courses
$stmt = $pdo->prepare("
    SELECT
        ex.id,
        ex.exam_title,
        ex.academic_year,
        ex.semester,
        ex.exam_date,
        ex.max_marks,
        ex.pass_mark,
        ex.status,
        c.course_name
    FROM examinations ex
    INNER JOIN courses c
        ON c.id = ex.course_id
    INNER JOIN staff_course_assignments sca
        ON sca.course_id = ex.course_id
    WHERE sca.staff_id = ?
      AND sca.assignment_status = 'Active'
      AND ex.status != 'published'
    ORDER BY ex.exam_date DESC, ex.id DESC
");

$stmt->execute([$staffProfileId]);
$examinations = $stmt->fetchAll();

// Selected examination
$selectedExamId = filter_input(
    INPUT_GET,
    'exam_id',
    FILTER_VALIDATE_INT
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedExamId = filter_var(
        $_POST['exam_id'] ?? null,
        FILTER_VALIDATE_INT
    );
}

// Verify selected examination belongs to assigned course
$selectedExam = null;

if ($selectedExamId) {
    foreach ($examinations as $exam) {
        if ((int)$exam['id'] === (int)$selectedExamId) {
            $selectedExam = $exam;
            break;
        }
    }
}

if ($selectedExamId && !$selectedExam) {
    $error = 'The selected examination is unavailable, published, or not assigned to you.';
}

// Process marks submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $submittedToken)) {

        $error = 'Invalid security token. Please refresh the page and try again.';

    } else {

        $registrationId = filter_var(
            $_POST['registration_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $marksInput = trim($_POST['marks_obtained'] ?? '');

        if (!$registrationId) {

            $error = 'Invalid student examination registration.';

        } elseif ($marksInput === '' || !is_numeric($marksInput)) {

            $error = 'Please enter valid examination marks.';

        } else {

            $marks = (float)$marksInput;
            $maximumMarks = (float)$selectedExam['max_marks'];

            if ($marks < 0 || $marks > $maximumMarks) {

                $error = "Marks must be between 0 and {$maximumMarks}.";

            } else {

                try {

                    $pdo->beginTransaction();

                    // Verify student is registered for this examination
                    $stmt = $pdo->prepare("
                        SELECT id
                        FROM exam_registrations
                        WHERE id = ?
                          AND examination_id = ?
                          AND registration_status = 'registered'
                        LIMIT 1
                    ");

                    $stmt->execute([
                        $registrationId,
                        $selectedExamId
                    ]);

                    $registration = $stmt->fetch();

                    if (!$registration) {
                        throw new Exception(
                            'This student is not registered for the selected examination.'
                        );
                    }

                    // Convert marks into percentage
                    $percentage = ($marks / $maximumMarks) * 100;

                    // Get grade from existing college grading scale
                    $stmt = $pdo->prepare("
                        SELECT grade, grade_points, remarks
                        FROM exam_grade_scales
                        WHERE ? >= minimum_marks
                          AND ? <= maximum_marks
                        LIMIT 1
                    ");

                    $stmt->execute([
                        $percentage,
                        $percentage
                    ]);

                    $gradeData = $stmt->fetch();

                    if (!$gradeData) {
                        throw new Exception(
                            'No matching grade was found. Please contact the administrator to check the grading scale.'
                        );
                    }

                    // Save or update examination results
                    $stmt = $pdo->prepare("
                        INSERT INTO exam_results
                        (
                            registration_id,
                            marks_obtained,
                            grade,
                            grade_points,
                            remarks,
                            entered_by
                        )
                        VALUES (?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE
                            marks_obtained = VALUES(marks_obtained),
                            grade = VALUES(grade),
                            grade_points = VALUES(grade_points),
                            remarks = VALUES(remarks),
                            entered_by = VALUES(entered_by)
                    ");

                    $stmt->execute([
                        $registrationId,
                        $marks,
                        $gradeData['grade'],
                        $gradeData['grade_points'],
                        $gradeData['remarks'],
                        $staffUserId
                    ]);

                    $pdo->commit();

                    // Prevent duplicate submission on refresh
                    header(
                        'Location: examination_marks.php?exam_id=' .
                        (int)$selectedExamId . '&saved=1'
                    );
                    exit;

                } catch (Throwable $exception) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log(
                        'Staff examination marks error: ' .
                        $exception->getMessage()
                    );

                    $error = $exception instanceof PDOException
                        ? 'The marks could not be saved. Please check the database and try again.'
                        : $exception->getMessage();
                }
            }
        }
    }
}

// Success notification
if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $message = 'Student examination marks saved successfully.';
}

// Load registered students and existing results
$students = [];

if ($selectedExam) {

    $stmt = $pdo->prepare("
        SELECT
            er.id AS registration_id,
            er.registration_status,
            sp.admission_number,
            u.full_name,
            res.marks_obtained,
            res.grade,
            res.grade_points,
            res.remarks
        FROM exam_registrations er
        INNER JOIN student_profiles sp
            ON sp.id = er.student_id
        INNER JOIN users u
            ON u.id = sp.user_id
        LEFT JOIN exam_results res
            ON res.registration_id = er.id
        WHERE er.examination_id = ?
          AND er.registration_status = 'registered'
        ORDER BY u.full_name
    ");

    $stmt->execute([$selectedExamId]);
    $students = $stmt->fetchAll();
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Examination Marks | Xponent College</title>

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
    max-width: 1250px;
    margin: 30px auto;
    padding: 20px;
}

.card {
    background: white;
    padding: 25px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,.06);
    margin-bottom: 25px;
}

h2, h3 {
    color: #102c50;
}

label {
    display: block;
    font-weight: bold;
    margin-bottom: 8px;
    color: #102c50;
}

select, input {
    width: 100%;
    padding: 11px;
    border: 1px solid #ccc;
    border-radius: 5px;
    background: white;
}

.exam-form {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 15px;
    align-items: end;
}

button, .btn {
    background: #102c50;
    color: white;
    border: none;
    padding: 11px 17px;
    border-radius: 5px;
    cursor: pointer;
    font-weight: bold;
    text-decoration: none;
}

button:hover, .btn:hover {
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

.info-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 15px;
}

.info-item {
    background: #f8f9fa;
    padding: 15px;
    border-left: 4px solid #d6a52b;
    border-radius: 5px;
}

.info-item strong {
    display: block;
    color: #777;
    margin-bottom: 8px;
    font-size: 13px;
}

.info-item span {
    color: #102c50;
    font-weight: bold;
}

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th, td {
    padding: 13px;
    border-bottom: 1px solid #ddd;
    text-align: left;
}

th {
    background: #102c50;
    color: white;
}

tr:hover {
    background: #f8f9fa;
}

.mark-form {
    display: flex;
    align-items: center;
    gap: 8px;
}

.mark-form input {
    width: 100px;
}

.mark-form button {
    padding: 9px 12px;
    white-space: nowrap;
}

.grade {
    font-weight: bold;
    color: #16803c;
}

.no-grade {
    color: #999;
}

.empty {
    padding: 25px;
    text-align: center;
    background: #f8f9fa;
    border-radius: 5px;
    color: #777;
}

.note {
    color: #777;
    font-size: 13px;
    line-height: 1.6;
}

@media(max-width: 650px) {

    .header {
        padding: 18px;
    }

    .container {
        padding: 12px;
    }

    .exam-form {
        grid-template-columns: 1fr;
    }

    .mark-form {
        flex-wrap: wrap;
    }

}

</style>

</head>

<body>
    <?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div>
        <h2>XPONENT GLOBAL</h2>
        <p>Staff Examination Marks</p>
    </div>

    <div class="header-links">
        <a href="dashboard.php">Dashboard</a>
        <a href="my_courses.php">My Courses</a>
        <a href="attendance.php">Attendance</a>
        <a href="logout.php">Logout</a>
    </div>

</header>


<main class="container">

    <section class="card">

        <h2>Examination Marks Management</h2>

        <p>
            Select an examination belonging to one of your assigned
            courses to enter or update student marks.
        </p>

        <?php if ($message): ?>
            <div class="success">
                <?= e($message) ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <?php if (empty($examinations)): ?>

            <div class="empty">
                No unpublished examinations are currently available
                for your assigned courses.
            </div>

        <?php else: ?>

            <form method="GET" class="exam-form">

                <div>

                    <label for="exam_id">Select Examination</label>

                    <select name="exam_id" id="exam_id" required>

                        <option value="">-- Choose Examination --</option>

                        <?php foreach ($examinations as $exam): ?>

                            <option
                                value="<?= (int)$exam['id'] ?>"
                                <?= (int)$selectedExamId === (int)$exam['id'] ? 'selected' : '' ?>
                            >
                                <?= e($exam['course_name']) ?>
                                -
                                <?= e($exam['exam_title']) ?>
                                (<?= e($exam['academic_year']) ?>)
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <button type="submit">
                    Load Students
                </button>

            </form>

        <?php endif; ?>

    </section>


    <?php if ($selectedExam): ?>

        <section class="card">

            <h3>Examination Information</h3>

            <div class="info-grid">

                <div class="info-item">
                    <strong>Course</strong>
                    <span><?= e($selectedExam['course_name']) ?></span>
                </div>

                <div class="info-item">
                    <strong>Examination</strong>
                    <span><?= e($selectedExam['exam_title']) ?></span>
                </div>

                <div class="info-item">
                    <strong>Academic Year</strong>
                    <span><?= e($selectedExam['academic_year']) ?></span>
                </div>

                <div class="info-item">
                    <strong>Semester</strong>
                    <span><?= e($selectedExam['semester']) ?></span>
                </div>

                <div class="info-item">
                    <strong>Examination Date</strong>
                    <span><?= e($selectedExam['exam_date']) ?></span>
                </div>

                <div class="info-item">
                    <strong>Maximum Marks</strong>
                    <span><?= e($selectedExam['max_marks']) ?></span>
                </div>

            </div>

        </section>


        <section class="card">

            <h3>Registered Students and Examination Marks</h3>

            <?php if (empty($students)): ?>

                <div class="empty">
                    No students are registered for this examination.
                </div>

            <?php else: ?>

                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>
                                <th>#</th>
                                <th>Admission Number</th>
                                <th>Student Name</th>
                                <th>Marks</th>
                                <th>Grade</th>
                                <th>Grade Points</th>
                                <th>Remarks</th>
                                <th>Action</th>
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

                                        <form method="POST" class="mark-form">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($_SESSION['csrf_token']) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="exam_id"
                                                value="<?= (int)$selectedExamId ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="registration_id"
                                                value="<?= (int)$student['registration_id'] ?>"
                                            >

                                            <input
                                                type="number"
                                                name="marks_obtained"
                                                min="0"
                                                max="<?= e($selectedExam['max_marks']) ?>"
                                                step="0.01"
                                                required
                                                value="<?= $student['marks_obtained'] !== null
                                                    ? e($student['marks_obtained'])
                                                    : '' ?>"
                                                placeholder="Marks"
                                            >

                                    </td>

                                    <td class="grade">

                                        <?= $student['grade'] !== null
                                            ? e($student['grade'])
                                            : '<span class="no-grade">Not entered</span>' ?>

                                    </td>

                                    <td>

                                        <?= $student['grade_points'] !== null
                                            ? e($student['grade_points'])
                                            : '-' ?>

                                    </td>

                                    <td>

                                        <?= $student['remarks'] !== null
                                            ? e($student['remarks'])
                                            : '-' ?>

                                    </td>

                                    <td>

                                            <button type="submit">
                                                Save Marks
                                            </button>

                                        </form>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </section>

    <?php endif; ?>


    <section class="card">

        <h3>Grading Information</h3>

        <div class="info-grid">

            <div class="info-item">
                <strong>0–39%</strong>
                <span>FAIL</span>
            </div>

            <div class="info-item">
                <strong>40–59%</strong>
                <span>PASS</span>
            </div>

            <div class="info-item">
                <strong>60–69%</strong>
                <span>CREDIT</span>
            </div>

            <div class="info-item">
                <strong>70–100%</strong>
                <span>DISTINCTION</span>
            </div>

        </div>

        <p class="note">
            Grades are calculated automatically using the college's
            configured grading scale. Marks are converted into a
            percentage before the grade is assigned.
        </p>

    </section>

</main>


<footer style="text-align:center;padding:25px;color:#777;">

    &copy; <?= date('Y') ?> Xponent Global Technical Training College.
    All Rights Reserved.

</footer>

</body>
</html>
