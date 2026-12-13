<?php
/**
 * Capstone Nexus - Shared UI Footer and Client-side Polling Scripts
 *
 * The mobile bottom navigation dock is rendered by header.php (single source of truth,
 * built from the same role map as the sidebar), so it is intentionally NOT repeated here.
 */

declare(strict_types=1);

use CapstoneNexus\Utils\Functions;

$baseUrl = Functions::baseUrl();
$csrfToken = $csrfToken ?? '';
?>
<?php if (!empty($user)): ?>
        </main> <!-- content-area end -->

        <footer class="app-footer">
            <div class="app-footer-left">
                <span class="app-footer-brand">Capstone Nexus</span>
                <span class="app-footer-copy">&copy; <?= date('Y') ?> University Project Supervision &amp; Evaluation Platform</span>
            </div>
            <div class="app-footer-right">Institutional Capstone Portal &bull; v2.0</div>
        </footer>
    </div> <!-- main-wrapper end -->
</div> <!-- app-container end -->
<?php endif; ?>

<style>
    .app-footer {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px 20px;
        padding: 20px 32px;
        border-top: 1px solid var(--border-color);
        background: rgba(255, 255, 255, 0.6);
        font-size: 0.8rem;
        color: var(--text-muted);
    }
    .app-footer-left { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; min-width: 0; }
    .app-footer-brand { font-family: var(--font-brand); font-size: 0.95rem; color: var(--text-heading); letter-spacing: 0.02em; }
    .app-footer-right { font-weight: 600; color: var(--text-sub); }

    @media (max-width: 900px) {
        .app-footer {
            flex-direction: column;
            align-items: flex-start;
            padding: 16px 14px;
            padding-left: max(14px, env(safe-area-inset-left, 0px));
            padding-right: max(14px, env(safe-area-inset-right, 0px));
            font-size: 0.76rem;
            line-height: 1.5;
        }
        .app-footer-left { flex-direction: column; gap: 2px; }
    }
</style>

<!-- Toast Notification Container (positioned by header.php styles) -->
<div id="toastContainer" aria-live="polite" aria-atomic="false"></div>

