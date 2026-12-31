
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = '';
$messageType = '';

// Edit mode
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

        // Add or update course unit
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

        // Activate or deactivate unit
        if ($action === 'toggle_status') {

            $unitId = (int)($_POST['unit_id'] ?? 0);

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

// Retrieve redirect message
if (!empty($_SESSION['course_unit_message'])) {
    $message = $_SESSION['course_unit_message'];
    $messageType = 'success';
    unset($_SESSION['course_unit_message']);
}

// Courses
$courses = $pdo->query("
    SELECT id, course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Filters
$search = trim($_GET['search'] ?? '');
$filterCourse = (int)($_GET['course'] ?? 0);
$filterStatus = $_GET['status'] ?? '';

// Retrieve course units
$sql = "
    SELECT
        cu.*,
        c.course_name
    FROM course_units cu
    INNER JOIN courses c ON c.id = cu.course_id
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

$sql .= " ORDER BY c.course_name ASC, cu.unit_name ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$units = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Course Units Management | Xponent College</title>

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

        input, select, textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccc;
            border-radius: 6px;
            box-sizing: border-box;
            font-size: 14px;
        }

        textarea {
            resize: vertical;
            min-height: 90px;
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

        .btn-secondary {
            background: #e5e7eb;
            color: #333;
        }

        .btn-warning {
            background: #fff1c2;
            color: #755600;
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

        .filter-form {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr auto;
            gap: 12px;
            align-items: end;
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 900px;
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

        .actions {
            display: flex;
            gap: 7px;
            flex-wrap: wrap;
        }

        @media(max-width: 750px) {
            .form-grid,
            .filter-form {
                grid-template-columns: 1fr;
            }

            .container {
                padding: 12px;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="container">

    <div class="page-header">
        <h1>Course Units Management</h1>
        <p>
            Manage academic units offered under each college course.
        </p>
    </div>

    <p style="margin-top:20px;">
        <a href="dashboard.php" class="btn btn-secondary">
            Back to Dashboard
        </a>
    </p>

    <?php if ($message !== ''): ?>
        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <!-- Add / Edit Unit -->
    <div class="panel">

        <h2>
            <?= $editUnit ? 'Edit Course Unit' : 'Add New Course Unit' ?>
        </h2>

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

                    <label>Semester</label>

                    <select name="semester">

                        <option value="">-- Select Semester --</option>

                        <?php
                        $semesters = [
                            'Semester 1',
                            'Semester 2',
                            'Semester 3',
                            'Semester 4',
                            'Term 1',
                            'Term 2',
                            'Term 3'
                        ];
                        ?>

                        <?php foreach ($semesters as $semester): ?>

                            <option
                                value="<?= e($semester) ?>"
                                <?= (
                                    ($editUnit['semester'] ?? '') === $semester
                                ) ? 'selected' : '' ?>
                            >
                                <?= e($semester) ?>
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

            <br>

            <button type="submit" class="btn btn-primary">
                <?= $editUnit ? 'Update Course Unit' : 'Add Course Unit' ?>
            </button>

            <?php if ($editUnit): ?>

                <a href="course_units.php" class="btn btn-secondary">
                    Cancel Editing
                </a>

            <?php endif; ?>

        </form>

    </div>

    <!-- Search and Filters -->
    <div class="panel">

        <h2>Search and Filter Course Units</h2>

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

                    <option value="Active"
                        <?= $filterStatus === 'Active' ? 'selected' : '' ?>>
                        Active
                    </option>

                    <option value="Inactive"
                        <?= $filterStatus === 'Inactive' ? 'selected' : '' ?>>
                        Inactive
                    </option>

                </select>

            </div>

            <div class="form-group">

                <button type="submit" class="btn btn-primary">
                    Filter
                </button>

                <a href="course_units.php" class="btn btn-secondary">
                    Reset
                </a>

            </div>

        </form>

    </div>

    <!-- Units Table -->
    <div class="panel">

        <h2>Registered Course Units</h2>

        <p>
            Total units displayed:
            <strong><?= count($units) ?></strong>
        </p>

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

                    <?php if ($units): ?>

                        <?php foreach ($units as $index => $unit): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td><?= e($unit['course_name']) ?></td>

                                <td><?= e($unit['unit_code']) ?></td>

                                <td><?= e($unit['unit_name']) ?></td>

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
                                                <?= $unit['unit_status'] === 'Active'
                                                    ? 'Deactivate'
                                                    : 'Activate' ?>
                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="7">
                                No course units found. Add your first course unit above.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

</body>
</html>
