<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

$user = current_user();
  require_once __DIR__ . '/../expiry_service.php';
   try { expiryRunDailyReminders($conn); }
   catch (Throwable $e) { error_log('Expiry reminder error: ' . $e->getMessage()); }
   $expiryPendingCount = (int)$conn->query("SELECT COUNT(*) FROM stock_expiry_alerts WHERE status = 'pending' AND expiry_date <= CURDATE()")->fetchColumn();

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$currentMonth = (int)date('n');
$currentYear  = (int)date('Y');

try {
    // Basic system statistics
    $totalZones = (int)$conn->query(
        "SELECT COUNT(*) FROM zones"
    )->fetchColumn();

    $totalZoneAccounts = (int)$conn->query(
        "SELECT COUNT(*) FROM users WHERE role = 'zone'"
    )->fetchColumn();

    $activeZoneAccounts = (int)$conn->query(
        "SELECT COUNT(*) FROM users WHERE role = 'zone' AND is_active = 1"
    )->fetchColumn();

    $totalItems = (int)$conn->query(
        "SELECT COUNT(*) FROM items"
    )->fetchColumn();

    // Current month's submission statistics
    $stmt = $conn->prepare("
        SELECT
            SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END) AS submitted_count,
            SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_count
        FROM monthly_submissions
        WHERE year = ? AND month = ?
    ");

    $stmt->execute([$currentYear, $currentMonth]);
    $submissionStats = $stmt->fetch();

    $submittedCount = (int)($submissionStats['submitted_count'] ?? 0);
    $draftCount = (int)($submissionStats['draft_count'] ?? 0);
    $pendingCount = max(0, $totalZones - $submittedCount - $draftCount);
    $notificationCount = (int) $conn->query("
        SELECT COUNT(*)
        FROM admin_notifications
        WHERE is_read = 0
    ")->fetchColumn();
} catch (PDOException $ex) {
    error_log('Admin dashboard error: ' . $ex->getMessage());
    exit('Unable to load dashboard statistics. Please contact the administrator.');
}

$monthName = date('F Y');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | Agriculture Inventory</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        :root {
            --green-dark: #14532d;
            --green-main: #198754;
            --green-light: #eaf5ed;
            --page-bg: #f4f7f4;
        }

        body {
            background: var(--page-bg);
            font-family: Arial, sans-serif;
            color: #24352a;
        }

        .topbar {
            background: var(--green-dark);
            color: #fff;
            padding: 17px 0;
        }

        .brand-title {
            font-size: 21px;
            font-weight: 700;
            margin: 0;
        }

        .brand-subtitle {
            font-size: 12px;
            color: #d4ead9;
            margin-top: 3px;
        }

        .page-heading {
            font-weight: 700;
            color: var(--green-dark);
        }

        .stat-card {
            background: #fff;
            border: 1px solid #e2eae3;
            border-radius: 12px;
            padding: 22px;
            height: 100%;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .035);
        }

        .stat-label {
            color: #66756a;
            font-size: 13px;
            font-weight: 600;
        }

        .stat-number {
            font-size: 30px;
            font-weight: 700;
            color: var(--green-dark);
            margin-top: 8px;
        }

        .section-heading {
            color: var(--green-dark);
            font-weight: 700;
            font-size: 18px;
            margin-bottom: 15px;
        }

        .module-card {
            background: #fff;
            border: 1px solid #e0e9e1;
            border-radius: 12px;
            padding: 22px;
            height: 100%;
            transition: .2s ease;
        }

        .module-card:hover {
            border-color: #7dbb8d;
            box-shadow: 0 6px 18px rgba(20, 83, 45, .08);
            transform: translateY(-2px);
        }

        .module-icon {
            width: 44px;
            height: 44px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 10px;
            background: var(--green-light);
            color: var(--green-dark);
            font-size: 21px;
            margin-bottom: 14px;
        }

        .module-card h5 {
            font-size: 16px;
            font-weight: 700;
            color: #244b31;
        }

        .module-card p {
            color: #6b786e;
            font-size: 13px;
            min-height: 38px;
        }

        .module-link {
            color: var(--green-main);
            text-decoration: none;
            font-weight: 700;
            font-size: 13px;
        }

        .module-link:hover {
            color: var(--green-dark);
        }

        .status-card {
            background: #fff;
            border-radius: 12px;
            border: 1px solid #e2eae3;
            padding: 20px;
            height: 100%;
        }

        .status-number {
            font-size: 25px;
            font-weight: 700;
        }

        .footer {
            color: #7b887e;
            font-size: 12px;
            text-align: center;
            padding: 25px 0;
        }

        @media (max-width: 576px) {
            .brand-title {
                font-size: 17px;
            }
        }
    </style>
