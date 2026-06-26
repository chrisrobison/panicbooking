<?php
// User handlers: getMe, updateMe, deleteMe

function handleUsersGetMe(PDO $pdo): void {
    apiRequireAuth();
    $user = apiCurrentUser();
    $authUserId = apiAuthUserId();

    $stmt = $pdo->prepare("SELECT id, email, type, created_at, marketing_consent, privacy_accepted_at, privacy_version FROM users WHERE id = ?");
    $stmt->execute([$authUserId]);
    $row = $stmt->fetch();

    if (!$row) {
        errorResponse('User not found', 404);
    }

    // Also get profile
    $stmt2 = $pdo->prepare("SELECT data FROM profiles WHERE user_id = ?");
    $stmt2->execute([$authUserId]);
    $profileData = json_decode($stmt2->fetchColumn() ?: '{}', true) ?: [];

    jsonResponse([
        'user' => [
            'id'                => (int)$row['id'],
            'email'             => $row['email'],
            'type'              => $row['type'],
            'created_at'        => $row['created_at'],
            'marketing_consent' => (bool)($row['marketing_consent'] ?? false),
            'privacy_accepted_at' => $row['privacy_accepted_at'] ?? null,
            'privacy_version'   => $row['privacy_version'] ?? null,
        ],
        'profile' => $profileData
    ]);
}

/**
 * GDPR right of access & portability (Art. 15 & 20): stream the authenticated
 * user's personal data back to them as a downloadable JSON file. Read-only.
 */
