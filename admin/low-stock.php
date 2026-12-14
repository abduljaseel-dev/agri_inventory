<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

require_role('admin');

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Selected reporting period
$currentYear = (int)date('Y');
$currentMonth = (int)date('n');

$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);
$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT);
$zoneId = filter_input(INPUT_GET, 'zone_id', FILTER_VALIDATE_INT);
$itemId = filter_input(INPUT_GET, 'item_id', FILTER_VALIDATE_INT);

$year = ($year && $year >= 2000 && $year <= 2100) ? $year : $currentYear;
$month = ($month && $month >= 1 && $month <= 12) ? $month : $currentMonth;
$zoneId = ($zoneId && $zoneId > 0) ? $zoneId : 0;
$itemId = ($itemId && $itemId > 0) ? $itemId : 0;

$zones = [];
$items = [];
$records = [];
$error = '';

try {
    // Load filter options
    $zones = $conn->query("
        SELECT id, name
        FROM zones
        ORDER BY name
    ")->fetchAll(PDO::FETCH_ASSOC);

    $items = $conn->query("
        SELECT id, category, item_name, unit
        FROM items
        ORDER BY category, item_name
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Fetch configured thresholds and the corresponding month's stock
    $sql = "
        SELECT
            z.id AS zone_id,
            z.name AS zone_name,
            i.id AS item_id,
            i.category,
            i.item_name,
            i.unit,
            t.minimum_stock,

            s.id AS stock_record_id,
            s.opening_balance,
            s.additions,
            s.deductions,
            s.closing_balance,

            ms.status AS submission_status

        FROM zone_item_stock_thresholds t

        INNER JOIN zones z
            ON z.id = t.zone_id

        INNER JOIN items i
            ON i.id = t.item_id

        LEFT JOIN zone_monthly_stock s
            ON s.zone_id = t.zone_id
            AND s.item_id = t.item_id
            AND s.year = :stock_year
            AND s.month = :stock_month

        LEFT JOIN monthly_submissions ms
            ON ms.zone_id = t.zone_id
            AND ms.year = :submission_year
            AND ms.month = :submission_month

        WHERE 1 = 1
    ";

$params = [
    ':stock_year' => $year,
    ':stock_month' => $month,
    ':submission_year' => $year,
    ':submission_month' => $month
];

    if ($zoneId > 0) {
        $sql .= " AND t.zone_id = :zone_id";
        $params[':zone_id'] = $zoneId;
    }

    if ($itemId > 0) {
        $sql .= " AND t.item_id = :item_id";
        $params[':item_id'] = $itemId;
    }

    $sql .= "
        ORDER BY
            z.name ASC,
            i.category ASC,
            i.item_name ASC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $ex) {
    error_log($ex->getMessage());
    $error = 'Unable to load stock monitoring data. Please check the database configuration.';
}

// Calculate summary counts
$totalConfigured = count($records);
$lowStockCount = 0;
$sufficientCount = 0;
$missingCount = 0;

foreach ($records as $record) {
    if ($record['stock_record_id'] === null) {
        $missingCount++;
    } elseif ((float)$record['closing_balance'] < (float)$record['minimum_stock']) {
        $lowStockCount++;
    } else {
        $sufficientCount++;
    }
}

$monthName = date('F', mktime(0, 0, 0, $month, 1));
$alertResult = $_SESSION['stock_alert_result'] ?? null;
unset($_SESSION['stock_alert_result']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Low Stock Monitoring | Agri Inventory</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <style>
        body {
            background: #f4f7f4;
            color: #24352b;
        }

        .page-header {
            background: linear-gradient(120deg, #14532d, #198754);
            color: white;
            padding: 25px;
            border-radius: 14px;
            margin-bottom: 24px;
        }

        .summary-card {
            border: 0;
            border-radius: 12px;
            box-shadow: 0 3px 14px rgba(0,0,0,.05);
            height: 100%;
        }

        .summary-number {
            font-size: 28px;
            font-weight: 700;
        }

        .filter-card,
        .table-card {
            border: 0;
            border-radius: 12px;
            box-shadow: 0 3px 14px rgba(0,0,0,.05);
        }

        .table thead th {
            background: #eaf2ec;
            color: #254b34;
            white-space: nowrap;
            font-size: 13px;
        }

        .table td {
            vertical-align: middle;
            font-size: 14px;
        }

        .status-badge {
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .status-low {
            background: #fde8e7;
            color: #a12622;
        }

        .status-ok {
            background: #e1f3e7;
            color: #176b36;
        }

        .status-missing {
            background: #fff1d6;
            color: #875b00;
        }

        .muted-label {
            color: #718078;
            font-size: 13px;
        }
    </style>
</head>

<body>

<div class="container-fluid px-3 px-lg-4 py-4">

    <div class="page-header">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <h3 class="mb-1">Low Stock Monitoring</h3>
                <p class="mb-0 opacity-75">
                    Monitor zone-wise stock against configured minimum levels.
                </p>
            </div>

            <a href="dashboard.php" class="btn btn-light">
                ← Admin Dashboard
            </a>
        </div>
    </div>
<?php if ($alertResult): ?>
    <div class="alert alert-success">
        Stock alert generation completed for
        <?= e($alertResult['period']) ?>.

        <strong><?= (int)$alertResult['created'] ?></strong>
        new alerts created.

        <strong><?= (int)$alertResult['skipped'] ?></strong>
        duplicate alerts skipped.
    </div>
<?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php else: ?>

        <!-- Summary -->
        <div class="row g-3 mb-4">

            <div class="col-md-6 col-xl-3">
                <div class="card summary-card">
                    <div class="card-body">
                        <div class="muted-label">Configured Thresholds</div>
                        <div class="summary-number">
                            <?= $totalConfigured ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-6 col-xl-3">
                <div class="card summary-card">
                    <div class="card-body">
                        <div class="muted-label">Low Stock</div>
                        <div class="summary-number text-danger">
                            <?= $lowStockCount ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-6 col-xl-3">
                <div class="card summary-card">
                    <div class="card-body">
                        <div class="muted-label">Sufficient Stock</div>
                        <div class="summary-number text-success">
                            <?= $sufficientCount ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-6 col-xl-3">
                <div class="card summary-card">
                    <div class="card-body">
                        <div class="muted-label">Missing Stock Records</div>
                        <div class="summary-number text-warning">
                            <?= $missingCount ?>
                        </div>
                    </div>
                </div>
            </div>

        </div>

        <!-- Filters -->
        <div class="card filter-card mb-4">
            <div class="card-body">
                <h5 class="mb-3">Report Filters</h5>

                <form method="GET" class="row g-3 align-items-end">

                    <div class="col-md-2">
                        <label class="form-label">Year</label>
                        <select name="year" class="form-select">
                            <?php for ($y = $currentYear - 5; $y <= $currentYear + 1; $y++): ?>
                                <option
                                    value="<?= $y ?>"
                                    <?= $year === $y ? 'selected' : '' ?>
                                >
                                    <?= $y ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="col-md-2">
                        <label class="form-label">Month</label>
                        <select name="month" class="form-select">
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                <option
                                    value="<?= $m ?>"
                                    <?= $month === $m ? 'selected' : '' ?>
                                >
                                    <?= date('F', mktime(0, 0, 0, $m, 1)) ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="col-md-3">
                        <label class="form-label">Zone</label>
                        <select name="zone_id" class="form-select">
                            <option value="0">All Zones</option>
                            <?php foreach ($zones as $zone): ?>
                                <option
                                    value="<?= (int)$zone['id'] ?>"
                                    <?= $zoneId === (int)$zone['id'] ? 'selected' : '' ?>
                                >
                                    <?= e($zone['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-3">
                        <label class="form-label">Item</label>
                        <select name="item_id" class="form-select">
                            <option value="0">All Items</option>
                            <?php foreach ($items as $item): ?>
                                <option
                                    value="<?= (int)$item['id'] ?>"
                                    <?= $itemId === (int)$item['id'] ? 'selected' : '' ?>
                                >
                                    <?= e($item['item_name']) ?>
                                    (<?= e($item['unit']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-2 d-flex gap-2">
                        <button type="submit" class="btn btn-success w-100">
                            Apply
                        </button>

                        <a href="low-stock.php" class="btn btn-outline-secondary">
                            Reset
                        </a>
                    </div>

                </form>
            </div>
        </div>

        <!-- Results -->
        <div class="card table-card">
            <div class="card-body">

            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h5 class="mb-1">Stock Status Report</h5>
                    <div class="muted-label">
                        Reporting period: <?= e($monthName) ?> <?= $year ?>
                    </div>
                </div>

                <form method="POST" action="generate-stock-alerts.php">
                    <input type="hidden" name="csrf_token"
                        value="<?= e(csrf_token()) ?>">

                    <input type="hidden" name="year" value="<?= $year ?>">
                    <input type="hidden" name="month" value="<?= $month ?>">

                    <button type="submit" class="btn btn-warning">
                        🔔 Generate Stock Alerts
                    </button>
                </form>
            </div>

                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle">

                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Zone</th>
                                <th>Category</th>
                                <th>Item</th>
                                <th>Unit</th>
                                <th>Minimum Stock</th>
                                <th>Opening</th>
                                <th>Additions</th>
                                <th>Deductions</th>
                                <th>Closing Stock</th>
                                <th>Submission</th>
                                <th>Stock Status</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php if (empty($records)): ?>
                            <tr>
                                <td colspan="12" class="text-center py-4 text-muted">
                                    No stock thresholds found for the selected filters.
                                </td>
                            </tr>
                        <?php else: ?>

                            <?php foreach ($records as $index => $record): ?>

                                <?php
                                $hasStock = $record['stock_record_id'] !== null;

                                if (!$hasStock) {
                                    $statusText = 'No Stock Record';
                                    $statusClass = 'status-missing';
                                } elseif (
                                    (float)$record['closing_balance']
                                    < (float)$record['minimum_stock']
                                ) {
                                    $statusText = 'Low Stock';
                                    $statusClass = 'status-low';
                                } else {
                                    $statusText = 'Sufficient';
                                    $statusClass = 'status-ok';
                                }

                                $submissionStatus = $record['submission_status']
                                    ? ucfirst((string)$record['submission_status'])
                                    : 'No Submission';
                                ?>

                                <tr>
                                    <td><?= $index + 1 ?></td>

                                    <td><?= e($record['zone_name']) ?></td>

                                    <td><?= e($record['category']) ?></td>

                                    <td>
                                        <strong><?= e($record['item_name']) ?></strong>
                                    </td>

                                    <td><?= e($record['unit']) ?></td>

                                    <td class="fw-semibold">
                                        <?= number_format((float)$record['minimum_stock'], 2) ?>
                                    </td>

                                    <td>
                                        <?= $hasStock
                                            ? number_format((float)$record['opening_balance'], 2)
                                            : '—' ?>
                                    </td>

                                    <td>
                                        <?= $hasStock
                                            ? number_format((float)$record['additions'], 2)
                                            : '—' ?>
                                    </td>

                                    <td>
                                        <?= $hasStock
                                            ? number_format((float)$record['deductions'], 2)
                                            : '—' ?>
                                    </td>

                                    <td class="fw-bold">
                                        <?= $hasStock
                                            ? number_format((float)$record['closing_balance'], 2)
                                            : '—' ?>
                                    </td>

                                    <td><?= e($submissionStatus) ?></td>

                                    <td>
                                        <span class="status-badge <?= e($statusClass) ?>">
                                            <?= e($statusText) ?>
                                        </span>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>
                        </tbody>

                    </table>
                </div>

                <div class="mt-3 small text-muted">
                    <strong>Calculation rule:</strong>
                    Low Stock is reported when Closing Stock is strictly less
                    than Minimum Stock. Stock equal to the threshold is
                    considered sufficient.

                    <br>

                    <strong>Important:</strong>
                    A missing stock record is displayed separately and is
                    never assumed to have a zero balance. Draft submissions
                    are identified in the Submission column.
                </div>

            </div>
        </div>

    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
