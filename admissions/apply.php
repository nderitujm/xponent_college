
<?php
session_start();

require_once __DIR__ . '/../config/database.php';

// Load active courses
$courses = $pdo->query(
    "SELECT id, course_name
     FROM courses
     WHERE course_status = 'active'
     ORDER BY course_name"
)->fetchAll();

// Read selected course from URL
$requested_course_id = filter_input(
    INPUT_GET,
    'course_id',
    FILTER_VALIDATE_INT
);

// Only preselect a course that exists and is active
$selected_course_id = null;

if ($requested_course_id && $requested_course_id > 0) {
    foreach ($courses as $course) {
        if ((int)$course['id'] === $requested_course_id) {
            $selected_course_id = $requested_course_id;
            break;
        }
    }
}

// Retrieve validation errors and previously entered values
$admission_errors = $_SESSION['admission_errors'] ?? [];
$admission_old = $_SESSION['admission_old'] ?? [];

if (!is_array($admission_errors)) {
    $admission_errors = [];
}

if (!is_array($admission_old)) {
    $admission_old = [];
}

// Remove them from the session after retrieving
unset(
    $_SESSION['admission_errors'],
    $_SESSION['admission_old']
);

// Secure output helper
function e($value)
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// Retrieve an old form value
function old($field, $default = '')
{
    global $admission_old;

    return $admission_old[$field] ?? $default;
}

// Retrieve a field-specific error
function fieldError($field)
{
    global $admission_errors;

    $error = $admission_errors[$field] ?? '';

    if (is_array($error)) {
        $error = implode(' ', $error);
    }

    return (string)$error;
}

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Restore selected course from previous submission if available
$oldCourseId = filter_var(
    old('course_id', $selected_course_id),
    FILTER_VALIDATE_INT
);

if ($oldCourseId) {
    foreach ($courses as $course) {
        if ((int)$course['id'] === (int)$oldCourseId) {
            $selected_course_id = (int)$oldCourseId;
            break;
        }
    }
}

// Restore education pathway
$selectedPathway = old('education_pathway', '');

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Apply for Admission | Xponent Global</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>

        .application-wrap {
            max-width: 900px;
            margin: 50px auto;
            padding: 30px;
            background: white;
            border-radius: 12px;
            box-shadow: 0 5px 25px rgba(0,0,0,.08);
        }

        .application-wrap h1 {
            color: #12345a;
        }

        .application-form {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
            margin-top: 25px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        .form-group label {
            font-weight: bold;
        }

        .form-group input,
        .form-group select,
        .form-group textarea {
            padding: 12px;
            border: 1px solid #ccd4df;
            border-radius: 5px;
            font: inherit;
            width: 100%;
        }

        .form-group input[type="file"] {
            background: #f8fafc;
            padding: 10px;
        }

        .form-group small {
            color: #68778a;
            font-size: 12px;
            line-height: 1.5;
        }

        .selected-course-message {
            background: #f6edda;
            color: #765719;
            padding: 12px 15px;
            border-radius: 6px;
            margin-top: 15px;
            font-size: 14px;
        }

        .document-section {
            grid-column: 1 / -1;
            border: 1px solid #dce3eb;
            border-radius: 8px;
            padding: 20px;
            margin-top: 10px;
            background: #fbfcfe;
        }

        .document-section h2 {
            color: #12345a;
            font-size: 19px;
            margin-bottom: 8px;
        }

        .document-section > p {
            color: #68778a;
            font-size: 13px;
            margin-bottom: 18px;
            line-height: 1.6;
        }

        .document-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
        }

        .document-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .document-group label {
            font-weight: bold;
            color: #24364b;
        }

        .document-group small {
            color: #68778a;
            font-size: 12px;
            line-height: 1.5;
        }

        .document-group input {
            width: 100%;
            padding: 10px;
            border: 1px solid #ccd4df;
            border-radius: 5px;
            background: white;
            font: inherit;
        }

        .document-note {
            background: #f6edda;
            color: #765719;
            padding: 12px 15px;
            border-radius: 6px;
            font-size: 13px;
            line-height: 1.6;
            margin-bottom: 18px;
        }

        .pathway-documents {
            display: none;
        }

        .pathway-documents.active {
            display: block;
        }

        .required-mark {
            color: #c0392b;
        }

        .application-form button {
            border: 0;
            cursor: pointer;
            font: inherit;
        }

        /* Document validation messages */

        .document-error {
            display: block;
            color: #c0392b;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.5;
            margin-top: 2px;
        }

        .document-success {
            display: block;
            color: #16803c;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.5;
            margin-top: 2px;
        }

        .document-group input.file-invalid {
            border: 1px solid #c0392b;
            background: #fff8f8;
        }

        .document-group input.file-valid {
            border: 1px solid #16803c;
            background: #f7fff9;
        }

        .document-error:empty,
        .document-success:empty {
            display: none;
        }

        /* General field validation messages */

        .field-error {
            display: block;
            color: #c0392b;
            font-size: 12px;
            font-weight: 600;
            line-height: 1.5;
            margin-top: 2px;
        }

        .field-error:empty {
            display: none;
        }

        .form-group input.field-invalid,
        .form-group select.field-invalid,
        .form-group textarea.field-invalid {
            border: 1px solid #c0392b;
            background: #fff8f8;
        }

        @media(max-width:600px) {

            .application-form,
            .document-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full,
            .document-section {
                grid-column: auto;
            }

            .application-wrap {
                margin: 20px 12px;
                padding: 20px;
            }

        }

    </style>

