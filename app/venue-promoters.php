<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/csrf.php';

requireAuth();
$user = currentUser();
if ($user['type'] !== 'venue' && !isAdmin()) {
    header('Location: /app/dashboard.php');
    exit;
}
$currentPage = 'venue-promoters';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Promoter Access — Panic Booking</title>
    <link rel="stylesheet" href="/assets/fonts/fonts.css" />
    <link rel="stylesheet" href="/app/assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/includes/nav.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">Promoter Access</h1>
                <span class="page-subtitle">Manage which promoters can create events at your venue.</span>
            </div>
        </div>

        <!-- Pending requests -->
        <section class="card-form" style="margin-bottom:1.5rem">
            <h2 class="form-section-title">🔔 Pending Requests</h2>
            <div id="pendingList"><div class="empty-state">Loading…</div></div>
        </section>

        <!-- Active promoters -->
        <section class="card-form" style="margin-bottom:1.5rem">
            <h2 class="form-section-title">✅ Active Promoters</h2>
            <div id="activeList"><div class="empty-state">Loading…</div></div>
        </section>

        <!-- Revoked -->
        <section class="card-form">
            <h2 class="form-section-title" style="color:var(--text-dim)">Revoked Access</h2>
            <div id="revokedList"><div class="empty-state">Loading…</div></div>
        </section>
    </main>

    <div id="toast" class="toast"></div>
    <script src="/app/assets/js/app.js"></script>
    <script>
    const csrfToken = <?= json_encode(csrfToken()) ?>;

    async function loadDelegations() {
        const resp = await fetch('/api/promoters/delegations', { credentials: 'same-origin' });
        if (!resp.ok) { showToast('Failed to load', 'error'); return; }
        const data = await resp.json();
        const all     = data.delegations || [];
        const pending = all.filter(d => d.status === 'pending');
        const active  = all.filter(d => d.status === 'active');
        const revoked = all.filter(d => d.status === 'revoked');
        renderList('pendingList', pending, 'No pending requests.', true);
        renderList('activeList',  active,  'No active promoters.',  false);
        renderList('revokedList', revoked, 'None.',                 false);
    }

    function renderList(containerId, delegations, emptyMsg, isPending) {
        const el = document.getElementById(containerId);
        if (!delegations.length) { el.innerHTML = `<div class="empty-state">${emptyMsg}</div>`; return; }
        el.innerHTML = `<table class="admin-table">
            <thead><tr>
                <th>Promoter</th><th>Company</th><th>Date</th><th>Note</th><th>Actions</th>
            </tr></thead>
            <tbody>${delegations.map(d => `
                <tr>
                    <td><strong>${escHtml(d.promoter_name || 'Unnamed')}</strong></td>
                    <td>${escHtml(d.promoter_company || '—')}</td>
                    <td>${escHtml(d.created_at ? d.created_at.slice(0,10) : '—')}</td>
                    <td style="font-size:.8rem;color:var(--text-muted)">${escHtml(d.note || '—')}</td>
                    <td>
                        ${isPending ? `<button class="btn btn-primary btn-sm" onclick="approve(${d.id})">Approve</button>` : ''}
                        ${d.status !== 'revoked' ? `<button class="btn btn-sm btn-danger" onclick="revoke(${d.id})">Revoke</button>` : ''}
                    </td>
                </tr>
            `).join('')}</tbody>
        </table>`;
    }

    async function approve(id) {
        const resp = await fetch(`/api/promoters/delegations/${id}/approve`, {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
            credentials: 'same-origin',
        });
        if (resp.ok) { showToast('Promoter approved!', 'success'); loadDelegations(); }
        else { const e = await resp.json(); showToast(e.error || 'Failed', 'error'); }
    }

    async function revoke(id) {
        if (!confirm('Revoke this promoter\'s access?')) return;
        const resp = await fetch(`/api/promoters/delegations/${id}/revoke`, {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
            credentials: 'same-origin',
        });
        if (resp.ok) { showToast('Access revoked', 'success'); loadDelegations(); }
        else { const e = await resp.json(); showToast(e.error || 'Failed', 'error'); }
    }

    loadDelegations();
    </script>
</body>
</html>
