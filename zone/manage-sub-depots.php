<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('zone');

$user = current_user();

$zoneId = (int)$user['zone_id'];
$zoneUserId = (int)$user['id'];

if ($zoneId <= 0 || $zoneUserId <= 0) {
    exit('Invalid Zone account.');
}

$message = '';
$error = '';

/**
 * Escape output safely.
 */
function h($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

/**
 * Generate a unique username from the Sub-depot name.
 *
 * Example:
 * Chatham -> chatham_subdepo
 * Chatham (duplicate) -> chatham_subdepo_2
 */
function generateSubDepotUsername(PDO $conn, string $name): string
{
    $base = strtolower(trim($name));

    $base = preg_replace('/[^a-z0-9]+/', '_', $base);
    $base = trim((string)$base, '_');

    if ($base === '') {
        $base = 'subdepot';
    }

    $base .= '_subdepo';

    $username = $base;
    $counter = 2;

    $checkStmt = $conn->prepare("
        SELECT id
        FROM users
        WHERE username = ?
        LIMIT 1
    ");

    while (true) {
        $checkStmt->execute([$username]);

        if (!$checkStmt->fetchColumn()) {
            return $username;
        }

        $suffix = '_' . $counter;
        $username = substr($base, 0, 100 - strlen($suffix)) . $suffix;

        $counter++;
    }
}

/**
 * Process submitted actions.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {

        $error = 'Invalid or expired security token. Please refresh the page and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        try {

            /*
             * CREATE SUB-DEPOT
             */
            if ($action === 'create') {

                $name = trim((string)($_POST['name'] ?? ''));
                $password = (string)($_POST['password'] ?? '');
                $confirmPassword = (string)($_POST['confirm_password'] ?? '');

                if ($name === '') {
                    throw new RuntimeException('Please enter the Sub-depot name.');
                }

                if (strlen($name) > 100) {
                    throw new RuntimeException('Sub-depot name cannot exceed 100 characters.');
                }

                if (strlen($password) < 12) {
                    throw new RuntimeException('Password must contain at least 12 characters.');
                }

                if ($password !== $confirmPassword) {
                    throw new RuntimeException('Passwords do not match.');
                }

                $conn->beginTransaction();

                // Generate a unique username
                $username = generateSubDepotUsername($conn, $name);

                // Create the Sub-depot record under this Zone
                $insertDepotStmt = $conn->prepare("
                    INSERT INTO sub_depots (
                        zone_id,
                        name,
                        created_by
                    ) VALUES (?, ?, ?)
                ");

                $insertDepotStmt->execute([
                    $zoneId,
                    $name,
                    $zoneUserId
                ]);

                $subDepotId = (int)$conn->lastInsertId();

                // Create the Sub-depot login account
                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $insertUserStmt = $conn->prepare("
                    INSERT INTO users (
                        username,
                        password_hash,
                        role,
                        zone_id,
                        sub_depot_id,
                        is_active
                    ) VALUES (?, ?, 'sub_depo', ?, ?, 1)
                ");

                $insertUserStmt->execute([
                    $username,
                    $passwordHash,
                    $zoneId,
                    $subDepotId
                ]);

                $conn->commit();

                header('Location: manage-sub-depots.php?status=created');
                exit;
            }

            /*
             * ACTIVATE / DEACTIVATE ACCOUNT
             */
            elseif ($action === 'toggle_status') {

                $subDepotId = (int)($_POST['sub_depot_id'] ?? 0);
                $newStatus = (int)($_POST['new_status'] ?? -1);

                if ($subDepotId <= 0 || !in_array($newStatus, [0, 1], true)) {
                    throw new RuntimeException('Invalid account details.');
                }

                $conn->beginTransaction();

                // Verify that this Sub-depot belongs to the logged-in Zone
                $accountStmt = $conn->prepare("
                    SELECT
                        u.id,
                        u.is_active
                    FROM sub_depots sd
                    INNER JOIN users u
                        ON u.sub_depot_id = sd.id
                    WHERE sd.id = ?
                      AND sd.zone_id = ?
                      AND u.zone_id = ?
                      AND u.role = 'sub_depo'
                    LIMIT 1
                    FOR UPDATE
                ");

                $accountStmt->execute([
                    $subDepotId,
                    $zoneId,
                    $zoneId
                ]);

                $account = $accountStmt->fetch(PDO::FETCH_ASSOC);

                if (!$account) {
                    throw new RuntimeException('Sub-depot account not found or access denied.');
                }

                $updateStatusStmt = $conn->prepare("
                    UPDATE users
                    SET is_active = ?
                    WHERE id = ?
                      AND role = 'sub_depo'
                      AND zone_id = ?
                ");

                $updateStatusStmt->execute([
                    $newStatus,
                    (int)$account['id'],
                    $zoneId
                ]);

                $conn->commit();

                header('Location: manage-sub-depots.php?status=updated');
                exit;
            }

            /*
             * RESET SUB-DEPOT PASSWORD
             */
            elseif ($action === 'reset_password') {

                $subDepotId = (int)($_POST['sub_depot_id'] ?? 0);
                $password = (string)($_POST['password'] ?? '');
                $confirmPassword = (string)($_POST['confirm_password'] ?? '');

                if ($subDepotId <= 0) {
                    throw new RuntimeException('Invalid Sub-depot account.');
                }

                if (strlen($password) < 12) {
                    throw new RuntimeException('Password must contain at least 12 characters.');
                }

                if ($password !== $confirmPassword) {
                    throw new RuntimeException('Passwords do not match.');
                }

                // Verify ownership before resetting the password
                $accountStmt = $conn->prepare("
                    SELECT u.id
                    FROM sub_depots sd
                    INNER JOIN users u
                        ON u.sub_depot_id = sd.id
                    WHERE sd.id = ?
                      AND sd.zone_id = ?
                      AND u.zone_id = ?
                      AND u.role = 'sub_depo'
                    LIMIT 1
                ");

                $accountStmt->execute([
                    $subDepotId,
                    $zoneId,
                    $zoneId
                ]);

                $account = $accountStmt->fetch(PDO::FETCH_ASSOC);

                if (!$account) {
                    throw new RuntimeException('Sub-depot account not found or access denied.');
                }

                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $updatePasswordStmt = $conn->prepare("
                    UPDATE users
                    SET password_hash = ?
                    WHERE id = ?
                      AND role = 'sub_depo'
                      AND zone_id = ?
                ");

                $updatePasswordStmt->execute([
                    $passwordHash,
                    (int)$account['id'],
                    $zoneId
                ]);

                header('Location: manage-sub-depots.php?status=password_reset');
                exit;
            }

            else {
                throw new RuntimeException('Invalid action.');
            }

        } catch (Throwable $e) {

            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            error_log('Sub-depot management error: ' . $e->getMessage());

            if ($e instanceof RuntimeException) {
                $error = $e->getMessage();
            } elseif ($e instanceof PDOException && $e->getCode() === '23000') {
                $error = 'A Sub-depot with this name already exists in your Zone.';
            } else {
                $error = 'Something went wrong. Please try again.';
            }
        }
    }
}

/*
 * Display success messages after redirect.
 */
$status = $_GET['status'] ?? '';

if ($status === 'created') {
    $message = 'Sub-depot account created successfully.';
} elseif ($status === 'updated') {
    $message = 'Sub-depot account status updated successfully.';
} elseif ($status === 'password_reset') {
    $message = 'Sub-depot password reset successfully.';
}

/*
 * Load all Sub-depots belonging to this Zone.
 */
$listStmt = $conn->prepare("
    SELECT
        sd.id,
        sd.name,
        sd.created_at,
        u.username,
        u.is_active
    FROM sub_depots sd
    INNER JOIN users u
        ON u.sub_depot_id = sd.id
    WHERE sd.zone_id = ?
      AND u.zone_id = ?
      AND u.role = 'sub_depo'
    ORDER BY sd.name ASC
");

$listStmt->execute([
    $zoneId,
    $zoneId
]);

$subDepots = $listStmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Sub-depot Management | Agriculture Inventory</title>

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

        .page-title {
            color: #14532d;
            font-weight: 700;
        }

        .content-card {
            background: white;
            border: 1px solid #e1ebe2;
            border-radius: 12px;
            padding: 24px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .04);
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

        .table th {
            background: #edf5ee;
            color: #14532d;
            white-space: nowrap;
        }

        .btn-logout {
            border: 1px solid rgba(255,255,255,.6);
            color: white;
        }

        .btn-logout:hover {
            background: white;
            color: #14532d;
        }

        .account-actions {
            min-width: 180px;
        }
    </style>

</head>

<body>

<header class="topbar">

    <div class="container d-flex justify-content-between align-items-center flex-wrap gap-3">

        <div>
            <div class="brand">
                AGRICULTURE INVENTORY MANAGEMENT
            </div>

            <small class="opacity-75">
                Sub-depot Management
            </small>
        </div>

        <a href="dashboard.php" class="btn btn-sm btn-logout">
            Back to Dashboard
        </a>

    </div>

</header>

<main class="container py-4">

    <div class="mb-4">

        <h3 class="page-title mb-1">
            Sub-depot Management
        </h3>

        <p class="text-muted mb-0">
            Create and manage Sub-depot accounts under your Zone.
        </p>

    </div>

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

    <!-- CREATE SUB-DEPOT -->

    <div class="content-card mb-4">

        <h5 class="mb-3">
            Create New Sub-depot
        </h5>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= h(csrf_token()) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="create"
            >

            <div class="row g-3">

                <div class="col-md-6">

                    <label class="form-label">
                        Sub-depot Name
                    </label>

                    <input
                        type="text"
                        name="name"
                        class="form-control"
                        maxlength="100"
                        placeholder="Example: Chatham"
                        required
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Initial Password
                    </label>

                    <input
                        type="password"
                        name="password"
                        class="form-control"
                        minlength="12"
                        autocomplete="new-password"
                        placeholder="Minimum 12 characters"
                        required
                    >

                </div>

                <div class="col-md-6">

                    <label class="form-label">
                        Confirm Password
                    </label>

                    <input
                        type="password"
                        name="confirm_password"
                        class="form-control"
                        minlength="12"
                        autocomplete="new-password"
                        placeholder="Enter the password again"
                        required
                    >

                </div>

                <div class="col-12">

                    <div class="small text-muted mb-3">
                        The system will automatically generate a unique username
                        using the Sub-depot name. The Zone sets the initial password.
                        The Sub-depot user can change it later.
                    </div>

                    <button
                        type="submit"
                        class="btn btn-green"
                    >
                        Create Sub-depot Account
                    </button>

                </div>

            </div>

        </form>

    </div>

    <!-- SUB-DEPOT LIST -->

    <div class="content-card">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

            <h5 class="mb-0">
                Your Sub-depots
            </h5>

            <span class="badge bg-success fs-6">
                <?= count($subDepots) ?> Total
            </span>

        </div>

        <?php if (empty($subDepots)): ?>

            <div class="text-center py-5">

                <div class="fs-1 mb-2">🏬</div>

                <h6>No Sub-depots created yet.</h6>

                <p class="text-muted small mb-0">
                    Use the form above to create your first Sub-depot.
                </p>

            </div>

        <?php else: ?>

            <div class="table-responsive">

                <table class="table table-bordered table-hover align-middle">

                    <thead>

                        <tr>
                            <th>#</th>
                            <th>Sub-depot Name</th>
                            <th>Username</th>
                            <th>Status</th>
                            <th>Created</th>
                            <th>Account Actions</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($subDepots as $index => $depot): ?>

                            <tr>

                                <td>
                                    <?= $index + 1 ?>
                                </td>

                                <td>
                                    <strong><?= h($depot['name']) ?></strong>
                                </td>

                                <td>
                                    <code><?= h($depot['username']) ?></code>
                                </td>

                                <td>

                                    <?php if ((int)$depot['is_active'] === 1): ?>

                                        <span class="badge bg-success">
                                            Active
                                        </span>

                                    <?php else: ?>

                                        <span class="badge bg-secondary">
                                            Inactive
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= h(date(
                                        'd M Y',
                                        strtotime($depot['created_at'])
                                    )) ?>
                                </td>

                                <td class="account-actions">

                                    <!-- ACTIVATE / DEACTIVATE -->

                                    <form
                                        method="POST"
                                        class="mb-2"
                                        onsubmit="return confirm('Are you sure you want to change this account status?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= h(csrf_token()) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="toggle_status"
                                        >

                                        <input
                                            type="hidden"
                                            name="sub_depot_id"
                                            value="<?= (int)$depot['id'] ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="new_status"
                                            value="<?= (int)$depot['is_active'] === 1 ? 0 : 1 ?>"
                                        >

                                        <?php if ((int)$depot['is_active'] === 1): ?>

                                            <button
                                                type="submit"
                                                class="btn btn-sm btn-outline-danger w-100"
                                            >
                                                Deactivate
                                            </button>

                                        <?php else: ?>

                                            <button
                                                type="submit"
                                                class="btn btn-sm btn-outline-success w-100"
                                            >
                                                Activate
                                            </button>

                                        <?php endif; ?>

                                    </form>

                                    <!-- RESET PASSWORD -->

                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-primary w-100"
                                        data-bs-toggle="collapse"
                                        data-bs-target="#reset-<?= (int)$depot['id'] ?>"
                                    >
                                        Reset Password
                                    </button>

                                    <div
                                        class="collapse mt-2"
                                        id="reset-<?= (int)$depot['id'] ?>"
                                    >

                                        <form method="POST">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= h(csrf_token()) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="reset_password"
                                            >

                                            <input
                                                type="hidden"
                                                name="sub_depot_id"
                                                value="<?= (int)$depot['id'] ?>"
                                            >

                                            <input
                                                type="password"
                                                name="password"
                                                class="form-control form-control-sm mb-2"
                                                minlength="12"
                                                autocomplete="new-password"
                                                placeholder="New password"
                                                required
                                            >

                                            <input
                                                type="password"
                                                name="confirm_password"
                                                class="form-control form-control-sm mb-2"
                                                minlength="12"
                                                autocomplete="new-password"
                                                placeholder="Confirm password"
                                                required
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-sm btn-primary w-100"
                                            >
                                                Save New Password
                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </div>

    <div class="text-center text-muted small mt-4">
        Agriculture Inventory Management System
    </div>

</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
