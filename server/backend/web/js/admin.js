// AuthSign dashboard behaviour. Loaded as a file (CSP script-src 'self'). Every feature
// here is an enhancement: the server enforces every rule and each page works without it.

// Confirmation for destructive actions. Replaces the inline onsubmit="confirm()" handlers
// the legacy panel used, which its own CSP blocked (AS-18). Capture phase, so it runs
// before the busy-state handler below.
document.addEventListener('submit', function (event) {
  var form = event.target;
  var message = form && form.getAttribute ? form.getAttribute('data-confirm') : null;
  if (message && !window.confirm(message)) {
    event.preventDefault();
  }
}, true);

// Loading state: the button that submitted a form shows a spinner and cannot be pressed
// twice. Skipped when the submit was cancelled (confirm) or the form opens elsewhere.
document.addEventListener('submit', function (event) {
  if (event.defaultPrevented) { return; }
  var form = event.target;
  if (!form || form.target) { return; }
  var btn = event.submitter || form.querySelector('button[type=submit],button:not([type])');
  if (!btn || !btn.classList || !btn.classList.contains('btn')) { return; }
  // Wait a tick so the browser has read the form (a disabled submitter is not sent).
  setTimeout(function () {
    btn.classList.add('busy');
    btn.setAttribute('aria-busy', 'true');
  }, 0);
});
// Back/forward cache: a page restored from history must not keep spinning buttons.
window.addEventListener('pageshow', function () {
  Array.prototype.forEach.call(document.querySelectorAll('.btn.busy'), function (b) {
    b.classList.remove('busy');
    b.removeAttribute('aria-busy');
  });
});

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

// Theme toggle: system → light → dark → system. The choice is kept in localStorage and
// applied before the first paint by theme.js.
(function () {
  var root = document.documentElement;
  var order = ['system', 'light', 'dark'];
  Array.prototype.forEach.call(document.querySelectorAll('[data-theme-toggle]'), function (btn) {
    var label = function () {
      var cur = root.getAttribute('data-theme') || 'system';
      var text = btn.getAttribute('data-l-' + cur) || cur;
      btn.setAttribute('aria-label', text);
      btn.setAttribute('title', text);
    };
    btn.hidden = false;
    label();
    btn.addEventListener('click', function () {
      var cur = root.getAttribute('data-theme') || 'system';
      var next = order[(order.indexOf(cur) + 1) % order.length];
      if (next === 'system') { root.removeAttribute('data-theme'); } else { root.setAttribute('data-theme', next); }
      try {
        if (next === 'system') { localStorage.removeItem('authsign-theme'); } else { localStorage.setItem('authsign-theme', next); }
      } catch (e) { /* not persisted */ }
      label();
    });
  });
}());

// Sidebar drawer (tablet and phone): menu button, scrim, Escape, focus back to the button.
(function () {
  var side = document.getElementById('side');
  var toggle = document.querySelector('[data-nav-toggle]');
  if (!side || !toggle) { return; }
  var closers = document.querySelectorAll('[data-nav-close]');
  var scrim = document.querySelector('.scrim');
  var media = window.matchMedia('(max-width:1024px)');
  var sync = function () {
    toggle.hidden = !media.matches;
    Array.prototype.forEach.call(closers, function (c) { if (c !== scrim) { c.hidden = !media.matches; } });
    if (!media.matches) { close(false); }
  };
  var open = function () {
    side.classList.add('open');
    toggle.setAttribute('aria-expanded', 'true');
    if (scrim) { scrim.hidden = false; requestAnimationFrame(function () { scrim.classList.add('show'); }); }
    var first = side.querySelector('a.on') || side.querySelector('a');
    if (first) { first.focus(); }
  };
  var close = function (focus) {
    if (!side.classList.contains('open')) { return; }
    side.classList.remove('open');
    toggle.setAttribute('aria-expanded', 'false');
    if (scrim) { scrim.classList.remove('show'); scrim.hidden = true; }
    if (focus) { toggle.focus(); }
  };
  toggle.addEventListener('click', function () { if (side.classList.contains('open')) { close(true); } else { open(); } });
  Array.prototype.forEach.call(closers, function (c) { c.addEventListener('click', function () { close(true); }); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(true); } });
  if (media.addEventListener) { media.addEventListener('change', sync); } else if (media.addListener) { media.addListener(sync); }
  sync();
}());

// Dismissible flash messages.
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('.flash [data-dismiss]'), function (btn) {
    btn.hidden = false;
    btn.addEventListener('click', function () {
      var box = btn.closest('.flash');
      if (box) { box.remove(); }
      var main = document.getElementById('main');
      if (main) { main.focus(); }
    });
  });
}());

