<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT);
$year  = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);

$month = $month ?: (int)date('n');
$year  = $year ?: (int)date('Y');

if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
    http_response_code(400);
    exit('Invalid reporting month or year.');
}

// Only submitted reports are included.
$stmt = $conn->prepare("
    SELECT
        i.id AS item_id,
        i.category,
        i.item_name,
        i.unit,

        AVG(zms.rate) AS average_rate,
        SUM(zms.opening_balance) AS opening_balance,
        SUM(zms.additions) AS receipts,
        SUM(zms.opening_balance + zms.additions) AS stock_balance,
        SUM(zms.deductions) AS issued,
        SUM(zms.closing_balance) AS closing_balance,
        SUM(zms.beneficiaries) AS current_beneficiaries,

        (
            SELECT COALESCE(SUM(previous.deductions), 0)
            FROM zone_monthly_stock previous
            INNER JOIN monthly_submissions previous_ms
                ON previous_ms.zone_id = previous.zone_id
               AND previous_ms.year = previous.year
               AND previous_ms.month = previous.month
               AND previous_ms.status = 'submitted'
            WHERE previous.item_id = i.id
              AND (
                    previous.year < ?
                    OR (previous.year = ? AND previous.month < ?)
              )
        ) AS previous_issued,

        (
            SELECT COALESCE(SUM(previous.beneficiaries), 0)
            FROM zone_monthly_stock previous
            INNER JOIN monthly_submissions previous_ms
                ON previous_ms.zone_id = previous.zone_id
               AND previous_ms.year = previous.year
               AND previous_ms.month = previous.month
               AND previous_ms.status = 'submitted'
            WHERE previous.item_id = i.id
              AND (
                    previous.year < ?
                    OR (previous.year = ? AND previous.month < ?)
              )
        ) AS previous_beneficiaries

    FROM zone_monthly_stock zms

    INNER JOIN monthly_submissions ms
        ON ms.zone_id = zms.zone_id
       AND ms.year = zms.year
       AND ms.month = zms.month
       AND ms.status = 'submitted'

    INNER JOIN items i ON i.id = zms.item_id

    WHERE zms.year = ?
      AND zms.month = ?

    GROUP BY i.id, i.category, i.item_name, i.unit

    ORDER BY i.category, i.item_name
");

$stmt->execute([
    $year, $year, $month,
    $year, $year, $month,
    $year, $month
]);

$rows = $stmt->fetchAll();

$filename = sprintf(
    'consolidated-stock-report-%04d-%02d.csv',
    $year,
    $month
);

// Send CSV download headers.
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');

// UTF-8 BOM helps Excel display text correctly.
fwrite($output, "\xEF\xBB\xBF");

fputcsv($output, [
    'Name of the Input',
    'Unit',
    'Rate',
    'Opening Balance',
    'Receipt During the Month',
    'Stock Balance',
    'Issued During the Month',
    'Progressive Total',
    'Closing Balance',
    'No. of Beneficiary During the Month',
    'No. of Beneficiary Upto Previous Month',
    'Progressive Total'
]);

foreach ($rows as $row) {

    $progressiveIssued =
        (float)$row['previous_issued'] + (float)$row['issued'];

    $progressiveBeneficiaries =
        (int)$row['previous_beneficiaries']
        + (int)$row['current_beneficiaries'];

    fputcsv($output, [
        $row['item_name'],
        $row['unit'],
        number_format((float)$row['average_rate'], 2, '.', ''),
        number_format((float)$row['opening_balance'], 2, '.', ''),
        number_format((float)$row['receipts'], 2, '.', ''),
        number_format((float)$row['stock_balance'], 2, '.', ''),
        number_format((float)$row['issued'], 2, '.', ''),
        number_format($progressiveIssued, 2, '.', ''),
        number_format((float)$row['closing_balance'], 2, '.', ''),
        (int)$row['current_beneficiaries'],
        (int)$row['previous_beneficiaries'],
        $progressiveBeneficiaries
    ]);
}

fclose($output);
exit;