</head>

<body>

<header class="topbar">
    <div class="container d-flex justify-content-between align-items-center gap-3">
        <div>
            <h1 class="brand-title">AGRICULTURE INVENTORY MANAGEMENT</h1>
            <div class="brand-subtitle">Central Administration Portal</div>
        </div>

        <div class="text-end">
            <div class="small mb-1">
                Administrator: <strong><?= e($user['username'] ?? 'Admin') ?></strong>
            </div>

            <form method="POST" action="../auth/logout.php">
                <input type="hidden" name="csrf_token"
                       value="<?= e(csrf_token()) ?>">
                <button type="submit" class="btn btn-sm btn-outline-light">
                    Logout
                </button>
            </form>
        </div>
    </div>
</header>

<main class="container py-4">

    <div class="mb-4">
        <h2 class="page-heading mb-1">Admin Dashboard</h2>
        <p class="text-secondary mb-0">
            Central monitoring and management of zone-wise agriculture stock reports.
        </p>
    </div>

    <!-- System statistics -->
    <h5 class="section-heading">System Overview</h5>

    <div class="row g-3 mb-4">

        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-label">Total Zones</div>
                <div class="stat-number"><?= $totalZones ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-label">Zone Accounts</div>
                <div class="stat-number"><?= $totalZoneAccounts ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-label">Active Zone Accounts</div>
                <div class="stat-number"><?= $activeZoneAccounts ?></div>
            </div>
        </div>

        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="stat-label">Agriculture Items</div>
                <div class="stat-number"><?= $totalItems ?></div>
            </div>
        </div>

    </div>

    <!-- Current month status -->
    <h5 class="section-heading">
        Monthly Submission Status — <?= e($monthName) ?>
    </h5>

    <div class="row g-3 mb-5">

        <div class="col-md-4">
            <div class="status-card">
                <div class="text-secondary small fw-semibold">Submitted Reports</div>
                <div class="status-number text-success"><?= $submittedCount ?></div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="status-card">
                <div class="text-secondary small fw-semibold">Draft Reports</div>
                <div class="status-number text-warning"><?= $draftCount ?></div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="status-card">
                <div class="text-secondary small fw-semibold">Pending Reports</div>
                <div class="status-number text-danger"><?= $pendingCount ?></div>
            </div>
        </div>

    </div>

    <!-- Administration modules -->
    <h5 class="section-heading">Administration</h5>

    <div class="row g-3 mb-4">

        <div class="col-md-6 col-lg-3">
            <div class="module-card">
                <div class="module-icon">🏢</div>
                <h5>Zone Management</h5>
                <p>Create zones, manage zone accounts, activate or deactivate accounts, and reset passwords.</p>
                <a href="zones.php" class="module-link">Manage Zones →</a>
            </div>
        </div>

        <div class="col-md-6 col-lg-3">
            <div class="module-card">
                <div class="module-icon">📋</div>
                <h5>Submission Monitoring</h5>
                <p>Monitor submitted, draft, and pending monthly reports for every zone.</p>
                <a href="submissions.php" class="module-link">View Submissions →</a>
            </div>
        </div>

        <div class="col-md-6 col-lg-3">
            <div class="module-card">
                <div class="module-icon">📊</div>
                <h5>Consolidated Stock Report</h5>
                <p>View item-wise consolidated stock, receipts, issues, closing balances, and beneficiaries.</p>
                <a href="reports.php" class="module-link">View Consolidated Report →</a>
            </div>
        </div>

        <div class="col-md-6 col-lg-3">
            <div class="module-card">
                <div class="module-icon">⚖️</div>
                <h5>Zone-wise Comparison</h5>
                <p>Compare submitted stock and beneficiary figures across individual zones.</p>
                <a href="zone-comparison.php" class="module-link">Compare Zones →</a>
            </div>
        </div>
        <div class="col-md-6 col-lg-3">

    <div class="module-card">
        <div class="module-icon">🔓</div>
        <h5>Reopen Submission</h5>
        <p>Reopen submitted monthly reports when a zone needs to correct its records.</p>
        <a href="reopen-submission.php" class="module-link">
            Reopen Reports →
        </a>
    </div>
    
