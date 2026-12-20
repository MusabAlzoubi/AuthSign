// AuthSign dashboard: confirmation for destructive actions. Loaded as a file
// (CSP script-src 'self'); replaces the inline onsubmit="confirm()" handlers the
// legacy panel used, which its own CSP blocked (AS-18). The server enforces every
// rule anyway; this only prevents mis-clicks.
document.addEventListener('submit', function (event) {
  var form = event.target;
  var message = form && form.getAttribute ? form.getAttribute('data-confirm') : null;
  if (message && !window.confirm(message)) {
    event.preventDefault();
  }
}, true);

// "Copy config" buttons: copy the text of the element named by data-copy. Without JS
// (or clipboard access) the button stays hidden and the text can be selected by hand.
(function () {
  if (!navigator.clipboard) { return; }
  var buttons = document.querySelectorAll('button[data-copy]');
  Array.prototype.forEach.call(buttons, function (btn) {
    btn.hidden = false;
    btn.addEventListener('click', function () {
      var target = document.getElementById(btn.getAttribute('data-copy'));
      if (!target) { return; }
      navigator.clipboard.writeText(target.value || target.textContent || '').then(function () {
        var label = btn.textContent;
        btn.textContent = btn.getAttribute('data-copied') || label;
        setTimeout(function () { btn.textContent = label; }, 1500);
      });
    });
  });
}());

// Navbar section menus are <details> (they open and close without script). With
// script: only one open at a time, and a click elsewhere or Escape closes them.
(function () {
  var menus = document.querySelectorAll('details.as-dd');
  if (!menus.length) { return; }
  var closeAll = function (except) {
    Array.prototype.forEach.call(menus, function (d) { if (d !== except) { d.open = false; } });
  };
  Array.prototype.forEach.call(menus, function (d) {
    d.addEventListener('toggle', function () { if (d.open) { closeAll(d); } });
  });
  document.addEventListener('click', function (event) {
    var inside = event.target && event.target.closest ? event.target.closest('details.as-dd') : null;
    closeAll(inside);
  });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
      var open = document.querySelector('details.as-dd[open]');
      closeAll(null);
      if (open) { open.querySelector('summary').focus(); }
    }
  });
}());
