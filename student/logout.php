
<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

unset(
    $_SESSION['student_user_id'],
    $_SESSION['student_name'],
    $_SESSION['student_email']
);

session_regenerate_id(true);

header('Location: login.php');
exit;
