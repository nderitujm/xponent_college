
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!function_exists('e')) {
    function e($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$message = $_SESSION['billing_message'] ?? '';
$messageType = $_SESSION['billing_message_type'] ?? 'success';

unset($_SESSION['billing_message'], $_SESSION['billing_message_type']);

if (!in_array($messageType, ['success', 'error'], true)) {
    $messageType = 'success';
}

$errors = [];

// --------------------------------------------------
// GENERATE STUDENT INVOICES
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

        $feeId = filter_var(
            $_POST['fee_structure_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            $feeId === false ||
            $feeId === null ||
            $feeId < 1
        ) {

            $errors[] = 'Please select a valid fee structure.';

        } else {

            try {

                $pdo->beginTransaction();

                // ------------------------------------------
                // VERIFY AND LOCK SELECTED FEE STRUCTURE
                // ------------------------------------------

                $feeStmt = $pdo->prepare("
                    SELECT
                        fs.id,
                        fs.course_id,
                        fs.academic_year,
                        fs.semester,
                        fs.fee_description,
                        fs.amount,
                        fs.due_date,
                        c.course_name
                    FROM fee_structures fs
                    INNER JOIN courses c
                        ON c.id = fs.course_id
                    WHERE fs.id = ?
                      AND fs.status = 'active'
                      AND c.course_status = 'active'
                    LIMIT 1
                    FOR UPDATE
                ");

                $feeStmt->execute([$feeId]);

                $fee = $feeStmt->fetch(PDO::FETCH_ASSOC);

                if (!$fee) {
                    throw new RuntimeException(
                        'The selected fee structure is unavailable or inactive.'
                    );
                }

                // ------------------------------------------
                // VALIDATE FEE AMOUNT
                // ------------------------------------------

                if (
                    !is_numeric($fee['amount']) ||
                    (float)$fee['amount'] <= 0
                ) {
                    throw new RuntimeException(
                        'The selected fee structure has an invalid amount.'
                    );
                }

                // ------------------------------------------
                // FIND ELIGIBLE STUDENTS
                // ------------------------------------------

                $studentStmt = $pdo->prepare("
                    SELECT DISTINCT
                        sp.id AS student_id,
                        sp.admission_number,
                        u.full_name
                    FROM enrolments e
                    INNER JOIN student_profiles sp
                        ON sp.id = e.student_id
                    INNER JOIN users u
                        ON u.id = sp.user_id
                    WHERE e.course_id = ?
                      AND e.academic_year = ?
                      AND e.enrolment_status = 'active'
                      AND u.role = 'student'
                      AND u.account_status = 'active'
                      AND (
                          ? = 'Full Course'
                          OR e.semester = ?
                      )
                    ORDER BY u.full_name ASC
                ");

                $studentStmt->execute([
                    $fee['course_id'],
                    $fee['academic_year'],
                    $fee['semester'],
                    $fee['semester']
                ]);

                $students = $studentStmt->fetchAll(PDO::FETCH_ASSOC);

                if (empty($students)) {
                    throw new RuntimeException(
                        'No active students were found matching this course and academic period.'
                    );
                }

                // ------------------------------------------
                // PREPARE DUPLICATE CHECK
                // ------------------------------------------

                $duplicateStmt = $pdo->prepare("
                    SELECT id
                    FROM student_fee_invoices
                    WHERE student_id = ?
                      AND fee_structure_id = ?
                    LIMIT 1
                ");

                // ------------------------------------------
                // PREPARE INVOICE INSERT
                // ------------------------------------------

                $insertStmt = $pdo->prepare("
                    INSERT INTO student_fee_invoices
                    (
                        student_id,
                        fee_structure_id,
                        invoice_number,
                        description,
                        amount_due,
                        invoice_date,
                        due_date,
                        status
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'unpaid')
                ");

                $created = 0;
                $skipped = 0;

                $invoiceDate = date('Y-m-d');

                $description = $fee['fee_description'] .
                    ' - ' . $fee['course_name'] .
                    ' - ' . $fee['semester'];

                $formattedAmount = number_format(
                    (float)$fee['amount'],
                    2,
                    '.',
                    ''
                );

                // ------------------------------------------
                // GENERATE INVOICES
                // ------------------------------------------

                foreach ($students as $student) {

                    // Check whether this student already has
                    // an invoice for this exact fee structure.

                    $duplicateStmt->execute([
                        $student['student_id'],
                        $fee['id']
                    ]);

                    if ($duplicateStmt->fetchColumn()) {
                        $skipped++;
                        continue;
                    }

                    // Generate a stronger random invoice number.
                    $invoiceNumber = 'XGTTC-INV-' .
                        date('Y') . '-' .
                        strtoupper(bin2hex(random_bytes(8)));

                    $insertStmt->execute([
                        $student['student_id'],
                        $fee['id'],
                        $invoiceNumber,
                        $description,
                        $formattedAmount,
                        $invoiceDate,
                        $fee['due_date']
                    ]);

                    $created++;
                }

                // ------------------------------------------
                // COMMIT TRANSACTION
                // ------------------------------------------

                $pdo->commit();

                $_SESSION['billing_message'] =
                    $created . ' invoice(s) generated successfully. ' .
                    $skipped . ' duplicate invoice(s) skipped.';

                $_SESSION['billing_message_type'] = 'success';

                header('Location: student_billing.php');
                exit;

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($exception instanceof RuntimeException) {

                    $errors[] = $exception->getMessage();

                } else {

                    error_log(
                        'Student billing error: ' .
                        $exception->getMessage()
                    );

                    $errors[] = 'Unable to generate invoices. Please try again.';
                }
            }
        }
    }
}

// --------------------------------------------------
// LOAD ACTIVE FEE STRUCTURES
// --------------------------------------------------

$feeStmt = $pdo->query("
    SELECT
        fs.id,
        fs.academic_year,
        fs.semester,
        fs.fee_description,
        fs.amount,
        fs.due_date,
        c.course_name
    FROM fee_structures fs
    INNER JOIN courses c
        ON c.id = fs.course_id
    WHERE fs.status = 'active'
      AND c.course_status = 'active'
    ORDER BY
        c.course_name ASC,
        fs.academic_year DESC,
        fs.semester ASC,
        fs.fee_description ASC
");

$feeStructures = $feeStmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// ALL-TIME FINANCIAL STATISTICS
// --------------------------------------------------

// Important: These statistics include ALL invoices,
// not just the 100 invoices displayed in the table.

$statsStmt = $pdo->query("
    SELECT
        COUNT(i.id) AS total_invoices,

        COALESCE(
            SUM(i.amount_due),
            0
        ) AS total_billed,

        COALESCE(
            SUM(COALESCE(p.amount_paid, 0)),
            0
        ) AS total_paid,

        COALESCE(
            SUM(
                GREATEST(
                    i.amount_due - COALESCE(p.amount_paid, 0),
                    0
                )
            ),
            0
        ) AS total_balance

    FROM student_fee_invoices i

    LEFT JOIN (
        SELECT
            invoice_id,
            SUM(amount_paid) AS amount_paid
        FROM student_fee_payments
        GROUP BY invoice_id
    ) p ON p.invoice_id = i.id
");

$statistics = $statsStmt->fetch(PDO::FETCH_ASSOC);

$totalInvoices = (int)$statistics['total_invoices'];
$totalBilled = (float)$statistics['total_billed'];
$totalPaid = (float)$statistics['total_paid'];
$totalBalance = (float)$statistics['total_balance'];

// --------------------------------------------------
// LOAD RECENT INVOICES
// --------------------------------------------------

$invoiceStmt = $pdo->query("
    SELECT
        i.id,
        i.invoice_number,
        i.description,
        i.amount_due,
        i.invoice_date,
        i.due_date,
        i.status,
        sp.admission_number,
        u.full_name,

        COALESCE(
            p.amount_paid,
            0
        ) AS amount_paid

    FROM student_fee_invoices i

    INNER JOIN student_profiles sp
        ON sp.id = i.student_id

    INNER JOIN users u
        ON u.id = sp.user_id

    LEFT JOIN (
        SELECT
            invoice_id,
            SUM(amount_paid) AS amount_paid
        FROM student_fee_payments
        GROUP BY invoice_id
    ) p ON p.invoice_id = i.id

    ORDER BY i.id DESC
    LIMIT 100
");

$invoices = $invoiceStmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Student Billing | Xponent College</title>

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
            padding: 22px 5%;
        }

        .header h2 {
            margin: 0;
        }

        .header p {
            color: #d5dfec;
            margin-bottom: 0;
        }

        .container {
            width: 92%;
            max-width: 1250px;
            margin: 30px auto;
        }

        .back {
            display: inline-block;
            margin-bottom: 20px;
            color: #10294b;
            text-decoration: none;
            font-weight: bold;
        }

        .back:hover {
            color: #c99b32;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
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
            color: #10294b;
            font-size: 23px;
            margin: 0;
            overflow-wrap: anywhere;
        }

        .stat-card p {
            color: #68758a;
            margin-bottom: 0;
        }

        .panel {
            background: white;
            padding: 25px;
            border-radius: 9px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,.05);
        }

        .panel h3 {
            margin-top: 0;
            color: #10294b;
        }

        .form-group {
            margin-bottom: 18px;
        }

        label {
            display: block;
            margin-bottom: 8px;
            font-weight: bold;
        }

        select {
            width: 100%;
            max-width: 650px;
            padding: 13px;
            border: 1px solid #ccd4df;
            border-radius: 5px;
            font-size: 14px;
        }

        select:focus {
            outline: none;
            border-color: #c99b32;
        }

        button {
            border: none;
            background: #c99b32;
            color: #10294b;
            padding: 12px 20px;
            border-radius: 5px;
            font-weight: bold;
            cursor: pointer;
        }

        button:hover {
            background: #e0b54e;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 1050px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 13px;
            border-bottom: 1px solid #e7ebf0;
            text-align: left;
            font-size: 13px;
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
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status.unpaid {
            background: #fde2e2;
            color: #a51f1f;
        }

        .status.partially_paid {
            background: #fff0ce;
            color: #805600;
        }

        .status.paid {
            background: #d9f5e3;
            color: #16743a;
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

        .empty {
            padding: 25px;
            text-align: center;
            color: #68758a;
        }

        .description {
            color: #68758a;
            line-height: 1.6;
        }

        .note {
            padding: 13px;
            background: #f4f6fa;
            border-left: 4px solid #c99b32;
            color: #536176;
            margin-top: 15px;
            font-size: 13px;
            line-height: 1.6;
        }

        @media(max-width: 600px) {

            .panel {
                padding: 17px;
            }

            .container {
                width: 94%;
            }

            .stat-card h3 {
                font-size: 20px;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="header">

    <h2>Xponent Global Technical Training College</h2>

    <p>Student Billing and Invoice Management</p>

</div>

<div class="container">

    <a href="dashboard.php" class="back">
        &larr; Back to Admin Dashboard
    </a>

    <?php if ($message): ?>

        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <?php if (!empty($errors)): ?>

        <div class="message error">

            <strong>Unable to complete the request:</strong>

            <?php foreach ($errors as $error): ?>

                <p><?= e($error) ?></p>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

    <!-- FINANCIAL STATISTICS -->

    <div class="stats">

        <div class="stat-card">

            <h3><?= number_format($totalInvoices) ?></h3>

            <p>Total Invoices</p>

        </div>

        <div class="stat-card">

            <h3>KES <?= number_format($totalBilled, 2) ?></h3>

            <p>Total Billed</p>

        </div>

        <div class="stat-card">

            <h3>KES <?= number_format($totalPaid, 2) ?></h3>

            <p>Total Payments Received</p>

        </div>

        <div class="stat-card">

            <h3>KES <?= number_format($totalBalance, 2) ?></h3>

            <p>Outstanding Balance</p>

        </div>

    </div>

    <!-- GENERATE INVOICES -->

    <div class="panel">

        <h3>Generate Student Invoices</h3>

        <p class="description">
            Select an active fee structure. The system will generate
            invoices for students actively enrolled in the matching
            course and academic period.
        </p>

        <form method="POST" action="student_billing.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <div class="form-group">

                <label for="fee_structure_id">
                    Select Fee Structure
                </label>

                <select
                    name="fee_structure_id"
                    id="fee_structure_id"
                    required
                >

                    <option value="">
                        Choose a fee structure
                    </option>

                    <?php foreach ($feeStructures as $fee): ?>

                        <option value="<?= (int)$fee['id'] ?>">

                            <?= e($fee['course_name']) ?>
                            |
                            <?= e($fee['academic_year']) ?>
                            |
                            <?= e($fee['semester']) ?>
                            |
                            <?= e($fee['fee_description']) ?>
                            |
                            KES <?= number_format((float)$fee['amount'], 2) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <button type="submit">
                Generate Invoices
            </button>

        </form>

        <?php if (empty($feeStructures)): ?>

            <div class="empty">
                No active fee structures are available.
                Add one before generating invoices.
            </div>

        <?php endif; ?>

        <div class="note">
            Existing invoices are not generated again for the same student
            and fee structure. Generating invoices does not record payments
            or change existing financial records.
        </div>

    </div>

    <!-- RECENT INVOICES -->

    <div class="panel">

        <h3>Recently Generated Invoices</h3>

        <p class="description">
            Showing the latest 100 invoices. The financial statistics
            above include all invoices.
        </p>

        <?php if (empty($invoices)): ?>

            <div class="empty">
                No student invoices have been generated yet.
            </div>

        <?php else: ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>Invoice Number</th>
                            <th>Admission Number</th>
                            <th>Student</th>
                            <th>Description</th>
                            <th>Amount Due</th>
                            <th>Amount Paid</th>
                            <th>Balance</th>
                            <th>Invoice Date</th>
                            <th>Due Date</th>
                            <th>Status</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($invoices as $invoice): ?>

                            <?php
                            $invoiceAmount = (float)$invoice['amount_due'];
                            $amountPaid = (float)$invoice['amount_paid'];

                            $balance = max(
                                0,
                                $invoiceAmount - $amountPaid
                            );
                            ?>

                            <tr>

                                <td>
                                    <?= e($invoice['invoice_number']) ?>
                                </td>

                                <td>
                                    <?= e($invoice['admission_number']) ?>
                                </td>

                                <td>
                                    <?= e($invoice['full_name']) ?>
                                </td>

                                <td>
                                    <?= e($invoice['description']) ?>
                                </td>

                                <td>
                                    <?= number_format($invoiceAmount, 2) ?>
                                </td>

                                <td>
                                    <?= number_format($amountPaid, 2) ?>
                                </td>

                                <td>
                                    <?= number_format($balance, 2) ?>
                                </td>

                                <td>
                                    <?= e($invoice['invoice_date']) ?>
                                </td>

                                <td>
                                    <?= $invoice['due_date']
                                        ? e($invoice['due_date'])
                                        : 'Not set' ?>
                                </td>

                                <td>

                                    <span class="status <?= e($invoice['status']) ?>">
                                        <?= ucfirst(str_replace(
                                            '_',
                                            ' ',
                                            $invoice['status']
                                        )) ?>
                                    </span>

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
