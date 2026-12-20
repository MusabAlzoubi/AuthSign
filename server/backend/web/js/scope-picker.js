// AuthSign dashboard: scope catalog cards (collapse, search, version filter) and the
// scope picker of the client form. Served as a file (CSP script-src 'self').
//
// Every catalog value is untrusted (it came from an uploaded OpenAPI file). This file
// never parses HTML: it only reads text/attributes the server already escaped and
// writes with textContent / setAttribute. The picker only edits the "scopes"
// textarea; the server validates whatever is submitted.
(function () {
  'use strict';

  var SCOPE_RE = /^[a-z0-9][a-z0-9_-]*:(read|write)$/;

  function $all(root, sel) { return Array.prototype.slice.call(root.querySelectorAll(sel)); }
  function fmt(tpl, map) {
    return String(tpl || '').replace(/%([a-z])/g, function (m, k) { return Object.prototype.hasOwnProperty.call(map, k) ? String(map[k]) : m; });
  }
  function moduleOf(scope) { var i = scope.lastIndexOf(':'); return i < 0 ? '' : scope.slice(0, i); }

  // Does the selection grant `required`? Same rule as AuthSign\Scope\Scope::grants().
  function grants(sel, required) {
    if (!required) { return true; }
    if (sel[required]) { return true; }
    if (required.slice(-5) === ':read') { return !!sel[required.slice(0, -5) + ':write']; }
    return false;
  }

  // ---- catalog cards ---------------------------------------------------------

  function Catalog(root) {
    var self = this;
    this.root = root;
    this.mods = $all(root, '.sc-mod').map(function (sec) {
      var btn = sec.querySelector('.sc-tg');
      var body = sec.querySelector('.sc-body');
      var rows = $all(sec, '.op').map(function (li) {
        return { el: li, scope: li.getAttribute('data-scope') || '', v: li.getAttribute('data-v') || '', text: (li.textContent || '').toLowerCase() };
      });
      var m = { el: sec, key: sec.getAttribute('data-module') || '', name: sec.getAttribute('data-name') || '', btn: btn, body: body, rows: rows, open: false };
      btn.addEventListener('click', function () { self.setOpen(m, !m.open); m.userOpen = m.open; });
      return m;
    });
    this.q = root.querySelector('.sc-q');
    this.v = root.querySelector('.sc-v');
    this.none = root.querySelector('.sc-none');
    var tools = root.querySelector('.sc-tools');
    if (tools) { tools.hidden = false; }
    this.mods.forEach(function (m) { self.setOpen(m, false); });
    var timer = null;
    if (this.q) {
      this.q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { self.filter(); }, 120); });
      this.q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); self.filter(); } });
    }
    if (this.v) { this.v.addEventListener('change', function () { self.filter(); }); }
    var ex = root.querySelector('.sc-expand');
    var co = root.querySelector('.sc-collapse');
    if (ex) { ex.addEventListener('click', function () { self.visible().forEach(function (m) { self.setOpen(m, true); m.userOpen = true; }); }); }
    if (co) { co.addEventListener('click', function () { self.mods.forEach(function (m) { self.setOpen(m, false); m.userOpen = false; }); }); }
  }

  Catalog.prototype.setOpen = function (m, open) {
    m.open = open;
    m.body.hidden = !open;
    m.btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    m.el.classList.toggle('open', open);
  };

  Catalog.prototype.visible = function () { return this.mods.filter(function (m) { return !m.el.hidden; }); };

  Catalog.prototype.filter = function () {
    var self = this;
    var q = this.q ? this.q.value.trim().toLowerCase() : '';
    var v = this.v ? this.v.value : '';
    var shown = 0;
    this.mods.forEach(function (m) {
      var nameHit = q !== '' && (m.key.indexOf(q) >= 0 || m.name.indexOf(q) >= 0);
      var rowsShown = 0;
      var rowHit = false;
      m.rows.forEach(function (r) {
        var ok = (v === '' || r.v === v) && (q === '' || nameHit || r.text.indexOf(q) >= 0);
        if (ok && q !== '' && !nameHit) { rowHit = true; }
        r.el.hidden = !ok;
        if (ok) { rowsShown++; }
      });
      m.el.hidden = rowsShown === 0;
      if (rowsShown > 0) { shown++; }
      // A search that matched endpoints (not the module name) opens the card to show them.
      self.setOpen(m, rowHit ? true : !!m.userOpen);
    });
    if (this.none) { this.none.hidden = shown > 0; }
  };

  // ---- picker ------------------------------------------------------------------

  function Picker(box, catalog) {
    var self = this;
    this.box = box;
    this.catalog = catalog;
    this.area = document.getElementById(box.getAttribute('data-target'));
    this.max = parseInt(box.getAttribute('data-max'), 10) || 200;
    this.t = function (k) { return box.getAttribute('data-t-' + k) || ''; };
    this.chips = box.querySelector('.sc-chips');
    this.cover = box.querySelector('.sc-cover');
    this.msg = box.querySelector('.sc-msg');
    this.custom = box.querySelector('.sc-custom');
    this.known = Object.create(null); // no prototype: "constructor", "__proto__" … are plain keys (QA-SP-05)
    catalog.mods.forEach(function (m) { self.known[m.key] = true; });
    this.order = [];
    this.sel = Object.create(null);
    (this.area.value || '').split(/\s+/).forEach(function (s) { if (s !== '') { self.add(s.toLowerCase(), true); } });

    // Swap the textarea for the picker. The textarea stays in the form (hidden) and is what gets submitted.
    var fallback = this.area.closest('.sc-fallback');
    if (fallback) { fallback.hidden = true; }
    box.hidden = false;
    var label = document.getElementById('scopes-label');
    if (label && catalog.q) { label.setAttribute('for', catalog.q.id); }

    $all(box, '.sc-sw input[type=checkbox]').forEach(function (cb) {
      cb.addEventListener('change', function () { self.toggle(cb.getAttribute('data-scope') || '', cb.checked); });
    });
    box.querySelector('.sc-allread').addEventListener('click', function () {
      catalog.visible().forEach(function (m) { self.add(m.key + ':read'); });
      self.render();
    });
    box.querySelector('.sc-clear').addEventListener('click', function () {
      self.order = []; self.sel = Object.create(null); self.render();
    });
    var addBtn = box.querySelector('.sc-add');
    var addCustom = function () {
      var s = (self.custom.value || '').trim().toLowerCase();
      if (!SCOPE_RE.test(s)) { self.say(self.t('bad'), true); self.custom.focus(); return; }
      if (!self.sel[s] && self.order.length >= self.max) { self.say(self.t('limit'), true); return; }
      self.add(s);
      self.custom.value = '';
      self.say(fmt(self.t('added'), { s: s }), false);
      self.render();
    };
    addBtn.addEventListener('click', addCustom);
    this.custom.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addCustom(); } });
    this.render();
  }

  Picker.prototype.say = function (text, bad) {
    this.msg.textContent = text;
    this.msg.classList.toggle('bad', !!bad);
  };

  Picker.prototype.add = function (s, raw) {
    if (this.sel[s]) { return; }
    if (!raw && this.order.length >= this.max) { this.say(this.t('limit'), true); return; }
    this.sel[s] = true;
    this.order.push(s);
  };

  Picker.prototype.remove = function (s) {
    if (!this.sel[s]) { return; }
    delete this.sel[s];
    this.order = this.order.filter(function (x) { return x !== s; });
  };

  Picker.prototype.toggle = function (scope, on) {
    if (on) {
      this.add(scope);
      if (scope.slice(-6) === ':write') { this.add(moduleOf(scope) + ':read'); } // write implies read
    } else {
      this.remove(scope);
    }
    this.render();
  };

  Picker.prototype.render = function () {
    var self = this;
    var sorted = this.order.slice().sort();
    this.area.value = sorted.join(' ');

    // Chips (text only).
    while (this.chips.firstChild) { this.chips.removeChild(this.chips.firstChild); }
    if (sorted.length === 0) {
      var none = document.createElement('span');
      none.className = 'muted small';
      none.textContent = this.t('none');
      this.chips.appendChild(none);
    }
    sorted.forEach(function (s) {
      var valid = SCOPE_RE.test(s);
      var known = valid && !!self.known[moduleOf(s)];
      var chip = document.createElement('span');
      chip.className = 'chip' + (!valid ? ' bad' : (!known ? ' warn' : ''));
      if (!valid) { chip.title = self.t('invalid'); } else if (!known) { chip.title = self.t('unknown'); }
      var text = document.createElement('span');
      text.textContent = s;
      chip.appendChild(text);
      if (!known) {
        var note = document.createElement('span');
        note.className = 'chip-note';
        note.textContent = valid ? self.t('unknown') : self.t('invalid');
        chip.appendChild(note);
      }
      var x = document.createElement('button');
      x.type = 'button';
      x.className = 'chip-x';
      x.setAttribute('aria-label', fmt(self.t('remove'), { s: s }));
      x.textContent = '×';
      x.addEventListener('click', function () {
        self.remove(s);
        self.render();
        var next = self.chips.querySelector('.chip-x');
        if (next) { next.focus(); }
      });
      chip.appendChild(x);
      self.chips.appendChild(chip);
    });

    // Toggles, covered rows and the summary line.
    var endpoints = 0;
    var modules = 0;
    this.catalog.mods.forEach(function (m) {
      var r = m.el.querySelector('input[data-scope$=":read"]');
      var w = m.el.querySelector('input[data-scope$=":write"]');
      var hasW = !!self.sel[m.key + ':write'];
      if (w) { w.checked = hasW; }
      if (r) {
        r.checked = hasW || !!self.sel[m.key + ':read'];
        r.disabled = hasW;
        var implied = r.parentNode.querySelector('.sc-implied');
        if (implied) { implied.hidden = !hasW; }
      }
      var n = 0;
      m.rows.forEach(function (row) {
        var on = grants(self.sel, row.scope);
        row.el.classList.toggle('on', on);
        if (on) { n++; }
      });
      m.el.classList.toggle('picked', n > 0);
      endpoints += n;
      if (n > 0) { modules++; }
    });
    this.cover.textContent = fmt(this.t('cover'), { n: endpoints, m: modules });
  };

  function init() {
    $all(document, '.sc').forEach(function (root) {
      var cat = new Catalog(root);
      var box = root.closest('.sc-picker');
      if (box && root.getAttribute('data-sc') === 'pick') { new Picker(box, cat); }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
}());
