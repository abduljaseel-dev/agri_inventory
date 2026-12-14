<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Read filters
$zoneId = filter_input(INPUT_GET, 'zone_id', FILTER_VALIDATE_INT) ?: 0;
$action = trim($_GET['action'] ?? '');
$fromDate = trim($_GET['from'] ?? '');
$toDate = trim($_GET['to'] ?? '');

$validDate = static function (string $date): bool {
    if ($date === '') {
        return true;
    }

    $parsed = DateTime::createFromFormat('Y-m-d', $date);

    return $parsed && $parsed->format('Y-m-d') === $date;
};

$error = '';

if (!$validDate($fromDate) || !$validDate($toDate)) {
    $error = 'Please enter valid dates.';
    $fromDate = '';
    $toDate = '';
}

if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    $error = 'The starting date cannot be later than the ending date.';
    $fromDate = '';
    $toDate = '';
}

// Load zones for filter
$zones = $conn->query("
    SELECT id, name
    FROM zones
    ORDER BY name
")->fetchAll();

// Load available action types
$actions = $conn->query("
    SELECT DISTINCT action
    FROM submission_logs
    ORDER BY action
")->fetchAll(PDO::FETCH_COLUMN);

// Build filtered audit log query
$sql = "
    SELECT
        sl.id,
        sl.zone_id,
        sl.user_id,
        sl.submission_id,
        sl.action,
        sl.details,
        sl.created_at,
        z.name AS zone_name,
        u.username,
        ms.year,
        ms.month
    FROM submission_logs sl
    LEFT JOIN zones z ON z.id = sl.zone_id
    LEFT JOIN users u ON u.id = sl.user_id
    LEFT JOIN monthly_submissions ms ON ms.id = sl.submission_id
    WHERE 1 = 1
";

$params = [];

if ($zoneId > 0) {
    $sql .= " AND sl.zone_id = ?";
    $params[] = $zoneId;
}

if ($action !== '' && in_array($action, $actions, true)) {
    $sql .= " AND sl.action = ?";
    $params[] = $action;
}

if ($fromDate !== '') {
    $sql .= " AND sl.created_at >= ?";
    $params[] = $fromDate . ' 00:00:00';
}

if ($toDate !== '') {
    $sql .= " AND sl.created_at < DATE_ADD(?, INTERVAL 1 DAY)";
    $params[] = $toDate . ' 00:00:00';
}

$sql .= " ORDER BY sl.created_at DESC, sl.id DESC LIMIT 200";

$stmt = $conn->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

function formatAction(string $action): string
{
    return match ($action) {
        'ITEM_CREATED' => 'Item Created',
        'SAVE_MONTHLY_DRAFT' => 'Monthly Draft Saved',
        'SUBMIT_MONTHLY_REPORT' => 'Monthly Report Submitted',
        'ADMIN_REOPEN_SUBMISSION' => 'Admin Reopened Submission',
        default => ucwords(strtolower(str_replace('_', ' ', $action)))
    };
}

function actionBadge(string $action): string
{
    return match ($action) {
        'ITEM_CREATED' => 'primary',
        'SAVE_MONTHLY_DRAFT' => 'warning',
        'SUBMIT_MONTHLY_REPORT' => 'success',
        'ADMIN_REOPEN_SUBMISSION' => 'danger',
        default => 'secondary'
    };
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Audit Logs | Agriculture Inventory</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        body {
            background: #f4f7f4;
            font-family: Arial, sans-serif;
            color: #24352a;
        }

        .topbar {
            background: #14532d;
            color: white;
            padding: 17px 0;
        }

        .page-title {
            color: #14532d;
            font-weight: 700;
        }

        .content-card {
            background: white;
            border: 1px solid #e1e9e2;
            border-radius: 12px;
            padding: 22px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .035);
        }

        .table th {
            background: #edf5ee;
            color: #245434;
            font-size: 13px;
            white-space: nowrap;
        }

        .table td {
            font-size: 13px;
            vertical-align: middle;
        }

        .details-box {
            background: #f7f9f7;
            border: 1px solid #e2e9e3;
            border-radius: 7px;
            padding: 9px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            font-size: 12px;
            max-width: 350px;
        }

        .footer {
            text-align: center;
            color: #829087;
            font-size: 12px;
            padding: 25px 0;
        }
    </style>
</head>

<body>

<header class="topbar">
    <div class="container d-flex justify-content-between align-items-center">
        <div>
            <strong>AGRICULTURE INVENTORY MANAGEMENT</strong>
            <div class="small text-white-50">Audit and Activity Monitoring</div>
        </div>

        <a href="dashboard.php" class="btn btn-sm btn-outline-light">
            Back to Dashboard
        </a>
    </div>
</header>

<main class="container py-4">

    <div class="mb-4">
        <h2 class="page-title">Audit Log Monitoring</h2>
        <p class="text-secondary mb-0">
            Review recorded activities performed by administrators and zone users.
        </p>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="content-card mb-4">

        <h5 class="fw-bold mb-3">Filter Activity</h5>

        <form method="GET" action="audit-logs.php">

            <div class="row g-3">

                <div class="col-md-3">
                    <label class="form-label">Zone</label>

                    <select name="zone_id" class="form-select">
                        <option value="0">All Zones</option>

                        <?php foreach ($zones as $zone): ?>
                            <option value="<?= (int)$zone['id'] ?>"
                                <?= $zoneId === (int)$zone['id'] ? 'selected' : '' ?>>
                                <?= e($zone['name']) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label">Activity</label>

                    <select name="action" class="form-select">
                        <option value="">All Activities</option>

                        <?php foreach ($actions as $availableAction): ?>
                            <option value="<?= e($availableAction) ?>"
                                <?= $action === $availableAction ? 'selected' : '' ?>>
                                <?= e(formatAction($availableAction)) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label">From Date</label>
                    <input type="date"
                           name="from"
                           class="form-control"
                           value="<?= e($fromDate) ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label">To Date</label>
                    <input type="date"
                           name="to"
                           class="form-control"
                           value="<?= e($toDate) ?>">
                </div>

                <div class="col-md-2 d-flex align-items-end gap-2">
                    <button type="submit" class="btn btn-success">
                        Filter
                    </button>

                    <a href="audit-logs.php" class="btn btn-outline-secondary">
                        Reset
                    </a>
                </div>

            </div>

        </form>

    </div>

    <div class="content-card">

        <div class="d-flex justify-content-between align-items-center mb-3">
            <h5 class="fw-bold mb-0">Activity History</h5>
            <span class="badge text-bg-secondary">
                <?= count($logs) ?> records shown
            </span>
        </div>

        <div class="alert alert-info small">
            The page displays a maximum of 200 matching records, newest first.
            Older records remain stored in the database.
        </div>

        <?php if (empty($logs)): ?>

            <div class="alert alert-warning mb-0">
                No audit records found for the selected filters.
            </div>

        <?php else: ?>

            <div class="table-responsive">

                <table class="table table-bordered table-hover">

                    <thead>
                        <tr>
                            <th>Log ID</th>
                            <th>Date & Time</th>
                            <th>Zone</th>
                            <th>User</th>
                            <th>Activity</th>
                            <th>Reporting Month</th>
                            <th>Details / Reason</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($logs as $log): ?>

                        <?php
                        $details = $log['details'] ?? '';

                        if ($details !== '') {
                            $decoded = json_decode($details, true);

                            if (json_last_error() === JSON_ERROR_NONE) {
                                $details = json_encode(
                                    $decoded,
                                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                                );
                            }
                        }
                        ?>

                        <tr>
                            <td><?= (int)$log['id'] ?></td>

                            <td>
                                <?= e($log['created_at']) ?>
                            </td>

                            <td>
                                <?= e($log['zone_name'] ?? 'System') ?>
                            </td>

                            <td>
                                <?= e($log['username'] ?? 'System / Deleted User') ?>
                            </td>

                            <td>
                                <span class="badge text-bg-<?= e(actionBadge($log['action'])) ?>">
                                    <?= e(formatAction($log['action'])) ?>
                                </span>
                            </td>

                            <td>
                                <?php if ($log['year'] && $log['month']): ?>
                                    <?= e(date(
                                        'F Y',
                                        strtotime($log['year'] . '-' . $log['month'] . '-01')
                                    )) ?>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>

                            <td>
                                <div class="details-box">
                                    <?= $details !== '' ? e($details) : 'No additional details recorded.' ?>
                                </div>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </div>

    <div class="footer">
        Agriculture Inventory Management System
    </div>

</main>

</body>
</html>
