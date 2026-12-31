
<?php

require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Get the student's latest enrolled course
$stmt = $pdo->prepare("
    SELECT
        sp.admission_number,
        u.full_name,
        c.id AS course_id,
        c.course_name,
        c.course_category,
        c.duration,
        e.academic_year,
        e.intake_month,
        e.semester,
        e.enrolment_status,
        e.enrolment_date
    FROM student_profiles sp
    INNER JOIN users u
        ON u.id = sp.user_id
    LEFT JOIN enrolments e
        ON e.student_id = sp.id
    LEFT JOIN courses c
        ON c.id = e.course_id
    WHERE sp.user_id = ?
    ORDER BY e.id DESC
    LIMIT 1
");

$stmt->execute([(int)$_SESSION['student_user_id']]);
$course = $stmt->fetch();

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Course | Xponent Global</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f3f5f9;
    color: #26364a;
}

.header {
    background: #10243a;
    padding: 20px 5%;
    color: white;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h2 {
    color: #c99a24;
    margin: 0;
    font-size: 21px;
}

.header p {
    margin-top: 5px;
    font-size: 12px;
}

.header a {
    background: #c99a24;
    color: #10243a;
    padding: 10px 16px;
    border-radius: 5px;
    text-decoration: none;
    font-weight: bold;
}

.container {
    max-width: 1100px;
    margin: 35px auto;
    padding: 0 20px;
}

.welcome {
    margin-bottom: 25px;
}

.welcome h1 {
    color: #10243a;
    margin-bottom: 8px;
}

.welcome p {
    color: #778397;
    line-height: 1.6;
}

.course-banner {
    background: linear-gradient(120deg, #10243a, #21476b);
    color: white;
    padding: 35px;
    border-radius: 12px;
    margin-bottom: 25px;
}

.course-banner small {
    color: #c99a24;
    font-weight: bold;
    letter-spacing: 1px;
}

.course-banner h2 {
    font-size: 27px;
    margin: 15px 0 10px;
}

.course-banner p {
    color: #d5e0ec;
    line-height: 1.7;
}

.course-tag {
    display: inline-block;
    background: #c99a24;
    color: #10243a;
    padding: 8px 14px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
    margin-top: 15px;
}

.section {
    background: white;
    padding: 25px;
    border-radius: 10px;
    margin-bottom: 25px;
    box-shadow: 0 3px 12px rgba(16,36,58,.05);
}

.section h2 {
    color: #10243a;
    margin-top: 0;
    margin-bottom: 22px;
    font-size: 19px;
}

.details {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.detail {
    padding: 16px;
    background: #f6f8fa;
    border-radius: 7px;
    overflow-wrap: anywhere;
}

.detail strong {
    display: block;
    color: #778397;
    font-size: 12px;
    margin-bottom: 8px;
}

.detail span {
    color: #10243a;
    font-size: 14px;
    font-weight: bold;
}

.notice {
    background: #fff8e8;
    color: #795b17;
    border: 1px solid #f1dfb0;
    padding: 18px;
    border-radius: 7px;
    line-height: 1.7;
    font-size: 13px;
}

.empty {
    background: white;
    padding: 30px;
    border-radius: 10px;
    text-align: center;
    line-height: 1.7;
    color: #778397;
}

footer {
    text-align: center;
    padding: 25px;
    color: #778397;
    font-size: 12px;
}

@media(max-width: 600px) {

    .details {
        grid-template-columns: 1fr;
    }

    .course-banner {
        padding: 25px;
    }

    .course-banner h2 {
        font-size: 22px;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div>
        <h2>XPONENT GLOBAL</h2>
        <p>Student Academic Portal</p>
    </div>

    <a href="dashboard.php">Back to Dashboard</a>

</header>


<main class="container">

    <div class="welcome">

        <h1>My Course</h1>

        <p>
            View your registered academic programme and enrolment details.
        </p>

    </div>


    <?php if ($course && !empty($course['course_id'])): ?>

        <section class="course-banner">

            <small>MY ENROLLED PROGRAMME</small>

            <h2><?= e($course['course_name']) ?></h2>

            <p>
                Welcome, <?= e($course['full_name']) ?>.
                This is your registered programme at
                Xponent Global Technical Training College.
            </p>

            <span class="course-tag">
                <?= e($course['course_category'] ?: 'Academic Programme') ?>
            </span>

        </section>


        <section class="section">

            <h2>Course Information</h2>

            <div class="details">

                <div class="detail">
                    <strong>Course Name</strong>
                    <span><?= e($course['course_name']) ?></span>
                </div>

                <div class="detail">
                    <strong>Course Category</strong>
                    <span><?= e($course['course_category'] ?: 'Not specified') ?></span>
                </div>

                <div class="detail">
                    <strong>Course Duration</strong>
                    <span><?= e($course['duration'] ?: 'Not specified') ?></span>
                </div>

                <div class="detail">
                    <strong>Admission Number</strong>
                    <span><?= e($course['admission_number']) ?></span>
                </div>

            </div>

        </section>


        <section class="section">

            <h2>Enrolment Information</h2>

            <div class="details">

                <div class="detail">
                    <strong>Academic Year</strong>
                    <span><?= e($course['academic_year'] ?: 'Not assigned') ?></span>
                </div>

                <div class="detail">
                    <strong>Intake Month</strong>
                    <span><?= e($course['intake_month'] ?: 'Not assigned') ?></span>
                </div>

                <div class="detail">
                    <strong>Semester / Term</strong>
                    <span><?= e($course['semester'] ?: 'Not assigned') ?></span>
                </div>

                <div class="detail">
                    <strong>Enrolment Date</strong>
                    <span><?= e($course['enrolment_date'] ?: 'Not provided') ?></span>
                </div>

                <div class="detail">
                    <strong>Enrolment Status</strong>
                    <span><?= e(ucfirst($course['enrolment_status'] ?: 'Not enrolled')) ?></span>
                </div>

            </div>

        </section>


        <section class="section">

            <h2>Academic Programme Information</h2>

            <div class="notice">
                Your course information is retrieved directly from the
                college database. Course units, assigned lecturers and
                learning materials will be connected in the next stages
                of the student portal.
            </div>

        </section>


    <?php else: ?>

        <div class="empty">

            <h2>No Course Assigned</h2>

            <p>
                You currently have no course enrolment linked to your
                student account. Please contact the college administration.
            </p>

        </div>

    <?php endif; ?>

</main>


<footer>
    &copy; <?= date('Y') ?> Xponent Global Technical Training College.
    All rights reserved.
</footer>

</body>
</html>
