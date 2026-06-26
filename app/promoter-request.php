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
$currentPage = 'promoter-request';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Request Venue Access — Panic Booking</title>
    <link rel="stylesheet" href="/assets/fonts/fonts.css" />
    <link rel="stylesheet" href="/app/assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/includes/nav.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">Request Venue Access</h1>
                <span class="page-subtitle">Find a venue and send them a delegation request to promote shows.</span>
            </div>
            <a href="/app/promoter-venues.php" class="btn btn-sm">← My Venues</a>
        </div>

        <div class="card-form">
            <!-- Step 1: Find venue -->
            <div class="form-section">
                <h2 class="form-section-title">1. Find a Venue</h2>
                <div class="form-group">
                    <label for="venueSearch">Search by venue name</label>
                    <input type="text" id="venueSearch" placeholder="e.g. Bottom of the Hill, Slim's…" autocomplete="off">
                </div>
                <div id="venueResults"></div>
            </div>

            <!-- Step 2: Send request (hidden until venue selected) -->
            <div class="form-section" id="requestSection" style="display:none">
                <h2 class="form-section-title">2. Send Request</h2>
                <div class="alert alert-info" id="selectedVenueInfo"></div>
                <div class="form-group">
                    <label for="requestNote">Message to venue (optional)</label>
                    <textarea id="requestNote" rows="4"
                              placeholder="Tell them about your experience, past shows you've promoted, and what you'd bring to their venue…"></textarea>
                </div>
                <button class="btn btn-primary" id="sendRequestBtn">Send Access Request</button>
                <button class="btn btn-sm" id="clearSelectionBtn" style="margin-left:.5rem">← Change venue</button>
            </div>
        </div>
    </main>

    <div id="toast" class="toast"></div>
    <script src="/app/assets/js/app.js"></script>
    <script>
    const csrfToken = <?= json_encode(csrfToken()) ?>;
    let selectedVenueId = null;
    let searchTimer = null;

    document.getElementById('venueSearch').addEventListener('input', function() {
        clearTimeout(searchTimer);
        const q = this.value.trim();
        if (q.length < 2) { document.getElementById('venueResults').innerHTML = ''; return; }
        searchTimer = setTimeout(() => searchVenues(q), 300);
    });

    async function searchVenues(q) {
        const resp = await fetch(`/api/venues?q=${encodeURIComponent(q)}&limit=10`, { credentials: 'same-origin' });
        if (!resp.ok) return;
        const data = await resp.json();
        const results = document.getElementById('venueResults');
        const venues  = data.venues || [];
        if (!venues.length) { results.innerHTML = '<div class="empty-state">No venues found.</div>'; return; }
        results.innerHTML = `<div style="margin-top:.75rem;display:flex;flex-direction:column;gap:.5rem">
            ${venues.map(v => `
                <div class="card-form" style="padding:.75rem 1rem;cursor:pointer;display:flex;justify-content:space-between;align-items:center"
                     onclick="selectVenue(${v.id}, ${JSON.stringify(v.name || 'Unnamed')})">
                    <div>
                        <strong>${escHtml(v.name || 'Unnamed')}</strong>
                        ${v.neighborhood ? `<span style="color:var(--text-muted);margin-left:.5rem;font-size:.85rem">${escHtml(v.neighborhood)}</span>` : ''}
                    </div>
                    <button class="btn btn-sm">Select →</button>
                </div>
            `).join('')}
        </div>`;
    }

    function selectVenue(id, name) {
        selectedVenueId = id;
        document.getElementById('venueSearch').value = name;
        document.getElementById('venueResults').innerHTML = '';
        document.getElementById('selectedVenueInfo').textContent = `Requesting access to: ${name}`;
        document.getElementById('requestSection').style.display = '';
    }

    document.getElementById('clearSelectionBtn').addEventListener('click', () => {
        selectedVenueId = null;
        document.getElementById('requestSection').style.display = 'none';
        document.getElementById('venueSearch').value = '';
        document.getElementById('venueSearch').focus();
    });

    document.getElementById('sendRequestBtn').addEventListener('click', async () => {
        if (!selectedVenueId) { showToast('Please select a venue first', 'error'); return; }
        const note = document.getElementById('requestNote').value.trim();
        const btn  = document.getElementById('sendRequestBtn');
        btn.disabled = true;
        btn.textContent = 'Sending…';
        const resp = await fetch('/api/promoters/delegations', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            credentials: 'same-origin',
            body: JSON.stringify({ venue_user_id: selectedVenueId, note }),
        });
        const result = await resp.json();
        if (resp.ok) {
            showToast('Request sent! The venue will be notified.', 'success');
            setTimeout(() => { window.location.href = '/app/promoter-venues.php'; }, 1500);
        } else {
            showToast(result.error || 'Failed to send request', 'error');
            btn.disabled = false;
            btn.textContent = 'Send Access Request';
        }
    });
    </script>
</body>
</html>