</head>

<body>

<?php require_once __DIR__ . '/../includes/preloader.php'; ?>

<!-- HEADER -->

<header class="site-header">

    <div class="container nav-container">

        <a href="../index.php" class="brand">

            <span class="brand-icon">X</span>

            <span>
                <strong>XPONENT GLOBAL</strong>
                <small>TECHNICAL TRAINING COLLEGE</small>
            </span>

        </a>

        <nav class="navigation">

            <a href="../index.php">Home</a>

            <a href="../student/login.php">Student Portal</a>

        </nav>

    </div>

</header>


<!-- ADMISSION FORM -->

<main class="container">

    <section class="application-wrap">

        <span class="eyebrow">JOIN XPONENT GLOBAL</span>

        <h1>Online Admission Application</h1>

        <p>
            Complete the form below to apply for one of our programmes.
            Provide accurate personal and education information and upload
            the required supporting documents.
        </p>

        <?php if ($selected_course_id !== null): ?>

            <div class="selected-course-message">
                Your selected programme has been filled in automatically.
                You can change it if necessary.
            </div>

        <?php endif; ?>


        <form
            class="application-form"
            action="submit.php"
            method="POST"
            enctype="multipart/form-data"
            novalidate
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['csrf_token']) ?>"
            >


            <!-- FULL NAME -->

            <div class="form-group full">

                <label for="applicant_name">Full name *</label>

                <input
                    type="text"
                    id="applicant_name"
                    name="applicant_name"
                    maxlength="150"
                    autocomplete="name"
                    value="<?= e(old('applicant_name')) ?>"
                    required
                    class="<?= fieldError('applicant_name') !== '' ? 'field-invalid' : '' ?>"
                >

                <span class="field-error">
                    <?= e(fieldError('applicant_name')) ?>
                </span>

            </div>


            <!-- EMAIL -->

            <div class="form-group">

                <label for="email">Email address *</label>

                <input
                    type="email"
                    id="email"
                    name="email"
                    maxlength="150"
                    autocomplete="email"
                    value="<?= e(old('email')) ?>"
                    required
                    class="<?= fieldError('email') !== '' ? 'field-invalid' : '' ?>"
                >

                <span class="field-error">
                    <?= e(fieldError('email')) ?>
                </span>

            </div>


            <!-- PHONE -->

            <div class="form-group">

                <label for="phone">Phone number *</label>

                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    maxlength="30"
                    autocomplete="tel"
                    value="<?= e(old('phone')) ?>"
                    required
                    class="<?= fieldError('phone') !== '' ? 'field-invalid' : '' ?>"
                >

                <span class="field-error">
                    <?= e(fieldError('phone')) ?>
                </span>

            </div>


            <!-- NATIONAL ID NUMBER -->

            <div class="form-group">

                <label for="national_id">National ID Number</label>

                <input
                    type="text"
                    id="national_id"
                    name="national_id"
                    maxlength="50"
                    autocomplete="off"
                    placeholder="Enter your National ID number if available"
                    value="<?= e(old('national_id')) ?>"
                    class="<?= fieldError('national_id') !== '' ? 'field-invalid' : '' ?>"
                >

                <span class="field-error">
                    <?= e(fieldError('national_id')) ?>
                </span>

                <small>
                    If you are applying using a birth certificate,
                    you may leave this field blank.
                </small>

            </div>


            <!-- GENDER -->

            <div class="form-group">

                <label for="gender">Gender</label>

                <select
                    id="gender"
                    name="gender"
                    class="<?= fieldError('gender') !== '' ? 'field-invalid' : '' ?>"
                >

                    <option value="">Select gender</option>

                    <?php
                    $genders = [
                        'Male',
                        'Female',
                        'Other',
                        'Prefer not to say'
                    ];
                    ?>

                    <?php foreach ($genders as $gender): ?>

                        <option
                            value="<?= e($gender) ?>"
                            <?= old('gender') === $gender ? 'selected' : '' ?>
                        >
                            <?= e($gender) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <span class="field-error">
                    <?= e(fieldError('gender')) ?>
                </span>

            </div>


            <!-- DATE OF BIRTH -->

            <div class="form-group">

                <label for="date_of_birth">Date of birth</label>

                <input
                    type="date"
                    id="date_of_birth"
                    name="date_of_birth"
                    value="<?= e(old('date_of_birth')) ?>"
                    class="<?= fieldError('date_of_birth') !== '' ? 'field-invalid' : '' ?>"
                >

                <span class="field-error">
                    <?= e(fieldError('date_of_birth')) ?>
                </span>

            </div>


            <!-- COURSE SELECTION -->

            <div class="form-group full">

                <label for="course_id">
                    Programme applying for *
                </label>

                <select
                    id="course_id"
                    name="course_id"
                    required
                    class="<?= fieldError('course_id') !== '' ? 'field-invalid' : '' ?>"
                >

                    <option value="">Choose a programme</option>

                    <?php foreach ($courses as $course): ?>

                        <option
                            value="<?= (int)$course['id'] ?>"
                            <?= (
                                $selected_course_id === (int)$course['id']
                            ) ? 'selected' : '' ?>
                        >

                            <?= e($course['course_name']) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

                <span class="field-error">
                    <?= e(fieldError('course_id')) ?>
                </span>

            </div>


            <!-- INTAKE -->

            <div class="form-group">

                <label for="intake">Preferred intake</label>

                <select
                    id="intake"
                    name="intake"
                    class="<?= fieldError('intake') !== '' ? 'field-invalid' : '' ?>"
                >

                    <option value="">Select intake</option>

                    <?php
                    $intakes = ['January', 'May', 'September'];
                    ?>

                    <?php foreach ($intakes as $intake): ?>

                        <option
                            value="<?= e($intake) ?>"
                            <?= old('intake') === $intake ? 'selected' : '' ?>
                        >
                            <?= e($intake) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <span class="field-error">
                    <?= e(fieldError('intake')) ?>
                </span>

            </div>


            <!-- HIGHEST EDUCATION -->

            <div class="form-group">

                <label for="previous_education">
                    Highest education
                </label>

                <input
                    type="text"
                    id="previous_education"
                    name="previous_education"
                    maxlength="200"
                    placeholder="e.g. KCSE, Certificate, Diploma"
                    value="<?= e(old('previous_education')) ?>"
                    class="<?= fieldError('previous_education') !== '' ? 'field-invalid' : '' ?>"
                >

                <span class="field-error">
                    <?= e(fieldError('previous_education')) ?>
                </span>

            </div>


            <!-- EDUCATION PATHWAY -->

            <div class="form-group full">

                <label for="education_pathway">
                    Education pathway *
                </label>

                <select
                    id="education_pathway"
                    name="education_pathway"
                    required
                    class="<?= fieldError('education_pathway') !== '' ? 'field-invalid' : '' ?>"
                >

                    <option value="">
                        Select your education pathway
                    </option>

                    <option
                        value="8-4-4"
                        <?= $selectedPathway === '8-4-4' ? 'selected' : '' ?>
                    >
                        8-4-4 System (KCPE / KCSE)
                    </option>

                    <option
                        value="CBC"
                        <?= $selectedPathway === 'CBC' ? 'selected' : '' ?>
                    >
                        Competency-Based Curriculum (CBC)
                    </option>

                    <option
                        value="Other"
                        <?= $selectedPathway === 'Other' ? 'selected' : '' ?>
                    >
                        Other qualifications
                    </option>

                </select>

                <span class="field-error">
                    <?= e(fieldError('education_pathway')) ?>
                </span>

                <small>
                    Select the education system under which you completed
                    or are currently undertaking your studies.
                </small>

            </div>


            <!-- SUPPORTING DOCUMENTS -->

            <section class="document-section">

                <h2>Supporting Documents</h2>

                <p>
                    Upload clear copies of your identification and
                    educational documents. You can upload PDF, JPG,
                    JPEG or PNG files. Maximum file size is 5MB per file.
                </p>

                <div class="document-note">
                    <strong>Important:</strong>
                    Upload the actual certificate, result slip or official
                    assessment document where applicable. Ensure that
                    the information is readable.
                </div>


                <div class="document-grid">

                    <!-- IDENTITY DOCUMENT -->

                    <div class="document-group">

                        <label for="identity_document">
                            National ID or Birth Certificate
                            <span class="required-mark">*</span>
                        </label>

                        <input
                            type="file"
                            id="identity_document"
                            name="identity_document"
                            accept=".pdf,.jpg,.jpeg,.png"
                            required
                            data-document-name="National ID or Birth Certificate"
                        >

                        <small>
                            Upload either your National ID card or
                            birth certificate.
                        </small>

                        <span class="document-error">
                            <?= e(fieldError('identity_document')) ?>
                        </span>

                        <span
                            class="document-success"
                            aria-live="polite"
                        ></span>

                    </div>


                    <!-- KCPE DOCUMENT -->

                    <div class="document-group">

                        <label for="kcpe_document">
                            KCPE Certificate or Result Slip
                            <span class="required-mark">*</span>
                        </label>

                        <input
                            type="file"
                            id="kcpe_document"
                            name="kcpe_document"
                            accept=".pdf,.jpg,.jpeg,.png"
                            required
                            data-document-name="KCPE Certificate or Result Slip"
                        >

                        <small>
                            Upload your KCPE certificate or result slip.
                        </small>

                        <span class="document-error">
                            <?= e(fieldError('kcpe_document')) ?>
                        </span>

                        <span
                            class="document-success"
                            aria-live="polite"
                        ></span>

                    </div>


                    <!-- KCSE DOCUMENT -->

                    <div
                        class="document-group pathway-documents"
                        data-pathway="8-4-4"
                    >

                        <label for="kcse_document">
                            KCSE Certificate or Result Slip
                        </label>

                        <input
                            type="file"
                            id="kcse_document"
                            name="kcse_document"
                            accept=".pdf,.jpg,.jpeg,.png"
                            data-document-name="KCSE Certificate or Result Slip"
                        >

                        <small>
                            Upload if you sat for KCSE.
                        </small>

                        <span class="document-error">
                            <?= e(fieldError('kcse_document')) ?>
                        </span>

                        <span
                            class="document-success"
                            aria-live="polite"
                        ></span>

                    </div>

                </div>


                <!-- CBC DOCUMENTS -->

                <div
                    class="pathway-documents"
                    data-pathway="CBC"
                    style="margin-top: 22px;"
                >

                    <h2>CBC Assessment Documents</h2>

                    <p>
                        Upload the assessment documents relevant to
                        the CBC level you have completed.
                    </p>

                    <div class="document-grid">

                        <!-- KPSEA -->

                        <div class="document-group">

                            <label for="kpsea_document">
                                KPSEA Assessment Document
                            </label>

                            <input
                                type="file"
                                id="kpsea_document"
                                name="kpsea_document"
                                accept=".pdf,.jpg,.jpeg,.png"
                                data-document-name="KPSEA Assessment Document"
                            >

                            <small>
                                Kenya Primary School Education Assessment
                                document, where applicable.
                            </small>

                            <span class="document-error">
                                <?= e(fieldError('kpsea_document')) ?>
                            </span>

                            <span class="document-success" aria-live="polite"></span>

                        </div>


                        <!-- KJSEA -->

                        <div class="document-group">

                            <label for="kjsea_document">
                                KJSEA Assessment Document
                            </label>

                            <input
                                type="file"
                                id="kjsea_document"
                                name="kjsea_document"
                                accept=".pdf,.jpg,.jpeg,.png"
                                data-document-name="KJSEA Assessment Document"
                            >

                            <small>
                                Kenya Junior School Education Assessment
                                document, where applicable.
                            </small>

                            <span class="document-error">
                                <?= e(fieldError('kjsea_document')) ?>
                            </span>

                            <span class="document-success" aria-live="polite"></span>

                        </div>


                        <!-- KCBE -->

                        <div class="document-group">

                            <label for="kcbe_document">
                                KCBE Assessment Document
                            </label>

                            <input
                                type="file"
                                id="kcbe_document"
                                name="kcbe_document"
                                accept=".pdf,.jpg,.jpeg,.png"
                                data-document-name="KCBE Assessment Document"
                            >

                            <small>
                                Upload the relevant official document
                                if applicable to your pathway.
                            </small>

                            <span class="document-error">
                                <?= e(fieldError('kcbe_document')) ?>
                            </span>

                            <span class="document-success" aria-live="polite"></span>

                        </div>


                        <!-- KILEA -->

                        <div class="document-group">

                            <label for="kilea_document">
                                KILEA Assessment Document
                            </label>

                            <input
                                type="file"
                                id="kilea_document"
                                name="kilea_document"
                                accept=".pdf,.jpg,.jpeg,.png"
                                data-document-name="KILEA Assessment Document"
                            >

                            <small>
                                Upload where applicable.
                            </small>

                            <span class="document-error">
                                <?= e(fieldError('kilea_document')) ?>
                            </span>

                            <span class="document-success" aria-live="polite"></span>

                        </div>


                        <!-- KPLEA -->

                        <div class="document-group">

                            <label for="kplea_document">
                                KPLEA Assessment Document
                            </label>

                            <input
                                type="file"
                                id="kplea_document"
                                name="kplea_document"
                                accept=".pdf,.jpg,.jpeg,.png"
                                data-document-name="KPLEA Assessment Document"
                            >

                            <small>
                                Upload where applicable.
                            </small>

                            <span class="document-error">
                                <?= e(fieldError('kplea_document')) ?>
                            </span>

                            <span class="document-success" aria-live="polite"></span>

                        </div>

                    </div>

                </div>


                <!-- OTHER QUALIFICATIONS -->

                <div
                    class="pathway-documents"
                    data-pathway="Other"
                    style="margin-top: 22px;"
                >

                    <h2>Other Education Documents</h2>

                    <p>
                        Applicants with other qualifications should
                        provide the relevant supporting documents
                        where available.
                    </p>

                    <div class="document-grid">

                        <div class="document-group">

                            <label for="other_education_document">
                                Other Qualification Document
                            </label>

                            <input
                                type="file"
                                id="other_education_document"
                                name="other_education_document"
                                accept=".pdf,.jpg,.jpeg,.png"
                                data-document-name="Other Qualification Document"
                            >

                            <small>
                                Upload your relevant certificate,
                                result slip or qualification document.
                            </small>

                            <span class="document-error">
                                <?= e(fieldError('other_education_document')) ?>
                            </span>

                            <span class="document-success" aria-live="polite"></span>

                        </div>

                    </div>

                </div>

            </section>


            <!-- SUBMIT -->

            <div class="form-group full">

                <button type="submit" class="btn btn-primary">
                    Submit Application
                </button>

            </div>

        </form>

    </section>

