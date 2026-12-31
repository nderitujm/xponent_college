
<?php

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

/*
|--------------------------------------------------------------------------
| GET APPLICATION ID
|--------------------------------------------------------------------------
*/

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    http_response_code(400);
    exit('Invalid application ID.');
}

/*
|--------------------------------------------------------------------------
| FETCH APPLICATION
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare(
    "SELECT a.*, c.course_name
     FROM admission_applications a
     INNER JOIN courses c ON a.course_id = c.id
     WHERE a.id = ?"
);

$stmt->execute([$id]);
$application = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$application) {
    http_response_code(404);
    exit('Application not found.');
}

/*
|--------------------------------------------------------------------------
| MARK APPLICATION AS VIEWED
|--------------------------------------------------------------------------
*/

$markViewed = $pdo->prepare("
    UPDATE admission_applications
    SET admin_viewed_at = COALESCE(admin_viewed_at, NOW())
    WHERE id = ?
");

$markViewed->execute([$id]);

/*
|--------------------------------------------------------------------------
| FETCH UPLOADED DOCUMENTS
|--------------------------------------------------------------------------
*/

$documentStmt = $pdo->prepare("
    SELECT
        id,
        application_id,
        document_type,
        original_name,
        mime_type,
        file_size,
        uploaded_at
    FROM admission_application_documents
    WHERE application_id = ?
    ORDER BY uploaded_at ASC, id ASC
");

$documentStmt->execute([$id]);
$documents = $documentStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| FETCH REJECTION HISTORY
|--------------------------------------------------------------------------
*/

$rejectionStmt = $pdo->prepare("
    SELECT
        id,
        rejection_reasons,
        admin_comments,
        rejected_by,
        email_status,
        email_error,
        created_at
    FROM admission_rejections
    WHERE application_id = ?
    ORDER BY created_at DESC, id DESC
");

$rejectionStmt->execute([$id]);
$rejectionHistory = $rejectionStmt->fetchAll(PDO::FETCH_ASSOC);

$latestRejection = $rejectionHistory[0] ?? null;

/*
|--------------------------------------------------------------------------
| REJECTION REASONS
|--------------------------------------------------------------------------
| These codes must also be used in application_action.php.
|--------------------------------------------------------------------------
*/

$rejectionReasons = [

    'name_mismatch' =>
        'Names do not match the national identity card.',

    'incorrect_personal_information' =>
        'Incorrect or incomplete personal information.',

    'missing_identity_document' =>
        'Missing national identity document.',

    'missing_academic_documents' =>
        'Missing academic certificates or results.',

    'wrong_document' =>
        'Wrong document uploaded.',

    'blurry_document' =>
        'Document is blurry or unreadable.',

    'document_belongs_to_another_applicant' =>
        'Document belongs to another applicant.',

    'altered_document' =>
        'Document appears altered or cannot be verified.',

    'inconsistent_documents' =>
        'Information is inconsistent across submitted documents.',

    'incorrect_course' =>
        'Incorrect course selected.',

    'duplicate_application' =>
        'Duplicate application.',

    'qualifications_not_met' =>
        'Academic qualifications do not meet course requirements.',

    'incomplete_education_history' =>
        'Incomplete educational history.',

    'admission_requirements_not_met' =>
        'Applicant does not meet admission requirements.',

    'other' =>
        'Other reason (explained in administrator comments).'

];

/*
|--------------------------------------------------------------------------
| CSRF TOKEN
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];

$message = $_SESSION['admin_message'] ?? '';
unset($_SESSION['admin_message']);

/*
|--------------------------------------------------------------------------
| HELPER FUNCTIONS
|--------------------------------------------------------------------------
*/

function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function documentLabel($type)
{
    $labels = [
        'identity_document' => 'Identity Document',
        'kcpe_document' => 'KCPE Certificate / Result Slip',
        'kcse_document' => 'KCSE Certificate / Result Slip',
        'kpsea_document' => 'KPSEA Assessment Document',
        'kjsea_document' => 'KJSEA Assessment Document',
        'kcbe_document' => 'KCBE Assessment Document',
        'kilea_document' => 'KILEA Assessment Document',
        'kplea_document' => 'KPLEA Assessment Document'
    ];

    return $labels[$type] ?? ucwords(
        str_replace('_', ' ', $type)
    );
}

function formatFileSize($bytes)
{
    $bytes = (int)$bytes;

    if ($bytes < 1024) {
        return $bytes . ' B';
    }

    if ($bytes < 1048576) {
        return round($bytes / 1024, 1) . ' KB';
    }

    return round($bytes / 1048576, 2) . ' MB';
}

/*
|--------------------------------------------------------------------------
| APPLICATION STATUS
|--------------------------------------------------------------------------
*/

$status = $application['application_status'] ?? 'pending';

$statusClass = match ($status) {
    'approved' => 'approved',
    'rejected' => 'rejected',
    'under_review' => 'review',
    default => 'pending'
};

$pathwayLabels = [
    '8-4-4' => '8-4-4 System',
    'CBC' => 'Competency Based Curriculum (CBC)',
    'Other' => 'Other Education System'
];

$pathway = $application['education_pathway'] ?? '';

/*
|--------------------------------------------------------------------------
| DECODE PREVIOUS REJECTION REASONS
|--------------------------------------------------------------------------
*/

$previousReasons = [];

if ($latestRejection) {

    $decodedReasons = json_decode(
        $latestRejection['rejection_reasons'],
        true
    );

    if (is_array($decodedReasons)) {
        $previousReasons = $decodedReasons;
    } else {
        $previousReasons = [
            $latestRejection['rejection_reasons']
        ];
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Application Details | Xponent College</title>

<link rel="stylesheet" href="../assets/css/style.css">

<style>

.admin-container {
    max-width: 1050px;
    margin: 35px auto;
    padding: 20px;
}

/* ADMIN NAVIGATION */

.admin-nav {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 12px;
    margin: 25px 0;
    background: #10243a;
    border: 1px solid rgba(201, 155, 50, 0.35);
    border-radius: 12px;
    box-shadow: 0 7px 20px rgba(16, 36, 58, 0.13);
}

.admin-nav a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    padding: 12px 17px;
    color: #e5eaf0;
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
    border-radius: 8px;
    transition: all 0.25s ease;
    white-space: nowrap;
}

.admin-nav a .nav-icon {
    font-size: 17px;
}

.admin-nav a:hover {
    background: rgba(201, 155, 50, 0.16);
    color: #e1b94f;
    transform: translateY(-2px);
}

.admin-nav a.active {
    background: #c99b32;
    color: #10243a;
}

.admin-nav a.logout-link {
    margin-left: auto;
    color: #ffcccc;
    background: rgba(189, 48, 48, 0.12);
}

.admin-nav a.logout-link:hover {
    background: #bd3030;
    color: white;
}

/* PAGE HEADING */

.page-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
    margin: 30px 0 25px;
}

.page-heading h1 {
    color: #10243a;
    font-size: 29px;
    margin: 0 0 7px;
}

.page-heading p {
    color: #718096;
    font-size: 14px;
    margin: 0;
}

.heading-icon {
    width: 55px;
    height: 55px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #fff7e4;
    color: #b38725;
    border-radius: 14px;
    font-size: 26px;
}

/* NOTIFICATION */

.notice {
    padding: 16px 20px;
    margin: 20px 0;
    background: #e8f5e9;
    color: #176534;
    border-left: 4px solid #188447;
    border-radius: 8px;
    font-size: 14px;
}

/* APPLICATION SUMMARY */

.application-summary {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 20px;
    background: linear-gradient(120deg, #10243a, #1b3b5c);
    padding: 25px 30px;
    border-radius: 13px;
    color: white;
    margin-bottom: 25px;
    box-shadow: 0 8px 22px rgba(16, 36, 58, 0.13);
}

.application-summary small {
    display: block;
    color: #d3dce6;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 1px;
    margin-bottom: 8px;
}

.application-summary h2 {
    margin: 0;
    font-size: 21px;
    overflow-wrap: anywhere;
}

.status {
    display: inline-block;
    padding: 9px 15px;
    border-radius: 30px;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .4px;
}

.status.pending {
    background: #fff0d1;
    color: #875b08;
}

.status.approved {
    background: #d9f5e3;
    color: #16743a;
}

.status.rejected {
    background: #ffe0e0;
    color: #a32222;
}

.status.review {
    background: #dcecff;
    color: #1c5792;
}

/* CONTENT CARDS */

.content-card {
    background: #fff;
    border: 1px solid #e7ebf0;
    border-radius: 13px;
    padding: 28px;
    margin-bottom: 25px;
    box-shadow: 0 5px 20px rgba(16, 36, 58, 0.045);
}

.section-heading {
    display: flex;
    align-items: center;
    gap: 12px;
    padding-bottom: 18px;
    margin-bottom: 22px;
    border-bottom: 1px solid #edf0f4;
}

.section-icon {
    width: 40px;
    height: 40px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #fff6df;
    color: #a77d1d;
    border-radius: 10px;
    font-size: 19px;
    flex-shrink: 0;
}

.section-heading h2 {
    color: #10243a;
    font-size: 18px;
    margin: 0;
}

.section-heading p {
    margin: 4px 0 0;
    color: #8993a1;
    font-size: 12px;
}

/* DETAILS GRID */

.details-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 17px;
}

.detail-item {
    background: #f8fafc;
    border: 1px solid #edf0f4;
    padding: 17px;
    border-radius: 9px;
    min-width: 0;
    transition: .2s ease;
}

.detail-item:hover {
    border-color: #d9bd7a;
    background: #fffdf8;
}

.detail-label {
    display: block;
    color: #8993a1;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .7px;
    margin-bottom: 9px;
}

.detail-value {
    display: block;
    color: #26374a;
    font-size: 14px;
    font-weight: 600;
    overflow-wrap: anywhere;
    line-height: 1.5;
}

.full-width {
    grid-column: 1 / -1;
}

/* SUPPORTING DOCUMENTS */

.documents-intro {
    color: #718096;
    font-size: 13px;
    line-height: 1.6;
    margin: -5px 0 22px;
}

.documents-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 27px;
    height: 27px;
    padding: 0 8px;
    background: #fff0d1;
    color: #875b08;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 700;
    margin-left: 7px;
}

.documents-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.document-card {
    min-width: 0;
    border: 1px solid #e7ebf0;
    border-radius: 11px;
    overflow: hidden;
    background: #fff;
    transition: .2s ease;
}

.document-card:hover {
    border-color: #d9bd7a;
    box-shadow: 0 5px 15px rgba(16, 36, 58, .07);
}

.document-header {
    padding: 15px;
    background: #f8fafc;
    border-bottom: 1px solid #edf0f4;
}

.document-header h3 {
    margin: 0 0 6px;
    color: #10243a;
    font-size: 14px;
}

.document-filename {
    margin: 0;
    color: #718096;
    font-size: 12px;
    overflow-wrap: anywhere;
    line-height: 1.5;
}

.document-preview {
    height: 260px;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 12px;
    background: #f1f4f8;
    overflow: hidden;
}

.document-preview img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
    border-radius: 5px;
}

.document-preview iframe {
    width: 100%;
    height: 100%;
    border: none;
    background: white;
}

.document-pdf-placeholder {
    text-align: center;
    color: #bd3030;
}

.document-pdf-placeholder span {
    display: block;
    font-size: 55px;
    margin-bottom: 8px;
}

.document-pdf-placeholder p {
    color: #718096;
    font-size: 12px;
    margin: 0;
}

.document-footer {
    padding: 14px 15px;
}

.document-meta {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px;
    color: #8993a1;
    font-size: 11px;
    margin-bottom: 13px;
}

.document-buttons {
    display: flex;
    gap: 9px;
}

.document-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 1;
    padding: 11px 10px;
    border-radius: 7px;
    text-decoration: none;
    font-size: 12px;
    font-weight: 700;
    transition: .2s ease;
}

