
<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

// Only accept POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

// Verify CSRF token.
$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['csrf_token'] ?? '';

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === '' ||
    !hash_equals($sessionToken, $submittedToken)
) {
    http_response_code(403);
    exit('Invalid or expired request. Please return and try again.');
}

// Validate application ID.
$applicationId = filter_input(
    INPUT_POST,
    'application_id',
    FILTER_VALIDATE_INT
);

if (!$applicationId || $applicationId < 1) {
    exit('Invalid application ID.');
}

// Validate requested status.
$allowedStatuses = [
    'under_review',
    'approved',
    'rejected'
];

$newStatus = $_POST['status'] ?? '';

if (!is_string($newStatus) || !in_array($newStatus, $allowedStatuses, true)) {
    exit('Invalid application status.');
}

/*
|--------------------------------------------------------------------------
| ALLOWED REJECTION REASONS
|--------------------------------------------------------------------------
*/

$allowedRejectionReasons = [

    'name_mismatch' =>
        'Names do not match the national identity card.',

    'incorrect_personal_information' =>
        'Incorrect or incomplete personal information.',

    'missing_identity_document' =>
        'Missing national identity document.',

    'missing_academic_documents' =>
        'Missing academic certificates or results.',

    'wrong_document' =>
        'Wrong document uploaded.',

    'blurry_document' =>
        'Document is blurry or unreadable.',

    'document_belongs_to_another_applicant' =>
        'Document belongs to another applicant.',

    'altered_document' =>
        'Document appears altered or cannot be verified.',

    'inconsistent_documents' =>
        'Information is inconsistent across submitted documents.',

    'incorrect_course' =>
        'Incorrect course selected.',

    'duplicate_application' =>
        'Duplicate application.',

    'qualifications_not_met' =>
        'Academic qualifications do not meet course requirements.',

    'incomplete_education_history' =>
        'Incomplete educational history.',

    'admission_requirements_not_met' =>
        'Applicant does not meet admission requirements.',

    'other' =>
        'Other reason.'

];

