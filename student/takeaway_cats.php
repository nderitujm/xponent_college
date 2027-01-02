
<?php

date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/auth.php';

/*
|--------------------------------------------------------------------------
| XPONENT TECHNICAL TRAINING COLLEGE
| STUDENT TAKEAWAY CAT PORTAL
|--------------------------------------------------------------------------
*/

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$studentUserId = (int) $_SESSION['student_user_id'];

$error = '';
$cats = [];

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/*
|--------------------------------------------------------------------------
| GET STUDENT PROFILE
|--------------------------------------------------------------------------
*/

try {

    $profileStmt = $pdo->prepare("
        SELECT
            sp.id AS student_profile_id,
            sp.admission_number,
            u.full_name,
            u.email

        FROM student_profiles sp

        INNER JOIN users u
            ON u.id = sp.user_id

        WHERE sp.user_id = ?

        LIMIT 1
    ");

    $profileStmt->execute([$studentUserId]);

    $student = $profileStmt->fetch(PDO::FETCH_ASSOC);

    if (!$student) {
        die('Student profile could not be found. Please contact the college administrator.');
    }

    $studentProfileId = (int) $student['student_profile_id'];

} catch (PDOException $ex) {

    error_log(
        'Takeaway CAT profile error: ' . $ex->getMessage()
    );

    die('Unable to load your student profile. Please try again later.');
}

/*
|--------------------------------------------------------------------------
| IMPORTANT COLLATION FIX
|--------------------------------------------------------------------------
| The enrolments table and takeaway_cats table use different collations.
|
| We explicitly use utf8mb4_unicode_ci when comparing:
| - academic_year
| - intake_month
| - semester
|
| This avoids the Illegal mix of collations error without changing
| the database tables.
|--------------------------------------------------------------------------
*/

$academicYearMatch = "
    (
        tc.academic_year IS NULL
        OR tc.academic_year = ''
        OR (
            tc.academic_year COLLATE utf8mb4_unicode_ci
        ) = (
            e.academic_year COLLATE utf8mb4_unicode_ci
        )
    )
";

$intakeMatch = "
    (
        tc.intake_month IS NULL
        OR tc.intake_month = ''
        OR (
            tc.intake_month COLLATE utf8mb4_unicode_ci
        ) = (
            e.intake_month COLLATE utf8mb4_unicode_ci
        )
    )
";

$semesterMatch = "
    (
        tc.semester IS NULL
        OR tc.semester = ''
        OR (
            tc.semester COLLATE utf8mb4_unicode_ci
        ) = (
            e.semester COLLATE utf8mb4_unicode_ci
        )
    )
";

/*
|--------------------------------------------------------------------------
| SECURE DOCUMENT DOWNLOAD
|--------------------------------------------------------------------------
| A student can download only a published CAT assigned to a course
| in which the student has an active enrolment.
|--------------------------------------------------------------------------
*/

if (isset($_GET['download'])) {

    $downloadId = filter_var(
        $_GET['download'],
        FILTER_VALIDATE_INT
    );

    if (!$downloadId || $downloadId < 1) {
        http_response_code(400);
        exit('Invalid download request.');
    }

    try {

        $downloadSql = "
            SELECT
                tc.id,
                tc.title,
                tc.original_name,
                tc.file_path,
                tc.file_type,
                tc.file_size,
                tc.cat_status

            FROM takeaway_cats tc

            INNER JOIN course_units cu
                ON cu.id = tc.unit_id

            INNER JOIN enrolments e
                ON e.course_id = cu.course_id

            WHERE e.student_id = ?
              AND e.enrolment_status = 'active'

              AND tc.id = ?
              AND tc.cat_status = 'published'

              AND $academicYearMatch
              AND $intakeMatch
              AND $semesterMatch

            LIMIT 1
        ";

        $downloadStmt = $pdo->prepare($downloadSql);

        $downloadStmt->execute([
            $studentProfileId,
            $downloadId
        ]);

        $cat = $downloadStmt->fetch(PDO::FETCH_ASSOC);

        if (!$cat) {
            http_response_code(404);
            exit('This CAT document is unavailable or you are not authorised to download it.');
        }

        /*
        |--------------------------------------------------------------------------
        | VERIFY UPLOAD DIRECTORY
        |--------------------------------------------------------------------------
        */

        $projectRoot = realpath(dirname(__DIR__));

        $uploadDirectory = dirname(__DIR__)
            . DIRECTORY_SEPARATOR
            . 'uploads'
            . DIRECTORY_SEPARATOR
            . 'takeaway_cats';

        $uploadRoot = realpath($uploadDirectory);

        if (!$projectRoot || !$uploadRoot) {
            http_response_code(404);
            exit('The document upload directory could not be found.');
        }

        /*
        |--------------------------------------------------------------------------
        | VERIFY DOCUMENT PATH
        |--------------------------------------------------------------------------
        */

        $relativePath = str_replace(
            ['/', '\\'],
            DIRECTORY_SEPARATOR,
            (string) $cat['file_path']
        );

        $relativePath = ltrim(
            $relativePath,
            DIRECTORY_SEPARATOR
        );

        $absolutePath = realpath(
            $projectRoot . DIRECTORY_SEPARATOR . $relativePath
        );

        $allowedPrefix = rtrim(
            $uploadRoot,
            DIRECTORY_SEPARATOR
        ) . DIRECTORY_SEPARATOR;

        if (
            !$absolutePath ||
            !is_file($absolutePath) ||
            strpos($absolutePath, $allowedPrefix) !== 0
        ) {
            http_response_code(404);
            exit('The requested document could not be found.');
        }

        /*
        |--------------------------------------------------------------------------
        | PREPARE DOWNLOAD
        |--------------------------------------------------------------------------
        */

        $downloadName = basename(
            (string) (
                $cat['original_name']
                ?: $cat['title']
            )
        );

        $downloadName = str_replace(
            ["\r", "\n", '"'],
            '',
            $downloadName
        );

        $safeFileName = preg_replace(
            '/[^A-Za-z0-9._-]/',
            '_',
            $downloadName
        );

        $finfo = new finfo(FILEINFO_MIME_TYPE);

        $mimeType = $finfo->file($absolutePath);

        if (!$mimeType) {
            $mimeType = 'application/octet-stream';
        }

        /*
        |--------------------------------------------------------------------------
        | SEND DOCUMENT
        |--------------------------------------------------------------------------
        */

        if (ob_get_level() > 0) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        header('Content-Description: File Transfer');

        header('Content-Type: ' . $mimeType);

        header(
            'Content-Length: ' . filesize($absolutePath)
        );

        header(
            "Content-Disposition: attachment; filename=\""
            . $safeFileName
            . "\"; filename*=UTF-8''"
            . rawurlencode($downloadName)
        );

        header('Cache-Control: private, must-revalidate');

        header('Pragma: public');

        header('X-Content-Type-Options: nosniff');

        readfile($absolutePath);

        exit;

    } catch (PDOException $ex) {

        error_log(
            'Takeaway CAT download error: ' . $ex->getMessage()
        );

        http_response_code(500);

        exit('Unable to download the CAT document. Please try again later.');
    }
}

/*
|--------------------------------------------------------------------------
| FETCH STUDENT TAKEAWAY CATS
|--------------------------------------------------------------------------
| Published CATs are available for download.
| Closed CATs are displayed without a download button.
| Draft and inactive CATs remain hidden.
|--------------------------------------------------------------------------
*/

try {

    $catsSql = "

        SELECT DISTINCT

            tc.id,
            tc.title,
            tc.instructions,
            tc.original_name,
            tc.file_type,
            tc.file_size,
            tc.academic_year,
            tc.intake_month,
            tc.semester,
            tc.due_date,
            tc.cat_status,
            tc.created_at,

            cu.unit_code,
            cu.unit_name,

            c.course_name,

            sp.full_name AS lecturer_name

        FROM takeaway_cats tc

        INNER JOIN course_units cu
            ON cu.id = tc.unit_id

        INNER JOIN courses c
            ON c.id = cu.course_id

        INNER JOIN enrolments e
            ON e.course_id = cu.course_id

        LEFT JOIN staff_profiles sp
            ON sp.id = tc.lecturer_staff_id

        WHERE e.student_id = ?
          AND e.enrolment_status = 'active'

          AND tc.cat_status IN ('published', 'closed')

          AND $academicYearMatch
          AND $intakeMatch
          AND $semesterMatch

        ORDER BY

            CASE
                WHEN tc.cat_status = 'published' THEN 0
                ELSE 1
            END,

            tc.due_date IS NULL,
            tc.due_date ASC,
            tc.created_at DESC
    ";

    $catsStmt = $pdo->prepare($catsSql);

    $catsStmt->execute([
        $studentProfileId
    ]);

    $cats = $catsStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $ex) {

    $cats = [];

    error_log(
        'Takeaway CAT list database error: ' . $ex->getMessage()
    );

    $error = 'Unable to load Takeaway CATs. Please refresh the page or contact the college administrator.';
}

/*
|--------------------------------------------------------------------------
| STATISTICS
|--------------------------------------------------------------------------
*/

$totalCats = count($cats);

$availableCats = 0;
$closedCats = 0;
$expiredCats = 0;

foreach ($cats as $cat) {

    if ($cat['cat_status'] === 'closed') {

        $closedCats++;

    } elseif (
        !empty($cat['due_date']) &&
        strtotime($cat['due_date']) < time()
    ) {

        $expiredCats++;

    } else {

        $availableCats++;

    }
}

/*
|--------------------------------------------------------------------------
| DISPLAY HELPERS
|--------------------------------------------------------------------------
*/

function formatDeadline($date)
{
    if (empty($date)) {
        return 'No deadline specified';
    }

    $timestamp = strtotime($date);

    if (!$timestamp) {
        return 'Deadline not specified';
    }

    return date('d M Y, h:i A', $timestamp);
}

function catDisplayStatus($cat)
{
    if ($cat['cat_status'] === 'closed') {

        return [
            'label' => 'Closed by Lecturer',
            'class' => 'status-closed'
        ];
    }

    if (
        !empty($cat['due_date']) &&
        strtotime($cat['due_date']) < time()
    ) {

        return [
            'label' => 'Deadline Passed',
            'class' => 'status-expired'
        ];
    }

    return [
        'label' => 'Available',
        'class' => 'status-available'
    ];
}

function formatFileSize($bytes)
{
    $bytes = (int) $bytes;

    if ($bytes <= 0) {
        return 'Unknown size';
    }

    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }

    return number_format($bytes / 1024, 2) . ' KB';
}

