```php
<?php

date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/auth.php';

/* =====================================================
   HELPER FUNCTIONS
===================================================== */

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function formatFileSize($bytes)
{
    $bytes = (float)$bytes;

    if ($bytes >= 1024 * 1024) {
        return number_format($bytes / (1024 * 1024), 2) . ' MB';
    }

    return number_format($bytes / 1024, 2) . ' KB';
}

/* =====================================================
   STAFF INFORMATION
===================================================== */

$staffProfileId = (int)($staffUser['staff_profile_id'] ?? 0);

if ($staffProfileId <= 0) {
    http_response_code(403);
    exit('Your staff profile could not be verified.');
}

/* =====================================================
   CSRF PROTECTION
===================================================== */

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

$message = '';
$error = '';

/* =====================================================
   UPLOAD DIRECTORY
===================================================== */

$projectRoot = dirname(__DIR__);

$uploadDirectory = rtrim($projectRoot, '\\/')
    . DIRECTORY_SEPARATOR
    . 'uploads'
    . DIRECTORY_SEPARATOR
    . 'learning_materials'
    . DIRECTORY_SEPARATOR;

$relativeDirectory = 'uploads/learning_materials/';

$maxFileSize = 20 * 1024 * 1024; // 20 MB

$allowedExtensions = [
    'pdf',
    'doc',
    'docx',
    'ppt',
    'pptx'
];

$allowedMimeTypes = [
    'pdf' => [
        'application/pdf'
    ],

    'doc' => [
        'application/msword',
        'application/octet-stream'
    ],

    'docx' => [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/zip',
        'application/octet-stream'
    ],

    'ppt' => [
        'application/vnd.ms-powerpoint',
        'application/octet-stream'
    ],

    'pptx' => [
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/zip',
        'application/octet-stream'
    ]
];

/* =====================================================
   LOAD LECTURER'S ASSIGNED UNITS
===================================================== */

$stmt = $pdo->prepare("
    SELECT
        cu.id,
        cu.unit_code,
        cu.unit_name,
        cu.course_id,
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

$stmt->execute([$staffProfileId]);

$assignedUnits = $stmt->fetchAll(PDO::FETCH_ASSOC);

$assignedUnitIds = array_map(
    'intval',
    array_column($assignedUnits, 'id')
);

/* =====================================================
   HANDLE FORM SUBMISSIONS
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {

        $error = 'Invalid security token. Please refresh the page and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        /* =============================================
           UPLOAD LEARNING MATERIAL
        ============================================= */

        if ($action === 'upload') {

            $unitId = (int)($_POST['unit_id'] ?? 0);

            $title = trim($_POST['title'] ?? '');

            $description = trim($_POST['description'] ?? '');

            $academicYear = trim($_POST['academic_year'] ?? '');

            $intakeMonth = trim($_POST['intake_month'] ?? '');

            $semester = trim($_POST['semester'] ?? '');

            if (!in_array($unitId, $assignedUnitIds, true)) {

                $error = 'You are not authorised to upload materials for that unit.';

            } elseif (
                $title === '' ||
                $academicYear === '' ||
                $semester === ''
            ) {

                $error = 'Please complete all required fields.';

            } elseif (
                strlen($title) > 255 ||
                strlen($academicYear) > 20 ||
                strlen($intakeMonth) > 20 ||
                strlen($semester) > 50
            ) {

                $error = 'One or more fields exceed the permitted length.';

            } elseif (
                !isset($_FILES['material_file']) ||
                $_FILES['material_file']['error'] !== UPLOAD_ERR_OK
            ) {

                $uploadErrorCode = $_FILES['material_file']['error']
                    ?? UPLOAD_ERR_NO_FILE;

                if (
                    $uploadErrorCode === UPLOAD_ERR_INI_SIZE ||
                    $uploadErrorCode === UPLOAD_ERR_FORM_SIZE
                ) {

                    $error = 'The uploaded file exceeds the server upload limit.';

                } elseif ($uploadErrorCode === UPLOAD_ERR_NO_FILE) {

                    $error = 'Please select a file to upload.';

                } else {

                    $error = 'A file upload error occurred. Please try again.';
                }

            } else {

                $file = $_FILES['material_file'];

                if (
                    !is_uploaded_file($file['tmp_name']) ||
                    $file['size'] <= 0 ||
                    $file['size'] > $maxFileSize
                ) {

                    $error = 'The file must be larger than zero and must not exceed 20 MB.';

                } else {

                    $originalName = basename($file['name']);

                    $extension = strtolower(
                        pathinfo($originalName, PATHINFO_EXTENSION)
                    );

                    if (!in_array($extension, $allowedExtensions, true)) {

                        $error = 'Only PDF, DOC, DOCX, PPT and PPTX files are allowed.';

                    } else {

                        /* =====================================
                           VERIFY FILE MIME TYPE
                        ===================================== */

                        $finfo = new finfo(FILEINFO_MIME_TYPE);

                        $mimeType = $finfo->file($file['tmp_name']);

                        if (
                            !$mimeType ||
                            !in_array(
                                $mimeType,
                                $allowedMimeTypes[$extension],
                                true
                            )
                        ) {

                            $error = 'The uploaded file content does not match its file extension.';

                        } else {

                            /* =================================
                               RECONFIRM UNIT ASSIGNMENT
                            ================================= */

                            $check = $pdo->prepare("
                                SELECT COUNT(*)

                                FROM staff_course_unit_assignments scua

                                INNER JOIN course_units cu
                                    ON cu.id = scua.course_unit_id

                                WHERE scua.staff_id = ?
                                  AND scua.course_unit_id = ?
                                  AND scua.assignment_status = 'Active'
                                  AND cu.unit_status = 'Active'
                            ");

                            $check->execute([
                                $staffProfileId,
                                $unitId
                            ]);

                            if ((int)$check->fetchColumn() < 1) {

                                $error = 'Your assignment to this unit is no longer active.';

                            } else {

                                /* =============================
                                   CHECK / CREATE UPLOAD FOLDER
                                ============================= */

                                if (!is_dir($uploadDirectory)) {

                                    $parentDirectory = dirname(
                                        rtrim($uploadDirectory, '\\/')
                                    );

                                    if (!is_dir($parentDirectory)) {

                                        $error = 'The uploads parent directory does not exist: '
                                            . $parentDirectory;

                                    } elseif (
                                        !@mkdir($uploadDirectory, 0755, true) &&
                                        !is_dir($uploadDirectory)
                                    ) {

                                        $error = 'PHP could not create the learning materials folder. '
                                            . 'Checked path: ' . $uploadDirectory;
                                    }
                                }

                                /* =============================
                                   CHECK WRITE PERMISSION
                                ============================= */

                                if (
                                    $error === '' &&
                                    !is_writable($uploadDirectory)
                                ) {

                                    $error = 'PHP cannot write to the learning materials folder. '
                                        . 'Check Windows folder permissions: '
                                        . $uploadDirectory;
                                }

                                /* =============================
                                   SAVE UPLOADED FILE
                                ============================= */

                                if ($error === '') {

                                    try {

                                        $storedName = bin2hex(random_bytes(20))
                                            . '.' . $extension;

                                        $destination = $uploadDirectory . $storedName;

                                        $relativePath = $relativeDirectory . $storedName;

                                        if (!move_uploaded_file(
                                            $file['tmp_name'],
                                            $destination
                                        )) {

                                            $error = 'Unable to save the uploaded file. '
                                                . 'Check folder permissions and PHP upload settings.';

                                        } else {

                                            /* =================
                                               SAVE FILE DETAILS
                                               IN DATABASE
                                            ================= */

                                            try {

                                                $stmt = $pdo->prepare("
                                                    INSERT INTO learning_materials (
                                                        unit_id,
                                                        lecturer_staff_id,
                                                        title,
                                                        description,
                                                        file_name,
                                                        original_name,
                                                        file_path,
                                                        file_type,
                                                        file_size,
                                                        academic_year,
                                                        intake_month,
                                                        semester,
                                                        material_status
                                                    ) VALUES (
                                                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active'
                                                    )
                                                ");

                                                $stmt->execute([
                                                    $unitId,
                                                    $staffProfileId,
                                                    $title,
                                                    $description,
                                                    $storedName,
                                                    $originalName,
                                                    $relativePath,
                                                    $mimeType,
                                                    (int)$file['size'],
                                                    $academicYear,
                                                    $intakeMonth,
                                                    $semester
                                                ]);

                                                $message = 'Learning material uploaded successfully.';

                                            } catch (PDOException $ex) {

                                                if (is_file($destination)) {
                                                    @unlink($destination);
                                                }

                                                error_log(
                                                    'Learning material database error: '
                                                    . $ex->getMessage()
                                                );

                                                $error = 'The file was uploaded but could not be saved to the database. Please try again.';
                                            }
                                        }

                                    } catch (Throwable $ex) {

                                        error_log(
                                            'Learning material upload error: '
                                            . $ex->getMessage()
                                        );

                                        $error = 'An unexpected error occurred while processing the upload.';
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        /* =============================================
           ACTIVATE / DEACTIVATE MATERIAL
        ============================================= */

        elseif ($action === 'change_status') {

            $materialId = (int)($_POST['material_id'] ?? 0);

            $newStatus = $_POST['new_status'] ?? '';

            if (
                $materialId <= 0 ||
                !in_array($newStatus, ['active', 'inactive'], true)
            ) {

                $error = 'Invalid material status request.';

            } else {

                $stmt = $pdo->prepare("
                    UPDATE learning_materials

                    SET material_status = ?

                    WHERE id = ?
                      AND lecturer_staff_id = ?
                ");

                $stmt->execute([
                    $newStatus,
                    $materialId,
                    $staffProfileId
                ]);

                $message = $stmt->rowCount() > 0
                    ? 'Material status updated successfully.'
                    : 'No material was changed. It may already have that status.';
            }

        } else {

            $error = 'Invalid request.';
        }
    }
}

/* =====================================================
   LOAD LECTURER'S LEARNING MATERIALS
===================================================== */

$stmt = $pdo->prepare("
    SELECT
        lm.*,
        cu.unit_code,
        cu.unit_name,
        c.course_name

    FROM learning_materials lm

    INNER JOIN course_units cu
        ON cu.id = lm.unit_id

    INNER JOIN courses c
        ON c.id = cu.course_id

    WHERE lm.lecturer_staff_id = ?

    ORDER BY lm.created_at DESC, lm.id DESC
");

$stmt->execute([$staffProfileId]);

$materials = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =====================================================
   MATERIAL STATISTICS
===================================================== */

$totalMaterials = count($materials);

$activeMaterials = 0;

$inactiveMaterials = 0;

foreach ($materials as $material) {

    if ($material['material_status'] === 'active') {

        $activeMaterials++;

    } else {

        $inactiveMaterials++;
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Learning Materials | XPONENT TECHNICAL TRAINING COLLEGE</title>

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --background: #f4f6f9;
            --border: #e1e6ed;
            --text: #263445;
            --muted: #718096;
            --green: #16834a;
            --red: #c0392b;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 25px;
            background: var(--background);
            color: var(--text);
            font-family: Arial, sans-serif;
        }

        .container {
            max-width: 1250px;
            margin: auto;
        }

        /* =============================================
           PAGE HEADER
        ============================================= */

        .page-header {
            background: linear-gradient(
                120deg,
                var(--navy),
                var(--navy-light)
            );

            color: white;

            padding: 25px;

            border-radius: 12px;

            margin-bottom: 22px;

            border-bottom: 4px solid var(--gold);

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 25px;
        }

        .page-header-content {
            min-width: 0;
        }

        .page-header h1 {
            margin: 0 0 8px;
            font-size: 25px;
        }

        .page-header p {
            margin: 0;
            color: #dbe4ee;
            font-size: 14px;
            line-height: 1.6;
        }

        /* =============================================
           BACK TO DASHBOARD BUTTON - TOP RIGHT
        ============================================= */

        .back-link {
            display: inline-flex;

            align-items: center;

            justify-content: center;

            gap: 9px;

            flex-shrink: 0;

            padding: 12px 17px;

            background: var(--gold);

            color: var(--navy);

            text-decoration: none;

            font-size: 13px;

            font-weight: bold;

            border-radius: 7px;

            white-space: nowrap;

            transition: .25s ease;

            box-shadow: 0 4px 12px rgba(0, 0, 0, .12);
        }

        .back-link:hover {
            background: var(--gold-light);

            color: var(--navy);

            transform: translateY(-2px);

            box-shadow: 0 6px 16px rgba(0, 0, 0, .18);
        }

        /* =============================================
           STATISTICS
        ============================================= */

        .stats {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 22px;
        }

        .stat-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 20px;
        }

        .stat-card p {
            color: var(--muted);
            margin: 0 0 8px;
            font-size: 13px;
            font-weight: bold;
        }

        .stat-card h2 {
            margin: 0;
            color: var(--navy);
            font-size: 27px;
        }

        /* =============================================
           GENERAL CARDS
        ============================================= */

        .card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 23px;
            margin-bottom: 22px;
        }

        .card h2 {
            margin: 0 0 20px;
            color: var(--navy);
            font-size: 19px;
        }

        /* =============================================
           ALERTS
        ============================================= */

        .alert {
            padding: 13px 16px;
            border-radius: 7px;
            margin-bottom: 18px;
            font-size: 14px;
            overflow-wrap: anywhere;
        }

        .success {
            background: #e8f7ee;
            color: #176b3b;
            border: 1px solid #b9e6ca;
        }

        .danger {
            background: #fdecec;
            color: #a52a2a;
            border: 1px solid #f4c5c5;
        }

        /* =============================================
           FORM
        ============================================= */

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 17px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            color: var(--navy);
            font-size: 13px;
            font-weight: bold;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #ccd4df;
            border-radius: 7px;
            font-size: 14px;
            background: white;
            color: var(--text);
        }

        textarea {
            min-height: 95px;
            resize: vertical;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: none;
            border-color: var(--gold);
            box-shadow: 0 0 0 2px rgba(201,154,36,.12);
        }

        .hint {
            color: var(--muted);
            font-size: 12px;
            line-height: 1.5;
        }

        /* =============================================
           BUTTONS
        ============================================= */

        .btn {
            display: inline-block;
            border: 0;
            border-radius: 7px;
            padding: 11px 17px;
            background: var(--navy);
            color: white;
            cursor: pointer;
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
            transition: .2s;
        }

        .btn:hover {
            background: var(--navy-light);
        }

        .btn-gold {
            background: var(--gold);
            color: #172333;
        }

        .btn-gold:hover {
            background: var(--gold-light);
        }

        .btn-small {
            padding: 8px 11px;
            font-size: 12px;
        }

        .btn-red {
            background: #a93226;
        }

        .btn-red:hover {
            background: #84251c;
        }

        .btn-green {
            background: #16834a;
        }

        .btn-green:hover {
            background: #106638;
        }

        /* =============================================
           MATERIALS TABLE
        ============================================= */

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        th,
        td {
            padding: 13px 11px;
            text-align: left;
            border-bottom: 1px solid var(--border);
            font-size: 13px;
            vertical-align: middle;
        }

        th {
            background: #f0f3f7;
            color: var(--navy);
            font-weight: bold;
        }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            text-transform: capitalize;
        }

        .status-active {
            background: #e4f6eb;
            color: #16713e;
        }

        .status-inactive {
            background: #fce9e7;
            color: #a93226;
        }

        .actions {
            display: flex;
            gap: 7px;
            flex-wrap: wrap;
            align-items: center;
        }

        .actions form {
            margin: 0;
        }

        .empty {
            padding: 25px;
            text-align: center;
            color: var(--muted);
        }

        /* =============================================
           RESPONSIVE DESIGN
        ============================================= */

        @media(max-width: 750px) {

            body {
                padding: 13px;
            }

            .page-header {
                padding: 20px;
                gap: 18px;
            }

            .page-header h1 {
                font-size: 21px;
            }

            .page-header p {
                font-size: 13px;
            }

            .back-link {
                padding: 10px 13px;
                font-size: 12px;
            }

            .stats {
                grid-template-columns: 1fr;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            .card {
                padding: 16px;
            }
        }

        @media(max-width: 500px) {

            .page-header {
                flex-direction: column;
                align-items: stretch;
            }

            .back-link {
                align-self: flex-end;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <!-- =============================================
         PAGE HEADER
    ============================================== -->

    <div class="page-header">

        <div class="page-header-content">

            <h1>Learning Materials</h1>

            <p>
                XPONENT TECHNICAL TRAINING COLLEGE |
                Upload and manage unit reading materials.
            </p>

        </div>

        <!-- BACK TO DASHBOARD BUTTON AT THE TOP RIGHT -->

        <a href="dashboard.php" class="back-link">
            <span>&larr;</span>
            Back to Staff Dashboard
        </a>

    </div>

    <!-- =============================================
         SUCCESS MESSAGE
    ============================================== -->

    <?php if ($message): ?>

        <div class="alert success">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- =============================================
         ERROR MESSAGE
    ============================================== -->

    <?php if ($error): ?>

        <div class="alert danger">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- =============================================
         STATISTICS
    ============================================== -->

    <div class="stats">

        <div class="stat-card">

            <p>Total Materials</p>

            <h2><?= $totalMaterials ?></h2>

        </div>

        <div class="stat-card">

            <p>Active Materials</p>

            <h2><?= $activeMaterials ?></h2>

        </div>

        <div class="stat-card">

            <p>Inactive Materials</p>

            <h2><?= $inactiveMaterials ?></h2>

        </div>

    </div>

    <!-- =============================================
         UPLOAD FORM
    ============================================== -->

    <div class="card">

        <h2>Upload New Learning Material</h2>

        <?php if (empty($assignedUnits)): ?>

            <div class="alert danger">

                You currently have no active unit assignments.
                Contact the administrator if this is unexpected.

            </div>

        <?php else: ?>

            <form
                method="POST"
                enctype="multipart/form-data"
                autocomplete="off"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="upload"
                >

                <div class="form-grid">

                    <!-- UNIT -->

                    <div class="form-group full">

                        <label for="unit_id">
                            Select Assigned Unit *
                        </label>

                        <select
                            name="unit_id"
                            id="unit_id"
                            required
                        >

                            <option value="">
                                -- Select Unit --
                            </option>

                            <?php foreach ($assignedUnits as $unit): ?>

                                <option value="<?= (int)$unit['id'] ?>">

                                    <?= e($unit['unit_code']) ?>
                                    - <?= e($unit['unit_name']) ?>
                                    (<?= e($unit['course_name']) ?>)

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <!-- TITLE -->

                    <div class="form-group full">

                        <label for="title">
                            Material Title *
                        </label>

                        <input
                            type="text"
                            name="title"
                            id="title"
                            maxlength="255"
                            placeholder="e.g. Introduction to Database Systems"
                            required
                        >

                    </div>

                    <!-- DESCRIPTION -->

                    <div class="form-group full">

                        <label for="description">
                            Description
                        </label>

                        <textarea
                            name="description"
                            id="description"
                            placeholder="Briefly describe the learning material..."
                        ></textarea>

                    </div>

                    <!-- ACADEMIC YEAR -->

                    <div class="form-group">

                        <label for="academic_year">
                            Academic Year *
                        </label>

                        <input
                            type="text"
                            name="academic_year"
                            id="academic_year"
                            maxlength="20"
                            placeholder="e.g. 2027"
                            value="<?= date('Y') ?>"
                            required
                        >

                    </div>

                    <!-- INTAKE MONTH -->

                    <div class="form-group">

                        <label for="intake_month">
                            Intake Month
                        </label>

                        <select
                            name="intake_month"
                            id="intake_month"
                        >

                            <option value="">
                                All Intakes
                            </option>

                            <?php foreach ([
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
                            ] as $month): ?>

                                <option value="<?= e($month) ?>">
                                    <?= e($month) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <span class="hint">

                            Leave as All Intakes if the material applies
                            to every intake.

                        </span>

                    </div>

                    <!-- SEMESTER -->

                    <div class="form-group">

                        <label for="semester">
                            Semester *
                        </label>

                        <select
                            name="semester"
                            id="semester"
                            required
                        >

                            <option value="">
                                -- Select Semester --
                            </option>

                            <option value="Semester 1">Semester 1</option>
                            <option value="Semester 2">Semester 2</option>
                            <option value="Semester 3">Semester 3</option>

                            <option value="Term 1">Term 1</option>
                            <option value="Term 2">Term 2</option>
                            <option value="Term 3">Term 3</option>

                        </select>

                    </div>

                    <!-- FILE -->

                    <div class="form-group">

                        <label for="material_file">
                            Select File *
                        </label>

                        <input
                            type="file"
                            name="material_file"
                            id="material_file"
                            accept=".pdf,.doc,.docx,.ppt,.pptx"
                            required
                        >

                        <span class="hint">

                            Accepted formats: PDF, DOC, DOCX, PPT and PPTX.
                            Maximum size: 20 MB.

                        </span>

                    </div>

                    <!-- SUBMIT -->

                    <div class="form-group full">

                        <button
                            type="submit"
                            class="btn btn-gold"
                        >

                            Upload Learning Material

                        </button>

                    </div>

                </div>

            </form>

        <?php endif; ?>

    </div>

    <!-- =============================================
         UPLOADED MATERIALS
    ============================================== -->

    <div class="card">

        <h2>My Uploaded Learning Materials</h2>

        <?php if (empty($materials)): ?>

            <div class="empty">

                You have not uploaded any learning materials yet.

            </div>

        <?php else: ?>

            <div class="table-wrap">

                <table>

                    <thead>

                        <tr>
                            <th>#</th>
                            <th>Material</th>
                            <th>Unit</th>
                            <th>Academic Period</th>
                            <th>File</th>
                            <th>Uploaded</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($materials as $index => $material): ?>

                            <tr>

                                <td>
                                    <?= $index + 1 ?>
                                </td>

                                <td>

                                    <strong>
                                        <?= e($material['title']) ?>
                                    </strong>

                                    <?php if (!empty($material['description'])): ?>

                                        <br>

                                        <span class="hint">
                                            <?= e($material['description']) ?>
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <strong>
                                        <?= e($material['unit_code']) ?>
                                    </strong>

                                    <br>

                                    <?= e($material['unit_name']) ?>

                                </td>

                                <td>

                                    <?= e($material['academic_year']) ?>

                                    <br>

                                    <?= e(
                                        $material['intake_month'] ?: 'All Intakes'
                                    ) ?>

                                    <br>

                                    <?= e($material['semester']) ?>

                                </td>

                                <td>

                                    <?= e(strtoupper(
                                        pathinfo(
                                            $material['original_name'],
                                            PATHINFO_EXTENSION
                                        )
                                    )) ?>

                                    <br>

                                    <span class="hint">

                                        <?= e(formatFileSize($material['file_size'])) ?>

                                    </span>

                                </td>

                                <td>

                                    <?php
                                    $uploadedTimestamp = strtotime(
                                        $material['created_at']
                                    );
                                    ?>

                                    <?= $uploadedTimestamp
                                        ? e(date('d M Y', $uploadedTimestamp))
                                        : 'N/A'
                                    ?>

                                </td>

                                <td>

                                    <span class="status status-<?= e($material['material_status']) ?>">

                                        <?= e($material['material_status']) ?>

                                    </span>

                                </td>

                                <td>

                                    <div class="actions">

                                        <a
                                            class="btn btn-small"
                                            href="download_learning_material.php?id=<?= (int)$material['id'] ?>"
                                        >
                                            Download
                                        </a>

                                        <form
                                            method="POST"
                                            onsubmit="return confirm('Are you sure you want to change this material status?');"
                                        >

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
                                                name="material_id"
                                                value="<?= (int)$material['id'] ?>"
                                            >

                                            <?php if ($material['material_status'] === 'active'): ?>

                                                <input
                                                    type="hidden"
                                                    name="new_status"
                                                    value="inactive"
                                                >

                                                <button
                                                    type="submit"
                                                    class="btn btn-small btn-red"
                                                >
                                                    Deactivate
                                                </button>

                                            <?php else: ?>

                                                <input
                                                    type="hidden"
                                                    name="new_status"
                                                    value="active"
                                                >

                                                <button
                                                    type="submit"
                                                    class="btn btn-small btn-green"
                                                >
                                                    Activate
                                                </button>

                                            <?php endif; ?>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </div>

</div>

</body>
</html>
```