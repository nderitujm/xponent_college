
<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Africa/Nairobi');

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Validate payment ID
$paymentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$paymentId || $paymentId < 1) {
    http_response_code(400);
    exit('Invalid receipt request.');
}

// Retrieve payment, invoice and student details
$stmt = $pdo->prepare("
    SELECT
        p.id,
        p.receipt_number,
        p.amount_paid,
        p.payment_method,
        p.transaction_reference,
        p.payment_date,
        p.notes,

        i.id AS invoice_id,
        i.invoice_number,
        i.description,
        i.amount_due,
        i.due_date,

        sp.admission_number,

        u.full_name,
        u.email,
        u.phone,

        (
            SELECT COALESCE(SUM(p2.amount_paid), 0)
            FROM student_fee_payments p2
            WHERE p2.invoice_id = i.id
              AND (
                    p2.payment_date < p.payment_date
                    OR (
                        p2.payment_date = p.payment_date
                        AND p2.id <= p.id
                    )
              )
        ) AS total_paid_at_receipt

    FROM student_fee_payments p

    INNER JOIN student_fee_invoices i
        ON i.id = p.invoice_id

    INNER JOIN student_profiles sp
        ON sp.id = i.student_id

    INNER JOIN users u
        ON u.id = sp.user_id

    WHERE p.id = ?

    LIMIT 1
");

$stmt->execute([$paymentId]);
$receipt = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$receipt) {
    http_response_code(404);
    exit('Payment receipt not found.');
}

// Calculate monetary values using integer cents
$invoiceCents = (int) round(
    (float)$receipt['amount_due'] * 100
);

$paymentCents = (int) round(
    (float)$receipt['amount_paid'] * 100
);

$totalPaidCents = (int) round(
    (float)$receipt['total_paid_at_receipt'] * 100
);

$balanceCents = max(
    0,
    $invoiceCents - $totalPaidCents
);

$invoiceAmount = $invoiceCents / 100;
$paymentAmount = $paymentCents / 100;
$totalPaidAtReceipt = $totalPaidCents / 100;
$balanceAfterPayment = $balanceCents / 100;

// Determine payment status
$invoiceStatus = $balanceCents === 0
    ? 'Fully Paid'
    : 'Partially Paid';

// Format payment date
$paymentTimestamp = strtotime($receipt['payment_date']);

