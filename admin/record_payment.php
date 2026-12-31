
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

/**
 * Convert a valid database decimal amount into integer cents.
 * Avoids floating-point calculations when checking balances.
 */
function amountToCents($amount)
{
    $amount = (string)$amount;

    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $amount)) {
        throw new RuntimeException('An invalid financial amount was encountered.');
    }

    $parts = explode('.', $amount, 2);

    $whole = (int)$parts[0];
    $fraction = isset($parts[1])
        ? str_pad($parts[1], 2, '0')
        : '00';

    return ($whole * 100) + (int)$fraction;
}

/**
 * Format integer cents as a monetary amount.
 */
function formatCents($cents)
{
    return number_format($cents / 100, 2, '.', ',');
}

$message = $_SESSION['payment_message'] ?? '';
$messageType = $_SESSION['payment_message_type'] ?? 'success';

unset(
    $_SESSION['payment_message'],
    $_SESSION['payment_message_type']
);

if (!in_array($messageType, ['success', 'error'], true)) {
    $messageType = 'success';
}

$errors = [];

// --------------------------------------------------
// PROCESS PAYMENT SUBMISSION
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

        $invoiceId = filter_var(
            $_POST['invoice_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $amountInput = $_POST['amount_paid'] ?? '';
        $paymentMethod = $_POST['payment_method'] ?? '';
        $reference = trim($_POST['transaction_reference'] ?? '');
        $notes = trim($_POST['notes'] ?? '');

        $allowedMethods = [
            'cash',
            'mpesa',
            'bank',
            'other'
        ];

        // ------------------------------------------
        // VALIDATE INVOICE ID
        // ------------------------------------------

        if (
            $invoiceId === false ||
            $invoiceId === null ||
            $invoiceId < 1
        ) {
            $errors[] = 'Please select a valid invoice.';
        }

        // ------------------------------------------
        // VALIDATE PAYMENT AMOUNT
        // ------------------------------------------

        $amountCents = null;

        if (
            !is_string($amountInput) ||
            !preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/', $amountInput)
        ) {
            $errors[] = 'Enter a valid payment amount with no more than two decimal places. Maximum: KES 99,999,999.99.';

        } else {

            $amountCents = amountToCents($amountInput);

            if ($amountCents <= 0) {
                $errors[] = 'Payment amount must be greater than zero.';
            }
        }

        // ------------------------------------------
        // VALIDATE PAYMENT METHOD
        // ------------------------------------------

        if (
            !is_string($paymentMethod) ||
            !in_array($paymentMethod, $allowedMethods, true)
        ) {
            $errors[] = 'Select a valid payment method.';
        }

        // ------------------------------------------
        // VALIDATE REFERENCE AND NOTES
        // ------------------------------------------

        if (strlen($reference) > 100) {
            $errors[] = 'Transaction reference cannot exceed 100 characters.';
        }

        if (strlen($notes) > 5000) {
            $errors[] = 'Notes cannot exceed 5,000 characters.';
        }

        // ------------------------------------------
        // PROCESS VALID PAYMENT
        // ------------------------------------------

        if (empty($errors)) {

            try {

                // The admin authentication session uses user_id.
                $recordedBy = filter_var(
                    $_SESSION['user_id'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (
                    $recordedBy === false ||
                    $recordedBy === null ||
                    $recordedBy < 1
                ) {
                    throw new RuntimeException(
                        'Administrator session could not be verified. Please log in again.'
                    );
                }

                $pdo->beginTransaction();

                // --------------------------------------
                // LOCK AND VERIFY INVOICE
                // --------------------------------------

                $invoiceStmt = $pdo->prepare("
                    SELECT
                        id,
                        invoice_number,
                        amount_due,
                        status
                    FROM student_fee_invoices
                    WHERE id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $invoiceStmt->execute([$invoiceId]);

                $invoice = $invoiceStmt->fetch(PDO::FETCH_ASSOC);

                if (!$invoice) {
                    throw new RuntimeException(
                        'The selected invoice does not exist.'
                    );
                }

                if (
                    !in_array(
                        $invoice['status'],
                        ['unpaid', 'partially_paid'],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'This invoice is not available for payment.'
                    );
                }

                // --------------------------------------
                // CALCULATE OUTSTANDING BALANCE
                // --------------------------------------

                $amountDueCents = amountToCents(
                    $invoice['amount_due']
                );

                if ($amountDueCents <= 0) {
                    throw new RuntimeException(
                        'This invoice has an invalid amount due.'
                    );
                }

                $paidStmt = $pdo->prepare("
                    SELECT COALESCE(SUM(amount_paid), 0)
                    FROM student_fee_payments
                    WHERE invoice_id = ?
                ");

                $paidStmt->execute([$invoiceId]);

                $alreadyPaidCents = amountToCents(
                    $paidStmt->fetchColumn()
                );

                $balanceCents = $amountDueCents - $alreadyPaidCents;

                if ($balanceCents <= 0) {
                    throw new RuntimeException(
                        'This invoice has already been fully paid.'
                    );
                }

                if ($amountCents > $balanceCents) {
                    throw new RuntimeException(
                        'Payment exceeds the outstanding balance of KES ' .
                        formatCents($balanceCents) . '.'
                    );
                }

                // --------------------------------------
                // GENERATE AND INSERT UNIQUE RECEIPT
                // --------------------------------------

                $paymentId = null;

                $insertStmt = $pdo->prepare("
                    INSERT INTO student_fee_payments
                    (
                        invoice_id,
                        receipt_number,
                        amount_paid,
                        payment_method,
                        transaction_reference,
                        payment_date,
                        recorded_by,
                        notes
                    )
                    VALUES (?, ?, ?, ?, ?, NOW(), ?, ?)
                ");

                $formattedAmount = sprintf(
                    '%d.%02d',
                    intdiv($amountCents, 100),
                    $amountCents % 100
                );

                // Retry if the database reports a duplicate receipt number.
                for ($attempt = 1; $attempt <= 5; $attempt++) {

                    $receiptNumber = 'XGTTC-RCP-' .
                        date('Y') . '-' .
                        strtoupper(bin2hex(random_bytes(8)));

                    try {

                        $insertStmt->execute([
                            $invoiceId,
                            $receiptNumber,
                            $formattedAmount,
                            $paymentMethod,
                            $reference !== '' ? $reference : null,
                            $recordedBy,
                            $notes !== '' ? $notes : null
                        ]);

                        $paymentId = (int)$pdo->lastInsertId();

                        break;

                    } catch (PDOException $insertException) {

                        $errorCode = $insertException->errorInfo[1] ?? null;

                        // MySQL/MariaDB duplicate-key error.
                        if ((int)$errorCode === 1062 && $attempt < 5) {
                            continue;
                        }

                        throw $insertException;
                    }
                }

                if (!$paymentId) {
                    throw new RuntimeException(
                        'Unable to generate a unique receipt number. Please try again.'
                    );
                }

                // --------------------------------------
                // UPDATE INVOICE PAYMENT STATUS
                // --------------------------------------

                $newTotalPaidCents = $alreadyPaidCents + $amountCents;

                $newStatus = (
                    $newTotalPaidCents >= $amountDueCents
                )
                    ? 'paid'
                    : 'partially_paid';

                $updateStmt = $pdo->prepare("
                    UPDATE student_fee_invoices
                    SET status = ?
                    WHERE id = ?
                ");

                $updateStmt->execute([
                    $newStatus,
                    $invoiceId
                ]);

                // --------------------------------------
                // COMMIT PAYMENT
                // --------------------------------------

                $pdo->commit();

                // Redirect to the actual payment receipt.
                header(
                    'Location: payment_receipt.php?id=' .
                    $paymentId
                );

                exit;

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($exception instanceof RuntimeException) {

                    $errors[] = $exception->getMessage();

                } else {

                    error_log(
                        'Payment recording error: ' .
                        $exception->getMessage()
                    );

                    $errors[] = 'Unable to record payment. Please try again.';
                }
            }
        }
    }
}

// --------------------------------------------------
// LOAD INVOICES WITH OUTSTANDING BALANCES
// --------------------------------------------------

$invoiceStmt = $pdo->query("
    SELECT
        i.id,
        i.invoice_number,
        i.description,
        i.amount_due,
        i.status,
        sp.admission_number,
        u.full_name,

        COALESCE(p.amount_paid, 0) AS amount_paid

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

    WHERE i.status IN ('unpaid', 'partially_paid')

    ORDER BY i.id DESC
");

$allInvoices = $invoiceStmt->fetchAll(PDO::FETCH_ASSOC);

// Remove any invoices whose actual outstanding balance is zero.
$invoices = [];

foreach ($allInvoices as $invoice) {

    $dueCents = amountToCents($invoice['amount_due']);
    $paidCents = amountToCents($invoice['amount_paid']);

    $balanceCents = $dueCents - $paidCents;

    if ($balanceCents > 0) {

        $invoice['balance_cents'] = $balanceCents;

        $invoices[] = $invoice;
    }
}

// --------------------------------------------------
// LOAD RECENT PAYMENT RECORDS
// --------------------------------------------------

$paymentStmt = $pdo->query("
    SELECT
        p.id,
        p.receipt_number,
        p.amount_paid,
        p.payment_method,
        p.transaction_reference,
        p.payment_date,
        i.invoice_number,
        u.full_name,
        sp.admission_number

    FROM student_fee_payments p

    INNER JOIN student_fee_invoices i
        ON i.id = p.invoice_id

    INNER JOIN student_profiles sp
        ON sp.id = i.student_id

    INNER JOIN users u
        ON u.id = sp.user_id

    ORDER BY p.id DESC

    LIMIT 50
");

$payments = $paymentStmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Record Payments | Xponent College</title>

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
            max-width: 1200px;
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
            font-weight: bold;
            margin-bottom: 8px;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccd4df;
            border-radius: 5px;
            font-size: 14px;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: none;
            border-color: #c99b32;
        }

        textarea {
            min-height: 90px;
            resize: vertical;
        }

        .primary-btn {
            border: none;
            background: #c99b32;
            color: #10294b;
            padding: 12px 20px;
            border-radius: 5px;
            font-weight: bold;
            cursor: pointer;
        }

        .primary-btn:hover {
            background: #e0b54e;
        }

        .message {
            padding: 13px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .success {
            background: #d9f5e3;
            color: #16743a;
        }

        .error {
            background: #fde2e2;
            color: #a51f1f;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 13px;
            text-align: left;
            border-bottom: 1px solid #e7ebf0;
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

        .receipt-link {
            color: #10294b;
            font-weight: bold;
            text-decoration: none;
        }

        .receipt-link:hover {
            color: #c99b32;
        }

        .empty {
            padding: 20px;
            text-align: center;
            color: #68758a;
        }

        .note {
            padding: 13px;
            background: #f4f6fa;
            border-left: 4px solid #c99b32;
            color: #536176;
            font-size: 13px;
            line-height: 1.6;
            margin-bottom: 18px;
        }

        @media(max-width: 600px) {

            .panel {
                padding: 17px;
            }

            .container {
                width: 94%;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="header">

    <h2>Xponent Global Technical Training College</h2>

    <p>Payment Management</p>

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

            <strong>Unable to complete payment:</strong>

            <?php foreach ($errors as $error): ?>

                <p><?= e($error) ?></p>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

    <div class="panel">

        <h3>Record Student Payment</h3>

        <div class="note">
            Payments are recorded against the selected invoice.
            Partial payments are supported. The system automatically
            updates the invoice status and generates a receipt.
        </div>

        <?php if (empty($invoices)): ?>

            <div class="empty">
                There are no outstanding invoices available for payment.
            </div>

        <?php else: ?>

            <form method="POST" action="record_payment.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['csrf_token']) ?>"
                >

                <div class="form-group">

                    <label for="invoice_id">
                        Select Student Invoice
                    </label>

                    <select name="invoice_id" id="invoice_id" required>

                        <option value="">
                            Choose an invoice
                        </option>

                        <?php foreach ($invoices as $invoice): ?>

                            <option
                                value="<?= (int)$invoice['id'] ?>"
                                data-balance="<?= e(number_format($invoice['balance_cents'] / 100, 2, '.', '')) ?>"
                            >

                                <?= e($invoice['invoice_number']) ?>
                                |
                                <?= e($invoice['full_name']) ?>
                                |
                                <?= e($invoice['admission_number']) ?>
                                |
                                Balance: KES
                                <?= formatCents($invoice['balance_cents']) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label for="balance_display">
                        Outstanding Balance (KES)
                    </label>

                    <input
                        type="text"
                        id="balance_display"
                        readonly
                        placeholder="Select an invoice first"
                    >

                </div>

                <div class="form-group">

                    <label for="amount_paid">
                        Amount Paid (KES)
                    </label>

                    <input
                        type="number"
                        name="amount_paid"
                        id="amount_paid"
                        min="0.01"
                        max="99999999.99"
                        step="0.01"
                        required
                        placeholder="Enter amount received"
                    >

                </div>

                <div class="form-group">

                    <label for="payment_method">
                        Payment Method
                    </label>

                    <select
                        name="payment_method"
                        id="payment_method"
                        required
                    >

                        <option value="">
                            Select payment method
                        </option>

                        <option value="cash">Cash</option>
                        <option value="mpesa">M-Pesa</option>
                        <option value="bank">Bank</option>
                        <option value="other">Other</option>

                    </select>

                </div>

                <div class="form-group">

                    <label for="transaction_reference">
                        Transaction Reference
                    </label>

                    <input
                        type="text"
                        name="transaction_reference"
                        id="transaction_reference"
                        maxlength="100"
                        placeholder="M-Pesa code or bank reference (if applicable)"
                    >

                </div>

                <div class="form-group">

                    <label for="notes">
                        Notes (Optional)
                    </label>

                    <textarea
                        name="notes"
                        id="notes"
                        maxlength="5000"
                        placeholder="Additional payment information"
                    ></textarea>

                </div>

                <button type="submit" class="primary-btn">
                    Record Payment and Generate Receipt
                </button>

            </form>

        <?php endif; ?>

    </div>

    <div class="panel">

        <h3>Recent Payments</h3>

        <?php if (empty($payments)): ?>

            <div class="empty">
                No payments have been recorded yet.
            </div>

        <?php else: ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>Receipt Number</th>
                            <th>Student</th>
                            <th>Admission Number</th>
                            <th>Invoice Number</th>
                            <th>Amount (KES)</th>
                            <th>Method</th>
                            <th>Reference</th>
                            <th>Date</th>
                            <th>Receipt</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($payments as $payment): ?>

                            <tr>

                                <td>
                                    <?= e($payment['receipt_number']) ?>
                                </td>

                                <td>
                                    <?= e($payment['full_name']) ?>
                                </td>

                                <td>
                                    <?= e($payment['admission_number']) ?>
                                </td>

                                <td>
                                    <?= e($payment['invoice_number']) ?>
                                </td>

                                <td>
                                    <?= number_format((float)$payment['amount_paid'], 2) ?>
                                </td>

                                <td>
                                    <?= e(ucfirst($payment['payment_method'])) ?>
                                </td>

                                <td>
                                    <?= e($payment['transaction_reference'] ?: '-') ?>
                                </td>

                                <td>
                                    <?= e($payment['payment_date']) ?>
                                </td>

                                <td>

                                    <a
                                        class="receipt-link"
                                        href="payment_receipt.php?id=<?= (int)$payment['id'] ?>"
                                        target="_blank"
                                    >
                                        View Receipt
                                    </a>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </div>

</div>

<script>
const invoiceSelect = document.getElementById('invoice_id');
const balanceDisplay = document.getElementById('balance_display');
const amountInput = document.getElementById('amount_paid');

if (invoiceSelect && balanceDisplay && amountInput) {

    invoiceSelect.addEventListener('change', function () {

        const option = this.options[this.selectedIndex];

        if (!option.value) {

            balanceDisplay.value = '';

            amountInput.removeAttribute('max');

            return;
        }

        const balance = option.dataset.balance;

        balanceDisplay.value = 'KES ' + Number(balance).toLocaleString(
            'en-KE',
            {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }
        );

        amountInput.max = balance;
    });
}
</script>

</body>
</html>