function formatFileType($type)
{
    $type = strtoupper((string) $type);

    if ($type === 'PDF') {
        return 'PDF Document';
    }

    if ($type === 'DOC' || $type === 'DOCX') {
        return 'Word Document';
    }

    return $type . ' File';
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>
        Takeaway CATs | XPONENT TECHNICAL TRAINING COLLEGE
    </title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --background: #f4f6f9;
            --white: #ffffff;
            --text: #253247;
            --muted: #718096;
            --border: #e5eaf0;
            --green: #16834a;
            --red: #c0392b;
            --orange: #bd7411;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font-family: Arial, Helvetica, sans-serif;
        }

        .page-wrapper {
            max-width: 1250px;
            margin: auto;
            padding: 30px 22px 50px;
        }

        .top-header {
            background: linear-gradient(
                135deg,
                var(--navy),
                var(--navy-light)
            );
            color: white;
            padding: 25px 28px;
            border-radius: 15px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 25px;
            box-shadow: 0 8px 25px rgba(16, 36, 58, 0.12);
        }

        .header-content h1 {
            margin: 0 0 8px;
            font-size: 25px;
        }

        .header-content p {
            margin: 0;
            color: #dce5ef;
            font-size: 14px;
            line-height: 1.6;
        }

        .back-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 12px 18px;
            background: var(--gold);
            color: var(--navy);
            border-radius: 8px;
            text-decoration: none;
            font-weight: bold;
            white-space: nowrap;
            transition: 0.2s;
        }

        .back-button:hover {
            background: var(--gold-light);
        }

        .student-information {
            background: white;
            border: 1px solid var(--border);
            padding: 18px 22px;
            border-radius: 12px;
            margin-bottom: 25px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .student-information strong {
            color: var(--navy);
        }

        .student-information small {
            display: block;
            color: var(--muted);
            margin-bottom: 5px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 17px;
            margin-bottom: 28px;
        }

        .stat-card {
            background: white;
            border: 1px solid var(--border);
            padding: 21px;
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, 0.025);
        }

        .stat-card .stat-label {
            color: var(--muted);
            font-size: 13px;
            margin-bottom: 9px;
        }

        .stat-card .stat-number {
            font-size: 28px;
            font-weight: bold;
            color: var(--navy);
        }

        .stat-card.available .stat-number {
            color: var(--green);
        }

        .stat-card.expired .stat-number {
            color: var(--orange);
        }

        .stat-card.closed .stat-number {
            color: var(--red);
        }

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-bottom: 18px;
        }

        .section-heading h2 {
            color: var(--navy);
            font-size: 21px;
            margin: 0;
        }

        .section-heading p {
            margin: 6px 0 0;
            color: var(--muted);
            font-size: 13px;
        }

        .alert {
            padding: 14px 17px;
            border-radius: 9px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .alert-error {
            background: #fff0ef;
            color: #a93226;
            border: 1px solid #f2c4c0;
        }

        .cat-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
        }

        .cat-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 22px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.025);
            transition: 0.2s;
        }

        .cat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 22px rgba(16, 36, 58, 0.08);
        }

        .cat-card-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 12px;
            margin-bottom: 16px;
        }

        .cat-icon {
            width: 46px;
            height: 46px;
            border-radius: 11px;
            background: #fff7e4;
            color: #9b7115;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            flex-shrink: 0;
        }

        .cat-title-area {
            flex: 1;
            min-width: 0;
        }

        .cat-title-area h3 {
            color: var(--navy);
            font-size: 18px;
            line-height: 1.4;
            margin: 0 0 6px;
            overflow-wrap: anywhere;
        }

        .unit-name {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.5;
        }

        .status {
            padding: 7px 10px;
            border-radius: 30px;
            font-size: 11px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status-available {
            background: #e5f6ec;
            color: #137342;
        }

        .status-expired {
            background: #fff3df;
            color: #a9680c;
        }

        .status-closed {
            background: #fdebea;
            color: #b33229;
        }

        .unit-code {
            display: inline-block;
            background: #edf2f7;
            color: var(--navy);
            border-radius: 5px;
            padding: 5px 9px;
            font-size: 12px;
            font-weight: bold;
            margin-bottom: 15px;
        }

        .instructions {
            background: #f8fafc;
            border-left: 3px solid var(--gold);
            border-radius: 5px;
            padding: 13px 14px;
            margin-bottom: 17px;
            font-size: 13px;
            line-height: 1.7;
            color: #455468;
            overflow-wrap: anywhere;
        }

        .instructions strong {
            display: block;
            color: var(--navy);
            margin-bottom: 5px;
        }

        .cat-details {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 13px;
            margin-bottom: 18px;
        }

        .detail-item {
            min-width: 0;
        }

        .detail-item small {
            display: block;
            color: var(--muted);
            font-size: 11px;
            margin-bottom: 5px;
        }

        .detail-item strong {
            color: var(--navy);
            font-size: 13px;
            overflow-wrap: anywhere;
        }

        .file-information {
            display: flex;
            align-items: center;
            gap: 12px;
            background: #f7f9fc;
            border: 1px solid var(--border);
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 16px;
        }

        .file-icon {
            width: 38px;
            height: 38px;
            border-radius: 7px;
            background: #e9eff7;
            color: var(--navy);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 11px;
            flex-shrink: 0;
        }

        .file-text {
            min-width: 0;
        }

        .file-text strong {
            display: block;
            color: var(--navy);
            font-size: 12px;
            overflow-wrap: anywhere;
            margin-bottom: 4px;
        }

        .file-text small {
            color: var(--muted);
            font-size: 11px;
        }

        .download-button {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            width: 100%;
            padding: 12px 15px;
            border-radius: 8px;
            background: var(--navy);
            color: white;
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
            transition: 0.2s;
        }

        .download-button:hover {
            background: var(--navy-light);
        }

        .download-disabled {
            display: block;
            width: 100%;
            padding: 12px;
            border-radius: 8px;
            background: #edf0f3;
            color: #788391;
            text-align: center;
            font-size: 13px;
            font-weight: bold;
        }

        .empty-state {
            background: white;
            border: 1px dashed #cbd5e0;
            border-radius: 13px;
            padding: 55px 25px;
            text-align: center;
        }

        .empty-state .empty-icon {
            font-size: 42px;
            margin-bottom: 15px;
        }

        .empty-state h3 {
            color: var(--navy);
            margin: 0 0 10px;
        }

        .empty-state p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.7;
            max-width: 520px;
            margin: auto;
        }

        .page-footer {
            text-align: center;
            color: var(--muted);
            font-size: 12px;
            margin-top: 35px;
        }

        @media (max-width: 900px) {

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .cat-grid {
                grid-template-columns: 1fr;
            }

        }

        @media (max-width: 600px) {

            .page-wrapper {
                padding: 17px 12px 35px;
            }

            .top-header {
                padding: 21px 17px;
                align-items: flex-start;
                flex-direction: column;
            }

            .header-content h1 {
                font-size: 21px;
            }

            .back-button {
                width: 100%;
            }

            .stats-grid {
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-card .stat-number {
                font-size: 24px;
            }

            .cat-card {
                padding: 17px;
            }

            .cat-card-top {
                flex-wrap: wrap;
            }

            .student-information {
                padding: 15px;
            }

        }

    </style>

</head>

<body>

<div class="page-wrapper">

    <!-- PAGE HEADER -->

    <header class="top-header">

        <div class="header-content">

            <h1>Takeaway CATs</h1>

            <p>
                Access coursework and take-home assessments assigned
                to your enrolled course units.
            </p>

        </div>

        <a href="dashboard.php" class="back-button">
            ← Back to Dashboard
        </a>

    </header>


    <!-- STUDENT INFORMATION -->

    <section class="student-information">

        <div>

            <small>Student Name</small>

            <strong>
                <?= e($student['full_name']) ?>
            </strong>

        </div>

        <div>

            <small>Admission Number</small>

            <strong>
                <?= e($student['admission_number']) ?>
            </strong>

        </div>

        <div>

            <small>Email Address</small>

            <strong>
                <?= e($student['email']) ?>
            </strong>

        </div>

    </section>


    <!-- STATISTICS -->

    <section class="stats-grid">

        <div class="stat-card">

            <div class="stat-label">
                Total Takeaway CATs
            </div>

            <div class="stat-number">
                <?= $totalCats ?>
            </div>

        </div>

        <div class="stat-card available">

            <div class="stat-label">
                Available CATs
            </div>

            <div class="stat-number">
                <?= $availableCats ?>
            </div>

        </div>

        <div class="stat-card expired">

            <div class="stat-label">
                Deadlines Passed
            </div>

            <div class="stat-number">
                <?= $expiredCats ?>
            </div>

        </div>

        <div class="stat-card closed">

            <div class="stat-label">
                Closed CATs
            </div>

            <div class="stat-number">
                <?= $closedCats ?>
            </div>

        </div>

    </section>


    <!-- TAKEAWAY CAT LIST -->

    <section>

        <div class="section-heading">

            <div>

                <h2>My Assigned Takeaway CATs</h2>

                <p>
                    These assessments are based on your active course enrolments.
                </p>

            </div>

        </div>


        <?php if ($error): ?>

            <div class="alert alert-error">
                <?= e($error) ?>
            </div>

        <?php endif; ?>


        <?php if (empty($cats)): ?>

            <div class="empty-state">

                <div class="empty-icon">
                    📚
                </div>

                <h3>No Takeaway CATs Available</h3>

                <p>
                    There are currently no published takeaway assessments
                    assigned to your active enrolled course units.

                    Please check again later or contact your lecturer
                    if you believe an assessment should be available.
                </p>

            </div>

        <?php else: ?>

            <div class="cat-grid">

                <?php foreach ($cats as $cat): ?>

                    <?php

                        $status = catDisplayStatus($cat);

                        $canDownload = (
                            $cat['cat_status'] === 'published'
                        );

                        $fileExtension = strtoupper(
                            pathinfo(
                                (string) $cat['original_name'],
                                PATHINFO_EXTENSION
                            )
                        );

                    ?>

                    <article class="cat-card">

                        <div class="cat-card-top">

                            <div class="cat-icon">
                                📄
                            </div>

                            <div class="cat-title-area">

                                <h3>
                                    <?= e($cat['title']) ?>
                                </h3>

                                <div class="unit-name">
                                    <?= e($cat['unit_name']) ?>
                                </div>

                            </div>

                            <span class="status <?= e($status['class']) ?>">

                                <?= e($status['label']) ?>

                            </span>

                        </div>


                        <span class="unit-code">

                            <?= e($cat['unit_code']) ?>

                        </span>


                        <!-- LECTURER INSTRUCTIONS -->

                        <div class="instructions">

                            <strong>
                                Lecturer's Instructions
                            </strong>

                            <?php if (!empty($cat['instructions'])): ?>

                                <?= nl2br(e($cat['instructions'])) ?>

                            <?php else: ?>

                                No additional instructions were provided.

                            <?php endif; ?>

                        </div>


                        <!-- CAT DETAILS -->

                        <div class="cat-details">

                            <div class="detail-item">

                                <small>Course</small>

                                <strong>
                                    <?= e($cat['course_name']) ?>
                                </strong>

                            </div>


                            <div class="detail-item">

                                <small>Lecturer</small>

                                <strong>
                                    <?= e($cat['lecturer_name'] ?: 'Not specified') ?>
                                </strong>

                            </div>


                            <div class="detail-item">

                                <small>Academic Year</small>

                                <strong>
                                    <?= e($cat['academic_year'] ?: 'All academic years') ?>
                                </strong>

                            </div>


                            <div class="detail-item">

                                <small>Intake</small>

                                <strong>
                                    <?= e($cat['intake_month'] ?: 'All intakes') ?>
                                </strong>

                            </div>


                            <div class="detail-item">

                                <small>Semester / Term</small>

                                <strong>
                                    <?= e($cat['semester'] ?: 'All semesters / terms') ?>
                                </strong>

                            </div>


                            <div class="detail-item">

                                <small>Submission Deadline</small>

                                <strong>
                                    <?= e(formatDeadline($cat['due_date'])) ?>
                                </strong>

                            </div>

                        </div>


                        <!-- ATTACHED DOCUMENT -->

                        <div class="file-information">

                            <div class="file-icon">
                                <?= e($fileExtension ?: 'FILE') ?>
                            </div>

                            <div class="file-text">

                                <strong>
                                    <?= e(
                                        $cat['original_name']
                                        ?: 'Takeaway CAT document'
                                    ) ?>
                                </strong>

                                <small>

                                    <?= e(formatFileType($cat['file_type'])) ?>

                                    ·

                                    <?= e(formatFileSize($cat['file_size'])) ?>

                                </small>

                            </div>

                        </div>


                        <!-- DOWNLOAD BUTTON -->

                        <?php if ($canDownload): ?>

                            <a
                                href="takeaway_cats.php?download=<?= (int) $cat['id'] ?>"
                                class="download-button"
                            >

                                ↓ Download Takeaway CAT

                            </a>

                        <?php else: ?>

                            <span class="download-disabled">

                                This CAT has been closed by the lecturer.

                            </span>

                        <?php endif; ?>

                    </article>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

    </section>


    <!-- FOOTER -->

    <footer class="page-footer">

        &copy; <?= date('Y') ?>

        XPONENT TECHNICAL TRAINING COLLEGE.

        All Rights Reserved.

    </footer>

</div>

</body>
</html>
