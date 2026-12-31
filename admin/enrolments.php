
<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ==========================================
// SECURITY
// ==========================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$message = '';
$error = '';

// ==========================================
// DROPDOWN OPTIONS
// ==========================================

$currentYear = (int)date('Y');

$academicYears = [];

for ($year = $currentYear - 5; $year <= $currentYear + 5; $year++) {
    $academicYears[] = (string)$year;
}

$intakeMonths = [
    'January', 'February', 'March', 'April',
    'May', 'June', 'July', 'August',
    'September', 'October', 'November', 'December'
];

$semesters = [
    'Semester 1',
    'Semester 2',
    'Semester 3',
    'Term 1',
    'Term 2',
    'Term 3'
];

$statuses = [
    'active' => 'Active',
    'completed' => 'Completed',
    'deferred' => 'Deferred',
    'withdrawn' => 'Withdrawn'
];

// ==========================================
// HANDLE ENROLMENT UPDATES
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {

        $error = 'Invalid security token. Please refresh and try again.';

    } else {

        $enrolmentId = filter_var(
            $_POST['enrolment_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $academicYear = $_POST['academic_year'] ?? '';
        $intakeMonth = $_POST['intake_month'] ?? '';
        $semester = $_POST['semester'] ?? '';
        $status = $_POST['enrolment_status'] ?? '';

        if (
            !is_string($academicYear) ||
            !is_string($intakeMonth) ||
            !is_string($semester) ||
            !is_string($status)
        ) {

            $error = 'Invalid form information submitted.';

        } else {

            $academicYear = trim($academicYear);
            $intakeMonth = trim($intakeMonth);
            $semester = trim($semester);

            if (!$enrolmentId) {

                $error = 'Invalid enrolment selected.';

            } elseif (
                $academicYear === '' ||
                !in_array($academicYear, $academicYears, true)
            ) {

                $error = 'Please select a valid academic year.';

            } elseif (
                $intakeMonth !== '' &&
                !in_array($intakeMonth, $intakeMonths, true)
            ) {

                $error = 'Please select a valid intake month.';

            } elseif (
                $semester !== '' &&
                !in_array($semester, $semesters, true)
            ) {

                $error = 'Please select a valid semester or term.';

            } elseif (!array_key_exists($status, $statuses)) {

                $error = 'Invalid enrolment status.';

            } else {

                try {

                    $check = $pdo->prepare(
                        "SELECT id, student_id, course_id
                         FROM enrolments
                         WHERE id = ?
                         LIMIT 1"
                    );

                    $check->execute([$enrolmentId]);

                    $existing = $check->fetch(PDO::FETCH_ASSOC);

                    if (!$existing) {

                        $error = 'The selected enrolment was not found.';

                    } else {

                        $duplicate = $pdo->prepare(
                            "SELECT id
                             FROM enrolments
                             WHERE student_id = ?
                               AND course_id = ?
                               AND academic_year = ?
                               AND intake_month <=> ?
                               AND id != ?
                             LIMIT 1"
                        );

                        $duplicate->execute([
                            $existing['student_id'],
                            $existing['course_id'],
                            $academicYear,
                            $intakeMonth === '' ? null : $intakeMonth,
                            $enrolmentId
                        ]);

                        if ($duplicate->fetch()) {

                            $error = 'Another enrolment already exists for this student, course, academic year and intake.';

                        } else {

                            $update = $pdo->prepare(
                                "UPDATE enrolments
                                 SET academic_year = ?,
                                     intake_month = ?,
                                     semester = ?,
                                     enrolment_status = ?
                                 WHERE id = ?"
                            );

                            $update->execute([
                                $academicYear,
                                $intakeMonth === '' ? null : $intakeMonth,
                                $semester === '' ? null : $semester,
                                $status,
                                $enrolmentId
                            ]);

                            $message = 'Enrolment details updated successfully.';
                        }
                    }

                } catch (PDOException $exception) {

                    error_log(
                        'Enrolment update error: ' . $exception->getMessage()
                    );

                    $error = 'Unable to update the enrolment. Please try again.';
                }
            }
        }
    }
}

// ==========================================
// SEARCH ENROLMENTS
// ==========================================

$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT
        e.id AS enrolment_id,
        e.academic_year,
        e.intake_month,
        e.semester,
        e.enrolment_date,
        e.enrolment_status,

        sp.id AS student_id,
        sp.admission_number,

        u.full_name,
        u.email,
        u.phone,

        c.course_name

    FROM enrolments e

    INNER JOIN student_profiles sp
        ON e.student_id = sp.id

    INNER JOIN users u
        ON sp.user_id = u.id

    INNER JOIN courses c
        ON e.course_id = c.id
";

$params = [];

if ($search !== '') {

    $sql .= "
        WHERE u.full_name LIKE ?
           OR sp.admission_number LIKE ?
           OR c.course_name LIKE ?
    ";

    $term = '%' . $search . '%';

    $params = [
        $term,
        $term,
        $term
    ];
}

$sql .= " ORDER BY e.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$enrolments = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Enrolment Management | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        /* =====================================
           ENROLMENT MANAGEMENT
        ===================================== */

        .management-container {
            width: 100%;
            max-width: 1500px;
            margin: 35px auto;
            padding: 20px;
        }

        .management-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
            margin-bottom: 30px;
            padding: 10px 0 22px;
            border-bottom: 1px solid #e8ebef;
        }

        /* =====================================
           PREMIUM PAGE HEADING
        ===================================== */

        .page-heading {
            max-width: 750px;
        }

        .heading-label {
            display: inline-block;
            color: #b68b24;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2.5px;
            margin-bottom: 12px;
        }

        .page-heading h1 {
            color: #10243a;
            font-size: 32px;
            font-weight: 800;
            line-height: 1.25;
            margin: 0;
            letter-spacing: -0.7px;
        }

        .page-heading h1 span {
            color: #c99a24;
        }

        .heading-accent {
            width: 65px;
            height: 4px;
            background: linear-gradient(
                90deg,
                #c99a24,
                #e1b94f
            );
            border-radius: 10px;
            margin: 15px 0;
        }

        .page-heading p {
            color: #667085;
            font-size: 14px;
            line-height: 1.8;
            margin: 0;
            max-width: 650px;
        }

        /* =====================================
           HEADER ACTIONS
        ===================================== */

        .header-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .back-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 12px 20px;
            background: #10243a;
            color: #fff;
            text-decoration: none;
            border-radius: 7px;
            font-weight: 600;
            font-size: 13px;
            transition: 0.2s ease;
            box-shadow: 0 3px 8px rgba(16,36,58,0.12);
        }

        .back-button:hover {
            background: #1b3b5c;
            transform: translateY(-2px);
            box-shadow: 0 5px 12px rgba(16,36,58,0.18);
        }

        /* =====================================
           INFORMATION PANEL
        ===================================== */

        .info-panel {
            background: #fff9e9;
            border-left: 4px solid #c99a24;
            padding: 16px 20px;
            border-radius: 7px;
            margin-bottom: 22px;
            color: #5e4a1c;
            line-height: 1.7;
            font-size: 13px;
        }

        .info-panel strong {
            color: #10243a;
        }

        /* =====================================
           ALERTS
        ===================================== */

        .alert {
            padding: 14px 18px;
            margin: 15px 0;
            border-radius: 7px;
            font-weight: 500;
            font-size: 14px;
        }

        .success {
            background: #e4f5e9;
            color: #17652d;
            border: 1px solid #b8e1c3;
        }

        .error {
            background: #fde8e8;
            color: #a32020;
            border: 1px solid #f3c3c3;
        }

        /* =====================================
           SEARCH
        ===================================== */

        .search-panel {
            background: #fff;
            padding: 20px;
            border-radius: 9px;
            margin-bottom: 22px;
            box-shadow: 0 3px 14px rgba(0,0,0,0.05);
            border: 1px solid #edf0f3;
        }

        .search-form {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .search-form input {
            flex: 1;
            min-width: 230px;
            padding: 13px 15px;
            border: 1px solid #d5dbe3;
            border-radius: 7px;
            font-size: 14px;
            outline: none;
            transition: 0.2s ease;
        }

        .search-form input:focus {
            border-color: #c99a24;
            box-shadow: 0 0 0 3px rgba(201,154,36,0.12);
        }

        .search-button {
            padding: 12px 22px;
            background: #10243a;
            color: #fff;
            border: none;
            border-radius: 7px;
            cursor: pointer;
            font-weight: 600;
            transition: 0.2s ease;
        }

        .search-button:hover {
            background: #1b3b5c;
        }

        .clear-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 12px 18px;
            background: #edf0f4;
            color: #344054;
            border-radius: 7px;
            text-decoration: none;
            font-weight: 600;
            font-size: 13px;
            transition: 0.2s ease;
        }

        .clear-button:hover {
            background: #dfe4eb;
        }

        /* =====================================
           TABLE
        ===================================== */

        .table-wrapper {
            overflow-x: auto;
            background: #fff;
            border-radius: 10px;
            box-shadow: 0 3px 15px rgba(0,0,0,0.07);
            border: 1px solid #edf0f3;
        }

        .enrolments-table {
            width: 100%;
            min-width: 1150px;
            border-collapse: collapse;
        }

        .enrolments-table th {
            background: #10243a;
            color: #fff;
            padding: 16px 13px;
            text-align: left;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
            letter-spacing: 0.3px;
        }

        .enrolments-table td {
            padding: 15px 12px;
            border-bottom: 1px solid #edf0f3;
            vertical-align: middle;
        }

        .enrolments-table tbody tr {
            transition: background 0.2s ease;
        }

        .enrolments-table tbody tr:hover {
            background: #fcfaf4;
        }

        .student-details strong {
            display: block;
            color: #10243a;
            margin-bottom: 5px;
            font-size: 14px;
        }

        .student-details small {
            display: block;
            color: #667085;
            margin-top: 4px;
            font-size: 12px;
        }

        .course-name {
            color: #344054;
            font-weight: 600;
            line-height: 1.5;
            font-size: 13px;
        }

        /* =====================================
           DROPDOWN CONTROLS
        ===================================== */

        .enrolment-select {
            width: 100%;
            min-width: 135px;
            padding: 11px 30px 11px 10px;
            border: 1px solid #d5dbe3;
            border-radius: 6px;
            background: #fff;
            color: #344054;
            font-size: 13px;
            cursor: pointer;
            outline: none;
            transition: 0.2s ease;
        }

        .enrolment-select:focus {
            border-color: #c99a24;
            box-shadow: 0 0 0 3px rgba(201,154,36,0.13);
        }

        .enrolment-select:hover {
            border-color: #b68b24;
        }

        .status-select {
            font-weight: 600;
        }

        /* =====================================
           SAVE BUTTON
        ===================================== */

        .save-button {
            background: #c99a24;
            color: #10243a;
            border: none;
            padding: 11px 15px;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 700;
            font-size: 13px;
            white-space: nowrap;
            transition: 0.2s ease;
        }

        .save-button:hover {
            background: #e1b94f;
            transform: translateY(-1px);
        }

        .save-button:focus-visible,
        .search-button:focus-visible,
        .back-button:focus-visible,
        .clear-button:focus-visible {
            outline: 3px solid #e1b94f;
            outline-offset: 3px;
        }

        /* =====================================
           EMPTY STATE
        ===================================== */

        .empty-message {
            padding: 45px 20px !important;
            text-align: center;
            color: #667085;
        }

        .empty-message strong {
            display: block;
            color: #10243a;
            font-size: 16px;
            margin-bottom: 7px;
        }

        /* =====================================
           FOOTER INFORMATION
        ===================================== */

        .records-summary {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            padding: 17px 5px;
            color: #667085;
            font-size: 13px;
        }

        .records-summary strong {
            color: #10243a;
        }

        /* =====================================
           RESPONSIVENESS
        ===================================== */

        @media (max-width: 768px) {

            .management-container {
                padding: 14px;
                margin: 20px auto;
            }

            .management-header {
                align-items: flex-start;
                padding-bottom: 18px;
            }

            .page-heading h1 {
                font-size: 25px;
            }

            .page-heading p {
                font-size: 13px;
            }

            .heading-label {
                font-size: 10px;
            }

            .header-actions {
                width: 100%;
            }

            .back-button {
                width: 100%;
            }

            .search-form {
                flex-direction: column;
            }

            .search-form input {
                width: 100%;
                min-width: 0;
            }

            .search-button,
            .clear-button {
                text-align: center;
                width: 100%;
            }

            .info-panel {
                font-size: 13px;
            }

        }

        @media (max-width: 480px) {

            .page-heading h1 {
                font-size: 22px;
            }

            .management-container {
                padding: 12px;
            }

            .search-panel {
                padding: 14px;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="management-container">

    <!-- =====================================
         PREMIUM PAGE HEADER
    ====================================== -->

    <div class="management-header">

        <div class="page-heading">

            <span class="heading-label">
                ACADEMIC ADMINISTRATION
            </span>

            <h1>
                Student <span>Enrolment</span> Management
            </h1>

            <div class="heading-accent"></div>

            <p>
                Manage student registrations, academic years, intake periods,
                semesters and enrolment progress from one central location.
            </p>

        </div>

        <div class="header-actions">

            <a href="dashboard.php" class="back-button">
                &larr; Back to Dashboard
            </a>

        </div>

    </div>

    <!-- =====================================
         INFORMATION
    ====================================== -->

    <div class="info-panel">

        <strong>Enrolment management:</strong>

        Select the appropriate academic year, intake month,
        semester or term, and enrolment status from the dropdown
        menus. Click <strong>Save Changes</strong> to update a record.

    </div>

    <!-- =====================================
         ALERTS
    ====================================== -->

    <?php if ($message): ?>

        <div class="alert success">
            &#10003; <?= e($message) ?>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="alert error">
            &#9888; <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- =====================================
         SEARCH
    ====================================== -->

    <div class="search-panel">

        <form method="GET" class="search-form">

            <input
                type="text"
                name="search"
                placeholder="Search by student name, admission number or course..."
                value="<?= e($search) ?>"
            >

            <button type="submit" class="search-button">
                Search Enrolments
            </button>

            <a href="enrolments.php" class="clear-button">
                Clear Search
            </a>

        </form>

    </div>

    <!-- =====================================
         ENROLMENT TABLE
    ====================================== -->

    <div class="table-wrapper">

        <table class="enrolments-table">

            <thead>

                <tr>
                    <th>Student Details</th>
                    <th>Course</th>
                    <th>Academic Year</th>
                    <th>Intake Month</th>
                    <th>Semester / Term</th>
                    <th>Enrolment Status</th>
                    <th>Action</th>
                </tr>

            </thead>

            <tbody>

            <?php if (empty($enrolments)): ?>

                <tr>

                    <td colspan="7" class="empty-message">

                        <strong>No enrolment records found.</strong>

                        Try searching using another student name,
                        admission number or course.

                    </td>

                </tr>

            <?php else: ?>

                <?php foreach ($enrolments as $enrolment): ?>

                    <?php

                    $formId = 'enrolment-form-' . (int)$enrolment['enrolment_id'];

                    $savedYear = (string)$enrolment['academic_year'];

                    $rowAcademicYears = $academicYears;

                    if (
                        $savedYear !== '' &&
                        !in_array($savedYear, $rowAcademicYears, true)
                    ) {
                        $rowAcademicYears[] = $savedYear;
                        sort($rowAcademicYears);
                    }

                    $savedMonth = (string)($enrolment['intake_month'] ?? '');

                    $savedSemester = (string)($enrolment['semester'] ?? '');

                    ?>

                    <tr>

                        <!-- STUDENT DETAILS -->

                        <td class="student-details">

                            <strong>
                                <?= e($enrolment['full_name']) ?>
                            </strong>

                            <small>
                                Admission No:
                                <?= e($enrolment['admission_number']) ?>
                            </small>

                            <small>
                                <?= e($enrolment['email']) ?>
                            </small>

                            <form
                                id="<?= e($formId) ?>"
                                method="POST"
                                action="enrolments.php<?= $search !== '' ? '?search=' . urlencode($search) : '' ?>"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= e($_SESSION['csrf_token']) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="enrolment_id"
                                    value="<?= (int)$enrolment['enrolment_id'] ?>"
                                >

                            </form>

                        </td>

                        <!-- COURSE -->

                        <td class="course-name">
                            <?= e($enrolment['course_name']) ?>
                        </td>

                        <!-- ACADEMIC YEAR -->

                        <td>

                            <select
                                class="enrolment-select"
                                name="academic_year"
                                form="<?= e($formId) ?>"
                                required
                            >

                                <?php foreach ($rowAcademicYears as $year): ?>

                                    <option
                                        value="<?= e($year) ?>"
                                        <?= $savedYear === $year ? 'selected' : '' ?>
                                    >
                                        <?= e($year) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </td>

                        <!-- INTAKE MONTH -->

                        <td>

                            <select
                                class="enrolment-select"
                                name="intake_month"
                                form="<?= e($formId) ?>"
                            >

                                <option value="">
                                    Select Month
                                </option>

                                <?php foreach ($intakeMonths as $month): ?>

                                    <option
                                        value="<?= e($month) ?>"
                                        <?= $savedMonth === $month ? 'selected' : '' ?>
                                    >
                                        <?= e($month) ?>
                                    </option>

                                <?php endforeach; ?>

                                <?php if (
                                    $savedMonth !== '' &&
                                    !in_array($savedMonth, $intakeMonths, true)
                                ): ?>

                                    <option
                                        value="<?= e($savedMonth) ?>"
                                        selected
                                    >
                                        <?= e($savedMonth) ?> (Existing)
                                    </option>

                                <?php endif; ?>

                            </select>

                        </td>

                        <!-- SEMESTER / TERM -->

                        <td>

                            <select
                                class="enrolment-select"
                                name="semester"
                                form="<?= e($formId) ?>"
                            >

                                <option value="">
                                    Select Semester / Term
                                </option>

                                <?php foreach ($semesters as $item): ?>

                                    <option
                                        value="<?= e($item) ?>"
                                        <?= $savedSemester === $item ? 'selected' : '' ?>
                                    >
                                        <?= e($item) ?>
                                    </option>

                                <?php endforeach; ?>

                                <?php if (
                                    $savedSemester !== '' &&
                                    !in_array($savedSemester, $semesters, true)
                                ): ?>

                                    <option
                                        value="<?= e($savedSemester) ?>"
                                        selected
                                    >
                                        <?= e($savedSemester) ?> (Existing)
                                    </option>

                                <?php endif; ?>

                            </select>

                        </td>

                        <!-- ENROLMENT STATUS -->

                        <td>

                            <select
                                class="enrolment-select status-select"
                                name="enrolment_status"
                                form="<?= e($formId) ?>"
                                required
                            >

                                <?php foreach ($statuses as $value => $label): ?>

                                    <option
                                        value="<?= e($value) ?>"
                                        <?= $enrolment['enrolment_status'] === $value ? 'selected' : '' ?>
                                    >
                                        <?= e($label) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </td>

                        <!-- SAVE CHANGES -->

                        <td>

                            <button
                                type="submit"
                                form="<?= e($formId) ?>"
                                class="save-button"
                            >
                                Save Changes
                            </button>

                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

    <!-- =====================================
         RECORD SUMMARY
    ====================================== -->

    <div class="records-summary">

        <span>
            Total enrolment records:
            <strong><?= count($enrolments) ?></strong>
        </span>

        <span>
            Xponent Global Technical Training College
        </span>

    </div>

</div>

</body>

</html>
