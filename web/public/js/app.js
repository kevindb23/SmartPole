/* Shared behaviour: menu, dialogs, confirm forms, bulk select. */
(function () {
  'use strict';

  var toggle = document.getElementById('menu-toggle');
  var sidebar = document.getElementById('sidebar');
  if (toggle && sidebar) {
    toggle.addEventListener('click', function () {
      var open = sidebar.classList.toggle('open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  document.addEventListener('click', function (e) {
    var opener = e.target.closest('[data-open]');
    if (opener) {
      var d = document.getElementById(opener.getAttribute('data-open'));
      if (d && typeof d.showModal === 'function') { d.showModal(); }
      return;
    }
    var closer = e.target.closest('[data-close]');
    if (closer) {
      var dlg = closer.closest('dialog');
      if (dlg) { dlg.close(); }
    }
  });

  // Confirm before submitting forms that carry data-confirm.
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (f.matches && f.matches('form[data-confirm]')) {
      var msg = f.getAttribute('data-confirm');
      if (f.hasAttribute('data-confirm-list') && f.id) {
        var names = Array.prototype.map.call(document.querySelectorAll('[data-row-check][form="' + f.id + '"]:checked'), function (c) { return c.getAttribute('data-name') || c.getAttribute('aria-label') || ''; }).filter(Boolean);
        if (names.length) { msg += '\n\n' + names.map(function (n) { return '- ' + n; }).join('\n'); }
      }
      if (!window.confirm(msg)) { e.preventDefault(); }
    }
  });

  // Bulk selection: tables with data-bulk-table, buttons with id bulk-delete (or data-bulk-button).
  document.querySelectorAll('[data-bulk-table]').forEach(function (table) {
    var all = table.querySelector('[data-select-all]');
    var rows = function () { return Array.prototype.slice.call(table.querySelectorAll('[data-row-check]')); };
    var buttons = document.querySelectorAll('[data-bulk-button], #bulk-delete');
    var sync = function () {
      var n = rows().filter(function (c) { return c.checked; }).length;
      buttons.forEach(function (b) { b.disabled = n === 0; });
      document.querySelectorAll('[data-bulk-count]').forEach(function (el) { el.textContent = n === 0 ? 'None selected' : n + ' selected'; });
      if (all) { all.checked = n > 0 && n === rows().length; all.indeterminate = n > 0 && n < rows().length; }
    };
    if (all) { all.addEventListener('change', function () { rows().forEach(function (c) { c.checked = all.checked; }); sync(); }); }
    table.addEventListener('change', function (e) { if (e.target.matches('[data-row-check]')) { sync(); } });
    sync();
  });
})();
