/* Broadcast zones: add and remove playlists per zone picker. */
(function () {
  'use strict';
  document.querySelectorAll('[data-picker]').forEach(function (box) {
    var field = box.getAttribute('data-field');
    var list = box.querySelector('[data-picked]');
    var select = box.querySelector('[data-select]');
    var add = box.querySelector('[data-add]');
    if (!add) { return; }

    function placeholder() {
      var has = list.querySelector('li[data-id]');
      var ph = list.querySelector('.none');
      if (!has && !ph) { var li = document.createElement('li'); li.className = 'none'; li.textContent = 'No playlists'; list.appendChild(li); }
      if (has && ph) { ph.remove(); }
    }
    add.addEventListener('click', function () {
      var id = select.value;
      if (!id) { return; }
      if (list.querySelector('li[data-id="' + id + '"]')) { select.value = ''; return; }
      var li = document.createElement('li'); li.setAttribute('data-id', id);
      var span = document.createElement('span'); span.textContent = select.options[select.selectedIndex].textContent;
      var rm = document.createElement('button'); rm.type = 'button'; rm.className = 'link-btn danger'; rm.textContent = 'Remove'; rm.setAttribute('data-remove', '');
      var inp = document.createElement('input'); inp.type = 'hidden'; inp.name = field; inp.value = id;
      li.appendChild(span); li.appendChild(rm); li.appendChild(inp);
      list.appendChild(li); select.value = ''; placeholder();
    });
    list.addEventListener('click', function (e) {
      var b = e.target.closest('[data-remove]'); if (!b) { return; }
      b.closest('li').remove(); placeholder();
    });
    placeholder();
  });
})();
