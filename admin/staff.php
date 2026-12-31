
<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| GENERATE SECURE STAFF PASSWORD
|--------------------------------------------------------------------------
*/

function generateStaffPassword()
{
    return bin2hex(random_bytes(10));
}

/*
|--------------------------------------------------------------------------
| SEND STAFF ACCOUNT EMAIL
|--------------------------------------------------------------------------
*/

function sendStaffCredentialsEmail(
    $email,
    $fullName,
    $staffNumber,
    $password,
    $emailType = 'created'
) {
    require_once __DIR__ . '/../vendor/autoload.php';

    $mailConfig = require __DIR__ . '/../config/mail.php';

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);

    $mail->isSMTP();
    $mail->Host       = $mailConfig['host'];
    $mail->SMTPAuth   = true;
    $mail->Username   = $mailConfig['username'];
    $mail->Password   = $mailConfig['password'];
    $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    $mail->Port       = (int)$mailConfig['port'];
    $mail->CharSet    = 'UTF-8';

    $mail->setFrom(
        $mailConfig['from_email'],
        $mailConfig['from_name']
    );

    $mail->addAddress($email, $fullName);

    /*
     * STAFF PORTAL URL
     *
     * Prefer the configured URL.
     * If it is not configured, construct the URL automatically.
     */

    $portalUrl = trim($mailConfig['staff_portal_url'] ?? '');

    if ($portalUrl === '') {

        $scheme = (
            !empty($_SERVER['HTTPS']) &&
            $_SERVER['HTTPS'] !== 'off'
        ) ? 'https' : 'http';

        $projectPath = dirname(dirname($_SERVER['SCRIPT_NAME']));

        $portalUrl = $scheme . '://' .
            $_SERVER['HTTP_HOST'] .
            rtrim($projectPath, '/') .
            '/staff/login.php';
    }

    $safeName = htmlspecialchars(
        $fullName,
        ENT_QUOTES,
        'UTF-8'
    );

    $safeNumber = htmlspecialchars(
        $staffNumber,
        ENT_QUOTES,
        'UTF-8'
    );

    $safeEmail = htmlspecialchars(
        $email,
        ENT_QUOTES,
        'UTF-8'
    );

    $safePassword = htmlspecialchars(
        $password,
        ENT_QUOTES,
        'UTF-8'
    );

    $safePortalUrl = htmlspecialchars(
        $portalUrl,
        ENT_QUOTES,
        'UTF-8'
    );

    $mail->isHTML(true);

    if ($emailType === 'reset') {

        $mail->Subject =
            'Staff Portal Password Reset - Xponent Global Technical Training College';

        $heading = 'Your Staff Portal Password Has Been Reset';

        $intro =
            'Your staff portal password has been reset by the college administrator.';

    } else {

        $mail->Subject =
            'Staff Portal Account - Xponent Global Technical Training College';

        $heading = 'Welcome to Xponent Global Technical Training College';

        $intro =
            'Your staff profile and staff portal login account have been created successfully.';
    }

    $mail->Body = "
        <div style='font-family:Arial,sans-serif;max-width:650px;margin:auto;color:#263445;line-height:1.7;'>

            <div style='background:#10243a;padding:25px;text-align:center;'>

                <h2 style='color:#e1b94f;margin:0;'>
                    XPONENT GLOBAL
                </h2>

                <p style='color:white;margin:5px 0 0;'>
                    TECHNICAL TRAINING COLLEGE
                </p>

            </div>

            <div style='padding:25px;border:1px solid #ddd;'>

                <h2>{$heading}</h2>

                <p>Dear {$safeName},</p>

                <p>{$intro}</p>

                <h3>Your Staff Account Details</h3>

                <p>
                    <strong>Staff Number:</strong> {$safeNumber}<br>

                    <strong>Login Email:</strong> {$safeEmail}<br>

                    <strong>Password:</strong>

                    <span style='background:#fff3cd;padding:8px;font-weight:bold;'>
                        {$safePassword}
                    </span>
                </p>

                <p>
                    <a href='{$safePortalUrl}'
                       style='display:inline-block;background:#c99a24;color:#10243a;padding:12px 22px;text-decoration:none;font-weight:bold;border-radius:5px;'>

                        LOGIN TO STAFF PORTAL

                    </a>
                </p>

                <p style='color:#b42318;'>

                    <strong>Security Notice:</strong>

                    Keep your password confidential.
                    Your password remains valid until it is changed
                    by an administrator.

                </p>

                <p>

                    Regards,<br>

                    <strong>Human Resource Management</strong><br>

                    Xponent Global Technical Training College

                </p>

            </div>

            <p style='font-size:12px;color:#777;text-align:center;'>

                This is an automated staff account notification.
                Please do not reply to this email.

            </p>

        </div>
    ";

    $mail->AltBody =
        "Dear {$fullName},\n\n" .
        "{$intro}\n\n" .
        "Staff Number: {$staffNumber}\n" .
        "Login Email: {$email}\n" .
        "Password: {$password}\n\n" .
        "Staff Portal: {$portalUrl}\n\n" .
        "Keep your password confidential.";

    $mail->send();
}

/*
|--------------------------------------------------------------------------
| CSRF TOKEN
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';

/*
|--------------------------------------------------------------------------
| LOAD ACTIVE COURSES
|--------------------------------------------------------------------------
*/

