<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/csrf.php';

requireAuth();
$user = currentUser();
if ($user['type'] !== 'agent' && !isAdmin()) {
    header('Location: /app/dashboard.php');
    exit;
}
$currentPage = 'agent-roster';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Roster — Panic Booking</title>
    <link rel="stylesheet" href="/assets/fonts/fonts.css" />
    <link rel="stylesheet" href="/app/assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/includes/nav.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">My Roster</h1>
                <span class="page-subtitle">Bands you represent as a booking agent.</span>
            </div>
        </div>

        <!-- Add to roster -->
        <section class="card-form" style="margin-bottom:1.5rem">
            <h2 class="form-section-title">Add a Band to Your Roster</h2>
            <div class="form-group">
                <label for="bandSearch">Search by band name</label>
                <input type="text" id="bandSearch" placeholder="e.g. The Melvins, Sleater-Kinney…" autocomplete="off">
            </div>
            <div id="bandResults"></div>

            <div id="requestForm" style="display:none;margin-top:1rem">
                <div class="alert alert-info" id="selectedBandInfo"></div>
                <div class="form-group" style="margin-top:.75rem">
                    <label for="requestNote">Message to the band (optional)</label>
                    <textarea id="requestNote" rows="3"
                              placeholder="Introduce yourself and explain what you can do for them…"></textarea>
                </div>
                <button class="btn btn-primary" id="sendRequestBtn">Send Representation Request</button>
                <button class="btn btn-sm" id="clearBandBtn" style="margin-left:.5rem">← Change band</button>
            </div>
        </section>

        <!-- Current roster -->
        <section class="card-form">
            <h2 class="form-section-title">Current Roster</h2>
            <div id="rosterList"><div class="empty-state">Loading…</div></div>
        </section>
    </main>

    <div id="toast" class="toast"></div>
    <script src="/app/assets/js/app.js"></script>
    <script>
    const csrfToken = <?= json_encode(csrfToken()) ?>;
    let selectedBandProfileId = null;
    let searchTimer = null;

    // --- Band search ---
    document.getElementById('bandSearch').addEventListener('input', function() {
        clearTimeout(searchTimer);
        const q = this.value.trim();
        if (q.length < 2) { document.getElementById('bandResults').innerHTML = ''; return; }
        searchTimer = setTimeout(() => searchBands(q), 300);
    });

    async function searchBands(q) {
        const resp = await fetch(`/api/bands?q=${encodeURIComponent(q)}&limit=10`, { credentials: 'same-origin' });
        if (!resp.ok) return;
        const data = await resp.json();
        const results = document.getElementById('bandResults');
        const bands = data.bands || [];
        if (!bands.length) { results.innerHTML = '<div class="empty-state">No bands found.</div>'; return; }
        results.innerHTML = `<div style="margin-top:.75rem;display:flex;flex-direction:column;gap:.5rem">
            ${bands.map(b => `
                <div class="card-form" style="padding:.75rem 1rem;cursor:pointer;display:flex;justify-content:space-between;align-items:center"
                     onclick="selectBand(${b.id}, ${JSON.stringify(b.name || 'Unnamed Band')})">
                    <div>
                        <strong>${escHtml(b.name || 'Unnamed Band')}</strong>
                        ${b.genres && b.genres.length ? `<span style="color:var(--text-muted);margin-left:.5rem;font-size:.85rem">${escHtml(b.genres.slice(0,3).join(', '))}</span>` : ''}
                    </div>
                    <button class="btn btn-sm">Request →</button>
                </div>
            `).join('')}
        </div>`;
    }

    function selectBand(profileId, name) {
        selectedBandProfileId = profileId;
        document.getElementById('bandSearch').value = name;
        document.getElementById('bandResults').innerHTML = '';
        document.getElementById('selectedBandInfo').textContent = `Requesting to represent: ${name}`;
        document.getElementById('requestForm').style.display = '';
    }

    document.getElementById('clearBandBtn').addEventListener('click', () => {
        selectedBandProfileId = null;
        document.getElementById('requestForm').style.display = 'none';
        document.getElementById('bandSearch').value = '';
        document.getElementById('bandSearch').focus();
    });

    document.getElementById('sendRequestBtn').addEventListener('click', async () => {
        if (!selectedBandProfileId) { showToast('Please select a band first', 'error'); return; }
        const note = document.getElementById('requestNote').value.trim();
        const btn  = document.getElementById('sendRequestBtn');
        btn.disabled = true; btn.textContent = 'Sending…';
        const resp = await fetch('/api/agents/roster', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            credentials: 'same-origin',
            body: JSON.stringify({ band_profile_id: selectedBandProfileId, note }),
        });
        const result = await resp.json();
        if (resp.ok) {
            showToast('Request sent! The band will be notified.', 'success');
            document.getElementById('requestForm').style.display = 'none';
            document.getElementById('bandSearch').value = '';
            selectedBandProfileId = null;
            loadRoster();
        } else {
            showToast(result.error || 'Failed to send request', 'error');
            btn.disabled = false; btn.textContent = 'Send Representation Request';
        }
    });

    // --- Roster list ---
    async function loadRoster() {
        const resp = await fetch('/api/agents/roster', { credentials: 'same-origin' });
        if (!resp.ok) { showToast('Failed to load roster', 'error'); return; }
        const data = await resp.json();
        renderRoster(data.roster || []);
    }

    function renderRoster(roster) {
        const el = document.getElementById('rosterList');
        if (!roster.length) { el.innerHTML = '<div class="empty-state">No bands on your roster yet. Send some representation requests above.</div>'; return; }

        const statusColor = { active: 'var(--accent)', pending: '#f4a261', inactive: 'var(--text-dim)' };

        el.innerHTML = `<table class="admin-table">
            <thead><tr><th>Band</th><th>Status</th><th>Requested</th><th>Actions</th></tr></thead>
            <tbody>${roster.map(r => `
                <tr>
                    <td><strong>${escHtml(r.band_name || 'Unnamed')}</strong><br>
                        <span style="font-size:.8rem;color:var(--text-muted)">${escHtml(r.band_email)}</span></td>
                    <td><span class="badge" style="background:${statusColor[r.status] || 'var(--text-dim)'}">${escHtml(r.status)}</span></td>
                    <td>${escHtml(r.created_at ? r.created_at.slice(0,10) : '—')}</td>
                    <td>
                        ${r.status !== 'inactive' ? `<button class="btn btn-sm btn-danger" onclick="removeRep(${r.id})">Remove</button>` : ''}
                    </td>
                </tr>
            `).join('')}</tbody>
        </table>`;
    }

    async function removeRep(id) {
        if (!confirm('Remove this band from your roster?')) return;
        const resp = await fetch(`/api/agents/roster/${id}/remove`, {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
            credentials: 'same-origin',
        });
        if (resp.ok) { showToast('Removed from roster', 'success'); loadRoster(); }
        else { showToast('Failed to remove', 'error'); }
    }

    loadRoster();
    </script>
</body>
</html>
