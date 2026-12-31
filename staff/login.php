
<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';

// Redirect staff who are already logged in
if (!empty($_SESSION['staff_user_id'])) {
    header('Location: dashboard.php');
    exit;
}

// Generate CSRF token
if (
    empty($_SESSION['staff_login_csrf']) ||
    !is_string($_SESSION['staff_login_csrf'])
) {
    $_SESSION['staff_login_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';
    $emailInput = $_POST['email'] ?? '';
    $password = $_POST['password'] ?? '';

    if (is_string($emailInput)) {
        $email = strtolower(trim($emailInput));
    }

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['staff_login_csrf'], $token)
    ) {

        $error = 'Your session has expired. Please refresh the page and try again.';

    } elseif (
        !is_string($emailInput) ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !is_string($password) ||
        $password === ''
    ) {

        $error = 'Please enter a valid email address and password.';

    } else {

        try {

            $stmt = $pdo->prepare("
                SELECT
                    u.id,
                    u.full_name,
                    u.email,
                    u.password_hash,
                    u.role,
                    u.account_status,
                    sp.id AS staff_profile_id,
                    sp.staff_number,
                    sp.department,
                    sp.job_title,
                    sp.staff_status
                FROM users u
                INNER JOIN staff_profiles sp
                    ON sp.user_id = u.id
                WHERE LOWER(TRIM(u.email)) = :email
                AND LOWER(TRIM(u.role)) = 'staff'
                AND LOWER(TRIM(u.account_status)) = 'active'
                AND LOWER(TRIM(sp.staff_status)) = 'active'
                LIMIT 1
            ");

            $stmt->execute([
                ':email' => $email
            ]);

            $staff = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$staff) {

                $error = 'No active staff account was found for this email address.';

            } elseif (
                empty($staff['password_hash']) ||
                !password_verify($password, $staff['password_hash'])
            ) {

                $error = 'Incorrect password. Please check your password or reset it again.';

            } else {

                session_regenerate_id(true);

                $_SESSION['staff_user_id'] = (int)$staff['id'];
                $_SESSION['staff_profile_id'] = (int)$staff['staff_profile_id'];
                $_SESSION['staff_name'] = $staff['full_name'];
                $_SESSION['staff_email'] = $staff['email'];

                unset($_SESSION['staff_login_csrf']);

                header('Location: dashboard.php');
                exit;
            }

        } catch (PDOException $e) {

            error_log('Staff login database error: ' . $e->getMessage());

            $error = 'A system error occurred during login. Please try again later.';
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Staff Login | Xponent Global Technical Training College</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            padding: 20px;
            font-family: Arial, sans-serif;
            background: linear-gradient(135deg, #10243a, #1b3b5c);
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .login-container {
            width: 100%;
            max-width: 440px;
            background: #ffffff;
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 15px 45px rgba(0, 0, 0, 0.25);
        }

        .login-header {
            background: #10243a;
            padding: 35px 25px;
            text-align: center;
            border-bottom: 4px solid #c99a24;
        }

        .brand-name {
            color: #e1b94f;
            font-size: 25px;
            font-weight: bold;
            letter-spacing: 1.5px;
            margin: 0 0 10px;
        }

        .login-header p {
            color: #ffffff;
            font-size: 15px;
            margin: 0;
        }

        .portal-badge {
            display: inline-block;
            margin-top: 15px;
            padding: 7px 17px;
            background: rgba(201, 154, 36, 0.15);
            color: #e1b94f;
            border: 1px solid #c99a24;
            border-radius: 30px;
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 1px;
        }

        .login-content {
            padding: 35px;
        }

        .welcome-heading {
            text-align: center;
            color: #10243a;
            font-size: 22px;
            margin: 0 0 8px;
        }

        .welcome-text {
            text-align: center;
            color: #777777;
            font-size: 14px;
            margin: 0 0 28px;
        }

        .login-container label {
            display: block;
            color: #10243a;
            font-size: 14px;
            font-weight: bold;
            margin-bottom: 8px;
        }

        .login-container input {
            display: block;
            width: 100%;
            padding: 14px;
            border: 1px solid #d6dce5;
            border-radius: 7px;
            margin-bottom: 22px;
            font-size: 14px;
            background: #ffffff;
            color: #10243a;
        }

        .login-container input:focus {
            outline: none;
            border-color: #c99a24;
            box-shadow: 0 0 0 3px rgba(201, 154, 36, 0.12);
        }

        .password-wrapper {
            position: relative;
            width: 100%;
        }

        .login-container .password-wrapper input {
            padding: 14px 48px 14px 14px !important;
            margin-bottom: 22px;
        }

        .password-wrapper .password-toggle {
            position: absolute;
            top: 50%;
            right: 12px;
            transform: translateY(-50%);
            width: 28px;
            height: 28px;
            min-width: 28px;
            margin: 0;
            padding: 4px;
            border: none;
            border-radius: 4px;
            background: transparent;
            color: #778397;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            z-index: 10;
        }

        .password-wrapper .password-toggle:hover {
            background: transparent;
            color: #c99a24;
        }

        .password-wrapper .password-toggle svg {
            width: 20px;
            height: 20px;
            display: block;
        }

        .login-container button.login-button {
            width: 100%;
            padding: 15px;
            background: #10243a;
            color: #ffffff;
            border: none;
            border-radius: 7px;
            font-size: 15px;
            font-weight: bold;
            cursor: pointer;
            transition: 0.3s ease;
        }

        .login-container button.login-button:hover {
            background: #c99a24;
            color: #10243a;
        }

        .error-message {
            background: #fde5e5;
            color: #9c2020;
            padding: 13px;
            border-left: 4px solid #c0392b;
            border-radius: 5px;
            margin-bottom: 22px;
            font-size: 14px;
            line-height: 1.5;
        }

        .login-footer {
            background: #f7f8fa;
            border-top: 1px solid #eeeeee;
            padding: 20px;
            text-align: center;
            font-size: 13px;
        }

        .login-footer a {
            color: #10243a;
            font-weight: bold;
            text-decoration: none;
        }

        .login-footer a:hover {
            color: #c99a24;
        }

        .footer-brand {
            color: #c99a24;
            font-weight: bold;
        }

        @media (max-width: 480px) {

            .login-content {
                padding: 25px 22px;
            }

            .login-header {
                padding: 28px 20px;
            }

            .brand-name {
                font-size: 21px;
            }
        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="login-container">

    <div class="login-header">

        <h1 class="brand-name">XPONENT GLOBAL</h1>

        <p>Technical Training College</p>

        <span class="portal-badge">STAFF PORTAL</span>

    </div>

    <div class="login-content">

        <h2 class="welcome-heading">Welcome Back</h2>

        <p class="welcome-text">
            Sign in to access your staff account.
        </p>

        <?php if (!empty($error)): ?>

            <div class="error-message">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>

        <?php endif; ?>

        <form method="POST" action="">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(
                    $_SESSION['staff_login_csrf'],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
            >

            <label for="email">Email Address</label>

            <input
                type="email"
                id="email"
                name="email"
                placeholder="Enter your staff email"
                value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                autocomplete="username"
                required
            >

            <label for="password">Password</label>

            <div class="password-wrapper">

                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="Enter your password"
                    autocomplete="current-password"
                    required
                >

                <button
                    type="button"
                    class="password-toggle"
                    aria-label="Show password"
                    onclick="
                        const field = document.getElementById('password');
                        const showing = field.type === 'text';

                        field.type = showing ? 'password' : 'text';

                        this.setAttribute(
                            'aria-label',
                            showing ? 'Show password' : 'Hide password'
                        );

                        this.innerHTML = showing
                            ? '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'2\' stroke-linecap=\'round\' stroke-linejoin=\'round\'><path d=\'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z\'/><circle cx=\'12\' cy=\'12\' r=\'3\'/></svg>'
                            : '<svg viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'currentColor\' stroke-width=\'2\' stroke-linecap=\'round\' stroke-linejoin=\'round\'><path d=\'M3 3l18 18\'/><path d=\'M10.6 10.6a2 2 0 0 0 2.8 2.8\'/><path d=\'M9.9 5.2A11 11 0 0 1 12 5c5 0 9 4 10 7a12 12 0 0 1-3.2 4.5\'/><path d=\'M6.2 6.2A12 12 0 0 0 2 12c1 3 5 7 10 7 1.2 0 2.3-.2 3.3-.6\'/></svg>';
                    "
                >

                    <svg viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2"
                         stroke-linecap="round" stroke-linejoin="round">

                        <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                        <circle cx="12" cy="12" r="3"/>

                    </svg>

                </button>

            </div>

            <button type="submit" class="login-button">
                Login to Staff Portal
            </button>

        </form>

    </div>

    <div class="login-footer">

        <a href="../index.php">
            Back to College Website
        </a>

        <p>
            <span class="footer-brand">XPONENT GLOBAL</span>
            &copy; <?= date('Y') ?>. All Rights Reserved.
        </p>

    </div>

</div>

</body>
</html>