.document-btn:hover {
    opacity: .85;
    transform: translateY(-2px);
}

.document-view {
    background: #e2efff;
    color: #1c5792;
}

.document-download {
    background: #10243a;
    color: white;
}

.no-documents {
    padding: 35px 20px;
    text-align: center;
    background: #f8fafc;
    border: 1px dashed #cbd5e1;
    border-radius: 10px;
    color: #718096;
}

.no-documents .empty-icon {
    font-size: 35px;
    margin-bottom: 10px;
}

.no-documents h3 {
    color: #26374a;
    font-size: 15px;
    margin: 0 0 7px;
}

.no-documents p {
    font-size: 12px;
    margin: 0;
    line-height: 1.6;
}

/* REVIEW SECTION */

.review-intro {
    color: #718096;
    font-size: 13px;
    line-height: 1.6;
    margin: -5px 0 22px;
}

.actions {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 15px;
}

.action-card {
    padding: 18px;
    border: 1px solid #e7ebf0;
    background: #fafbfd;
    border-radius: 10px;
    text-align: left;
}

.action-card h3 {
    margin: 0 0 7px;
    color: #10243a;
    font-size: 14px;
}

.action-card p {
    font-size: 12px;
    color: #7b8795;
    line-height: 1.5;
    min-height: 36px;
    margin: 0 0 15px;
}

