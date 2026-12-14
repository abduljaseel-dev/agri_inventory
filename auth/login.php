<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// Redirect already logged-in users
if (!empty($_SESSION['user_id'])) {

    if ($_SESSION['role'] === 'admin') {
        header('Location: ../admin/dashboard.php');
    } elseif ($_SESSION['role'] === 'zone') {
        header('Location: ../zone/dashboard.php');
    } elseif ($_SESSION['role'] === 'sub_depo') {
        header('Location: ../sub_depo/dashboard.php');
    } else {
        logout_user();
        header('Location: login.php');
    }

    exit;
}

$error = '';
$success = isset($_GET['setup']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Please refresh and try again.';
    } else {

        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($username === '' || $password === '') {
            $error = 'Please enter your username and password.';
        } else {

            $stmt = $conn->prepare(
                "SELECT
                    u.id,
                    u.username,
                    u.password_hash,
                    u.role,
                    u.zone_id,
                    u.sub_depot_id,
                    u.is_active,
                    sd.id AS verified_sub_depot_id,
                    sd.zone_id AS sub_depot_zone_id
                 FROM users u
                 LEFT JOIN sub_depots sd
                    ON sd.id = u.sub_depot_id
                 WHERE u.username = ?
                 LIMIT 1"
            );

            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                $user &&
                (int)$user['is_active'] === 1 &&
                password_verify($password, $user['password_hash'])
            ) {

                // Zone accounts must have a valid Zone assignment.
                if (
                    $user['role'] === 'zone' &&
                    empty($user['zone_id'])
                ) {
                    $error = 'This account is not assigned to a zone.';
                }

                // Sub-depot accounts must have valid Sub-depot
                // and matching parent Zone assignments.
                elseif ($user['role'] === 'sub_depo') {

                    if (
                        empty($user['zone_id']) ||
                        empty($user['sub_depot_id']) ||
                        empty($user['verified_sub_depot_id']) ||
                        (int)$user['zone_id'] !==
                        (int)$user['sub_depot_zone_id']
                    ) {
                        $error = 'This Sub-depot account has an invalid Zone assignment. Please contact your Zone administrator.';
                    } else {
                        login_user($user);
                    }
                } else {
                    login_user($user);
                }

                // Continue only if login was successful.
                if ($error === '') {

                    $update = $conn->prepare(
                        "UPDATE users
                         SET last_login = NOW()
                         WHERE id = ?"
                    );

                    $update->execute([$user['id']]);

                    if ($user['role'] === 'admin') {
                        header('Location: ../admin/dashboard.php');
                    } elseif ($user['role'] === 'zone') {
                        header('Location: ../zone/dashboard.php');
                    } elseif ($user['role'] === 'sub_depo') {
                        header('Location: ../sub_depo/dashboard.php');
                    } else {
                        logout_user();
                        header('Location: login.php');
                    }

                    exit;
                }

            } else {
                $error = 'Invalid username or password.';
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Login | Agriculture Inventory</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        body {
            min-height: 100vh;
            background: linear-gradient(135deg, #e8f5e9, #f4f7f4);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .login-card {
            width: 100%;
            max-width: 420px;
            border: none;
            border-radius: 16px;
            box-shadow: 0 10px 35px rgba(0,0,0,.09);
        }

        .login-heading {
            color: #198754;
            font-weight: 700;
        }
    </style>
</head>

<body>

<div class="container px-3">

    <div class="card login-card mx-auto">
        <div class="card-body p-4 p-md-5">

            <div class="text-center mb-4">
                <div class="fs-1">🌱</div>
                <h3 class="login-heading">Agriculture Inventory</h3>
                <p class="text-muted mb-0">
                    Monthly Stock Reporting System
                </p>
            </div>

            <?php if ($success): ?>
                <div class="alert alert-success">
                    Administrator account created successfully.
                    Please log in.
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['expired'])): ?>
                <div class="alert alert-warning">
                    Your session expired. Please log in again.
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert alert-danger">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST">

                <input type="hidden" name="csrf_token"
                       value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">

                <div class="mb-3">
                    <label class="form-label fw-semibold">
                        Username
                    </label>

                    <input type="text"
                           name="username"
                           class="form-control form-control-lg"
                           autocomplete="username"
                           required>
                </div>

                <div class="mb-4">
                    <label class="form-label fw-semibold">
                        Password
                    </label>

                    <input type="password"
                           name="password"
                           class="form-control form-control-lg"
                           autocomplete="current-password"
                           required>
                </div>

                <button type="submit"
                        class="btn btn-success btn-lg w-100">
                    Sign In
                </button>

            </form>

            <hr>

            <p class="text-center text-muted small mb-0">
                Agriculture Department
                <br>
                Monthly Stock Management System
            </p>

        </div>
    </div>

</div>

</body>
</html>
