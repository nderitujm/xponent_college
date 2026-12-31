
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

$allowedStatuses = ['pending', 'under_review', 'approved', 'rejected'];

$status = $_GET['status'] ?? '';
$search = trim($_GET['search'] ?? '');

$sql = "SELECT a.id, a.application_number, a.applicant_name,
               a.email, a.phone, a.application_status,
               a.admin_viewed_at, a.created_at,
               c.course_name
        FROM admission_applications a
        INNER JOIN courses c ON a.course_id = c.id
        WHERE 1=1";

$params = [];

if ($status !== '' && in_array($status, $allowedStatuses, true)) {
    $sql .= " AND a.application_status = ?";
    $params[] = $status;
}

if ($search !== '') {
    $sql .= " AND (
        a.applicant_name LIKE ?
        OR a.application_number LIKE ?
        OR a.email LIKE ?
    )";

    $term = '%' . $search . '%';
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$sql .= " ORDER BY a.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$totalApplications = count($applications);

$statusCounts = [
    'pending' => 0,
    'under_review' => 0,
    'approved' => 0,
    'rejected' => 0
];

foreach ($applications as $application) {
    $applicationStatus = $application['application_status'];

    if (isset($statusCounts[$applicationStatus])) {
        $statusCounts[$applicationStatus]++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Admission Applications | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        :root {
            --navy: #10243a;
            --navy-light: #1b3b5c;
            --gold: #c99a24;
            --gold-light: #e1b94f;
            --background: #f4f6fa;
            --white: #ffffff;
            --text: #263445;
            --muted: #718096;
            --border: #e4e9f0;
            --shadow: 0 8px 25px rgba(16, 36, 58, .07);
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font-family: Arial, Helvetica, sans-serif;
        }

        .applications-page {
            max-width: 1450px;
            margin: auto;
            padding: 30px;
        }

        /* Header */

        .page-header {
            background: linear-gradient(120deg, var(--navy), var(--navy-light));
            color: white;
            padding: 30px;
            border-radius: 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
            box-shadow: var(--shadow);
            border-bottom: 4px solid var(--gold);
        }

        .header-content h1 {
            margin: 0 0 10px;
            font-size: 27px;
            font-weight: 700;
        }

        .header-content p {
            margin: 0;
            color: #d7e0eb;
            font-size: 14px;
            line-height: 1.6;
        }

        .header-icon {
            width: 65px;
            height: 65px;
            border-radius: 15px;
            background: rgba(255,255,255,.12);
            color: var(--gold-light);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 29px;
        }

        /* Navigation */

        .admin-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin: 22px 0;
        }

        .admin-nav a {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 11px 16px;
            border-radius: 7px;
            text-decoration: none;
            color: var(--navy);
            background: white;
            border: 1px solid var(--border);
            font-size: 13px;
            font-weight: 600;
            transition: .2s ease;
        }

        .admin-nav a:hover,
        .admin-nav a.active {
            background: var(--navy);
            color: white;
            border-color: var(--navy);
        }

        /* Summary cards */

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 18px;
            margin: 25px 0;
        }

        .summary-card {
            background: white;
            padding: 21px;
            border-radius: 12px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            display: flex;
            align-items: center;
            gap: 16px;
            min-width: 0;
        }

        .summary-icon {
            width: 48px;
            height: 48px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 11px;
            font-size: 19px;
        }

        .summary-icon.total {
            background: #e9eef7;
            color: var(--navy);
        }

        .summary-icon.pending {
            background: #fff5dc;
            color: #b17b08;
        }

        .summary-icon.approved {
            background: #e2f7eb;
            color: #16834b;
        }

        .summary-icon.rejected {
            background: #fde8e8;
            color: #c03939;
        }

        .summary-info small {
            display: block;
            color: var(--muted);
            font-size: 12px;
            margin-bottom: 6px;
        }

        .summary-info strong {
            display: block;
            font-size: 25px;
            color: var(--navy);
        }

        /* Main content */

        .content-card {
            background: white;
            border-radius: 13px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            overflow: hidden;
            margin-top: 24px;
        }

        .content-heading {
            padding: 22px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
        }

        .content-heading h2 {
            margin: 0;
            color: var(--navy);
            font-size: 19px;
        }

        .content-heading p {
            color: var(--muted);
            font-size: 13px;
            margin: 7px 0 0;
        }

        .record-count {
            background: #fff5dc;
            color: #906407;
            padding: 8px 13px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
        }

        /* Filters */

        .filters {
            padding: 20px 25px;
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            background: #fbfcfe;
            border-bottom: 1px solid var(--border);
        }

        .search-box {
            position: relative;
            flex: 1;
            min-width: 230px;
        }

        .search-box i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #8a97a8;
        }

        .filters input,
        .filters select {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #dce2ea;
            border-radius: 7px;
            outline: none;
            font-size: 13px;
            background: white;
            color: var(--text);
        }

        .filters input {
            padding-left: 39px;
        }

        .filters input:focus,
        .filters select:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 3px rgba(201,154,36,.12);
        }

        .filter-select {
            width: 190px;
        }

        .filter-btn {
            background: var(--navy);
            color: white;
            padding: 12px 19px;
            border: 0;
            border-radius: 7px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }

        .filter-btn:hover {
            background: var(--navy-light);
        }

        .clear-btn {
            color: var(--muted);
            text-decoration: none;
            font-size: 13px;
            padding: 10px;
        }

        .clear-btn:hover {
            color: var(--gold);
        }

        /* Table */

        .table-wrap {
            overflow-x: auto;
            width: 100%;
        }

        .admin-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        .admin-table th {
            background: #f5f7fa;
            color: #526174;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: .5px;
            font-weight: 700;
            padding: 16px 17px;
            text-align: left;
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
        }

        .admin-table td {
            padding: 16px 17px;
            border-bottom: 1px solid #edf0f4;
            font-size: 13px;
            color: #425166;
            vertical-align: middle;
        }

        .admin-table tbody tr:hover {
            background: #fbfcff;
        }

        .application-number {
            color: var(--navy);
            font-weight: 700;
            white-space: nowrap;
        }

        /* NEW APPLICATION BADGE */

        .new-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-left: 7px;
            padding: 5px 9px;
            background: #dc3545;
            color: #fff;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .5px;
            animation: newBadgePulse 2s infinite;
            vertical-align: middle;
            white-space: nowrap;
        }

        @keyframes newBadgePulse {
            0%, 100% {
                box-shadow: 0 0 0 0 rgba(220, 53, 69, .3);
            }

            50% {
                box-shadow: 0 0 0 5px rgba(220, 53, 69, 0);
            }
        }

        .applicant-name {
            color: var(--navy);
            font-weight: 700;
        }

        .applicant-email {
            color: var(--muted);
            font-size: 12px;
            margin-top: 5px;
        }

        .course-name {
            font-weight: 600;
            color: #425166;
        }

        /* Status labels */

        .status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            text-transform: capitalize;
            white-space: nowrap;
        }

        .status::before {
            content: "";
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        .status-pending {
            background: #fff5dc;
            color: #a87508;
        }

        .status-under_review {
            background: #e7efff;
            color: #3265b5;
        }

        .status-approved {
            background: #e2f7eb;
            color: #16834b;
        }

        .status-rejected {
            background: #fde8e8;
            color: #c03939;
        }

        .date-text {
            white-space: nowrap;
            color: var(--muted);
            font-size: 12px;
        }

        .view-btn {
            background: var(--navy);
            color: white;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 9px 13px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            transition: .2s;
            white-space: nowrap;
        }

        .view-btn:hover {
            background: var(--gold);
            color: var(--navy);
        }

        /* Empty state */

        .empty-state {
            text-align: center;
            padding: 65px 20px !important;
        }

        .empty-state i {
            font-size: 42px;
            color: #cbd3de;
            margin-bottom: 15px;
        }

        .empty-state h3 {
            color: var(--navy);
            margin: 8px 0;
            font-size: 17px;
        }

        .empty-state p {
            color: var(--muted);
            font-size: 13px;
        }

        /* Footer */

        .page-footer {
            text-align: center;
            padding: 25px 10px;
            color: var(--muted);
            font-size: 12px;
        }

        .page-footer strong {
            color: var(--navy);
        }

        /* Responsive */

        @media (max-width: 900px) {
            .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .applications-page {
                padding: 15px;
            }

            .page-header {
                padding: 23px 19px;
            }

            .header-content h1 {
                font-size: 22px;
            }

            .header-icon {
                width: 48px;
                height: 48px;
                font-size: 21px;
            }

            .summary-grid {
                gap: 10px;
            }

            .summary-card {
                padding: 14px 11px;
                gap: 10px;
            }

            .summary-icon {
                width: 39px;
                height: 39px;
                font-size: 16px;
            }

            .summary-info strong {
                font-size: 21px;
            }

            .summary-info small {
                font-size: 11px;
            }

            .filters {
                padding: 16px;
            }

            .search-box,
            .filter-select {
                width: 100%;
                min-width: 100%;
            }

            .filter-btn {
                justify-content: center;
                flex: 1;
            }

            .content-heading {
                padding: 18px;
            }

            .admin-nav a {
                flex: 1;
                justify-content: center;
            }
        }
    </style>
</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="applications-page">

    <!-- Page Header -->
    <header class="page-header">
        <div class="header-content">
            <h1>
                <i class="fas fa-file-signature"></i>
                Admission Applications
            </h1>

            <p>
                Manage, review and track student admission applications
                submitted to Xponent Global Technical Training College.
            </p>
        </div>

        <div class="header-icon">
            <i class="fas fa-folder-open"></i>
        </div>
    </header>

    <!-- Navigation -->
    <nav class="admin-nav">
        <a href="../index.php">
            <i class="fas fa-globe"></i> Website
        </a>

        <a href="./dashboard.php">
            <i class="fas fa-chart-line"></i> Dashboard
        </a>

        <a href="./applications.php" class="active">
            <i class="fas fa-file-alt"></i> Applications
        </a>

        <a href="./logout.php">
            <i class="fas fa-sign-out-alt"></i> Logout
        </a>
    </nav>

    <!-- Summary Cards -->
    <section class="summary-grid">

        <div class="summary-card">
            <div class="summary-icon total">
                <i class="fas fa-layer-group"></i>
            </div>

            <div class="summary-info">
                <small>Applications Found</small>
                <strong><?= $totalApplications ?></strong>
            </div>
        </div>

        <div class="summary-card">
            <div class="summary-icon pending">
                <i class="fas fa-clock"></i>
            </div>

            <div class="summary-info">
                <small>Pending</small>
                <strong><?= $statusCounts['pending'] ?></strong>
            </div>
        </div>

        <div class="summary-card">
            <div class="summary-icon approved">
                <i class="fas fa-check-circle"></i>
            </div>

            <div class="summary-info">
                <small>Approved</small>
                <strong><?= $statusCounts['approved'] ?></strong>
            </div>
        </div>

        <div class="summary-card">
            <div class="summary-icon rejected">
                <i class="fas fa-times-circle"></i>
            </div>

            <div class="summary-info">
                <small>Rejected</small>
                <strong><?= $statusCounts['rejected'] ?></strong>
            </div>
        </div>

    </section>

    <!-- Applications Table -->
    <section class="content-card">

        <div class="content-heading">
            <div>
                <h2>
                    <i class="fas fa-list-ul"></i>
                    Application Records
                </h2>

                <p>View and manage submitted admission applications.</p>
            </div>

            <span class="record-count">
                <?= $totalApplications ?> Records
            </span>
        </div>

        <!-- Search and Filters -->
        <form method="GET" class="filters">

            <div class="search-box">
                <i class="fas fa-search"></i>

                <input
                    type="text"
                    name="search"
                    placeholder="Search name, email or application number..."
                    value="<?= e($search) ?>"
                >
            </div>

            <div class="filter-select">
                <select name="status">
                    <option value="">All Application Statuses</option>

                    <?php foreach ($allowedStatuses as $option): ?>
                        <option
                            value="<?= e($option) ?>"
                            <?= $status === $option ? 'selected' : '' ?>
                        >
                            <?= e(ucwords(str_replace('_', ' ', $option))) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <button type="submit" class="filter-btn">
                <i class="fas fa-filter"></i>
                Apply Filters
            </button>

            <a href="./applications.php" class="clear-btn">
                <i class="fas fa-rotate-left"></i>
                Clear
            </a>

        </form>

        <!-- Applications Table -->
        <div class="table-wrap">

            <table class="admin-table">

                <thead>
                    <tr>
                        <th>Application No.</th>
                        <th>Applicant Details</th>
                        <th>Phone</th>
                        <th>Course Applied For</th>
                        <th>Status</th>
                        <th>Date Submitted</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($applications): ?>

                    <?php foreach ($applications as $application): ?>

                        <?php
                            $applicationStatus = $application['application_status'];
                            $statusClass = 'status-' . $applicationStatus;
                            $isNew = $application['admin_viewed_at'] === null;
                        ?>

                        <tr>

                            <td>
                                <span class="application-number">
                                    <?= e($application['application_number']) ?>
                                </span>

                                <?php if ($isNew): ?>
                                    <span class="new-badge">NEW</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <div class="applicant-name">
                                    <?= e($application['applicant_name']) ?>
                                </div>

                                <div class="applicant-email">
                                    <i class="fas fa-envelope"></i>
                                    <?= e($application['email']) ?>
                                </div>
                            </td>

                            <td>
                                <?= e($application['phone']) ?>
                            </td>

                            <td>
                                <span class="course-name">
                                    <?= e($application['course_name']) ?>
                                </span>
                            </td>

                            <td>
                                <span class="status <?= e($statusClass) ?>">
                                    <?= e(str_replace('_', ' ', $applicationStatus)) ?>
                                </span>
                            </td>

                            <td>
                                <span class="date-text">
                                    <i class="far fa-calendar-alt"></i>
                                    <?= e(date('d M Y', strtotime($application['created_at']))) ?>
                                </span>
                            </td>

                            <td>
                                <a
                                    class="view-btn"
                                    href="view_application.php?id=<?= (int)$application['id'] ?>"
                                >
                                    <i class="fas fa-eye"></i>
                                    View
                                </a>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="7" class="empty-state">

                            <i class="fas fa-folder-open"></i>

                            <h3>No Applications Found</h3>

                            <p>
                                No applications match your current search
                                or filter criteria.
                            </p>

                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- Footer -->
    <footer class="page-footer">
        &copy; <?= date('Y') ?>
        <strong>Xponent Global Technical Training College.</strong>
        All Rights Reserved.
    </footer>

</div>

</body>
</html>
