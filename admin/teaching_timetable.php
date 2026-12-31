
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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];
$success = '';
$error = '';

$days = [
    'Monday', 'Tuesday', 'Wednesday', 'Thursday',
    'Friday', 'Saturday', 'Sunday'
];

$semesters = [
    'Semester 1',
    'Semester 2',
    'Semester 3',
    'Term 1',
    'Term 2',
    'Term 3'
];

$adminId = $_SESSION['user_id'] ?? null;

/*
|--------------------------------------------------------------------------
| HANDLE FORM SUBMISSIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        $error = 'Invalid security token. Please refresh the page and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        try {

            /*
            |--------------------------------------------------------------------------
            | SAVE TIMETABLE
            |--------------------------------------------------------------------------
            */

            if ($action === 'save') {

                $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

                $assignmentId = filter_input(
                    INPUT_POST,
                    'assignment_id',
                    FILTER_VALIDATE_INT
                );

                $unitId = filter_input(
                    INPUT_POST,
                    'unit_id',
                    FILTER_VALIDATE_INT
                );

                $day = trim($_POST['day_of_week'] ?? '');
                $startTime = trim($_POST['start_time'] ?? '');
                $durationMinutes = (int)($_POST['duration_minutes'] ?? 120);
                $room = trim($_POST['room'] ?? '');
                $classGroupKey = trim($_POST['class_group'] ?? '');

                if (
                    !$assignmentId ||
                    !$unitId ||
                    !in_array($day, $days, true) ||
                    !$startTime ||
                    !$room
                ) {
                    throw new Exception(
                        'Please complete all required fields, including the course unit.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | VERIFY REGISTERED CLASSROOM
                |--------------------------------------------------------------------------
                */

                $roomCheckStmt = $pdo->prepare("
                    SELECT room
                    FROM staff_teaching_timetable
                    WHERE LOWER(TRIM(room)) = LOWER(TRIM(?))
                    LIMIT 1
                ");

                $roomCheckStmt->execute([$room]);

                if (!$roomCheckStmt->fetchColumn()) {
                    throw new Exception(
                        'Please select one of the registered classrooms.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | VALIDATE STARTING TIME AND DURATION
                |--------------------------------------------------------------------------
                */

                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startTime)) {
                    throw new Exception('Please select a valid starting time.');
                }

                if (
                    $durationMinutes < 30 ||
                    $durationMinutes > 240 ||
                    $durationMinutes % 15 !== 0
                ) {
                    throw new Exception('Please select a valid lesson duration.');
                }

                $startDateTime = DateTimeImmutable::createFromFormat(
                    '!H:i',
                    $startTime
                );

                if (!$startDateTime) {
                    throw new Exception('The selected starting time is invalid.');
                }

                $endDateTime = $startDateTime->modify(
                    '+' . $durationMinutes . ' minutes'
                );

                $endTime = $endDateTime->format('H:i');

                if (
                    $endDateTime->format('Y-m-d') !==
                    $startDateTime->format('Y-m-d')
                ) {
                    throw new Exception(
                        'The teaching session cannot extend past midnight.'
                    );
                }

                $classGroup = null;
                $academicYear = null;
                $semester = null;

                /*
                |--------------------------------------------------------------------------
                | VERIFY ACTIVE STAFF COURSE ASSIGNMENT
                |--------------------------------------------------------------------------
                */

                $assignmentStmt = $pdo->prepare("
                    SELECT
                        sca.id,
                        sca.staff_id,
                        sca.course_id,
                        sp.full_name,
                        c.course_name
                    FROM staff_course_assignments sca
                    INNER JOIN staff_profiles sp
                        ON sca.staff_id = sp.id
                    INNER JOIN courses c
                        ON sca.course_id = c.id
                    WHERE sca.id = ?
                      AND sca.assignment_status = 'Active'
                      AND sp.staff_status = 'Active'
                    LIMIT 1
                ");

                $assignmentStmt->execute([$assignmentId]);

                $assignment = $assignmentStmt->fetch(PDO::FETCH_ASSOC);

                if (!$assignment) {
                    throw new Exception(
                        'The selected staff course assignment is not active.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | VERIFY ACTIVE UNIT BELONGS TO THE COURSE
                |--------------------------------------------------------------------------
                */

                $unitStmt = $pdo->prepare("
                    SELECT
                        id,
                        course_id,
                        unit_code,
                        unit_name,
                        semester
                    FROM course_units
                    WHERE id = ?
                      AND course_id = ?
                      AND unit_status = 'Active'
                    LIMIT 1
                ");

                $unitStmt->execute([
                    $unitId,
                    $assignment['course_id']
                ]);

                $selectedUnit = $unitStmt->fetch(PDO::FETCH_ASSOC);

                if (!$selectedUnit) {
                    throw new Exception(
                        'The selected unit is invalid or does not belong to the assigned course.'
                    );
                }

                $semester = trim(
                    (string)($selectedUnit['semester'] ?? '')
                );

                /*
                |--------------------------------------------------------------------------
                | VERIFY SELECTED CLASS GROUP
                |--------------------------------------------------------------------------
                */

                if ($classGroupKey !== '') {

                    $groupParts = explode('|', $classGroupKey, 3);

                    if (count($groupParts) !== 3) {
                        throw new Exception('Please select a valid class group.');
                    }

                    [
                        $groupYear,
                        $groupIntake,
                        $groupSemester
                    ] = $groupParts;

                    if ($groupSemester !== $semester) {
                        throw new Exception(
                            'The selected class group does not match the selected course unit semester.'
                        );
                    }

                    $groupStmt = $pdo->prepare("
                        SELECT
                            c.course_name,
                            e.academic_year,
                            e.intake_month,
                            e.semester,
                            COUNT(*) AS student_count
                        FROM enrolments e
                        INNER JOIN courses c
                            ON c.id = e.course_id
                        WHERE e.course_id = ?
                          AND e.academic_year = ?
                          AND e.intake_month = ?
                          AND e.semester = ?
                          AND e.enrolment_status = 'active'
                        GROUP BY
                            c.course_name,
                            e.academic_year,
                            e.intake_month,
                            e.semester
                        LIMIT 1
                    ");

                    $groupStmt->execute([
                        $assignment['course_id'],
                        $groupYear,
                        $groupIntake,
                        $groupSemester
                    ]);

                    $selectedGroup = $groupStmt->fetch(PDO::FETCH_ASSOC);

                    if (!$selectedGroup) {
                        throw new Exception(
                            'The selected class group is no longer available.'
                        );
                    }

                    $academicYear = (string)$selectedGroup['academic_year'];

                    $classGroup = $selectedGroup['course_name']
                        . ' - ' . $selectedGroup['intake_month']
                        . ' Intake - ' . $selectedGroup['academic_year']
                        . ' - ' . $selectedGroup['semester'];
                }

                /*
                |--------------------------------------------------------------------------
                | VERIFY UNIT IS ACTIVELY ASSIGNED TO THE SELECTED LECTURER
                |--------------------------------------------------------------------------
                */

                $staffUnitStmt = $pdo->prepare("
                    SELECT id
                    FROM staff_course_unit_assignments
                    WHERE course_unit_id = ?
                      AND staff_id = ?
                      AND assignment_status = 'Active'
                    LIMIT 1
                ");

                $staffUnitStmt->execute([
                    $unitId,
                    $assignment['staff_id']
                ]);

                if (!$staffUnitStmt->fetch()) {
                    throw new Exception(
                        'This course unit has not been actively assigned to the selected lecturer.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | CHECK WHETHER TIMETABLE RECORD EXISTS
                |--------------------------------------------------------------------------
                */

                if ($id) {

                    $checkStmt = $pdo->prepare("
                        SELECT id
                        FROM staff_teaching_timetable
                        WHERE id = ?
                        LIMIT 1
                    ");

                    $checkStmt->execute([$id]);

                    if (!$checkStmt->fetch()) {
                        throw new Exception('Timetable record not found.');
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | PREVENT DUPLICATE ACTIVE UNIT TIMETABLES
                |--------------------------------------------------------------------------
                |
                | Each course unit can have only ONE active timetable record.
                |
                | When editing, the current timetable record is excluded.
                | This allows the existing timetable to be updated.
                |
                */

                $scheduledUnitSql = "
                    SELECT id
                    FROM staff_teaching_timetable
                    WHERE unit_id = ?
                      AND schedule_status = 'Active'
                ";

                $scheduledUnitParams = [$unitId];

                if ($id) {
                    $scheduledUnitSql .= " AND id != ?";
                    $scheduledUnitParams[] = $id;
                }

                $scheduledUnitSql .= " LIMIT 1";

                $scheduledUnitStmt = $pdo->prepare(
                    $scheduledUnitSql
                );

                $scheduledUnitStmt->execute(
                    $scheduledUnitParams
                );

                if ($scheduledUnitStmt->fetch()) {
                    throw new Exception(
                        'This course unit has already been assigned to an active timetable. Please select another unit.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | PREVENT OVERLAPPING STAFF OR CLASSROOM SCHEDULES
                |--------------------------------------------------------------------------
                */

                $conflictSql = "
                    SELECT
                        stt.id,
                        stt.room,
                        stt.start_time,
                        stt.end_time,
                        sp.full_name
                    FROM staff_teaching_timetable stt
                    INNER JOIN staff_course_assignments sca
                        ON stt.assignment_id = sca.id
                    INNER JOIN staff_profiles sp
                        ON sca.staff_id = sp.id
                    WHERE stt.day_of_week = ?
                      AND stt.schedule_status = 'Active'
                      AND stt.academic_year <=> ?
                      AND stt.semester <=> ?
                      AND stt.start_time < ?
                      AND stt.end_time > ?
                      AND (
                          sca.staff_id = ?
                          OR LOWER(TRIM(stt.room)) = LOWER(TRIM(?))
                      )
                ";

                $conflictParams = [
                    $day,
                    $academicYear ?: null,
                    $semester ?: null,
                    $endTime,
                    $startTime,
                    $assignment['staff_id'],
                    $room
                ];

                if ($id) {
                    $conflictSql .= " AND stt.id != ?";
                    $conflictParams[] = $id;
                }

                $conflictSql .= " LIMIT 1";

                $conflictStmt = $pdo->prepare($conflictSql);
                $conflictStmt->execute($conflictParams);

                $conflict = $conflictStmt->fetch(PDO::FETCH_ASSOC);

                if ($conflict) {

                    if (
                        strcasecmp(
                            trim($conflict['room']),
                            trim($room)
                        ) === 0
                    ) {
                        throw new Exception(
                            'The selected classroom is already booked during this time.'
                        );
                    }

                    throw new Exception(
                        'This staff member already has another class scheduled during this time.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | UPDATE EXISTING TIMETABLE
                |--------------------------------------------------------------------------
                */

                if ($id) {

                    $stmt = $pdo->prepare("
                        UPDATE staff_teaching_timetable
                        SET
                            assignment_id = ?,
                            unit_id = ?,
                            day_of_week = ?,
                            start_time = ?,
                            end_time = ?,
                            room = ?,
                            class_group = ?,
                            academic_year = ?,
                            semester = ?
                        WHERE id = ?
                    ");

                    $stmt->execute([
                        $assignmentId,
                        $unitId,
                        $day,
                        $startTime,
                        $endTime,
                        $room,
                        $classGroup ?: null,
                        $academicYear ?: null,
                        $semester ?: null,
                        $id
                    ]);

                    $success = 'Teaching timetable updated successfully.';

                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | CREATE NEW TIMETABLE
                    |--------------------------------------------------------------------------
                    */

                    $stmt = $pdo->prepare("
                        INSERT INTO staff_teaching_timetable (
                            assignment_id,
                            unit_id,
                            day_of_week,
                            start_time,
                            end_time,
                            room,
                            class_group,
                            academic_year,
                            semester,
                            created_by
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");

                    $stmt->execute([
                        $assignmentId,
                        $unitId,
                        $day,
                        $startTime,
                        $endTime,
                        $room,
                        $classGroup ?: null,
                        $academicYear ?: null,
                        $semester ?: null,
                        $adminId
                    ]);

                    $success = 'Teaching timetable created successfully.';
                }

            }

            /*
            |--------------------------------------------------------------------------
            | CANCEL TIMETABLE
            |--------------------------------------------------------------------------
            */

            elseif ($action === 'cancel') {

                $id = filter_input(
                    INPUT_POST,
                    'id',
                    FILTER_VALIDATE_INT
                );

                if (!$id) {
                    throw new Exception('Invalid timetable record.');
                }

                $stmt = $pdo->prepare("
                    UPDATE staff_teaching_timetable
                    SET schedule_status = 'Cancelled'
                    WHERE id = ?
                ");

                $stmt->execute([$id]);

                $success = 'Teaching schedule cancelled successfully.';

            }

            /*
            |--------------------------------------------------------------------------
            | REACTIVATE TIMETABLE
            |--------------------------------------------------------------------------
            */

            elseif ($action === 'activate') {

                $id = filter_input(
                    INPUT_POST,
                    'id',
                    FILTER_VALIDATE_INT
                );

                if (!$id) {
                    throw new Exception('Invalid timetable record.');
                }

                $stmt = $pdo->prepare("
                    SELECT *
                    FROM staff_teaching_timetable
                    WHERE id = ?
                    LIMIT 1
                ");

                $stmt->execute([$id]);

                $record = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$record) {
                    throw new Exception('Timetable record not found.');
                }

                $assignmentStmt = $pdo->prepare("
                    SELECT id
                    FROM staff_course_assignments
                    WHERE id = ?
                      AND assignment_status = 'Active'
                    LIMIT 1
                ");

                $assignmentStmt->execute([
                    $record['assignment_id']
                ]);

                if (!$assignmentStmt->fetch()) {
                    throw new Exception(
                        'The staff course assignment is inactive.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | PREVENT REACTIVATING A DUPLICATE UNIT
                |--------------------------------------------------------------------------
                |
                | A cancelled timetable cannot be reactivated if its unit
                | is already assigned to another active timetable.
                |
                */

                if (!empty($record['unit_id'])) {

                    $scheduledUnitStmt = $pdo->prepare("
                        SELECT id
                        FROM staff_teaching_timetable
                        WHERE unit_id = ?
                          AND schedule_status = 'Active'
                          AND id != ?
                        LIMIT 1
                    ");

                    $scheduledUnitStmt->execute([
                        $record['unit_id'],
                        $id
                    ]);

                    if ($scheduledUnitStmt->fetch()) {
                        throw new Exception(
                            'This unit is already assigned to another active timetable. You cannot reactivate this record.'
                        );
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | CHECK STAFF AND CLASSROOM CONFLICTS
                |--------------------------------------------------------------------------
                */

                $conflictStmt = $pdo->prepare("
                    SELECT stt.id
                    FROM staff_teaching_timetable stt
                    INNER JOIN staff_course_assignments sca
                        ON stt.assignment_id = sca.id
                    WHERE stt.day_of_week = ?
                      AND stt.schedule_status = 'Active'
                      AND stt.academic_year <=> ?
                      AND stt.semester <=> ?
                      AND stt.start_time < ?
                      AND stt.end_time > ?
                      AND (
                          sca.staff_id = (
                              SELECT staff_id
                              FROM staff_course_assignments
                              WHERE id = ?
                          )
                          OR LOWER(TRIM(stt.room)) = LOWER(TRIM(?))
                      )
                      AND stt.id != ?
                    LIMIT 1
                ");

                $conflictStmt->execute([
                    $record['day_of_week'],
                    $record['academic_year'] ?: null,
                    $record['semester'] ?: null,
                    $record['end_time'],
                    $record['start_time'],
                    $record['assignment_id'],
                    $record['room'],
                    $id
                ]);

                if ($conflictStmt->fetch()) {
                    throw new Exception(
                        'Cannot reactivate this schedule because the staff member or classroom has another class at that time.'
                    );
                }

                $stmt = $pdo->prepare("
                    UPDATE staff_teaching_timetable
                    SET schedule_status = 'Active'
                    WHERE id = ?
                ");

                $stmt->execute([$id]);

                $success = 'Teaching schedule reactivated successfully.';

            } else {

                throw new Exception('Invalid action.');

            }

        } catch (PDOException $ex) {

            error_log(
                'Timetable database error: ' . $ex->getMessage()
            );

            $error = 'A database error occurred. Please try again.';

        } catch (Exception $ex) {

            $error = $ex->getMessage();

        }
    }
}

/*
|--------------------------------------------------------------------------
| ACTIVE STAFF COURSE ASSIGNMENTS
|--------------------------------------------------------------------------
*/

$assignmentStmt = $pdo->query("
    SELECT
        sca.id,
        sca.staff_id,
        sca.course_id,
        sp.full_name,
        sp.staff_number,
        c.course_name
    FROM staff_course_assignments sca
    INNER JOIN staff_profiles sp
        ON sca.staff_id = sp.id
    INNER JOIN courses c
        ON sca.course_id = c.id
    WHERE sca.assignment_status = 'Active'
      AND sp.staff_status = 'Active'
    ORDER BY sp.full_name, c.course_name
");

$assignments = $assignmentStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| ACTIVE COURSE UNITS ASSIGNED TO STAFF
|--------------------------------------------------------------------------
|
| Only course units that have NOT been assigned to an active timetable
| are displayed in the available course unit list.
|
| Once a unit is scheduled, it disappears from the available list.
|
| Cancelled timetable records do not prevent the unit from becoming
| available again.
|
*/

$unitStmt = $pdo->query("
    SELECT
        cu.id,
        cu.course_id,
        cu.unit_code,
        cu.unit_name,
        cu.semester,
        GROUP_CONCAT(
            DISTINCT scua.staff_id
            ORDER BY scua.staff_id
        ) AS assigned_staff_ids
    FROM course_units cu

    INNER JOIN staff_course_unit_assignments scua
        ON scua.course_unit_id = cu.id

    INNER JOIN staff_profiles sp
        ON scua.staff_id = sp.id

    INNER JOIN staff_course_assignments sca
        ON sca.staff_id = sp.id
       AND sca.course_id = cu.course_id

    WHERE cu.unit_status = 'Active'
      AND scua.assignment_status = 'Active'
      AND sp.staff_status = 'Active'
      AND sca.assignment_status = 'Active'

      AND NOT EXISTS (
          SELECT 1
          FROM staff_teaching_timetable scheduled
          WHERE scheduled.unit_id = cu.id
            AND scheduled.schedule_status = 'Active'
      )

    GROUP BY
        cu.id,
        cu.course_id,
        cu.unit_code,
        cu.unit_name,
        cu.semester

    ORDER BY
        cu.course_id,
        FIELD(
            cu.semester,
            'Semester 1',
            'Semester 2',
            'Semester 3',
            'Term 1',
            'Term 2',
            'Term 3'
        ),
        cu.unit_code
");

$courseUnits = $unitStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| ACTIVE ENROLMENT GROUPS
|--------------------------------------------------------------------------
*/

$classGroupStmt = $pdo->query("
    SELECT
        e.course_id,
        c.course_name,
        e.academic_year,
        e.intake_month,
        e.semester,
        COUNT(*) AS student_count
    FROM enrolments e
    INNER JOIN courses c
        ON c.id = e.course_id
    WHERE e.enrolment_status = 'active'
      AND e.academic_year IS NOT NULL
      AND e.academic_year <> ''
      AND e.intake_month IS NOT NULL
      AND e.intake_month <> ''
      AND e.semester IS NOT NULL
      AND e.semester <> ''
    GROUP BY
        e.course_id,
        c.course_name,
        e.academic_year,
        e.intake_month,
        e.semester
    ORDER BY
        e.academic_year DESC,
        c.course_name,
        e.intake_month,
        e.semester
");

$classGroups = $classGroupStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| EXISTING CLASSROOMS
|--------------------------------------------------------------------------
*/

$roomStmt = $pdo->query("
    SELECT DISTINCT TRIM(room) AS room
    FROM staff_teaching_timetable
    WHERE room IS NOT NULL
      AND TRIM(room) <> ''
    ORDER BY room
");

$classrooms = $roomStmt->fetchAll(PDO::FETCH_COLUMN);

/*
|--------------------------------------------------------------------------
| LOAD RECORD FOR EDITING
|--------------------------------------------------------------------------
*/

$editRecord = null;

$editId = filter_input(
    INPUT_GET,
    'edit',
    FILTER_VALIDATE_INT
);

if ($editId) {

    $editStmt = $pdo->prepare("
        SELECT *
        FROM staff_teaching_timetable
        WHERE id = ?
        LIMIT 1
    ");

    $editStmt->execute([$editId]);

    $editRecord = $editStmt->fetch(PDO::FETCH_ASSOC);

    if (!$editRecord) {
        $error = 'The requested timetable record was not found.';
    }
}

$editDurationMinutes = 120;

if ($editRecord) {

    $editStartTimestamp = strtotime($editRecord['start_time']);
    $editEndTimestamp = strtotime($editRecord['end_time']);

    if (
        $editStartTimestamp !== false &&
        $editEndTimestamp !== false
    ) {

        $calculatedDuration = (int)(
            ($editEndTimestamp - $editStartTimestamp) / 60
        );

        if ($calculatedDuration > 0) {
            $editDurationMinutes = $calculatedDuration;
        }
    }
}

/*
|--------------------------------------------------------------------------
| FILTERS
|--------------------------------------------------------------------------
*/

$filterDay = trim($_GET['day'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');

$sql = "
    SELECT
        stt.*,
        sp.full_name,
        sp.staff_number,
        c.course_name,
        cu.unit_code,
        cu.unit_name
    FROM staff_teaching_timetable stt
    INNER JOIN staff_course_assignments sca
        ON stt.assignment_id = sca.id
    INNER JOIN staff_profiles sp
        ON sca.staff_id = sp.id
    INNER JOIN courses c
        ON sca.course_id = c.id
    LEFT JOIN course_units cu
        ON stt.unit_id = cu.id
       AND cu.course_id = sca.course_id
    WHERE 1 = 1
";

$params = [];

if (in_array($filterDay, $days, true)) {
    $sql .= " AND stt.day_of_week = ?";
    $params[] = $filterDay;
}

if (in_array($filterStatus, ['Active', 'Cancelled'], true)) {
    $sql .= " AND stt.schedule_status = ?";
    $params[] = $filterStatus;
}

$sql .= "
    ORDER BY
        FIELD(
            stt.day_of_week,
            'Monday',
            'Tuesday',
            'Wednesday',
            'Thursday',
            'Friday',
            'Saturday',
            'Sunday'
        ),
        stt.start_time,
        sp.full_name
";

$listStmt = $pdo->prepare($sql);
$listStmt->execute($params);

$timetables = $listStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| STATISTICS
|--------------------------------------------------------------------------
*/

$statsStmt = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(
            CASE
                WHEN schedule_status = 'Active' THEN 1
                ELSE 0
            END
        ) AS active,
        SUM(
            CASE
                WHEN schedule_status = 'Cancelled' THEN 1
                ELSE 0
            END
        ) AS cancelled
    FROM staff_teaching_timetable
");

$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

$totalSchedules = (int)($stats['total'] ?? 0);
$activeSchedules = (int)($stats['active'] ?? 0);
$cancelledSchedules = (int)($stats['cancelled'] ?? 0);

/*
|--------------------------------------------------------------------------
| GROUP COURSE UNITS BY SEMESTER / TERM
|--------------------------------------------------------------------------
*/

$groupedUnits = [];

foreach ($semesters as $semesterName) {
    $groupedUnits[$semesterName] = [];
}

foreach ($courseUnits as $unit) {

    $unitSemester = trim(
        (string)($unit['semester'] ?? '')
    );

    if (isset($groupedUnits[$unitSemester])) {
        $groupedUnits[$unitSemester][] = $unit;
    }
}

/*
|--------------------------------------------------------------------------
| INCLUDE EXISTING EDIT UNIT
|--------------------------------------------------------------------------
|
| The current timetable unit is added back to the dropdown when editing.
|
| This ensures that the unit remains selectable even though it already
| has an active timetable record.
|
*/

if (
    $editRecord &&
    !empty($editRecord['unit_id'])
) {

    $existingUnitStmt = $pdo->prepare("
        SELECT
            id,
            course_id,
            unit_code,
            unit_name,
            semester
        FROM course_units
        WHERE id = ?
        LIMIT 1
    ");

    $existingUnitStmt->execute([
        $editRecord['unit_id']
    ]);

    $existingEditUnit = $existingUnitStmt->fetch(PDO::FETCH_ASSOC);

    if ($existingEditUnit) {

        $existingSemester = trim(
            (string)($existingEditUnit['semester'] ?? '')
        );

        if (!isset($groupedUnits[$existingSemester])) {
            $groupedUnits[$existingSemester] = [];
        }

        $alreadyIncluded = false;

        foreach (
            $groupedUnits[$existingSemester] as $existingUnit
        ) {

            if (
                (int)$existingUnit['id'] ===
                (int)$existingEditUnit['id']
            ) {
                $alreadyIncluded = true;
                break;
            }
        }

        if (!$alreadyIncluded) {

            $existingAssignmentStmt = $pdo->prepare("
                SELECT staff_id
                FROM staff_course_assignments
                WHERE id = ?
                LIMIT 1
            ");

            $existingAssignmentStmt->execute([
                $editRecord['assignment_id']
            ]);

            $existingEditStaffId = $existingAssignmentStmt->fetchColumn();

            $existingEditUnit['assigned_staff_ids'] =
                $existingEditStaffId
                    ? (string)$existingEditStaffId
                    : '';

            $groupedUnits[$existingSemester][] = $existingEditUnit;
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Teaching Timetable | Xponent College</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link
    href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
    rel="stylesheet"
>

<style>

:root {
    --navy:#10243a;
    --navy-light:#1b3b5c;
    --gold:#d6a52b;
    --gold-light:#f7edcf;
    --background:#f4f6fa;
    --white:#fff;
    --text:#26364a;
    --muted:#748196;
    --border:#e5eaf1;
    --green:#16834b;
    --red:#b33b3b;
    --shadow:0 5px 20px rgba(16,36,58,.06);
}

* {
    box-sizing:border-box;
}

body {
    margin:0;
    font-family:Inter,Arial,sans-serif;
    background:var(--background);
    color:var(--text);
}

a {
    text-decoration:none;
}

.header {
    background:linear-gradient(120deg,#10243a,#1b3d5c);
    color:white;
    padding:23px 5%;
    border-bottom:4px solid var(--gold);
}

.header-inner {
    max-width:1500px;
    margin:auto;
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:20px;
    flex-wrap:wrap;
}

.brand {
    display:flex;
    align-items:center;
    gap:14px;
}

.brand-icon {
    width:47px;
    height:47px;
    border-radius:12px;
    background:var(--gold);
    color:var(--navy);
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:22px;
    font-weight:800;
}

.brand h2 {
    margin:0;
    font-size:17px;
    font-weight:800;
    letter-spacing:.5px;
}

.brand p {
    margin:5px 0 0;
    font-size:11px;
    color:#c5d1df;
    letter-spacing:1.5px;
}

.header-tag {
    color:#f2d78e;
    font-size:12px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:1px;
}

.container {
    max-width:1500px;
    margin:32px auto;
    padding:0 25px 45px;
}

.breadcrumb {
    display:flex;
    align-items:center;
    gap:9px;
    font-size:12px;
    color:var(--muted);
    margin-bottom:25px;
    flex-wrap:wrap;
}

.breadcrumb a {
    color:var(--navy-light);
    font-weight:700;
}

.page-heading {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:20px;
    flex-wrap:wrap;
    margin-bottom:27px;
}

.page-heading h1 {
    color:var(--navy);
    font-size:27px;
    font-weight:800;
    margin:0;
}

.page-heading p {
    color:var(--muted);
    font-size:13px;
    margin:8px 0 0;
}

.back-btn {
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:11px 16px;
    background:white;
    border:1px solid var(--border);
    border-radius:8px;
    color:var(--navy);
    font-size:12px;
    font-weight:700;
}

.back-btn:hover {
    background:var(--gold-light);
    border-color:var(--gold);
}

.alert {
    display:flex;
    align-items:center;
    gap:11px;
    padding:15px 17px;
    border-radius:9px;
    margin-bottom:20px;
    font-size:13px;
    font-weight:500;
}

.alert-icon {
    width:24px;
    height:24px;
    border-radius:50%;
    display:flex;
    align-items:center;
    justify-content:center;
    font-weight:800;
    flex-shrink:0;
}

.alert-success {
    background:#e6f6ec;
    color:#176b39;
    border:1px solid #c5e9d1;
}

.alert-success .alert-icon {
    background:#c5e9d1;
}

.alert-error {
    background:#fff0f0;
    color:#9c2020;
    border:1px solid #f2d0d0;
}

.alert-error .alert-icon {
    background:#f2d0d0;
}

.stats-grid {
    display:grid;
    grid-template-columns:repeat(3,1fr);
    gap:20px;
    margin-bottom:25px;
}

.stat-card {
    background:white;
    border:1px solid var(--border);
    border-radius:12px;
    padding:22px;
    display:flex;
    align-items:center;
    gap:17px;
    box-shadow:var(--shadow);
}

.stat-icon {
    width:49px;
    height:49px;
    border-radius:12px;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:22px;
    font-weight:800;
    flex-shrink:0;
}

.stat-blue {
    background:#e8eff8;
    color:#245783;
}

.stat-green {
    background:#e4f5eb;
    color:var(--green);
}

.stat-red {
    background:#fdeaea;
    color:var(--red);
}

.stat-card p {
    margin:0 0 6px;
    color:var(--muted);
    font-size:12px;
    font-weight:600;
}

.stat-card h3 {
    margin:0;
    color:var(--navy);
    font-size:25px;
    font-weight:800;
}

.card {
    background:white;
    border:1px solid var(--border);
    padding:26px;
    border-radius:12px;
    margin-bottom:25px;
    box-shadow:var(--shadow);
}

.card-heading {
    display:flex;
    align-items:center;
    gap:13px;
    margin-bottom:23px;
}

.heading-icon {
    width:43px;
    height:43px;
    background:var(--gold-light);
    color:#987015;
    border-radius:10px;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:20px;
    flex-shrink:0;
}

.card-heading h3 {
    margin:0;
    color:var(--navy);
    font-size:17px;
    font-weight:800;
}

.card-heading p {
    margin:5px 0 0;
    color:var(--muted);
    font-size:12px;
}

.form-grid {
    display:grid;
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:21px;
}

.form-group label,
.filter-group label {
    display:block;
    color:var(--navy);
    font-size:12px;
    font-weight:700;
    margin-bottom:9px;
}

.required {
    color:#c0392b;
}

.form-group input,
.form-group select,
.filter-group select {
    width:100%;
    height:46px;
    padding:0 13px;
    border:1px solid #dce3ed;
    border-radius:8px;
    background:#fbfcfe;
    color:var(--text);
    font-family:inherit;
    font-size:12px;
    outline:none;
    transition:.2s;
}

.form-group input:focus,
.form-group select:focus,
.filter-group select:focus {
    border-color:var(--gold);
    box-shadow:0 0 0 3px rgba(214,165,43,.13);
}

.form-group input::placeholder {
    color:#a1aab8;
}

.form-actions {
    display:flex;
    align-items:center;
    gap:12px;
    margin-top:25px;
    flex-wrap:wrap;
}

.btn {
    border:none;
    cursor:pointer;
    padding:12px 18px;
    border-radius:8px;
    font-family:inherit;
    font-size:12px;
    font-weight:800;
    transition:.2s;
}

.btn-primary {
    background:var(--gold);
    color:var(--navy);
}

.btn-primary:hover {
    background:#e7bb4e;
    transform:translateY(-1px);
    box-shadow:0 4px 12px rgba(214,165,43,.2);
}

.btn-secondary {
    background:#edf0f5;
    color:var(--navy);
}

.btn-secondary:hover {
    background:#dfe5ee;
}

.filter-form {
    display:grid;
    grid-template-columns:1fr 1fr auto auto;
    gap:17px;
    align-items:end;
}

.filter-group select {
    background:white;
}

.filter-actions {
    display:flex;
    gap:9px;
    flex-wrap:wrap;
}

.clear-link {
    display:inline-flex;
    justify-content:center;
    align-items:center;
    padding:11px 14px;
    color:var(--muted);
    font-size:12px;
    font-weight:700;
}

.clear-link:hover {
    color:var(--navy);
}

.table-toolbar {
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:15px;
    flex-wrap:wrap;
    margin-bottom:19px;
}

.table-count {
    color:var(--muted);
    font-size:12px;
}

.table-count strong {
    color:var(--navy);
}

.search-box {
    width:285px;
    max-width:100%;
}

.search-box input {
    width:100%;
    height:42px;
    padding:0 13px;
    border:1px solid var(--border);
    border-radius:8px;
    background:#fbfcfe;
    font-family:inherit;
    font-size:12px;
    outline:none;
}

.search-box input:focus {
    border-color:var(--gold);
}

.table-wrapper {
    width:100%;
    overflow-x:auto;
    border:1px solid var(--border);
    border-radius:9px;
}

table {
    width:100%;
    min-width:1300px;
    border-collapse:collapse;
}

th {
    padding:15px 14px;
    background:#f2f5f9;
    color:#52647a;
    text-align:left;
    font-size:10px;
    text-transform:uppercase;
    letter-spacing:.7px;
    font-weight:800;
    border-bottom:1px solid var(--border);
    white-space:nowrap;
}

td {
    padding:14px;
    border-bottom:1px solid #edf0f5;
    color:var(--text);
    font-size:12px;
    vertical-align:middle;
}

tbody tr:last-child td {
    border-bottom:none;
}

tbody tr:hover {
    background:#fafbfd;
}

.record-number {
    color:var(--muted);
    font-weight:700;
}

.staff-name {
    color:var(--navy);
    font-weight:700;
}

.staff-number {
    color:var(--navy-light);
    font-weight:700;
}

.course-name {
    font-weight:600;
}

.time-cell {
    white-space:nowrap;
    font-weight:600;
}

.room-cell {
    font-weight:600;
}

.group-cell {
    color:#64748b;
}

.status {
    display:inline-flex;
    align-items:center;
    gap:6px;
    padding:6px 10px;
    border-radius:20px;
    font-size:10px;
    font-weight:800;
    white-space:nowrap;
}

.status-dot {
    width:6px;
    height:6px;
    border-radius:50%;
    background:currentColor;
}

.status-active {
    background:#e3f5e9;
    color:#16834b;
}

.status-cancelled {
    background:#fdeaea;
    color:#b33b3b;
}

.actions {
    display:flex;
    gap:7px;
    align-items:center;
    flex-wrap:wrap;
}

.actions form {
    margin:0;
}

.btn-edit,
.btn-cancel,
.btn-reactivate {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    padding:8px 11px;
    border-radius:6px;
    font-family:inherit;
    font-size:10px;
    font-weight:800;
    cursor:pointer;
    border:1px solid transparent;
    transition:.2s;
}

.btn-edit {
    background:var(--gold-light);
    border-color:#eedda9;
    color:#85620e;
}

.btn-edit:hover {
    background:var(--gold);
    color:var(--navy);
}

.btn-cancel {
    background:#fff2f2;
    border-color:#f1d0d0;
    color:#b33b3b;
}

.btn-cancel:hover {
    background:#b33b3b;
    color:white;
}

.btn-reactivate {
    background:#e8f6ed;
    border-color:#c5e9d1;
    color:#16834b;
}

.btn-reactivate:hover {
    background:#16834b;
    color:white;
}

.empty-state {
    text-align:center;
    padding:45px 15px;
    color:var(--muted);
}

.empty-icon {
    font-size:37px;
    margin-bottom:12px;
}

.empty-state strong {
    display:block;
    color:var(--navy);
    font-size:14px;
    margin-bottom:7px;
}

.empty-state p {
    font-size:12px;
    margin:0;
}

.footer {
    text-align:center;
    color:var(--muted);
    font-size:11px;
    padding:20px 10px 0;
}

@media(max-width:1050px) {

    .form-grid {
        grid-template-columns:repeat(2,minmax(0,1fr));
    }

    .filter-form {
        grid-template-columns:1fr 1fr;
    }
}

@media(max-width:750px) {

    .stats-grid {
        grid-template-columns:1fr 1fr;
    }
}

@media(max-width:550px) {

    .header {
        padding:19px 20px;
    }

    .brand h2 {
        font-size:14px;
    }

    .header-tag {
        display:none;
    }

    .container {
        margin:23px auto;
        padding:0 14px 35px;
    }

    .page-heading h1 {
        font-size:22px;
    }

    .stats-grid {
        grid-template-columns:1fr;
        gap:12px;
    }

    .card {
        padding:18px;
    }

    .form-grid,
    .filter-form {
        grid-template-columns:1fr;
    }

    .form-actions {
        flex-direction:column;
        align-items:stretch;
    }

    .form-actions .btn {
        width:100%;
    }

    .filter-actions {
        flex-direction:column;
    }

    .filter-actions .btn,
    .filter-actions .clear-link {
        width:100%;
    }

    .search-box {
        width:100%;
    }
}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div class="header-inner">

        <div class="brand">

            <div class="brand-icon">X</div>

            <div>
                <h2>XPONENT GLOBAL</h2>
                <p>TECHNICAL TRAINING COLLEGE</p>
            </div>

        </div>

        <div class="header-tag">
            Administration Portal
        </div>

    </div>

</header>

<main class="container">

    <div class="breadcrumb">

        <a href="dashboard.php">Dashboard</a>

        <span>/</span>

        <span>Staff Management</span>

        <span>/</span>

        <span>Teaching Timetable</span>

    </div>

    <div class="page-heading">

        <div>

            <h1>Teaching Timetable</h1>

            <p>
                Schedule, monitor and manage staff teaching sessions.
            </p>

        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>

    </div>

    <?php if ($success): ?>

        <div class="alert alert-success">

            <span class="alert-icon">✓</span>

            <span><?= e($success) ?></span>

        </div>

    <?php endif; ?>

    <?php if ($error): ?>

        <div class="alert alert-error">

            <span class="alert-icon">!</span>

            <span><?= e($error) ?></span>

        </div>

    <?php endif; ?>

    <!-- STATISTICS -->

    <section class="stats-grid">

        <div class="stat-card">

            <div class="stat-icon stat-blue">▤</div>

            <div>
                <p>Total Schedules</p>
                <h3><?= number_format($totalSchedules) ?></h3>
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon stat-green">✓</div>

            <div>
                <p>Active Schedules</p>
                <h3><?= number_format($activeSchedules) ?></h3>
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon stat-red">×</div>

            <div>
                <p>Cancelled Schedules</p>
                <h3><?= number_format($cancelledSchedules) ?></h3>
            </div>

        </div>

    </section>

    <!-- CREATE OR EDIT TIMETABLE -->

    <section class="card">

        <div class="card-heading">

            <div class="heading-icon">
                <?= $editRecord ? '✎' : '+' ?>
            </div>

            <div>

                <h3>
                    <?= $editRecord
                        ? 'Edit Teaching Schedule'
                        : 'Create Teaching Schedule' ?>
                </h3>

                <p>
                    <?= $editRecord
                        ? 'Update the details of this teaching session.'
                        : 'Assign a staff member, course unit, classroom and teaching time.' ?>
                </p>

            </div>

        </div>

        <?php if (empty($assignments)): ?>

            <div class="empty-state">

                <div class="empty-icon">▤</div>

                <strong>No Active Staff Course Assignments</strong>

                <p>
                    Assign courses to staff members before creating teaching timetables.
                </p>

            </div>

        <?php elseif (empty($courseUnits) && !$editRecord): ?>

            <div class="empty-state">

                <div class="empty-icon">▤</div>

                <strong>All Available Units Have Been Scheduled</strong>

                <p>
                    All currently available course units have active timetable records.
                    Cancel an existing schedule if you want to make its unit available again.
                </p>

            </div>

        <?php else: ?>

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="save"
                >

                <input
                    type="hidden"
                    name="id"
                    value="<?= e($editRecord['id'] ?? '') ?>"
                >

                <div class="form-grid">

                    <div class="form-group">

                        <label for="assignment_id">
                            Staff and Assigned Course
                            <span class="required">*</span>
                        </label>

                        <select
                            name="assignment_id"
                            id="assignment_id"
                            required
                        >

                            <option value="">
                                Select Staff and Course
                            </option>

                            <?php foreach ($assignments as $assignment): ?>

                                <option
                                    value="<?= e($assignment['id']) ?>"
                                    data-course-id="<?= e($assignment['course_id']) ?>"
                                    data-staff-id="<?= e($assignment['staff_id']) ?>"
                                    <?= (
                                        isset($editRecord['assignment_id']) &&
                                        $editRecord['assignment_id'] == $assignment['id']
                                    ) ? 'selected' : '' ?>
                                >

                                    <?= e($assignment['full_name']) ?>

                                    (<?= e($assignment['staff_number']) ?>)

                                    - <?= e($assignment['course_name']) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <!-- GROUPED COURSE UNIT DROPDOWN -->

                    <div class="form-group">

                        <label for="unit_id">
                            Course Unit
                            <span class="required">*</span>
                        </label>

                        <select
                            name="unit_id"
                            id="unit_id"
                            required
                        >

                            <option value="">
                                Select Staff and Course First
                            </option>

                            <?php foreach ($groupedUnits as $semesterName => $units): ?>

                                <?php if (!empty($units)): ?>

                                    <optgroup label="<?= e($semesterName) ?>">

                                        <?php foreach ($units as $unit): ?>

                                            <option
                                                value="<?= (int)$unit['id'] ?>"
                                                data-course-id="<?= (int)$unit['course_id'] ?>"
                                                data-staff-ids="<?= e($unit['assigned_staff_ids'] ?? '') ?>"
                                                data-semester="<?= e($unit['semester'] ?? '') ?>"
                                                <?= (
                                                    isset($editRecord['unit_id']) &&
                                                    (int)$editRecord['unit_id'] === (int)$unit['id']
                                                ) ? 'selected' : '' ?>
                                            >

                                                <?= e($unit['unit_code']) ?>
                                                -
                                                <?= e($unit['unit_name']) ?>

                                            </option>

                                        <?php endforeach; ?>

                                    </optgroup>

                                <?php endif; ?>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="form-group">

                        <label for="day_of_week">
                            Day of the Week
                            <span class="required">*</span>
                        </label>

                        <select
                            name="day_of_week"
                            id="day_of_week"
                            required
                        >

                            <option value="">
                                Select Day
                            </option>

                            <?php foreach ($days as $day): ?>

                                <option
                                    value="<?= e($day) ?>"
                                    <?= (
                                        ($editRecord['day_of_week'] ?? '') === $day
                                    ) ? 'selected' : '' ?>
                                >
                                    <?= e($day) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="form-group">

                        <label for="start_time">
                            Starting Time
                            <span class="required">*</span>
                        </label>

                        <select
                            id="start_time"
                            name="start_time"
                            required
                        >

                            <option value="">
                                Select Starting Time
                            </option>

                            <?php

                            $selectedStartTime = isset($editRecord['start_time'])
                                ? substr($editRecord['start_time'], 0, 5)
                                : '';

                            for (
                                $minutes = 7 * 60;
                                $minutes <= 18 * 60;
                                $minutes += 30
                            ):

                                $timeValue = sprintf(
                                    '%02d:%02d',
                                    intdiv($minutes, 60),
                                    $minutes % 60
                                );

                            ?>

                                <option
                                    value="<?= e($timeValue) ?>"
                                    <?= (
                                        $selectedStartTime === $timeValue
                                    ) ? 'selected' : '' ?>
                                >

                                    <?= e(date(
                                        'h:i A',
                                        strtotime($timeValue)
                                    )) ?>

                                </option>

                            <?php endfor; ?>

                            <?php

                            if (
                                $selectedStartTime !== '' &&
                                !in_array(
                                    $selectedStartTime,
                                    array_map(
                                        static function ($m) {
                                            return sprintf(
                                                '%02d:%02d',
                                                intdiv($m, 60),
                                                $m % 60
                                            );
                                        },
                                        range(7 * 60, 18 * 60, 30)
                                    ),
                                    true
                                )
                            ):

                            ?>

                                <option
                                    value="<?= e($selectedStartTime) ?>"
                                    selected
                                >

                                    <?= e(date(
                                        'h:i A',
                                        strtotime($selectedStartTime)
                                    )) ?>
                                    (existing)

                                </option>

                            <?php endif; ?>

                        </select>

                    </div>

                    <div class="form-group">

                        <label for="duration_minutes">
                            Lesson Duration
                            <span class="required">*</span>
                        </label>

                        <select
                            id="duration_minutes"
                            name="duration_minutes"
                            required
                        >

                            <?php foreach (range(30, 240, 15) as $durationOption): ?>

                                <option
                                    value="<?= $durationOption ?>"
                                    <?= (
                                        $editDurationMinutes === $durationOption
                                    ) ? 'selected' : '' ?>
                                >

                                    <?= $durationOption >= 60
                                        ? (int)($durationOption / 60)
                                            . ' hr '
                                            . (
                                                $durationOption % 60
                                                    ? ($durationOption % 60) . ' min'
                                                    : ''
                                            )
                                        : $durationOption . ' min' ?>

                                </option>

                            <?php endforeach; ?>

                            <?php if (
                                !in_array(
                                    $editDurationMinutes,
                                    range(30, 240, 15),
                                    true
                                )
                            ): ?>

                                <option
                                    value="<?= (int)$editDurationMinutes ?>"
                                    selected
                                >

                                    <?= (int)$editDurationMinutes ?>
                                    minutes (existing)

                                </option>

                            <?php endif; ?>

                        </select>

                    </div>

                    <div class="form-group">

                        <label for="end_time">
                            Calculated Ending Time
                        </label>

                        <input
                            type="text"
                            id="end_time"
                            name="end_time_display"
                            value="<?= e(
                                isset($editRecord['end_time'])
                                    ? date(
                                        'h:i A',
                                        strtotime($editRecord['end_time'])
                                    )
                                    : ''
                            ) ?>"
                            placeholder="Calculated automatically"
                            readonly
                        >

                    </div>

                    <div class="form-group">

                        <label for="room">
                            Classroom / Training Room
                            <span class="required">*</span>
                        </label>

                        <select
                            id="room"
                            name="room"
                            required
                        >

                            <option value="">
                                Select Classroom / Training Room
                            </option>

                            <?php foreach ($classrooms as $classroom): ?>

                                <option
                                    value="<?= e($classroom) ?>"
                                    <?= (
                                        ($editRecord['room'] ?? '') === $classroom
                                    ) ? 'selected' : '' ?>
                                >

                                    <?= e($classroom) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="form-group">

                        <label for="class_group">
                            Class Group
                        </label>

                        <select
                            id="class_group"
                            name="class_group"
                        >

                            <option value="">
                                Select Staff, Course and Unit First
                            </option>

                            <?php foreach ($classGroups as $group): ?>

                                <?php

                                $groupKey = $group['academic_year']
                                    . '|'
                                    . $group['intake_month']
                                    . '|'
                                    . $group['semester'];

                                $groupLabel = $group['course_name']
                                    . ' - '
                                    . $group['intake_month']
                                    . ' Intake - '
                                    . $group['academic_year']
                                    . ' - '
                                    . $group['semester'];

                                ?>

                                <option
                                    value="<?= e($groupKey) ?>"
                                    data-course-id="<?= (int)$group['course_id'] ?>"
                                    data-year="<?= e($group['academic_year']) ?>"
                                    data-semester="<?= e($group['semester']) ?>"
                                    data-intake="<?= e($group['intake_month']) ?>"
                                    <?= (
                                        ($editRecord['class_group'] ?? '') === $groupLabel
                                    ) ? 'selected' : '' ?>
                                >

                                    <?= e($groupLabel) ?>
                                    (<?= (int)$group['student_count'] ?> students)

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="form-group">

                        <label for="academic_year">
                            Academic Year
                        </label>

                        <input
                            type="text"
                            id="academic_year"
                            name="academic_year"
                            value="<?= e($editRecord['academic_year'] ?? '') ?>"
                            placeholder="Automatically selected"
                            readonly
                        >

                    </div>

                    <div class="form-group">

                        <label for="semester_display">
                            Semester / Term
                        </label>

                        <input
                            type="text"
                            id="semester_display"
                            value="<?= e($editRecord['semester'] ?? '') ?>"
                            placeholder="Automatically selected from course unit"
                            readonly
                        >

                    </div>

                </div>

                <div class="form-actions">

                    <button
                        type="submit"
                        class="btn btn-primary"
                    >

                        <?= $editRecord
                            ? 'Update Timetable'
                            : '+ Save Timetable' ?>

                    </button>

                    <?php if ($editRecord): ?>

                        <a
                            href="teaching_timetable.php"
                            class="btn btn-secondary"
                        >
                            Cancel Editing
                        </a>

                    <?php endif; ?>

                </div>

            </form>

        <?php endif; ?>

    </section>

    <!-- FILTERS -->

    <section class="card">

        <div class="card-heading">

            <div class="heading-icon">⌕</div>

            <div>

                <h3>Filter Teaching Timetables</h3>

                <p>
                    Find schedules by teaching day or status.
                </p>

            </div>

        </div>

        <form method="GET" class="filter-form">

            <div class="filter-group">

                <label for="filter_day">
                    Teaching Day
                </label>

                <select name="day" id="filter_day">

                    <option value="">
                        All Days
                    </option>

                    <?php foreach ($days as $day): ?>

                        <option
                            value="<?= e($day) ?>"
                            <?= (
                                $filterDay === $day
                            ) ? 'selected' : '' ?>
                        >
                            <?= e($day) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div class="filter-group">

                <label for="filter_status">
                    Schedule Status
                </label>

                <select name="status" id="filter_status">

                    <option value="">
                        All Statuses
                    </option>

                    <option
                        value="Active"
                        <?= (
                            $filterStatus === 'Active'
                        ) ? 'selected' : '' ?>
                    >
                        Active
                    </option>

                    <option
                        value="Cancelled"
                        <?= (
                            $filterStatus === 'Cancelled'
                        ) ? 'selected' : '' ?>
                    >
                        Cancelled
                    </option>

                </select>

            </div>

            <div class="filter-actions">

                <button
                    type="submit"
                    class="btn btn-primary"
                >
                    Apply Filters
                </button>

                <a
                    href="teaching_timetable.php"
                    class="clear-link"
                >
                    Clear Filters
                </a>

            </div>

        </form>

    </section>

    <!-- TIMETABLE RECORDS -->

    <section class="card">

        <div class="card-heading">

            <div class="heading-icon">▤</div>

            <div>

                <h3>Teaching Schedule Records</h3>

                <p>
                    View and manage all scheduled teaching sessions.
                </p>

            </div>

        </div>

        <div class="table-toolbar">

            <div class="table-count">

                Showing
                <strong>
                    <?= number_format(count($timetables)) ?>
                </strong>
                timetable records

            </div>

            <div class="search-box">

                <input
                    type="search"
                    id="timetableSearch"
                    placeholder="Search staff, course, unit, room or group..."
                    autocomplete="off"
                >

            </div>

        </div>

        <div class="table-wrapper">

            <table id="timetableTable">

                <thead>

                    <tr>

                        <th>#</th>
                        <th>Staff Name</th>
                        <th>Staff Number</th>
                        <th>Course</th>
                        <th>Unit Code</th>
                        <th>Unit Name</th>
                        <th>Day</th>
                        <th>Teaching Time</th>
                        <th>Room</th>
                        <th>Class Group</th>
                        <th>Academic Year</th>
                        <th>Status</th>
                        <th>Actions</th>

                    </tr>

                </thead>

                <tbody>

                    <?php if (empty($timetables)): ?>

                        <tr>

                            <td colspan="13">

                                <div class="empty-state">

                                    <div class="empty-icon">▤</div>

                                    <strong>
                                        No Teaching Schedules Found
                                    </strong>

                                    <p>
                                        There are no timetable records matching your current filters.
                                    </p>

                                </div>

                            </td>

                        </tr>

                    <?php else: ?>

                        <?php foreach ($timetables as $index => $record): ?>

                            <tr class="timetable-row">

                                <td>

                                    <span class="record-number">
                                        <?= $index + 1 ?>
                                    </span>

                                </td>

                                <td>

                                    <span class="staff-name">
                                        <?= e($record['full_name']) ?>
                                    </span>

                                </td>

                                <td>

                                    <span class="staff-number">
                                        <?= e($record['staff_number']) ?>
                                    </span>

                                </td>

                                <td>

                                    <span class="course-name">
                                        <?= e($record['course_name']) ?>
                                    </span>

                                </td>

                                <td>

                                    <span class="staff-number">
                                        <?= e($record['unit_code'] ?? 'Not Assigned') ?>
                                    </span>

                                </td>

                                <td>
                                    <?= e($record['unit_name'] ?? 'Not Assigned') ?>
                                </td>

                                <td>
                                    <?= e($record['day_of_week']) ?>
                                </td>

                                <td>

                                    <span class="time-cell">

                                        <?= e(date(
                                            'h:i A',
                                            strtotime($record['start_time'])
                                        )) ?>

                                        -

                                        <?= e(date(
                                            'h:i A',
                                            strtotime($record['end_time'])
                                        )) ?>

                                    </span>

                                </td>

                                <td>

                                    <span class="room-cell">
                                        <?= e($record['room']) ?>
                                    </span>

                                </td>

                                <td>

                                    <span class="group-cell">
                                        <?= e($record['class_group'] ?: '-') ?>
                                    </span>

                                </td>

                                <td>
                                    <?= e($record['academic_year'] ?: '-') ?>
                                </td>

                                <td>

                                    <?php if (
                                        $record['schedule_status'] === 'Active'
                                    ): ?>

                                        <span class="status status-active">

                                            <span class="status-dot"></span>

                                            Active

                                        </span>

                                    <?php else: ?>

                                        <span class="status status-cancelled">

                                            <span class="status-dot"></span>

                                            Cancelled

                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <div class="actions">

                                        <a
                                            href="teaching_timetable.php?edit=<?= (int)$record['id'] ?>"
                                            class="btn-edit"
                                        >
                                            Edit
                                        </a>

                                        <?php if (
                                            $record['schedule_status'] === 'Active'
                                        ): ?>

                                            <form
                                                method="POST"
                                                onsubmit="return confirm('Are you sure you want to cancel this teaching schedule?');"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e($csrfToken) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="cancel"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="id"
                                                    value="<?= (int)$record['id'] ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="btn-cancel"
                                                >
                                                    Cancel
                                                </button>

                                            </form>

                                        <?php else: ?>

                                            <form
                                                method="POST"
                                                onsubmit="return confirm('Reactivate this teaching schedule?');"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e($csrfToken) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="activate"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="id"
                                                    value="<?= (int)$record['id'] ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    class="btn-reactivate"
                                                >
                                                    Reactivate
                                                </button>

                                            </form>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

        <div class="footer">
            Xponent Global Technical Training College · Administration Portal
        </div>

    </section>

</main>

<footer class="footer">

    &copy; <?= date('Y') ?>
    Xponent Global Technical Training College.
    All Rights Reserved.

</footer>

<script>

/*
|--------------------------------------------------------------------------
| TIMETABLE SEARCH
|--------------------------------------------------------------------------
*/

const searchInput = document.getElementById('timetableSearch');

if (searchInput) {

    searchInput.addEventListener('input', function () {

        const searchTerm = this.value.toLowerCase().trim();

        document.querySelectorAll('.timetable-row').forEach(function (row) {

            const rowText = row.textContent.toLowerCase();

            row.style.display = rowText.includes(searchTerm)
                ? ''
                : 'none';

        });

    });

}

/*
|--------------------------------------------------------------------------
| FILTER COURSE UNITS BY SELECTED STAFF COURSE ASSIGNMENT
|--------------------------------------------------------------------------
|
| Only units that have not already been scheduled are loaded.
|
| When a unit is assigned to an active timetable, the PHP query removes
| it from the available list after the page reloads.
|
| The existing unit remains available when editing its own timetable.
|
*/

document.addEventListener('DOMContentLoaded', function () {

    const assignmentSelect = document.getElementById('assignment_id');

    const unitSelect = document.getElementById('unit_id');

    const classGroupSelect = document.getElementById('class_group');

    const academicYearInput = document.getElementById('academic_year');

    const semesterDisplay = document.getElementById('semester_display');

    const startTimeSelect = document.getElementById('start_time');

    const durationSelect = document.getElementById('duration_minutes');

    const endTimeDisplay = document.getElementById('end_time');

    const semesterOrder = [
        'Semester 1',
        'Semester 2',
        'Semester 3',
        'Term 1',
        'Term 2',
        'Term 3'
    ];

    /*
    |--------------------------------------------------------------------------
    | STORE AVAILABLE COURSE UNIT OPTIONS
    |--------------------------------------------------------------------------
    */

    const allUnitOptions = [];

    if (unitSelect) {

        Array.from(
            unitSelect.querySelectorAll('optgroup')
        ).forEach(function (group) {

            Array.from(
                group.querySelectorAll('option')
            ).forEach(function (option) {

                allUnitOptions.push({
                    option: option.cloneNode(true),
                    semester: group.label
                });

            });

        });

    }

    /*
    |--------------------------------------------------------------------------
    | STORE CLASS GROUP OPTIONS
    |--------------------------------------------------------------------------
    */

    const allGroupOptions = [];

    if (classGroupSelect) {

        Array.from(
            classGroupSelect.querySelectorAll('option')
        ).forEach(function (option) {

            if (option.value !== '') {
                allGroupOptions.push(option.cloneNode(true));
            }

        });

    }

    /*
    |--------------------------------------------------------------------------
    | GET SELECTED STAFF COURSE ASSIGNMENT
    |--------------------------------------------------------------------------
    */

    function getSelectedAssignment() {

        if (
            !assignmentSelect ||
            assignmentSelect.selectedIndex < 0
        ) {
            return null;
        }

        return assignmentSelect.options[
            assignmentSelect.selectedIndex
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | REFRESH CLASS GROUPS
    |--------------------------------------------------------------------------
    */

    function refreshClassGroups() {

        if (
            !classGroupSelect ||
            !assignmentSelect ||
            !unitSelect
        ) {
            return;
        }

        const assignment = getSelectedAssignment();

        const courseId = assignment
            ? assignment.dataset.courseId || ''
            : '';

        const selectedUnit = unitSelect.options[
            unitSelect.selectedIndex
        ];

        const unitSemester = selectedUnit
            ? selectedUnit.dataset.semester || ''
            : '';

        const previousValue = classGroupSelect.value;

        classGroupSelect.innerHTML = '';

        const placeholder = document.createElement('option');

        placeholder.value = '';

        placeholder.textContent =
            courseId && unitSemester
                ? 'Select Class Group'
                : 'Select Course Unit First';

        classGroupSelect.appendChild(placeholder);

        let matchingCount = 0;

        let previousStillAvailable = false;

        allGroupOptions.forEach(function (option) {

            if (
                option.dataset.courseId === courseId &&
                option.dataset.semester === unitSemester
            ) {

                const clone = option.cloneNode(true);

                classGroupSelect.appendChild(clone);

                matchingCount++;

                if (clone.value === previousValue) {
                    previousStillAvailable = true;
                }

            }

        });

        if (previousStillAvailable) {

            classGroupSelect.value = previousValue;

        } else if (matchingCount === 1) {

            classGroupSelect.selectedIndex = 1;

        } else {

            classGroupSelect.value = '';

        }

        updateAcademicDetails();

        if (
            matchingCount === 0 &&
            courseId &&
            unitSemester
        ) {

            const emptyOption = document.createElement('option');

            emptyOption.disabled = true;

            emptyOption.textContent =
                'No active student group for this course and semester';

            classGroupSelect.appendChild(emptyOption);

        }

    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE ACADEMIC DETAILS
    |--------------------------------------------------------------------------
    */

    function updateAcademicDetails() {

        if (
            !classGroupSelect ||
            !academicYearInput
        ) {
            return;
        }

        const selectedGroup = classGroupSelect.options[
            classGroupSelect.selectedIndex
        ];

        academicYearInput.value =
            selectedGroup && selectedGroup.value
                ? (selectedGroup.dataset.year || '')
                : '';

        if (semesterDisplay && unitSelect) {

            const selectedUnit = unitSelect.options[
                unitSelect.selectedIndex
            ];

            semesterDisplay.value =
                selectedUnit && selectedUnit.value
                    ? (selectedUnit.dataset.semester || '')
                    : '';

        }

    }

    /*
    |--------------------------------------------------------------------------
    | FILTER COURSE UNITS
    |--------------------------------------------------------------------------
    |
    | Only units belonging to the selected course and assigned lecturer
    | are displayed.
    |
    | The PHP query has already removed units with active timetables.
    |
    */

    function filterUnits() {

        if (
            !assignmentSelect ||
            !unitSelect
        ) {
            return;
        }

        const assignment = getSelectedAssignment();

        const courseId = assignment
            ? assignment.dataset.courseId || ''
            : '';

        const staffId = assignment
            ? assignment.dataset.staffId || ''
            : '';

        const previousUnit = unitSelect.value;

        unitSelect.innerHTML = '';

        const placeholder = document.createElement('option');

        placeholder.value = '';

        placeholder.textContent = courseId
            ? 'Select Course Unit'
            : 'Select Staff and Course First';

        unitSelect.appendChild(placeholder);

        let selectedUnitAvailable = false;

        let totalAvailableUnits = 0;

        semesterOrder.forEach(function (semesterName) {

            const matchingUnits = allUnitOptions.filter(function (item) {

                const assignedStaff = (
                    item.option.dataset.staffIds || ''
                )
                    .split(',')
                    .map(function (value) {
                        return value.trim();
                    });

                return (
                    item.semester === semesterName &&
                    item.option.dataset.courseId === courseId &&
                    assignedStaff.includes(staffId)
                );

            });

            if (matchingUnits.length === 0) {
                return;
            }

            const optgroup = document.createElement('optgroup');

            optgroup.label = semesterName;

            matchingUnits.forEach(function (item) {

                const clone = item.option.cloneNode(true);

                optgroup.appendChild(clone);

                totalAvailableUnits++;

                if (clone.value === previousUnit) {
                    selectedUnitAvailable = true;
                }

            });

            unitSelect.appendChild(optgroup);

        });

        if (selectedUnitAvailable) {

            unitSelect.value = previousUnit;

        } else {

            unitSelect.value = '';

        }

        if (
            courseId &&
            totalAvailableUnits === 0
        ) {

            const emptyOption = document.createElement('option');

            emptyOption.value = '';

            emptyOption.disabled = true;

            emptyOption.textContent =
                'No available units. All assigned units may already be scheduled.';

            unitSelect.appendChild(emptyOption);

        }

        refreshClassGroups();

    }

    /*
    |--------------------------------------------------------------------------
    | STAFF COURSE SELECTION
    |--------------------------------------------------------------------------
    */

    if (assignmentSelect) {

        assignmentSelect.addEventListener(
            'change',
            function () {

                filterUnits();

            }
        );

    }

    /*
    |--------------------------------------------------------------------------
    | COURSE UNIT SELECTION
    |--------------------------------------------------------------------------
    */

    if (unitSelect) {

        unitSelect.addEventListener(
            'change',
            function () {

                refreshClassGroups();

            }
        );

    }

    /*
    |--------------------------------------------------------------------------
    | CLASS GROUP SELECTION
    |--------------------------------------------------------------------------
    */

    if (classGroupSelect) {

        classGroupSelect.addEventListener(
            'change',
            function () {

                updateAcademicDetails();

            }
        );

    }

    /*
    |--------------------------------------------------------------------------
    | CALCULATE ENDING TIME
    |--------------------------------------------------------------------------
    */

    function updateEndTime() {

        if (
            !startTimeSelect ||
            !durationSelect ||
            !endTimeDisplay
        ) {
            return;
        }

        const start = startTimeSelect.value;

        const duration = parseInt(
            durationSelect.value,
            10
        );

        if (
            !start ||
            !Number.isFinite(duration)
        ) {

            endTimeDisplay.value = '';

            return;

        }

        const parts = start.split(':').map(Number);

        const totalMinutes =
            parts[0] * 60 +
            parts[1] +
            duration;

        if (totalMinutes >= 24 * 60) {

            endTimeDisplay.value = 'Past midnight';

            return;

        }

        const hours = Math.floor(
            totalMinutes / 60
        );

        const minutes = totalMinutes % 60;

        const date = new Date(
            2000,
            0,
            1,
            hours,
            minutes
        );

        endTimeDisplay.value = date.toLocaleTimeString(
            [],
            {
                hour: '2-digit',
                minute: '2-digit',
                hour12: true
            }
        );

    }

    if (startTimeSelect) {

        startTimeSelect.addEventListener(
            'change',
            updateEndTime
        );

    }

    if (durationSelect) {

        durationSelect.addEventListener(
            'change',
            updateEndTime
        );

    }

    /*
    |--------------------------------------------------------------------------
    | INITIALISE FORM
    |--------------------------------------------------------------------------
    */

    filterUnits();

    updateEndTime();

});

</script>

</body>
</html>
