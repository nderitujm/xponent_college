
<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($amount)
{
    return 'KES ' . number_format((float)$amount, 2);
}

// --------------------------------------------------
// FILTERS
// --------------------------------------------------

$startDate = trim($_GET['start_date'] ?? '');
$endDate = trim($_GET['end_date'] ?? '');
$paymentMethod = trim($_GET['payment_method'] ?? '');

$allowedMethods = ['cash', 'mpesa', 'bank', 'other'];

$errors = [];

$datePattern = '/^\d{4}-\d{2}-\d{2}$/';

if ($startDate !== '') {
    $date = DateTime::createFromFormat('!Y-m-d', $startDate);

    if (!$date || $date->format('Y-m-d') !== $startDate) {
        $errors[] = 'Invalid start date.';
        $startDate = '';
    }
}

if ($endDate !== '') {
    $date = DateTime::createFromFormat('!Y-m-d', $endDate);

    if (!$date || $date->format('Y-m-d') !== $endDate) {
        $errors[] = 'Invalid end date.';
        $endDate = '';
    }
}

if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    $errors[] = 'The start date cannot be after the end date.';
    $startDate = '';
    $endDate = '';
}

if ($paymentMethod !== '' && !in_array($paymentMethod, $allowedMethods, true)) {
    $errors[] = 'Invalid payment method.';
    $paymentMethod = '';
}

// --------------------------------------------------
// PAYMENT FILTER CONDITIONS
// --------------------------------------------------

$paymentConditions = [];
$paymentParams = [];

if ($startDate !== '') {
    $paymentConditions[] = 'p.payment_date >= ?';
    $paymentParams[] = $startDate . ' 00:00:00';
}

if ($endDate !== '') {
    $paymentConditions[] = 'p.payment_date <= ?';
    $paymentParams[] = $endDate . ' 23:59:59';
}

if ($paymentMethod !== '') {
    $paymentConditions[] = 'p.payment_method = ?';
    $paymentParams[] = $paymentMethod;
}

$paymentWhere = $paymentConditions
    ? 'WHERE ' . implode(' AND ', $paymentConditions)
    : '';

// --------------------------------------------------
// INVOICE FILTER CONDITIONS
// --------------------------------------------------

$invoiceConditions = [];
$invoiceParams = [];

if ($startDate !== '') {
    $invoiceConditions[] = 'invoice_date >= ?';
    $invoiceParams[] = $startDate;
}

if ($endDate !== '') {
    $invoiceConditions[] = 'invoice_date <= ?';
    $invoiceParams[] = $endDate;
}

$invoiceWhere = $invoiceConditions
    ? 'WHERE ' . implode(' AND ', $invoiceConditions)
    : '';

// --------------------------------------------------
// FINANCIAL SUMMARY
// --------------------------------------------------

$invoiceStatement = $pdo->prepare(
    "SELECT
        COUNT(*) AS invoice_count,
        COALESCE(SUM(amount_due), 0) AS total_invoiced
     FROM student_fee_invoices
     $invoiceWhere"
);

$invoiceStatement->execute($invoiceParams);
$invoiceSummary = $invoiceStatement->fetch(PDO::FETCH_ASSOC);

$totalInvoices = (int)($invoiceSummary['invoice_count'] ?? 0);
$totalInvoiced = (float)($invoiceSummary['total_invoiced'] ?? 0);

// Payments within the selected filters.
$paymentSummaryStatement = $pdo->prepare(
    "SELECT
        COUNT(*) AS payment_count,
        COALESCE(SUM(amount_paid), 0) AS total_collected
     FROM student_fee_payments p
     $paymentWhere"
);

$paymentSummaryStatement->execute($paymentParams);
$paymentSummary = $paymentSummaryStatement->fetch(PDO::FETCH_ASSOC);

$totalPayments = (int)($paymentSummary['payment_count'] ?? 0);
$totalCollected = (float)($paymentSummary['total_collected'] ?? 0);

// Outstanding balances are calculated across all invoices,
// using all recorded payments, regardless of the report filters.
$outstandingStatement = $pdo->query(
    "SELECT
        COALESCE(SUM(
            GREATEST(
                i.amount_due - COALESCE(p.total_paid, 0),
                0
            )
        ), 0) AS outstanding_balance
     FROM student_fee_invoices i
     LEFT JOIN (
        SELECT invoice_id, SUM(amount_paid) AS total_paid
        FROM student_fee_payments
        GROUP BY invoice_id
     ) p ON p.invoice_id = i.id"
);

