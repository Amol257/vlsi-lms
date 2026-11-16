<?php
/**
 * Student Topbar Notification Bell Component
 * Renders an interactive bell icon with unread count and dropdown drawer.
 */
?>
<div class="notif-bell-wrap" style="position:relative;display:inline-block;">
  <button type="button" class="icon-btn" id="notifBellBtn" aria-label="Notifications" style="position:relative;background:transparent;border:none;cursor:pointer;padding:8px;border-radius:8px;color:var(--text, #1e293b);">
    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
      <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
      <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
    </svg>
    <span id="notifBadge" style="display:none;position:absolute;top:4px;right:4px;background:#ef4444;color:#fff;font-size:10px;font-weight:700;padding:1px 5px;border-radius:10px;line-height:1.2;">0</span>
  </button>
  <div id="notifDropdown" style="display:none;position:absolute;right:0;top:100%;margin-top:8px;width:320px;background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;box-shadow:0 10px 15px -3px rgba(0,0,0,0.1),0 4px 6px -2px rgba(0,0,0,0.05);z-index:100;overflow:hidden;">
    <div style="display:flex;justify-content:space-between;align-items:center;padding:12px 14px;border-bottom:1px solid #e2e8f0;background:#f8fafc;">
      <span style="font-weight:700;font-size:14px;color:#0f172a;">Notifications</span>
      <button type="button" id="notifMarkAllRead" style="background:transparent;border:none;color:#3b82f6;font-size:12px;font-weight:600;cursor:pointer;">Mark all read</button>
    </div>
    <div id="notifList" style="max-height:280px;overflow-y:auto;padding:8px 0;">
      <div style="padding:16px;text-align:center;color:#64748b;font-size:13px;">Loading notifications...</div>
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
          list.innerHTML = '<div style="padding:16px;text-align:center;color:#64748b;font-size:13px;">No notifications yet.</div>';
          return;
        }

        list.innerHTML = '';
        data.notifications.forEach(n => {
          const item = document.createElement('div');
          item.style.padding = '10px 14px';
          item.style.borderBottom = '1px solid #f1f5f9';
          item.style.fontSize = '13px';
          if (!n.is_read) {
            item.style.background = '#f0fdf4';
          }
          
          const title = document.createElement('div');
          title.style.fontWeight = '600';
          title.style.color = '#0f172a';
          title.textContent = n.title;
          item.appendChild(title);

          const body = document.createElement('div');
          body.style.color = '#475569';
          body.style.fontSize = '12px';
          body.style.marginTop = '2px';
          body.textContent = n.body;
          item.appendChild(body);

          if (n.link) {
            const link = document.createElement('a');
            link.href = n.link;
            link.style.color = '#2563eb';
            link.style.fontSize = '11.5px';
            link.style.display = 'inline-block';
            link.style.marginTop = '4px';
            link.textContent = 'View details \u2192';
            item.appendChild(link);
          }

          list.appendChild(item);
        });
      })
      .catch(() => {});
  }

  bellBtn.addEventListener('click', (e) => {
    e.stopPropagation();
    const isOpen = dropdown.style.display === 'block';
    dropdown.style.display = isOpen ? 'none' : 'block';
    if (!isOpen) {
      loadNotifications();
    }
  });

  document.addEventListener('click', (e) => {
    if (!dropdown.contains(e.target) && e.target !== bellBtn) {
      dropdown.style.display = 'none';
    }
  });

  if (markAllBtn) {
    markAllBtn.addEventListener('click', () => {
      const fd = new FormData();
      fd.append('action', 'mark_all_read');
      fd.append('csrf_token', csrfToken);
      fetch('/api/notifications.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(() => {
          badge.style.display = 'none';
          loadNotifications();
        });
    });
  }

  // Initial fetch
  loadNotifications();
})();
</script>
