
<?php

require_once __DIR__ . '/auth.php';

// Generate CSRF token
if (
    empty($_SESSION['student_password_csrf']) ||
    !is_string($_SESSION['student_password_csrf'])
) {
    $_SESSION['student_password_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$success = '';

// Process password change
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['student_password_csrf'], $token)
    ) {
        $error = 'Invalid request. Please refresh the page and try again.';

    } else {

        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if (
            !is_string($currentPassword) ||
            !is_string($newPassword) ||
            !is_string($confirmPassword)
        ) {
            $error = 'Invalid password information submitted.';

        } elseif (
            $currentPassword === '' ||
            $newPassword === '' ||
            $confirmPassword === ''
        ) {
            $error = 'Please complete all password fields.';

        } else {

            // Retrieve the student's current password hash
            $stmt = $pdo->prepare("
                SELECT password_hash, must_change_password
                FROM users
                WHERE id = ?
                AND role = 'student'
                AND account_status = 'active'
                LIMIT 1
            ");

            $stmt->execute([(int) $_SESSION['student_user_id']]);

            $account = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$account) {

                $error = 'Your account could not be verified. Please contact the college.';

            } elseif ((int) $account['must_change_password'] !== 1) {

                $_SESSION['student_must_change_password'] = 0;

                header('Location: dashboard.php');
                exit;

            } elseif (!password_verify($currentPassword, $account['password_hash'])) {

                $error = 'Your current temporary password is incorrect.';

            } elseif ($newPassword !== $confirmPassword) {

                $error = 'The new password and confirmation do not match.';

            } elseif (strlen($newPassword) < 10) {

                $error = 'Your new password must contain at least 10 characters.';

            } elseif (
                !preg_match('/[A-Z]/', $newPassword) ||
                !preg_match('/[a-z]/', $newPassword) ||
                !preg_match('/[0-9]/', $newPassword) ||
                !preg_match('/[^a-zA-Z0-9]/', $newPassword)
            ) {

                $error = 'Use at least one uppercase letter, one lowercase letter, one number and one special character.';

            } elseif (password_verify($newPassword, $account['password_hash'])) {

                $error = 'Your new password must be different from your temporary password.';

            } else {

                try {

                    $newPasswordHash = password_hash(
                        $newPassword,
                        PASSWORD_DEFAULT
                    );

                    $update = $pdo->prepare("
                        UPDATE users
                        SET
                            password_hash = ?,
                            must_change_password = 0
                        WHERE id = ?
                        AND role = 'student'
                        AND account_status = 'active'
                        AND must_change_password = 1
                    ");

                    $update->execute([
                        $newPasswordHash,
                        (int) $_SESSION['student_user_id']
                    ]);

                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException(
                            'The password could not be updated. Please try again.'
                        );
                    }

                    // Update session
                    $_SESSION['student_must_change_password'] = 0;

                    unset($_SESSION['student_password_csrf']);

                    // Regenerate session ID after successful password change
                    session_regenerate_id(true);

                    header('Location: dashboard.php');
                    exit;

                } catch (Throwable $e) {

                    error_log(
                        'Student password change error: ' . $e->getMessage()
                    );

                    $error = 'We could not update your password. Please try again.';
                }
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

    <title>Change Password | Xponent Global Technical Training College</title>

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

        .wrapper {
            width: 100%;
            max-width: 490px;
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

        .card {
            background: var(--white);
            border-radius: 18px;
            padding: 38px 36px 32px;
            box-shadow: 0 18px 55px rgba(16,36,58,0.10);
            border: 1px solid rgba(255,255,255,0.9);
            position: relative;
            overflow: hidden;
        }

        .card::before {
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

        .heading {
            margin-bottom: 24px;
        }

        .eyebrow {
            color: var(--gold);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 9px;
        }

        .heading h2 {
            color: var(--navy);
            font-size: 26px;
            font-weight: 800;
            margin-bottom: 10px;
        }

        .heading p {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.7;
        }

        .notice {
            display: flex;
            gap: 12px;
            padding: 14px;
            margin-bottom: 23px;
            background: #fff9e9;
            border: 1px solid #f0dfad;
            border-left: 4px solid var(--gold);
            border-radius: 9px;
            color: #715717;
            font-size: 12px;
            line-height: 1.7;
        }

        .notice-icon {
            font-size: 19px;
            flex-shrink: 0;
        }

        .error-message {
            padding: 13px 14px;
            margin-bottom: 20px;
            background: #fff1f1;
            border: 1px solid #f4d0d0;
            border-left: 4px solid #c0392b;
            border-radius: 8px;
            color: #a12626;
            font-size: 13px;
            line-height: 1.6;
        }

        .form-group {
            margin-bottom: 19px;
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
            padding: 0 49px 0 15px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fbfcfe;
            color: var(--navy);
            font-family: inherit;
            font-size: 14px;
            outline: none;
            transition: all 0.25s ease;
        }

        .input-wrapper input:focus {
            background: #fff;
            border-color: var(--gold);
            box-shadow: 0 0 0 4px rgba(201,154,36,0.12);
        }

        .input-wrapper input::placeholder {
            color: #a1aab7;
        }

        .toggle-password {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            width: 32px;
            height: 32px;
            border: none;
            background: transparent;
            color: #8793a4;
            cursor: pointer;
            border-radius: 6px;
            font-size: 17px;
        }

        .toggle-password:hover {
            color: var(--gold);
            background: #f8f5ed;
        }

        .requirements {
            margin: 5px 0 22px;
            padding: 15px;
            background: #f7f9fc;
            border: 1px solid #edf0f4;
            border-radius: 9px;
        }

        .requirements h3 {
            font-size: 12px;
            color: var(--navy);
            margin-bottom: 10px;
        }

        .requirements ul {
            list-style: none;
        }

        .requirements li {
            font-size: 11px;
            color: var(--muted);
            margin: 7px 0;
            line-height: 1.5;
        }

        .requirements li::before {
            content: '•';
            color: var(--gold);
            font-size: 16px;
            margin-right: 8px;
        }

        .submit-button {
            width: 100%;
            height: 52px;
            border: none;
            border-radius: 9px;
            background: linear-gradient(110deg, var(--navy), var(--navy-light));
            color: white;
            font-family: inherit;
            font-size: 14px;
            font-weight: 800;
            cursor: pointer;
            box-shadow: 0 7px 18px rgba(16,36,58,0.18);
            transition: all 0.25s ease;
        }

        .submit-button:hover {
            background: linear-gradient(110deg, var(--gold), var(--gold-light));
            color: var(--navy);
            transform: translateY(-2px);
        }

        .footer {
            text-align: center;
            margin-top: 23px;
            color: #929dad;
            font-size: 11px;
            line-height: 1.7;
        }

        .footer strong {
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

            .card {
                padding: 32px 23px 27px;
            }

            .brand-header h1 {
                font-size: 19px;
            }

            .heading h2 {
                font-size: 23px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation-duration: 0.01ms !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="wrapper">

    <div class="brand-header">
        <div class="brand-logo">X</div>
        <h1>XPONENT GLOBAL</h1>
        <p>Technical Training College</p>
    </div>

    <div class="card">

        <div class="heading">
            <div class="eyebrow">Account Security</div>
            <h2>Change Your Password</h2>
            <p>
                Welcome, <?= htmlspecialchars($studentUser['full_name'], ENT_QUOTES, 'UTF-8') ?>.
                Before accessing your student portal, you must create a new password.
            </p>
        </div>

        <div class="notice">
            <span class="notice-icon">🔒</span>
            <span>
                You are currently using a temporary password issued by the college.
                For your account security, please replace it with your own password.
            </span>
        </div>

        <?php if ($error): ?>
            <div class="error-message" role="alert">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="" autocomplete="off">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION['student_password_csrf'], ENT_QUOTES, 'UTF-8') ?>"
            >

            <div class="form-group">
                <label for="current_password">Current Temporary Password</label>

                <div class="input-wrapper">
                    <input
                        type="password"
                        id="current_password"
                        name="current_password"
                        placeholder="Enter your temporary password"
                        autocomplete="current-password"
                        required
                    >

                    <button
                        type="button"
                        class="toggle-password"
                        data-target="current_password"
                        aria-label="Show current password"
                    >◉</button>
                </div>
            </div>

            <div class="form-group">
                <label for="new_password">New Password</label>

                <div class="input-wrapper">
                    <input
                        type="password"
                        id="new_password"
                        name="new_password"
                        placeholder="Create your new password"
                        autocomplete="new-password"
                        minlength="10"
                        required
                    >

                    <button
                        type="button"
                        class="toggle-password"
                        data-target="new_password"
                        aria-label="Show new password"
                    >◉</button>
                </div>
            </div>

            <div class="form-group">
                <label for="confirm_password">Confirm New Password</label>

                <div class="input-wrapper">
                    <input
                        type="password"
                        id="confirm_password"
                        name="confirm_password"
                        placeholder="Enter your new password again"
                        autocomplete="new-password"
                        minlength="10"
                        required
                    >

                    <button
                        type="button"
                        class="toggle-password"
                        data-target="confirm_password"
                        aria-label="Show confirmation password"
                    >◉</button>
                </div>
            </div>

            <div class="requirements">
                <h3>Password requirements</h3>
                <ul>
                    <li>At least 10 characters long.</li>
                    <li>At least one uppercase letter (A–Z).</li>
                    <li>At least one lowercase letter (a–z).</li>
                    <li>At least one number (0–9).</li>
                    <li>At least one special character (!, @, #, etc.).</li>
                    <li>Must be different from your temporary password.</li>
                </ul>
            </div>

            <button type="submit" class="submit-button">
                Save New Password & Continue
            </button>

        </form>

    </div>

    <div class="footer">
        <strong>XPONENT GLOBAL TECHNICAL TRAINING COLLEGE</strong>
        <br>
        Empowering Skills. Building Futures.
        <div class="gold-line"></div>
    </div>

</div>

<script>
    // Show/hide password fields
    document.querySelectorAll('.toggle-password').forEach(function(button) {

        button.addEventListener('click', function() {

            const target = document.getElementById(this.dataset.target);

            if (target.type === 'password') {
                target.type = 'text';
                this.setAttribute('aria-label', 'Hide password');
            } else {
                target.type = 'password';
                this.setAttribute('aria-label', 'Show password');
            }

        });

    });
</script>

</body>
</html>
