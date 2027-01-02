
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

$selectedUnitId = filter_input(INPUT_GET, 'unit_id', FILTER_VALIDATE_INT);
$selectedYear = trim($_GET['academic_year'] ?? '');
$selectedIntake = trim($_GET['intake_month'] ?? '');
$selectedSemester = trim($_GET['semester'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $selectedUnitId = filter_var(
        $_POST['unit_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $selectedYear = trim($_POST['academic_year'] ?? '');
    $selectedIntake = trim($_POST['intake_month'] ?? '');
    $selectedSemester = trim($_POST['semester'] ?? '');
}

/*
|--------------------------------------------------------------------------
| 1. LOAD LECTURER'S ACTIVE ASSIGNED UNITS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT DISTINCT
        cu.id AS unit_id,
        cu.unit_code,
        cu.unit_name,
        cu.semester AS unit_semester,
        c.id AS course_id,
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

    ORDER BY c.course_name, cu.semester, cu.unit_name
");

$stmt->execute([$staffProfileId]);

$assignedUnits = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| 2. IDENTIFY SELECTED UNIT
|--------------------------------------------------------------------------
*/

$selectedUnit = null;

foreach ($assignedUnits as $unit) {

    if ((int)$unit['unit_id'] === (int)$selectedUnitId) {

        $selectedUnit = $unit;
        break;
    }
}

if ($selectedUnitId && !$selectedUnit) {

    $error = 'The selected unit is not assigned to your staff account.';
    $selectedUnitId = null;
}

/*
|--------------------------------------------------------------------------
| 3. LOAD ACADEMIC PERIODS
|--------------------------------------------------------------------------
*/

$periods = [];

if ($selectedUnit) {

    $stmt = $pdo->prepare("
        SELECT DISTINCT
            academic_year,
            COALESCE(intake_month, '') AS intake_month,
            semester
        FROM enrolments
        WHERE course_id = ?
          AND enrolment_status = 'active'
          AND academic_year IS NOT NULL
          AND semester IS NOT NULL
        ORDER BY academic_year DESC, intake_month, semester
    ");

    $stmt->execute([$selectedUnit['course_id']]);

    $periods = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$selectedPeriod = null;

foreach ($periods as $period) {

    if (
        (string)$period['academic_year'] === $selectedYear &&
        (string)$period['intake_month'] === $selectedIntake &&
        (string)$period['semester'] === $selectedSemester
    ) {

        $selectedPeriod = $period;
        break;
    }
}

/*
|--------------------------------------------------------------------------
| 4. BUILD VISIBLE UNIT DROPDOWN
|--------------------------------------------------------------------------
*/

$units = $assignedUnits;

if ($selectedPeriod) {

    $stmt = $pdo->prepare("
        SELECT DISTINCT unit_id
        FROM unit_mark_submissions
        WHERE lecturer_staff_id = ?
          AND academic_year = ?
          AND COALESCE(intake_month, '') = ?
          AND semester = ?
          AND submission_status IN (
              'submitted',
              'approved',
              'published'
          )
    ");

    $stmt->execute([
        $staffProfileId,
        $selectedYear,
        $selectedIntake,
        $selectedSemester
    ]);

    $hiddenUnitIds = array_map(
        'intval',
        $stmt->fetchAll(PDO::FETCH_COLUMN)
    );

    $units = array_values(array_filter(
        $assignedUnits,
        function ($unit) use ($hiddenUnitIds) {

            return !in_array(
                (int)$unit['unit_id'],
                $hiddenUnitIds,
                true
            );
        }
    ));
}

/*
|--------------------------------------------------------------------------
| 5. LOAD ACTIVE STUDENTS
|--------------------------------------------------------------------------
*/

$students = [];

if ($selectedUnit && $selectedPeriod) {

    $stmt = $pdo->prepare("
        SELECT
            e.id AS enrolment_id,
            sp.id AS student_id,
            sp.admission_number,
            u.full_name
        FROM enrolments e

        INNER JOIN student_profiles sp
            ON sp.id = e.student_id

        INNER JOIN users u
            ON u.id = sp.user_id

        WHERE e.course_id = ?
          AND e.academic_year = ?
          AND COALESCE(e.intake_month, '') = ?
          AND e.semester = ?
          AND e.enrolment_status = 'active'

        ORDER BY u.full_name
    ");

    $stmt->execute([
        $selectedUnit['course_id'],
        $selectedYear,
        $selectedIntake,
        $selectedSemester
    ]);

    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| 6. RETRIEVE EXISTING MARKS SUBMISSION
|--------------------------------------------------------------------------
*/

$submission = null;
$submissionId = 0;
$canEdit = false;

if ($selectedUnit && $selectedPeriod) {

    $stmt = $pdo->prepare("
        SELECT *
        FROM unit_mark_submissions
        WHERE unit_id = ?
          AND lecturer_staff_id = ?
          AND academic_year = ?
          AND COALESCE(intake_month, '') = ?
          AND semester = ?
        LIMIT 1
    ");

    $stmt->execute([
        $selectedUnitId,
        $staffProfileId,
        $selectedYear,
        $selectedIntake,
        $selectedSemester
    ]);

    $submission = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($submission) {

        $submissionId = (int)$submission['id'];

        $canEdit = in_array(
            $submission['submission_status'],
            ['draft', 'returned'],
            true
        );

    } else {

        $canEdit = true;
    }
}

/*
|--------------------------------------------------------------------------
| 7. LOAD ONLINE CAT NUMBERS FOR THIS PERIOD
|--------------------------------------------------------------------------
|
| Online CATs reserve their CAT numbers even while in draft.
| Only published or closed online CATs can contribute marks.
|
|--------------------------------------------------------------------------
*/

$onlineCatNumbers = [];
$onlineCatIds = [];

if ($selectedUnit && $selectedPeriod) {

    $stmt = $pdo->prepare("
        SELECT
            id,
            cat_number,
            cat_status,
            total_marks
        FROM online_cats
        WHERE unit_id = ?
          AND academic_year = ?
          AND COALESCE(intake_month, '') = ?
          AND semester = ?
        ORDER BY cat_number
    ");

    $stmt->execute([
        $selectedUnitId,
        $selectedYear,
        $selectedIntake,
        $selectedSemester
    ]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $onlineCat) {

        $number = (int)$onlineCat['cat_number'];

        if ($number < 1 || $number > 20) {
            continue;
        }

        $onlineCatNumbers[$number] = true;
        $onlineCatIds[$number] = (int)$onlineCat['id'];
    }
}

/*
|--------------------------------------------------------------------------
| 8. SYNCHRONISE ONLINE CAT RESULTS
|--------------------------------------------------------------------------
|
| Important:
| - Do not create empty marks submissions.
| - Only submitted/marked attempts are synchronised.
| - Use the latest submitted attempt for each student.
| - In-progress attempts are ignored.
| - Online marks are converted to a score out of 30.
| - Existing manual marks are never overwritten.
| - Locked submissions are never modified.
|
|--------------------------------------------------------------------------
*/

if (
    $selectedUnit &&
    $selectedPeriod &&
    !empty($students)
) {

    $activeEnrolmentIds = array_map(
        'intval',
        array_column($students, 'enrolment_id')
    );

    $activeEnrolmentLookup = array_fill_keys(
        $activeEnrolmentIds,
        true
    );

    $stmt = $pdo->prepare("
        SELECT
            a.id AS attempt_id,
            a.enrolment_id,
            a.marks_obtained,
            COALESCE(
                NULLIF(a.total_marks, 0),
                oc.total_marks
            ) AS total_marks,
            oc.id AS online_cat_id,
            oc.cat_number

        FROM online_cat_attempts a

        INNER JOIN online_cats oc
            ON oc.id = a.online_cat_id

        WHERE oc.unit_id = ?
          AND oc.academic_year = ?
          AND COALESCE(oc.intake_month, '') = ?
          AND oc.semester = ?
          AND oc.cat_status IN ('published', 'closed')
          AND a.attempt_status IN ('submitted', 'marked')
          AND a.submitted_at IS NOT NULL
          AND a.marks_obtained IS NOT NULL

          AND NOT EXISTS (
              SELECT 1
              FROM online_cat_attempts newer

              WHERE newer.online_cat_id = a.online_cat_id
                AND newer.enrolment_id = a.enrolment_id
                AND newer.attempt_number > a.attempt_number
                AND newer.attempt_status IN ('submitted', 'marked')
                AND newer.submitted_at IS NOT NULL
                AND newer.marks_obtained IS NOT NULL
          )

        ORDER BY oc.cat_number, a.enrolment_id
    ");

    $stmt->execute([
        $selectedUnitId,
        $selectedYear,
        $selectedIntake,
        $selectedSemester
    ]);

    $onlineAttempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * Keep only attempts belonging to currently active students.
     */

    $eligibleAttempts = [];

    foreach ($onlineAttempts as $attempt) {

        $enrolmentId = (int)$attempt['enrolment_id'];

        if (!isset($activeEnrolmentLookup[$enrolmentId])) {
            continue;
        }

        $totalMarks = (float)$attempt['total_marks'];

        if ($totalMarks <= 0) {
            continue;
        }

        $eligibleAttempts[] = $attempt;
    }

    /*
     * Create a marks submission only when an eligible online
     * attempt actually exists.
     */

    if (!empty($eligibleAttempts)) {

        if (!$submission) {

            $stmt = $pdo->prepare("
                INSERT INTO unit_mark_submissions
                (
                    unit_id,
                    lecturer_staff_id,
                    academic_year,
                    intake_month,
                    semester,
                    submission_status
                )
                VALUES (?, ?, ?, ?, ?, 'draft')
            ");

            $stmt->execute([
                $selectedUnitId,
                $staffProfileId,
                $selectedYear,
                $selectedIntake,
                $selectedSemester
            ]);

            $submissionId = (int)$pdo->lastInsertId();

            $stmt = $pdo->prepare("
                SELECT *
                FROM unit_mark_submissions
                WHERE id = ?
                LIMIT 1
            ");

            $stmt->execute([$submissionId]);

            $submission = $stmt->fetch(PDO::FETCH_ASSOC);

        }

        $canEdit = $submission && in_array(
            $submission['submission_status'],
            ['draft', 'returned'],
            true
        );

        if ($canEdit && $submissionId > 0) {

            try {

                $pdo->beginTransaction();

                $findItem = $pdo->prepare("
                    SELECT id
                    FROM unit_mark_submission_items
                    WHERE submission_id = ?
                      AND enrolment_id = ?
                    LIMIT 1
                ");

                $insertItem = $pdo->prepare("
                    INSERT INTO unit_mark_submission_items
                    (
                        submission_id,
                        enrolment_id,
                        final_marks,
                        final_max_marks,
                        cat_average,
                        overall_marks,
                        grade,
                        remarks
                    )
                    VALUES (?, ?, NULL, 100, NULL, NULL, NULL, NULL)
                ");

                $findCatScore = $pdo->prepare("
                    SELECT
                        id,
                        score_source
                    FROM unit_mark_cat_scores
                    WHERE submission_item_id = ?
                      AND cat_number = ?
                    LIMIT 1
                ");

                $insertOnlineScore = $pdo->prepare("
                    INSERT INTO unit_mark_cat_scores
                    (
                        submission_item_id,
                        cat_number,
                        marks_obtained,
                        max_marks,
                        score_source,
                        online_cat_id
                    )
                    VALUES (?, ?, ?, 30, 'online', ?)
                ");

                $updateOnlineScore = $pdo->prepare("
                    UPDATE unit_mark_cat_scores
                    SET
                        marks_obtained = ?,
                        max_marks = 30,
                        score_source = 'online',
                        online_cat_id = ?
                    WHERE id = ?
                      AND score_source = 'online'
                ");

                foreach ($eligibleAttempts as $attempt) {

                    $enrolmentId = (int)$attempt['enrolment_id'];
                    $catNumber = (int)$attempt['cat_number'];

                    if ($catNumber < 1 || $catNumber > 20) {
                        continue;
                    }

                    $attemptTotal = (float)$attempt['total_marks'];

                    if ($attemptTotal <= 0) {
                        continue;
                    }

                    $attemptMarks = (float)$attempt['marks_obtained'];

                    $attemptMarks = max(
                        0,
                        min($attemptTotal, $attemptMarks)
                    );

                    $convertedMarks = round(
                        ($attemptMarks / $attemptTotal) * 30,
                        2
                    );

                    $findItem->execute([
                        $submissionId,
                        $enrolmentId
                    ]);

                    $itemId = $findItem->fetchColumn();

                    if (!$itemId) {

                        $insertItem->execute([
                            $submissionId,
                            $enrolmentId
                        ]);

                        $itemId = (int)$pdo->lastInsertId();

                    } else {

                        $itemId = (int)$itemId;
                    }

                    $findCatScore->execute([
                        $itemId,
                        $catNumber
                    ]);

                    $existingScore = $findCatScore->fetch(PDO::FETCH_ASSOC);

                    /*
                     * Never overwrite a manually entered CAT score.
                     */

                    if (
                        $existingScore &&
                        $existingScore['score_source'] === 'manual'
                    ) {
                        continue;
                    }

                    if ($existingScore) {

                        $updateOnlineScore->execute([
                            $convertedMarks,
                            (int)$attempt['online_cat_id'],
                            (int)$existingScore['id']
                        ]);

                    } else {

                        $insertOnlineScore->execute([
                            $itemId,
                            $catNumber,
                            $convertedMarks,
                            (int)$attempt['online_cat_id']
                        ]);
                    }
                }

                /*
                 * Recalculate CAT averages using both manual
                 * and online scores.
                 */

                $recalculateItems = $pdo->prepare("
                    SELECT
                        umi.id,
                        umi.final_marks,
                        AVG(ucs.marks_obtained) AS cat_average
                    FROM unit_mark_submission_items umi

                    LEFT JOIN unit_mark_cat_scores ucs
                        ON ucs.submission_item_id = umi.id

                    WHERE umi.submission_id = ?

                    GROUP BY
                        umi.id,
                        umi.final_marks
                ");

                $recalculateItems->execute([$submissionId]);

                $updateCalculatedItem = $pdo->prepare("
                    UPDATE unit_mark_submission_items
                    SET
                        cat_average = ?,
                        overall_marks = ?,
                        grade = ?,
                        remarks = ?
                    WHERE id = ?
                ");

                foreach (
                    $recalculateItems->fetchAll(PDO::FETCH_ASSOC)
                    as $calculated
                ) {

                    $catAverage = $calculated['cat_average'] !== null
                        ? (float)$calculated['cat_average']
                        : null;

                    $finalMark = $calculated['final_marks'] !== null
                        ? (float)$calculated['final_marks']
                        : null;

                    $overall = null;
                    $grade = null;
                    $remarks = null;

                    if (
                        $catAverage !== null &&
                        $finalMark !== null
                    ) {

                        $overall = round(
                            (($catAverage / 30) * 100 * 0.30)
                            + ($finalMark * 0.70),
                            2
                        );

                        if ($overall < 40) {

                            $grade = 'FAIL';
                            $remarks = 'Fail';

                        } elseif ($overall < 60) {

                            $grade = 'PASS';
                            $remarks = 'Pass';

                        } elseif ($overall < 70) {

                            $grade = 'CREDIT';
                            $remarks = 'Credit';

                        } else {

                            $grade = 'DISTINCTION';
                            $remarks = 'Distinction';
                        }
                    }

                    $updateCalculatedItem->execute([
                        $catAverage,
                        $overall,
                        $grade,
                        $remarks,
                        (int)$calculated['id']
                    ]);
                }

                $pdo->commit();

            } catch (Throwable $exception) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    'Online CAT synchronisation error: ' .
                    $exception->getMessage()
                );

                $error = 'Online CAT marks could not be synchronised. Please refresh the page or contact the administrator.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| 9. REFRESH SUBMISSION AFTER ONLINE SYNCHRONISATION
|--------------------------------------------------------------------------
*/

if ($selectedUnit && $selectedPeriod) {

    $stmt = $pdo->prepare("
        SELECT *
        FROM unit_mark_submissions
        WHERE unit_id = ?
          AND lecturer_staff_id = ?
          AND academic_year = ?
          AND COALESCE(intake_month, '') = ?
          AND semester = ?
        LIMIT 1
    ");

    $stmt->execute([
        $selectedUnitId,
        $staffProfileId,
        $selectedYear,
        $selectedIntake,
        $selectedSemester
    ]);

    $submission = $stmt->fetch(PDO::FETCH_ASSOC);

    $submissionId = $submission
        ? (int)$submission['id']
        : 0;

    $canEdit = !$submission || in_array(
        $submission['submission_status'],
        ['draft', 'returned'],
        true
    );
}

/*
|--------------------------------------------------------------------------
| 10. PROCESS DRAFT SAVING AND MARKS SUBMISSION
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {

    if (
        !isset($_POST['csrf_token']) ||
        !is_string($_POST['csrf_token']) ||
        !hash_equals($csrfToken, $_POST['csrf_token'])
    ) {

        $error = 'Invalid security token. Please refresh the page.';

    } elseif (!$selectedUnit || !$selectedPeriod) {

        $error = 'Please select a valid assigned unit and academic period.';

    } else {

        $action = $_POST['action'] ?? '';

        if (!in_array($action, ['save_draft', 'submit_marks'], true)) {

            $error = 'Invalid submission action.';

        } elseif (!$canEdit) {

            $error = 'This submission is locked and cannot be edited.';

        } elseif (empty($students)) {

            $error = 'There are no active students enrolled in this academic period.';

        } else {

            $catCount = filter_var(
                $_POST['cat_count'] ?? 1,
                FILTER_VALIDATE_INT
            );

            if ($catCount === false || $catCount < 1 || $catCount > 20) {

                $error = 'The number of CATs must be between 1 and 20.';

            } else {

                /*
                 * Do not allow the lecturer to reduce the CAT count
                 * below a number already reserved by an online CAT.
                 */

                $highestOnlineCat = !empty($onlineCatNumbers)
                    ? max(array_keys($onlineCatNumbers))
                    : 0;

                if ($catCount < $highestOnlineCat) {

                    $error = 'The CAT count cannot be lower than the highest online CAT number.';

                } else {

                    try {

                        $pdo->beginTransaction();

                        /*
                         * Verify active lecturer assignment again.
                         */

                        $stmt = $pdo->prepare("
                            SELECT scua.id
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
                            FOR UPDATE
                        ");

                        $stmt->execute([
                            $staffProfileId,
                            $selectedUnitId
                        ]);

                        if (!$stmt->fetchColumn()) {

                            throw new Exception(
                                'Your active assignment for this unit could not be verified.'
                            );
                        }

                        /*
                         * Confirm active enrolments still exist.
                         */

                        $stmt = $pdo->prepare("
                            SELECT COUNT(*)
                            FROM enrolments
                            WHERE course_id = ?
                              AND academic_year = ?
                              AND COALESCE(intake_month, '') = ?
                              AND semester = ?
                              AND enrolment_status = 'active'
                        ");

                        $stmt->execute([
                            $selectedUnit['course_id'],
                            $selectedYear,
                            $selectedIntake,
                            $selectedSemester
                        ]);

                        if ((int)$stmt->fetchColumn() === 0) {

                            throw new Exception(
                                'No active enrolments were found for the selected academic period.'
                            );
                        }

                        /*
                         * Get or create marks submission.
                         */

                        $stmt = $pdo->prepare("
                            SELECT id, submission_status
                            FROM unit_mark_submissions
                            WHERE unit_id = ?
                              AND lecturer_staff_id = ?
                              AND academic_year = ?
                              AND COALESCE(intake_month, '') = ?
                              AND semester = ?
                            LIMIT 1
                            FOR UPDATE
                        ");

                        $stmt->execute([
                            $selectedUnitId,
                            $staffProfileId,
                            $selectedYear,
                            $selectedIntake,
                            $selectedSemester
                        ]);

                        $existingSubmission = $stmt->fetch(PDO::FETCH_ASSOC);

                        if ($existingSubmission) {

                            $submissionId = (int)$existingSubmission['id'];

                            if (!in_array(
                                $existingSubmission['submission_status'],
                                ['draft', 'returned'],
                                true
                            )) {

                                throw new Exception(
                                    'This submission has already been submitted, approved or published.'
                                );
                            }

                        } else {

                            $stmt = $pdo->prepare("
                                INSERT INTO unit_mark_submissions
                                (
                                    unit_id,
                                    lecturer_staff_id,
                                    academic_year,
                                    intake_month,
                                    semester,
                                    submission_status
                                )
                                VALUES (?, ?, ?, ?, ?, 'draft')
                            ");

                            $stmt->execute([
                                $selectedUnitId,
                                $staffProfileId,
                                $selectedYear,
                                $selectedIntake,
                                $selectedSemester
                            ]);

                            $submissionId = (int)$pdo->lastInsertId();
                        }

                        $postedCats = $_POST['cat_marks'] ?? [];
                        $postedFinals = $_POST['final_marks'] ?? [];

                        if (
                            !is_array($postedCats) ||
                            !is_array($postedFinals)
                        ) {

                            throw new Exception('Invalid marks data received.');
                        }

                        /*
                         * Prepare database statements.
                         */

                        $findItem = $pdo->prepare("
                            SELECT id
                            FROM unit_mark_submission_items
                            WHERE submission_id = ?
                              AND enrolment_id = ?
                            LIMIT 1
                        ");

                        $insertItem = $pdo->prepare("
                            INSERT INTO unit_mark_submission_items
                            (
                                submission_id,
                                enrolment_id,
                                final_marks,
                                final_max_marks,
                                cat_average,
                                overall_marks,
                                grade,
                                remarks
                            )
                            VALUES (?, ?, NULL, 100, NULL, NULL, NULL, NULL)
                        ");

                        $findCatScore = $pdo->prepare("
                            SELECT id, score_source
                            FROM unit_mark_cat_scores
                            WHERE submission_item_id = ?
                              AND cat_number = ?
                            LIMIT 1
                        ");

                        $insertManualCat = $pdo->prepare("
                            INSERT INTO unit_mark_cat_scores
                            (
                                submission_item_id,
                                cat_number,
                                marks_obtained,
                                max_marks,
                                score_source,
                                online_cat_id
                            )
                            VALUES (?, ?, ?, 30, 'manual', NULL)
                        ");

                        $updateManualCat = $pdo->prepare("
                            UPDATE unit_mark_cat_scores
                            SET
                                marks_obtained = ?,
                                max_marks = 30,
                                score_source = 'manual',
                                online_cat_id = NULL
                            WHERE id = ?
                              AND score_source = 'manual'
                        ");

                        $deleteManualCat = $pdo->prepare("
                            DELETE FROM unit_mark_cat_scores
                            WHERE submission_item_id = ?
                              AND cat_number = ?
                              AND score_source = 'manual'
                        ");

                        $getAllCats = $pdo->prepare("
                            SELECT
                                cat_number,
                                marks_obtained,
                                score_source
                            FROM unit_mark_cat_scores
                            WHERE submission_item_id = ?
                            ORDER BY cat_number
                        ");

                        $updateItem = $pdo->prepare("
                            UPDATE unit_mark_submission_items
                            SET
                                final_marks = ?,
                                final_max_marks = 100,
                                cat_average = ?,
                                overall_marks = ?,
                                grade = ?,
                                remarks = ?
                            WHERE id = ?
                        ");

                        /*
                         * Process every active student.
                         */

                        foreach ($students as $student) {

                            $enrolmentId = (int)$student['enrolment_id'];

                            $finalRaw = trim(
                                (string)($postedFinals[$enrolmentId] ?? '')
                            );

                            $finalMark = null;

                            if ($finalRaw !== '') {

                                if (!is_numeric($finalRaw)) {

                                    throw new Exception(
                                        'Invalid final examination mark for ' .
                                        $student['full_name']
                                    );
                                }

                                $finalMark = (float)$finalRaw;

                                if ($finalMark < 0 || $finalMark > 100) {

                                    throw new Exception(
                                        'Final examination marks must be between 0 and 100.'
                                    );
                                }
                            }

                            /*
                             * Find or create student's mark item.
                             */

                            $findItem->execute([
                                $submissionId,
                                $enrolmentId
                            ]);

                            $itemId = $findItem->fetchColumn();

                            if (!$itemId) {

                                $insertItem->execute([
                                    $submissionId,
                                    $enrolmentId
                                ]);

                                $itemId = (int)$pdo->lastInsertId();

                            } else {

                                $itemId = (int)$itemId;
                            }

                            /*
                             * Save only manual CAT marks.
                             *
                             * Online CAT columns are reserved and cannot
                             * be edited through this form.
                             */

                            for (
                                $catNumber = 1;
                                $catNumber <= $catCount;
                                $catNumber++
                            ) {

                                if (isset($onlineCatNumbers[$catNumber])) {
                                    continue;
                                }

                                $raw = trim(
                                    (string)(
                                        $postedCats[$enrolmentId][$catNumber] ?? ''
                                    )
                                );

                                if ($raw === '') {

                                    $deleteManualCat->execute([
                                        $itemId,
                                        $catNumber
                                    ]);

                                    continue;
                                }

                                if (!is_numeric($raw)) {

                                    throw new Exception(
                                        'Invalid CAT mark for ' .
                                        $student['full_name']
                                    );
                                }

                                $mark = (float)$raw;

                                if ($mark < 0 || $mark > 30) {

                                    throw new Exception(
                                        'Each CAT mark must be between 0 and 30. Please check the marks for ' .
                                        $student['full_name']
                                    );
                                }

                                $findCatScore->execute([
                                    $itemId,
                                    $catNumber
                                ]);

                                $existingScore = $findCatScore->fetch(PDO::FETCH_ASSOC);

                                if (
                                    $existingScore &&
                                    $existingScore['score_source'] === 'online'
                                ) {

                                    throw new Exception(
                                        'CAT ' . $catNumber .
                                        ' is an online CAT and cannot be changed manually.'
                                    );
                                }

                                if ($existingScore) {

                                    $updateManualCat->execute([
                                        $mark,
                                        (int)$existingScore['id']
                                    ]);

                                } else {

                                    $insertManualCat->execute([
                                        $itemId,
                                        $catNumber,
                                        $mark
                                    ]);
                                }
                            }

                            /*
                             * Retrieve ALL CAT scores.
                             * This includes manual and online CATs.
                             */

                            $getAllCats->execute([$itemId]);

                            $allCatRows = $getAllCats->fetchAll(PDO::FETCH_ASSOC);

                            $catScores = [];

                            foreach ($allCatRows as $catRow) {

                                $number = (int)$catRow['cat_number'];

                                if ($number > $catCount) {
                                    continue;
                                }

                                $catScores[$number] = (float)$catRow['marks_obtained'];
                            }

                            /*
                             * Check that every CAT has a mark before
                             * allowing final submission.
                             */

                            if ($action === 'submit_marks') {

                                for (
                                    $catNumber = 1;
                                    $catNumber <= $catCount;
                                    $catNumber++
                                ) {

                                    if (!array_key_exists($catNumber, $catScores)) {

                                        throw new Exception(
                                            'CAT ' . $catNumber .
                                            ' is missing a mark for ' .
                                            $student['full_name'] .
                                            '. Ensure the online CAT has been submitted or enter the manual CAT mark.'
                                        );
                                    }
                                }
                            }

                            /*
                             * Calculate CAT average using all CAT scores.
                             */

                            $catAverage = null;

                            if (!empty($catScores)) {

                                $catAverage = array_sum($catScores)
                                    / count($catScores);
                            }

                            /*
                             * Final examination mark is compulsory
                             * when submitting the marks.
                             */

                            if (
                                $action === 'submit_marks' &&
                                $finalMark === null
                            ) {

                                throw new Exception(
                                    'Enter the final examination mark for ' .
                                    $student['full_name'] .
                                    ' before submitting.'
                                );
                            }

                            /*
                             * Calculate weighted overall result.
                             */

                            $overall = null;
                            $grade = null;
                            $remarks = null;

                            if (
                                $catAverage !== null &&
                                $finalMark !== null
                            ) {

                                $catPercentage = ($catAverage / 30) * 100;

                                $catContribution = $catPercentage * 0.30;

                                $finalContribution = $finalMark * 0.70;

                                $overall = round(
                                    $catContribution + $finalContribution,
                                    2
                                );

                                if ($overall < 40) {

                                    $grade = 'FAIL';
                                    $remarks = 'Fail';

                                } elseif ($overall < 60) {

                                    $grade = 'PASS';
                                    $remarks = 'Pass';

                                } elseif ($overall < 70) {

                                    $grade = 'CREDIT';
                                    $remarks = 'Credit';

                                } else {

                                    $grade = 'DISTINCTION';
                                    $remarks = 'Distinction';
                                }
                            }

                            /*
                             * Update student's marks record.
                             */

                            $updateItem->execute([
                                $finalMark,
                                $catAverage,
                                $overall,
                                $grade,
                                $remarks,
                                $itemId
                            ]);
                        }

                        /*
                         * Update submission status.
                         */

                        if ($action === 'submit_marks') {

                            $stmt = $pdo->prepare("
                                UPDATE unit_mark_submissions
                                SET
                                    submission_status = 'submitted',
                                    submitted_at = NOW(),
                                    reviewed_by = NULL,
                                    reviewed_at = NULL,
                                    published_by = NULL,
                                    published_at = NULL,
                                    admin_comments = NULL
                                WHERE id = ?
                                  AND lecturer_staff_id = ?
                            ");

                            $stmt->execute([
                                $submissionId,
                                $staffProfileId
                            ]);

                        } else {

                            $stmt = $pdo->prepare("
                                UPDATE unit_mark_submissions
                                SET
                                    submission_status = 'draft',
                                    submitted_at = NULL,
                                    reviewed_by = NULL,
                                    reviewed_at = NULL,
                                    published_by = NULL,
                                    published_at = NULL,
                                    admin_comments = NULL
                                WHERE id = ?
                                  AND lecturer_staff_id = ?
                            ");

                            $stmt->execute([
                                $submissionId,
                                $staffProfileId
                            ]);
                        }

                        $pdo->commit();

                        header(
                            'Location: examination_marks.php?' .
                            http_build_query([
                                'unit_id' => $selectedUnitId,
                                'academic_year' => $selectedYear,
                                'intake_month' => $selectedIntake,
                                'semester' => $selectedSemester,
                                'success' => $action
                            ])
                        );

                        exit;

                    } catch (Throwable $exception) {

                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        error_log(
                            'Unit marks submission error: ' .
                            $exception->getMessage()
                        );

                        $error = $exception instanceof PDOException
                            ? 'The marks could not be saved. Please check the database and try again.'
                            : $exception->getMessage();
                    }
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| 11. SUCCESS MESSAGES
|--------------------------------------------------------------------------
*/

if (($_GET['success'] ?? '') === 'save_draft') {

    $message = 'Marks have been saved successfully as a draft.';
}

if (($_GET['success'] ?? '') === 'submit_marks') {

    $message = 'Marks have been submitted successfully for administrator approval. This unit is now hidden from the unit list for the selected academic period.';
}

/*
|--------------------------------------------------------------------------
| 12. LOAD SAVED MARKS AND CAT SCORES
|--------------------------------------------------------------------------
*/

$studentsWithMarks = [];
$existingCatCount = 1;

if ($selectedUnit && $selectedPeriod && $submission) {

    $stmt = $pdo->prepare("
        SELECT
            umi.id AS item_id,
            umi.enrolment_id,
            umi.final_marks,
            umi.cat_average,
            umi.overall_marks,
            umi.grade,
            umi.remarks,
            ucs.cat_number,
            ucs.marks_obtained,
            ucs.score_source,
            ucs.online_cat_id

        FROM unit_mark_submission_items umi

        LEFT JOIN unit_mark_cat_scores ucs
            ON ucs.submission_item_id = umi.id

        WHERE umi.submission_id = ?

        ORDER BY umi.enrolment_id, ucs.cat_number
    ");

    $stmt->execute([$submissionId]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

        $enrolmentId = (int)$row['enrolment_id'];

        if (!isset($studentsWithMarks[$enrolmentId])) {

            $studentsWithMarks[$enrolmentId] = [
                'final_marks' => $row['final_marks'],
                'cat_average' => $row['cat_average'],
                'overall_marks' => $row['overall_marks'],
                'grade' => $row['grade'],
                'remarks' => $row['remarks'],
                'cats' => [],
                'cat_sources' => []
            ];
        }

        if ($row['cat_number'] !== null) {

            $catNumber = (int)$row['cat_number'];

            $studentsWithMarks[$enrolmentId]['cats'][$catNumber] =
                $row['marks_obtained'];

            $studentsWithMarks[$enrolmentId]['cat_sources'][$catNumber] =
                $row['score_source'];

            $existingCatCount = max(
                $existingCatCount,
                $catNumber
            );
        }
    }
}

/*
|--------------------------------------------------------------------------
| 13. DETERMINE EDITING PERMISSION
|--------------------------------------------------------------------------
*/

$canEdit = !$submission || in_array(
    $submission['submission_status'],
    ['draft', 'returned'],
    true
);

/*
|--------------------------------------------------------------------------
| 14. DETERMINE CAT COLUMNS TO DISPLAY
|--------------------------------------------------------------------------
*/

$postedCatCount = isset($_POST['cat_count'])
    ? (int)$_POST['cat_count']
    : 1;

$highestOnlineCat = !empty($onlineCatNumbers)
    ? max(array_keys($onlineCatNumbers))
    : 0;

$catCountToDisplay = max(
    $existingCatCount,
    $postedCatCount,
    $highestOnlineCat
);

$catCountToDisplay = min(
    20,
    max(1, $catCountToDisplay)
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Unit Marks Entry | Xponent Technical Training College</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f2f4f8;
    color: #333;
}

.header {
    background: #10243a;
    color: white;
    padding: 20px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h2 {
    margin: 0;
    color: #e1b94f;
}

.header p {
    margin: 5px 0 0;
}

.header-links {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.header-links a {
    text-decoration: none;
    padding: 10px 15px;
    border-radius: 5px;
    font-weight: bold;
    background: #c99a24;
    color: #10243a;
}

.container {
    max-width: 1350px;
    margin: 30px auto;
    padding: 20px;
}

.card {
    background: white;
    padding: 25px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,.06);
    margin-bottom: 25px;
}

h2, h3 {
    color: #10243a;
}

label {
    display: block;
    font-weight: bold;
    margin-bottom: 8px;
    color: #10243a;
}

select, input {
    width: 100%;
    padding: 10px;
    border: 1px solid #ccc;
    border-radius: 5px;
    background: white;
}

.selection-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
    gap: 15px;
    align-items: end;
}

button, .btn {
    background: #10243a;
    color: white;
    border: none;
    padding: 11px 17px;
    border-radius: 5px;
    cursor: pointer;
    font-weight: bold;
    text-decoration: none;
}

button:hover, .btn:hover {
    background: #c99a24;
    color: #10243a;
}

.success {
    background: #d4edda;
    color: #155724;
    padding: 15px;
    border-radius: 5px;
    margin-bottom: 20px;
}

.error {
    background: #f8d7da;
    color: #721c24;
    padding: 15px;
    border-radius: 5px;
    margin-bottom: 20px;
}

.info-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 15px;
}

.info-item {
    background: #f8f9fa;
    padding: 15px;
    border-left: 4px solid #c99a24;
    border-radius: 5px;
}

.info-item strong {
    display: block;
    color: #777;
    margin-bottom: 8px;
    font-size: 13px;
}

.info-item span {
    color: #10243a;
    font-weight: bold;
}

.table-wrapper {
    width: 100%;
    overflow-x: auto;
    overflow-y: auto;
    -webkit-overflow-scrolling: touch;
    border: 1px solid #e5e7eb;
    border-radius: 6px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 950px;
}

th, td {
    padding: 12px;
    border-bottom: 1px solid #ddd;
    text-align: left;
}

th {
    background: #10243a;
    color: white;
    white-space: nowrap;
}

tr:hover {
    background: #f8f9fa;
}

.mark-input {
    width: 95px;
    min-width: 85px;
}

.cat-column {
    white-space: nowrap;
}

.online-mark {
    background: #edf4fb;
    color: #10243a;
    border: 1px solid #b9cde0;
    font-weight: bold;
    cursor: not-allowed;
}

.online-label {
    display: block;
    font-size: 10px;
    color: #245b85;
    margin-top: 4px;
    font-weight: bold;
}

.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 20px;
}

.btn-draft {
    background: #e8edf3;
    color: #10243a;
}

.btn-submit {
    background: #c99a24;
    color: #10243a;
}

.status {
    display: inline-block;
    padding: 7px 12px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
    text-transform: uppercase;
}

.status-draft {
    background: #e8edf3;
    color: #34495e;
}

.status-submitted {
    background: #fff0c2;
    color: #795600;
}

.status-approved,
.status-published {
    background: #d4edda;
    color: #155724;
}

.status-returned {
    background: #f8d7da;
    color: #721c24;
}

.empty {
    padding: 25px;
    text-align: center;
    background: #f8f9fa;
    border-radius: 5px;
    color: #777;
}

.note {
    color: #777;
    font-size: 13px;
    line-height: 1.6;
}

.locked-message {
    background: #eef3f8;
    color: #34495e;
    padding: 15px;
    border-radius: 5px;
    margin-bottom: 15px;
}

.admin-comments {
    background: #fff8e5;
    border-left: 4px solid #c99a24;
    padding: 15px;
    margin: 15px 0;
    border-radius: 5px;
}

.calculation-note {
    background: #fff8e5;
    border-left: 4px solid #c99a24;
    padding: 15px;
    margin: 15px 0;
    line-height: 1.7;
}

.cat-control {
    max-width: 180px;
    margin-bottom: 20px;
}

@media(max-width: 650px) {

    .header {
        padding: 18px;
    }

    .container {
        padding: 12px;
    }

    .card {
        padding: 16px;
    }

    .actions {
        flex-direction: column;
    }

    .actions button {
        width: 100%;
    }
}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div>
        <h2>XPONENT TECHNICAL TRAINING COLLEGE</h2>
        <p>Staff Unit Marks Entry</p>
    </div>

    <div class="header-links">
        <a href="dashboard.php">Dashboard</a>
        <a href="my_courses.php">My Courses</a>
        <a href="attendance.php">Attendance</a>
        <a href="logout.php">Logout</a>
    </div>

</header>

<main class="container">

    <section class="card">

        <h2>Unit Marks Management</h2>

        <p>
            Select an assigned unit and academic period to enter CAT
            and final examination marks for actively enrolled students.
            Manual CATs and online CATs share the same numbering sequence.
        </p>

        <?php if ($message): ?>
            <div class="success"><?= e($message) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if (empty($assignedUnits)): ?>

            <div class="empty">
                No active course units have been assigned to you.
                Please contact the administrator.
            </div>

        <?php else: ?>

            <form method="GET">

                <div class="selection-grid">

                    <div>

                        <label for="unit_id">Assigned Course Unit</label>

                        <select
                            name="unit_id"
                            id="unit_id"
                            onchange="this.form.submit()"
                        >

                            <option value="">-- Select Unit --</option>

                            <?php foreach ($units as $unit): ?>

                                <option
                                    value="<?= (int)$unit['unit_id'] ?>"
                                    <?= (int)$selectedUnitId === (int)$unit['unit_id'] ? 'selected' : '' ?>
                                >
                                    <?= e($unit['unit_code']) ?> -
                                    <?= e($unit['unit_name']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <?php if ($selectedPeriod && empty($units)): ?>

                            <p class="note">
                                All assigned units for this academic period
                                have already been submitted.
                            </p>

                        <?php elseif (
                            $selectedPeriod &&
                            $selectedUnit &&
                            !in_array(
                                (int)$selectedUnitId,
                                array_map('intval', array_column($units, 'unit_id')),
                                true
                            )
                        ): ?>

                            <p class="note">
                                This unit has already been submitted for the
                                selected academic period. Its marks are displayed
                                below in read-only mode.
                            </p>

                        <?php endif; ?>

                    </div>

                    <?php if ($selectedUnit): ?>

                        <div>

                            <label for="academic_year">Academic Year</label>

                            <select
                                name="academic_year"
                                id="academic_year"
                                required
                            >

                                <option value="">-- Select Year --</option>

                                <?php
                                $years = [];

                                foreach ($periods as $period) {

                                    if (!in_array(
                                        $period['academic_year'],
                                        $years,
                                        true
                                    )) {

                                        $years[] = $period['academic_year'];
                                    }
                                }
                                ?>

                                <?php foreach ($years as $year): ?>

                                    <option
                                        value="<?= e($year) ?>"
                                        <?= $selectedYear === $year ? 'selected' : '' ?>
                                    >
                                        <?= e($year) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div>

                            <label for="intake_month">Intake</label>

                            <select
                                name="intake_month"
                                id="intake_month"
                                required
                            >

                                <option value="">-- Select Intake --</option>

                                <?php
                                $intakes = [];

                                foreach ($periods as $period) {

                                    if (!in_array(
                                        $period['intake_month'],
                                        $intakes,
                                        true
                                    )) {

                                        $intakes[] = $period['intake_month'];
                                    }
                                }
                                ?>

                                <?php foreach ($intakes as $intake): ?>

                                    <option
                                        value="<?= e($intake) ?>"
                                        <?= $selectedIntake === $intake ? 'selected' : '' ?>
                                    >
                                        <?= e($intake === '' ? 'Not specified' : $intake) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div>

                            <label for="semester">Semester</label>

                            <select
                                name="semester"
                                id="semester"
                                required
                            >

                                <option value="">-- Select Semester --</option>

                                <?php
                                $semesters = [];

                                foreach ($periods as $period) {

                                    if (!in_array(
                                        $period['semester'],
                                        $semesters,
                                        true
                                    )) {

                                        $semesters[] = $period['semester'];
                                    }
                                }
                                ?>

                                <?php foreach ($semesters as $semester): ?>

                                    <option
                                        value="<?= e($semester) ?>"
                                        <?= $selectedSemester === $semester ? 'selected' : '' ?>
                                    >
                                        <?= e($semester) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div>
                            <button type="submit">Load Students</button>
                        </div>

                    <?php endif; ?>

                </div>

            </form>

            <?php if ($selectedUnit && empty($periods)): ?>

                <div class="empty" style="margin-top:20px;">
                    No active student enrolments were found for this course.
                </div>

            <?php endif; ?>

            <?php if (
                $selectedUnit &&
                $selectedYear !== '' &&
                $selectedSemester !== '' &&
                !$selectedPeriod
            ): ?>

                <div class="empty" style="margin-top:20px;">
                    The selected academic period was not found.
                    Please check your selections.
                </div>

            <?php endif; ?>

        <?php endif; ?>

    </section>

    <?php if ($selectedUnit && $selectedPeriod): ?>

        <section class="card">

            <h3>Selected Unit Information</h3>

            <div class="info-grid">

                <div class="info-item">
                    <strong>Course</strong>
                    <span><?= e($selectedUnit['course_name']) ?></span>
                </div>

                <div class="info-item">
                    <strong>Unit Code</strong>
                    <span><?= e($selectedUnit['unit_code']) ?></span>
                </div>

                <div class="info-item">
                    <strong>Unit Name</strong>
                    <span><?= e($selectedUnit['unit_name']) ?></span>
                </div>

                <div class="info-item">
                    <strong>Academic Year</strong>
                    <span><?= e($selectedYear) ?></span>
                </div>

                <div class="info-item">
                    <strong>Intake</strong>
                    <span><?= e($selectedIntake ?: 'Not specified') ?></span>
                </div>

                <div class="info-item">
                    <strong>Semester</strong>
                    <span><?= e($selectedSemester) ?></span>
                </div>

                <div class="info-item">
                    <strong>Enrolled Students</strong>
                    <span><?= count($students) ?></span>
                </div>

            </div>

        </section>

        <?php if ($submission): ?>

            <section class="card">

                <h3>Submission Status</h3>

                <p>
                    Current status:

                    <span class="status status-<?= e($submission['submission_status']) ?>">
                        <?= e($submission['submission_status']) ?>
                    </span>
                </p>

                <?php if ($submission['submitted_at']): ?>

                    <p class="note">
                        Submitted on: <?= e($submission['submitted_at']) ?>
                    </p>

                <?php endif; ?>

                <?php if ($submission['reviewed_at']): ?>

                    <p class="note">
                        Last reviewed: <?= e($submission['reviewed_at']) ?>
                    </p>

                <?php endif; ?>

                <?php if (
                    $submission['submission_status'] === 'returned' &&
                    !empty($submission['admin_comments'])
                ): ?>

                    <div class="admin-comments">

                        <strong>Administrator's Comments</strong>

                        <p><?= nl2br(e($submission['admin_comments'])) ?></p>

                    </div>

                <?php endif; ?>

                <?php if ($submission['submission_status'] === 'submitted'): ?>

                    <div class="locked-message">
                        Your marks have been submitted and are awaiting
                        administrator approval. Editing is disabled.
                        This unit is hidden from the unit dropdown for this
                        academic period.
                    </div>

                <?php elseif ($submission['submission_status'] === 'approved'): ?>

                    <div class="locked-message">
                        Your marks have been approved. They are waiting
                        for the administrator to publish the results.
                        This unit is hidden from the unit dropdown for this
                        academic period.
                    </div>

                <?php elseif ($submission['submission_status'] === 'published'): ?>

                    <div class="locked-message">
                        These results have been published and are now locked.
                        This unit is hidden from the unit dropdown for this
                        academic period.
                    </div>

                <?php elseif ($submission['submission_status'] === 'returned'): ?>

                    <div class="locked-message">
                        The administrator returned these marks for correction.
                        Make the required changes and submit them again.
                    </div>

                <?php else: ?>

                    <div class="locked-message">
                        Your marks are saved as a draft.
                        You can continue editing them.
                    </div>

                <?php endif; ?>

            </section>

        <?php endif; ?>

        <section class="card">

            <h3>CAT and Final Examination Marks</h3>

            <div class="calculation-note">

                <strong>How the system calculates the overall mark:</strong><br>

                CAT average = Average of all manual and online CAT marks (out of 30).<br>

                CAT percentage = (CAT average ÷ 30) × 100.<br>

                CAT contribution = CAT percentage × 30%.<br>

                Final examination contribution = Final examination mark × 70%.<br>

                <strong>
                    Overall mark = CAT contribution + Final examination contribution.
                </strong>

                <br><br>

                Each CAT is marked out of 30.
                The final examination is marked out of 100.

            </div>

            <?php if (empty($students)): ?>

                <div class="empty">
                    No active students were found for this academic period.
                </div>

            <?php elseif ($canEdit): ?>

                <form method="POST">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="unit_id"
                        value="<?= (int)$selectedUnitId ?>"
                    >

                    <input
                        type="hidden"
                        name="academic_year"
                        value="<?= e($selectedYear) ?>"
                    >

                    <input
                        type="hidden"
                        name="intake_month"
                        value="<?= e($selectedIntake) ?>"
                    >

                    <input
                        type="hidden"
                        name="semester"
                        value="<?= e($selectedSemester) ?>"
                    >

                    <div class="cat-control">

                        <label for="cat_count">Number of CATs</label>

                        <select
                            name="cat_count"
                            id="cat_count"
                            onchange="updateCatColumns()"
                        >

                            <?php for ($i = 1; $i <= 20; $i++): ?>

                                <option
                                    value="<?= $i ?>"
                                    <?= $catCountToDisplay === $i ? 'selected' : '' ?>
                                >
                                    <?= $i ?> CAT<?= $i > 1 ? 's' : '' ?>
                                </option>

                            <?php endfor; ?>

                        </select>

                    </div>

                    <div class="note" style="margin-bottom:15px;">

                        <?php if (!empty($onlineCatNumbers)): ?>

                            <strong>Online CATs:</strong>

                            <?php foreach (array_keys($onlineCatNumbers) as $number): ?>

                                CAT <?= (int)$number ?>

                                <?php if ($number !== max(array_keys($onlineCatNumbers))): ?>
                                    |
                                <?php endif; ?>

                            <?php endforeach; ?>

                            <br>
                            Online CAT marks are automatically retrieved
                            and cannot be entered manually.

                        <?php else: ?>

                            No online CATs have been created for this period yet.

                        <?php endif; ?>

                    </div>

                    <div class="table-wrapper" id="marksTableWrapper">

                        <table>

                            <thead>

                                <tr>
                                    <th>#</th>
                                    <th>Admission Number</th>
                                    <th>Student Name</th>

                                    <?php for ($i = 1; $i <= 20; $i++): ?>

                                        <th
                                            class="cat-column"
                                            data-cat-number="<?= $i ?>"
                                            style="<?= $i > $catCountToDisplay ? 'display:none;' : '' ?>"
                                        >
                                            CAT <?= $i ?> / 30

                                            <?php if (isset($onlineCatNumbers[$i])): ?>
                                                <br>
                                                <small>ONLINE</small>
                                            <?php endif; ?>

                                        </th>

                                    <?php endfor; ?>

                                    <th>Final Exam / 100</th>
                                    <th>CAT Average / 30</th>
                                    <th>Overall / 100</th>
                                </tr>

                            </thead>

                            <tbody>

                                <?php foreach ($students as $index => $student): ?>

                                    <?php

                                    $enrolmentId = (int)$student['enrolment_id'];

                                    $saved = $studentsWithMarks[$enrolmentId] ?? [
                                        'final_marks' => null,
                                        'cat_average' => null,
                                        'overall_marks' => null,
                                        'cats' => [],
                                        'cat_sources' => []
                                    ];

                                    ?>

                                    <tr>

                                        <td><?= $index + 1 ?></td>

                                        <td><?= e($student['admission_number']) ?></td>

                                        <td><?= e($student['full_name']) ?></td>

                                        <?php for ($i = 1; $i <= 20; $i++): ?>

                                            <td
                                                class="cat-column"
                                                data-cat-number="<?= $i ?>"
                                                style="<?= $i > $catCountToDisplay ? 'display:none;' : '' ?>"
                                            >

                                                <?php if (isset($onlineCatNumbers[$i])): ?>

                                                    <input
                                                        class="mark-input online-mark"
                                                        type="text"
                                                        value="<?= isset($saved['cats'][$i])
                                                            ? number_format((float)$saved['cats'][$i], 2)
                                                            : 'Pending' ?>"
                                                        readonly
                                                        tabindex="-1"
                                                    >

                                                    <span class="online-label">
                                                        ONLINE CAT
                                                    </span>

                                                <?php else: ?>

                                                    <input
                                                        class="mark-input"
                                                        type="number"
                                                        name="cat_marks[<?= $enrolmentId ?>][<?= $i ?>]"
                                                        min="0"
                                                        max="30"
                                                        step="0.01"
                                                        value="<?= isset($saved['cats'][$i])
                                                            ? e($saved['cats'][$i])
                                                            : '' ?>"
                                                        placeholder="0-30"
                                                    >

                                                <?php endif; ?>

                                            </td>

                                        <?php endfor; ?>

                                        <td>

                                            <input
                                                class="mark-input"
                                                type="number"
                                                name="final_marks[<?= $enrolmentId ?>]"
                                                min="0"
                                                max="100"
                                                step="0.01"
                                                value="<?= $saved['final_marks'] !== null
                                                    ? e($saved['final_marks'])
                                                    : '' ?>"
                                                placeholder="0-100"
                                            >

                                        </td>

                                        <td>
                                            <?= $saved['cat_average'] !== null
                                                ? number_format((float)$saved['cat_average'], 2)
                                                : '-' ?>
                                        </td>

                                        <td>
                                            <?= $saved['overall_marks'] !== null
                                                ? number_format((float)$saved['overall_marks'], 2)
                                                : '-' ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                    <p class="note">

                        You can save incomplete marks as a draft.

                        Before submitting, every student must have a mark
                        for every CAT, including online CATs, and a final
                        examination mark.

                        Online CAT marks are synchronised from submitted
                        student attempts.

                    </p>

                    <div class="actions">

                        <button
                            type="submit"
                            name="action"
                            value="save_draft"
                            class="btn-draft"
                        >
                            Save Draft
                        </button>

                        <button
                            type="submit"
                            name="action"
                            value="submit_marks"
                            class="btn-submit"
                            onclick="return confirm('Submit these unit marks to the administrator for approval? The unit will disappear from the dropdown for this academic period.');"
                        >
                            Submit Marks for Approval
                        </button>

                    </div>

                </form>

            <?php else: ?>

                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>
                                <th>#</th>
                                <th>Admission Number</th>
                                <th>Student Name</th>
                                <th>CAT Average / 30</th>
                                <th>Final Examination / 100</th>
                                <th>Overall Mark / 100</th>
                                <th>Grade</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($students as $index => $student): ?>

                                <?php

                                $enrolmentId = (int)$student['enrolment_id'];

                                $saved = $studentsWithMarks[$enrolmentId] ?? [];

                                ?>

                                <tr>

                                    <td><?= $index + 1 ?></td>

                                    <td><?= e($student['admission_number']) ?></td>

                                    <td><?= e($student['full_name']) ?></td>

                                    <td>
                                        <?= isset($saved['cat_average']) && $saved['cat_average'] !== null
                                            ? number_format((float)$saved['cat_average'], 2)
                                            : '-' ?>
                                    </td>

                                    <td>
                                        <?= isset($saved['final_marks']) && $saved['final_marks'] !== null
                                            ? number_format((float)$saved['final_marks'], 2)
                                            : '-' ?>
                                    </td>

                                    <td>
                                        <?= isset($saved['overall_marks']) && $saved['overall_marks'] !== null
                                            ? number_format((float)$saved['overall_marks'], 2)
                                            : '-' ?>
                                    </td>

                                    <td><?= e($saved['grade'] ?? '-') ?></td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </section>

    <?php endif; ?>

    <section class="card">

        <h3>Important Instructions</h3>

        <ul>
            <li>Only units actively assigned to your staff account are available.</li>
            <li>Only students with active enrolments in the selected course and academic period are displayed.</li>
            <li>You can have between 1 and 20 CATs.</li>
            <li>Manual and online CATs share the same numbering sequence.</li>
            <li>Each CAT is marked out of 30 in the final marks record.</li>
            <li>Online CAT marks are automatically converted to a score out of 30.</li>
            <li>Online CAT marks cannot be overwritten through manual marks entry.</li>
            <li>The CAT average includes both manual and online CAT marks.</li>
            <li>The final examination is marked out of 100.</li>
            <li>CATs contribute 30% and the final examination contributes 70% to the overall mark.</li>
            <li>Saving a draft does not submit or publish results.</li>
            <li>Submitted marks must be approved by an administrator.</li>
            <li>Only the administrator can publish approved results.</li>
            <li>Submitted, approved and published units are hidden from the dropdown for that academic year, intake and semester.</li>
            <li>A unit remains available for other academic periods.</li>
            <li>Returned submissions become available again for correction.</li>
        </ul>

    </section>

</main>

<footer style="text-align:center;padding:25px;color:#777;">

    &copy; <?= date('Y') ?> XPONENT TECHNICAL TRAINING COLLEGE.
    All Rights Reserved.

</footer>

<script>

/*
|--------------------------------------------------------------------------
| 1. LIVE CAT COLUMN DISPLAY
|--------------------------------------------------------------------------
*/

function updateCatColumns() {

    const selector = document.getElementById('cat_count');

    if (!selector) {
        return;
    }

    const count = parseInt(selector.value, 10);

    if (isNaN(count)) {
        return;
    }

    document.querySelectorAll('[data-cat-number]').forEach(function(column) {

        const catNumber = parseInt(
            column.getAttribute('data-cat-number'),
            10
        );

        column.style.display = catNumber <= count ? '' : 'none';

    });

}

/*
|--------------------------------------------------------------------------
| 2. SCROLL RESTORATION
|--------------------------------------------------------------------------
*/

(function () {

    const storageKey =
        'xponent_examination_marks_scroll_' +
        window.location.pathname +
        window.location.search;

    let saveTimeout = null;

    function getTableWrapper() {
        return document.getElementById('marksTableWrapper');
    }

    function saveScrollPosition() {

        const wrapper = getTableWrapper();

        const scrollData = {
            pageX: window.scrollX || 0,
            pageY: window.scrollY || 0,
            tableX: wrapper ? wrapper.scrollLeft : 0,
            tableY: wrapper ? wrapper.scrollTop : 0
        };

        try {

            sessionStorage.setItem(
                storageKey,
                JSON.stringify(scrollData)
            );

        } catch (error) {
            // Continue normally if browser storage is unavailable.
        }
    }

    function scheduleSave() {

        if (saveTimeout) {
            clearTimeout(saveTimeout);
        }

        saveTimeout = setTimeout(function () {
            saveScrollPosition();
        }, 100);

    }

    function restoreScrollPosition() {

        let savedData = null;

        try {

            const stored = sessionStorage.getItem(storageKey);

            if (stored) {
                savedData = JSON.parse(stored);
            }

        } catch (error) {

            savedData = null;
        }

        if (!savedData) {
            return;
        }

        requestAnimationFrame(function () {

            const wrapper = getTableWrapper();

            if (wrapper) {

                wrapper.scrollLeft =
                    Number(savedData.tableX) || 0;

                wrapper.scrollTop =
                    Number(savedData.tableY) || 0;
            }

            window.scrollTo(
                Number(savedData.pageX) || 0,
                Number(savedData.pageY) || 0
            );

        });

    }

    window.addEventListener('scroll', scheduleSave, {
        passive: true
    });

    document.addEventListener('DOMContentLoaded', function () {

        const wrapper = getTableWrapper();

        if (wrapper) {

            wrapper.addEventListener(
                'scroll',
                scheduleSave,
                { passive: true }
            );

        }

        restoreScrollPosition();

    });

    window.addEventListener('pagehide', saveScrollPosition);

    window.addEventListener('pageshow', function () {
        restoreScrollPosition();
    });

})();

/*
|--------------------------------------------------------------------------
| 3. INITIALISE CAT COLUMNS
|--------------------------------------------------------------------------
*/

document.addEventListener('DOMContentLoaded', function () {

    updateCatColumns();

});

</script>

</body>
</html>
