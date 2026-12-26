/**
 * VLSI LMS : APPLICATION LOGIC
 * Sidebar navigation drawer, table filtering, and modal keyboard/backdrop UX
 */
(function() {
  'use strict';

  // 1. Mobile Sidebar Navigation Drawer
  var menuBtn = document.querySelector('.menu-btn');
  var scrim = document.querySelector('.scrim');

  function setNavOpen(open) {
    document.body.classList.toggle('nav-open', !!open);
    if (menuBtn) {
      menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
  }

  if (menuBtn) {
    if (!menuBtn.hasAttribute('aria-label')) {
      menuBtn.setAttribute('aria-label', 'Toggle navigation');
    }
    if (!menuBtn.hasAttribute('aria-expanded')) {
      menuBtn.setAttribute('aria-expanded', 'false');
    }
    menuBtn.addEventListener('click', function() {
      setNavOpen(!document.body.classList.contains('nav-open'));
    });
  }
  if (scrim) {
    scrim.addEventListener('click', function() {
      setNavOpen(false);
    });
  }

  document.querySelectorAll('.sidebar nav a').forEach(function(link) {
    link.addEventListener('click', function() {
      if (window.innerWidth <= 860 && document.body.classList.contains('nav-open')) {
        setNavOpen(false);
      }
    });
  });

  window.addEventListener('resize', function() {
    if (window.innerWidth > 860 && document.body.classList.contains('nav-open')) {
      setNavOpen(false);
    }
  });

  // 2. Client-Side Table Search Helper (skip server-side GET filter forms unless opted in)
  var filterInputs = document.querySelectorAll('.filters input[type=search], .filters input[type=text], input[data-client-filter]');
  filterInputs.forEach(function(filterInput) {
    if (!filterInput.hasAttribute('data-client-filter') && filterInput.closest('form')) {
      return;
    }
    var targetSelector = filterInput.getAttribute('data-client-filter') || 'tbody tr';
    filterInput.addEventListener('input', function() {
      var query = filterInput.value.toLowerCase().trim();
      var rows = document.querySelectorAll(targetSelector);
      rows.forEach(function(row) {
        var text = row.textContent.toLowerCase();
        row.style.display = (text.indexOf(query) !== -1 || query === '') ? '' : 'none';
      });
    });
  });

  // 3. Universal Modal Helpers & Dismissal (Backdrop Click & Escape Key)
  function closeOverlay(overlay) {
    if (!overlay) return;
    overlay.classList.remove('open');
    overlay.style.removeProperty('display');
  }

  window.lmsOpenModal = function(id) {
    var el = typeof id === 'string' ? document.getElementById(id) : id;
    if (!el) return;
    el.style.removeProperty('display');
    el.classList.add('open');
  };

  window.lmsCloseModal = function(id) {
    var el = typeof id === 'string' ? document.getElementById(id) : id;
    closeOverlay(el);
  };

  document.addEventListener('click', function(e) {
    if (e.target && e.target.classList && e.target.classList.contains('modal-overlay')) {
      closeOverlay(e.target);
    }
  });

  document.addEventListener('keydown', function(e) {
    if (e.key !== 'Escape') return;
    if (document.body.classList.contains('nav-open')) {
      setNavOpen(false);
    }
    var modals = document.querySelectorAll('.modal-overlay.open');
    modals.forEach(function(m) {
      closeOverlay(m);
    });
  });
})();
