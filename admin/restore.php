<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/notifications.php';
require_role('admin');

$databaseName = 'agri_inventory';
$mysqlPath = 'C:\\xampp\\mysql\\bin\\mysql.exe';

$storageDirectory = __DIR__ . '/../storage';
$backupDirectory = $storageDirectory . '/backups';
$keyFile = $storageDirectory . '/.backup-key';
$auditFile = $storageDirectory . '/restore-audit.log';

$success = '';
$error = '';

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function verifyBackupContents(string $contents, string $key): array
{
    if (!preg_match(
        '/\n-- AGROPROCURE-HMAC-SHA256:([a-f0-9]{64})\r?\n?$/D',
        $contents,
        $matches,
        PREG_OFFSET_CAPTURE
    )) {
        return ['valid' => false, 'message' => 'Backup signature is missing.'];
    }

    $sql = substr($contents, 0, $matches[0][1]);
    $providedSignature = $matches[1][0];

    $expectedSignature = hash_hmac('sha256', $sql, $key);

    if (!hash_equals($expectedSignature, $providedSignature)) {
        return ['valid' => false, 'message' => 'Backup signature verification failed.'];
    }

    if (
        strpos($sql, '-- Agro Inventory Database Backup') === false ||
        strpos($sql, '-- Database: agri_inventory') === false ||
        strpos($sql, 'SET NAMES utf8mb4;') === false ||
        strpos($sql, 'SET FOREIGN_KEY_CHECKS = 0;') === false ||
        strpos($sql, 'SET FOREIGN_KEY_CHECKS = 1;') === false
    ) {
        return ['valid' => false, 'message' => 'Backup format is not supported.'];
    }

    // Confirm that the essential application tables are present.
    $requiredTables = [
        'items',
        'monthly_submissions',
        'submission_logs',
        'users',
        'zone_monthly_stock',
        'zones'
    ];

    foreach ($requiredTables as $table) {
        if (!preg_match(
            '/CREATE TABLE\s+`' . preg_quote($table, '/') . '`/i',
            $sql
        )) {
            return [
                'valid' => false,
                'message' => 'Required table is missing: ' . $table
            ];
        }
    }

    return [
        'valid' => true,
        'message' => 'Signature verified.',
        'sql' => $sql
    ];
}

function verifyBackupFile(string $path, string $key): array
{
    if (!is_file($path) || !is_readable($path)) {
        return ['valid' => false, 'message' => 'Backup file is unavailable.'];
    }

    $size = filesize($path);

    if ($size === false || $size <= 0 || $size > 100 * 1024 * 1024) {
        return ['valid' => false, 'message' => 'Backup size is invalid or exceeds 100 MB.'];
    }

    $contents = file_get_contents($path);

    if ($contents === false) {
        return ['valid' => false, 'message' => 'Could not read backup file.'];
    }

    return verifyBackupContents($contents, $key);
}

function createSignedBackup(
    PDO $conn,
    string $databaseName,
    string $backupDirectory,
    string $key
): string {
    try {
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

            if (!$createResult || empty($createResult['Create Table'])) {
                throw new RuntimeException('Could not read table structure: ' . $table);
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
                static fn($column) =>
                    '`' . str_replace('`', '``', $column) . '`',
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
                        $quoted = $conn->quote((string)$value);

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

        $signature = hash_hmac('sha256', $backup, $key);
        $backup .= "\n-- AGROPROCURE-HMAC-SHA256:{$signature}\n";

        $filename = 'agri_inventory_pre_restore_' .
            date('Y-m-d_H-i-s') . '_' .
            bin2hex(random_bytes(4)) . '.sql';

        $path = $backupDirectory . DIRECTORY_SEPARATOR . $filename;

        if (file_put_contents($path, $backup, LOCK_EX) === false) {
            throw new RuntimeException('Could not save the pre-restore backup.');
        }

        return $filename;

    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }

        throw $e;
    }
}