$totalOutstanding = (float)$outstandingStatement->fetchColumn();

// --------------------------------------------------
// PAYMENT RECORDS
// --------------------------------------------------

$paymentsStatement = $pdo->prepare(
    "SELECT
        p.id,
        p.receipt_number,
        p.amount_paid,
        p.payment_method,
        p.transaction_reference,
        p.payment_date,
        p.notes,

        i.invoice_number,
        i.description AS invoice_description,

        sp.admission_number,

        COALESCE(u.full_name, 'Unknown Student') AS student_name

     FROM student_fee_payments p

     INNER JOIN student_fee_invoices i
        ON p.invoice_id = i.id

     INNER JOIN student_profiles sp
        ON i.student_id = sp.id

     LEFT JOIN users u
        ON sp.user_id = u.id

     $paymentWhere

     ORDER BY p.payment_date DESC, p.id DESC
     LIMIT 500"
);

$paymentsStatement->execute($paymentParams);
$payments = $paymentsStatement->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// PAYMENT METHOD BREAKDOWN
// --------------------------------------------------

$methodStatement = $pdo->prepare(
    "SELECT
        p.payment_method,
        COUNT(*) AS payment_count,
        COALESCE(SUM(p.amount_paid), 0) AS total_amount

     FROM student_fee_payments p

     $paymentWhere

     GROUP BY p.payment_method
     ORDER BY total_amount DESC"
);

$methodStatement->execute($paymentParams);
$methodBreakdown = $methodStatement->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Fee Reports | Xponent College</title>

<style>

:root {
    --navy: #10243a;
    --navy-light: #1b3b5c;
    --gold: #c99a24;
    --gold-light: #e1b94f;
    --background: #f4f6f9;
    --white: #ffffff;
    --text: #263445;
    --muted: #778397;
    --border: #e5e9ef;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--background);
    font-family: Arial, Helvetica, sans-serif;
    color: var(--text);
    line-height: 1.6;
}

.header {
    background: linear-gradient(120deg, var(--navy), var(--navy-light));
    color: white;
    padding: 25px 5%;
    border-bottom: 5px solid var(--gold);
}

.header-inner {
    max-width: 1450px;
    margin: auto;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h1 {
    margin: 0;
    font-size: 25px;
}

.header h1 span {
    color: var(--gold-light);
}

.header p {
    margin: 5px 0 0;
    color: #d5dce6;
    font-size: 13px;
}

.header-links {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.header-links a {
    text-decoration: none;
    padding: 9px 15px;
    border-radius: 5px;
    background: var(--gold);
    color: var(--navy);
    font-weight: bold;
    font-size: 12px;
}

.container {
    width: 94%;
    max-width: 1450px;
    margin: 30px auto;
}

.page-heading {
    border-left: 5px solid var(--gold);
    padding-left: 15px;
    margin-bottom: 25px;
}

.page-heading h2 {
    color: var(--navy);
    margin: 0;
    font-size: 25px;
}

.page-heading p {
    color: var(--muted);
    margin: 5px 0 0;
    font-size: 13px;
}

.summary-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.summary-card {
    background: white;
    padding: 22px;
    border: 1px solid var(--border);
    border-bottom: 4px solid var(--gold);
    border-radius: 8px;
    box-shadow: 0 3px 12px rgba(16,36,58,.05);
}

.summary-card h3 {
    color: var(--muted);
    font-size: 13px;
    margin: 0 0 12px;
}

.summary-card strong {
    display: block;
    color: var(--navy);
    font-size: 24px;
    overflow-wrap: anywhere;
}

.summary-card small {
    display: block;
    margin-top: 8px;
    color: var(--muted);
    font-size: 11px;
}

.panel {
    background: white;
    padding: 24px;
    border: 1px solid var(--border);
    border-radius: 8px;
    margin-bottom: 25px;
    box-shadow: 0 3px 12px rgba(16,36,58,.04);
}

.panel h3 {
    color: var(--navy);
    margin: 0 0 18px;
    font-size: 18px;
}

.filter-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 15px;
}

.form-group label {
    display: block;
    font-size: 12px;
    font-weight: bold;
    color: var(--navy);
    margin-bottom: 6px;
}

.form-group input,
.form-group select {
    width: 100%;
    padding: 11px;
    border: 1px solid var(--border);
    border-radius: 5px;
    font-size: 13px;
}

.filter-actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 18px;
}

