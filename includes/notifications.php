<?php
declare(strict_types=1);

/**
 * Store a notification for the admin dashboard.
 */
function create_admin_notification(
    PDO $conn,
    string $title,
    string $message,
    string $type = 'info'
): bool {
    $allowedTypes = ['success', 'warning', 'danger', 'info'];

    if (!in_array($type, $allowedTypes, true)) {
        $type = 'info';
    }

    try {
        $stmt = $conn->prepare("
            INSERT INTO admin_notifications
                (title, message, type)
            VALUES
                (:title, :message, :type)
        ");

        return $stmt->execute([
            ':title' => $title,
            ':message' => $message,
            ':type' => $type
        ]);
    } catch (Throwable $e) {
        error_log('Admin notification error: ' . $e->getMessage());
        return false;
    }
}