function runMysqlImport(
    string $sql,
    string $mysqlPath,
    string $username,
    string $password,
    string $databaseName,
    string $storageDirectory
): array {
    if (!is_file($mysqlPath)) {
        return ['success' => false, 'message' => 'mysql.exe was not found.'];
    }

    $stdoutFile = tempnam($storageDirectory, 'restore-out-');
    $stderrFile = tempnam($storageDirectory, 'restore-err-');

    if ($stdoutFile === false || $stderrFile === false) {
        return ['success' => false, 'message' => 'Could not create temporary process files.'];
    }

    $process = null;

    try {
        $command = [
            $mysqlPath,
            '--protocol=TCP',
            '--host=127.0.0.1',
            '--port=3306',
            '--user=' . $username,
            '--default-character-set=utf8mb4',
            $databaseName
        ];

        $environment = getenv();

        if (!is_array($environment)) {
            $environment = [];
        }

        $environment['MYSQL_PWD'] = $password;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w']
        ];

        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
            null,
            $environment
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start MariaDB client.');
        }

        $offset = 0;
        $length = strlen($sql);

        while ($offset < $length) {
            $written = fwrite($pipes[0], substr($sql, $offset, 8192));

            if ($written === false || $written === 0) {
                throw new RuntimeException('Could not send SQL to MariaDB.');
            }

            $offset += $written;
        }

        fclose($pipes[0]);

        $exitCode = proc_close($process);
        $process = null;

        $stderr = file_get_contents($stderrFile);

        if ($exitCode !== 0) {
            return [
                'success' => false,
                'message' => trim((string)$stderr) ?: 'MariaDB returned an error.'
            ];
        }

        return ['success' => true, 'message' => 'Database import completed.'];

    } catch (Throwable $e) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }

        return ['success' => false, 'message' => $e->getMessage()];

    } finally {
        if (is_file($stdoutFile)) {
            unlink($stdoutFile);
        }

        if (is_file($stderrFile)) {
            unlink($stderrFile);
        }
    }
}

