/* Playlist content tab: manual sort mode. Saves via a normal form POST (ids[]). */
(function () {
  'use strict';
  var toggle = document.getElementById('sort-toggle');
  var body = document.getElementById('tracks-body');
  var form = document.getElementById('reorder-form');
  if (!toggle || !body || !form) { return; }
  var save = document.getElementById('sort-save');
  var hint = document.getElementById('sort-hint');
  var on = false;

  function renumber() {
    Array.prototype.forEach.call(body.querySelectorAll('tr'), function (tr, i) {
      var c = tr.querySelector('.pos'); if (c) { c.textContent = i + 1; }
    });
  }
  function setMode(v) {
    on = v;
    body.querySelectorAll('.move-btns').forEach(function (m) { m.classList.toggle('hidden', !on); });
    save.classList.toggle('hidden', !on);
    hint.classList.toggle('hidden', !on);
    toggle.lastChild.textContent = on ? 'Cancel sort' : 'Sort';
    if (!on) { window.location.reload(); }
  }
  toggle.addEventListener('click', function () { setMode(!on); });
  body.addEventListener('click', function (e) {
    var b = e.target.closest('[data-move]'); if (!b) { return; }
    var tr = b.closest('tr');
    if (b.getAttribute('data-move') === 'up' && tr.previousElementSibling) { body.insertBefore(tr, tr.previousElementSibling); }
    if (b.getAttribute('data-move') === 'down' && tr.nextElementSibling) { body.insertBefore(tr.nextElementSibling, tr); }
    renumber(); b.focus();
  });
  form.addEventListener('submit', function () {
    form.querySelectorAll('input[name="ids[]"]').forEach(function (i) { i.remove(); });
    body.querySelectorAll('tr').forEach(function (tr) {
      var i = document.createElement('input'); i.type = 'hidden'; i.name = 'ids[]'; i.value = tr.getAttribute('data-track-id'); form.appendChild(i);
    });
  });
})();
