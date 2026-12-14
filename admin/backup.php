<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

require_role('admin');

$databaseName = 'agri_inventory';
$storageDirectory = __DIR__ . '/../storage';
$backupDirectory = $storageDirectory . '/backups';
$keyFile = $storageDirectory . '/.backup-key';

try {
    if (!is_dir($backupDirectory) || !is_writable($backupDirectory)) {
        throw new RuntimeException('Backup directory is missing or not writable.');
    }

    // Create a private signing key once.
    if (!file_exists($keyFile)) {
        $newKey = bin2hex(random_bytes(32));
        $created = @file_put_contents($keyFile, $newKey, LOCK_EX);

        if ($created === false) {
            throw new RuntimeException('Could not create backup signing key.');
        }
    }

    $secretKey = file_get_contents($keyFile);

    if ($secretKey === false || strlen(trim($secretKey)) !== 64) {
        throw new RuntimeException('Backup signing key is invalid.');
    }

    $secretKey = trim($secretKey);

    $conn->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $conn->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

    $backup  = "-- Agro Inventory Database Backup\n";
    $backup .= "-- Database: {$databaseName}\n";
    $backup .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
    $backup .= "SET NAMES utf8mb4;\n";
    $backup .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

    $tables = $conn->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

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
                        throw new RuntimeException('Could not encode a database value.');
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

    // Sign the complete SQL content.
    $signature = hash_hmac('sha256', $backup, $secretKey);

    $backup .= "\n-- AGROPROCURE-HMAC-SHA256:{$signature}\n";

    $filename = 'agri_inventory_backup_' . date('Y-m-d_H-i-s') . '.sql';
    $filePath = $backupDirectory . DIRECTORY_SEPARATOR . $filename;

    if (file_put_contents($filePath, $backup, LOCK_EX) === false) {
        throw new RuntimeException('Could not save the backup file.');
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($filePath));
    header('Cache-Control: no-store, no-cache, must-revalidate');

    readfile($filePath);
    exit;

} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('Database backup failed: ' . $e->getMessage());

    http_response_code(500);
    exit('Database backup failed. Please check the server error log.');
}
