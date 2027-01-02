
<?php

// =====================================================
// TIMEZONE
// =====================================================

date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Display a safe message and provide a link back to the CAT list.
 */
function showMessage($message, $title = 'Unable to Start CAT')
{
    http_response_code(400);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= e($title) ?> | XPONENT TECHNICAL TRAINING COLLEGE</title>

        <style>
            * {
                box-sizing: border-box;
            }

            body {
                margin: 0;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
                font-family: Arial, sans-serif;
                background: #f3f5f8;
                color: #263445;
            }

            .message-card {
                width: 100%;
                max-width: 520px;
                padding: 35px;
                background: #ffffff;
                border-radius: 14px;
                box-shadow: 0 8px 30px rgba(16, 36, 58, 0.10);
                text-align: center;
            }

            .message-icon {
                width: 65px;
                height: 65px;
                margin: 0 auto 20px;
                display: flex;
                align-items: center;
                justify-content: center;
                border-radius: 50%;
                background: #fff3d6;
                color: #a87508;
                font-size: 30px;
            }

            h2 {
                margin: 0 0 15px;
                color: #10243a;
            }

            p {
                line-height: 1.7;
                color: #586575;
            }

            .back-link {
                display: inline-block;
                margin-top: 20px;
                padding: 13px 22px;
                background: #10243a;
                color: #ffffff;
                text-decoration: none;
                border-radius: 7px;
                font-weight: bold;
            }

            .back-link:hover {
                background: #1b3b5c;
            }
        </style>
    </head>

    <body>
        <div class="message-card">
            <div class="message-icon">!</div>

            <h2><?= e($title) ?></h2>

            <p><?= e($message) ?></p>

            <a href="online_cats.php" class="back-link">
                Back to Online CATs
            </a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

/**
 * Convert a MySQL DATETIME value into a Nairobi timezone object.
 *
 * The database stores the scheduled time as a local DATETIME value.
 */
function getScheduledDateTime($value)
{
    if (empty($value)) {
        return null;
    }

    $timezone = new DateTimeZone('Africa/Nairobi');

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $value,
        $timezone
    );

    if (!$date) {
        return null;
    }

    return $date;
}

// =====================================================
// ONLY ACCEPT POST REQUESTS
// =====================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    showMessage(
        'Please select a CAT from your Online CATs page to start or continue.'
    );
}

// =====================================================
// CSRF VALIDATION
// =====================================================

$submittedToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['online_cat_csrf_token'] ?? '';

if (
    !is_string($submittedToken) ||
    !is_string($sessionToken) ||
    $sessionToken === '' ||
    !hash_equals($sessionToken, $submittedToken)
) {
    showMessage(
        'Your session verification has expired. Please return to the CAT list and try again.'
    );
}

// =====================================================
// VALIDATE CAT ID
// =====================================================

