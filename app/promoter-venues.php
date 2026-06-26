<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/csrf.php';

requireAuth();
$user = currentUser();
if ($user['type'] !== 'promoter' && !isAdmin()) {
    header('Location: /app/dashboard.php');
    exit;
}
$currentPage = 'promoter-venues';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Venues — Panic Booking</title>
    <link rel="stylesheet" href="/assets/fonts/fonts.css" />
    <link rel="stylesheet" href="/app/assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/includes/nav.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">My Venues</h1>
                <span class="page-subtitle">Venues where you have access to create and promote events.</span>
            </div>
            <a href="/app/promoter-request.php" class="btn btn-primary">+ Request Venue Access</a>
        </div>

        <!-- Active delegations -->
        <section class="card-form" style="margin-bottom:1.5rem">
            <h2 class="form-section-title">Active Access</h2>
            <div id="activeVenues"><div class="empty-state">Loading…</div></div>
        </section>

        <!-- Pending requests -->
        <section class="card-form">
            <h2 class="form-section-title">Pending Requests</h2>
            <div id="pendingVenues"><div class="empty-state">Loading…</div></div>
        </section>
    </main>

    <div id="toast" class="toast"></div>
    <script src="/app/assets/js/app.js"></script>
    <script>
    const csrfToken = <?= json_encode(csrfToken()) ?>;

    async function loadDelegations() {
        const resp = await fetch('/api/promoters/delegations', { credentials: 'same-origin' });
        if (!resp.ok) { showToast('Failed to load venues', 'error'); return; }
        const data = await resp.json();
        const active  = (data.delegations || []).filter(d => d.status === 'active');
        const pending = (data.delegations || []).filter(d => d.status === 'pending');
        const revoked = (data.delegations || []).filter(d => d.status === 'revoked');

        renderDelegations('activeVenues',  active,  'No active venue access yet.');
        renderDelegations('pendingVenues', pending.concat(revoked), 'No pending requests.');
    }

    function renderDelegations(containerId, delegations, emptyMsg) {
        const el = document.getElementById(containerId);
        if (!delegations.length) { el.innerHTML = `<div class="empty-state">${emptyMsg}</div>`; return; }
        el.innerHTML = `
            <table class="admin-table">
                <thead><tr>
                    <th>Venue</th><th>Status</th><th>Requested</th><th>Actions</th>
                </tr></thead>
                <tbody>${delegations.map(d => `
                    <tr>
                        <td><strong>${escHtml(d.venue_name || 'Unnamed Venue')}</strong></td>
                        <td><span class="badge">${escHtml(d.status)}</span></td>
                        <td>${escHtml(d.created_at ? d.created_at.slice(0,10) : '—')}</td>
                        <td>
                            ${d.status === 'active' ? `<a href="/app/events.php" class="btn btn-primary btn-sm">Create Event</a>` : ''}
                            ${d.status !== 'revoked' ? `<button class="btn btn-sm btn-danger" onclick="revoke(${d.id})">Withdraw</button>` : ''}
                        </td>
                    </tr>
                `).join('')}</tbody>
            </table>
        `;
    }

    async function revoke(id) {
        if (!confirm('Withdraw this venue access request?')) return;
        const resp = await fetch(`/api/promoters/delegations/${id}/revoke`, {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
            credentials: 'same-origin',
        });
        if (resp.ok) { showToast('Request withdrawn', 'success'); loadDelegations(); }
        else { showToast('Failed to withdraw', 'error'); }
    }

    loadDelegations();
    </script>
</body>
</html>