// Chart tooltip: one readout per time bucket listing both series (values lead, labels
// follow). Pointer hover, and keyboard: focus the chart, then ←/→, Home/End. Labels go in
// with textContent only. Every value is also in the chart's "Show as table" view.
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('svg.viz'), function (svg) {
    var marks = Array.prototype.slice.call(svg.querySelectorAll('.mk[data-tip]'));
    if (!marks.length) { return; }
    var wrap = svg.parentNode;
    var rtl = document.documentElement.getAttribute('dir') === 'rtl';
    var tip = document.createElement('div');
    tip.className = 'viz-tip';
    tip.hidden = true;
    tip.setAttribute('aria-hidden', 'true');
    wrap.appendChild(tip);
    var live = document.createElement('div');
    live.className = 'vh';
    live.setAttribute('aria-live', 'polite');
    wrap.appendChild(live);
    var nf = new Intl.NumberFormat(document.documentElement.lang || undefined);
    var series = [
      ['issued', svg.getAttribute('data-l-issued') || 'Issued', 'var(--s-issued)'],
      ['denied', svg.getAttribute('data-l-denied') || 'Denied', 'var(--s-denied)']
    ];
    var current = -1;

    var row = function (s, mk) {
      var r = document.createElement('div');
      r.className = 'tt-r';
      var name = document.createElement('span');
      var key = document.createElement('span');
      key.className = 'tt-k';
      key.style.background = s[2]; // CSSOM, not an inline style attribute: allowed by the CSP
      name.appendChild(key);
      name.appendChild(document.createTextNode(s[1]));
      var val = document.createElement('b');
      val.textContent = nf.format(Number(mk.getAttribute('data-' + s[0]) || 0));
      r.appendChild(name);
      r.appendChild(val);
      return r;
    };
    var show = function (i) {
      if (i < 0 || i >= marks.length) { return; }
      if (current >= 0) { marks[current].classList.remove('on'); }
      current = i;
      var mk = marks[i];
      mk.classList.add('on');
      svg.classList.add('hovering');
      tip.textContent = '';
      var h = document.createElement('div');
      h.className = 'tt-h';
      h.textContent = mk.getAttribute('data-tip');
      tip.appendChild(h);
      series.forEach(function (s) { tip.appendChild(row(s, mk)); });
      tip.hidden = false;
      var hit = mk.querySelector('.hit').getBoundingClientRect();
      var box = wrap.getBoundingClientRect();
      var x = hit.left + hit.width / 2 - box.left;
      var half = tip.offsetWidth / 2;
      x = Math.max(half, Math.min(box.width - half, x));
      tip.style.left = x + 'px';
      var barTop = hit.bottom;
      Array.prototype.forEach.call(mk.querySelectorAll('path'), function (p) { barTop = Math.min(barTop, p.getBoundingClientRect().top); });
      tip.style.top = Math.max(tip.offsetHeight + 4, barTop - box.top) + 'px';
      return mk;
    };
    var hide = function () {
      if (current >= 0) { marks[current].classList.remove('on'); }
      current = -1;
      svg.classList.remove('hovering');
      tip.hidden = true;
    };

    marks.forEach(function (mk, i) {
      mk.addEventListener('pointerenter', function () { show(i); });
      var t = mk.querySelector('title'); // the custom tooltip replaces the native one
      if (t) { mk.setAttribute('data-title', t.textContent); t.remove(); }
    });
    svg.addEventListener('pointerleave', hide);

    // Keyboard: the chart is one tab stop; arrows move through the buckets in reading order.
    svg.setAttribute('tabindex', '0');
    svg.addEventListener('focus', function () { var mk = show(current >= 0 ? current : marks.length - 1); if (mk) { live.textContent = mk.getAttribute('data-title') || ''; } });
    svg.addEventListener('blur', hide);
    svg.addEventListener('keydown', function (e) {
      var next = null;
      // Buckets are oldest-first in the DOM and drawn in reading order, so the arrow that
      // points along the reading direction always moves to a newer bucket.
      var newer = rtl ? 'ArrowLeft' : 'ArrowRight';
      var older = rtl ? 'ArrowRight' : 'ArrowLeft';
      if (e.key === newer) { next = current + 1; }
      if (e.key === older) { next = current - 1; }
      if (e.key === 'Home') { next = 0; }
      if (e.key === 'End') { next = marks.length - 1; }
      if (e.key === 'Escape') { hide(); return; }
      if (next === null) { return; }
      e.preventDefault();
      next = Math.max(0, Math.min(marks.length - 1, next));
      var mk = show(next);
      if (mk) { live.textContent = mk.getAttribute('data-title') || ''; }
    });
  });
}());
