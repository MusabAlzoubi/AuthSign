// AuthSign dashboard: apply the viewer's theme before the first paint. Loaded in <head>
// without defer, as a file (the CSP needs no 'unsafe-inline'). Bootstrap 5.3 reads
// data-bs-theme; data-theme-choice keeps the viewer's pick (system | light | dark).
// It also restores the collapsed sidebar (html.side-collapsed) before the first paint.
// "js" lets the CSS use script-only enhancements while every page works without script.
(function () {
  var root = document.documentElement;
  root.classList.add('js');
  var pick = null;
  try { pick = window.localStorage.getItem('authsign-theme'); } catch (e) { /* storage blocked */ }
  var os = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  var apply = function () {
    var choice = (pick === 'light' || pick === 'dark') ? pick : 'system';
    root.setAttribute('data-theme-choice', choice);
    root.setAttribute('data-bs-theme', choice === 'system' ? (os && os.matches ? 'dark' : 'light') : choice);
  };
  window.authsignTheme = {
    get: function () { return root.getAttribute('data-theme-choice') || 'system'; },
    set: function (choice) {
      pick = choice;
      try {
        if (choice === 'light' || choice === 'dark') { window.localStorage.setItem('authsign-theme', choice); } else { window.localStorage.removeItem('authsign-theme'); }
      } catch (e) { /* not persisted */ }
      apply();
    }
  };
  if (os) {
    if (os.addEventListener) { os.addEventListener('change', apply); } else if (os.addListener) { os.addListener(apply); }
  }
  apply();
  // Collapsed sidebar (wide screens): applied here too, so the page does not jump.
  try { if (window.localStorage.getItem('authsign-side') === 'collapsed') { root.classList.add('side-collapsed'); } } catch (e) { /* storage blocked */ }
}());
