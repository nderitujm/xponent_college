
<?php

require_once __DIR__ . '/auth.php';

$staffProfileId = (int)$staffUser['staff_profile_id'];

$materialId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$materialId || $materialId <= 0) {
    http_response_code(400);
    exit('Invalid material request.');
}

$stmt = $pdo->prepare("
    SELECT
        id,
        original_name,
        file_path,
        file_type,
        file_size
    FROM learning_materials
    WHERE id = ?
      AND lecturer_staff_id = ?
      AND material_status = 'active'
    LIMIT 1
");

$stmt->execute([
    $materialId,
    $staffProfileId
]);

$material = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$material) {
    http_response_code(404);
    exit('Learning material not found or access denied.');
}

// Only allow files from the designated learning materials directory.
$uploadDirectory = realpath(__DIR__ . '/../uploads/learning_materials');

if ($uploadDirectory === false) {
    http_response_code(404);
    exit('The learning materials directory could not be found.');
}

$storedFileName = basename($material['file_path']);

$filePath = realpath(
    $uploadDirectory . DIRECTORY_SEPARATOR . $storedFileName
);

if (
    $filePath === false ||
    !is_file($filePath) ||
    !str_starts_with(
        $filePath,
        $uploadDirectory . DIRECTORY_SEPARATOR
    )
) {
    http_response_code(404);
    exit('The requested file is unavailable.');
}

$downloadName = basename($material['original_name']);

if ($downloadName === '' || $downloadName === '.' || $downloadName === '..') {
    $downloadName = 'learning_material';
}

header('Content-Description: File Transfer');
header('Content-Type: ' . $material['file_type']);
header('Content-Length: ' . filesize($filePath));
header(
    "Content-Disposition: attachment; filename=\"download\"; filename*=UTF-8''" .
    rawurlencode($downloadName)
);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

readfile($filePath);
exit;
