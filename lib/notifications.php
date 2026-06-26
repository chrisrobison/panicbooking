<?php
/**
 * Panic Booking — notification helpers
 *
 * Provides panicNotify() for inserting rows into the `notifications` table.
 * Safe to call even if the table doesn't exist yet (errors are logged, not thrown).
 */

/**
 * Insert a notification for a user.
 *
 * @param PDO    $pdo     Active database connection
 * @param int    $userId  Recipient user ID
 * @param string $type    Notification type key (e.g. 'booking_status_changed')
 * @param string $title   Short title shown in the UI
 * @param string $message Longer description
 * @param array  $data    Optional JSON payload (IDs, etc.)
 */
function panicNotify(PDO $pdo, int $userId, string $type, string $title, string $message, array $data = []): void
{
    if ($userId <= 0) {
        return;
    }
    try {
        $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, data)
            VALUES (?, ?, ?, ?, ?)
        ")->execute([$userId, $type, $title, $message, json_encode($data)]);
    } catch (Throwable $e) {
        // Log but don't propagate — notifications are non-critical
        if (function_exists('panicLog')) {
            panicLog('notify_insert_failed', [
                'user_id' => $userId,
                'type'    => $type,
                'error'   => $e->getMessage(),
            ], 'error');
        }
    }
}
