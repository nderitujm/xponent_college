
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

// --------------------------------------------------
// CSRF PROTECTION
// --------------------------------------------------

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

$message = '';
$messageType = 'success';

// --------------------------------------------------
// HANDLE ADMIN APPROVAL OR RETURN
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        if (
            empty($_POST['csrf_token']) ||
            !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
        ) {
            throw new Exception('Invalid security token. Please refresh the page.');
        }

        $submissionId = (int)($_POST['submission_id'] ?? 0);
        $action = $_POST['action'] ?? '';
        $comments = trim($_POST['admin_comments'] ?? '');

        if ($submissionId <= 0) {
            throw new Exception('Invalid submission selected.');
        }

        if (!in_array($action, ['approve', 'return'], true)) {
            throw new Exception('Invalid action selected.');
        }

        if ($action === 'return' && $comments === '') {
            throw new Exception(
                'Please provide comments explaining why the marks are being returned.'
            );
        }

        $adminId = (int)($_SESSION['user_id'] ?? 0);

        if ($adminId <= 0) {
            throw new Exception('Administrator session could not be verified.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT id, submission_status
            FROM unit_mark_submissions
            WHERE id = ?
            FOR UPDATE
        ");

        $stmt->execute([$submissionId]);

        $submission = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$submission) {
            throw new Exception('Marks submission was not found.');
        }

        if ($submission['submission_status'] !== 'submitted') {
            throw new Exception('Only submitted marks can be reviewed.');
        }

        // APPROVE MARKS

        if ($action === 'approve') {

            $stmt = $pdo->prepare("
                UPDATE unit_mark_submissions
                SET
                    submission_status = 'approved',
                    reviewed_by = ?,
                    reviewed_at = NOW(),
                    admin_comments = ?
                WHERE id = ?
                  AND submission_status = 'submitted'
            ");

            $stmt->execute([
                $adminId,
                $comments !== '' ? $comments : null,
                $submissionId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new Exception('The submission could not be approved.');
            }

            $pdo->commit();

            header('Location: approve_unit_marks.php?success=approved');
            exit;

        }

        // RETURN MARKS TO LECTURER

        if ($action === 'return') {

            $stmt = $pdo->prepare("
                UPDATE unit_mark_submissions
                SET
                    submission_status = 'returned',
                    reviewed_by = ?,
                    reviewed_at = NOW(),
                    admin_comments = ?
                WHERE id = ?
                  AND submission_status = 'submitted'
            ");

            $stmt->execute([
                $adminId,
                $comments,
                $submissionId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new Exception('The submission could not be returned.');
            }

            $pdo->commit();

            header('Location: approve_unit_marks.php?success=returned');
            exit;
        }

    } catch (Throwable $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $ex->getMessage();
        $messageType = 'error';
    }
}

// --------------------------------------------------
// SUCCESS MESSAGES
// --------------------------------------------------

if (isset($_GET['success'])) {

    if ($_GET['success'] === 'approved') {

        $message = 'Marks have been approved successfully. They are not yet published to students.';

    } elseif ($_GET['success'] === 'returned') {

        $message = 'Marks have been returned to the lecturer successfully.';

    }
}

// --------------------------------------------------
// LOAD SUBMISSION COUNTS
// --------------------------------------------------

$totalSubmitted = (int)$pdo->query("
    SELECT COUNT(*)
    FROM unit_mark_submissions
    WHERE submission_status = 'submitted'
")->fetchColumn();

$totalApproved = (int)$pdo->query("
    SELECT COUNT(*)
    FROM unit_mark_submissions
    WHERE submission_status = 'approved'
")->fetchColumn();

$totalPublished = (int)$pdo->query("
    SELECT COUNT(*)
    FROM unit_mark_submissions
    WHERE submission_status = 'published'
")->fetchColumn();

$totalReturned = (int)$pdo->query("
    SELECT COUNT(*)
    FROM unit_mark_submissions
    WHERE submission_status = 'returned'
")->fetchColumn();

// --------------------------------------------------
// LOAD SUBMISSION LIST
// --------------------------------------------------

$stmt = $pdo->query("
    SELECT
        ums.id,
        ums.academic_year,
        ums.intake_month,
        ums.semester,
        ums.submission_status,
        ums.submitted_at,
        ums.reviewed_at,

        cu.unit_code,
        cu.unit_name,

        c.course_name,

        COALESCE(u.full_name, sp.staff_number, 'Unknown Lecturer')
            AS lecturer_name,

        (
            SELECT COUNT(*)
            FROM unit_mark_submission_items umi
            WHERE umi.submission_id = ums.id
        ) AS student_count

    FROM unit_mark_submissions ums

    INNER JOIN course_units cu
        ON cu.id = ums.unit_id

    INNER JOIN courses c
        ON c.id = cu.course_id

    LEFT JOIN staff_profiles sp
        ON sp.id = ums.lecturer_staff_id

    LEFT JOIN users u
        ON u.id = sp.user_id

    ORDER BY
        FIELD(
            ums.submission_status,
            'submitted',
            'returned',
            'approved',
            'published',
            'draft'
        ),
        ums.submitted_at DESC,
        ums.created_at DESC
");

$submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --------------------------------------------------
// LOAD SELECTED SUBMISSION DETAILS
// --------------------------------------------------

$selectedSubmission = null;
$students = [];
$catCount = 0;

$viewId = (int)($_GET['view'] ?? 0);

if ($viewId > 0) {

    $stmt = $pdo->prepare("
        SELECT
            ums.*,

            cu.unit_code,
            cu.unit_name,

            c.course_name,

            COALESCE(u.full_name, sp.staff_number, 'Unknown Lecturer')
                AS lecturer_name

        FROM unit_mark_submissions ums

        INNER JOIN course_units cu
            ON cu.id = ums.unit_id

        INNER JOIN courses c
            ON c.id = cu.course_id

        LEFT JOIN staff_profiles sp
            ON sp.id = ums.lecturer_staff_id

        LEFT JOIN users u
            ON u.id = sp.user_id

        WHERE ums.id = ?
        LIMIT 1
    ");

    $stmt->execute([$viewId]);

    $selectedSubmission = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($selectedSubmission) {

        // LOAD STUDENT MARKS

        $stmt = $pdo->prepare("
            SELECT
                umi.id AS item_id,
                umi.final_marks,
                umi.cat_average,
                umi.overall_marks,
                umi.grade,
                umi.remarks,

                e.id AS enrolment_id,

                sp.admission_number,

                u.full_name

            FROM unit_mark_submission_items umi

            INNER JOIN enrolments e
                ON e.id = umi.enrolment_id

            INNER JOIN student_profiles sp
                ON sp.id = e.student_id

            INNER JOIN users u
                ON u.id = sp.user_id

            WHERE umi.submission_id = ?

            ORDER BY u.full_name
        ");

        $stmt->execute([$viewId]);

        $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // LOAD CAT MARKS

        $catStmt = $pdo->prepare("
            SELECT
                cat_number,
                marks_obtained,
                max_marks

            FROM unit_mark_cat_scores

            WHERE submission_item_id = ?

            ORDER BY cat_number
        ");

        foreach ($students as &$student) {

            $catStmt->execute([$student['item_id']]);

            $student['cats'] = $catStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($student['cats'] as $cat) {

                $catCount = max(
                    $catCount,
                    (int)$cat['cat_number']
                );

            }
        }

        unset($student);
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Approve Unit Marks | Xponent Global</title>

    <style>

        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --background: #f4f6f9;
            --white: #ffffff;
            --text: #263445;
            --muted: #718096;
            --border: #e2e8f0;
            --green: #16804a;
            --red: #c0392b;
            --orange: #c47b13;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: Arial, sans-serif;
            background: var(--background);
            color: var(--text);
        }

        .main-content {
            padding: 30px;
            max-width: 1500px;
            margin: auto;
        }

        .page-header {
            background: linear-gradient(
                135deg,
                var(--navy),
                var(--navy-light)
            );

            color: white;
            padding: 28px;
            border-radius: 12px;
            margin-bottom: 25px;

            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 20px;
        }

        .header-text {
            flex: 1;
        }

        .page-header h1 {
            font-size: 25px;
            margin-bottom: 8px;
        }

        .page-header p {
            color: #dce5ef;
            font-size: 14px;
        }

        /* DASHBOARD BUTTON */

        .header-actions {
            display: flex;
            justify-content: flex-end;
            align-items: flex-start;
        }

        .top-back-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;

            background: var(--gold);
            color: var(--navy);

            padding: 11px 20px;
            border-radius: 7px;

            text-decoration: none;
            font-size: 13px;
            font-weight: bold;

            border: 1px solid var(--gold-light);

            white-space: nowrap;

            transition: all 0.2s ease;
        }

        .top-back-btn:hover {
            background: var(--gold-light);
            transform: translateY(-2px);
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            padding: 22px;
            border-radius: 10px;
            border: 1px solid var(--border);
            border-left: 4px solid var(--gold);
        }

        .stat-card h3 {
            font-size: 13px;
            color: var(--muted);
            margin-bottom: 10px;
        }

        .stat-card strong {
            font-size: 27px;
            color: var(--navy);
        }

        .panel {
            background: white;
            border-radius: 12px;
            padding: 24px;
            border: 1px solid var(--border);
            margin-bottom: 25px;
        }

        .panel h2 {
            font-size: 19px;
            color: var(--navy);
            margin-bottom: 18px;
        }

        .message {
            padding: 14px 17px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .message.success {
            background: #e6f6ed;
            color: #17653c;
        }

        .message.error {
            background: #fdecea;
            color: #a52a20;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        th, td {
            padding: 13px 12px;
            text-align: left;
            border-bottom: 1px solid var(--border);
            font-size: 13px;
        }

        th {
            background: #f4f6f9;
            color: var(--navy);
            font-weight: 700;
        }

        tr:hover td {
            background: #fafbfd;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
        }

        .status-submitted {
            background: #fff2d6;
            color: #936000;
        }

        .status-approved {
            background: #e0f2e9;
            color: #17653c;
        }

        .status-published {
            background: #dceafe;
            color: #2454a6;
        }

        .status-returned {
            background: #fde8e7;
            color: #a52a20;
        }

        .status-draft {
            background: #edf0f4;
            color: #526173;
        }

        .btn {
            display: inline-block;
            padding: 9px 15px;
            border: none;
            border-radius: 6px;
            text-decoration: none;
            font-size: 12px;
            font-weight: bold;
            cursor: pointer;
        }

        .btn-view {
            background: var(--navy);
            color: white;
        }

        .btn-approve {
            background: var(--green);
            color: white;
        }

        .btn-return {
            background: var(--red);
            color: white;
        }

        .btn-back {
            background: #e8edf3;
            color: var(--navy);
            margin-bottom: 18px;
        }

        .btn:hover {
            opacity: 0.88;
        }

        .details-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 22px;
        }

        .detail-box {
            background: #f6f8fb;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 15px;
        }

        .detail-box small {
            display: block;
            color: var(--muted);
            margin-bottom: 7px;
        }

        .detail-box strong {
            color: var(--navy);
            font-size: 14px;
        }

        .formula {
            background: #fff9e9;
            border-left: 4px solid var(--gold);
            padding: 15px;
            margin-bottom: 20px;
            border-radius: 5px;
            font-size: 13px;
            line-height: 1.8;
        }

        .review-form {
            margin-top: 25px;
            padding-top: 22px;
            border-top: 1px solid var(--border);
        }

        .review-form label {
            display: block;
            font-weight: bold;
            color: var(--navy);
            font-size: 13px;
            margin-bottom: 8px;
        }

        .review-form textarea {
            width: 100%;
            min-height: 100px;
            border: 1px solid var(--border);
            border-radius: 7px;
            padding: 12px;
            font-family: inherit;
            resize: vertical;
            margin-bottom: 15px;
        }

        .review-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .review-actions button {
            min-width: 140px;
        }

        .empty {
            padding: 30px;
            text-align: center;
            color: var(--muted);
        }

        .admin-comments {
            background: #fff8e9;
            border: 1px solid #f0dfb7;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 13px;
        }

        @media(max-width: 900px) {

            .stats {
                grid-template-columns: repeat(2, 1fr);
            }

            .details-grid {
                grid-template-columns: 1fr 1fr;
            }

        }

        @media(max-width: 600px) {

            .main-content {
                padding: 15px;
            }

            .page-header {
                padding: 20px;
                flex-direction: column;
                align-items: stretch;
            }

            .header-actions {
                justify-content: flex-end;
            }

            .page-header h1 {
                font-size: 20px;
            }

            .stats {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .stat-card {
                padding: 15px;
            }

            .details-grid {
                grid-template-columns: 1fr;
            }

        }

    </style>

</head>

<body>

<div class="main-content">

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div class="header-text">

            <h1>Examination Marks Approval</h1>

            <p>
                Review lecturers' unit marks submissions before approving
                them for the final publishing stage.
            </p>

        </div>

        <!-- RETURN DIRECTLY TO ADMIN DASHBOARD -->

        <div class="header-actions">

            <a
                href="dashboard.php"
                class="top-back-btn"
            >
                &larr; Return to Dashboard
            </a>

        </div>

    </div>

    <!-- SYSTEM MESSAGES -->

    <?php if ($message !== ''): ?>

        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- SUBMISSION STATISTICS -->

    <div class="stats">

        <div class="stat-card">
            <h3>Awaiting Approval</h3>
            <strong><?= $totalSubmitted ?></strong>
        </div>

        <div class="stat-card">
            <h3>Approved Marks</h3>
            <strong><?= $totalApproved ?></strong>
        </div>

        <div class="stat-card">
            <h3>Published Results</h3>
            <strong><?= $totalPublished ?></strong>
        </div>

        <div class="stat-card">
            <h3>Returned to Lecturers</h3>
            <strong><?= $totalReturned ?></strong>
        </div>

    </div>

    <!-- SELECTED SUBMISSION DETAILS -->

    <?php if ($selectedSubmission): ?>

        <a href="approve_unit_marks.php" class="btn btn-back">
            &larr; Back to Submissions
        </a>

        <div class="panel">

            <h2>Marks Submission Details</h2>

            <div class="details-grid">

                <div class="detail-box">
                    <small>Unit</small>
                    <strong>
                        <?= e($selectedSubmission['unit_code']) ?>
                        - <?= e($selectedSubmission['unit_name']) ?>
                    </strong>
                </div>

                <div class="detail-box">
                    <small>Course</small>
                    <strong><?= e($selectedSubmission['course_name']) ?></strong>
                </div>

                <div class="detail-box">
                    <small>Lecturer</small>
                    <strong><?= e($selectedSubmission['lecturer_name']) ?></strong>
                </div>

                <div class="detail-box">
                    <small>Academic Year</small>
                    <strong><?= e($selectedSubmission['academic_year']) ?></strong>
                </div>

                <div class="detail-box">
                    <small>Intake</small>
                    <strong>
                        <?= e($selectedSubmission['intake_month'] ?: 'Not specified') ?>
                    </strong>
                </div>

                <div class="detail-box">
                    <small>Semester</small>
                    <strong><?= e($selectedSubmission['semester']) ?></strong>
                </div>

            </div>

            <!-- MARKS FORMULA -->

            <div class="formula">

                <strong>Marks calculation:</strong><br>

                CAT Average = Average of all CAT marks<br>

                CAT Contribution = CAT Average × 30%<br>

                Final Examination Contribution = Final Examination × 70%<br>

                <strong>
                    Overall Mark = CAT Contribution + Final Examination Contribution
                </strong>

            </div>

            <!-- SUBMISSION STATUS -->

            <p style="margin-bottom:15px;">

                <strong>Submission Status:</strong>

                <span class="status status-<?= e($selectedSubmission['submission_status']) ?>">
                    <?= e($selectedSubmission['submission_status']) ?>
                </span>

            </p>

            <!-- ADMIN COMMENTS -->

            <?php if (!empty($selectedSubmission['admin_comments'])): ?>

                <div class="admin-comments">

                    <strong>Previous administrator comments:</strong>

                    <p style="margin-top:8px;">
                        <?= nl2br(e($selectedSubmission['admin_comments'])) ?>
                    </p>

                </div>

            <?php endif; ?>

            <!-- STUDENT MARKS -->

            <h2>Student Marks</h2>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>#</th>

                            <th>Admission Number</th>

                            <th>Student Name</th>

                            <?php for ($i = 1; $i <= $catCount; $i++): ?>

                                <th>CAT <?= $i ?></th>

                            <?php endfor; ?>

                            <th>CAT Average</th>

                            <th>Final Exam</th>

                            <th>Overall /100</th>

                            <th>Grade</th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php if (empty($students)): ?>

                        <tr>
                            <td colspan="<?= 7 + $catCount ?>" class="empty">
                                No student marks were found in this submission.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($students as $index => $student): ?>

                            <?php

                            $catValues = [];

                            foreach ($student['cats'] as $cat) {

                                $catValues[(int)$cat['cat_number']] =
                                    $cat['marks_obtained'];

                            }

                            ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td><?= e($student['admission_number']) ?></td>

                                <td><?= e($student['full_name']) ?></td>

                                <?php for ($i = 1; $i <= $catCount; $i++): ?>

                                    <td>
                                        <?= isset($catValues[$i])
                                            ? number_format((float)$catValues[$i], 2)
                                            : '-' ?>
                                    </td>

                                <?php endfor; ?>

                                <td>
                                    <?= $student['cat_average'] !== null
                                        ? number_format((float)$student['cat_average'], 2)
                                        : '-' ?>
                                </td>

                                <td>
                                    <?= $student['final_marks'] !== null
                                        ? number_format((float)$student['final_marks'], 2)
                                        : '-' ?>
                                </td>

                                <td>
                                    <strong>
                                        <?= $student['overall_marks'] !== null
                                            ? number_format((float)$student['overall_marks'], 2)
                                            : '-' ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= e($student['remarks'] ?? '-') ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <!-- ADMINISTRATOR REVIEW -->

            <?php if ($selectedSubmission['submission_status'] === 'submitted'): ?>

                <div class="review-form">

                    <h2>Administrator Review</h2>

                    <form method="POST">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($csrfToken) ?>"
                        >

                        <input
                            type="hidden"
                            name="submission_id"
                            value="<?= (int)$selectedSubmission['id'] ?>"
                        >

                        <label for="admin_comments">
                            Comments / Instructions
                        </label>

                        <textarea
                            name="admin_comments"
                            id="admin_comments"
                            placeholder="Enter comments here. Comments are required when returning marks."
                        ></textarea>

                        <div class="review-actions">

                            <button
                                type="submit"
                                name="action"
                                value="approve"
                                class="btn btn-approve"
                                onclick="return confirm('Are you sure you want to approve these marks?');"
                            >
                                Approve Marks
                            </button>

                            <button
                                type="submit"
                                name="action"
                                value="return"
                                class="btn btn-return"
                                onclick="return confirm('Return these marks to the lecturer for correction?');"
                            >
                                Return to Lecturer
                            </button>

                        </div>

                    </form>

                </div>

            <?php elseif ($selectedSubmission['submission_status'] === 'approved'): ?>

                <div class="message success" style="margin-top:20px;">

                    These marks have been approved.

                    They are waiting for the administrator's final publishing step.

                </div>

            <?php elseif ($selectedSubmission['submission_status'] === 'published'): ?>

                <div class="message success" style="margin-top:20px;">

                    These results have already been published.

                </div>

            <?php else: ?>

                <div class="message error" style="margin-top:20px;">

                    This submission is not currently awaiting administrator review.

                </div>

            <?php endif; ?>

        </div>

    <!-- ALL SUBMISSIONS -->

    <?php else: ?>

        <div class="panel">

            <h2>All Marks Submissions</h2>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>#</th>

                            <th>Unit</th>

                            <th>Course</th>

                            <th>Lecturer</th>

                            <th>Academic Year</th>

                            <th>Intake</th>

                            <th>Semester</th>

                            <th>Students</th>

                            <th>Status</th>

                            <th>Submitted</th>

                            <th>Action</th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php if (empty($submissions)): ?>

                        <tr>
                            <td colspan="11" class="empty">
                                No marks submissions have been received yet.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($submissions as $index => $row): ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>
                                    <strong><?= e($row['unit_code']) ?></strong><br>
                                    <?= e($row['unit_name']) ?>
                                </td>

                                <td><?= e($row['course_name']) ?></td>

                                <td><?= e($row['lecturer_name']) ?></td>

                                <td><?= e($row['academic_year']) ?></td>

                                <td><?= e($row['intake_month'] ?: '-') ?></td>

                                <td><?= e($row['semester']) ?></td>

                                <td><?= (int)$row['student_count'] ?></td>

                                <td>

                                    <span class="status status-<?= e($row['submission_status']) ?>">
                                        <?= e($row['submission_status']) ?>
                                    </span>

                                </td>

                                <td>
                                    <?= $row['submitted_at']
                                        ? e(date('d M Y, H:i', strtotime($row['submitted_at'])))
                                        : '-' ?>
                                </td>

                                <td>

                                    <a
                                        href="approve_unit_marks.php?view=<?= (int)$row['id'] ?>"
                                        class="btn btn-view"
                                    >
                                        Review
                                    </a>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    <?php endif; ?>

</div>

</body>
</html>
