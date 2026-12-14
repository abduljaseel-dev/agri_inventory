<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../stock_row_style.php';

require_role('zone');

$user = current_user();
$zoneId = (int)$user['zone_id'];

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$viewId = filter_input(INPUT_GET, 'view', FILTER_VALIDATE_INT);

$report = null;
$reportRows = [];
$submissions = [];
$zone = ['name' => ''];

try {
    // Get only this user's assigned zone.
    $stmt = $conn->prepare("
        SELECT id, name
        FROM zones
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$zoneId]);
    $zone = $stmt->fetch();

    if (!$zone) {
        http_response_code(403);
        exit('Assigned zone not found.');
    }

    if ($viewId) {

        // Retrieve only a report belonging to this zone.
        $stmt = $conn->prepare("
            SELECT id, year, month, status, submitted_at
            FROM monthly_submissions
            WHERE id = ?
              AND zone_id = ?
            LIMIT 1
        ");
        $stmt->execute([$viewId, $zoneId]);
        $report = $stmt->fetch();

        if (!$report) {
            http_response_code(404);
            exit('Report not found or access denied.');
        }

        // Retrieve the report's item-wise stock records.
        $stmt = $conn->prepare("
            SELECT
                s.item_id,
                i.category,
                i.item_name,
                i.unit,
                s.rate,
                s.opening_balance,
                s.additions,
                s.deductions,
                s.closing_balance,
                s.expiry_date,
                s.beneficiaries
            FROM zone_monthly_stock s
            INNER JOIN items i
                ON i.id = s.item_id
            WHERE s.zone_id = ?
              AND s.year = ?
              AND s.month = ?
            ORDER BY i.category, i.item_name
        ");

        $stmt->execute([
            $zoneId,
            (int)$report['year'],
            (int)$report['month']
        ]);

        $reportRows = $stmt->fetchAll();

        // Calculate progressive totals up to this report's month.
        $progressiveStmt = $conn->prepare("
            SELECT
                s.item_id,
                COALESCE(SUM(s.deductions), 0) AS total_issued,
                COALESCE(SUM(s.beneficiaries), 0)
                    AS total_beneficiaries
            FROM zone_monthly_stock s
            INNER JOIN monthly_submissions m
                ON m.zone_id = s.zone_id
               AND m.year = s.year
               AND m.month = s.month
               AND m.status = 'submitted'
            WHERE s.zone_id = ?
              AND (
                    s.year < ?
                    OR (s.year = ? AND s.month <= ?)
                  )
            GROUP BY s.item_id
        ");

        $progressiveStmt->execute([
            $zoneId,
            (int)$report['year'],
            (int)$report['year'],
            (int)$report['month']
        ]);

        $progressiveTotals = [];

        foreach ($progressiveStmt->fetchAll() as $total) {
            $progressiveTotals[(int)$total['item_id']] = $total;
        }

        // Previous cumulative beneficiaries, before this report.
        $previousStmt = $conn->prepare("
            SELECT
                s.item_id,
                COALESCE(SUM(s.beneficiaries), 0)
                    AS previous_beneficiaries
            FROM zone_monthly_stock s
            INNER JOIN monthly_submissions m
                ON m.zone_id = s.zone_id
               AND m.year = s.year
               AND m.month = s.month
               AND m.status = 'submitted'
            WHERE s.zone_id = ?
              AND (
                    s.year < ?
                    OR (s.year = ? AND s.month < ?)
                  )
            GROUP BY s.item_id
        ");

        $previousStmt->execute([
            $zoneId,
            (int)$report['year'],
            (int)$report['year'],
            (int)$report['month']
        ]);

        $previousTotals = [];

        foreach ($previousStmt->fetchAll() as $total) {
            $previousTotals[(int)$total['item_id']] =
                (int)$total['previous_beneficiaries'];
        }

    } else {

        // List only this zone's monthly submissions.
        $stmt = $conn->prepare("
            SELECT
                id,
                year,
                month,
                status,
                submitted_at,
                created_at
            FROM monthly_submissions
            WHERE zone_id = ?
            ORDER BY year DESC, month DESC
        ");

        $stmt->execute([$zoneId]);
        $submissions = $stmt->fetchAll();
    }

} catch (Throwable $e) {

    error_log(
        'My submissions error: ' . $e->getMessage()
    );

    http_response_code(500);
    exit('Unable to load submissions. Please contact the administrator.');
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Submissions | Agriculture Stock Management</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <style>
        body {
            background: #f3f7f2;
            color: #26372b;
            font-family: Arial, sans-serif;
        }

        .topbar {
            background: #176b3a;
            color: #fff;
            padding: 17px 0;
        }

        .brand {
            font-size: 18px;
            font-weight: 700;
        }

        .page-title {
            color: #174d2d;
            font-weight: 700;
        }

        .subtitle {
            color: #718174;
        }

        .panel {
            background: #fff;
            border: 1px solid #e1eae1;
            border-radius: 12px;
            padding: 22px;
            box-shadow: 0 3px 12px rgba(25, 70, 40, .04);
        }

        .table thead th {
            background: #eaf3eb;
            color: #285538;
            font-size: 13px;
            white-space: nowrap;
        }

        .table td {
            vertical-align: middle;
            font-size: 14px;
        }

        .status-submitted {
            color: #176b3a;
            background: #e5f5e9;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
        }

        .status-draft {
            color: #946200;
            background: #fff4d6;
            padding: 6px 11px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
        }

        .btn-agri {
            background: #176b3a;
            color: #fff;
            border: none;
        }

        .btn-agri:hover {
            background: #10552d;
            color: #fff;
        }

        .footer {
            color: #829084;
            font-size: 12px;
            padding: 25px 0;
        }

        .report-heading {
            text-align: center;
            margin-bottom: 25px;
        }

        .report-heading h3 {
            color: #174d2d;
            font-weight: 700;
        }

        .report-meta {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin: 20px 0;
        }

        .report-table {
            min-width: 1250px;
        }

        .report-table th,
        .report-table td {
            text-align: center;
            vertical-align: middle;
            font-size: 12px;
        }

        .report-table th {
            background: #eaf3eb;
        }

        /* Light red highlight for expired or soon-to-expire stock. */
        .report-table tbody tr.table-danger > td {
            background-color: #f8d7da !important;
        }

        @media print {
            body {
                background: #fff;
            }

            .no-print,
            .topbar,
            .footer {
                display: none !important;
            }

            .panel {
                border: none;
                box-shadow: none;
                padding: 0;
            }

            .table-responsive {
                overflow: visible !important;
            }

            .report-table {
                min-width: 0;
                width: 100%;
            }

            .report-table th,
            .report-table td {
                font-size: 8px;
                padding: 4px;
            }

            @page {
                size: landscape;
                margin: 10mm;
            }
        }
    </style>
</head>

<body>

<header class="topbar no-print">
    <div class="container d-flex justify-content-between align-items-center">
        <div>
            <div class="brand">AGRICULTURE STOCK MANAGEMENT</div>
            <small>My Monthly Submissions</small>
        </div>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            Back to Dashboard
        </a>
    </div>
</header>

<main class="container-fluid px-lg-4 py-4">

<?php if (!$viewId): ?>

    <div class="mb-4">
        <h3 class="page-title">My Submissions</h3>

        <p class="subtitle">
            Zone: <strong><?= e($zone['name']) ?></strong>.
            View your monthly reports and submission history.
        </p>
    </div>

    <div class="panel">

        <h5 class="page-title mb-3">
            Monthly Report History
        </h5>

        <div class="table-responsive">
            <table class="table table-bordered table-hover">

                <thead>
                    <tr>
                        <th>#</th>
                        <th>Reporting Month</th>
                        <th>Year</th>
                        <th>Status</th>
                        <th>Submitted Date</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($submissions)): ?>

                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">
                            No monthly reports found.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($submissions as $index => $submission): ?>

                        <tr>
                            <td><?= $index + 1 ?></td>

                            <td>
                                <?= e(date(
                                    'F',
                                    mktime(
                                        0,
                                        0,
                                        0,
                                        (int)$submission['month'],
                                        1
                                    )
                                )) ?>
                            </td>

                            <td>
                                <?= (int)$submission['year'] ?>
                            </td>

                            <td>
                                <?php if ($submission['status'] === 'submitted'): ?>
                                    <span class="status-submitted">
                                        SUBMITTED
                                    </span>
                                <?php else: ?>
                                    <span class="status-draft">
                                        DRAFT
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= $submission['submitted_at']
                                    ? e(date(
                                        'd M Y, h:i A',
                                        strtotime($submission['submitted_at'])
                                    ))
                                    : 'Not submitted' ?>
                            </td>

                            <td>
                                <a
                                    href="my-submissions.php?view=<?= (int)$submission['id'] ?>"
                                    class="btn btn-sm btn-outline-success"
                                >
                                    View Report
                                </a>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>
            </table>
        </div>

    </div>

<?php else: ?>

    <div class="no-print d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">

        <a
            href="my-submissions.php"
            class="btn btn-outline-success"
        >
            &larr; Back to My Submissions
        </a>

        <button
            type="button"
            id="printReport"
            class="btn btn-agri"
        >
            Print Report
        </button>

    </div>

    <div class="panel">

        <div class="report-heading">
            <h3>MONTHLY STOCK REPORT</h3>

            <div class="fw-semibold">
                AGRICULTURE STOCK MANAGEMENT SYSTEM
            </div>

            <div class="subtitle">
                <?= e($zone['name']) ?>
            </div>
        </div>

        <div class="report-meta">

            <div>
                <strong>Reporting Month:</strong>

                <?= e(date(
                    'F',
                    mktime(
                        0,
                        0,
                        0,
                        (int)$report['month'],
                        1
                    )
                )) ?>

                <?= (int)$report['year'] ?>
            </div>

            <div>
                <strong>Status:</strong>
                <?= e(strtoupper($report['status'])) ?>
            </div>

            <div>
                <strong>Submitted At:</strong>

                <?= $report['submitted_at']
                    ? e(date(
                        'd M Y, h:i A',
                        strtotime($report['submitted_at'])
                    ))
                    : 'Not submitted' ?>
            </div>

        </div>

        <?php if ($report['status'] !== 'submitted'): ?>

            <div class="alert alert-warning no-print">
                This is a draft report. It is not an officially submitted report.
            </div>

        <?php endif; ?>

        <div class="table-responsive">
            <table class="table table-bordered report-table">

                <thead>
                    <tr>
                        <th>Name of the Input</th>
                        <th>Unit</th>
                        <th>Rate</th>
                        <th>Opening Balance</th>
                        <th>Receipt during the month</th>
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

                <?php if (empty($reportRows)): ?>

                    <tr>
                        <td colspan="12">
                            No stock records found for this report.
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($reportRows as $row): ?>

                        <?php
                            $itemId = (int)$row['item_id'];

                            $opening = (float)$row['opening_balance'];
                            $receipt = (float)$row['additions'];
                            $issued = (float)$row['deductions'];
                            $beneficiaries = (int)$row['beneficiaries'];

                            $stockBalance = $opening + $receipt;
                            $closing = (float)$row['closing_balance'];
                            $expiryDate = $row['expiry_date'] ?? null;

                            $totals = $progressiveTotals[$itemId] ?? [
                                'total_issued' => 0,
                                'total_beneficiaries' => 0
                            ];

                            $previousBen =
                                $previousTotals[$itemId] ?? 0;

                            // Apply shared expiry row styling.
                            $rowExpiryClass = stockExpiryRowClass(
                                $expiryDate,
                                $closing
                            );
                        ?>

                        <tr class="<?= e($rowExpiryClass) ?>">

                            <td>
                                <?= e($row['item_name']) ?>

                                <small class="d-block text-muted">
                                    <?= e($row['category']) ?>
                                </small>
                            </td>

                            <td>
                                <?= e($row['unit']) ?>
                            </td>

                            <td>
                                <?= number_format(
                                    (float)$row['rate'],
                                    2
                                ) ?>
                            </td>

                            <td>
                                <?= number_format($opening, 2) ?>
                            </td>

                            <td>
                                <?= number_format($receipt, 2) ?>
                            </td>

                            <td>
                                <?= number_format($stockBalance, 2) ?>
                            </td>

                            <td>
                                <?= number_format($issued, 2) ?>
                            </td>

                            <td>
                                <?= number_format(
                                    (float)$totals['total_issued'],
                                    2
                                ) ?>
                            </td>

                            <td>
                                <?= number_format($closing, 2) ?>
                            </td>

                            <td>
                                <?= number_format($beneficiaries) ?>
                            </td>

                            <td>
                                <?= number_format($previousBen) ?>
                            </td>

                            <td>
                                <?= number_format(
                                    (int)$totals['total_beneficiaries']
                                ) ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>
            </table>
        </div>

        <div class="mt-4">
            <strong>Calculation Note:</strong>

            Stock Balance = Opening Balance + Receipt.

            Closing Balance = Stock Balance − Issued.

            Progressive Issued and Progressive Beneficiaries include
            cumulative figures from submitted reports up to this reporting month.
        </div>

        <div class="row mt-5">

            <div class="col-6">
                <strong>Prepared By:</strong>
                <?= e($user['username']) ?>
            </div>

            <div class="col-6 text-end">
                <strong>Authorized Signature</strong>
                <br><br>
                __________________________
            </div>

        </div>

    </div>

<?php endif; ?>

    <div class="footer text-center no-print">
        Agriculture Stock Management System
    </div>

</main>

<script>
const printButton = document.getElementById('printReport');

if (printButton) {
    printButton.addEventListener('click', function () {
        window.print();
    });
}
</script>

</body>
</html>
