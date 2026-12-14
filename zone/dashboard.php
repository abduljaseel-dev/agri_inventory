<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('zone');

// Get the logged-in user's details
$user = current_user();
$zoneId = (int)$user['zone_id'];

// Load expiry reminder service
require_once __DIR__ . '/../expiry_service.php';

try {
    expiryRunDailyReminders($conn);
} catch (Throwable $e) {
    error_log('Expiry reminder error: ' . $e->getMessage());
}

// Count pending expiry alerts for this zone
$expiryPendingStmt = $conn->prepare("
    SELECT COUNT(*)
    FROM stock_expiry_alerts
    WHERE zone_id = ?
      AND status = 'pending'
      AND expiry_date <= CURDATE()
");

$expiryPendingStmt->execute([$zoneId]);
$expiryPendingCount = (int)$expiryPendingStmt->fetchColumn();

// Count Sub-depots belonging to this zone
$subDepotStmt = $conn->prepare("
    SELECT COUNT(*)
    FROM sub_depots
    WHERE zone_id = ?
");

$subDepotStmt->execute([$zoneId]);
$subDepotCount = (int)$subDepotStmt->fetchColumn();

$currentMonth = (int)date('n');
$currentYear = (int)date('Y');
$monthName = date('F');

// Load Zone details
$zoneStmt = $conn->prepare("
    SELECT name
    FROM zones
    WHERE id = ?
");
$zoneStmt->execute([$zoneId]);
$zone = $zoneStmt->fetch();

if (!$zone) {
    exit('Zone information not found.');
}

// Current monthly submission status
$submissionStmt = $conn->prepare("
    SELECT status, submitted_at
    FROM monthly_submissions
    WHERE zone_id = ?
      AND year = ?
      AND month = ?
    LIMIT 1
");

$submissionStmt->execute([
    $zoneId,
    $currentYear,
    $currentMonth
]);

$submission = $submissionStmt->fetch();

$status = $submission['status'] ?? 'not_started';

// Current month stock summary
$stockStmt = $conn->prepare("
    SELECT
        COUNT(*) AS item_count,
        COALESCE(SUM(opening_balance), 0) AS opening_total,
        COALESCE(SUM(additions), 0) AS receipt_total,
        COALESCE(SUM(deductions), 0) AS issued_total,
        COALESCE(SUM(closing_balance), 0) AS closing_total,
        COALESCE(SUM(beneficiaries), 0) AS beneficiary_total
    FROM zone_monthly_stock
    WHERE zone_id = ?
      AND year = ?
      AND month = ?
");

$stockStmt->execute([
    $zoneId,
    $currentYear,
    $currentMonth
]);

$summary = $stockStmt->fetch();

// Count pending reopening requests
$reopenRequestStmt = $conn->prepare("
    SELECT COUNT(*)
    FROM submission_reopen_requests
    WHERE zone_id = ?
      AND status = 'pending'
");

$reopenRequestStmt->execute([$zoneId]);
$pendingReopenCount = (int)$reopenRequestStmt->fetchColumn();

function h($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

$statusLabels = [
    'submitted'   => ['Submitted', 'success'],
    'draft'       => ['Draft', 'warning'],
    'not_started' => ['Not Started', 'secondary'],
];

[$statusText, $statusClass] =
    $statusLabels[$status] ?? ['Unknown', 'secondary'];
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Zone Dashboard | Agriculture Inventory</title>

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

        .dashboard-card h6 {
            color: #647568;
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        .dashboard-card .number {
            font-size: 27px;
            font-weight: 700;
            color: #14532d;
            margin-top: 8px;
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

        .section-heading {
            font-weight: 700;
            color: #14532d;
            margin-bottom: 16px;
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
                Zone Management Portal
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
            Welcome, <?= h($zone['name']) ?>
        </h3>

        <div class="text-muted">
            Reporting period:
            <?= h($monthName) ?> <?= $currentYear ?>
        </div>

    </div>

    <!-- MONTHLY REPORT STATUS -->

    <div class="dashboard-card mb-4">

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">

            <div>
                <h5 class="mb-1">
                    Monthly Report Status
                </h5>

                <div class="text-muted small">
                    Your report for
                    <?= h($monthName) ?> <?= $currentYear ?>
                </div>
            </div>

            <span class="badge text-bg-<?= h($statusClass) ?> fs-6">
                <?= h($statusText) ?>
            </span>

        </div>

        <?php if (
            $status === 'submitted' &&
            !empty($submission['submitted_at'])
        ): ?>

            <div class="small text-success mt-3">
                Submitted on:
                <?= h(date(
                    'd M Y, h:i A',
                    strtotime($submission['submitted_at'])
                )) ?>
            </div>

        <?php elseif ($status === 'draft'): ?>

            <div class="small text-warning mt-3">
                Your monthly report is saved as a draft and has not yet been submitted.
            </div>

        <?php else: ?>

            <div class="small text-muted mt-3">
                You have not started this month's report yet.
            </div>

        <?php endif; ?>

    </div>

    <!-- ZONE OPERATIONS -->

    <h5 class="section-heading">
        Zone Operations
    </h5>

    <div class="row g-3 mb-4">

        <div class="col-md-4">
            <a href="items.php" class="dashboard-card action-card">

                <div class="action-icon">📦</div>

                <h5>Item Catalogue</h5>

                <p class="text-muted small mb-0">
                    View the shared agriculture item catalogue and add new items.
                </p>

            </a>
        </div>

        <!-- NEW: SUB-DEPOT MANAGEMENT -->

        <div class="col-md-4">
            <a href="manage-sub-depots.php" class="dashboard-card action-card">

                <div class="action-icon">🏬</div>

                <h5>
                    Sub-depot Management

                    <span class="badge bg-success">
                        <?= $subDepotCount ?>
                    </span>
                </h5>

                <p class="text-muted small mb-0">
                    Create Sub-depots, manage their login accounts,
                    activate or deactivate accounts, and reset passwords.
                </p>

            </a>
        </div>
<!-- SUB-DEPOT MONTHLY SUBMISSIONS -->

<div class="col-md-4">
    <a href="sub-depot-submissions.php" class="dashboard-card action-card">

        <div class="action-icon">📋</div>

        <h5>Sub-depot Submissions</h5>

        <p class="text-muted small mb-0">
            Monitor monthly returns from all Sub-depots,
            check pending submissions, and review submitted reports.
        </p>

    </a>
</div>
        <div class="col-md-4">
            <a href="monthly-entry.php" class="dashboard-card action-card">

                <div class="action-icon">📝</div>

                <h5>Monthly Stock Entry</h5>

                <p class="text-muted small mb-0">
                    Enter monthly receipts, issues, rates and beneficiary details.
                </p>

            </a>
        </div>

        <div class="col-md-4">
            <a href="my-submissions.php" class="dashboard-card action-card">

                <div class="action-icon">📊</div>

                <h5>My Submissions</h5>

                <p class="text-muted small mb-0">
                    View previous monthly reports and print submitted reports.
                </p>

            </a>
        </div>

        <div class="col-md-4">
            <a href="expiry-alerts.php" class="dashboard-card action-card">

                <div class="action-icon">⏰</div>

                <h5>
                    Stock Expiry Alerts

                    <?php if ($expiryPendingCount > 0): ?>
                        <span class="badge bg-danger">
                            <?= $expiryPendingCount ?>
                        </span>
                    <?php endif; ?>
                </h5>

                <p class="text-muted small mb-0">
                    Review expired stock and record the action taken.
                </p>

            </a>
        </div>

        <div class="col-md-4">
            <a href="request-reopen.php" class="dashboard-card action-card">

                <div class="action-icon">🔓</div>

                <h5>
                    Request Report Reopening

                    <?php if ($pendingReopenCount > 0): ?>
                        <span class="badge bg-warning text-dark">
                            <?= $pendingReopenCount ?>
                        </span>
                    <?php endif; ?>
                </h5>

                <p class="text-muted small mb-0">
                    Request Admin to reopen a submitted report
                    if you need to correct an entry. Track your request status.
                </p>

            </a>
        </div>

    </div>

    <!-- CURRENT MONTH SUMMARY -->

    <h5 class="section-heading">
        Current Month Summary
    </h5>

    <div class="row g-3">

        <div class="col-6 col-md-4">
            <div class="dashboard-card">

                <h6>Items Reported</h6>

                <div class="number">
                    <?= number_format((int)$summary['item_count']) ?>
                </div>

            </div>
        </div>

        <div class="col-6 col-md-4">
            <div class="dashboard-card">

                <h6>Opening Balance</h6>

                <div class="number">
                    <?= number_format((float)$summary['opening_total'], 2) ?>
                </div>

            </div>
        </div>

        <div class="col-6 col-md-4">
            <div class="dashboard-card">

                <h6>Receipts This Month</h6>

                <div class="number">
                    <?= number_format((float)$summary['receipt_total'], 2) ?>
                </div>

            </div>
        </div>

        <div class="col-6 col-md-4">
            <div class="dashboard-card">

                <h6>Issued This Month</h6>

                <div class="number">
                    <?= number_format((float)$summary['issued_total'], 2) ?>
                </div>

            </div>
        </div>

        <div class="col-6 col-md-4">
            <div class="dashboard-card">

                <h6>Closing Balance</h6>

                <div class="number">
                    <?= number_format((float)$summary['closing_total'], 2) ?>
                </div>

            </div>
        </div>

        <div class="col-6 col-md-4">
            <div class="dashboard-card">

                <h6>Beneficiaries This Month</h6>

                <div class="number">
                    <?= number_format((int)$summary['beneficiary_total']) ?>
                </div>

            </div>
        </div>

    </div>

    <div class="text-center text-muted small mt-4">
        Agriculture Inventory Management System
    </div>

</main>

</body>
</html>
