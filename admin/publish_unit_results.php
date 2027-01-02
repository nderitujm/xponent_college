
<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// --------------------------------------------------
// CSRF TOKEN
// --------------------------------------------------

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

// --------------------------------------------------
// SAFE OUTPUT
// --------------------------------------------------

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// --------------------------------------------------
// ADMINISTRATOR
// --------------------------------------------------

$adminId = (int)($_SESSION['user_id'] ?? 0);

if ($adminId <= 0) {
    die('Administrator session is invalid. Please log in again.');
}

// --------------------------------------------------
// NOTIFICATIONS
// --------------------------------------------------

$successMessage = '';
$errorMessage = '';

if (isset($_GET['success'])) {

    if ($_GET['success'] === 'published') {
        $successMessage = 'All approved unit results for the selected course have been published successfully.';
    }
}

if (isset($_GET['error'])) {

    if ($_GET['error'] === 'invalid') {
        $errorMessage = 'Invalid request. Please try again.';

    } elseif ($_GET['error'] === 'not_approved') {
        $errorMessage = 'There are no approved unit submissions available for this course.';

    } elseif ($_GET['error'] === 'failed') {
        $errorMessage = 'Unable to publish the course results. Please try again.';
    }
}

// --------------------------------------------------
// PUBLISH ALL APPROVED RESULTS FOR ONE COURSE
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($postedToken) ||
        !hash_equals($csrfToken, $postedToken)
    ) {
        header('Location: publish_unit_results.php?error=invalid');
        exit;
    }

    $courseId = (int)($_POST['course_id'] ?? 0);

    if ($courseId <= 0) {
        header('Location: publish_unit_results.php?error=invalid');
        exit;
    }

    try {

        $pdo->beginTransaction();

        // Lock all approved submissions belonging to this course.

        $checkStmt = $pdo->prepare("
            SELECT
                s.id

            FROM unit_mark_submissions s

            INNER JOIN course_units cu
                ON cu.id = s.unit_id

            WHERE cu.course_id = ?
              AND s.submission_status = 'approved'

            FOR UPDATE
        ");

        $checkStmt->execute([$courseId]);

        $submissionIds = $checkStmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($submissionIds)) {

            $pdo->rollBack();

            header('Location: publish_unit_results.php?error=not_approved');
            exit;
        }

        // Publish every approved submission for this course.

        $placeholders = implode(
            ',',
            array_fill(0, count($submissionIds), '?')
        );

        $publishStmt = $pdo->prepare("
            UPDATE unit_mark_submissions

            SET
                submission_status = 'published',
                published_by = ?,
                published_at = NOW()

            WHERE id IN ($placeholders)
              AND submission_status = 'approved'
        ");

        $parameters = array_merge(
            [$adminId],
            array_map('intval', $submissionIds)
        );

        $publishStmt->execute($parameters);

        $publishedCount = $publishStmt->rowCount();

        if ($publishedCount <= 0) {
            throw new Exception('No approved submissions were published.');
        }

        $pdo->commit();

        header('Location: publish_unit_results.php?success=published');
        exit;

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Course results publishing error: ' .
            $exception->getMessage()
        );

        header('Location: publish_unit_results.php?error=failed');
        exit;
    }
}

// --------------------------------------------------
// DASHBOARD STATISTICS
// --------------------------------------------------

