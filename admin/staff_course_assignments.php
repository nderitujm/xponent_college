
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['staff_assignment_csrf'])) {
    $_SESSION['staff_assignment_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$success = '';

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Assign a course
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['staff_assignment_csrf'], $token)
    ) {
        $error = 'Invalid request. Please refresh the page.';

    } else {

        $staffId = filter_input(INPUT_POST, 'staff_id', FILTER_VALIDATE_INT);
        $courseId = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT);

        if (!$staffId || !$courseId) {
            $error = 'Please select a staff member and a course.';

        } else {

            try {
                $check = $pdo->prepare("
                    SELECT sp.id
                    FROM staff_profiles sp
                    INNER JOIN users u ON u.id = sp.user_id
                    INNER JOIN courses c ON c.id = ?
                    WHERE sp.id = ?
                      AND sp.staff_status = 'Active'
                      AND u.role = 'staff'
                      AND u.account_status = 'active'
                      AND c.course_status = 'active'
                    LIMIT 1
                ");

                $check->execute([$courseId, $staffId]);

                if (!$check->fetch()) {
                    $error = 'The selected staff member or course is not active.';

                } else {

                    $insert = $pdo->prepare("
                        INSERT INTO staff_course_assignments
                            (staff_id, course_id, assigned_date, assignment_status)
                        VALUES (?, ?, CURDATE(), 'Active')
                        ON DUPLICATE KEY UPDATE
                            assignment_status = 'Active',
                            assigned_date = CURDATE()
                    ");

                    $insert->execute([$staffId, $courseId]);

                    $success = 'Course successfully assigned to staff member.';
                }

            } catch (PDOException $e) {
                error_log('Staff course assignment error: ' . $e->getMessage());
                $error = 'Unable to assign course. Please try again.';
            }
        }
    }
}