<!-- Global AJAX Polling & Notification Client Script -->
<script>
document.addEventListener('DOMContentLoaded', function () {
    var notifBell = document.getElementById('notifBell');
    var notifBadge = document.getElementById('notifBadge');
    var notifDrawer = document.getElementById('notificationDrawer');
    var drawerList = document.getElementById('drawerList');
    var markAllReadBtn = document.getElementById('markAllReadBtn');
    var baseUrl = <?= json_encode((string)$baseUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var csrfToken = <?= json_encode((string)$csrfToken, JSON_HEX_TAG | JSON_HEX_AMP) ?>;

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = (text === null || text === undefined) ? '' : String(text);
        return div.innerHTML;
    }

    /* ---------- Themed toast component ---------- */
    window.showToast = function (message, type, title) {
        type = type || 'info';
        var container = document.getElementById('toastContainer');
        if (!container) { return; }

        var defaultTitles = {
            success: 'Action Successful',
            danger: 'Security / Error Alert',
            warning: 'System Warning',
            info: 'Notice'
        };
        var icons = {
            success: '<svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>',
            danger: '<svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>',
            warning: '<svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>',
            info: '<svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
        };
        var toastTitle = title || defaultTitles[type] || 'Notification';

        var toast = document.createElement('div');
        toast.className = 'nexus-toast toast-' + type;
        toast.setAttribute('role', type === 'danger' ? 'alert' : 'status');
        toast.innerHTML =
            '<div class="toast-icon">' + (icons[type] || icons.info) + '</div>' +
            '<div class="toast-content">' +
                '<div class="toast-title">' + escapeHtml(toastTitle) + '</div>' +
                '<div class="toast-msg">' + escapeHtml(message) + '</div>' +
            '</div>' +
            '<button type="button" class="toast-close" aria-label="Close">&times;</button>' +
            '<div class="toast-progress"></div>';

        container.appendChild(toast);
        requestAnimationFrame(function () { toast.classList.add('show'); });

        var timer = null;
        var dismiss = function () {
            clearTimeout(timer);
            toast.classList.remove('show');
            setTimeout(function () { if (toast.parentNode) { toast.parentNode.removeChild(toast); } }, 350);
        };
        toast.querySelector('.toast-close').addEventListener('click', dismiss);
        timer = setTimeout(dismiss, 4000);
        toast.addEventListener('mouseenter', function () { clearTimeout(timer); });
        toast.addEventListener('mouseleave', function () { timer = setTimeout(dismiss, 2000); });
    };

    /* ---------- Sign-out modal ---------- */
    var signOutBtn = document.getElementById('signOutNavBtn');
    var modalOverlay = document.getElementById('signoutModalOverlay');
    var cancelSignout = document.getElementById('cancelSignoutBtn');

    if (signOutBtn && modalOverlay) {
        var closeModal = function () {
            modalOverlay.classList.remove('active');
            document.body.style.overflow = '';
        };
        signOutBtn.addEventListener('click', function (e) {
            e.preventDefault();
            modalOverlay.classList.add('active');
            document.body.style.overflow = 'hidden';
        });
        if (cancelSignout) { cancelSignout.addEventListener('click', closeModal); }
        modalOverlay.addEventListener('click', function (e) { if (e.target === modalOverlay) { closeModal(); } });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modalOverlay.classList.contains('active')) { closeModal(); }
        });
    }

    /* ---------- Notifications ---------- */
    function parseDate(value) {
        if (!value) { return null; }
        var d = new Date(String(value).replace(' ', 'T'));
        return isNaN(d.getTime()) ? null : d;
    }

    function renderNotificationList(list) {
        if (!drawerList) { return; }
        if (!list || list.length === 0) {
            drawerList.innerHTML = '<div style="padding:24px;text-align:center;color:var(--text-muted);font-size:0.85rem;">No new notifications.</div>';
            return;
        }
        drawerList.innerHTML = list.map(function (item) {
            var d = parseDate(item.created_at);
            var time = d ? d.toLocaleString([], { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
            return '<div class="drawer-item" data-id="' + escapeHtml(item.id) + '">' +
                '<h5>' + escapeHtml(item.title) + '</h5>' +
                '<p>' + escapeHtml(item.message) + '</p>' +
                (time ? '<div style="font-size:0.7rem;color:var(--text-muted);margin-top:4px;">' + escapeHtml(time) + '</div>' : '') +
            '</div>';
        }).join('');
    }

    async function fetchNotifications() {
        if (!notifBadge || document.hidden) { return; } // pause while tab is inactive
        try {
            var res = await fetch(baseUrl + '/api/notifications.php?action=unread', { credentials: 'same-origin' });
            if (!res.ok) { return; }
            var data = await res.json();
            if (data && data.success && Array.isArray(data.notifications)) {
                var count = data.notifications.length;
                if (count > 0) {
                    notifBadge.textContent = count > 9 ? '9+' : String(count);
                    notifBadge.style.display = 'flex';
                } else {
                    notifBadge.style.display = 'none';
                }
                if (notifDrawer && notifDrawer.style.display === 'block') {
                    renderNotificationList(data.notifications);
                }
            }
        } catch (err) {
            console.warn('Notification poll deferred:', err && err.message);
        }
    }

    if (notifBell && notifDrawer) {
        notifBell.addEventListener('click', function (e) {
            e.stopPropagation();
            var isOpen = notifDrawer.style.display === 'block';
            notifDrawer.style.display = isOpen ? 'none' : 'block';
            if (!isOpen) { fetchNotifications(); }
        });
        document.addEventListener('click', function (e) {
            if (notifDrawer.style.display === 'block' && !notifDrawer.contains(e.target) && !notifBell.contains(e.target)) {
                notifDrawer.style.display = 'none';
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { notifDrawer.style.display = 'none'; }
        });
    }

    if (markAllReadBtn) {
        markAllReadBtn.addEventListener('click', async function () {
            try {
                var res = await fetch(baseUrl + '/api/notifications.php?action=mark_all', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-TOKEN': csrfToken }
                });
                var data = await res.json();
                if (data && data.success) {
                    if (notifBadge) { notifBadge.style.display = 'none'; }
                    if (drawerList) {
                        drawerList.innerHTML = '<div style="padding:24px;text-align:center;color:var(--text-muted);font-size:0.85rem;">All notifications cleared.</div>';
                    }
                    window.showToast('Notifications marked as read.', 'success');
                }
            } catch (err) {
                console.error(err);
            }
        });
    }

    /* ---------- Toasts from URL query parameters ---------- */
    var urlParams = new URLSearchParams(window.location.search);
    if (urlParams.has('msg')) {
        var msg = urlParams.get('msg') || '';
        if (msg === 'created') { window.showToast('Record created successfully!', 'success'); }
        else if (msg === 'updated') { window.showToast('Changes saved and updated successfully.', 'success'); }
        else if (msg === 'deleted') { window.showToast('Record removed.', 'warning'); }
        else if (msg === 'submitted') { window.showToast('Deliverable submitted successfully.', 'success'); }
        else if (msg === 'unauthenticated') { window.showToast('Please sign in to access that protected portal.', 'warning'); }
        else if (msg) { window.showToast(msg.replace(/_/g, ' '), 'info'); }
    }
    if (urlParams.has('success')) { window.showToast(urlParams.get('success') || '', 'success'); }
    if (urlParams.has('error')) { window.showToast(urlParams.get('error') || '', 'danger'); }

    /* ---------- Polling (every 20s, refresh when the tab becomes visible) ---------- */
    if (notifBadge) {
        setInterval(fetchNotifications, 20000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { fetchNotifications(); } });
        fetchNotifications();
    }
});
</script>
</body>
</html>