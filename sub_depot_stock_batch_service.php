<?php
declare(strict_types=1);

/**
 * Rebuild FIFO batches for Sub-depot monthly stock.
 *
 * Important:
 * - Only submitted monthly returns are included.
 * - Original receipt batches retain their expiry dates.
 * - Remaining batches are carried forward individually.
 * - Opening discrepancies are recorded as unknown-expiry adjustments.
 * - Deductions consume the oldest available batches first.
 * - Existing batch IDs are preserved during rebuilds.
 * - Monthly stock balances are never modified.
 */
function subDepotStockRebuildBatches(
    PDO $conn,
    ?int $subDepotId = null
): void {

    $ownsTransaction = !$conn->inTransaction();

    if ($ownsTransaction) {
        $conn->beginTransaction();
    }

    try {

        /*
        |--------------------------------------------------------------------------
        | 1. Reset existing FIFO history
        |--------------------------------------------------------------------------
        */

        if ($subDepotId !== null) {

            $deleteAllocations = $conn->prepare("
                DELETE a
                FROM sub_depot_stock_batch_allocations a
                INNER JOIN sub_depot_stock_batches b
                    ON b.id = a.batch_id
                WHERE b.sub_depot_id = ?
            ");

            $deleteAllocations->execute([$subDepotId]);

            $resetBatches = $conn->prepare("
                UPDATE sub_depot_stock_batches
                SET original_quantity = 0
                WHERE sub_depot_id = ?
            ");

            $resetBatches->execute([$subDepotId]);

        } else {

            $conn->exec("
                DELETE FROM sub_depot_stock_batch_allocations
            ");

            $conn->exec("
                UPDATE sub_depot_stock_batches
                SET original_quantity = 0
            ");
        }

        /*
        |--------------------------------------------------------------------------
        | 2. Fetch submitted Sub-depot monthly stock
        |--------------------------------------------------------------------------
        */

        $sql = "
            SELECT
                s.id AS monthly_stock_id,
                s.submission_id,
                s.item_id,
                s.opening_balance,
                s.additions,
                s.expiry_date,
                s.deductions,

                ss.sub_depot_id,
                ss.year,
                ss.month,

                d.zone_id

            FROM sub_depot_monthly_stock s

            INNER JOIN sub_depot_monthly_submissions ss
                ON ss.id = s.submission_id

            INNER JOIN sub_depots d
                ON d.id = ss.sub_depot_id

            WHERE ss.status = 'submitted'
        ";

        $params = [];

        if ($subDepotId !== null) {
            $sql .= " AND ss.sub_depot_id = ?";
            $params[] = $subDepotId;
        }

        $sql .= "
            ORDER BY
                ss.sub_depot_id,
                s.item_id,
                ss.year,
                ss.month,
                s.id
        ";

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);

        $monthlyRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        /*
        |--------------------------------------------------------------------------
        | 3. Prepare batch and allocation statements
        |--------------------------------------------------------------------------
        */

        $batchUpsert = $conn->prepare("
            INSERT INTO sub_depot_stock_batches (
                sub_depot_id,
                zone_id,
                item_id,
                source_monthly_stock_id,
                batch_type,
                batch_year,
                batch_month,
                original_quantity,
                expiry_date
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)

            ON DUPLICATE KEY UPDATE
                sub_depot_id = VALUES(sub_depot_id),
                zone_id = VALUES(zone_id),
                item_id = VALUES(item_id),
                batch_year = VALUES(batch_year),
                batch_month = VALUES(batch_month),
                original_quantity = VALUES(original_quantity),
                expiry_date = VALUES(expiry_date)
        ");

        $batchIdStmt = $conn->prepare("
            SELECT id
            FROM sub_depot_stock_batches
            WHERE source_monthly_stock_id = ?
              AND batch_type = ?
        ");

        $allocationInsert = $conn->prepare("
            INSERT INTO sub_depot_stock_batch_allocations (
                batch_id,
                deduction_monthly_stock_id,
                allocated_quantity
            ) VALUES (?, ?, ?)
        ");

        /*
        |--------------------------------------------------------------------------
        | 4. Track individual batches by Sub-depot and item
        |--------------------------------------------------------------------------
        */

        $groupKey = null;
        $batches = [];

        foreach ($monthlyRows as $row) {

            $currentGroupKey =
                (int)$row['sub_depot_id'] . ':' .
                (int)$row['item_id'];

            if ($groupKey !== $currentGroupKey) {
                $groupKey = $currentGroupKey;
                $batches = [];
            }

            $monthlyStockId = (int)$row['monthly_stock_id'];
            $currentSubDepotId = (int)$row['sub_depot_id'];
            $currentZoneId = (int)$row['zone_id'];
            $itemId = (int)$row['item_id'];

            $year = (int)$row['year'];
            $month = (int)$row['month'];

            $opening = (float)$row['opening_balance'];
            $additions = (float)$row['additions'];
            $deductions = (float)$row['deductions'];

            if (
                $opening < 0 ||
                $additions < 0 ||
                $deductions < 0
            ) {
                throw new RuntimeException(
                    'Negative stock quantity found in Sub-depot monthly history.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Helper: Create or update a persistent batch
            |--------------------------------------------------------------------------
            */

            $createBatch = function (
                string $type,
                float $quantity,
                ?string $expiryDate
            ) use (
                $batchUpsert,
                $batchIdStmt,
                $currentSubDepotId,
                $currentZoneId,
                $itemId,
                $monthlyStockId,
                $year,
                $month
            ): int {

                $batchUpsert->execute([
                    $currentSubDepotId,
                    $currentZoneId,
                    $itemId,
                    $monthlyStockId,
                    $type,
                    $year,
                    $month,
                    $quantity,
                    $expiryDate
                ]);

                $batchIdStmt->execute([
                    $monthlyStockId,
                    $type
                ]);

                $batchId = $batchIdStmt->fetchColumn();

                if (!$batchId) {
                    throw new RuntimeException(
                        'Unable to retrieve Sub-depot FIFO batch ID.'
                    );
                }

                return (int)$batchId;
            };

            /*
            |--------------------------------------------------------------------------
            | Helper: Consume FIFO stock
            |--------------------------------------------------------------------------
            */

            $allocations = [];

            $consumeFifo = function (
                float $quantity
            ) use (
                &$batches,
                &$allocations,
                $monthlyStockId
            ): void {

                if ($quantity <= 0.00001) {
                    return;
                }

                usort(
                    $batches,
                    static function (array $a, array $b): int {
                        return [
                            $a['year'],
                            $a['month'],
                            $a['id']
                        ] <=> [
                            $b['year'],
                            $b['month'],
                            $b['id']
                        ];
                    }
                );

                $remainingToConsume = $quantity;

                foreach ($batches as &$batch) {

                    if ($remainingToConsume <= 0.00001) {
                        break;
                    }

                    if ($batch['remaining'] <= 0.00001) {
                        continue;
                    }

                    $used = min(
                        $batch['remaining'],
                        $remainingToConsume
                    );

                    $batch['remaining'] -= $used;
                    $remainingToConsume -= $used;

                    $batchId = (int)$batch['id'];

                    if (!isset($allocations[$batchId])) {
                        $allocations[$batchId] = 0.0;
                    }

                    $allocations[$batchId] += $used;
                }

                unset($batch);

                if ($remainingToConsume > 0.00001) {
                    throw new RuntimeException(
                        'Insufficient FIFO stock for Sub-depot ' .
                        'monthly stock row ID ' . $monthlyStockId .
                        '. Unable to allocate deductions.'
                    );
                }
            };

            /*
            |--------------------------------------------------------------------------
            | 5. Reconcile opening balance
            |--------------------------------------------------------------------------
            |
            | Existing remaining batches are retained individually.
            | We never combine their expiry dates.
            */

            $previousRemaining = 0.0;

            foreach ($batches as $batch) {
                $previousRemaining += $batch['remaining'];
            }

            if ($opening > $previousRemaining + 0.00001) {

                $difference = $opening - $previousRemaining;

                // Only the untraceable difference gets unknown expiry.
                $batchId = $createBatch(
                    'opening_adjustment',
                    $difference,
                    null
                );

                $batches[] = [
                    'id' => $batchId,
                    'year' => $year,
                    'month' => $month,
                    'remaining' => $difference,
                    'expiry_date' => null
                ];

            } elseif ($opening < $previousRemaining - 0.00001) {

                // Reconcile any reduction against the oldest batches.
                $difference = $previousRemaining - $opening;

                $consumeFifo($difference);
            }

            /*
            |--------------------------------------------------------------------------
            | 6. Add this month's receipt as a separate batch
            |--------------------------------------------------------------------------
            */

            if ($additions > 0.00001) {

                $expiryDate = $row['expiry_date'];

                if (
                    $expiryDate === null ||
                    $expiryDate === ''
                ) {
                    $expiryDate = null;
                }

                $batchId = $createBatch(
                    'receipt',
                    $additions,
                    $expiryDate
                );

                $batches[] = [
                    'id' => $batchId,
                    'year' => $year,
                    'month' => $month,
                    'remaining' => $additions,
                    'expiry_date' => $expiryDate
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | 7. Allocate this month's deductions using FIFO
            |--------------------------------------------------------------------------
            */

            $consumeFifo($deductions);

            /*
            |--------------------------------------------------------------------------
            | 8. Save allocations for this monthly stock row
            |--------------------------------------------------------------------------
            |
            | Opening reconciliation and deductions are combined by batch
            | so the unique batch/monthly-stock key is never duplicated.
            */

            foreach ($allocations as $batchId => $allocatedQuantity) {

                if ($allocatedQuantity <= 0.00001) {
                    continue;
                }

                $allocationInsert->execute([
                    (int)$batchId,
                    $monthlyStockId,
                    round($allocatedQuantity, 2)
                ]);
            }
        }

        if ($ownsTransaction) {
            $conn->commit();
        }

    } catch (Throwable $e) {

        if ($ownsTransaction && $conn->inTransaction()) {
            $conn->rollBack();
        }

        throw $e;
    }
}
