<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../stock_row_style.php';
require_once __DIR__ . '/../expiry_service.php';
require_once __DIR__ . '/../zone_stock_batch_service.php';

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

$year = (int)date('Y');
$month = (int)date('n');
$monthName = date('F');

$previousDate = new DateTime('first day of this month');
$previousDate->modify('-1 month');

$previousYear = (int)$previousDate->format('Y');
$previousMonth = (int)$previousDate->format('n');
$previousMonthName = $previousDate->format('F');

$items = [];
$expiryBatches = [];
$currentEntries = [];
$previousBalances = [];
$previousIssued = [];
$previousBeneficiaries = [];
$consolidatedEntries = [];
$pendingSubDepots = [];

$postedRows = is_array($_POST['rows'] ?? null)
    ? $_POST['rows']
    : [];

$isSubmitted = false;
$submissionId = 0;
$submission = [];
$zone = ['name' => ''];
$previousMonthConfirmed = false;

try {

    // ---------------------------------------------------------
    // 1. ZONE DETAILS
    // ---------------------------------------------------------

    $stmt = $conn->prepare("
        SELECT id, name
        FROM zones
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->execute([$zoneId]);
    $zone = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$zone) {
        http_response_code(403);
        exit('Your assigned zone could not be found.');
    }

    // ---------------------------------------------------------
    // 2. CREATE CURRENT MONTH DRAFT IF REQUIRED
    // ---------------------------------------------------------

    $stmt = $conn->prepare("
        INSERT IGNORE INTO monthly_submissions
            (zone_id, year, month, status)
        VALUES (?, ?, ?, 'draft')
    ");

    $stmt->execute([$zoneId, $year, $month]);

    $stmt = $conn->prepare("
        SELECT id, status, submitted_at
        FROM monthly_submissions
        WHERE zone_id = ?
          AND year = ?
          AND month = ?
        LIMIT 1
    ");

    $stmt->execute([$zoneId, $year, $month]);
    $submission = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$submission) {
        throw new RuntimeException(
            'Unable to load the current monthly submission.'
        );
    }

    $submissionId = (int)$submission['id'];
    $isSubmitted = $submission['status'] === 'submitted';

    // ---------------------------------------------------------
    // 3. PREVIOUS MONTH STATUS
    // ---------------------------------------------------------

    $stmt = $conn->prepare("
        SELECT status
        FROM monthly_submissions
        WHERE zone_id = ?
          AND year = ?
          AND month = ?
        LIMIT 1
    ");

    $stmt->execute([
        $zoneId,
        $previousYear,
        $previousMonth
    ]);

    $previousSubmission = $stmt->fetch(PDO::FETCH_ASSOC);

    $previousMonthConfirmed =
        $previousSubmission &&
        $previousSubmission['status'] === 'submitted';

    // ---------------------------------------------------------
    // 4. PREVIOUS ZONE BALANCES
    // ---------------------------------------------------------

    if ($previousMonthConfirmed) {

        $stmt = $conn->prepare("
            SELECT item_id, closing_balance
            FROM zone_monthly_stock
            WHERE zone_id = ?
              AND year = ?
              AND month = ?
        ");

        $stmt->execute([
            $zoneId,
            $previousYear,
            $previousMonth
        ]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $previousBalances[(int)$row['item_id']] =
                (string)$row['closing_balance'];
        }
    }

    // ---------------------------------------------------------
    // 5. PROGRESSIVE ISSUED QUANTITY
    // ---------------------------------------------------------

    $stmt = $conn->prepare("
        SELECT
            s.item_id,
            COALESCE(SUM(s.deductions), 0) AS progressive_issued
        FROM zone_monthly_stock s
        INNER JOIN monthly_submissions m
            ON m.zone_id = s.zone_id
           AND m.year = s.year
           AND m.month = s.month
           AND m.status = 'submitted'
        WHERE s.zone_id = ?
          AND (
                s.year < ?
                OR (s.year = ? AND s.month < ?)
          )
        GROUP BY s.item_id
    ");

    $stmt->execute([
        $zoneId,
        $year,
        $year,
        $month
    ]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $previousIssued[(int)$row['item_id']] =
            (string)$row['progressive_issued'];
    }

    // ---------------------------------------------------------
    // 6. PROGRESSIVE BENEFICIARIES
    // ---------------------------------------------------------

    $stmt = $conn->prepare("
        SELECT
            s.item_id,
            COALESCE(SUM(s.beneficiaries), 0)
                AS progressive_beneficiaries
        FROM zone_monthly_stock s
        INNER JOIN monthly_submissions m
            ON m.zone_id = s.zone_id
           AND m.year = s.year
           AND m.month = s.month
           AND m.status = 'submitted'
        WHERE s.zone_id = ?
          AND (
                s.year < ?
                OR (s.year = ? AND s.month < ?)
          )
        GROUP BY s.item_id
    ");

    $stmt->execute([
        $zoneId,
        $year,
        $year,
        $month
    ]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $previousBeneficiaries[(int)$row['item_id']] =
            (string)$row['progressive_beneficiaries'];
    }

    // ---------------------------------------------------------
    // 7. EXISTING ZONE ENTRIES
    // ---------------------------------------------------------

    $stmt = $conn->prepare("
        SELECT
            item_id,
            opening_balance,
            rate,
            additions,
            deductions,
            beneficiaries,
            expiry_date
        FROM zone_monthly_stock
        WHERE zone_id = ?
          AND year = ?
          AND month = ?
    ");

    $stmt->execute([
        $zoneId,
        $year,
        $month
    ]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $currentEntries[(int)$row['item_id']] = $row;
    }

    // ---------------------------------------------------------
    // 8. CONSOLIDATE SUBMITTED SUB-DEPOT RETURNS
    // ---------------------------------------------------------

    $stmt = $conn->prepare("
        SELECT
            s.item_id,

            COALESCE(SUM(s.opening_balance), 0)
                AS opening_balance,

            COALESCE(SUM(s.additions), 0)
                AS additions,

            COALESCE(SUM(s.deductions), 0)
                AS deductions,

            COALESCE(SUM(s.beneficiaries), 0)
                AS beneficiaries,

            COALESCE(AVG(s.rate), 0)
                AS rate,

            COUNT(
                DISTINCT CASE
                    WHEN s.additions > 0 THEN s.expiry_date
                END
            ) AS expiry_count,

            SUM(
                CASE
                    WHEN s.additions > 0
                     AND s.expiry_date IS NULL
                    THEN 1
                    ELSE 0
                END
            ) AS missing_expiry_count,

            MIN(
                CASE
                    WHEN s.additions > 0 THEN s.expiry_date
                END
            ) AS first_expiry,

            MAX(
                CASE
                    WHEN s.additions > 0 THEN s.expiry_date
                END
            ) AS last_expiry

        FROM sub_depot_monthly_stock s

        INNER JOIN sub_depot_monthly_submissions ss
            ON ss.id = s.submission_id
           AND ss.status = 'submitted'

        INNER JOIN sub_depots sd
            ON sd.id = ss.sub_depot_id

        WHERE sd.zone_id = ?
          AND ss.year = ?
          AND ss.month = ?

        GROUP BY s.item_id
    ");

    $stmt->execute([
        $zoneId,
        $year,
        $month
    ]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {

        $expiryDate = null;

        if (
            (int)$row['expiry_count'] === 1 &&
            (int)$row['missing_expiry_count'] === 0 &&
            $row['first_expiry'] !== null &&
            $row['first_expiry'] === $row['last_expiry']
        ) {
            $expiryDate = $row['first_expiry'];
        }

        $itemId = (int)$row['item_id'];

        $consolidatedEntries[$itemId] = [
            'opening_balance' => (string)$row['opening_balance'],
            'additions' => (string)$row['additions'],
            'deductions' => (string)$row['deductions'],
            'beneficiaries' => (string)$row['beneficiaries'],
            'rate' => number_format(
                (float)$row['rate'],
                2,
                '.',
                ''
            ),
            'expiry_date' => $expiryDate
        ];
    }

    // ---------------------------------------------------------
    // 9. FIND ACTIVE SUB-DEPOTS THAT HAVE NOT SUBMITTED
    // ---------------------------------------------------------

    $stmt = $conn->prepare("
        SELECT
            sd.id,
            sd.name
        FROM sub_depots sd

        INNER JOIN users u
            ON u.sub_depot_id = sd.id
           AND u.role = 'sub_depo'
           AND u.is_active = 1

        WHERE sd.zone_id = ?

          AND NOT EXISTS (
              SELECT 1
              FROM sub_depot_monthly_submissions ss
              WHERE ss.sub_depot_id = sd.id
                AND ss.year = ?
                AND ss.month = ?
                AND ss.status = 'submitted'
          )

        ORDER BY sd.name
    ");

    $stmt->execute([
        $zoneId,
        $year,
        $month
    ]);

    $pendingSubDepots = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ---------------------------------------------------------
    // 10. HANDLE POST REQUESTS
    // ---------------------------------------------------------

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException(
                'Security token expired. Refresh the page and try again.'
            );
        }

        if ($isSubmitted) {
            throw new RuntimeException(
                'This report has already been submitted and is locked.'
            );
        }

        $action = $_POST['action'] ?? '';

        if (!in_array($action, ['save', 'submit', 'refresh'], true)) {
            throw new RuntimeException('Invalid request.');
        }

        // Load catalogue for all POST actions.
        $stmt = $conn->query("
            SELECT id, category, item_name, unit
            FROM items
            ORDER BY category, item_name
        ");

        $catalogue = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($catalogue)) {
            throw new RuntimeException(
                'No items are available in the catalogue.'
            );
        }

        $items = $catalogue;

        // -----------------------------------------------------
        // 10A. REFRESH ZONE DRAFT
        // -----------------------------------------------------

        if ($action === 'refresh') {

            $conn->beginTransaction();

            $stmt = $conn->prepare("
                SELECT id, status
                FROM monthly_submissions
                WHERE id = ?
                  AND zone_id = ?
                FOR UPDATE
            ");

            $stmt->execute([
                $submissionId,
                $zoneId
            ]);

            $lockedSubmission = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$lockedSubmission ||
                $lockedSubmission['status'] !== 'draft'
            ) {
                throw new RuntimeException(
                    'This report is no longer editable.'
                );
            }

            $refreshStmt = $conn->prepare("
                INSERT INTO zone_monthly_stock (
                    zone_id,
                    item_id,
                    year,
                    month,
                    opening_balance,
                    additions,
                    deductions,
                    rate,
                    beneficiaries,
                    expiry_date
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)

                ON DUPLICATE KEY UPDATE
                    opening_balance = VALUES(opening_balance),
                    additions = VALUES(additions),
                    deductions = VALUES(deductions),
                    rate = VALUES(rate),
                    beneficiaries = VALUES(beneficiaries),
                    expiry_date = VALUES(expiry_date)
            ");

            foreach ($catalogue as $item) {

                $itemId = (int)$item['id'];

                $source = $consolidatedEntries[$itemId] ?? [
                    'opening_balance' => '0.00',
                    'additions' => '0.00',
                    'deductions' => '0.00',
                    'beneficiaries' => '0',
                    'rate' => '0.00',
                    'expiry_date' => null
                ];

                $averageRate = $source['rate'];

                $refreshStmt->execute([
                    $zoneId,
                    $itemId,
                    $year,
                    $month,
                    $source['opening_balance'],
                    $source['additions'],
                    $source['deductions'],
                    $averageRate,
                    $source['beneficiaries'],
                    $source['expiry_date']
                ]);
            }

            $conn->commit();

            header('Location: monthly-entry.php?refreshed=1');
            exit;
        }

        // -----------------------------------------------------
        // 10B. VALIDATE SAVE OR SUBMIT DATA
        // -----------------------------------------------------

        $validatedRows = [];

        $decimalPattern = '/^\d{1,10}(?:\.\d{1,2})?$/';

        foreach ($catalogue as $item) {

            $itemId = (int)$item['id'];

            $row = $postedRows[$itemId] ?? null;

            if (!is_array($row)) {
                throw new RuntimeException(
                    'Missing entry for ' . $item['item_name'] . '.'
                );
            }

            $rate = trim((string)($row['rate'] ?? ''));

            $opening = trim(
                (string)($row['opening_balance'] ?? '')
            );

            $receipt = trim(
                (string)($row['additions'] ?? '')
            );

            $issued = trim(
                (string)($row['deductions'] ?? '')
            );

            $beneficiaries = trim(
                (string)($row['beneficiaries'] ?? '')
            );

            $expiryDate = trim(
                (string)($row['expiry_date'] ?? '')
            );

            // Validate expiry date.
            if ($expiryDate !== '') {

                $parsedExpiry = DateTime::createFromFormat(
                    '!Y-m-d',
                    $expiryDate
                );

                if (
                    !$parsedExpiry ||
                    $parsedExpiry->format('Y-m-d') !== $expiryDate
                ) {
                    throw new RuntimeException(
                        'Enter a valid expiry date for ' .
                        $item['item_name'] . '.'
                    );
                }
            }

            // Validate decimal values.
            foreach ([
                'rate' => $rate,
                'opening balance' => $opening,
                'receipt' => $receipt,
                'issued' => $issued
            ] as $field => $value) {

                if (!preg_match($decimalPattern, $value)) {
                    throw new RuntimeException(
                        'Enter a valid non-negative value for ' .
                        $field . ' in ' . $item['item_name'] . '.'
                    );
                }
            }

            // Validate beneficiaries.
            if (!preg_match('/^\d{1,9}$/', $beneficiaries)) {
                throw new RuntimeException(
                    'Enter a valid whole number of beneficiaries for ' .
                    $item['item_name'] . '.'
                );
            }

            $openingValue = (float)$opening;
            $receiptValue = (float)$receipt;
            $issuedValue = (float)$issued;

            // Validate available stock.
            $stockBalance = $openingValue + $receiptValue;

            if ($issuedValue > $stockBalance + 0.00001) {
                throw new RuntimeException(
                    'Issued quantity cannot exceed stock balance for ' .
                    $item['item_name'] . '.'
                );
            }

            // FIFO safeguard.
            $subDepotReceipt = (float)(
                $consolidatedEntries[$itemId]['additions'] ?? 0
            );

            if (
                $action === 'submit' &&
                round($receiptValue, 2) <
                round($subDepotReceipt, 2)
            ) {
                throw new RuntimeException(
                    'Receipt for ' . $item['item_name'] .
                    ' cannot be lower than the submitted Sub-depot ' .
                    'receipt total (' .
                    number_format($subDepotReceipt, 2) . ').'
                );
            }

            $validatedRows[] = [
                'item_id' => $itemId,
                'rate' => $rate,

                'opening' => number_format(
                    $openingValue,
                    2,
                    '.',
                    ''
                ),

                'additions' => number_format(
                    $receiptValue,
                    2,
                    '.',
                    ''
                ),

                'deductions' => number_format(
                    $issuedValue,
                    2,
                    '.',
                    ''
                ),

                'beneficiaries' => (int)$beneficiaries,

                'expiry_date' => $expiryDate !== ''
                    ? $expiryDate
                    : null
            ];
        }

        // -----------------------------------------------------
        // 11. ATOMIC SAVE AND SUBMISSION
        // -----------------------------------------------------

        $conn->beginTransaction();

        $stmt = $conn->prepare("
            SELECT id, status
            FROM monthly_submissions
            WHERE id = ?
              AND zone_id = ?
            FOR UPDATE
        ");

        $stmt->execute([
            $submissionId,
            $zoneId
        ]);

        $lockedSubmission = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$lockedSubmission ||
            $lockedSubmission['status'] !== 'draft'
        ) {
            throw new RuntimeException(
                'This report is no longer editable.'
            );
        }

        $saveStmt = $conn->prepare("
            INSERT INTO zone_monthly_stock (
                zone_id,
                item_id,
                year,
                month,
                opening_balance,
                additions,
                deductions,
                rate,
                beneficiaries,
                expiry_date
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)

            ON DUPLICATE KEY UPDATE
                opening_balance = VALUES(opening_balance),
                additions = VALUES(additions),
                deductions = VALUES(deductions),
                rate = VALUES(rate),
                beneficiaries = VALUES(beneficiaries),
                expiry_date = VALUES(expiry_date)
        ");

        foreach ($validatedRows as $row) {

            $saveStmt->execute([
                $zoneId,
                $row['item_id'],
                $year,
                $month,
                $row['opening'],
                $row['additions'],
                $row['deductions'],
                $row['rate'],
                $row['beneficiaries'],
                $row['expiry_date']
            ]);
        }

        // -----------------------------------------------------
        // 12. SUBMIT REPORT
        // -----------------------------------------------------

        if ($action === 'submit') {

            $stmt = $conn->prepare("
                UPDATE monthly_submissions
                SET status = 'submitted',
                    submitted_by = ?,
                    submitted_at = NOW()
                WHERE id = ?
                  AND zone_id = ?
                  AND status = 'draft'
            ");

            $stmt->execute([
                $userId,
                $submissionId,
                $zoneId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Report submission failed.'
                );
            }

            // Rebuild FIFO batches.
            // Individual Sub-depot receipt rows retain their
            // separate expiry dates in the FIFO service.
            zoneStockRebuildBatches($conn, $zoneId);

            // -------------------------------------------------
            // 13. LOW-STOCK NOTIFICATIONS
            // -------------------------------------------------

            $alertStmt = $conn->prepare("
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
                   AND s.year = ?
                   AND s.month = ?

                WHERE t.zone_id = ?
                  AND s.closing_balance < t.minimum_stock

                ORDER BY i.item_name
            ");

            $alertStmt->execute([
                $year,
                $month,
                $zoneId
            ]);

            $lowStockItems = $alertStmt->fetchAll(
                PDO::FETCH_ASSOC
            );

            $insertAlertLog = $conn->prepare("
                INSERT IGNORE INTO stock_low_alert_log
                    (zone_id, item_id, year, month)
                VALUES (?, ?, ?, ?)
            ");

            $insertNotification = $conn->prepare("
                INSERT INTO admin_notifications
                    (title, message, type)
                VALUES (?, ?, ?)
            ");

            $updateAlertLog = $conn->prepare("
                UPDATE stock_low_alert_log
                SET notification_id = ?
                WHERE zone_id = ?
                  AND item_id = ?
                  AND year = ?
                  AND month = ?
            ");

            foreach ($lowStockItems as $item) {

                $insertAlertLog->execute([
                    $zoneId,
                    $item['item_id'],
                    $year,
                    $month
                ]);

                if ($insertAlertLog->rowCount() !== 1) {
                    continue;
                }

                $closing = (float)$item['closing_balance'];
                $minimum = (float)$item['minimum_stock'];

                $type = $closing <= 0
                    ? 'danger'
                    : 'warning';

                $title = $closing <= 0
                    ? 'Critical Stock Alert'
                    : 'Low Stock Alert';

                $message = sprintf(
                    "Zone: %s\nItem: %s\nClosing stock: %s %s\nMinimum stock: %s %s\nReporting period: %s %d",
                    $item['zone_name'],
                    $item['item_name'],
                    number_format($closing, 2),
                    $item['unit'],
                    number_format($minimum, 2),
                    $item['unit'],
                    date(
                        'F',
                        mktime(0, 0, 0, $month, 1)
                    ),
                    $year
                );

                $insertNotification->execute([
                    $title,
                    $message,
                    $type
                ]);

                $notificationId = (int)$conn->lastInsertId();

                $updateAlertLog->execute([
                    $notificationId,
                    $zoneId,
                    $item['item_id'],
                    $year,
                    $month
                ]);
            }

            $logAction = 'SUBMIT_MONTHLY_REPORT';

            $logDetails =
                "Submitted {$monthName} {$year} stock report.";

        } else {

            $logAction = 'SAVE_MONTHLY_DRAFT';

            $logDetails =
                "Saved {$monthName} {$year} stock draft.";
        }

        // -----------------------------------------------------
        // 14. ACTIVITY LOG
        // -----------------------------------------------------

        $log = $conn->prepare("
            INSERT INTO submission_logs (
                zone_id,
                user_id,
                submission_id,
                action,
                details
            )
            VALUES (?, ?, ?, ?, ?)
        ");

        $log->execute([
            $zoneId,
            $userId,
            $submissionId,
            $logAction,
            $logDetails
        ]);

        $conn->commit();

        header(
            $action === 'submit'
                ? 'Location: monthly-entry.php?submitted=1'
                : 'Location: monthly-entry.php?saved=1'
        );

        exit;
    }

    // ---------------------------------------------------------
    // 15. LOAD ITEM CATALOGUE FOR DISPLAY
    // ---------------------------------------------------------

    $stmt = $conn->query("
        SELECT id, category, item_name, unit
        FROM items
        ORDER BY category, item_name
    ");

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log(
        'Monthly entry error: ' . $e->getMessage()
    );

    if ($e instanceof PDOException) {
        $error =
            'A database error occurred. Please contact the administrator.';
    } else {
        $error = $e->getMessage();
    }

    $items = $items ?? [];
    $isSubmitted = $isSubmitted ?? false;
    $currentEntries = $currentEntries ?? [];
    $consolidatedEntries = $consolidatedEntries ?? [];
    $pendingSubDepots = $pendingSubDepots ?? [];
    $previousBalances = $previousBalances ?? [];
    $previousIssued = $previousIssued ?? [];
    $previousBeneficiaries = $previousBeneficiaries ?? [];
    $zone = $zone ?? ['name' => ''];
}

// -------------------------------------------------------------
// 16. LOAD EXPIRY INFORMATION FOR ROW HIGHLIGHTING
// -------------------------------------------------------------

try {

    $expiryBatches = expiryCalculateBatches(
        $conn,
        $zoneId
    );

} catch (Throwable $e) {

    error_log(
        'Stock row expiry styling error: ' . $e->getMessage()
    );

    $expiryBatches = [];
}

// -------------------------------------------------------------
// 17. SUCCESS MESSAGES
// -------------------------------------------------------------

if (isset($_GET['saved'])) {
    $success = 'Monthly stock draft saved successfully.';
}

if (isset($_GET['refreshed'])) {
    $success =
        'Zone draft refreshed successfully. Consolidated figures and simple average rates have been updated from submitted Sub-depot returns.';
}

if (isset($_GET['submitted'])) {
    $success =
        'Monthly stock report submitted successfully and locked.';
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Monthly Stock Register | Agriculture Stock Management
    </title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >

    <style>

        :root {
            --agri-green: #176b3a;
            --agri-dark: #104d2b;
            --agri-light: #edf5ee;
            --page-bg: #f4f7f4;
            --border-color: #e0e9e1;
            --muted: #748477;
        }

        body {
            background: var(--page-bg);
            color: #26372b;
            font-family: Arial, sans-serif;
        }

        .topbar {
            background: var(--agri-green);
            color: #fff;
            padding: 16px 0;
        }

        .brand {
            font-size: 18px;
            font-weight: 700;
            letter-spacing: .3px;
        }

        .page-title {
            color: var(--agri-dark);
            font-weight: 700;
        }

        .subtitle {
            color: var(--muted);
        }

        .panel {
            background: #fff;
            border: 1px solid var(--border-color);
            border-radius: 13px;
            padding: 20px;
            box-shadow: 0 3px 14px rgba(25, 70, 40, .045);
        }

        .register-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 285px;
            gap: 20px;
            align-items: start;
        }

        .guide {
            position: sticky;
            top: 15px;
            background: #f0f7f0;
            border: 1px solid #d5e6d6;
            border-radius: 12px;
            padding: 17px;
        }

        .guide h6 {
            color: var(--agri-green);
            font-weight: 700;
            margin-bottom: 14px;
        }

        .guide-item {
            border-bottom: 1px solid #dce8dc;
            padding: 10px 0;
            font-size: 13px;
        }

        .guide-item:last-child {
            border-bottom: 0;
        }

        .formula {
            display: block;
            color: var(--agri-green);
            font-weight: 700;
            margin-top: 4px;
        }

        .table thead th {
            background: #eaf3eb;
            color: #285538;
            font-size: 12px;
            text-align: center;
            vertical-align: middle;
            min-width: 110px;
            white-space: normal;
        }

        .table td {
            font-size: 13px;
            vertical-align: middle;
        }

        .table .item-name {
            min-width: 155px;
            font-weight: 600;
        }

        .table .unit {
            min-width: 70px;
            text-align: center;
        }

        .quantity-input {
            min-width: 100px;
            text-align: right;
        }

        .calculated {
            background: #f0f5f0 !important;
            font-weight: 700;
            text-align: right;
            min-width: 105px;
        }

        .btn-agri {
            background: var(--agri-green);
            color: #fff;
            border: 1px solid var(--agri-green);
        }

        .btn-agri:hover {
            background: var(--agri-dark);
            color: #fff;
        }

        .refresh-area {
            background: #f5f9ff;
            border: 1px solid #dce8f8;
            border-radius: 10px;
            padding: 13px 15px;
        }

        .refresh-title {
            color: #244f80;
            font-weight: 700;
            font-size: 14px;
        }

        .refresh-description {
            color: #64748b;
            font-size: 12px;
            margin-top: 3px;
        }

        .section-heading {
            font-weight: 700;
            color: #244b30;
        }

        #stockTable tbody tr.table-danger > td {
            background-color: #f8d7da !important;
        }

        .footer {
            color: #829084;
            font-size: 12px;
            padding: 25px 0;
        }

        .modal-header {
            background: #f3f7f3;
            border-bottom: 1px solid var(--border-color);
        }

        .modal-title {
            color: var(--agri-dark);
            font-weight: 700;
        }

        .modal-footer {
            border-top: 1px solid var(--border-color);
        }

        @media (max-width: 1100px) {

            .register-layout {
                grid-template-columns: 1fr;
            }

            .guide {
                position: static;
            }
        }

    </style>

</head>

<body>

<header class="topbar">

    <div class="container-fluid px-lg-4 d-flex justify-content-between align-items-center">

        <div>
            <div class="brand">
                AGRICULTURE STOCK MANAGEMENT
            </div>

            <small>Monthly Stock Register</small>
        </div>

        <a
            href="dashboard.php"
            class="btn btn-outline-light btn-sm"
        >
            Back to Dashboard
        </a>

    </div>

</header>

<main class="container-fluid px-lg-4 py-4">

    <!-- PAGE HEADING -->

    <div class="mb-4">

        <h3 class="page-title mb-1">
            Monthly Stock Register
        </h3>

        <p class="subtitle mb-0">

            Zone:
            <strong><?= e($zone['name'] ?? '') ?></strong>

            &nbsp; | &nbsp;

            Reporting Month:
            <strong>
                <?= e($monthName) ?> <?= $year ?>
            </strong>

        </p>

    </div>

    <!-- SUCCESS AND ERROR MESSAGES -->

    <?php if ($success !== ''): ?>

        <div class="alert alert-success alert-dismissible fade show">

            <?= e($success) ?>

            <button
                type="button"
                class="btn-close"
                data-bs-dismiss="alert"
                aria-label="Close"
            ></button>

        </div>

    <?php endif; ?>

    <?php if ($error !== ''): ?>

        <div class="alert alert-danger alert-dismissible fade show">

            <?= e($error) ?>

            <button
                type="button"
                class="btn-close"
                data-bs-dismiss="alert"
                aria-label="Close"
            ></button>

        </div>

    <?php endif; ?>

    <!-- PREVIOUS MONTH WARNING -->

    <?php if (!$previousMonthConfirmed): ?>

        <div class="alert alert-warning">

            <strong>Previous month not confirmed:</strong>

            The <?= e($previousMonthName) ?>
            <?= $previousYear ?> report has not been submitted.

            Consolidated opening balances will be populated from
            submitted Sub-depot returns for the current month.

            Progressive totals include earlier submitted Zone reports only.

        </div>

    <?php endif; ?>

    <!-- PENDING SUB-DEPOT WARNING -->

    <?php if (!empty($pendingSubDepots)): ?>

        <div class="alert alert-warning">

            <strong>Pending Sub-depot submissions</strong>

            <p class="mb-2">
                The following active Sub-depots have not submitted
                their <?= e($monthName) ?> <?= $year ?> returns:
            </p>

            <ul class="mb-2">

                <?php foreach ($pendingSubDepots as $pending): ?>

                    <li><?= e($pending['name']) ?></li>

                <?php endforeach; ?>

            </ul>

            You may still review and submit the Zone consolidated report.
            The system will ask for confirmation before submission.

        </div>

    <?php endif; ?>

    <!-- REPORT STATUS -->

    <?php if ($isSubmitted): ?>

        <div class="alert alert-success">

            <strong>Report submitted and locked.</strong>

            <?php if (!empty($submission['submitted_at'])): ?>

                <span class="ms-2">
                    Submitted:
                    <?= e(
                        date(
                            'd M Y, h:i A',
                            strtotime($submission['submitted_at'])
                        )
                    ) ?>
                </span>

            <?php endif; ?>

        </div>

    <?php else: ?>

        <div class="alert alert-info">

            Review the consolidated figures received from your
            Sub-depots. You may edit the figures before submission.

            Once submitted, this month's Zone report will be locked.

        </div>

    <?php endif; ?>

    <div class="register-layout">

        <!-- STOCK REGISTER -->

        <section class="panel">

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">

                <div>

                    <h5 class="section-heading mb-1">
                        Item-wise Monthly Details
                    </h5>

                    <small class="subtitle">
                        Consolidated Sub-depot figures. Review and
                        edit before submitting the Zone report.
                    </small>

                </div>

                <span class="badge text-bg-success px-3 py-2">
                    <?= count($items) ?> Items
                </span>

            </div>

            <!-- REFRESH AREA AT THE TOP -->

            <?php if (!$isSubmitted && !empty($items)): ?>

                <div class="refresh-area mb-3">

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">

                        <div>

                            <div class="refresh-title">
                                Update Consolidated Figures
                            </div>

                            <div class="refresh-description">
                                Import the latest submitted Sub-depot returns,
                                including their simple average rates.
                            </div>

                        </div>

                        <form
                            method="POST"
                            action="monthly-entry.php"
                            id="refreshForm"
                        >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e(csrf_token()) ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="refresh"
                            >

                            <button
                                type="button"
                                class="btn btn-outline-primary"
                                data-bs-toggle="modal"
                                data-bs-target="#refreshModal"
                            >
                                Refresh from Sub-depot Submissions
                            </button>

                        </form>

                    </div>

                </div>

            <?php endif; ?>

            <?php if (empty($items)): ?>

                <div class="alert alert-warning mb-0">

                    No items are available. Add items through the
                    Shared Item Catalogue first.

                </div>

            <?php else: ?>

                <form
                    method="POST"
                    action="monthly-entry.php"
                    id="monthlyEntryForm"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e(csrf_token()) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        id="monthlyAction"
                        value="save"
                    >

                    <div class="table-responsive">

                        <table
                            class="table table-bordered table-hover"
                            id="stockTable"
                        >

                            <thead>

                                <tr>
                                    <th>Name of the Input</th>
                                    <th>Unit</th>
                                    <th>Rate</th>
                                    <th>Opening Balance</th>
                                    <th>Receipt during the month</th>
                                    <th>Expiry Date <small>(Optional)</small></th>
                                    <th>Stock Balance</th>
                                    <th>Issued during the month</th>
                                    <th>Progressive Total (Issued)</th>
                                    <th>Closing Balance</th>
                                    <th>No. of Beneficiary during the month</th>
                                    <th>No. of Beneficiary up to previous month</th>
                                    <th>Progressive Total (Beneficiaries)</th>
                                </tr>

                            </thead>

                            <tbody>

                            <?php foreach ($items as $item): ?>

                                <?php

                                    $id = (int)$item['id'];

                                    $saved = $currentEntries[$id] ?? [];

                                    $consolidated =
                                        $consolidatedEntries[$id] ?? [
                                            'opening_balance' => '0.00',
                                            'additions' => '0.00',
                                            'deductions' => '0.00',
                                            'beneficiaries' => '0',
                                            'rate' => '0.00',
                                            'expiry_date' => null
                                        ];

                                    /*
                                     * Display priority:
                                     * 1. Posted value after validation error
                                     * 2. Existing saved Zone value
                                     * 3. Consolidated Sub-depot value
                                     *
                                     * Ordinary reloads do not overwrite
                                     * previously saved Zone edits.
                                     */

                                    $opening = (float)(
                                        $postedRows[$id]['opening_balance']
                                        ?? $saved['opening_balance']
                                        ?? $consolidated['opening_balance']
                                    );

                                    $rate =
                                        $postedRows[$id]['rate']
                                        ?? $saved['rate']
                                        ?? $consolidated['rate'];

                                    $receipt =
                                        $postedRows[$id]['additions']
                                        ?? $saved['additions']
                                        ?? $consolidated['additions'];

                                    $expiryDate =
                                        $postedRows[$id]['expiry_date']
                                        ?? $saved['expiry_date']
                                        ?? $consolidated['expiry_date']
                                        ?? '';

                                    $issued =
                                        $postedRows[$id]['deductions']
                                        ?? $saved['deductions']
                                        ?? $consolidated['deductions'];

                                    $beneficiaries =
                                        $postedRows[$id]['beneficiaries']
                                        ?? $saved['beneficiaries']
                                        ?? $consolidated['beneficiaries'];

                                    $previousIssue = (float)(
                                        $previousIssued[$id] ?? 0
                                    );

                                    $previousBen = (int)(
                                        $previousBeneficiaries[$id] ?? 0
                                    );

                                    $stockBalance =
                                        $opening + (float)$receipt;

                                    $progressiveIssue =
                                        $previousIssue + (float)$issued;

                                    $closing =
                                        $stockBalance - (float)$issued;

                                    $progressiveBen =
                                        $previousBen + (int)$beneficiaries;

                                    $rowExpiryClass = stockExpiryRowClass(
                                        $expiryDate,
                                        $closing
                                    );

                                ?>

                                <tr
                                    class="stock-row <?= e($rowExpiryClass) ?>"
                                    data-previous-issued="<?= e(number_format($previousIssue, 2, '.', '')) ?>"
                                    data-previous-beneficiaries="<?= $previousBen ?>"
                                >

                                    <td class="item-name">

                                        <?= e($item['item_name']) ?>

                                        <small class="d-block text-muted">
                                            <?= e($item['category']) ?>
                                        </small>

                                    </td>

                                    <td class="unit">
                                        <?= e($item['unit']) ?>
                                    </td>

                                    <td>

                                        <input
                                            type="number"
                                            name="rows[<?= $id ?>][rate]"
                                            class="form-control form-control-sm quantity-input rate-input"
                                            min="0"
                                            max="9999999999.99"
                                            step="0.01"
                                            value="<?= e($rate) ?>"
                                            required
                                            <?= $isSubmitted ? 'disabled' : '' ?>
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="number"
                                            name="rows[<?= $id ?>][opening_balance]"
                                            class="form-control form-control-sm quantity-input opening-input"
                                            min="0"
                                            max="9999999999.99"
                                            step="0.01"
                                            value="<?= e(number_format($opening, 2, '.', '')) ?>"
                                            required
                                            <?= $isSubmitted ? 'disabled' : '' ?>
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="number"
                                            name="rows[<?= $id ?>][additions]"
                                            class="form-control form-control-sm quantity-input receipt-input"
                                            min="0"
                                            max="9999999999.99"
                                            step="0.01"
                                            value="<?= e($receipt) ?>"
                                            required
                                            <?= $isSubmitted ? 'disabled' : '' ?>
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="date"
                                            name="rows[<?= $id ?>][expiry_date]"
                                            class="form-control form-control-sm expiry-input"
                                            value="<?= e($expiryDate) ?>"
                                            <?= $isSubmitted ? 'disabled' : '' ?>
                                        >

                                        <small class="text-muted">
                                            For this month's receipt
                                        </small>

                                    </td>

                                    <td>

                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated stock-output"
                                            value="<?= number_format($stockBalance, 2, '.', '') ?>"
                                            readonly
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="number"
                                            name="rows[<?= $id ?>][deductions]"
                                            class="form-control form-control-sm quantity-input issued-input"
                                            min="0"
                                            max="9999999999.99"
                                            step="0.01"
                                            value="<?= e($issued) ?>"
                                            required
                                            <?= $isSubmitted ? 'disabled' : '' ?>
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated progressive-issued-output"
                                            value="<?= number_format($progressiveIssue, 2, '.', '') ?>"
                                            readonly
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated closing-output"
                                            value="<?= number_format($closing, 2, '.', '') ?>"
                                            readonly
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="number"
                                            name="rows[<?= $id ?>][beneficiaries]"
                                            class="form-control form-control-sm quantity-input beneficiaries-input"
                                            min="0"
                                            max="999999999"
                                            step="1"
                                            value="<?= e($beneficiaries) ?>"
                                            required
                                            <?= $isSubmitted ? 'disabled' : '' ?>
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated previous-beneficiaries-output"
                                            value="<?= number_format($previousBen) ?>"
                                            readonly
                                        >

                                    </td>

                                    <td>

                                        <input
                                            type="text"
                                            class="form-control form-control-sm calculated progressive-beneficiaries-output"
                                            value="<?= number_format($progressiveBen) ?>"
                                            readonly
                                        >

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>

                        </table>

                    </div>

                    <?php if (!$isSubmitted): ?>

                        <div class="d-flex flex-wrap gap-2 justify-content-end mt-3">

                            <button
                                type="submit"
                                class="btn btn-outline-success"
                                onclick="document.getElementById('monthlyAction').value = 'save';"
                            >
                                Save Draft
                            </button>

                            <button
                                type="button"
                                class="btn btn-agri"
                                data-bs-toggle="modal"
                                data-bs-target="#submitModal"
                            >
                                Submit Monthly Report
                            </button>

                        </div>

                        <small class="text-muted d-block mt-3">

                            Review all figures before submission.
                            Submitted reports cannot be edited by Zone users.

                        </small>

                    <?php endif; ?>

                </form>

            <?php endif; ?>

        </section>

        <!-- CALCULATION GUIDE -->

        <aside class="guide">

            <h6>CALCULATION GUIDE</h6>

            <p class="small text-muted">

                Zone figures are consolidated from submitted
                Sub-depot monthly returns.

            </p>

            <div class="guide-item">

                <strong>1. Rate</strong>

                <span class="formula">
                    Average of submitted Sub-depot rates
                </span>

            </div>

            <div class="guide-item">

                <strong>2. Opening Balance</strong>

                <span class="formula">
                    Sum of Sub-depot Opening Balances
                </span>

            </div>

            <div class="guide-item">

                <strong>3. Receipt</strong>

                <span class="formula">
                    Sum of Sub-depot Additions
                </span>

            </div>

            <div class="guide-item">

                <strong>4. Issued</strong>

                <span class="formula">
                    Sum of Sub-depot Deductions
                </span>

            </div>

            <div class="guide-item">

                <strong>5. Stock Balance</strong>

                <span class="formula">
                    Opening Balance + Receipt
                </span>

            </div>

            <div class="guide-item">

                <strong>6. Closing Balance</strong>

                <span class="formula">
                    Stock Balance − Issued
                </span>

            </div>

            <div class="guide-item">

                <strong>7. Beneficiaries</strong>

                <span class="formula">
                    Sum of Sub-depot Beneficiaries
                </span>

            </div>

            <div class="guide-item">

                <strong>8. Progressive Totals</strong>

                <span class="formula">
                    Earlier Submitted Zone Reports + Current Figures
                </span>

            </div>

            <hr>

            <div class="small">

                <strong>Important notes</strong>

                <ul class="ps-3 mt-2 mb-0">

                    <li>Rate is the simple average of submitted Sub-depot rates.</li>

                    <li>Zone can edit consolidated figures before submission.</li>

                    <li>Individual Sub-depot receipt expiry dates are preserved for FIFO.</li>

                    <li>Zone receipt cannot be lower than submitted Sub-depot receipts.</li>

                    <li>Additional Zone receipt quantity is treated as unknown-expiry stock.</li>

                    <li>Pending Sub-depot submissions generate a warning, not a submission block.</li>

                    <li>Refresh replaces consolidated figures and recalculates the average rate.</li>

                    <li>Submitted Zone reports are locked.</li>

                </ul>

            </div>

        </aside>

    </div>

    <div class="footer text-center">
        Agriculture Stock Management System
    </div>

</main>

<!-- ---------------------------------------------------------
     REFRESH CONFIRMATION MODAL
---------------------------------------------------------- -->

<div
    class="modal fade"
    id="refreshModal"
    tabindex="-1"
    aria-labelledby="refreshModalLabel"
    aria-hidden="true"
>

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content">

            <div class="modal-header">

                <h5
                    class="modal-title"
                    id="refreshModalLabel"
                >
                    Refresh Zone Draft?
                </h5>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close"
                ></button>

            </div>

            <div class="modal-body">

                <p>
                    Are you sure you want to refresh the Zone draft
                    using all currently submitted Sub-depot returns?
                </p>

                <div class="alert alert-warning mb-0">

                    <strong>Please note:</strong>

                    <ul class="mb-0 mt-2">

                        <li>Opening balances, receipts and issued quantities will be replaced.</li>

                        <li>Beneficiary totals and Zone expiry-date entries will be replaced.</li>

                        <li>Rates will be recalculated using the simple average of submitted Sub-depot rates.</li>

                        <li>The report will remain a draft.</li>

                    </ul>

                </div>

                <p class="small text-muted mt-3 mb-0">
                    Any manual changes to these figures that have not
                    been submitted or saved separately may be lost.
                </p>

            </div>

            <div class="modal-footer">

                <button
                    type="button"
                    class="btn btn-light border"
                    data-bs-dismiss="modal"
                >
                    Cancel
                </button>

                <button
                    type="button"
                    class="btn btn-primary"
                    id="confirmRefreshButton"
                >
                    Yes, Refresh Draft
                </button>

            </div>

        </div>

    </div>

</div>

<!-- ---------------------------------------------------------
     SUBMISSION CONFIRMATION MODAL
---------------------------------------------------------- -->

<div
    class="modal fade"
    id="submitModal"
    tabindex="-1"
    aria-labelledby="submitModalLabel"
    aria-hidden="true"
>

    <div class="modal-dialog modal-dialog-centered">

        <div class="modal-content">

            <div class="modal-header">

                <h5
                    class="modal-title"
                    id="submitModalLabel"
                >
                    Confirm Monthly Report Submission
                </h5>

                <button
                    type="button"
                    class="btn-close"
                    data-bs-dismiss="modal"
                    aria-label="Close"
                ></button>

            </div>

            <div class="modal-body">

                <p>
                    Are you sure you want to submit the
                    <?= e($monthName) ?> <?= $year ?> Zone monthly report?
                </p>

                <div class="alert alert-warning">

                    <strong>Important:</strong>

                    Once submitted, this report will be locked
                    and cannot be edited by the Zone user.

                </div>

                <?php if (!empty($pendingSubDepots)): ?>

                    <div class="alert alert-danger mb-0">

                        <strong>Sub-depot submissions still awaited:</strong>

                        <ul class="mt-2 mb-2">

                            <?php foreach ($pendingSubDepots as $pending): ?>

                                <li><?= e($pending['name']) ?></li>

                            <?php endforeach; ?>

                        </ul>

                        <p class="mb-0">
                            These Sub-depots have not submitted their
                            current month's returns. You can still
                            submit the Zone report.
                        </p>

                    </div>

                <?php else: ?>

                    <div class="alert alert-success mb-0">

                        All active Sub-depots have submitted their
                        current month's returns.

                    </div>

                <?php endif; ?>

            </div>

            <div class="modal-footer">

                <button
                    type="button"
                    class="btn btn-light border"
                    data-bs-dismiss="modal"
                >
                    Go Back
                </button>

                <button
                    type="button"
                    class="btn btn-agri"
                    id="confirmSubmitButton"
                >
                    Yes, Submit Report
                </button>

            </div>

        </div>

    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>

// -------------------------------------------------------------
// MODAL CONFIRMATION ACTIONS
// -------------------------------------------------------------

document.addEventListener('DOMContentLoaded', function () {

    const refreshForm =
        document.getElementById('refreshForm');

    const refreshModalElement =
        document.getElementById('refreshModal');

    const submitModalElement =
        document.getElementById('submitModal');

    const monthlyForm =
        document.getElementById('monthlyEntryForm');

    const monthlyAction =
        document.getElementById('monthlyAction');

    const confirmRefreshButton =
        document.getElementById('confirmRefreshButton');

    const confirmSubmitButton =
        document.getElementById('confirmSubmitButton');

    if (confirmRefreshButton && refreshForm) {

        confirmRefreshButton.addEventListener('click', function () {

            confirmRefreshButton.disabled = true;
            confirmRefreshButton.textContent = 'Refreshing...';

            refreshForm.submit();

        });

    }

    if (
        confirmSubmitButton &&
        monthlyForm &&
        monthlyAction
    ) {

        confirmSubmitButton.addEventListener('click', function () {

            monthlyAction.value = 'submit';

            confirmSubmitButton.disabled = true;
            confirmSubmitButton.textContent = 'Submitting...';

            // Close the modal before submitting.
            const modalInstance =
                bootstrap.Modal.getInstance(submitModalElement);

            if (modalInstance) {
                modalInstance.hide();
            }

            // Native form validation is retained.
            monthlyForm.requestSubmit();

            // If validation prevents submission, restore the button.
            window.setTimeout(function () {

                if (monthlyForm.checkValidity()) {
                    return;
                }

                confirmSubmitButton.disabled = false;
                confirmSubmitButton.textContent = 'Yes, Submit Report';

            }, 100);

        });

    }

});

// -------------------------------------------------------------
// STOCK REGISTER CALCULATIONS
// -------------------------------------------------------------

document.addEventListener('DOMContentLoaded', function () {

    document.querySelectorAll('.stock-row').forEach(function (row) {

        const previousIssued =
            Number(row.dataset.previousIssued || 0);

        const previousBeneficiaries =
            Number(row.dataset.previousBeneficiaries || 0);

        const openingInput =
            row.querySelector('.opening-input');

        const receiptInput =
            row.querySelector('.receipt-input');

        const issuedInput =
            row.querySelector('.issued-input');

        const beneficiariesInput =
            row.querySelector('.beneficiaries-input');

        const stockOutput =
            row.querySelector('.stock-output');

        const progressiveIssuedOutput =
            row.querySelector('.progressive-issued-output');

        const closingOutput =
            row.querySelector('.closing-output');

        const progressiveBeneficiariesOutput =
            row.querySelector('.progressive-beneficiaries-output');

        if (
            !openingInput ||
            !receiptInput ||
            !issuedInput ||
            !beneficiariesInput ||
            !stockOutput ||
            !progressiveIssuedOutput ||
            !closingOutput ||
            !progressiveBeneficiariesOutput
        ) {
            console.error(
                'Missing calculation field in stock row:',
                row
            );

            return;
        }

        function updateCalculations() {

            const opening = Math.max(
                0,
                Number(openingInput.value) || 0
            );

            const receipt = Math.max(
                0,
                Number(receiptInput.value) || 0
            );

            const issued = Math.max(
                0,
                Number(issuedInput.value) || 0
            );

            const beneficiaries = Math.max(
                0,
                Math.floor(Number(beneficiariesInput.value) || 0)
            );

            const stockBalance = opening + receipt;

            const progressiveIssued =
                previousIssued + issued;

            const closing = stockBalance - issued;

            const progressiveBeneficiaries =
                previousBeneficiaries + beneficiaries;

            stockOutput.value =
                stockBalance.toFixed(2);

            progressiveIssuedOutput.value =
                progressiveIssued.toFixed(2);

            closingOutput.value =
                closing.toFixed(2);

            progressiveBeneficiariesOutput.value =
                progressiveBeneficiaries.toLocaleString('en-IN');

            if (issued > stockBalance + 0.00001) {

                closingOutput.classList.add('text-danger');

                issuedInput.classList.add('is-invalid');

                closingOutput.title =
                    'Issued quantity exceeds available stock.';

            } else {

                closingOutput.classList.remove('text-danger');

                issuedInput.classList.remove('is-invalid');

                closingOutput.removeAttribute('title');
            }
        }

        openingInput.addEventListener(
            'input',
            updateCalculations
        );

        receiptInput.addEventListener(
            'input',
            updateCalculations
        );

        issuedInput.addEventListener(
            'input',
            updateCalculations
        );

        beneficiariesInput.addEventListener(
            'input',
            updateCalculations
        );

        updateCalculations();

    });

});

</script>

</body>
</html>
