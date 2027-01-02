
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

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >

    <style>

        /* ==========================================
           GLOBAL PAGE STYLING
        ========================================== */

        * {
            box-sizing: border-box;
        }

        body {
            background: #f4f6f9;
            color: #344054;
            font-family: Arial, Helvetica, sans-serif;
        }

        .management-container {
            width: 100%;
            max-width: 1550px;
            margin: 35px auto;
            padding: 25px;
        }

        /* ==========================================
           PAGE HEADER
        ========================================== */

        .management-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 25px;

            padding: 10px 0 28px;
            margin-bottom: 25px;

            border-bottom: 1px solid #e5e9ef;
        }

        .page-heading {
            max-width: 760px;
        }

        .heading-label {
            display: inline-flex;
            align-items: center;
            gap: 8px;

            color: #b68b24;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2.3px;

            margin-bottom: 13px;
        }

        .heading-label::before {
            content: "";
            width: 23px;
            height: 2px;
            background: #c99a24;
        }

        .page-heading h1 {
            color: #10243a;
            font-size: 34px;
            font-weight: 800;
            line-height: 1.25;

            margin: 0;
            letter-spacing: -0.8px;
        }

        .page-heading h1 span {
            color: #c99a24;
        }

        .heading-accent {
            width: 68px;
            height: 4px;

            background: linear-gradient(
                90deg,
                #c99a24,
                #e1b94f
            );

            border-radius: 10px;
            margin: 16px 0;
        }

        .page-heading p {
            color: #667085;
            font-size: 14px;
            line-height: 1.8;

            margin: 0;
            max-width: 670px;
        }

        /* ==========================================
           BACK BUTTON
        ========================================== */

        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .back-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;

            padding: 13px 21px;

            background: #10243a;
            color: #fff;

            text-decoration: none;
            border-radius: 8px;

            font-weight: 600;
            font-size: 13px;

            border: 1px solid #10243a;

            transition: all 0.25s ease;
            box-shadow: 0 4px 10px rgba(16, 36, 58, 0.12);
        }

        .back-button:hover {
            background: #1b3b5c;
            border-color: #1b3b5c;
            color: #fff;
            transform: translateY(-2px);
        }

        /* ==========================================
           INFORMATION PANEL
        ========================================== */

        .info-panel {
            display: flex;
            align-items: flex-start;
            gap: 14px;

            background: #fffaf0;

            border: 1px solid #f0e2bc;
            border-left: 4px solid #c99a24;

            padding: 17px 20px;
            border-radius: 9px;

            margin-bottom: 24px;

            color: #6b5728;
            line-height: 1.7;
            font-size: 13px;
        }

        .info-icon {
            flex-shrink: 0;

            display: flex;
            align-items: center;
            justify-content: center;

            width: 34px;
            height: 34px;

            background: #f5e8c5;
            color: #987018;

            border-radius: 50%;
            font-size: 15px;
        }

        .info-panel strong {
            color: #10243a;
        }

        /* ==========================================
           ALERT MESSAGES
        ========================================== */

        .alert {
            display: flex;
            align-items: center;
            gap: 12px;

            padding: 15px 18px;
            margin: 18px 0;

            border-radius: 8px;
            font-size: 14px;
            font-weight: 500;

            animation: fadeIn 0.3s ease;
        }

        .success {
            background: #eaf7ee;
            color: #17652d;
            border: 1px solid #bce2c6;
        }

        .error {
            background: #fff0f0;
            color: #a32020;
            border: 1px solid #f2c6c6;
        }

        .alert i {
            font-size: 17px;
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(-5px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* ==========================================
           SEARCH PANEL
        ========================================== */

        .search-panel {
            background: #fff;

            padding: 22px;
            border-radius: 11px;

            margin-bottom: 23px;

            border: 1px solid #e9edf2;

            box-shadow: 0 3px 15px rgba(16, 36, 58, 0.035);
        }

        .search-heading {
            display: flex;
            align-items: center;
            gap: 9px;

            color: #10243a;
            font-size: 14px;
            font-weight: 700;

            margin-bottom: 15px;
        }

        .search-heading i {
            color: #c99a24;
        }

        .search-form {
            display: flex;
            align-items: center;
            gap: 11px;
            flex-wrap: wrap;
        }

        .search-input-wrapper {
            position: relative;
            flex: 1;
            min-width: 250px;
        }

        .search-input-wrapper i {
            position: absolute;
            left: 15px;
            top: 50%;

            transform: translateY(-50%);

            color: #98a2b3;
            font-size: 14px;
            pointer-events: none;
        }

        .search-form input {
            width: 100%;

            padding: 14px 15px 14px 43px;

            border: 1px solid #dce2e9;
            border-radius: 8px;

            background: #fff;
            color: #344054;

            font-size: 13px;

            outline: none;
            transition: all 0.2s ease;
        }

        .search-form input::placeholder {
            color: #98a2b3;
        }

        .search-form input:focus {
            border-color: #c99a24;
            box-shadow: 0 0 0 3px rgba(201, 154, 36, 0.12);
        }

        .search-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;

            padding: 14px 23px;

            background: #10243a;
            color: #fff;

            border: 1px solid #10243a;
            border-radius: 8px;

            cursor: pointer;

            font-weight: 600;
            font-size: 13px;

            transition: all 0.25s ease;
        }

        .search-button:hover {
            background: #1b3b5c;
            border-color: #1b3b5c;
            transform: translateY(-1px);
        }

        .clear-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;

            padding: 14px 19px;

            background: #f1f3f6;
            color: #475467;

            border: 1px solid #e5e9ef;
            border-radius: 8px;

            text-decoration: none;

            font-weight: 600;
            font-size: 13px;

            transition: all 0.2s ease;
        }

        .clear-button:hover {
            background: #e5e9ef;
            color: #10243a;
        }

        /* ==========================================
           TABLE CONTAINER
        ========================================== */

        .table-section {
            background: #fff;

            border: 1px solid #e9edf2;
            border-radius: 11px;

            overflow: hidden;

            box-shadow: 0 4px 17px rgba(16, 36, 58, 0.045);
        }

        .table-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;

            padding: 19px 22px;

            border-bottom: 1px solid #edf0f3;
            background: #fff;
        }

        .table-heading h2 {
            display: flex;
            align-items: center;
            gap: 10px;

            margin: 0;

            color: #10243a;
            font-size: 16px;
            font-weight: 750;
        }

        .table-heading h2 i {
            color: #c99a24;
        }

        .table-heading small {
            color: #98a2b3;
            font-size: 12px;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        .enrolments-table {
            width: 100%;
            min-width: 1150px;

            border-collapse: separate;
            border-spacing: 0;
        }

        /* ==========================================
           TABLE HEADER
        ========================================== */

        .enrolments-table thead th {
            background: #10243a;
            color: #fff;

            padding: 17px 14px;

            text-align: left;

            font-size: 11px;
            font-weight: 700;

            text-transform: uppercase;
            letter-spacing: 0.55px;

            white-space: nowrap;
        }

        .enrolments-table thead th:first-child {
            padding-left: 22px;
        }

        /* ==========================================
           TABLE BODY
        ========================================== */

        .enrolments-table tbody td {
            padding: 17px 14px;

            border-bottom: 1px solid #edf0f3;

            vertical-align: middle;

            background: #fff;
        }

        .enrolments-table tbody tr:last-child td {
            border-bottom: none;
        }

        .enrolments-table tbody tr {
            transition: background 0.2s ease;
        }

        .enrolments-table tbody tr:hover td {
            background: #fdfbf6;
        }

        .enrolments-table tbody td:first-child {
            padding-left: 22px;
        }

        /* ==========================================
           STUDENT DETAILS
        ========================================== */

        .student-details strong {
            display: block;

            color: #10243a;

            margin-bottom: 7px;

            font-size: 13px;
            font-weight: 700;
        }

        .student-details small {
            display: block;

            color: #7b8493;

            margin-top: 5px;

            font-size: 11px;
            line-height: 1.5;
        }

        .student-details small:first-of-type {
            color: #a47c1e;
            font-weight: 600;
        }

        /* ==========================================
           COURSE NAME
        ========================================== */

        .course-name {
            color: #344054;

            font-weight: 600;

            line-height: 1.6;
            font-size: 12px;

            min-width: 160px;
        }

        /* ==========================================
           DROPDOWN CONTROLS
        ========================================== */

        .enrolment-select {
            width: 100%;
            min-width: 135px;

            padding: 11px 30px 11px 11px;

            border: 1px solid #dce2e9;
            border-radius: 7px;

            background-color: #fff;
            color: #344054;

            font-family: inherit;
            font-size: 12px;
            font-weight: 500;

            cursor: pointer;
            outline: none;

            transition: all 0.2s ease;
        }

        .enrolment-select:hover {
            border-color: #c99a24;
        }

        .enrolment-select:focus {
            border-color: #c99a24;
            box-shadow: 0 0 0 3px rgba(201, 154, 36, 0.12);
        }

        .status-select {
            font-weight: 700;
        }

        /* ==========================================
           SAVE BUTTON
        ========================================== */

        .save-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;

            background: linear-gradient(
                135deg,
                #c99a24,
                #e1b94f
            );

            color: #10243a;

            border: 1px solid #c99a24;

            padding: 11px 16px;

            border-radius: 7px;

            cursor: pointer;

            font-weight: 750;
            font-size: 12px;

            white-space: nowrap;

            transition: all 0.25s ease;

            box-shadow: 0 3px 7px rgba(201, 154, 36, 0.15);
        }

        .save-button:hover {
            background: linear-gradient(
                135deg,
                #e1b94f,
                #edce77
            );

            border-color: #e1b94f;

            transform: translateY(-2px);

            box-shadow: 0 5px 12px rgba(201, 154, 36, 0.22);
        }

        .save-button:active {
            transform: translateY(0);
        }

        /* ==========================================
           EMPTY STATE
        ========================================== */

        .empty-message {
            padding: 60px 20px !important;
            text-align: center;

            color: #7b8493;
            font-size: 13px;
        }

        .empty-message strong {
            display: block;

            color: #10243a;

            font-size: 16px;
            margin-bottom: 9px;
        }

        .empty-icon {
            display: flex;
            align-items: center;
            justify-content: center;

            width: 55px;
            height: 55px;

            margin: 0 auto 15px;

            background: #f4f6f9;
            color: #a47c1e;

            border-radius: 50%;

            font-size: 22px;
        }

        /* ==========================================
           TABLE FOOTER
        ========================================== */

        .records-summary {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;

            padding: 17px 22px;

            background: #fff;

            border-top: 1px solid #edf0f3;

            color: #7b8493;
            font-size: 12px;
        }

        .records-summary strong {
            color: #10243a;
            font-weight: 750;
        }

        .records-summary i {
            color: #c99a24;
            margin-right: 6px;
        }

        /* ==========================================
           FOCUS ACCESSIBILITY
        ========================================== */

        .save-button:focus-visible,
        .search-button:focus-visible,
        .back-button:focus-visible,
        .clear-button:focus-visible {
            outline: 3px solid #e1b94f;
            outline-offset: 3px;
        }

        /* ==========================================
           SCROLLBAR
        ========================================== */

        .table-wrapper::-webkit-scrollbar {
            height: 8px;
        }

        .table-wrapper::-webkit-scrollbar-track {
            background: #f1f3f6;
        }

        .table-wrapper::-webkit-scrollbar-thumb {
            background: #c5ccd5;
            border-radius: 10px;
        }

        .table-wrapper::-webkit-scrollbar-thumb:hover {
            background: #aab3bf;
        }

        /* ==========================================
           RESPONSIVE DESIGN
        ========================================== */

        @media (max-width: 900px) {

            .management-container {
                padding: 18px;
            }

            .management-header {
                align-items: flex-start;
            }

            .page-heading h1 {
                font-size: 29px;
            }

        }

        @media (max-width: 768px) {

            .management-container {
                padding: 14px;
                margin: 20px auto;
            }

            .management-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 20px;

                padding-bottom: 20px;
            }

            .page-heading h1 {
                font-size: 26px;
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

            .info-panel {
                padding: 14px;
                font-size: 12px;
            }

            .search-panel {
                padding: 17px;
            }

            .search-form {
                flex-direction: column;
                align-items: stretch;
            }

            .search-input-wrapper {
                width: 100%;
                min-width: 0;
            }

            .search-button,
            .clear-button {
                width: 100%;
            }

            .table-heading {
                padding: 16px;
            }

            .records-summary {
                padding: 15px;
            }

        }

        @media (max-width: 480px) {

            .management-container {
                padding: 12px;
                margin: 15px auto;
            }

            .page-heading h1 {
                font-size: 23px;
            }

            .page-heading p {
                font-size: 12px;
                line-height: 1.7;
            }

            .heading-accent {
                margin: 12px 0;
            }

            .info-panel {
                gap: 10px;
                font-size: 12px;
            }

            .info-icon {
                width: 30px;
                height: 30px;
            }

            .search-panel {
                padding: 14px;
            }

            .table-heading h2 {
                font-size: 14px;
            }

            .records-summary {
                flex-direction: column;
                align-items: flex-start;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="management-container">

    <!-- =====================================
         PAGE HEADER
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
                <i class="fas fa-arrow-left"></i>
                Back to Dashboard
            </a>

        </div>

    </div>

    <!-- =====================================
         INFORMATION PANEL
    ====================================== -->

    <div class="info-panel">

        <div class="info-icon">
            <i class="fas fa-info"></i>
        </div>

        <div>
            <strong>Enrolment management:</strong>

            Select the appropriate academic year, intake month,
            semester or term, and enrolment status from the dropdown
            menus. Click <strong>Save Changes</strong> to update a record.
        </div>

    </div>

    <!-- =====================================
         ALERTS
    ====================================== -->

    <?php if ($message): ?>

        <div class="alert success">
            <i class="fas fa-circle-check"></i>
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="alert error">
            <i class="fas fa-triangle-exclamation"></i>
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- =====================================
         SEARCH PANEL
    ====================================== -->

    <div class="search-panel">

        <div class="search-heading">
            <i class="fas fa-magnifying-glass"></i>
            Find Student Enrolments
        </div>

        <form method="GET" class="search-form">

            <div class="search-input-wrapper">

                <i class="fas fa-search"></i>

                <input
                    type="text"
                    name="search"
                    placeholder="Search by student name, admission number or course..."
                    value="<?= e($search) ?>"
                >

            </div>

            <button type="submit" class="search-button">
                <i class="fas fa-search"></i>
                Search Enrolments
            </button>

            <a href="enrolments.php" class="clear-button">
                <i class="fas fa-rotate-left"></i>
                Clear Search
            </a>

        </form>

    </div>

    <!-- =====================================
         ENROLMENT TABLE SECTION
    ====================================== -->

    <div class="table-section">

        <div class="table-heading">

            <h2>
                <i class="fas fa-graduation-cap"></i>
                Student Enrolment Records
            </h2>

            <small>
                Manage academic registration information
            </small>

        </div>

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

                            <div class="empty-icon">
                                <i class="fas fa-folder-open"></i>
                            </div>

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
                                    <i class="fas fa-floppy-disk"></i>
                                    Save Changes
                                </button>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

        <!-- TABLE FOOTER -->

        <div class="records-summary">

            <span>
                <i class="fas fa-database"></i>
                Total enrolment records:
                <strong><?= count($enrolments) ?></strong>
            </span>

            <span>
                <i class="fas fa-building-columns"></i>
                Xponent Global Technical Training College
            </span>

        </div>

    </div>

</div>

</body>

</html>
