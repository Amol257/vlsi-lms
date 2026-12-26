<?php
/**
 * Student Topbar Notification Bell Component
 * Renders an interactive bell icon with unread count and dropdown drawer.
 */
?>
<div class="notif-bell-wrap">
  <button type="button" class="icon-btn" id="notifBellBtn" aria-label="Notifications" aria-expanded="false">
    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
      <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
      <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
    </svg>
    <span id="notifBadge" class="notif-badge">0</span>
  </button>
  <div id="notifDropdown" class="notif-dropdown" role="menu">
    <div class="notif-head">
      <span class="notif-head-title">Notifications</span>
      <button type="button" id="notifMarkAllRead" class="notif-mark-btn">Mark all read</button>
    </div>
    <div id="notifList" class="notif-list">
      <div class="notif-empty">Loading notifications...</div>
    </div>
  </div>
</div>

<script>
(function() {
  const bellBtn = document.getElementById('notifBellBtn');
  const dropdown = document.getElementById('notifDropdown');
  const badge = document.getElementById('notifBadge');
  const list = document.getElementById('notifList');
  const markAllBtn = document.getElementById('notifMarkAllRead');
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

  if (!bellBtn || !dropdown) return;

  function loadNotifications() {
    fetch('/api/notifications.php')
      .then(r => r.json())
      .then(data => {
        if (!data.success) return;
        const count = data.unread_count || 0;
        if (count > 0) {
          badge.textContent = count > 9 ? '9+' : count;
          badge.style.display = 'inline-block';
        } else {
          badge.style.display = 'none';
        }

        if (!data.notifications || data.notifications.length === 0) {
          list.innerHTML = '<div class="notif-empty">No notifications yet.</div>';
          return;
        }

        list.innerHTML = '';
        data.notifications.forEach(n => {
          const item = document.createElement('div');
          item.className = 'notif-item' + (!n.is_read ? ' unread' : '');

          const title = document.createElement('div');
          title.className = 'notif-item-title';
          title.textContent = n.title;
          item.appendChild(title);

          const body = document.createElement('div');
          body.className = 'notif-item-body';
          body.textContent = n.body;
          item.appendChild(body);

          if (n.link && typeof n.link === 'string') {
            const safeLink = n.link.trim();
            if (/^\/(?!\/)/.test(safeLink) || /^https?:\/\//i.test(safeLink)) {
              const link = document.createElement('a');
              link.href = safeLink;
              link.className = 'notif-item-link';
              link.textContent = 'View details \u2192';
              item.appendChild(link);
            }
          }

          list.appendChild(item);
        });
      })
      .catch(() => {});
  }

  bellBtn.addEventListener('click', (e) => {
    e.stopPropagation();
    const isOpen = dropdown.classList.toggle('open');
    bellBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    if (isOpen) {
      loadNotifications();
    }
  });

  document.addEventListener('click', (e) => {
    if (!dropdown.contains(e.target) && !bellBtn.contains(e.target)) {
      dropdown.classList.remove('open');
      bellBtn.setAttribute('aria-expanded', 'false');
    }
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && dropdown.classList.contains('open')) {
      dropdown.classList.remove('open');
      bellBtn.setAttribute('aria-expanded', 'false');
    }
  });

  if (markAllBtn) {
    markAllBtn.addEventListener('click', () => {
      const fd = new FormData();
      fd.append('action', 'mark_all_read');
      fd.append('csrf_token', csrfToken);
      fetch('/api/notifications.php', { method: 'POST', body: fd })
        .then(r => {
          if (!r.ok) throw new Error('Request failed');
          return r.json();
        })
        .then(() => {
          badge.style.display = 'none';
          loadNotifications();
        })
        .catch(() => {
          loadNotifications();
        });
    });
  }

  loadNotifications();
})();
</script>
