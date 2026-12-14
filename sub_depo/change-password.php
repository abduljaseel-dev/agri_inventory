<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('sub_depo');

$user = current_user();

$userId = (int)$user['id'];
$zoneId = (int)$user['zone_id'];
$subDepotId = (int)$user['sub_depot_id'];

if ($zoneId <= 0 || $subDepotId <= 0) {
    http_response_code(403);
    exit('Invalid Sub-depot account.');
}

$message = '';
$error = '';

function h($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {

        $error = 'Invalid security token. Please refresh the page.';

    } else {

        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');

        try {

            if (
                $currentPassword === '' ||
                $newPassword === '' ||
                $confirmPassword === ''
            ) {
                throw new RuntimeException('Please complete all password fields.');
            }

            if (strlen($newPassword) < 12) {
                throw new RuntimeException('New password must contain at least 12 characters.');
            }

            if ($newPassword !== $confirmPassword) {
                throw new RuntimeException('New passwords do not match.');
            }

            if ($currentPassword === $newPassword) {
                throw new RuntimeException('Your new password must be different from your current password.');
            }

            // Load this user's current password hash
            $checkStmt = $conn->prepare("
                SELECT password_hash
                FROM users
                WHERE id = ?
                  AND role = 'sub_depo'
                  AND zone_id = ?
                  AND sub_depot_id = ?
                  AND is_active = 1
                LIMIT 1
            ");

            $checkStmt->execute([
                $userId,
                $zoneId,
                $subDepotId
            ]);

            $account = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$account) {
                throw new RuntimeException('Your account could not be verified.');
            }

            if (!password_verify($currentPassword, $account['password_hash'])) {
                throw new RuntimeException('Your current password is incorrect.');
            }

            $newHash = password_hash(
                $newPassword,
                PASSWORD_DEFAULT
            );

            $updateStmt = $conn->prepare("
                UPDATE users
                SET password_hash = ?
                WHERE id = ?
                  AND role = 'sub_depo'
                  AND zone_id = ?
                  AND sub_depot_id = ?
                  AND is_active = 1
            ");

            $updateStmt->execute([
                $newHash,
                $userId,
                $zoneId,
                $subDepotId
            ]);

            if ($updateStmt->rowCount() !== 1) {
                throw new RuntimeException('Password could not be updated. Please try again.');
            }

            $message = 'Your password has been changed successfully.';

        } catch (RuntimeException $e) {

            $error = $e->getMessage();

        } catch (Throwable $e) {

            error_log('Sub-depot password change error: ' . $e->getMessage());

            $error = 'Something went wrong. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Change Password | Sub-depot</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <style>
        body {
            background: #f3f7f3;
            font-family: Arial, sans-serif;
            color: #26372c;
        }

        .topbar {
            background: #14532d;
            color: white;
            padding: 17px 0;
        }

        .brand {
            font-size: 20px;
            font-weight: 700;
        }

        .content-card {
            background: white;
            border: 1px solid #e1ebe2;
            border-radius: 12px;
            padding: 25px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .04);
            max-width: 600px;
            margin: 30px auto;
        }

        .page-title {
            color: #14532d;
            font-weight: 700;
        }

        .btn-green {
            background: #198754;
            color: white;
            border: none;
        }

        .btn-green:hover {
            background: #146c43;
            color: white;
        }

        .form-label {
            font-weight: 600;
        }
    </style>

</head>

<body>

<header class="topbar">

    <div class="container d-flex justify-content-between align-items-center">

        <div>
            <div class="brand">
                AGRICULTURE INVENTORY MANAGEMENT
            </div>

            <small class="opacity-75">
                Change Password
            </small>
        </div>

        <a href="dashboard.php" class="btn btn-sm btn-outline-light">
            Back to Dashboard
        </a>

    </div>

</header>

<main class="container">

    <div class="content-card">

        <h4 class="page-title mb-2">
            Change Password
        </h4>

        <p class="text-muted small mb-4">
            Enter your current password and choose a new password.
        </p>

        <?php if ($message !== ''): ?>

            <div class="alert alert-success">
                <?= h($message) ?>
            </div>

        <?php endif; ?>

        <?php if ($error !== ''): ?>

            <div class="alert alert-danger">
                <?= h($error) ?>
            </div>

        <?php endif; ?>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= h(csrf_token()) ?>"
            >

            <div class="mb-3">

                <label class="form-label">
                    Current Password
                </label>

                <input
                    type="password"
                    name="current_password"
                    class="form-control"
                    autocomplete="current-password"
                    required
                >

            </div>

            <div class="mb-3">

                <label class="form-label">
                    New Password
                </label>

                <input
                    type="password"
                    name="new_password"
                    class="form-control"
                    minlength="12"
                    autocomplete="new-password"
                    required
                >

                <div class="form-text">
                    Minimum 12 characters.
                </div>

            </div>

            <div class="mb-4">

                <label class="form-label">
                    Confirm New Password
                </label>

                <input
                    type="password"
                    name="confirm_password"
                    class="form-control"
                    minlength="12"
                    autocomplete="new-password"
                    required
                >

            </div>

            <button
                type="submit"
                class="btn btn-green w-100"
            >
                Update Password
            </button>

        </form>

    </div>

</main>

</body>
</html>