$formattedPaymentDate = $paymentTimestamp
    ? date('d M Y, h:i A', $paymentTimestamp)
    : $receipt['payment_date'];

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        Payment Receipt - <?= e($receipt['receipt_number']) ?>
    </title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 30px 15px;
            background: #f0f2f5;
            font-family: Arial, sans-serif;
            color: #243047;
        }

        .receipt {
            max-width: 750px;
            margin: auto;
            background: #fff;
            padding: 40px;
            border: 1px solid #dce2e9;
            box-shadow: 0 5px 25px rgba(16, 36, 58, 0.07);
        }

        .receipt-header {
            text-align: center;
            border-bottom: 3px solid #c99b32;
            padding-bottom: 20px;
            margin-bottom: 25px;
        }

        .institution-logo {
            display: block;
            width: 105px;
            height: 105px;
            object-fit: contain;
            margin: 0 auto 12px;
        }

        .receipt-header h1 {
            color: #10243a;
            margin: 0 0 8px;
            font-size: 25px;
            font-weight: bold;
        }

        .receipt-header p {
            margin: 5px 0;
            color: #68758a;
        }

        .receipt-title {
            text-align: center;
            margin-bottom: 25px;
        }

        .receipt-title h2 {
            color: #10243a;
            margin-bottom: 5px;
        }

        .receipt-number {
            font-weight: bold;
            color: #9b741f;
            letter-spacing: 0.5px;
        }

        .details {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 25px;
        }

        .details td {
            padding: 12px 8px;
            border-bottom: 1px solid #e7ebf0;
            font-size: 14px;
            vertical-align: top;
            overflow-wrap: anywhere;
        }

        .details td:first-child {
            font-weight: bold;
            width: 40%;
            color: #10243a;
        }

        .amount-box {
            background: #f4f6fa;
            border-left: 5px solid #c99b32;
            padding: 20px;
            margin: 25px 0;
        }

        .amount-box h2 {
            color: #10243a;
            margin: 5px 0 18px;
            font-size: 28px;
        }

        .amount-box p {
            margin: 10px 0;
        }

        .status {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 20px;
            background: #d9f5e3;
            color: #16743a;
            font-weight: bold;
            font-size: 12px;
        }

        .status.partial {
            background: #fff0d1;
            color: #875b08;
        }

        .notes {
            margin: 20px 0;
            padding: 15px;
            background: #fafafa;
            border: 1px solid #e7ebf0;
            border-radius: 5px;
            overflow-wrap: anywhere;
        }

        .notes p {
            white-space: normal;
        }

        .footer {
            border-top: 1px solid #ddd;
            padding-top: 20px;
            text-align: center;
            color: #68758a;
            font-size: 12px;
            line-height: 1.6;
        }

        .actions {
            text-align: center;
            margin-top: 25px;
        }

        .actions a,
        .actions button {
            display: inline-block;
            border: none;
            padding: 12px 20px;
            border-radius: 5px;
            text-decoration: none;
            font-weight: bold;
            cursor: pointer;
            margin: 5px;
            font-size: 14px;
        }

        .print-btn {
            background: #c99b32;
            color: #10243a;
        }

        .back-btn {
            background: #10243a;
            color: white;
        }

        .actions button:hover,
        .actions a:hover {
            opacity: 0.9;
        }

        @media print {

            @page {
                size: A4;
                margin: 15mm;
            }

            body {
                background: white;
                padding: 0;
            }

            .receipt {
                max-width: 100%;
                border: none;
                box-shadow: none;
                padding: 15px;
            }

            .institution-logo {
                width: 90px;
                height: 90px;
            }

            .actions {
                display: none !important;
            }

        }

        @media(max-width: 550px) {

            body {
                padding: 10px;
            }

            .receipt {
                padding: 20px;
            }

            .institution-logo {
                width: 85px;
                height: 85px;
            }

            .receipt-header h1 {
                font-size: 20px;
            }

            .details td {
                font-size: 13px;
                padding: 10px 5px;
            }

            .amount-box h2 {
                font-size: 24px;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="receipt">

    <div class="receipt-header">

        <img
            src="../assets/images/dccp-africa-logo.webp"
            alt="XPONENT TECHNICAL TRAINING COLLEGE Logo"
            class="institution-logo"
        >

        <h1>XPONENT TECHNICAL TRAINING COLLEGE</h1>

        <p>Official Payment Receipt</p>

        <p>Kenya</p>

    </div>

    <div class="receipt-title">

        <h2>PAYMENT RECEIPT</h2>

        <p class="receipt-number">
            <?= e($receipt['receipt_number']) ?>
        </p>

    </div>

    <table class="details">

        <tr>
            <td>Receipt Number</td>
            <td><?= e($receipt['receipt_number']) ?></td>
        </tr>

        <tr>
            <td>Payment Date</td>
            <td><?= e($formattedPaymentDate) ?></td>
        </tr>

        <tr>
            <td>Student Name</td>
            <td><?= e($receipt['full_name']) ?></td>
        </tr>

        <tr>
            <td>Admission Number</td>
            <td><?= e($receipt['admission_number']) ?></td>
        </tr>

        <tr>
            <td>Email Address</td>
            <td><?= e($receipt['email']) ?></td>
        </tr>

        <tr>
            <td>Phone Number</td>
            <td>
                <?= e($receipt['phone'] ?: 'Not provided') ?>
            </td>
        </tr>

        <tr>
            <td>Invoice Number</td>
            <td><?= e($receipt['invoice_number']) ?></td>
        </tr>

        <tr>
            <td>Description</td>
            <td><?= e($receipt['description']) ?></td>
        </tr>

        <tr>
            <td>Payment Method</td>
            <td>
                <?= e(ucfirst($receipt['payment_method'])) ?>
            </td>
        </tr>

        <tr>
            <td>Transaction Reference</td>
            <td>
                <?= e(
                    $receipt['transaction_reference']
                    ?: 'Not provided'
                ) ?>
            </td>
        </tr>

    </table>

    <div class="amount-box">

        <p>Amount Received on This Receipt</p>

        <h2>
            KES <?= number_format($paymentAmount, 2) ?>
        </h2>

        <p>
            Total Invoice:
            <strong>
                KES <?= number_format($invoiceAmount, 2) ?>
            </strong>
        </p>

        <p>
            Total Paid Towards Invoice (Including This Payment):
            <strong>
                KES <?= number_format($totalPaidAtReceipt, 2) ?>
            </strong>
        </p>

        <p>
            Outstanding Balance After This Payment:
            <strong>
                KES <?= number_format($balanceAfterPayment, 2) ?>
            </strong>
        </p>

        <p>
            Payment Status:

            <span class="status <?= $invoiceStatus === 'Partially Paid' ? 'partial' : '' ?>">
                <?= e($invoiceStatus) ?>
            </span>
        </p>

    </div>

    <?php if (!empty($receipt['notes'])): ?>

        <div class="notes">

            <strong>Payment Notes:</strong>

            <p><?= nl2br(e($receipt['notes'])) ?></p>

        </div>

    <?php endif; ?>

    <div class="footer">

        <p><strong>Thank you for your payment.</strong></p>

        <p>
            This receipt was generated electronically by
            XPONENT TECHNICAL TRAINING COLLEGE.
        </p>

        <p>Please keep this receipt for your records.</p>

    </div>

    <div class="actions">

        <button
            type="button"
            class="print-btn"
            onclick="window.print()"
        >
            Print Receipt
        </button>

        <a href="record_payment.php" class="back-btn">
            Back to Payments
        </a>

    </div>

</div>

</body>
</html>
