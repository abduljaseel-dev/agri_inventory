<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

require_role('admin');

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$message = '';
$message_type = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $message = 'Invalid security token. Please refresh the page.';
        $message_type = 'danger';
    } else {

        $action = $_POST['action'] ?? '';

        try {

            // CREATE A NEW ZONE AND ITS LOGIN ACCOUNT
            if ($action === 'create_zone') {

                $zone_name = trim($_POST['zone_name'] ?? '');
                $username = trim($_POST['username'] ?? '');
                $password = $_POST['password'] ?? '';
                $confirm = $_POST['confirm_password'] ?? '';

                if (strlen($zone_name) < 2 || strlen($zone_name) > 50) {
                    throw new Exception('Zone name must be 2-50 characters.');
                }

                if (!preg_match('/^[a-zA-Z0-9_.-]{4,50}$/', $username)) {
                    throw new Exception('Username must be 4-50 valid characters.');
                }

                if (strlen($password) < 12) {
                    throw new Exception('Password must contain at least 12 characters.');
                }

                if ($password !== $confirm) {
                    throw new Exception('Passwords do not match.');
                }

                $conn->beginTransaction();

                $stmt = $conn->prepare(
                    "INSERT INTO zones (name) VALUES (?)"
                );
                $stmt->execute([$zone_name]);

                $zone_id = (int)$conn->lastInsertId();

                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $conn->prepare(
                    "INSERT INTO users
                    (username, password_hash, role, zone_id)
                    VALUES (?, ?, 'zone', ?)"
                );

                $stmt->execute([$username, $hash, $zone_id]);

                $conn->commit();

                $message = 'Zone and login account created successfully.';
            }

            // CREATE LOGIN FOR AN EXISTING ZONE
            elseif ($action === 'create_account') {

                $zone_id = (int)($_POST['zone_id'] ?? 0);
                $username = trim($_POST['username'] ?? '');
                $password = $_POST['password'] ?? '';
                $confirm = $_POST['confirm_password'] ?? '';

                if ($zone_id <= 0) {
                    throw new Exception('Invalid zone selected.');
                }

                if (!preg_match('/^[a-zA-Z0-9_.-]{4,50}$/', $username)) {
                    throw new Exception('Username must be 4-50 valid characters.');
                }

                if (strlen($password) < 12) {
                    throw new Exception('Password must contain at least 12 characters.');
                }

                if ($password !== $confirm) {
                    throw new Exception('Passwords do not match.');
                }

                $check = $conn->prepare(
                    "SELECT id FROM zones WHERE id = ?"
                );
                $check->execute([$zone_id]);

                if (!$check->fetch()) {
                    throw new Exception('Selected zone does not exist.');
                }

                $check = $conn->prepare(
                    "SELECT id FROM users WHERE zone_id = ?"
                );
                $check->execute([$zone_id]);

                if ($check->fetch()) {
                    throw new Exception('This zone already has a login account.');
                }

                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $conn->prepare(
                    "INSERT INTO users
                    (username, password_hash, role, zone_id)
                    VALUES (?, ?, 'zone', ?)"
                );

                $stmt->execute([$username, $hash, $zone_id]);

                $message = 'Zone login account created successfully.';
            }

            // ACTIVATE OR DEACTIVATE ACCOUNT
            elseif ($action === 'toggle_status') {

                $user_id = (int)($_POST['user_id'] ?? 0);

                $stmt = $conn->prepare(
                    "UPDATE users
                     SET is_active = IF(is_active = 1, 0, 1)
                     WHERE id = ? AND role = 'zone'"
                );

                $stmt->execute([$user_id]);

                if ($stmt->rowCount() !== 1) {
                    throw new Exception('Zone account not found or unchanged.');
                }

                $message = 'Zone account status updated.';
            }

            // RESET ZONE PASSWORD
            elseif ($action === 'reset_password') {

                $user_id = (int)($_POST['user_id'] ?? 0);
                $password = $_POST['password'] ?? '';
                $confirm = $_POST['confirm_password'] ?? '';

                if (strlen($password) < 12) {
                    throw new Exception('New password must contain at least 12 characters.');
                }

                if ($password !== $confirm) {
                    throw new Exception('Passwords do not match.');
                }

                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $conn->prepare(
                    "UPDATE users
                     SET password_hash = ?
                     WHERE id = ? AND role = 'zone'"
                );

                $stmt->execute([$hash, $user_id]);

                if ($stmt->rowCount() !== 1) {
                    throw new Exception('Zone account not found or password unchanged.');
                }

                $message = 'Zone password reset successfully.';
            }

            else {
                throw new Exception('Invalid request.');
            }

        } catch (Throwable $ex) {

            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            if ($ex instanceof PDOException &&
                $ex->getCode() === '23000') {
                $message = 'Duplicate zone name or username, or this zone already has an account.';
            } else {
                $message = $ex->getMessage();
            }

            $message_type = 'danger';
        }
    }
}

