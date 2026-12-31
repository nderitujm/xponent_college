
<?php

require_once __DIR__ . '/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

try {

    // Get the authenticated student's profile ID
    $stmt = $pdo->prepare("
        SELECT id
        FROM student_profiles
        WHERE user_id = ?
        LIMIT 1
    ");

    $stmt->execute([
        (int) $_SESSION['student_user_id']
    ]);

    $studentProfileId = (int) $stmt->fetchColumn();

    if ($studentProfileId <= 0) {

        echo json_encode([
            'success' => true,
            'unread' => 0
        ]);

        exit;
    }

    // Count active, published and unread announcements
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM announcement_recipients ar

        INNER JOIN announcements a
            ON a.id = ar.announcement_id

        WHERE ar.student_id = ?

          AND ar.read_at IS NULL

          AND a.status = 'published'

          AND a.target_type IN ('students', 'both')

          AND (
              a.publish_at IS NULL
              OR a.publish_at <= NOW()
          )

          AND (
              a.expires_at IS NULL
              OR a.expires_at > NOW()
          )
    ");

    $stmt->execute([$studentProfileId]);

    $unread = (int) $stmt->fetchColumn();

    echo json_encode([
        'success' => true,
        'unread' => $unread
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'unread' => 0
    ]);

}
