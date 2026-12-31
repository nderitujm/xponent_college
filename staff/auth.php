
<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';

// Check whether staff is logged in
if (empty($_SESSION['staff_user_id'])) {
    header('Location: login.php');
    exit;
}

// Verify staff account and linked profile
$stmt = $pdo->prepare("
    SELECT
        u.id,
        u.full_name,
        u.email,
        u.role,
        u.account_status,
        sp.id AS staff_profile_id,
        sp.staff_number,
        sp.department,
        sp.job_title,
        sp.staff_status
    FROM users u
    INNER JOIN staff_profiles sp
        ON sp.user_id = u.id
    WHERE u.id = ?
    LIMIT 1
");

$stmt->execute([
    (int)$_SESSION['staff_user_id']
]);

$staffUser = $stmt->fetch();

// Reject invalid, inactive or unlinked accounts
if (
    !$staffUser ||
    $staffUser['role'] !== 'staff' ||
    $staffUser['account_status'] !== 'active' ||
    $staffUser['staff_status'] !== 'Active'
) {
    unset(
        $_SESSION['staff_user_id'],
        $_SESSION['staff_profile_id'],
        $_SESSION['staff_name'],
        $_SESSION['staff_email']
    );

    header('Location: login.php');
    exit;
}

// Refresh staff session information
$_SESSION['staff_profile_id'] = (int)$staffUser['staff_profile_id'];
$_SESSION['staff_name'] = $staffUser['full_name'];
$_SESSION['staff_email'] = $staffUser['email'];

