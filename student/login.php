
<?php
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Redirect authenticated students to the appropriate page
if (!empty($_SESSION['student_user_id'])) {
    if (!empty($_SESSION['student_must_change_password'])) {
        header('Location: change_password.php');
    } else {
        header('Location: dashboard.php');
    }
    exit;
}

// Generate CSRF token
if (
    empty($_SESSION['student_login_csrf']) ||
    !is_string($_SESSION['student_login_csrf'])
) {
    $_SESSION['student_login_csrf'] = bin2hex(random_bytes(32));
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['student_login_csrf'], $token)
    ) {
        $error = 'Invalid request. Please refresh the page and try again.';
    } else {

        $email = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            $error = 'Enter a valid email address and password.';
        } else {

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    full_name,
                    email,
                    password_hash,
                    role,
                    account_status,
                    must_change_password
                FROM users
                WHERE email = ?
                LIMIT 1
            ");

            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                $user &&
                $user['role'] === 'student' &&
                $user['account_status'] === 'active' &&
                password_verify($password, $user['password_hash'])
            ) {

                session_regenerate_id(true);

                $_SESSION['student_user_id'] = (int) $user['id'];
                $_SESSION['student_name'] = $user['full_name'];
                $_SESSION['student_email'] = $user['email'];

                // Remember whether the student must change their password
                $_SESSION['student_must_change_password'] =
                    (int) $user['must_change_password'];

                unset($_SESSION['student_login_csrf']);

                // Force first-time password change
                if ((int) $user['must_change_password'] === 1) {
                    header('Location: change_password.php');
                } else {
                    header('Location: dashboard.php');
                }

                exit;

            } else {
                $error = 'Incorrect email or password, or your account is inactive.';
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Student Login | Xponent Global Technical Training College</title>

    <meta name="theme-color" content="#10243a">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --text: #26364a;
            --muted: #778397;
            --border: #e0e5ec;
            --white: #ffffff;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            font-family: 'Inter', Arial, sans-serif;
            background:
                radial-gradient(circle at 10% 15%, rgba(201,154,36,0.12), transparent 30%),
                radial-gradient(circle at 90% 85%, rgba(27,59,92,0.13), transparent 35%),
                #f3f6fa;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 35px 18px;
            color: var(--text);
        }

        .login-wrapper {
            width: 100%;
            max-width: 470px;
        }

        .brand-header {
            text-align: center;
            margin-bottom: 25px;
        }

        .brand-logo {
            width: 66px;
            height: 66px;
            margin: 0 auto 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(145deg, var(--navy), #1d4265);
            border: 2px solid var(--gold);
            border-radius: 17px;
            color: var(--gold-light);
            font-size: 36px;
            font-weight: 800;
            box-shadow: 0 8px 20px rgba(16,36,58,0.18);
            position: relative;
        }

        .brand-logo::after {
            content: '';
            position: absolute;
            inset: 5px;
            border: 1px solid rgba(225,185,79,0.4);
            border-radius: 12px;
        }

        .brand-header h1 {
            font-size: 22px;
            font-weight: 800;
            letter-spacing: 1.2px;
            color: var(--navy);
            margin-bottom: 7px;
        }

        .brand-header p {
            font-size: 12px;
            color: var(--muted);
            font-weight: 600;
            letter-spacing: 1.1px;
            text-transform: uppercase;
        }

        .login-card {
            background: var(--white);
            border-radius: 18px;
            padding: 38px 36px 32px;
            box-shadow: 0 18px 55px rgba(16,36,58,0.10);
            border: 1px solid rgba(255,255,255,0.9);
            position: relative;
            overflow: hidden;
        }

        .login-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 5px;
            background: linear-gradient(
                90deg,
                var(--navy),
                var(--gold),
                var(--gold-light),
                var(--navy)
            );
        }

        .login-heading {
            margin-bottom: 28px;
        }

        .login-heading .eyebrow {
            color: var(--gold);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 9px;
        }

        .login-heading h2 {
            color: var(--navy);
            font-size: 27px;
            font-weight: 800;
            margin-bottom: 9px;
        }

        .login-heading p {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
        }

        .error-message {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 13px 14px;
            margin-bottom: 22px;
            background: #fff1f1;
            border: 1px solid #f4d0d0;
            border-left: 4px solid #c0392b;
            border-radius: 8px;
            color: #a12626;
            font-size: 13px;
            line-height: 1.5;
        }

        .error-icon {
            font-size: 17px;
            font-weight: 800;
        }

        .form-group {
            margin-bottom: 21px;
        }

        .form-group label {
            display: block;
            margin-bottom: 9px;
            color: var(--navy);
            font-size: 13px;
            font-weight: 700;
        }

        .input-wrapper {
            position: relative;
        }

        .input-wrapper input {
            width: 100%;
            height: 51px;
            padding: 0 15px 0 45px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fbfcfe;
            color: var(--navy);
            font-family: inherit;
            font-size: 14px;
            outline: none;
            transition: all 0.25s ease;
        }

        .input-wrapper input::placeholder {
            color: #a1aab7;
        }

        .input-wrapper input:focus {
            background: #fff;
            border-color: var(--gold);
            box-shadow: 0 0 0 4px rgba(201,154,36,0.12);
        }

        .input-icon {
            position: absolute;
            top: 50%;
            left: 15px;
            transform: translateY(-50%);
            width: 17px;
            height: 17px;
            color: #8793a4;
            pointer-events: none;
        }

        .password-wrapper input {
            padding-right: 49px;
        }

        .password-toggle {
            position: absolute;
            right: 11px;
            top: 50%;
            transform: translateY(-50%);
            width: 32px;
            height: 32px;
            border: none;
            background: transparent;
            color: #8793a4;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 6px;
            transition: 0.2s;
        }

        .password-toggle:hover {
            color: var(--gold);
            background: #f8f5ed;
        }

        .password-toggle svg {
            width: 19px;
            height: 19px;
        }

        .login-button {
            width: 100%;
            height: 52px;
            margin-top: 7px;
            border: none;
            border-radius: 9px;
            background: linear-gradient(110deg, var(--navy), var(--navy-light));
            color: white;
            font-family: inherit;
            font-size: 14px;
            font-weight: 800;
            letter-spacing: 0.4px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            box-shadow: 0 7px 18px rgba(16,36,58,0.18);
            transition: all 0.25s ease;
        }

        .login-button:hover {
            background: linear-gradient(110deg, var(--gold), var(--gold-light));
            color: var(--navy);
            transform: translateY(-2px);
            box-shadow: 0 10px 22px rgba(201,154,36,0.23);
        }

        .login-button:active {
            transform: translateY(0);
        }

        .login-button svg {
            width: 18px;
            height: 18px;
        }

        .card-divider {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 25px 0;
            color: #a1aab7;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.5px;
        }

        .card-divider::before,
        .card-divider::after {
            content: '';
            flex: 1;
            height: 1px;
            background: #edf0f4;
        }

        .back-link {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            text-decoration: none;
            color: var(--navy);
            font-size: 13px;
            font-weight: 700;
            transition: 0.2s;
        }

        .back-link:hover {
            color: var(--gold);
        }

        .back-link svg {
            width: 17px;
            height: 17px;
        }

        .login-footer {
            text-align: center;
            margin-top: 23px;
            color: #929dad;
            font-size: 11px;
            line-height: 1.7;
        }

        .login-footer strong {
            color: var(--navy);
        }

        .gold-line {
            width: 45px;
            height: 3px;
            background: var(--gold);
            border-radius: 10px;
            margin: 13px auto 0;
        }

        @media (max-width: 500px) {
            body {
                padding: 25px 14px;
            }

            .login-card {
                padding: 32px 23px 27px;
                border-radius: 14px;
            }

            .brand-header h1 {
                font-size: 19px;
            }

            .brand-header p {
                font-size: 10px;
            }

            .login-heading h2 {
                font-size: 24px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation-duration: 0.01ms !important;
                transition-duration: 0.01ms !important;
                scroll-behavior: auto !important;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="login-wrapper">

    <div class="brand-header">
        <div class="brand-logo">X</div>
        <h1>XPONENT GLOBAL</h1>
        <p>Technical Training College</p>
    </div>

    <div class="login-card">

        <div class="login-heading">
            <div class="eyebrow">Student Portal</div>
            <h2>Welcome Back</h2>
            <p>
                Sign in to access your academic information,
                examination results, timetable and student services.
            </p>
        </div>

        <?php if ($error): ?>
            <div class="error-message" role="alert">
                <span class="error-icon">!</span>
                <span>
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
        <?php endif; ?>

        <form method="POST" action="">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION['student_login_csrf'], ENT_QUOTES, 'UTF-8') ?>"
            >

            <div class="form-group">
                <label for="email">Email Address</label>

                <div class="input-wrapper">

                    <svg class="input-icon" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor"
                         stroke-width="2" stroke-linecap="round"
                         stroke-linejoin="round">
                        <rect x="3" y="5" width="18" height="14" rx="2"/>
                        <path d="m3 7 9 6 9-6"/>
                    </svg>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        placeholder="Enter your registered email"
                        autocomplete="username"
                        value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                        required
                        autofocus
                    >

                </div>
            </div>

            <div class="form-group">
                <label for="password">Password</label>

                <div class="input-wrapper password-wrapper">

                    <svg class="input-icon" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor"
                         stroke-width="2" stroke-linecap="round"
                         stroke-linejoin="round">
                        <rect x="3" y="10" width="18" height="11" rx="2"/>
                        <path d="M7 10V7a5 5 0 0 1 10 0v3"/>
                    </svg>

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
                        id="passwordToggle"
                        aria-label="Show password"
                        aria-pressed="false"
                    >
                        <svg id="eyeIcon" viewBox="0 0 24 24"
                             fill="none" stroke="currentColor"
                             stroke-width="2" stroke-linecap="round"
                             stroke-linejoin="round">
                            <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                            <circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>

                </div>
            </div>

            <button type="submit" class="login-button">
                <span>Login to Student Portal</span>

                <svg viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2"
                     stroke-linecap="round" stroke-linejoin="round">
                    <path d="M5 12h14"/>
                    <path d="m12 5 7 7-7 7"/>
                </svg>
            </button>

        </form>

        <div class="card-divider">
            XPONENT GLOBAL
        </div>

        <a href="../index.php" class="back-link">

            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <path d="m15 18-6-6 6-6"/>
                <path d="M9 12h12"/>
                <path d="M3 4v16"/>
            </svg>

            Back to College Website

        </a>

    </div>

    <div class="login-footer">
        <strong>XPONENT GLOBAL TECHNICAL TRAINING COLLEGE</strong>
        <br>
        Empowering Skills. Building Futures.
        <div class="gold-line"></div>
    </div>

</div>

<script>
    // Password visibility toggle
    const passwordField = document.getElementById('password');
    const passwordToggle = document.getElementById('passwordToggle');
    const eyeIcon = document.getElementById('eyeIcon');

    const eyeOpen = `
        <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
        <circle cx="12" cy="12" r="3"/>
    `;

    const eyeClosed = `
        <path d="M3 3l18 18"/>
        <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
        <path d="M9.9 5.2A11 11 0 0 1 12 5c5 0 9 4 10 7a12 12 0 0 1-3.2 4.5"/>
        <path d="M6.2 6.2A12 12 0 0 0 2 12c1 3 5 7 10 7 1.2 0 2.3-.2 3.3-.6"/>
    `;

    passwordToggle.addEventListener('click', function () {

        const isHidden = passwordField.type === 'password';

        passwordField.type = isHidden ? 'text' : 'password';

        eyeIcon.innerHTML = isHidden ? eyeClosed : eyeOpen;

        this.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        this.setAttribute('aria-pressed', isHidden ? 'true' : 'false');

    });
</script>

</body>
</html>
