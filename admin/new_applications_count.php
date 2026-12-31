
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {

    // Count only applications that the administrator has not opened.
    $stmt = $pdo->query("
        SELECT COUNT(*)
        FROM admission_applications
        WHERE admin_viewed_at IS NULL
    ");

    $count = (int) $stmt->fetchColumn();

    echo json_encode([
        'success' => true,
        'count' => $count
    ]);

} catch (Throwable $e) {

    error_log(
        'New applications count error: ' . $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'count' => 0
    ]);
}

exit;
