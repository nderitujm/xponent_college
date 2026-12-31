
<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION['student_user_id'])) {
    header('Location: login.php');
    exit;
}

// Confirm that the account still exists and is active
$stmt = $pdo->prepare("
    SELECT
        id,
        full_name,
        email,
        phone,
        role,
        account_status,
        must_change_password
    FROM users
    WHERE id = ?
    LIMIT 1
");

$stmt->execute([(int) $_SESSION['student_user_id']]);

$studentUser = $stmt->fetch(PDO::FETCH_ASSOC);

if (
    !$studentUser ||
    $studentUser['role'] !== 'student' ||
    $studentUser['account_status'] !== 'active'
) {
    unset(
        $_SESSION['student_user_id'],
        $_SESSION['student_name'],
        $_SESSION['student_email'],
        $_SESSION['student_must_change_password']
    );

    header('Location: login.php');
    exit;
}

// Refresh session information
$_SESSION['student_name'] = $studentUser['full_name'];
$_SESSION['student_email'] = $studentUser['email'];

$_SESSION['student_must_change_password'] =
    (int) $studentUser['must_change_password'];

// Force students to change temporary passwords before accessing the portal
$currentPage = basename($_SERVER['PHP_SELF']);

if (
    (int) $studentUser['must_change_password'] === 1 &&
    $currentPage !== 'change_password.php'
) {
    header('Location: change_password.php');
    exit;
}
