
<?php

require_once __DIR__ . '/auth.php';

$studentUserId = (int) $_SESSION['student_user_id'];

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function displayValue($value)
{
    return !empty($value) ? e($value) : 'Not provided';
}

// Generate CSRF token
if (empty($_SESSION['profile_csrf_token'])) {
    $_SESSION['profile_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['profile_csrf_token'];

$errorMessage = '';
$successMessage = '';

// Process profile updates
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrfToken, $submittedToken)) {

        $errorMessage = 'Invalid request. Please refresh the page and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        // UPDATE CONTACT INFORMATION
        if ($action === 'update_contact') {

            $phone = trim($_POST['phone'] ?? '');
            $address = trim($_POST['address'] ?? '');

            if (strlen($phone) > 30) {

                $errorMessage = 'Phone number must not exceed 30 characters.';

            } elseif (
                $phone !== '' &&
                !preg_match('/^[0-9+\s().-]{7,30}$/', $phone)
            ) {

                $errorMessage = 'Please enter a valid phone number.';

            } elseif (strlen($address) > 255) {

                $errorMessage = 'Address must not exceed 255 characters.';

            } else {

                try {

                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare("
                        UPDATE users
                        SET phone = ?
                        WHERE id = ?
                        AND role = 'student'
                    ");

                    $stmt->execute([
                        $phone !== '' ? $phone : null,
                        $studentUserId
                    ]);

                    $stmt = $pdo->prepare("
                        UPDATE student_profiles
                        SET address = ?
                        WHERE user_id = ?
                    ");

                    $stmt->execute([
                        $address !== '' ? $address : null,
                        $studentUserId
                    ]);

                    $pdo->commit();

                    header('Location: profile.php?status=contact_updated');
                    exit;

                } catch (PDOException $e) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log('Student profile update error: ' . $e->getMessage());

                    $errorMessage = 'Unable to update your contact information. Please try again.';
                }
            }
        }

        // CHANGE PASSWORD
        elseif ($action === 'change_password') {

            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (
                $currentPassword === '' ||
                $newPassword === '' ||
                $confirmPassword === ''
            ) {

                $errorMessage = 'Please complete all password fields.';

            } elseif (strlen($newPassword) < 8) {

                $errorMessage = 'Your new password must contain at least 8 characters.';

            } elseif (!hash_equals($newPassword, $confirmPassword)) {

                $errorMessage = 'The new password and confirmation do not match.';

            } else {

                try {

                    $stmt = $pdo->prepare("
                        SELECT password_hash
                        FROM users
                        WHERE id = ?
                        AND role = 'student'
                        LIMIT 1
                    ");

                    $stmt->execute([$studentUserId]);

                    $account = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$account || !password_verify(
                        $currentPassword,
                        $account['password_hash']
                    )) {

                        $errorMessage = 'Your current password is incorrect.';

                    } else {

                        $newPasswordHash = password_hash(
                            $newPassword,
                            PASSWORD_DEFAULT
                        );

                        $stmt = $pdo->prepare("
                            UPDATE users
                            SET password_hash = ?
                            WHERE id = ?
                            AND role = 'student'
                        ");

                        $stmt->execute([
                            $newPasswordHash,
                            $studentUserId
                        ]);

                        header('Location: profile.php?status=password_updated');
                        exit;
                    }

                } catch (PDOException $e) {

                    error_log('Student password update error: ' . $e->getMessage());

                    $errorMessage = 'Unable to change your password. Please try again.';
                }
            }
        }
    }
}

// Success messages
if (isset($_GET['status'])) {

    if ($_GET['status'] === 'contact_updated') {
        $successMessage = 'Your contact information has been updated successfully.';
    }

    if ($_GET['status'] === 'password_updated') {
        $successMessage = 'Your password has been changed successfully.';
    }
}

// Retrieve updated student profile information
$stmt = $pdo->prepare("
    SELECT
        u.full_name,
        u.email,
        u.phone,
        sp.admission_number,
        sp.national_id,
        sp.date_of_birth,
        sp.gender,
        sp.address,
        sp.admission_date,
        c.course_name,
        c.course_category,
        c.duration,
        e.academic_year,
        e.semester,
        e.enrolment_status,
        e.enrolment_date
    FROM users u
    LEFT JOIN student_profiles sp
        ON sp.user_id = u.id
    LEFT JOIN enrolments e
        ON e.student_id = sp.id
    LEFT JOIN courses c
        ON c.id = COALESCE(e.course_id, sp.course_id)
    WHERE u.id = ?
    ORDER BY e.id DESC
    LIMIT 1
");

$stmt->execute([$studentUserId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Profile | Xponent Global</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #263445;
        }

        header {
            background: #10243a;
            color: white;
            padding: 20px 7%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        header h2 {
            margin: 0;
            color: #c99a24;
        }

        header p {
            margin: 5px 0 0;
        }

        nav a {
            color: white;
            text-decoration: none;
            margin-left: 15px;
            font-weight: bold;
        }

        nav a:hover {
            color: #c99a24;
        }

        .container {
            max-width: 1000px;
            margin: 35px auto;
            padding: 0 20px;
        }

        .page-heading {
            margin-bottom: 25px;
        }

        .page-heading h1 {
            color: #10243a;
            margin-bottom: 8px;
        }

        .profile-card {
            background: white;
            padding: 28px;
            border-radius: 10px;
            margin-bottom: 25px;
            box-shadow: 0 3px 12px rgba(0,0,0,0.06);
        }

        .profile-card h2 {
            color: #10243a;
            border-bottom: 2px solid #c99a24;
            padding-bottom: 12px;
            margin-top: 0;
        }

        .details-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 22px;
        }

        .detail {
            padding: 12px;
            background: #f8f9fb;
            border-radius: 6px;
        }

        .detail label {
            display: block;
            color: #687789;
            font-size: 13px;
            margin-bottom: 7px;
        }

        .detail p {
            margin: 0;
            font-weight: bold;
            overflow-wrap: anywhere;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 20px;
        }

        .form-group {
            margin-bottom: 18px;
        }

        .form-group label {
            display: block;
            font-weight: bold;
            margin-bottom: 8px;
            color: #34465a;
            font-size: 14px;
        }

        .form-group input {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccd3dc;
            border-radius: 6px;
            font-size: 15px;
            outline: none;
        }

        .form-group input:focus {
            border-color: #c99a24;
            box-shadow: 0 0 0 2px rgba(201,154,36,0.12);
        }

        /* PASSWORD EYE ICON */

        .password-wrapper {
            position: relative;
            width: 100%;
        }

        .password-wrapper input {
            width: 100%;
            padding-right: 48px !important;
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
            color: #778397;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 5px;
            z-index: 5;
        }

        .password-toggle:hover {
            color: #c99a24;
            background: #f4f6f9;
        }

        .password-toggle:focus {
            outline: 2px solid #c99a24;
            outline-offset: 2px;
        }

        .password-toggle svg {
            width: 20px;
            height: 20px;
            display: block;
        }

        .form-note {
            color: #687789;
            font-size: 13px;
            margin-top: 6px;
        }

        .submit-btn {
            background: #10243a;
            color: white;
            border: none;
            padding: 13px 22px;
            border-radius: 5px;
            cursor: pointer;
            font-weight: bold;
            font-size: 14px;
        }

        .submit-btn:hover {
            background: #1b3b5c;
        }

        .back-btn {
            display: inline-block;
            background: #10243a;
            color: white;
            text-decoration: none;
            padding: 12px 20px;
            border-radius: 5px;
            margin-top: 10px;
        }

        .back-btn:hover {
            background: #1b3b5c;
        }

        .alert {
            padding: 15px 18px;
            border-radius: 7px;
            margin-bottom: 20px;
            line-height: 1.5;
        }

        .alert-success {
            background: #d1e7dd;
            color: #0f5132;
            border: 1px solid #badbcc;
        }

        .alert-error {
            background: #f8d7da;
            color: #842029;
            border: 1px solid #f5c2c7;
        }

        .empty {
            background: #fff3cd;
            padding: 18px;
            border-radius: 7px;
            color: #664d03;
        }

        .security-note {
            background: #f8f9fb;
            border-left: 4px solid #c99a24;
            padding: 13px;
            margin-bottom: 20px;
            color: #526274;
            font-size: 13px;
            line-height: 1.6;
        }

        footer {
            background: #10243a;
            color: white;
            text-align: center;
            padding: 20px;
            margin-top: 50px;
        }

        @media(max-width: 650px) {

            .details-grid,
            .form-grid {
                grid-template-columns: 1fr;
            }

            header {
                padding: 20px;
            }

            nav a {
                margin-left: 0;
                margin-right: 12px;
            }

            .profile-card {
                padding: 20px;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header>

    <div>
        <h2>XPONENT GLOBAL</h2>
        <p>Student Portal</p>
    </div>

    <nav>
        <a href="dashboard.php">Dashboard</a>
        <a href="profile.php">My Profile</a>
        <a href="logout.php">Logout</a>
    </nav>

</header>

<main class="container">

    <div class="page-heading">

        <h1>My Student Profile</h1>

        <p>
            View your personal, admission and course information,
            update your contact details and manage your account security.
        </p>

    </div>

    <?php if ($successMessage): ?>

        <div class="alert alert-success">
            <?= e($successMessage) ?>
        </div>

    <?php endif; ?>

    <?php if ($errorMessage): ?>

        <div class="alert alert-error">
            <?= e($errorMessage) ?>
        </div>

    <?php endif; ?>


    <?php if ($student && !empty($student['admission_number'])): ?>


        <!-- PERSONAL INFORMATION -->

        <section class="profile-card">

            <h2>Personal Information</h2>

            <div class="details-grid">

                <div class="detail">
                    <label>Full Name</label>
                    <p><?= displayValue($student['full_name']) ?></p>
                </div>

                <div class="detail">
                    <label>Email Address</label>
                    <p><?= displayValue($student['email']) ?></p>
                </div>

                <div class="detail">
                    <label>Phone Number</label>
                    <p><?= displayValue($student['phone']) ?></p>
                </div>

                <div class="detail">
                    <label>National ID</label>
                    <p><?= displayValue($student['national_id']) ?></p>
                </div>

                <div class="detail">
                    <label>Gender</label>
                    <p><?= displayValue($student['gender']) ?></p>
                </div>

                <div class="detail">
                    <label>Date of Birth</label>
                    <p><?= displayValue($student['date_of_birth']) ?></p>
                </div>

                <div class="detail">
                    <label>Address</label>
                    <p><?= displayValue($student['address']) ?></p>
                </div>

            </div>

        </section>


        <!-- EDIT CONTACT INFORMATION -->

        <section class="profile-card">

            <h2>Edit Contact Information</h2>

            <p>
                Update your phone number and residential address.
            </p>

            <form method="POST" action="profile.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="update_contact"
                >

                <div class="form-grid">

                    <div class="form-group">

                        <label for="phone">Phone Number</label>

                        <input
                            type="text"
                            id="phone"
                            name="phone"
                            maxlength="30"
                            value="<?= e($student['phone']) ?>"
                            placeholder="Enter your phone number"
                        >

                    </div>

                    <div class="form-group">

                        <label for="address">Residential Address</label>

                        <input
                            type="text"
                            id="address"
                            name="address"
                            maxlength="255"
                            value="<?= e($student['address']) ?>"
                            placeholder="Enter your address"
                        >

                    </div>

                </div>

                <button type="submit" class="submit-btn">
                    Save Contact Information
                </button>

            </form>

        </section>


        <!-- ADMISSION INFORMATION -->

        <section class="profile-card">

            <h2>Admission Information</h2>

            <div class="details-grid">

                <div class="detail">
                    <label>Admission Number</label>
                    <p><?= displayValue($student['admission_number']) ?></p>
                </div>

                <div class="detail">
                    <label>Admission Date</label>
                    <p><?= displayValue($student['admission_date']) ?></p>
                </div>

            </div>

        </section>


        <!-- COURSE INFORMATION -->

        <section class="profile-card">

            <h2>Course Information</h2>

            <div class="details-grid">

                <div class="detail">
                    <label>Course Name</label>
                    <p><?= displayValue($student['course_name']) ?></p>
                </div>

                <div class="detail">
                    <label>Course Category</label>
                    <p><?= displayValue($student['course_category']) ?></p>
                </div>

                <div class="detail">
                    <label>Course Duration</label>
                    <p><?= displayValue($student['duration']) ?></p>
                </div>

                <div class="detail">
                    <label>Academic Year</label>
                    <p><?= displayValue($student['academic_year']) ?></p>
                </div>

                <div class="detail">
                    <label>Semester</label>
                    <p><?= displayValue($student['semester']) ?></p>
                </div>

                <div class="detail">
                    <label>Enrolment Status</label>
                    <p><?= displayValue($student['enrolment_status']) ?></p>
                </div>

                <div class="detail">
                    <label>Enrolment Date</label>
                    <p><?= displayValue($student['enrolment_date']) ?></p>
                </div>

            </div>

        </section>


        <!-- CHANGE PASSWORD -->

        <section class="profile-card">

            <h2>Change Password</h2>

            <div class="security-note">
                For your security, enter your current password before
                creating a new password. Your new password must contain
                at least 8 characters.
            </div>

            <form method="POST" action="profile.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="change_password"
                >

                <!-- CURRENT PASSWORD -->

                <div class="form-group">

                    <label for="current_password">
                        Current Password
                    </label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="current_password"
                            name="current_password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="password-toggle"
                            aria-label="Show current password"
                            onclick="togglePassword('current_password', this)"
                        >
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2"
                                 stroke-linecap="round" stroke-linejoin="round">
                                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                        </button>

                    </div>

                </div>


                <div class="form-grid">

                    <!-- NEW PASSWORD -->

                    <div class="form-group">

                        <label for="new_password">
                            New Password
                        </label>

                        <div class="password-wrapper">

                            <input
                                type="password"
                                id="new_password"
                                name="new_password"
                                minlength="8"
                                autocomplete="new-password"
                                required
                            >

                            <button
                                type="button"
                                class="password-toggle"
                                aria-label="Show new password"
                                onclick="togglePassword('new_password', this)"
                            >
                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="2"
                                     stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                            </button>

                        </div>

                    </div>


                    <!-- CONFIRM PASSWORD -->

                    <div class="form-group">

                        <label for="confirm_password">
                            Confirm New Password
                        </label>

                        <div class="password-wrapper">

                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                minlength="8"
                                autocomplete="new-password"
                                required
                            >

                            <button
                                type="button"
                                class="password-toggle"
                                aria-label="Show confirm password"
                                onclick="togglePassword('confirm_password', this)"
                            >
                                <svg viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="2"
                                     stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                            </button>

                        </div>

                    </div>

                </div>

                <button type="submit" class="submit-btn">
                    Change Password
                </button>

            </form>

        </section>


    <?php else: ?>

        <div class="empty">

            Your student profile is not yet available.
            Please contact the college administration.

        </div>

    <?php endif; ?>


    <a href="dashboard.php" class="back-btn">
        Back to Dashboard
    </a>

</main>

<footer>

    &copy; <?= date('Y') ?> Xponent Global Technical Training College.
    All rights reserved.

</footer>


<script>

// Independent show/hide functionality for each password field

function togglePassword(inputId, button) {

    const input = document.getElementById(inputId);

    if (!input) {
        return;
    }

    const isPassword = input.type === 'password';

    input.type = isPassword ? 'text' : 'password';

    button.setAttribute(
        'aria-label',
        isPassword ? 'Hide password' : 'Show password'
    );

    if (isPassword) {

        // Eye-off icon
        button.innerHTML = `
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <path d="M3 3l18 18"/>
                <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                <path d="M9.9 5.2A11 11 0 0 1 12 5c5 0 9 4 10 7a12 12 0 0 1-3.2 4.5"/>
                <path d="M6.2 6.2A12 12 0 0 0 2 12c1 3 5 7 10 7 1.2 0 2.3-.2 3.3-.6"/>
            </svg>
        `;

    } else {

        // Normal eye icon
        button.innerHTML = `
            <svg viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2"
                 stroke-linecap="round" stroke-linejoin="round">
                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                <circle cx="12" cy="12" r="3"/>
            </svg>
        `;

    }

}

</script>

</body>
</html>
