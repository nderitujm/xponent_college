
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

/*
|--------------------------------------------------------------------------
| Student information
|--------------------------------------------------------------------------
*/

$studentUserId = (int)$_SESSION['student_user_id'];
$studentName = $studentUser['full_name'] ?? 'Student';

/*
|--------------------------------------------------------------------------
| Retrieve learning materials for active student enrolments
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        lm.id,
        lm.title,
        lm.description,
        lm.original_name,
        lm.file_type,
        lm.file_size,
        lm.academic_year,
        lm.intake_month,
        lm.semester,
        lm.created_at,

        cu.unit_code,
        cu.unit_name,

        c.course_name,

        sfp.full_name AS lecturer_name

    FROM learning_materials lm

    INNER JOIN course_units cu
        ON cu.id = lm.unit_id

    INNER JOIN courses c
        ON c.id = cu.course_id

    LEFT JOIN staff_profiles sfp
        ON sfp.id = lm.lecturer_staff_id

    WHERE lm.material_status = 'active'

      AND cu.unit_status = 'Active'

      AND EXISTS (

          SELECT 1

          FROM student_profiles sp

          INNER JOIN enrolments en
              ON en.student_id = sp.id

          WHERE sp.user_id = ?

            AND en.enrolment_status = 'active'

            AND en.course_id = cu.course_id

            AND (
                CONVERT(en.academic_year USING utf8mb4)
                COLLATE utf8mb4_unicode_ci
                =
                CONVERT(lm.academic_year USING utf8mb4)
                COLLATE utf8mb4_unicode_ci
            )

            AND (
                CONVERT(en.semester USING utf8mb4)
                COLLATE utf8mb4_unicode_ci
                =
                CONVERT(lm.semester USING utf8mb4)
                COLLATE utf8mb4_unicode_ci
            )

            AND (

                (
                    CONVERT(lm.intake_month USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
                    =
                    _utf8mb4'' COLLATE utf8mb4_unicode_ci
                )

                OR

                (
                    CONVERT(lm.intake_month USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
                    =
                    CONVERT(en.intake_month USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
                )

            )

      )

    ORDER BY
        lm.academic_year DESC,
        lm.semester ASC,
        cu.unit_code ASC,
        lm.created_at DESC
");

$stmt->execute([$studentUserId]);

$materials = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Format file sizes
|--------------------------------------------------------------------------
*/

function formatFileSize($bytes)
{
    $bytes = (float)$bytes;

    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    }

    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }

    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    }

    return number_format($bytes) . ' bytes';
}

/*
|--------------------------------------------------------------------------
| Group materials by academic year, semester and unit
|--------------------------------------------------------------------------
*/

$groupedMaterials = [];

foreach ($materials as $material) {

    $key = $material['academic_year']
        . '|'
        . $material['semester']
        . '|'
        . $material['unit_code'];

    if (!isset($groupedMaterials[$key])) {

        $groupedMaterials[$key] = [
            'academic_year' => $material['academic_year'],
            'semester' => $material['semester'],
            'unit_code' => $material['unit_code'],
            'unit_name' => $material['unit_name'],
            'course_name' => $material['course_name'],
            'materials' => []
        ];

    }

    $groupedMaterials[$key]['materials'][] = $material;

}

$totalMaterials = count($materials);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Learning Materials | XPONENT TECHNICAL TRAINING COLLEGE</title>

<style>