function handleUsersExportMe(PDO $pdo): void {
    apiRequireAuth();
    $authUserId    = apiAuthUserId();
    $authUserEmail = strtolower(apiAuthUserEmail());

    $export = ['exported_at' => gmdate('c'), 'account_id' => $authUserId];

    $stmt = $pdo->prepare("SELECT id, email, type, created_at, marketing_consent, privacy_accepted_at, privacy_version FROM users WHERE id = ?");
    $stmt->execute([$authUserId]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    if ($u) { unset($u['password_hash']); }
    $export['account'] = $u;

    $stmt = $pdo->prepare("SELECT type, data, created_at, updated_at FROM profiles WHERE user_id = ?");
    $stmt->execute([$authUserId]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($p) { $p['data'] = json_decode((string)$p['data'], true); }
    $export['profile'] = $p ?: null;

    $stmt = $pdo->prepare(
        "SELECT id, event_id, buyer_name, buyer_email, total_cents, currency, status, payment_provider, created_at
         FROM orders WHERE user_id = ? OR buyer_email = ? ORDER BY id"
    );
    $stmt->execute([$authUserId, $authUserEmail]);
    $export['ticket_orders'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        "SELECT id, event_id, attendee_name, attendee_email, short_code, status, checked_in_at, created_at
         FROM tickets WHERE user_id = ? ORDER BY id"
    );
    $stmt->execute([$authUserId]);
    $export['tickets'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        "SELECT id, venue_name, event_date, requester_type, requester_name, requester_email, message, status, created_at
         FROM booking_interests WHERE requester_email = ? ORDER BY id"
    );
    $stmt->execute([$authUserEmail]);
    $export['booking_interests'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        "SELECT id, entity_type, status, representative_name, contact_email, contact_phone, website, created_at
         FROM claim_requests WHERE claimant_user_id = ? ORDER BY id"
    );
    $stmt->execute([$authUserId]);
    $export['claim_requests'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $filename = 'panicbooking-data-export-' . $authUserId . '-' . gmdate('Ymd') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    http_response_code(200);
    echo json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function handleUsersUpdateMe(PDO $pdo): void {
    apiRequireAuth();
    apiRequireCsrf();
    $user = apiCurrentUser();
    $authUserId = apiAuthUserId();
    $body = apiReadJsonBody();

    $currentPassword = $body['current_password'] ?? '';
    $newEmail        = apiNormalizeEmail($body['new_email'] ?? '');
    $newPassword     = $body['new_password'] ?? '';

    if ($currentPassword === '') {
        errorResponse('current_password is required');
    }

    // Verify current password
    $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$authUserId]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($currentPassword, $row['password_hash'])) {
        errorResponse('Current password is incorrect', 403);
    }

    if ($newEmail !== '') {
        $newEmail = apiRequireEmail($newEmail, 'new_email');
        // Check not taken
        $stmt2 = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $stmt2->execute([$newEmail, $authUserId]);
        if ($stmt2->fetch()) {
            errorResponse('Email already in use', 409);
        }
        $stmt3 = $pdo->prepare("UPDATE users SET email = ? WHERE id = ?");
        $stmt3->execute([$newEmail, $authUserId]);
        $_SESSION['auth_user_email'] = $newEmail;
        if ((int)($_SESSION['active_user_id'] ?? 0) === $authUserId) {
            $_SESSION['active_user_email'] = $newEmail;
            $_SESSION['user_email'] = $newEmail;
        }
    }

    if ($newPassword !== '') {
        if (strlen($newPassword) < 8) {
            errorResponse('Password must be at least 8 characters');
        }
        $hash  = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt4 = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        $stmt4->execute([$hash, $authUserId]);
    }

    jsonResponse(['success' => true]);
}

/**
 * GDPR right to erasure (Art. 17). Removes the account and the personal data
 * attached to it. Financial/ticketing records are retained for tax and legal
 * obligations but stripped of identifying details (the buyer/attendee name and
 * email are overwritten), so the venue's books still balance without holding
 * personal data on an erased user.
 *
 * If a current_password is supplied it is verified first; the request is
 * otherwise authorised by the active session and protected against CSRF.
 */
function handleUsersDeleteMe(PDO $pdo): void {
    apiRequireAuth();
    apiRequireCsrf();
    $authUserId    = apiAuthUserId();
    $authUserEmail = strtolower(apiAuthUserEmail());
    $body          = apiReadJsonBody();

    // Optional but recommended re-authentication before an irreversible action.
    $currentPassword = (string)($body['current_password'] ?? '');
    if ($currentPassword !== '') {
        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $stmt->execute([$authUserId]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($currentPassword, $row['password_hash'])) {
            errorResponse('Current password is incorrect', 403);
        }
    }

    $erased = '[erased]';
    $pdo->beginTransaction();
    try {
        // Retain orders/tickets for legal/tax obligations, but de-identify them.
        $pdo->prepare("UPDATE orders SET buyer_name = ?, buyer_email = ?, user_id = NULL WHERE user_id = ? OR buyer_email = ?")
            ->execute([$erased, $erased, $authUserId, $authUserEmail]);
        $pdo->prepare("UPDATE tickets SET attendee_name = ?, attendee_email = ?, user_id = NULL WHERE user_id = ?")
            ->execute([$erased, $erased, $authUserId]);

        // Anonymise inquiries and claims that carry the user's contact details.
        $pdo->prepare("UPDATE booking_interests SET requester_name = ?, requester_email = ? WHERE requester_email = ?")
            ->execute([$erased, $erased, $authUserEmail]);
        $pdo->prepare("UPDATE claim_requests SET representative_name = ?, contact_email = ?, contact_phone = ? WHERE claimant_user_id = ?")
            ->execute([$erased, $erased, $erased, $authUserId]);

        // Delete the profile and the account itself.
        $pdo->prepare("DELETE FROM profiles WHERE user_id = ?")->execute([$authUserId]);

        // Best-effort cleanup of auxiliary personal records that may not exist
        // on every deployment; ignore failures so erasure still completes.
        foreach ([
            "DELETE FROM password_reset_tokens WHERE user_id = " . (int)$authUserId,
            "DELETE FROM notifications WHERE user_id = " . (int)$authUserId,
        ] as $auxSql) {
            try { $pdo->exec($auxSql); } catch (Throwable $e) { /* table/column may differ */ }
        }

        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$authUserId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        panicLog('account_erasure_failed', ['user_id' => $authUserId, 'error' => $e->getMessage()], 'error');
        errorResponse('We could not complete your erasure request. Please email tom@themab.org.', 500);
    }

    panicLog('account_erased', ['user_id' => $authUserId]);
    apiLogout();
    jsonResponse(['success' => true]);
}
