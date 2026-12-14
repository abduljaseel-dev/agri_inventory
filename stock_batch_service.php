<?php
declare(strict_types=1);

require_once __DIR__ . '/config/db.php';

/**
 * Get available stock batches for a zone, item and location.
 *
 * Initial balances, receipts and incoming transfers are treated
 * as batches. Allocations reduce the remaining quantity of each
 * original batch.
 *
 * Results are ordered oldest first (FIFO).
 */
function stockGetBatches(
    PDO $conn,
    int $zoneId,
    int $itemId,
    string $location
): array {
    if (!in_array($location, ['main_store', 'sub_depot'], true)) {
        throw new InvalidArgumentException('Invalid stock location.');
    }

    if ($zoneId <= 0 || $itemId <= 0) {
        throw new InvalidArgumentException('Invalid zone or item.');
    }

    $batches = [];

    // 1. Initial stock batches
    $sqlInitial = "
        SELECT
            'initial' AS source_type,
            ib.id AS source_id,
            ib.as_of_date AS batch_date,
            ib.opening_quantity AS original_quantity,
            ib.expiry_date,
            ib.batch_reference AS reference_number,
            0 AS rate,
            ib.opening_quantity -
                COALESCE((
                    SELECT SUM(a.quantity)
                    FROM stock_movement_allocations a
                    WHERE a.source_initial_balance_id = ib.id
                ), 0) AS remaining_quantity
        FROM stock_initial_balances ib
        WHERE ib.zone_id = ?
          AND ib.item_id = ?
          AND ib.location = ?
    ";

    $stmt = $conn->prepare($sqlInitial);
    $stmt->execute([$zoneId, $itemId, $location]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ((float)$row['remaining_quantity'] > 0.00001) {
            $batches[] = [
                'source_type' => 'initial',
                'source_id' => (int)$row['source_id'],
                'batch_date' => $row['batch_date'],
                'original_quantity' => (float)$row['original_quantity'],
                'remaining_quantity' => (float)$row['remaining_quantity'],
                'expiry_date' => $row['expiry_date'],
                'reference_number' => $row['reference_number'],
                'rate' => (float)$row['rate'],
            ];
        }
    }

    // 2. Receipt and incoming transfer batches
    $sqlMovements = "
        SELECT
            'movement' AS source_type,
            m.id AS source_id,
            COALESCE(m.movement_date, DATE(m.created_at)) AS batch_date,
            m.quantity AS original_quantity,
            m.expiry_date,
            m.reference_number,
            m.rate,
            m.quantity -
                COALESCE((
                    SELECT SUM(a.quantity)
                    FROM stock_movement_allocations a
                    WHERE a.source_movement_id = m.id
                ), 0) AS remaining_quantity
        FROM stock_movements m
        WHERE m.zone_id = ?
          AND m.item_id = ?
          AND m.to_location = ?
          AND m.movement_type IN ('receipt', 'transfer')
    ";

    $stmt = $conn->prepare($sqlMovements);
    $stmt->execute([$zoneId, $itemId, $location]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ((float)$row['remaining_quantity'] > 0.00001) {
            $batches[] = [
                'source_type' => 'movement',
                'source_id' => (int)$row['source_id'],
                'batch_date' => $row['batch_date'],
                'original_quantity' => (float)$row['original_quantity'],
                'remaining_quantity' => (float)$row['remaining_quantity'],
                'expiry_date' => $row['expiry_date'],
                'reference_number' => $row['reference_number'],
                'rate' => (float)$row['rate'],
            ];
        }
    }

    // 3. Oldest batch first
    usort($batches, function (array $a, array $b): int {
        $dateCompare = strcmp($a['batch_date'], $b['batch_date']);

        if ($dateCompare !== 0) {
            return $dateCompare;
        }

        return $a['source_id'] <=> $b['source_id'];
    });

    return $batches;
}

/**
 * Allocate stock from the oldest batches to an issue movement.
 *
 * The issue movement must already exist.
 * This function manages its own transaction when needed.
 */
