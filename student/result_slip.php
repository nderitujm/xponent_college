
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

// Get the logged-in student's user ID
$userId = (int) $_SESSION['student_user_id'];

// Get examination ID from URL
$examId = filter_input(INPUT_GET, 'exam_id', FILTER_VALIDATE_INT);

if (!$examId || $examId < 1) {
    exit('Invalid examination selected.');
}

// Get student profile
$stmt = $pdo->prepare("
    SELECT
        sp.id,
        sp.admission_number,
        sp.course_id,
        u.full_name,
        u.email,
        u.phone,
        c.course_name
    FROM student_profiles sp
    INNER JOIN users u ON u.id = sp.user_id
    LEFT JOIN courses c ON c.id = sp.course_id
    WHERE sp.user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);
$student = $stmt->fetch();

if (!$student) {
    exit('Student profile not found. Please contact the administrator.');
}

$studentId = (int) $student['id'];

// Get the student's published examination result
$stmt = $pdo->prepare("
    SELECT
        ex.id AS examination_id,
        ex.exam_title,
        ex.exam_type,
        ex.academic_year,
        ex.semester,
        ex.exam_date,
        ex.max_marks,
        r.marks_obtained,
        r.grade,
        r.grade_points,
        r.remarks,
        r.entered_at
    FROM exam_registrations er
    INNER JOIN examinations ex
        ON ex.id = er.examination_id
    INNER JOIN exam_results r
        ON r.registration_id = er.id
    WHERE er.student_id = ?
      AND ex.id = ?
      AND ex.status = 'published'
      AND er.registration_status = 'registered'
    LIMIT 1
");

$stmt->execute([$studentId, $examId]);
$result = $stmt->fetch();

if (!$result) {
    exit('No published result was found for this examination.');
}

// Calculate percentage
$maxMarks = (float) $result['max_marks'];
$marks = (float) $result['marks_obtained'];

$percentage = $maxMarks > 0
    ? ($marks / $maxMarks) * 100
    : 0;

// Escape output
function e($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Examination Result Slip - Xponent College</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 30px;
            background: #f1f3f6;
            font-family: Arial, sans-serif;
            color: #222;
        }

        .result-slip {
            max-width: 850px;
            margin: auto;
            padding: 40px;
            background: #fff;
            border: 2px solid #142d4e;
        }

        .college-header {
            text-align: center;
            border-bottom: 3px solid #d4a62a;
            padding-bottom: 20px;
            margin-bottom: 25px;
        }

        .college-header h1 {
            margin: 0;
            color: #142d4e;
            font-size: 27px;
            text-transform: uppercase;
        }

        .college-header p {
            margin: 8px 0 0;
            color: #666;
        }

        .slip-title {
            text-align: center;
            color: #142d4e;
            margin: 25px 0;
            text-transform: uppercase;
        }

        .section-title {
            background: #142d4e;
            color: #fff;
            padding: 10px;
            margin-top: 25px;
        }

        .details {
            width: 100%;
            border-collapse: collapse;
        }

        .details td {
            padding: 12px;
            border: 1px solid #ddd;
        }

        .details td:first-child {
            font-weight: bold;
            width: 38%;
            background: #f7f8fa;
        }

        .grade {
            font-size: 20px;
            font-weight: bold;
            color: #142d4e;
        }

        .footer {
            margin-top: 45px;
            display: flex;
            justify-content: space-between;
            gap: 30px;
        }

        .signature {
            width: 45%;
            border-top: 1px solid #222;
            padding-top: 10px;
            text-align: center;
            margin-top: 35px;
        }

        .notice {
            margin-top: 30px;
            text-align: center;
            font-size: 12px;
            color: #666;
        }

        .actions {
            max-width: 850px;
            margin: 20px auto;
            text-align: center;
        }

        .actions button,
        .actions a {
            display: inline-block;
            padding: 12px 20px;
            margin: 5px;
            border: none;
            border-radius: 5px;
            background: #142d4e;
            color: white;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
        }

        .actions a {
            background: #666;
        }

        @media print {
            body {
                padding: 0;
                background: white;
            }

            .result-slip {
                max-width: none;
                border: 2px solid #142d4e;
                padding: 25px;
            }

            .actions {
                display: none;
            }

            @page {
                size: A4;
                margin: 15mm;
            }
        }

        @media screen and (max-width: 600px) {
            body {
                padding: 10px;
            }

            .result-slip {
                padding: 15px;
            }

            .college-header h1 {
                font-size: 21px;
            }
        }
    </style>
</head>

<body>
<?php require_once __DIR__ . '/../includes/preloader.php'; ?>
<div class="result-slip">

    <div class="college-header">
        <h1>Xponent Global Technical Training College</h1>
        <p>Official Student Examination Result Slip</p>
    </div>

    <h2 class="slip-title">Examination Results</h2>

    <h3 class="section-title">Student Information</h3>

    <table class="details">
        <tr>
            <td>Student Name</td>
            <td><?= e($student['full_name']) ?></td>
        </tr>

        <tr>
            <td>Admission Number</td>
            <td><?= e($student['admission_number']) ?></td>
        </tr>

        <tr>
            <td>Course</td>
            <td><?= e($student['course_name'] ?? 'Not specified') ?></td>
        </tr>

        <tr>
            <td>Email Address</td>
            <td><?= e($student['email']) ?></td>
        </tr>
    </table>

    <h3 class="section-title">Examination Information</h3>

    <table class="details">
        <tr>
            <td>Examination Title</td>
            <td><?= e($result['exam_title']) ?></td>
        </tr>

        <tr>
            <td>Examination Type</td>
            <td><?= e($result['exam_type']) ?></td>
        </tr>

        <tr>
            <td>Academic Year</td>
            <td><?= e($result['academic_year']) ?></td>
        </tr>

        <tr>
            <td>Semester</td>
            <td><?= e($result['semester']) ?></td>
        </tr>

        <tr>
            <td>Examination Date</td>
            <td>
                <?= !empty($result['exam_date'])
                    ? e(date('d M Y', strtotime($result['exam_date'])))
                    : 'Not specified' ?>
            </td>
        </tr>
    </table>

    <h3 class="section-title">Performance Summary</h3>

    <table class="details">
        <tr>
            <td>Marks Obtained</td>
            <td>
                <?= number_format($marks, 2) ?>
                / <?= number_format($maxMarks, 2) ?>
            </td>
        </tr>

        <tr>
            <td>Percentage</td>
            <td><?= number_format($percentage, 2) ?>%</td>
        </tr>

        <tr>
            <td>Grade</td>
            <td class="grade"><?= e($result['grade']) ?></td>
        </tr>

        <tr>
            <td>Remarks</td>
            <td><?= e($result['remarks'] ?? '') ?></td>
        </tr>
    </table>

    <div class="footer">
        <div class="signature">
            Student Affairs Officer
        </div>

        <div class="signature">
            Examination Officer
        </div>
    </div>

    <div class="notice">
        This result slip was generated electronically through the
        Xponent Global Technical Training College Student Portal.
        <br>
        Please contact the college administration for verification.
    </div>

</div>

<div class="actions">
    <button onclick="window.print()">Print Result Slip</button>

    <a href="results.php">Back to Results</a>
</div>

</body>
</html>