.btn {
    display: inline-block;
    border: none;
    border-radius: 5px;
    padding: 11px 17px;
    text-decoration: none;
    font-size: 12px;
    font-weight: bold;
    cursor: pointer;
}

.btn-primary {
    background: var(--navy);
    color: white;
}

.btn-gold {
    background: var(--gold);
    color: var(--navy);
}

.btn-light {
    background: #edf0f4;
    color: var(--navy);
}

.alert {
    background: #fff2f0;
    color: #9b2525;
    border: 1px solid #f2c6c2;
    padding: 12px 15px;
    border-radius: 5px;
    margin-bottom: 18px;
    font-size: 13px;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 900px;
}

th, td {
    padding: 13px 12px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    font-size: 12px;
}

th {
    background: var(--navy);
    color: white;
    text-transform: uppercase;
    font-size: 11px;
    white-space: nowrap;
}

tbody tr:nth-child(even) {
    background: #fafbfd;
}

tbody tr:hover {
    background: #fffdf7;
}

.method {
    display: inline-block;
    background: #f5edda;
    color: #806015;
    padding: 5px 9px;
    border-radius: 15px;
    font-weight: bold;
    text-transform: capitalize;
}

.receipt-link {
    color: var(--navy);
    font-weight: bold;
    text-decoration: none;
}

.receipt-link:hover {
    color: var(--gold);
}

.empty {
    text-align: center;
    color: var(--muted);
    padding: 25px;
}

.breakdown-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 12px;
}

.breakdown-item {
    background: #f8f9fb;
    border: 1px solid var(--border);
    border-radius: 6px;
    padding: 15px;
}

.breakdown-item strong {
    display: block;
    color: var(--navy);
    font-size: 19px;
}

.breakdown-item span {
    color: var(--muted);
    font-size: 12px;
    text-transform: capitalize;
}

.footer {
    text-align: center;
    padding: 22px;
    background: white;
    color: var(--muted);
    font-size: 12px;
    border-top: 1px solid var(--border);
}

.footer strong {
    color: var(--navy);
}

@media(max-width: 1000px) {
    .summary-grid,
    .breakdown-grid {
        grid-template-columns: repeat(2, 1fr);
    }
}

@media(max-width: 650px) {
    .summary-grid,
    .breakdown-grid,
    .filter-grid {
        grid-template-columns: 1fr;
    }

    .panel {
        padding: 16px;
    }

    .header h1 {
        font-size: 21px;
    }
}

@media print {
    body {
        background: white;
    }

    .header-links,
    .filter-panel,
    .no-print,
    .receipt-link {
        display: none !important;
    }

    .container {
        width: 100%;
        margin: 10px auto;
    }

    .panel,
    .summary-card {
        box-shadow: none;
        break-inside: avoid;
    }

    table {
        min-width: 0;
    }

    th, td {
        font-size: 9px;
        padding: 7px 5px;
    }

    .header {
        background: white;
        color: black;
        border-bottom: 2px solid black;
    }

    .header p,
    .header h1 span {
        color: black;
    }
}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div class="header-inner">

        <div>
            <h1><span>XPONENT</span> GLOBAL</h1>
            <p>Technical Training College | Financial Reports</p>
        </div>

        <div class="header-links no-print">
            <a href="dashboard.php">Dashboard</a>
            <a href="record_payment.php">Record Payment</a>
            <a href="student_billing.php">Student Billing</a>
        </div>

    </div>

</header>

