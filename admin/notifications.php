<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid security token. Please refresh and try again.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'mark_read') {
        $notificationId = filter_input(
            INPUT_POST,
            'notification_id',
            FILTER_VALIDATE_INT
        );

        if ($notificationId && $notificationId > 0) {
            $stmt = $conn->prepare("
                UPDATE admin_notifications
                SET is_read = 1
                WHERE id = ?
            ");
            $stmt->execute([$notificationId]);
        }
    } elseif ($action === 'mark_all_read') {
        $conn->exec("
            UPDATE admin_notifications
            SET is_read = 1
            WHERE is_read = 0
        ");
    }

    header('Location: notifications.php');
    exit;
}

$unreadCount = (int) $conn->query("
    SELECT COUNT(*)
    FROM admin_notifications
    WHERE is_read = 0
")->fetchColumn();

$totalCount = (int) $conn->query("
    SELECT COUNT(*)
    FROM admin_notifications
")->fetchColumn();

$stmt = $conn->query("
    SELECT id, title, message, type, is_read, created_at
    FROM admin_notifications
    ORDER BY created_at DESC, id DESC
    LIMIT 100
");

$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
$csrfToken = csrf_token();

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$typeClasses = [
    'success' => 'success',
    'warning' => 'warning',
    'danger'  => 'danger',
    'info'    => 'info'
];

$typeIcons = [
    'success' => '✓',
    'warning' => '!',
    'danger'  => '×',
    'info'    => 'i'
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Admin Notifications | Agro Inventory</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

<style>
    
:root {
    --agri-green: #176b43;
    --agri-dark: #124b32;
    --agri-light: #eaf4ed;
    --agri-bg: #f5f7f5;
    --agri-border: #e5ebe6;
    --agri-text: #25352b;
    --agri-muted: #758279;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--agri-bg);
    color: var(--agri-text);
    font-family: "Segoe UI", Arial, sans-serif;
    font-size: 14px;
}

.navbar {
    background: var(--agri-dark);
    min-height: 68px;
    box-shadow: 0 2px 12px rgba(18, 75, 50, .12);
}

.navbar-brand {
    font-size: 15px;
    letter-spacing: 1.5px;
    font-weight: 750;
}

.navbar .btn {
    border-radius: 7px;
    font-weight: 600;
    padding: 7px 14px;
}

.page-heading {
    color: var(--agri-dark);
    font-size: 25px;
    font-weight: 750;
    letter-spacing: -.5px;
}

.summary-card {
    background: #fff;
    border: 1px solid var(--agri-border);
    border-radius: 11px;
    box-shadow: 0 2px 8px rgba(24, 55, 36, .035);
    transition: box-shadow .2s ease, transform .2s ease;
}

.summary-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 7px 18px rgba(24, 55, 36, .07);
}

.summary-number {
    color: var(--agri-green);
    font-size: 29px;
    font-weight: 750;
    line-height: 1.5;
}

.notification-card {
    background: #fff;
    border: 1px solid var(--agri-border);
    border-radius: 11px;
    box-shadow: 0 2px 8px rgba(24, 55, 36, .035);
    transition: border-color .2s ease, box-shadow .2s ease;
}

.notification-card:hover {
    border-color: #c8dbce;
    box-shadow: 0 6px 18px rgba(24, 55, 36, .065);
}

.notification-unread {
    border-left: 4px solid var(--agri-green);
    background: #fcfefc;
}

.notification-icon {
    width: 43px;
    height: 43px;
    min-width: 43px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    font-weight: 700;
}

.icon-success {
    background: #e6f4eb;
    color: #187443;
}

.icon-warning {
    background: #fff5df;
    color: #a8750b;
}

.icon-danger {
    background: #fce9e9;
    color: #bc3939;
}

.icon-info {
    background: #e8f2fa;
    color: #276a9b;
}

.notification-card h6 {
    color: #24372b;
    font-size: 15px;
    font-weight: 700;
}

.notification-message {
    color: #647168;
    font-size: 13px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.notification-date {
    color: var(--agri-muted);
    font-size: 12px;
    white-space: nowrap;
}

.badge {
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .45px;
    padding: 5px 8px;
    border-radius: 5px;
}

.btn-success {
    background: var(--agri-green);
    border-color: var(--agri-green);
}

.btn-success:hover {
    background: var(--agri-dark);
    border-color: var(--agri-dark);
}

.btn-outline-success {
    color: var(--agri-green);
    border-color: #b8d2c0;
    font-weight: 600;
    border-radius: 6px;
    padding: 6px 12px;
}

.btn-outline-success:hover {
    background: var(--agri-green);
    border-color: var(--agri-green);
    color: #fff;
}

.empty-state {
    background: #fff;
    border: 1px solid var(--agri-border);
    border-radius: 12px;
    padding: 65px 20px;
    text-align: center;
}

.empty-icon {
    width: 65px;
    height: 65px;
    display: inline-flex;
    justify-content: center;
    align-items: center;
    background: var(--agri-light);
    border-radius: 50%;
    color: var(--agri-green);
    font-size: 28px;
}

.empty-state h5 {
    font-weight: 700;
    color: var(--agri-dark);
}

@media (max-width: 576px) {
    .page-heading {
        font-size: 21px;
    }

    .notification-date {
        width: 100%;
    }

    .notification-card .card-body {
        padding: 16px !important;
    }

    .notification-icon {
        width: 36px;
        height: 36px;
        min-width: 36px;
        font-size: 17px;
    }
}

</style>
</head>

<body>

<nav class="navbar navbar-dark px-3 px-md-4 py-3">
    <div class="container-fluid">
        <span class="navbar-brand fw-bold">
            AGRO INVENTORY
        </span>

        <a href="dashboard.php" class="btn btn-outline-light btn-sm">
            ← Dashboard
        </a>
    </div>
</nav>

<div class="container-fluid px-3 px-md-4 py-4">

    <div class="d-flex flex-wrap justify-content-between
                align-items-center gap-3 mb-4">

        <div>
            <h3 class="page-heading mb-1">Admin Notifications</h3>
            <p class="text-muted mb-0">
                System alerts, database backups and recovery activities.
            </p>
        </div>

        <?php if ($unreadCount > 0): ?>
            <form method="POST">
                <input type="hidden" name="csrf_token"
                       value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action"
                       value="mark_all_read">

                <button type="submit" class="btn btn-success">
                    Mark All as Read
                </button>
            </form>
        <?php endif; ?>

    </div>

    <div class="row g-3 mb-4">

        <div class="col-md-6 col-lg-4">
            <div class="card summary-card p-3">
                <div class="text-muted small">Total Notifications</div>
                <div class="summary-number">
                    <?= $totalCount ?>
                </div>
            </div>
        </div>

        <div class="col-md-6 col-lg-4">
            <div class="card summary-card p-3">
                <div class="text-muted small">Unread Notifications</div>
                <div class="summary-number">
                    <?= $unreadCount ?>
                </div>
            </div>
        </div>

        <div class="col-md-6 col-lg-4">
            <div class="card summary-card p-3">
                <div class="text-muted small">Displayed Notifications</div>
                <div class="summary-number">
                    <?= count($notifications) ?>
                </div>
            </div>
        </div>

    </div>

    <h5 class="fw-bold mb-3">Recent Activity</h5>

    <?php if (empty($notifications)): ?>

        <div class="empty-state">
            <div class="empty-icon mb-3">✓</div>
            <h5>No Notifications</h5>
            <p class="text-muted mb-0">
                You're all caught up. No system notifications are available.
            </p>
        </div>

    <?php else: ?>

        <div class="row g-3">

            <?php foreach ($notifications as $notification): ?>

                <?php
                $type = $notification['type'];

                if (!isset($typeClasses[$type])) {
                    $type = 'info';
                }

                $isUnread = (int) $notification['is_read'] === 0;
                ?>

                <div class="col-12">

                    <div class="card notification-card
                        <?= $isUnread ? 'notification-unread' : '' ?>">

                        <div class="card-body p-3 p-md-4">

                            <div class="d-flex gap-3">

                                <div class="notification-icon
                                    icon-<?= e($type) ?>">
                                    <?= e($typeIcons[$type]) ?>
                                </div>

                                <div class="flex-grow-1">

                                    <div class="d-flex flex-wrap
                                                justify-content-between
                                                gap-2 mb-2">

                                        <div>
                                            <h6 class="fw-bold mb-1">
                                                <?= e($notification['title']) ?>
                                            </h6>

                                            <span class="badge text-bg-<?= e($typeClasses[$type]) ?>">
                                                <?= e(strtoupper($type)) ?>
                                            </span>

                                            <?php if ($isUnread): ?>
                                                <span class="badge text-bg-success">
                                                    NEW
                                                </span>
                                            <?php endif; ?>
                                        </div>

                                        <div class="notification-date">
                                            <?= e($notification['created_at']) ?>
                                        </div>

                                    </div>

                                    <p class="notification-message mb-3">
                                        <?= nl2br(e($notification['message'])) ?>
                                    </p>

                                    <?php if ($isUnread): ?>

                                        <form method="POST">
                                            <input type="hidden"
                                                   name="csrf_token"
                                                   value="<?= e($csrfToken) ?>">

                                            <input type="hidden"
                                                   name="action"
                                                   value="mark_read">

                                            <input type="hidden"
                                                   name="notification_id"
                                                   value="<?= (int) $notification['id'] ?>">

                                            <button type="submit"
                                                    class="btn btn-sm btn-outline-success">
                                                Mark as Read
                                            </button>
                                        </form>

                                    <?php else: ?>

                                        <small class="text-success">
                                            ✓ Read
                                        </small>

                                    <?php endif; ?>

                                </div>

                            </div>

                        </div>

                    </div>

                </div>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
