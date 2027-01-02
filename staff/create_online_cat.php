```php
<?php

date_default_timezone_set('Africa/Nairobi');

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

$selectedUnitId = (int)($_POST['unit_id'] ?? $_GET['unit_id'] ?? 0);
$selectedAcademicYear = trim($_POST['academic_year'] ?? '');
$selectedIntake = trim($_POST['intake_month'] ?? '');
$selectedSemester = trim($_POST['semester'] ?? '');
$selectedTitle = trim($_POST['title'] ?? '');
$selectedInstructions = trim($_POST['instructions'] ?? '');
$selectedDuration = trim($_POST['duration_minutes'] ?? '');
$selectedFrom = trim($_POST['available_from'] ?? '');
$selectedUntil = trim($_POST['available_until'] ?? '');

$allocatedCatNumber = null;

/*
|--------------------------------------------------------------------------
| LOAD LECTURER'S ASSIGNED ACTIVE UNITS
|--------------------------------------------------------------------------
*/

$unitsStmt = $pdo->prepare("
    SELECT DISTINCT
        cu.id AS unit_id,
        cu.unit_code,
        cu.unit_name,
        cu.course_id,
        cu.semester AS unit_semester,
        c.course_name
    FROM staff_course_unit_assignments scua

    INNER JOIN course_units cu
        ON cu.id = scua.course_unit_id

    INNER JOIN courses c
        ON c.id = cu.course_id

    INNER JOIN staff_course_assignments sca
        ON sca.staff_id = scua.staff_id
        AND sca.course_id = cu.course_id
        AND sca.assignment_status = 'Active'

    WHERE scua.staff_id = ?
      AND scua.assignment_status = 'Active'
      AND cu.unit_status = 'Active'

    ORDER BY c.course_name, cu.unit_code
");

$unitsStmt->execute([$staffProfileId]);
$units = $unitsStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| LOAD AVAILABLE ACTIVE STUDENT ACADEMIC PERIODS
|--------------------------------------------------------------------------
*/

$periodsByUnit = [];

if (!empty($units)) {

    $courseIds = array_values(
        array_unique(array_column($units, 'course_id'))
    );

    $placeholders = implode(',', array_fill(0, count($courseIds), '?'));

    $periodStmt = $pdo->prepare("
        SELECT DISTINCT
            course_id,
            academic_year,
            intake_month,
            semester
        FROM enrolments
        WHERE course_id IN ($placeholders)
          AND enrolment_status = 'active'
          AND academic_year IS NOT NULL
          AND semester IS NOT NULL
        ORDER BY academic_year DESC, semester
    ");

    $periodStmt->execute($courseIds);
    $periodRows = $periodStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($units as $unit) {

        foreach ($periodRows as $period) {

            if ((int)$period['course_id'] !== (int)$unit['course_id']) {
                continue;
            }

            $periodsByUnit[$unit['unit_id']][] = [
                'academic_year' => $period['academic_year'],
                'intake_month' => $period['intake_month'] ?? '',
                'semester' => $period['semester']
            ];
        }
    }
}

/*
|--------------------------------------------------------------------------
| CHECK LECTURER'S UNIT ASSIGNMENT
|--------------------------------------------------------------------------
*/

function lecturerCanTeachUnit($pdo, $staffProfileId, $unitId)
{
    $stmt = $pdo->prepare("
        SELECT cu.id
        FROM staff_course_unit_assignments scua

        INNER JOIN course_units cu
            ON cu.id = scua.course_unit_id

        INNER JOIN staff_course_assignments sca
            ON sca.staff_id = scua.staff_id
            AND sca.course_id = cu.course_id

        WHERE scua.staff_id = ?
          AND scua.course_unit_id = ?
          AND scua.assignment_status = 'Active'
          AND sca.assignment_status = 'Active'
          AND cu.unit_status = 'Active'

        LIMIT 1
    ");

    $stmt->execute([$staffProfileId, $unitId]);

    return (bool)$stmt->fetchColumn();
}

/*
|--------------------------------------------------------------------------
| CHECK ACTIVE STUDENTS IN SELECTED PERIOD
|--------------------------------------------------------------------------
*/

function periodHasActiveStudents(
    $pdo,
    $unitId,
    $academicYear,
    $intakeMonth,
    $semester
) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM course_units cu

        INNER JOIN enrolments e
            ON e.course_id = cu.course_id

        WHERE cu.id = ?
          AND e.academic_year = ?
          AND COALESCE(e.intake_month, '') = ?
          AND e.semester = ?
          AND e.enrolment_status = 'active'
    ");

    $stmt->execute([
        $unitId,
        $academicYear,
        $intakeMonth,
        $semester
    ]);

    return (int)$stmt->fetchColumn() > 0;
}

/*
|--------------------------------------------------------------------------
| CREATE ONLINE CAT
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        if (
            !isset($_POST['csrf_token']) ||
            !hash_equals($csrfToken, $_POST['csrf_token'])
        ) {
            throw new Exception(
                'Invalid security token. Refresh the page and try again.'
            );
        }

        $unitId = (int)($_POST['unit_id'] ?? 0);

        $academicYear = trim($_POST['academic_year'] ?? '');
        $intakeMonth = trim($_POST['intake_month'] ?? '');
        $semester = trim($_POST['semester'] ?? '');

        $title = trim($_POST['title'] ?? '');
        $instructions = trim($_POST['instructions'] ?? '');

        $durationMinutes = trim($_POST['duration_minutes'] ?? '');

        $availableFrom = trim($_POST['available_from'] ?? '');
        $availableUntil = trim($_POST['available_until'] ?? '');

        $questions = $_POST['questions'] ?? [];

        if ($unitId <= 0) {
            throw new Exception('Please select a course unit.');
        }

        if (!lecturerCanTeachUnit($pdo, $staffProfileId, $unitId)) {
            throw new Exception(
                'You are not authorised to create a CAT for this unit.'
            );
        }

        if ($academicYear === '' || $semester === '') {
            throw new Exception(
                'Please select the academic year and semester.'
            );
        }

        if ($title === '') {
            throw new Exception('Please enter the CAT title.');
        }

        if (strlen($title) > 255) {
            throw new Exception(
                'The CAT title must not exceed 255 characters.'
            );
        }

        if (!periodHasActiveStudents(
            $pdo,
            $unitId,
            $academicYear,
            $intakeMonth,
            $semester
        )) {
            throw new Exception(
                'There are no active students in the selected academic period.'
            );
        }

        if (
            $durationMinutes !== '' &&
            (
                !ctype_digit($durationMinutes) ||
                (int)$durationMinutes < 1 ||
                (int)$durationMinutes > 600
            )
        ) {
            throw new Exception(
                'Duration must be between 1 and 600 minutes.'
            );
        }

        if (!is_array($questions) || count($questions) < 1) {
            throw new Exception('Please add at least one question.');
        }

        if (count($questions) > 100) {
            throw new Exception(
                'A CAT cannot contain more than 100 questions.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | VALIDATE OPENING AND CLOSING TIMES
        |--------------------------------------------------------------------------
        */

        $fromDate = null;
        $untilDate = null;

        if ($availableFrom !== '') {

            $fromDate = str_replace('T', ' ', $availableFrom) . ':00';

            $date = DateTime::createFromFormat(
                'Y-m-d H:i:s',
                $fromDate,
                new DateTimeZone('Africa/Nairobi')
            );

            if (!$date || $date->format('Y-m-d H:i:s') !== $fromDate) {
                throw new Exception(
                    'Invalid CAT opening date and time.'
                );
            }
        }

        if ($availableUntil !== '') {

            $untilDate = str_replace('T', ' ', $availableUntil) . ':00';

            $date = DateTime::createFromFormat(
                'Y-m-d H:i:s',
                $untilDate,
                new DateTimeZone('Africa/Nairobi')
            );

            if (!$date || $date->format('Y-m-d H:i:s') !== $untilDate) {
                throw new Exception(
                    'Invalid CAT closing date and time.'
                );
            }
        }

        if ($fromDate && $untilDate && $untilDate <= $fromDate) {
            throw new Exception(
                'The CAT closing date must be after the opening date.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | VALIDATE QUESTIONS BEFORE DATABASE INSERTION
        |--------------------------------------------------------------------------
        */

        $validatedQuestions = [];
        $totalMarks = 0;

        foreach ($questions as $index => $question) {

            if (!is_array($question)) {
                throw new Exception('Invalid question information.');
            }

            $questionText = trim($question['text'] ?? '');
            $questionType = $question['type'] ?? 'multiple_choice';

            $questionMarks = filter_var(
                $question['marks'] ?? null,
                FILTER_VALIDATE_FLOAT
            );

            $explanation = trim($question['explanation'] ?? '');
            $options = $question['options'] ?? [];

            $correctOption = isset($question['correct'])
                ? (int)$question['correct']
                : -1;

            if ($questionText === '') {
                throw new Exception(
                    'Question ' . ($index + 1) . ' has no question text.'
                );
            }

            if (!in_array(
                $questionType,
                ['multiple_choice', 'true_false'],
                true
            )) {
                throw new Exception('Invalid question type.');
            }

            if (
                $questionMarks === false ||
                $questionMarks <= 0 ||
                $questionMarks > 100
            ) {
                throw new Exception(
                    'Question ' . ($index + 1) . ' has invalid marks.'
                );
            }

            if (!is_array($options)) {
                throw new Exception(
                    'Invalid options for question ' . ($index + 1) . '.'
                );
            }

            $cleanOptions = [];

            foreach ($options as $optionIndex => $optionText) {

                $optionText = trim((string)$optionText);

                if ($optionText === '') {
                    throw new Exception(
                        'Please complete all options for question ' .
                        ($index + 1) . '.'
                    );
                }

                $cleanOptions[] = [
                    'text' => $optionText,
                    'correct' => ((int)$optionIndex === $correctOption)
                ];
            }

            if ($questionType === 'true_false') {

                if (count($cleanOptions) !== 2) {
                    throw new Exception(
                        'True/False questions must have exactly two options.'
                    );
                }

            } else {

                if (
                    count($cleanOptions) < 2 ||
                    count($cleanOptions) > 6
                ) {
                    throw new Exception(
                        'Multiple-choice questions must have between 2 and 6 options.'
                    );
                }
            }

            $correctCount = 0;

            foreach ($cleanOptions as $option) {
                if ($option['correct']) {
                    $correctCount++;
                }
            }

            if ($correctCount !== 1) {
                throw new Exception(
                    'Select exactly one correct answer for question ' .
                    ($index + 1) . '.'
                );
            }

            $validatedQuestions[] = [
                'text' => $questionText,
                'type' => $questionType,
                'marks' => $questionMarks,
                'explanation' => $explanation,
                'options' => $cleanOptions
            ];

            $totalMarks += $questionMarks;
        }

        if ($totalMarks <= 0 || $totalMarks > 10000) {
            throw new Exception('The total CAT marks are invalid.');
        }

        /*
        |--------------------------------------------------------------------------
        | ALLOCATE SHARED CAT NUMBER
        |--------------------------------------------------------------------------
        */

        $pdo->beginTransaction();

        $sequenceStmt = $pdo->prepare("
            INSERT INTO unit_cat_sequences (
                unit_id,
                academic_year,
                intake_month,
                semester,
                next_cat_number
            )
            VALUES (?, ?, ?, ?, 1)

            ON DUPLICATE KEY UPDATE
                id = LAST_INSERT_ID(id)
        ");

        $sequenceStmt->execute([
            $unitId,
            $academicYear,
            $intakeMonth,
            $semester
        ]);

        $sequenceLock = $pdo->prepare("
            SELECT id, next_cat_number
            FROM unit_cat_sequences
            WHERE unit_id = ?
              AND academic_year = ?
              AND intake_month = ?
              AND semester = ?
            FOR UPDATE
        ");

        $sequenceLock->execute([
            $unitId,
            $academicYear,
            $intakeMonth,
            $semester
        ]);

        $sequence = $sequenceLock->fetch(PDO::FETCH_ASSOC);

        if (!$sequence) {
            throw new Exception(
                'Unable to allocate a CAT number.'
            );
        }

        /*
        | Highest existing online CAT number.
        */

        $onlineMaxStmt = $pdo->prepare("
            SELECT COALESCE(MAX(cat_number), 0)
            FROM online_cats
            WHERE unit_id = ?
              AND academic_year = ?
              AND intake_month = ?
              AND semester = ?
        ");

        $onlineMaxStmt->execute([
            $unitId,
            $academicYear,
            $intakeMonth,
            $semester
        ]);

        $onlineMax = (int)$onlineMaxStmt->fetchColumn();

        /*
        | Highest existing manual CAT number.
        */

        $manualMaxStmt = $pdo->prepare("
            SELECT COALESCE(MAX(s.cat_number), 0)

            FROM unit_mark_submissions ums

            INNER JOIN unit_mark_submission_items i
                ON i.submission_id = ums.id

            INNER JOIN enrolments en
                ON en.id = i.enrolment_id

            INNER JOIN unit_mark_cat_scores s
                ON s.submission_item_id = i.id

            WHERE ums.unit_id = ?
              AND ums.academic_year = ?
              AND COALESCE(ums.intake_month, '') = ?
              AND ums.semester = ?
              AND s.score_source = 'manual'
        ");

        $manualMaxStmt->execute([
            $unitId,
            $academicYear,
            $intakeMonth,
            $semester
        ]);

        $manualMax = (int)$manualMaxStmt->fetchColumn();

        $highestExisting = max($onlineMax, $manualMax);

        $nextSequenceNumber = (int)$sequence['next_cat_number'];

        $catNumber = max(
            $nextSequenceNumber,
            $highestExisting + 1
        );

        if ($catNumber > 20) {
            throw new Exception(
                'The maximum of 20 CATs has been reached for this unit and academic period.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | INSERT ONLINE CAT AS DRAFT
        |--------------------------------------------------------------------------
        */

        $insertCat = $pdo->prepare("
            INSERT INTO online_cats (
                unit_id,
                lecturer_staff_id,
                academic_year,
                intake_month,
                semester,
                cat_number,
                title,
                instructions,
                total_marks,
                duration_minutes,
                available_from,
                available_until,
                cat_status
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft')
        ");

        $insertCat->execute([
            $unitId,
            $staffProfileId,
            $academicYear,
            $intakeMonth,
            $semester,
            $catNumber,
            $title,
            $instructions !== '' ? $instructions : null,
            $totalMarks,
            $durationMinutes !== '' ? (int)$durationMinutes : null,
            $fromDate,
            $untilDate
        ]);

        $onlineCatId = (int)$pdo->lastInsertId();

        /*
        |--------------------------------------------------------------------------
        | INSERT QUESTIONS AND OPTIONS
        |--------------------------------------------------------------------------
        */

        $questionInsert = $pdo->prepare("
            INSERT INTO online_cat_questions (
                online_cat_id,
                question_text,
                question_type,
                marks,
                question_order,
                explanation
            )
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        $optionInsert = $pdo->prepare("
            INSERT INTO online_cat_question_options (
                question_id,
                option_text,
                is_correct,
                option_order
            )
            VALUES (?, ?, ?, ?)
        ");

        foreach ($validatedQuestions as $questionIndex => $question) {

            $questionInsert->execute([
                $onlineCatId,
                $question['text'],
                $question['type'],
                $question['marks'],
                $questionIndex + 1,
                $question['explanation'] !== ''
                    ? $question['explanation']
                    : null
            ]);

            $questionId = (int)$pdo->lastInsertId();

            foreach ($question['options'] as $optionIndex => $option) {

                $optionInsert->execute([
                    $questionId,
                    $option['text'],
                    $option['correct'] ? 1 : 0,
                    $optionIndex + 1
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | UPDATE CAT NUMBER SEQUENCE
        |--------------------------------------------------------------------------
        */

        $updateSequence = $pdo->prepare("
            UPDATE unit_cat_sequences
            SET next_cat_number = ?
            WHERE id = ?
        ");

        $updateSequence->execute([
            $catNumber + 1,
            $sequence['id']
        ]);

        $pdo->commit();

        $allocatedCatNumber = $catNumber;

        $message = 'CAT ' . $catNumber .
            ' has been created successfully as a draft.';

        $selectedTitle = '';
        $selectedInstructions = '';
        $selectedDuration = '';
        $selectedFrom = '';
        $selectedUntil = '';

        $selectedUnitId = $unitId;
        $selectedAcademicYear = $academicYear;
        $selectedIntake = $intakeMonth;
        $selectedSemester = $semester;

    } catch (Throwable $ex) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Create Online CAT error: ' . $ex->getMessage());

        $error = $ex->getMessage();
    }
}

/*
|--------------------------------------------------------------------------
| LOAD RECENT CAT HISTORY
|--------------------------------------------------------------------------
*/

$historyStmt = $pdo->prepare("
    SELECT
        oc.id,
        oc.cat_number,
        oc.title,
        oc.academic_year,
        oc.intake_month,
        oc.semester,
        oc.total_marks,
        oc.cat_status,
        oc.created_at,
        cu.unit_code,
        cu.unit_name

    FROM online_cats oc

    INNER JOIN course_units cu
        ON cu.id = oc.unit_id

    WHERE oc.lecturer_staff_id = ?

    ORDER BY oc.created_at DESC

    LIMIT 10
");

$historyStmt->execute([$staffProfileId]);

$catHistory = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

$periodJson = json_encode(
    $periodsByUnit,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Create Online CAT | XPONENT TECHNICAL TRAINING COLLEGE</title>

<style>

:root {
    --navy: #10243a;
    --navy-light: #1b3b5c;
    --gold: #c99a24;
    --gold-light: #e1b94f;
    --background: #f3f5f8;
    --white: #ffffff;
    --border: #e2e7ee;
    --text: #243447;
    --muted: #718096;
    --green: #16834a;
    --red: #c0392b;
    --shadow: 0 5px 20px rgba(16, 36, 58, .06);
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
    max-width: 1250px;
    margin: 25px auto;
    padding: 0 18px;
}

/* PAGE NAVIGATION */

.top-navigation {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 18px;
}

.navigation-links {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.nav-link {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 15px;
    border-radius: 7px;
    text-decoration: none;
    font-size: 13px;
    font-weight: 700;
    transition: .2s ease;
}

.nav-manage {
    color: white;
    background: var(--navy);
}

.nav-manage:hover {
    background: var(--navy-light);
    transform: translateY(-1px);
}

.nav-dashboard {
    color: var(--navy);
    background: white;
    border: 1px solid var(--border);
}

.nav-dashboard:hover {
    border-color: var(--gold);
    color: #8a6513;
}

/* PAGE HEADER */

.page-header {
    position: relative;
    overflow: hidden;
    background: linear-gradient(120deg, var(--navy), var(--navy-light));
    color: white;
    border-radius: 13px;
    padding: 30px;
    margin-bottom: 22px;
    border-bottom: 4px solid var(--gold);
    box-shadow: var(--shadow);
}

.page-header::after {
    content: "";
    position: absolute;
    width: 190px;
    height: 190px;
    right: -55px;
    top: -85px;
    border: 25px solid rgba(255,255,255,.045);
    border-radius: 50%;
}

.header-content {
    position: relative;
    z-index: 1;
}

.header-label {
    display: inline-block;
    color: var(--gold-light);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    margin-bottom: 9px;
}

.page-header h1 {
    margin: 0 0 9px;
    font-size: 26px;
}

.page-header p {
    margin: 0;
    color: #dce5ef;
    font-size: 14px;
    line-height: 1.7;
    max-width: 750px;
}

/* CARDS */

.card {
    background: var(--white);
    border: 1px solid var(--border);
    border-radius: 12px;
    padding: 25px;
    margin-bottom: 22px;
    box-shadow: var(--shadow);
}

.card-heading {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 21px;
}

.section-number {
    width: 34px;
    height: 34px;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #fff5dc;
    color: #85600e;
    border-radius: 9px;
    font-weight: 800;
    font-size: 14px;
}

.card-heading h2 {
    margin: 0;
    color: var(--navy);
    font-size: 18px;
}

.card-description {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.6;
    margin: -10px 0 20px;
}

/* FORMS */

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 17px;
}

.form-group {
    min-width: 0;
    margin-bottom: 15px;
}

.form-group.full {
    grid-column: 1 / -1;
}

label {
    display: block;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 700;
    color: var(--navy);
}

input,
select,
textarea {
    width: 100%;
    padding: 12px 13px;
    border: 1px solid #d6dee8;
    border-radius: 7px;
    outline: none;
    background: white;
    color: var(--text);
    font-size: 14px;
    font-family: inherit;
    transition: border-color .2s, box-shadow .2s;
}

input:focus,
select:focus,
textarea:focus {
    border-color: var(--gold);
    box-shadow: 0 0 0 3px rgba(201,154,36,.13);
}

input[readonly] {
    background: #f7f8fa;
    color: var(--muted);
}

textarea {
    min-height: 95px;
    resize: vertical;
    line-height: 1.5;
}

.help {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.5;
    margin-top: 6px;
}

/* ACADEMIC PERIOD */

.period-box {
    background: #f8fafc;
    border: 1px solid var(--border);
    padding: 19px;
    border-radius: 10px;
    margin: 5px 0 22px;
}

.period-title {
    color: var(--navy);
    font-size: 14px;
    font-weight: 800;
    margin: 0 0 15px;
}

/* INFORMATION NOTE */

.info-note {
    display: flex;
    gap: 10px;
    align-items: flex-start;
    background: #fff9eb;
    border: 1px solid #f1dfb1;
    border-radius: 8px;
    padding: 13px 15px;
    color: #73571a;
    font-size: 12px;
    line-height: 1.6;
    margin-top: 15px;
}

/* QUESTIONS */

.question-card {
    border: 1px solid var(--border);
    border-left: 4px solid var(--gold);
    padding: 20px;
    border-radius: 10px;
    margin-bottom: 17px;
    background: #fff;
}

.question-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 18px;
}

.question-heading h3 {
    margin: 0;
    color: var(--navy);
    font-size: 15px;
}

.question-badge {
    color: #85600e;
    background: #fff5dc;
    padding: 5px 9px;
    border-radius: 5px;
    font-size: 11px;
    font-weight: 700;
}

.option-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 12px;
    align-items: center;
    margin-bottom: 10px;
}

.option-row .correct-choice {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 0;
    font-size: 12px;
    white-space: nowrap;
    color: var(--green);
}

.option-row input[type="radio"] {
    width: auto;
    accent-color: var(--green);
}

/* TOTAL MARKS */

.total-box {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    background: #fff8e8;
    border: 1px solid #f1dfb1;
    color: var(--navy);
    padding: 16px 18px;
    border-radius: 9px;
    margin-top: 20px;
}

.total-box strong {
    font-size: 21px;
    color: #8a6513;
}

/* BUTTONS */

.btn {
    border: none;
    border-radius: 7px;
    padding: 11px 17px;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    transition: .2s ease;
}

.btn-primary {
    background: var(--navy);
    color: white;
}

.btn-primary:hover {
    background: var(--navy-light);
    transform: translateY(-1px);
}

.btn-gold {
    background: var(--gold);
    color: white;
}

.btn-gold:hover {
    background: #ad821a;
    transform: translateY(-1px);
}

.btn-danger {
    background: #fff0ef;
    color: var(--red);
}

.btn-danger:hover {
    background: #fce0dd;
}

.btn-small {
    padding: 8px 12px;
    font-size: 12px;
}

.btn:disabled {
    opacity: .65;
    cursor: not-allowed;
    transform: none;
}

.actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 22px;
}

/* ALERTS */

.alert {
    padding: 15px 18px;
    border-radius: 8px;
    margin-bottom: 18px;
    font-size: 14px;
    line-height: 1.6;
}

.alert.success {
    background: #e8f7ee;
    color: #166534;
    border: 1px solid #b9e7c9;
}

.alert.error {
    background: #fff0ef;
    color: #a3261b;
    border: 1px solid #f2c1bd;
}

/* HISTORY TABLE */

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 720px;
}

th,
td {
    text-align: left;
    padding: 14px 13px;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
    vertical-align: middle;
}

th {
    background: #f3f6fa;
    color: var(--navy);
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .3px;
}

tbody tr:hover {
    background: #fafbfd;
}

.status {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
    text-transform: capitalize;
}

.status.draft {
    background: #fff3d6;
    color: #936300;
}

.status.published {
    background: #e5f6eb;
    color: #176b39;
}

.status.closed {
    background: #fce8e6;
    color: #a12a20;
}

.empty {
    padding: 28px 20px;
    text-align: center;
    color: var(--muted);
    background: #f8fafc;
    border-radius: 8px;
    font-size: 13px;
}

.empty-icon {
    font-size: 28px;
    margin-bottom: 9px;
}

/* RESPONSIVE */

@media(max-width: 750px) {

    .container {
        margin: 18px auto;
        padding: 0 12px;
    }

    .form-grid {
        grid-template-columns: 1fr;
        gap: 0;
    }

    .form-group.full {
        grid-column: auto;
    }

    .card {
        padding: 18px;
    }

    .page-header {
        padding: 22px;
    }

    .page-header h1 {
        font-size: 22px;
    }

    .top-navigation {
        align-items: stretch;
    }

    .navigation-links {
        width: 100%;
    }

    .nav-link {
        flex: 1;
        justify-content: center;
    }

}

@media(max-width: 480px) {

    .question-card {
        padding: 14px;
    }

    .option-row {
        grid-template-columns: 1fr;
        gap: 5px;
    }

    .question-heading {
        align-items: flex-start;
    }

    .actions {
        flex-direction: column;
    }

    .actions .btn {
        width: 100%;
    }

    .total-box {
        align-items: flex-start;
        flex-direction: column;
    }

}

</style>

</head>

<body>

<div class="container">

    <!-- PAGE NAVIGATION -->

    <div class="top-navigation">

        <div class="navigation-links">

            <a href="manage_online_cats.php" class="nav-link nav-manage">
                &larr; Manage Online CAT
            </a>

            <a href="dashboard.php" class="nav-link nav-dashboard">
                Dashboard
            </a>

        </div>

    </div>

    <!-- PAGE HEADER -->

    <div class="page-header">

        <div class="header-content">

            <span class="header-label">
                Learning & Assessments
            </span>

            <h1>Create Online CAT</h1>

            <p>
                Welcome, <?= e($staffUser['full_name']) ?>.
                Prepare objective online assessments for your assigned course units.
                Review your questions and save the assessment as a draft before publishing.
            </p>

        </div>

    </div>

    <?php if ($message): ?>

        <div class="alert success">
            <strong>Success:</strong>
            <?= e($message) ?>

            <?php if ($allocatedCatNumber !== null): ?>
                You can now review and publish it from Manage Online CAT.
            <?php endif; ?>
        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="alert error">
            <strong>Unable to create CAT:</strong>
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <?php if (empty($units)): ?>

        <div class="card">

            <div class="card-heading">
                <div class="section-number">!</div>
                <h2>No Assigned Course Units</h2>
            </div>

            <div class="empty">
                <div class="empty-icon">📚</div>

                You currently have no active course unit assignments.
                Contact the administrator to confirm your teaching assignments.
            </div>

        </div>

    <?php else: ?>

    <form method="POST" id="catForm">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e($csrfToken) ?>"
        >

        <!-- SECTION 1 -->

        <div class="card">

            <div class="card-heading">
                <div class="section-number">1</div>
                <h2>CAT Information</h2>
            </div>

            <div class="form-grid">

                <div class="form-group full">

                    <label for="unit_id">Select Course Unit *</label>

                    <select name="unit_id" id="unit_id" required>

                        <option value="">
                            -- Select Assigned Course Unit --
                        </option>

                        <?php foreach ($units as $unit): ?>

                            <option
                                value="<?= (int)$unit['unit_id'] ?>"
                                <?= $selectedUnitId === (int)$unit['unit_id'] ? 'selected' : '' ?>
                            >
                                <?= e($unit['unit_code']) ?>
                                -
                                <?= e($unit['unit_name']) ?>
                                |
                                <?= e($unit['course_name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <p class="help">
                        Only active course units assigned to you are listed.
                    </p>

                </div>

            </div>

            <div class="period-box">

                <h3 class="period-title">Academic Period</h3>

                <div class="form-grid">

                    <div class="form-group">

                        <label for="academic_year">Academic Year *</label>

                        <select
                            name="academic_year"
                            id="academic_year"
                            required
                        >
                            <option value="">Select academic year</option>
                        </select>

                    </div>

                    <div class="form-group">

                        <label for="intake_month">Intake *</label>

                        <select
                            name="intake_month"
                            id="intake_month"
                            required
                        >
                            <option value="">Select intake</option>
                        </select>

                    </div>

                    <div class="form-group full">

                        <label for="semester">Semester *</label>

                        <select
                            name="semester"
                            id="semester"
                            required
                        >
                            <option value="">Select semester</option>
                        </select>

                    </div>

                </div>

                <p class="help">
                    Academic periods are loaded from active student enrolments
                    for the selected course.
                </p>

            </div>

            <div class="form-grid">

                <div class="form-group full">

                    <label for="title">CAT Title *</label>

                    <input
                        type="text"
                        name="title"
                        id="title"
                        maxlength="255"
                        required
                        placeholder="Example: Introduction to Database Systems CAT"
                        value="<?= e($selectedTitle) ?>"
                    >

                </div>

                <div class="form-group full">

                    <label for="instructions">Instructions for Students</label>

                    <textarea
                        name="instructions"
                        id="instructions"
                        placeholder="Enter instructions students should read before starting the CAT..."
                    ><?= e($selectedInstructions) ?></textarea>

                </div>

                <div class="form-group">

                    <label for="duration_minutes">Duration (Minutes)</label>

                    <input
                        type="number"
                        name="duration_minutes"
                        id="duration_minutes"
                        min="1"
                        max="600"
                        placeholder="Example: 60"
                        value="<?= e($selectedDuration) ?>"
                    >

                    <p class="help">
                        Leave blank if the CAT has no time limit.
                    </p>

                </div>

                <div class="form-group">

                    <label>Initial CAT Status</label>

                    <input
                        type="text"
                        value="Draft - Not available to students"
                        readonly
                    >

                    <p class="help">
                        You will publish the CAT from the management page.
                    </p>

                </div>

                <div class="form-group">

                    <label for="available_from">Opening Date and Time</label>

                    <input
                        type="datetime-local"
                        name="available_from"
                        id="available_from"
                        value="<?= e($selectedFrom) ?>"
                    >

                    <p class="help">
                        Kenya local time (Africa/Nairobi).
                    </p>

                </div>

                <div class="form-group">

                    <label for="available_until">Closing Date and Time</label>

                    <input
                        type="datetime-local"
                        name="available_until"
                        id="available_until"
                        value="<?= e($selectedUntil) ?>"
                    >

                    <p class="help">
                        Students will not be able to start the CAT after closing.
                    </p>

                </div>

            </div>

            <div class="info-note">
                <span>ℹ</span>
                <span>
                    New online CATs are saved as drafts. They are not visible
                    to students until you publish them from the Manage Online CAT page.
                </span>
            </div>

        </div>

        <!-- SECTION 2 -->

        <div class="card">

            <div class="card-heading">
                <div class="section-number">2</div>
                <h2>CAT Questions</h2>
            </div>

            <p class="card-description">
                Add multiple-choice or True/False questions.
                Enter the marks for each question and select exactly one correct answer.
            </p>

            <div id="questionsContainer"></div>

            <button
                type="button"
                class="btn btn-gold"
                id="addQuestion"
            >
                + Add Question
            </button>

            <div class="total-box">
                <span>Total CAT Marks</span>
                <strong id="totalMarks">0.00</strong>
            </div>

            <div class="actions">

                <button
                    type="submit"
                    class="btn btn-primary"
                    id="saveButton"
                >
                    Save CAT as Draft
                </button>

                <a
                    href="manage_online_cats.php"
                    class="btn btn-danger"
                >
                    Cancel
                </a>

            </div>

        </div>

    </form>

    <?php endif; ?>

    <!-- SECTION 3: HISTORY -->

    <div class="card">

        <div class="card-heading">
            <div class="section-number">3</div>
            <h2>Recently Created Online CATs</h2>
        </div>

        <?php if (empty($catHistory)): ?>

            <div class="empty">
                <div class="empty-icon">📝</div>
                You have not created any online CATs yet.
            </div>

        <?php else: ?>

            <div class="table-wrap">

                <table>

                    <thead>
                        <tr>
                            <th>CAT</th>
                            <th>Unit</th>
                            <th>Title</th>
                            <th>Academic Period</th>
                            <th>Marks</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($catHistory as $cat): ?>

                            <tr>

                                <td>
                                    <strong>
                                        CAT <?= (int)$cat['cat_number'] ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= e($cat['unit_code']) ?>
                                    <br>
                                    <span class="help">
                                        <?= e($cat['unit_name']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e($cat['title']) ?>
                                </td>

                                <td>
                                    <?= e($cat['academic_year']) ?>
                                    <br>
                                    <span class="help">
                                        <?= e($cat['intake_month'] ?: 'All Intakes') ?>
                                        -
                                        <?= e($cat['semester']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= number_format((float)$cat['total_marks'], 2) ?>
                                </td>

                                <td>
                                    <span class="status <?= e($cat['cat_status']) ?>">
                                        <?= e($cat['cat_status']) ?>
                                    </span>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </div>

</div>

<script>

/*
|--------------------------------------------------------------------------
| ACADEMIC PERIOD SELECTION
|--------------------------------------------------------------------------
*/

const periodsByUnit = <?= $periodJson ?: '{}' ?>;

const unitSelect = document.getElementById('unit_id');

const yearSelect = document.getElementById('academic_year');
const intakeSelect = document.getElementById('intake_month');
const semesterSelect = document.getElementById('semester');

const previousYear = <?= json_encode($selectedAcademicYear) ?>;
const previousIntake = <?= json_encode($selectedIntake) ?>;
const previousSemester = <?= json_encode($selectedSemester) ?>;

function addSelectOption(select, value, label, selected = false) {

    const option = document.createElement('option');

    option.value = value;
    option.textContent = label;
    option.selected = selected;

    select.appendChild(option);
}

function updateAcademicPeriods() {

    if (!unitSelect) return;

    yearSelect.innerHTML = '';
    intakeSelect.innerHTML = '';
    semesterSelect.innerHTML = '';

    addSelectOption(yearSelect, '', 'Select academic year');
    addSelectOption(intakeSelect, '', 'Select intake');
    addSelectOption(semesterSelect, '', 'Select semester');

    const unitId = unitSelect.value;
    const periods = periodsByUnit[unitId] || [];

    const years = [...new Set(
        periods.map(p => p.academic_year)
    )];

    years.forEach(year => {

        addSelectOption(
            yearSelect,
            year,
            year,
            year === previousYear
        );

    });

    updateIntakesAndSemesters();
}

function updateIntakesAndSemesters() {

    const unitId = unitSelect.value;
    const year = yearSelect.value;

    const periods = periodsByUnit[unitId] || [];

    const matching = periods.filter(p =>
        p.academic_year === year
    );

    intakeSelect.innerHTML = '';
    semesterSelect.innerHTML = '';

    addSelectOption(intakeSelect, '', 'Select intake');
    addSelectOption(semesterSelect, '', 'Select semester');

    const intakes = [...new Set(
        matching.map(p => p.intake_month || '')
    )];

    intakes.forEach(intake => {

        addSelectOption(
            intakeSelect,
            intake,
            intake || 'All Intakes',
            intake === previousIntake
        );

    });

    updateSemesters();
}

function updateSemesters() {

    const unitId = unitSelect.value;
    const year = yearSelect.value;
    const intake = intakeSelect.value;

    const periods = periodsByUnit[unitId] || [];

    const matching = periods.filter(p =>
        p.academic_year === year &&
        (p.intake_month || '') === intake
    );

    semesterSelect.innerHTML = '';

    addSelectOption(
        semesterSelect,
        '',
        'Select semester'
    );

    const semesters = [...new Set(
        matching.map(p => p.semester)
    )];

    semesters.forEach(semester => {

        addSelectOption(
            semesterSelect,
            semester,
            semester,
            semester === previousSemester
        );

    });
}

if (unitSelect) {

    unitSelect.addEventListener('change', () => {
        updateAcademicPeriods();
    });

    yearSelect.addEventListener('change', () => {
        updateIntakesAndSemesters();
    });

    intakeSelect.addEventListener('change', () => {
        updateSemesters();
    });

    updateAcademicPeriods();
}

/*
|--------------------------------------------------------------------------
| QUESTION BUILDER
|--------------------------------------------------------------------------
*/

const questionsContainer = document.getElementById('questionsContainer');

let questionCounter = 0;

function createQuestion(index) {

    const card = document.createElement('div');

    card.className = 'question-card';
    card.dataset.index = index;

    card.innerHTML = `

        <div class="question-heading">

            <h3>Question ${index + 1}</h3>

            <button
                type="button"
                class="btn btn-danger btn-small remove-question"
            >
                Remove Question
            </button>

        </div>

        <div class="form-grid">

            <div class="form-group full">

                <label>Question *</label>

                <textarea
                    name="questions[${index}][text]"
                    required
                    placeholder="Enter your question..."
                ></textarea>

            </div>

            <div class="form-group">

                <label>Question Type</label>

                <select
                    name="questions[${index}][type]"
                    class="question-type"
                >

                    <option value="multiple_choice">
                        Multiple Choice
                    </option>

                    <option value="true_false">
                        True / False
                    </option>

                </select>

            </div>

            <div class="form-group">

                <label>Question Marks *</label>

                <input
                    type="number"
                    name="questions[${index}][marks]"
                    class="question-marks"
                    min="0.01"
                    max="100"
                    step="0.01"
                    value="1"
                    required
                >

            </div>

            <div class="form-group full">

                <label>Explanation (Optional)</label>

                <textarea
                    name="questions[${index}][explanation]"
                    placeholder="Explain why the correct answer is correct..."
                ></textarea>

            </div>

            <div class="form-group full">

                <label>Answer Options</label>

                <div class="options-container"></div>

                <p class="help">
                    Select the radio button beside the correct answer.
                </p>

            </div>

        </div>

    `;

    const typeSelect = card.querySelector('.question-type');

    const optionsContainer = card.querySelector('.options-container');

    function renderOptions() {

        const type = typeSelect.value;

        optionsContainer.innerHTML = '';

        const optionLabels = type === 'true_false'
            ? ['True', 'False']
            : ['', '', '', ''];

        optionLabels.forEach((defaultValue, optionIndex) => {

            const row = document.createElement('div');

            row.className = 'option-row';

            row.innerHTML = `

                <input
                    type="text"
                    name="questions[${index}][options][]"
                    placeholder="Option ${optionIndex + 1}"
                    required
                >

                <label class="correct-choice">

                    <input
                        type="radio"
                        name="questions[${index}][correct]"
                        value="${optionIndex}"
                        ${optionIndex === 0 ? 'required' : ''}
                    >

                    Correct Answer

                </label>

            `;

            const input = row.querySelector('input[type="text"]');

            if (defaultValue !== '') {
                input.value = defaultValue;
                input.readOnly = true;
            }

            optionsContainer.appendChild(row);

        });
    }

    typeSelect.addEventListener('change', renderOptions);

    card.querySelector('.remove-question').addEventListener('click', () => {

        card.remove();

        renumberQuestions();
        calculateTotalMarks();

    });

    card.querySelector('.question-marks').addEventListener(
        'input',
        calculateTotalMarks
    );

    renderOptions();

    return card;
}

function renumberQuestions() {

    const cards = questionsContainer.querySelectorAll('.question-card');

    cards.forEach((card, index) => {

        card.querySelector('.question-heading h3').textContent =
            'Question ' + (index + 1);

    });

}

function calculateTotalMarks() {

    let total = 0;

    document.querySelectorAll('.question-marks').forEach(input => {

        const marks = parseFloat(input.value);

        if (!isNaN(marks)) {
            total += marks;
        }

    });

    document.getElementById('totalMarks').textContent =
        total.toFixed(2);
}

if (questionsContainer) {

    document.getElementById('addQuestion').addEventListener('click', () => {

        questionsContainer.appendChild(
            createQuestion(questionCounter)
        );

        questionCounter++;

        renumberQuestions();
        calculateTotalMarks();

    });

    document.getElementById('catForm').addEventListener(
        'submit',
        function(event) {

            const cards = questionsContainer.querySelectorAll('.question-card');

            if (cards.length === 0) {

                event.preventDefault();

                alert('Please add at least one question.');

                return;
            }

            const total = parseFloat(
                document.getElementById('totalMarks').textContent
            );

            if (total <= 0) {

                event.preventDefault();

                alert('The CAT must have marks greater than zero.');

                return;
            }

            const button = document.getElementById('saveButton');

            button.disabled = true;
            button.textContent = 'Saving CAT...';

        }
    );

    // Start with one question.
    questionsContainer.appendChild(
        createQuestion(questionCounter)
    );

    questionCounter++;

    calculateTotalMarks();
}

</script>

</body>
</html>
```