.action-card form {
    margin: 0;
}

.action-card button {
    width: 100%;
    border: none;
    padding: 12px 10px;
    border-radius: 7px;
    color: white;
    cursor: pointer;
    font-size: 12px;
    font-weight: 700;
    transition: .2s ease;
}

.action-card button:hover {
    opacity: .9;
    transform: translateY(-2px);
}

.review-btn {
    background: #2563a6;
}

.approve-btn {
    background: #188447;
}

.reject-btn {
    background: #bd3030;
}

/* REJECTION FORM */

.rejection-panel {
    margin-top: 25px;
    padding: 23px;
    background: #fffafa;
    border: 1px solid #f0dada;
    border-radius: 11px;
}

.rejection-panel h3 {
    color: #a32222;
    font-size: 16px;
    margin: 0 0 8px;
}

.rejection-description {
    color: #718096;
    font-size: 13px;
    line-height: 1.6;
    margin-bottom: 20px;
}

/* MULTI-SELECT REJECTION DROPDOWN */

.rejection-select {
    position: relative;
    width: 100%;
}

.rejection-select select {
    width: 100%;
    min-height: 48px;
    padding: 12px 15px;
    border: 1px solid #dce2e9;
    border-radius: 8px;
    background: white;
    color: #344256;
    font-size: 13px;
    font-family: inherit;
    outline: none;
    cursor: pointer;
    box-sizing: border-box;
}