$approvedCount = (int)$pdo->query("
    SELECT COUNT(*)
    FROM unit_mark_submissions
    WHERE submission_status = 'approved'
")->fetchColumn();

$publishedCount = (int)$pdo->query("
    SELECT COUNT(*)
    FROM unit_mark_submissions
    WHERE submission_status = 'published'
")->fetchColumn();

$publishedStudents = (int)$pdo->query("
    SELECT COUNT(*)

    FROM unit_mark_submission_items i

    INNER JOIN unit_mark_submissions s
        ON s.id = i.submission_id

    WHERE s.submission_status = 'published'
")->fetchColumn();

// --------------------------------------------------
// RETRIEVE APPROVED SUBMISSIONS
// --------------------------------------------------

$stmt = $pdo->query("
    SELECT
        s.id,
        s.unit_id,
        s.lecturer_staff_id,
        s.academic_year,
        s.intake_month,
        s.semester,
        s.submission_status,
        s.submitted_at,
        s.reviewed_at,
        s.admin_comments,

        cu.unit_code,
        cu.unit_name,

        c.id AS course_id,
        c.course_name,

        sp.staff_number,

        COALESCE(
            u.full_name,
            sp.staff_number,
            'Unknown Lecturer'
        ) AS lecturer_name,

        (
            SELECT COUNT(*)
            FROM unit_mark_submission_items i
            WHERE i.submission_id = s.id
        ) AS student_count

    FROM unit_mark_submissions s

    INNER JOIN course_units cu
        ON cu.id = s.unit_id

    INNER JOIN courses c
        ON c.id = cu.course_id

    LEFT JOIN staff_profiles sp
        ON sp.id = s.lecturer_staff_id

    LEFT JOIN users u
        ON u.id = sp.user_id

    WHERE s.submission_status = 'approved'

    ORDER BY
        c.course_name ASC,
        s.academic_year DESC,
        s.semester ASC,
        cu.unit_code ASC
");

$approvedSubmissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// GROUP APPROVED SUBMISSIONS BY COURSE
// --------------------------------------------------

$courseGroups = [];

foreach ($approvedSubmissions as $submission) {

    $courseId = (int)$submission['course_id'];

    if (!isset($courseGroups[$courseId])) {

        $courseGroups[$courseId] = [
            'course_id' => $courseId,
            'course_name' => $submission['course_name'],
            'submissions' => [],
            'total_students' => 0
        ];
    }

    $courseGroups[$courseId]['submissions'][] = $submission;

    $courseGroups[$courseId]['total_students'] +=
        (int)$submission['student_count'];
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Publish Unit Results | Xponent Global</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --white: #ffffff;
            --background: #f4f6f9;
            --text: #263445;
            --muted: #778397;
            --border: #e5e9ef;
            --green: #198754;
            --green-light: #e8f5ee;
            --red: #dc3545;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            font-family: Arial, Helvetica, sans-serif;
            color: var(--text);
            line-height: 1.6;
        }

        /* HEADER */

        .page-header {
            background: linear-gradient(
                120deg,
                var(--navy),
                var(--navy-light)
            );

            color: var(--white);
            padding: 25px 5%;
            border-bottom: 5px solid var(--gold);
        }

        .header-inner {
            max-width: 1400px;
            margin: auto;

            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .brand h1 {
            margin: 0 0 5px;
            font-size: 25px;
            letter-spacing: 1px;
        }

        .brand h1 span {
            color: var(--gold-light);
        }

        .brand p {
            margin: 0;
            color: #d5dce6;
            font-size: 13px;
        }

        .header-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .header-btn {
            display: inline-block;
            padding: 10px 17px;
            border-radius: 5px;
            text-decoration: none;
            font-size: 12px;
            font-weight: bold;
            transition: .3s;
        }

        .back-btn {
            background: var(--gold);
            color: var(--navy);
        }

        .back-btn:hover {
            background: var(--white);
        }

        .logout-btn {
            background: transparent;
            color: var(--white);
            border: 1px solid rgba(255,255,255,.5);
        }

        .logout-btn:hover {
            background: var(--white);
            color: var(--navy);
        }

        /* MAIN */

        .container {
            width: 92%;
            max-width: 1400px;
            margin: 35px auto;
        }

        .page-heading {
            margin-bottom: 25px;
            padding-left: 15px;
            border-left: 5px solid var(--gold);
        }

        .page-heading h2 {
            color: var(--navy);
            margin: 0 0 5px;
            font-size: 25px;
        }

        .page-heading p {
            margin: 0;
            color: var(--muted);
            font-size: 14px;
        }

        /* STATISTICS */

        .statistics {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: var(--white);
            padding: 23px;
            border: 1px solid var(--border);
            border-bottom: 4px solid var(--gold);
            border-radius: 8px;
            box-shadow: 0 3px 12px rgba(16,36,58,.05);
        }

        .stat-card h3 {
            margin: 0 0 10px;
            color: var(--muted);
            font-size: 13px;
        }

        .stat-card strong {
            display: block;
            color: var(--navy);
            font-size: 32px;
        }

        .stat-card small {
            color: var(--muted);
            font-size: 12px;
        }

        /* INFORMATION */

        .information-box {
            background: #fffdf7;
            border: 1px solid #ead9a9;
            border-left: 5px solid var(--gold);
            border-radius: 7px;
            padding: 17px 20px;
            margin-bottom: 25px;
            font-size: 13px;
        }

        .information-box strong {
            color: var(--navy);
        }

        /* ALERTS */

        .alert {
            padding: 14px 18px;
            border-radius: 6px;
            margin-bottom: 22px;
            font-size: 13px;
            font-weight: 600;
        }

        .alert-success {
            background: var(--green-light);
            color: #146c43;
            border: 1px solid #badbcc;
        }

        .alert-error {
            background: #fcebed;
            color: #842029;
            border: 1px solid #f5c2c7;
        }

        /* COURSE GROUP */

        .course-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 10px;
            margin-bottom: 25px;
            overflow: hidden;
            box-shadow: 0 3px 12px rgba(16,36,58,.05);
        }

        .course-header {
            background: linear-gradient(
                120deg,
                var(--navy),
                var(--navy-light)
            );

            color: white;
            padding: 22px 25px;

            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .course-header h3 {
            margin: 0 0 5px;
            font-size: 19px;
        }

        .course-header p {
            margin: 0;
            font-size: 12px;
            color: #d5dce6;
        }

        .course-count {
            background: rgba(255,255,255,.12);
            border: 1px solid rgba(255,255,255,.2);
            padding: 8px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
        }

        .course-body {
            padding: 22px;
        }

        .course-summary {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            margin-bottom: 18px;
            color: var(--muted);
            font-size: 12px;
        }

        .course-summary strong {
            color: var(--navy);
        }

        /* TABLE */

        .table-wrap {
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
            font-size: 12px;
        }

        th {
            background: #f4f6f9;
            color: var(--navy);
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: .4px;
            white-space: nowrap;
        }

        tbody tr:nth-child(even) {
            background: #fafbfd;
        }

        tbody tr:hover {
            background: #fffdf7;
        }

        .unit-code {
            font-weight: bold;
            color: var(--navy);
        }

        .unit-name {
            color: var(--muted);
            margin-top: 3px;
            font-size: 11px;
        }

        .approved-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: bold;
        }

        /* COURSE PUBLISH ACTION */

        .publish-section {
            margin-top: 22px;
            padding-top: 20px;
            border-top: 1px solid var(--border);

            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .publish-description {
            font-size: 12px;
            color: var(--muted);
        }

        .publish-description strong {
            color: var(--navy);
        }

        .publish-btn {
            border: none;
            padding: 13px 20px;
            border-radius: 6px;
            background: var(--green);
            color: var(--white);
            font-size: 13px;
            font-weight: bold;
            cursor: pointer;
            transition: .3s;
        }

        .publish-btn:hover {
            background: #146c43;
            transform: translateY(-2px);
        }

        /* EMPTY STATE */

        .empty-state {
            text-align: center;
            padding: 45px 20px;
            color: var(--muted);
            background: white;
            border: 1px solid var(--border);
            border-radius: 9px;
        }

        .empty-state .empty-icon {
            font-size: 40px;
            margin-bottom: 10px;
        }

        .empty-state h3 {
            color: var(--navy);
            margin: 5px 0;
            font-size: 18px;
        }

        .empty-state p {
            font-size: 13px;
            margin: 5px 0;
        }

        /* FOOTER */

        .footer {
            background: var(--white);
            border-top: 1px solid var(--border);
            text-align: center;
            padding: 22px;
            margin-top: 45px;
            color: var(--muted);
            font-size: 12px;
        }

        .footer strong {
            color: var(--navy);
        }

        .footer span {
            color: var(--gold);
        }

        /* RESPONSIVE */

        @media (max-width: 850px) {

            .statistics {
                grid-template-columns: repeat(2, 1fr);
            }

        }

        @media (max-width: 550px) {

            .container {
                width: 94%;
                margin: 25px auto;
            }

            .statistics {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .stat-card {
                padding: 17px;
            }

            .page-heading h2 {
                font-size: 21px;
            }

            .course-body {
                padding: 15px;
            }

            .course-header {
                padding: 18px;
            }

            .brand h1 {
                font-size: 21px;
            }

            .publish-section {
                align-items: stretch;
            }

            .publish-btn {
                width: 100%;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<!-- HEADER -->

<header class="page-header">

    <div class="header-inner">

        <div class="brand">

            <h1>
                <span>XPONENT</span> GLOBAL
            </h1>

            <p>Technical Training College | Results Publishing</p>

        </div>

        <div class="header-actions">

            <a href="dashboard.php" class="header-btn back-btn">
                &larr; Dashboard
            </a>

            <a href="logout.php" class="header-btn logout-btn">
                Logout
            </a>

        </div>

    </div>

</header>

<main class="container">

    <!-- PAGE INTRODUCTION -->

    <div class="page-heading">

        <h2>Publish Unit Results</h2>

        <p>
            Approved unit submissions are grouped by course.
            Publish all approved units for a course using one button.
        </p>

    </div>

    <!-- NOTIFICATIONS -->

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

    <!-- STATISTICS -->

    <div class="statistics">

        <div class="stat-card">

            <h3>Approved Unit Submissions</h3>

            <strong><?= $approvedCount ?></strong>

            <small>Awaiting publication</small>

        </div>

        <div class="stat-card">

            <h3>Published Submissions</h3>

            <strong><?= $publishedCount ?></strong>

            <small>Successfully released submissions</small>

        </div>

        <div class="stat-card">

            <h3>Student Results Published</h3>

            <strong><?= $publishedStudents ?></strong>

            <small>Results belonging to published submissions</small>

        </div>

    </div>

    <!-- INFORMATION -->

    <div class="information-box">

        <strong>Publishing information:</strong>

        Approved unit submissions are grouped according to their course.

        Each course has one publishing button. Clicking that button publishes
        all currently approved unit submissions belonging to that course.

        Already published submissions are not included again.

    </div>

    <!-- COURSE GROUPS -->

    <?php if (!empty($courseGroups)): ?>

        <?php foreach ($courseGroups as $course): ?>

            <section class="course-card">

                <!-- COURSE HEADER -->

                <div class="course-header">

                    <div>

                        <h3>
                            <?= e($course['course_name']) ?>
                        </h3>

                        <p>
                            Approved unit results awaiting publication
                        </p>

                    </div>

                    <div class="course-count">

                        <?= count($course['submissions']) ?>
                        Approved Units

                    </div>

                </div>

                <div class="course-body">

                    <!-- COURSE SUMMARY -->

                    <div class="course-summary">

                        <div>
                            <strong>Approved units:</strong>
                            <?= count($course['submissions']) ?>
                        </div>

                        <div>
                            <strong>Student entries:</strong>
                            <?= (int)$course['total_students'] ?>
                        </div>

                    </div>

                    <!-- UNITS TABLE -->

                    <div class="table-wrap">

                        <table>

                            <thead>

                                <tr>

                                    <th>#</th>

                                    <th>Unit Code</th>

                                    <th>Unit Name</th>

                                    <th>Lecturer</th>

                                    <th>Academic Year</th>

                                    <th>Intake</th>

                                    <th>Semester</th>

                                    <th>Students</th>

                                    <th>Status</th>

                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($course['submissions'] as $index => $submission): ?>

                                    <tr>

                                        <td>
                                            <?= $index + 1 ?>
                                        </td>

                                        <td>
                                            <strong class="unit-code">
                                                <?= e($submission['unit_code']) ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <?= e($submission['unit_name']) ?>
                                        </td>

                                        <td>
                                            <?= e($submission['lecturer_name']) ?>
                                        </td>

                                        <td>
                                            <?= e($submission['academic_year']) ?>
                                        </td>

                                        <td>
                                            <?= e($submission['intake_month'] ?: 'Not specified') ?>
                                        </td>

                                        <td>
                                            <?= e($submission['semester']) ?>
                                        </td>

                                        <td>
                                            <?= (int)$submission['student_count'] ?>
                                        </td>

                                        <td>

                                            <span class="approved-badge">
                                                Approved
                                            </span>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                    <!-- ONE PUBLISH BUTTON FOR THE ENTIRE COURSE -->

                    <div class="publish-section">

                        <div class="publish-description">

                            <strong>
                                <?= e($course['course_name']) ?>
                            </strong>

                            <br>

                            This action will publish all
                            <?= count($course['submissions']) ?>
                            approved unit submissions listed above.

                        </div>

                        <form
                            method="POST"
                            action="publish_unit_results.php"
                            onsubmit="return confirm(
                                'Are you sure you want to publish ALL approved unit results for <?= e($course['course_name']) ?>? Students will be able to view the published results in their portal.'
                            );"
                        >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e($csrfToken) ?>"
                            >

                            <input
                                type="hidden"
                                name="course_id"
                                value="<?= (int)$course['course_id'] ?>"
                            >

                            <button
                                type="submit"
                                class="publish-btn"
                            >
                                Publish All <?= e($course['course_name']) ?> Results
                            </button>

                        </form>

                    </div>

                </div>

            </section>

        <?php endforeach; ?>

    <?php else: ?>

        <div class="empty-state">

            <div class="empty-icon">📭</div>

            <h3>No Approved Results Awaiting Publication</h3>

            <p>
                There are currently no approved unit mark submissions
                waiting to be published.
            </p>

            <p>
                Once lecturers submit their marks and the administrator
                approves them, the courses will appear here.
            </p>

        </div>

    <?php endif; ?>

</main>

<!-- FOOTER -->

<footer class="footer">

    <strong>XPONENT <span>GLOBAL</span></strong>

    Technical Training College

    &copy; <?= date('Y') ?>. All Rights Reserved.

</footer>

</body>
</html>
