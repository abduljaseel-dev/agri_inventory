<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

require_role('zone');

$user = current_user();
$zoneId = (int)$user['zone_id'];
$userId = (int)$user['id'];

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$error = '';
$success = '';
$reports = [];
$requests = [];

try {

    // Handle a new reopening request
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException(
                'Security token expired. Refresh the page and try again.'
            );
        }

        $submissionId = filter_var(
            $_POST['submission_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $reason = trim((string)($_POST['reason'] ?? ''));

        if (!$submissionId || $submissionId <= 0) {
            throw new RuntimeException('Please select a valid report.');
        }

        if ($reason === '') {
            throw new RuntimeException(
                'Please explain why the report needs to be reopened.'
            );
        }

        if (mb_strlen($reason) > 1000) {
            throw new RuntimeException(
                'The reason cannot exceed 1000 characters.'
            );
        }

        $conn->beginTransaction();

        // Lock and verify the selected report
        $stmt = $conn->prepare("
            SELECT id, year, month, status
            FROM monthly_submissions
            WHERE id = ?
              AND zone_id = ?
            FOR UPDATE
        ");

        $stmt->execute([$submissionId, $zoneId]);
        $submission = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$submission) {
            throw new RuntimeException(
                'The selected report could not be found.'
            );
        }

        if ($submission['status'] !== 'submitted') {
            throw new RuntimeException(
                'Only submitted reports can be requested for reopening.'
            );
        }

        // Check for an existing pending request
        $stmt = $conn->prepare("
            SELECT id
            FROM submission_reopen_requests
            WHERE submission_id = ?
              AND status = 'pending'
            LIMIT 1
        ");

        $stmt->execute([$submissionId]);

        if ($stmt->fetch()) {
            throw new RuntimeException(
                'A reopening request for this report is already pending.'
            );
        }

        // Insert the reopening request
        $stmt = $conn->prepare("
            INSERT INTO submission_reopen_requests (
                submission_id,
                zone_id,
                requested_by,
                reason
            ) VALUES (?, ?, ?, ?)
        ");

        $stmt->execute([
            $submissionId,
            $zoneId,
            $userId,
            $reason
        ]);

        $requestId = (int)$conn->lastInsertId();

        // Record activity
        $monthName = date(
            'F',
            mktime(0, 0, 0, (int)$submission['month'], 1)
        );

        $log = $conn->prepare("
            INSERT INTO submission_logs (
                zone_id,
                user_id,
                submission_id,
                action,
                details
            ) VALUES (?, ?, ?, ?, ?)
        ");

        $log->execute([
            $zoneId,
            $userId,
            $submissionId,
            'REQUEST_REOPEN_SUBMISSION',
            "Requested reopening of {$monthName} {$submission['year']}. Request ID: {$requestId}. Reason: {$reason}"
        ]);

        $conn->commit();

        header('Location: request-reopen.php?requested=1');
        exit;
    }

    // Load submitted reports belonging to this Zone
    $stmt = $conn->prepare("
        SELECT
            ms.id,
            ms.year,
            ms.month,
            ms.submitted_at,
            EXISTS (
                SELECT 1
                FROM submission_reopen_requests r
                WHERE r.submission_id = ms.id
                  AND r.status = 'pending'
            ) AS has_pending_request
        FROM monthly_submissions ms
        WHERE ms.zone_id = ?
          AND ms.status = 'submitted'
        ORDER BY ms.year DESC, ms.month DESC
    ");

    $stmt->execute([$zoneId]);
    $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Load request history with reporting period from monthly_submissions
    $stmt = $conn->prepare("
        SELECT
            r.id,
            r.submission_id,
            r.reason,
            r.status,
            r.admin_note,
            r.created_at,
            r.reviewed_at,
            ms.year,
            ms.month,
            reviewer.username AS reviewer_name
        FROM submission_reopen_requests r
        INNER JOIN monthly_submissions ms
            ON ms.id = r.submission_id
        LEFT JOIN users reviewer
            ON reviewer.id = r.reviewed_by
        WHERE r.zone_id = ?
        ORDER BY r.created_at DESC, r.id DESC
    ");

    $stmt->execute([$zoneId]);
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Zone reopen request error: ' . $e->getMessage());

    if ($e instanceof PDOException) {
        $error = 'A database error occurred. Please try again.';
    } else {
        $error = $e->getMessage();
    }
}

if (isset($_GET['requested'])) {
    $success = 'Your reopening request has been submitted to Admin successfully.';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Request Report Reopening | Agriculture Stock Management</title>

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

        .btn-agri {
            background: #176b3a;
            color: #fff;
            border: none;
        }

        .btn-agri:hover {
            background: #10552d;
            color: #fff;
        }

        .table thead th {
            background: #eaf3eb;
            color: #285538;
            font-size: 13px;
            vertical-align: middle;
        }

        .table td {
            font-size: 13px;
            vertical-align: middle;
        }

        .status {
            font-size: 12px;
            font-weight: 700;
            padding: 6px 10px;
            border-radius: 20px;
            display: inline-block;
        }

        .status-pending {
            background: #fff3cd;
            color: #856404;
        }

        .status-approved {
            background: #d1e7dd;
            color: #0f5132;
        }

        .status-rejected {
            background: #f8d7da;
            color: #842029;
        }

        .footer {
            color: #829084;
            font-size: 12px;
            padding: 25px 0;
        }
    </style>
</head>

<body>

<header class="topbar">
    <div class="container d-flex justify-content-between align-items-center">
        <div>
            <div class="brand">AGRICULTURE STOCK MANAGEMENT</div>
            <small>Monthly Report Reopening Requests</small>
        </div>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            Back to Dashboard
        </a>
    </div>
</header>

<main class="container py-4">

    <div class="mb-4">
        <h3 class="page-title">Request Report Reopening</h3>

        <p class="subtitle mb-0">
            Request Admin to temporarily unlock a submitted monthly report
            if you need to correct an entry.
        </p>
    </div>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success">
            <?= e($success) ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="alert alert-info">
        <strong>Important:</strong>
        Submitting a request does not unlock your report.
        The report will remain locked until Admin approves and reopens it.
    </div>

    <!-- NEW REQUEST -->
    <section class="panel mb-4">

        <h5 class="page-title mb-3">Submit a Reopening Request</h5>

        <?php if (empty($reports)): ?>

            <div class="alert alert-secondary mb-0">
                You currently have no submitted reports available for reopening.
            </div>

        <?php else: ?>

            <form method="POST" action="request-reopen.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrf_token()) ?>"
                >

                <div class="mb-3">
                    <label for="submission_id" class="form-label fw-semibold">
                        Select Reporting Month
                    </label>

                    <select
                        name="submission_id"
                        id="submission_id"
                        class="form-select"
                        required
                    >
                        <option value="">-- Select a submitted report --</option>

                        <?php foreach ($reports as $report): ?>

                            <?php
                                $monthName = date(
                                    'F',
                                    mktime(0, 0, 0, (int)$report['month'], 1)
                                );
                            ?>

                            <option
                                value="<?= (int)$report['id'] ?>"
                                <?= (int)$report['has_pending_request'] === 1
                                    ? 'disabled'
                                    : '' ?>
                            >
                                <?= e($monthName . ' ' . $report['year']) ?>

                                <?= (int)$report['has_pending_request'] === 1
                                    ? ' - Request Pending'
                                    : '' ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="mb-3">
                    <label for="reason" class="form-label fw-semibold">
                        Reason for Reopening
                    </label>

                    <textarea
                        name="reason"
                        id="reason"
                        class="form-control"
                        rows="4"
                        maxlength="1000"
                        placeholder="Explain the mistake or correction required..."
                        required
                    ></textarea>

                    <small class="text-muted">
                        Maximum 1000 characters.
                    </small>
                </div>

                <button type="submit" class="btn btn-agri">
                    Submit Request to Admin
                </button>

            </form>

        <?php endif; ?>

    </section>

    <!-- REQUEST HISTORY -->
    <section class="panel">

        <div class="d-flex justify-content-between align-items-center mb-3">
            <h5 class="page-title mb-0">My Reopening Requests</h5>

            <span class="badge text-bg-success">
                <?= count($requests) ?> Requests
            </span>
        </div>

        <?php if (empty($requests)): ?>

            <div class="alert alert-secondary mb-0">
                You have not submitted any reopening requests yet.
            </div>

        <?php else: ?>

            <div class="table-responsive">

                <table class="table table-bordered table-hover">

                    <thead>
                        <tr>
                            <th>Reporting Month</th>
                            <th>Reason</th>
                            <th>Request Date</th>
                            <th>Status</th>
                            <th>Admin Remarks</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($requests as $request): ?>

                        <?php
                            $monthName = date(
                                'F',
                                mktime(0, 0, 0, (int)$request['month'], 1)
                            );

                            $statusClass = match ($request['status']) {
                                'approved' => 'status-approved',
                                'rejected' => 'status-rejected',
                                default => 'status-pending'
                            };
                        ?>

                        <tr>

                            <td class="fw-semibold">
                                <?= e($monthName . ' ' . $request['year']) ?>
                            </td>

                            <td>
                                <?= nl2br(e($request['reason'])) ?>
                            </td>

                            <td>
                                <?= e(date(
                                    'd M Y, h:i A',
                                    strtotime($request['created_at'])
                                )) ?>
                            </td>

                            <td>
                                <span class="status <?= e($statusClass) ?>">
                                    <?= e(ucfirst($request['status'])) ?>
                                </span>

                                <?php if (!empty($request['reviewed_at'])): ?>
                                    <small class="d-block text-muted mt-1">
                                        <?= e(date(
                                            'd M Y, h:i A',
                                            strtotime($request['reviewed_at'])
                                        )) ?>
                                    </small>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?php if (!empty($request['admin_note'])): ?>
                                    <?= nl2br(e($request['admin_note'])) ?>
                                <?php elseif ($request['status'] === 'pending'): ?>
                                    <span class="text-muted">
                                        Awaiting Admin review
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted">No remarks</span>
                                <?php endif; ?>

                                <?php if (!empty($request['reviewer_name'])): ?>
                                    <small class="d-block text-muted mt-1">
                                        Reviewed by:
                                        <?= e($request['reviewer_name']) ?>
                                    </small>
                                <?php endif; ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php endif; ?>

    </section>

    <div class="footer text-center">
        Agriculture Stock Management System
    </div>

</main>

</body>
</html>
