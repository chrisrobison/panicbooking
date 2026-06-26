<?php
// Notification handlers: list, mark read, mark all read

// ---------------------------------------------------------------------------
// GET /api/notifications
// ---------------------------------------------------------------------------
function handleNotificationsList(PDO $pdo): void
{
    apiRequireAuth();
    $current  = apiCurrentUser();
    $userId   = (int)$current['id'];
    $unreadOnly = isset($_GET['unread']) && $_GET['unread'] === '1';
    $offset   = max(0, (int)($_GET['offset'] ?? 0));
    $limit    = min(50, max(1, (int)($_GET['limit'] ?? 20)));

    $where  = 'WHERE user_id = ?';
    $params = [$userId];
    if ($unreadOnly) {
        $where .= ' AND read_at IS NULL';
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications {$where}");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT id, type, title, message, data, read_at, created_at
        FROM notifications
        {$where}
        ORDER BY created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    foreach ($params as $i => $val) {
        $stmt->bindValue($i + 1, $val);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $unreadCountStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL");
    $unreadCountStmt->execute([$userId]);
    $unreadCount = (int)$unreadCountStmt->fetchColumn();

    $notifications = array_map(static function(array $row): array {
        return [
            'id'         => (int)$row['id'],
            'type'       => (string)$row['type'],
            'title'      => (string)$row['title'],
            'message'    => (string)$row['message'],
            'data'       => json_decode($row['data'] ?? '{}', true) ?: [],
            'read_at'    => $row['read_at'],
            'created_at' => (string)$row['created_at'],
        ];
    }, $rows);

    jsonResponse([
        'notifications' => $notifications,
        'total'         => $total,
        'unread_count'  => $unreadCount,
        'offset'        => $offset,
        'limit'         => $limit,
    ]);
}

// ---------------------------------------------------------------------------
// POST /api/notifications/{id}/read
// ---------------------------------------------------------------------------
function handleNotificationsMarkRead(PDO $pdo, int $id): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();
    $userId  = (int)$current['id'];

    $stmt = $pdo->prepare("SELECT id, user_id FROM notifications WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $notif = $stmt->fetch();

    if (!$notif) {
        errorResponse('Notification not found', 404);
    }
    if ((int)$notif['user_id'] !== $userId && !$current['is_admin']) {
        errorResponse('Forbidden', 403);
    }

    $pdo->prepare("UPDATE notifications SET read_at = CURRENT_TIMESTAMP WHERE id = ? AND read_at IS NULL")
        ->execute([$id]);

    jsonResponse(['success' => true]);
}

// ---------------------------------------------------------------------------
// POST /api/notifications/read-all
// ---------------------------------------------------------------------------
function handleNotificationsMarkAllRead(PDO $pdo): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();
    $userId  = (int)$current['id'];

    $pdo->prepare("UPDATE notifications SET read_at = CURRENT_TIMESTAMP WHERE user_id = ? AND read_at IS NULL")
        ->execute([$userId]);

    jsonResponse(['success' => true]);
}
