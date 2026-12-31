
<?php
require_once __DIR__ . '/../config/database.php';

// Get and validate course ID
$course_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$course_id || $course_id < 1) {
    http_response_code(404);
    exit("Invalid course selected.");
}

// Fetch selected active course
$stmt = $pdo->prepare("
    SELECT id, course_name, course_category,
           course_description, image_path, duration
    FROM courses
    WHERE id = :id
      AND course_status = 'active'
    LIMIT 1
");

$stmt->execute(['id' => $course_id]);
$course = $stmt->fetch();

if (!$course) {
    http_response_code(404);
    exit("Course not found or currently unavailable.");
}

// Secure output function
function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// Validate course image
$image = str_replace('\\', '/', $course['image_path'] ?? '');

if (
    $image === '' ||
    strpos($image, 'assets/images/courses/') !== 0 ||
    strpos($image, '..') !== false
) {
    $image = null;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title><?= e($course['course_name']) ?> | Xponent Global College</title>

    <meta name="description"
          content="<?= e($course['course_description']) ?>">

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        /* COURSE DETAILS PAGE */

        .course-details-container {
            width: 90%;
            max-width: 1100px;
            margin: 50px auto;
        }

        .course-details-image {
            width: 100%;
            height: 420px;
            object-fit: cover;
            display: block;
            border-radius: 12px;
        }

        .course-details-content {
            background: #ffffff;
            padding: 40px;
            margin-top: 25px;
            border-radius: 12px;
            box-shadow: 0 5px 22px rgba(0,0,0,0.08);
        }

        .course-details-content h1 {
            color: var(--navy);
            font-size: 34px;
            margin: 12px 0;
        }

        .course-details-content h2 {
            color: var(--navy);
            font-size: 21px;
            margin-bottom: 10px;
        }

        .course-category {
            display: inline-block;
            background: #f6edda;
            color: #8a671b;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .course-duration {
            color: #555;
            font-weight: bold;
            margin: 15px 0;
        }

        .course-info-section {
            margin-top: 28px;
            padding-bottom: 20px;
            border-bottom: 1px solid #eeeeee;
        }

        .course-info-section p {
            color: #626b75;
            line-height: 1.9;
        }

        /* ACTION BUTTONS */

        .course-actions {
            display: flex;
            gap: 15px;
            flex-wrap: wrap;
            margin-top: 30px;
        }

        .course-actions a {
            display: inline-block;
            padding: 13px 25px;
            border-radius: 6px;
            text-decoration: none;
            font-weight: bold;
            transition: 0.3s ease;
        }

        .apply-btn {
            background: var(--gold);
            color: var(--navy);
        }

        .apply-btn:hover {
            background: var(--navy);
            color: #ffffff;
        }

        .back-btn {
            background: var(--navy);
            color: #ffffff;
        }

        .back-btn:hover {
            background: var(--blue);
        }

        /* RESPONSIVE DESIGN */

        @media(max-width: 700px) {

            .course-details-container {
                margin: 25px auto;
            }

            .course-details-image {
                height: 250px;
            }

            .course-details-content {
                padding: 22px;
            }

            .course-details-content h1 {
                font-size: 26px;
            }

            .course-actions {
                flex-direction: column;
            }

            .course-actions a {
                text-align: center;
            }
        }

    </style>

</head>

<body>

<!-- HEADER -->

<header class="site-header">

    <div class="container nav-container">

        <a href="../index.php" class="brand">

            <span class="brand-icon">X</span>

            <span>
                <strong>XPONENT GLOBAL</strong>
                <small>TECHNICAL TRAINING COLLEGE</small>
            </span>

        </a>

        <nav class="navigation">

            <a href="../index.php">Home</a>

            <a href="../index.php#about">About Us</a>

            <a href="../index.php#courses">Courses</a>

            <a href="../index.php#contact">Contact</a>

            <a href="../login.php" class="login-link">
                Student Portal
            </a>

        </nav>

    </div>

</header>


<!-- COURSE DETAILS -->

<main>

    <div class="course-details-container">

        <?php if ($image): ?>

            <img
                src="../<?= e($image) ?>"
                alt="<?= e($course['course_name']) ?>"
                class="course-details-image"
            >

        <?php endif; ?>


        <div class="course-details-content">

            <span class="course-category">
                <?= e($course['course_category']) ?>
            </span>

            <h1>
                <?= e($course['course_name']) ?>
            </h1>

            <p class="course-duration">
                Course Duration:
                <?= e($course['duration'] ?: 'Contact admissions') ?>
            </p>


            <!-- ABOUT THE COURSE -->

            <div class="course-info-section">

                <h2>About This Course</h2>

                <p>
                    <?= nl2br(e(
                        $course['course_description']
                        ?: 'Course information will be updated soon.'
                    )) ?>
                </p>

            </div>


            <!-- COURSE OBJECTIVES -->

            <div class="course-info-section">

                <h2>Course Objectives</h2>

                <p>
                    This programme is designed to help learners
                    develop relevant knowledge, practical skills
                    and professional competencies in
                    <?= e($course['course_name']) ?>.
                    Detailed learning objectives will be provided
                    by the college.
                </p>

            </div>


            <!-- ENTRY REQUIREMENTS -->

            <div class="course-info-section">

                <h2>Entry Requirements</h2>

                <p>
                    Applicants should contact the college's
                    admissions office to confirm the official
                    entry requirements for this programme.
                </p>

            </div>


            <!-- LEARNING OUTCOMES -->

            <div class="course-info-section">

                <h2>What You Will Learn</h2>

                <p>
                    Students will undertake theoretical and
                    practical learning relevant to their selected
                    programme. Specific course units and learning
                    outcomes will be provided by the college.
                </p>

            </div>


            <!-- APPLICATION BUTTONS -->

            <div class="course-actions">

                <a
                    href="../admissions/apply.php?course_id=<?= (int)$course['id'] ?>"
                    class="apply-btn"
                >
                    Apply Now
                </a>

                <a
                    href="../index.php#courses"
                    class="back-btn"
                >
                    Back to Courses
                </a>

            </div>

        </div>

    </div>

</main>


<!-- FOOTER -->

<footer class="site-footer">

    <div class="container">

        <h3>
            Xponent Global Technical Training College
        </h3>

        <p>
            Building skills. Creating opportunities.
        </p>

        <p>
            &copy; <?= date('Y') ?>
            Xponent Global Technical Training College.
            All rights reserved.
        </p>

    </div>

</footer>

</body>
</html>
