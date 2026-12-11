/* App forms: show only the settings for the selected type; hide and disable the rest. */
(function () {
  'use strict';
  document.querySelectorAll('[data-app-form]').forEach(function (form) {
    var sel = form.querySelector('[data-type-select]');
    if (!sel) { return; }
    function sync() {
      form.querySelectorAll('[data-config-type]').forEach(function (fs) {
        var on = fs.getAttribute('data-config-type') === sel.value;
        fs.classList.toggle('hidden', !on);
        fs.disabled = !on;
      });
    }
    sel.addEventListener('change', sync);
    sync();
  });
})();