.rejection-select select:focus {
    border-color: #c99b32;
    box-shadow: 0 0 0 3px rgba(201, 155, 50, .12);
}

.selected-reasons {
    display: flex;
    flex-wrap: wrap;
    gap: 9px;
    margin-top: 15px;
}

.selected-reason {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 9px 12px;
    background: #fff0f0;
    border: 1px solid #f0dada;
    border-radius: 7px;
    color: #a32222;
    font-size: 12px;
    line-height: 1.4;
    max-width: 100%;
    overflow-wrap: anywhere;
}

.remove-reason {
    flex-shrink: 0;
    border: none;
    background: transparent;
    color: #a32222;
    font-size: 19px;
    font-weight: bold;
    cursor: pointer;
    padding: 0 2px;
    line-height: 1;
}

.remove-reason:hover {
    color: #6f1010;
}

.no-selected-reasons {
    color: #8993a1;
    font-size: 12px;
    padding: 10px 0;
}

.comments-label {
    display: block;
    margin: 20px 0 9px;
    color: #26374a;
    font-size: 13px;
    font-weight: 700;
}

.rejection-comments {
    width: 100%;
    min-height: 115px;
    resize: vertical;
    box-sizing: border-box;
    padding: 13px;
    border: 1px solid #dce2e9;
    border-radius: 8px;
    font-family: inherit;
    font-size: 13px;
    line-height: 1.6;
    color: #26374a;
    outline: none;
}

.rejection-comments:focus {
    border-color: #c99b32;
    box-shadow: 0 0 0 3px rgba(201, 155, 50, .12);
}

.rejection-submit {
    display: inline-block;
    width: 100%;
    margin-top: 17px;
    padding: 14px;
    border: none;
    border-radius: 7px;
    background: #bd3030;
    color: white;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: .2s ease;
}

.rejection-submit:hover {
    background: #a32222;
}

.rejection-disabled {
    padding: 15px;
    background: #f1f4f8;
    border: 1px solid #dce2e9;
    border-radius: 8px;
    color: #526174;
    font-size: 13px;
    line-height: 1.6;
}

/* PREVIOUS REJECTION */

.previous-rejection {
    margin-bottom: 25px;
    padding: 22px;
    background: #fffafa;
    border: 1px solid #f0dada;
    border-radius: 11px;
}

.previous-rejection h3 {
    margin: 0 0 15px;
    color: #a32222;
    font-size: 16px;
}

.previous-rejection ul {
    margin: 0;
    padding-left: 21px;
}

.previous-rejection li {
    margin: 8px 0;
    color: #344256;
    font-size: 13px;
    line-height: 1.5;
}

.previous-comments {
    margin-top: 17px;
    padding: 14px;
    background: white;
    border: 1px solid #f0dada;
    border-radius: 8px;
}

.previous-comments strong {
    display: block;
    margin-bottom: 7px;
    color: #26374a;
    font-size: 12px;
}

