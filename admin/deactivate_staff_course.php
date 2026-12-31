
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

$token = $_POST['csrf_token'] ?? '';

if (
    !is_string($token) ||
    empty($_SESSION['staff_assignment_csrf']) ||
    !hash_equals($_SESSION['staff_assignment_csrf'], $token)
) {
    exit('Invalid request. Refresh the page and try again.');
}

$assignmentId = filter_input(
    INPUT_POST,
    'assignment_id',
    FILTER_VALIDATE_INT
);

if (!$assignmentId) {
    exit('Invalid assignment.');
}

$stmt = $pdo->prepare("
    UPDATE staff_course_assignments
    SET assignment_status = 'Inactive'
    WHERE id = ?
");

$stmt->execute([$assignmentId]);

header('Location: staff_course_assignments.php?updated=1');
exit;
