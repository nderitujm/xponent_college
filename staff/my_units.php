
<?php
require_once __DIR__ . '/auth.php';

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$staffId = (int) $_SESSION['staff_profile_id'];

// ==========================================
// MARK ACTIVE COURSE UNIT ASSIGNMENTS AS VIEWED
// ==========================================

$viewStmt = $pdo->prepare("
    UPDATE staff_course_unit_assignments scua

    INNER JOIN course_units cu
        ON cu.id = scua.course_unit_id

    INNER JOIN staff_course_assignments sca
        ON sca.staff_id = scua.staff_id
        AND sca.course_id = cu.course_id
        AND sca.assignment_status = 'Active'

    SET scua.staff_viewed_at = NOW()

    WHERE scua.staff_id = ?
      AND scua.assignment_status = 'Active'
      AND cu.unit_status = 'Active'
      AND scua.staff_viewed_at IS NULL
");

$viewStmt->execute([$staffId]);

// ==========================================
// FETCH ACTIVE ASSIGNED COURSE UNITS
// ==========================================

$stmt = $pdo->prepare("
    SELECT
        scua.id AS assignment_id,
        scua.assigned_date,
        cu.unit_code,
        cu.unit_name,
        cu.description,
        cu.semester,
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

$stmt->execute([$staffId]);
$units = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Units | Xponent College</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f2f4f8;
        }

        .header {
            background: #102c50;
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
            color: #d6a52b;
        }

        .header p {
            margin: 5px 0 0;
        }

        .back-link {
            background: #d6a52b;
            color: #102c50;
            padding: 10px 16px;
            border-radius: 5px;
            text-decoration: none;
            font-weight: bold;
        }

        .container {
            max-width: 1200px;
            margin: 30px auto;
            padding: 20px;
        }

        .intro {
            background: white;
            padding: 25px;
            border-radius: 10px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
        }

        .intro h2 {
            color: #102c50;
            margin-top: 0;
        }

        .units-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(270px, 1fr));
            gap: 20px;
        }

        .unit-card {
            background: white;
            padding: 23px;
            border-radius: 10px;
            border-top: 4px solid #d6a52b;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
        }

        .unit-card h3 {
            color: #102c50;
            margin-top: 0;
        }

        .unit-code {
            color: #b18416;
            font-weight: bold;
            margin-bottom: 12px;
        }

        .unit-card p {
            color: #555;
            line-height: 1.6;
        }

        .unit-meta {
            border-top: 1px solid #eee;
            margin-top: 15px;
            padding-top: 12px;
            font-size: 14px;
            color: #555;
        }

        .empty-state {
            background: white;
            padding: 35px;
            border-radius: 10px;
            text-align: center;
            color: #666;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
        }

        .empty-state h3 {
            color: #102c50;
        }

        .footer {
            text-align: center;
            padding: 25px;
            color: #777;
        }

        @media(max-width: 600px) {
            .header {
                padding: 18px;
            }

            .container {
                padding: 12px;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<header class="header">
    <div>
        <h2>XPONENT GLOBAL</h2>
        <p>Staff Management Portal</p>
    </div>

    <a href="dashboard.php" class="back-link">
        Back to Dashboard
    </a>
</header>

<main class="container">

    <section class="intro">
        <h2>My Assigned Course Units</h2>
        <p>
            View the course units assigned to you by the college
            administrator. Only active assignments are displayed.
        </p>
        <strong>Total Assigned Units: <?= count($units) ?></strong>
    </section>

    <?php if (count($units) > 0): ?>

        <section class="units-grid">

            <?php foreach ($units as $unit): ?>

                <article class="unit-card">

                    <h3><?= e($unit['unit_name']) ?></h3>

                    <div class="unit-code">
                        Unit Code: <?= e($unit['unit_code']) ?>
                    </div>

                    <p>
                        <strong>Course:</strong>
                        <?= e($unit['course_name']) ?>
                    </p>

                    <p>
                        <strong>Description:</strong><br>
                        <?= !empty($unit['description'])
                            ? nl2br(e($unit['description']))
                            : 'No description provided.' ?>
                    </p>

                    <div class="unit-meta">
                        <p>
                            <strong>Semester:</strong>
                            <?= e($unit['semester'] ?: 'Not specified') ?>
                        </p>

                        <p>
                            <strong>Assigned Date:</strong>
                            <?= e($unit['assigned_date']) ?>
                        </p>
                    </div>

                </article>

            <?php endforeach; ?>

        </section>

    <?php else: ?>

        <section class="empty-state">
            <h3>No Course Units Assigned</h3>
            <p>
                You currently have no active course unit assignments.
                Please contact the college administrator.
            </p>
        </section>

    <?php endif; ?>

</main>

<footer class="footer">
    &copy; <?= date('Y') ?> Xponent Global Technical Training College.
    All Rights Reserved.
</footer>

</body>
</html>
