
<?php

require_once __DIR__ . '/auth.php';

/*
|--------------------------------------------------------------------------
| XPONENT TECHNICAL TRAINING COLLEGE
| STUDENT LEARNING MATERIAL DOWNLOAD
|--------------------------------------------------------------------------
*/

function stopDownload($statusCode = 404)
{
    http_response_code($statusCode);

    header('Content-Type: text/plain; charset=UTF-8');

    header('X-Content-Type-Options: nosniff');

    exit('The requested learning material is unavailable.');
}

/*
|--------------------------------------------------------------------------
| Validate material ID
|--------------------------------------------------------------------------
*/

$materialId = filter_input(
    INPUT_GET,
    'id',
    FILTER_VALIDATE_INT
);

if (!$materialId || $materialId < 1) {
    stopDownload(404);
}

$studentUserId = (int)$_SESSION['student_user_id'];

/*
|--------------------------------------------------------------------------
| Verify student enrolment and material access
|--------------------------------------------------------------------------
| Collation is explicitly standardised to avoid MySQL error 1267.
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        lm.id,
        lm.file_name,
        lm.original_name,
        lm.file_type,
        lm.material_status

    FROM learning_materials lm

    INNER JOIN course_units cu
        ON cu.id = lm.unit_id

    WHERE lm.id = ?

      AND lm.material_status = 'active'

      AND cu.unit_status = 'Active'

      AND EXISTS (

          SELECT 1

          FROM student_profiles sp

          INNER JOIN enrolments en
              ON en.student_id = sp.id

          WHERE sp.user_id = ?

            AND en.enrolment_status = 'active'

            AND en.course_id = cu.course_id

            AND (
                CONVERT(en.academic_year USING utf8mb4)
                COLLATE utf8mb4_unicode_ci
                =
                CONVERT(lm.academic_year USING utf8mb4)
                COLLATE utf8mb4_unicode_ci
            )

            AND (
                CONVERT(en.semester USING utf8mb4)
                COLLATE utf8mb4_unicode_ci
                =
                CONVERT(lm.semester USING utf8mb4)
                COLLATE utf8mb4_unicode_ci
            )

            AND (
                lm.intake_month = ''

                OR (
                    CONVERT(lm.intake_month USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
                    =
                    CONVERT(en.intake_month USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci
                )
            )
      )

    LIMIT 1
");

$stmt->execute([
    $materialId,
    $studentUserId
]);

$material = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$material) {
    stopDownload(404);
}

/*
|--------------------------------------------------------------------------
| Validate stored filename
|--------------------------------------------------------------------------
*/

$storedFileName = (string)$material['file_name'];

if (
    $storedFileName === '' ||
    basename($storedFileName) !== $storedFileName ||
    strpos($storedFileName, "\0") !== false
) {
    stopDownload(404);
}

$extension = strtolower(
    pathinfo($storedFileName, PATHINFO_EXTENSION)
);

$allowedExtensions = [
    'pdf',
    'doc',
    'docx',
    'ppt',
    'pptx'
];

if (!in_array($extension, $allowedExtensions, true)) {
    stopDownload(404);
}

/*
|--------------------------------------------------------------------------
| Locate file in the protected learning materials directory
|--------------------------------------------------------------------------
*/

$uploadDirectory = realpath(
    dirname(__DIR__) .
    DIRECTORY_SEPARATOR .
    'uploads' .
    DIRECTORY_SEPARATOR .
    'learning_materials'
);

if (
    $uploadDirectory === false ||
    !is_dir($uploadDirectory)
) {
    stopDownload(404);
}

$filePath = realpath(
    $uploadDirectory .
    DIRECTORY_SEPARATOR .
    $storedFileName
);

if (
    $filePath === false ||
    !is_file($filePath) ||
    !is_readable($filePath)
) {
    stopDownload(404);
}

/*
|--------------------------------------------------------------------------
| Prevent directory traversal
|--------------------------------------------------------------------------
*/

$directoryPrefix = rtrim(
    $uploadDirectory,
    DIRECTORY_SEPARATOR
) . DIRECTORY_SEPARATOR;

if (strpos($filePath, $directoryPrefix) !== 0) {
    stopDownload(404);
}

/*
|--------------------------------------------------------------------------
| Prepare safe original filename
|--------------------------------------------------------------------------
*/

$originalName = trim(
    (string)$material['original_name']
);

$originalName = str_replace(
    ["\r", "\n", "\0", '/', '\\'],
    '',
    $originalName
);

if ($originalName === '') {
    $originalName = 'learning_material.' . $extension;
}

$fallbackName = preg_replace(
    '/[^A-Za-z0-9._-]/',
    '_',
    $originalName
);

if (!$fallbackName) {
    $fallbackName = 'learning_material.' . $extension;
}

/*
|--------------------------------------------------------------------------
| Detect file MIME type
|--------------------------------------------------------------------------
*/

$mimeType = 'application/octet-stream';

if (function_exists('finfo_open')) {

    $fileInfo = finfo_open(FILEINFO_MIME_TYPE);

    if ($fileInfo) {

        $detectedMime = finfo_file(
            $fileInfo,
            $filePath
        );

        if (
            is_string($detectedMime) &&
            preg_match(
                '/^[a-zA-Z0-9.+-]+\/[a-zA-Z0-9.+-]+$/',
                $detectedMime
            )
        ) {
            $mimeType = $detectedMime;
        }

        finfo_close($fileInfo);
    }
}

/*
|--------------------------------------------------------------------------
| Send file to student
|--------------------------------------------------------------------------
*/

$fileSize = filesize($filePath);

if ($fileSize === false) {
    stopDownload(404);
}

// Release session lock before streaming the file.
session_write_close();

header('Content-Type: ' . $mimeType);

header(
    'Content-Disposition: attachment; filename="' .
    $fallbackName .
    '"; filename*=UTF-8\'\'' .
    rawurlencode($originalName)
);

header('Content-Length: ' . $fileSize);

header('X-Content-Type-Options: nosniff');

header('Cache-Control: private, no-store, no-cache, must-revalidate');

header('Pragma: no-cache');

header('Expires: 0');

readfile($filePath);

exit;