$onlineCatId = filter_var(
    $_POST['online_cat_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$onlineCatId || $onlineCatId < 1) {
    showMessage('The selected CAT is invalid.');
}

$studentUserId = (int) $_SESSION['student_user_id'];

// =====================================================
// FIND STUDENT'S CAT AND MATCHING ACTIVE ENROLMENT
// =====================================================

try {

    $stmt = $pdo->prepare("
        SELECT
            oc.id AS online_cat_id,
            oc.title,
            oc.total_marks,
            oc.duration_minutes,
            oc.available_from,
            oc.available_until,
            oc.cat_status,

            cu.id AS unit_id,
            cu.unit_code,
            cu.unit_name,

            c.id AS course_id,
            c.course_name,

            sp.id AS student_profile_id,

            en.id AS enrolment_id

        FROM online_cats oc

        INNER JOIN course_units cu
            ON cu.id = oc.unit_id

        INNER JOIN courses c
            ON c.id = cu.course_id

        INNER JOIN student_profiles sp
            ON sp.user_id = ?

        INNER JOIN enrolments en
            ON en.student_id = sp.id
            AND en.course_id = cu.course_id

        WHERE oc.id = ?
          AND oc.cat_status = 'published'
          AND cu.unit_status = 'Active'
          AND en.enrolment_status = 'active'

          AND CONVERT(en.academic_year USING utf8mb4)
              COLLATE utf8mb4_unicode_ci
              =
              CONVERT(oc.academic_year USING utf8mb4)
              COLLATE utf8mb4_unicode_ci

          AND CONVERT(COALESCE(en.intake_month, '') USING utf8mb4)
              COLLATE utf8mb4_unicode_ci
              =
              CONVERT(COALESCE(oc.intake_month, '') USING utf8mb4)
              COLLATE utf8mb4_unicode_ci

          AND CONVERT(en.semester USING utf8mb4)
              COLLATE utf8mb4_unicode_ci
              =
              CONVERT(oc.semester USING utf8mb4)
              COLLATE utf8mb4_unicode_ci

        ORDER BY en.id DESC
        LIMIT 1
    ");

    $stmt->execute([
        $studentUserId,
        $onlineCatId
    ]);

    $cat = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$cat) {
        showMessage(
            'This CAT is not available to your current active enrolment, or it is no longer published.'
        );
    }

    // =================================================
    // START DATABASE TRANSACTION
    // =================================================

    $pdo->beginTransaction();

    // Lock the matching enrolment to help prevent
    // simultaneous requests creating duplicate attempts.

    $lockStmt = $pdo->prepare("
        SELECT id
        FROM enrolments
        WHERE id = ?
          AND student_id = ?
          AND enrolment_status = 'active'
        LIMIT 1
        FOR UPDATE
    ");

    $lockStmt->execute([
        (int) $cat['enrolment_id'],
        (int) $cat['student_profile_id']
    ]);

    $lockedEnrolment = $lockStmt->fetch(PDO::FETCH_ASSOC);

    if (!$lockedEnrolment) {
        throw new RuntimeException(
            'The active enrolment could not be verified.'
        );
    }

    // =================================================
    // CHECK FOR AN EXISTING IN-PROGRESS ATTEMPT
    // =================================================

    $existingStmt = $pdo->prepare("
        SELECT
            id,
            attempt_number,
            attempt_status,
            started_at
        FROM online_cat_attempts
        WHERE online_cat_id = ?
          AND enrolment_id = ?
          AND attempt_status = 'in_progress'
        ORDER BY attempt_number DESC, id DESC
        LIMIT 1
    ");

    $existingStmt->execute([
        (int) $cat['online_cat_id'],
        (int) $cat['enrolment_id']
    ]);

    $existingAttempt = $existingStmt->fetch(PDO::FETCH_ASSOC);

    // Resume an existing attempt instead of creating
    // another attempt for the same student and CAT.

    if ($existingAttempt) {

        $attemptId = (int) $existingAttempt['id'];

        $pdo->commit();

        header(
            'Location: take_online_cat.php?attempt_id=' . $attemptId
        );
        exit;
    }

    // =================================================
    // CHECK CAT AVAILABILITY USING NAIROBI TIME
    // =================================================

    $timezone = new DateTimeZone('Africa/Nairobi');

    $now = new DateTimeImmutable('now', $timezone);

    $availableFrom = getScheduledDateTime(
        $cat['available_from']
    );

    $availableUntil = getScheduledDateTime(
        $cat['available_until']
    );

    // Do not silently ignore an invalid scheduled date.

    if (
        !empty($cat['available_from']) &&
        $availableFrom === null
    ) {
        $pdo->rollBack();

        showMessage(
            'The scheduled CAT opening time is invalid. Please contact your lecturer.'
        );
    }

    if (
        !empty($cat['available_until']) &&
        $availableUntil === null
    ) {
        $pdo->rollBack();

        showMessage(
            'The scheduled CAT closing time is invalid. Please contact your lecturer.'
        );
    }

    // Check opening time.

    if (
        $availableFrom !== null &&
        $now < $availableFrom
    ) {
        $pdo->rollBack();

        $scheduledTime = $availableFrom->format(
            'd M Y, h:i A'
        );

        showMessage(
            'This CAT is not yet available. It is scheduled to open on '
            . $scheduledTime
            . ' (Kenya time). Please return when the scheduled start time has arrived.'
        );
    }

    // Check closing time.

    if (
        $availableUntil !== null &&
        $now > $availableUntil
    ) {
        $pdo->rollBack();

        showMessage(
            'The submission window for this CAT has ended. You cannot start a new attempt.'
        );
    }

    // =================================================
    // CONFIRM THAT THE CAT HAS QUESTIONS
    // =================================================

    $questionStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM online_cat_questions
        WHERE online_cat_id = ?
    ");

    $questionStmt->execute([
        (int) $cat['online_cat_id']
    ]);

    $questionCount = (int) $questionStmt->fetchColumn();

    if ($questionCount < 1) {
        $pdo->rollBack();

        showMessage(
            'This CAT does not have any questions yet. Please contact your lecturer.'
        );
    }

    // =================================================
    // DETERMINE THE NEXT ATTEMPT NUMBER
    // =================================================

    $numberStmt = $pdo->prepare("
        SELECT COALESCE(MAX(attempt_number), 0)
        FROM online_cat_attempts
        WHERE online_cat_id = ?
          AND enrolment_id = ?
    ");

    $numberStmt->execute([
        (int) $cat['online_cat_id'],
        (int) $cat['enrolment_id']
    ]);

    $lastAttemptNumber = (int) $numberStmt->fetchColumn();

    $nextAttemptNumber = $lastAttemptNumber + 1;

    // =================================================
    // CREATE NEW ATTEMPT
    // =================================================

    $insertStmt = $pdo->prepare("
        INSERT INTO online_cat_attempts (
            online_cat_id,
            enrolment_id,
            attempt_number,
            started_at,
            total_marks,
            attempt_status,
            created_at,
            updated_at
        ) VALUES (
            ?,
            ?,
            ?,
            NOW(),
            ?,
            'in_progress',
            NOW(),
            NOW()
        )
    ");

    $insertStmt->execute([
        (int) $cat['online_cat_id'],
        (int) $cat['enrolment_id'],
        $nextAttemptNumber,
        (float) $cat['total_marks']
    ]);

    $attemptId = (int) $pdo->lastInsertId();

    $pdo->commit();

    // =================================================
    // OPEN THE CAT
    // =================================================

    header(
        'Location: take_online_cat.php?attempt_id=' . $attemptId
    );
    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Online CAT start error: ' . $e->getMessage()
    );

    showMessage(
        'The system could not start your CAT at this time. Please try again. If the problem continues, contact your lecturer or administrator.'
    );
}
