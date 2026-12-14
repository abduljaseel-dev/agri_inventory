<?php
declare(strict_types=1);

require_once __DIR__ . '/stock_batch_service.php';

/**
 * Get all remaining stock batches across all zones and locations.
 *
 * Batch identities:
 * initial:<initial_balance_id>
 * movement:<movement_id>
 * zone:<zone_batch_id>
 * sub_depot:<sub_depot_batch_id>
 */
function expiryCalculateBatches(PDO $conn, ?int $zoneId = null): array
{
    $params = [];

    /*
    |--------------------------------------------------------------------------
    | 1. Existing Main Store / legacy Sub-depot initial balances
    |--------------------------------------------------------------------------
    */

    $sql = "
        SELECT DISTINCT zone_id, item_id, location
        FROM stock_initial_balances
    ";

    if ($zoneId !== null) {
        $sql .= " WHERE zone_id = ?";
        $params[] = $zoneId;
    }

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $locations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
    |--------------------------------------------------------------------------
    | 2. Existing Main Store / legacy Sub-depot movements
    |--------------------------------------------------------------------------
    */

    $params = [];

    $sql = "
        SELECT DISTINCT
            zone_id,
            item_id,
            to_location AS location
        FROM stock_movements
        WHERE movement_type IN ('receipt', 'transfer')
          AND to_location IS NOT NULL
    ";

    if ($zoneId !== null) {
        $sql .= " AND zone_id = ?";
        $params[] = $zoneId;
    }

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);

    $locations = array_merge(
        $locations,
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );

    /*
    |--------------------------------------------------------------------------
    | 3. Calculate existing location-based batches
    |--------------------------------------------------------------------------
    */

    $uniqueLocations = [];

    foreach ($locations as $location) {
        $key = $location['zone_id'] . ':' .
               $location['item_id'] . ':' .
               $location['location'];

        $uniqueLocations[$key] = $location;
    }

    $result = [];

    foreach ($uniqueLocations as $location) {
        $currentZoneId = (int)$location['zone_id'];
        $itemId = (int)$location['item_id'];
        $stockLocation = (string)$location['location'];

        $batches = stockGetBatches(
            $conn,
            $currentZoneId,
            $itemId,
            $stockLocation
        );

        $details = $conn->prepare("
            SELECT
                z.name AS zone_name,
                i.item_name,
                i.unit
            FROM zones z
            CROSS JOIN items i
            WHERE z.id = ?
              AND i.id = ?
        ");

        $details->execute([$currentZoneId, $itemId]);
        $itemDetails = $details->fetch(PDO::FETCH_ASSOC);

        if (!$itemDetails) {
            continue;
        }

        foreach ($batches as $batch) {
            $key = $batch['source_type'] . ':' .
                   $batch['source_id'];

            $result[$key] = array_merge($batch, [
                'zone_id' => $currentZoneId,
                'item_id' => $itemId,
                'location' => $stockLocation,
                'zone_name' => $itemDetails['zone_name'],
                'item_name' => $itemDetails['item_name'],
                'unit' => $itemDetails['unit'],
                'sub_depot_id' => null,
                'sub_depot_name' => null
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Calculate Zone Stock FIFO batches
    |--------------------------------------------------------------------------
    */

    $zoneSql = "
        SELECT
            b.id AS source_id,
            b.zone_id,
            b.item_id,
            b.batch_type,
            b.batch_year,
            b.batch_month,
            b.original_quantity,
            b.expiry_date,

            (
                b.original_quantity -
                COALESCE(SUM(a.allocated_quantity), 0)
            ) AS remaining_quantity,

            STR_TO_DATE(
                CONCAT(
                    b.batch_year,
                    '-',
                    LPAD(b.batch_month, 2, '0'),
                    '-01'
                ),
                '%Y-%m-%d'
            ) AS batch_date,

            z.name AS zone_name,
            i.item_name,
            i.unit

        FROM zone_stock_batches b

        INNER JOIN zone_monthly_stock source_stock
            ON source_stock.id = b.source_monthly_stock_id

        INNER JOIN monthly_submissions source_submission
            ON source_submission.zone_id = source_stock.zone_id
           AND source_submission.year = source_stock.year
           AND source_submission.month = source_stock.month
           AND source_submission.status = 'submitted'

        INNER JOIN zones z
            ON z.id = b.zone_id

        INNER JOIN items i
            ON i.id = b.item_id

        LEFT JOIN zone_stock_batch_allocations a
            ON a.batch_id = b.id

        WHERE 1 = 1
    ";

    $zoneParams = [];

    if ($zoneId !== null) {
        $zoneSql .= " AND b.zone_id = ?";
        $zoneParams[] = $zoneId;
    }

    $zoneSql .= "
        GROUP BY
            b.id,
            b.zone_id,
            b.item_id,
            b.batch_type,
            b.batch_year,
            b.batch_month,
            b.original_quantity,
            b.expiry_date,
            z.name,
            i.item_name,
            i.unit

        HAVING remaining_quantity > 0.00001

        ORDER BY
            b.zone_id,
            b.item_id,
            b.batch_year,
            b.batch_month,
            b.id
    ";

    $zoneStmt = $conn->prepare($zoneSql);
    $zoneStmt->execute($zoneParams);

    $zoneBatches = $zoneStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($zoneBatches as $batch) {
        $key = 'zone:' . (int)$batch['source_id'];

        $result[$key] = [
            'source_type' => 'zone',
            'source_id' => (int)$batch['source_id'],
            'zone_id' => (int)$batch['zone_id'],
            'item_id' => (int)$batch['item_id'],
            'location' => 'zone_stock',
            'batch_date' => $batch['batch_date'],
            'expiry_date' => $batch['expiry_date'],
            'remaining_quantity' => (float)$batch['remaining_quantity'],
            'zone_name' => $batch['zone_name'],
            'item_name' => $batch['item_name'],
            'unit' => $batch['unit'],
            'sub_depot_id' => null,
            'sub_depot_name' => null
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Calculate Sub-depot FIFO batches
    |--------------------------------------------------------------------------
    |
    | Only submitted Sub-depot monthly records contribute.
    | Remaining quantity = original quantity - FIFO allocations.
    | Opening adjustments with NULL expiry dates are retained but do not
    | generate expiry alerts.
    */

    $subDepotSql = "
        SELECT
            b.id AS source_id,
            b.sub_depot_id,
            b.zone_id,
            b.item_id,
            b.batch_type,
            b.batch_year,
            b.batch_month,
            b.original_quantity,
            b.expiry_date,

            (
                b.original_quantity -
                COALESCE(SUM(a.allocated_quantity), 0)
            ) AS remaining_quantity,

            STR_TO_DATE(
                CONCAT(
                    b.batch_year,
                    '-',
                    LPAD(b.batch_month, 2, '0'),
                    '-01'
                ),
                '%Y-%m-%d'
            ) AS batch_date,

            z.name AS zone_name,
            sd.name AS sub_depot_name,
            i.item_name,
            i.unit

        FROM sub_depot_stock_batches b

        INNER JOIN sub_depot_monthly_stock source_stock
            ON source_stock.id = b.source_monthly_stock_id

        INNER JOIN sub_depot_monthly_submissions source_submission
            ON source_submission.id = source_stock.submission_id
           AND source_submission.status = 'submitted'

        INNER JOIN sub_depots sd
            ON sd.id = b.sub_depot_id
           AND sd.zone_id = b.zone_id

        INNER JOIN zones z
            ON z.id = b.zone_id

        INNER JOIN items i
            ON i.id = b.item_id

        LEFT JOIN sub_depot_stock_batch_allocations a
            ON a.batch_id = b.id

        WHERE 1 = 1
    ";

    $subDepotParams = [];

    if ($zoneId !== null) {
        $subDepotSql .= " AND b.zone_id = ?";
        $subDepotParams[] = $zoneId;
    }

    $subDepotSql .= "
        GROUP BY
            b.id,
            b.sub_depot_id,
            b.zone_id,
            b.item_id,
            b.batch_type,
            b.batch_year,
            b.batch_month,
            b.original_quantity,
            b.expiry_date,
            z.name,
            sd.name,
            i.item_name,
            i.unit

        HAVING remaining_quantity > 0.00001

        ORDER BY
            b.zone_id,
            b.sub_depot_id,
            b.item_id,
            b.batch_year,
            b.batch_month,
            b.id
    ";

    $subDepotStmt = $conn->prepare($subDepotSql);
    $subDepotStmt->execute($subDepotParams);

    $subDepotBatches = $subDepotStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($subDepotBatches as $batch) {
        $batchId = (int)$batch['source_id'];
        $key = 'sub_depot:' . $batchId;

        $result[$key] = [
            'source_type' => 'sub_depot',
            'source_id' => $batchId,
            'zone_id' => (int)$batch['zone_id'],
            'sub_depot_id' => (int)$batch['sub_depot_id'],
            'sub_depot_name' => $batch['sub_depot_name'],
            'item_id' => (int)$batch['item_id'],
            'location' => 'sub_depot',
            'batch_date' => $batch['batch_date'],
            'expiry_date' => $batch['expiry_date'],
            'remaining_quantity' => (float)$batch['remaining_quantity'],
            'zone_name' => $batch['zone_name'],
            'item_name' => $batch['item_name'],
            'unit' => $batch['unit']
        ];
    }

    return $result;
}

/**
 * Generate daily expiry reminders.
 *
 * Every alert belongs to one original stock batch.
 * Resolved alerts are not reopened.
 */
function expiryRunDailyReminders(PDO $conn): void
{
    $batches = expiryCalculateBatches($conn);
    $today = date('Y-m-d');

    /*
    |--------------------------------------------------------------------------
    | 1. Prepare alert insertion / update
    |--------------------------------------------------------------------------
    */

    $upsert = $conn->prepare("
        INSERT INTO stock_expiry_alerts (
            zone_id,
            sub_depot_id,
            item_id,
            location,
            source_initial_balance_id,
            source_movement_id,
            source_zone_batch_id,
            source_sub_depot_batch_id,
            stock_year,
            stock_month,
            expiry_date,
            status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')

        ON DUPLICATE KEY UPDATE
            sub_depot_id = VALUES(sub_depot_id),
            location = VALUES(location),
            stock_year = VALUES(stock_year),
            stock_month = VALUES(stock_month),
            expiry_date = VALUES(expiry_date),
            status = IF(status = 'depleted', 'pending', status)
    ");

    /*
    |--------------------------------------------------------------------------
    | 2. Create alerts for expired batches with remaining stock
    |--------------------------------------------------------------------------
    */

    foreach ($batches as $batch) {

        if (
            empty($batch['expiry_date']) ||
            $batch['expiry_date'] > $today ||
            (float)$batch['remaining_quantity'] <= 0.00001
        ) {
            continue;
        }

        $sourceInitialId = null;
        $sourceMovementId = null;
        $sourceZoneBatchId = null;
        $sourceSubDepotBatchId = null;
        $subDepotId = null;

        if ($batch['source_type'] === 'initial') {

            $sourceInitialId = (int)$batch['source_id'];

        } elseif ($batch['source_type'] === 'movement') {

            $sourceMovementId = (int)$batch['source_id'];

        } elseif ($batch['source_type'] === 'zone') {

            $sourceZoneBatchId = (int)$batch['source_id'];

        } elseif ($batch['source_type'] === 'sub_depot') {

            $sourceSubDepotBatchId = (int)$batch['source_id'];
            $subDepotId = (int)$batch['sub_depot_id'];

        } else {
            continue;
        }

        $batchDate = $batch['batch_date'];

        $upsert->execute([
            (int)$batch['zone_id'],
            $subDepotId,
            (int)$batch['item_id'],
            $batch['location'],
            $sourceInitialId,
            $sourceMovementId,
            $sourceZoneBatchId,
            $sourceSubDepotBatchId,
            (int)date('Y', strtotime($batchDate)),
            (int)date('n', strtotime($batchDate)),
            $batch['expiry_date']
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Mark pending alerts as depleted when their batch is empty
    |--------------------------------------------------------------------------
    */

    $pendingStmt = $conn->query("
        SELECT
            id,
            source_initial_balance_id,
            source_movement_id,
            source_zone_batch_id,
            source_sub_depot_batch_id
        FROM stock_expiry_alerts
        WHERE status = 'pending'
    ");

    $pendingAlerts = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);

    $deplete = $conn->prepare("
        UPDATE stock_expiry_alerts
        SET status = 'depleted'
        WHERE id = ?
          AND status = 'pending'
    ");

    foreach ($pendingAlerts as $alert) {

        if ($alert['source_sub_depot_batch_id'] !== null) {

            $key = 'sub_depot:' .
                   (int)$alert['source_sub_depot_batch_id'];

        } elseif ($alert['source_zone_batch_id'] !== null) {

            $key = 'zone:' .
                   (int)$alert['source_zone_batch_id'];

        } elseif ($alert['source_initial_balance_id'] !== null) {

            $key = 'initial:' .
                   (int)$alert['source_initial_balance_id'];

        } elseif ($alert['source_movement_id'] !== null) {

            $key = 'movement:' .
                   (int)$alert['source_movement_id'];

        } else {
            continue;
        }

        if (!isset($batches[$key])) {
            $deplete->execute([(int)$alert['id']]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Fetch pending expired alerts
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare("
        SELECT
            a.id,
            a.zone_id,
            a.sub_depot_id,
            a.item_id,
            a.location,
            a.source_initial_balance_id,
            a.source_movement_id,
            a.source_zone_batch_id,
            a.source_sub_depot_batch_id,
            a.expiry_date,
            a.last_reminded_on,
            z.name AS zone_name,
            sd.name AS sub_depot_name,
            i.item_name,
            i.unit
        FROM stock_expiry_alerts a
        INNER JOIN zones z
            ON z.id = a.zone_id
        INNER JOIN items i
            ON i.id = a.item_id
        LEFT JOIN sub_depots sd
            ON sd.id = a.sub_depot_id
        WHERE a.status = 'pending'
          AND a.expiry_date <= ?
    ");

    $stmt->execute([$today]);
    $alerts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
    |--------------------------------------------------------------------------
    | 5. Prepare notification statements
    |--------------------------------------------------------------------------
    */

    $zoneInsert = $conn->prepare("
        INSERT IGNORE INTO zone_notifications (
            zone_id,
            expiry_alert_id,
            reminder_date,
            title,
            message,
            type
        ) VALUES (?, ?, ?, ?, ?, 'danger')
    ");

    $adminInsert = $conn->prepare("
        INSERT INTO admin_notifications (
            title,
            message,
            type
        ) VALUES (?, ?, 'danger')
    ");

    /*
    |--------------------------------------------------------------------------
    | 6. Send reminders
    |--------------------------------------------------------------------------
    */

    foreach ($alerts as $alert) {

        if ($alert['source_sub_depot_batch_id'] !== null) {

            $key = 'sub_depot:' .
                   (int)$alert['source_sub_depot_batch_id'];

        } elseif ($alert['source_zone_batch_id'] !== null) {

            $key = 'zone:' .
                   (int)$alert['source_zone_batch_id'];

        } elseif ($alert['source_initial_balance_id'] !== null) {

            $key = 'initial:' .
                   (int)$alert['source_initial_balance_id'];

        } elseif ($alert['source_movement_id'] !== null) {

            $key = 'movement:' .
                   (int)$alert['source_movement_id'];

        } else {
            continue;
        }

        $batch = $batches[$key] ?? null;

        if (
            !$batch ||
            (float)$batch['remaining_quantity'] <= 0.00001
        ) {
            continue;
        }

        // Prevent duplicate reminders on the same day.
        $conn->beginTransaction();

        try {

            $lock = $conn->prepare("
                SELECT last_reminded_on, status
                FROM stock_expiry_alerts
                WHERE id = ?
                FOR UPDATE
            ");

            $lock->execute([(int)$alert['id']]);
            $locked = $lock->fetch(PDO::FETCH_ASSOC);

            if (
                !$locked ||
                $locked['status'] !== 'pending' ||
                $locked['last_reminded_on'] === $today
            ) {
                $conn->commit();
                continue;
            }

            if ($alert['location'] === 'main_store') {

                $locationLabel = 'Main Store';

            } elseif ($alert['source_sub_depot_batch_id'] !== null) {

                $locationLabel = 'Sub-depot: ' .
                    ($alert['sub_depot_name'] ?? 'Unknown');

            } elseif ($alert['location'] === 'sub_depot') {

                $locationLabel = 'Sub-depot';

            } else {

                $locationLabel = 'Zone Stock';
            }

            $title = 'Expired Stock Requires Action';

            if ($alert['source_sub_depot_batch_id'] !== null) {

                $message = sprintf(
                    '%s — %s (%s): %.3f %s remains. ' .
                    'Batch expiry date: %s. ' .
                    'Please review the Sub-depot expiry request.',
                    $alert['zone_name'],
                    $alert['item_name'],
                    $locationLabel,
                    (float)$batch['remaining_quantity'],
                    $alert['unit'],
                    date('d M Y', strtotime($alert['expiry_date']))
                );

            } else {

                $message = sprintf(
                    '%s — %s (%s): %.3f %s remains. ' .
                    'Batch expiry date: %s. ' .
                    'Please mark it Removed or Taken Care Of.',
                    $alert['zone_name'],
                    $alert['item_name'],
                    $locationLabel,
                    (float)$batch['remaining_quantity'],
                    $alert['unit'],
                    date('d M Y', strtotime($alert['expiry_date']))
                );
            }

            $zoneInsert->execute([
                (int)$alert['zone_id'],
                (int)$alert['id'],
                $today,
                $title,
                $message
            ]);

            $adminInsert->execute([
                $title,
                $message
            ]);

            $mark = $conn->prepare("
                UPDATE stock_expiry_alerts
                SET last_reminded_on = ?
                WHERE id = ?
                  AND status = 'pending'
            ");

            $mark->execute([
                $today,
                (int)$alert['id']
            ]);

            $conn->commit();

        } catch (Throwable $e) {

            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            throw $e;
        }
    }
}
