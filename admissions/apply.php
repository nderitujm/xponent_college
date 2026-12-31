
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

// Generate CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Secure output helper
function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}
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
                    required
                >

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
                    required
                >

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
                    required
                >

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
                >

                <small>
                    If you are applying using a birth certificate,
                    you may leave this field blank.
                </small>

            </div>


            <!-- GENDER -->

            <div class="form-group">

                <label for="gender">Gender</label>

                <select id="gender" name="gender">

                    <option value="">Select gender</option>

                    <option value="Male">Male</option>

                    <option value="Female">Female</option>

                    <option value="Other">Other</option>

                    <option value="Prefer not to say">
                        Prefer not to say
                    </option>

                </select>

            </div>


            <!-- DATE OF BIRTH -->

            <div class="form-group">

                <label for="date_of_birth">Date of birth</label>

                <input
                    type="date"
                    id="date_of_birth"
                    name="date_of_birth"
                >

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

            </div>


            <!-- INTAKE -->

            <div class="form-group">

                <label for="intake">Preferred intake</label>

                <select id="intake" name="intake">

                    <option value="">Select intake</option>

                    <option value="January">January</option>

                    <option value="May">May</option>

                    <option value="September">September</option>

                </select>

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
                >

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
                >

                    <option value="">
                        Select your education pathway
                    </option>

                    <option value="8-4-4">
                        8-4-4 System (KCPE / KCSE)
                    </option>

                    <option value="CBC">
                        Competency-Based Curriculum (CBC)
                    </option>

                    <option value="Other">
                        Other qualifications
                    </option>

                </select>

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
                        >

                        <small>
                            Upload either your National ID card or
                            birth certificate.
                        </small>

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
                        >

                        <small>
                            Upload your KCPE certificate or result slip.
                        </small>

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
                        >

                        <small>
                            Upload if you sat for KCSE.
                        </small>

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
                            >

                            <small>
                                Kenya Primary School Education Assessment
                                document, where applicable.
                            </small>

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
                            >

                            <small>
                                Kenya Junior School Education Assessment
                                document, where applicable.
                            </small>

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
                            >

                            <small>
                                Upload the relevant official document
                                if applicable to your pathway.
                            </small>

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
                            >

                            <small>
                                Upload where applicable.
                            </small>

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
                            >

                            <small>
                                Upload where applicable.
                            </small>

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
                                disabled
                            >

                            <small>
                                This additional document field will be
                                enabled when the upload handler supports it.
                            </small>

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
                }

            });

        });

    }

    pathwaySelect.addEventListener('change', updateEducationDocuments);

    updateEducationDocuments();

});

</script>

</body>
</html>
