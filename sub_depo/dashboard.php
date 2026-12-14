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

// Load Sub-depot and parent Zone details
$stmt = $conn->prepare("
    SELECT
        sd.name AS sub_depot_name,
        z.name AS zone_name,
        u.username,
        u.is_active
    FROM sub_depots sd
    INNER JOIN zones z
        ON z.id = sd.zone_id
    INNER JOIN users u
        ON u.sub_depot_id = sd.id
    WHERE sd.id = ?
      AND sd.zone_id = ?
      AND u.id = ?
      AND u.role = 'sub_depo'
    LIMIT 1
");

$stmt->execute([
    $subDepotId,
    $zoneId,
    $userId
]);

$account = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$account || (int)$account['is_active'] !== 1) {
    http_response_code(403);
    exit('Your Sub-depot account is inactive or unavailable.');
}

function h($value): string
{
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

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Sub-depot Dashboard | Agriculture Inventory</title>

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
            padding: 18px 0;
        }

        .brand {
            font-size: 21px;
            font-weight: 700;
        }

        .page-title {
            font-weight: 700;
            color: #14532d;
        }

        .dashboard-card {
            background: white;
            border: 1px solid #e1ebe2;
            border-radius: 12px;
            padding: 22px;
            height: 100%;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .04);
        }

        .action-card {
            display: block;
            text-decoration: none;
            color: inherit;
            transition: .2s ease;
        }

        .action-card:hover {
            transform: translateY(-3px);
            border-color: #198754;
            box-shadow: 0 7px 18px rgba(0, 0, 0, .08);
        }

        .action-icon {
            width: 46px;
            height: 46px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #e8f5eb;
            color: #198754;
            border-radius: 10px;
            font-size: 22px;
            margin-bottom: 15px;
        }

        .btn-logout {
            border: 1px solid rgba(255,255,255,.6);
            color: white;
        }

        .btn-logout:hover {
            background: white;
            color: #14532d;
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
                Sub-depot Portal
            </small>
        </div>

        <form method="POST" action="../auth/logout.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= h(csrf_token()) ?>"
            >

            <button
                type="submit"
                class="btn btn-sm btn-logout"
            >
                Logout
            </button>

        </form>

    </div>
</header>

<main class="container py-4">

    <div class="mb-4">

        <h3 class="page-title mb-1">
            Welcome, <?= h($account['sub_depot_name']) ?>
        </h3>

        <div class="text-muted">
            <?= h($account['zone_name']) ?> Zone
        </div>

    </div>

    <!-- ACCOUNT INFORMATION -->

    <div class="dashboard-card mb-4">

        <h5 class="mb-3">
            Account Information
        </h5>

        <div class="row g-3">

            <div class="col-md-4">
                <div class="text-muted small">Sub-depot Name</div>
                <strong><?= h($account['sub_depot_name']) ?></strong>
            </div>

            <div class="col-md-4">
                <div class="text-muted small">Username</div>
                <strong><?= h($account['username']) ?></strong>
            </div>

            <div class="col-md-4">
                <div class="text-muted small">Account Status</div>
                <span class="badge bg-success">Active</span>
            </div>

        </div>

    </div>

    <!-- OPERATIONS -->

    <h5 class="mb-3" style="color:#14532d;font-weight:700;">
        Sub-depot Operations
    </h5>

    <div class="row g-3">


<div class="col-md-4">
    <a href="monthly-entry.php" class="dashboard-card action-card">

        <div class="action-icon">📝</div>

        <h5>Monthly Stock Entry</h5>

        <p class="text-muted small mb-0">
            Prepare and submit your monthly stock return
            to your Zone.
        </p>

    </a>
</div>


        <div class="col-md-4">

          <a href="my-submissions.php" class="dashboard-card action-card">

                <div class="action-icon">📊</div>

                <h5>My Submissions</h5>

                <p class="text-muted small mb-0">
                    View your previous monthly returns and
                    submission status.
                </p>
          
            </a>
        </div>
<div class="col-md-4">
            <a href="expiry-alerts.php" class="dashboard-card action-card">

                <div class="action-icon">⏰</div>

                <h5>
                    Stock Expiry Alerts

                </h5>

                <p class="text-muted small mb-0">
                    Review expired stock and record the action taken.
                </p>

            </a>
        </div>
        <div class="col-md-4">

            <a
                href="change-password.php"
                class="dashboard-card action-card"
            >

                <div class="action-icon">🔐</div>

                <h5>Change Password</h5>

                <p class="text-muted small mb-0">
                    Change your account password whenever required.
                </p>

            </a>

        </div>

    </div>

    <div class="text-center text-muted small mt-4">
        Agriculture Inventory Management System
    </div>

</main>

</body>
</html>
