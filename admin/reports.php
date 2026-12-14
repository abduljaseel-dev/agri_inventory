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

$month = ($month !== false && $month !== null && $month >= 1 && $month <= 12)
    ? $month : $currentMonth;

$year = ($year !== false && $year !== null && $year >= 2000 && $year <= 2100)
    ? $year : $currentYear;

$monthName = date('F', mktime(0, 0, 0, $month, 1));

$expiryRowClasses = [];

/*
|--------------------------------------------------------------------------
| 1. Reporting coverage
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

$completionPercentage = $totalZones > 0
    ? round(($submittedZones / $totalZones) * 100)
    : 0;

/*
|--------------------------------------------------------------------------
| 2. Current month's submitted stock
|--------------------------------------------------------------------------
*/

$currentStmt = $conn->prepare("
    SELECT
        i.id AS item_id,
        i.item_name,
        i.unit,

        AVG(zms.rate) AS average_rate,

        SUM(zms.opening_balance) AS opening_balance,
        SUM(zms.additions) AS receipt_quantity,

        SUM(zms.opening_balance + zms.additions) AS stock_balance,

        SUM(zms.deductions) AS issued_quantity,

        SUM(zms.closing_balance) AS closing_balance,

        SUM(zms.beneficiaries) AS current_beneficiaries

    FROM zone_monthly_stock zms

    INNER JOIN monthly_submissions ms
        ON ms.zone_id = zms.zone_id
        AND ms.year = zms.year
        AND ms.month = zms.month
        AND ms.status = 'submitted'

    INNER JOIN items i
        ON i.id = zms.item_id

    WHERE zms.year = ?
      AND zms.month = ?

    GROUP BY
        i.id,
        i.item_name,
        i.unit

    ORDER BY
        i.item_name
");

$currentStmt->execute([$year, $month]);
$reports = $currentStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| 3. Previous cumulative issued and beneficiaries
|--------------------------------------------------------------------------
*/

$previousStmt = $conn->prepare("
    SELECT
        zms.item_id,
        SUM(zms.deductions) AS previous_issued,
        SUM(zms.beneficiaries) AS previous_beneficiaries

    FROM zone_monthly_stock zms

    INNER JOIN monthly_submissions ms
        ON ms.zone_id = zms.zone_id
        AND ms.year = zms.year
        AND ms.month = zms.month
        AND ms.status = 'submitted'

    WHERE
        ms.year < ?
        OR (
            ms.year = ?
            AND ms.month < ?
        )

    GROUP BY zms.item_id
");

$previousStmt->execute([$year, $year, $month]);
$previousRows = $previousStmt->fetchAll();

$previousTotals = [];

foreach ($previousRows as $previousRow) {
    $previousTotals[(int) $previousRow['item_id']] = [
        'issued' => (float) $previousRow['previous_issued'],
        'beneficiaries' => (int) $previousRow['previous_beneficiaries']
    ];
}

/*
|--------------------------------------------------------------------------
| 4. Expiry information from the existing Monthly Entry records
|--------------------------------------------------------------------------
| This report displays zone_monthly_stock, so expiry highlighting must use
| that same table rather than the separate stock ledger tables.
|
| For each zone/item, use the latest submitted monthly record up to the
| selected reporting period. Highlight the consolidated item when any zone
| has a positive closing balance and an expiry date within 30 days or earlier.
|
| The legacy Monthly Entry table stores one expiry date per item/month,
| not separate remaining quantities for every batch. This uses the most
| reliable expiry information available in the existing form data.
*/

try {
    $expiryStmt = $conn->prepare("
        SELECT
            zms.zone_id,
            zms.item_id,
            zms.year,
            zms.month,
            zms.closing_balance,
            zms.expiry_date
        FROM zone_monthly_stock zms
        INNER JOIN monthly_submissions ms
            ON ms.zone_id = zms.zone_id
            AND ms.year = zms.year
            AND ms.month = zms.month
            AND ms.status = 'submitted'
        WHERE
            (
                zms.year < ?
                OR (zms.year = ? AND zms.month <= ?)
            )
        ORDER BY
            zms.zone_id ASC,
            zms.item_id ASC,
            zms.year DESC,
            zms.month DESC
    ");

    $expiryStmt->execute([$year, $year, $month]);

    $expiryLimit = (new DateTimeImmutable('today'))->modify('+30 days');
    $checkedZoneItems = [];

    while ($expiryRow = $expiryStmt->fetch(PDO::FETCH_ASSOC)) {
        $zoneId = (int) $expiryRow['zone_id'];
        $itemId = (int) $expiryRow['item_id'];

        if ($zoneId <= 0 || $itemId <= 0) {
            continue;
        }

        // Rows are newest-first: inspect only the latest submitted row
        // for each zone/item combination.
        $zoneItemKey = $zoneId . ':' . $itemId;

        if (isset($checkedZoneItems[$zoneItemKey])) {
            continue;
        }

        $checkedZoneItems[$zoneItemKey] = true;

        // Do not highlight an item when its latest recorded closing stock is zero.
        if ((float) ($expiryRow['closing_balance'] ?? 0) <= 0.00001) {
            continue;
        }

        if (empty($expiryRow['expiry_date'])) {
            continue;
        }

        try {
            $expiryDate = new DateTimeImmutable($expiryRow['expiry_date']);
        } catch (Throwable $dateError) {
            error_log(
                'Invalid stock expiry date for zone ' . $zoneId .
                ', item ' . $itemId . ': ' . $dateError->getMessage()
            );
            continue;
        }

        // Expired today/past, or expiring within the next 30 days.
        if ($expiryDate <= $expiryLimit) {
            $expiryRowClasses[$itemId] = 'table-danger';
        }
    }
} catch (Throwable $e) {
    error_log('Admin consolidated report expiry styling error: ' . $e->getMessage());

    // The consolidated report must still load if expiry lookup fails.
    $expiryRowClasses = [];
}

/*
|--------------------------------------------------------------------------
| 5. Calculate progressive figures and grand totals
|--------------------------------------------------------------------------
*/

$grandOpening = 0;
$grandReceipts = 0;
$grandStock = 0;
$grandIssued = 0;
$grandProgressiveIssued = 0;
$grandClosing = 0;
$grandCurrentBeneficiaries = 0;
$grandPreviousBeneficiaries = 0;
$grandProgressiveBeneficiaries = 0;

foreach ($reports as &$row) {

    $itemId = (int) $row['item_id'];

    $previousIssued = $previousTotals[$itemId]['issued'] ?? 0;
    $previousBeneficiaries = $previousTotals[$itemId]['beneficiaries'] ?? 0;

    $currentIssued = (float) $row['issued_quantity'];
    $currentBeneficiaries = (int) $row['current_beneficiaries'];

    $row['progressive_issued'] =
        $previousIssued + $currentIssued;

    $row['previous_beneficiaries'] =
        $previousBeneficiaries;

    $row['progressive_beneficiaries'] =
        $previousBeneficiaries + $currentBeneficiaries;

    $grandOpening += (float) $row['opening_balance'];
    $grandReceipts += (float) $row['receipt_quantity'];
    $grandStock += (float) $row['stock_balance'];
    $grandIssued += $currentIssued;
    $grandProgressiveIssued += $row['progressive_issued'];
    $grandClosing += (float) $row['closing_balance'];

    $grandCurrentBeneficiaries += $currentBeneficiaries;
    $grandPreviousBeneficiaries += $previousBeneficiaries;
    $grandProgressiveBeneficiaries += $row['progressive_beneficiaries'];
}

unset($row);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Consolidated Stock Report | Admin</title>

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
            max-width: 1450px;
            margin: 35px auto;
        }

        .panel,
        .stat-card {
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
            font-size: 12px;
            white-space: nowrap;
        }

        .report-table {
            min-width: 1500px;
        }

        .report-table td:first-child {
            white-space: normal;
            min-width: 170px;
        }

        .total-row td {
            background: #eaf3eb;
            font-weight: 700;
            color: #14532d;
        }

        /* Expired or soon-to-expire stock rows */
        .table-danger > td {
            background-color: #f8d7da !important;
            color: #842029;
        }

        .progress {
            background: #e4ebe4;
        }

        .report-note {
            background: #eef6ee;
            border-left: 4px solid #198754;
            padding: 15px;
            border-radius: 5px;
            font-size: 13px;
        }

        @media print {
            .no-print,
            .topbar,
            footer {
                display: none !important;
            }

            body {
                background: white;
            }

            .page-container {
                max-width: 100%;
                margin: 0;
            }

            .panel,
            .stat-card {
                box-shadow: none;
                border: none;
            }

            .table-responsive {
                overflow: visible !important;
            }

            .table th,
            .table td {
                font-size: 9px;
                padding: 5px;
            }

            @page {
                size: landscape;
                margin: 8mm;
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
            <h3 class="section-title mb-1">Consolidated Stock Report</h3>
            <p class="text-muted mb-0">
                Consolidated monthly agriculture stock register.
            </p>
        </div>

        <button type="button"
                class="btn btn-success no-print"
                onclick="window.print()">
            Print Report
        </button>
    </div>

    <!-- REPORT FILTER -->
    <section class="panel mb-4 no-print">
        <form method="GET" class="row g-3 align-items-end">

            <div class="col-md-4">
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

            <div class="col-md-4">
                <label class="form-label">Reporting Year</label>

                <input type="number"
                       name="year"
                       class="form-control"
                       min="2000"
                       max="2100"
                       value="<?= (int) $year ?>">
            </div>

            <div class="col-md-4">
                <div class="d-flex gap-2">

                    <button type="submit" class="btn btn-success flex-fill">
                        Generate Report
                    </button>

                    <a href="export-report.php?month=<?= (int) $month ?>&year=<?= (int) $year ?>"
                       class="btn btn-outline-success flex-fill">
                        ⬇ Export CSV
                    </a>

                </div>
            </div>

        </form>
    </section>

    <h5 class="section-title mb-3">
        Reporting Period: <?= e($monthName . ' ' . $year) ?>
    </h5>

    <!-- REPORTING SUMMARY -->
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
                <div class="stat-label">Draft Reports</div>
                <div class="stat-value text-warning"><?= $draftZones ?></div>
            </div>
        </div>

        <div class="col-md-3">
            <div class="stat-card">
                <div class="stat-label">Pending Reports</div>
                <div class="stat-value text-danger"><?= $pendingZones ?></div>
            </div>
        </div>

    </div>

    <!-- COMPLETION STATUS -->
    <section class="panel mb-4">

        <div class="d-flex justify-content-between mb-2">
            <strong>Reporting Completion</strong>
            <strong><?= $completionPercentage ?>%</strong>
        </div>

        <div class="progress" style="height: 12px;">
            <div class="progress-bar bg-success"
                 style="width: <?= $completionPercentage ?>%">
            </div>
        </div>

        <?php if ($totalZones === 0): ?>

            <div class="alert alert-warning mt-3 mb-0">
                No zones are registered in the system.
            </div>

        <?php elseif ($submittedZones < $totalZones): ?>

            <div class="alert alert-warning mt-3 mb-0">
                <strong>Incomplete reporting:</strong>
                This report includes only <?= $submittedZones ?> submitted
                zones out of <?= $totalZones ?> registered zones.
                <?= $draftZones ?> zone(s) have draft reports and
                <?= $pendingZones ?> zone(s) are pending.
                These figures must not be treated as final.
            </div>

        <?php else: ?>

            <div class="alert alert-success mt-3 mb-0">
                All registered zones have submitted their reports for this period.
            </div>

        <?php endif; ?>

    </section>

    <!-- CONSOLIDATED REGISTER -->
    <section class="panel mb-4">

        <h5 class="section-title mb-3">
            Consolidated Monthly Stock Register
        </h5>

        <div class="report-note mb-3">
            <strong>Calculation Guide:</strong>
            <ul class="mb-0 mt-2">
                <li>Stock Balance = Opening Balance + Receipt During the Month.</li>
                <li>Progressive Issued = Previous cumulative issued + Current month's issued.</li>
                <li>Closing Balance = Stock Balance − Issued During the Month.</li>
                <li>Beneficiaries Previous Months = Total beneficiaries from earlier submitted months.</li>
                <li>Progressive Beneficiaries = Previous beneficiaries + Current month's beneficiaries.</li>
                <li>Only submitted zone reports are included in these calculations.</li>
            </ul>

            <div class="mt-2">
                <strong>Rate:</strong> The displayed rate is the average of the
                rates entered by submitting zones for that item.
            </div>

            <div class="mt-2">
                <span class="d-inline-block rounded me-1"
                      style="width:14px;height:14px;background:#f8d7da;vertical-align:middle;"></span>
                <strong>Light red row:</strong> Expired or expiring stock remains in at least one zone.
            </div>
        </div>

        <div class="table-responsive">

            <table class="table table-bordered table-hover report-table">

                <thead>
                    <tr>
                        <th>Name of the Input</th>
                        <th>Unit</th>
                        <th>Rate</th>
                        <th>Opening Balance</th>
                        <th>Receipt During the Month</th>
                        <th>Stock Balance</th>
                        <th>Issued During the Month</th>
                        <th>Progressive Total</th>
                        <th>Closing Balance</th>
                        <th>No. of Beneficiary During the Month</th>
                        <th>No. of Beneficiary Upto Previous Month</th>
                        <th>Progressive Total</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$reports): ?>

                    <tr>
                        <td colspan="12" class="text-center text-muted py-4">
                            No submitted stock records found for this period.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($reports as $row): ?>

                        <?php
                            $itemId = (int) $row['item_id'];
                            $rowExpiryClass = $expiryRowClasses[$itemId] ?? '';

                        ?>

                        <tr class="<?= e($rowExpiryClass) ?>">

                            <td>
                                <strong><?= e($row['item_name']) ?></strong>
                            </td>

                            <td><?= e($row['unit']) ?></td>

                            <td>
                                <?= number_format((float) $row['average_rate'], 2) ?>
                            </td>

                            <td>
                                <?= number_format((float) $row['opening_balance'], 2) ?>
                            </td>

                            <td>
                                <?= number_format((float) $row['receipt_quantity'], 2) ?>
                            </td>

                            <td>
                                <?= number_format((float) $row['stock_balance'], 2) ?>
                            </td>

                            <td>
                                <?= number_format((float) $row['issued_quantity'], 2) ?>
                            </td>

                            <td>
                                <?= number_format((float) $row['progressive_issued'], 2) ?>
                            </td>

                            <td>
                                <?= number_format((float) $row['closing_balance'], 2) ?>
                            </td>

                            <td>
                                <?= number_format((int) $row['current_beneficiaries']) ?>
                            </td>

                            <td>
                                <?= number_format((int) $row['previous_beneficiaries']) ?>
                            </td>

                            <td>
                                <?= number_format((int) $row['progressive_beneficiaries']) ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    <tr class="total-row">

                        <td>GRAND TOTAL</td>
                        <td>—</td>
                        <td>—</td>

                        <td><?= number_format($grandOpening, 2) ?></td>
                        <td><?= number_format($grandReceipts, 2) ?></td>
                        <td><?= number_format($grandStock, 2) ?></td>
                        <td><?= number_format($grandIssued, 2) ?></td>
                        <td><?= number_format($grandProgressiveIssued, 2) ?></td>
                        <td><?= number_format($grandClosing, 2) ?></td>
                        <td><?= number_format($grandCurrentBeneficiaries) ?></td>
                        <td><?= number_format($grandPreviousBeneficiaries) ?></td>
                        <td><?= number_format($grandProgressiveBeneficiaries) ?></td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<footer class="text-center text-muted py-4">
    Agriculture Inventory Management System
</footer>

</body>
</html>
