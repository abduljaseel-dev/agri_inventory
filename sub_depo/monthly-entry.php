<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../stock_row_style.php';
require_once __DIR__ . '/../sub_depot_stock_batch_service.php';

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

$currentYear = (int)date('Y');
$currentMonth = (int)date('n');
$monthName = date('F');

$message = '';
$error = '';

$postedItems = is_array($_POST['items'] ?? null)
    ? $_POST['items']
    : [];

$items = [];
$submission = [];

/*
|--------------------------------------------------------------------------
| 1. Verify Sub-depot account
|--------------------------------------------------------------------------
*/

$accountStmt = $conn->prepare("
    SELECT
        sd.name,
        sd.zone_id,
        u.is_active
    FROM sub_depots sd
    INNER JOIN users u
        ON u.sub_depot_id = sd.id
    WHERE sd.id = ?
      AND sd.zone_id = ?
      AND u.id = ?
      AND u.role = 'sub_depo'
    LIMIT 1
");

$accountStmt->execute([
    $subDepotId,
    $zoneId,
    $userId
]);

$account = $accountStmt->fetch(PDO::FETCH_ASSOC);

if (!$account || (int)$account['is_active'] !== 1) {
    exit('Your Sub-depot account is inactive or unavailable.');
}

/*
|--------------------------------------------------------------------------
| 2. Create current month's submission
|--------------------------------------------------------------------------
*/

$createSubmission = $conn->prepare("
    INSERT IGNORE INTO sub_depot_monthly_submissions (
        sub_depot_id,
        year,
        month,
        status
    )
    VALUES (?, ?, ?, 'draft')
");

$createSubmission->execute([
    $subDepotId,
    $currentYear,
    $currentMonth
]);

/*
|--------------------------------------------------------------------------
| 3. Load submission
|--------------------------------------------------------------------------
*/

$submissionStmt = $conn->prepare("
    SELECT
        id,
        status,
        submitted_at
    FROM sub_depot_monthly_submissions
    WHERE sub_depot_id = ?
      AND year = ?
      AND month = ?
    LIMIT 1
");

$submissionStmt->execute([
    $subDepotId,
    $currentYear,
    $currentMonth
]);

$submission = $submissionStmt->fetch(PDO::FETCH_ASSOC);

if (!$submission) {
    exit('Unable to load the monthly submission.');
}

$submissionId = (int)$submission['id'];
$status = (string)$submission['status'];

/*
|--------------------------------------------------------------------------
| 4. Load catalogue, previous balances and progressive totals
|--------------------------------------------------------------------------
|
| Previous figures come only from this Sub-depot's earlier submitted
| monthly returns.
|
*/

function loadMonthlyItems(
    PDO $conn,
    int $subDepotId,
    int $year,
    int $month,
    int $submissionId
): array {

    $stmt = $conn->prepare("
        SELECT
            i.id AS item_id,
            i.category,
            i.item_name,
            i.unit,

            (
                SELECT sds.closing_balance
                FROM sub_depot_monthly_stock sds
                INNER JOIN sub_depot_monthly_submissions ps
                    ON ps.id = sds.submission_id
                WHERE ps.sub_depot_id = ?
                  AND ps.status = 'submitted'
                  AND sds.item_id = i.id
                  AND (
                      ps.year < ?
                      OR (
                          ps.year = ?
                          AND ps.month < ?
                      )
                  )
                ORDER BY ps.year DESC, ps.month DESC
                LIMIT 1
            ) AS previous_closing,

            (
                SELECT sds.id
                FROM sub_depot_monthly_stock sds
                INNER JOIN sub_depot_monthly_submissions ps
                    ON ps.id = sds.submission_id
                WHERE ps.sub_depot_id = ?
                  AND ps.status = 'submitted'
                  AND sds.item_id = i.id
                  AND (
                      ps.year < ?
                      OR (
                          ps.year = ?
                          AND ps.month < ?
                      )
                  )
                ORDER BY ps.year DESC, ps.month DESC
                LIMIT 1
            ) AS previous_stock_id,

            (
                SELECT COALESCE(SUM(sds.deductions), 0)
                FROM sub_depot_monthly_stock sds
                INNER JOIN sub_depot_monthly_submissions ps
                    ON ps.id = sds.submission_id
                WHERE ps.sub_depot_id = ?
                  AND ps.status = 'submitted'
                  AND sds.item_id = i.id
                  AND (
                      ps.year < ?
                      OR (
                          ps.year = ?
                          AND ps.month < ?
                      )
                  )
            ) AS previous_issued,

            (
                SELECT COALESCE(SUM(sds.beneficiaries), 0)
                FROM sub_depot_monthly_stock sds
                INNER JOIN sub_depot_monthly_submissions ps
                    ON ps.id = sds.submission_id
                WHERE ps.sub_depot_id = ?
                  AND ps.status = 'submitted'
                  AND sds.item_id = i.id
                  AND (
                      ps.year < ?
                      OR (
                          ps.year = ?
                          AND ps.month < ?
                      )
                  )
            ) AS previous_beneficiaries,

            current_stock.opening_balance,
            current_stock.additions,
            current_stock.expiry_date,
            current_stock.deductions,
            current_stock.rate,
            current_stock.beneficiaries,
            current_stock.id AS stock_row_id

        FROM items i

        LEFT JOIN sub_depot_monthly_stock current_stock
            ON current_stock.item_id = i.id
           AND current_stock.submission_id = ?

        ORDER BY
            i.category ASC,
            i.item_name ASC
    ");

    $params = [];

    // Previous closing balance.
    array_push($params, $subDepotId, $year, $year, $month);

    // Previous stock record.
    array_push($params, $subDepotId, $year, $year, $month);

    // Progressive issued quantity.
    array_push($params, $subDepotId, $year, $year, $month);

    // Progressive beneficiaries.
    array_push($params, $subDepotId, $year, $year, $month);

    // Current submission.
    $params[] = $submissionId;

    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$items = loadMonthlyItems(
    $conn,
    $subDepotId,
    $currentYear,
    $currentMonth,
    $submissionId
);

/*
|--------------------------------------------------------------------------
| 5. Save draft or submit monthly return
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {

        $error = 'Security token expired. Please refresh the page and try again.';

    } elseif ($status === 'submitted') {

        $error = 'This monthly return has already been submitted and is locked.';

    } else {

        $action = (string)($_POST['action'] ?? '');

        if (!in_array($action, ['save', 'submit'], true)) {

            $error = 'Invalid form action.';

        } else {

            $preparedRows = [];
            $validationErrors = [];

            /*
            |--------------------------------------------------------------------------
            | Validate all catalogue rows
            |--------------------------------------------------------------------------
            */

            foreach ($items as $item) {

                $itemId = (int)$item['item_id'];
                $input = $postedItems[$itemId] ?? null;

                if (!is_array($input)) {

                    $validationErrors[] =
                        'Missing information for ' .
                        $item['item_name'] . '.';

                    continue;
                }

                $opening = trim((string)(
                    $input['opening_balance']
                    ?? $item['opening_balance']
                    ?? $item['previous_closing']
                    ?? '0'
                ));

                $additions = trim((string)(
                    $input['additions'] ?? ''
                ));

                $deductions = trim((string)(
                    $input['deductions'] ?? ''
                ));

                $rate = trim((string)(
                    $input['rate'] ?? ''
                ));

                $beneficiaries = trim((string)(
                    $input['beneficiaries'] ?? '0'
                ));

                $expiryDate = trim((string)(
                    $input['expiry_date'] ?? ''
                ));

                $decimalPattern = '/^\d{1,10}(?:\.\d{1,2})?$/';

                foreach ([
                    'Opening balance' => $opening,
                    'Receipt' => $additions,
                    'Issued' => $deductions,
                    'Rate' => $rate
                ] as $field => $value) {

                    if (!preg_match($decimalPattern, $value)) {

                        $validationErrors[] =
                            $field . ' is invalid for ' .
                            $item['item_name'] . '.';
                    }
                }

                if (!preg_match('/^\d{1,9}$/', $beneficiaries)) {

                    $validationErrors[] =
                        'Beneficiaries are invalid for ' .
                        $item['item_name'] . '.';
                }

                if ($expiryDate !== '') {

                    $date = DateTime::createFromFormat(
                        '!Y-m-d',
                        $expiryDate
                    );

                    if (
                        !$date ||
                        $date->format('Y-m-d') !== $expiryDate
                    ) {

                        $validationErrors[] =
                            'Invalid expiry date for ' .
                            $item['item_name'] . '.';
                    }

                } else {

                    $expiryDate = null;
                }

                if (
                    preg_match($decimalPattern, $opening) &&
                    preg_match($decimalPattern, $additions) &&
                    preg_match($decimalPattern, $deductions)
                ) {

                    if (
                        (float)$deductions >
                        (
                            (float)$opening +
                            (float)$additions +
                            0.00001
                        )
                    ) {

                        $validationErrors[] =
                            'Issued quantity cannot exceed available stock for ' .
                            $item['item_name'] . '.';
                    }
                }

                $preparedRows[] = [
                    'item_id' => $itemId,
                    'opening_balance' => $opening,
                    'additions' => $additions,
                    'expiry_date' => $expiryDate,
                    'deductions' => $deductions,
                    'rate' => $rate,
                    'beneficiaries' => $beneficiaries
                ];
            }

            if (count($preparedRows) !== count($items)) {

                $validationErrors[] =
                    'Please provide entries for every catalogue item.';
            }

            if ($validationErrors) {

                $error = implode(
                    ' ',
                    array_unique($validationErrors)
                );

            } else {

                try {

                    /*
                    |--------------------------------------------------------------------------
                    | Begin transaction
                    |--------------------------------------------------------------------------
                    */

                    $conn->beginTransaction();

                    // Lock the submission before saving.
                    $lockStmt = $conn->prepare("
                        SELECT status
                        FROM sub_depot_monthly_submissions
                        WHERE id = ?
                          AND sub_depot_id = ?
                        FOR UPDATE
                    ");

                    $lockStmt->execute([
                        $submissionId,
                        $subDepotId
                    ]);

                    $lockedSubmission = $lockStmt->fetch(
                        PDO::FETCH_ASSOC
                    );

                    if (
                        !$lockedSubmission ||
                        $lockedSubmission['status'] !== 'draft'
                    ) {

                        throw new RuntimeException(
                            'This monthly return is no longer editable.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Save monthly stock rows
                    |--------------------------------------------------------------------------
                    */

                    $saveStmt = $conn->prepare("
                        INSERT INTO sub_depot_monthly_stock (
                            submission_id,
                            item_id,
                            opening_balance,
                            additions,
                            expiry_date,
                            deductions,
                            rate,
                            beneficiaries
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)

                        ON DUPLICATE KEY UPDATE
                            opening_balance = VALUES(opening_balance),
                            additions = VALUES(additions),
                            expiry_date = VALUES(expiry_date),
                            deductions = VALUES(deductions),
                            rate = VALUES(rate),
                            beneficiaries = VALUES(beneficiaries)
                    ");

                    foreach ($preparedRows as $row) {

                        $saveStmt->execute([
                            $submissionId,
                            $row['item_id'],
                            $row['opening_balance'],
                            $row['additions'],
                            $row['expiry_date'],
                            $row['deductions'],
                            $row['rate'],
                            $row['beneficiaries']
                        ]);
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Submit and rebuild FIFO
                    |--------------------------------------------------------------------------
                    |
                    | FIFO is rebuilt only after successful submission.
                    | It happens inside this transaction, before commit.
                    */

                    if ($action === 'submit') {

                        $updateSubmission = $conn->prepare("
                            UPDATE sub_depot_monthly_submissions
                            SET
                                status = 'submitted',
                                submitted_by = ?,
                                submitted_at = NOW()
                            WHERE id = ?
                              AND sub_depot_id = ?
                              AND status = 'draft'
                        ");

                        $updateSubmission->execute([
                            $userId,
                            $submissionId,
                            $subDepotId
                        ]);

                        if ($updateSubmission->rowCount() !== 1) {

                            throw new RuntimeException(
                                'Unable to submit the monthly return.'
                            );
                        }

                        /*
                         * Rebuild this Sub-depot's complete submitted
                         * monthly FIFO history.
                         *
                         * If rebuilding fails, the submission and
                         * stock-row changes will also roll back.
                         */
                        subDepotStockRebuildBatches(
                            $conn,
                            $subDepotId
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Commit transaction
                    |--------------------------------------------------------------------------
                    */

                    $conn->commit();

                    if ($action === 'submit') {

                        $status = 'submitted';

                        $message =
                            'Your monthly stock return has been submitted successfully and locked.';

                    } else {

                        $message =
                            'Your monthly stock return has been saved as a draft.';
                    }

                    $submission['status'] = $status;

                    if ($action === 'submit') {

                        $submission['submitted_at'] =
                            date('Y-m-d H:i:s');
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Reload saved information
                    |--------------------------------------------------------------------------
                    */

                    $items = loadMonthlyItems(
                        $conn,
                        $subDepotId,
                        $currentYear,
                        $currentMonth,
                        $submissionId
                    );

                    $postedItems = [];

                } catch (Throwable $e) {

                    if ($conn->inTransaction()) {
                        $conn->rollBack();
                    }

                    error_log(
                        'Sub-depot monthly entry error: ' .
                        $e->getMessage()
                    );

                    $error = $e instanceof RuntimeException
                        ? $e->getMessage()
                        : 'Unable to save the monthly return. Please try again.';
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Monthly Stock Register | Sub-depot</title>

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
            padding: 20px;
            box-shadow: 0 3px 12px rgba(25, 70, 40, .04);
        }

        .register-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 290px;
            gap: 20px;
            align-items: start;
        }

        .guide {
            position: sticky;
            top: 15px;
            background: #f0f7f0;
            border: 1px solid #d5e6d6;
            border-radius: 10px;
            padding: 17px;
        }

        .guide h6 {
            color: #176b3a;
            font-weight: 700;
            margin-bottom: 14px;
        }

        .guide-item {
            border-bottom: 1px solid #dce8dc;
            padding: 10px 0;
            font-size: 13px;
        }

        .guide-item:last-child {
            border-bottom: 0;
        }

        .formula {
            display: block;
            color: #176b3a;
            font-weight: 700;
            margin-top: 4px;
        }

        .table thead th {
            background: #eaf3eb;
            color: #285538;
            font-size: 12px;
            text-align: center;
            vertical-align: middle;
            min-width: 110px;
        }

        .table td {
            font-size: 13px;
            vertical-align: middle;
        }

        .table .item-name {
            min-width: 155px;
            font-weight: 600;
        }

        .table .unit {
            min-width: 70px;
            text-align: center;
        }

        .quantity-input {
            min-width: 100px;
            text-align: right;
        }

        .calculated {
            background: #f0f5f0 !important;
            font-weight: 700;
            text-align: right;
            min-width: 105px;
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

        #stockTable tbody tr.table-danger > td {
            background-color: #f8d7da !important;
        }

        .footer {
            color: #829084;
            font-size: 12px;
            padding: 25px 0;
        }

        @media (max-width: 1100px) {
            .register-layout {
                grid-template-columns: 1fr;
            }

            .guide {
                position: static;
            }
        }
    </style>
</head>

<body>

<header class="topbar">
    <div class="container d-flex justify-content-between align-items-center">
        <div>
            <div class="brand">AGRICULTURE STOCK MANAGEMENT</div>
            <small>Monthly Stock Register</small>
        </div>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            Back to Dashboard
        </a>
    </div>
</header>

<main class="container-fluid px-lg-4 py-4">

    <div class="mb-4">
        <h3 class="page-title">Monthly Stock Register</h3>

        <p class="subtitle mb-0">
            Sub-depot:
            <strong><?= h($account['name']) ?></strong>
            &nbsp; | &nbsp;
            Reporting Month:
            <strong><?= h($monthName) ?> <?= $currentYear ?></strong>
        </p>
    </div>

    <?php if ($message !== ''): ?>
        <div class="alert alert-success"><?= h($message) ?></div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if ($status === 'submitted'): ?>

        <div class="alert alert-success">
            <strong>Report submitted and locked.</strong>

            <?php if (!empty($submission['submitted_at'])): ?>
                Submitted:
                <?= h(date(
                    'd M Y, h:i A',
                    strtotime($submission['submitted_at'])
                )) ?>
            <?php endif; ?>
        </div>

    <?php else: ?>

        <div class="alert alert-info">
            Save your work as a draft while entering data.
            Once submitted, this monthly return will be locked.
        </div>

    <?php endif; ?>

    <div class="register-layout">

        <section class="panel">

            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h5 class="page-title mb-1">
                        Item-wise Monthly Details
                    </h5>

                    <small class="subtitle">
                        Enter the monthly receipt, optional expiry date,
                        issue, rate and beneficiary count.
                    </small>
                </div>

                <span class="badge text-bg-success">
                    <?= count($items) ?> Items
                </span>
            </div>

            <?php if (empty($items)): ?>

                <div class="alert alert-warning mb-0">
                    No items are available. Add items through the Shared
                    Item Catalogue first.
                </div>

            <?php else: ?>

                <form method="POST" action="monthly-entry.php">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= h(csrf_token()) ?>"
                    >

                    <div class="table-responsive">
                        <table class="table table-bordered table-hover" id="stockTable">

                            <thead>
                                <tr>
                                    <th>Name of the Input</th>
                                    <th>Unit</th>
                                    <th>Rate</th>
                                    <th>Opening Balance</th>
                                    <th>Receipt during the month</th>
                                    <th>Expiry Date <small>(Optional)</small></th>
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

                            <?php foreach ($items as $item): ?>

                                <?php
                                    $id = (int)$item['item_id'];

                                    $posted = $postedItems[$id] ?? [];

                                    $opening = $posted['opening_balance']
                                        ?? $item['opening_balance']
                                        ?? $item['previous_closing']
                                        ?? '0.00';

                                    $rate = $posted['rate']
                                        ?? $item['rate']
                                        ?? '0.00';

                                    $receipt = $posted['additions']
                                        ?? $item['additions']
                                        ?? '0.00';

                                    $expiryDate = $posted['expiry_date']
                                        ?? $item['expiry_date']
                                        ?? '';

                                    $issued = $posted['deductions']
                                        ?? $item['deductions']
                                        ?? '0.00';

                                    $beneficiaries = $posted['beneficiaries']
                                        ?? $item['beneficiaries']
                                        ?? '0';

                                    $openingValue = (float)$opening;
                                    $receiptValue = (float)$receipt;
                                    $issuedValue = (float)$issued;

                                    $previousIssue = (float)$item['previous_issued'];
                                    $previousBen = (int)$item['previous_beneficiaries'];

                                    $stockBalance = $openingValue + $receiptValue;
                                    $progressiveIssue = $previousIssue + $issuedValue;
                                    $closing = $stockBalance - $issuedValue;
                                    $progressiveBen = $previousBen + (int)$beneficiaries;

                                    $rowExpiryClass = stockExpiryRowClass(
                                        $expiryDate,
                                        $closing
                                    );
                                ?>

                                <tr
                                    class="stock-row <?= h($rowExpiryClass) ?>"
                                    data-previous-issued="<?= h((string)$previousIssue) ?>"
                                    data-previous-beneficiaries="<?= $previousBen ?>"
                                >

                                    <td class="item-name">
                                        <?= h($item['item_name']) ?>
                                        <small class="d-block text-muted">
                                            <?= h($item['category']) ?>
                                        </small>
                                    </td>

                                    <td class="unit"><?= h($item['unit']) ?></td>

                                    <td>
                                        <input
                                            type="number"
                                            name="items[<?= $id ?>][rate]"
                                            class="form-control form-control-sm quantity-input rate-input"
                                            min="0"
                                            max="9999999999.99"
                                            step="0.01"
                                            value="<?= h((string)$rate) ?>"
                                            required
                                            <?= $status === 'submitted' ? 'disabled' : '' ?>
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="number"
                                            name="items[<?= $id ?>][opening_balance]"
                                            class="form-control form-control-sm quantity-input opening-input"
                                            min="0"
                                            max="9999999999.99"
                                            step="0.01"
                                            value="<?= h((string)$opening) ?>"
                                            required
                                            <?= $status === 'submitted' ? 'disabled' : '' ?>
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="number"
                                            name="items[<?= $id ?>][additions]"
                                            class="form-control form-control-sm quantity-input receipt-input"
                                            min="0"
                                            max="9999999999.99"
                                            step="0.01"
                                            value="<?= h((string)$receipt) ?>"
                                            required
                                            <?= $status === 'submitted' ? 'disabled' : '' ?>
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="date"
                                            name="items[<?= $id ?>][expiry_date]"
                                            class="form-control form-control-sm expiry-input"
                                            value="<?= h((string)$expiryDate) ?>"
                                            <?= $status === 'submitted' ? 'disabled' : '' ?>
                                        >

                                        <small class="text-muted">
                                            For this month's receipt
                                        </small>
                                    </td>

                                    <td>
                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated stock-output"
                                            value="<?= number_format($stockBalance, 2, '.', '') ?>"
                                            readonly
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="number"
                                            name="items[<?= $id ?>][deductions]"
                                            class="form-control form-control-sm quantity-input issued-input"
                                            min="0"
                                            max="9999999999.99"
                                            step="0.01"
                                            value="<?= h((string)$issued) ?>"
                                            required
                                            <?= $status === 'submitted' ? 'disabled' : '' ?>
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated progressive-issued-output"
                                            value="<?= number_format($progressiveIssue, 2, '.', '') ?>"
                                            readonly
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated closing-output"
                                            value="<?= number_format($closing, 2, '.', '') ?>"
                                            readonly
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="number"
                                            name="items[<?= $id ?>][beneficiaries]"
                                            class="form-control form-control-sm quantity-input beneficiaries-input"
                                            min="0"
                                            max="999999999"
                                            step="1"
                                            value="<?= h((string)$beneficiaries) ?>"
                                            required
                                            <?= $status === 'submitted' ? 'disabled' : '' ?>
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated previous-beneficiaries-output"
                                            value="<?= number_format($previousBen) ?>"
                                            readonly
                                        >
                                    </td>

                                    <td>
                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated progressive-beneficiaries-output"
                                            value="<?= number_format($progressiveBen) ?>"
                                            readonly
                                        >
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>
                        </table>
                    </div>

                    <?php if ($status !== 'submitted'): ?>

                        <div class="d-flex flex-wrap gap-2 justify-content-end mt-3">

                            <button
                                type="submit"
                                name="action"
                                value="save"
                                class="btn btn-outline-success"
                            >
                                Save Draft
                            </button>

                            <button
                                type="submit"
                                name="action"
                                value="submit"
                                class="btn btn-agri"
                                onclick="return confirm('Are you sure? Once submitted, this monthly return will be locked.');"
                            >
                                Submit Monthly Return
                            </button>

                        </div>

                        <small class="text-muted d-block mt-3">
                            Verify all figures before submission. Submitted
                            returns cannot be edited by Sub-depot users.
                        </small>

                    <?php endif; ?>

                </form>

            <?php endif; ?>

        </section>

        <aside class="guide">

            <h6>CALCULATION GUIDE</h6>

            <p class="small text-muted">
                This register calculates the following figures automatically.
                All quantities are calculated separately for each item.
            </p>

            <div class="guide-item">
                <strong>1. Opening Balance</strong>
                <span class="formula">Previous month's Closing Balance</span>
                <small class="text-muted">
                    If no previous submitted return exists, the opening
                    balance can be entered manually.
                </small>
            </div>

            <div class="guide-item">
                <strong>2. Stock Balance</strong>
                <span class="formula">Opening Balance + Receipt</span>
            </div>

            <div class="guide-item">
                <strong>3. Progressive Total (Issued)</strong>
                <span class="formula">Previous Progressive Issued + Current Issued</span>
            </div>

            <div class="guide-item">
                <strong>4. Closing Balance</strong>
                <span class="formula">Stock Balance − Issued</span>
            </div>

            <div class="guide-item">
                <strong>5. Beneficiaries up to Previous Month</strong>
                <span class="formula">Sum of Earlier Submitted Months</span>
            </div>

            <div class="guide-item">
                <strong>6. Progressive Total (Beneficiaries)</strong>
                <span class="formula">Previous Beneficiaries + Current Beneficiaries</span>
            </div>

            <hr>

            <div class="small">
                <strong>Important notes</strong>

                <ul class="ps-3 mt-2 mb-0">
                    <li>Rate is entered manually for each month.</li>
                    <li>Progressive totals use this Sub-depot's earlier submitted returns only.</li>
                    <li>Draft returns are not counted in previous progressive totals.</li>
                    <li>Issued quantity cannot exceed available stock.</li>
                    <li>Calculated fields cannot be edited manually.</li>
                </ul>
            </div>

        </aside>

    </div>

    <div class="footer text-center">
        Agriculture Stock Management System
    </div>

</main>

<script>
document.addEventListener('DOMContentLoaded', function () {

    document.querySelectorAll('.stock-row').forEach(function (row) {

        const previousIssued =
            Number(row.dataset.previousIssued || 0);

        const previousBeneficiaries =
            Number(row.dataset.previousBeneficiaries || 0);

        const openingInput = row.querySelector('.opening-input');
        const receiptInput = row.querySelector('.receipt-input');
        const issuedInput = row.querySelector('.issued-input');
        const beneficiariesInput = row.querySelector('.beneficiaries-input');

        const stockOutput = row.querySelector('.stock-output');

        const progressiveIssuedOutput =
            row.querySelector('.progressive-issued-output');

        const closingOutput =
            row.querySelector('.closing-output');

        const progressiveBeneficiariesOutput =
            row.querySelector('.progressive-beneficiaries-output');

        if (
            !openingInput ||
            !receiptInput ||
            !issuedInput ||
            !beneficiariesInput ||
            !stockOutput ||
            !progressiveIssuedOutput ||
            !closingOutput ||
            !progressiveBeneficiariesOutput
        ) {
            console.error(
                'Missing calculation field in stock row:',
                row
            );
            return;
        }

        function updateCalculations() {

            const opening = Math.max(
                0,
                Number(openingInput.value) || 0
            );

            const receipt = Math.max(
                0,
                Number(receiptInput.value) || 0
            );

            const issued = Math.max(
                0,
                Number(issuedInput.value) || 0
            );

            const beneficiaries = Math.max(
                0,
                Math.floor(Number(beneficiariesInput.value) || 0)
            );

            const stockBalance = opening + receipt;

            const progressiveIssued =
                previousIssued + issued;

            const closing = stockBalance - issued;

            const progressiveBeneficiaries =
                previousBeneficiaries + beneficiaries;

            stockOutput.value =
                stockBalance.toFixed(2);

            progressiveIssuedOutput.value =
                progressiveIssued.toFixed(2);

            closingOutput.value =
                closing.toFixed(2);

            progressiveBeneficiariesOutput.value =
                progressiveBeneficiaries.toLocaleString('en-IN');

            if (issued > stockBalance + 0.00001) {

                closingOutput.classList.add('text-danger');
                issuedInput.classList.add('is-invalid');

                closingOutput.title =
                    'Issued quantity exceeds available stock.';

            } else {

                closingOutput.classList.remove('text-danger');
                issuedInput.classList.remove('is-invalid');

                closingOutput.removeAttribute('title');
            }
        }

        openingInput.addEventListener('input', updateCalculations);
        receiptInput.addEventListener('input', updateCalculations);
        issuedInput.addEventListener('input', updateCalculations);
        beneficiariesInput.addEventListener('input', updateCalculations);

        updateCalculations();
    });
});
</script>

</body>
</html>
