
<?php
date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/auth.php';

/*
|--------------------------------------------------------------------------
| XPONENT TECHNICAL TRAINING COLLEGE
| LECTURER TAKEAWAY CAT MANAGEMENT
|--------------------------------------------------------------------------
*/

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$staffProfileId = (int)($staffUser['staff_profile_id'] ?? 0);

if ($staffProfileId <= 0) {
    exit('Unable to identify your lecturer profile. Please log in again.');
}

/*
|--------------------------------------------------------------------------
| CSRF PROTECTION
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

$message = '';
$error = '';

/*
|--------------------------------------------------------------------------
| FLASH MESSAGES
|--------------------------------------------------------------------------
*/

if (!empty($_SESSION['takeaway_cat_message'])) {
    $message = $_SESSION['takeaway_cat_message'];
    unset($_SESSION['takeaway_cat_message']);
}

if (!empty($_SESSION['takeaway_cat_error'])) {
    $error = $_SESSION['takeaway_cat_error'];
    unset($_SESSION['takeaway_cat_error']);
}

/*
|--------------------------------------------------------------------------
| GET LECTURER'S ASSIGNED UNITS
|--------------------------------------------------------------------------
*/

$unitsStatement = $pdo->prepare("
    SELECT DISTINCT
        cu.id,
        cu.unit_code,
        cu.unit_name,
        cu.semester,
        c.course_name
    FROM staff_course_unit_assignments scua
    INNER JOIN course_units cu
        ON cu.id = scua.course_unit_id
    INNER JOIN courses c
        ON c.id = cu.course_id
    WHERE scua.staff_id = ?
      AND scua.assignment_status = 'Active'
      AND cu.unit_status = 'Active'
    ORDER BY c.course_name, cu.unit_code
");

$unitsStatement->execute([$staffProfileId]);
$assignedUnits = $unitsStatement->fetchAll(PDO::FETCH_ASSOC);

$assignedUnitIds = array_map(
    'intval',
    array_column($assignedUnits, 'id')
);

/*
|--------------------------------------------------------------------------
| CHECK UNIT ASSIGNMENT
|--------------------------------------------------------------------------
*/

function lecturerHasUnit($unitId, $assignedUnitIds)
{
    return in_array((int)$unitId, $assignedUnitIds, true);
}

/*
|--------------------------------------------------------------------------
| HANDLE FORM SUBMISSIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postedToken = $_POST['csrf_token'] ?? '';

    if (!hash_equals($csrfToken, $postedToken)) {

        $error = 'Your session has expired. Please refresh the page and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        /*
        |--------------------------------------------------------------------------
        | UPLOAD TAKEAWAY CAT
        |--------------------------------------------------------------------------
        */

        if ($action === 'upload_cat') {

            $unitId = (int)($_POST['unit_id'] ?? 0);
            $title = trim($_POST['title'] ?? '');
            $instructions = trim($_POST['instructions'] ?? '');
            $academicYear = trim($_POST['academic_year'] ?? '');
            $intakeMonth = trim($_POST['intake_month'] ?? '');
            $semester = trim($_POST['semester'] ?? '');
            $dueDateInput = trim($_POST['due_date'] ?? '');

            if (!lecturerHasUnit($unitId, $assignedUnitIds)) {

                $error = 'You are not assigned to the selected course unit.';

            } elseif ($title === '' || $academicYear === '' || $semester === '') {

                $error = 'Please complete all required CAT details.';

            } elseif (empty($_FILES['cat_document']['name'])) {

                $error = 'Please select a CAT document to upload.';

            } else {

                $file = $_FILES['cat_document'];

                if ($file['error'] !== UPLOAD_ERR_OK) {

                    $error = 'The document upload failed. Please try again.';

                } elseif ($file['size'] <= 0 || $file['size'] > 20 * 1024 * 1024) {

                    $error = 'The document must not exceed 20 MB.';

                } else {

                    $originalName = basename($file['name']);

                    $extension = strtolower(
                        pathinfo($originalName, PATHINFO_EXTENSION)
                    );

                    $allowedExtensions = ['pdf', 'doc', 'docx'];

                    $allowedMimeTypes = [
                        'pdf' => ['application/pdf'],
                        'doc' => ['application/msword'],
                        'docx' => [
                            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                        ]
                    ];

                    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                    $mimeType = $fileInfo->file($file['tmp_name']);

                    if (
                        !in_array($extension, $allowedExtensions, true) ||
                        !in_array(
                            $mimeType,
                            $allowedMimeTypes[$extension] ?? [],
                            true
                        )
                    ) {

                        $error = 'Only PDF, DOC and DOCX documents are allowed.';

                    } else {

                        $dueDate = null;

                        if ($dueDateInput !== '') {

                            $dateObject = DateTime::createFromFormat(
                                'Y-m-d\TH:i',
                                $dueDateInput
                            );

                            if (
                                !$dateObject ||
                                $dateObject->format('Y-m-d\TH:i') !== $dueDateInput
                            ) {

                                $error = 'Please enter a valid CAT deadline.';

                            } else {

                                $dueDate = $dateObject->format('Y-m-d H:i:s');
                            }
                        }

                        if ($error === '') {

                            /*
                            |--------------------------------------------------------------------------
                            | CREATE UPLOAD DIRECTORY
                            |--------------------------------------------------------------------------
                            */

                            $uploadDirectory = dirname(__DIR__)
                                . DIRECTORY_SEPARATOR
                                . 'uploads'
                                . DIRECTORY_SEPARATOR
                                . 'takeaway_cats'
                                . DIRECTORY_SEPARATOR;

                            if (
                                !is_dir($uploadDirectory) &&
                                !mkdir($uploadDirectory, 0755, true)
                            ) {

                                $error = 'Unable to create the CAT upload directory.';

                            } elseif (!is_writable($uploadDirectory)) {

                                $error = 'The CAT upload directory is not writable.';

                            } else {

                                /*
                                |--------------------------------------------------------------------------
                                | GENERATE SECURE FILE NAME
                                |--------------------------------------------------------------------------
                                */

                                $fileName = bin2hex(random_bytes(20))
                                    . '.'
                                    . $extension;

                                $absolutePath = $uploadDirectory . $fileName;

                                $relativePath = 'uploads/takeaway_cats/' . $fileName;

                                if (!move_uploaded_file(
                                    $file['tmp_name'],
                                    $absolutePath
                                )) {

                                    $error = 'Unable to save the uploaded CAT document.';

                                } else {

                                    try {

                                        $insertStatement = $pdo->prepare("
                                            INSERT INTO takeaway_cats (
                                                unit_id,
                                                lecturer_staff_id,
                                                title,
                                                instructions,
                                                file_name,
                                                original_name,
                                                file_path,
                                                file_type,
                                                file_size,
                                                academic_year,
                                                intake_month,
                                                semester,
                                                due_date,
                                                cat_status
                                            ) VALUES (
                                                ?, ?, ?, ?, ?, ?, ?, ?, ?,
                                                ?, ?, ?, ?, 'draft'
                                            )
                                        ");

                                        $insertStatement->execute([
                                            $unitId,
                                            $staffProfileId,
                                            $title,
                                            $instructions !== '' ? $instructions : null,
                                            $fileName,
                                            $originalName,
                                            $relativePath,
                                            $mimeType,
                                            (int)$file['size'],
                                            $academicYear,
                                            $intakeMonth,
                                            $semester,
                                            $dueDate
                                        ]);

                                        $_SESSION['takeaway_cat_message'] =
                                            'Takeaway CAT uploaded successfully and saved as a draft.';

                                        header('Location: takeaway_cats.php');
                                        exit;

                                    } catch (PDOException $exception) {

                                        if (is_file($absolutePath)) {
                                            unlink($absolutePath);
                                        }

                                        $error = 'Unable to save the CAT details. Please try again.';
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | CHANGE CAT STATUS
        |--------------------------------------------------------------------------
        */

        elseif ($action === 'change_status') {

            $catId = (int)($_POST['cat_id'] ?? 0);
            $newStatus = $_POST['new_status'] ?? '';

            $allowedStatuses = [
                'draft',
                'published',
                'inactive',
                'closed'
            ];

            if (
                $catId <= 0 ||
                !in_array($newStatus, $allowedStatuses, true)
            ) {

                $error = 'Invalid CAT status request.';

            } else {

                $statusStatement = $pdo->prepare("
                    UPDATE takeaway_cats
                    SET cat_status = ?
                    WHERE id = ?
                      AND lecturer_staff_id = ?
                ");

                $statusStatement->execute([
                    $newStatus,
                    $catId,
                    $staffProfileId
                ]);

                if ($statusStatement->rowCount() > 0) {

                    $_SESSION['takeaway_cat_message'] =
                        'Takeaway CAT status updated successfully.';

                    header('Location: takeaway_cats.php');
                    exit;

                } else {

                    $checkStatement = $pdo->prepare("
                        SELECT id
                        FROM takeaway_cats
                        WHERE id = ?
                          AND lecturer_staff_id = ?
                    ");

                    $checkStatement->execute([
                        $catId,
                        $staffProfileId
                    ]);

                    if ($checkStatement->fetch()) {

                        $_SESSION['takeaway_cat_message'] =
                            'The CAT already has the selected status.';

                        header('Location: takeaway_cats.php');
                        exit;

                    } else {

                        $error = 'CAT not found or you are not authorised to manage it.';
                    }
                }
            }
        }

        else {

            $error = 'Invalid request.';
        }
    }
}

/*
|--------------------------------------------------------------------------
| FETCH LECTURER'S TAKEAWAY CATS
|--------------------------------------------------------------------------
*/

$catsStatement = $pdo->prepare("
    SELECT
        tc.*,
        cu.unit_code,
        cu.unit_name,
        c.course_name
    FROM takeaway_cats tc
    INNER JOIN course_units cu
        ON cu.id = tc.unit_id
    INNER JOIN courses c
        ON c.id = cu.course_id
    WHERE tc.lecturer_staff_id = ?
    ORDER BY tc.created_at DESC
");

$catsStatement->execute([$staffProfileId]);

$takeawayCats = $catsStatement->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| STATISTICS
|--------------------------------------------------------------------------
*/

$totalCats = count($takeawayCats);
$publishedCats = 0;
$draftCats = 0;
$inactiveCats = 0;

foreach ($takeawayCats as $cat) {

    if ($cat['cat_status'] === 'published') {
        $publishedCats++;
    } elseif ($cat['cat_status'] === 'draft') {
        $draftCats++;
    } elseif ($cat['cat_status'] === 'inactive') {
        $inactiveCats++;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Takeaway CATs | XPONENT TECHNICAL TRAINING COLLEGE</title>

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --background: #f4f6fa;
            --white: #ffffff;
            --text: #263445;
            --muted: #718096;
            --border: #e4e9f0;
            --success: #16834a;
            --danger: #c0392b;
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

        /*
        |--------------------------------------------------------------------------
        | HEADER
        |--------------------------------------------------------------------------
        | The outer header is transparent.
        | Navy background is applied only to the inner content panel.
        |--------------------------------------------------------------------------
        */

        .header {
            background: transparent;
            padding: 30px 20px 0;
            border: none;
        }

        .header-content {
            max-width: 1250px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            flex-wrap: wrap;

            background: linear-gradient(
                120deg,
                var(--navy),
                var(--navy-light)
            );

            color: white;
            padding: 28px 5%;
            border-bottom: 4px solid var(--gold);
            border-radius: 12px;
        }

        .header h1 {
            margin: 0 0 8px;
            font-size: 25px;
        }

        .header p {
            margin: 0;
            color: #d8e0e9;
            font-size: 14px;
            line-height: 1.6;
        }

        .back-link {
            display: inline-block;
            background: var(--gold);
            color: var(--navy);
            text-decoration: none;
            font-weight: bold;
            padding: 11px 17px;
            border-radius: 7px;
            transition: 0.2s;
        }

        .back-link:hover {
            background: var(--gold-light);
        }

        /*
        |--------------------------------------------------------------------------
        | MAIN PAGE CONTENT
        |--------------------------------------------------------------------------
        */

        .container {
            max-width: 1250px;
            margin: 30px auto;
            padding: 0 20px;
        }

        .alert {
            padding: 14px 17px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .alert-success {
            background: #e8f7ed;
            color: #176c38;
            border: 1px solid #b8e5c6;
        }

        .alert-error {
            background: #fdecea;
            color: #a93226;
            border: 1px solid #f5c6c2;
        }

        /*
        |--------------------------------------------------------------------------
        | STATISTICS
        |--------------------------------------------------------------------------
        */

        .stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 17px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 21px;
            box-shadow: 0 3px 12px rgba(16, 36, 58, .04);
        }

        .stat-card span {
            color: var(--muted);
            font-size: 13px;
        }

        .stat-card strong {
            display: block;
            font-size: 27px;
            margin-top: 9px;
            color: var(--navy);
        }

        /*
        |--------------------------------------------------------------------------
        | PANELS
        |--------------------------------------------------------------------------
        */

        .panel {
            background: white;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 25px;
            margin-bottom: 25px;
            box-shadow: 0 3px 12px rgba(16, 36, 58, .04);
        }

        .panel h2 {
            margin: 0 0 8px;
            color: var(--navy);
            font-size: 20px;
        }

        .panel-description {
            color: var(--muted);
            font-size: 13px;
            margin-bottom: 22px;
        }

        /*
        |--------------------------------------------------------------------------
        | FORMS
        |--------------------------------------------------------------------------
        */

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            display: block;
            font-weight: bold;
            font-size: 13px;
            margin-bottom: 8px;
            color: var(--navy);
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #d8dee8;
            border-radius: 7px;
            font-size: 14px;
            outline: none;
            background: white;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(201, 154, 36, .12);
        }

        textarea {
            min-height: 110px;
            resize: vertical;
        }

        .help-text {
            color: var(--muted);
            font-size: 12px;
            margin-top: 6px;
        }

        /*
        |--------------------------------------------------------------------------
        | BUTTONS
        |--------------------------------------------------------------------------
        */

        .btn {
            display: inline-block;
            border: none;
            padding: 11px 16px;
            border-radius: 7px;
            cursor: pointer;
            font-weight: bold;
            font-size: 13px;
            text-decoration: none;
        }

        .btn-primary {
            background: var(--gold);
            color: var(--navy);
        }

        .btn-navy {
            background: var(--navy);
            color: white;
        }

        .btn-success {
            background: var(--success);
            color: white;
        }

        .btn-danger {
            background: var(--danger);
            color: white;
        }

        .btn-muted {
            background: #e8edf3;
            color: var(--navy);
        }

        /*
        |--------------------------------------------------------------------------
        | CAT TABLE
        |--------------------------------------------------------------------------
        */

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        th,
        td {
            padding: 13px 12px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            font-size: 13px;
            vertical-align: middle;
        }

        th {
            background: #f5f7fa;
            color: var(--navy);
            font-weight: bold;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            text-transform: capitalize;
        }

        .status-published {
            background: #e5f6eb;
            color: #16703a;
        }

        .status-draft {
            background: #fff4d9;
            color: #8a6411;
        }

        .status-inactive {
            background: #fce9e7;
            color: #a93226;
        }

        .status-closed {
            background: #e9edf2;
            color: #526173;
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
        }

        .actions form {
            margin: 0;
        }

        .empty-state {
            padding: 35px 15px;
            text-align: center;
            color: var(--muted);
        }

        .empty-state strong {
            display: block;
            color: var(--navy);
            margin-bottom: 8px;
            font-size: 16px;
        }

        /*
        |--------------------------------------------------------------------------
        | RESPONSIVE DESIGN
        |--------------------------------------------------------------------------
        */

        @media (max-width: 800px) {

            .stats {
                grid-template-columns: repeat(2, 1fr);
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

        }

        @media (max-width: 480px) {

            .header {
                padding: 18px 12px 0;
            }

            .header-content {
                padding: 21px 17px;
            }

            .stats {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-card strong {
                font-size: 22px;
            }

            .panel {
                padding: 17px;
            }

            .header h1 {
                font-size: 21px;
            }

            .back-link {
                width: 100%;
                text-align: center;
            }

            .container {
                padding: 0 12px;
            }

        }

    </style>

</head>

<body>

<header class="header">

    <div class="header-content">

        <div>

            <h1>Takeaway CAT Management</h1>

            <p>
                XPONENT TECHNICAL TRAINING COLLEGE
                <br>
                Upload and manage your unit-based CAT assignments.
            </p>

        </div>

        <a href="dashboard.php" class="back-link">
            ← Staff Dashboard
        </a>

    </div>

</header>


<main class="container">

    <?php if ($message !== ''): ?>

        <div class="alert alert-success">
            <?= e($message) ?>
        </div>

    <?php endif; ?>


    <?php if ($error !== ''): ?>

        <div class="alert alert-error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>


    <!-- STATISTICS -->

    <section class="stats">

        <div class="stat-card">

            <span>Total Takeaway CATs</span>

            <strong><?= $totalCats ?></strong>

        </div>

        <div class="stat-card">

            <span>Published CATs</span>

            <strong><?= $publishedCats ?></strong>

        </div>

        <div class="stat-card">

            <span>Draft CATs</span>

            <strong><?= $draftCats ?></strong>

        </div>

        <div class="stat-card">

            <span>Inactive CATs</span>

            <strong><?= $inactiveCats ?></strong>

        </div>

    </section>


    <!-- UPLOAD FORM -->

    <section class="panel">

        <h2>Upload New Takeaway CAT</h2>

        <p class="panel-description">
            Upload a PDF or Word document for a course unit assigned to you.
            New CATs are saved as drafts until you publish them.
        </p>

        <?php if (empty($assignedUnits)): ?>

            <div class="empty-state">

                <strong>No active unit assignments found.</strong>

                You currently have no active course units assigned to your
                lecturer profile. Contact the administrator to review
                your teaching assignments.

            </div>

        <?php else: ?>

            <form
                method="POST"
                action=""
                enctype="multipart/form-data"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="upload_cat"
                >


                <div class="form-grid">

                    <div class="form-group full">

                        <label for="unit_id">
                            Course Unit *
                        </label>

                        <select
                            name="unit_id"
                            id="unit_id"
                            required
                        >

                            <option value="">
                                Select your assigned course unit
                            </option>

                            <?php foreach ($assignedUnits as $unit): ?>

                                <option value="<?= (int)$unit['id'] ?>">

                                    <?= e($unit['unit_code']) ?>
                                    -
                                    <?= e($unit['unit_name']) ?>

                                    (<?= e($unit['course_name']) ?>)

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <div class="form-group full">

                        <label for="title">
                            CAT Title *
                        </label>

                        <input
                            type="text"
                            name="title"
                            id="title"
                            maxlength="255"
                            placeholder="Example: CAT 1 - Introduction to Networking"
                            required
                        >

                    </div>


                    <div class="form-group full">

                        <label for="instructions">
                            CAT Instructions
                        </label>

                        <textarea
                            name="instructions"
                            id="instructions"
                            placeholder="Enter instructions, submission requirements and any other important information..."
                        ></textarea>

                    </div>


                    <div class="form-group">

                        <label for="academic_year">
                            Academic Year *
                        </label>

                        <input
                            type="text"
                            name="academic_year"
                            id="academic_year"
                            maxlength="20"
                            placeholder="Example: 2027"
                            value="<?= date('Y') ?>"
                            required
                        >

                    </div>


                    <div class="form-group">

                        <label for="intake_month">
                            Student Intake Month
                        </label>

                        <select
                            name="intake_month"
                            id="intake_month"
                        >

                            <option value="">All intakes</option>

                            <?php

                            $months = [
                                'January',
                                'February',
                                'March',
                                'April',
                                'May',
                                'June',
                                'July',
                                'August',
                                'September',
                                'October',
                                'November',
                                'December'
                            ];

                            ?>

                            <?php foreach ($months as $month): ?>

                                <option value="<?= e($month) ?>">
                                    <?= e($month) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>


                    <!-- SEMESTER / TERM DROPDOWN -->

                    <div class="form-group">

                        <label for="semester">
                            Semester / Term *
                        </label>

                        <select
                            name="semester"
                            id="semester"
                            required
                        >

                            <option value="">
                                Select Semester / Term
                            </option>

                            <optgroup label="Semesters">

                                <option value="Semester 1">
                                    Semester 1
                                </option>

                                <option value="Semester 2">
                                    Semester 2
                                </option>

                                <option value="Semester 3">
                                    Semester 3
                                </option>

                            </optgroup>

                            <optgroup label="Terms">

                                <option value="Term 1">
                                    Term 1
                                </option>

                                <option value="Term 2">
                                    Term 2
                                </option>

                                <option value="Term 3">
                                    Term 3
                                </option>

                            </optgroup>

                        </select>

                    </div>


                    <div class="form-group">

                        <label for="due_date">
                            CAT Deadline
                        </label>

                        <input
                            type="datetime-local"
                            name="due_date"
                            id="due_date"
                        >

                        <div class="help-text">
                            Leave blank if the CAT has no deadline.
                            Time is interpreted using Kenya local time.
                        </div>

                    </div>


                    <div class="form-group full">

                        <label for="cat_document">
                            CAT Document *
                        </label>

                        <input
                            type="file"
                            name="cat_document"
                            id="cat_document"
                            accept=".pdf,.doc,.docx"
                            required
                        >

                        <div class="help-text">
                            Accepted formats: PDF, DOC and DOCX.
                            Maximum file size: 20 MB.
                        </div>

                    </div>

                </div>


                <button
                    type="submit"
                    class="btn btn-primary"
                >
                    Upload Takeaway CAT
                </button>

            </form>

        <?php endif; ?>

    </section>


    <!-- UPLOADED CATS -->

    <section class="panel">

        <h2>My Uploaded Takeaway CATs</h2>

        <p class="panel-description">
            View and manage the CAT assignments you have uploaded.
        </p>


        <?php if (empty($takeawayCats)): ?>

            <div class="empty-state">

                <strong>No Takeaway CATs Uploaded Yet</strong>

                Your uploaded CAT assignments will appear here.

            </div>

        <?php else: ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>#</th>
                            <th>CAT Details</th>
                            <th>Course Unit</th>
                            <th>Academic Period</th>
                            <th>Deadline</th>
                            <th>Status</th>
                            <th>Uploaded</th>
                            <th>Actions</th>

                        </tr>

                    </thead>


                    <tbody>

                    <?php foreach ($takeawayCats as $index => $cat): ?>

                        <tr>

                            <td>
                                <?= $index + 1 ?>
                            </td>


                            <td>

                                <strong>
                                    <?= e($cat['title']) ?>
                                </strong>

                                <div class="help-text">
                                    <?= e($cat['original_name']) ?>
                                </div>

                            </td>


                            <td>

                                <strong>
                                    <?= e($cat['unit_code']) ?>
                                </strong>

                                <div class="help-text">
                                    <?= e($cat['unit_name']) ?>
                                </div>

                            </td>


                            <td>

                                <?= e($cat['academic_year']) ?>

                                <div class="help-text">

                                    <?= e($cat['intake_month'] ?: 'All intakes') ?>

                                    /

                                    <?= e($cat['semester']) ?>

                                </div>

                            </td>


                            <td>

                                <?php if (!empty($cat['due_date'])): ?>

                                    <?= e(date(
                                        'd M Y, h:i A',
                                        strtotime($cat['due_date'])
                                    )) ?>

                                <?php else: ?>

                                    No deadline

                                <?php endif; ?>

                            </td>


                            <td>

                                <span class="status status-<?= e($cat['cat_status']) ?>">

                                    <?= e($cat['cat_status']) ?>

                                </span>

                            </td>


                            <td>

                                <?= e(date(
                                    'd M Y',
                                    strtotime($cat['created_at'])
                                )) ?>

                            </td>


                            <td>

                                <div class="actions">

                                    <?php if ($cat['cat_status'] === 'draft'): ?>

                                        <form method="POST">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="change_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="cat_id"
                                                value="<?= (int)$cat['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="published"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-success"
                                            >
                                                Publish
                                            </button>

                                        </form>


                                    <?php elseif ($cat['cat_status'] === 'published'): ?>

                                        <form method="POST">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="change_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="cat_id"
                                                value="<?= (int)$cat['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="inactive"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-danger"
                                            >
                                                Deactivate
                                            </button>

                                        </form>


                                    <?php elseif ($cat['cat_status'] === 'inactive'): ?>

                                        <form method="POST">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="change_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="cat_id"
                                                value="<?= (int)$cat['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="new_status"
                                                value="published"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-success"
                                            >
                                                Reactivate
                                            </button>

                                        </form>


                                    <?php elseif ($cat['cat_status'] === 'closed'): ?>

                                        <span class="btn btn-muted">
                                            Closed
                                        </span>

                                    <?php endif; ?>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </section>

</main>

</body>
</html>
