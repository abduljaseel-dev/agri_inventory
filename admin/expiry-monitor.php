<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../expiry_service.php';

require_role('admin');

function eh($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

try {
    expiryRunDailyReminders($conn);
} catch (Throwable $e) {
    error_log('Expiry reminder error: ' . $e->getMessage());
}

// Get current remaining batch quantities.
$batches = expiryCalculateBatches($conn);

$q = $conn->query("
    SELECT
        a.*,
        z.name AS zone_name,
        i.item_name,
        i.unit,
        u.username AS resolved_by_name
    FROM stock_expiry_alerts a
    INNER JOIN zones z ON z.id = a.zone_id
    INNER JOIN items i ON i.id = a.item_id
    LEFT JOIN users u ON u.id = a.resolved_by
    ORDER BY
        (a.status = 'pending') DESC,
        a.expiry_date ASC
");

$alerts = $q->fetchAll(PDO::FETCH_ASSOC);

$pending = 0;

foreach ($alerts as $a) {
    if ($a['status'] === 'pending') {
        $pending++;
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Expiry Monitoring</title>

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
            <div class="topbar-subtitle">Administration Portal</div>
        </div>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            ← Dashboard
        </a>

    </div>
</header>

<main class="container py-4">

    <h3 class="text-success mb-1">Stock Expiry Monitoring</h3>

    <p class="text-muted">
        Monitor expired stock quantities and zone-wise resolution status.
        Only the concerned zone can resolve its pending expiry alert.
    </p>

    <div class="alert alert-warning">
        <strong><?= number_format($pending) ?></strong>
        unresolved expiry alert(s).
    </div>

    <div class="card shadow-sm border-0">

        <div class="card-header bg-white py-3">
            <h6 class="mb-0 fw-bold">Expiry Records</h6>
        </div>

        <div class="table-responsive">

            <table class="table table-striped align-middle mb-0">

                <thead class="table-light">
                    <tr>
                        <th>Zone</th>
                        <th>Item</th>
                        <th>Location</th>
                        <th>Receipt Month</th>
                        <th>Expiry Date</th>
                        <th>Remaining</th>
                        <th>Status</th>
                        <th>Resolution Details</th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($alerts as $a): ?>

                    <?php
                    // Identify the correct batch source.
                    if (
                        !empty($a['source_zone_batch_id'])
                    ) {
                        $key = 'zone:' .
                            (int)$a['source_zone_batch_id'];

                    } elseif (
                        !empty($a['source_initial_balance_id'])
                    ) {
                        $key = 'initial:' .
                            (int)$a['source_initial_balance_id'];

                    } elseif (
                        !empty($a['source_movement_id'])
                    ) {
                        $key = 'movement:' .
                            (int)$a['source_movement_id'];

                    } else {
                        $key = '';
                    }

                    $batch = $key !== ''
                        ? ($batches[$key] ?? null)
                        : null;

                    $qty = $batch
                        ? (float)$batch['remaining_quantity']
                        : 0.0;

                    // Display the correct stock location.
                    if ($a['location'] === 'zone_stock') {
                        $locationLabel = 'Zone Stock';
                    } elseif ($a['location'] === 'main_store') {
                        $locationLabel = 'Main Store';
                    } else {
                        $locationLabel = 'Sub-depot';
                    }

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

                    $statusColor = $a['status'] === 'pending'
                        ? 'danger'
                        : (
                            $a['status'] === 'depleted'
                                ? 'secondary'
                                : 'success'
                        );
                    ?>

                    <tr>

                        <td><?= eh($a['zone_name']) ?></td>

                        <td><?= eh($a['item_name']) ?></td>

                        <td><?= eh($locationLabel) ?></td>

                        <td><?= eh($receiptMonth) ?></td>

                        <td>
                            <?= eh(date(
                                'd M Y',
                                strtotime($a['expiry_date'])
                            )) ?>
                        </td>

                        <td>
                            <strong><?= number_format($qty, 3) ?></strong>
                            <?= eh($a['unit']) ?>
                        </td>

                        <td>
                            <span class="badge text-bg-<?= $statusColor ?>">
                                <?= eh(ucwords(
                                    str_replace('_', ' ', $a['status'])
                                )) ?>
                            </span>
                        </td>

                        <td>

                            <?= eh($a['resolved_by_name'] ?? '—') ?>

                            <?php if ($a['resolved_at']): ?>
                                <br>
                                <small class="text-muted">
                                    <?= eh(date(
                                        'd M Y h:i A',
                                        strtotime($a['resolved_at'])
                                    )) ?>
                                </small>
                            <?php endif; ?>

                            <?php if ($a['resolution_note']): ?>
                                <br>
                                <small>
                                    <?= eh($a['resolution_note']) ?>
                                </small>
                            <?php endif; ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

                <?php if (!$alerts): ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">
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
