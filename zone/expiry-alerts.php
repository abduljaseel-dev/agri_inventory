<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../expiry_service.php';

require_role('zone');

$user = current_user();

$userId = (int)$user['id'];
$zoneId = (int)$user['zone_id'];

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
| Handle Zone actions
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {

        $error = 'Security token expired. Refresh and try again.';

    } else {

        $action = (string)($_POST['action'] ?? '');
        $note = trim((string)($_POST['note'] ?? ''));

        if (mb_strlen($note) > 500) {

            $error = 'Note cannot exceed 500 characters.';

        } else {

            /*
            |--------------------------------------------------------------------------
            | Approve or reject a Sub-depot request
            |--------------------------------------------------------------------------
            */

            if (in_array($action, ['approve_request', 'reject_request'], true)) {

                $requestId = (int)($_POST['request_id'] ?? 0);

                if ($requestId < 1) {

                    $error = 'Invalid expiry request.';

                } else {

                    try {

                        $conn->beginTransaction();

                        /*
                        |--------------------------------------------------------------------------
                        | Lock and verify the request and alert
                        |--------------------------------------------------------------------------
                        */

                        $q = $conn->prepare("
                            SELECT
                                r.id AS request_id,
                                r.expiry_alert_id,
                                r.sub_depot_id,
                                r.requested_action,
                                r.request_note,
                                r.status AS request_status,
                                a.status AS alert_status,
                                a.source_sub_depot_batch_id
                            FROM sub_depot_expiry_requests r

                            INNER JOIN stock_expiry_alerts a
                                ON a.id = r.expiry_alert_id

                            WHERE r.id = ?
                              AND a.zone_id = ?
                              AND a.sub_depot_id = r.sub_depot_id
                              AND a.source_sub_depot_batch_id IS NOT NULL

                            FOR UPDATE
                        ");

                        $q->execute([
                            $requestId,
                            $zoneId
                        ]);

                        $request = $q->fetch(PDO::FETCH_ASSOC);

                        if (!$request) {
                            throw new RuntimeException(
                                'Request not found or it does not belong to your zone.'
                            );
                        }

                        if ($request['request_status'] !== 'pending') {
                            throw new RuntimeException(
                                'This request has already been reviewed.'
                            );
                        }

                        if ($request['alert_status'] !== 'pending') {
                            throw new RuntimeException(
                                'The related expiry alert is no longer pending.'
                            );
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Approve request
                        |--------------------------------------------------------------------------
                        */

                        if ($action === 'approve_request') {

                            $batchId = (int)$request['source_sub_depot_batch_id'];

                            $batchKey = 'sub_depot:' . $batchId;

                            $batch = $batches[$batchKey] ?? null;

                            $remainingQuantity = $batch
                                ? (float)$batch['remaining_quantity']
                                : 0.0;

                            if ($remainingQuantity <= 0.00001) {
                                throw new RuntimeException(
                                    'No remaining stock is available for this expiry alert.'
                                );
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Record approval
                            |--------------------------------------------------------------------------
                            */

                            $q = $conn->prepare("
                                UPDATE sub_depot_expiry_requests
                                SET status = 'approved',
                                    reviewed_by = ?,
                                    reviewed_at = NOW(),
                                    review_note = ?
                                WHERE id = ?
                                  AND status = 'pending'
                            ");

                            $q->execute([
                                $userId,
                                $note !== '' ? $note : null,
                                $requestId
                            ]);

                            if ($q->rowCount() !== 1) {
                                throw new RuntimeException(
                                    'Unable to approve this request. It may have already been reviewed.'
                                );
                            }

                            /*
                            |--------------------------------------------------------------------------
                            | Resolve the expiry alert
                            |--------------------------------------------------------------------------
                            |
                            | This records the authorised resolution only.
                            | It does not change monthly stock or FIFO quantities.
                            |
                            */

                            $resolutionNote = $note !== ''
                                ? $note
                                : ($request['request_note'] ?: null);

                            $q = $conn->prepare("
                                UPDATE stock_expiry_alerts
                                SET status = ?,
                                    resolved_by = ?,
                                    resolved_at = NOW(),
                                    resolution_note = ?
                                WHERE id = ?
                                  AND zone_id = ?
                                  AND sub_depot_id = ?
                                  AND status = 'pending'
                            ");

                            $q->execute([
                                $request['requested_action'],
                                $userId,
                                $resolutionNote,
                                (int)$request['expiry_alert_id'],
                                $zoneId,
                                (int)$request['sub_depot_id']
                            ]);

                            if ($q->rowCount() !== 1) {
                                throw new RuntimeException(
                                    'Unable to resolve the related expiry alert.'
                                );
                            }

                            $conn->commit();

                            header('Location: expiry-alerts.php?approved=1');
                            exit;
                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Reject request
                        |--------------------------------------------------------------------------
                        |
                        | The expiry alert remains pending.
                        |
                        */

                        $q = $conn->prepare("
                            UPDATE sub_depot_expiry_requests
                            SET status = 'rejected',
                                reviewed_by = ?,
                                reviewed_at = NOW(),
                                review_note = ?
                            WHERE id = ?
                              AND status = 'pending'
                        ");

                        $q->execute([
                            $userId,
                            $note !== '' ? $note : null,
                            $requestId
                        ]);

                        if ($q->rowCount() !== 1) {
                            throw new RuntimeException(
                                'Unable to reject this request.'
                            );
                        }

                        $conn->commit();

                        header('Location: expiry-alerts.php?rejected=1');
                        exit;

                    } catch (Throwable $e) {

                        if ($conn->inTransaction()) {
                            $conn->rollBack();
                        }

                        if ($e instanceof RuntimeException) {
                            $error = $e->getMessage();
                        } else {
                            error_log(
                                'Sub-depot expiry review error: ' . $e->getMessage()
                            );

                            $error = 'Unable to process the request. Please try again.';
                        }
                    }
                }

            /*
            |--------------------------------------------------------------------------
            | Existing direct resolution for non-Sub-depot FIFO alerts
            |--------------------------------------------------------------------------
            */

            } elseif ($action === 'resolve') {

                $alertId = (int)($_POST['alert_id'] ?? 0);
                $status = (string)($_POST['resolution'] ?? '');

                if (
                    $alertId < 1 ||
                    !in_array($status, ['removed', 'taken_care_of'], true)
                ) {

                    $error = 'Invalid resolution request.';

                } else {

                    $q = $conn->prepare("
                        UPDATE stock_expiry_alerts
                        SET status = ?,
                            resolved_by = ?,
                            resolved_at = NOW(),
                            resolution_note = ?
                        WHERE id = ?
                          AND zone_id = ?
                          AND status = 'pending'
                          AND source_sub_depot_batch_id IS NULL
                    ");

                    $q->execute([
                        $status,
                        $userId,
                        $note !== '' ? $note : null,
                        $alertId,
                        $zoneId
                    ]);

                    if ($q->rowCount() === 1) {

                        header('Location: expiry-alerts.php?resolved=1');
                        exit;

                    }

                    $error = 'This alert is no longer pending or does not belong to your zone.';
                }

            } else {

                $error = 'Invalid action.';
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Get expiry alerts for this zone
|--------------------------------------------------------------------------
*/

$q = $conn->prepare("
    SELECT
        a.*,
        i.item_name,
        i.unit,
        sd.name AS sub_depot_name,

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

    LEFT JOIN sub_depots sd
        ON sd.id = a.sub_depot_id

    LEFT JOIN sub_depot_expiry_requests r
        ON r.id = (
            SELECT MAX(r2.id)
            FROM sub_depot_expiry_requests r2
            WHERE r2.expiry_alert_id = a.id
              AND r2.sub_depot_id = a.sub_depot_id
        )

    WHERE a.zone_id = ?

    ORDER BY
        (a.status = 'pending') DESC,
        a.expiry_date ASC
");

$q->execute([$zoneId]);

$alerts = $q->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Mark Zone notifications as read
|--------------------------------------------------------------------------
|
| Reading notifications does not resolve expiry alerts.
|
*/

$q = $conn->prepare("
    UPDATE zone_notifications
    SET is_read = 1
    WHERE zone_id = ?
      AND is_read = 0
");

$q->execute([$zoneId]);

?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Expiry Alerts</title>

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

        .request-box {
            min-width: 230px;
        }
    </style>
</head>

<body class="bg-light">

<header class="topbar shadow-sm">
    <div class="container d-flex justify-content-between align-items-center">

        <div>
            <div class="brand">AGRICULTURE STOCK MANAGEMENT</div>
            <div class="topbar-subtitle">Zone Reporting Portal</div>
        </div>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            ← Dashboard
        </a>

    </div>
</header>

<main class="container py-4">

    <h3 class="text-success">Stock Expiry Alerts</h3>

    <p class="text-muted">
        Review expired stock remaining in your zone and approve or reject
        resolution requests submitted by your Sub-depots.
    </p>

    <?php if ($error): ?>
        <div class="alert alert-danger">
            <?= eh($error) ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['approved'])): ?>
        <div class="alert alert-success">
            Sub-depot expiry request approved and the expiry alert has been resolved.
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['rejected'])): ?>
        <div class="alert alert-warning">
            Sub-depot expiry request rejected. The expiry alert remains pending.
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['resolved'])): ?>
        <div class="alert alert-success">
            Expiry alert resolved. Daily reminders have stopped.
        </div>
    <?php endif; ?>

    <div class="card shadow-sm">

        <div class="table-responsive">

            <table class="table table-striped align-middle mb-0">

                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Location</th>
                        <th>Receipt Month</th>
                        <th>Expiry Date</th>
                        <th>Remaining</th>
                        <th>Status</th>
                        <th>Action / Request</th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($alerts as $a): ?>

                    <?php

                    /*
                    |--------------------------------------------------------------------------
                    | Identify the original stock batch
                    |--------------------------------------------------------------------------
                    */

                    if ($a['source_sub_depot_batch_id'] !== null) {

                        $key = 'sub_depot:' .
                            (int)$a['source_sub_depot_batch_id'];

                    } elseif ($a['source_zone_batch_id'] !== null) {

                        $key = 'zone:' .
                            (int)$a['source_zone_batch_id'];

                    } elseif ($a['source_initial_balance_id'] !== null) {

                        $key = 'initial:' .
                            (int)$a['source_initial_balance_id'];

                    } else {

                        $key = 'movement:' .
                            (int)$a['source_movement_id'];
                    }

                    $batch = $batches[$key] ?? null;

                    $qty = $batch
                        ? (float)$batch['remaining_quantity']
                        : 0.0;

                    /*
                    |--------------------------------------------------------------------------
                    | Location label
                    |--------------------------------------------------------------------------
                    */

                    if ($a['source_sub_depot_batch_id'] !== null) {

                        $locationLabel = 'Sub-depot: ' .
                            (string)$a['sub_depot_name'];

                    } elseif ($a['location'] === 'main_store') {

                        $locationLabel = 'Main Store';

                    } elseif ($a['location'] === 'sub_depot') {

                        $locationLabel = 'Sub-depot';

                    } else {

                        $locationLabel = 'Zone Stock';
                    }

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

                    $statusColor = $a['status'] === 'pending'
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
                            <?= eh($locationLabel) ?>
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

                            <span class="badge text-bg-<?= $statusColor ?>">
                                <?= eh(ucwords(
                                    str_replace('_', ' ', $a['status'])
                                )) ?>
                            </span>

                            <?php if ($a['resolved_at']): ?>
                                <div class="small text-muted">
                                    <?= eh(date(
                                        'd M Y h:i A',
                                        strtotime($a['resolved_at'])
                                    )) ?>
                                </div>
                            <?php endif; ?>

                        </td>

                        <td>

                            <?php if (
                                $a['source_sub_depot_batch_id'] !== null
                            ): ?>

                                <?php if ($requestStatus !== null): ?>

                                    <div class="mb-2">
                                        <span class="badge text-bg-<?= $requestStatusColor ?>">
                                            Request:
                                            <?= eh(ucwords($requestStatus)) ?>
                                        </span>
                                    </div>

                                    <div class="small mb-1">
                                        <strong>Requested action:</strong>
                                        <?= eh(ucwords(str_replace(
                                            '_',
                                            ' ',
                                            $a['requested_action']
                                        ))) ?>
                                    </div>

                                    <?php if ($a['request_note']): ?>
                                        <div class="small text-muted mb-1">
                                            <strong>Sub-depot note:</strong>
                                            <?= eh($a['request_note']) ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($a['request_submitted_at']): ?>
                                        <div class="small text-muted mb-2">
                                            Submitted:
                                            <?= eh(date(
                                                'd M Y h:i A',
                                                strtotime($a['request_submitted_at'])
                                            )) ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($a['review_note']): ?>
                                        <div class="small mb-2">
                                            <strong>Zone review note:</strong>
                                            <?= eh($a['review_note']) ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($a['reviewed_at']): ?>
                                        <div class="small text-muted mb-2">
                                            Reviewed:
                                            <?= eh(date(
                                                'd M Y h:i A',
                                                strtotime($a['reviewed_at'])
                                            )) ?>
                                        </div>
                                    <?php endif; ?>

                                <?php else: ?>

                                    <div class="small text-muted">
                                        No resolution request submitted yet.
                                    </div>

                                <?php endif; ?>

                                <?php if (
                                    $requestStatus === 'pending' &&
                                    $a['status'] === 'pending'
                                ): ?>

                                    <form
                                        method="post"
                                        class="request-box d-flex flex-column gap-2 mt-2"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= eh(csrf_token()) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="request_id"
                                            value="<?= (int)$a['request_id'] ?>"
                                        >

                                        <textarea
                                            name="note"
                                            class="form-control form-control-sm"
                                            maxlength="500"
                                            rows="2"
                                            placeholder="Optional Zone review note"
                                        ></textarea>

                                        <button
                                            type="submit"
                                            name="action"
                                            value="approve_request"
                                            class="btn btn-sm btn-success"
                                            onclick="return confirm('Approve this Sub-depot expiry resolution request?')"
                                        >
                                            Approve Request
                                        </button>

                                        <button
                                            type="submit"
                                            name="action"
                                            value="reject_request"
                                            class="btn btn-sm btn-outline-danger"
                                            onclick="return confirm('Reject this Sub-depot expiry resolution request?')"
                                        >
                                            Reject Request
                                        </button>

                                    </form>

                                <?php elseif ($requestStatus === 'pending'): ?>

                                    <span class="small text-warning">
                                        Request awaiting review.
                                    </span>

                                <?php elseif ($requestStatus === 'rejected'): ?>

                                    <span class="small text-danger">
                                        Request rejected. The Sub-depot may submit again.
                                    </span>

                                <?php elseif ($requestStatus === 'approved'): ?>

                                    <span class="small text-success">
                                        Request approved.
                                    </span>

                                <?php endif; ?>

                            <?php elseif (
                                $a['status'] === 'pending' &&
                                $qty > 0.00001
                            ): ?>

                                <form
                                    method="post"
                                    class="d-flex flex-column gap-2"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= eh(csrf_token()) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="action"
                                        value="resolve"
                                    >

                                    <input
                                        type="hidden"
                                        name="alert_id"
                                        value="<?= (int)$a['id'] ?>"
                                    >

                                    <select
                                        name="resolution"
                                        class="form-select form-select-sm"
                                        required
                                    >
                                        <option value="">Select action</option>

                                        <option value="removed">
                                            Removed
                                        </option>

                                        <option value="taken_care_of">
                                            Taken Care Of
                                        </option>

                                    </select>

                                    <input
                                        name="note"
                                        class="form-control form-control-sm"
                                        maxlength="500"
                                        placeholder="Optional note"
                                    >

                                    <button
                                        type="submit"
                                        class="btn btn-sm btn-success"
                                        onclick="return confirm('Confirm this expiry alert is resolved?')"
                                    >
                                        Resolve Alert
                                    </button>

                                </form>

                            <?php elseif ($a['resolution_note']): ?>

                                <?= eh($a['resolution_note']) ?>

                            <?php else: ?>

                                —

                            <?php endif; ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

                <?php if (!$alerts): ?>

                    <tr>
                        <td
                            colspan="7"
                            class="text-center text-muted py-4"
                        >
                            No expiry records found.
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
