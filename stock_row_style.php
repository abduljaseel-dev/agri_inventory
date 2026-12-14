<?php
declare(strict_types=1);

/**
 * Returns the Bootstrap class for a stock row.
 *
 * Highlights rows light red when:
 * - Closing stock is greater than zero, and
 * - The expiry date has passed or is within the next 30 days.
 */
function stockExpiryRowClass(
    ?string $expiryDate,
    $closingBalance,
    int $days = 30
): string {

    if ((float)$closingBalance <= 0) {
        return '';
    }

    if (empty($expiryDate)) {
        return '';
    }

    try {
        $expiry = new DateTimeImmutable($expiryDate);
    } catch (Throwable $e) {
        return '';
    }

    $today = new DateTimeImmutable('today');
    $expiryLimit = $today->modify('+' . max(0, $days) . ' days');

    if ($expiry <= $expiryLimit) {
        return 'table-danger';
    }

    return '';
}
