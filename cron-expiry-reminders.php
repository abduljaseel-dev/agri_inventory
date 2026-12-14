<?php
declare(strict_types=1);
// Run daily using Windows Task Scheduler or cron. CLI-only for safety.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/expiry_service.php';
try {
    expiryRunDailyReminders($conn);
    echo "Expiry reminders processed successfully at " . date('Y-m-d H:i:s') . PHP_EOL;
} catch (Throwable $e) {
    error_log('Daily expiry reminder task failed: ' . $e->getMessage());
    fwrite(STDERR, "Expiry reminder task failed. Check the PHP error log.\n");
    exit(1);
}