.previous-comments p {
    margin: 0;
    color: #526174;
    font-size: 13px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.email-status {
    display: inline-block;
    margin-top: 15px;
    padding: 7px 11px;
    border-radius: 5px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
}

.email-status.sent {
    background: #d9f5e3;
    color: #16743a;
}

.email-status.pending {
    background: #fff0d1;
    color: #875b08;
}

.email-status.failed {
    background: #ffe0e0;
    color: #a32222;
}

/* BOTTOM BUTTON */

.bottom-actions {
    display: flex;
    justify-content: flex-start;
    margin: 25px 0;
}

.back-btn {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    padding: 13px 21px;
    background: #10243a;
    color: white;
    text-decoration: none;
    border-radius: 7px;
    font-size: 13px;
    font-weight: 600;
    transition: .2s ease;
}

.back-btn:hover {
    background: #1b3b5c;
    transform: translateY(-2px);
}

/* RESPONSIVE */

@media(max-width: 750px) {

    .actions {
        grid-template-columns: 1fr;
    }

    .action-card p {
        min-height: auto;
    }

    .documents-grid {
        grid-template-columns: 1fr;
    }
}

@media(max-width: 650px) {

    .admin-nav {
        gap: 7px;
    }

    .admin-nav a {
        flex: 1 1 calc(50% - 7px);
        padding: 12px 9px;
        font-size: 12px;
    }

    .admin-nav a.logout-link {
        margin-left: 0;
    }

    .admin-container {
        padding: 12px;
    }

    .page-heading h1 {
        font-size: 23px;
    }

    .application-summary {
        padding: 22px;
    }

}

@media(max-width: 550px) {

    .details-grid {
        grid-template-columns: 1fr;
    }

    .content-card {
        padding: 19px;
    }

    .full-width {
        grid-column: auto;
    }

    .document-preview {
        height: 230px;
    }

    .rejection-panel {
        padding: 16px;
    }

}

</style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<div class="admin-container">

    <!-- ADMIN NAVIGATION -->

    <nav class="admin-nav">

        <a href="../index.php">
            <span class="nav-icon">🌐</span>
            View Website
        </a>

        <a href="./dashboard.php">
            <span class="nav-icon">🏠</span>
            Dashboard
        </a>

        <a href="./applications.php" class="active">
            <span class="nav-icon">📋</span>
            Applications
        </a>

        <a href="./logout.php" class="logout-link">
            <span class="nav-icon">↪</span>
            Logout
        </a>

    </nav>

    <!-- PAGE HEADING -->

    <div class="page-heading">

        <div>
            <h1>Application Details</h1>
            <p>Review and manage student admission application.</p>
        </div>

        <div class="heading-icon">📄</div>

    </div>

    <!-- NOTIFICATION -->

    <?php if ($message): ?>

        <div class="notice">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- APPLICATION SUMMARY -->

    <div class="application-summary">

        <div>
            <small>Application Reference</small>

            <h2>
                <?= e($application['application_number']) ?>
            </h2>
        </div>

        <div>
            <small>Current Application Status</small>

            <span class="status <?= e($statusClass) ?>">
                <?= e(str_replace('_', ' ', $status)) ?>
            </span>
        </div>

    </div>

    <!-- APPLICANT INFORMATION -->

    <div class="content-card">

        <div class="section-heading">

            <div class="section-icon">👤</div>

            <div>
                <h2>Applicant Information</h2>
                <p>Personal and contact details supplied by the applicant.</p>
            </div>

        </div>

        <div class="details-grid">

            <div class="detail-item">
                <span class="detail-label">Applicant Name</span>
                <span class="detail-value">
                    <?= e($application['applicant_name']) ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">Email Address</span>
                <span class="detail-value">
                    <?= e($application['email']) ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">Phone Number</span>
                <span class="detail-value">
                    <?= e($application['phone']) ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">National ID</span>
                <span class="detail-value">
                    <?= e($application['national_id'] ?? 'Not provided') ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">Gender</span>
                <span class="detail-value">
                    <?= e($application['gender']) ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">Date of Birth</span>
                <span class="detail-value">
                    <?= e($application['date_of_birth']) ?>
                </span>
            </div>

            <div class="detail-item full-width">
                <span class="detail-label">Previous Education</span>
                <span class="detail-value">
                    <?= e($application['previous_education']) ?>
                </span>
            </div>

        </div>

    </div>

    <!-- ADMISSION INFORMATION -->

    <div class="content-card">

        <div class="section-heading">

            <div class="section-icon">🎓</div>

            <div>
                <h2>Admission Information</h2>
                <p>Course and intake information for this application.</p>
            </div>

        </div>

        <div class="details-grid">

            <div class="detail-item">
                <span class="detail-label">Course Applied For</span>
                <span class="detail-value">
                    <?= e($application['course_name']) ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">Intake</span>
                <span class="detail-value">
                    <?= e($application['intake']) ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">Education Pathway</span>
                <span class="detail-value">
                    <?= e(
                        $pathwayLabels[$pathway] ??
                        ($pathway !== '' ? $pathway : 'Not specified')
                    ) ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">Date Submitted</span>
                <span class="detail-value">
                    <?= e($application['created_at']) ?>
                </span>
            </div>

            <div class="detail-item">
                <span class="detail-label">Application Number</span>
                <span class="detail-value">
                    <?= e($application['application_number']) ?>
                </span>
            </div>

        </div>

    </div>

    <!-- SUPPORTING DOCUMENTS -->

    <div class="content-card">

        <div class="section-heading">

            <div class="section-icon">📁</div>

            <div>
                <h2>
                    Supporting Documents

                    <span class="documents-count">
                        <?= count($documents) ?>
                    </span>
                </h2>

                <p>
                    Uploaded identification and academic documents.
                </p>
            </div>

        </div>

        <p class="documents-intro">
            View the applicant's uploaded documents below. Images are
            displayed directly, while PDF documents can be previewed
            within this page.
        </p>

        <?php if (!empty($documents)): ?>

            <div class="documents-grid">

                <?php foreach ($documents as $document): ?>

                    <?php

                    $documentId = (int)$document['id'];

                    $mimeType = strtolower(
                        (string)$document['mime_type']
                    );

                    $isImage = in_array(
                        $mimeType,
                        ['image/jpeg', 'image/png'],
                        true
                    );

                    $isPdf = $mimeType === 'application/pdf';

                    $viewUrl = 'download_application_document.php?id=' .
                        $documentId . '&action=view';

                    $downloadUrl = 'download_application_document.php?id=' .
                        $documentId . '&action=download';

                    ?>

                    <div class="document-card">

                        <div class="document-header">

                            <h3>
                                <?= e(
                                    documentLabel(
                                        $document['document_type']
                                    )
                                ) ?>
                            </h3>

                            <p class="document-filename">
                                <?= e($document['original_name']) ?>
                            </p>

                        </div>

                        <div class="document-preview">

                            <?php if ($isImage): ?>

                                <img
                                    src="<?= e($viewUrl) ?>"
                                    alt="<?= e(
                                        documentLabel(
                                            $document['document_type']
                                        )
                                    ) ?>"
                                    loading="lazy"
                                >

                            <?php elseif ($isPdf): ?>

                                <iframe
                                    src="<?= e($viewUrl) ?>"
                                    title="<?= e(
                                        documentLabel(
                                            $document['document_type']
                                        )
                                    ) ?>"
                                ></iframe>

                            <?php else: ?>

                                <div class="document-pdf-placeholder">

                                    <span>📄</span>

                                    <p>
                                        Preview not available for this file type.
                                    </p>

                                </div>

                            <?php endif; ?>

                        </div>

                        <div class="document-footer">

                            <div class="document-meta">

                                <span>
                                    <?= e(formatFileSize($document['file_size'])) ?>
                                </span>

                                <span>
                                    <?= e($document['uploaded_at']) ?>
                                </span>

                            </div>

                            <div class="document-buttons">

                                <a
                                    href="<?= e($viewUrl) ?>"
                                    class="document-btn document-view"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    View
                                </a>

                                <a
                                    href="<?= e($downloadUrl) ?>"
                                    class="document-btn document-download"
                                >
                                    Download
                                </a>

                            </div>

                        </div>

                    </div>

                <?php endforeach; ?>

            </div>

        <?php else: ?>

            <div class="no-documents">

                <div class="empty-icon">📂</div>

                <h3>No Supporting Documents Found</h3>

                <p>
                    No uploaded documents are currently recorded for this
                    application.
                </p>

            </div>

        <?php endif; ?>

    </div>

    <!-- PREVIOUS REJECTION INFORMATION -->

    <?php if (!empty($rejectionHistory)): ?>

        <div class="content-card">

            <div class="section-heading">

                <div class="section-icon">⚠️</div>

                <div>
                    <h2>Rejection History</h2>
                    <p>Previously recorded admission rejection information.</p>
                </div>

            </div>

            <?php foreach ($rejectionHistory as $rejection): ?>

                <?php

                $recordedReasons = json_decode(
                    $rejection['rejection_reasons'],
                    true
                );

                if (!is_array($recordedReasons)) {
                    $recordedReasons = [
                        $rejection['rejection_reasons']
                    ];
                }

                ?>

                <div class="previous-rejection">

                    <h3>
                        Rejection Record
                        — <?= e($rejection['created_at']) ?>
                    </h3>

                    <ul>

                        <?php foreach ($recordedReasons as $reason): ?>

                            <li>
                                <?= e(
                                    $rejectionReasons[$reason] ?? $reason
                                ) ?>
                            </li>

                        <?php endforeach; ?>

                    </ul>

                    <?php if (!empty($rejection['admin_comments'])): ?>

                        <div class="previous-comments">

                            <strong>Administrator Comments</strong>

                            <p>
                                <?= nl2br(e($rejection['admin_comments'])) ?>
                            </p>

                        </div>

                    <?php endif; ?>

                    <span class="email-status <?= e($rejection['email_status']) ?>">

                        Applicant Email:
                        <?= e($rejection['email_status']) ?>

                    </span>

                    <?php if (
                        $rejection['email_status'] === 'failed' &&
                        !empty($rejection['email_error'])
                    ): ?>

                        <p style="color:#a32222;font-size:12px;margin-top:10px;">
                            Email delivery failed. Check the server error log.
                        </p>

                    <?php endif; ?>

                </div>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

    <!-- REVIEW ACTIONS -->

    <div class="content-card">

        <div class="section-heading">

            <div class="section-icon">⚙️</div>

            <div>
                <h2>Review Application</h2>
                <p>Manage the admission decision for this applicant.</p>
            </div>

        </div>

        <p class="review-intro">
            Review the applicant's information and supporting documents
            carefully before selecting an action below.
        </p>

        <?php if ($status !== 'approved' && $status !== 'rejected'): ?>

            <div class="actions">

                <!-- UNDER REVIEW -->

                <div class="action-card">

                    <h3>Continue Reviewing</h3>

                    <p>
                        Mark this application as under review while assessing
                        the applicant's qualifications.
                    </p>

                    <form method="POST" action="application_action.php">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($csrfToken) ?>"
                        >

                        <input
                            type="hidden"
                            name="application_id"
                            value="<?= (int)$application['id'] ?>"
                        >

                        <input
                            type="hidden"
                            name="status"
                            value="under_review"
                        >

                        <button class="review-btn" type="submit">
                            Mark Under Review
                        </button>

                    </form>

                </div>

                <!-- APPROVE -->

                <div class="action-card">

                    <h3>Approve Application</h3>

                    <p>
                        Accept the applicant and proceed with the admission
                        account creation process.
                    </p>

                    <form
                        method="POST"
                        action="application_action.php"
                        onsubmit="return confirm('Are you sure you want to approve this application?');"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e($csrfToken) ?>"
                        >

                        <input
                            type="hidden"
                            name="application_id"
                            value="<?= (int)$application['id'] ?>"
                        >

                        <input
                            type="hidden"
                            name="status"
                            value="approved"
                        >

                        <button class="approve-btn" type="submit">
                            Approve Application
                        </button>

                    </form>

                </div>

            </div>

            <!-- REJECTION FORM -->

            <div class="rejection-panel">

                <h3>Reject Application</h3>

                <p class="rejection-description">
                    Select a rejection reason from the dropdown below.
                    You can add multiple reasons one at a time. Each selected
                    reason will appear below the dropdown and can be removed
                    before submitting the rejection.
                </p>

                <form
                    method="POST"
                    action="application_action.php"
                    id="rejectionForm"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="application_id"
                        value="<?= (int)$application['id'] ?>"
                    >

                    <input
                        type="hidden"
                        name="status"
                        value="rejected"
                    >

                    <!-- REJECTION REASON DROPDOWN -->

                    <label
                        class="comments-label"
                        for="rejection_reason_select"
                    >
                        Select Rejection Reason(s)
                    </label>

                    <div class="rejection-select">

                        <select id="rejection_reason_select">

                            <option value="">
                                -- Select a rejection reason --
                            </option>

                            <?php foreach ($rejectionReasons as $code => $label): ?>

                                <option value="<?= e($code) ?>">
                                    <?= e($label) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <!-- SELECTED REASONS -->

                    <div
                        class="selected-reasons"
                        id="selectedReasons"
                        aria-live="polite"
                    >

                        <span class="no-selected-reasons">
                            No rejection reasons selected yet.
                        </span>

                    </div>

                    <!-- DYNAMIC HIDDEN INPUTS -->

                    <div id="rejectionHiddenInputs"></div>

                    <!-- ADMIN COMMENTS -->

                    <label
                        class="comments-label"
                        for="admin_comments"
                    >
                        Additional Administrator Comments
                    </label>

                    <textarea
                        name="admin_comments"
                        id="admin_comments"
                        class="rejection-comments"
                        maxlength="3000"
                        placeholder="Explain the specific issue, what the applicant should correct, or provide any additional information..."
                    ></textarea>

                    <button
                        type="submit"
                        class="rejection-submit"
                    >
                        Reject Application &amp; Notify Applicant
                    </button>

                </form>

            </div>

        <?php elseif ($status === 'rejected'): ?>

            <div class="rejection-disabled">

                This application has already been rejected.

                <?php if ($latestRejection): ?>

                    Its rejection information is displayed above.
                    The rejection action is disabled to prevent duplicate
                    rejection records and notification emails.

                <?php else: ?>

                    No rejection details were recorded for this application.
                    The application status is already rejected.

                <?php endif; ?>

            </div>

        <?php else: ?>

            <div class="rejection-disabled">

                This application has already been approved.
                Its admission decision cannot be changed from this page.

            </div>

        <?php endif; ?>

    </div>

    <!-- BACK BUTTON -->

    <div class="bottom-actions">

        <a class="back-btn" href="./applications.php">
            ← Back to Applications
        </a>

    </div>