// Existing GET deactivation handler retained
if (isset($_GET['deactivate'])) {

    $assignmentId = filter_input(INPUT_GET, 'deactivate', FILTER_VALIDATE_INT);

    if ($assignmentId) {

        $stmt = $pdo->prepare("
            UPDATE staff_course_assignments
            SET assignment_status = 'Inactive'
            WHERE id = ?
        ");

        $stmt->execute([$assignmentId]);

        header('Location: staff_course_assignments.php?updated=1');
        exit;
    }
}

if (isset($_GET['updated'])) {
    $success = 'Course assignment updated successfully.';
}

// Load active staff
$staffMembers = $pdo->query("
    SELECT sp.id, sp.staff_number, sp.full_name
    FROM staff_profiles sp
    INNER JOIN users u ON u.id = sp.user_id
    WHERE sp.staff_status = 'Active'
      AND u.role = 'staff'
      AND u.account_status = 'active'
    ORDER BY sp.full_name
")->fetchAll();

// Load active courses
$courses = $pdo->query("
    SELECT id, course_name
    FROM courses
    WHERE course_status = 'active'
    ORDER BY course_name
")->fetchAll();

// Load assignments
$assignments = $pdo->query("
    SELECT
        sca.id,
        sca.assigned_date,
        sca.assignment_status,
        sp.staff_number,
        sp.full_name,
        c.course_name
    FROM staff_course_assignments sca
    INNER JOIN staff_profiles sp ON sp.id = sca.staff_id
    INNER JOIN courses c ON c.id = sca.course_id
    ORDER BY sca.id DESC
")->fetchAll();

// Statistics
$totalAssignments = count($assignments);
$activeAssignments = 0;
$inactiveAssignments = 0;

foreach ($assignments as $assignment) {
    if ($assignment['assignment_status'] === 'Active') {
        $activeAssignments++;
    } else {
        $inactiveAssignments++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Staff Course Assignments | Xponent College</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
:root {
    --navy: #10243a;
    --navy-light: #193b5b;
    --gold: #d6a52b;
    --gold-light: #f7edcf;
    --background: #f4f6fa;
    --white: #ffffff;
    --text: #26364a;
    --muted: #748196;
    --border: #e5eaf1;
    --green: #16834b;
    --red: #b33b3b;
    --shadow: 0 5px 20px rgba(16,36,58,.06);
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: 'Inter', Arial, sans-serif;
    background: var(--background);
    color: var(--text);
}

a {
    text-decoration: none;
}

/* HEADER */

.header {
    background: linear-gradient(120deg, #10243a, #1b3d5c);
    color: white;
    padding: 23px 5%;
    border-bottom: 4px solid var(--gold);
}

.header-inner {
    max-width: 1450px;
    margin: auto;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    flex-wrap: wrap;
}

.brand {
    display: flex;
    align-items: center;
    gap: 14px;
}

.brand-icon {
    width: 47px;
    height: 47px;
    border-radius: 12px;
    background: var(--gold);
    color: var(--navy);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 22px;
    font-weight: 800;
}

.brand h2 {
    margin: 0;
    font-size: 17px;
    font-weight: 800;
    letter-spacing: .5px;
}

.brand p {
    margin: 5px 0 0;
    font-size: 11px;
    color: #c5d1df;
    letter-spacing: 1.5px;
}

.header-tag {
    font-size: 12px;
    color: #f2d78e;
    font-weight: 700;
    letter-spacing: 1px;
    text-transform: uppercase;
}

/* MAIN */

.container {
    max-width: 1450px;
    margin: 32px auto;
    padding: 0 25px 50px;
}

.breadcrumb {
    display: flex;
    align-items: center;
    gap: 9px;
    font-size: 13px;
    color: var(--muted);
    margin-bottom: 25px;
}

.breadcrumb a {
    color: var(--navy-light);
    font-weight: 600;
}

.page-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
    flex-wrap: wrap;
    margin-bottom: 27px;
}

.page-heading h1 {
    margin: 0;
    color: var(--navy);
    font-size: 27px;
    font-weight: 800;
}

.page-heading p {
    margin: 8px 0 0;
    color: var(--muted);
    font-size: 13px;
}

.back-btn {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 11px 16px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: white;
    color: var(--navy);
    font-size: 12px;
    font-weight: 700;
    transition: .2s;
}

.back-btn:hover {
    border-color: var(--gold);
    background: var(--gold-light);
}

/* STATISTICS */

.stats-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
    margin-bottom: 25px;
}

.stat-card {
    background: white;
    border-radius: 12px;
    padding: 22px;
    box-shadow: var(--shadow);
    border: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 17px;
}

.stat-icon {
    width: 49px;
    height: 49px;
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 22px;
    flex-shrink: 0;
}

.stat-icon.blue {
    background: #e8eff8;
    color: #245783;
}

.stat-icon.green {
    background: #e4f5eb;
    color: var(--green);
}

.stat-icon.red {
    background: #fdeaea;
    color: var(--red);
}

.stat-card p {
    color: var(--muted);
    font-size: 12px;
    font-weight: 600;
    margin: 0 0 6px;
}

.stat-card h3 {
    margin: 0;
    color: var(--navy);
    font-size: 25px;
    font-weight: 800;
}

/* CARDS */

.card {
    background: white;
    border: 1px solid var(--border);
    padding: 26px;
    border-radius: 12px;
    margin-bottom: 25px;
    box-shadow: var(--shadow);
}

.card-heading {
    display: flex;
    align-items: center;
    gap: 13px;
    margin-bottom: 22px;
}

.heading-icon {
    width: 42px;
    height: 42px;
    background: var(--gold-light);
    color: #987015;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 19px;
}

.card-heading h3 {
    color: var(--navy);
    font-size: 17px;
    margin: 0;
    font-weight: 800;
}

.card-heading p {
    margin: 5px 0 0;
    font-size: 12px;
    color: var(--muted);
}

/* FORM */

.form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 22px;
}

.form-group label {
    display: block;
    color: var(--navy);
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 9px;
}

.form-group select {
    width: 100%;
    height: 48px;
    padding: 0 14px;
    background: #fbfcfe;
    border: 1px solid #dce3ed;
    border-radius: 8px;
    color: var(--text);
    font-family: inherit;
    font-size: 13px;
    outline: none;
    transition: .2s;
}

.form-group select:focus {
    border-color: var(--gold);
    box-shadow: 0 0 0 3px rgba(214,165,43,.13);
}

.form-actions {
    margin-top: 24px;
}

.btn-primary {
    border: none;
    background: var(--gold);
    color: var(--navy);
    padding: 13px 22px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    font-family: inherit;
    transition: .2s;
}

.btn-primary:hover {
    background: #e7bb4e;
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(214,165,43,.2);
}

/* NOTIFICATIONS */

.alert {
    padding: 14px 16px;
    border-radius: 8px;
    font-size: 13px;
    margin-bottom: 20px;
    display: flex;
    align-items: center;
    gap: 10px;
}

.success {
    background: #e6f6ec;
    color: #176b39;
    border: 1px solid #c5e9d1;
}

.error {
    background: #fff0f0;
    color: #9c2020;
    border: 1px solid #f2d0d0;
}

/* TABLE */

.table-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

.table-count {
    font-size: 12px;
    color: var(--muted);
}

.search-box {
    width: 280px;
    max-width: 100%;
    position: relative;
}

.search-box input {
    width: 100%;
    height: 42px;
    padding: 0 13px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: #fbfcfe;
    font-family: inherit;
    font-size: 12px;
    outline: none;
}

.search-box input:focus {
    border-color: var(--gold);
}

.table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 9px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 800px;
}

th {
    background: #f2f5f9;
    color: #52647a;
    padding: 15px 17px;
    text-align: left;
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .8px;
    font-weight: 800;
    border-bottom: 1px solid var(--border);
}

td {
    padding: 15px 17px;
    border-bottom: 1px solid #edf0f5;
    font-size: 12px;
    color: var(--text);
}

tbody tr:last-child td {
    border-bottom: none;
}

tbody tr:hover {
    background: #fafbfd;
}

.staff-number {
    color: var(--navy-light);
    font-weight: 800;
}

.staff-name {
    font-weight: 700;
    color: var(--navy);
}

.course-name {
    font-weight: 600;
}

.status {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: 800;
}

.status-active {
    background: #e3f5e9;
    color: #16834b;
}

.status-inactive {
    background: #fdeaea;
    color: #b33b3b;
}

.status-dot {
    width: 6px;
    height: 6px;
    background: currentColor;
    border-radius: 50%;
}

.btn-deactivate {
    border: 1px solid #f1d0d0;
    background: #fff5f5;
    color: #b33b3b;
    padding: 8px 11px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
    transition: .2s;
}

.btn-deactivate:hover {
    background: #b33b3b;
    color: white;
}

.empty-state {
    text-align: center;
    padding: 40px 15px;
    color: var(--muted);
}

.empty-icon {
    font-size: 35px;
    margin-bottom: 12px;
}

.empty-state strong {
    display: block;
    color: var(--navy);
    margin-bottom: 7px;
}

.empty-state p {
    font-size: 12px;
    margin: 0;
}

/* FOOTER */

.footer {
    text-align: center;
    color: var(--muted);
    font-size: 11px;
    padding: 15px 0 0;
}

/* RESPONSIVE */

@media(max-width: 850px) {
    .stats-grid {
        grid-template-columns: 1fr 1fr;
    }
}

@media(max-width: 600px) {
    .header {
        padding: 19px 20px;
    }

    .brand h2 {
        font-size: 14px;
    }

    .header-tag {
        display: none;
    }

    .container {
        margin: 23px auto;
        padding: 0 14px 35px;
    }

    .page-heading h1 {
        font-size: 22px;
    }

    .stats-grid {
        grid-template-columns: 1fr;
        gap: 12px;
    }

    .card {
        padding: 18px;
    }

    .form-grid {
        grid-template-columns: 1fr;
        gap: 17px;
    }

    .table-toolbar {
        align-items: stretch;
    }

    .search-box {
        width: 100%;
    }

    .btn-primary {
        width: 100%;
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
        <span>Course Assignments</span>
    </div>

    <div class="page-heading">

        <div>
            <h1>Staff Course Assignments</h1>
            <p>Manage teaching responsibilities and course allocations.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>

    </div>

    <?php if ($success): ?>
        <div class="alert success">
            <span>✓</span>
            <span><?= e($success) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert error">
            <span>!</span>
            <span><?= e($error) ?></span>
        </div>
    <?php endif; ?>

    <!-- STATISTICS -->

    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-icon blue">▤</div>
            <div>
                <p>Total Assignments</p>
                <h3><?= number_format($totalAssignments) ?></h3>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon green">✓</div>
            <div>
                <p>Active Assignments</p>
                <h3><?= number_format($activeAssignments) ?></h3>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon red">⊘</div>
            <div>
                <p>Inactive Assignments</p>
                <h3><?= number_format($inactiveAssignments) ?></h3>
            </div>
        </div>

    </section>

    <!-- ASSIGNMENT FORM -->

    <section class="card">

        <div class="card-heading">

            <div class="heading-icon">＋</div>

            <div>
                <h3>Assign Course to Staff</h3>
                <p>Select a staff member and the course they will handle.</p>
            </div>

        </div>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['staff_assignment_csrf']) ?>"
            >

            <div class="form-grid">

                <div class="form-group">

                    <label for="staff_id">Staff Member</label>

                    <select name="staff_id" id="staff_id" required>

                        <option value="">-- Select Staff Member --</option>

                        <?php foreach ($staffMembers as $staff): ?>

                            <option value="<?= (int)$staff['id'] ?>"
                                <?= isset($_POST['staff_id']) && (int)$_POST['staff_id'] === (int)$staff['id'] ? 'selected' : '' ?>>

                                <?= e($staff['staff_number']) ?> -
                                <?= e($staff['full_name']) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label for="course_id">Course</label>

                    <select name="course_id" id="course_id" required>

                        <option value="">-- Select Course --</option>

                        <?php foreach ($courses as $course): ?>

                            <option value="<?= (int)$course['id'] ?>"
                                <?= isset($_POST['course_id']) && (int)$_POST['course_id'] === (int)$course['id'] ? 'selected' : '' ?>>

                                <?= e($course['course_name']) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

            </div>

            <div class="form-actions">
                <button type="submit" class="btn-primary">
                    + Assign Course
                </button>
            </div>

        </form>

    </section>

    <!-- ASSIGNMENTS TABLE -->

    <section class="card">

        <div class="card-heading">

            <div class="heading-icon">▤</div>

            <div>
                <h3>Assignment Records</h3>
                <p>View and manage all staff course assignments.</p>
            </div>

        </div>

        <div class="table-toolbar">

            <div class="table-count">
                Showing <strong><?= number_format($totalAssignments) ?></strong>
                assignment records
            </div>

            <div class="search-box">
                <input
                    type="search"
                    id="assignmentSearch"
                    placeholder="Search staff, number or course..."
                    autocomplete="off"
                >
            </div>

        </div>

        <div class="table-wrap">

            <table id="assignmentsTable">

                <thead>
                    <tr>
                        <th>Staff Number</th>
                        <th>Staff Name</th>
                        <th>Assigned Course</th>
                        <th>Assigned Date</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($assignments)): ?>

                    <tr>
                        <td colspan="6">

                            <div class="empty-state">
                                <div class="empty-icon">▤</div>
                                <strong>No Course Assignments Yet</strong>
                                <p>Staff course assignments will appear here once created.</p>
                            </div>

                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($assignments as $assignment): ?>

                        <tr class="assignment-row">

                            <td>
                                <span class="staff-number">
                                    <?= e($assignment['staff_number']) ?>
                                </span>
                            </td>

                            <td>
                                <span class="staff-name">
                                    <?= e($assignment['full_name']) ?>
                                </span>
                            </td>

                            <td>
                                <span class="course-name">
                                    <?= e($assignment['course_name']) ?>
                                </span>
                            </td>

                            <td>
                                <?= e($assignment['assigned_date']) ?>
                            </td>

                            <td>

                                <?php if ($assignment['assignment_status'] === 'Active'): ?>

                                    <span class="status status-active">
                                        <span class="status-dot"></span>
                                        Active
                                    </span>

                                <?php else: ?>

                                    <span class="status status-inactive">
                                        <span class="status-dot"></span>
                                        Inactive
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <?php if ($assignment['assignment_status'] === 'Active'): ?>

                                    <form
                                        method="POST"
                                        action="deactivate_staff_course.php"
                                        style="margin:0;"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($_SESSION['staff_assignment_csrf']) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="assignment_id"
                                            value="<?= (int)$assignment['id'] ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="btn-deactivate"
                                            onclick="return confirm('Are you sure you want to deactivate this course assignment?')"
                                        >
                                            Deactivate
                                        </button>

                                    </form>

                                <?php else: ?>

                                    <span style="color:#9aa5b3;">—</span>

                                <?php endif; ?>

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

<script>
const searchInput = document.getElementById('assignmentSearch');

if (searchInput) {
    searchInput.addEventListener('input', function () {

        const searchTerm = this.value.toLowerCase().trim();

        document.querySelectorAll('.assignment-row').forEach(function (row) {

            const rowText = row.textContent.toLowerCase();

            row.style.display = rowText.includes(searchTerm) ? '' : 'none';

        });

    });
}
</script>

</body>
</html>
