<?php
// Promoter handlers: profile update, venue delegations
require_once __DIR__ . '/../../lib/notifications.php';

// ---------------------------------------------------------------------------
// Profile update: PUT /api/promoters/{id}
// ---------------------------------------------------------------------------
function handlePromotersUpdate(PDO $pdo, int $id): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    if ($id <= 0) {
        errorResponse('Invalid promoter id', 422);
    }

    $targetStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND type = 'promoter' LIMIT 1");
    $targetStmt->execute([$id]);
    if (!$targetStmt->fetchColumn()) {
        errorResponse('Promoter not found', 404);
    }

    if (!$current['is_admin'] && ($current['id'] !== $id || $current['type'] !== 'promoter')) {
        errorResponse('Forbidden', 403);
    }

    $body = apiReadJsonBody();
    $allowed = [
        'name', 'company', 'bio', 'contact_email', 'contact_phone',
        'website', 'instagram', 'facebook', 'location',
        'genres', 'years_active', 'notes',
    ];
    $data = [];
    foreach ($allowed as $field) {
        if (array_key_exists($field, $body)) {
            $data[$field] = $body[$field];
        }
    }

    if (isset($data['years_active'])) {
        $data['years_active'] = max(0, (int)$data['years_active']);
    }
    if (isset($data['genres']) && !is_array($data['genres'])) {
        $data['genres'] = [];
    }
    if (isset($data['contact_email'])) {
        $data['contact_email'] = strtolower(trim((string)$data['contact_email']));
        if ($data['contact_email'] !== '' && !filter_var($data['contact_email'], FILTER_VALIDATE_EMAIL)) {
            errorResponse('contact_email is invalid', 422);
        }
    }

    $stmt = $pdo->prepare("SELECT data FROM profiles WHERE user_id = ?");
    $stmt->execute([$id]);
    $existing = json_decode($stmt->fetchColumn() ?: '{}', true) ?: [];
    $merged   = array_merge($existing, $data);

    $pdo->prepare("UPDATE profiles SET data = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ?")
        ->execute([json_encode($merged), $id]);

    jsonResponse(['success' => true, 'promoter' => array_merge(['id' => $id], $merged)]);
}