// FETCH ALL ZONES AND THEIR LOGIN ACCOUNTS
$stmt = $conn->query(
    "SELECT
        z.id AS zone_id,
        z.name AS zone_name,
        u.id AS user_id,
        u.username,
        u.is_active,
        u.last_login,
        u.created_at AS account_created
     FROM zones z
     LEFT JOIN users u
        ON u.zone_id = z.id AND u.role = 'zone'
     ORDER BY z.name ASC"
);

$zones = $stmt->fetchAll();

$without_accounts = array_filter(
    $zones,
    fn($zone) => $zone['user_id'] === null
);

$active_accounts = count(array_filter(
    $zones,
    fn($zone) => $zone['is_active'] !== null &&
                 (int)$zone['is_active'] === 1
));

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Zone Management | Agriculture Inventory</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        body {
            background: #f4f7f5;
        }

        .page-heading {
            color: #176b3a;
            font-weight: 700;
        }

        .management-card {
            border: 0;
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(0,0,0,.045);
        }

        .table thead th {
            background: #e8f3eb;
            color: #245b39;
            white-space: nowrap;
        }

        .table td {
            vertical-align: middle;
        }
    </style>
</head>

<body>

<nav class="navbar navbar-dark bg-success px-4">
    <a class="navbar-brand fw-bold" href="dashboard.php">
        🌱 Agriculture Inventory
    </a>

    <div class="d-flex gap-3 align-items-center">
        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            Dashboard
        </a>

        <form method="POST" action="../auth/logout.php" class="m-0">
            <input type="hidden" name="csrf_token"
                   value="<?= e(csrf_token()) ?>">
            <button class="btn btn-light btn-sm">Logout</button>
        </form>
    </div>
</nav>

