<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/csrf.php';

requireAuth();
$user = currentUser();
$currentPage = 'notifications';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications — Panic Booking</title>
    <link rel="stylesheet" href="/assets/fonts/fonts.css" />
    <link rel="stylesheet" href="/app/assets/css/style.css">
</head>
<body>
    <?php include __DIR__ . '/includes/nav.php'; ?>

    <main class="main-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">Notifications</h1>
                <span class="page-subtitle">Stay up to date on bookings, claims, and activity.</span>
            </div>
            <button class="btn btn-sm" id="markAllReadBtn">Mark all read</button>
        </div>

        <div id="notifList">
            <div class="empty-state">Loading notifications…</div>
        </div>

        <div id="notifPagination" style="margin-top:1.5rem;text-align:center;display:none">
            <button class="btn btn-sm" id="loadMoreBtn">Load more</button>
        </div>
    </main>

    <div id="toast" class="toast"></div>
    <script src="/app/assets/js/app.js"></script>
    <script>
    const csrfToken = <?= json_encode(csrfToken()) ?>;
    let offset = 0;
    const limit = 20;
    let totalLoaded = 0;
    let grandTotal = 0;

    const typeLabels = {
        claim_approved:           '✅ Claim Approved',
        claim_rejected:           '❌ Claim Rejected',
        delegation_requested:     '🏟️ Delegation Requested',
        delegation_approved:      '✅ Venue Access Granted',
        delegation_revoked:       '🔒 Venue Access Revoked',
        representation_requested: '🎤 Agent Request',
        representation_accepted:  '✅ Representation Accepted',
        representation_declined:  '❌ Representation Declined',
        booking_status_changed:   '📋 Booking Update',
        label_submission:         '📥 New Submission',
    };

    async function loadNotifications(reset = false) {
        if (reset) { offset = 0; totalLoaded = 0; }
        const resp = await fetch(`/api/notifications?offset=${offset}&limit=${limit}`, { credentials: 'same-origin' });
        if (!resp.ok) { showToast('Failed to load notifications', 'error'); return; }
        const data = await resp.json();
        grandTotal = data.total || 0;
        renderNotifications(data.notifications || [], reset);
        totalLoaded += (data.notifications || []).length;
        offset += limit;
        document.getElementById('loadMoreBtn').parentElement.style.display =
            totalLoaded < grandTotal ? '' : 'none';
        // Update bell count
        const countEl = document.getElementById('notifCount');
        if (countEl) {
            const n = data.unread_count || 0;
            countEl.textContent = n > 99 ? '99+' : String(n);
            countEl.style.display = n > 0 ? '' : 'none';
        }
    }

    function renderNotifications(notifs, reset) {
        const list = document.getElementById('notifList');
        if (reset) list.innerHTML = '';

        if (reset && notifs.length === 0) {
            list.innerHTML = '<div class="empty-state">No notifications yet.</div>';
            return;
        }

        notifs.forEach(n => {
            const div = document.createElement('div');
            div.className = 'card-form notif-item' + (n.read_at ? '' : ' notif-unread');
            div.dataset.id = n.id;
            const typeLabel = typeLabels[n.type] || ('🔔 ' + n.type);
            const timeAgo = formatTimeAgo(n.created_at);
            div.innerHTML = `
                <div class="notif-header">
                    <span class="notif-type">${escHtml(typeLabel)}</span>
                    <span class="notif-time">${escHtml(timeAgo)}</span>
                    ${!n.read_at ? `<button class="btn btn-sm notif-read-btn" data-id="${n.id}">Mark read</button>` : '<span class="badge" style="opacity:.5">Read</span>'}
                </div>
                <div class="notif-title">${escHtml(n.title)}</div>
                <div class="notif-msg">${escHtml(n.message)}</div>
            `;
            list.appendChild(div);
        });

        // Wire mark-read buttons
        list.querySelectorAll('.notif-read-btn').forEach(btn => {
            btn.addEventListener('click', async () => {
                const id = parseInt(btn.dataset.id, 10);
                await markRead(id, btn);
            });
        });
    }

    async function markRead(id, btn) {
        const resp = await fetch(`/api/notifications/${id}/read`, {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
            credentials: 'same-origin',
        });
        if (resp.ok) {
            const item = document.querySelector(`.notif-item[data-id="${id}"]`);
            if (item) {
                item.classList.remove('notif-unread');
                if (btn) { btn.replaceWith(Object.assign(document.createElement('span'), { className: 'badge', style: 'opacity:.5', textContent: 'Read' })); }
            }
            // Refresh bell count
            const countEl = document.getElementById('notifCount');
            if (countEl) {
                const n = Math.max(0, (parseInt(countEl.textContent, 10) || 0) - 1);
                countEl.textContent = n > 99 ? '99+' : String(n);
                countEl.style.display = n > 0 ? '' : 'none';
            }
        }
    }

    document.getElementById('markAllReadBtn').addEventListener('click', async () => {
        const resp = await fetch('/api/notifications/read-all', {
            method: 'POST',
            headers: { 'X-CSRF-Token': csrfToken, 'Content-Type': 'application/json' },
            credentials: 'same-origin',
        });
        if (resp.ok) {
            showToast('All notifications marked as read', 'success');
            await loadNotifications(true);
        }
    });

    document.getElementById('loadMoreBtn').addEventListener('click', () => loadNotifications());

    function formatTimeAgo(dateStr) {
        const then = new Date(dateStr.replace(' ', 'T') + 'Z');
        const secs = Math.floor((Date.now() - then.getTime()) / 1000);
        if (secs < 60)  return 'just now';
        if (secs < 3600) return Math.floor(secs / 60) + ' min ago';
        if (secs < 86400) return Math.floor(secs / 3600) + 'h ago';
        return Math.floor(secs / 86400) + 'd ago';
    }

    loadNotifications(true);
    </script>
    <style>
    .notif-item { margin-bottom: .75rem; padding: 1rem 1.25rem; }
    .notif-unread { border-left: 3px solid var(--accent); }
    .notif-header { display: flex; align-items: center; gap: .75rem; margin-bottom: .4rem; flex-wrap: wrap; }
    .notif-type { font-size: .8rem; color: var(--text-muted); }
    .notif-time { font-size: .75rem; color: var(--text-dim); margin-left: auto; }
    .notif-title { font-weight: 600; font-size: .95rem; margin-bottom: .2rem; }
    .notif-msg { font-size: .875rem; color: var(--text-muted); }
    </style>
</body>
</html>
