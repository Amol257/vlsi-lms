/**
 * VLSI LMS : APPLICATION LOGIC
 * Sidebar navigation drawer, table filtering, and modal keyboard/backdrop UX
 */
(function() {
  'use strict';

  // 1. Mobile Sidebar Navigation Drawer
  var menuBtn = document.querySelector('.menu-btn');
  var scrim = document.querySelector('.scrim');
  if (menuBtn) {
    menuBtn.addEventListener('click', function() {
      document.body.classList.toggle('nav-open');
    });
  }
  if (scrim) {
    scrim.addEventListener('click', function() {
      document.body.classList.remove('nav-open');
    });
  }

  // 2. Table Search and Filter Helper
  var filterInput = document.querySelector('.filters input[type=search], .filters input[type=text]');
  if (filterInput) {
    filterInput.addEventListener('input', function() {
      var query = filterInput.value.toLowerCase().trim();
      var rows = document.querySelectorAll('tbody tr');
      rows.forEach(function(row) {
        var text = row.textContent.toLowerCase();
        row.style.display = (text.indexOf(query) !== -1 || query === '') ? '' : 'none';
      });
    });
  }

  // 3. Universal Modal Dismissal (Backdrop Click & Escape Key)
  function closeModal(overlay) {
    if (!overlay) return;
    overlay.classList.remove('open');
    overlay.style.display = 'none';
  }

  document.addEventListener('click', function(e) {
    if (e.target && e.target.classList && e.target.classList.contains('modal-overlay')) {
      closeModal(e.target);
    }
  });

  document.addEventListener('keydown', function(e) {
    if (e.key !== 'Escape') return;
    if (document.body.classList.contains('nav-open')) {
      document.body.classList.remove('nav-open');
    }
    var modals = document.querySelectorAll('.modal-overlay');
    modals.forEach(function(m) {
      if (m.classList.contains('open') || m.style.display === 'flex' || m.style.display === 'block') {
        closeModal(m);
      }
    });
  });
})();
