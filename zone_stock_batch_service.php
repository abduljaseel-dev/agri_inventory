<?php
declare(strict_types=1);

/**
 * Zone Stock FIFO Batch Service
 *
 * Rules:
 * - Only submitted Zone reports contribute to Zone FIFO.
 * - Only submitted Sub-depot reports contribute receipt batches.
 * - Every Sub-depot receipt keeps its own expiry date.
 * - Opening stock is reconciled against previously available stock.
 * - Untraceable opening stock has an unknown expiry date.
 * - Additional Zone receipts not traceable to Sub-depot receipts
 *   are represented by an unknown-expiry adjustment batch.
 * - Zone additions cannot be lower than submitted Sub-depot additions.
 * - FIFO deductions consume the oldest available batches first.
 * - Rebuilding preserves existing batch IDs.
 *
 * This service does not modify zone_monthly_stock balances.
 */

/**
 * Rebuild FIFO batches and allocations for submitted Zone stock.
 */
function zoneStockRebuildBatches(
    PDO $conn,
    ?int $zoneId = null
): void {
    $ownsTransaction = !$conn->inTransaction();

    if ($ownsTransaction) {
        $conn->beginTransaction();
    }

    try {

        /*
        |--------------------------------------------------------------------------
        | 1. Reset existing batch quantities
        |--------------------------------------------------------------------------
        |
        | Do not delete batches because expiry alerts may reference their IDs.
        */

        if ($zoneId !== null) {
            $reset = $conn->prepare("
                UPDATE zone_stock_batches
                SET original_quantity = 0
                WHERE zone_id = ?
            ");
            $reset->execute([$zoneId]);
        } else {
            $conn->exec("
                UPDATE zone_stock_batches
                SET original_quantity = 0
            ");
        }

        /*
        |--------------------------------------------------------------------------
        | 2. Delete old FIFO allocations
        |--------------------------------------------------------------------------
        */

        if ($zoneId !== null) {
            $deleteAllocations = $conn->prepare("
                DELETE a
                FROM zone_stock_batch_allocations a
                INNER JOIN zone_monthly_stock zms
                    ON zms.id = a.deduction_monthly_stock_id
                WHERE zms.zone_id = ?
            ");
            $deleteAllocations->execute([$zoneId]);
        } else {
            $conn->exec("
                DELETE FROM zone_stock_batch_allocations
            ");
        }

        /*
        |--------------------------------------------------------------------------
        | 3. Fetch submitted Zone monthly stock records
        |--------------------------------------------------------------------------
        */

        $sql = "
            SELECT
                zms.id AS monthly_stock_id,
                zms.zone_id,
                zms.item_id,
                zms.year,
                zms.month,
                zms.opening_balance,
                zms.additions,
                zms.deductions
            FROM zone_monthly_stock zms
            INNER JOIN monthly_submissions ms
                ON ms.zone_id = zms.zone_id
                AND ms.year = zms.year
                AND ms.month = zms.month
                AND ms.status = 'submitted'
        ";

        $params = [];

        if ($zoneId !== null) {
            $sql .= " WHERE zms.zone_id = ?";
            $params[] = $zoneId;
        }

        $sql .= "
            ORDER BY
                zms.zone_id ASC,
                zms.item_id ASC,
                zms.year ASC,
                zms.month ASC,
                zms.id ASC
        ";

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        /*
        |--------------------------------------------------------------------------
        | 4. Prepare database statements
        |--------------------------------------------------------------------------
        */

        // Opening adjustment: one per Zone monthly stock record.
        $upsertOpeningBatch = $conn->prepare("
            INSERT INTO zone_stock_batches (
                zone_id,
                item_id,
                source_monthly_stock_id,
                source_sub_depot_monthly_stock_id,
                batch_type,
                batch_year,
                batch_month,
                original_quantity,
                expiry_date
            ) VALUES (?, ?, ?, NULL, 'opening_adjustment', ?, ?, ?, NULL)

            ON DUPLICATE KEY UPDATE
                batch_year = VALUES(batch_year),
                batch_month = VALUES(batch_month),
                original_quantity = VALUES(original_quantity),
                expiry_date = NULL
        ");

        $getOpeningBatchId = $conn->prepare("
            SELECT id
            FROM zone_stock_batches
            WHERE source_monthly_stock_id = ?
              AND batch_type = 'opening_adjustment'
            LIMIT 1
        ");

        // One receipt batch per submitted Sub-depot stock row.
        $upsertSubDepotReceipt = $conn->prepare("
            INSERT INTO zone_stock_batches (
                zone_id,
                item_id,
                source_monthly_stock_id,
                source_sub_depot_monthly_stock_id,
                batch_type,
                batch_year,
                batch_month,
                original_quantity,
                expiry_date
            ) VALUES (?, ?, ?, ?, 'receipt', ?, ?, ?, ?)

            ON DUPLICATE KEY UPDATE
                source_monthly_stock_id = VALUES(source_monthly_stock_id),
                batch_year = VALUES(batch_year),
                batch_month = VALUES(batch_month),
                original_quantity = VALUES(original_quantity),
                expiry_date = VALUES(expiry_date)
        ");

        $getSubDepotReceiptId = $conn->prepare("
            SELECT id
            FROM zone_stock_batches
            WHERE source_sub_depot_monthly_stock_id = ?
              AND batch_type = 'receipt'
            LIMIT 1
        ");

        /*
         * Unknown-expiry adjustment receipt.
         *
         * This reuses the old Zone receipt batch when one exists.
         * Otherwise, it creates a new receipt batch.
         */
        $findUnknownReceipt = $conn->prepare("
            SELECT id
            FROM zone_stock_batches
            WHERE source_monthly_stock_id = ?
              AND source_sub_depot_monthly_stock_id IS NULL
              AND batch_type = 'receipt'
            LIMIT 1
        ");

        $insertUnknownReceipt = $conn->prepare("
            INSERT INTO zone_stock_batches (
                zone_id,
                item_id,
                source_monthly_stock_id,
                source_sub_depot_monthly_stock_id,
                batch_type,
                batch_year,
                batch_month,
                original_quantity,
                expiry_date
            ) VALUES (?, ?, ?, NULL, 'receipt', ?, ?, ?, NULL)
        ");

        $updateUnknownReceipt = $conn->prepare("
            UPDATE zone_stock_batches
            SET
                batch_year = ?,
                batch_month = ?,
                original_quantity = ?,
                expiry_date = NULL
            WHERE id = ?
        ");

        $saveAllocation = $conn->prepare("
            INSERT INTO zone_stock_batch_allocations (
                batch_id,
                deduction_monthly_stock_id,
                allocated_quantity
            ) VALUES (?, ?, ?)

            ON DUPLICATE KEY UPDATE
                allocated_quantity = VALUES(allocated_quantity)
        ");

        /*
        |--------------------------------------------------------------------------
        | 5. Prepare Sub-depot receipt lookup
        |--------------------------------------------------------------------------
        |
        | Include only submitted reports belonging to this Zone.
        | Each stock row retains its own expiry date.
        */

        $getSubDepotReceipts = $conn->prepare("
            SELECT
                sdms.id AS sub_depot_stock_id,
                sdms.additions,
                sdms.expiry_date
            FROM sub_depot_monthly_stock sdms

            INNER JOIN sub_depot_monthly_submissions sdss
                ON sdss.id = sdms.submission_id
               AND sdss.status = 'submitted'

            INNER JOIN sub_depots sd
                ON sd.id = sdss.sub_depot_id

            WHERE sd.zone_id = ?
              AND sdms.item_id = ?
              AND sdss.year = ?
              AND sdss.month = ?

            ORDER BY sdms.id ASC
        ");

        /*
        |--------------------------------------------------------------------------
        | 6. Rebuild each Zone/item history
        |--------------------------------------------------------------------------
        */

        $currentZoneId = null;
        $currentItemId = null;
        $batches = [];

        $tolerance = 0.00001;

        foreach ($rows as $row) {

            $rowZoneId = (int)$row['zone_id'];
            $rowItemId = (int)$row['item_id'];

            if (
                $currentZoneId !== $rowZoneId ||
                $currentItemId !== $rowItemId
            ) {
                $currentZoneId = $rowZoneId;
                $currentItemId = $rowItemId;
                $batches = [];
            }

            $monthlyStockId = (int)$row['monthly_stock_id'];

            $year = (int)$row['year'];
            $month = (int)$row['month'];

            $opening = (float)$row['opening_balance'];
            $additions = (float)$row['additions'];
            $deductions = (float)$row['deductions'];

            if (
                $opening < -$tolerance ||
                $additions < -$tolerance ||
                $deductions < -$tolerance
            ) {
                throw new RuntimeException(
                    'Negative stock quantity found for Zone ' .
                    $rowZoneId . ', item ' . $rowItemId .
                    ', period ' . $month . '/' . $year . '.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | 6A. Load submitted Sub-depot receipts
            |--------------------------------------------------------------------------
            */

            $getSubDepotReceipts->execute([
                $rowZoneId,
                $rowItemId,
                $year,
                $month
            ]);

            $subDepotReceipts = $getSubDepotReceipts
                ->fetchAll(PDO::FETCH_ASSOC);

            $subDepotAdditions = 0.0;

            foreach ($subDepotReceipts as $receipt) {
                $quantity = (float)$receipt['additions'];

                if ($quantity < -$tolerance) {
                    throw new RuntimeException(
                        'Negative Sub-depot receipt quantity found. ' .
                        'Sub-depot stock record ID: ' .
                        (int)$receipt['sub_depot_stock_id']
                    );
                }

                $subDepotAdditions += $quantity;
            }

            /*
            |--------------------------------------------------------------------------
            | 6B. Validate consolidated Zone additions
            |--------------------------------------------------------------------------
            */

            if ($additions + $tolerance < $subDepotAdditions) {

                throw new RuntimeException(
                    'Consolidated additions are lower than the ' .
                    'submitted Sub-depot additions. ' .
                    'Zone ID: ' . $rowZoneId .
                    ', Item ID: ' . $rowItemId .
                    ', Period: ' . $month . '/' . $year .
                    '. Zone additions: ' .
                    number_format($additions, 2, '.', '') .
                    ', Sub-depot additions: ' .
                    number_format($subDepotAdditions, 2, '.', '') .
                    '. Please correct the Zone consolidated report.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | 6C. Reconcile the recorded opening balance
            |--------------------------------------------------------------------------
            */

            $monthlyAllocations = [];

            $carriedBalance = 0.0;

            foreach ($batches as $batch) {
                $carriedBalance += (float)$batch['remaining_quantity'];
            }

            $openingDifference = $opening - $carriedBalance;

            if ($openingDifference > $tolerance) {

                $adjustmentQuantity = $openingDifference;

                $upsertOpeningBatch->execute([
                    $rowZoneId,
                    $rowItemId,
                    $monthlyStockId,
                    $year,
                    $month,
                    $adjustmentQuantity
                ]);

                $getOpeningBatchId->execute([$monthlyStockId]);

                $batchId = (int)$getOpeningBatchId->fetchColumn();

                if ($batchId < 1) {
                    throw new RuntimeException(
                        'Unable to retrieve Zone opening adjustment batch.'
                    );
                }

                $batches[] = [
                    'id' => $batchId,
                    'remaining_quantity' => $adjustmentQuantity,
                    'expiry_date' => null,
                    'year' => $year,
                    'month' => $month,
                    'batch_type' => 'opening_adjustment'
                ];

            } elseif ($openingDifference < -$tolerance) {

                zoneStockConsumeFifo(
                    $batches,
                    abs($openingDifference),
                    $monthlyAllocations,
                    $monthlyStockId
                );
            }

            /*
            |--------------------------------------------------------------------------
            | 6D. Create individual Sub-depot receipt batches
            |--------------------------------------------------------------------------
            */

            foreach ($subDepotReceipts as $receipt) {

                $receiptQuantity = (float)$receipt['additions'];

                if ($receiptQuantity <= $tolerance) {
                    continue;
                }

                $subDepotStockId = (int)$receipt['sub_depot_stock_id'];

                $expiryDate = $receipt['expiry_date'] !== null
                    ? (string)$receipt['expiry_date']
                    : null;

                $upsertSubDepotReceipt->execute([
                    $rowZoneId,
                    $rowItemId,
                    $monthlyStockId,
                    $subDepotStockId,
                    $year,
                    $month,
                    $receiptQuantity,
                    $expiryDate
                ]);

                $getSubDepotReceiptId->execute([$subDepotStockId]);

                $batchId = (int)$getSubDepotReceiptId->fetchColumn();

                if ($batchId < 1) {
                    throw new RuntimeException(
                        'Unable to retrieve Sub-depot receipt batch. ' .
                        'Sub-depot stock record ID: ' .
                        $subDepotStockId
                    );
                }

                $batches[] = [
                    'id' => $batchId,
                    'remaining_quantity' => $receiptQuantity,
                    'expiry_date' => $expiryDate,
                    'year' => $year,
                    'month' => $month,
                    'batch_type' => 'receipt'
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | 6E. Handle additional Zone receipts
            |--------------------------------------------------------------------------
            |
            | If Zone additions exceed the submitted Sub-depot receipts,
            | the difference becomes an unknown-expiry receipt batch.
            */

            $extraReceipt = $additions - $subDepotAdditions;

            if ($extraReceipt > $tolerance) {

                $findUnknownReceipt->execute([$monthlyStockId]);

                $existingUnknownBatchId = (int)$findUnknownReceipt
                    ->fetchColumn();

                if ($existingUnknownBatchId > 0) {

                    $batchId = $existingUnknownBatchId;

                    $updateUnknownReceipt->execute([
                        $year,
                        $month,
                        $extraReceipt,
                        $batchId
                    ]);

                } else {

                    $insertUnknownReceipt->execute([
                        $rowZoneId,
                        $rowItemId,
                        $monthlyStockId,
                        $year,
                        $month,
                        $extraReceipt
                    ]);

                    $batchId = (int)$conn->lastInsertId();
                }

                if ($batchId < 1) {
                    throw new RuntimeException(
                        'Unable to create unknown-expiry Zone receipt batch.'
                    );
                }

                $batches[] = [
                    'id' => $batchId,
                    'remaining_quantity' => $extraReceipt,
                    'expiry_date' => null,
                    'year' => $year,
                    'month' => $month,
                    'batch_type' => 'receipt'
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | 6F. Apply monthly deductions using FIFO
            |--------------------------------------------------------------------------
            */

            if ($deductions > $tolerance) {

                zoneStockConsumeFifo(
                    $batches,
                    $deductions,
                    $monthlyAllocations,
                    $monthlyStockId
                );
            }

            /*
            |--------------------------------------------------------------------------
            | 6G. Save all allocations for this monthly record
            |--------------------------------------------------------------------------
            */

            foreach ($monthlyAllocations as $batchId => $quantity) {

                if ($quantity <= $tolerance) {
                    continue;
                }

                $saveAllocation->execute([
                    (int)$batchId,
                    $monthlyStockId,
                    $quantity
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

/**
 * Consume stock from the oldest available batches first.
 *
 * Multiple consumptions for the same batch are accumulated.
 */
function zoneStockConsumeFifo(
    array &$batches,
    float $quantity,
    array &$allocations,
    int $monthlyStockId
): void {

    $remainingToConsume = $quantity;
    $tolerance = 0.00001;

    foreach ($batches as &$batch) {

        if ($remainingToConsume <= $tolerance) {
            break;
        }

        $available = (float)$batch['remaining_quantity'];

        if ($available <= $tolerance) {
            continue;
        }

        $take = min($available, $remainingToConsume);

        $batch['remaining_quantity'] -= $take;
        $remainingToConsume -= $take;

        $batchId = (int)$batch['id'];

        if (!isset($allocations[$batchId])) {
            $allocations[$batchId] = 0.0;
        }

        $allocations[$batchId] += $take;
    }

    unset($batch);

    if ($remainingToConsume > $tolerance) {
        throw new RuntimeException(
            'Insufficient FIFO batch quantity while rebuilding Zone stock. ' .
            'Monthly stock record ID: ' . $monthlyStockId .
            '. Unallocated quantity: ' .
            number_format($remainingToConsume, 5, '.', '')
        );
    }
}
