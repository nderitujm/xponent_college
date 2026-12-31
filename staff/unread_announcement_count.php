
<?php
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

try {
    $staffProfileId = (int)$staffUser['staff_profile_id'];

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM announcement_staff_recipients ar
        INNER JOIN announcements a
            ON a.id = ar.announcement_id
        WHERE ar.staff_id = ?
          AND ar.read_at IS NULL
          AND a.created_by_role = 'admin'
          AND a.target_type IN ('staff', 'both')
          AND a.status = 'published'
          AND (a.publish_at IS NULL OR a.publish_at <= NOW())
          AND (a.expires_at IS NULL OR a.expires_at > NOW())
    ");

    $stmt->execute([$staffProfileId]);

    echo json_encode([
        'success' => true,
        'unread' => (int)$stmt->fetchColumn()
    ]);

} catch (Throwable $e) {
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'unread' => 0
    ]);
}