</div>

<script>

/*
|--------------------------------------------------------------------------
| MULTI-SELECT REJECTION DROPDOWN
|--------------------------------------------------------------------------
*/

const rejectionReasonSelect = document.getElementById(
    'rejection_reason_select'
);

const selectedReasonsContainer = document.getElementById(
    'selectedReasons'
);

const hiddenInputsContainer = document.getElementById(
    'rejectionHiddenInputs'
);

const rejectionForm = document.getElementById(
    'rejectionForm'
);

const adminComments = document.getElementById(
    'admin_comments'
);

/*
|--------------------------------------------------------------------------
| STORE SELECTED REASONS
|--------------------------------------------------------------------------
*/

const selectedReasons = new Map();

/*
|--------------------------------------------------------------------------
| ADD REJECTION REASON
|--------------------------------------------------------------------------
*/

rejectionReasonSelect?.addEventListener('change', function() {

    const selectedCode = this.value;

    if (!selectedCode) {
        return;
    }

    const selectedOption = this.options[this.selectedIndex];

    /*
    | Prevent duplicate reasons.
    */

    if (!selectedReasons.has(selectedCode)) {

        selectedReasons.set(
            selectedCode,
            selectedOption.text
        );

        renderSelectedReasons();

    }

    /*
    | Reset dropdown so another reason can be selected.
    */

    this.value = '';

});

