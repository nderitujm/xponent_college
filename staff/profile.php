
<?php
require_once __DIR__ . '/auth.php';

// Fetch staff profile
$stmt = $pdo->prepare("
    SELECT
        staff_number,
        full_name,
        email,
        phone,
        gender,
        department,
        job_title,
        employment_type,
        employment_date,
        staff_status,
        address,
        created_at
    FROM staff_profiles
    WHERE id = ?
    LIMIT 1
");

$stmt->execute([(int)$_SESSION['staff_profile_id']]);
$profile = $stmt->fetch();

if (!$profile) {
    exit('Staff profile not found.');
}

function e($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Profile | Xponent College</title>

<style>
* { box-sizing: border-box; }

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f1f3f7;
    color: #26364a;
}

.header {
    background: #102c50;
    color: white;
    padding: 20px 5%;
}

.header h2 { margin: 0; }

.container {
    max-width: 950px;
    margin: 35px auto;
    padding: 0 20px;
}

.profile-card {
    background: white;
    padding: 30px;
    border-radius: 10px;
    box-shadow: 0 3px 12px rgba(0,0,0,.07);
}

.profile-card h3 {
    color: #102c50;
    border-bottom: 2px solid #d6a52b;
    padding-bottom: 12px;
    margin-top: 0;
}

.details {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 22px;
}

.detail {
    padding: 12px;
    background: #f8f9fb;
    border-radius: 6px;
}

.detail label {
    display: block;
    color: #777;
    font-size: 13px;
    margin-bottom: 7px;
}

.detail strong {
    color: #102c50;
    overflow-wrap: anywhere;
}

.status {
    color: #16834b !important;
}

.back {
    display: inline-block;
    margin-bottom: 20px;
    background: #d6a52b;
    color: #102c50;
    padding: 11px 18px;
    border-radius: 5px;
    text-decoration: none;
    font-weight: bold;
}

@media(max-width: 600px) {
    .details { grid-template-columns: 1fr; }
    .profile-card { padding: 20px; }
}
</style>
</head>

<body>
    <?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="header">
    <h2>XPONENT GLOBAL - STAFF PORTAL</h2>
</div>

<div class="container">

    <a href="dashboard.php" class="back">← Back to Dashboard</a>

    <div class="profile-card">

        <h3>My Employment Profile</h3>

        <div class="details">

            <div class="detail">
                <label>Staff Number</label>
                <strong><?= e($profile['staff_number']) ?></strong>
            </div>

            <div class="detail">
                <label>Full Name</label>
                <strong><?= e($profile['full_name']) ?></strong>
            </div>

            <div class="detail">
                <label>Email Address</label>
                <strong><?= e($profile['email']) ?></strong>
            </div>

            <div class="detail">
                <label>Phone Number</label>
                <strong><?= e($profile['phone']) ?></strong>
            </div>

            <div class="detail">
                <label>Gender</label>
                <strong><?= e($profile['gender']) ?></strong>
            </div>

            <div class="detail">
                <label>Department</label>
                <strong><?= e($profile['department']) ?></strong>
            </div>

            <div class="detail">
                <label>Job Title</label>
                <strong><?= e($profile['job_title']) ?></strong>
            </div>

            <div class="detail">
                <label>Employment Type</label>
                <strong><?= e($profile['employment_type']) ?></strong>
            </div>

            <div class="detail">
                <label>Employment Date</label>
                <strong><?= e($profile['employment_date']) ?></strong>
            </div>

            <div class="detail">
                <label>Employment Status</label>
                <strong class="status"><?= e($profile['staff_status']) ?></strong>
            </div>

            <div class="detail">
                <label>Address</label>
                <strong><?= e($profile['address']) ?></strong>
            </div>

            <div class="detail">
                <label>Account Created</label>
                <strong><?= e($profile['created_at']) ?></strong>
            </div>

        </div>

    </div>

</div>

</body>
</html>