<main class="container">

    <div class="page-heading">
        <h2>Financial Reports</h2>
        <p>Monitor invoices, payments collected and outstanding student balances.</p>
    </div>

    <?php if ($errors): ?>
        <div class="alert">
            <?php foreach ($errors as $error): ?>
                <div><?= e($error) ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- FINANCIAL SUMMARY -->

    <section class="summary-grid">

        <div class="summary-card">
            <h3>Total Invoices</h3>
            <strong><?= number_format($totalInvoices) ?></strong>
            <small>Invoices matching the selected invoice dates</small>
        </div>

        <div class="summary-card">
            <h3>Total Invoiced</h3>
            <strong><?= money($totalInvoiced) ?></strong>
            <small>Amount billed within the selected invoice dates</small>
        </div>

        <div class="summary-card">
            <h3>Payments Collected</h3>
            <strong><?= money($totalCollected) ?></strong>
            <small><?= number_format($totalPayments) ?> matching payment records</small>
        </div>

        <div class="summary-card">
            <h3>Outstanding Balance</h3>
            <strong><?= money($totalOutstanding) ?></strong>
            <small>Current balance across all invoices</small>
        </div>

    </section>

    <!-- FILTERS -->

    <section class="panel filter-panel">

        <h3>Filter Financial Records</h3>

        <form method="GET">

            <div class="filter-grid">

                <div class="form-group">
                    <label for="start_date">Start Date</label>
                    <input
                        type="date"
                        name="start_date"
                        id="start_date"
                        value="<?= e($startDate) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="end_date">End Date</label>
                    <input
                        type="date"
                        name="end_date"
                        id="end_date"
                        value="<?= e($endDate) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="payment_method">Payment Method</label>

                    <select name="payment_method" id="payment_method">
                        <option value="">All Payment Methods</option>

                        <option value="cash" <?= $paymentMethod === 'cash' ? 'selected' : '' ?>>
                            Cash
                        </option>

                        <option value="mpesa" <?= $paymentMethod === 'mpesa' ? 'selected' : '' ?>>
                            M-Pesa
                        </option>

                        <option value="bank" <?= $paymentMethod === 'bank' ? 'selected' : '' ?>>
                            Bank
                        </option>

                        <option value="other" <?= $paymentMethod === 'other' ? 'selected' : '' ?>>
                            Other
                        </option>
                    </select>
                </div>

            </div>

            <div class="filter-actions">

                <button type="submit" class="btn btn-primary">
                    Apply Filters
                </button>

                <a href="fee_reports.php" class="btn btn-light">
                    Clear Filters
                </a>

                <button
                    type="button"
                    onclick="window.print()"
                    class="btn btn-gold"
                >
                    Print Report
                </button>

            </div>

        </form>

    </section>

    <!-- PAYMENT METHOD BREAKDOWN -->

    <section class="panel">

        <h3>Payment Method Breakdown</h3>

        <div class="breakdown-grid">

            <?php if ($methodBreakdown): ?>

                <?php foreach ($methodBreakdown as $method): ?>

                    <div class="breakdown-item">

                        <span><?= e($method['payment_method']) ?></span>

                        <strong>
                            <?= money($method['total_amount']) ?>
                        </strong>

                        <small>
                            <?= number_format((int)$method['payment_count']) ?>
                            payments
                        </small>

                    </div>

                <?php endforeach; ?>

            <?php else: ?>

                <div class="empty">
                    No payments found for the selected filters.
                </div>

            <?php endif; ?>

        </div>

    </section>

    <!-- PAYMENT HISTORY -->

    <section class="panel">

        <h3>Payment Records</h3>

        <p style="font-size:12px;color:#778397;">
            Showing up to 500 payment records matching the selected filters.
        </p>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Receipt Number</th>
                        <th>Admission Number</th>
                        <th>Student</th>
                        <th>Invoice</th>
                        <th>Payment Method</th>
                        <th>Reference</th>
                        <th>Amount Paid</th>
                        <th class="no-print">Receipt</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if ($payments): ?>

                        <?php foreach ($payments as $payment): ?>

                            <tr>

                                <td>
                                    <?= e(date(
                                        'd M Y H:i',
                                        strtotime($payment['payment_date'])
                                    )) ?>
                                </td>

                                <td><?= e($payment['receipt_number']) ?></td>

                                <td><?= e($payment['admission_number']) ?></td>

                                <td><?= e($payment['student_name']) ?></td>

                                <td>
                                    <?= e($payment['invoice_number']) ?>
                                    <br>
                                    <small><?= e($payment['invoice_description']) ?></small>
                                </td>

                                <td>
                                    <span class="method">
                                        <?= e($payment['payment_method']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e($payment['transaction_reference'] ?: '—') ?>
                                </td>

                                <td>
                                    <strong><?= money($payment['amount_paid']) ?></strong>
                                </td>

                                <td class="no-print">
                                    <a
                                        class="receipt-link"
                                        href="payment_receipt.php?id=<?= (int)$payment['id'] ?>"
                                        target="_blank"
                                    >
                                        View
                                    </a>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>
                            <td colspan="9" class="empty">
                                No payment records found.
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<footer class="footer">
    <strong>XPONENT GLOBAL</strong>
    Technical Training College
    &copy; <?= date('Y') ?>. All Rights Reserved.
</footer>

</body>
</html>
