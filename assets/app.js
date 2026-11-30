/**
 * VLSI LMS : APPLICATION LOGIC
 * Sidebar navigation drawer and table filtering utilities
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
})();
