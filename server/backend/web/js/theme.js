// AuthSign dashboard: apply the viewer's theme before the first paint (loaded without
// defer, in <head>; a file, so the CSP needs no 'unsafe-inline'). "js" lets the CSS use
// script-only layouts (off-canvas menu) while the page still works without script.
(function () {
  var root = document.documentElement;
  root.classList.add('js');
  try {
    var theme = window.localStorage.getItem('authsign-theme');
    if (theme === 'light' || theme === 'dark') {
      root.setAttribute('data-theme', theme);
    }
  } catch (e) { /* storage blocked: follow the OS setting */ }
}());
