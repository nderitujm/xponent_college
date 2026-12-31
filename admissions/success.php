
<?php
session_start();

$applicationNumber = $_SESSION['application_number'] ?? null;

if (!$applicationNumber) {
    header('Location: apply.php');
    exit;
}

unset($_SESSION['application_number']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Application Submitted | Xponent Global</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <style>
        .success-card {
            max-width: 650px;
            margin: 80px auto;
            padding: 40px 25px;
            text-align: center;
            background: white;
            border-radius: 12px;
            box-shadow: 0 5px 25px rgba(0,0,0,.08);
        }
        .success-icon {
            font-size: 55px;
            color: #198754;
        }
        .application-number {
            display: inline-block;
            margin: 20px 0;
            padding: 15px 25px;
            background: #f0f4f8;
            color: #12345a;
            font-weight: bold;
            border-radius: 7px;
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../includes/preloader.php'; ?>
<div class="container">
    <div class="success-card">

        <div class="success-icon">✓</div>

        <h1>Application Submitted!</h1>

        <p>
            Thank you for applying to Xponent Global
            Technical Training College.
        </p>

        <p>Your application number is:</p>

        <div class="application-number">
            <?= htmlspecialchars($applicationNumber) ?>
        </div>

        <p>
            Your application has been received and is
            awaiting review by the admissions office.
        </p>

        <br>

        <a href="../index.php" class="btn btn-primary">
            Return to Homepage
        </a>

    </div>
</div>

</body>
</html>
