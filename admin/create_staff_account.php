
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Create CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';

// Handle account creation
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        $error = 'Invalid request. Please refresh the page.';
    } else {

        $staffId = filter_input(
            INPUT_POST,
            'staff_id',
            FILTER_VALIDATE_INT
        );

        $password = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if (!$staffId) {
            $error = 'Please select a valid staff member.';
        } elseif (
            !is_string($password) ||
            strlen($password) < 10
        ) {
            $error = 'Password must contain at least 10 characters.';
        } elseif ($password !== $confirmPassword) {
            $error = 'The passwords do not match.';
        } else {

            try {
                $pdo->beginTransaction();

                // Lock staff profile during account creation
                $stmt = $pdo->prepare("
                    SELECT id, full_name, email, phone, user_id
                    FROM staff_profiles
                    WHERE id = ?
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->execute([$staffId]);
                $staff = $stmt->fetch();

                if (!$staff) {
                    throw new Exception('Staff member not found.');
                }

                if (!empty($staff['user_id'])) {
                    throw new Exception(
                        'This staff member already has a login account.'
                    );
                }

                // Check whether email already belongs to another account
                $stmt = $pdo->prepare("
                    SELECT id
                    FROM users
                    WHERE email = ?
                    LIMIT 1
                ");

                $stmt->execute([$staff['email']]);

                if ($stmt->fetch()) {
                    throw new Exception(
                        'This email already belongs to an existing user account.'
                    );
                }

                // Create secure password hash
                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                // Create staff user account
                $stmt = $pdo->prepare("
                    INSERT INTO users (
                        full_name,
                        email,
                        phone,
                        password_hash,
                        role,
                        account_status
                    ) VALUES (?, ?, ?, ?, 'staff', 'active')
                ");

                $stmt->execute([
                    $staff['full_name'],
                    $staff['email'],
                    $staff['phone'],
                    $passwordHash
                ]);

                $userId = (int)$pdo->lastInsertId();

                // Connect user account to staff profile
                $stmt = $pdo->prepare("
                    UPDATE staff_profiles
                    SET user_id = ?
                    WHERE id = ?
                      AND user_id IS NULL
                ");

                $stmt->execute([$userId, $staffId]);

                if ($stmt->rowCount() !== 1) {
                    throw new Exception(
                        'Unable to link the staff account to the profile.'
                    );
                }

                $pdo->commit();

                $message = 'Staff login account created successfully.';

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log(
                    'Staff account creation error: ' . $e->getMessage()
                );

                $error = $e instanceof PDOException
                    ? 'Unable to create account. Check whether the email already exists.'
                    : $e->getMessage();
            }
        }
    }
}

// Load staff members without login accounts
$stmt = $pdo->query("
    SELECT
        id,
        staff_number,
        full_name,
        email,
        department,
        job_title
    FROM staff_profiles
    WHERE user_id IS NULL
      AND staff_status = 'Active'
    ORDER BY full_name ASC
");

$availableStaff = $stmt->fetchAll();

// Load staff members with login accounts
$stmt = $pdo->query("
    SELECT
        sp.staff_number,
        sp.full_name,
        sp.email,
        sp.department,
        sp.job_title,
        u.account_status
    FROM staff_profiles sp
    INNER JOIN users u ON u.id = sp.user_id
    ORDER BY sp.full_name ASC
");

$staffAccounts = $stmt->fetchAll();

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Create Staff Accounts | Xponent College</title>

    <link rel="stylesheet" href="../assets/css/style.css">

    <style>
        .account-container {
            max-width: 1000px;
            margin: 35px auto;
            padding: 20px;
        }

        .account-card {
            background: white;
            padding: 25px;
            border-radius: 10px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,.08);
        }

        .account-card h3 {
            color: #102c50;
            margin-bottom: 20px;
        }

        .account-form label {
            display: block;
            font-weight: bold;
            margin-bottom: 6px;
        }

        .account-form input,
        .account-form select {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccc;
            border-radius: 5px;
            margin-bottom: 17px;
            box-sizing: border-box;
        }

        .account-button {
            background: #d6a52b;
            color: #102c50;
            padding: 12px 22px;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-weight: bold;
        }

        .account-alert {
            padding: 13px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .success {
            background: #e1f5e8;
            color: #176b35;
        }

        .error {
            background: #fde5e5;
            color: #9c2020;
        }

        .account-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 650px;
        }

        .account-table th,
        .account-table td {
            padding: 12px;
            border-bottom: 1px solid #ddd;
            text-align: left;
        }

        .account-table th {
            background: #102c50;
            color: white;
        }

        .table-scroll {
            overflow-x: auto;
        }
    </style>
</head>

<body>
<?php require_once __DIR__ . '/../includes/preloader.php'; ?>
<div class="account-container">

    <h2>Staff Login Accounts</h2>

    <p>
        Create login credentials for registered college staff members.
    </p>

    <?php if ($message): ?>
        <div class="account-alert success">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="account-alert error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>


    <div class="account-card">

        <h3>Create New Staff Account</h3>

        <?php if ($availableStaff): ?>

            <form method="POST" class="account-form">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= e($_SESSION['csrf_token']) ?>">

                <label>Select Staff Member *</label>

                <select name="staff_id" required>

                    <option value="">-- Select Staff Member --</option>

                    <?php foreach ($availableStaff as $staff): ?>

                        <option value="<?= (int)$staff['id'] ?>">

                            <?= e($staff['staff_number']) ?>
                            -
                            <?= e($staff['full_name']) ?>
                            (<?= e($staff['department']) ?>)

                        </option>

                    <?php endforeach; ?>

                </select>


                <label>Create Password *</label>

                <input type="password"
                       name="password"
                       minlength="10"
                       autocomplete="new-password"
                       required
                       placeholder="At least 10 characters">


                <label>Confirm Password *</label>

                <input type="password"
                       name="confirm_password"
                       minlength="10"
                       autocomplete="new-password"
                       required
                       placeholder="Enter password again">


                <button type="submit" class="account-button">
                    Create Staff Account
                </button>

            </form>

        <?php else: ?>

            <p>
                There are currently no active staff members
                awaiting login account creation.
            </p>

            <p>
                Add an active staff member first through Staff Management.
            </p>

        <?php endif; ?>

    </div>


    <div class="account-card">

        <h3>Staff Accounts Already Created</h3>

        <div class="table-scroll">

            <table class="account-table">

                <thead>
                    <tr>
                        <th>Staff Number</th>
                        <th>Full Name</th>
                        <th>Email</th>
                        <th>Department</th>
                        <th>Job Title</th>
                        <th>Account Status</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (!$staffAccounts): ?>

                        <tr>
                            <td colspan="6">
                                No staff login accounts have been created.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($staffAccounts as $account): ?>

                            <tr>
                                <td><?= e($account['staff_number']) ?></td>
                                <td><?= e($account['full_name']) ?></td>
                                <td><?= e($account['email']) ?></td>
                                <td><?= e($account['department']) ?></td>
                                <td><?= e($account['job_title']) ?></td>
                                <td><?= e($account['account_status']) ?></td>
                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

    <p>
        <a href="staff.php">← Back to Staff Management</a>
        |
        <a href="dashboard.php">Admin Dashboard</a>
    </p>

</div>

</body>
</html>
