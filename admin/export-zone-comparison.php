<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

$month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT);
$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT);
$itemId = filter_input(INPUT_GET, 'item_id', FILTER_VALIDATE_INT);

$month = ($month !== false && $month !== null && $month >= 1 && $month <= 12)
    ? $month : (int)date('n');

$year = ($year !== false && $year !== null && $year >= 2000 && $year <= 2100)
    ? $year : (int)date('Y');

$itemId = ($itemId !== false && $itemId !== null && $itemId > 0)
    ? $itemId : 0;

if ($itemId < 1) {
    http_response_code(400);
    exit('Please select a valid agriculture item.');
}

// Verify selected item
$itemStmt = $conn->prepare("
    SELECT category, item_name, unit
    FROM items
    WHERE id = ?
");

$itemStmt->execute([$itemId]);
$item = $itemStmt->fetch();

if (!$item) {
    http_response_code(404);
    exit('Agriculture item not found.');
}

// Get comparison data using the same logic as zone-comparison.php
$comparisonStmt = $conn->prepare("
    SELECT
        z.id AS zone_id,
        z.name AS zone_name,

        ms.id AS submission_id,
        ms.status AS submission_status,
        ms.submitted_at,

        zms.rate,
        zms.opening_balance,
        zms.additions,

        (zms.opening_balance + zms.additions) AS stock_balance,

        zms.deductions,
        zms.closing_balance,
        zms.beneficiaries,

        (
            SELECT COALESCE(SUM(old_stock.deductions), 0)
            FROM zone_monthly_stock old_stock
            INNER JOIN monthly_submissions old_ms
                ON old_ms.zone_id = old_stock.zone_id
                AND old_ms.year = old_stock.year
                AND old_ms.month = old_stock.month
                AND old_ms.status = 'submitted'
            WHERE old_stock.zone_id = z.id
              AND old_stock.item_id = ?
              AND (
                  old_ms.year < ?
                  OR (
                      old_ms.year = ?
                      AND old_ms.month < ?
                  )
              )
        ) AS previous_issued,

        (
            SELECT COALESCE(SUM(old_stock.beneficiaries), 0)
            FROM zone_monthly_stock old_stock
            INNER JOIN monthly_submissions old_ms
                ON old_ms.zone_id = old_stock.zone_id
                AND old_ms.year = old_stock.year
                AND old_ms.month = old_stock.month
                AND old_ms.status = 'submitted'
            WHERE old_stock.zone_id = z.id
              AND old_stock.item_id = ?
              AND (
                  old_ms.year < ?
                  OR (
                      old_ms.year = ?
                      AND old_ms.month < ?
                  )
              )
        ) AS previous_beneficiaries

    FROM zones z

    LEFT JOIN monthly_submissions ms
        ON ms.zone_id = z.id
        AND ms.year = ?
        AND ms.month = ?

    LEFT JOIN zone_monthly_stock zms
        ON zms.zone_id = z.id
        AND zms.item_id = ?
        AND zms.year = ?
        AND zms.month = ?
        AND ms.status = 'submitted'

    ORDER BY z.name
");

$comparisonStmt->execute([
    $itemId,
    $year,
    $year,
    $month,

    $itemId,
    $year,
    $year,
    $month,

    $year,
    $month,

    $itemId,
    $year,
    $month
]);

$rows = $comparisonStmt->fetchAll();

// Prepare CSV download
$monthName = date('F', mktime(0, 0, 0, $month, 1));

$filename = sprintf(
    'zone-comparison-%s-%04d-%02d.csv',
    preg_replace('/[^a-zA-Z0-9_-]/', '-', $item['item_name']),
    $year,
    $month
);

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');

// Excel UTF-8 support
fwrite($output, "\xEF\xBB\xBF");

// Report heading
fputcsv($output, [
    'AGRICULTURE INVENTORY MANAGEMENT SYSTEM'
]);

fputcsv($output, [
    'ZONE-WISE STOCK COMPARISON'
]);

fputcsv($output, [
    'Agriculture Item',
    $item['category'] . ' - ' . $item['item_name']
]);

fputcsv($output, [
    'Unit',
    $item['unit']
]);

fputcsv($output, [
    'Reporting Period',
    $monthName . ' ' . $year
]);

fputcsv($output, []);

fputcsv($output, [
    'Zone Name',
    'Submission Status',
    'Rate',
    'Opening Balance',
    'Receipt During Month',
    'Stock Balance',
    'Issued During Month',
    'Progressive Issued',
    'Closing Balance',
    'Beneficiaries During Month',
    'Beneficiaries Previous Months',
    'Progressive Beneficiaries'
]);

$summary = [
    'opening' => 0,
    'receipts' => 0,
    'stock' => 0,
    'issued' => 0,
    'progressive_issued' => 0,
    'closing' => 0,
    'current_beneficiaries' => 0,
    'previous_beneficiaries' => 0,
    'progressive_beneficiaries' => 0
];

$zonesWithItemEntry = 0;

foreach ($rows as $row) {

    $hasItemEntry =
        $row['submission_status'] === 'submitted'
        && $row['opening_balance'] !== null;

    if (!$hasItemEntry) {

        $status = match ($row['submission_status']) {
            'submitted' => 'No Item Entry',
            'draft' => 'Draft',
            default => 'Pending'
        };

        fputcsv($output, [
            $row['zone_name'],
            $status,
            'Not included',
            'Not included',
            'Not included',
            'Not included',
            'Not included',
            'Not included',
            'Not included',
            'Not included',
            'Not included',
            'Not included'
        ]);

        continue;
    }

    $progressiveIssued =
        (float)$row['previous_issued']
        + (float)$row['deductions'];

    $progressiveBeneficiaries =
        (int)$row['previous_beneficiaries']
        + (int)$row['beneficiaries'];

    $summary['opening'] += (float)$row['opening_balance'];
    $summary['receipts'] += (float)$row['additions'];
    $summary['stock'] += (float)$row['stock_balance'];
    $summary['issued'] += (float)$row['deductions'];
    $summary['progressive_issued'] += $progressiveIssued;
    $summary['closing'] += (float)$row['closing_balance'];

    $summary['current_beneficiaries'] += (int)$row['beneficiaries'];
    $summary['previous_beneficiaries'] += (int)$row['previous_beneficiaries'];
    $summary['progressive_beneficiaries'] += $progressiveBeneficiaries;

    $zonesWithItemEntry++;

    fputcsv($output, [
        $row['zone_name'],
        'Submitted',
        number_format((float)$row['rate'], 2, '.', ''),
        number_format((float)$row['opening_balance'], 2, '.', ''),
        number_format((float)$row['additions'], 2, '.', ''),
        number_format((float)$row['stock_balance'], 2, '.', ''),
        number_format((float)$row['deductions'], 2, '.', ''),
        number_format($progressiveIssued, 2, '.', ''),
        number_format((float)$row['closing_balance'], 2, '.', ''),
        (int)$row['beneficiaries'],
        (int)$row['previous_beneficiaries'],
        $progressiveBeneficiaries
    ]);
}

// Totals row
if ($zonesWithItemEntry > 0) {

    fputcsv($output, []);

    fputcsv($output, [
        'TOTAL OF AVAILABLE SUBMITTED ENTRIES',
        '',
        '',
        number_format($summary['opening'], 2, '.', ''),
        number_format($summary['receipts'], 2, '.', ''),
        number_format($summary['stock'], 2, '.', ''),
        number_format($summary['issued'], 2, '.', ''),
        number_format($summary['progressive_issued'], 2, '.', ''),
        number_format($summary['closing'], 2, '.', ''),
        $summary['current_beneficiaries'],
        $summary['previous_beneficiaries'],
        $summary['progressive_beneficiaries']
    ]);
}

fputcsv($output, []);

fputcsv($output, [
    'Note:',
    'Draft, pending and missing item entries are excluded from stock totals.'
]);

fclose($output);
exit;
