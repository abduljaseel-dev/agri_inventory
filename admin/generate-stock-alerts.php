<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid security token. Please refresh and try again.');
}

$year = filter_var($_POST['year'] ?? null, FILTER_VALIDATE_INT);
$month = filter_var($_POST['month'] ?? null, FILTER_VALIDATE_INT);

if (!$year || $year < 2000 || $year > 2100 ||
    !$month || $month < 1 || $month > 12) {
    exit('Invalid reporting period.');
}

try {
   $stmt = $conn->prepare("
    SELECT
        t.zone_id,
        t.item_id,
        z.name AS zone_name,
        i.item_name,
        i.unit,
        t.minimum_stock,
        s.closing_balance
    FROM zone_item_stock_thresholds t
    INNER JOIN zones z
        ON z.id = t.zone_id
    INNER JOIN items i
        ON i.id = t.item_id
    INNER JOIN zone_monthly_stock s
        ON s.zone_id = t.zone_id
        AND s.item_id = t.item_id
        AND s.year = :stock_year
        AND s.month = :stock_month
    INNER JOIN monthly_submissions ms
        ON ms.zone_id = t.zone_id
        AND ms.year = :submission_year
        AND ms.month = :submission_month
        AND ms.status = 'submitted'
    WHERE s.closing_balance < t.minimum_stock
    ORDER BY z.name, i.item_name
");

$stmt->execute([
    ':stock_year' => $year,
    ':stock_month' => $month,
    ':submission_year' => $year,
    ':submission_month' => $month
]);

    $lowStockItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $createdCount = 0;
    $skippedCount = 0;

    $conn->beginTransaction();

    foreach ($lowStockItems as $item) {

        // Reserve this zone/item/period to prevent duplicate alerts.
        $logStmt = $conn->prepare("
            INSERT IGNORE INTO stock_low_alert_log
                (zone_id, item_id, year, month)
            VALUES
                (:zone_id, :item_id, :year, :month)
        ");

        $logStmt->execute([
            ':zone_id' => $item['zone_id'],
            ':item_id' => $item['item_id'],
            ':year' => $year,
            ':month' => $month
        ]);

        if ($logStmt->rowCount() !== 1) {
            $skippedCount++;
            continue;
        }

        $closingStock = (float)$item['closing_balance'];
        $minimumStock = (float)$item['minimum_stock'];

        $type = $closingStock <= 0 ? 'danger' : 'warning';

        $title = $closingStock <= 0
            ? 'Critical Stock Alert'
            : 'Low Stock Alert';

        $message = sprintf(
            "Zone: %s\nItem: %s\nCurrent closing stock: %s %s\nMinimum stock level: %s %s\nReporting period: %s %d",
            $item['zone_name'],
            $item['item_name'],
            number_format($closingStock, 2),
            $item['unit'],
            number_format($minimumStock, 2),
            $item['unit'],
            date('F', mktime(0, 0, 0, $month, 1)),
            $year
        );

        $notificationStmt = $conn->prepare("
            INSERT INTO admin_notifications
                (title, message, type)
            VALUES
                (:title, :message, :type)
        ");

        $notificationStmt->execute([
            ':title' => $title,
            ':message' => $message,
            ':type' => $type
        ]);

        $notificationId = (int)$conn->lastInsertId();

        $updateLog = $conn->prepare("
            UPDATE stock_low_alert_log
            SET notification_id = :notification_id
            WHERE zone_id = :zone_id
              AND item_id = :item_id
              AND year = :year
              AND month = :month
        ");

        $updateLog->execute([
            ':notification_id' => $notificationId,
            ':zone_id' => $item['zone_id'],
            ':item_id' => $item['item_id'],
            ':year' => $year,
            ':month' => $month
        ]);

        $createdCount++;
    }

    $conn->commit();

    $_SESSION['stock_alert_result'] = [
        'created' => $createdCount,
        'skipped' => $skippedCount,
        'period' => date('F', mktime(0, 0, 0, $month, 1)) . ' ' . $year
    ];

    header('Location: low-stock.php?year=' . $year . '&month=' . $month);
    exit;

} catch (Throwable $ex) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Stock alert generation error: ' . $ex->getMessage());

    http_response_code(500);
    exit('Unable to generate stock alerts. Please check the application error log.');
}
