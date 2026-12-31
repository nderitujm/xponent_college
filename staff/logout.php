
<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Remove staff session information
unset(
    $_SESSION['staff_user_id'],
    $_SESSION['staff_profile_id'],
    $_SESSION['staff_name'],
    $_SESSION['staff_email'],
    $_SESSION['staff_login_csrf']
);

// Regenerate session ID
session_regenerate_id(true);

// Redirect to staff login
header('Location: login.php');
exit;

