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
