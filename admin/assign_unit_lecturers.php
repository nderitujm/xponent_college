
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// CSRF protection
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$message = '';
$messageType = '';

$selectedCourse = (int)($_GET['course_id'] ?? 0);

// Semester and term ordering
$semesterGroups = [
    'Semester 1',
    'Semester 2',
    'Semester 3',
    'Term 1',
    'Term 2',
    'Term 3'
];

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        empty($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
        die('Invalid request. Please refresh the page and try again.');
    }

    $action = $_POST['action'] ?? '';

    try {

        /*
        |--------------------------------------------------------------------------
        | ASSIGN LECTURER TO UNIT
        |--------------------------------------------------------------------------
        */

        if ($action === 'assign') {

            $unitId = (int)($_POST['course_unit_id'] ?? 0);
            $staffId = (int)($_POST['staff_id'] ?? 0);

            if ($unitId <= 0 || $staffId <= 0) {
                throw new Exception(
                    'Please select a course unit and lecturer.'
                );
            }

            $pdo->beginTransaction();

            // Lock the unit while checking and assigning it
            $unitStmt = $pdo->prepare("
                SELECT id, course_id, unit_name
                FROM course_units
                WHERE id = ?
                AND unit_status = 'Active'
                LIMIT 1
                FOR UPDATE
            ");

            $unitStmt->execute([$unitId]);

            $unit = $unitStmt->fetch(PDO::FETCH_ASSOC);

            if (!$unit) {
                throw new Exception(
                    'The selected course unit is unavailable.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | CHECK WHETHER UNIT IS ALREADY ACTIVELY ASSIGNED
            |--------------------------------------------------------------------------
            */

            $existingStmt = $pdo->prepare("
                SELECT id
                FROM staff_course_unit_assignments
                WHERE course_unit_id = ?
                AND assignment_status = 'Active'
                LIMIT 1
            ");

            $existingStmt->execute([$unitId]);

            if ($existingStmt->fetchColumn()) {
                throw new Exception(
                    'This course unit is already assigned to an active lecturer. Please select another unit.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | CONFIRM LECTURER IS ASSIGNED TO THE UNIT'S COURSE
            |--------------------------------------------------------------------------
            */

            $staffStmt = $pdo->prepare("
                SELECT sp.id
                FROM staff_profiles sp
                INNER JOIN staff_course_assignments sca
                    ON sca.staff_id = sp.id
                WHERE sp.id = ?
                AND sca.course_id = ?
                AND sca.assignment_status = 'Active'
                LIMIT 1
            ");

            $staffStmt->execute([
                $staffId,
                $unit['course_id']
            ]);

            if (!$staffStmt->fetchColumn()) {
                throw new Exception(
                    'This lecturer is not assigned to the selected course.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | INSERT OR REACTIVATE LECTURER-UNIT ASSIGNMENT
            |--------------------------------------------------------------------------
            */

            $insertStmt = $pdo->prepare("
                INSERT INTO staff_course_unit_assignments
                (
                    course_unit_id,
                    staff_id,
                    assigned_date,
                    assignment_status
                )
                VALUES (?, ?, CURDATE(), 'Active')

                ON DUPLICATE KEY UPDATE
                    assigned_date = CURDATE(),
                    assignment_status = 'Active'
            ");

            $insertStmt->execute([
                $unitId,
                $staffId
            ]);

            $pdo->commit();

            $_SESSION['unit_assignment_message'] =
                'Lecturer assigned to course unit successfully. The unit has been removed from the available units list.';

            header('Location: assign_unit_lecturers.php');
            exit;
        }

        /*
        |--------------------------------------------------------------------------
        | ACTIVATE OR DEACTIVATE ASSIGNMENT
        |--------------------------------------------------------------------------
        */

        if ($action === 'toggle_status') {

            $assignmentId = (int)($_POST['assignment_id'] ?? 0);

            if ($assignmentId <= 0) {
                throw new Exception('Invalid assignment selected.');
            }

            $pdo->beginTransaction();

            // Retrieve and lock the assignment's unit
            $assignmentStmt = $pdo->prepare("
                SELECT
                    id,
                    course_unit_id,
                    assignment_status
                FROM staff_course_unit_assignments
                WHERE id = ?
                LIMIT 1
            ");

            $assignmentStmt->execute([$assignmentId]);

            $assignment = $assignmentStmt->fetch(PDO::FETCH_ASSOC);

            if (!$assignment) {
                throw new Exception('The selected assignment was not found.');
            }

            // Lock the associated course unit
            $lockUnitStmt = $pdo->prepare("
                SELECT id
                FROM course_units
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $lockUnitStmt->execute([
                $assignment['course_unit_id']
            ]);

            if (!$lockUnitStmt->fetchColumn()) {
                throw new Exception('The associated course unit was not found.');
            }

            /*
            |--------------------------------------------------------------------------
            | DEACTIVATE CURRENT ASSIGNMENT
            |--------------------------------------------------------------------------
            */

            if ($assignment['assignment_status'] === 'Active') {

                $updateStmt = $pdo->prepare("
                    UPDATE staff_course_unit_assignments
                    SET assignment_status = 'Inactive'
                    WHERE id = ?
                ");

                $updateStmt->execute([$assignmentId]);

                $successMessage =
                    'Assignment deactivated successfully. The course unit is now available for another lecturer.';

            } else {

                /*
                |--------------------------------------------------------------------------
                | BEFORE ACTIVATING, CHECK WHETHER ANOTHER LECTURER
                | CURRENTLY HAS AN ACTIVE ASSIGNMENT FOR THIS UNIT
                |--------------------------------------------------------------------------
                */

                $checkStmt = $pdo->prepare("
                    SELECT id
                    FROM staff_course_unit_assignments
                    WHERE course_unit_id = ?
                    AND assignment_status = 'Active'
                    AND id != ?
                    LIMIT 1
                ");

                $checkStmt->execute([
                    $assignment['course_unit_id'],
                    $assignmentId
                ]);

                if ($checkStmt->fetchColumn()) {
                    throw new Exception(
                        'This unit is already actively assigned to another lecturer. Deactivate the other assignment before activating this one.'
                    );
                }

                $updateStmt = $pdo->prepare("
                    UPDATE staff_course_unit_assignments
                    SET assignment_status = 'Active'
                    WHERE id = ?
                ");

                $updateStmt->execute([$assignmentId]);

                $successMessage =
                    'Assignment activated successfully. The course unit has been removed from the available units list.';
            }

            $pdo->commit();

            $_SESSION['unit_assignment_message'] = $successMessage;

            header('Location: assign_unit_lecturers.php');
            exit;
        }

    } catch (PDOException $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($ex->getCode() === '23000') {
            $message = 'This lecturer is already assigned to this unit.';
        } else {
            $message = 'A database error occurred. Please try again.';
        }

        $messageType = 'error';

    } catch (Exception $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $ex->getMessage();
        $messageType = 'error';
    }
}

// Retrieve success message
if (!empty($_SESSION['unit_assignment_message'])) {

    $message = $_SESSION['unit_assignment_message'];
    $messageType = 'success';

    unset($_SESSION['unit_assignment_message']);
}

// Retrieve active courses
$courses = $pdo->query("
    SELECT id, course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Validate selected course
$validCourseIds = array_map(
    'intval',
    array_column($courses, 'id')
);

if (!in_array($selectedCourse, $validCourseIds, true)) {
    $selectedCourse = 0;
}

/*
|--------------------------------------------------------------------------
| RETRIEVE AVAILABLE COURSE UNITS
|--------------------------------------------------------------------------
*/

$units = [];
$groupedUnits = [];

foreach ($semesterGroups as $group) {
    $groupedUnits[$group] = [];
}

$otherUnits = [];

if ($selectedCourse > 0) {

    $unitStmt = $pdo->prepare("
        SELECT
            cu.id,
            cu.unit_code,
            cu.unit_name,
            cu.semester,
            cu.created_at

        FROM course_units cu

        WHERE cu.course_id = ?
        AND cu.unit_status = 'Active'

        AND NOT EXISTS (
            SELECT 1
            FROM staff_course_unit_assignments scua
            WHERE scua.course_unit_id = cu.id
            AND scua.assignment_status = 'Active'
        )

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
            cu.created_at DESC,
            cu.id DESC
    ");

    $unitStmt->execute([$selectedCourse]);

    $units = $unitStmt->fetchAll(PDO::FETCH_ASSOC);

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
}

/*
|--------------------------------------------------------------------------
| RETRIEVE LECTURERS ASSIGNED TO SELECTED COURSE
|--------------------------------------------------------------------------
*/

$lecturers = [];

if ($selectedCourse > 0) {

    $lecturerStmt = $pdo->prepare("
        SELECT DISTINCT
            sp.id,
            sp.staff_number,
            sp.full_name,
            sp.department
        FROM staff_profiles sp
        INNER JOIN staff_course_assignments sca
            ON sca.staff_id = sp.id
        WHERE sca.course_id = ?
        AND sca.assignment_status = 'Active'
        ORDER BY sp.full_name ASC
    ");

    $lecturerStmt->execute([$selectedCourse]);

    $lecturers = $lecturerStmt->fetchAll(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| RETRIEVE ALL LECTURER-UNIT ASSIGNMENTS
|--------------------------------------------------------------------------
| Only assignments belonging to active courses are displayed.
|--------------------------------------------------------------------------
*/

$assignments = $pdo->query("
    SELECT
        scua.id,
        scua.assigned_date,
        scua.assignment_status,
        sp.staff_number,
        sp.full_name,
        sp.department,
        cu.unit_code,
        cu.unit_name,
        cu.semester,
        c.course_name
    FROM staff_course_unit_assignments scua
    INNER JOIN staff_profiles sp
        ON sp.id = scua.staff_id
    INNER JOIN course_units cu
        ON cu.id = scua.course_unit_id
    INNER JOIN courses c
        ON c.id = cu.course_id
    WHERE c.course_status = 'active'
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
        scua.created_at DESC,
        scua.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| GROUP EXISTING ASSIGNMENTS BY SEMESTER OR TERM
|--------------------------------------------------------------------------
*/

$groupedAssignments = [];

foreach ($semesterGroups as $group) {
    $groupedAssignments[$group] = [];
}

$otherAssignments = [];

foreach ($assignments as $assignment) {

    $assignmentSemester = trim($assignment['semester'] ?? '');

    $matchedGroup = null;

    foreach ($semesterGroups as $group) {

        if (strcasecmp($assignmentSemester, $group) === 0) {
            $matchedGroup = $group;
            break;
        }
    }

    if ($matchedGroup !== null) {
        $groupedAssignments[$matchedGroup][] = $assignment;
    } else {
        $otherAssignments[] = $assignment;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Assign Lecturers to Units | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        body {
            background: #f4f6f9;
        }

        .container {
            max-width: 1250px;
            margin: 35px auto;
            padding: 20px;
        }

        .page-header {
            background: #10243a;
            color: white;
            padding: 25px;
            border-radius: 10px;
            border-bottom: 5px solid #c99a24;
        }

        .page-header h1 {
            margin: 0 0 8px;
        }

        .panel {
            background: white;
            padding: 25px;
            border-radius: 10px;
            margin-top: 25px;
            box-shadow: 0 2px 10px rgba(0,0,0,.05);
        }

        .panel h2 {
            color: #10243a;
            margin-top: 0;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            font-weight: 600;
            color: #10243a;
        }

        input, select {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccc;
            border-radius: 6px;
            box-sizing: border-box;
            font-size: 14px;
        }

        select optgroup {
            background: #edf1f6;
            color: #10243a;
            font-weight: bold;
        }

        select option {
            background: white;
            color: #26364a;
            padding: 8px;
        }

        .unit-help {
            color: #778397;
            font-size: 12px;
            line-height: 1.5;
        }

        .btn {
            display: inline-block;
            border: none;
            padding: 11px 18px;
            border-radius: 6px;
            text-decoration: none;
            cursor: pointer;
            font-weight: 600;
        }

        .btn-primary {
            background: #10243a;
            color: white;
        }

        .btn-primary:hover {
            background: #c99a24;
            color: #10243a;
        }

        .btn-primary:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        .btn-secondary {
            background: #e5e7eb;
            color: #333;
        }

        .btn-success {
            background: #d1fae5;
            color: #065f46;
        }

        .btn-danger {
            background: #fee2e2;
            color: #991b1b;
        }

        .message {
            padding: 13px;
            border-radius: 6px;
            margin-top: 20px;
        }

        .success {
            background: #dcfce7;
            color: #166534;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 950px;
            border-collapse: collapse;
            margin-top: 15px;
        }

        th, td {
            padding: 13px;
            border-bottom: 1px solid #ddd;
            text-align: left;
        }

        th {
            background: #10243a;
            color: white;
        }

        tr:hover {
            background: #f8fafc;
        }

        .badge {
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .badge-active {
            background: #dcfce7;
            color: #166534;
        }

        .badge-inactive {
            background: #fee2e2;
            color: #991b1b;
        }

        .info-box {
            background: #fff8e6;
            border-left: 4px solid #c99a24;
            padding: 14px;
            margin-top: 18px;
            border-radius: 5px;
        }

        /* Semester and term group headings */
        .assignment-group {
            margin-top: 28px;
            border: 1px solid #e1e5eb;
            border-radius: 8px;
            overflow: hidden;
        }

        .assignment-group-header {
            background: #eaf0f6;
            border-left: 5px solid #c99a24;
            padding: 15px 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
        }

        .assignment-group-header h3 {
            margin: 0;
            color: #10243a;
            font-size: 17px;
        }

        .group-count {
            background: #10243a;
            color: white;
            padding: 5px 11px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .assignment-group .table-wrap {
            padding: 0 12px 12px;
        }

        .assignment-group table {
            margin-top: 12px;
        }

        .assignment-group table th {
            background: #1b3b5c;
        }

        .no-assignments {
            padding: 20px;
            background: #f8fafc;
            border-radius: 6px;
            color: #64748b;
            margin-top: 18px;
        }

        @media(max-width: 750px) {

            .form-grid {
                grid-template-columns: 1fr;
            }

            .container {
                padding: 12px;
            }

            .assignment-group-header {
                align-items: flex-start;
                flex-direction: column;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="container">

    <div class="page-header">

        <h1>Lecturer Course Unit Assignments</h1>

        <p>
            Assign lecturers to specific academic units within their allocated courses.
        </p>

    </div>

    <p style="margin-top:20px;">

        <a href="dashboard.php" class="btn btn-secondary">
            Back to Dashboard
        </a>

        <a href="course_units.php" class="btn btn-secondary">
            Manage Course Units
        </a>

    </p>

    <?php if ($message !== ''): ?>

        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- Assignment Form -->
    <div class="panel">

        <h2>Assign Lecturer to Course Unit</h2>

        <form method="GET" action="assign_unit_lecturers.php">

            <div class="form-group">

                <label>Select Course First</label>

                <select
                    name="course_id"
                    onchange="this.form.submit()"
                    required
                >

                    <option value="">-- Select Course --</option>

                    <?php foreach ($courses as $course): ?>

                        <option
                            value="<?= (int)$course['id'] ?>"
                            <?= $selectedCourse === (int)$course['id']
                                ? 'selected' : '' ?>
                        >

                            <?= e($course['course_name']) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <noscript>
                <button type="submit" class="btn btn-primary">
                    Load Course
                </button>
            </noscript>

        </form>

        <?php if ($selectedCourse > 0): ?>

            <hr style="margin:25px 0;">

            <form method="POST" action="assign_unit_lecturers.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['csrf_token']) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="assign"
                >

                <div class="form-grid">

                    <div class="form-group">

                        <label>Select Course Unit</label>

                        <select
                            name="course_unit_id"
                            required
                            <?= !$units ? 'disabled' : '' ?>
                        >

                            <option value="">
                                -- Select Course Unit --
                            </option>

                            <?php foreach ($semesterGroups as $group): ?>

                                <?php if (!empty($groupedUnits[$group])): ?>

                                    <optgroup label="<?= e($group) ?>">

                                        <?php foreach ($groupedUnits[$group] as $unit): ?>

                                            <option value="<?= (int)$unit['id'] ?>">

                                                <?= e($unit['unit_code']) ?>
                                                -
                                                <?= e($unit['unit_name']) ?>

                                            </option>

                                        <?php endforeach; ?>

                                    </optgroup>

                                <?php endif; ?>

                            <?php endforeach; ?>

                            <?php if (!empty($otherUnits)): ?>

                                <optgroup label="Other / Not Specified">

                                    <?php foreach ($otherUnits as $unit): ?>

                                        <option value="<?= (int)$unit['id'] ?>">

                                            <?= e($unit['unit_code']) ?>
                                            -
                                            <?= e($unit['unit_name']) ?>

                                            <?= !empty($unit['semester'])
                                                ? ' (' . e($unit['semester']) . ')'
                                                : '' ?>

                                        </option>

                                    <?php endforeach; ?>

                                </optgroup>

                            <?php endif; ?>

                        </select>

                        <small class="unit-help">
                            Only unassigned active units are displayed.
                            Units are grouped by semester or term, with the most recently added units first.
                        </small>

                        <?php if (!$units): ?>

                            <small>
                                No available active units found for this course.
                                All units may already be assigned, or you may need to add units first.
                            </small>

                        <?php endif; ?>

                    </div>

                    <div class="form-group">

                        <label>Select Lecturer</label>

                        <select name="staff_id" required>

                            <option value="">
                                -- Select Lecturer --
                            </option>

                            <?php foreach ($lecturers as $lecturer): ?>

                                <option value="<?= (int)$lecturer['id'] ?>">

                                    <?= e($lecturer['staff_number']) ?>
                                    -
                                    <?= e($lecturer['full_name']) ?>

                                    (<?= e($lecturer['department']) ?>)

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <?php if (!$lecturers): ?>

                            <small>
                                No lecturers are actively assigned to this course.
                                Assign a lecturer to the course first.
                            </small>

                        <?php endif; ?>

                    </div>

                </div>

                <div class="info-box">

                    Only lecturers already assigned to the selected course
                    are available for unit assignment.

                    Once a unit is assigned, it is removed from the available
                    units list until its assignment is deactivated.

                </div>

                <br>

                <button
                    type="submit"
                    class="btn btn-primary"
                    <?= (!$units || !$lecturers) ? 'disabled' : '' ?>
                >
                    Assign Lecturer
                </button>

            </form>

        <?php else: ?>

            <div class="info-box">

                Select a course above to load its available units and lecturers.

            </div>

        <?php endif; ?>

    </div>

    <!-- Grouped Assignments -->
    <div class="panel">

        <h2>Existing Lecturer Unit Assignments</h2>

        <p>
            Total assignments:
            <strong><?= count($assignments) ?></strong>
        </p>

        <?php if ($assignments): ?>

            <?php foreach ($semesterGroups as $group): ?>

                <?php if (!empty($groupedAssignments[$group])): ?>

                    <div class="assignment-group">

                        <div class="assignment-group-header">

                            <h3>
                                <?= e($group) ?> Lecturer Assignments
                            </h3>

                            <span class="group-count">
                                <?= count($groupedAssignments[$group]) ?>
                                Assignment(s)
                            </span>

                        </div>

                        <div class="table-wrap">

                            <table>

                                <thead>

                                    <tr>
                                        <th>#</th>
                                        <th>Staff Number</th>
                                        <th>Lecturer</th>
                                        <th>Course</th>
                                        <th>Unit Code</th>
                                        <th>Unit Name</th>
                                        <th>Assigned Date</th>
                                        <th>Status</th>
                                        <th>Action</th>
                                    </tr>

                                </thead>

                                <tbody>

                                    <?php foreach ($groupedAssignments[$group] as $index => $assignment): ?>

                                        <tr>

                                            <td><?= $index + 1 ?></td>

                                            <td>
                                                <?= e($assignment['staff_number']) ?>
                                            </td>

                                            <td>
                                                <?= e($assignment['full_name']) ?>
                                            </td>

                                            <td>
                                                <?= e($assignment['course_name']) ?>
                                            </td>

                                            <td>
                                                <?= e($assignment['unit_code']) ?>
                                            </td>

                                            <td>
                                                <?= e($assignment['unit_name']) ?>
                                            </td>

                                            <td>
                                                <?= e($assignment['assigned_date']) ?>
                                            </td>

                                            <td>

                                                <span class="badge <?= $assignment['assignment_status'] === 'Active'
                                                    ? 'badge-active'
                                                    : 'badge-inactive' ?>">

                                                    <?= e($assignment['assignment_status']) ?>

                                                </span>

                                            </td>

                                            <td>

                                                <form
                                                    method="POST"
                                                    action="assign_unit_lecturers.php"
                                                    onsubmit="return confirm('Are you sure you want to change this assignment status?');"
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
                                                        name="assignment_id"
                                                        value="<?= (int)$assignment['id'] ?>"
                                                    >

                                                    <button
                                                        type="submit"
                                                        class="btn <?= $assignment['assignment_status'] === 'Active'
                                                            ? 'btn-danger'
                                                            : 'btn-success' ?>"
                                                    >

                                                        <?= $assignment['assignment_status'] === 'Active'
                                                            ? 'Deactivate'
                                                            : 'Activate' ?>

                                                    </button>

                                                </form>

                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    </div>

                <?php endif; ?>

            <?php endforeach; ?>

            <!-- Assignments with an unrecognised or missing semester -->
            <?php if (!empty($otherAssignments)): ?>

                <div class="assignment-group">

                    <div class="assignment-group-header">

                        <h3>Other / Not Specified</h3>

                        <span class="group-count">
                            <?= count($otherAssignments) ?>
                            Assignment(s)
                        </span>

                    </div>

                    <div class="table-wrap">

                        <table>

                            <thead>

                                <tr>
                                    <th>#</th>
                                    <th>Staff Number</th>
                                    <th>Lecturer</th>
                                    <th>Course</th>
                                    <th>Unit Code</th>
                                    <th>Unit Name</th>
                                    <th>Semester</th>
                                    <th>Assigned Date</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($otherAssignments as $index => $assignment): ?>

                                    <tr>

                                        <td><?= $index + 1 ?></td>

                                        <td>
                                            <?= e($assignment['staff_number']) ?>
                                        </td>

                                        <td>
                                            <?= e($assignment['full_name']) ?>
                                        </td>

                                        <td>
                                            <?= e($assignment['course_name']) ?>
                                        </td>

                                        <td>
                                            <?= e($assignment['unit_code']) ?>
                                        </td>

                                        <td>
                                            <?= e($assignment['unit_name']) ?>
                                        </td>

                                        <td>
                                            <?= e($assignment['semester'] ?: 'Not specified') ?>
                                        </td>

                                        <td>
                                            <?= e($assignment['assigned_date']) ?>
                                        </td>

                                        <td>

                                            <span class="badge <?= $assignment['assignment_status'] === 'Active'
                                                ? 'badge-active'
                                                : 'badge-inactive' ?>">

                                                <?= e($assignment['assignment_status']) ?>

                                            </span>

                                        </td>

                                        <td>

                                            <form
                                                method="POST"
                                                action="assign_unit_lecturers.php"
                                                onsubmit="return confirm('Are you sure you want to change this assignment status?');"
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
                                                    name="assignment_id"
                                                    value="<?= (int)$assignment['id'] ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="btn <?= $assignment['assignment_status'] === 'Active'
                                                        ? 'btn-danger'
                                                        : 'btn-success' ?>"
                                                >

                                                    <?= $assignment['assignment_status'] === 'Active'
                                                        ? 'Deactivate'
                                                        : 'Activate' ?>

                                                </button>

                                            </form>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                </div>

            <?php endif; ?>

        <?php else: ?>

            <div class="no-assignments">
                No lecturer course unit assignments found for active courses.
            </div>

        <?php endif; ?>

    </div>

</div>

</body>
</html>
