// AuthSign dashboard: confirmation for destructive actions. Loaded as a file
// (CSP script-src 'self'); replaces the inline onsubmit="confirm()" handlers the
// legacy panel used, which its own CSP blocked. The server enforces every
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

// Menus in the top bar are <details> (they open and close without script). With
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

// Sidebar collapse (wide screens): icons only, remembered in localStorage; theme.js
// restores it before the first paint. Without script the sidebar stays expanded.
(function () {
  var btn = document.querySelector('[data-side-collapse]');
  if (!btn) { return; }
  var root = document.documentElement;
  var label = function () {
    var collapsed = root.classList.contains('side-collapsed');
    var text = btn.getAttribute(collapsed ? 'data-l-expand' : 'data-l-collapse') || '';
    btn.setAttribute('aria-label', text);
    btn.setAttribute('title', text);
    btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
  };
  btn.hidden = false;
  label();
  btn.addEventListener('click', function () {
    var collapsed = root.classList.toggle('side-collapsed');
    try { if (collapsed) { window.localStorage.setItem('authsign-side', 'collapsed'); } else { window.localStorage.removeItem('authsign-side'); } } catch (e) { /* not persisted */ }
    label();
  });
}());

// Loading state: the button that submitted a form shows a spinner and cannot be pressed
// twice. Skipped when the submit was cancelled (confirm above) or the form opens elsewhere.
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

// Theme toggle: system → light → dark → system (theme.js applies and stores it).
(function () {
  if (!window.authsignTheme) { return; }
  var order = ['system', 'light', 'dark'];
  Array.prototype.forEach.call(document.querySelectorAll('[data-theme-toggle]'), function (btn) {
    var label = function () {
      var text = btn.getAttribute('data-l-' + window.authsignTheme.get()) || '';
      btn.setAttribute('aria-label', text);
      btn.setAttribute('title', text);
    };
    btn.hidden = false;
    label();
    btn.addEventListener('click', function () {
      var cur = window.authsignTheme.get();
      window.authsignTheme.set(order[(order.indexOf(cur) + 1) % order.length]);
      label();
    });
  });
}());

// Mobile drawer: the sidebar slides in, driven by a checkbox (works without script).
// With script: Escape closes it, focus moves into it on open and back on close, and
// following a link closes it.
(function () {
  var box = document.getElementById('as-nav-toggle');
  var nav = document.getElementById('as-side');
  if (!box || !nav) { return; }
  var opener = document.querySelector('label[for=as-nav-toggle].as-menu-btn');
  if (opener) {
    opener.setAttribute('role', 'button');
    opener.setAttribute('tabindex', '0');
    opener.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); box.checked = !box.checked; box.dispatchEvent(new Event('change')); }
    });
  }
  box.addEventListener('change', function () {
    box.setAttribute('aria-expanded', box.checked ? 'true' : 'false');
    if (opener) { opener.setAttribute('aria-expanded', box.checked ? 'true' : 'false'); }
    if (box.checked) {
      var first = nav.querySelector('.as-nav-link.active') || nav.querySelector('a');
      if (first) { first.focus(); }
    }
  });
  var close = function () {
    if (!box.checked) { return; }
    box.checked = false;
    box.setAttribute('aria-expanded', 'false');
    if (opener) { opener.setAttribute('aria-expanded', 'false'); opener.focus(); }
  };
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
  nav.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('a[href]')) { close(); } });
}());

// Dismissible flash messages.
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('.as-flash [data-dismiss]'), function (btn) {
    btn.hidden = false;
    btn.addEventListener('click', function () {
      var box = btn.closest('.as-flash');
      if (box) { box.remove(); }
      var main = document.getElementById('main');
      if (main) { main.setAttribute('tabindex', '-1'); main.focus(); }
    });
  });
}());

// Chart tooltip: one readout per time bucket listing both series. Pointer hover, and
// keyboard: focus the chart, then ←/→, Home/End, Escape. Labels go in with textContent
// only. Every value is also in the chart's "Show as table" view.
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
    live.className = 'visually-hidden';
    live.setAttribute('aria-live', 'polite');
    wrap.appendChild(live);
    var nf = new Intl.NumberFormat(document.documentElement.lang || undefined);
    var series = [
      ['issued', svg.getAttribute('data-l-issued') || 'Issued', 'k-issued'],
      ['denied', svg.getAttribute('data-l-denied') || 'Denied', 'k-denied']
    ];
    var current = -1;
    var row = function (s, mk) {
      var r = document.createElement('div');
      r.className = 'tt-r';
      var name = document.createElement('span');
      var key = document.createElement('span');
      key.className = 'tt-k ' + s[2];
      name.appendChild(key);
      name.appendChild(document.createTextNode(s[1]));
      var val = document.createElement('b');
      val.textContent = nf.format(Number(mk.getAttribute('data-' + s[0]) || 0));
      r.appendChild(name);
      r.appendChild(val);
      return r;
    };
    var show = function (i) {
      if (i < 0 || i >= marks.length) { return null; }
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
      var hitEl = mk.querySelector('.hit') || mk;
      var hit = hitEl.getBoundingClientRect();
      var box = wrap.getBoundingClientRect();
      var half = tip.offsetWidth / 2;
      var x = Math.max(half, Math.min(box.width - half, hit.left + hit.width / 2 - box.left));
      tip.style.left = x + 'px';
      var barTop = hit.bottom;
      Array.prototype.forEach.call(mk.querySelectorAll('path,rect:not(.hit)'), function (p) { barTop = Math.min(barTop, p.getBoundingClientRect().top); });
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
    svg.setAttribute('tabindex', '0');
    svg.addEventListener('focus', function () { var mk = show(current >= 0 ? current : marks.length - 1); if (mk) { live.textContent = mk.getAttribute('data-title') || ''; } });
    svg.addEventListener('blur', hide);
    svg.addEventListener('keydown', function (e) {
      var next = null;
      var newer = rtl ? 'ArrowLeft' : 'ArrowRight';
      var older = rtl ? 'ArrowRight' : 'ArrowLeft';
      if (e.key === newer) { next = current + 1; }
      if (e.key === older) { next = current - 1; }
      if (e.key === 'Home') { next = 0; }
      if (e.key === 'End') { next = marks.length - 1; }
      if (e.key === 'Escape') { hide(); return; }
      if (next === null) { return; }
      e.preventDefault();
      var mk = show(Math.max(0, Math.min(marks.length - 1, next)));
      if (mk) { live.textContent = mk.getAttribute('data-title') || ''; }
    });
  });
}());

// Card filter: <input data-filter="#grid"> hides children whose data-q lacks the text.
(function () {
    document.querySelectorAll('input[data-filter]').forEach(function (input) {
        var grid = document.querySelector(input.getAttribute('data-filter'));
        if (!grid) { return; }
        var empty = input.parentNode.querySelector('[data-filter-empty]');
        input.addEventListener('input', function () {
            var q = input.value.trim().toLowerCase();
            var shown = 0;
            Array.prototype.forEach.call(grid.children, function (el) {
                var hit = q === '' || (el.getAttribute('data-q') || '').indexOf(q) !== -1;
                el.hidden = !hit;
                if (hit) { shown++; }
            });
            if (empty) { empty.hidden = shown !== 0; }
        });
    });
}());
