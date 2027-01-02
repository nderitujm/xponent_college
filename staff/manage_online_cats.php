
<?php

require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$staffProfileId = (int)$staffUser['staff_profile_id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

$message = '';
$error = '';

/*
|--------------------------------------------------------------------------
| Handle CAT management actions
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        empty($_POST['csrf_token']) ||
        !hash_equals($csrfToken, $_POST['csrf_token'])
    ) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } else {

        $catId = filter_input(INPUT_POST, 'cat_id', FILTER_VALIDATE_INT);
        $action = $_POST['action'] ?? '';

        if (!$catId || $catId < 1) {

            $error = 'Invalid CAT selected.';

        } else {

            try {

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    SELECT
                        oc.id,
                        oc.title,
                        oc.cat_status,
                        oc.total_marks,
                        oc.unit_id
                    FROM online_cats oc
                    WHERE oc.id = ?
                      AND oc.lecturer_staff_id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute([$catId, $staffProfileId]);

                $cat = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$cat) {

                    throw new Exception('The selected CAT was not found or you are not authorised to manage it.');

                } elseif ($action === 'publish') {

                    if ($cat['cat_status'] !== 'draft') {
                        throw new Exception('Only draft CATs can be published.');
                    }

                    $stmt = $pdo->prepare("
                        SELECT
                            COUNT(*) AS question_count,
                            COALESCE(SUM(marks), 0) AS calculated_marks,
                            SUM(
                                CASE
                                    WHEN marks <= 0 THEN 1
                                    ELSE 0
                                END
                            ) AS invalid_marks
                        FROM online_cat_questions
                        WHERE online_cat_id = ?
                    ");

                    $stmt->execute([$catId]);
                    $questionSummary = $stmt->fetch(PDO::FETCH_ASSOC);

                    $questionCount = (int)$questionSummary['question_count'];
                    $calculatedMarks = (float)$questionSummary['calculated_marks'];
                    $invalidMarks = (int)($questionSummary['invalid_marks'] ?? 0);

                    if ($questionCount < 1) {
                        throw new Exception('This CAT has no questions. Add questions before publishing.');
                    }

                    if ($invalidMarks > 0) {
                        throw new Exception('Some questions have invalid marks. Correct them before publishing.');
                    }

                    if ($calculatedMarks <= 0) {
                        throw new Exception('The CAT total marks must be greater than zero.');
                    }

                    $stmt = $pdo->prepare("
                        SELECT
                            q.id,
                            q.question_type,
                            COUNT(o.id) AS option_count,
                            COALESCE(SUM(o.is_correct = 1), 0) AS correct_count
                        FROM online_cat_questions q
                        LEFT JOIN online_cat_question_options o
                            ON o.question_id = q.id
                        WHERE q.online_cat_id = ?
                        GROUP BY q.id, q.question_type
                    ");

                    $stmt->execute([$catId]);

                    $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    foreach ($questions as $question) {

                        $optionCount = (int)$question['option_count'];
                        $correctCount = (int)$question['correct_count'];

                        if ($optionCount < 2 || $optionCount > 6) {
                            throw new Exception('One or more questions have an invalid number of answer options.');
                        }

                        if ($correctCount !== 1) {
                            throw new Exception('Every question must have exactly one correct answer.');
                        }
                    }

                    $stmt = $pdo->prepare("
                        UPDATE online_cats
                        SET
                            total_marks = ?,
                            cat_status = 'published',
                            updated_at = NOW()
                        WHERE id = ?
                          AND lecturer_staff_id = ?
                          AND cat_status = 'draft'
                    ");

                    $stmt->execute([
                        $calculatedMarks,
                        $catId,
                        $staffProfileId
                    ]);

                    if ($stmt->rowCount() !== 1) {
                        throw new Exception('The CAT could not be published. Please refresh and try again.');
                    }

                    $pdo->commit();

                    $message = 'CAT published successfully. Eligible students can now see it in their portal.';

                } elseif ($action === 'close') {

                    if ($cat['cat_status'] !== 'published') {
                        throw new Exception('Only published CATs can be closed.');
                    }

                    $stmt = $pdo->prepare("
                        UPDATE online_cats
                        SET
                            cat_status = 'closed',
                            updated_at = NOW()
                        WHERE id = ?
                          AND lecturer_staff_id = ?
                          AND cat_status = 'published'
                    ");

                    $stmt->execute([$catId, $staffProfileId]);

                    if ($stmt->rowCount() !== 1) {
                        throw new Exception('The CAT could not be closed.');
                    }

                    $pdo->commit();

                    $message = 'CAT closed successfully.';

                } else {

                    throw new Exception('Invalid management action.');

                }

            } catch (Exception $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = $exception->getMessage();

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log('Online CAT management error: ' . $exception->getMessage());

                $error = 'An unexpected error occurred while managing the CAT. Please try again.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Dashboard statistics
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_cats,
        SUM(cat_status = 'draft') AS draft_cats,
        SUM(cat_status = 'published') AS published_cats,
        SUM(cat_status = 'closed') AS closed_cats
    FROM online_cats
    WHERE lecturer_staff_id = ?
");

$stmt->execute([$staffProfileId]);

$statistics = $stmt->fetch(PDO::FETCH_ASSOC);

$totalCats = (int)($statistics['total_cats'] ?? 0);
$draftCats = (int)($statistics['draft_cats'] ?? 0);
$publishedCats = (int)($statistics['published_cats'] ?? 0);
$closedCats = (int)($statistics['closed_cats'] ?? 0);

/*
|--------------------------------------------------------------------------
| Retrieve lecturer's CATs
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        oc.id,
        oc.unit_id,
        oc.cat_number,
        oc.title,
        oc.instructions,
        oc.academic_year,
        oc.intake_month,
        oc.semester,
        oc.total_marks,
        oc.duration_minutes,
        oc.available_from,
        oc.available_until,
        oc.cat_status,
        oc.created_at,

        cu.unit_code,
        cu.unit_name,

        c.course_name,

        (
            SELECT COUNT(*)
            FROM online_cat_questions q
            WHERE q.online_cat_id = oc.id
        ) AS question_count,

        (
            SELECT COUNT(*)
            FROM online_cat_attempts a
            WHERE a.online_cat_id = oc.id
        ) AS attempt_count,

        (
            SELECT COUNT(*)
            FROM online_cat_attempts a
            WHERE a.online_cat_id = oc.id
              AND a.attempt_status IN ('submitted', 'marked')
        ) AS submitted_count

    FROM online_cats oc

    INNER JOIN course_units cu
        ON cu.id = oc.unit_id

    INNER JOIN courses c
        ON c.id = cu.course_id

    WHERE oc.lecturer_staff_id = ?

    ORDER BY
        oc.created_at DESC,
        oc.id DESC
");

$stmt->execute([$staffProfileId]);

$cats = $stmt->fetchAll(PDO::FETCH_ASSOC);

function catStatusClass($status)
{
    switch ($status) {
        case 'published':
            return 'published';

        case 'closed':
            return 'closed';

        default:
            return 'draft';
    }
}

function formatDateTime($date)
{
    if (empty($date)) {
        return 'Not set';
    }

    return date('d M Y, h:i A', strtotime($date));
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manage Online CATs | XPONENT TECHNICAL TRAINING COLLEGE</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
    >

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: #f4f6fa;
            color: #263445;
            min-height: 100vh;
        }

        .page-wrapper {
            width: 100%;
            max-width: 1450px;
            margin: auto;
            padding: 30px;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 25px;
            flex-wrap: wrap;
        }

        .page-header h1 {
            color: #10243a;
            font-size: 25px;
            font-weight: 800;
            margin-bottom: 8px;
        }

        .page-header p {
            color: #718096;
            font-size: 13px;
            line-height: 1.6;
        }

        .header-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .btn {
            border: none;
            border-radius: 8px;
            padding: 11px 16px;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            cursor: pointer;
            transition: 0.2s;
        }

        .btn-primary {
            background: #10243a;
            color: white;
        }

        .btn-primary:hover {
            background: #1b3b5c;
        }

        .btn-gold {
            background: #c99a24;
            color: #10243a;
        }

        .btn-gold:hover {
            background: #e1b94f;
        }

        .btn-secondary {
            background: #e9edf3;
            color: #34445a;
        }

        .btn-secondary:hover {
            background: #dce3ec;
        }

        .btn-small {
            padding: 8px 11px;
            font-size: 11px;
        }

        .statistics {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 17px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            padding: 21px;
            border-radius: 12px;
            box-shadow: 0 3px 15px rgba(16, 36, 58, 0.04);
            border: 1px solid #edf0f4;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .stat-icon {
            width: 45px;
            height: 45px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }

        .stat-icon.total {
            background: #e8eef5;
            color: #10243a;
        }

        .stat-icon.draft {
            background: #fff4d9;
            color: #a4770b;
        }

        .stat-icon.published {
            background: #e4f5eb;
            color: #16834c;
        }

        .stat-icon.closed {
            background: #fce9e9;
            color: #b63838;
        }

        .stat-card h3 {
            font-size: 23px;
            font-weight: 800;
            color: #10243a;
            margin-bottom: 4px;
        }

        .stat-card p {
            font-size: 11px;
            color: #8792a1;
            font-weight: 600;
        }

        .alert {
            padding: 14px 17px;
            border-radius: 9px;
            margin-bottom: 20px;
            font-size: 13px;
            display: flex;
            align-items: flex-start;
            gap: 10px;
            line-height: 1.6;
        }

        .alert-success {
            background: #e8f7ee;
            color: #176b3b;
            border: 1px solid #c9ebd5;
        }

        .alert-error {
            background: #fff0f0;
            color: #a72c2c;
            border: 1px solid #f4d0d0;
        }

        .content-card {
            background: white;
            border-radius: 13px;
            border: 1px solid #edf0f4;
            box-shadow: 0 3px 15px rgba(16, 36, 58, 0.04);
            overflow: hidden;
        }

        .card-header {
            padding: 20px 23px;
            border-bottom: 1px solid #edf0f4;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
        }

        .card-header h2 {
            color: #10243a;
            font-size: 15px;
            font-weight: 800;
        }

        .card-header p {
            color: #8993a1;
            font-size: 11px;
            margin-top: 5px;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1050px;
        }

        th {
            background: #f8fafc;
            color: #718096;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 800;
            text-align: left;
            padding: 15px 17px;
            border-bottom: 1px solid #edf0f4;
        }

        td {
            padding: 16px 17px;
            border-bottom: 1px solid #f0f2f5;
            font-size: 11px;
            vertical-align: middle;
        }

        tbody tr:hover {
            background: #fbfcfe;
        }

        .cat-title {
            color: #10243a;
            font-size: 12px;
            font-weight: 800;
            margin-bottom: 5px;
        }

        .cat-subtitle {
            color: #8993a1;
            font-size: 10px;
            line-height: 1.5;
        }

        .unit-code {
            display: inline-block;
            background: #edf2f8;
            color: #173b60;
            padding: 5px 8px;
            border-radius: 5px;
            font-weight: 800;
            font-size: 10px;
            margin-bottom: 5px;
        }

        .status {
            display: inline-flex;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .status.draft {
            background: #fff3d5;
            color: #946500;
        }

        .status.published {
            background: #e4f5eb;
            color: #187b48;
        }

        .status.closed {
            background: #fce9e9;
            color: #b63838;
        }

        .number-value {
            font-size: 12px;
            font-weight: 800;
            color: #10243a;
        }

        .muted {
            color: #8993a1;
            font-size: 10px;
            margin-top: 4px;
        }

        .action-buttons {
            display: flex;
            gap: 7px;
            align-items: center;
            flex-wrap: wrap;
        }

        .action-form {
            display: inline;
            margin: 0;
        }

        .empty-state {
            padding: 65px 20px;
            text-align: center;
        }

        .empty-state i {
            font-size: 38px;
            color: #c6ced9;
            margin-bottom: 15px;
        }

        .empty-state h3 {
            color: #10243a;
            font-size: 15px;
            margin-bottom: 8px;
        }

        .empty-state p {
            color: #8993a1;
            font-size: 12px;
            margin-bottom: 18px;
            line-height: 1.6;
        }

        .bottom-note {
            margin-top: 20px;
            background: #fff9e9;
            border: 1px solid #f0e2bb;
            border-radius: 9px;
            padding: 14px 17px;
            color: #725716;
            font-size: 11px;
            line-height: 1.7;
        }

        @media (max-width: 900px) {
            .statistics {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 600px) {

            .page-wrapper {
                padding: 17px;
            }

            .page-header h1 {
                font-size: 21px;
            }

            .statistics {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .stat-card {
                padding: 13px;
                gap: 9px;
            }

            .stat-icon {
                width: 35px;
                height: 35px;
                font-size: 14px;
            }

            .stat-card h3 {
                font-size: 19px;
            }

            .stat-card p {
                font-size: 9px;
            }

            .header-actions {
                width: 100%;
            }

            .header-actions .btn {
                flex: 1;
            }
        }

    </style>

</head>

<body>

<?php
$preloaderPath = __DIR__ . '/../includes/preloader.php';

if (file_exists($preloaderPath)) {
    require_once $preloaderPath;
}
?>

<div class="page-wrapper">

    <div class="page-header">

        <div>

            <h1>
                <i class="fas fa-clipboard-list"></i>
                Manage Online CATs
            </h1>

            <p>
                Manage, publish and close the online CATs you have created
                for your assigned course units.
            </p>

        </div>

        <div class="header-actions">

            <a href="/xponent_college/staff/dashboard.php" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i>
                Dashboard
            </a>

            <!-- Direct link to the CAT creation page -->
            <a href="/xponent_college/staff/create_online_cat.php" class="btn btn-gold">
                <i class="fas fa-plus"></i>
                Create Online CAT
            </a>

            <a href="/xponent_college/staff/online_cat_submissions.php" class="btn btn-primary">
                <i class="fas fa-file-alt"></i>
                Submissions
            </a>

        </div>

    </div>

    <?php if ($message): ?>

        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            <div><?= e($message) ?></div>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="alert alert-error">
            <i class="fas fa-exclamation-circle"></i>
            <div><?= e($error) ?></div>
        </div>

    <?php endif; ?>

    <div class="statistics">

        <div class="stat-card">
            <div class="stat-icon total">
                <i class="fas fa-clipboard-list"></i>
            </div>
            <div>
                <h3><?= $totalCats ?></h3>
                <p>Total CATs</p>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon draft">
                <i class="fas fa-edit"></i>
            </div>
            <div>
                <h3><?= $draftCats ?></h3>
                <p>Draft CATs</p>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon published">
                <i class="fas fa-check-circle"></i>
            </div>
            <div>
                <h3><?= $publishedCats ?></h3>
                <p>Published CATs</p>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon closed">
                <i class="fas fa-lock"></i>
            </div>
            <div>
                <h3><?= $closedCats ?></h3>
                <p>Closed CATs</p>
            </div>
        </div>

    </div>

    <div class="content-card">

        <div class="card-header">

            <div>
                <h2>
                    <i class="fas fa-list"></i>
                    My Online CATs
                </h2>

                <p>
                    Only CATs created under your lecturer account are displayed.
                </p>
            </div>

            <span class="muted">
                <?= $totalCats ?> CAT(s) found
            </span>

        </div>

        <?php if (empty($cats)): ?>

            <div class="empty-state">

                <i class="fas fa-file-circle-question"></i>

                <h3>No Online CATs Created Yet</h3>

                <p>
                    You have not created any online CATs.
                    Create your first CAT to get started.
                </p>

                <!-- Direct link to the CAT creation page -->
                <a href="/xponent_college/staff/create_online_cat.php" class="btn btn-gold">
                    <i class="fas fa-plus"></i>
                    Create Your First CAT
                </a>

            </div>

        <?php else: ?>

            <div class="table-wrapper">

                <table>

                    <thead>
                        <tr>
                            <th>CAT Details</th>
                            <th>Course Unit</th>
                            <th>Academic Period</th>
                            <th>Assessment</th>
                            <th>Student Attempts</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($cats as $cat): ?>

                        <tr>

                            <td>

                                <div class="cat-title">
                                    CAT <?= (int)$cat['cat_number'] ?>:
                                    <?= e($cat['title']) ?>
                                </div>

                                <div class="cat-subtitle">
                                    Created:
                                    <?= e(formatDateTime($cat['created_at'])) ?>
                                </div>

                            </td>

                            <td>

                                <span class="unit-code">
                                    <?= e($cat['unit_code']) ?>
                                </span>

                                <div class="cat-subtitle">
                                    <?= e($cat['unit_name']) ?>
                                </div>

                                <div class="cat-subtitle">
                                    <?= e($cat['course_name']) ?>
                                </div>

                            </td>

                            <td>

                                <div class="cat-title">
                                    <?= e($cat['academic_year']) ?>
                                </div>

                                <div class="cat-subtitle">
                                    <?= e($cat['intake_month']) ?>
                                </div>

                                <div class="cat-subtitle">
                                    <?= e($cat['semester']) ?>
                                </div>

                            </td>

                            <td>

                                <div class="number-value">
                                    <?= number_format((float)$cat['total_marks'], 2) ?>
                                    Marks
                                </div>

                                <div class="muted">
                                    <?= (int)$cat['question_count'] ?> Questions
                                </div>

                                <div class="muted">
                                    <?= $cat['duration_minutes'] !== null
                                        ? (int)$cat['duration_minutes'] . ' Minutes'
                                        : 'No time limit'
                                    ?>
                                </div>

                            </td>

                            <td>

                                <div class="number-value">
                                    <?= (int)$cat['attempt_count'] ?>
                                    Attempts
                                </div>

                                <div class="muted">
                                    <?= (int)$cat['submitted_count'] ?>
                                    Submitted
                                </div>

                            </td>

                            <td>

                                <span class="status <?= e(catStatusClass($cat['cat_status'])) ?>">
                                    <?= e($cat['cat_status']) ?>
                                </span>

                            </td>

                            <td>

                                <div class="action-buttons">

                                    <?php if ($cat['cat_status'] === 'draft'): ?>

                                        <form
                                            method="POST"
                                            class="action-form"
                                            onsubmit="return confirm('Are you sure you want to publish this CAT? Eligible students will be able to see it.');"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="cat_id"
                                                value="<?= (int)$cat['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="publish"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-gold btn-small"
                                            >
                                                <i class="fas fa-upload"></i>
                                                Publish
                                            </button>

                                        </form>

                                    <?php elseif ($cat['cat_status'] === 'published'): ?>

                                        <form
                                            method="POST"
                                            class="action-form"
                                            onsubmit="return confirm('Are you sure you want to close this CAT? Students will no longer be able to start it.');"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="cat_id"
                                                value="<?= (int)$cat['id'] ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="close"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-secondary btn-small"
                                            >
                                                <i class="fas fa-lock"></i>
                                                Close CAT
                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <span class="muted">
                                            Closed
                                        </span>

                                    <?php endif; ?>

                                    <a
                                        href="/xponent_college/staff/online_cat_submissions.php"
                                        class="btn btn-primary btn-small"
                                    >
                                        <i class="fas fa-users"></i>
                                        Submissions
                                    </a>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </div>

    <div class="bottom-note">

        <strong>
            <i class="fas fa-info-circle"></i>
            Important:
        </strong>

        Publishing makes a CAT visible to eligible students whose active
        enrolment matches its course unit and academic period. Closing a CAT
        prevents students from starting it, but does not delete existing
        student attempts or submissions.

    </div>

</div>

</body>
</html>
