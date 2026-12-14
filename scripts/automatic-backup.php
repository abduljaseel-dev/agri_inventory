<?php
declare(strict_types=1);

// This script must only run from the command line.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/notifications.php';
$storageDirectory = __DIR__ . '/../storage';
$backupDirectory = $storageDirectory . '/backups';
$keyFile = $storageDirectory . '/.backup-key';
$logFile = $storageDirectory . '/backup-scheduler.log';
$lockFile = $storageDirectory . '/automatic-backup.lock';

function writeBackupLog(string $message, string $logFile): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

$lockHandle = null;

try {
    if (!is_dir($backupDirectory) || !is_writable($backupDirectory)) {
        throw new RuntimeException('Backup directory is missing or not writable.');
    }

    if (!is_file($keyFile) || !is_readable($keyFile)) {
        throw new RuntimeException('Backup signing key is missing or unreadable.');
    }

    $secretKey = trim((string) file_get_contents($keyFile));

    if (strlen($secretKey) !== 64) {
        throw new RuntimeException('Backup signing key is invalid.');
    }

    // Prevent two automatic backups from running simultaneously.
    $lockHandle = fopen($lockFile, 'c');

    if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Another automatic backup is already running.');
    }

    $databaseName = 'agri_inventory';

    $conn->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $conn->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

    $backup  = "-- Agro Inventory Database Backup\n";
    $backup .= "-- Database: {$databaseName}\n";
    $backup .= "-- Generated: " . date('Y-m-d H:i:s') . "\n";
    $backup .= "-- Type: Automatic Backup\n\n";
    $backup .= "SET NAMES utf8mb4;\n";
    $backup .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

    $tables = $conn->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        $safeTable = str_replace('`', '``', $table);

        $createResult = $conn->query(
            "SHOW CREATE TABLE `{$safeTable}`"
        )->fetch(PDO::FETCH_ASSOC);

        if (!$createResult) {
            continue;
        }

        $backup .= "-- Structure for table `{$table}`\n";
        $backup .= "DROP TABLE IF EXISTS `{$safeTable}`;\n";
        $backup .= $createResult['Create Table'] . ";\n\n";

        $columnQuery = $conn->prepare("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = ?
              AND TABLE_NAME = ?
              AND EXTRA NOT LIKE '%GENERATED%'
            ORDER BY ORDINAL_POSITION
        ");

        $columnQuery->execute([$databaseName, $table]);
        $columns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);

        if (!$columns) {
            continue;
        }

        $columnNames = array_map(
            static fn($column) => '`' . str_replace('`', '``', $column) . '`',
            $columns
        );

        $selectColumns = implode(', ', $columnNames);

        $rows = $conn->query(
            "SELECT {$selectColumns} FROM `{$safeTable}`"
        );

        $backup .= "-- Data for table `{$table}`\n";

        while ($row = $rows->fetch(PDO::FETCH_NUM)) {
            $values = [];

            foreach ($row as $value) {
                if ($value === null) {
                    $values[] = 'NULL';
                } else {
                    $quoted = $conn->quote((string) $value);

                    if ($quoted === false) {
                        throw new RuntimeException(
                            'Could not encode a database value.'
                        );
                    }

                    $values[] = $quoted;
                }
            }

            $backup .= "INSERT INTO `{$safeTable}` ({$selectColumns}) VALUES (";
            $backup .= implode(', ', $values);
            $backup .= ");\n";
        }

        $backup .= "\n";
    }

    $conn->commit();

    $backup .= "\nSET FOREIGN_KEY_CHECKS = 1;\n";

    // Sign the complete SQL content using the existing key.
    $signature = hash_hmac('sha256', $backup, $secretKey);
    $backup .= "\n-- AGROPROCURE-HMAC-SHA256:{$signature}\n";

    $filename = 'agri_inventory_auto_' . date('Y-m-d_H-i-s') . '.sql';
    $filePath = $backupDirectory . DIRECTORY_SEPARATOR . $filename;
    $temporaryPath = $filePath . '.tmp';

    if (file_put_contents($temporaryPath, $backup, LOCK_EX) === false) {
        throw new RuntimeException('Could not write temporary backup file.');
    }

    if (!rename($temporaryPath, $filePath)) {
        @unlink($temporaryPath);
        throw new RuntimeException('Could not finalize backup file.');
    }

    writeBackupLog(
        "SUCCESS: {$filename} (" . filesize($filePath) . " bytes)",
        $logFile
    );
    create_admin_notification(
        $conn,
        'Automatic Backup Successful',
        "Database backup created successfully: {$filename}",
        'success'
    );
    echo "Automatic backup successful: {$filename}" . PHP_EOL;

} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof PDO && $conn->inTransaction()) {
        $conn->rollBack();
    }

    writeBackupLog('FAILED: ' . $e->getMessage(), $logFile);
    create_admin_notification(
    $conn,
    'Automatic Backup Failed',
    'Automatic database backup failed: ' . $e->getMessage(),
    'danger'
    );
    fwrite(STDERR, 'Automatic backup failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);

} finally {
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