try {

    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | LOCK AND FETCH APPLICATION
    |--------------------------------------------------------------------------
    */

    $check = $pdo->prepare("
        SELECT *
        FROM admission_applications
        WHERE id = ?
        FOR UPDATE
    ");

    $check->execute([$applicationId]);
    $application = $check->fetch(PDO::FETCH_ASSOC);

    if (!$application) {
        throw new Exception('Application not found.');
    }

    /*
    |--------------------------------------------------------------------------
    | PREVENT CHANGES TO FINAL APPLICATION DECISIONS
    |--------------------------------------------------------------------------
    */

    $currentStatus = $application['application_status'] ?? 'pending';

    if ($currentStatus === 'approved') {
        throw new Exception(
            'This application has already been approved. Its status cannot be changed or processed again.'
        );
    }

    if ($currentStatus === 'rejected') {
        throw new Exception(
            'This application has already been rejected. Its status cannot be changed or processed again, and duplicate rejection notifications are not allowed.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | INITIALISE VARIABLES
    |--------------------------------------------------------------------------
    */

    $temporaryPassword = null;
    $accountCreated = false;
    $admissionNumber = null;
    $email = null;
    $studentName = null;

    $rejectionRecordId = null;
    $selectedRejectionReasons = [];
    $adminComments = '';

    /*
    |--------------------------------------------------------------------------
    | VALIDATE REJECTION INFORMATION
    |--------------------------------------------------------------------------
    */

    if ($newStatus === 'rejected') {

        $submittedReasons = $_POST['rejection_reasons'] ?? [];
        $submittedComments = $_POST['admin_comments'] ?? '';

        if (!is_array($submittedReasons)) {
            throw new Exception(
                'Invalid rejection reasons submitted.'
            );
        }

        if (!is_string($submittedComments)) {
            throw new Exception(
                'Invalid administrator comments submitted.'
            );
        }

        $adminComments = trim($submittedComments);

        if (strlen($adminComments) > 3000) {
            throw new Exception(
                'Administrator comments cannot exceed 3000 characters.'
            );
        }

        foreach ($submittedReasons as $reason) {

            if (
                !is_string($reason) ||
                !array_key_exists($reason, $allowedRejectionReasons)
            ) {
                throw new Exception(
                    'One or more selected rejection reasons are invalid.'
                );
            }

            if (!in_array($reason, $selectedRejectionReasons, true)) {
                $selectedRejectionReasons[] = $reason;
            }
        }

        if (empty($selectedRejectionReasons)) {
            throw new Exception(
                'Please select at least one rejection reason.'
            );
        }

        if (
            in_array('other', $selectedRejectionReasons, true) &&
            $adminComments === ''
        ) {
            throw new Exception(
                'Please provide administrator comments when selecting Other.'
            );
        }

        $email = strtolower(trim($application['email'] ?? ''));
        $studentName = trim($application['applicant_name'] ?? '');

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            $studentName === ''
        ) {
            throw new Exception(
                'The applicant email address or name is invalid.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | APPROVAL PROCESS
    |--------------------------------------------------------------------------
    */

    if ($newStatus === 'approved') {

        $email = strtolower(trim($application['email'] ?? ''));
        $studentName = trim($application['applicant_name'] ?? '');

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            $studentName === ''
        ) {
            throw new Exception(
                'The applicant email address or name is invalid.'
            );
        }

        $phone = !empty($application['phone'])
            ? trim($application['phone'])
            : null;

        $nationalId = !empty($application['national_id'])
            ? trim($application['national_id'])
            : null;

        $intakeMonth = !empty($application['intake'])
            ? trim($application['intake'])
            : null;

        if ($intakeMonth !== null && strlen($intakeMonth) > 20) {
            throw new Exception('The intake month is too long.');
        }

        $academicYear = date('Y');

        /*
        |--------------------------------------------------------------------------
        | CHECK EXISTING ACCOUNT
        |--------------------------------------------------------------------------
        */

        $userCheck = $pdo->prepare("
            SELECT id, role
            FROM users
            WHERE email = ?
            LIMIT 1
        ");

        $userCheck->execute([$email]);
        $existingUser = $userCheck->fetch(PDO::FETCH_ASSOC);

        if ($existingUser) {

            if ($existingUser['role'] !== 'student') {
                throw new Exception(
                    'This applicant email already belongs to a non-student account. Resolve the email conflict first.'
                );
            }

            $userId = (int)$existingUser['id'];

            // Update existing student account without changing password.
            $updateUser = $pdo->prepare("
                UPDATE users
                SET full_name = ?, phone = ?
                WHERE id = ?
            ");

            $updateUser->execute([
                $studentName,
                $phone,
                $userId
            ]);

        } else {

            // Generate secure temporary password.
            $temporaryPassword = bin2hex(random_bytes(6));

            $passwordHash = password_hash(
                $temporaryPassword,
                PASSWORD_DEFAULT
            );

            // Create student account requiring first-login password change.
            $createUser = $pdo->prepare("
                INSERT INTO users
                    (
                        full_name,
                        email,
                        phone,
                        password_hash,
                        must_change_password,
                        role,
                        account_status
                    )
                VALUES (?, ?, ?, ?, 1, 'student', 'active')
            ");

            $createUser->execute([
                $studentName,
                $email,
                $phone,
                $passwordHash
            ]);

            $userId = (int)$pdo->lastInsertId();
            $accountCreated = true;
        }

        /*
        |--------------------------------------------------------------------------
        | CHECK EXISTING STUDENT PROFILE
        |--------------------------------------------------------------------------
        */

        $profileCheck = $pdo->prepare("
            SELECT id, admission_number
            FROM student_profiles
            WHERE user_id = ?
            LIMIT 1
        ");

        $profileCheck->execute([$userId]);
        $profile = $profileCheck->fetch(PDO::FETCH_ASSOC);

        if ($profile) {

            $studentId = (int)$profile['id'];
            $admissionNumber = $profile['admission_number'];

            $updateProfile = $pdo->prepare("
                UPDATE student_profiles
                SET
                    national_id = COALESCE(?, national_id),
                    date_of_birth = COALESCE(?, date_of_birth),
                    gender = COALESCE(?, gender)
                WHERE id = ?
            ");

            $updateProfile->execute([
                $nationalId,
                $application['date_of_birth'] ?: null,
                $application['gender'] ?: null,
                $studentId
            ]);

        } else {

            $admissionNumber = 'XGTTC/' .
                date('Y') . '/' .
                str_pad(
                    (string)$applicationId,
                    6,
                    '0',
                    STR_PAD_LEFT
                );

            $createProfile = $pdo->prepare("
                INSERT INTO student_profiles
                    (
                        user_id,
                        admission_number,
                        national_id,
                        date_of_birth,
                        gender,
                        course_id,
                        admission_date
                    )
                VALUES (?, ?, ?, ?, ?, ?, CURDATE())
            ");

            $createProfile->execute([
                $userId,
                $admissionNumber,
                $nationalId,
                $application['date_of_birth'] ?: null,
                $application['gender'] ?: null,
                $application['course_id']
            ]);

            $studentId = (int)$pdo->lastInsertId();
        }

        /*
        |--------------------------------------------------------------------------
        | CHECK EXISTING ENROLMENT
        |--------------------------------------------------------------------------
        */

        $enrolmentCheck = $pdo->prepare("
            SELECT id
            FROM enrolments
            WHERE student_id = ?
              AND course_id = ?
              AND academic_year = ?
              AND intake_month <=> ?
            LIMIT 1
        ");

        $enrolmentCheck->execute([
            $studentId,
            $application['course_id'],
            $academicYear,
            $intakeMonth
        ]);

        if (!$enrolmentCheck->fetch()) {

            $createEnrolment = $pdo->prepare("
                INSERT INTO enrolments
                    (
                        student_id,
                        course_id,
                        academic_year,
                        intake_month,
                        semester,
                        enrolment_date,
                        enrolment_status
                    )
                VALUES (?, ?, ?, ?, NULL, CURDATE(), 'active')
            ");

            $createEnrolment->execute([
                $studentId,
                $application['course_id'],
                $academicYear,
                $intakeMonth
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SAVE REJECTION RECORD
    |--------------------------------------------------------------------------
    */

    if ($newStatus === 'rejected') {

        $reasonsJson = json_encode(
            $selectedRejectionReasons,
            JSON_UNESCAPED_UNICODE
        );

        if ($reasonsJson === false) {
            throw new Exception(
                'Could not encode rejection reasons.'
            );
        }

        $rejectedBy = !empty($_SESSION['user_id'])
            ? (int)$_SESSION['user_id']
            : null;

        $insertRejection = $pdo->prepare("
            INSERT INTO admission_rejections
                (
                    application_id,
                    rejection_reasons,
                    admin_comments,
                    rejected_by,
                    email_status
                )
            VALUES (?, ?, ?, ?, 'pending')
        ");

        $insertRejection->execute([
            $applicationId,
            $reasonsJson,
            $adminComments !== '' ? $adminComments : null,
            $rejectedBy
        ]);

        $rejectionRecordId = (int)$pdo->lastInsertId();
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE APPLICATION STATUS
    |--------------------------------------------------------------------------
    */

    $update = $pdo->prepare("
        UPDATE admission_applications
        SET
            application_status = ?,
            admin_viewed_at = COALESCE(admin_viewed_at, NOW())
        WHERE id = ?
    ");

    $update->execute([
        $newStatus,
        $applicationId
    ]);

    // Commit database changes before sending email.
    $pdo->commit();

    /*
    |--------------------------------------------------------------------------
    | EMAIL RESULTS
    |--------------------------------------------------------------------------
    */

    $emailSent = false;
    $emailError = null;

    /*
    |--------------------------------------------------------------------------
    | SEND ADMISSION APPROVAL EMAIL
    |--------------------------------------------------------------------------
    */

    if ($newStatus === 'approved') {

        try {

            require_once __DIR__ . '/../vendor/autoload.php';

            $mailConfig = require __DIR__ . '/../config/mail.php';

            $mail = new PHPMailer\PHPMailer\PHPMailer(true);

            $mail->isSMTP();
            $mail->Host = $mailConfig['host'];
            $mail->SMTPAuth = true;
            $mail->Username = $mailConfig['username'];
            $mail->Password = $mailConfig['password'];
            $mail->SMTPSecure =
                PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = (int)$mailConfig['port'];
            $mail->CharSet = 'UTF-8';

            $mail->setFrom(
                $mailConfig['from_email'],
                $mailConfig['from_name']
            );

            $mail->addAddress($email, $studentName);

            $portalUrl = trim(
                $mailConfig['student_portal_url'] ?? ''
            );

            $safeName = htmlspecialchars(
                $studentName,
                ENT_QUOTES,
                'UTF-8'
            );

            $safeAdmission = htmlspecialchars(
                $admissionNumber,
                ENT_QUOTES,
                'UTF-8'
            );

            $safeEmail = htmlspecialchars(
                $email,
                ENT_QUOTES,
                'UTF-8'
            );

            $safePortalUrl = htmlspecialchars(
                $portalUrl,
                ENT_QUOTES,
                'UTF-8'
            );

            $mail->isHTML(true);

            $mail->Subject =
                'Admission Approval - Xponent  Technical Training College';

            if ($accountCreated) {

                $safePassword = htmlspecialchars(
                    $temporaryPassword,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $mail->Body = "
                    <div style='font-family:Arial,sans-serif;max-width:650px;margin:auto;color:#263445;line-height:1.7;'>
                        <div style='background:#10243a;padding:25px;text-align:center;'>
                            <h2 style='color:#e1b94f;margin:0;'>
                                XPONENT 
                            </h2>
                            <p style='color:white;margin:5px 0 0;'>
                                TECHNICAL TRAINING COLLEGE
                            </p>
                        </div>

                        <div style='padding:25px;border:1px solid #ddd;'>
                            <h2>Congratulations, {$safeName}!</h2>

                            <p>
                                Your admission application has been
                                <strong style='color:green;'>approved</strong>.
                                Welcome to Xponent  Technical Training College.
                            </p>

                            <h3>Your Admission Details</h3>

                            <p>
                                <strong>Admission Number:</strong>
                                {$safeAdmission}<br>
                                <strong>Registered Email:</strong>
                                {$safeEmail}
                            </p>

                            <h3>Student Portal Login Details</h3>

                            <p>
                                <strong>Username:</strong> {$safeEmail}<br>
                                <strong>Temporary Password:</strong>
                                <span style='background:#fff3cd;padding:8px;font-weight:bold;'>
                                    {$safePassword}
                                </span>
                            </p>

                            <p style='color:#b42318;'>
                                <strong>Important:</strong>
                                You must change your temporary password
                                immediately after your first login.
                                Do not share your login credentials.
                            </p>

                            " . (
                                $portalUrl !== ''
                                ? "<p>
                                    <a href='{$safePortalUrl}'
                                       style='display:inline-block;background:#c99a24;color:#10243a;padding:12px 22px;text-decoration:none;font-weight:bold;border-radius:5px;'>
                                        LOGIN TO STUDENT PORTAL
                                    </a>
                                </p>"
                                : "<p>Please contact the college for the student portal login link.</p>"
                            ) . "

                            <p>
                                We look forward to having you as part of
                                our college community.
                            </p>

                            <p>
                                Regards,<br>
                                <strong>Admissions Office</strong><br>
                                Xponent  Technical Training College
                            </p>
                        </div>

                        <p style='font-size:12px;color:#777;text-align:center;'>
                            This is an automated admission notification.
                            Please do not reply to this email.
                        </p>
                    </div>
                ";

                $mail->AltBody =
                    "Congratulations {$studentName}!\n\n" .
                    "Your admission application has been approved.\n\n" .
                    "Admission Number: {$admissionNumber}\n" .
                    "Email: {$email}\n" .
                    "Temporary Password: {$temporaryPassword}\n\n" .
                    "You must change your password after your first login.\n\n" .
                    "Student Portal: " .
                    ($portalUrl ?: 'Contact the college for the portal link.');

            } else {

                // Existing account: never send or generate a replacement password.
                $mail->Body = "
                    <div style='font-family:Arial,sans-serif;max-width:650px;margin:auto;color:#263445;line-height:1.7;'>
                        <div style='background:#10243a;padding:25px;text-align:center;'>
                            <h2 style='color:#e1b94f;margin:0;'>
                                XPONENT 
                            </h2>
                            <p style='color:white;'>TECHNICAL TRAINING COLLEGE</p>
                        </div>

                        <div style='padding:25px;border:1px solid #ddd;'>
                            <h2>Congratulations, {$safeName}!</h2>

                            <p>
                                Your admission application has been approved.
                            </p>

                            <p>
                                <strong>Admission Number:</strong>
                                {$safeAdmission}<br>
                                <strong>Registered Email:</strong>
                                {$safeEmail}
                            </p>

                            <p>
                                Your existing student account has been linked
                                to this admission. Please use your existing
                                student portal password.
                            </p>

                            " . (
                                $portalUrl !== ''
                                ? "<p>
                                    <a href='{$safePortalUrl}'
                                       style='display:inline-block;background:#c99a24;color:#10243a;padding:12px 22px;text-decoration:none;font-weight:bold;border-radius:5px;'>
                                        LOGIN TO STUDENT PORTAL
                                    </a>
                                </p>"
                                : "<p>Please contact the college for the student portal login link.</p>"
                            ) . "

                            <p>
                                Regards,<br>
                                <strong>Admissions Office</strong><br>
                                Xponent  Technical Training College
                            </p>
                        </div>
                    </div>
                ";

                $mail->AltBody =
                    "Congratulations {$studentName}!\n\n" .
                    "Your admission has been approved.\n" .
                    "Admission Number: {$admissionNumber}\n\n" .
                    "Use your existing student portal password.\n" .
                    "Student Portal: " .
                    ($portalUrl ?: 'Contact the college for the portal link.');
            }

            $mail->send();
            $emailSent = true;

        } catch (Throwable $mailException) {

            $emailError = $mailException->getMessage();

            error_log(
                'Admission email failed for application ' .
                $applicationId . ': ' . $emailError
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | SEND REJECTION EMAIL
    |--------------------------------------------------------------------------
    */

    if ($newStatus === 'rejected') {

        try {

            require_once __DIR__ . '/../vendor/autoload.php';

            $mailConfig = require __DIR__ . '/../config/mail.php';

            $mail = new PHPMailer\PHPMailer\PHPMailer(true);

            $mail->isSMTP();
            $mail->Host = $mailConfig['host'];
            $mail->SMTPAuth = true;
            $mail->Username = $mailConfig['username'];
            $mail->Password = $mailConfig['password'];
            $mail->SMTPSecure =
                PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = (int)$mailConfig['port'];
            $mail->CharSet = 'UTF-8';

            $mail->setFrom(
                $mailConfig['from_email'],
                $mailConfig['from_name']
            );

            $mail->addAddress($email, $studentName);

            $safeName = htmlspecialchars(
                $studentName,
                ENT_QUOTES,
                'UTF-8'
            );

            $safeApplicationNumber = htmlspecialchars(
                $application['application_number'] ?? '',
                ENT_QUOTES,
                'UTF-8'
            );

            $reasonHtml = '';
            $reasonText = '';

            foreach ($selectedRejectionReasons as $reasonCode) {

                $reasonLabel = $allowedRejectionReasons[$reasonCode];

                $safeReason = htmlspecialchars(
                    $reasonLabel,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $reasonHtml .= "
                    <li style='margin-bottom:10px;'>
                        {$safeReason}
                    </li>
                ";

                $reasonText .= "- " . $reasonLabel . "\n";
            }

            $commentsHtml = '';

            if ($adminComments !== '') {

                $safeComments = nl2br(
                    htmlspecialchars(
                        $adminComments,
                        ENT_QUOTES,
                        'UTF-8'
                    )
                );

                $commentsHtml = "
                    <div style='background:#f8fafc;border-left:4px solid #c99b32;padding:15px;margin-top:20px;'>
                        <h3 style='margin-top:0;color:#10243a;'>
                            Additional Information
                        </h3>

                        <p style='margin-bottom:0;'>
                            {$safeComments}
                        </p>
                    </div>
                ";
            }

            $commentsText = $adminComments !== ''
                ? "\nAdditional Information:\n" . $adminComments . "\n"
                : '';

            $mail->isHTML(true);

            $mail->Subject =
                'Admission Application Update - Xponent   Technical Training College';

            $mail->Body = "
                <div style='font-family:Arial,sans-serif;max-width:650px;margin:auto;color:#263445;line-height:1.7;'>

                    <div style='background:#10243a;padding:25px;text-align:center;'>

                        <h2 style='color:#e1b94f;margin:0;'>
                            XPONENT
                        </h2>

                        <p style='color:white;margin:5px 0 0;'>
                            TECHNICAL TRAINING COLLEGE
                        </p>

                    </div>

                    <div style='padding:25px;border:1px solid #ddd;'>

                        <h2>Hello {$safeName},</h2>

                        <p>
                            Thank you for applying for admission to
                            Xponent  Technical Training College.
                        </p>

                        <p>
                            After reviewing your submitted application
                            and supporting documents, we regret to inform
                            you that your application has not been approved
                            at this time.
                        </p>

                        <p>
                            <strong>Application Number:</strong>
                            {$safeApplicationNumber}
                        </p>

                        <h3 style='color:#a32222;'>
                            Reason(s) for the decision
                        </h3>

                        <ul style='padding-left:22px;'>
                            {$reasonHtml}
                        </ul>

                        {$commentsHtml}

                        <p style='margin-top:25px;'>
                            Please carefully review the reasons above.
                            Where corrections or additional documents are
                            required, kindly contact the college admissions
                            office for guidance on the next steps.
                        </p>

                        <p>
                            We appreciate your interest in studying at
                            Xponent  Technical Training College.
                        </p>

                        <p>
                            Regards,<br>
                            <strong>Admissions Office</strong><br>
                            Xponent  Technical Training College
                        </p>

                    </div>

                    <p style='font-size:12px;color:#777;text-align:center;'>
                        This is an automated admission notification.
                        Please do not reply directly to this email.
                    </p>

                </div>
            ";

            $mail->AltBody =
                "Hello {$studentName},\n\n" .
                "Your admission application has not been approved at this time.\n\n" .
                "Application Number: " .
                ($application['application_number'] ?? '') . "\n\n" .
                "Reason(s):\n" .
                $reasonText .
                $commentsText .
                "\nPlease contact the college admissions office for guidance on the next steps.\n\n" .
                "Regards,\n" .
                "Admissions Office\n" .
                "Xponent  Technical Training College";

            $mail->send();

            $emailSent = true;

        } catch (Throwable $mailException) {

            $emailError = $mailException->getMessage();

            error_log(
                'Rejection email failed for application ' .
                $applicationId . ': ' . $emailError
            );
        }

        /*
        |--------------------------------------------------------------------------
        | UPDATE REJECTION EMAIL STATUS
        |--------------------------------------------------------------------------
        */

        try {

            $emailStatus = $emailSent ? 'sent' : 'failed';

            $updateRejection = $pdo->prepare("
                UPDATE admission_rejections
                SET
                    email_status = ?,
                    email_error = ?
                WHERE id = ?
                  AND application_id = ?
            ");

            $updateRejection->execute([
                $emailStatus,
                $emailError,
                $rejectionRecordId,
                $applicationId
            ]);

        } catch (Throwable $statusException) {

            error_log(
                'Could not update rejection email status for application ' .
                $applicationId . ': ' .
                $statusException->getMessage()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | ADMIN NOTIFICATION
    |--------------------------------------------------------------------------
    */

    if ($newStatus === 'approved') {

        $message = 'Application approved successfully. ' .
                   'Admission number: ' .
                   $admissionNumber . '. ';

        if ($accountCreated) {

            $message .= 'A new student account was created. ';

        } else {

            $message .= 'An existing student account was updated and linked. ';
        }

        if ($emailSent) {

            $message .= 'Admission email sent successfully to ' .
                        $email . '.';

        } else {

            $message .= 'WARNING: Admission email could not be sent. ' .
                        'The student account and admission are saved. ' .
                        'Please check the server error log and arrange email delivery.';
        }

    } elseif ($newStatus === 'rejected') {

        if ($emailSent) {

            $message =
                'Application rejected successfully. ' .
                'The rejection reasons were saved and the applicant notification email was sent to ' .
                $email . '.';

        } else {

            $message =
                'Application rejected successfully and the rejection reasons were saved. ' .
                'WARNING: The applicant notification email could not be sent. ' .
                'Please check the server error log and arrange email delivery.';
        }

    } else {

        $message = 'Application status updated to ' .
                   str_replace('_', ' ', $newStatus) .
                   ' successfully.';
    }

    $_SESSION['admin_message'] = $message;

    header(
        'Location: view_application.php?id=' . $applicationId
    );

    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Log the technical error for troubleshooting.
    error_log(
        'Application processing error: ' . $e->getMessage()
    );

    // Default error message.
    $adminMessage =
        'The application could not be processed. Please check the server error log or contact the administrator.';

    $errorMessage = $e->getMessage();

    /*
    |--------------------------------------------------------------------------
    | FRIENDLY ADMIN ERROR MESSAGES
    |--------------------------------------------------------------------------
    */

    if (
        $errorMessage ===
        'This applicant email already belongs to a non-student account. Resolve the email conflict first.'
    ) {

        $adminMessage =
            'Email address conflict: This applicant email is already registered to another account in the system. Please verify the applicant email address or resolve the existing account conflict before approving this application.';

    } elseif (
        $errorMessage === 'Application not found.'
    ) {

        $adminMessage =
            'The requested application could not be found. Please refresh the applications list and try again.';

    } elseif (
        $errorMessage === 'This application has already been approved. Its status cannot be changed or processed again.'
    ) {

        $adminMessage =
            'This application has already been approved. No further approval action is required.';

    } elseif (
        $errorMessage === 'This application has already been rejected. Its status cannot be changed or processed again, and duplicate rejection notifications are not allowed.'
    ) {

        $adminMessage =
            'This application has already been rejected. Duplicate rejection processing is not allowed.';

    } elseif (
        strpos($errorMessage, 'Please select at least one rejection reason.') !== false
    ) {

        $adminMessage =
            'Please select at least one reason before rejecting this application.';

    } elseif (
        strpos($errorMessage, 'Please provide administrator comments when selecting Other.') !== false
    ) {

        $adminMessage =
            'You selected Other as a rejection reason. Please provide additional administrator comments.';

    } elseif (
        strpos($errorMessage, 'Administrator comments cannot exceed 3000 characters.') !== false
    ) {

        $adminMessage =
            'Administrator comments are too long. Please limit them to 3000 characters.';

    } elseif (
        strpos($errorMessage, 'The applicant email address or name is invalid.') !== false
    ) {

        $adminMessage =
            'The applicant email address or name is missing or invalid. Please review the application details.';

    }

    $_SESSION['admin_message'] = $adminMessage;

    header(
        'Location: view_application.php?id=' . $applicationId
    );

    exit;
}
