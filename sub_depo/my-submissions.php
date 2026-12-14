<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('sub_depo');

$user = current_user();

$userId = (int)$user['id'];
$zoneId = (int)$user['zone_id'];
$subDepotId = (int)$user['sub_depot_id'];

if ($userId < 1 || $zoneId < 1 || $subDepotId < 1) {
    exit('Invalid Sub-depot account.');
}

require_sub_depot_access($subDepotId);

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| Verify Sub-depot account
|--------------------------------------------------------------------------
*/

$accountStmt = $conn->prepare("
    SELECT sd.name, z.name AS zone_name
    FROM sub_depots sd
    INNER JOIN zones z ON z.id = sd.zone_id
    INNER JOIN users u ON u.sub_depot_id = sd.id
    WHERE sd.id = ?
      AND sd.zone_id = ?
      AND u.id = ?
      AND u.role = 'sub_depo'
      AND u.is_active = 1
    LIMIT 1
");

$accountStmt->execute([
    $subDepotId,
    $zoneId,
    $userId
]);

$account = $accountStmt->fetch(PDO::FETCH_ASSOC);

if (!$account) {
    exit('Sub-depot account is inactive or unavailable.');
}

/*
|--------------------------------------------------------------------------
| Load selected report
|--------------------------------------------------------------------------
*/

$viewId = filter_input(INPUT_GET, 'view', FILTER_VALIDATE_INT);

$report = null;
$reportItems = [];

if ($viewId !== false && $viewId !== null && $viewId > 0) {

    $reportStmt = $conn->prepare("
        SELECT
            id,
            year,
            month,
            status,
            submitted_at,
            created_at
        FROM sub_depot_monthly_submissions
        WHERE id = ?
          AND sub_depot_id = ?
        LIMIT 1
    ");

    $reportStmt->execute([
        $viewId,
        $subDepotId
    ]);

    $report = $reportStmt->fetch(PDO::FETCH_ASSOC);

    if ($report) {

        $reportYear = (int)$report['year'];
        $reportMonth = (int)$report['month'];

        /*
         * Progressive figures are calculated only from earlier
         * submitted reports belonging to this Sub-depot.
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
            $subDepotId,
            $reportYear,
            $reportYear,
            $reportMonth,

            $subDepotId,
            $reportYear,
            $reportYear,
            $reportMonth,

            $viewId
        ]);

        $reportItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

/*
|--------------------------------------------------------------------------
| Load submission history
|--------------------------------------------------------------------------
*/

$historyStmt = $conn->prepare("
    SELECT
        id,
        year,
        month,
        status,
        submitted_at,
        created_at
    FROM sub_depot_monthly_submissions
    WHERE sub_depot_id = ?
    ORDER BY year DESC, month DESC
");

$historyStmt->execute([$subDepotId]);

$submissions = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

$statusLabels = [
    'submitted' => ['Submitted', 'success'],
    'draft' => ['Draft', 'warning']
];

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Submissions | Sub-depot</title>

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

        .table th {
            background: #e8f5eb;
            color: #14532d;
            white-space: nowrap;
            font-size: 12px;
            vertical-align: middle;
        }

        .table td {
            vertical-align: middle;
            font-size: 13px;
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
            .footer {
                display: none !important;
            }

            body {
                background: white;
                color: black;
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

            .table {
                font-size: 9px;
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
                Sub-depot Monthly Reporting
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
            My Submissions
        </h3>

        <div class="text-muted">
            <?= h($account['name']) ?>
            |
            Zone: <?= h($account['zone_name']) ?>
        </div>

    </div>

    <?php if ($report): ?>

        <div class="main-card mb-4">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">

                <div>
                    <h4 class="page-title mb-1">
                        Monthly Stock Return
                    </h4>

                    <div class="text-muted">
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
                        href="my-submissions.php"
                        class="btn btn-secondary"
                    >
                        Back
                    </a>

                </div>

            </div>

            <div class="mb-3 small">
                <strong>Sub-depot:</strong>
                <?= h($account['name']) ?>
                <br>

                <strong>Zone:</strong>
                <?= h($account['zone_name']) ?>
                <br>

                <strong>Status:</strong>
                <?= h(ucfirst($report['status'])) ?>
                <br>

                <?php if (!empty($report['submitted_at'])): ?>
                    <strong>Submitted on:</strong>
                    <?= h(date(
                        'd M Y, h:i A',
                        strtotime($report['submitted_at'])
                    )) ?>
                <?php endif; ?>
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

                                <td>
                                    <?= number_format((float)$item['rate'], 2) ?>
                                </td>

                                <td>
                                    <?= number_format((float)$item['opening_balance'], 2) ?>
                                </td>

                                <td>
                                    <?= number_format((float)$item['additions'], 2) ?>
                                </td>

                                <td>
                                    <?= !empty($item['expiry_date'])
                                        ? h(date('d M Y', strtotime($item['expiry_date'])))
                                        : '-' ?>
                                </td>

                                <td>
                                    <?= number_format((float)$item['stock_balance'], 2) ?>
                                </td>

                                <td>
                                    <?= number_format((float)$item['deductions'], 2) ?>
                                </td>

                                <td>
                                    <?= number_format((float)$item['progressive_issued'], 2) ?>
                                </td>

                                <td>
                                    <?= number_format((float)$item['closing_balance'], 2) ?>
                                </td>

                                <td>
                                    <?= number_format((int)$item['beneficiaries']) ?>
                                </td>

                                <td>
                                    <?= number_format((int)$item['beneficiaries_previous']) ?>
                                </td>

                                <td>
                                    <?= number_format($progressiveBeneficiaries) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    <?php elseif ($viewId): ?>

        <div class="alert alert-danger">
            The requested monthly report was not found.
        </div>

    <?php endif; ?>

    <section class="history-section">

        <div class="main-card">

            <h5 class="page-title mb-3">
                Submission History
            </h5>

            <div class="table-responsive">

                <table class="table table-bordered table-hover align-middle">

                    <thead>
                        <tr>
                            <th>Sl. No.</th>
                            <th>Reporting Month</th>
                            <th>Status</th>
                            <th>Submitted At</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$submissions): ?>

                        <tr>
                            <td colspan="5" class="text-center text-muted py-4">
                                No monthly returns found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($submissions as $index => $submission): ?>

                            <?php
                            [$statusText, $statusClass] =
                                $statusLabels[$submission['status']]
                                ?? ['Unknown', 'secondary'];
                            ?>

                            <tr>

                                <td><?= $index + 1 ?></td>

                                <td>
                                    <?= h(date(
                                        'F Y',
                                        mktime(
                                            0,
                                            0,
                                            0,
                                            (int)$submission['month'],
                                            1,
                                            (int)$submission['year']
                                        )
                                    )) ?>
                                </td>

                                <td>
                                    <span class="badge text-bg-<?= h($statusClass) ?>">
                                        <?= h($statusText) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= !empty($submission['submitted_at'])
                                        ? h(date(
                                            'd M Y, h:i A',
                                            strtotime($submission['submitted_at'])
                                        ))
                                        : '-' ?>
                                </td>

                                <td>
                                    <a
                                        href="my-submissions.php?view=<?= (int)$submission['id'] ?>"
                                        class="btn btn-sm btn-outline-success"
                                    >
                                        View
                                    </a>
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
