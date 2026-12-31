
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';
    $staffId = filter_input(INPUT_POST, 'staff_id', FILTER_VALIDATE_INT);
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        $error = 'Invalid request. Refresh the page.';
    } elseif (!$staffId) {
        $error = 'Please select a valid staff member.';
    } elseif (
        !is_string($password) ||
        strlen($password) < 10
    ) {
        $error = 'Password must contain at least 10 characters.';
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } else {

        $stmt = $pdo->prepare("
            SELECT sp.id, sp.user_id, sp.full_name
            FROM staff_profiles sp
            INNER JOIN users u ON u.id = sp.user_id
            WHERE sp.id = ?
              AND u.role = 'staff'
            LIMIT 1
        ");

        $stmt->execute([$staffId]);
        $staff = $stmt->fetch();

        if (!$staff) {
            $error = 'Staff account not found.';
        } else {

            $hash = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $pdo->prepare("
                UPDATE users
                SET password_hash = ?
                WHERE id = ?
                  AND role = 'staff'
            ");

            $stmt->execute([$hash, $staff['user_id']]);

            $message = 'Password reset successfully for ' .
                $staff['full_name'] . '.';
        }
    }
}

$stmt = $pdo->query("
    SELECT sp.id, sp.staff_number, sp.full_name, sp.email
    FROM staff_profiles sp
    INNER JOIN users u ON u.id = sp.user_id
    WHERE u.role = 'staff'
    ORDER BY sp.full_name
");

$staffMembers = $stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset Staff Password</title>

    <style>
        body {
            font-family: Arial, sans-serif;
            background: #f2f4f8;
            padding: 25px;
        }

        .container {
            max-width: 550px;
            margin: 40px auto;
            background: white;
            padding: 25px;
            border-radius: 10px;
        }

        h2 {
            color: #102c50;
        }

        label {
            display: block;
            margin: 15px 0 7px;
            font-weight: bold;
        }

        input, select {
            width: 100%;
            padding: 12px;
            box-sizing: border-box;
            border: 1px solid #ccc;
            border-radius: 5px;
        }

        button {
            margin-top: 20px;
            padding: 12px 20px;
            background: #d6a52b;
            color: #102c50;
            border: none;
            border-radius: 5px;
            font-weight: bold;
            cursor: pointer;
        }

        .success {
            color: green;
            background: #e1f5e8;
            padding: 12px;
        }

        .error {
            color: darkred;
            background: #fde5e5;
            padding: 12px;
        }
    </style>
</head>

<body>
<?php require_once __DIR__ . '/../includes/preloader.php'; ?>
<div class="container">

    <h2>Reset Staff Password</h2>

    <p>Choose the staff member and assign a new password.</p>

    <?php if ($message): ?>
        <p class="success">
            <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
        </p>
    <?php endif; ?>

    <?php if ($error): ?>
        <p class="error">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </p>
    <?php endif; ?>

    <form method="POST">

        <input type="hidden" name="csrf_token"
               value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

        <label>Select Staff Member</label>

        <select name="staff_id" required>
            <option value="">-- Select Staff --</option>

            <?php foreach ($staffMembers as $staff): ?>
                <option value="<?= (int)$staff['id'] ?>">
                    <?= htmlspecialchars(
                        $staff['staff_number'] . ' - ' .
                        $staff['full_name'] . ' (' . $staff['email'] . ')',
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label>New Password</label>
        <input type="password" name="password"
               minlength="10" required autocomplete="new-password">

        <label>Confirm New Password</label>
        <input type="password" name="confirm_password"
               minlength="10" required autocomplete="new-password">

        <button type="submit">Reset Password</button>

    </form>

    <p>
        <a href="dashboard.php">Back to Admin Dashboard</a>
    </p>

</div>

</body>
</html>
