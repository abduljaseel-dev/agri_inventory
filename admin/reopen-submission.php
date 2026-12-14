<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../zone_stock_batch_service.php';

require_role('admin');

$admin = current_user();
$adminId = (int)($admin['id'] ?? 0);

$message = '';
$error = '';

/**
 * Escape output before rendering it in HTML.
 */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Process Admin actions.
 *
 * Supported actions:
 * - approve_request: approve a Zone request and reopen its report.
 * - reject_request: reject a Zone request without unlocking the report.
 * - direct_reopen: reopen a submitted report directly as Admin.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid or expired security token. Please refresh the page.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        try {
            $conn->beginTransaction();

            /*
             * Approve or reject a Zone reopening request.
             */
            if (in_array($action, ['approve_request', 'reject_request'], true)) {
                $requestId = filter_var(
                    $_POST['request_id'] ?? null,
                    FILTER_VALIDATE_INT
                );

                $adminNote = trim((string)($_POST['admin_note'] ?? ''));

                if (!$requestId || $requestId < 1) {
                    throw new RuntimeException('Invalid reopening request selected.');
                }

                if (mb_strlen($adminNote) > 1000) {
                    throw new RuntimeException('Admin remarks cannot exceed 1000 characters.');
                }

                // Lock the request so it cannot be reviewed twice simultaneously.
                $stmt = $conn->prepare("
                    SELECT
                        id,
                        submission_id,
                        zone_id,
                        requested_by,
                        reason,
                        status
                    FROM submission_reopen_requests
                    WHERE id = ?
                    FOR UPDATE
                ");
                $stmt->execute([$requestId]);
                $request = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$request) {
                    throw new RuntimeException('The reopening request was not found.');
                }

                if ($request['status'] !== 'pending') {
                    throw new RuntimeException('This request has already been reviewed.');
                }

                if ($action === 'approve_request') {
                    // Lock the linked submission.
                    $stmt = $conn->prepare("
                        SELECT
                            id,
                            zone_id,
                            year,
                            month,
                            status,
                            submitted_by,
                            submitted_at
                        FROM monthly_submissions
                        WHERE id = ?
                          AND zone_id = ?
                        FOR UPDATE
                    ");
                    $stmt->execute([
                        $request['submission_id'],
                        $request['zone_id']
                    ]);
                    $submission = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$submission) {
                        throw new RuntimeException(
                            'The monthly submission linked to this request was not found.'
                        );
                    }

                    if ($submission['status'] !== 'submitted') {
                        throw new RuntimeException(
                            'This report is no longer submitted. It cannot be reopened through this request.'
                        );
                    }

                    $previousSubmittedBy = $submission['submitted_by'];
                    $previousSubmittedAt = $submission['submitted_at'];

                    // Reopen the report.
                    $update = $conn->prepare("
                        UPDATE monthly_submissions
                        SET status = 'draft',
                            submitted_by = NULL,
                            submitted_at = NULL
                        WHERE id = ?
                          AND status = 'submitted'
                    ");
                    $update->execute([$submission['id']]);

                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException('Unable to reopen the report.');
                    }

                    // Rebuild the Zone FIFO history within this transaction.
                    zoneStockRebuildBatches($conn, (int)$submission['zone_id']);

                    // Mark the Zone request as approved.
                    $updateRequest = $conn->prepare("
                        UPDATE submission_reopen_requests
                        SET status = 'approved',
                            reviewed_by = ?,
                            reviewed_at = NOW(),
                            admin_note = ?
                        WHERE id = ?
                          AND status = 'pending'
                    ");
                    $updateRequest->execute([
                        $adminId,
                        $adminNote !== '' ? $adminNote : null,
                        $requestId
                    ]);

                    if ($updateRequest->rowCount() !== 1) {
                        throw new RuntimeException('Unable to update the reopening request.');
                    }

                    $details = json_encode([
                        'request_id' => $requestId,
                        'request_reason' => $request['reason'],
                        'admin_note' => $adminNote,
                        'previous_submitted_by' => $previousSubmittedBy,
                        'previous_submitted_at' => $previousSubmittedAt,
                        'action' => 'Zone reopening request approved and report reopened'
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                    $log = $conn->prepare("
                        INSERT INTO submission_logs
                            (zone_id, user_id, submission_id, action, details)
                        VALUES
                            (?, ?, ?, 'ADMIN_APPROVE_REOPEN_REQUEST', ?)
                    ");
                    $log->execute([
                        $submission['zone_id'],
                        $adminId,
                        $submission['id'],
                        $details
                    ]);

                    $message = 'Request approved successfully. The report has been reopened for the Zone.';
                } else {
                    // Rejecting a request does not change the report status.
                    $updateRequest = $conn->prepare("
                        UPDATE submission_reopen_requests
                        SET status = 'rejected',
                            reviewed_by = ?,
                            reviewed_at = NOW(),
                            admin_note = ?
                        WHERE id = ?
                          AND status = 'pending'
                    ");
                    $updateRequest->execute([
                        $adminId,
                        $adminNote !== '' ? $adminNote : null,
                        $requestId
                    ]);

                    if ($updateRequest->rowCount() !== 1) {
                        throw new RuntimeException('Unable to reject the reopening request.');
                    }

                    $details = json_encode([
                        'request_id' => $requestId,
                        'request_reason' => $request['reason'],
                        'admin_note' => $adminNote,
                        'action' => 'Zone reopening request rejected'
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                    $log = $conn->prepare("
                        INSERT INTO submission_logs
                            (zone_id, user_id, submission_id, action, details)
                        VALUES
                            (?, ?, ?, 'ADMIN_REJECT_REOPEN_REQUEST', ?)
                    ");
                    $log->execute([
                        $request['zone_id'],
                        $adminId,
                        $request['submission_id'],
                        $details
                    ]);

                    $message = 'Reopening request rejected. The report remains submitted and locked.';
                }

            /*
             * Direct Admin reopening.
             */
            } elseif ($action === 'direct_reopen') {
                $submissionId = filter_var(
                    $_POST['submission_id'] ?? null,
                    FILTER_VALIDATE_INT
                );

                $reason = trim((string)($_POST['reason'] ?? ''));

                if (!$submissionId || $submissionId < 1) {
                    throw new RuntimeException('Invalid submission selected.');
                }

                if ($reason === '') {
                    throw new RuntimeException('Please provide a reason for reopening this report.');
                }

                if (mb_strlen($reason) > 1000) {
                    throw new RuntimeException('Reason cannot exceed 1000 characters.');
                }

                // Lock the submission.
                $stmt = $conn->prepare("
                    SELECT
                        id,
                        zone_id,
                        year,
                        month,
                        status,
                        submitted_by,
                        submitted_at
                    FROM monthly_submissions
                    WHERE id = ?
                    FOR UPDATE
                ");
                $stmt->execute([$submissionId]);
                $submission = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$submission) {
                    throw new RuntimeException('The selected submission was not found.');
                }

                if ($submission['status'] !== 'submitted') {
                    throw new RuntimeException('Only submitted reports can be reopened.');
                }

                $previousSubmittedBy = $submission['submitted_by'];
                $previousSubmittedAt = $submission['submitted_at'];

                $update = $conn->prepare("
                    UPDATE monthly_submissions
                    SET status = 'draft',
                        submitted_by = NULL,
                        submitted_at = NULL
                    WHERE id = ?
                      AND status = 'submitted'
                ");
                $update->execute([$submissionId]);

                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('Unable to reopen the submission.');
                }

                // Rebuild FIFO history after changing the report status.
                zoneStockRebuildBatches($conn, (int)$submission['zone_id']);

                /*
                 * If a Zone already has a pending request for this report,
                 * close it as approved because Admin has now reopened the report.
                 */
                $closePending = $conn->prepare("
                    UPDATE submission_reopen_requests
                    SET status = 'approved',
                        reviewed_by = ?,
                        reviewed_at = NOW(),
                        admin_note = 'Closed because Admin directly reopened this report.'
                    WHERE submission_id = ?
                      AND status = 'pending'
                ");
                $closePending->execute([$adminId, $submissionId]);

                $details = json_encode([
                    'reason' => $reason,
                    'previous_submitted_by' => $previousSubmittedBy,
                    'previous_submitted_at' => $previousSubmittedAt,
                    'closed_pending_requests' => $closePending->rowCount(),
                    'action' => 'Submission directly reopened by Admin'
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $log = $conn->prepare("
                    INSERT INTO submission_logs
                        (zone_id, user_id, submission_id, action, details)
                    VALUES
                        (?, ?, ?, 'ADMIN_REOPEN_SUBMISSION', ?)
                ");
                $log->execute([
                    $submission['zone_id'],
                    $adminId,
                    $submissionId,
                    $details
                ]);

                $message = 'Monthly report reopened successfully. The Zone can now correct and resubmit it.';

            } else {
                throw new RuntimeException('Invalid administrative action.');
            }

            $conn->commit();

        } catch (Throwable $ex) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            if ($ex instanceof RuntimeException) {
                $error = $ex->getMessage();
            } else {
                error_log('Admin reopen submission error: ' . $ex->getMessage());
                $error = 'An unexpected error occurred. Please check the application error log.';
            }
        }
    }
}

/*
 * Load pending Zone requests.
 * These are the unread/action-required notifications on this page.
 */
$pendingRequests = [];

try {
    $stmt = $conn->query("
        SELECT
            r.id AS request_id,
            r.submission_id,
            r.zone_id,
            r.requested_by,
            r.reason,
            r.created_at,
            ms.year,
            ms.month,
            ms.status AS submission_status,
            z.name AS zone_name,
            requester.username AS requester_name
        FROM submission_reopen_requests r
        INNER JOIN monthly_submissions ms
            ON ms.id = r.submission_id
        INNER JOIN zones z
            ON z.id = r.zone_id
        LEFT JOIN users requester
            ON requester.id = r.requested_by
        WHERE r.status = 'pending'
        ORDER BY r.created_at ASC, r.id ASC
    ");
    $pendingRequests = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $ex) {
    error_log('Admin pending reopen requests error: ' . $ex->getMessage());
    $error = $error ?: 'Unable to load pending Zone reopening requests.';
}

$pendingRequestCount = count($pendingRequests);

/*
 * Load submitted reports for the Direct Admin Reopening tab.
 */
$submissions = [];

try {
    $stmt = $conn->query("
        SELECT
            ms.id,
            ms.zone_id,
            ms.year,
            ms.month,
            ms.submitted_at,
            z.name AS zone_name,
            u.username AS submitted_by_name
        FROM monthly_submissions ms
        INNER JOIN zones z
            ON z.id = ms.zone_id
        LEFT JOIN users u
            ON u.id = ms.submitted_by
        WHERE ms.status = 'submitted'
        ORDER BY ms.year DESC, ms.month DESC, z.name ASC
    ");
    $submissions = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $ex) {
    error_log('Admin submitted reports error: ' . $ex->getMessage());
    $error = $error ?: 'Unable to load submitted reports.';
}

$showRequestsTab = $pendingRequestCount > 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reopen Monthly Reports | Agriculture Inventory</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <style>
        body {
            background: #f4f7f4;
            font-family: Arial, sans-serif;
            color: #24352a;
        }

        .topbar {
            background: #14532d;
            color: #fff;
            padding: 17px 0;
        }

        .page-title {
            color: #14532d;
            font-weight: 700;
        }

        .content-card {
            background: #fff;
            border: 1px solid #e1e9e2;
            border-radius: 12px;
            padding: 22px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .035);
        }

        .warning-note {
            background: #fff8e7;
            border: 1px solid #f0d99b;
            color: #745b16;
            padding: 15px;
            border-radius: 9px;
            font-size: 13px;
        }

        .table th {
            background: #edf5ee;
            color: #245434;
            font-size: 13px;
            white-space: nowrap;
        }

        .table td {
            vertical-align: middle;
            font-size: 13px;
        }

        .reason-box {
            min-width: 220px;
        }

        .request-card {
            border: 1px solid #e1e9e2;
            border-radius: 10px;
            padding: 18px;
            margin-bottom: 15px;
            background: #fff;
        }

        .request-reason {
            background: #f7faf7;
            border-left: 4px solid #d6a43b;
            padding: 12px;
            border-radius: 5px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .notification-count {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 21px;
            height: 21px;
            padding: 0 6px;
            border-radius: 20px;
            background: #dc3545;
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            margin-left: 5px;
        }

        .notification-banner {
            border: 1px solid #f0d99b;
            background: #fff8e7;
            color: #745b16;
            border-radius: 10px;
            padding: 14px 16px;
        }

        .nav-tabs .nav-link {
            color: #42634b;
            font-weight: 600;
            padding: 12px 18px;
        }

        .nav-tabs .nav-link.active {
            color: #14532d;
            border-top: 3px solid #198754;
            font-weight: 700;
        }

        .tab-content {
            padding-top: 18px;
        }

        .empty-state {
            text-align: center;
            padding: 35px 15px;
            color: #718078;
        }

        .empty-state .empty-icon {
            font-size: 34px;
            margin-bottom: 8px;
        }

        .footer {
            text-align: center;
            color: #829087;
            font-size: 12px;
            padding: 25px 0;
        }

        @media (max-width: 576px) {
            .content-card {
                padding: 15px;
            }

            .nav-tabs .nav-link {
                padding: 10px 12px;
                font-size: 13px;
            }
        }
    </style>
</head>

<body>

<header class="topbar">
    <div class="container d-flex justify-content-between align-items-center gap-3">
        <div>
            <strong>AGRICULTURE INVENTORY MANAGEMENT</strong>
            <div class="small text-white-50">Administrative Controls</div>
        </div>

        <a href="dashboard.php" class="btn btn-sm btn-outline-light">
            Back to Dashboard
        </a>
    </div>
</header>

<main class="container py-4">

    <div class="mb-4">
        <h2 class="page-title mb-1">Reopen Monthly Submission</h2>
        <p class="text-secondary mb-0">
            Manage Zone reopening requests or reopen submitted reports directly.
        </p>
    </div>

    <?php if ($message !== ''): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= e($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= e($error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($pendingRequestCount > 0): ?>
        <div class="notification-banner mb-3 d-flex align-items-center gap-3">
            <div class="fs-3" aria-hidden="true">🔔</div>
            <div>
                <strong>
                    <?= $pendingRequestCount ?>
                    pending Zone <?= $pendingRequestCount === 1 ? 'request' : 'requests' ?>
                </strong>
                <div class="small">
                    New reopening request<?= $pendingRequestCount === 1 ? ' is' : 's are' ?>
                    waiting for your review. Open the Zone Requests tab to take action.
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="warning-note mb-3">
        <strong>Important:</strong>
        Approving a Zone request or directly reopening a report changes its status to Draft.
        Existing stock entries are preserved, and Zone FIFO batch history is rebuilt in the
        same transaction. Rejecting a request leaves the report submitted and locked.
        All administrative actions are recorded in the audit log.
    </div>

    <!-- Tabs -->
    <ul class="nav nav-tabs" id="reopenTabs" role="tablist">

        <li class="nav-item" role="presentation">
            <button
                class="nav-link <?= $showRequestsTab ? 'active' : '' ?>"
                id="requests-tab"
                data-bs-toggle="tab"
                data-bs-target="#requests-pane"
                type="button"
                role="tab"
                aria-controls="requests-pane"
                aria-selected="<?= $showRequestsTab ? 'true' : 'false' ?>"
            >
                🔔 Zone Requests
                <?php if ($pendingRequestCount > 0): ?>
                    <span class="notification-count">
                        <?= $pendingRequestCount ?>
                    </span>
                <?php endif; ?>
            </button>
        </li>

        <li class="nav-item" role="presentation">
            <button
                class="nav-link <?= !$showRequestsTab ? 'active' : '' ?>"
                id="direct-tab"
                data-bs-toggle="tab"
                data-bs-target="#direct-pane"
                type="button"
                role="tab"
                aria-controls="direct-pane"
                aria-selected="<?= !$showRequestsTab ? 'true' : 'false' ?>"
            >
                Direct Admin Reopening
            </button>
        </li>

    </ul>

    <div class="tab-content" id="reopenTabsContent">

        <!-- Zone Requests Tab -->
        <div
            class="tab-pane fade <?= $showRequestsTab ? 'show active' : '' ?>"
            id="requests-pane"
            role="tabpanel"
            aria-labelledby="requests-tab"
            tabindex="0"
        >

            <section class="content-card">

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h5 class="fw-bold mb-1">Zone Reopening Requests</h5>
                        <div class="text-secondary small">
                            Review the reason and approve or reject each request.
                        </div>
                    </div>

                    <span class="badge text-bg-warning">
                        <?= $pendingRequestCount ?> Pending
                    </span>
                </div>

                <?php if (empty($pendingRequests)): ?>

                    <div class="empty-state">
                        <div class="empty-icon">✓</div>
                        <h6 class="fw-bold">No pending requests</h6>
                        <p class="mb-0">All Zone reopening requests have been reviewed.</p>
                    </div>

                <?php else: ?>

                    <?php foreach ($pendingRequests as $request): ?>
                        <?php
                        $monthName = date(
                            'F',
                            mktime(0, 0, 0, (int)$request['month'], 1)
                        );
                        ?>

                        <article class="request-card">

                            <div class="row g-3">

                                <div class="col-md-3 col-6">
                                    <small class="text-muted d-block">Zone</small>
                                    <strong><?= e($request['zone_name']) ?></strong>
                                </div>

                                <div class="col-md-3 col-6">
                                    <small class="text-muted d-block">Reporting Month</small>
                                    <strong><?= e($monthName . ' ' . $request['year']) ?></strong>
                                </div>

                                <div class="col-md-3 col-6">
                                    <small class="text-muted d-block">Requested By</small>
                                    <strong><?= e($request['requester_name'] ?? 'Unknown') ?></strong>
                                </div>

                                <div class="col-md-3 col-6">
                                    <small class="text-muted d-block">Request Date</small>
                                    <strong>
                                        <?= e(date(
                                            'd M Y, h:i A',
                                            strtotime($request['created_at'])
                                        )) ?>
                                    </strong>
                                </div>

                            </div>

                            <hr>

                            <div class="mb-3">
                                <strong class="d-block mb-2">Reason Provided by Zone</strong>
                                <div class="request-reason"><?= e($request['reason']) ?></div>
                            </div>

                            <?php if ($request['submission_status'] !== 'submitted'): ?>

                                <div class="alert alert-warning mb-0">
                                    This report is no longer submitted. No action can be taken
                                    through this request.
                                </div>

                            <?php else: ?>

                                <form method="POST" action="reopen-submission.php">

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e(csrf_token()) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="request_id"
                                        value="<?= (int)$request['request_id'] ?>"
                                    >

                                    <div class="mb-3">
                                        <label class="form-label fw-semibold">
                                            Admin Remarks <span class="text-muted fw-normal">(Optional)</span>
                                        </label>
                                        <textarea
                                            name="admin_note"
                                            class="form-control"
                                            rows="2"
                                            maxlength="1000"
                                            placeholder="Enter remarks for the Zone..."
                                        ></textarea>
                                    </div>

                                    <div class="d-flex gap-2 flex-wrap">

                                        <button
                                            type="submit"
                                            name="action"
                                            value="approve_request"
                                            class="btn btn-success"
                                            onclick="return confirm('Approve this request and reopen the monthly report?');"
                                        >
                                            ✓ Approve &amp; Reopen
                                        </button>

                                        <button
                                            type="submit"
                                            name="action"
                                            value="reject_request"
                                            class="btn btn-outline-danger"
                                            onclick="return confirm('Reject this request? The report will remain submitted and locked.');"
                                        >
                                            ✕ Reject Request
                                        </button>

                                    </div>

                                </form>

                            <?php endif; ?>

                        </article>
                    <?php endforeach; ?>

                <?php endif; ?>

            </section>

        </div>

        <!-- Direct Admin Reopening Tab -->
        <div
            class="tab-pane fade <?= !$showRequestsTab ? 'show active' : '' ?>"
            id="direct-pane"
            role="tabpanel"
            aria-labelledby="direct-tab"
            tabindex="0"
        >

            <section class="content-card">

                <div class="mb-3">
                    <h5 class="fw-bold mb-1">Direct Admin Reopening</h5>
                    <p class="text-secondary small mb-0">
                        Reopen a submitted monthly report directly without waiting for a Zone request.
                    </p>
                </div>

                <?php if (empty($submissions)): ?>

                    <div class="empty-state">
                        <div class="empty-icon">📄</div>
                        <h6 class="fw-bold">No submitted reports available</h6>
                        <p class="mb-0">There are currently no submitted reports to reopen.</p>
                    </div>

                <?php else: ?>

                    <div class="table-responsive">

                        <table class="table table-bordered table-hover align-middle">

                            <thead>
                                <tr>
                                    <th>Zone</th>
                                    <th>Reporting Month</th>
                                    <th>Submitted By</th>
                                    <th>Submitted At</th>
                                    <th style="min-width: 260px;">Reopening Reason</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php foreach ($submissions as $row): ?>
                                    <?php $formId = 'reopen-form-' . (int)$row['id']; ?>

                                    <tr>

                                        <td class="fw-semibold">
                                            <?= e($row['zone_name']) ?>
                                        </td>

                                        <td>
                                            <?= e(date(
                                                'F Y',
                                                mktime(0, 0, 0, (int)$row['month'], 1)
                                            )) ?>
                                        </td>

                                        <td>
                                            <?= e($row['submitted_by_name'] ?? 'Unknown') ?>
                                        </td>

                                        <td>
                                            <?= e($row['submitted_at'] ?? '-') ?>
                                        </td>

                                        <td>
                                            <form
                                                method="POST"
                                                action="reopen-submission.php"
                                                id="<?= e($formId) ?>"
                                            >
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e(csrf_token()) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="submission_id"
                                                    value="<?= (int)$row['id'] ?>"
                                                >

                                                <textarea
                                                    name="reason"
                                                    class="form-control form-control-sm reason-box"
                                                    rows="2"
                                                    maxlength="1000"
                                                    placeholder="Enter reason for reopening..."
                                                    required
                                                ></textarea>
                                            </form>
                                        </td>

                                        <td>
                                            <button
                                                type="submit"
                                                form="<?= e($formId) ?>"
                                                name="action"
                                                value="direct_reopen"
                                                class="btn btn-sm btn-warning text-nowrap"
                                                onclick="return confirm('Are you sure you want to reopen this report directly?');"
                                            >
                                                Reopen Report
                                            </button>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                <?php endif; ?>

            </section>

        </div>

    </div>

    <div class="footer">
        Agriculture Inventory Management System
    </div>

</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