function writeRestoreAudit(string $auditFile, array $entry): void
{
    $entry['created_at'] = date('Y-m-d H:i:s');

    file_put_contents(
        $auditFile,
        json_encode($entry, JSON_UNESCAPED_SLASHES) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

// Check storage and signing key.
if (
    !is_dir($backupDirectory) ||
    !is_writable($backupDirectory) ||
    !is_file($keyFile)
) {
    exit('Backup storage or signing key is unavailable.');
}

$key = trim((string)file_get_contents($keyFile));

if (strlen($key) !== 64) {
    exit('Backup signing key is invalid.');
}

// Handle administrator actions.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Security token expired. Refresh the page and try again.';

    } else {
        $action = $_POST['action'] ?? '';

        // Upload an already signed backup.
        if ($action === 'upload') {
            $upload = $_FILES['backup_file'] ?? null;

            if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
                $error = 'Please select a valid backup file.';
            } elseif (
                $upload['size'] <= 0 ||
                $upload['size'] > 100 * 1024 * 1024
            ) {
                $error = 'Backup file must be smaller than 100 MB.';
            } elseif (
                strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'sql' ||
                !is_uploaded_file($upload['tmp_name'])
            ) {
                $error = 'Invalid SQL backup file.';
            } else {
                $contents = file_get_contents($upload['tmp_name']);

                $verification = $contents === false
                    ? ['valid' => false, 'message' => 'Could not read uploaded file.']
                    : verifyBackupContents($contents, $key);

                if (!$verification['valid']) {
                    $error = $verification['message'];
                } else {
                    $filename = 'uploaded_backup_' .
                        date('Y-m-d_H-i-s') . '_' .
                        bin2hex(random_bytes(6)) . '.sql';

                    $destination = $backupDirectory . DIRECTORY_SEPARATOR . $filename;

                    if (move_uploaded_file($upload['tmp_name'], $destination)) {
                        $success = 'Signed backup uploaded and verified successfully.';
                    } else {
                        $error = 'Could not save uploaded backup.';
                    }
                }
            }
        }

        // First stage: review a selected restore point.
        elseif ($action === 'review') {
            $filename = (string)($_POST['backup_file'] ?? '');

            if (
                $filename === '' ||
                basename($filename) !== $filename ||
                !preg_match('/^[A-Za-z0-9._-]+\.sql$/', $filename)
            ) {
                $error = 'Invalid backup selection.';
            } else {
                $path = $backupDirectory . DIRECTORY_SEPARATOR . $filename;
                $verification = verifyBackupFile($path, $key);

                if (!$verification['valid']) {
                    $error = $verification['message'];
                } else {
                    $_SESSION['pending_restore'] = [
                        'filename' => $filename,
                        'hash' => hash_file('sha256', $path),
                        'expires' => time() + 600
                    ];
                }
            }
        }

        // Second stage: execute the confirmed restoration.
        elseif ($action === 'confirm_restore') {
            $pending = $_SESSION['pending_restore'] ?? null;
            $typedConfirmation = trim((string)($_POST['confirmation'] ?? ''));

            if (
                !$pending ||
                ($pending['expires'] ?? 0) < time() ||
                $typedConfirmation !== 'RESTORE'
            ) {
                $error = 'Confirmation is invalid or has expired.';
                unset($_SESSION['pending_restore']);

            } else {
                $filename = $pending['filename'];
                $path = $backupDirectory . DIRECTORY_SEPARATOR . $filename;

                $currentHash = is_file($path) ? hash_file('sha256', $path) : false;

                if (
                    $currentHash === false ||
                    !hash_equals($pending['hash'], $currentHash)
                ) {
                    $error = 'The selected backup has changed. Please review it again.';
                    unset($_SESSION['pending_restore']);

                } else {
                    $verification = verifyBackupFile($path, $key);

                    if (!$verification['valid']) {
                        $error = $verification['message'];
                        unset($_SESSION['pending_restore']);

                    } else {
                        try {
                            // Save current database before changing anything.
                            $preRestoreFilename = createSignedBackup(
                                $conn,
                                $databaseName,
                                $backupDirectory,
                                $key
                            );

                            $preRestorePath = $backupDirectory .
                                DIRECTORY_SEPARATOR . $preRestoreFilename;

                            $preRestoreVerification = verifyBackupFile(
                                $preRestorePath,
                                $key
                            );

                            if (!$preRestoreVerification['valid']) {
                                throw new RuntimeException(
                                    'Pre-restore backup verification failed.'
                                );
                            }

                            // Restore selected backup.
                            $result = runMysqlImport(
                                $verification['sql'],
                                $mysqlPath,
                                $username,
                                $password,
                                $databaseName,
                                $storageDirectory
                            );

                            if ($result['success']) {
                                $success = 'Database restored successfully from ' . $filename .
                                    '. Safety backup: ' . $preRestoreFilename;

                                writeRestoreAudit($auditFile, [
                                    'admin_user_id' => $_SESSION['user_id'] ?? null,
                                    'action' => 'DATABASE_RESTORE',
                                    'backup_file' => $filename,
                                    'safety_backup' => $preRestoreFilename,
                                    'status' => 'SUCCESS',
                                    'details' => 'Database restoration completed.'
                                ]);
                                create_admin_notification(
                                    $conn,
                                    'Database Restore Successful',
                                    'Database restored successfully.',
                                    'success'
                                );
                            } else {
                                // Attempt to put the original database back.
                                $rollback = runMysqlImport(
                                    $preRestoreVerification['sql'],
                                    $mysqlPath,
                                    $username,
                                    $password,
                                    $databaseName,
                                    $storageDirectory
                                );

                                if ($rollback['success']) {
                                    $error = 'Restoration failed. The previous database was restored from the safety backup.';

                                    $auditDetails = 'Restore failed; safety backup rollback succeeded.';
                                } else {
                                    $error = 'CRITICAL: Restoration and automatic recovery both failed. Do not continue using the application. Safety backup: ' .
                                        $preRestoreFilename;

                                    $auditDetails = 'Restore failed and automatic rollback also failed. Manual recovery is required.';
                                }

                                writeRestoreAudit($auditFile, [
                                    'admin_user_id' => $_SESSION['user_id'] ?? null,
                                    'action' => 'DATABASE_RESTORE',
                                    'backup_file' => $filename,
                                    'safety_backup' => $preRestoreFilename,
                                    'status' => $rollback['success'] ? 'FAILED_ROLLED_BACK' : 'CRITICAL_FAILURE',
                                    'details' => $auditDetails,
                                    'restore_error' => substr($result['message'], 0, 1500),
                                    'rollback_error' => $rollback['success'] ? null : substr($rollback['message'], 0, 1500)
                                ]);
                                create_admin_notification(
                                $conn,
                                'Database Restoration Failed',
                                'Database restoration failed.',
                                'danger'
                            );
                            }

                        } catch (Throwable $e) {
                            error_log('Database restoration error: ' . $e->getMessage());

                            $error = 'Restore operation could not be completed. Check the PHP error log and preserve all backup files.';
                        create_admin_notification(
                                $conn,
                                'Database Restoration Failed',
                                'Database restoration failed.',
                                'danger'
                            );
                            }

                        unset($_SESSION['pending_restore']);
                    }
                }
            }
        }
    }
}

