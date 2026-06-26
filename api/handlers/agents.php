<?php
// Agent handlers: profile update, artist representation roster
require_once __DIR__ . '/../../lib/notifications.php';

// ---------------------------------------------------------------------------
// Profile update: PUT /api/agents/{id}
// ---------------------------------------------------------------------------
function handleAgentsUpdate(PDO $pdo, int $id): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    if ($id <= 0) {
        errorResponse('Invalid agent id', 422);
    }

    $targetStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND type = 'agent' LIMIT 1");
    $targetStmt->execute([$id]);
    if (!$targetStmt->fetchColumn()) {
        errorResponse('Agent not found', 404);
    }

    if (!$current['is_admin'] && ($current['id'] !== $id || $current['type'] !== 'agent')) {
        errorResponse('Forbidden', 403);
    }

    $body    = apiReadJsonBody();
    $allowed = [
        'name', 'agency_name', 'bio', 'contact_email', 'contact_phone',
        'website', 'instagram', 'location', 'represented_genres', 'notes',
    ];
    $data = [];
    foreach ($allowed as $field) {
        if (array_key_exists($field, $body)) {
            $data[$field] = $body[$field];
        }
    }

    if (isset($data['represented_genres']) && !is_array($data['represented_genres'])) {
        $data['represented_genres'] = [];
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

    jsonResponse(['success' => true, 'agent' => array_merge(['id' => $id], $merged)]);
}

