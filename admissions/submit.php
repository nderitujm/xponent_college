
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
| FUNCTION: SAVE PREVIOUSLY ENTERED FORM VALUES
|--------------------------------------------------------------------------
*/

function saveOldApplicationValues()
{
    $_SESSION['admission_old'] = [
        'applicant_name' => trim($_POST['applicant_name'] ?? ''),
        'email' => trim($_POST['email'] ?? ''),
        'phone' => trim($_POST['phone'] ?? ''),
        'national_id' => trim($_POST['national_id'] ?? ''),
        'gender' => trim($_POST['gender'] ?? ''),
        'date_of_birth' => trim($_POST['date_of_birth'] ?? ''),
        'course_id' => trim($_POST['course_id'] ?? ''),
        'intake' => trim($_POST['intake'] ?? ''),
        'previous_education' => trim($_POST['previous_education'] ?? ''),
        'education_pathway' => trim($_POST['education_pathway'] ?? '')
    ];
}

/*
|--------------------------------------------------------------------------
| FUNCTION: RETURN TO FORM WITH VALIDATION ERRORS
|--------------------------------------------------------------------------
*/

function returnToApplicationForm($errors)
{
    saveOldApplicationValues();

    $_SESSION['admission_errors'] = $errors;

    header('Location: apply.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| VALIDATE PERSONAL INFORMATION
|--------------------------------------------------------------------------
*/

$personalErrors = [];

// Full name
if ($name === '') {

    $personalErrors['applicant_name'] =
        'Please enter your full name.';

} elseif (strlen($name) > 150) {

    $personalErrors['applicant_name'] =
        'Your name must not exceed 150 characters.';

}

// Email
if ($email === '') {

    $personalErrors['email'] =
        'Please enter your email address.';

} elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

    $personalErrors['email'] =
        'Please enter a valid email address.';

} elseif (strlen($email) > 150) {

    $personalErrors['email'] =
        'Your email address must not exceed 150 characters.';

}

// Phone
if ($phone === '') {

    $personalErrors['phone'] =
        'Please enter your phone number.';

} elseif (strlen($phone) > 30) {

    $personalErrors['phone'] =
        'Your phone number must not exceed 30 characters.';

}

// National ID
if (strlen($nationalId) > 50) {

    $personalErrors['national_id'] =
        'National ID must not exceed 50 characters.';

}

// Previous education
if (strlen($education) > 200) {

    $personalErrors['previous_education'] =
        'Education information must not exceed 200 characters.';

}

// Course selection
if (!$courseId || $courseId <= 0) {

    $personalErrors['course_id'] =
        'Please select the programme you are applying for.';

}

// Education pathway
$allowedPathways = [
    '8-4-4',
    'CBC',
    'Other'
];

if (!in_array($educationPathway, $allowedPathways, true)) {

    $personalErrors['education_pathway'] =
        'Please select a valid education pathway.';

}

// Gender validation
$allowedGenders = [
    '',
    'Male',
    'Female',
    'Other',
    'Prefer not to say'
];

if (!in_array($gender, $allowedGenders, true)) {

    $personalErrors['gender'] =
        'Please select a valid gender.';

}

// Intake validation
$allowedIntakes = [
    '',
    'January',
    'May',
    'September'
];

if (!in_array($intake, $allowedIntakes, true)) {

    $personalErrors['intake'] =
        'Please select a valid intake.';

}

/*
|--------------------------------------------------------------------------
| VALIDATE DATE OF BIRTH
|--------------------------------------------------------------------------
|
| The error is associated with date_of_birth and displayed
| directly beneath the date input on apply.php.
|
*/

if ($dob !== '') {

    $date = DateTime::createFromFormat('!Y-m-d', $dob);

    $dateErrors = DateTime::getLastErrors();

    $invalidDate = (
        !$date ||
        ($dateErrors !== false && (
            $dateErrors['warning_count'] > 0 ||
            $dateErrors['error_count'] > 0
        )) ||
        ($date && $date->format('Y-m-d') !== $dob)
    );

    if ($invalidDate) {

        $personalErrors['date_of_birth'] =
            'Please enter a valid date of birth.';

    } elseif ($date > new DateTime('today')) {

        $personalErrors['date_of_birth'] =
            'Date of birth cannot be in the future.';

    }

} else {

    $dob = null;

}

/*
|--------------------------------------------------------------------------
| RETURN PERSONAL VALIDATION ERRORS
|--------------------------------------------------------------------------
*/

if (!empty($personalErrors)) {

    returnToApplicationForm($personalErrors);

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

    returnToApplicationForm([
        'course_id' => 'The selected programme is unavailable. Please choose another programme.'
    ]);

}

/*
|--------------------------------------------------------------------------
| DOCUMENT UPLOAD CONFIGURATION
|--------------------------------------------------------------------------
|
| Only documents relevant to the selected education pathway
| are validated.
|
*/

$documentFields = [

    'identity_document' => [
        'label' => 'National ID or Birth Certificate',
        'required' => true
    ],

    'kcpe_document' => [
        'label' => 'KCPE Certificate or Result Slip',
        'required' => true
    ]

];

// Additional documents for the 8-4-4 pathway.
if ($educationPathway === '8-4-4') {

    $documentFields['kcse_document'] = [
        'label' => 'KCSE Certificate or Result Slip',
        'required' => false
    ];

}

// Documents for the CBC pathway.
if ($educationPathway === 'CBC') {

    $documentFields['kpsea_document'] = [
        'label' => 'KPSEA Assessment Document',
        'required' => false
    ];

    $documentFields['kjsea_document'] = [
        'label' => 'KJSEA Assessment Document',
        'required' => false
    ];

    $documentFields['kcbe_document'] = [
        'label' => 'KCBE Assessment Document',
        'required' => false
    ];

    $documentFields['kilea_document'] = [
        'label' => 'KILEA Assessment Document',
        'required' => false
    ];

    $documentFields['kplea_document'] = [
        'label' => 'KPLEA Assessment Document',
        'required' => false
    ];

}

// Supporting document for other education pathways.
if ($educationPathway === 'Other') {

    $documentFields['other_education_document'] = [
        'label' => 'Other Education Qualification Document',
        'required' => false
    ];

}

/*
|--------------------------------------------------------------------------
| FILE VALIDATION SETTINGS
|--------------------------------------------------------------------------
*/

$allowedMimeTypes = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png'
];