function stockAllocateIssue(
    PDO $conn,
    int $movementId
): void {
    $ownsTransaction = !$conn->inTransaction();

    if ($ownsTransaction) {
        $conn->beginTransaction();
    }

    try {
        // Lock and validate the issue movement.
        $stmt = $conn->prepare("
            SELECT id, zone_id, item_id, movement_type,
                   from_location, quantity
            FROM stock_movements
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$movementId]);
        $movement = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$movement || $movement['movement_type'] !== 'issue') {
            throw new RuntimeException('Invalid issue movement.');
        }

        $zoneId = (int)$movement['zone_id'];
        $itemId = (int)$movement['item_id'];
        $location = (string)$movement['from_location'];
        $required = (float)$movement['quantity'];

        if (
            $zoneId <= 0 ||
            $itemId <= 0 ||
            !in_array($location, ['main_store', 'sub_depot'], true) ||
            $required <= 0
        ) {
            throw new RuntimeException('Invalid issue details.');
        }
            // Prevent the same issue from being allocated twice.
            $check = $conn->prepare("
                SELECT COUNT(*)
                FROM stock_movement_allocations
                WHERE movement_id = ?
            ");
            $check->execute([$movementId]);

            if ((int)$check->fetchColumn() > 0) {
                throw new RuntimeException(
                    'This issue has already been allocated.'
                );
            }
        // Get available batches in FIFO order.
        $batches = stockGetBatches(
            $conn,
            $zoneId,
            $itemId,
            $location
        );

        // Lock all source batches before allocating.
        foreach ($batches as $batch) {
            if ($batch['source_type'] === 'initial') {
                $lock = $conn->prepare("
                    SELECT id
                    FROM stock_initial_balances
                    WHERE id = ?
                    FOR UPDATE
                ");
            } else {
                $lock = $conn->prepare("
                    SELECT id
                    FROM stock_movements
                    WHERE id = ?
                    FOR UPDATE
                ");
            }

            $lock->execute([$batch['source_id']]);

            if (!$lock->fetchColumn()) {
                throw new RuntimeException('A stock batch no longer exists.');
            }
        }

        // Recalculate after obtaining locks.
        $batches = stockGetBatches(
            $conn,
            $zoneId,
            $itemId,
            $location
        );

        $available = array_sum(
            array_column($batches, 'remaining_quantity')
        );

        if ($available + 0.00001 < $required) {
            throw new RuntimeException(
                'Insufficient stock. Available: ' .
                number_format($available, 3) .
                ', required: ' .
                number_format($required, 3)
            );
        }

        $insert = $conn->prepare("
            INSERT INTO stock_movement_allocations
                (movement_id, source_movement_id,
                 source_initial_balance_id, quantity)
            VALUES (?, ?, ?, ?)
        ");

        $remaining = $required;

        foreach ($batches as $batch) {
            if ($remaining <= 0.00001) {
                break;
            }

            $take = min(
                $remaining,
                (float)$batch['remaining_quantity']
            );

            if ($take <= 0.00001) {
                continue;
            }

            $sourceMovementId = null;
            $sourceInitialId = null;

            if ($batch['source_type'] === 'initial') {
                $sourceInitialId = $batch['source_id'];
            } else {
                $sourceMovementId = $batch['source_id'];
            }

            $insert->execute([
                $movementId,
                $sourceMovementId,
                $sourceInitialId,
                $take
            ]);

            $remaining -= $take;
        }

        if ($remaining > 0.00001) {
            throw new RuntimeException(
                'Unable to allocate the complete issue quantity.'
            );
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
 * Transfer stock between Main Store and Sub-depot using FIFO.
 *
 * Creates one transfer movement per source batch so each
 * transferred batch retains its original expiry date and rate.
 */
function stockTransferFifo(
    PDO $conn,
    int $monthlyReturnId,
    int $zoneId,
    int $itemId,
    string $fromLocation,
    string $toLocation,
    float $quantity,
    string $movementDate,
    int $createdBy,
    ?string $referenceNumber = null,
    ?string $remarks = null
): array {
    if ($monthlyReturnId <= 0 || $zoneId <= 0 || $itemId <= 0) {
        throw new InvalidArgumentException('Invalid transfer details.');
    }

    $validLocations = ['main_store', 'sub_depot'];

    if (
        !in_array($fromLocation, $validLocations, true) ||
        !in_array($toLocation, $validLocations, true) ||
        $fromLocation === $toLocation
    ) {
        throw new InvalidArgumentException('Invalid transfer locations.');
    }

    if (!is_finite($quantity) || $quantity <= 0) {
        throw new InvalidArgumentException('Transfer quantity must be positive.');
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $movementDate);

    if (!$date || $date->format('Y-m-d') !== $movementDate) {
        throw new InvalidArgumentException('Invalid transfer date.');
    }

    $ownsTransaction = !$conn->inTransaction();

    if ($ownsTransaction) {
        $conn->beginTransaction();
    }

    try {
        // Confirm the monthly return exists and is still a draft.
        $returnStmt = $conn->prepare("
            SELECT id
            FROM stock_monthly_returns
            WHERE id = ?
              AND zone_id = ?
              AND status = 'draft'
            FOR UPDATE
        ");
        $returnStmt->execute([$monthlyReturnId, $zoneId]);

        if (!$returnStmt->fetchColumn()) {
            throw new RuntimeException(
                'Monthly return not found or already submitted.'
            );
        }

        // Lock all possible source batches.
        $lock = $conn->prepare("
            SELECT id
            FROM stock_initial_balances
            WHERE zone_id = ? AND item_id = ? AND location = ?
            FOR UPDATE
        ");
        $lock->execute([$zoneId, $itemId, $fromLocation]);
        $lock->fetchAll(PDO::FETCH_COLUMN);

        $lock = $conn->prepare("
            SELECT id
            FROM stock_movements
            WHERE zone_id = ?
              AND item_id = ?
              AND to_location = ?
              AND movement_type IN ('receipt', 'transfer')
            FOR UPDATE
        ");
        $lock->execute([$zoneId, $itemId, $fromLocation]);
        $lock->fetchAll(PDO::FETCH_COLUMN);

        // Recalculate available batches after locking.
        $batches = stockGetBatches(
            $conn,
            $zoneId,
            $itemId,
            $fromLocation
        );

        $available = array_sum(
            array_column($batches, 'remaining_quantity')
        );

        if ($available + 0.00001 < $quantity) {
            throw new RuntimeException(
                'Insufficient stock for transfer. Available: ' .
                number_format($available, 3)
            );
        }

        $insertMovement = $conn->prepare("
            INSERT INTO stock_movements (
                monthly_return_id,
                item_id,
                zone_id,
                movement_type,
                movement_date,
                from_location,
                to_location,
                quantity,
                rate,
                expiry_date,
                reference_number,
                remarks,
                created_by
            ) VALUES (?, ?, ?, 'transfer', ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $insertAllocation = $conn->prepare("
            INSERT INTO stock_movement_allocations (
                movement_id,
                source_movement_id,
                source_initial_balance_id,
                quantity
            ) VALUES (?, ?, ?, ?)
        ");

        $remaining = $quantity;
        $createdMovements = [];

        foreach ($batches as $batch) {
            if ($remaining <= 0.00001) {
                break;
            }

            $take = min(
                $remaining,
                (float)$batch['remaining_quantity']
            );

            if ($take <= 0.00001) {
                continue;
            }

            // Create a separate destination batch for this source batch.
            $insertMovement->execute([
                $monthlyReturnId,
                $itemId,
                $zoneId,
                $movementDate,
                $fromLocation,
                $toLocation,
                $take,
                $batch['rate'],
                $batch['expiry_date'],
                $referenceNumber,
                $remarks,
                $createdBy
            ]);

            $newMovementId = (int)$conn->lastInsertId();

            $sourceMovementId = null;
            $sourceInitialId = null;

            if ($batch['source_type'] === 'initial') {
                $sourceInitialId = $batch['source_id'];
            } else {
                $sourceMovementId = $batch['source_id'];
            }

            // Link the new transfer batch to its original source batch.
            $insertAllocation->execute([
                $newMovementId,
                $sourceMovementId,
                $sourceInitialId,
                $take
            ]);

            $createdMovements[] = [
                'movement_id' => $newMovementId,
                'source_type' => $batch['source_type'],
                'source_id' => $batch['source_id'],
                'quantity' => $take,
                'expiry_date' => $batch['expiry_date']
            ];

            $remaining -= $take;
        }

        if ($remaining > 0.00001) {
            throw new RuntimeException(
                'The complete transfer could not be allocated.'
            );
        }

        if ($ownsTransaction) {
            $conn->commit();
        }

        return $createdMovements;

    } catch (Throwable $e) {
        if ($ownsTransaction && $conn->inTransaction()) {
            $conn->rollBack();
        }

        throw $e;
    }
}


/**
 * Find expired batches that still contain stock.
 */
function stockGetExpiredBatches(
    PDO $conn,
    ?int $zoneId = null
): array {
    if ($zoneId !== null && $zoneId <= 0) {
        throw new InvalidArgumentException('Invalid zone ID.');
    }

    $sql = "
        SELECT id, zone_id, item_id
        FROM stock_initial_balances
    ";

    if ($zoneId !== null) {
        $sql .= " WHERE zone_id = ?";
    }

    $stmt = $conn->prepare($sql);
    $stmt->execute($zoneId !== null ? [$zoneId] : []);

    $initialRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sql = "
        SELECT DISTINCT zone_id, item_id, location
        FROM stock_initial_balances
    ";

    if ($zoneId !== null) {
        $sql .= " WHERE zone_id = ?";
    }

    $stmt = $conn->prepare($sql);
    $stmt->execute($zoneId !== null ? [$zoneId] : []);

    $locations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sql = "
        SELECT DISTINCT zone_id, item_id, to_location AS location
        FROM stock_movements
        WHERE movement_type IN ('receipt', 'transfer')
    ";

    if ($zoneId !== null) {
        $sql .= " AND zone_id = ?";
    }

    $stmt = $conn->prepare($sql);
    $stmt->execute($zoneId !== null ? [$zoneId] : []);

    $movementLocations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $locations = array_merge($locations, $movementLocations);

    $today = date('Y-m-d');
    $expired = [];

    foreach ($locations as $location) {
        $batches = stockGetBatches(
            $conn,
            (int)$location['zone_id'],
            (int)$location['item_id'],
            (string)$location['location']
        );

        foreach ($batches as $batch) {
            if (
                $batch['expiry_date'] !== null &&
                $batch['expiry_date'] < $today &&
                $batch['remaining_quantity'] > 0.00001
            ) {
                $expired[] = [
                    'zone_id' => (int)$location['zone_id'],
                    'item_id' => (int)$location['item_id'],
                    'location' => $location['location'],
                    'source_type' => $batch['source_type'],
                    'source_id' => $batch['source_id'],
                    'batch_date' => $batch['batch_date'],
                    'expiry_date' => $batch['expiry_date'],
                    'remaining_quantity' => $batch['remaining_quantity'],
                    'reference_number' => $batch['reference_number']
                ];
            }
        }
    }

    return $expired;
}