// ---------------------------------------------------------------------------
// Roster list: GET /api/agents/roster
// ---------------------------------------------------------------------------
function handleAgentsRosterList(PDO $pdo): void
{
    apiRequireAuth();
    $current = apiCurrentUser();
    $actorId = (int)$current['id'];
    $type    = (string)$current['type'];

    if ($type === 'agent') {
        // Agent sees all their representations
        $stmt = $pdo->prepare("
            SELECT ar.id, ar.band_profile_id, ar.status, ar.note, ar.created_at, ar.updated_at,
                   p.data AS band_data, u.email AS band_email
            FROM artist_representations ar
            JOIN profiles p ON p.id = ar.band_profile_id
            JOIN users u ON u.id = p.user_id
            WHERE ar.agent_user_id = ?
            ORDER BY ar.updated_at DESC
        ");
        $stmt->execute([$actorId]);

    } elseif ($type === 'band') {
        // Band sees who represents them
        $bandProfile = $pdo->prepare("SELECT id FROM profiles WHERE user_id = ? LIMIT 1");
        $bandProfile->execute([$actorId]);
        $bandProfileId = (int)$bandProfile->fetchColumn();
        if (!$bandProfileId) {
            jsonResponse(['roster' => []]);
            return;
        }
        $stmt = $pdo->prepare("
            SELECT ar.id, ar.agent_user_id, ar.status, ar.note, ar.created_at, ar.updated_at,
                   p.data AS agent_data, u.email AS agent_email
            FROM artist_representations ar
            JOIN profiles p ON p.user_id = ar.agent_user_id
            JOIN users u ON u.id = ar.agent_user_id
            WHERE ar.band_profile_id = ?
            ORDER BY ar.updated_at DESC
        ");
        $stmt->execute([$bandProfileId]);

        $rows = $stmt->fetchAll();
        $roster = array_map(function($row) {
            $ad = json_decode($row['agent_data'], true) ?: [];
            return [
                'id'            => (int)$row['id'],
                'agent_user_id' => (int)$row['agent_user_id'],
                'agent_name'    => (string)($ad['name'] ?? ''),
                'agency_name'   => (string)($ad['agency_name'] ?? ''),
                'agent_email'   => (string)$row['agent_email'],
                'status'        => (string)$row['status'],
                'note'          => (string)($row['note'] ?? ''),
                'created_at'    => (string)$row['created_at'],
                'updated_at'    => (string)$row['updated_at'],
            ];
        }, $rows);
        jsonResponse(['roster' => $roster]);
        return;

    } else {
        errorResponse('Forbidden', 403);
        return;
    }

    $rows = $stmt->fetchAll();
    $roster = array_map(function($row) {
        $bd = json_decode($row['band_data'], true) ?: [];
        return [
            'id'              => (int)$row['id'],
            'band_profile_id' => (int)$row['band_profile_id'],
            'band_name'       => (string)($bd['name'] ?? ''),
            'band_email'      => (string)$row['band_email'],
            'status'          => (string)$row['status'],
            'note'            => (string)($row['note'] ?? ''),
            'created_at'      => (string)$row['created_at'],
            'updated_at'      => (string)$row['updated_at'],
        ];
    }, $rows);

    jsonResponse(['roster' => $roster]);
}

// ---------------------------------------------------------------------------
// Send representation request: POST /api/agents/roster
// ---------------------------------------------------------------------------
function handleAgentsRosterRequest(PDO $pdo): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    if ($current['type'] !== 'agent') {
        errorResponse('Only agents can send representation requests', 403);
    }

    $body          = apiReadJsonBody();
    $bandProfileId = (int)($body['band_profile_id'] ?? 0);
    $note          = trim((string)($body['note'] ?? ''));

    if ($bandProfileId <= 0) {
        errorResponse('band_profile_id is required', 422);
    }

    // Verify the band profile exists
    $profileStmt = $pdo->prepare("SELECT p.id, u.id AS user_id FROM profiles p JOIN users u ON u.id = p.user_id WHERE p.id = ? AND u.type = 'band' LIMIT 1");
    $profileStmt->execute([$bandProfileId]);
    $profileRow = $profileStmt->fetch();
    if (!$profileRow) {
        errorResponse('Band profile not found', 404);
    }

    // Check for existing
    $existStmt = $pdo->prepare("
        SELECT id, status FROM artist_representations
        WHERE agent_user_id = ? AND band_profile_id = ? LIMIT 1
    ");
    $existStmt->execute([(int)$current['id'], $bandProfileId]);
    $existing = $existStmt->fetch();

    if ($existing) {
        if (in_array($existing['status'], ['pending', 'active'], true)) {
            errorResponse("A representation request already exists with status '{$existing['status']}'", 409);
        }
        // Inactive — allow re-request
        $pdo->prepare("
            UPDATE artist_representations
            SET status = 'pending', note = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute([$note ?: null, (int)$existing['id']]);
        jsonResponse(['success' => true, 'status' => 'pending', 'id' => (int)$existing['id']]);
        return;
    }

    $pdo->prepare("
        INSERT INTO artist_representations (agent_user_id, band_profile_id, status, note)
        VALUES (?, ?, 'pending', ?)
    ")->execute([(int)$current['id'], $bandProfileId, $note ?: null]);

    $newId      = (int)$pdo->lastInsertId();
    $bandUserId = (int)$profileRow['user_id'];

    // Notify the band
    panicNotify($pdo, $bandUserId, 'representation_requested',
        'New Agent Request',
        'A booking agent has requested to represent you.',
        ['representation_id' => $newId, 'agent_user_id' => (int)$current['id']]
    );

    jsonResponse(['success' => true, 'status' => 'pending', 'id' => $newId], 201);
}

// ---------------------------------------------------------------------------
// Accept: POST /api/agents/roster/{id}/accept  (band action)
// ---------------------------------------------------------------------------
function handleAgentsRosterAccept(PDO $pdo, int $repId): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    $stmt = $pdo->prepare("SELECT ar.*, p.user_id AS band_user_id FROM artist_representations ar JOIN profiles p ON p.id = ar.band_profile_id WHERE ar.id = ? LIMIT 1");
    $stmt->execute([$repId]);
    $rep = $stmt->fetch();

    if (!$rep) {
        errorResponse('Representation not found', 404);
    }
    if (!$current['is_admin'] && (int)$current['id'] !== (int)$rep['band_user_id']) {
        errorResponse('Forbidden — only the band can accept representation', 403);
    }
    if ($rep['status'] !== 'pending') {
        errorResponse("Cannot accept a request in '{$rep['status']}' status", 409);
    }

    $pdo->prepare("UPDATE artist_representations SET status = 'active', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
        ->execute([$repId]);

    panicNotify($pdo, (int)$rep['agent_user_id'], 'representation_accepted',
        'Representation Accepted',
        'A band has accepted your request to represent them.',
        ['representation_id' => $repId, 'band_profile_id' => (int)$rep['band_profile_id']]
    );

    jsonResponse(['success' => true, 'status' => 'active']);
}

// ---------------------------------------------------------------------------
// Decline: POST /api/agents/roster/{id}/decline  (band action)
// ---------------------------------------------------------------------------
function handleAgentsRosterDecline(PDO $pdo, int $repId): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    $stmt = $pdo->prepare("SELECT ar.*, p.user_id AS band_user_id FROM artist_representations ar JOIN profiles p ON p.id = ar.band_profile_id WHERE ar.id = ? LIMIT 1");
    $stmt->execute([$repId]);
    $rep = $stmt->fetch();

    if (!$rep) {
        errorResponse('Representation not found', 404);
    }
    if (!$current['is_admin'] && (int)$current['id'] !== (int)$rep['band_user_id']) {
        errorResponse('Forbidden — only the band can decline representation', 403);
    }
    if ($rep['status'] !== 'pending') {
        errorResponse("Cannot decline a request in '{$rep['status']}' status", 409);
    }

    $pdo->prepare("UPDATE artist_representations SET status = 'inactive', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
        ->execute([$repId]);

    panicNotify($pdo, (int)$rep['agent_user_id'], 'representation_declined',
        'Representation Declined',
        'A band has declined your representation request.',
        ['representation_id' => $repId]
    );

    jsonResponse(['success' => true, 'status' => 'inactive']);
}

// ---------------------------------------------------------------------------
// Remove: POST /api/agents/roster/{id}/remove  (agent action)
// ---------------------------------------------------------------------------
function handleAgentsRosterRemove(PDO $pdo, int $repId): void
{
    apiRequireAuth();
    apiRequireCsrf();
    $current = apiCurrentUser();

    $stmt = $pdo->prepare("SELECT ar.*, p.user_id AS band_user_id FROM artist_representations ar JOIN profiles p ON p.id = ar.band_profile_id WHERE ar.id = ? LIMIT 1");
    $stmt->execute([$repId]);
    $rep = $stmt->fetch();

    if (!$rep) {
        errorResponse('Representation not found', 404);
    }
    if (!$current['is_admin'] && (int)$current['id'] !== (int)$rep['agent_user_id']) {
        errorResponse('Forbidden — only the agent can remove from roster', 403);
    }

    $pdo->prepare("UPDATE artist_representations SET status = 'inactive', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
        ->execute([$repId]);

    jsonResponse(['success' => true, 'status' => 'inactive']);
}
