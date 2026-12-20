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
