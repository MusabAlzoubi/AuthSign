// AuthSign dashboard: the scope catalog list (collapse, search, filters) and the
// permission picker of the client form. Served as a file (CSP script-src 'self').
//
// Every catalog value is untrusted (it came from an uploaded OpenAPI file). This file
// never parses HTML: it only reads text/attributes the server already escaped and
// writes with textContent / createElement / setAttribute. The picker only edits the
// "scopes" textarea; the server validates whatever is submitted.
//
// Scope kinds (same rules as AuthSign\Scope\Scope):
//   module scope   "module:read" | "module:write"   (write implies read)
//   endpoint scope "module/controller/action"       (the guard route key: that action only)
(function () {
  'use strict';

  var MOD_RE = /^[a-z0-9][a-z0-9_-]*:(read|write)$/;
  var EP_RE = /^[a-z0-9_-]+(\/[a-z0-9_-]+)+$/;
  var EP_MAX = 190;
  var READ = dict();
  READ.GET = true; READ.HEAD = true; READ.OPTIONS = true;

  // Lookup maps have no prototype: "constructor", "__proto__" … are plain keys (QA-SP-05).
  function dict() { return Object.create(null); }
  function $all(root, sel) { return Array.prototype.slice.call(root.querySelectorAll(sel)); }
  function fmt(tpl, map) {
    return String(tpl || '').replace(/%([a-z])/g, function (m, k) { return Object.prototype.hasOwnProperty.call(map, k) ? String(map[k]) : m; });
  }
  function isMod(s) { return MOD_RE.test(s); }
  function isEp(s) { return s.length <= EP_MAX && EP_RE.test(s); }
  function moduleOf(scope) { var i = scope.lastIndexOf(':'); return i < 0 ? '' : scope.slice(0, i); }

  // Does the selection grant `required`? Same rule as AuthSign\Scope\Scope::grants().
  function grants(sel, required) {
    if (!required) { return true; }
    if (sel[required]) { return true; }
    if (required.slice(-5) === ':read') { return !!sel[required.slice(0, -5) + ':write']; }
    return false;
  }
  // Same rule as Scope::grantsRoute(): the module scope, or the exact endpoint scope.
  function reaches(sel, row) { return grants(sel, row.scope) || (row.ep !== '' && !!sel[row.ep]); }

  // Replace an element's text by the same text with every match of q wrapped in <mark>.
  function highlight(t, q) {
    var el = t.el;
    while (el.firstChild) { el.removeChild(el.firstChild); }
    if (q === '') { el.textContent = t.orig; return; }
    var lower = t.lower;
    var at = 0;
    var i = lower.indexOf(q);
    while (i >= 0) {
      if (i > at) { el.appendChild(document.createTextNode(t.orig.slice(at, i))); }
      var mk = document.createElement('mark');
      mk.textContent = t.orig.slice(i, i + q.length);
      el.appendChild(mk);
      at = i + q.length;
      i = lower.indexOf(q, at);
    }
    if (at < t.orig.length) { el.appendChild(document.createTextNode(t.orig.slice(at))); }
  }
  function texts(root, sels) {
    var out = [];
    sels.forEach(function (sel) {
      var el = root.querySelector(sel);
      if (el) { var s = el.textContent || ''; out.push({ el: el, orig: s, lower: s.toLowerCase(), marked: false }); }
    });
    return out;
  }

  // ---- catalog list ------------------------------------------------------------

  function Catalog(root) {
    var self = this;
    this.root = root;
    this.t = function (k) { return root.getAttribute('data-t-' + k) || ''; };
    this.picker = null;
    this.f = 'all';
    this.mods = $all(root, '.sc-mod').map(function (sec) {
      var m = {
        el: sec, key: sec.getAttribute('data-module') || '', name: sec.getAttribute('data-name') || '',
        btn: sec.querySelector('.sc-tg'), body: sec.querySelector('.sc-body'), open: false, userOpen: false,
        all: sec.querySelector('.sc-all'), of: sec.querySelector('.sc-of'),
        r: sec.querySelector('.sc-sw input[data-scope$=":read"]'), w: sec.querySelector('.sc-sw input[data-scope$=":write"]'),
        texts: texts(sec, ['.sc-name']), marked: '', n: -1
      };
      m.rows = $all(sec, '.op').map(function (li) {
        var r = {
          el: li, mod: m, scope: li.getAttribute('data-scope') || '', ep: li.getAttribute('data-ep') || '',
          v: li.getAttribute('data-v') || '', method: li.getAttribute('data-m') || '',
          cb: li.querySelector('.sc-epi'), texts: texts(li, ['.p', '.s', '.rk']), marked: '', on: null, covered: null
        };
        var desc = li.querySelector('.s');
        r.hay = (r.method + ' ' + (li.textContent || '') + ' ' + r.ep + ' ' + (desc ? desc.getAttribute('title') || '' : '')).toLowerCase();
        return r;
      });
      m.btn.addEventListener('click', function () { self.setOpen(m, !m.open); m.userOpen = m.open; });
      return m;
    });
    this.q = root.querySelector('.sc-q');
    this.v = root.querySelector('.sc-v');
    this.m = root.querySelector('.sc-m');
    this.count = root.querySelector('.sc-count');
    this.none = root.querySelector('.sc-none');
    this.fbtns = $all(root, '.sc-f');
    var tools = root.querySelector('.sc-tools');
    if (tools) { tools.hidden = false; }
    this.mods.forEach(function (m) { self.setOpen(m, false); });
    var timer = null;
    if (this.q) {
      this.q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { self.filter(); }, 120); });
      this.q.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); clearTimeout(timer); self.filter(); }
        if (e.key === 'Escape' && self.q.value !== '') { e.preventDefault(); self.q.value = ''; clearTimeout(timer); self.filter(); }
      });
    }
    if (this.v) { this.v.addEventListener('change', function () { self.filter(); }); }
    if (this.m) { this.m.addEventListener('change', function () { self.filter(); }); }
    this.fbtns.forEach(function (b) { b.addEventListener('click', function () { self.setFilter(b.getAttribute('data-f') || 'all'); }); });
    var ex = root.querySelector('.sc-expand');
    var co = root.querySelector('.sc-collapse');
    if (ex) { ex.addEventListener('click', function () { self.visible().forEach(function (m) { self.setOpen(m, true); m.userOpen = true; }); }); }
    if (co) { co.addEventListener('click', function () { self.mods.forEach(function (m) { self.setOpen(m, false); m.userOpen = false; }); }); }
    this.filter();
  }

  Catalog.prototype.setOpen = function (m, open) {
    if (m.open === open && m.btn.getAttribute('aria-expanded') === (open ? 'true' : 'false')) { return; }
    m.open = open;
    m.body.hidden = !open;
    m.btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    m.el.classList.toggle('open', open);
  };

  Catalog.prototype.visible = function () { return this.mods.filter(function (m) { return !m.el.hidden; }); };

  Catalog.prototype.setFilter = function (f) {
    this.f = f;
    this.fbtns.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-f') === f ? 'true' : 'false'); });
    if (this.picker) { this.picker.syncReview(); }
    this.filter();
  };

  Catalog.prototype.passes = function (r) {
    switch (this.f) {
      case 'sel': return !!r.on;
      case 'read': return !!READ[r.method];
      case 'write': return !READ[r.method];
      case 'unlinked': return r.ep === '';
      default: return true;
    }
  };

  // Show/hide rows and modules. Only rows whose state changes are touched, so typing
  // stays smooth with ~800 endpoints.
  Catalog.prototype.filter = function () {
    var self = this;
    var q = this.q ? this.q.value.trim().toLowerCase() : '';
    var v = this.v ? this.v.value : '';
    var method = this.m ? this.m.value : '';
    var narrowed = q !== '' || this.f === 'sel' || this.f === 'unlinked';
    var rowsShown = 0;
    var modsShown = 0;
    this.mods.forEach(function (m) {
      var nameHit = q !== '' && (m.key.indexOf(q) >= 0 || m.name.indexOf(q) >= 0);
      var shown = 0;
      m.rows.forEach(function (r) {
        var ok = (v === '' || r.v === v) && (method === '' || r.method === method) && self.passes(r)
          && (q === '' || nameHit || r.hay.indexOf(q) >= 0);
        if (r.el.hidden === ok) { r.el.hidden = !ok; }
        var mark = ok ? q : '';
        if (r.marked !== mark) { r.texts.forEach(function (t) { highlight(t, mark); }); r.marked = mark; }
        if (ok) { shown++; }
      });
      var nameMark = nameHit ? q : '';
      if (m.marked !== nameMark) { m.texts.forEach(function (t) { highlight(t, nameMark); }); m.marked = nameMark; }
      if (m.el.hidden === (shown > 0)) { m.el.hidden = shown === 0; }
      if (shown > 0) { modsShown++; rowsShown += shown; }
      // Narrowing (search, selection review, not linked) opens the modules that have hits.
      self.setOpen(m, narrowed && shown > 0 ? true : !!m.userOpen);
    });
    if (this.none) { this.none.hidden = modsShown > 0; }
    if (this.count) {
      var filtered = q !== '' || this.f !== 'all' || v !== '' || method !== '';
      this.count.textContent = filtered ? fmt(this.t('count'), { n: rowsShown, m: modsShown }) : '';
    }
  };

  // ---- picker ------------------------------------------------------------------

  function Picker(box, catalog) {
    var self = this;
    this.box = box;
    this.catalog = catalog;
    catalog.picker = this;
    this.area = document.getElementById(box.getAttribute('data-target'));
    this.max = parseInt(box.getAttribute('data-max'), 10) || 200;
    this.maxLen = parseInt(box.getAttribute('data-max-len'), 10) || 4096;
    this.t = function (k) { return box.getAttribute('data-t-' + k) || ''; };
    this.chips = box.querySelector('.sc-chips');
    this.cover = box.querySelector('.sc-cover');
    this.note = box.querySelector('.sc-note');
    this.warn = box.querySelector('.sc-writewarn');
    this.msg = box.querySelector('.sc-msg');
    this.custom = box.querySelector('.sc-custom');
    this.review = box.querySelector('.sc-review');
    this.known = dict();
    this.epRows = dict();
    this.mods = dict();
    catalog.mods.forEach(function (m) {
      self.known[m.key] = true;
      self.mods[m.key] = m;
      m.rows.forEach(function (r) {
        if (r.ep !== '') { (self.epRows[r.ep] = self.epRows[r.ep] || []).push(r); }
      });
    });
    this.order = [];
    this.sel = dict();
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
    $all(box, '.sc-all').forEach(function (cb) {
      cb.addEventListener('change', function () { self.whole(cb.getAttribute('data-module') || '', cb.checked); });
    });
    $all(box, '.sc-epi').forEach(function (cb) {
      cb.addEventListener('change', function () {
        var ep = cb.getAttribute('data-ep') || '';
        if (cb.checked) { self.add(ep); } else { self.remove(ep); }
        self.render();
      });
    });
    box.querySelector('.sc-allread').addEventListener('click', function () {
      catalog.visible().forEach(function (m) { self.add(m.key + ':read'); });
      self.prune();
      self.render();
    });
    box.querySelector('.sc-clear').addEventListener('click', function () {
      self.order = []; self.sel = dict(); self.render();
    });
    if (this.review) {
      this.review.addEventListener('click', function () { catalog.setFilter(catalog.f === 'sel' ? 'all' : 'sel'); });
    }
    var addCustom = function () {
      var s = (self.custom.value || '').trim().toLowerCase();
      if (!isMod(s) && !isEp(s)) { self.say(self.t('bad'), true); self.custom.focus(); return; }
      if (!self.add(s)) { return; }
      self.custom.value = '';
      self.say(fmt(self.t('added'), { s: s }), false);
      if (isMod(s)) { self.prune(); }
      self.render();
    };
    box.querySelector('.sc-add').addEventListener('click', addCustom);
    this.custom.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addCustom(); } });
    this.render();
  }

  Picker.prototype.say = function (text, bad) {
    this.msg.textContent = text;
    this.msg.classList.toggle('bad', !!bad);
    if (bad) { this.tell(text); }
  };

  // One-shot status line (aria-live): kept for the render that follows, cleared after.
  Picker.prototype.tell = function (text) { this.note.textContent = text; this.noteFresh = true; };

  // Add a scope; false (with a message) when a limit would be exceeded.
  Picker.prototype.add = function (s, raw) {
    if (this.sel[s]) { return true; }
    if (!raw) {
      if (this.order.length >= this.max) { this.tell(this.t('limit')); return false; }
      if (this.order.join(' ').length + s.length + 1 > this.maxLen) { this.tell(this.t('limit-len')); return false; }
    }
    this.sel[s] = true;
    this.order.push(s);
    return true;
  };

  Picker.prototype.remove = function (s) {
    if (!this.sel[s]) { return; }
    delete this.sel[s];
    this.order = this.order.filter(function (x) { return x !== s; });
  };

  // Endpoint scopes that a module scope now covers on every catalog row of their route.
  Picker.prototype.prune = function () {
    var self = this;
    var gone = this.order.filter(function (s) {
      var rows = isEp(s) ? self.epRows[s] : null;
      return !!rows && rows.every(function (r) { return grants(self.sel, r.scope); });
    });
    gone.forEach(function (s) { self.remove(s); });
    if (gone.length > 0) { this.tell(fmt(this.t('pruned'), { n: gone.length, s: gone.join(', ') })); }
  };

  Picker.prototype.toggle = function (scope, on) {
    if (on) {
      if (this.add(scope) && scope.slice(-6) === ':write') { this.add(moduleOf(scope) + ':read'); } // write implies read
      this.prune();
    } else {
      this.remove(scope);
    }
    this.render();
  };

  // The tri-state module checkbox: on = the whole module (module:write, which implies
  // read); off = nothing of the module (its module scopes and its endpoint scopes).
  Picker.prototype.whole = function (key, on) {
    var self = this;
    var m = this.mods[key];
    if (!m) { return; }
    if (on) {
      this.toggle(key + ':write', true);
      return;
    }
    this.remove(key + ':read');
    this.remove(key + ':write');
    m.rows.forEach(function (r) { if (r.ep !== '') { self.remove(r.ep); } });
    this.render();
  };

  Picker.prototype.syncReview = function () {
    if (this.review) { this.review.setAttribute('aria-pressed', this.catalog.f === 'sel' ? 'true' : 'false'); }
  };

  Picker.prototype.chip = function (s) {
    var self = this;
    var mod = isMod(s);
    var ep = !mod && isEp(s);
    var rows = ep ? this.epRows[s] : null;
    var known = mod ? !!this.known[moduleOf(s)] : !!rows;
    var chip = document.createElement('span');
    chip.className = 'chip' + (ep ? ' ep' : '') + (!mod && !ep ? ' bad' : (!known ? ' warn' : ''));
    if (!mod && !ep) { chip.title = this.t('invalid'); } else if (!known) { chip.title = this.t('unknown'); }
    if (rows) {
      var seen = dict();
      rows.forEach(function (r) {
        if (seen[r.method]) { return; }
        seen[r.method] = true;
        var b = document.createElement('span');
        b.className = 'chip-m m-' + r.method.toLowerCase();
        b.textContent = r.method;
        chip.appendChild(b);
      });
    }
    var text = document.createElement('span');
    text.textContent = s;
    chip.appendChild(text);
    var noteText = '';
    if (!mod && !ep) { noteText = this.t('invalid'); } else if (!known) { noteText = this.t('unknown'); } else if (rows && rows.every(function (r) { return grants(self.sel, r.scope); })) { noteText = this.t('covered-chip'); }
    if (noteText !== '') {
      var note = document.createElement('span');
      note.className = 'chip-note';
      note.textContent = noteText;
      chip.appendChild(note);
    }
    var x = document.createElement('button');
    x.type = 'button';
    x.className = 'chip-x';
    x.setAttribute('aria-label', fmt(this.t('remove'), { s: s }));
    x.textContent = '×';
    x.addEventListener('click', function () {
      self.remove(s);
      self.render();
      var next = self.chips.querySelector('.chip-x');
      if (next) { next.focus(); }
    });
    chip.appendChild(x);
    return chip;
  };

  Picker.prototype.render = function () {
    var self = this;
    var sorted = this.order.slice().sort();
    this.area.value = sorted.join(' ');
    if (!this.noteFresh) { this.note.textContent = ''; }
    this.noteFresh = false;

    // Chips (text only), grouped: modules, endpoints, invalid.
    while (this.chips.firstChild) { this.chips.removeChild(this.chips.firstChild); }
    if (sorted.length === 0) {
      var none = document.createElement('span');
      none.className = 'muted small';
      none.textContent = this.t('none');
      this.chips.appendChild(none);
    }
    var groups = [
      { key: 'modules', items: sorted.filter(isMod) },
      { key: 'endpoints', items: sorted.filter(function (s) { return !isMod(s) && isEp(s); }) },
      { key: 'invalid-group', items: sorted.filter(function (s) { return !isMod(s) && !isEp(s); }) }
    ];
    groups.forEach(function (g) {
      if (g.items.length === 0) { return; }
      var box = document.createElement('div');
      box.className = 'sc-grp';
      var h = document.createElement('span');
      h.className = 'sc-gh';
      h.textContent = fmt(self.t(g.key), { n: g.items.length });
      box.appendChild(h);
      g.items.forEach(function (s) { box.appendChild(self.chip(s)); });
      self.chips.appendChild(box);
    });

    // Toggles, tri-state, endpoint checkboxes, covered rows and the summary line.
    var endpoints = 0;
    var modules = 0;
    var tOf = this.catalog.t('of');
    this.catalog.mods.forEach(function (m) {
      var hasW = !!self.sel[m.key + ':write'];
      if (m.w) { m.w.checked = hasW; }
      if (m.r) {
        m.r.checked = hasW || !!self.sel[m.key + ':read'];
        m.r.disabled = hasW;
        var implied = m.r.parentNode.querySelector('.sc-implied');
        if (implied) { implied.hidden = !hasW; }
      }
      var n = 0;
      m.rows.forEach(function (row) {
        var on = reaches(self.sel, row);
        if (row.on !== on) { row.el.classList.toggle('on', on); row.on = on; }
        if (on) { n++; }
        if (row.cb) {
          var covered = grants(self.sel, row.scope);
          row.cb.checked = covered || !!self.sel[row.ep];
          if (row.covered !== covered) {
            row.cb.disabled = covered;
            var by = self.sel[row.scope] ? row.scope : moduleOf(row.scope) + ':write';
            var label = row.cb.getAttribute('data-label') || '';
            var why = covered ? fmt(self.t('covered'), { s: by }) : '';
            row.cb.parentNode.title = why;
            row.cb.setAttribute('aria-label', covered ? label + ' — ' + why : label);
            row.covered = covered;
          }
        }
      });
      if (m.n !== n) {
        if (m.all) {
          m.all.checked = n > 0 && n === m.rows.length;
          m.all.indeterminate = n > 0 && n < m.rows.length;
        }
        if (m.of) { m.of.textContent = fmt(tOf, { x: n, y: m.rows.length }); }
        m.el.classList.toggle('picked', n > 0);
        m.n = n;
      }
      endpoints += n;
      if (n > 0) { modules++; }
    });
    this.cover.textContent = fmt(this.t('cover'), { n: endpoints, m: modules });

    // Warn when the selection lets the client change data.
    var writes = sorted.filter(function (s) {
      if (s.slice(-6) === ':write' && isMod(s)) { return true; }
      var rows = isEp(s) ? self.epRows[s] : null;
      return !!rows && rows.some(function (r) { return r.scope.slice(-6) === ':write'; });
    });
    this.warn.hidden = writes.length === 0;
    this.warn.textContent = writes.length === 0 ? '' : '⚠ ' + fmt(this.t('write'), { n: writes.length });

    if (this.catalog.f === 'sel') { this.catalog.filter(); }
  };

  function init() {
    var first = null;
    $all(document, '.sc').forEach(function (root) {
      var cat = new Catalog(root);
      if (!first) { first = cat; }
      var box = root.closest('.sc-picker');
      if (box && root.getAttribute('data-sc') === 'pick') { new Picker(box, cat); }
    });
    // "/" focuses the search (unless the user is typing somewhere).
    if (first && first.q) {
      document.addEventListener('keydown', function (e) {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) { return; }
        var t = e.target;
        var tag = t && t.tagName ? t.tagName.toLowerCase() : '';
        if (tag === 'input' || tag === 'textarea' || tag === 'select' || (t && t.isContentEditable)) { return; }
        e.preventDefault();
        first.q.focus();
        first.q.select();
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
}());