<div class="container-fluid px-4 py-4">

    <div class="mb-4">
        <h2 class="page-heading">Zone Management</h2>
        <p class="text-muted">
            Manage agriculture zones and their individual login accounts.
        </p>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= e($message_type) ?> alert-dismissible fade show">
            <?= e($message) ?>
            <button type="button" class="btn-close"
                    data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- SUMMARY -->
    <div class="row g-3 mb-4">

        <div class="col-md-4">
            <div class="card management-card">
                <div class="card-body">
                    <div class="text-muted">Total Zones</div>
                    <h3 class="fw-bold"><?= count($zones) ?></h3>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card management-card">
                <div class="card-body">
                    <div class="text-muted">Active Accounts</div>
                    <h3 class="fw-bold text-success"><?= $active_accounts ?></h3>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card management-card">
                <div class="card-body">
                    <div class="text-muted">Accounts Not Created</div>
                    <h3 class="fw-bold text-danger"><?= count($without_accounts) ?></h3>
                </div>
            </div>
        </div>

    </div>

    <!-- ADD NEW ZONE -->
    <div class="card management-card mb-4">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0">Add New Zone and Login Account</h5>
        </div>

        <div class="card-body">

            <form method="POST" class="row g-3">

                <input type="hidden" name="csrf_token"
                       value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="create_zone">

                <div class="col-md-6">
                    <label class="form-label fw-semibold">Zone Name</label>
                    <input type="text" name="zone_name"
                           class="form-control" maxlength="50"
                           placeholder="Enter zone name" required>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-semibold">Login Username</label>
                    <input type="text" name="username"
                           class="form-control" maxlength="50"
                           autocomplete="off" required>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-semibold">Password</label>
                    <input type="password" name="password"
                           class="form-control" minlength="12"
                           autocomplete="new-password" required>
                </div>

                <div class="col-md-6">
                    <label class="form-label fw-semibold">Confirm Password</label>
                    <input type="password" name="confirm_password"
                           class="form-control" minlength="12"
                           autocomplete="new-password" required>
                </div>

                <div class="col-12">
                    <button class="btn btn-success px-4">
                        + Create Zone and Account
                    </button>
                </div>

            </form>

        </div>
    </div>

    <!-- EXISTING ZONES -->
    <div class="card management-card mb-4">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0">Registered Agriculture Zones</h5>
        </div>

        <div class="card-body">

            <div class="table-responsive">
                <table class="table table-bordered table-hover align-middle">

                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Zone Name</th>
                            <th>Username</th>
                            <th>Account Status</th>
                            <th>Last Login</th>
                            <th>Account Management</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$zones): ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted">
                                No zones registered.
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($zones as $index => $zone): ?>

                        <tr>
                            <td><?= $index + 1 ?></td>

                            <td class="fw-semibold">
                                <?= e($zone['zone_name']) ?>
                            </td>

                            <td>
                                <?= $zone['username']
                                    ? e($zone['username'])
                                    : '<span class="text-muted">Not created</span>' ?>
                            </td>

                            <td>
                                <?php if ($zone['user_id'] === null): ?>
                                    <span class="badge bg-warning text-dark">
                                        No Account
                                    </span>
                                <?php elseif ((int)$zone['is_active'] === 1): ?>
                                    <span class="badge bg-success">Active</span>
                                <?php else: ?>
                                    <span class="badge bg-danger">Inactive</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= $zone['last_login']
                                    ? e($zone['last_login'])
                                    : '<span class="text-muted">Never</span>' ?>
                            </td>

                            <td style="min-width:280px;">

                                <?php if ($zone['user_id'] === null): ?>

                                    <details>
                                        <summary class="btn btn-sm btn-outline-success">
                                            Create Login
                                        </summary>

                                        <form method="POST" class="mt-3 p-3 border rounded">

                                            <input type="hidden" name="csrf_token"
                                                   value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action"
                                                   value="create_account">
                                            <input type="hidden" name="zone_id"
                                                   value="<?= (int)$zone['zone_id'] ?>">

                                            <label class="form-label">Username</label>
                                            <input type="text" name="username"
                                                   class="form-control form-control-sm mb-2"
                                                   required maxlength="50">

                                            <label class="form-label">Password</label>
                                            <input type="password" name="password"
                                                   class="form-control form-control-sm mb-2"
                                                   required minlength="12">

                                            <label class="form-label">Confirm Password</label>
                                            <input type="password"
                                                   name="confirm_password"
                                                   class="form-control form-control-sm mb-2"
                                                   required minlength="12">

                                            <button class="btn btn-success btn-sm">
                                                Create Account
                                            </button>
                                        </form>
                                    </details>

                                <?php else: ?>

                                    <div class="d-flex flex-wrap gap-2 mb-2">

                                        <form method="POST">
                                            <input type="hidden" name="csrf_token"
                                                   value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action"
                                                   value="toggle_status">
                                            <input type="hidden" name="user_id"
                                                   value="<?= (int)$zone['user_id'] ?>">

                                            <button class="btn btn-sm btn-outline-<?= (int)$zone['is_active'] === 1 ? 'danger' : 'success' ?>">
                                                <?= (int)$zone['is_active'] === 1
                                                    ? 'Deactivate'
                                                    : 'Activate' ?>
                                            </button>
                                        </form>

                                        <button type="button"
                                                class="btn btn-sm btn-outline-primary"
                                                onclick="document.getElementById('reset-<?= (int)$zone['user_id'] ?>').open = !document.getElementById('reset-<?= (int)$zone['user_id'] ?>').open">
                                            Reset Password
                                        </button>

                                    </div>

                                    <details id="reset-<?= (int)$zone['user_id'] ?>">
                                        <summary class="text-primary small">
                                            Password reset form
                                        </summary>

                                        <form method="POST" class="mt-2 p-2 border rounded">

                                            <input type="hidden" name="csrf_token"
                                                   value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action"
                                                   value="reset_password">
                                            <input type="hidden" name="user_id"
                                                   value="<?= (int)$zone['user_id'] ?>">

                                            <input type="password" name="password"
                                                   class="form-control form-control-sm mb-2"
                                                   placeholder="New password"
                                                   required minlength="12">

                                            <input type="password"
                                                   name="confirm_password"
                                                   class="form-control form-control-sm mb-2"
                                                   placeholder="Confirm new password"
                                                   required minlength="12">

                                            <button class="btn btn-primary btn-sm">
                                                Update Password
                                            </button>
                                        </form>
                                    </details>

                                <?php endif; ?>

                            </td>
                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>
            </div>

        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
