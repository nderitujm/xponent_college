
<?php

date_default_timezone_set('Africa/Nairobi');
require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$studentUserId = (int)($_SESSION['student_user_id'] ?? 0);

if ($studentUserId <= 0) {
    http_response_code(403);
    exit('Your student session could not be verified.');
}

if (empty($_SESSION['online_cat_csrf_token'])) {
    $_SESSION['online_cat_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['online_cat_csrf_token'];

$onlineCats = [];
$error = '';

try {
    $stmt = $pdo->prepare("
        SELECT
            oc.id,
            oc.cat_number,
            oc.title,
            oc.instructions,
            oc.total_marks,
            oc.duration_minutes,
            oc.available_from,
            oc.available_until,
            oc.academic_year,
            oc.intake_month,
            oc.semester,
            oc.cat_status,
            cu.unit_code,
            cu.unit_name,
            c.course_name,
            sp.id AS student_profile_id,

            (
                SELECT COUNT(*)
                FROM online_cat_attempts oca
                INNER JOIN enrolments en2 ON en2.id = oca.enrolment_id
                INNER JOIN student_profiles sp2 ON sp2.id = en2.student_id
                WHERE oca.online_cat_id = oc.id
                  AND sp2.user_id = sp.user_id
            ) AS attempt_count,

            latest_attempt.id AS latest_attempt_id,
            latest_attempt.attempt_number AS latest_attempt_number,
            latest_attempt.attempt_status AS latest_attempt_status,
            latest_attempt.started_at AS latest_attempt_started_at,
            latest_attempt.submitted_at AS latest_attempt_submitted_at,
            latest_attempt.marks_obtained AS latest_marks_obtained,

            (
                SELECT COUNT(*)
                FROM online_cat_questions q
                WHERE q.online_cat_id = oc.id
            ) AS question_count

        FROM online_cats oc

        INNER JOIN course_units cu ON cu.id = oc.unit_id
        INNER JOIN courses c ON c.id = cu.course_id
        INNER JOIN student_profiles sp ON sp.user_id = ?

        LEFT JOIN online_cat_attempts latest_attempt
            ON latest_attempt.id = (
                SELECT oca.id
                FROM online_cat_attempts oca
                INNER JOIN enrolments en3 ON en3.id = oca.enrolment_id
                WHERE oca.online_cat_id = oc.id
                  AND en3.student_id = sp.id
                ORDER BY oca.attempt_number DESC, oca.id DESC
                LIMIT 1
            )

        WHERE oc.cat_status = 'published'
          AND cu.unit_status = 'Active'
          AND c.course_status = 'active'

          AND EXISTS (
              SELECT 1
              FROM enrolments en
              WHERE en.student_id = sp.id
                AND en.course_id = cu.course_id
                AND en.enrolment_status = 'active'

                AND CONVERT(en.academic_year USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
                    = CONVERT(oc.academic_year USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci

                AND CONVERT(COALESCE(en.intake_month, '') USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
                    = CONVERT(COALESCE(oc.intake_month, '') USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci

                AND CONVERT(en.semester USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
                    = CONVERT(oc.semester USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
          )

        ORDER BY
            oc.academic_year DESC,
            oc.semester,
            cu.unit_code,
            CAST(oc.cat_number AS UNSIGNED)
    ");

    $stmt->execute([$studentUserId]);
    $onlineCats = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $ex) {

    error_log('Student Online CAT error: ' . $ex->getMessage());
    $error = 'Unable to load online CATs at the moment. Please try again later.';
}

/* =====================================================
   GROUP CATs BY ACADEMIC YEAR AND SEMESTER / TERM
===================================================== */

$onlineCatGroups = [];

foreach ($onlineCats as $cat) {

    $year = trim((string)($cat['academic_year'] ?? '')) ?: 'Academic Year Not Specified';

    $rawPeriod = trim((string)($cat['semester'] ?? ''));

    if (preg_match('/^(semester|term)\s*([1-3])$/i', $rawPeriod, $matches)) {

        $type = ucfirst(strtolower($matches[1]));
        $number = (int)$matches[2];

        $periodLabel = $type . ' ' . $number;

        $periodOrder = $type === 'Semester'
            ? $number
            : 3 + $number;

    } else {

        $periodLabel = $rawPeriod !== '' ? $rawPeriod : 'Unspecified Period';
        $periodOrder = 99;
    }

    $key = $year . '|' . strtolower($periodLabel);

    if (!isset($onlineCatGroups[$key])) {

        $onlineCatGroups[$key] = [
            'academic_year' => $year,
            'period_label' => $periodLabel,
            'period_order' => $periodOrder,
            'cats' => []
        ];
    }

    $onlineCatGroups[$key]['cats'][] = $cat;
}

$onlineCatGroups = array_values($onlineCatGroups);

usort($onlineCatGroups, function ($a, $b) {

    $yearOrder = strnatcmp(
        (string)$b['academic_year'],
        (string)$a['academic_year']
    );

    return $yearOrder !== 0
        ? $yearOrder
        : ((int)$a['period_order'] <=> (int)$b['period_order']);
});

/* =====================================================
   PREPARE HORIZONTAL ROW DETAILS
===================================================== */

foreach ($onlineCatGroups as &$group) {

    $units = [];
    $courses = [];

    foreach ($group['cats'] as $cat) {

        $unitCode = trim((string)($cat['unit_code'] ?? ''));
        $unitName = trim((string)($cat['unit_name'] ?? ''));

        $unitKey = $unitCode !== '' ? $unitCode : $unitName;

        if ($unitKey !== '') {
            $units[$unitKey] = true;
        }

        $courseName = trim((string)($cat['course_name'] ?? ''));

        if ($courseName !== '') {
            $courses[$courseName] = true;
        }
    }

    $group['unit_count'] = count($units);

    $courseList = array_keys($courses);

    $group['course_label'] = count($courseList) === 1
        ? $courseList[0]
        : (count($courseList) > 1
            ? implode(', ', $courseList)
            : 'Course not specified');
}

unset($group);

/* =====================================================
   CAT AVAILABILITY
===================================================== */

function getCatAvailability($cat)
{
    $timezone = new DateTimeZone('Africa/Nairobi');
    $now = new DateTimeImmutable('now', $timezone);

    try {

        if (!empty($cat['available_from'])) {

            $opening = new DateTimeImmutable(
                $cat['available_from'],
                $timezone
            );

            if ($now < $opening) {
                return [
                    'label' => 'Upcoming',
                    'class' => 'upcoming'
                ];
            }
        }

        if (!empty($cat['available_until'])) {

            $closing = new DateTimeImmutable(
                $cat['available_until'],
                $timezone
            );

            if ($now >= $closing) {
                return [
                    'label' => 'Closed',
                    'class' => 'closed'
                ];
            }
        }

        return [
            'label' => 'Available',
            'class' => 'available'
        ];

    } catch (Throwable $ex) {

        error_log('CAT availability date error: ' . $ex->getMessage());

        return [
            'label' => 'Schedule Error',
            'class' => 'closed'
        ];
    }
}

/* =====================================================
   PAGE STATISTICS
===================================================== */

$totalCats = count($onlineCats);

$availableCats = 0;
$upcomingCats = 0;
$closedCats = 0;

foreach ($onlineCats as $cat) {

    $availability = getCatAvailability($cat);

    if ($availability['class'] === 'available') {

        $availableCats++;

    } elseif ($availability['class'] === 'upcoming') {

        $upcomingCats++;

    } else {

        $closedCats++;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Online CATs | XPONENT TECHNICAL TRAINING COLLEGE</title>

<style>

:root {
    --navy: #10243a;
    --navy-light: #1b3b5c;
    --gold: #c99a24;
    --gold-light: #e1b94f;
    --background: #f4f6f9;
    --border: #e2e7ee;
    --text: #243447;
    --muted: #718096;
    --green: #16834a;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--background);
    font-family: Arial, Helvetica, sans-serif;
    color: var(--text);
}

.container {
    max-width: 1200px;
    margin: 30px auto;
    padding: 0 18px;
}

/* PAGE HEADER */

.page-header {
    background: linear-gradient(120deg, var(--navy), var(--navy-light));
    color: white;
    border-radius: 12px;
    padding: 27px;
    margin-bottom: 22px;
    border-bottom: 4px solid var(--gold);
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 25px;
    flex-wrap: wrap;
}

.page-header-content {
    flex: 1;
    min-width: 200px;
}

.page-header h1 {
    margin: 0 0 9px;
    font-size: 25px;
}

.page-header p {
    margin: 0;
    color: #dce5ef;
    font-size: 14px;
    line-height: 1.6;
}

.back-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    flex-shrink: 0;
    margin-left: auto;
    padding: 12px 17px;
    background: var(--gold);
    color: var(--navy);
    text-decoration: none;
    font-size: 13px;
    font-weight: 700;
    border-radius: 7px;
    white-space: nowrap;
    transition: .25s ease;
    box-shadow: 0 4px 12px rgba(0,0,0,.12);
}

.back-link:hover {
    background: var(--gold-light);
    transform: translateY(-2px);
}

/* SUMMARY STATISTICS */

.summary-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 15px;
    margin-bottom: 22px;
}

.summary-card {
    background: white;
    padding: 19px;
    border-radius: 10px;
    border: 1px solid var(--border);
    border-left: 4px solid var(--gold);
}

.summary-card span {
    display: block;
    color: var(--muted);
    font-size: 12px;
    margin-bottom: 9px;
}

.summary-card strong {
    display: block;
    font-size: 25px;
    color: var(--navy);
}

/* MAIN CARD */

.card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 23px;
    margin-bottom: 22px;
    box-shadow: 0 3px 12px rgba(16,36,58,.04);
}

.card > h2 {
    margin: 0 0 18px;
    color: var(--navy);
    font-size: 19px;
}

/* HORIZONTAL SEMESTER / TERM ROWS */

.period-panel {
    margin-bottom: 13px;
    border: 1px solid var(--border);
    border-radius: 7px;
    background: white;
    box-shadow: 0 2px 8px rgba(16,36,58,.04);
    overflow: hidden;
}

.period-panel:last-child {
    margin-bottom: 0;
}

.period-row {
    list-style: none;
    min-height: 78px;
    display: grid;
    grid-template-columns: 54px minmax(190px,1fr) minmax(180px,1.2fr) auto auto;
    align-items: center;
    gap: 18px;
    padding: 12px 17px;
    cursor: pointer;
    transition: background .2s ease;
}

.period-row::-webkit-details-marker {
    display: none;
}

.period-row::marker {
    content: '';
}

.period-row:hover {
    background: #fbfcfe;
}

/* NUMBER CIRCLE */

.period-number {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #fff5dc;
    color: #85600e;
    font-size: 12px;
    font-weight: 700;
}

/* PERIOD AND YEAR */

.period-information {
    min-width: 0;
}

.period-information h3 {
    margin: 0 0 5px;
    color: var(--navy);
    font-size: 14px;
    font-weight: 700;
}

.period-information p {
    margin: 0;
    color: var(--muted);
    font-size: 11px;
}

/* COURSE NAME */

.period-course {
    min-width: 0;
    color: var(--text);
    font-size: 13px;
    text-align: center;
    overflow-wrap: anywhere;
}

/* UNIT COUNT */

.period-unit-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 7px 12px;
    border-radius: 20px;
    background: #eef3f8;
    color: var(--navy-light);
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}

/* VIEW CAT BUTTON */

.view-cats-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 11px;
    min-width: 106px;
    padding: 10px 14px;
    border-radius: 5px;
    background: var(--navy);
    color: white;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}

.view-cats-arrow {
    display: inline-block;
    font-size: 12px;
    transition: transform .2s ease;
}

.period-panel[open] .view-cats-arrow {
    transform: rotate(180deg);
}

.period-panel[open] .period-row {
    border-bottom: 1px solid var(--border);
    background: #fbfcfe;
}

.period-content {
    padding: 17px;
    background: white;
}

/* CAT LIST */

.cat-list {
    display: grid;
    grid-template-columns: repeat(2,minmax(0,1fr));
    gap: 17px;
}

.cat-item {
    min-width: 0;
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 19px;
    background: white;
    border-top: 4px solid var(--gold);
}

.cat-top {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 15px;
}

.cat-number {
    display: inline-block;
    background: #fff5dc;
    color: #85600e;
    padding: 6px 10px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 10px;
}

.cat-item h3 {
    color: var(--navy);
    font-size: 17px;
    margin: 0 0 7px;
    line-height: 1.4;
}

.unit-name {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.5;
}

/* CAT DETAILS */

.cat-details {
    border-top: 1px solid var(--border);
    padding-top: 14px;
    margin-top: 14px;
}

.detail-row {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 7px 0;
    font-size: 13px;
}

.detail-row span:first-child {
    color: var(--muted);
}

.detail-row strong {
    color: var(--navy);
    text-align: right;
}

/* STATUS BADGES */

.status {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}

.status.available,
.status.marked {
    background: #e5f6eb;
    color: #176b39;
}

.status.upcoming {
    background: #fff3d6;
    color: #936300;
}

.status.closed {
    background: #fce8e6;
    color: #a12a20;
}

.status.submitted {
    background: #e7effb;
    color: #24558a;
}

.status.in_progress {
    background: #fff3d6;
    color: #936300;
}

/* LECTURER INSTRUCTIONS */

.instructions {
    background: #f8fafc;
    border: 1px solid var(--border);
    padding: 12px;
    border-radius: 7px;
    margin-top: 13px;
    font-size: 13px;
    line-height: 1.6;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.instructions p {
    margin: 6px 0 0;
}

/* CAT BUTTONS */

.cat-actions {
    display: flex;
    gap: 9px;
    flex-wrap: wrap;
    margin-top: 17px;
}

.btn {
    display: inline-block;
    padding: 10px 16px;
    border: none;
    border-radius: 6px;
    font-size: 13px;
    font-weight: bold;
    cursor: pointer;
    text-decoration: none;
    text-align: center;
}

.btn-primary {
    background: var(--navy);
    color: white;
}

.btn-primary:hover {
    background: var(--navy-light);
}

.btn-gold {
    background: var(--gold);
    color: white;
}

.btn-gold:hover {
    background: var(--gold-light);
}

.btn-disabled {
    background: #e6e9ed;
    color: #8993a0;
    cursor: not-allowed;
}

.cat-actions form {
    margin: 0;
}

.score {
    color: var(--green);
    font-size: 13px;
    font-weight: bold;
    align-self: center;
}

/* EMPTY STATE */

.empty {
    text-align: center;
    padding: 45px 20px;
}

.empty-icon {
    font-size: 38px;
    margin-bottom: 12px;
}

.empty h3 {
    color: var(--navy);
    margin: 0 0 9px;
}

.empty p {
    color: var(--muted);
    font-size: 14px;
    line-height: 1.6;
}

/* ERROR MESSAGE */

.alert {
    padding: 14px 17px;
    border-radius: 8px;
    margin-bottom: 18px;
    font-size: 14px;
    line-height: 1.5;
}

.alert.error {
    background: #fff0ef;
    color: #a3261b;
    border: 1px solid #f2c1bd;
}

/* TABLET */

@media (max-width: 900px) {

    .period-row {
        grid-template-columns: 44px minmax(150px,1fr) auto auto;
        gap: 12px;
    }

    .period-course {
        display: none;
    }
}

/* MOBILE */

@media (max-width: 700px) {

    .summary-grid {
        grid-template-columns: repeat(2,minmax(0,1fr));
    }

    .cat-list {
        grid-template-columns: 1fr;
    }

    .period-row {
        grid-template-columns: 38px minmax(0,1fr) auto;
        gap: 10px;
        padding: 12px;
    }

    .period-number {
        grid-column: 1;
        grid-row: 1;
    }

    .period-information {
        grid-column: 2 / 4;
        grid-row: 1;
    }

    .period-course {
        display: block;
        grid-column: 2 / 4;
        grid-row: 2;
        text-align: left;
        font-size: 12px;
    }

    .period-unit-count {
        grid-column: 2;
        grid-row: 3;
        justify-self: start;
    }

    .view-cats-button {
        grid-column: 3;
        grid-row: 3;
        min-width: 100px;
    }
}

@media (max-width: 500px) {

    .container {
        margin: 18px auto;
        padding: 0 12px;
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

    .card {
        padding: 15px;
    }

    .summary-grid {
        gap: 10px;
    }

    .summary-card {
        padding: 14px;
    }

    .summary-card strong {
        font-size: 21px;
    }

    .period-content {
        padding: 12px;
    }

    .cat-item {
        padding: 15px;
    }

    .cat-top {
        flex-direction: column;
    }
}

</style>

</head>

<body>

<div class="container">

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div class="page-header-content">

            <h1>Online CATs</h1>

            <p>
                Welcome, <?= e($studentUser['full_name'] ?? 'Student') ?>.
                View online continuous assessment tests assigned to your enrolled course units.
            </p>

        </div>

        <a href="dashboard.php" class="back-link">
            <span>&larr;</span>
            Back to Student Dashboard
        </a>

    </div>

    <?php if ($error): ?>

        <div class="alert error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- SUMMARY STATISTICS -->

    <div class="summary-grid">

        <div class="summary-card">
            <span>Total Published CATs</span>
            <strong><?= $totalCats ?></strong>
        </div>

        <div class="summary-card">
            <span>Available CATs</span>
            <strong><?= $availableCats ?></strong>
        </div>

        <div class="summary-card">
            <span>Upcoming CATs</span>
            <strong><?= $upcomingCats ?></strong>
        </div>

        <div class="summary-card">
            <span>Closed CATs</span>
            <strong><?= $closedCats ?></strong>
        </div>

    </div>

    <!-- ONLINE CAT ASSESSMENTS -->

    <div class="card">

        <h2>Your Online Assessments</h2>

        <?php if (empty($onlineCats)): ?>

            <div class="empty">

                <div class="empty-icon">📝</div>

                <h3>No Online CATs Available</h3>

                <p>
                    There are currently no published online CATs for your active course enrolment.
                </p>

                <p>
                    Please check again later when your lecturer publishes an assessment.
                </p>

            </div>

        <?php else: ?>

            <?php foreach ($onlineCatGroups as $groupIndex => $group): ?>

                <details class="period-panel">

                    <summary class="period-row">

                        <div class="period-number">
                            <?= (int)$groupIndex + 1 ?>
                        </div>

                        <div class="period-information">

                            <h3><?= e($group['period_label']) ?></h3>

                            <p>
                                Academic Year:
                                <?= e($group['academic_year']) ?>
                            </p>

                        </div>

                        <div class="period-course">
                            <?= e($group['course_label']) ?>
                        </div>

                        <div class="period-unit-count">

                            <?= (int)$group['unit_count'] ?>

                            <?= (int)$group['unit_count'] === 1 ? 'Unit' : 'Units' ?>

                        </div>

                        <div class="view-cats-button">

                            View CATs
                            <span class="view-cats-arrow">▼</span>

                        </div>

                    </summary>

                    <div class="period-content">

                        <div class="cat-list">

                            <?php foreach ($group['cats'] as $cat): ?>

                                <?php

                                $availability = getCatAvailability($cat);

                                $attemptStatus = $cat['latest_attempt_status'] ?? '';

                                $isInProgress = $attemptStatus === 'in_progress';
                                $isSubmitted = $attemptStatus === 'submitted';
                                $isMarked = $attemptStatus === 'marked';

                                $canStart = (
                                    $availability['class'] === 'available' &&
                                    $attemptStatus === ''
                                );

                                ?>

                                <div class="cat-item">

                                    <div class="cat-top">

                                        <div>

                                            <span class="cat-number">
                                                CAT <?= (int)$cat['cat_number'] ?>
                                            </span>

                                            <h3><?= e($cat['title']) ?></h3>

                                            <div class="unit-name">

                                                <?= e($cat['unit_code']) ?>
                                                -
                                                <?= e($cat['unit_name']) ?>

                                            </div>

                                        </div>

                                        <?php if ($isInProgress): ?>

                                            <span class="status in_progress">
                                                In Progress
                                            </span>

                                        <?php elseif ($isSubmitted): ?>

                                            <span class="status submitted">
                                                Submitted
                                            </span>

                                        <?php elseif ($isMarked): ?>

                                            <span class="status marked">
                                                Marked
                                            </span>

                                        <?php else: ?>

                                            <span class="status <?= e($availability['class']) ?>">
                                                <?= e($availability['label']) ?>
                                            </span>

                                        <?php endif; ?>

                                    </div>

                                    <!-- CAT DETAILS -->

                                    <div class="cat-details">

                                        <div class="detail-row">
                                            <span>Course</span>
                                            <strong><?= e($cat['course_name']) ?></strong>
                                        </div>

                                        <div class="detail-row">
                                            <span>Academic Year</span>
                                            <strong><?= e($cat['academic_year']) ?></strong>
                                        </div>

                                        <div class="detail-row">
                                            <span>Intake</span>
                                            <strong><?= e($cat['intake_month'] ?: 'All Intakes') ?></strong>
                                        </div>

                                        <div class="detail-row">
                                            <span>Semester / Term</span>
                                            <strong><?= e($cat['semester']) ?></strong>
                                        </div>

                                        <div class="detail-row">
                                            <span>Total Marks</span>
                                            <strong><?= number_format((float)$cat['total_marks'], 2) ?></strong>
                                        </div>

                                        <div class="detail-row">

                                            <span>Duration</span>

                                            <strong>
                                                <?= $cat['duration_minutes']
                                                    ? (int)$cat['duration_minutes'] . ' minutes'
                                                    : 'Not specified'
                                                ?>
                                            </strong>

                                        </div>

                                        <div class="detail-row">

                                            <span>Opening</span>

                                            <strong>
                                                <?= $cat['available_from']
                                                    ? e(date('d M Y, H:i', strtotime($cat['available_from'])))
                                                    : 'Not specified'
                                                ?>
                                            </strong>

                                        </div>

                                        <div class="detail-row">

                                            <span>Closing</span>

                                            <strong>
                                                <?= $cat['available_until']
                                                    ? e(date('d M Y, H:i', strtotime($cat['available_until'])))
                                                    : 'Not specified'
                                                ?>
                                            </strong>

                                        </div>

                                        <div class="detail-row">
                                            <span>Questions</span>
                                            <strong><?= (int)$cat['question_count'] ?></strong>
                                        </div>

                                        <?php if ((int)$cat['attempt_count'] > 0): ?>

                                            <div class="detail-row">
                                                <span>Attempts started</span>
                                                <strong><?= (int)$cat['attempt_count'] ?></strong>
                                            </div>

                                            <div class="detail-row">

                                                <span>Latest attempt</span>

                                                <strong>
                                                    <?= e(ucwords(str_replace('_', ' ', $attemptStatus))) ?>
                                                </strong>

                                            </div>

                                        <?php endif; ?>

                                    </div>

                                    <!-- LECTURER'S INSTRUCTIONS -->

                                    <?php if (!empty($cat['instructions'])): ?>

                                        <div class="instructions">

                                            <strong>Lecturer's Instructions</strong>

                                            <p><?= e($cat['instructions']) ?></p>

                                        </div>

                                    <?php endif; ?>

                                    <!-- CAT ACTIONS -->

                                    <div class="cat-actions">

                                        <?php if ($isInProgress): ?>

                                            <form method="POST" action="start_online_cat.php">

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e($csrfToken) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="online_cat_id"
                                                    value="<?= (int)$cat['id'] ?>"
                                                >

                                                <button type="submit" class="btn btn-gold">
                                                    Continue CAT
                                                </button>

                                            </form>

                                        <?php elseif ($canStart): ?>

                                            <?php if ((int)$cat['question_count'] > 0): ?>

                                                <form method="POST" action="start_online_cat.php">

                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= e($csrfToken) ?>"
                                                    >

                                                    <input
                                                        type="hidden"
                                                        name="online_cat_id"
                                                        value="<?= (int)$cat['id'] ?>"
                                                    >

                                                    <button type="submit" class="btn btn-primary">
                                                        Start CAT
                                                    </button>

                                                </form>

                                            <?php else: ?>

                                                <button class="btn btn-disabled" disabled>
                                                    Questions Not Available
                                                </button>

                                            <?php endif; ?>

                                        <?php elseif ($isSubmitted): ?>

                                            <button class="btn btn-disabled" disabled>
                                                Awaiting Marking
                                            </button>

                                        <?php elseif ($isMarked): ?>

                                            <a
                                                href="online_cat_result.php?attempt_id=<?= (int)$cat['latest_attempt_id'] ?>"
                                                class="btn btn-primary"
                                            >
                                                View Result
                                            </a>

                                            <span class="score">

                                                <?= number_format((float)$cat['latest_marks_obtained'], 2) ?>

                                                /

                                                <?= number_format((float)$cat['total_marks'], 2) ?>

                                                marks

                                            </span>

                                        <?php elseif ($availability['class'] === 'upcoming'): ?>

                                            <button class="btn btn-disabled" disabled>
                                                Not Yet Available
                                            </button>

                                        <?php else: ?>

                                            <button class="btn btn-disabled" disabled>
                                                CAT Closed
                                            </button>

                                        <?php endif; ?>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>

                    </div>

                </details>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

</div>

</body>
</html>
