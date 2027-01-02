
<?php

require_once __DIR__ . '/auth.php';

$staffProfileId = (int)$_SESSION['staff_profile_id'];

// ==========================================
// MARK ACTIVE COURSE ASSIGNMENTS AS VIEWED
// ==========================================

$viewStmt = $pdo->prepare("
    UPDATE staff_course_assignments
    SET staff_viewed_at = NOW()
    WHERE staff_id = ?
      AND assignment_status = 'Active'
      AND staff_viewed_at IS NULL
");

$viewStmt->execute([$staffProfileId]);

// ==========================================
// FETCH ACTIVE ASSIGNED COURSES
// ==========================================

$stmt = $pdo->prepare("
    SELECT
        sca.id AS assignment_id,
        sca.assigned_date,
        sca.assignment_status,
        c.id AS course_id,
        c.course_name,
        c.course_category,
        c.duration,
        c.course_description
    FROM staff_course_assignments sca
    INNER JOIN courses c
        ON c.id = sca.course_id
    WHERE sca.staff_id = ?
      AND sca.assignment_status = 'Active'
    ORDER BY c.course_name ASC
");

$stmt->execute([$staffProfileId]);

$courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Escape output
function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Courses | Xponent College</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f1f3f7;
    color: #26364a;
}

.header {
    background: #102c50;
    color: white;
    padding: 22px 5%;
}

.container {
    max-width: 1100px;
    margin: 35px auto;
    padding: 0 20px;
}

.back {
    display: inline-block;
    margin-bottom: 20px;
    color: #102c50;
    text-decoration: none;
    font-weight: bold;
}

.back:hover {
    color: #b18416;
}

.course-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
    gap: 22px;
    margin-top: 25px;
}

.course-card {
    background: white;
    border-radius: 10px;
    padding: 25px;
    box-shadow: 0 3px 12px rgba(0,0,0,.06);
    border-top: 4px solid #d6a52b;
}

.course-card h3 {
    color: #102c50;
    margin-top: 0;
}

.course-card p {
    line-height: 1.6;
    color: #666;
}

.course-info {
    margin-top: 15px;
    font-size: 14px;
}

.course-info strong {
    color: #102c50;
}

.status {
    display: inline-block;
    background: #e3f5e9;
    color: #176b39;
    padding: 6px 12px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.empty {
    background: white;
    padding: 35px;
    border-radius: 10px;
    text-align: center;
    color: #777;
    margin-top: 25px;
}

@media(max-width: 600px) {

    .container {
        padding: 0 15px;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="header">

    <h2>XPONENT GLOBAL - STAFF PORTAL</h2>

</div>

<div class="container">

    <a href="dashboard.php" class="back">
        ← Back to Dashboard
    </a>

    <h2>My Assigned Courses</h2>

    <p>
        View the courses assigned to you by the college administration.
    </p>

    <?php if (empty($courses)): ?>

        <div class="empty">

            <h3>No Courses Assigned Yet</h3>

            <p>
                Please contact the college administration for course allocation.
            </p>

        </div>

    <?php else: ?>

        <div class="course-grid">

            <?php foreach ($courses as $course): ?>

                <div class="course-card">

                    <h3>
                        <?= e($course['course_name']) ?>
                    </h3>

                    <p>
                        <?= e(
                            $course['course_description']
                            ?: 'No course description available.'
                        ) ?>
                    </p>

                    <div class="course-info">

                        <p>
                            <strong>Category:</strong>
                            <?= e($course['course_category']) ?>
                        </p>

                        <p>
                            <strong>Duration:</strong>
                            <?= e($course['duration']) ?>
                        </p>

                        <p>
                            <strong>Assigned Date:</strong>
                            <?= e($course['assigned_date']) ?>
                        </p>

                    </div>

                    <span class="status">
                        ACTIVE ASSIGNMENT
                    </span>

                </div>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

</div>

</body>
</html>
