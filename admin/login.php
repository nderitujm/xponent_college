
<?php
require_once __DIR__ . '/../config/database.php';

ini_set('session.use_strict_mode', '1');

session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']),
    'samesite' => 'Lax'
]);

session_start();

if (($_SESSION['role'] ?? '') === 'admin') {
    header('Location: dashboard.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $token)) {

        $error = 'Invalid request. Refresh the page and try again.';

    } else {

        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        $stmt = $pdo->prepare(
            "SELECT id, full_name, email, password_hash, role, account_status
             FROM users WHERE email = ? LIMIT 1"
        );

        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (
            $user &&
            $user['role'] === 'admin' &&
            $user['account_status'] === 'active' &&
            password_verify($password, $user['password_hash'])
        ) {

            session_regenerate_id(true);

            $_SESSION['user_id'] = $user['id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role'] = $user['role'];

            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            header('Location: dashboard.php');
            exit;
        }

        $error = 'Incorrect email or password, or account is inactive.';
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Administrator Login | Xponent Global</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --white: #ffffff;
            --text: #263445;
            --muted: #778397;
            --border: #e0e5eb;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            font-family: Arial, sans-serif;
            background: linear-gradient(135deg, #0b1929, #102c50, #183b5c);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 25px;
        }

        /* MAIN LOGIN CONTAINER */

        .admin-login-container {
            width: 100%;
            max-width: 440px;
            background: var(--white);
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 15px 45px rgba(0,0,0,0.25);
        }

        /* HEADER */

        .login-header {
            background: var(--navy);
            padding: 35px 25px;
            text-align: center;
            border-bottom: 4px solid var(--gold);
        }

        .brand-name {
            color: var(--gold);
            font-size: 27px;
            font-weight: 800;
            letter-spacing: 1.5px;
            margin: 0 0 8px;
        }

        .brand-description {
            color: #dce3eb;
            font-size: 13px;
            margin: 0;
            line-height: 1.5;
        }

        .admin-badge {
            display: inline-block;
            margin-top: 18px;
            padding: 7px 17px;
            border: 1px solid var(--gold);
            border-radius: 30px;
            color: var(--gold-light);
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        /* LOGIN FORM */

        .login-body {
            padding: 35px;
        }

        .login-title {
            color: var(--navy);
            font-size: 24px;
            margin: 0 0 8px;
        }

        .login-subtitle {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.6;
            margin: 0 0 28px;
        }

        .form-group {
            margin-bottom: 22px;
        }

        .form-group label {
            display: block;
            color: var(--text);
            font-weight: bold;
            font-size: 14px;
            margin-bottom: 9px;
        }

        .form-group input {
            width: 100%;
            height: 48px;
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fbfcfe;
            color: var(--text);
            font-size: 15px;
            outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .form-group input:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(201,154,36,0.13);
            background: var(--white);
        }

        /* PASSWORD EYE ICON */

        .password-wrapper {
            position: relative;
            width: 100%;
        }

        .password-wrapper input {
            padding-right: 48px;
        }

        .password-toggle {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            width: 30px;
            height: 30px;
            padding: 5px;
            margin: 0;
            border: none;
            background: transparent;
            color: var(--muted);
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 5px;
        }

        .password-toggle:hover {
            color: var(--gold);
            background: #f8f5ec;
        }

        .password-toggle svg {
            width: 20px;
            height: 20px;
        }

        /* ERROR MESSAGE */

        .login-error {
            background: #fce8e8;
            color: #a52834;
            border: 1px solid #f5c2c7;
            padding: 13px;
            border-radius: 7px;
            font-size: 13px;
            line-height: 1.5;
            margin-bottom: 22px;
        }

        /* LOGIN BUTTON */

        .login-button {
            width: 100%;
            height: 49px;
            background: var(--navy);
            color: var(--white);
            border: 2px solid var(--navy);
            border-radius: 7px;
            font-size: 15px;
            font-weight: bold;
            cursor: pointer;
            transition: all 0.25s ease;
        }

        .login-button:hover {
            background: var(--gold);
            border-color: var(--gold);
            color: var(--navy);
            transform: translateY(-1px);
            box-shadow: 0 5px 15px rgba(201,154,36,0.2);
        }

        /* FOOTER */

        .login-footer {
            text-align: center;
            padding: 17px;
            background: #f8f9fb;
            border-top: 1px solid #edf0f4;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .login-footer span {
            color: var(--gold);
            font-weight: bold;
        }

        /* RESPONSIVE DESIGN */

        @media(max-width: 480px) {

            body {
                padding: 15px;
            }

            .login-body {
                padding: 25px 22px;
            }

            .login-header {
                padding: 28px 20px;
            }

            .brand-name {
                font-size: 23px;
            }

            .login-title {
                font-size: 22px;
            }

        }

    </style>

</head>

<body>

    <?php require_once __DIR__ . '/../includes/preloader.php'; ?>

    <main class="admin-login-container">

        <!-- BRAND HEADER -->

        <div class="login-header">

            <h1 class="brand-name">
                XPONENT GLOBAL
            </h1>

            <p class="brand-description">
                Technical Training College
            </p>

            <div class="admin-badge">
                Administrator Portal
            </div>

        </div>


        <!-- LOGIN FORM -->

        <div class="login-body">

            <h2 class="login-title">
                Welcome Back
            </h2>

            <p class="login-subtitle">
                Sign in to access your administration dashboard.
            </p>


            <?php if ($error): ?>

                <div class="login-error">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>

            <?php endif; ?>


            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
                >


                <!-- EMAIL -->

                <div class="form-group">

                    <label for="email">
                        Email Address
                    </label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="Enter your email address"
                        autocomplete="username"
                        required
                    >

                </div>


                <!-- PASSWORD -->

                <div class="form-group">

                    <label for="admin_password">
                        Password
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="admin_password"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="password-toggle"
                            aria-label="Show password"
                            onclick="toggleAdminPassword()"
                        >

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>

                        </button>

                    </div>

                </div>


                <!-- LOGIN BUTTON -->

                <button type="submit" class="login-button">
                    Sign In to Admin Portal
                </button>

            </form>

        </div>


        <!-- FOOTER -->

        <div class="login-footer">

            &copy; <?= date('Y') ?> 
            <span>Xponent Global Technical Training College</span>.

            <br>

            All rights reserved.

        </div>

    </main>


    <script>

        function toggleAdminPassword() {

            const password = document.getElementById('admin_password');

            const button = document.querySelector('.password-toggle');

            const showing = password.type === 'text';

            password.type = showing ? 'password' : 'text';

            button.setAttribute(
                'aria-label',
                showing ? 'Show password' : 'Hide password'
            );

            button.innerHTML = showing

                ? `<svg viewBox="0 0 24 24" fill="none"
                       stroke="currentColor" stroke-width="2"
                       stroke-linecap="round" stroke-linejoin="round">
                       <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                       <circle cx="12" cy="12" r="3"/>
                   </svg>`

                : `<svg viewBox="0 0 24 24" fill="none"
                       stroke="currentColor" stroke-width="2"
                       stroke-linecap="round" stroke-linejoin="round">
                       <path d="M3 3l18 18"/>
                       <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                       <path d="M9.9 5.2A11 11 0 0 1 12 5c5 0 9 4 10 7a12 12 0 0 1-3.2 4.5"/>
                       <path d="M6.2 6.2A12 12 0 0 0 2 12c1 3 5 7 10 7 1.2 0 2.3-.2 3.3-.6"/>
                   </svg>`;
        }

    </script>

</body>
</html>
