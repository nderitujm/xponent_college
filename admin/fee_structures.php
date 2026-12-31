
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!function_exists('e')) {
    function e($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

function feePostString($key)
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

$message = $_SESSION['fee_message'] ?? '';
$messageType = $_SESSION['fee_message_type'] ?? 'success';

unset($_SESSION['fee_message'], $_SESSION['fee_message_type']);

if (!in_array($messageType, ['success', 'error'], true)) {
    $messageType = 'success';
}

$errors = [];

// --------------------------------------------------
// HANDLE FORM SUBMISSIONS
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !isset($_SESSION['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'], $submittedToken)
    ) {
        $errors[] = 'Invalid security token. Refresh the page and try again.';
    } else {

        $action = feePostString('action');

        // ------------------------------------------
        // ADD NEW FEE STRUCTURE
        // ------------------------------------------

        if ($action === 'add_fee') {

            $courseId = filter_var(
                $_POST['course_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $academicYear = feePostString('academic_year');
            $semester = feePostString('semester');
            $description = feePostString('fee_description');
            $amount = feePostString('amount');
            $dueDate = feePostString('due_date');

            // Validate course
            if ($courseId === false || $courseId === null || $courseId < 1) {
                $errors[] = 'Please select a valid course.';
            }

            // Validate academic year
            if (
                $academicYear === '' ||
                strlen($academicYear) > 20
            ) {
                $errors[] = 'Enter a valid academic year of up to 20 characters.';
            }

            // Validate semester
            $allowedSemesters = [
                'Semester 1',
                'Semester 2',
                'Semester 3',
                'Term 1',
                'Term 2',
                'Term 3',
                'Full Course'
            ];

            if (!in_array($semester, $allowedSemesters, true)) {
                $errors[] = 'Please select a valid semester or term.';
            }

            // Validate fee description
            if (
                $description === '' ||
                strlen($description) > 150
            ) {
                $errors[] = 'Enter a fee description of up to 150 characters.';
            }

            // Validate amount for DECIMAL(10,2)
            if (
                $amount === '' ||
                !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $amount) ||
                (float)$amount <= 0
            ) {
                $errors[] = 'Enter a valid amount greater than zero, with a maximum of two decimal places.';
            }

            // Validate due date
            if ($dueDate !== '') {

                $date = DateTime::createFromFormat('!Y-m-d', $dueDate);
                $dateErrors = DateTime::getLastErrors();

                if (
                    !$date ||
                    $date->format('Y-m-d') !== $dueDate ||
                    (
                        $dateErrors !== false &&
                        (
                            $dateErrors['warning_count'] > 0 ||
                            $dateErrors['error_count'] > 0
                        )
                    )
                ) {
                    $errors[] = 'Enter a valid payment due date.';
                }
            }

            if (empty($errors)) {

                try {

                    // Confirm that the selected course exists and is active
                    $courseCheck = $pdo->prepare("
                        SELECT id
                        FROM courses
                        WHERE id = ?
                          AND course_status = 'active'
                        LIMIT 1
                    ");

                    $courseCheck->execute([$courseId]);

                    if (!$courseCheck->fetchColumn()) {

                        $errors[] = 'The selected course is unavailable or inactive.';

                    } else {

                        // Check for an existing fee with the same details
                        $duplicateCheck = $pdo->prepare("
                            SELECT id
                            FROM fee_structures
                            WHERE course_id = ?
                              AND academic_year = ?
                              AND semester = ?
                              AND fee_description = ?
                            LIMIT 1
                        ");

                        $duplicateCheck->execute([
                            $courseId,
                            $academicYear,
                            $semester,
                            $description
                        ]);

                        if ($duplicateCheck->fetchColumn()) {

                            $errors[] = 'A fee structure with the same course, academic year, semester and description already exists.';

                        } else {

                            // Save the amount as a decimal string
                            $formattedAmount = number_format(
                                (float)$amount,
                                2,
                                '.',
                                ''
                            );

                            $stmt = $pdo->prepare("
                                INSERT INTO fee_structures
                                (
                                    course_id,
                                    academic_year,
                                    semester,
                                    fee_description,
                                    amount,
                                    due_date
                                )
                                VALUES (?, ?, ?, ?, ?, ?)
                            ");

                            $stmt->execute([
                                $courseId,
                                $academicYear,
                                $semester,
                                $description,
                                $formattedAmount,
                                $dueDate !== '' ? $dueDate : null
                            ]);

                            $_SESSION['fee_message'] =
                                'Fee structure added successfully.';

                            $_SESSION['fee_message_type'] = 'success';

                            header('Location: fee_structures.php');
                            exit;
                        }
                    }

                } catch (PDOException $exception) {

                    error_log(
                        'Fee structure insertion error: ' .
                        $exception->getMessage()
                    );

                    $errors[] = 'Unable to save the fee structure. Please try again.';
                }
            }

        }

        // ------------------------------------------
        // ACTIVATE OR DEACTIVATE FEE STRUCTURE
        // ------------------------------------------

        elseif ($action === 'change_status') {

            $feeId = filter_var(
                $_POST['fee_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $newStatus = feePostString('new_status');

            if (
                $feeId === false ||
                $feeId === null ||
                $feeId < 1 ||
                !in_array($newStatus, ['active', 'inactive'], true)
            ) {

                $errors[] = 'Invalid fee structure action.';

            } else {

                try {

                    // Confirm that the fee structure exists
                    $checkFee = $pdo->prepare("
                        SELECT id, status
                        FROM fee_structures
                        WHERE id = ?
                        LIMIT 1
                    ");

                    $checkFee->execute([$feeId]);
                    $existingFee = $checkFee->fetch(PDO::FETCH_ASSOC);

                    if (!$existingFee) {

                        $errors[] = 'The selected fee structure does not exist.';

                    } elseif ($existingFee['status'] === $newStatus) {

                        $_SESSION['fee_message'] =
                            'The fee structure already has that status.';

                        $_SESSION['fee_message_type'] = 'success';

                        header('Location: fee_structures.php');
                        exit;

                    } else {

                        $updateStmt = $pdo->prepare("
                            UPDATE fee_structures
                            SET status = ?
                            WHERE id = ?
                        ");

                        $updateStmt->execute([
                            $newStatus,
                            $feeId
                        ]);

                        $_SESSION['fee_message'] =
                            'Fee structure status updated successfully.';

                        $_SESSION['fee_message_type'] = 'success';

                        header('Location: fee_structures.php');
                        exit;
                    }

                } catch (PDOException $exception) {

                    error_log(
                        'Fee structure status error: ' .
                        $exception->getMessage()
                    );

                    $errors[] = 'Unable to update the fee structure. Please try again.';
                }
            }

        } else {

            $errors[] = 'Invalid request.';
        }
    }
}

// --------------------------------------------------
// LOAD ACTIVE COURSES
// --------------------------------------------------

$courseStmt = $pdo->query("
    SELECT id, course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name ASC
");

$courses = $courseStmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// LOAD ALL FEE STRUCTURES
// --------------------------------------------------

$feeStmt = $pdo->query("
    SELECT
        fs.id,
        fs.course_id,
        fs.academic_year,
        fs.semester,
        fs.fee_description,
        fs.amount,
        fs.due_date,
        fs.status,
        fs.created_at,
        c.course_name
    FROM fee_structures fs
    INNER JOIN courses c ON c.id = fs.course_id
    ORDER BY fs.created_at DESC, fs.id DESC
");

$feeStructures = $feeStmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// DASHBOARD STATISTICS
// --------------------------------------------------

$totalFees = count($feeStructures);
$activeFees = 0;
$inactiveFees = 0;

foreach ($feeStructures as $fee) {

    if ($fee['status'] === 'active') {
        $activeFees++;
    } else {
        $inactiveFees++;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Fee Structures | Xponent College Admin</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6fa;
            color: #243047;
        }

        .header {
            background: #10294b;
            color: white;
            padding: 20px 5%;
        }

        .header h2 {
            margin: 0;
        }

        .header p {
            margin: 6px 0 0;
            color: #d5dfec;
        }

        .container {
            width: 92%;
            max-width: 1200px;
            margin: 30px auto;
        }

        .top-links {
            margin-bottom: 20px;
        }

        .top-links a {
            color: #10294b;
            text-decoration: none;
            font-weight: bold;
        }

        .top-links a:hover {
            color: #c99b32;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 18px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            padding: 22px;
            border-radius: 9px;
            box-shadow: 0 2px 8px rgba(0,0,0,.05);
        }

        .stat-card h3 {
            margin: 0;
            color: #10294b;
            font-size: 28px;
        }

        .stat-card p {
            margin: 7px 0 0;
            color: #68758a;
        }

        .panel {
            background: white;
            padding: 25px;
            margin-bottom: 25px;
            border-radius: 9px;
            box-shadow: 0 2px 8px rgba(0,0,0,.05);
        }

        .panel h3 {
            margin-top: 0;
            color: #10294b;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 17px;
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
            font-weight: bold;
            font-size: 14px;
        }

        input,
        select {
            padding: 12px;
            border: 1px solid #ccd4df;
            border-radius: 5px;
            width: 100%;
            font-size: 14px;
        }

        input:focus,
        select:focus {
            outline: none;
            border-color: #c99b32;
            box-shadow: 0 0 0 2px rgba(201,155,50,.12);
        }

        button {
            border: none;
            padding: 11px 17px;
            border-radius: 5px;
            cursor: pointer;
            font-weight: bold;
        }

        .primary-btn {
            background: #c99b32;
            color: #10294b;
            margin-top: 18px;
        }

        .primary-btn:hover {
            background: #e0b54e;
        }

        .primary-btn:disabled {
            opacity: .6;
            cursor: not-allowed;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        th,
        td {
            padding: 13px;
            border-bottom: 1px solid #e7ebf0;
            text-align: left;
            font-size: 14px;
        }

        th {
            background: #10294b;
            color: white;
            white-space: nowrap;
        }

        tbody tr:hover {
            background: #f8f9fc;
        }

        .status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .status.active {
            background: #d9f5e3;
            color: #16743a;
        }

        .status.inactive {
            background: #eeeeee;
            color: #555555;
        }

        .small-btn {
            padding: 7px 11px;
            font-size: 12px;
            background: #e7edf5;
            color: #10294b;
        }

        .small-btn:hover {
            background: #d5dfec;
        }

        .message {
            padding: 13px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .message.success {
            background: #d9f5e3;
            color: #16743a;
        }

        .message.error {
            background: #fde2e2;
            color: #a51f1f;
        }

        .error ul {
            margin-bottom: 0;
        }

        .empty {
            padding: 25px;
            text-align: center;
            color: #68758a;
        }

        .form-note {
            color: #68758a;
            font-size: 12px;
            margin-top: 4px;
        }

        .currency {
            white-space: nowrap;
        }

        @media(max-width: 650px) {

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            .panel {
                padding: 17px;
            }

            .container {
                width: 94%;
                margin-top: 20px;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="header">

    <h2>Xponent Global Technical Training College</h2>

    <p>Fee Structure Management</p>

</div>

<div class="container">

    <div class="top-links">
        <a href="dashboard.php">&larr; Back to Admin Dashboard</a>
    </div>

    <?php if ($message): ?>

        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <?php if (!empty($errors)): ?>

        <div class="message error">

            <strong>Please correct the following:</strong>

            <ul>

                <?php foreach ($errors as $error): ?>

                    <li><?= e($error) ?></li>

                <?php endforeach; ?>

            </ul>

        </div>

    <?php endif; ?>

    <!-- STATISTICS -->

    <div class="stats">

        <div class="stat-card">
            <h3><?= $totalFees ?></h3>
            <p>Total Fee Items</p>
        </div>

        <div class="stat-card">
            <h3><?= $activeFees ?></h3>
            <p>Active Fee Items</p>
        </div>

        <div class="stat-card">
            <h3><?= $inactiveFees ?></h3>
            <p>Inactive Fee Items</p>
        </div>

        <div class="stat-card">
            <h3><?= count($courses) ?></h3>
            <p>Active Courses</p>
        </div>

    </div>

    <!-- ADD FEE STRUCTURE -->

    <div class="panel">

        <h3>Add New Fee Structure</h3>

        <form method="POST" action="fee_structures.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <input type="hidden" name="action" value="add_fee">

            <div class="form-grid">

                <div class="form-group">

                    <label for="course_id">Select Course</label>

                    <select name="course_id" id="course_id" required>

                        <option value="">Choose Course</option>

                        <?php foreach ($courses as $course): ?>

                            <option value="<?= (int)$course['id'] ?>">
                                <?= e($course['course_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label for="academic_year">Academic Year</label>

                    <input
                        type="text"
                        id="academic_year"
                        name="academic_year"
                        placeholder="e.g. 2027"
                        maxlength="20"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="semester">Semester / Term</label>

                    <select name="semester" id="semester" required>

                        <option value="">Select Period</option>
                        <option value="Semester 1">Semester 1</option>
                        <option value="Semester 2">Semester 2</option>
                        <option value="Semester 3">Semester 3</option>
                        <option value="Term 1">Term 1</option>
                        <option value="Term 2">Term 2</option>
                        <option value="Term 3">Term 3</option>
                        <option value="Full Course">Full Course</option>

                    </select>

                </div>

                <div class="form-group">

                    <label for="fee_description">Fee Description</label>

                    <input
                        type="text"
                        id="fee_description"
                        name="fee_description"
                        placeholder="e.g. Tuition Fee"
                        maxlength="150"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="amount">Amount (KES)</label>

                    <input
                        type="number"
                        id="amount"
                        name="amount"
                        min="0.01"
                        max="99999999.99"
                        step="0.01"
                        placeholder="e.g. 15000"
                        required
                    >

                    <span class="form-note">
                        Enter an amount with up to two decimal places.
                    </span>

                </div>

                <div class="form-group">

                    <label for="due_date">Payment Due Date</label>

                    <input
                        type="date"
                        id="due_date"
                        name="due_date"
                    >

                </div>

            </div>

            <button type="submit" class="primary-btn">
                Add Fee Structure
            </button>

        </form>

    </div>

    <!-- EXISTING FEE STRUCTURES -->

    <div class="panel">

        <h3>Existing Fee Structures</h3>

        <?php if (empty($feeStructures)): ?>

            <div class="empty">
                No fee structures have been added yet.
            </div>

        <?php else: ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>#</th>
                            <th>Course</th>
                            <th>Academic Year</th>
                            <th>Semester / Term</th>
                            <th>Description</th>
                            <th>Amount (KES)</th>
                            <th>Due Date</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($feeStructures as $index => $fee): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td><?= e($fee['course_name']) ?></td>

                                <td><?= e($fee['academic_year']) ?></td>

                                <td><?= e($fee['semester']) ?></td>

                                <td><?= e($fee['fee_description']) ?></td>

                                <td class="currency">
                                    <?= number_format((float)$fee['amount'], 2) ?>
                                </td>

                                <td>
                                    <?= $fee['due_date']
                                        ? e($fee['due_date'])
                                        : 'Not set' ?>
                                </td>

                                <td>

                                    <span class="status <?= e($fee['status']) ?>">
                                        <?= ucfirst(e($fee['status'])) ?>
                                    </span>

                                </td>

                                <td>

                                    <form
                                        method="POST"
                                        action="fee_structures.php"
                                        onsubmit="return confirm('Are you sure you want to change this fee structure status? Existing student invoices will not be changed.');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="change_status"
                                        >

                                        <input
                                            type="hidden"
                                            name="fee_id"
                                            value="<?= (int)$fee['id'] ?>"
                                        >

                                        <?php if ($fee['status'] === 'active'): ?>

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="inactive"
                                            >

                                            <button type="submit" class="small-btn">
                                                Deactivate
                                            </button>

                                        <?php else: ?>

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="active"
                                            >

                                            <button type="submit" class="small-btn">
                                                Activate
                                            </button>

                                        <?php endif; ?>

                                    </form>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </div>

</div>

</body>
</html>
