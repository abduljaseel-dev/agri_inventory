<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Highlight a stock row when it has a positive closing balance and its
 * recorded expiry date has passed or falls within the next 30 days.
 * This uses the same legacy monthly-entry data displayed by this page.
 */
function stockExpiryRowClass(?string $expiryDate, float $closingBalance, int $days = 30): string
{
    if ($closingBalance <= 0.00001 || $expiryDate === null || trim($expiryDate) === '') {
        return '';
    }

    try {
        $expiry = new DateTimeImmutable($expiryDate);
    } catch (Throwable $e) {
        return '';
    }

    $limit = (new DateTimeImmutable('today'))->modify('+' . max(0, $days) . ' days');
    return $expiry <= $limit ? 'table-danger' : '';
}

$currentYear = (int) date('Y');
$currentMonth = (int) date('n');

$monthInput = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT);
$yearInput = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);

$month = ($monthInput !== false && $monthInput !== null && $monthInput >= 1 && $monthInput <= 12)
    ? $monthInput
    : $currentMonth;

$year = ($yearInput !== false && $yearInput !== null && $yearInput >= 2000 && $yearInput <= 2100)
    ? $yearInput
    : $currentYear;

$viewInput = filter_input(INPUT_GET, 'view', FILTER_VALIDATE_INT);
$viewId = ($viewInput !== false && $viewInput !== null && $viewInput > 0)
    ? $viewInput
    : null;

$monthName = date('F', mktime(0, 0, 0, $month, 1));
$report = null;
$reportRows = [];
$previousTotalsByItem = [];
$zones = [];

