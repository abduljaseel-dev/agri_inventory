<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../expiry_service.php';

require_role('sub_depo');

$user = current_user();

$userId = (int)$user['id'];
$zoneId = (int)$user['zone_id'];
$subDepotId = (int)$user['sub_depot_id'];

if ($userId < 1 || $zoneId < 1 || $subDepotId < 1) {
    http_response_code(403);
    exit('Invalid Sub-depot account.');
}

function eh($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| Generate expiry alerts and reminders
|--------------------------------------------------------------------------
*/

try {
    expiryRunDailyReminders($conn);
} catch (Throwable $e) {
    error_log('Expiry reminder error: ' . $e->getMessage());
}

$error = '';

/*
|--------------------------------------------------------------------------
| Get current remaining batch balances
|--------------------------------------------------------------------------
*/

$batches = expiryCalculateBatches($conn, $zoneId);

/*
|--------------------------------------------------------------------------
| Submit a resolution request to the Zone
|--------------------------------------------------------------------------
|
| This does NOT resolve the expiry alert or change physical stock.
| Only the Zone can approve or reject the request.
|
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {

        $error = 'Security token expired. Refresh and try again.';

    } else {

        $alertId = (int)($_POST['alert_id'] ?? 0);
        $requestedAction = (string)($_POST['requested_action'] ?? '');
        $requestNote = trim((string)($_POST['request_note'] ?? ''));

        if (
            $alertId < 1 ||
            !in_array(
                $requestedAction,
                ['removed', 'taken_care_of'],
                true
            ) ||
            mb_strlen($requestNote) > 500
        ) {

            $error = 'Invalid expiry resolution request.';

        } else {

            try {

                $conn->beginTransaction();

                /*
                |--------------------------------------------------------------------------
                | Lock and verify the alert
                |--------------------------------------------------------------------------
                */

                $q = $conn->prepare("
                    SELECT
                        id,
                        status,
                        source_sub_depot_batch_id
                    FROM stock_expiry_alerts
                    WHERE id = ?
                      AND zone_id = ?
                      AND sub_depot_id = ?
                      AND source_sub_depot_batch_id IS NOT NULL
                    FOR UPDATE
                ");

                $q->execute([
                    $alertId,
                    $zoneId,
                    $subDepotId
                ]);

                $alert = $q->fetch(PDO::FETCH_ASSOC);

                if (!$alert) {
                    throw new RuntimeException(
                        'Expiry alert not found or does not belong to your Sub-depot.'
                    );
                }

                if ($alert['status'] !== 'pending') {
                    throw new RuntimeException(
                        'This expiry alert has already been resolved or is no longer pending.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Check that stock is still remaining
                |--------------------------------------------------------------------------
                */

                $batchId = (int)$alert['source_sub_depot_batch_id'];
                $batchKey = 'sub_depot:' . $batchId;

                $batch = $batches[$batchKey] ?? null;

                $remainingQuantity = $batch
                    ? (float)$batch['remaining_quantity']
                    : 0.0;

                if ($remainingQuantity <= 0.00001) {
                    throw new RuntimeException(
                        'No remaining quantity is available for this expiry alert.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Prevent duplicate pending requests
                |--------------------------------------------------------------------------
                */

                $q = $conn->prepare("
                    SELECT id
                    FROM sub_depot_expiry_requests
                    WHERE expiry_alert_id = ?
                      AND sub_depot_id = ?
                      AND status = 'pending'
                    LIMIT 1
                ");

                $q->execute([
                    $alertId,
                    $subDepotId
                ]);

                if ($q->fetch()) {
                    throw new RuntimeException(
                        'A request for this expiry alert is already awaiting Zone approval.'
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Insert the request
                |--------------------------------------------------------------------------
                */

                $q = $conn->prepare("
                    INSERT INTO sub_depot_expiry_requests (
                        expiry_alert_id,
                        sub_depot_id,
                        requested_action,
                        request_note,
                        status,
                        submitted_by,
                        submitted_at
                    )
                    VALUES (?, ?, ?, ?, 'pending', ?, NOW())
                ");

                $q->execute([
                    $alertId,
                    $subDepotId,
                    $requestedAction,
                    $requestNote !== '' ? $requestNote : null,
                    $userId
                ]);

                $conn->commit();

                header('Location: expiry-alerts.php?request=sent');
                exit;

            } catch (Throwable $e) {

                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }

                if ($e instanceof RuntimeException) {
                    $error = $e->getMessage();
                } else {
                    error_log(
                        'Sub-depot expiry request error: ' . $e->getMessage()
                    );

                    $error = 'Unable to submit the request. Please try again.';
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Get expiry alerts belonging to this Sub-depot
|--------------------------------------------------------------------------
|
| The latest request is displayed for each alert.
| Alerts from other Sub-depots are never shown.
|
*/

$q = $conn->prepare("
    SELECT
        a.*,
        i.item_name,
        i.unit,
        r.id AS request_id,
        r.requested_action,
        r.request_note,
        r.status AS request_status,
        r.submitted_at AS request_submitted_at,
        r.reviewed_at,
        r.review_note
    FROM stock_expiry_alerts a

    INNER JOIN items i
        ON i.id = a.item_id

    LEFT JOIN sub_depot_expiry_requests r
        ON r.id = (
            SELECT MAX(r2.id)
            FROM sub_depot_expiry_requests r2
            WHERE r2.expiry_alert_id = a.id
              AND r2.sub_depot_id = a.sub_depot_id
        )

    WHERE a.zone_id = ?
      AND a.sub_depot_id = ?
      AND a.source_sub_depot_batch_id IS NOT NULL

    ORDER BY
        (a.status = 'pending') DESC,
        a.expiry_date ASC
");

$q->execute([
    $zoneId,
    $subDepotId
]);

$alerts = $q->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Get Sub-depot name
|--------------------------------------------------------------------------
*/

$q = $conn->prepare("
    SELECT name
    FROM sub_depots
    WHERE id = ?
      AND zone_id = ?
    LIMIT 1
");

$q->execute([
    $subDepotId,
    $zoneId
]);

$subDepotName = (string)($q->fetchColumn() ?: 'Sub-depot');

?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Expiry Alerts - Sub-depot</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <style>
        .topbar {
            background: #176b3a;
            color: #fff;
            padding: 16px 0;
        }

        .brand {
            font-size: 19px;
            font-weight: 700;
            letter-spacing: .3px;
        }

        .topbar-subtitle {
            font-size: 13px;
            opacity: .85;
        }
    </style>
</head>

<body class="bg-light">

<header class="topbar shadow-sm">
    <div class="container d-flex justify-content-between align-items-center">

        <div>
            <div class="brand">AGRICULTURE STOCK MANAGEMENT</div>
            <div class="topbar-subtitle">
                Sub-depot Reporting Portal
            </div>
        </div>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            ← Dashboard
        </a>

    </div>
</header>

<main class="container py-4">

    <h3 class="text-success">Stock Expiry Alerts</h3>

    <p class="text-muted">
        Sub-depot:
        <strong><?= eh($subDepotName) ?></strong>
    </p>

    <p class="text-muted">
        Report expired stock remaining in your Sub-depot and request
        Zone approval for its resolution. Stock is not automatically
        removed when you submit a request.
    </p>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= eh($error) ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['request']) && $_GET['request'] === 'sent'): ?>
        <div class="alert alert-success">
            Your expiry resolution request has been submitted to the Zone.
        </div>
    <?php endif; ?>

    <div class="card shadow-sm">

        <div class="table-responsive">

            <table class="table table-striped align-middle mb-0">

                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Receipt Month</th>
                        <th>Expiry Date</th>
                        <th>Remaining</th>
                        <th>Alert Status</th>
                        <th>Resolution Request</th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($alerts as $a): ?>

                    <?php

                    /*
                    |--------------------------------------------------------------------------
                    | Identify the Sub-depot FIFO batch
                    |--------------------------------------------------------------------------
                    */

                    $batchId = (int)$a['source_sub_depot_batch_id'];

                    $key = 'sub_depot:' . $batchId;

                    $batch = $batches[$key] ?? null;

                    $qty = $batch
                        ? (float)$batch['remaining_quantity']
                        : 0.0;

                    /*
                    |--------------------------------------------------------------------------
                    | Receipt month
                    |--------------------------------------------------------------------------
                    */

                    $receiptMonth = date(
                        'F Y',
                        mktime(
                            0,
                            0,
                            0,
                            (int)$a['stock_month'],
                            1,
                            (int)$a['stock_year']
                        )
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Alert status badge
                    |--------------------------------------------------------------------------
                    */

                    $alertStatusColor = $a['status'] === 'pending'
                        ? 'danger'
                        : (
                            in_array(
                                $a['status'],
                                ['removed', 'taken_care_of'],
                                true
                            )
                                ? 'success'
                                : 'secondary'
                        );

                    /*
                    |--------------------------------------------------------------------------
                    | Request status badge
                    |--------------------------------------------------------------------------
                    */

                    $requestStatus = $a['request_status'];

                    $requestStatusColor = match ($requestStatus) {
                        'pending' => 'warning',
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'secondary'
                    };

                    ?>

                    <tr>

                        <td>
                            <strong><?= eh($a['item_name']) ?></strong>
                        </td>

                        <td>
                            <?= eh($receiptMonth) ?>
                        </td>

                        <td>
                            <?= eh(date(
                                'd M Y',
                                strtotime($a['expiry_date'])
                            )) ?>
                        </td>

                        <td>
                            <?= number_format($qty, 3) ?>
                            <?= eh($a['unit']) ?>
                        </td>

                        <td>
                            <span class="badge text-bg-<?= $alertStatusColor ?>">
                                <?= eh(ucwords(
                                    str_replace('_', ' ', $a['status'])
                                )) ?>
                            </span>
                        </td>

                        <td>

                            <?php if ($requestStatus !== null): ?>

                                <div class="mb-1">
                                    <span class="badge text-bg-<?= $requestStatusColor ?>">
                                        <?= eh(ucwords($requestStatus)) ?>
                                    </span>
                                </div>

                                <div class="small">
                                    <strong>Requested action:</strong>
                                    <?= eh(ucwords(str_replace(
                                        '_',
                                        ' ',
                                        $a['requested_action']
                                    ))) ?>
                                </div>

                                <?php if ($a['request_note']): ?>
                                    <div class="small text-muted">
                                        Note: <?= eh($a['request_note']) ?>
                                    </div>
                                <?php endif; ?>

                                <?php if ($a['request_submitted_at']): ?>
                                    <div class="small text-muted">
                                        Submitted:
                                        <?= eh(date(
                                            'd M Y h:i A',
                                            strtotime($a['request_submitted_at'])
                                        )) ?>
                                    </div>
                                <?php endif; ?>

                                <?php if ($a['review_note']): ?>
                                    <div class="small mt-1">
                                        <strong>Zone note:</strong>
                                        <?= eh($a['review_note']) ?>
                                    </div>
                                <?php endif; ?>

                                <?php if ($a['reviewed_at']): ?>
                                    <div class="small text-muted">
                                        Reviewed:
                                        <?= eh(date(
                                            'd M Y h:i A',
                                            strtotime($a['reviewed_at'])
                                        )) ?>
                                    </div>
                                <?php endif; ?>

                            <?php endif; ?>

                            <?php if (
                                $a['status'] === 'pending' &&
                                $qty > 0.00001 &&
                                $requestStatus !== 'pending'
                            ): ?>

                                <form
                                    method="post"
                                    class="d-flex flex-column gap-2 mt-2"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= eh(csrf_token()) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="alert_id"
                                        value="<?= (int)$a['id'] ?>"
                                    >

                                    <select
                                        name="requested_action"
                                        class="form-select form-select-sm"
                                        required
                                    >
                                        <option value="">
                                            Select requested action
                                        </option>

                                        <option value="removed">
                                            Removed
                                        </option>

                                        <option value="taken_care_of">
                                            Taken Care Of
                                        </option>
                                    </select>

                                    <textarea
                                        name="request_note"
                                        class="form-control form-control-sm"
                                        maxlength="500"
                                        rows="2"
                                        placeholder="Reason or details (optional)"
                                    ></textarea>

                                    <button
                                        type="submit"
                                        class="btn btn-sm btn-success"
                                        onclick="return confirm('Submit this expiry resolution request to your Zone?')"
                                    >
                                        Submit to Zone
                                    </button>

                                </form>

                            <?php elseif (
                                $a['status'] === 'pending' &&
                                $requestStatus === 'pending'
                            ): ?>

                                <span class="small text-warning">
                                    Awaiting Zone approval.
                                </span>

                            <?php elseif (
                                $a['status'] === 'pending' &&
                                $qty <= 0.00001
                            ): ?>

                                <span class="small text-muted">
                                    No remaining stock in this batch.
                                </span>

                            <?php elseif ($requestStatus === 'rejected'): ?>

                                <span class="small text-danger">
                                    Request rejected. You may submit a new request.
                                </span>

                            <?php elseif ($requestStatus === 'approved'): ?>

                                <span class="small text-success">
                                    Request approved by Zone.
                                </span>

                            <?php else: ?>

                                —

                            <?php endif; ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

                <?php if (!$alerts): ?>

                    <tr>
                        <td
                            colspan="6"
                            class="text-center text-muted py-4"
                        >
                            No expiry records found for your Sub-depot.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</main>

</body>
</html>