:root {
    --navy: #10243a;
    --gold: #c99a24;
    --background: #f3f5f9;
    --white: #ffffff;
    --text: #26364a;
    --muted: #778397;
    --border: #e9edf3;
    --green: #16834a;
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

/* HEADER */

.header {
    background: var(--navy);
    color: white;
    padding: 22px 35px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h2 {
    color: var(--gold);
    font-size: 21px;
}

.header p {
    color: #d4dce7;
    font-size: 12px;
    margin-top: 5px;
}

.back-link {
    background: var(--gold);
    color: var(--navy);
    text-decoration: none;
    padding: 11px 17px;
    border-radius: 6px;
    font-size: 13px;
    font-weight: bold;
}

.back-link:hover {
    background: white;
}

/* MAIN CONTAINER */

.container {
    max-width: 1200px;
    margin: 30px auto;
    padding: 20px;
}

/* INTRODUCTION */

.intro {
    background: white;
    padding: 25px;
    border-radius: 10px;
    margin-bottom: 25px;
    border: 1px solid var(--border);
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.intro h1 {
    color: var(--navy);
    font-size: 23px;
    margin-bottom: 10px;
}

.intro p {
    color: var(--muted);
    line-height: 1.7;
    font-size: 14px;
}

.material-count {
    display: inline-block;
    margin-top: 15px;
    background: #fff5d9;
    color: #8c6715;
    padding: 8px 13px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

/* UNIT SECTION */

.unit-section {
    background: white;
    border: 1px solid var(--border);
    border-radius: 10px;
    overflow: hidden;
    margin-bottom: 22px;
    box-shadow: 0 3px 12px rgba(16,36,58,.035);
}

.unit-heading {
    padding: 20px 23px;
    border-bottom: 1px solid var(--border);
    background: #fbfcfe;
}

.unit-heading h2 {
    color: var(--navy);
    font-size: 17px;
    margin-bottom: 7px;
}

.unit-heading p {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.7;
}

/* MATERIAL TABLE */

.material-table-wrapper {
    width: 100%;
    overflow-x: auto;
}

.material-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 720px;
}

.material-table th {
    background: #f5f7fa;
    color: var(--navy);
    padding: 14px 16px;
    text-align: left;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: .4px;
    border-bottom: 1px solid var(--border);
}

.material-table td {
    padding: 16px;
    border-bottom: 1px solid var(--border);
    font-size: 12px;
    vertical-align: middle;
    line-height: 1.6;
}

.material-table tbody tr:hover {
    background: #fafbfd;
}

.material-table tr:last-child td {
    border-bottom: none;
}

/* MATERIAL DETAILS */

.material-title {
    color: var(--navy);
    font-weight: bold;
    font-size: 13px;
}

.material-description {
    color: var(--muted);
    margin-top: 5px;
    max-width: 330px;
    overflow-wrap: anywhere;
}

.file-name {
    color: var(--muted);
    overflow-wrap: anywhere;
    max-width: 190px;
}

.file-size {
    display: inline-block;
    background: #edf3fa;
    color: #315d91;
    padding: 5px 8px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: bold;
}

.lecturer {
    color: var(--text);
    font-weight: bold;
}

/* DOWNLOAD BUTTON */

.download-btn {
    display: inline-block;
    background: var(--navy);
    color: white;
    text-decoration: none;
    padding: 10px 13px;
    border-radius: 5px;
    font-size: 11px;
    font-weight: bold;
    white-space: nowrap;
    transition: .2s;
}

.download-btn:hover {
    background: var(--gold);
    color: var(--navy);
}

.download-btn.downloading {
    opacity: .7;
    cursor: wait;
}

/* EMPTY STATE */

.empty-state {
    background: white;
    padding: 45px 25px;
    border-radius: 10px;
    text-align: center;
    border: 1px solid var(--border);
}

.empty-icon {
    font-size: 42px;
    margin-bottom: 15px;
}

.empty-state h2 {
    color: var(--navy);
    font-size: 20px;
    margin-bottom: 12px;
}

.empty-state p {
    color: var(--muted);
    font-size: 14px;
    line-height: 1.7;
    max-width: 550px;
    margin: auto;
}

/* FOOTER */

.footer {
    background: white;
    border-top: 1px solid var(--border);
    padding: 25px;
    text-align: center;
    color: var(--muted);
    font-size: 12px;
}

/* MOBILE */

@media(max-width: 600px) {

    .header {
        padding: 18px;
    }

    .container {
        padding: 12px;
        margin-top: 15px;
    }

    .intro {
        padding: 20px;
    }

    .unit-heading {
        padding: 17px;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">

    <div>

        <h2>XPONENT TECHNICAL TRAINING COLLEGE</h2>

        <p>Student Learning Portal</p>

    </div>

    <a href="dashboard.php" class="back-link">
        ← Back to Dashboard
    </a>

</header>

<main class="container">

    <section class="intro">

        <h1>Reading and Learning Materials</h1>

        <p>

            Welcome, <?= e($studentName) ?>.

            Here you can access lecture notes, presentations,
            reading materials and other resources uploaded
            by your lecturers for your registered course units.

            Select Download to obtain a learning resource.

        </p>

        <span class="material-count">

            Available Materials: <?= (int)$totalMaterials ?>

        </span>

    </section>

    <?php if (!empty($groupedMaterials)): ?>

        <?php foreach ($groupedMaterials as $group): ?>

            <section class="unit-section">

                <div class="unit-heading">

                    <h2>
                        <?= e($group['unit_code']) ?>
                        — <?= e($group['unit_name']) ?>
                    </h2>

                    <p>

                        Course: <?= e($group['course_name']) ?>

                        <br>

                        Academic Year: <?= e($group['academic_year']) ?>

                        |

                        <?= e($group['semester']) ?>

                        <br>

                        Materials available:
                        <?= count($group['materials']) ?>

                    </p>

                </div>

                <div class="material-table-wrapper">

                    <table class="material-table">

                        <thead>

                            <tr>
                                <th>Learning Material</th>
                                <th>File</th>
                                <th>Lecturer</th>
                                <th>Date Uploaded</th>
                                <th>Size</th>
                                <th>Action</th>
                            </tr>

                        </thead>

                        <tbody>

                        <?php foreach ($group['materials'] as $material): ?>

                            <tr>

                                <td>

                                    <div class="material-title">
                                        <?= e($material['title']) ?>
                                    </div>

                                    <div class="material-description">

                                        <?= !empty($material['description'])
                                            ? nl2br(e($material['description']))
                                            : 'No description provided.' ?>

                                    </div>

                                </td>

                                <td>

                                    <div class="file-name">
                                        <?= e($material['original_name']) ?>
                                    </div>

                                </td>

                                <td>

                                    <span class="lecturer">

                                        <?= e(
                                            $material['lecturer_name']
                                            ?: 'Not specified'
                                        ) ?>

                                    </span>

                                </td>

                                <td>

                                    <?= e(date(
                                        'd M Y',
                                        strtotime($material['created_at'])
                                    )) ?>

                                </td>

                                <td>

                                    <span class="file-size">

                                        <?= e(
                                            formatFileSize($material['file_size'])
                                        ) ?>

                                    </span>

                                </td>

                                <td>

                                    <a
                                        class="download-btn"
                                        href="download_learning_material.php?id=<?= (int)$material['id'] ?>"
                                    >
                                        Download
                                    </a>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            </section>

        <?php endforeach; ?>

    <?php else: ?>

        <section class="empty-state">

            <div class="empty-icon">📚</div>

            <h2>No Learning Materials Available</h2>

            <p>

                There are currently no active learning materials
                available for your registered course units and
                academic period.

                Please check again later or contact your lecturer
                if you believe materials should already be available.

            </p>

        </section>

    <?php endif; ?>

</main>

<footer class="footer">

    &copy; <?= date('Y') ?>

    XPONENT TECHNICAL TRAINING COLLEGE.

    All rights reserved.

</footer>

<script>

/*
|--------------------------------------------------------------------------
| Prevent the shared preloader from remaining visible on downloads
|--------------------------------------------------------------------------
| A download does not navigate away from this page. The browser keeps
| the current page open, so the preloader must not remain displayed.
|--------------------------------------------------------------------------
*/

document.addEventListener('DOMContentLoaded', function () {

    const downloadLinks = document.querySelectorAll('.download-btn');

    downloadLinks.forEach(function (link) {

        link.addEventListener('click', function () {

            // Ignore modified clicks and links opened in another tab.
            if (
                event.ctrlKey ||
                event.metaKey ||
                event.shiftKey ||
                event.altKey ||
                (link.target && link.target !== '_self')
            ) {
                return;
            }

            // Find the shared preloader using common element selectors.
            const preloader = document.querySelector(
                '#preloader, .preloader, #page-preloader, .page-preloader'
            );

            if (preloader) {
                preloader.style.display = 'none';
                preloader.style.visibility = 'hidden';
                preloader.style.opacity = '0';
                preloader.style.pointerEvents = 'none';
            }

        });

    });

});

</script>

</body>
</html>
