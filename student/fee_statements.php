```php
<?php

require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function money($amount)
{
    return 'KSh ' . number_format((float)$amount, 2);
}

function moneyCents($cents)
{
    return 'KSh ' . number_format($cents / 100, 2);
}

function toCents($amount)
{
    return (int)round((float)$amount * 100);
}

function displayDate($date, $includeTime = false)
{
    if (empty($date)) {
        return 'Not specified';
    }

    $timestamp = strtotime($date);

    if (!$timestamp) {
        return $date;
    }

    return date(
        $includeTime ? 'd M Y, h:i A' : 'd M Y',
        $timestamp
    );
}

// Logged-in student's user ID
$studentUserId = (int)$_SESSION['student_user_id'];

$studentName = $studentUser['full_name'] ?? 'Student';

if ($studentUserId < 1) {
    http_response_code(403);
    exit('Unauthorized access.');
}

// Retrieve invoices belonging only to this student
$stmt = $pdo->prepare("
    SELECT
        inv.id,
        inv.invoice_number,
        inv.description,
        inv.amount_due,
        inv.invoice_date,
        inv.due_date,
        inv.status,

        COALESCE(pay.total_paid, 0) AS total_paid

    FROM student_profiles sp

    INNER JOIN student_fee_invoices inv
        ON inv.student_id = sp.id

    LEFT JOIN (
        SELECT
            invoice_id,
            SUM(amount_paid) AS total_paid
        FROM student_fee_payments
        GROUP BY invoice_id
    ) pay
        ON pay.invoice_id = inv.id

    WHERE sp.user_id = ?

    ORDER BY inv.invoice_date DESC, inv.id DESC
");

$stmt->execute([$studentUserId]);

$invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate financial summary using cents
$totalInvoicedCents = 0;
$totalPaidCents = 0;
$totalBalanceCents = 0;

foreach ($invoices as &$invoice) {

    $invoiceAmountCents = toCents($invoice['amount_due']);
    $paidAmountCents = toCents($invoice['total_paid']);

    $balanceCents = max(
        0,
        $invoiceAmountCents - $paidAmountCents
    );

    $invoice['amount_due_cents'] = $invoiceAmountCents;
    $invoice['total_paid_cents'] = $paidAmountCents;
    $invoice['balance_cents'] = $balanceCents;

    $totalInvoicedCents += $invoiceAmountCents;
    $totalPaidCents += $paidAmountCents;
    $totalBalanceCents += $balanceCents;
}

unset($invoice);

// Retrieve payment history belonging only to this student
$stmt = $pdo->prepare("
    SELECT
        p.id,
        p.receipt_number,
        p.amount_paid,
        p.payment_method,
        p.transaction_reference,
        p.payment_date,

        inv.invoice_number,
        inv.description

    FROM student_profiles sp

    INNER JOIN student_fee_invoices inv
        ON inv.student_id = sp.id

    INNER JOIN student_fee_payments p
        ON p.invoice_id = inv.id

    WHERE sp.user_id = ?

    ORDER BY p.payment_date DESC, p.id DESC
");

$stmt->execute([$studentUserId]);

$payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalInvoices = count($invoices);
$totalTransactions = count($payments);

$today = date('Y-m-d');

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Fee Statements | Xponent Global</title>

<style>

:root {
    --navy: #10243a;
    --navy-light: #193653;
    --gold: #c99a24;
    --background: #f3f5f9;
    --white: #ffffff;
    --text: #26364a;
    --muted: #778397;
    --border: #e9edf3;
    --green: #16834a;
    --red: #c0392b;
}

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: Arial, sans-serif;
    background: var(--background);
    color: var(--text);
}

/* HEADER */

.header {
    background: var(--navy);
    color: white;
    padding: 22px 35px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h2 {
    color: var(--gold);
    font-size: 21px;
}

.header p {
    color: #d4dce7;
    font-size: 12px;
    margin-top: 5px;
}

.back-link {
    background: var(--gold);
    color: var(--navy);
    text-decoration: none;
    padding: 11px 17px;
    border-radius: 6px;
    font-size: 13px;
    font-weight: bold;
}

.back-link:hover {
    background: white;
}

/* CONTAINER */

.container {
    max-width: 1250px;
    margin: 30px auto;
    padding: 20px;
}

/* INTRO */

.intro {
    background: white;
    padding: 25px;
    border-radius: 10px;
    margin-bottom: 25px;
    border: 1px solid var(--border);
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.intro h1 {
    color: var(--navy);
    font-size: 23px;
    margin-bottom: 10px;
}

.intro p {
    color: var(--muted);
    line-height: 1.7;
    font-size: 14px;
}

/* SUMMARY CARDS */

.summary-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
    margin-bottom: 30px;
}

.summary-card {
    background: white;
    padding: 23px;
    border-radius: 10px;
    border: 1px solid var(--border);
    border-top: 4px solid var(--gold);
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.summary-card p {
    color: var(--muted);
    font-size: 12px;
    font-weight: bold;
    margin-bottom: 13px;
}

.summary-card h2 {
    color: var(--navy);
    font-size: 21px;
    overflow-wrap: anywhere;
}

.summary-card.paid {
    border-top-color: var(--green);
}

.summary-card.balance {
    border-top-color: var(--red);
}

/* SECTION */

.section {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    margin-bottom: 28px;
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
    overflow: hidden;
}

.section-header {
    padding: 22px 25px;
    border-bottom: 1px solid var(--border);
}

.section-header h2 {
    color: var(--navy);
    font-size: 18px;
}

.section-header p {
    color: var(--muted);
    font-size: 12px;
    margin-top: 6px;
}

/* TABLE */

.table-wrapper {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

thead {
    background: #f7f8fb;
}

th {
    color: var(--navy);
    text-align: left;
    font-size: 11px;
    padding: 15px;
    white-space: nowrap;
}

td {
    padding: 16px 15px;
    border-top: 1px solid var(--border);
    font-size: 12px;
    color: #566477;
    vertical-align: middle;
}

td strong {
    color: var(--navy);
}

.invoice-number {
    color: var(--navy);
    font-weight: bold;
}

.amount {
    font-weight: bold;
    color: var(--navy);
    white-space: nowrap;
}

.balance-amount {
    color: var(--red);
    font-weight: bold;
    white-space: nowrap;
}

.paid-amount {
    color: var(--green);
    font-weight: bold;
    white-space: nowrap;
}

/* RECEIPT BUTTON */

.receipt-link {
    display: inline-block;
    padding: 8px 12px;
    background: var(--navy);
    color: white;
    text-decoration: none;
    border-radius: 5px;
    font-size: 11px;
    font-weight: bold;
    white-space: nowrap;
    transition: 0.2s;
}

.receipt-link:hover {
    background: var(--gold);
    color: var(--navy);
}

/* STATUS */

.status {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: bold;
    text-transform: capitalize;
    white-space: nowrap;
}

.status.paid {
    background: #e5f5eb;
    color: var(--green);
}

.status.partially_paid {
    background: #fff5d9;
    color: #8c6715;
}

.status.unpaid,
.status.overdue {
    background: #fdeaea;
    color: var(--red);
}

/* EMPTY STATE */

.empty-state {
    padding: 40px 25px;
    text-align: center;
}

.empty-state h3 {
    color: var(--navy);
    font-size: 18px;
    margin-bottom: 12px;
}

.empty-state p {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.7;
}

/* PRINT BUTTON */

.print-button {
    background: var(--navy);
    color: white;
    border: none;
    padding: 13px 21px;
    border-radius: 6px;
    cursor: pointer;
    font-weight: bold;
    margin-bottom: 25px;
}

.print-button:hover {
    background: var(--navy-light);
}

/* FOOTER */

.footer {
    background: white;
    border-top: 1px solid var(--border);
    padding: 25px;
    text-align: center;
    color: var(--muted);
    font-size: 12px;
}

/* RESPONSIVE */

@media(max-width: 850px) {

    .summary-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

}

@media(max-width: 600px) {

    .header {
        padding: 18px;
    }

    .container {
        padding: 12px;
    }

    .intro {
        padding: 20px;
    }

    .summary-grid {
        grid-template-columns: 1fr;
    }

    .summary-card h2 {
        font-size: 19px;
    }

}

/* PRINT */

@media print {

    @page {
        size: A4 landscape;
        margin: 12mm;
    }

    body {
        background: white;
        color: black;
    }

    .header {
        background: white;
        color: black;
        border-bottom: 2px solid var(--navy);
        padding: 12px 0;
    }

    .header h2 {
        color: var(--navy);
    }

    .header p {
        color: #555;
    }

    .back-link,
    .footer,
    .print-button,
    .receipt-link {
        display: none !important;
    }

    .container {
        max-width: 100%;
        margin: 10px auto;
        padding: 0;
    }

    .intro,
    .summary-card,
    .section {
        box-shadow: none;
        break-inside: avoid;
    }

    .table-wrapper {
        overflow: visible;
    }

    table {
        min-width: 0;
        width: 100%;
    }

    th,
    td {
        padding: 9px 7px;
        font-size: 10px;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div>
        <h2>XPONENT GLOBAL</h2>
        <p>Student Management Portal</p>
    </div>

    <a href="dashboard.php" class="back-link">
        &larr; Back to Dashboard
    </a>

</header>

<main class="container">

    <section class="intro">

        <h1>My Fee Statements</h1>

        <p>
            Welcome, <?= e($studentName) ?>.
            View your college invoices, payments and outstanding
            fee balance below.
        </p>

    </section>

    <!-- FINANCIAL SUMMARY -->

    <section class="summary-grid">

        <div class="summary-card">

            <p>Total Fees Invoiced</p>

            <h2><?= e(moneyCents($totalInvoicedCents)) ?></h2>

        </div>

        <div class="summary-card paid">

            <p>Total Payments Made</p>

            <h2><?= e(moneyCents($totalPaidCents)) ?></h2>

        </div>

        <div class="summary-card balance">

            <p>Outstanding Balance</p>

            <h2><?= e(moneyCents($totalBalanceCents)) ?></h2>

        </div>

    </section>

    <!-- INVOICES -->

    <section class="section">

        <div class="section-header">

            <h2>My Fee Invoices</h2>

            <p>
                <?= $totalInvoices ?> invoice(s) recorded
                under your student account.
            </p>

        </div>

        <?php if (!empty($invoices)): ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>Invoice Number</th>
                            <th>Description</th>
                            <th>Invoice Date</th>
                            <th>Due Date</th>
                            <th>Amount Due</th>
                            <th>Paid</th>
                            <th>Balance</th>
                            <th>Status</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($invoices as $invoice): ?>

                            <?php

                            $balanceCents = $invoice['balance_cents'];
                            $paidCents = $invoice['total_paid_cents'];

                            if ($balanceCents <= 0) {

                                $status = 'paid';

                            } elseif (
                                !empty($invoice['due_date']) &&
                                $invoice['due_date'] < $today
                            ) {

                                $status = 'overdue';

                            } elseif ($paidCents > 0) {

                                $status = 'partially_paid';

                            } else {

                                $status = 'unpaid';

                            }

                            ?>

                            <tr>

                                <td class="invoice-number">
                                    <?= e($invoice['invoice_number']) ?>
                                </td>

                                <td>
                                    <?= e($invoice['description']) ?>
                                </td>

                                <td>
                                    <?= e(displayDate($invoice['invoice_date'])) ?>
                                </td>

                                <td>
                                    <?= e(displayDate($invoice['due_date'])) ?>
                                </td>

                                <td class="amount">
                                    <?= e(moneyCents($invoice['amount_due_cents'])) ?>
                                </td>

                                <td class="paid-amount">
                                    <?= e(moneyCents($paidCents)) ?>
                                </td>

                                <td class="balance-amount">
                                    <?= e(moneyCents($balanceCents)) ?>
                                </td>

                                <td>
                                    <span class="status <?= e($status) ?>">
                                        <?= e(str_replace('_', ' ', $status)) ?>
                                    </span>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php else: ?>

            <div class="empty-state">

                <h3>No Fee Invoices Found</h3>

                <p>
                    There are currently no fee invoices recorded
                    under your student account.

                    Please contact the college administration
                    if you believe this is incorrect.
                </p>

            </div>

        <?php endif; ?>

    </section>

    <!-- PAYMENT HISTORY -->

    <section class="section">

        <div class="section-header">

            <h2>Payment History</h2>

            <p>
                <?= $totalTransactions ?> payment transaction(s)
                recorded under your account.
            </p>

        </div>

        <?php if (!empty($payments)): ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>Receipt Number</th>
                            <th>Invoice Number</th>
                            <th>Description</th>
                            <th>Payment Date</th>
                            <th>Payment Method</th>
                            <th>Transaction Reference</th>
                            <th>Amount Paid</th>
                            <th>Receipt</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($payments as $payment): ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= e($payment['receipt_number']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= e($payment['invoice_number']) ?>
                                </td>

                                <td>
                                    <?= e($payment['description']) ?>
                                </td>

                                <td>
                                    <?= e(displayDate($payment['payment_date'], true)) ?>
                                </td>

                                <td>
                                    <?= e(ucfirst($payment['payment_method'])) ?>
                                </td>

                                <td>
                                    <?= e(
                                        $payment['transaction_reference'] ?: 'N/A'
                                    ) ?>
                                </td>

                                <td class="paid-amount">
                                    <?= e(money($payment['amount_paid'])) ?>
                                </td>

                                <td>
                                    <a
                                        href="fee_receipt.php?id=<?= (int)$payment['id'] ?>"
                                        class="receipt-link"
                                    >
                                        View Receipt
                                    </a>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php else: ?>

            <div class="empty-state">

                <h3>No Payments Recorded</h3>

                <p>
                    No payment transactions have been recorded
                    under your student account yet.
                </p>

            </div>

        <?php endif; ?>

    </section>

    <button
        type="button"
        class="print-button"
        onclick="window.print()"
    >
        Print Fee Statement
    </button>

</main>

<footer class="footer">

    &copy; <?= date('Y') ?> Xponent Global Technical Training College.
    All rights reserved.

</footer>

</body>

</html>
```