if ($viewId !== null) {
    $reportStmt = $conn->prepare(
        "SELECT ms.id, ms.zone_id, ms.year, ms.month, ms.status,
                ms.submitted_at, z.name AS zone_name
         FROM monthly_submissions ms
         INNER JOIN zones z ON z.id = ms.zone_id
         WHERE ms.id = ?
         LIMIT 1"
    );
    $reportStmt->execute([$viewId]);
    $report = $reportStmt->fetch(PDO::FETCH_ASSOC);

    if (!$report) {
        http_response_code(404);
        exit('The requested monthly report was not found.');
    }

    // Progressive figures must be calculated separately for each item.
    $previousStmt = $conn->prepare(
        "SELECT zms.item_id,
                COALESCE(SUM(zms.deductions), 0) AS issued_total,
                COALESCE(SUM(zms.beneficiaries), 0) AS beneficiary_total
         FROM zone_monthly_stock zms
         INNER JOIN monthly_submissions ms
             ON ms.zone_id = zms.zone_id
             AND ms.year = zms.year
             AND ms.month = zms.month
         WHERE zms.zone_id = ?
           AND ms.status = 'submitted'
           AND (ms.year < ? OR (ms.year = ? AND ms.month < ?))
         GROUP BY zms.item_id"
    );
    $previousStmt->execute([
        (int) $report['zone_id'],
        (int) $report['year'],
        (int) $report['year'],
        (int) $report['month'],
    ]);

    foreach ($previousStmt->fetchAll(PDO::FETCH_ASSOC) as $previousRow) {
        $previousTotalsByItem[(int) $previousRow['item_id']] = [
            'issued' => (float) $previousRow['issued_total'],
            'beneficiaries' => (int) $previousRow['beneficiary_total'],
        ];
    }

    $rowsStmt = $conn->prepare(
        "SELECT zms.item_id, i.category, i.item_name, i.unit,
                zms.rate, zms.expiry_date,
                zms.opening_balance, zms.additions,
                (zms.opening_balance + zms.additions) AS stock_balance,
                zms.deductions,
                (zms.opening_balance + zms.additions - zms.deductions) AS calculated_closing,
                zms.closing_balance, zms.beneficiaries
         FROM zone_monthly_stock zms
         INNER JOIN items i ON i.id = zms.item_id
         WHERE zms.zone_id = ? AND zms.year = ? AND zms.month = ?
         ORDER BY i.category, i.item_name"
    );
    $rowsStmt->execute([
        (int) $report['zone_id'],
        (int) $report['year'],
        (int) $report['month'],
    ]);
    $reportRows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Monthly monitoring list.
$listStmt = $conn->prepare(
    "SELECT z.id AS zone_id, z.name AS zone_name,
            ms.id AS submission_id, ms.status,
            ms.submitted_at, ms.updated_at,
            COALESCE(stock.item_count, 0) AS item_count
     FROM zones z
     LEFT JOIN monthly_submissions ms
         ON ms.zone_id = z.id AND ms.year = ? AND ms.month = ?
     LEFT JOIN (
         SELECT zone_id, year, month, COUNT(*) AS item_count
         FROM zone_monthly_stock
         GROUP BY zone_id, year, month
     ) stock
         ON stock.zone_id = z.id AND stock.year = ? AND stock.month = ?
     ORDER BY z.name"
);
$listStmt->execute([$year, $month, $year, $month]);
$zones = $listStmt->fetchAll(PDO::FETCH_ASSOC);

$totalZones = count($zones);
$submittedCount = 0;
$draftCount = 0;
$pendingCount = 0;

foreach ($zones as $zoneRow) {
    if (($zoneRow['status'] ?? null) === 'submitted') {
        $submittedCount++;
    } elseif (($zoneRow['status'] ?? null) === 'draft') {
        $draftCount++;
    } else {
        $pendingCount++;
    }
}

$completionPercentage = $totalZones > 0
    ? (int) round(($submittedCount / $totalZones) * 100)
    : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Monthly Submission Monitoring | Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f3f7f2; color: #263b2d; font-family: Arial, sans-serif; }
        .topbar { background: #14532d; color: white; padding: 18px 0; }
        .brand { font-size: 21px; font-weight: 700; }
        .page-container { max-width: 1250px; margin: 35px auto; }
        .panel, .stat-card { background: white; border: 1px solid #e1eade; border-radius: 12px; padding: 22px; box-shadow: 0 3px 12px rgba(0,0,0,.04); }
        .stat-label { color: #68776b; font-size: 13px; }
        .stat-value { color: #14532d; font-size: 27px; font-weight: 700; margin-top: 6px; }
        .status-badge { display: inline-block; padding: 6px 11px; border-radius: 20px; font-size: 11px; font-weight: 700; text-transform: uppercase; }
        .status-submitted { background: #d1e7dd; color: #0f5132; }
        .status-draft { background: #fff3cd; color: #664d03; }
        .status-pending { background: #f8d7da; color: #842029; }
        .table th { background: #eaf3eb; color: #14532d; white-space: nowrap; font-size: 13px; }
        .table td { vertical-align: middle; font-size: 14px; }
        .section-title { color: #14532d; font-weight: 700; }
        .report-table { min-width: 1250px; }
        /* Keep the expiry highlight visible even with Bootstrap table hover. */
        .report-table tbody tr.table-danger > td,
        .report-table tbody tr.table-danger:hover > td { background-color: #f8d7da !important; }
        @media print {
            .topbar, .no-print, footer { display: none !important; }
            body { background: white; }
            .panel { box-shadow: none; border: none; }
            .page-container { max-width: 100%; margin: 0; }
            .table { font-size: 10px; }
            @page { size: landscape; margin: 10mm; }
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
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">Dashboard</a>
            <form method="POST" action="../auth/logout.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button type="submit" class="btn btn-light btn-sm">Logout</button>
            </form>
        </div>
    </div>
</header>

<main class="page-container container">
<?php if ($report): ?>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4 no-print">
        <div>
            <a href="submissions.php?month=<?= $month ?>&amp;year=<?= $year ?>" class="text-success text-decoration-none">← Back to Submission Monitoring</a>
            <h3 class="section-title mt-2 mb-1">Zone Monthly Stock Report</h3>
            <div class="text-muted">
                <?= e($report['zone_name']) ?> |
                <?= e(date('F Y', mktime(0, 0, 0, (int) $report['month'], 1, (int) $report['year']))) ?>
            </div>
        </div>
        <button type="button" class="btn btn-success" onclick="window.print()">Print Report</button>
    </div>

    <section class="panel mb-4">
        <div class="d-flex justify-content-between flex-wrap gap-2">
            <div>
                <strong>Zone:</strong> <?= e($report['zone_name']) ?><br>
                <strong>Reporting Period:</strong>
                <?= e(date('F Y', mktime(0, 0, 0, (int) $report['month'], 1, (int) $report['year']))) ?>
            </div>
            <div>
                <strong>Submission Status:</strong>
                <?php if ($report['status'] === 'submitted'): ?>
                    <span class="status-badge status-submitted">Submitted</span>
                <?php else: ?>
                    <span class="status-badge status-draft">Draft</span>
                <?php endif; ?>
                <br>
                <strong>Submitted At:</strong>
                <?= !empty($report['submitted_at']) ? e(date('d M Y, h:i A', strtotime($report['submitted_at']))) : 'Not submitted' ?>
            </div>
        </div>
    </section>

    <section class="panel">
        <h5 class="section-title mb-3">Detailed Stock Register</h5>
        <?php if (!$reportRows): ?>
            <div class="alert alert-warning">No stock entries are available for this report.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-bordered table-hover report-table">
                    <thead>
                    <tr>
                        <th>Name of Input</th><th>Unit</th><th>Rate</th><th>Opening Balance</th>
                        <th>Receipt During Month</th><th>Stock Balance</th><th>Issued During Month</th>
                        <th>Progressive Issued</th><th>Closing Balance</th><th>Beneficiaries During Month</th>
                        <th>Beneficiaries Previous Months</th><th>Progressive Beneficiaries</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($reportRows as $row): ?>
                        <?php
                        $itemId = (int) $row['item_id'];
                        $previous = $previousTotalsByItem[$itemId] ?? ['issued' => 0.0, 'beneficiaries' => 0];
                        $currentIssued = (float) $row['deductions'];
                        $currentBeneficiaries = (int) $row['beneficiaries'];
                        $progressiveIssued = $previous['issued'] + $currentIssued;
                        $progressiveBeneficiaries = $previous['beneficiaries'] + $currentBeneficiaries;
                        $rowClass = stockExpiryRowClass(
                            isset($row['expiry_date']) ? (string) $row['expiry_date'] : null,
                            (float) $row['closing_balance']
                        );
                        ?>
                        <tr class="<?= e($rowClass) ?>">
                            <td><?= e($row['item_name']) ?></td>
                            <td><?= e($row['unit']) ?></td>
                            <td><?= number_format((float) $row['rate'], 2) ?></td>
                            <td><?= number_format((float) $row['opening_balance'], 2) ?></td>
                            <td><?= number_format((float) $row['additions'], 2) ?></td>
                            <td><?= number_format((float) $row['stock_balance'], 2) ?></td>
                            <td><?= number_format($currentIssued, 2) ?></td>
                            <td><?= number_format($progressiveIssued, 2) ?></td>
                            <td><?= number_format((float) $row['closing_balance'], 2) ?></td>
                            <td><?= number_format($currentBeneficiaries) ?></td>
                            <td><?= number_format((int) $previous['beneficiaries']) ?></td>
                            <td><?= number_format($progressiveBeneficiaries) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="small text-muted mt-3">
                Rows are highlighted light red when the recorded expiry date has passed or is within the next 30 days, provided closing stock is positive.
                Progressive figures are calculated item-wise from earlier submitted months plus the current report month.
                Draft reports are displayed for review but are not official submissions.
            </div>
        <?php endif; ?>
    </section>

<?php else: ?>
    <div class="mb-4">
        <h3 class="section-title">Monthly Submission Monitoring</h3>
        <p class="text-muted mb-0">Monitor monthly stock report submissions from all registered zones.</p>
    </div>

    <section class="panel mb-4 no-print">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label" for="month">Reporting Month</label>
                <select id="month" name="month" class="form-select">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $month === $m ? 'selected' : '' ?>><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="year">Reporting Year</label>
                <input id="year" type="number" name="year" class="form-control" min="2000" max="2100" value="<?= $year ?>">
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-success w-100">View Reports</button>
            </div>
        </form>
    </section>

    <div class="mb-3"><h5 class="section-title">Reporting Period: <?= e($monthName . ' ' . $year) ?></h5></div>

    <div class="row g-3 mb-4">
        <div class="col-md-3"><div class="stat-card"><div class="stat-label">Total Zones</div><div class="stat-value"><?= $totalZones ?></div></div></div>
        <div class="col-md-3"><div class="stat-card"><div class="stat-label">Submitted</div><div class="stat-value text-success"><?= $submittedCount ?></div></div></div>
        <div class="col-md-3"><div class="stat-card"><div class="stat-label">Draft</div><div class="stat-value text-warning"><?= $draftCount ?></div></div></div>
        <div class="col-md-3"><div class="stat-card"><div class="stat-label">Pending</div><div class="stat-value text-danger"><?= $pendingCount ?></div></div></div>
    </div>

    <section class="panel mb-4">
        <div class="d-flex justify-content-between mb-2"><strong>Submission Completion</strong><strong><?= $completionPercentage ?>%</strong></div>
        <div class="progress" style="height: 12px;">
            <div class="progress-bar bg-success" role="progressbar" style="width: <?= $completionPercentage ?>%" aria-valuenow="<?= $completionPercentage ?>" aria-valuemin="0" aria-valuemax="100"></div>
        </div>
        <?php if ($pendingCount > 0 || $draftCount > 0): ?>
            <div class="alert alert-warning mt-3 mb-0">Reporting is incomplete. Do not treat this month's consolidated figures as final until all required zones have submitted.</div>
        <?php else: ?>
            <div class="alert alert-success mt-3 mb-0">All registered zones have submitted their reports for this period.</div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h5 class="section-title mb-3">Zone-wise Submission Status</h5>
        <div class="table-responsive">
            <table class="table table-bordered table-hover">
                <thead><tr><th>Sl. No.</th><th>Zone Name</th><th>Status</th><th>Items Recorded</th><th>Last Updated</th><th>Submitted At</th><th>Action</th></tr></thead>
                <tbody>
                <?php if (!$zones): ?>
                    <tr><td colspan="7" class="text-center text-muted">No zones have been registered.</td></tr>
                <?php else: ?>
                    <?php foreach ($zones as $index => $zoneRow): ?>
                        <?php $zoneStatus = $zoneRow['status'] ?? 'pending'; ?>
                        <tr>
                            <td><?= $index + 1 ?></td>
                            <td><strong><?= e($zoneRow['zone_name']) ?></strong></td>
                            <td>
                                <?php if ($zoneStatus === 'submitted'): ?>
                                    <span class="status-badge status-submitted">Submitted</span>
                                <?php elseif ($zoneStatus === 'draft'): ?>
                                    <span class="status-badge status-draft">Draft</span>
                                <?php else: ?>
                                    <span class="status-badge status-pending">Pending</span>
                                <?php endif; ?>
                            </td>
                            <td><?= (int) $zoneRow['item_count'] ?></td>
                            <td><?= !empty($zoneRow['updated_at']) ? e(date('d M Y, h:i A', strtotime($zoneRow['updated_at']))) : '—' ?></td>
                            <td><?= !empty($zoneRow['submitted_at']) ? e(date('d M Y, h:i A', strtotime($zoneRow['submitted_at']))) : '—' ?></td>
                            <td>
                                <?php if (!empty($zoneRow['submission_id'])): ?>
                                    <a class="btn btn-sm btn-outline-success" href="submissions.php?month=<?= $month ?>&amp;year=<?= $year ?>&amp;view=<?= (int) $zoneRow['submission_id'] ?>">View Report</a>
                                <?php else: ?>
                                    <span class="text-muted small">No report yet</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
</main>

<footer class="text-center text-muted py-4">Agriculture Inventory Management System</footer>
</body>
</html>