$courseStmt = $pdo->query("
    SELECT id, course_name, course_category
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name ASC
");

$courses = $courseStmt->fetchAll(PDO::FETCH_ASSOC);

$courseNames = array_column($courses, 'course_name');

/*
|--------------------------------------------------------------------------
| HANDLE FORM SUBMISSIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_token'], $token)
    ) {

        $error = 'Invalid request. Please refresh the page.';

    } else {

        $action = $_POST['action'] ?? '';

        /*
        |--------------------------------------------------------------------------
        | REGISTER OR UPDATE STAFF
        |--------------------------------------------------------------------------
        */

        if ($action === 'save') {

            $id = filter_input(
                INPUT_POST,
                'id',
                FILTER_VALIDATE_INT
            );

            $fullName = trim($_POST['full_name'] ?? '');

            $email = strtolower(trim($_POST['email'] ?? ''));

            $phone = trim($_POST['phone'] ?? '');

            $gender = trim($_POST['gender'] ?? '');

            $jobTitle = trim($_POST['job_title'] ?? '');

            // Department automatically follows selected course.
            $department = $jobTitle;

            $employmentType = $_POST['employment_type'] ?? 'Permanent';

            $employmentDate = trim($_POST['employment_date'] ?? '');

            $staffStatus = $_POST['staff_status'] ?? 'Active';

            $address = trim($_POST['address'] ?? '');

            // Automatically use today's date for new staff.
            if (!$id && $employmentDate === '') {
                $employmentDate = date('Y-m-d');
            }

            $allowedTypes = [
                'Permanent',
                'Contract',
                'Part-time',
                'Temporary'
            ];

            $allowedStatuses = [
                'Active',
                'Inactive',
                'On Leave'
            ];

            $allowedGenders = [
                '',
                'Male',
                'Female',
                'Other'
            ];

            /*
             * Allow an existing saved course name when editing
             * a staff member whose course has since been deactivated.
             */

            $existingCourseAllowed = false;

            if ($id) {

                $existingStmt = $pdo->prepare("
                    SELECT job_title
                    FROM staff_profiles
                    WHERE id = ?
                    LIMIT 1
                ");

                $existingStmt->execute([$id]);

                $existingJobTitle = $existingStmt->fetchColumn();

                $existingCourseAllowed =
                    $existingJobTitle !== false &&
                    $existingJobTitle === $jobTitle;
            }

            $validCourse = in_array(
                $jobTitle,
                $courseNames,
                true
            ) || $existingCourseAllowed;

            /*
             * VALIDATION
             */

            if (
                $fullName === '' ||
                $email === '' ||
                $phone === '' ||
                $jobTitle === ''
            ) {

                $error = 'Please complete all required fields.';

            } elseif (!$validCourse) {

                $error = 'Please select a valid course from the list.';

            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

                $error = 'Please enter a valid email address.';

            } elseif (
                !in_array($employmentType, $allowedTypes, true) ||
                !in_array($staffStatus, $allowedStatuses, true) ||
                !in_array($gender, $allowedGenders, true)
            ) {

                $error = 'Invalid staff information selected.';

            } elseif ($employmentDate !== '') {

                $dateObject = DateTime::createFromFormat(
                    '!Y-m-d',
                    $employmentDate
                );

                if (
                    !$dateObject ||
                    $dateObject->format('Y-m-d') !== $employmentDate
                ) {

                    $error = 'Please enter a valid employment date.';
                }
            }

            /*
             * SAVE STAFF RECORD
             */

            if ($error === '') {

                try {

                    /*
                    |--------------------------------------------------------------------------
                    | UPDATE EXISTING STAFF
                    |--------------------------------------------------------------------------
                    */

                    if ($id) {

                        $pdo->beginTransaction();

                        /*
                         * Lock existing staff record.
                         */

                        $profileStmt = $pdo->prepare("
                            SELECT id, user_id
                            FROM staff_profiles
                            WHERE id = ?
                            FOR UPDATE
                        ");

                        $profileStmt->execute([$id]);

                        $existingProfile = $profileStmt->fetch(
                            PDO::FETCH_ASSOC
                        );

                        if (!$existingProfile) {

                            throw new RuntimeException(
                                'Staff record not found.'
                            );
                        }

                        $linkedUserId = !empty($existingProfile['user_id'])
                            ? (int)$existingProfile['user_id']
                            : null;

                        /*
                         * Check email uniqueness for linked accounts.
                         */

                        if ($linkedUserId) {

                            $emailCheck = $pdo->prepare("
                                SELECT id
                                FROM users
                                WHERE email = ?
                                  AND id <> ?
                                LIMIT 1
                            ");

                            $emailCheck->execute([
                                $email,
                                $linkedUserId
                            ]);

                            if ($emailCheck->fetch()) {

                                throw new RuntimeException(
                                    'This email address already belongs to another login account.'
                                );
                            }
                        }

                        /*
                         * Update staff profile.
                         */

                        $stmt = $pdo->prepare("
                            UPDATE staff_profiles SET

                                full_name = ?,
                                email = ?,
                                phone = ?,
                                gender = ?,
                                department = ?,
                                job_title = ?,
                                employment_type = ?,
                                employment_date = ?,
                                staff_status = ?,
                                address = ?

                            WHERE id = ?
                        ");

                        $stmt->execute([

                            $fullName,
                            $email,
                            $phone,
                            $gender ?: null,
                            $department,
                            $jobTitle,
                            $employmentType,
                            $employmentDate ?: null,
                            $staffStatus,
                            $address ?: null,
                            $id

                        ]);

                        /*
                         * Synchronize linked staff login account.
                         */

                        if ($linkedUserId) {

                            $updateUser = $pdo->prepare("
                                UPDATE users
                                SET
                                    full_name = ?,
                                    email = ?,
                                    phone = ?
                                WHERE id = ?
                                  AND role = 'staff'
                            ");

                            $updateUser->execute([

                                $fullName,
                                $email,
                                $phone,
                                $linkedUserId

                            ]);
                        }

                        $pdo->commit();

                        $message = 'Staff record updated successfully.';

                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | REGISTER NEW STAFF AND CREATE LOGIN ACCOUNT
                        |--------------------------------------------------------------------------
                        */

                        $temporaryPassword = null;

                        $generatedStaffNumber = null;

                        $newStaffId = 0;

                        $pdo->beginTransaction();

                        /*
                         * Check whether email already belongs to a user.
                         */

                        $emailCheck = $pdo->prepare("
                            SELECT id
                            FROM users
                            WHERE email = ?
                            LIMIT 1
                        ");

                        $emailCheck->execute([$email]);

                        if ($emailCheck->fetch()) {

                            throw new RuntimeException(
                                'This email address already belongs to an existing login account. Use a different email address.'
                            );
                        }

                        /*
                         * Insert staff profile with temporary number.
                         */

                        $temporaryNumber = 'TEMP-' .
                            bin2hex(random_bytes(16));

                        $stmt = $pdo->prepare("
                            INSERT INTO staff_profiles (

                                staff_number,
                                full_name,
                                email,
                                phone,
                                gender,
                                department,
                                job_title,
                                employment_type,
                                employment_date,
                                staff_status,
                                address

                            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");

                        $stmt->execute([

                            $temporaryNumber,
                            $fullName,
                            $email,
                            $phone,
                            $gender ?: null,
                            $department,
                            $jobTitle,
                            $employmentType,
                            $employmentDate ?: null,
                            $staffStatus,
                            $address ?: null

                        ]);

                        // Retrieve MySQL-generated staff ID.
                        $newStaffId = (int)$pdo->lastInsertId();

                        if ($newStaffId <= 0) {

                            throw new RuntimeException(
                                'Unable to retrieve the generated staff ID.'
                            );
                        }

                        /*
                         * Generate permanent staff number.
                         */

                        $generatedStaffNumber = 'XGTTC-' .
                            str_pad(
                                (string)$newStaffId,
                                4,
                                '0',
                                STR_PAD_LEFT
                            );

                        $updateStaffNumber = $pdo->prepare("
                            UPDATE staff_profiles
                            SET staff_number = ?
                            WHERE id = ?
                        ");

                        $updateStaffNumber->execute([

                            $generatedStaffNumber,
                            $newStaffId

                        ]);

                        /*
                         * Generate permanent staff password.
                         */

                        $temporaryPassword = generateStaffPassword();

                        $passwordHash = password_hash(
                            $temporaryPassword,
                            PASSWORD_DEFAULT
                        );

                        if ($passwordHash === false) {

                            throw new RuntimeException(
                                'Unable to secure the generated password.'
                            );
                        }

                        /*
                         * Create staff login account.
                         *
                         * No must_change_password field is used.
                         */

                        $createUser = $pdo->prepare("
                            INSERT INTO users (

                                full_name,
                                email,
                                phone,
                                password_hash,
                                role,
                                account_status

                            ) VALUES (?, ?, ?, ?, 'staff', 'active')
                        ");

                        $createUser->execute([

                            $fullName,
                            $email,
                            $phone,
                            $passwordHash

                        ]);

                        $newUserId = (int)$pdo->lastInsertId();

                        if ($newUserId <= 0) {

                            throw new RuntimeException(
                                'Unable to create the staff login account.'
                            );
                        }

                        /*
                         * Link login account to staff profile.
                         */

                        $linkAccount = $pdo->prepare("
                            UPDATE staff_profiles
                            SET user_id = ?
                            WHERE id = ?
                        ");

                        $linkAccount->execute([

                            $newUserId,
                            $newStaffId

                        ]);

                        /*
                         * Commit profile and login account together.
                         */

                        $pdo->commit();

                        /*
                         * SEND STAFF CREDENTIALS AFTER COMMIT.
                         */

                        $emailSent = false;

                        try {

                            sendStaffCredentialsEmail(

                                $email,
                                $fullName,
                                $generatedStaffNumber,
                                $temporaryPassword,
                                'created'

                            );

                            $emailSent = true;

                        } catch (Throwable $mailException) {

                            error_log(
                                'Staff account email failed for staff ID ' .
                                $newStaffId . ': ' .
                                $mailException->getMessage()
                            );
                        }

                        if ($emailSent) {

                            $message =
                                'Staff member registered successfully. Staff Number: ' .
                                $generatedStaffNumber .
                                '. Login account created and credentials emailed to ' .
                                $email . '.';

                        } else {

                            $message =
                                'Staff member and login account were created successfully. Staff Number: ' .
                                $generatedStaffNumber .
                                '. WARNING: The credentials email could not be sent. Use Reset Password to generate and email new credentials.';
                        }
                    }

                } catch (Throwable $exception) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log(
                        'Staff management error: ' .
                        $exception->getMessage()
                    );

                    if ($exception instanceof RuntimeException) {

                        $error = $exception->getMessage();

                    } elseif (
                        $exception instanceof PDOException &&
                        $exception->getCode() === '23000'
                    ) {

                        $error =
                            'A duplicate staff number, email address or linked staff account was detected. Please check the records.';

                    } else {

                        $error =
                            'Unable to save the staff record. Please try again.';
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | ADMINISTRATOR PASSWORD RESET
        |--------------------------------------------------------------------------
        */

        if ($action === 'reset_password') {

            $id = filter_input(
                INPUT_POST,
                'id',
                FILTER_VALIDATE_INT
            );

            if (!$id || $id < 1) {

                $error = 'Invalid staff record.';

            } else {

                try {

                    $pdo->beginTransaction();

                    /*
                     * Lock staff profile and linked user account.
                     */

                    $stmt = $pdo->prepare("
                        SELECT

                            sp.id,
                            sp.staff_number,
                            sp.full_name,
                            sp.email,
                            sp.user_id

                        FROM staff_profiles sp

                        INNER JOIN users u
                            ON u.id = sp.user_id

                        WHERE sp.id = ?
                          AND u.role = 'staff'

                        FOR UPDATE
                    ");

                    $stmt->execute([$id]);

                    $staffAccount = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$staffAccount) {

                        throw new RuntimeException(
                            'This staff member does not have a linked staff login account.'
                        );
                    }

                    /*
                     * Generate new permanent password.
                     */

                    $newPassword = generateStaffPassword();

                    $newPasswordHash = password_hash(
                        $newPassword,
                        PASSWORD_DEFAULT
                    );

                    if ($newPasswordHash === false) {

                        throw new RuntimeException(
                            'Unable to secure the new password.'
                        );
                    }

                    /*
                     * Update password hash.
                     */

                    $updatePassword = $pdo->prepare("
                        UPDATE users
                        SET password_hash = ?
                        WHERE id = ?
                          AND role = 'staff'
                    ");

                    $updatePassword->execute([

                        $newPasswordHash,
                        (int)$staffAccount['user_id']

                    ]);

                    $pdo->commit();

                    /*
                     * Email the new password.
                     */

                    try {

                        sendStaffCredentialsEmail(

                            $staffAccount['email'],
                            $staffAccount['full_name'],
                            $staffAccount['staff_number'],
                            $newPassword,
                            'reset'

                        );

                        $message =
                            'Password reset successfully. New login credentials have been emailed to ' .
                            $staffAccount['email'] . '.';

                    } catch (Throwable $mailException) {

                        error_log(
                            'Staff password reset email failed for staff ID ' .
                            $id . ': ' .
                            $mailException->getMessage()
                        );

                        $error =
                            'The password was reset, but the email could not be delivered. Please use Reset Password again to generate and email another password.';
                    }

                } catch (Throwable $exception) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    error_log(
                        'Staff password reset error: ' .
                        $exception->getMessage()
                    );

                    $error = $exception instanceof RuntimeException
                        ? $exception->getMessage()
                        : 'Unable to reset the staff password.';
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | DEACTIVATE STAFF
        |--------------------------------------------------------------------------
        */

        if ($action === 'delete') {

            $id = filter_input(
                INPUT_POST,
                'id',
                FILTER_VALIDATE_INT
            );

            if (!$id) {

                $error = 'Invalid staff record.';

            } else {

                try {

                    $stmt = $pdo->prepare("
                        UPDATE staff_profiles
                        SET staff_status = 'Inactive'
                        WHERE id = ?
                    ");

                    $stmt->execute([$id]);

                    $message = 'Staff member deactivated successfully.';

                } catch (PDOException $exception) {

                    error_log(
                        'Staff deactivation error: ' .
                        $exception->getMessage()
                    );

                    $error = 'Unable to deactivate this staff member.';
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| LOAD STAFF RECORD FOR EDITING
|--------------------------------------------------------------------------
*/

$editStaff = null;

$editId = filter_input(
    INPUT_GET,
    'edit',
    FILTER_VALIDATE_INT
);

if ($editId) {

    $stmt = $pdo->prepare("
        SELECT *
        FROM staff_profiles
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->execute([$editId]);

    $editStaff = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$editStaff) {
        $error = 'The selected staff record was not found.';
    }
}

/*
|--------------------------------------------------------------------------
| SEARCH STAFF
|--------------------------------------------------------------------------
*/

$search = trim($_GET['search'] ?? '');

if ($search !== '') {

    $stmt = $pdo->prepare("
        SELECT *
        FROM staff_profiles

        WHERE staff_number LIKE ?
           OR full_name LIKE ?
           OR email LIKE ?
           OR department LIKE ?
           OR job_title LIKE ?

        ORDER BY created_at DESC
    ");

    $term = "%$search%";

    $stmt->execute([

        $term,
        $term,
        $term,
        $term,
        $term

    ]);

} else {

    $stmt = $pdo->query("
        SELECT *
        FROM staff_profiles
        ORDER BY created_at DESC
    ");
}

$staffMembers = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| STAFF STATISTICS
|--------------------------------------------------------------------------
*/

$totalStaff = (int)$pdo->query("
    SELECT COUNT(*)
    FROM staff_profiles
")->fetchColumn();

$activeStaff = (int)$pdo->query("
    SELECT COUNT(*)
    FROM staff_profiles
    WHERE staff_status = 'Active'
")->fetchColumn();

$inactiveStaff = (int)$pdo->query("
    SELECT COUNT(*)
    FROM staff_profiles
    WHERE staff_status = 'Inactive'
")->fetchColumn();

$staffOnLeave = (int)$pdo->query("
    SELECT COUNT(*)
    FROM staff_profiles
    WHERE staff_status = 'On Leave'
")->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Staff Management | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        :root {
            --staff-navy: #10243a;
            --staff-navy-light: #1b3b5c;
            --staff-gold: #c99a24;
            --staff-gold-light: #e1b94f;
            --staff-light: #f5f7fa;
            --staff-border: #e2e8f0;
            --staff-muted: #687789;
        }

        .staff-container {
            max-width: 1350px;
            margin: 30px auto;
            padding: 20px;
        }

        /* PAGE HEADER */

        .management-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 25px;
            padding: 30px;
            margin-bottom: 28px;
            border-radius: 14px;
            background: linear-gradient(
                120deg,
                var(--staff-navy),
                var(--staff-navy-light)
            );
            box-shadow: 0 8px 25px rgba(16, 36, 58, .13);
            color: white;
        }

        .page-heading {
            flex: 1;
        }

        .heading-label {
            display: inline-block;
            color: var(--staff-gold-light);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
            margin-bottom: 10px;
        }

        .page-heading h1 {
            font-size: clamp(25px, 3vw, 34px);
            margin: 0;
            color: white;
            font-weight: 800;
        }

        .page-heading h1 span {
            color: var(--staff-gold-light);
        }

        .heading-accent {
            width: 65px;
            height: 4px;
            border-radius: 5px;
            background: var(--staff-gold);
            margin: 14px 0;
        }

        .page-heading p {
            color: #d5dfeb;
            margin: 0;
            line-height: 1.6;
            max-width: 650px;
        }

        /* BUTTONS */

        .staff-btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            padding: 11px 19px;
            border: none;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 750;
            text-decoration: none;
            cursor: pointer;
            transition: .25s ease;
            font-family: inherit;
        }

        .staff-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 13px rgba(0, 0, 0, .15);
        }

        .staff-btn-primary {
            background: linear-gradient(
                135deg,
                var(--staff-gold),
                var(--staff-gold-light)
            );
            color: var(--staff-navy);
        }

        .staff-btn-secondary {
            background: var(--staff-navy);
            color: white;
        }

        .staff-btn-outline {
            background: white;
            color: var(--staff-navy);
            border: 1px solid var(--staff-border);
        }

        .staff-btn-danger {
            background: #fff0f0;
            color: #b42318;
            border: 1px solid #f2caca;
        }

        .staff-btn-dashboard {
            background: var(--staff-gold);
            color: var(--staff-navy);
            white-space: nowrap;
        }

        /* ALERTS */

        .staff-alert {
            padding: 14px 17px;
            margin-bottom: 22px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            border-left: 4px solid;
        }

        .staff-success {
            background: #e8f7ee;
            color: #176b35;
            border-color: #16845b;
        }

        .staff-error {
            background: #fff0f0;
            color: #9c2020;
            border-color: #dc3545;
        }

        /* STATISTICS */

        .staff-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 28px;
        }

        .staff-stat {
            position: relative;
            background: white;
            padding: 22px;
            border-radius: 11px;
            border: 1px solid var(--staff-border);
            box-shadow: 0 3px 12px rgba(0, 0, 0, .045);
            overflow: hidden;
        }

        .staff-stat::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: var(--staff-gold);
        }

        .staff-stat h3 {
            color: var(--staff-navy);
            font-size: 30px;
            margin: 0 0 5px;
        }

        .staff-stat p {
            color: var(--staff-muted);
            font-size: 13px;
            font-weight: 650;
            margin: 0;
        }

        /* PANELS */

        .staff-form,
        .staff-table-container {
            background: white;
            padding: 27px;
            border-radius: 12px;
            margin-bottom: 27px;
            border: 1px solid var(--staff-border);
            box-shadow: 0 3px 13px rgba(0, 0, 0, .045);
        }

        .panel-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 23px;
            padding-bottom: 15px;
            border-bottom: 1px solid var(--staff-border);
        }

        .panel-heading h2 {
            color: var(--staff-navy);
            font-size: 19px;
            margin: 0;
        }

        .panel-heading p {
            color: var(--staff-muted);
            font-size: 12px;
            margin: 5px 0 0;
        }

        .panel-tag {
            background: #fff8e8;
            color: #87620b;
            border: 1px solid #f0dfb2;
            padding: 7px 11px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
        }

        /* FORM */

        .staff-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 19px;
        }

        .staff-field label {
            display: block;
            font-size: 13px;
            font-weight: 750;
            color: var(--staff-navy);
            margin-bottom: 8px;
        }

        .required-mark {
            color: #d92d20;
        }

        .staff-grid input,
        .staff-grid select,
        .staff-grid textarea {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #d7dee8;
            border-radius: 7px;
            box-sizing: border-box;
            background: #fff;
            color: #243447;
            font-family: inherit;
            font-size: 13px;
            outline: none;
            transition: .2s ease;
        }

        .staff-grid input:focus,
        .staff-grid select:focus,
        .staff-grid textarea:focus {
            border-color: var(--staff-gold);
            box-shadow: 0 0 0 3px rgba(201, 154, 36, .12);
        }

        .staff-grid input[readonly] {
            background: #f0f3f7;
            color: var(--staff-navy);
            font-weight: 650;
            cursor: not-allowed;
        }

        .staff-grid textarea {
            resize: vertical;
        }

        .staff-grid .full {
            grid-column: 1 / -1;
        }

        .field-help {
            display: block;
            color: var(--staff-muted);
            font-size: 11px;
            margin-top: 6px;
        }

        .course-note {
            padding: 12px 14px;
            background: #fff9eb;
            border: 1px solid #f0dfb2;
            color: #76570d;
            border-radius: 7px;
            font-size: 12px;
            line-height: 1.5;
        }

        .form-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 5px;
        }

        /* SEARCH */

        .staff-search {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }

        .staff-search input {
            width: min(420px, 100%);
            padding: 11px 13px;
            border: 1px solid #d7dee8;
            border-radius: 7px;
            font-family: inherit;
            font-size: 13px;
        }

        .staff-search input:focus {
            outline: none;
            border-color: var(--staff-gold);
            box-shadow: 0 0 0 3px rgba(201, 154, 36, .12);
        }

        /* TABLE */

        .table-scroll {
            overflow-x: auto;
            border: 1px solid var(--staff-border);
            border-radius: 8px;
        }

        .staff-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1250px;
        }

        .staff-table th,
        .staff-table td {
            padding: 14px 13px;
            border-bottom: 1px solid #e9edf2;
            text-align: left;
            font-size: 12px;
            vertical-align: middle;
        }

        .staff-table th {
            background: var(--staff-navy);
            color: white;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .5px;
            white-space: nowrap;
        }

        .staff-table tbody tr:hover {
            background: #fbfcfe;
        }

        .staff-table tbody tr:last-child td {
            border-bottom: none;
        }

        .staff-name {
            font-weight: 750;
            color: var(--staff-navy);
        }

        .staff-number {
            color: #87620b;
            font-weight: 750;
        }

        /* STATUS BADGES */

        .status-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
        }

        .status-active {
            background: #e4f7ec;
            color: #137547;
        }

        .status-inactive {
            background: #ffeded;
            color: #b42318;
        }

        .status-leave {
            background: #fff4d8;
            color: #956400;
        }

        /* ACTIONS */

        .staff-actions {
            display: flex;
            align-items: center;
            gap: 7px;
            white-space: nowrap;
        }

        .staff-actions .staff-btn {
            padding: 7px 10px;
            font-size: 11px;
        }

        .staff-actions form {
            display: inline;
            margin: 0;
        }

        .empty-state {
            padding: 35px !important;
            text-align: center !important;
            color: var(--staff-muted);
        }

        .staff-footer {
            margin: 20px 0;
        }

        /* RESPONSIVENESS */

        @media (max-width: 950px) {

            .staff-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

        }

        @media (max-width: 650px) {

            .staff-container {
                padding: 12px;
                margin: 15px auto;
            }

            .management-header {
                flex-direction: column;
                align-items: flex-start;
                padding: 23px 19px;
            }

            .staff-grid {
                grid-template-columns: 1fr;
            }

            .staff-grid .full {
                grid-column: auto;
            }

            .staff-form,
            .staff-table-container {
                padding: 18px;
            }

            .staff-stats {
                gap: 10px;
            }

            .staff-stat {
                min-width: 0;
                padding: 16px;
            }

            .staff-stat h3 {
                font-size: 25px;
            }

            .panel-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .staff-search input {
                width: 100%;
            }

            .staff-search .staff-btn {
                flex: 1;
            }

        }

        @media (max-width: 380px) {

            .staff-stats {
                grid-template-columns: 1fr;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="staff-container">

    <!-- PREMIUM PAGE HEADER -->

    <div class="management-header">

        <div class="page-heading">

            <span class="heading-label">
                HUMAN RESOURCE MANAGEMENT
            </span>

            <h1>
                Staff <span>Management</span>
            </h1>

            <div class="heading-accent"></div>

            <p>
                Manage employee records, professional assignments,
                employment details and staff status from one central location.
            </p>

        </div>

        <a href="dashboard.php" class="staff-btn staff-btn-dashboard">
            &#8592; Back to Dashboard
        </a>

    </div>

    <!-- NOTIFICATIONS -->

    <?php if ($message): ?>

        <div class="staff-alert staff-success">
            &#10003; <?= e($message) ?>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="staff-alert staff-error">
            &#9888; <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- STATISTICS -->

    <div class="staff-stats">

        <div class="staff-stat">

            <h3><?= $totalStaff ?></h3>

            <p>Total Staff Members</p>

        </div>

        <div class="staff-stat">

            <h3><?= $activeStaff ?></h3>

            <p>Active Staff</p>

        </div>

        <div class="staff-stat">

            <h3><?= $inactiveStaff ?></h3>

            <p>Inactive Staff</p>

        </div>

        <div class="staff-stat">

            <h3><?= $staffOnLeave ?></h3>

            <p>Staff on Leave</p>

        </div>

    </div>

    <!-- STAFF FORM -->

    <div class="staff-form">

        <div class="panel-heading">

            <div>

                <h2>
                    <?= $editStaff
                        ? 'Edit Staff Member'
                        : 'Register New Staff Member'
                    ?>
                </h2>

                <p>
                    Enter the employee's personal and employment information.
                </p>

            </div>

            <span class="panel-tag">
                STAFF RECORD
            </span>

        </div>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="save"
            >

            <input
                type="hidden"
                name="id"
                value="<?= e($editStaff['id'] ?? '') ?>"
            >

            <div class="staff-grid">

                <!-- AUTOMATIC STAFF NUMBER -->

                <div class="staff-field">

                    <label>
                        Staff Number
                    </label>

                    <input
                        type="text"
                        value="<?= e(
                            $editStaff['staff_number']
                                ?? 'Generated automatically'
                        ) ?>"
                        readonly
                    >

                    <small class="field-help">

                        <?= $editStaff
                            ? 'This staff number is permanent and cannot be changed.'
                            : 'A unique staff number will be generated automatically after registration.'
                        ?>

                    </small>

                </div>

                <!-- FULL NAME -->

                <div class="staff-field">

                    <label>
                        Full Name
                        <span class="required-mark">*</span>
                    </label>

                    <input
                        type="text"
                        name="full_name"
                        required
                        maxlength="150"
                        value="<?= e($editStaff['full_name'] ?? '') ?>"
                        placeholder="Enter full name"
                    >

                </div>

                <!-- EMAIL -->

                <div class="staff-field">

                    <label>
                        Email Address
                        <span class="required-mark">*</span>
                    </label>

                    <input
                        type="email"
                        name="email"
                        required
                        value="<?= e($editStaff['email'] ?? '') ?>"
                        placeholder="example@xponentcollege.ac.ke"
                    >

                </div>

                <!-- PHONE -->

                <div class="staff-field">

                    <label>
                        Phone Number
                        <span class="required-mark">*</span>
                    </label>

                    <input
                        type="text"
                        name="phone"
                        required
                        value="<?= e($editStaff['phone'] ?? '') ?>"
                        placeholder="Enter phone number"
                    >

                </div>

                <!-- GENDER -->

                <div class="staff-field">

                    <label>Gender</label>

                    <select name="gender">

                        <option value="">
                            Select Gender
                        </option>

                        <?php foreach (
                            ['Male', 'Female', 'Other'] as $gender
                        ): ?>

                            <option
                                value="<?= e($gender) ?>"
                                <?= ($editStaff['gender'] ?? '') === $gender
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                <?= e($gender) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <!-- JOB TITLE FROM COURSES -->

                <div class="staff-field">

                    <label>
                        Job Title / Course
                        <span class="required-mark">*</span>
                    </label>

                    <select
                        name="job_title"
                        id="job_title"
                        required
                    >

                        <option value="">
                            Select Course / Job Title
                        </option>

                        <?php

                        $savedJobTitle = $editStaff['job_title'] ?? '';

                        $existingCourseMissing =
                            $savedJobTitle !== '' &&
                            !in_array($savedJobTitle, $courseNames, true);

                        if ($existingCourseMissing):

                        ?>

                            <option
                                value="<?= e($savedJobTitle) ?>"
                                selected
                            >
                                <?= e($savedJobTitle) ?>
                                (Existing Assignment)
                            </option>

                        <?php endif; ?>

                        <?php foreach ($courses as $course): ?>

                            <option
                                value="<?= e($course['course_name']) ?>"
                                <?= $savedJobTitle === $course['course_name']
                                    ? 'selected'
                                    : ''
                                ?>
                            >

                                <?= e($course['course_name']) ?>

                                (<?= e($course['course_category']) ?>)

                            </option>

                        <?php endforeach; ?>

                    </select>

                    <small class="field-help">
                        Select the course this staff member is responsible for.
                    </small>

                </div>

                <!-- AUTOMATIC DEPARTMENT -->

                <div class="staff-field">

                    <label>Department</label>

                    <input
                        type="text"
                        name="department"
                        id="department"
                        readonly
                        value="<?= e($editStaff['department'] ?? '') ?>"
                        placeholder="Automatically selected from course"
                    >

                    <small class="field-help">
                        Automatically follows the selected Job Title / Course.
                    </small>

                </div>

                <!-- EMPLOYMENT TYPE -->

                <div class="staff-field">

                    <label>Employment Type</label>

                    <select name="employment_type">

                        <?php foreach (
                            ['Permanent', 'Contract', 'Part-time', 'Temporary']
                            as $type
                        ): ?>

                            <option
                                value="<?= e($type) ?>"
                                <?= ($editStaff['employment_type'] ?? 'Permanent') === $type
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                <?= e($type) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <!-- EMPLOYMENT DATE -->

                <div class="staff-field">

                    <label>Employment Date</label>

                    <input
                        type="date"
                        name="employment_date"
                        value="<?= e(
                            !empty($editStaff['employment_date'])
                                ? $editStaff['employment_date']
                                : date('Y-m-d')
                        ) ?>"
                    >

                    <small class="field-help">
                        Defaults to today's date for new staff registration.
                    </small>

                </div>

                <!-- STAFF STATUS -->

                <div class="staff-field">

                    <label>Staff Status</label>

                    <select name="staff_status">

                        <?php foreach (
                            ['Active', 'Inactive', 'On Leave']
                            as $status
                        ): ?>

                            <option
                                value="<?= e($status) ?>"
                                <?= ($editStaff['staff_status'] ?? 'Active') === $status
                                    ? 'selected'
                                    : ''
                                ?>
                            >
                                <?= e($status) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <!-- ADDRESS -->

                <div class="staff-field full">

                    <label>Residential Address</label>

                    <textarea
                        name="address"
                        rows="3"
                        placeholder="Enter residential address"
                    ><?= e($editStaff['address'] ?? '') ?></textarea>

                </div>

                <!-- NOTE -->

                <div class="staff-field full">

                    <div class="course-note">

                        <strong>Note:</strong>

                        Job Title and Department are automatically linked
                        to the selected institutional course.

                        Staff numbers are generated automatically and cannot
                        be manually changed.

                        A staff login account will also be created automatically
                        and its credentials emailed to the registered email address.

                    </div>

                </div>

                <!-- FORM ACTIONS -->

                <div class="staff-field full">

                    <div class="form-actions">

                        <button
                            type="submit"
                            class="staff-btn staff-btn-primary"
                        >

                            <?= $editStaff
                                ? 'Save Staff Changes'
                                : '+ Register Staff Member'
                            ?>

                        </button>

                        <?php if ($editStaff): ?>

                            <a
                                href="staff.php"
                                class="staff-btn staff-btn-outline"
                            >
                                Cancel Editing
                            </a>

                        <?php else: ?>

                            <button
                                type="reset"
                                class="staff-btn staff-btn-outline"
                            >
                                Clear Form
                            </button>

                        <?php endif; ?>

                    </div>

                </div>

            </div>

        </form>

    </div>

    <!-- STAFF RECORDS -->

    <div class="staff-table-container">

        <div class="panel-heading">

            <div>

                <h2>Staff Records</h2>

                <p>
                    View, search, edit and manage registered employees.
                </p>

            </div>

            <span class="panel-tag">
                <?= count($staffMembers) ?> RECORD(S)
            </span>

        </div>

        <!-- SEARCH -->

        <form method="GET" class="staff-search">

            <input
                type="text"
                name="search"
                value="<?= e($search) ?>"
                placeholder="Search name, staff number, email or course..."
            >

            <button
                type="submit"
                class="staff-btn staff-btn-secondary"
            >
                &#128269; Search
            </button>

            <a
                href="staff.php"
                class="staff-btn staff-btn-outline"
            >
                Clear Search
            </a>

        </form>

        <!-- STAFF TABLE -->

        <div class="table-scroll">

            <table class="staff-table">

                <thead>

                    <tr>

                        <th>Staff Number</th>

                        <th>Full Name</th>

                        <th>Department</th>

                        <th>Job Title</th>

                        <th>Phone</th>

                        <th>Employment Type</th>

                        <th>Status</th>

                        <th>Actions</th>

                    </tr>

                </thead>

                <tbody>

                <?php if (!$staffMembers): ?>

                    <tr>

                        <td colspan="8" class="empty-state">
                            No staff records found.
                        </td>

                    </tr>

                <?php else: ?>

                    <?php foreach ($staffMembers as $staff): ?>

                        <tr>

                            <td class="staff-number">
                                <?= e($staff['staff_number']) ?>
                            </td>

                            <td class="staff-name">
                                <?= e($staff['full_name']) ?>
                            </td>

                            <td>
                                <?= e($staff['department']) ?>
                            </td>

                            <td>
                                <?= e($staff['job_title']) ?>
                            </td>

                            <td>
                                <?= e($staff['phone']) ?>
                            </td>

                            <td>
                                <?= e($staff['employment_type']) ?>
                            </td>

                            <td>

                                <?php

                                $statusClass = match ($staff['staff_status']) {

                                    'Active' => 'status-active',

                                    'Inactive' => 'status-inactive',

                                    default => 'status-leave'

                                };

                                ?>

                                <span class="status-badge <?= e($statusClass) ?>">

                                    <?= e($staff['staff_status']) ?>

                                </span>

                            </td>

                            <!-- STAFF ACTIONS -->

                            <td class="staff-actions">

                                <!-- EDIT -->

                                <a
                                    href="staff.php?edit=<?= (int)$staff['id'] ?>"
                                    class="staff-btn staff-btn-secondary"
                                >
                                    Edit
                                </a>

                                <!-- RESET PASSWORD -->

                                <?php if (!empty($staff['user_id'])): ?>

                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Are you sure you want to reset the password for <?= e($staff['full_name']) ?>? A new password will be generated and emailed to <?= e($staff['email']) ?>.');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="reset_password"
                                        >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= (int)$staff['id'] ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="staff-btn staff-btn-primary"
                                        >
                                            Reset Password
                                        </button>

                                    </form>

                                <?php else: ?>

                                    <span class="status-badge status-leave">
                                        No Login Account
                                    </span>

                                <?php endif; ?>

                                <!-- DEACTIVATE -->

                                <?php if ($staff['staff_status'] !== 'Inactive'): ?>

                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Are you sure you want to deactivate this staff member?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="delete"
                                        >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= (int)$staff['id'] ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="staff-btn staff-btn-danger"
                                        >
                                            Deactivate
                                        </button>

                                    </form>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <!-- FOOTER -->

    <div class="staff-footer">

        <a
            href="dashboard.php"
            class="staff-btn staff-btn-secondary"
        >
            &#8592; Back to Admin Dashboard
        </a>

    </div>

</div>

<!-- DEPARTMENT AUTO-SYNC -->

<script>

document.addEventListener('DOMContentLoaded', function () {

    const jobTitle = document.getElementById('job_title');

    const department = document.getElementById('department');

    function syncDepartment() {

        department.value = jobTitle.value;

    }

    jobTitle.addEventListener('change', syncDepartment);

    // Automatically populate department when editing
    // or when the page first loads.

    syncDepartment();

    // Keep department in sync after clearing the form.

    const staffForm = jobTitle.closest('form');

    staffForm.addEventListener('reset', function () {

        setTimeout(syncDepartment, 0);

    });

});

</script>

</body>
</html>
