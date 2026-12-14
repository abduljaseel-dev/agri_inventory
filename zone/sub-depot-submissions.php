<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('zone');

$user = current_user();

$userId = (int)$user['id'];
$zoneId = (int)$user['zone_id'];

if ($userId < 1 || $zoneId < 1) {
    exit('Invalid Zone account.');
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| Selected reporting month
|--------------------------------------------------------------------------
*/

$selectedMonth = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT);
$selectedYear = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);

if (
    $selectedMonth === false ||
    $selectedMonth === null ||
    $selectedMonth < 1 ||
    $selectedMonth > 12
) {
    $selectedMonth = (int)date('n');
}

if (
    $selectedYear === false ||
    $selectedYear === null ||
    $selectedYear < 2000 ||
    $selectedYear > 2100
) {
    $selectedYear = (int)date('Y');
}

/*
|--------------------------------------------------------------------------
| Load selected submitted return
|--------------------------------------------------------------------------
*/

$viewId = filter_input(INPUT_GET, 'view', FILTER_VALIDATE_INT);

$report = null;
$reportItems = [];

if ($viewId !== false && $viewId !== null && $viewId > 0) {

    $reportStmt = $conn->prepare("
        SELECT
            s.id,
            s.sub_depot_id,
            s.year,
            s.month,
            s.status,
            s.submitted_at,
            sd.name AS sub_depot_name
        FROM sub_depot_monthly_submissions s
        INNER JOIN sub_depots sd
            ON sd.id = s.sub_depot_id
        WHERE s.id = ?
          AND sd.zone_id = ?
          AND s.status = 'submitted'
        LIMIT 1
    ");

    $reportStmt->execute([
        $viewId,
        $zoneId
    ]);

    $report = $reportStmt->fetch(PDO::FETCH_ASSOC);

    if ($report) {

        $reportYear = (int)$report['year'];
        $reportMonth = (int)$report['month'];
        $reportSubDepotId = (int)$report['sub_depot_id'];

        /*
         * Calculate progressive issued quantity and beneficiaries
         * using earlier submitted returns of this same Sub-depot.
         */

        $itemsStmt = $conn->prepare("
            SELECT
                i.category,
                i.item_name,
                i.unit,

                s.rate,
                s.opening_balance,
                s.additions,
                s.expiry_date,

                (s.opening_balance + s.additions) AS stock_balance,

                s.deductions,

                (
                    COALESCE((
                        SELECT SUM(ps.deductions)
                        FROM sub_depot_monthly_stock ps
                        INNER JOIN sub_depot_monthly_submissions psub
                            ON psub.id = ps.submission_id
                        WHERE psub.sub_depot_id = ?
                          AND psub.status = 'submitted'
                          AND (
                                psub.year < ?
                                OR (
                                    psub.year = ?
                                    AND psub.month < ?
                                )
                          )
                          AND ps.item_id = s.item_id
                    ), 0) + s.deductions
                ) AS progressive_issued,

                s.closing_balance,

                s.beneficiaries,

                COALESCE((
                    SELECT SUM(pb.beneficiaries)
                    FROM sub_depot_monthly_stock pb
                    INNER JOIN sub_depot_monthly_submissions psub2
                        ON psub2.id = pb.submission_id
                    WHERE psub2.sub_depot_id = ?
                      AND psub2.status = 'submitted'
                      AND (
                            psub2.year < ?
                            OR (
                                psub2.year = ?
                                AND psub2.month < ?
                            )
                      )
                      AND pb.item_id = s.item_id
                ), 0) AS beneficiaries_previous

            FROM sub_depot_monthly_stock s
            INNER JOIN items i ON i.id = s.item_id

            WHERE s.submission_id = ?

            ORDER BY i.category ASC, i.item_name ASC
        ");

        $itemsStmt->execute([
            $reportSubDepotId,
            $reportYear,
            $reportYear,
            $reportMonth,

            $reportSubDepotId,
            $reportYear,
            $reportYear,
            $reportMonth,

            (int)$report['id']
        ]);

        $reportItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

/*
|--------------------------------------------------------------------------
| Load all Sub-depots and their selected-month status
|--------------------------------------------------------------------------
*/

$subDepotStmt = $conn->prepare("
    SELECT
        sd.id,
        sd.name,
        u.is_active,
        s.id AS submission_id,
        s.status AS submission_status,
        s.submitted_at

    FROM sub_depots sd

    LEFT JOIN users u
        ON u.sub_depot_id = sd.id
       AND u.role = 'sub_depo'

    LEFT JOIN sub_depot_monthly_submissions s
        ON s.sub_depot_id = sd.id
       AND s.year = ?
       AND s.month = ?

    WHERE sd.zone_id = ?

    ORDER BY sd.name ASC
");

$subDepotStmt->execute([
    $selectedYear,
    $selectedMonth,
    $zoneId
]);

$subDepots = $subDepotStmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Calculate submission summary
|--------------------------------------------------------------------------
*/

$totalSubDepots = count($subDepots);
$submittedCount = 0;
$draftCount = 0;
$awaitingCount = 0;

foreach ($subDepots as $subDepot) {

    if ($subDepot['submission_status'] === 'submitted') {
        $submittedCount++;
    } elseif ($subDepot['submission_status'] === 'draft') {
        $draftCount++;
    } else {
        $awaitingCount++;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Sub-depot Submissions | Zone</title>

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
            padding: 16px 0;
        }

        .page-title {
            color: #14532d;
            font-weight: 700;
        }

        .main-card {
            background: white;
            border: 1px solid #e1ebe2;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .04);
        }

        .summary-card {
            background: white;
            border: 1px solid #e1ebe2;
            border-radius: 10px;
            padding: 18px;
            height: 100%;
        }

        .summary-number {
            font-size: 26px;
            font-weight: 700;
            color: #14532d;
        }

        .table th {
            background: #e8f5eb;
            color: #14532d;
            white-space: nowrap;
            font-size: 13px;
        }

        .table td {
            vertical-align: middle;
        }

        .report-table {
            min-width: 1450px;
        }

        @media print {
            @page {
                size: landscape;
                margin: 10mm;
            }

            .topbar,
            .no-print,
            .page-heading,
            .history-section,
            .footer,
            .summary-section {
                display: none !important;
            }

            body {
                background: white;
            }

            .main-card {
                border: none;
                box-shadow: none;
                padding: 0;
            }

            .report-table {
                min-width: 0;
                width: 100%;
            }

            .table th,
            .table td {
                font-size: 9px;
                padding: 4px;
            }

            .table-responsive {
                overflow: visible !important;
            }
        }
    </style>
</head>

<body>

<header class="topbar no-print">
    <div class="container d-flex justify-content-between align-items-center flex-wrap gap-2">

        <div>
            <strong>AGRICULTURE INVENTORY MANAGEMENT</strong>
            <div class="small opacity-75">
                Zone Sub-depot Monitoring
            </div>
        </div>

        <a href="dashboard.php" class="btn btn-sm btn-outline-light">
            Dashboard
        </a>

    </div>
</header>

<main class="container-fluid px-3 px-lg-4 py-4">

    <div class="page-heading mb-4">

        <h3 class="page-title mb-1">
            Sub-depot Monthly Submissions
        </h3>

        <div class="text-muted">
            Monitor monthly returns received from your Sub-depots.
        </div>

    </div>

    <div class="main-card mb-4 no-print">

        <form method="GET" class="row g-3 align-items-end">

            <div class="col-md-4">

                <label class="form-label fw-semibold">
                    Reporting Month
                </label>

                <select name="month" class="form-select">

                    <?php for ($m = 1; $m <= 12; $m++): ?>

                        <option
                            value="<?= $m ?>"
                            <?= $selectedMonth === $m ? 'selected' : '' ?>
                        >
                            <?= h(date('F', mktime(0, 0, 0, $m, 1))) ?>
                        </option>

                    <?php endfor; ?>

                </select>

            </div>

            <div class="col-md-4">

                <label class="form-label fw-semibold">
                    Reporting Year
                </label>

                <input
                    type="number"
                    name="year"
                    class="form-control"
                    min="2000"
                    max="2100"
                    value="<?= $selectedYear ?>"
                    required
                >

            </div>

            <div class="col-md-4">

                <button type="submit" class="btn btn-success">
                    View Submissions
                </button>

                <a
                    href="sub-depot-submissions.php"
                    class="btn btn-outline-secondary"
                >
                    Current Month
                </a>

            </div>

        </form>

    </div>

    <?php if ($report): ?>

        <div class="main-card mb-4">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

                <div>
                    <h4 class="page-title mb-1">
                        Sub-depot Monthly Stock Return
                    </h4>

                    <div class="text-muted">
                        <?= h($report['sub_depot_name']) ?>
                        |
                        <?= h(date(
                            'F Y',
                            mktime(0, 0, 0, (int)$report['month'], 1, (int)$report['year'])
                        )) ?>
                    </div>
                </div>

                <div class="no-print d-flex gap-2">

                    <button
                        type="button"
                        class="btn btn-outline-success"
                        onclick="window.print()"
                    >
                        Print Report
                    </button>

                    <a
                        href="sub-depot-submissions.php?month=<?= $selectedMonth ?>&year=<?= $selectedYear ?>"
                        class="btn btn-secondary"
                    >
                        Back
                    </a>

                </div>

            </div>

            <div class="mb-3 small">

                <strong>Sub-depot:</strong>
                <?= h($report['sub_depot_name']) ?>
                <br>

                <strong>Reporting Month:</strong>
                <?= h(date(
                    'F Y',
                    mktime(0, 0, 0, (int)$report['month'], 1, (int)$report['year'])
                )) ?>
                <br>

                <strong>Status:</strong>
                Submitted
                <br>

                <strong>Submitted on:</strong>
                <?= !empty($report['submitted_at'])
                    ? h(date('d M Y, h:i A', strtotime($report['submitted_at'])))
                    : '-' ?>

            </div>

            <div class="table-responsive">

                <table class="table table-bordered table-hover report-table">

                    <thead>
                        <tr>
                            <th>Sl. No.</th>
                            <th>Name of the Input (with Category)</th>
                            <th>Unit</th>
                            <th>Rate</th>
                            <th>Opening Balance</th>
                            <th>Receipt during the month</th>
                            <th>Expiry Date (Optional)</th>
                            <th>Stock Balance</th>
                            <th>Issued during the month</th>
                            <th>Progressive Total (Issued)</th>
                            <th>Closing Balance</th>
                            <th>No. of Beneficiary during the month</th>
                            <th>No. of Beneficiary up to previous month</th>
                            <th>Progressive Total (Beneficiaries)</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$reportItems): ?>

                        <tr>
                            <td colspan="14" class="text-center text-muted">
                                No item entries found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($reportItems as $index => $item): ?>

                            <?php
                            $progressiveBeneficiaries =
                                (int)$item['beneficiaries_previous']
                                + (int)$item['beneficiaries'];
                            ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>
                                    <strong><?= h($item['item_name']) ?></strong>
                                    <div class="small text-muted">
                                        <?= h($item['category']) ?>
                                    </div>
                                </td>

                                <td><?= h($item['unit']) ?></td>

                                <td><?= number_format((float)$item['rate'], 2) ?></td>

                                <td><?= number_format((float)$item['opening_balance'], 2) ?></td>

                                <td><?= number_format((float)$item['additions'], 2) ?></td>

                                <td>
                                    <?= !empty($item['expiry_date'])
                                        ? h(date('d M Y', strtotime($item['expiry_date'])))
                                        : '-' ?>
                                </td>

                                <td><?= number_format((float)$item['stock_balance'], 2) ?></td>

                                <td><?= number_format((float)$item['deductions'], 2) ?></td>

                                <td><?= number_format((float)$item['progressive_issued'], 2) ?></td>

                                <td><?= number_format((float)$item['closing_balance'], 2) ?></td>

                                <td><?= number_format((int)$item['beneficiaries']) ?></td>

                                <td><?= number_format((int)$item['beneficiaries_previous']) ?></td>

                                <td><?= number_format($progressiveBeneficiaries) ?></td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    <?php elseif ($viewId): ?>

        <div class="alert alert-danger">
            The requested submitted return was not found or does not belong to your Zone.
        </div>

    <?php endif; ?>

    <section class="summary-section">

        <div class="row g-3 mb-4">

            <div class="col-md-3">
                <div class="summary-card">
                    <div class="text-muted small">Total Sub-depots</div>
                    <div class="summary-number"><?= $totalSubDepots ?></div>
                </div>
            </div>

            <div class="col-md-3">
                <div class="summary-card">
                    <div class="text-muted small">Submitted</div>
                    <div class="summary-number text-success"><?= $submittedCount ?></div>
                </div>
            </div>

            <div class="col-md-3">
                <div class="summary-card">
                    <div class="text-muted small">Draft</div>
                    <div class="summary-number text-warning"><?= $draftCount ?></div>
                </div>
            </div>

            <div class="col-md-3">
                <div class="summary-card">
                    <div class="text-muted small">Awaiting Submission</div>
                    <div class="summary-number text-danger"><?= $awaitingCount ?></div>
                </div>
            </div>

        </div>

    </section>

    <section class="history-section">

        <div class="main-card">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

                <div>
                    <h5 class="page-title mb-1">
                        Sub-depot Submission Status
                    </h5>

                    <div class="text-muted small">
                        Reporting period:
                        <?= h(date(
                            'F Y',
                            mktime(0, 0, 0, $selectedMonth, 1, $selectedYear)
                        )) ?>
                    </div>
                </div>

            </div>

            <div class="table-responsive">

                <table class="table table-bordered table-hover align-middle">

                    <thead>
                        <tr>
                            <th>Sl. No.</th>
                            <th>Sub-depot Name</th>
                            <th>Account Status</th>
                            <th>Submission Status</th>
                            <th>Submitted At</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$subDepots): ?>

                        <tr>
                            <td colspan="6" class="text-center text-muted py-4">
                                No Sub-depots have been created under this Zone.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($subDepots as $index => $subDepot): ?>

                            <?php
                            $isActive = (int)$subDepot['is_active'] === 1;

                            if ($subDepot['submission_status'] === 'submitted') {
                                $submissionText = 'Submitted';
                                $submissionClass = 'success';
                            } elseif ($subDepot['submission_status'] === 'draft') {
                                $submissionText = 'Draft';
                                $submissionClass = 'warning';
                            } else {
                                $submissionText = 'Awaiting Submission';
                                $submissionClass = 'danger';
                            }
                            ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>
                                    <strong><?= h($subDepot['name']) ?></strong>
                                </td>

                                <td>
                                    <?php if ($isActive): ?>
                                        <span class="badge text-bg-success">
                                            Active
                                        </span>
                                    <?php else: ?>
                                        <span class="badge text-bg-secondary">
                                            Inactive
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="badge text-bg-<?= h($submissionClass) ?>">
                                        <?= h($submissionText) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= !empty($subDepot['submitted_at'])
                                        ? h(date(
                                            'd M Y, h:i A',
                                            strtotime($subDepot['submitted_at'])
                                        ))
                                        : '-' ?>
                                </td>

                                <td>

                                    <?php if (
                                        $subDepot['submission_status'] === 'submitted'
                                        && !empty($subDepot['submission_id'])
                                    ): ?>

                                        <a
                                            href="sub-depot-submissions.php?month=<?= $selectedMonth ?>&year=<?= $selectedYear ?>&view=<?= (int)$subDepot['submission_id'] ?>"
                                            class="btn btn-sm btn-outline-success"
                                        >
                                            View Return
                                        </a>

                                    <?php else: ?>

                                        <span class="text-muted small">
                                            Not available
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </section>

    <div class="footer text-center text-muted small mt-4">
        Agriculture Inventory Management System
    </div>

</main>

</body>
</html>