$maximumFileSize = 5 * 1024 * 1024;

$validatedUploads = [];

$documentErrors = [];

$finfo = new finfo(FILEINFO_MIME_TYPE);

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
        !isset($file['error']) ||
        $file['error'] === UPLOAD_ERR_NO_FILE
    ) {

        if ($settings['required']) {

            $documentErrors[$field] =
                'Please upload your ' . $settings['label'] . '.';

        }

        continue;
    }

    // Check upload error codes.
    if ($file['error'] !== UPLOAD_ERR_OK) {

        switch ($file['error']) {

            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:

                $documentErrors[$field] =
                    $settings['label'] .
                    ' is too large. The maximum allowed size is 5MB.';

                break;

            case UPLOAD_ERR_PARTIAL:

                $documentErrors[$field] =
                    'The upload of ' . $settings['label'] .
                    ' was incomplete. Please select the file again.';

                break;

            case UPLOAD_ERR_NO_TMP_DIR:

                $documentErrors[$field] =
                    'The server could not process ' .
                    $settings['label'] .
                    '. Please try again later.';

                break;

            case UPLOAD_ERR_CANT_WRITE:

                $documentErrors[$field] =
                    'The server could not save ' .
                    $settings['label'] .
                    '. Please try again.';

                break;

            case UPLOAD_ERR_EXTENSION:

                $documentErrors[$field] =
                    'The upload of ' . $settings['label'] .
                    ' was stopped by the server.';

                break;

            default:

                $documentErrors[$field] =
                    'There was a problem uploading ' .
                    $settings['label'] .
                    '. Please select the file again.';

                break;
        }

        continue;
    }

    // Confirm temporary upload path exists.
    if (
        empty($file['tmp_name']) ||
        !is_uploaded_file($file['tmp_name'])
    ) {

        $documentErrors[$field] =
            'Invalid upload detected for ' .
            $settings['label'] . '. Please select the file again.';

        continue;
    }

    // Validate file size.
    if (
        $file['size'] <= 0 ||
        $file['size'] > $maximumFileSize
    ) {

        $documentErrors[$field] =
            $settings['label'] .
            ' must be a valid file not exceeding 5MB.';

        continue;
    }

    // Detect actual MIME type.
    $mimeType = $finfo->file($file['tmp_name']);

    if (!isset($allowedMimeTypes[$mimeType])) {

        $documentErrors[$field] =
            $settings['label'] .
            ' must be a PDF, JPG, JPEG or PNG file.';

        continue;
    }

    $extension = $allowedMimeTypes[$mimeType];

    // Get safe original filename.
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
| CBC applicants must upload at least one relevant assessment
| document.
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

        $documentErrors['kpsea_document'] =
            'Please upload at least one relevant CBC assessment document.';

    }

}

/*
|--------------------------------------------------------------------------
| RETURN TO APPLICATION FORM IF DOCUMENT ERRORS EXIST
|--------------------------------------------------------------------------
*/

if (!empty($documentErrors)) {

    returnToApplicationForm($documentErrors);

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

$failedDocumentField = null;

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

            $failedDocumentField = $field;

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

    // Clear previous form errors and values.
    unset(
        $_SESSION['admission_errors'],
        $_SESSION['admission_old']
    );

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

    /*
    |--------------------------------------------------------------------------
    | SHOW FILE-SPECIFIC STORAGE ERROR
    |--------------------------------------------------------------------------
    */

    if ($failedDocumentField !== null) {

        returnToApplicationForm([
            $failedDocumentField =>
                'The server could not save this document. ' .
                'Please select it again and retry.'
        ]);

    }

    // Other database or system errors.
    exit(
        'Your application could not be submitted. ' .
        'Please try again or contact the college administrator.'
    );

}
