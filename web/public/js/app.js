/* Shared behaviour: menu, dialogs, confirm forms, bulk select. */
(function () {
  'use strict';

  // Header: the menu button hides the sidebar on desktop (remembered) and opens it on narrow screens.
  var toggle = document.getElementById('nav-toggle');
  var sidebar = document.getElementById('sidebar');
  var narrow = window.matchMedia('(max-width: 800px)');
  var syncToggle = function () {
    if (!toggle || !sidebar) { return; }
    var shown = narrow.matches ? sidebar.classList.contains('open') : !document.documentElement.classList.contains('nav-collapsed');
    toggle.setAttribute('aria-expanded', shown ? 'true' : 'false');
  };
  if (toggle && sidebar) {
    toggle.addEventListener('click', function () {
      if (narrow.matches) {
        sidebar.classList.toggle('open');
      } else {
        var collapsed = document.documentElement.classList.toggle('nav-collapsed');
        try { localStorage.setItem('signage-nav', collapsed ? 'collapsed' : 'open'); } catch (e) { /* storage blocked */ }
      }
      syncToggle();
    });
    syncToggle();
  }

  // Header: account menu (button with aria-expanded, closes on Escape and on an outside click).
  var accBtn = document.getElementById('account-btn');
  var accList = document.getElementById('account-list');
  if (accBtn && accList) {
    var setAcc = function (open) {
      accList.hidden = !open;
      accBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    accBtn.addEventListener('click', function () { setAcc(accList.hidden); });
    document.addEventListener('click', function (e) { if (!accList.hidden && !e.target.closest('#account-menu')) { setAcc(false); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !accList.hidden) { setAcc(false); accBtn.focus(); } });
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

  // Sidebar: keep the current page's link visible when the menu has to scroll on short screens.
  var current = document.querySelector('.nav a[aria-current="page"]');
  if (current && current.scrollIntoView) { current.scrollIntoView({ block: 'nearest' }); }

  // Flash effects (all skipped when the visitor asks for reduced motion).
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (!reduce) {
    // Camera-style flash: login, register, and the first dashboard view of the browser session.
    var path = location.pathname.replace(/\/+$/, '');
    var flashNow = path === '/login' || path === '/register';
    if (path === '/dashboard') {
      try { if (!sessionStorage.getItem('flashed-dashboard')) { sessionStorage.setItem('flashed-dashboard', '1'); flashNow = true; } } catch (e) { /* storage blocked: skip */ }
    }
    if (flashNow) {
      var overlay = document.createElement('div');
      overlay.className = 'screen-flash';
      overlay.setAttribute('aria-hidden', 'true');
      overlay.addEventListener('animationend', function () { overlay.remove(); });
      document.body.appendChild(overlay);
    }

    // Logo flicker on hover, at most once every 2 seconds (keeps well under 3 flashes per second).
    var logo = document.querySelector('.sidebar .brand img');
    if (logo) {
      var last = 0;
      logo.addEventListener('animationend', function () { logo.classList.remove('flick'); });
      logo.closest('.brand').addEventListener('mouseenter', function () {
        var now = Date.now();
        if (now - last < 2000) { return; }
        last = now;
        logo.classList.remove('flick');
        void logo.offsetWidth;
        logo.classList.add('flick');
      });
    }
  }

  // System update: copy the manual commands, and follow a running update.
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var el = document.querySelector(b.getAttribute('data-copy'));
      if (el && navigator.clipboard) { navigator.clipboard.writeText(el.textContent).then(function () { b.textContent = 'Copied'; }); }
    });
  });
  var prog = document.getElementById('update-progress');
  if (prog && prog.getAttribute('data-active') === '1') {
    var secret = prog.getAttribute('data-secret');
    var poll = function () {
      fetch(prog.getAttribute('data-status-url'), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (r) {
          if (r.status === 503 && secret) { return fetch('/' + secret, { credentials: 'same-origin' }).then(function () { return null; }); }
          return r.ok ? r.json() : null;
        })
        .then(function (d) {
          if (d && d.state) {
            document.getElementById('update-state').textContent = (d.state.state || '').replace(/_/g, ' ');
            document.getElementById('update-step').textContent = d.state.step || '';
            var log = document.getElementById('update-log'); log.textContent = d.log || ''; log.scrollTop = log.scrollHeight;
            if (['done', 'failed', 'rolled_back'].indexOf(d.state.state) !== -1) { return; }
          }
          setTimeout(poll, 2500);
        })
        .catch(function () { setTimeout(poll, 4000); });
    };
    poll();
  }
})();