/*
|--------------------------------------------------------------------------
| DISPLAY SELECTED REASONS
|--------------------------------------------------------------------------
*/

function renderSelectedReasons() {

    selectedReasonsContainer.innerHTML = '';

    hiddenInputsContainer.innerHTML = '';

    /*
    | Display empty message.
    */

    if (selectedReasons.size === 0) {

        selectedReasonsContainer.innerHTML = `
            <span class="no-selected-reasons">
                No rejection reasons selected yet.
            </span>
        `;

        return;
    }

    /*
    | Create selected reason tags and hidden form inputs.
    */

    selectedReasons.forEach(function(label, code) {

        const reasonTag = document.createElement('div');

        reasonTag.className = 'selected-reason';

        const reasonText = document.createElement('span');

        reasonText.textContent = label;

        /*
        | Remove button.
        */

        const removeButton = document.createElement('button');

        removeButton.type = 'button';

        removeButton.className = 'remove-reason';

        removeButton.textContent = '×';

        removeButton.title = 'Remove this reason';

        removeButton.setAttribute(
            'aria-label',
            'Remove ' + label
        );

        removeButton.addEventListener('click', function() {

            selectedReasons.delete(code);

            renderSelectedReasons();

        });

        reasonTag.appendChild(reasonText);

        reasonTag.appendChild(removeButton);

        selectedReasonsContainer.appendChild(reasonTag);

        /*
        | Hidden input ensures compatibility with application_action.php.
        */

        const hiddenInput = document.createElement('input');

        hiddenInput.type = 'hidden';

        hiddenInput.name = 'rejection_reasons[]';

        hiddenInput.value = code;

        hiddenInputsContainer.appendChild(hiddenInput);

    });

}

/*
|--------------------------------------------------------------------------
| REJECTION FORM VALIDATION
|--------------------------------------------------------------------------
*/

rejectionForm?.addEventListener('submit', function(event) {

    /*
    | At least one rejection reason must be selected.
    */

    if (selectedReasons.size === 0) {

        event.preventDefault();

        alert('Please select at least one rejection reason.');

        rejectionReasonSelect.focus();

        return;

    }

    /*
    | Other requires administrator comments.
    */

    const otherSelected = selectedReasons.has('other');

    if (
        otherSelected &&
        adminComments.value.trim() === ''
    ) {

        event.preventDefault();

        alert(
            'Please provide administrator comments when selecting Other.'
        );

        adminComments.focus();

        return;

    }

    /*
    | Final confirmation.
    */

    const confirmed = confirm(
        'Are you sure you want to reject this application? ' +
        'All selected reasons and comments will be emailed to the applicant.'
    );

    if (!confirmed) {

        event.preventDefault();

    }

});

</script>

</body>
</html>