</div>
<div class="col-md-6 col-lg-3">
    <div class="module-card">
        <div class="module-icon">📜</div>
        <h5>Audit Log Monitoring</h5>
        <p>View user activities, report submissions, item creation, and administrative actions.</p>
        <a href="audit-logs.php" class="module-link">
            View Audit Logs →
        </a>
    </div>
</div>
<div class="col-md-6 col-lg-3">
    <div class="module-card">
        <div class="module-icon">💾</div>
        <h5>Database Backup</h5>
        <p>Download a complete SQL backup of the agriculture inventory database.</p>
        <a href="backup.php" class="module-link">
            Download Backup →
        </a>
    </div>
</div>
<div class="col-md-6 col-lg-3">
    <div class="module-card">
        <div class="module-icon">♻️</div>
        <h5>Database Restore</h5>
        <p>Manage restore points, upload verified backups, and recover database records.</p>
        <a href="restore.php" class="module-link">
            Open Restore Manager →
        </a>
    </div>
</div>
<div class="col-md-6 col-lg-3">
    <div class="module-card">
        <div class="module-icon">🔔</div>

        <h5>
            Admin Notifications
            <?php if ($notificationCount > 0): ?>
                <span class="badge bg-danger">
                    <?= $notificationCount ?>
                </span>
            <?php endif; ?>
        </h5>

        <p>
            View system alerts, backup reports,
            restoration activities and important updates.
        </p>

        <a href="notifications.php" class="module-link">
            View Notifications →
        </a>
    </div>
</div>
<div class="col-md-6 col-lg-3">
    <div class="module-card h-100">
        <div class="module-icon">⚠️</div>

        <h5>Stock Thresholds</h5>

        <p>
            Configure minimum stock levels separately
            for each zone and item.
        </p>

        <a href="stock-thresholds.php" class="module-link">
            Manage Thresholds →
        </a>
    </div>
</div>

<div class="col-md-6 col-lg-3">
    <div class="module-card h-100">
        <div class="module-icon">📉</div>
        <h5>Low Stock Monitoring</h5>
        <p>
            Monitor zone-wise stock levels and identify
            items falling below their minimum thresholds.
        </p>
        <a href="low-stock.php" class="module-link">
            Monitor Stock →
        </a>
    </div>
</div>
   <div class="col-md-6 col-lg-3">
     <div class="module-card">
       <div class="module-icon">⏰</div>
       <h5>Stock Expiry Monitoring
         <?php if ($expiryPendingCount > 0): ?>
           <span class="badge bg-danger"><?= $expiryPendingCount ?></span>
         <?php endif; ?>
       </h5>
       <p>Monitor expired stock quantities and zone-wise resolution status.</p>
       <a href="expiry-monitor.php" class="module-link">Monitor Expiry →</a>
     </div>
   </div>
    </div>

    <div class="footer">
        Agriculture Inventory Management System
        <br>
        Central Administration Portal
    </div>

</main>

</body>
</html>
