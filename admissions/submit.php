
<?php

session_start();

require_once __DIR__ . '/../config/database.php';

// Only accept POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: apply.php');
    exit;
}

// Verify CSRF token.
$submittedToken = $_POST['csrf_token'] ?? '';

if (
    !is_string($submittedToken) ||
    empty($_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $submittedToken)
) {
    exit('Invalid form session. Please return to the application form and try again.');
}

/*
|--------------------------------------------------------------------------
| COLLECT AND CLEAN INPUT
|--------------------------------------------------------------------------
*/

$name = trim($_POST['applicant_name'] ?? '');
$email = strtolower(trim($_POST['email'] ?? ''));
$phone = trim($_POST['phone'] ?? '');
$nationalId = trim($_POST['national_id'] ?? '');
$gender = trim($_POST['gender'] ?? '');
$dob = trim($_POST['date_of_birth'] ?? '');

$courseId = filter_var(
    $_POST['course_id'] ?? '',
    FILTER_VALIDATE_INT
);

$intake = trim($_POST['intake'] ?? '');
$education = trim($_POST['previous_education'] ?? '');
$educationPathway = trim($_POST['education_pathway'] ?? '');

/*
|--------------------------------------------------------------------------
| VALIDATE PERSONAL INFORMATION
|--------------------------------------------------------------------------
*/

if (
    $name === '' ||
    $email === '' ||
    $phone === '' ||
    !$courseId ||
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    exit('Please provide valid information in all required fields.');
}

if (
    strlen($name) > 150 ||
    strlen($email) > 150 ||
    strlen($phone) > 30 ||
    strlen($nationalId) > 50 ||
    strlen($education) > 200
) {
    exit('One or more fields exceed the allowed length.');
}

// Validate education pathway.
$allowedPathways = [
    '8-4-4',
    'CBC',
    'Other'
];

if (!in_array($educationPathway, $allowedPathways, true)) {
    exit('Please select a valid education pathway.');
}

// Validate optional date of birth.
if ($dob !== '') {

    $date = DateTime::createFromFormat('!Y-m-d', $dob);

    if (!$date || $date->format('Y-m-d') !== $dob) {
        exit('Please enter a valid date of birth.');
    }

    if ($date > new DateTime('today')) {
        exit('Date of birth cannot be in the future.');
    }

} else {
    $dob = null;
}

/*
|--------------------------------------------------------------------------
| VERIFY SELECTED COURSE
|--------------------------------------------------------------------------
*/

$courseCheck = $pdo->prepare(
    "SELECT id
     FROM courses
     WHERE id = ?
     AND course_status = 'active'"
);

$courseCheck->execute([$courseId]);

if (!$courseCheck->fetch()) {
    exit('The selected course is unavailable.');
}

/*
|--------------------------------------------------------------------------
| DOCUMENT UPLOAD CONFIGURATION
|--------------------------------------------------------------------------
*/

$documentFields = [

    'identity_document' => [
        'label' => 'National ID or Birth Certificate',
        'required' => true
    ],

    'kcpe_document' => [
        'label' => 'KCPE Certificate or Result Slip',
        'required' => $educationPathway === '8-4-4'
    ],

    'kcse_document' => [
        'label' => 'KCSE Certificate or Result Slip',
        'required' => false
    ],

    'kpsea_document' => [
        'label' => 'KPSEA Assessment Document',
        'required' => false
    ],

    'kjsea_document' => [
        'label' => 'KJSEA Assessment Document',
        'required' => false
    ],

    'kcbe_document' => [
        'label' => 'KCBE Assessment Document',
        'required' => false
    ],

    'kilea_document' => [
        'label' => 'KILEA Assessment Document',
        'required' => false
    ],

    'kplea_document' => [
        'label' => 'KPLEA Assessment Document',
        'required' => false
    ]

];

$allowedMimeTypes = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png'
];

$maximumFileSize = 5 * 1024 * 1024;

$validatedUploads = [];

/*
|--------------------------------------------------------------------------
| VALIDATE UPLOADED DOCUMENTS
|--------------------------------------------------------------------------
*/

foreach ($documentFields as $field => $settings) {

    $file = $_FILES[$field] ?? null;

    // No file uploaded.
    if (
        !$file ||
        $file['error'] === UPLOAD_ERR_NO_FILE
    ) {

        if ($settings['required']) {
            exit('Please upload: ' . $settings['label'] . '.');
        }

        continue;
    }

    // Check upload errors.
    if ($file['error'] !== UPLOAD_ERR_OK) {

        if ($file['error'] === UPLOAD_ERR_INI_SIZE ||
            $file['error'] === UPLOAD_ERR_FORM_SIZE) {

            exit($settings['label'] . ' exceeds the permitted upload size.');

        }

        exit('There was a problem uploading ' . $settings['label'] . '.');
    }

    // Validate file size.
    if (
        $file['size'] <= 0 ||
        $file['size'] > $maximumFileSize
    ) {
        exit($settings['label'] . ' must not exceed 5MB.');
    }

    // Confirm it is a genuine uploaded file.
    if (!is_uploaded_file($file['tmp_name'])) {
        exit('Invalid upload detected for ' . $settings['label'] . '.');
    }

    // Detect actual MIME type.
    $finfo = new finfo(FILEINFO_MIME_TYPE);

    $mimeType = $finfo->file($file['tmp_name']);

    if (!isset($allowedMimeTypes[$mimeType])) {

        exit(
            $settings['label'] .
            ' must be a PDF, JPG, JPEG or PNG file.'
        );

    }

    $extension = $allowedMimeTypes[$mimeType];

    $originalName = basename(
        str_replace('\\', '/', $file['name'])
    );

    $validatedUploads[$field] = [

        'label' => $settings['label'],

        'temporary_path' => $file['tmp_name'],

        'original_name' => $originalName,

        'mime_type' => $mimeType,

        'file_size' => (int)$file['size'],

        'extension' => $extension

    ];

}