</main>


<!-- FOOTER -->

<footer class="site-footer">

    <div class="container">

        <p>
            &copy; <?= date('Y') ?>
            Xponent Global Technical Training College.
        </p>

    </div>

</footer>


<script>

document.addEventListener('DOMContentLoaded', function () {

    const pathwaySelect = document.getElementById('education_pathway');

    const pathwaySections = document.querySelectorAll(
        '.pathway-documents[data-pathway]'
    );

    // Show and hide the relevant education document sections
    function updateEducationDocuments() {

        const selectedPathway = pathwaySelect.value;

        pathwaySections.forEach(function (section) {

            const matches =
                section.dataset.pathway === selectedPathway;

            section.classList.toggle('active', matches);

            const inputs = section.querySelectorAll('input[type="file"]');

            inputs.forEach(function (input) {

                input.disabled = !matches;

                if (!matches) {
                    input.value = '';

                    input.classList.remove(
                        'file-invalid',
                        'file-valid'
                    );

                    const error = input.parentElement.querySelector(
                        '.document-error'
                    );

                    const success = input.parentElement.querySelector(
                        '.document-success'
                    );

                    if (error) {
                        error.textContent = '';
                    }

                    if (success) {
                        success.textContent = '';
                    }
                }

            });

        });

    }

    pathwaySelect.addEventListener('change', updateEducationDocuments);

    updateEducationDocuments();


    // Validate selected files immediately
    const fileInputs = document.querySelectorAll(
        'input[type="file"][data-document-name]'
    );

    const allowedExtensions = [
        'pdf',
        'jpg',
        'jpeg',
        'png'
    ];

    const maximumFileSize = 5 * 1024 * 1024;

    fileInputs.forEach(function (input) {

        input.addEventListener('change', function () {

            const file = input.files[0];

            const error = input.parentElement.querySelector(
                '.document-error'
            );

            const success = input.parentElement.querySelector(
                '.document-success'
            );

            input.classList.remove(
                'file-invalid',
                'file-valid'
            );

            if (error) {
                error.textContent = '';
            }

            if (success) {
                success.textContent = '';
            }

            if (!file) {
                return;
            }

            const fileName = file.name;

            const extension = fileName
                .split('.')
                .pop()
                .toLowerCase();

            // Check file extension
            if (!allowedExtensions.includes(extension)) {

                input.value = '';

                input.classList.add('file-invalid');

                if (error) {
                    error.textContent =
                        'Invalid file format. Please upload PDF, JPG, JPEG or PNG.';
                }

                return;
            }

            // Check file size
            if (file.size > maximumFileSize) {

                input.value = '';

                input.classList.add('file-invalid');

                if (error) {
                    error.textContent =
                        'File is too large. The maximum allowed size is 5MB.';
                }

                return;
            }

            // Client-side checks passed
            input.classList.add('file-valid');

            if (success) {
                success.textContent =
                    'File selected successfully. Format and size are acceptable.';
            }

        });

    });


    // Highlight general fields that have server-side errors
    document.querySelectorAll(
        '.form-group input.field-invalid, ' +
        '.form-group select.field-invalid, ' +
        '.form-group textarea.field-invalid'
    ).forEach(function (field) {

        field.addEventListener('input', function () {
            field.classList.remove('field-invalid');

            const error = field.parentElement.querySelector(
                '.field-error'
            );

            if (error) {
                error.textContent = '';
            }
        });

        field.addEventListener('change', function () {
            field.classList.remove('field-invalid');

            const error = field.parentElement.querySelector(
                '.field-error'
            );

            if (error) {
                error.textContent = '';
            }
        });

    });

});

</script>

</body>
</html>
