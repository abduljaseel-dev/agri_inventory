<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$currentYear = (int) date('Y');
$currentMonth = (int) date('n');

$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT);
$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);
$itemId = filter_input(INPUT_GET, 'item_id', FILTER_VALIDATE_INT);

$month = ($month !== false && $month !== null && $month >= 1 && $month <= 12)
    ? $month : $currentMonth;

$year = ($year !== false && $year !== null && $year >= 2000 && $year <= 2100)
    ? $year : $currentYear;

$itemId = ($itemId !== false && $itemId !== null && $itemId > 0)
    ? $itemId : 0;

$monthName = date('F', mktime(0, 0, 0, $month, 1));

/*
|--------------------------------------------------------------------------
| 1. Load shared item catalogue
|--------------------------------------------------------------------------
*/

$itemStmt = $conn->query("
    SELECT id, category, item_name, unit
    FROM items
    ORDER BY category, item_name
");

$items = $itemStmt->fetchAll();

$selectedItem = null;

foreach ($items as $item) {
    if ((int) $item['id'] === $itemId) {
        $selectedItem = $item;
        break;
    }
}

/*
|--------------------------------------------------------------------------
| 2. Reporting coverage
|--------------------------------------------------------------------------
*/

$coverageStmt = $conn->prepare("
    SELECT
        COUNT(*) AS total_zones,
        SUM(CASE WHEN ms.status = 'submitted' THEN 1 ELSE 0 END) AS submitted,
        SUM(CASE WHEN ms.status = 'draft' THEN 1 ELSE 0 END) AS drafts
    FROM zones z
    LEFT JOIN monthly_submissions ms
        ON ms.zone_id = z.id
        AND ms.year = ?
        AND ms.month = ?
");

$coverageStmt->execute([$year, $month]);
$coverage = $coverageStmt->fetch();

$totalZones = (int) ($coverage['total_zones'] ?? 0);
$submittedZones = (int) ($coverage['submitted'] ?? 0);
$draftZones = (int) ($coverage['drafts'] ?? 0);
$pendingZones = max(0, $totalZones - $submittedZones - $draftZones);

/*
|--------------------------------------------------------------------------
| 3. Compare the selected item across all zones
|--------------------------------------------------------------------------
|
| Draft stock is deliberately excluded.
| A submitted zone with no matching item row is shown as "No item entry",
| not as zero stock.
*/

$comparisonRows = [];

if ($selectedItem !== null) {

    $comparisonStmt = $conn->prepare("
        SELECT
            z.id AS zone_id,
            z.name AS zone_name,

            ms.id AS submission_id,
            ms.status AS submission_status,
            ms.submitted_at,

            zms.rate,
            zms.opening_balance,
            zms.additions,

            (
                zms.opening_balance + zms.additions
            ) AS stock_balance,

            zms.deductions,

            zms.closing_balance,

            zms.beneficiaries,

            (
                SELECT COALESCE(SUM(old_stock.deductions), 0)
                FROM zone_monthly_stock old_stock
                INNER JOIN monthly_submissions old_ms
                    ON old_ms.zone_id = old_stock.zone_id
                    AND old_ms.year = old_stock.year
                    AND old_ms.month = old_stock.month
                    AND old_ms.status = 'submitted'
                WHERE old_stock.zone_id = z.id
                  AND old_stock.item_id = ?
                  AND (
                      old_ms.year < ?
                      OR (
                          old_ms.year = ?
                          AND old_ms.month < ?
                      )
                  )
            ) AS previous_issued,

            (
                SELECT COALESCE(SUM(old_stock.beneficiaries), 0)
                FROM zone_monthly_stock old_stock
                INNER JOIN monthly_submissions old_ms
                    ON old_ms.zone_id = old_stock.zone_id
                    AND old_ms.year = old_stock.year
                    AND old_ms.month = old_stock.month
                    AND old_ms.status = 'submitted'
                WHERE old_stock.zone_id = z.id
                  AND old_stock.item_id = ?
                  AND (
                      old_ms.year < ?
                      OR (
                          old_ms.year = ?
                          AND old_ms.month < ?
                      )
                  )
            ) AS previous_beneficiaries

        FROM zones z

        LEFT JOIN monthly_submissions ms
            ON ms.zone_id = z.id
            AND ms.year = ?
            AND ms.month = ?

        LEFT JOIN zone_monthly_stock zms
            ON zms.zone_id = z.id
            AND zms.item_id = ?
            AND zms.year = ?
            AND zms.month = ?
            AND ms.status = 'submitted'

        ORDER BY z.name
    ");

    $comparisonStmt->execute([
        $itemId,
        $year,
        $year,
        $month,

        $itemId,
        $year,
        $year,
        $month,

        $year,
        $month,

        $itemId,
        $year,
        $month
    ]);

    $comparisonRows = $comparisonStmt->fetchAll();
}

/*
|--------------------------------------------------------------------------
| 4. Summary totals
|--------------------------------------------------------------------------
*/

$summary = [
    'opening' => 0,
    'receipts' => 0,
    'stock' => 0,
    'issued' => 0,
    'progressive_issued' => 0,
    'closing' => 0,
    'current_beneficiaries' => 0,
    'previous_beneficiaries' => 0,
    'progressive_beneficiaries' => 0
];

$zonesWithItemEntry = 0;

foreach ($comparisonRows as &$row) {

    $row['has_item_entry'] =
        $row['submission_status'] === 'submitted'
        && $row['opening_balance'] !== null;

    if (!$row['has_item_entry']) {
        continue;
    }

    $row['progressive_issued'] =
        (float) $row['previous_issued']
        + (float) $row['deductions'];

    $row['progressive_beneficiaries'] =
        (int) $row['previous_beneficiaries']
        + (int) $row['beneficiaries'];

    $summary['opening'] += (float) $row['opening_balance'];
    $summary['receipts'] += (float) $row['additions'];
    $summary['stock'] += (float) $row['stock_balance'];
    $summary['issued'] += (float) $row['deductions'];
    $summary['progressive_issued'] += $row['progressive_issued'];
    $summary['closing'] += (float) $row['closing_balance'];

    $summary['current_beneficiaries'] += (int) $row['beneficiaries'];
    $summary['previous_beneficiaries'] += (int) $row['previous_beneficiaries'];
    $summary['progressive_beneficiaries'] += $row['progressive_beneficiaries'];

    $zonesWithItemEntry++;
}

unset($row);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Zone-wise Comparison | Admin</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <style>
        body {
            background: #f3f7f2;
            color: #263b2d;
            font-family: Arial, sans-serif;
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

        .page-container {
            max-width: 1500px;
            margin: 35px auto;
        }

        .panel, .stat-card {
            background: white;
            border: 1px solid #e1eade;
            border-radius: 12px;
            padding: 22px;
            box-shadow: 0 3px 12px rgba(0,0,0,.04);
        }

        .section-title {
            color: #14532d;
            font-weight: 700;
        }

        .stat-label {
            color: #68776b;
            font-size: 13px;
        }

        .stat-value {
            color: #14532d;
            font-size: 23px;
            font-weight: 700;
            margin-top: 7px;
        }

        .table th {
            background: #eaf3eb;
            color: #14532d;
            white-space: nowrap;
            font-size: 12px;
            text-align: center;
            vertical-align: middle;
        }

        .table td {
            vertical-align: middle;
            white-space: nowrap;
            font-size: 12px;
        }

        .comparison-table {
            min-width: 1550px;
        }

        .status-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .status-submitted {
            background: #d1e7dd;
            color: #0f5132;
        }

        .status-draft {
            background: #fff3cd;
            color: #664d03;
        }

        .status-pending {
            background: #f8d7da;
            color: #842029;
        }

        .status-missing {
            background: #e2e3e5;
            color: #41464b;
        }

        .total-row td {
            background: #eaf3eb;
            font-weight: 700;
            color: #14532d;
        }

        .report-note {
            background: #eef6ee;
            border-left: 4px solid #198754;
            padding: 15px;
            border-radius: 5px;
            font-size: 13px;
        }

        @media print {
            .no-print, .topbar, footer {
                display: none !important;
            }

            body {
                background: white;
            }

            .page-container {
                max-width: 100%;
                margin: 0;
            }

            .panel, .stat-card {
                box-shadow: none;
                border: none;
            }

            .table th, .table td {
                font-size: 8px;
                padding: 4px;
            }

            @page {
                size: landscape;
                margin: 7mm;
            }
        }
    </style>
</head>

<body>

<header class="topbar no-print">
    <div class="container d-flex justify-content-between align-items-center">
        <div>
            <div class="brand">AGRICULTURE INVENTORY</div>
            <small>Central Administration Portal</small>
        </div>

        <div class="d-flex gap-2">
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">
                Dashboard
            </a>

            <form method="POST" action="../auth/logout.php">
                <input type="hidden" name="csrf_token"
                       value="<?= e(csrf_token()) ?>">

                <button type="submit" class="btn btn-light btn-sm">
                    Logout
                </button>
            </form>
        </div>
    </div>
</header>

<main class="page-container container">

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <h3 class="section-title mb-1">Zone-wise Stock Comparison</h3>
            <p class="text-muted mb-0">
                Compare stock and beneficiary figures for an individual item across zones.
            </p>
        </div>

        <?php if ($selectedItem): ?>
            <button type="button" class="btn btn-success no-print"
                    onclick="window.print()">
                Print Comparison
            </button>
        <?php endif; ?>
    </div>


<!-- FILTER -->
<section class="panel mb-4 no-print">
    <form method="GET" class="row g-3 align-items-end">

        <div class="col-md-4">
            <label class="form-label">Select Agriculture Item</label>

            <select name="item_id" class="form-select" required>
                <option value="">Choose an item</option>

                <?php foreach ($items as $item): ?>
                    <option value="<?= (int)$item['id'] ?>"
                        <?= $itemId === (int)$item['id'] ? 'selected' : '' ?>>
                        <?= e($item['category'] . ' - ' . $item['item_name'] . ' (' . $item['unit'] . ')') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-md-3">
            <label class="form-label">Reporting Month</label>

            <select name="month" class="form-select">
                <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>"
                        <?= $month === $m ? 'selected' : '' ?>>
                        <?= e(date('F', mktime(0, 0, 0, $m, 1))) ?>
                    </option>
                <?php endfor; ?>
            </select>
        </div>

        <div class="col-md-3">
            <label class="form-label">Reporting Year</label>

            <input type="number"
                   name="year"
                   class="form-control"
                   min="2000"
                   max="2100"
                   value="<?= (int)$year ?>">
        </div>

        <div class="col-md-2">
            <button type="submit" class="btn btn-success w-100">
                Compare
            </button>
        </div>

        <?php if ($itemId > 0): ?>
            <div class="col-12 text-end">
                <a href="export-zone-comparison.php?item_id=<?= (int)$itemId ?>&month=<?= (int)$month ?>&year=<?= (int)$year ?>"
                   class="btn btn-outline-success">
                    ⬇ Export Comparison CSV
                </a>
            </div>
        <?php endif; ?>

    </form>
</section>



    <?php if (!$selectedItem): ?>

        <section class="panel text-center py-5">
            <?php if (!$items): ?>
                <h5>No agriculture items available</h5>
                <p class="text-muted mb-0">
                    Items must be registered in the shared item catalogue first.
                </p>
            <?php else: ?>
                <h5>Select an item to compare</h5>
                <p class="text-muted mb-0">
                    Choose an item and reporting period above to generate the comparison.
                </p>
            <?php endif; ?>
        </section>

    <?php else: ?>

        <h5 class="section-title mb-3">
            <?= e($selectedItem['item_name']) ?>
            <span class="text-muted fs-6">
                (<?= e($selectedItem['unit']) ?>)
            </span>
        </h5>

        <div class="row g-3 mb-4">

            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-label">Total Registered Zones</div>
                    <div class="stat-value"><?= $totalZones ?></div>
                </div>
            </div>

            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-label">Submitted Zones</div>
                    <div class="stat-value text-success"><?= $submittedZones ?></div>
                </div>
            </div>

            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-label">Zones with Item Entry</div>
                    <div class="stat-value"><?= $zonesWithItemEntry ?></div>
                </div>
            </div>

            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-label">Pending Reports</div>
                    <div class="stat-value text-danger"><?= $pendingZones ?></div>
                </div>
            </div>

        </div>

        <section class="panel mb-4">

            <?php if ($submittedZones < $totalZones): ?>
                <div class="alert alert-warning">
                    Reporting is incomplete for <?= e($monthName . ' ' . $year) ?>.
                    The comparison includes stock figures only from submitted
                    zones with an entry for this item.
                </div>
            <?php endif; ?>

            <div class="report-note mb-3">
                <strong>Calculation Guide:</strong>
                <ul class="mb-0 mt-2">
                    <li>Stock Balance = Opening Balance + Receipt During the Month.</li>
                    <li>Progressive Issued = Earlier submitted issued quantity for this zone and item + current month's issued quantity.</li>
                    <li>Closing Balance = Stock Balance − Issued During the Month.</li>
                    <li>Previous Beneficiaries = Earlier submitted beneficiary figures for this zone and item.</li>
                    <li>Progressive Beneficiaries = Previous Beneficiaries + Current Beneficiaries.</li>
                </ul>
            </div>

            <h5 class="section-title mb-3">
                Zone-wise Comparison — <?= e($monthName . ' ' . $year) ?>
            </h5>

            <div class="table-responsive">
                <table class="table table-bordered table-hover comparison-table">

                    <thead>
                    <tr>
                        <th>Zone Name</th>
                        <th>Submission Status</th>
                        <th>Rate</th>
                        <th>Opening Balance</th>
                        <th>Receipt During Month</th>
                        <th>Stock Balance</th>
                        <th>Issued During Month</th>
                        <th>Progressive Issued</th>
                        <th>Closing Balance</th>
                        <th>Beneficiaries During Month</th>
                        <th>Beneficiaries Previous Months</th>
                        <th>Progressive Beneficiaries</th>
                    </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($comparisonRows as $row): ?>

                        <tr>
                            <td><strong><?= e($row['zone_name']) ?></strong></td>

                            <td>
                                <?php if ($row['submission_status'] === 'submitted'): ?>

                                    <?php if ($row['has_item_entry']): ?>
                                        <span class="status-badge status-submitted">
                                            Submitted
                                        </span>
                                    <?php else: ?>
                                        <span class="status-badge status-missing">
                                            No Item Entry
                                        </span>
                                    <?php endif; ?>

                                <?php elseif ($row['submission_status'] === 'draft'): ?>

                                    <span class="status-badge status-draft">
                                        Draft
                                    </span>

                                <?php else: ?>

                                    <span class="status-badge status-pending">
                                        Pending
                                    </span>

                                <?php endif; ?>
                            </td>

                            <?php if ($row['has_item_entry']): ?>

                                <td><?= number_format((float)$row['rate'], 2) ?></td>
                                <td><?= number_format((float)$row['opening_balance'], 2) ?></td>
                                <td><?= number_format((float)$row['additions'], 2) ?></td>
                                <td><?= number_format((float)$row['stock_balance'], 2) ?></td>
                                <td><?= number_format((float)$row['deductions'], 2) ?></td>
                                <td><?= number_format((float)$row['progressive_issued'], 2) ?></td>
                                <td><?= number_format((float)$row['closing_balance'], 2) ?></td>
                                <td><?= number_format((int)$row['beneficiaries']) ?></td>
                                <td><?= number_format((int)$row['previous_beneficiaries']) ?></td>
                                <td><?= number_format((int)$row['progressive_beneficiaries']) ?></td>

                            <?php else: ?>

                                <td colspan="10" class="text-center text-muted">
                                    Not included — no submitted item figures
                                </td>

                            <?php endif; ?>

                        </tr>

                    <?php endforeach; ?>

                    <?php if ($zonesWithItemEntry > 0): ?>

                        <tr class="total-row">
                            <td colspan="2">TOTAL OF AVAILABLE SUBMITTED ENTRIES</td>
                            <td>—</td>
                            <td><?= number_format($summary['opening'], 2) ?></td>
                            <td><?= number_format($summary['receipts'], 2) ?></td>
                            <td><?= number_format($summary['stock'], 2) ?></td>
                            <td><?= number_format($summary['issued'], 2) ?></td>
                            <td><?= number_format($summary['progressive_issued'], 2) ?></td>
                            <td><?= number_format($summary['closing'], 2) ?></td>
                            <td><?= number_format($summary['current_beneficiaries']) ?></td>
                            <td><?= number_format($summary['previous_beneficiaries']) ?></td>
                            <td><?= number_format($summary['progressive_beneficiaries']) ?></td>
                        </tr>

                    <?php endif; ?>

                    </tbody>
                </table>
            </div>

            <p class="text-muted small mt-3 mb-0">
                A missing report, draft report, or missing item entry is not
                treated as a zero-stock entry. Totals represent only the
                available submitted entries.
            </p>

        </section>

    <?php endif; ?>

</main>

<footer class="text-center text-muted py-4">
    Agriculture Inventory Management System
</footer>

</body>
</html>
