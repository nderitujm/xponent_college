<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ==========================================
// CSRF SECURITY
// ==========================================

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$message = '';
$messageType = '';

// ==========================================
// CURRENT ACADEMIC YEAR FROM ENROLMENTS
// ==========================================

$currentYear = null;

$academicYearStmt = $pdo->query("
    SELECT academic_year
    FROM enrolments
    WHERE enrolment_status = 'active'
      AND academic_year IS NOT NULL
      AND academic_year != ''
    ORDER BY
        enrolment_date DESC,
        id DESC
    LIMIT 1
");

$enrolmentYear = $academicYearStmt->fetchColumn();

if ($enrolmentYear !== false && $enrolmentYear !== null) {
    $currentYear = (string)$enrolmentYear;
}

// ==========================================
// SEMESTER / TERM DISPLAY FUNCTION
// ==========================================

function semesterDisplayName($semester, $year)
{
    $semester = trim((string)$semester);

    if ($semester === '') {
        return 'Not specified';
    }

    if ($year !== null && $year !== '') {
        return $semester . ' – ' . $year;
    }

    return $semester;
}

// ==========================================
// EDIT MODE
// ==========================================

$editUnit = null;

if (isset($_GET['edit']) && ctype_digit($_GET['edit'])) {

    $stmt = $pdo->prepare("
        SELECT *
        FROM course_units
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->execute([(int)$_GET['edit']]);

    $editUnit = $stmt->fetch(PDO::FETCH_ASSOC);
}

// ==========================================
// HANDLE FORM SUBMISSIONS
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        empty($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die('Invalid request. Please refresh the page and try again.');
    }

    $action = $_POST['action'] ?? '';

    try {

        // ======================================
        // ADD OR UPDATE COURSE UNIT
        // ======================================

        if ($action === 'save') {

            $unitId = (int)($_POST['unit_id'] ?? 0);
            $courseId = (int)($_POST['course_id'] ?? 0);
            $unitCode = trim($_POST['unit_code'] ?? '');
            $unitName = trim($_POST['unit_name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $semester = trim($_POST['semester'] ?? '');

            if (
                $courseId <= 0 ||
                $unitCode === '' ||
                $unitName === ''
            ) {
                throw new Exception(
                    'Please select a course and enter the unit code and name.'
                );
            }

            // Verify course exists and is active
            $courseCheck = $pdo->prepare("
                SELECT id
                FROM courses
                WHERE id = ?
                  AND course_status = 'active'
                LIMIT 1
            ");

            $courseCheck->execute([$courseId]);

            if (!$courseCheck->fetchColumn()) {
                throw new Exception('Selected course is unavailable.');
            }

            // Validate semester / term
            $allowedSemesters = [
                'Semester 1',
                'Semester 2',
                'Semester 3',
                'Term 1',
                'Term 2',
                'Term 3'
            ];

            if (
                $semester !== '' &&
                !in_array($semester, $allowedSemesters, true)
            ) {
                throw new Exception('Invalid semester or term selected.');
            }

            if ($unitId > 0) {

                $stmt = $pdo->prepare("
                    UPDATE course_units
                    SET
                        course_id = ?,
                        unit_code = ?,
                        unit_name = ?,
                        description = ?,
                        semester = ?
                    WHERE id = ?
                ");

                $stmt->execute([
                    $courseId,
                    $unitCode,
                    $unitName,
                    $description ?: null,
                    $semester ?: null,
                    $unitId
                ]);

                $_SESSION['course_unit_message'] =
                    'Course unit updated successfully.';

            } else {

                $stmt = $pdo->prepare("
                    INSERT INTO course_units
                    (
                        course_id,
                        unit_code,
                        unit_name,
                        description,
                        semester
                    )
                    VALUES (?, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $courseId,
                    $unitCode,
                    $unitName,
                    $description ?: null,
                    $semester ?: null
                ]);

                $_SESSION['course_unit_message'] =
                    'Course unit added successfully.';
            }

            header('Location: course_units.php');
            exit;
        }

        // ======================================
        // ACTIVATE OR DEACTIVATE UNIT
        // ======================================

        if ($action === 'toggle_status') {

            $unitId = (int)($_POST['unit_id'] ?? 0);

            if ($unitId <= 0) {
                throw new Exception('Invalid course unit selected.');
            }

            $stmt = $pdo->prepare("
                UPDATE course_units
                SET unit_status =
                    CASE
                        WHEN unit_status = 'Active' THEN 'Inactive'
                        ELSE 'Active'
                    END
                WHERE id = ?
            ");

            $stmt->execute([$unitId]);

            $_SESSION['course_unit_message'] =
                'Course unit status updated successfully.';

            header('Location: course_units.php');
            exit;
        }

    } catch (PDOException $ex) {

        if ($ex->getCode() === '23000') {
            $message = 'This unit code already exists under the selected course.';
        } else {
            $message = 'A database error occurred while processing your request.';
        }

        $messageType = 'error';

    } catch (Exception $ex) {

        $message = $ex->getMessage();
        $messageType = 'error';
    }
}

// ==========================================
// RETRIEVE REDIRECT MESSAGE
// ==========================================

if (!empty($_SESSION['course_unit_message'])) {

    $message = $_SESSION['course_unit_message'];
    $messageType = 'success';

    unset($_SESSION['course_unit_message']);
}

// ==========================================
// RETRIEVE ACTIVE COURSES
// ==========================================

$courses = $pdo->query("
    SELECT id, course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// ==========================================
// FILTERS
// ==========================================

$search = trim($_GET['search'] ?? '');
$filterCourse = (int)($_GET['course'] ?? 0);
$filterStatus = $_GET['status'] ?? '';

// ==========================================
// SEMESTER / TERM GROUPS
// ==========================================

$semesterGroups = [
    'Semester 1',
    'Semester 2',
    'Semester 3',
    'Term 1',
    'Term 2',
    'Term 3'
];

// ==========================================
// RETRIEVE COURSE UNITS
// ONLY UNITS BELONGING TO ACTIVE COURSES
// ==========================================

$sql = "
    SELECT
        cu.*,
        c.course_name
    FROM course_units cu

    INNER JOIN courses c
        ON c.id = cu.course_id
       AND c.course_status = 'active'

    WHERE 1 = 1
";

$params = [];

if ($search !== '') {

    $sql .= "
        AND (
            cu.unit_code LIKE ?
            OR cu.unit_name LIKE ?
        )
    ";

    $params[] = "%$search%";
    $params[] = "%$search%";
}

if ($filterCourse > 0) {

    $sql .= " AND cu.course_id = ?";

    $params[] = $filterCourse;
}

if (in_array($filterStatus, ['Active', 'Inactive'], true)) {

    $sql .= " AND cu.unit_status = ?";

    $params[] = $filterStatus;
}

$sql .= "
    ORDER BY
        CASE LOWER(TRIM(COALESCE(cu.semester, '')))
            WHEN 'semester 1' THEN 1
            WHEN 'semester 2' THEN 2
            WHEN 'semester 3' THEN 3
            WHEN 'term 1' THEN 4
            WHEN 'term 2' THEN 5
            WHEN 'term 3' THEN 6
            ELSE 7
        END ASC,
        c.course_name ASC,
        cu.unit_name ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$units = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ==========================================
// GROUP COURSE UNITS BY SEMESTER / TERM
// ==========================================

$groupedUnits = [];

foreach ($semesterGroups as $group) {
    $groupedUnits[$group] = [];
}

$otherUnits = [];

foreach ($units as $unit) {

    $unitSemester = trim($unit['semester'] ?? '');

    $matchedGroup = null;

    foreach ($semesterGroups as $group) {

        if (strcasecmp($unitSemester, $group) === 0) {
            $matchedGroup = $group;
            break;
        }
    }

    if ($matchedGroup !== null) {

        $groupedUnits[$matchedGroup][] = $unit;

    } else {

        $otherUnits[] = $unit;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Course Units Management | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            background: #f4f6f9;
            color: #344054;
            font-family: Arial, Helvetica, sans-serif;
        }

        .container {
            width: 100%;
            max-width: 1350px;
            margin: 35px auto;
            padding: 20px;
        }

        /* PAGE HEADER */

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
            background: linear-gradient(
                120deg,
                #1b3b5c 0%,
                #244b70 55%,
                #315d82 100%
            );
            color: white;
            padding: 32px;
            border-radius: 12px;
            border-bottom: 4px solid #d6aa36;
            box-shadow: 0 8px 24px rgba(27, 59, 92, 0.13);
        }

        .header-content {
            max-width: 750px;
        }

        .header-label {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            color: #f0c75e;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2.5px;
            margin-bottom: 13px;
        }

        .header-label::before {
            content: "";
            width: 25px;
            height: 2px;
            background: #f0c75e;
        }

        .page-header h1 {
            color: #ffffff;
            font-size: 31px;
            font-weight: 800;
            margin: 0;
            line-height: 1.3;
        }

        .page-header h1 span {
            color: #f0c75e;
        }

        .header-accent {
            width: 68px;
            height: 4px;
            background: linear-gradient(90deg, #d6aa36, #f5d77e);
            border-radius: 10px;
            margin: 15px 0;
        }

        .page-header p {
            color: #e0e9f2;
            font-size: 14px;
            line-height: 1.8;
            margin: 0;
        }

        .header-back {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 13px 21px;
            background: linear-gradient(135deg, #d6aa36, #f0c75e);
            color: #173653;
            text-decoration: none;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 750;
            border: 1px solid #f0c75e;
            transition: all .25s ease;
            white-space: nowrap;
        }

        .header-back:hover {
            background: #f7d982;
            color: #173653;
            transform: translateY(-2px);
        }

        /* BUTTONS */

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: none;
            padding: 11px 17px;
            border-radius: 7px;
            text-decoration: none;
            cursor: pointer;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            transition: all .2s ease;
        }

        .btn-primary {
            background: #1b3b5c;
            color: white;
            border: 1px solid #1b3b5c;
        }

        .btn-primary:hover {
            background: #315d82;
            border-color: #315d82;
            color: white;
            transform: translateY(-1px);
        }

        .btn-secondary {
            background: #eef1f5;
            color: #344054;
            border: 1px solid #dce2e9;
        }

        .btn-secondary:hover {
            background: #e1e7ee;
            color: #10243a;
        }

        .btn-warning {
            background: #fff1c2;
            color: #755600;
            border: 1px solid #f0dfa7;
        }

        .btn-warning:hover {
            background: #f7df91;
        }

        .btn-success {
            background: #d1fae5;
            color: #065f46;
            border: 1px solid #a7ebc9;
        }

        .btn-success:hover {
            background: #b7f1d4;
        }

        .btn-danger {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #f5caca;
        }

        .btn-danger:hover {
            background: #fecaca;
        }

        /* PANELS */

        .panel {
            background: white;
            padding: 25px;
            border-radius: 11px;
            margin-top: 24px;
            border: 1px solid #e9edf2;
            box-shadow: 0 4px 17px rgba(16, 36, 58, .045);
        }

        .panel h2 {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #1b3b5c;
            margin: 0 0 20px;
            font-size: 17px;
            font-weight: 750;
        }

        .panel h2 i {
            color: #c99a24;
        }

        .panel-description {
            color: #7b8493;
            font-size: 13px;
            line-height: 1.7;
            margin-top: -10px;
            margin-bottom: 20px;
        }

        /* FORMS */

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            font-size: 12px;
            font-weight: 700;
            color: #1b3b5c;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #dce2e9;
            border-radius: 7px;
            background: #fff;
            color: #344054;
            font-family: inherit;
            font-size: 13px;
            outline: none;
            transition: all .2s ease;
        }

        input::placeholder,
        textarea::placeholder {
            color: #98a2b3;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: #c99a24;
            box-shadow: 0 0 0 3px rgba(201, 154, 36, .12);
        }

        textarea {
            resize: vertical;
            min-height: 100px;
            line-height: 1.6;
        }

        .form-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 20px;
        }

        /* ALERTS */

        .message {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 14px 17px;
            border-radius: 8px;
            margin-top: 20px;
            font-size: 13px;
            font-weight: 600;
        }

        .message.success {
            background: #eaf7ee;
            color: #17652d;
            border: 1px solid #bce2c6;
        }

        .message.error {
            background: #fff0f0;
            color: #a32020;
            border: 1px solid #f2c6c6;
        }

        /* FILTERS */

        .filter-form {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr auto;
            gap: 13px;
            align-items: end;
        }

        .filter-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        /* TABLES */

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 900px;
            border-collapse: separate;
            border-spacing: 0;
            margin-top: 15px;
        }

        th {
            background: #1b3b5c;
            color: #fff;
            padding: 15px 13px;
            text-align: left;
            font-size: 11px;
            font-weight: 750;
            text-transform: uppercase;
            letter-spacing: .5px;
            white-space: nowrap;
        }

        th:first-child {
            border-radius: 6px 0 0 0;
        }

        th:last-child {
            border-radius: 0 6px 0 0;
        }

        td {
            padding: 15px 13px;
            border-bottom: 1px solid #edf0f3;
            text-align: left;
            vertical-align: middle;
            font-size: 12px;
            color: #475467;
            background: #fff;
        }

        tbody tr:hover td {
            background: #fdfbf6;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        /* UNIT DETAILS */

        .unit-code {
            display: inline-block;
            padding: 6px 9px;
            background: #eef3f8;
            color: #1b3b5c;
            border: 1px solid #dce6ef;
            border-radius: 5px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
        }

        .unit-name {
            color: #1b3b5c;
            font-weight: 700;
        }

        .course-name {
            color: #475467;
            font-weight: 600;
        }

        /* STATUS BADGES */

        .badge {
            display: inline-block;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
        }

        .badge-active {
            background: #dcfce7;
            color: #166534;
        }

        .badge-inactive {
            background: #fee2e2;
            color: #991b1b;
        }

        /* ACTIONS */

        .actions {
            display: flex;
            align-items: center;
            gap: 7px;
            flex-wrap: wrap;
        }

        .actions form {
            margin: 0;
        }

        /* SEMESTER / TERM GROUPS */

        .unit-group {
            margin-top: 28px;
            border: 1px solid #e1e5eb;
            border-radius: 9px;
            overflow: hidden;
        }

        .unit-group-header {
            background: #eaf0f6;
            border-left: 5px solid #c99a24;
            padding: 16px 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }

        .unit-group-header h3 {
            margin: 0;
            color: #1b3b5c;
            font-size: 16px;
            font-weight: 750;
        }

        .unit-group-header h3 i {
            color: #c99a24;
            margin-right: 8px;
        }

        .group-count {
            background: #1b3b5c;
            color: white;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
        }

        .unit-group .table-wrap {
            padding: 0 12px 12px;
        }

        .unit-group table {
            margin-top: 12px;
        }

        .unit-group table th {
            background: #315d82;
        }

        /* EMPTY STATE */

        .empty-state {
            padding: 45px 20px !important;
            text-align: center !important;
            color: #7b8493;
        }

        .empty-state i {
            display: block;
            font-size: 30px;
            color: #c99a24;
            margin-bottom: 13px;
        }

        .empty-state strong {
            display: block;
            color: #1b3b5c;
            font-size: 15px;
            margin-bottom: 7px;
        }

        /* SUMMARY */

        .table-summary {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            padding: 15px 18px;
            background: #fafbfd;
            border-top: 1px solid #edf0f3;
            color: #7b8493;
            font-size: 12px;
        }

        .table-summary strong {
            color: #1b3b5c;
        }

        .table-summary i {
            color: #c99a24;
            margin-right: 5px;
        }

        /* RESPONSIVE */

        @media (max-width: 900px) {

            .filter-form {
                grid-template-columns: 1fr 1fr;
            }

            .container {
                padding: 15px;
            }
        }

        @media (max-width: 750px) {

            .form-grid,
            .filter-form {
                grid-template-columns: 1fr;
            }

            .container {
                padding: 12px;
                margin: 20px auto;
            }

            .page-header {
                padding: 24px 20px;
                align-items: flex-start;
            }

            .page-header h1 {
                font-size: 25px;
            }

            .header-back {
                width: 100%;
            }

            .panel {
                padding: 18px;
            }

            .filter-actions {
                width: 100%;
            }

            .filter-actions .btn {
                flex: 1;
            }

            .unit-group-header {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media (max-width: 480px) {

            .page-header h1 {
                font-size: 22px;
            }

            .page-header p {
                font-size: 12px;
            }

            .panel h2 {
                font-size: 15px;
            }

            .form-actions .btn {
                width: 100%;
            }

            .table-summary {
                align-items: flex-start;
                flex-direction: column;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="container">

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div class="header-content">

            <span class="header-label">
                ACADEMIC ADMINISTRATION
            </span>

            <h1>
                Course Units <span>Management</span>
            </h1>

            <div class="header-accent"></div>

            <p>
                Manage academic units offered under each college course.
                Add, update and control the availability of course units.
            </p>

        </div>

        <a href="dashboard.php" class="header-back">
            <i class="fas fa-arrow-left"></i>
            Back to Dashboard
        </a>

    </div>

    <!-- ALERT MESSAGES -->

    <?php if ($message !== ''): ?>

        <div class="message <?= e($messageType) ?>">

            <?php if ($messageType === 'success'): ?>
                <i class="fas fa-circle-check"></i>
            <?php else: ?>
                <i class="fas fa-circle-exclamation"></i>
            <?php endif; ?>

            <?= e($message) ?>

        </div>

    <?php endif; ?>

    <!-- ADD / EDIT COURSE UNIT -->

    <div class="panel">

        <h2>
            <i class="fas fa-book-open"></i>
            <?= $editUnit ? 'Edit Course Unit' : 'Add New Course Unit' ?>
        </h2>

        <p class="panel-description">
            Select an active course and provide the unit details below.
        </p>

        <form method="POST" action="course_units.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <input type="hidden" name="action" value="save">

            <input
                type="hidden"
                name="unit_id"
                value="<?= (int)($editUnit['id'] ?? 0) ?>"
            >

            <div class="form-grid">

                <div class="form-group">

                    <label>Select Course</label>

                    <select name="course_id" required>

                        <option value="">-- Select Course --</option>

                        <?php foreach ($courses as $course): ?>

                            <option
                                value="<?= (int)$course['id'] ?>"
                                <?= (
                                    (int)($editUnit['course_id'] ?? 0)
                                    === (int)$course['id']
                                ) ? 'selected' : '' ?>
                            >
                                <?= e($course['course_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label>Unit Code</label>

                    <input
                        type="text"
                        name="unit_code"
                        placeholder="Example: ICT 101"
                        maxlength="50"
                        value="<?= e($editUnit['unit_code'] ?? '') ?>"
                        required
                    >

                </div>

                <div class="form-group">

                    <label>Unit Name</label>

                    <input
                        type="text"
                        name="unit_name"
                        placeholder="Enter unit name"
                        maxlength="150"
                        value="<?= e($editUnit['unit_name'] ?? '') ?>"
                        required
                    >

                </div>

                <div class="form-group">

                    <label>Semester / Term</label>

                    <select name="semester">

                        <option value="">-- Select Semester / Term --</option>

                        <?php foreach ($semesterGroups as $semester): ?>

                            <option
                                value="<?= e($semester) ?>"
                                <?= (
                                    ($editUnit['semester'] ?? '') === $semester
                                ) ? 'selected' : '' ?>
                            >
                                <?= e(semesterDisplayName($semester, $currentYear)) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group full">

                    <label>Unit Description (Optional)</label>

                    <textarea
                        name="description"
                        placeholder="Enter a short description of the unit..."
                    ><?= e($editUnit['description'] ?? '') ?></textarea>

                </div>

            </div>

            <div class="form-actions">

                <button type="submit" class="btn btn-primary">

                    <i class="fas fa-floppy-disk"></i>

                    <?= $editUnit ? 'Update Course Unit' : 'Add Course Unit' ?>

                </button>

                <?php if ($editUnit): ?>

                    <a href="course_units.php" class="btn btn-secondary">
                        <i class="fas fa-xmark"></i>
                        Cancel Editing
                    </a>

                <?php endif; ?>

            </div>

        </form>

    </div>

    <!-- SEARCH AND FILTERS -->

    <div class="panel">

        <h2>
            <i class="fas fa-filter"></i>
            Search and Filter Course Units
        </h2>

        <form method="GET" class="filter-form">

            <div class="form-group">

                <label>Search</label>

                <input
                    type="text"
                    name="search"
                    placeholder="Search unit code or name"
                    value="<?= e($search) ?>"
                >

            </div>

            <div class="form-group">

                <label>Course</label>

                <select name="course">

                    <option value="0">All Courses</option>

                    <?php foreach ($courses as $course): ?>

                        <option
                            value="<?= (int)$course['id'] ?>"
                            <?= $filterCourse === (int)$course['id']
                                ? 'selected' : '' ?>
                        >
                            <?= e($course['course_name']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="form-group">

                <label>Status</label>

                <select name="status">

                    <option value="">All Statuses</option>

                    <option
                        value="Active"
                        <?= $filterStatus === 'Active' ? 'selected' : '' ?>
                    >
                        Active
                    </option>

                    <option
                        value="Inactive"
                        <?= $filterStatus === 'Inactive' ? 'selected' : '' ?>
                    >
                        Inactive
                    </option>

                </select>

            </div>

            <div class="form-group">

                <label>Actions</label>

                <div class="filter-actions">

                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-search"></i>
                        Filter
                    </button>

                    <a href="course_units.php" class="btn btn-secondary">
                        <i class="fas fa-rotate-left"></i>
                        Reset
                    </a>

                </div>

            </div>

        </form>

    </div>

    <!-- GROUPED REGISTERED COURSE UNITS -->

    <div class="panel">

        <h2>
            <i class="fas fa-list-check"></i>
            Registered Course Units
        </h2>

        <p class="panel-description">

            Course units are organised by semester or term.

            <?php if ($currentYear !== null): ?>

                Academic year:
                <strong><?= e($currentYear) ?></strong>.

            <?php else: ?>

                No active enrolment academic year is currently available.

            <?php endif; ?>

            Only units belonging to currently active courses are displayed.

        </p>

        <?php if ($units): ?>

            <?php foreach ($semesterGroups as $group): ?>

                <?php if (!empty($groupedUnits[$group])): ?>

                    <div class="unit-group">

                        <div class="unit-group-header">

                            <h3>
                                <i class="fas fa-layer-group"></i>
                                <?= e(semesterDisplayName($group, $currentYear)) ?>
                            </h3>

                            <span class="group-count">
                                <?= count($groupedUnits[$group]) ?>
                                Unit(s)
                            </span>

                        </div>

                        <div class="table-wrap">

                            <table>

                                <thead>

                                    <tr>
                                        <th>#</th>
                                        <th>Course</th>
                                        <th>Unit Code</th>
                                        <th>Unit Name</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>

                                </thead>

                                <tbody>

                                    <?php foreach ($groupedUnits[$group] as $index => $unit): ?>

                                        <tr>

                                            <td>
                                                <?= $index + 1 ?>
                                            </td>

                                            <td class="course-name">
                                                <?= e($unit['course_name']) ?>
                                            </td>

                                            <td>
                                                <span class="unit-code">
                                                    <?= e($unit['unit_code']) ?>
                                                </span>
                                            </td>

                                            <td class="unit-name">
                                                <?= e($unit['unit_name']) ?>
                                            </td>

                                            <td>

                                                <span class="badge <?= $unit['unit_status'] === 'Active'
                                                    ? 'badge-active'
                                                    : 'badge-inactive' ?>">

                                                    <?= e($unit['unit_status']) ?>

                                                </span>

                                            </td>

                                            <td>

                                                <div class="actions">

                                                    <a
                                                        href="course_units.php?edit=<?= (int)$unit['id'] ?>"
                                                        class="btn btn-warning"
                                                    >
                                                        <i class="fas fa-pen"></i>
                                                        Edit
                                                    </a>

                                                    <form
                                                        method="POST"
                                                        action="course_units.php"
                                                        onsubmit="return confirm('Are you sure you want to change this unit status?');"
                                                    >

                                                        <input
                                                            type="hidden"
                                                            name="csrf_token"
                                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="action"
                                                            value="toggle_status"
                                                        >

                                                        <input
                                                            type="hidden"
                                                            name="unit_id"
                                                            value="<?= (int)$unit['id'] ?>"
                                                        >

                                                        <button
                                                            type="submit"
                                                            class="btn <?= $unit['unit_status'] === 'Active'
                                                                ? 'btn-danger'
                                                                : 'btn-success' ?>"
                                                        >

                                                            <?php if ($unit['unit_status'] === 'Active'): ?>

                                                                <i class="fas fa-ban"></i>
                                                                Deactivate

                                                            <?php else: ?>

                                                                <i class="fas fa-check"></i>
                                                                Activate

                                                            <?php endif; ?>

                                                        </button>

                                                    </form>

                                                </div>

                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    </div>

                <?php endif; ?>

            <?php endforeach; ?>

            <!-- OTHER / UNSPECIFIED UNITS -->

            <?php if (!empty($otherUnits)): ?>

                <div class="unit-group">

                    <div class="unit-group-header">

                        <h3>
                            <i class="fas fa-folder-open"></i>
                            Other / Not Specified
                        </h3>

                        <span class="group-count">
                            <?= count($otherUnits) ?>
                            Unit(s)
                        </span>

                    </div>

                    <div class="table-wrap">

                        <table>

                            <thead>

                                <tr>
                                    <th>#</th>
                                    <th>Course</th>
                                    <th>Unit Code</th>
                                    <th>Unit Name</th>
                                    <th>Semester</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($otherUnits as $index => $unit): ?>

                                    <tr>

                                        <td>
                                            <?= $index + 1 ?>
                                        </td>

                                        <td class="course-name">
                                            <?= e($unit['course_name']) ?>
                                        </td>

                                        <td>
                                            <span class="unit-code">
                                                <?= e($unit['unit_code']) ?>
                                            </span>
                                        </td>

                                        <td class="unit-name">
                                            <?= e($unit['unit_name']) ?>
                                        </td>

                                        <td>
                                            <?= e($unit['semester'] ?: 'Not specified') ?>
                                        </td>

                                        <td>

                                            <span class="badge <?= $unit['unit_status'] === 'Active'
                                                ? 'badge-active'
                                                : 'badge-inactive' ?>">

                                                <?= e($unit['unit_status']) ?>

                                            </span>

                                        </td>

                                        <td>

                                            <div class="actions">

                                                <a
                                                    href="course_units.php?edit=<?= (int)$unit['id'] ?>"
                                                    class="btn btn-warning"
                                                >
                                                    <i class="fas fa-pen"></i>
                                                    Edit
                                                </a>

                                                <form
                                                    method="POST"
                                                    action="course_units.php"
                                                    onsubmit="return confirm('Are you sure you want to change this unit status?');"
                                                >

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= e($_SESSION['csrf_token']) ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="action"
                                                        value="toggle_status"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="unit_id"
                                                        value="<?= (int)$unit['id'] ?>"
                                                    >

                                                    <button
                                                        type="submit"
                                                        class="btn <?= $unit['unit_status'] === 'Active'
                                                            ? 'btn-danger'
                                                            : 'btn-success' ?>"
                                                    >

                                                        <?php if ($unit['unit_status'] === 'Active'): ?>

                                                            <i class="fas fa-ban"></i>
                                                            Deactivate

                                                        <?php else: ?>

                                                            <i class="fas fa-check"></i>
                                                            Activate

                                                        <?php endif; ?>

                                                    </button>

                                                </form>

                                            </div>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                </div>

            <?php endif; ?>

        <?php else: ?>

            <div class="empty-state">

                <i class="fas fa-folder-open"></i>

                <strong>No course units found.</strong>

                No matching units were found under the currently active
                courses. You can add a new course unit above.

            </div>

        <?php endif; ?>

        <div class="table-summary">

            <span>
                <i class="fas fa-database"></i>
                Total units displayed:
                <strong><?= count($units) ?></strong>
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