// ---------------------------------------------------------------------------
// Delegations: GET /api/promoters/delegations
// ---------------------------------------------------------------------------
function handlePromotersDelegationList(PDO $pdo): void
{
    apiRequireAuth();
    $current = apiCurrentUser();
    $actorId = (int)$current['id'];
    $type    = (string)$current['type'];

    if ($type === 'promoter') {
        // Promoter sees their own delegations
        $stmt = $pdo->prepare("
            SELECT vpd.id, vpd.venue_user_id, vpd.status, vpd.note, vpd.created_at, vpd.updated_at,
                   p.data AS venue_data
            FROM venue_promoter_delegations vpd
            JOIN profiles p ON p.user_id = vpd.venue_user_id
            WHERE vpd.promoter_user_id = ?
            ORDER BY vpd.updated_at DESC
        ");
        $stmt->execute([$actorId]);
        $rows = $stmt->fetchAll();
        $delegations = array_map(function($row) {
            $vd = json_decode($row['venue_data'], true) ?: [];
            return [
                'id'            => (int)$row['id'],
                'venue_user_id' => (int)$row['venue_user_id'],
                'venue_name'    => (string)($vd['name'] ?? ''),
                'status'        => (string)$row['status'],
                'note'          => (string)($row['note'] ?? ''),
                'created_at'    => (string)$row['created_at'],
                'updated_at'    => (string)$row['updated_at'],
            ];
        }, $rows);
        jsonResponse(['delegations' => $delegations]);

    } elseif ($type === 'venue' || $current['is_admin']) {
        // Venue sees promoters delegated to them
        $whereClause = $current['is_admin'] ? '' : 'WHERE vpd.venue_user_id = ?';
        $params      = $current['is_admin'] ? [] : [$actorId];

        $stmt = $pdo->prepare("
            SELECT vpd.id, vpd.promoter_user_id, vpd.status, vpd.note, vpd.created_at, vpd.updated_at,
                   p.data AS promoter_data
            FROM venue_promoter_delegations vpd
            JOIN profiles p ON p.user_id = vpd.promoter_user_id
            {$whereClause}
            ORDER BY vpd.updated_at DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $delegations = array_map(function($row) {
            $pd = json_decode($row['promoter_data'], true) ?: [];
            return [
                'id'               => (int)$row['id'],
                'promoter_user_id' => (int)$row['promoter_user_id'],
                'promoter_name'    => (string)($pd['name'] ?? ''),
                'promoter_company' => (string)($pd['company'] ?? ''),
                'status'           => (string)$row['status'],
                'note'             => (string)($row['note'] ?? ''),
                'created_at'       => (string)$row['created_at'],
                'updated_at'       => (string)$row['updated_at'],
            ];
        }, $rows);
        jsonResponse(['delegations' => $delegations]);

    } else {
        errorResponse('Forbidden', 403);
    }
}

// ---------------------------------------------------------------------------
// Request delegation: POST /api/promoters/delegations
// ---------------------------------------------------------------------------
function handlePromotersDelegationCreate(PDO $pdo): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    if ($current['type'] !== 'promoter') {
        errorResponse('Only promoters can request venue delegations', 403);
    }

    $body         = apiReadJsonBody();
    $venueUserId  = (int)($body['venue_user_id'] ?? 0);
    $note         = trim((string)($body['note'] ?? ''));

    if ($venueUserId <= 0) {
        errorResponse('venue_user_id is required', 422);
    }

    // Verify venue exists
    $venueStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND type = 'venue' LIMIT 1");
    $venueStmt->execute([$venueUserId]);
    if (!$venueStmt->fetchColumn()) {
        errorResponse('Venue not found', 404);
    }

    // Check for existing delegation
    $existStmt = $pdo->prepare("
        SELECT id, status FROM venue_promoter_delegations
        WHERE venue_user_id = ? AND promoter_user_id = ? LIMIT 1
    ");
    $existStmt->execute([$venueUserId, (int)$current['id']]);
    $existing = $existStmt->fetch();
    if ($existing) {
        if ($existing['status'] === 'active') {
            errorResponse('You already have an active delegation for this venue', 409);
        }
        if ($existing['status'] === 'pending') {
            errorResponse('You already have a pending delegation request for this venue', 409);
        }
        // Revoked — allow re-request by updating
        $pdo->prepare("
            UPDATE venue_promoter_delegations
            SET status = 'pending', note = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute([$note ?: null, (int)$existing['id']]);
        jsonResponse(['success' => true, 'status' => 'pending', 'id' => (int)$existing['id']], 200);
        return;
    }

    $pdo->prepare("
        INSERT INTO venue_promoter_delegations (venue_user_id, promoter_user_id, status, note)
        VALUES (?, ?, 'pending', ?)
    ")->execute([$venueUserId, (int)$current['id'], $note ?: null]);

    $newId = (int)$pdo->lastInsertId();

    // Notify the venue
    panicNotify($pdo, $venueUserId, 'delegation_requested',
        'New Promoter Request',
        'A promoter has requested access to create events at your venue.',
        ['delegation_id' => $newId, 'promoter_user_id' => (int)$current['id']]
    );

    jsonResponse(['success' => true, 'status' => 'pending', 'id' => $newId], 201);
}

// ---------------------------------------------------------------------------
// Approve delegation: POST /api/promoters/delegations/{id}/approve
// ---------------------------------------------------------------------------
function handlePromotersDelegationApprove(PDO $pdo, int $delegationId): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    $stmt = $pdo->prepare("
        SELECT * FROM venue_promoter_delegations WHERE id = ? LIMIT 1
    ");
    $stmt->execute([$delegationId]);
    $delegation = $stmt->fetch();

    if (!$delegation) {
        errorResponse('Delegation not found', 404);
    }

    // Only the venue owner or admin can approve
    if (!$current['is_admin'] && (int)$current['id'] !== (int)$delegation['venue_user_id']) {
        errorResponse('Forbidden', 403);
    }
    if ($delegation['status'] !== 'pending') {
        errorResponse("Cannot approve a delegation in '{$delegation['status']}' status", 409);
    }

    $pdo->prepare("
        UPDATE venue_promoter_delegations
        SET status = 'active', granted_by_user_id = ?, updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
    ")->execute([(int)$current['id'], $delegationId]);

    // Notify the promoter
    panicNotify($pdo, (int)$delegation['promoter_user_id'], 'delegation_approved',
        'Venue Access Granted',
        'Your request to promote shows at a venue has been approved.',
        ['delegation_id' => $delegationId, 'venue_user_id' => (int)$delegation['venue_user_id']]
    );

    jsonResponse(['success' => true, 'status' => 'active']);
}

// ---------------------------------------------------------------------------
// Revoke delegation: POST /api/promoters/delegations/{id}/revoke
// ---------------------------------------------------------------------------
function handlePromotersDelegationRevoke(PDO $pdo, int $delegationId): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    $stmt = $pdo->prepare("SELECT * FROM venue_promoter_delegations WHERE id = ? LIMIT 1");
    $stmt->execute([$delegationId]);
    $delegation = $stmt->fetch();

    if (!$delegation) {
        errorResponse('Delegation not found', 404);
    }

    // Venue owner, the promoter themselves, or admin can revoke
    $isVenueOwner   = (int)$current['id'] === (int)$delegation['venue_user_id'];
    $isPromoterSelf = (int)$current['id'] === (int)$delegation['promoter_user_id'];
    if (!$current['is_admin'] && !$isVenueOwner && !$isPromoterSelf) {
        errorResponse('Forbidden', 403);
    }
    if ($delegation['status'] === 'revoked') {
        errorResponse('Delegation already revoked', 409);
    }

    $pdo->prepare("
        UPDATE venue_promoter_delegations
        SET status = 'revoked', updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
    ")->execute([$delegationId]);

    // Notify the other party
    $notifyUserId = $isVenueOwner ? (int)$delegation['promoter_user_id'] : (int)$delegation['venue_user_id'];
    panicNotify($pdo, $notifyUserId, 'delegation_revoked',
        'Venue Access Revoked',
        'A venue delegation has been revoked.',
        ['delegation_id' => $delegationId]
    );

    jsonResponse(['success' => true, 'status' => 'revoked']);
}

// panicNotify() is defined in lib/notifications.php (required above)