// Load available backup files and verify their signatures.
$backupFiles = [];

foreach (glob($backupDirectory . DIRECTORY_SEPARATOR . '*.sql') ?: [] as $file) {
    if (!is_file($file)) {
        continue;
    }

    $verification = verifyBackupFile($file, $key);

    $backupFiles[] = [
        'name' => basename($file),
        'size' => filesize($file) ?: 0,
        'date' => filemtime($file) ?: 0,
        'valid' => $verification['valid'],
        'message' => $verification['message']
    ];
}

usort(
    $backupFiles,
    static fn($a, $b) => $b['date'] <=> $a['date']
);

$validBackups = array_filter(
    $backupFiles,
    static fn($backup) => $backup['valid']
);

$pendingRestore = $_SESSION['pending_restore'] ?? null;

if ($pendingRestore && ($pendingRestore['expires'] ?? 0) < time()) {
    unset($_SESSION['pending_restore']);
    $pendingRestore = null;
}

// Read latest restoration audit records.
$auditEntries = [];

if (is_file($auditFile)) {
    $lines = file($auditFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

    foreach (array_slice($lines, -20) as $line) {
        $entry = json_decode($line, true);

        if (is_array($entry)) {
            $auditEntries[] = $entry;
        }
    }

    $auditEntries = array_reverse($auditEntries);
}

function formatFileSize(int $bytes): string
{
    if ($bytes >= 1024 * 1024) {
        return number_format($bytes / (1024 * 1024), 2) . ' MB';
    }

    return number_format($bytes / 1024, 2) . ' KB';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Database Restore | Agro Inventory</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >
</head>

<body class="bg-light">

<div class="container py-4">

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="mb-1">Database Restore Manager</h2>
            <p class="text-muted mb-0">
                Verify backups and recover database records.
            </p>
        </div>

        <a href="dashboard.php" class="btn btn-outline-secondary">
            Back to Dashboard
        </a>
    </div>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success">
            <?= e($success) ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($pendingRestore): ?>

        <div class="card border-danger shadow-sm mb-4">
            <div class="card-header bg-danger text-white">
                <strong>Final Database Restoration Confirmation</strong>
            </div>

            <div class="card-body">
                <h5>Selected backup</h5>

                <p>
                    <strong><?= e($pendingRestore['filename']) ?></strong>
                </p>

                <div class="alert alert-danger">
                    <strong>Warning:</strong>
                    Restoring this backup will replace the current contents
                    of the application's tables. Newer records may be lost.
                    A safety backup will be created automatically first.
                </div>

                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="confirm_restore">

                    <div class="mb-3">
                        <label class="form-label">
                            Type RESTORE to confirm
                        </label>

                        <input
                            type="text"
                            name="confirmation"
                            class="form-control"
                            autocomplete="off"
                            required
                        >
                    </div>

                    <button type="submit" class="btn btn-danger">
                        Confirm and Restore Database
                    </button>

                    <a href="restore.php" class="btn btn-secondary">
                        Cancel
                    </a>
                </form>
            </div>
        </div>

    <?php else: ?>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-success text-white">
                <strong>Upload Signed SQL Backup</strong>
            </div>

            <div class="card-body">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="upload">

                    <div class="mb-3">
                        <label for="backup_file" class="form-label">
                            Select SQL backup
                        </label>

                        <input
                            type="file"
                            name="backup_file"
                            id="backup_file"
                            class="form-control"
                            accept=".sql"
                            required
                        >

                        <div class="form-text">
                            Only signed Agro Inventory backups are accepted.
                            Maximum size: 100 MB.
                        </div>
                    </div>

                    <button type="submit" class="btn btn-success">
                        Upload and Verify
                    </button>
                </form>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-dark text-white">
                <strong>Available Restore Points</strong>
            </div>

            <div class="card-body">

                <?php if (empty($backupFiles)): ?>

                    <div class="alert alert-warning mb-0">
                        No backup files found.
                    </div>

                <?php else: ?>

                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>Backup File</th>
                                    <th>Date</th>
                                    <th>Size</th>
                                    <th>Verification</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($backupFiles as $index => $backup): ?>
                                    <tr>
                                        <td><?= $index + 1 ?></td>

                                        <td>
                                            <strong><?= e($backup['name']) ?></strong>
                                        </td>

                                        <td>
                                            <?= date('d-m-Y h:i:s A', $backup['date']) ?>
                                        </td>

                                        <td>
                                            <?= e(formatFileSize((int)$backup['size'])) ?>
                                        </td>

                                        <td>
                                            <?php if ($backup['valid']): ?>
                                                <span class="badge bg-success">
                                                    Signed and Verified
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-danger">
                                                    Not Eligible
                                                </span>
                                                <div class="small text-muted mt-1">
                                                    <?= e($backup['message']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-warning">
                <strong>Select a Backup to Restore</strong>
            </div>

            <div class="card-body">

                <?php if (empty($validBackups)): ?>

                    <div class="alert alert-warning mb-0">
                        No verified backups are available.
                        Generate a fresh signed backup first.
                    </div>

                <?php else: ?>

                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="review">

                        <div class="mb-3">
                            <label class="form-label">
                                Choose verified restore point
                            </label>

                            <select name="backup_file" class="form-select" required>
                                <option value="">Select backup</option>

                                <?php foreach ($validBackups as $backup): ?>
                                    <option value="<?= e($backup['name']) ?>">
                                        <?= e($backup['name']) ?>
                                        (<?= e(formatFileSize((int)$backup['size'])) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button type="submit" class="btn btn-warning">
                            Review Restoration
                        </button>
                    </form>

                <?php endif; ?>

            </div>
        </div>

    <?php endif; ?>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-secondary text-white">
            <strong>Recent Restoration Audit History</strong>
        </div>

        <div class="card-body">

            <?php if (empty($auditEntries)): ?>

                <p class="text-muted mb-0">
                    No restoration attempts recorded yet.
                </p>

            <?php else: ?>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th>
                                <th>Admin ID</th>
                                <th>Backup</th>
                                <th>Status</th>
                                <th>Details</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($auditEntries as $entry): ?>
                                <tr>
                                    <td><?= e($entry['created_at'] ?? '') ?></td>
                                    <td><?= e($entry['admin_user_id'] ?? '') ?></td>
                                    <td><?= e($entry['backup_file'] ?? '') ?></td>
                                    <td><?= e($entry['status'] ?? '') ?></td>
                                    <td><?= e($entry['details'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

            <?php endif; ?>


        </div>
    </div>

    <div class="alert alert-danger">
        <strong>Important:</strong>
        Never delete the signing key or all copies of your backups.
        Keep an additional backup copy outside this computer.
    </div>

</div>

</body>
</html>