/*
|--------------------------------------------------------------------------
| CBC DOCUMENT VALIDATION
|--------------------------------------------------------------------------
|
| CBC applicants must upload at least one relevant assessment document.
|
*/

if ($educationPathway === 'CBC') {

    $cbcDocuments = [
        'kpsea_document',
        'kjsea_document',
        'kcbe_document',
        'kilea_document',
        'kplea_document'
    ];

    $hasCbcDocument = false;

    foreach ($cbcDocuments as $field) {

        if (isset($validatedUploads[$field])) {
            $hasCbcDocument = true;
            break;
        }

    }

    if (!$hasCbcDocument) {

        exit(
            'CBC applicants must upload at least one relevant ' .
            'assessment document.'
        );

    }

}

/*
|--------------------------------------------------------------------------
| GENERATE UNIQUE APPLICATION NUMBER
|--------------------------------------------------------------------------
*/

$applicationNumber = null;

for ($attempt = 0; $attempt < 5; $attempt++) {

    $candidate = 'XGTTC-' . date('Y') . '-' .
        strtoupper(bin2hex(random_bytes(4)));

    $check = $pdo->prepare(
        "SELECT id
         FROM admission_applications
         WHERE application_number = ?"
    );

    $check->execute([$candidate]);

    if (!$check->fetch()) {

        $applicationNumber = $candidate;
        break;

    }

}

if (!$applicationNumber) {
    exit('Could not generate an application number. Please try again.');
}

/*
|--------------------------------------------------------------------------
| DOCUMENT STORAGE DIRECTORY
|--------------------------------------------------------------------------
*/

// Store uploaded documents outside the admission folder.
$uploadDirectory = dirname(__DIR__) .
    DIRECTORY_SEPARATOR . 'private_uploads' .
    DIRECTORY_SEPARATOR . 'admission_documents';

if (
    !is_dir($uploadDirectory) &&
    !mkdir($uploadDirectory, 0750, true)
) {

    exit(
        'The document storage directory could not be created. ' .
        'Please contact the administrator.'
    );

}

// Protect the upload directory from direct web access.
$htaccessPath = $uploadDirectory .
    DIRECTORY_SEPARATOR . '.htaccess';

if (!file_exists($htaccessPath)) {

    if (
        file_put_contents(
            $htaccessPath,
            "Require all denied\nDeny from all\n"
        ) === false
    ) {
        exit('Could not protect the document storage directory.');
    }

}

/*
|--------------------------------------------------------------------------
| SAVE APPLICATION AND DOCUMENTS
|--------------------------------------------------------------------------
*/

$movedFiles = [];

try {

    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | SAVE APPLICATION
    |--------------------------------------------------------------------------
    */

    $sql = "INSERT INTO admission_applications
            (
                application_number,
                applicant_name,
                email,
                phone,
                national_id,
                gender,
                date_of_birth,
                course_id,
                intake,
                previous_education,
                education_pathway
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([

        $applicationNumber,

        $name,

        $email,

        $phone,

        $nationalId !== '' ? $nationalId : null,

        $gender !== '' ? $gender : null,

        $dob,

        $courseId,

        $intake !== '' ? $intake : null,

        $education !== '' ? $education : null,

        $educationPathway

    ]);

    $applicationId = (int)$pdo->lastInsertId();

    /*
    |--------------------------------------------------------------------------
    | PREPARE DOCUMENT DATABASE INSERT
    |--------------------------------------------------------------------------
    */

    $documentInsert = $pdo->prepare(
        "INSERT INTO admission_application_documents
        (
            application_id,
            document_type,
            original_name,
            stored_name,
            mime_type,
            file_size
        )
        VALUES (?, ?, ?, ?, ?, ?)"
    );

    /*
    |--------------------------------------------------------------------------
    | SAVE EACH DOCUMENT
    |--------------------------------------------------------------------------
    */

    foreach ($validatedUploads as $field => $upload) {

        // Generate a random storage filename.
        $storedName = bin2hex(random_bytes(24)) .
            '.' . $upload['extension'];

        $destination = $uploadDirectory .
            DIRECTORY_SEPARATOR . $storedName;

        // Move uploaded file into protected storage.
        if (!move_uploaded_file(
            $upload['temporary_path'],
            $destination
        )) {

            throw new RuntimeException(
                'Could not securely save ' .
                $upload['label'] . '.'
            );

        }

        $movedFiles[] = $destination;

        // Save document information in the database.
        $documentInsert->execute([

            $applicationId,

            $field,

            $upload['original_name'],

            $storedName,

            $upload['mime_type'],

            $upload['file_size']

        ]);

    }

    /*
    |--------------------------------------------------------------------------
    | COMMIT TRANSACTION
    |--------------------------------------------------------------------------
    */

    $pdo->commit();

    // Store confirmation for the success page.
    $_SESSION['application_number'] = $applicationNumber;

    // Regenerate CSRF token.
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    // Redirect to success page.
    header('Location: success.php');
    exit;

} catch (Throwable $e) {

    // Roll back database changes.
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Delete uploaded files if saving failed.
    foreach ($movedFiles as $filePath) {

        if (is_file($filePath)) {
            unlink($filePath);
        }

    }

    // Log technical error for administrator.
    error_log(
        'Admission application upload error: ' .
        $e->getMessage()
    );

    exit(
        'Your application could not be submitted. ' .
        'Please try again or contact the college administrator.'
    );

}
