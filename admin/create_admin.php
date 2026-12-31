```php
<?php
require_once __DIR__ . '/../config/database.php';

$allowed = ['127.0.0.1', '::1'];

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', $allowed, true)) {
    http_response_code(403);
    exit('Access denied.');
}

$count = (int) $pdo->query(
    "SELECT COUNT(*) FROM users WHERE role = 'admin'"
)->fetchColumn();

if ($count > 0) {
    exit('An administrator account already exists. Delete this setup file.');
}

$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['full_name'] ?? '');
    $email = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
    $password = $_POST['password'] ?? '';

    if (!$name || !$email || strlen($password) < 12) {
        $message = 'Enter a name, valid email and password of at least 12 characters.';
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $pdo->prepare(
            "INSERT INTO users (full_name, email, password_hash, role)
             VALUES (?, ?, ?, 'admin')"
        );

        try {
            $stmt->execute([$name, $email, $hash]);
            $message = 'Administrator created. Delete create_admin.php now, then open login.php.';
        } catch (PDOException $e) {
            $message = 'Could not create the account. Check whether the email is already registered.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Create Administrator</title>
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
    <?php require_once __DIR__ . '/../includes/preloader.php'; ?>
    <main style="max-width:500px;margin:60px auto;padding:25px;">
        <h2>Create First Administrator</h2>

        <?php if ($message): ?>
            <p><?= htmlspecialchars($message) ?></p>
        <?php endif; ?>

        <form method="POST">
            <p>Full name</p>
            <input name="full_name" required>

            <p>Email address</p>
            <input type="email" name="email" required>

            <p>Password (at least 12 characters)</p>
            <input type="password" name="password" minlength="12" required>

            <br><br>
            <button type="submit">Create Administrator</button>
        </form>
    </main>
</body>
</html>
```