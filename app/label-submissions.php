<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/csrf.php';

requireAuth();
$user = currentUser();
if ($user['type'] !== 'recording_label' && !isAdmin()) {
    header('Location: /app/dashboard.php');
    exit;
}
$currentPage = 'label-submissions';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Submission Inbox — Panic Booking</title>
    <link rel="stylesheet" href="/assets/fonts/fonts.css" />
    <link rel="stylesheet" href="/app/assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/includes/nav.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">Submission Inbox</h1>
                <span class="page-subtitle">Band submissions to your label.</span>
            </div>
        </div>

        <!-- Filter bar -->
        <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1.25rem">
            <button class="btn btn-sm status-filter active" data-status="">All</button>
            <button class="btn btn-sm status-filter" data-status="new">New</button>
            <button class="btn btn-sm status-filter" data-status="reviewed">Reviewed</button>
            <button class="btn btn-sm status-filter" data-status="interested">Interested</button>
            <button class="btn btn-sm status-filter" data-status="passed">Passed</button>
        </div>

        <div id="submissionList"><div class="empty-state">Loading…</div></div>
        <div id="loadMoreWrap" style="text-align:center;margin-top:1.5rem;display:none">
            <button class="btn btn-sm" id="loadMoreBtn">Load more</button>
        </div>

        <!-- Detail modal -->
        <div id="subModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:1000;align-items:center;justify-content:center">
            <div style="background:var(--bg-card);border-radius:12px;padding:2rem;max-width:560px;width:95%;max-height:90vh;overflow-y:auto;position:relative">
                <button onclick="closeModal()" style="position:absolute;top:1rem;right:1rem;background:none;border:none;color:var(--text-muted);font-size:1.4rem;cursor:pointer">✕</button>
                <div id="subModalContent"></div>
            </div>
        </div>
    </main>

    <div id="toast" class="toast"></div>
    <script src="/app/assets/js/app.js"></script>
    <script>
    const csrfToken = <?= json_encode(csrfToken()) ?>;
    let currentStatus = '';
    let offset = 0;
    const limit = 20;
    let totalLoaded = 0;
    let grandTotal = 0;

    // Status filter
    document.querySelectorAll('.status-filter').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('.status-filter').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            currentStatus = this.dataset.status;
            loadSubmissions(true);
        });
    });

    async function loadSubmissions(reset = false) {
        if (reset) { offset = 0; totalLoaded = 0; }
        const url = `/api/labels/submissions?offset=${offset}&limit=${limit}` + (currentStatus ? `&status=${currentStatus}` : '');
        const resp = await fetch(url, { credentials: 'same-origin' });
        if (!resp.ok) { showToast('Failed to load submissions', 'error'); return; }
        const data = await resp.json();
        grandTotal = data.total || 0;
        renderSubmissions(data.submissions || [], reset);
        totalLoaded += (data.submissions || []).length;
        offset += limit;
        document.getElementById('loadMoreWrap').style.display = totalLoaded < grandTotal ? '' : 'none';
    }

    function renderSubmissions(subs, reset) {
        const list = document.getElementById('submissionList');
        if (reset) list.innerHTML = '';
        if (reset && !subs.length) { list.innerHTML = '<div class="empty-state">No submissions yet.</div>'; return; }

        const statusColors = { new: '#e63946', reviewed: '#f4a261', interested: '#2ecc71', passed: '#888899' };

        subs.forEach(s => {
            const div = document.createElement('div');
            div.className = 'card-form';
            div.style.cssText = 'margin-bottom:.75rem;padding:1rem 1.25rem;cursor:pointer';
            div.innerHTML = `
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:.5rem">
                    <div>
                        <strong style="font-size:1rem">${escHtml(s.band_name)}</strong>
                        <span style="color:var(--text-muted);font-size:.85rem;margin-left:.5rem">${escHtml(s.contact_email)}</span>
                    </div>
                    <span class="badge" style="background:${statusColors[s.status] || 'var(--text-dim)'};flex-shrink:0">${escHtml(s.status)}</span>
                </div>
                <div style="color:var(--text-muted);font-size:.85rem;margin-top:.4rem">${escHtml(s.message.slice(0, 120))}${s.message.length > 120 ? '…' : ''}</div>
                <div style="color:var(--text-dim);font-size:.75rem;margin-top:.4rem">${escHtml(s.created_at.slice(0,10))}</div>
            `;
            div.addEventListener('click', () => openModal(s));
            list.appendChild(div);
        });
    }

    function openModal(s) {
        const statusOptions = ['new','reviewed','interested','passed'];
        const links = s.links || {};
        const linkHtml = Object.entries(links).filter(([,v]) => v).map(([k,v]) =>
            `<a href="${escHtml(v)}" target="_blank" rel="noopener" style="color:var(--accent)">${escHtml(k)}</a>`
        ).join(' · ') || '—';

        document.getElementById('subModalContent').innerHTML = `
            <h2 style="margin:0 0 .5rem;font-family:var(--font-head)">${escHtml(s.band_name)}</h2>
            <div style="color:var(--text-muted);font-size:.85rem;margin-bottom:1rem">${escHtml(s.contact_email)} · Submitted ${escHtml(s.created_at.slice(0,10))}</div>
            <div style="margin-bottom:1rem"><strong>Links:</strong> ${linkHtml}</div>
            <div style="background:var(--bg);border-radius:8px;padding:1rem;margin-bottom:1.25rem;white-space:pre-wrap;font-size:.9rem">${escHtml(s.message)}</div>
            <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;margin-bottom:1rem">
                <strong>Status:</strong>
                ${statusOptions.map(st => `
                    <button class="btn btn-sm${s.status === st ? ' btn-primary' : ''}" onclick="updateStatus(${s.id}, '${st}', this)">${escHtml(st)}</button>
                `).join('')}
            </div>
            <div class="form-group">
                <label>Internal Notes</label>
                <textarea id="notesField" rows="3" style="width:100%">${escHtml(s.label_notes || '')}</textarea>
            </div>
            <button class="btn btn-primary" onclick="saveNotes(${s.id})">Save Notes</button>
        `;
        document.getElementById('subModal').style.display = 'flex';
    }

    function closeModal() {
        document.getElementById('subModal').style.display = 'none';
        loadSubmissions(true);
    }

    async function updateStatus(id, status, btn) {
        const resp = await fetch(`/api/labels/submissions/${id}`, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            credentials: 'same-origin',
            body: JSON.stringify({ status }),
        });
        if (resp.ok) {
            showToast('Status updated', 'success');
            btn.parentElement.querySelectorAll('.btn').forEach(b => b.classList.remove('btn-primary'));
            btn.classList.add('btn-primary');
        } else { showToast('Failed to update status', 'error'); }
    }

    async function saveNotes(id) {
        const notes = document.getElementById('notesField').value;
        const resp = await fetch(`/api/labels/submissions/${id}`, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            credentials: 'same-origin',
            body: JSON.stringify({ label_notes: notes }),
        });
        if (resp.ok) { showToast('Notes saved', 'success'); }
        else { showToast('Failed to save notes', 'error'); }
    }

    document.getElementById('loadMoreBtn').addEventListener('click', () => loadSubmissions());
    document.getElementById('subModal').addEventListener('click', function(e) {
        if (e.target === this) closeModal();
    });

    loadSubmissions(true);
    </script>
</body>
</html>
