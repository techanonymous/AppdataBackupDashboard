/* Appdata Backup Dashboard: refresh the page body over AJAX and start the
   optional checksum check. No framework; runs inside Unraid's webGui. */
(function () {
  'use strict';
  var root = document.getElementById('abd-root');
  if (!root) return;
  var base = '/plugins/AppdataBackupDashboard/';
  var timer = null;
  var staleTries = 0;

  function jump(id) {
    var el = document.getElementById(id);
    if (!el) return;
    el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    el.classList.remove('abd-flash');
    void el.offsetWidth;
    el.classList.add('abd-flash');
  }

  function activate(t) {
    var a = t.closest('[data-abd-ack]');
    if (a) { ack(a); return true; }
    var su = t.closest('[data-abd-setup]');
    if (su) { setup(su); return true; }
    var j = t.closest('[data-abd-jump]');
    if (j) { jump(j.getAttribute('data-abd-jump')); return true; }
    return false;
  }

  // Sortable tables. The Largest containers list is split into the first 15
  // rows and a "Show the other N" table; both are sorted as one list and then
  // refilled, 15 and the rest. Pinned rows (the flash zip) stay at the bottom.
  // The choice survives the timed refresh, which replaces the page body.
  var sortState = null;   // { col: n, dir: 'asc' | 'desc' }

  function cellVal(tr, col, type) {
    var td = tr.children[col];
    var v = td ? td.getAttribute('data-v') : null;
    if (v === null || v === '') return null;
    return type === 'num' ? parseFloat(v) : v;
  }

  function applySort(col, dir) {
    var main = root.querySelector('table[data-abd-sort="main"]');
    if (!main) return;
    var rest = root.querySelector('table[data-abd-sort="rest"]');
    var th = main.tHead.rows[0].cells[col];
    if (!th) return;
    var type = th.getAttribute('data-sort');
    var mainBody = main.tBodies[0];
    var restBody = rest ? rest.tBodies[0] : null;
    var keep = mainBody.rows.length;
    var pinned = [], rows = [];
    [mainBody, restBody].forEach(function (b) {
      if (!b) return;
      Array.prototype.slice.call(b.rows).forEach(function (r) { (r.classList.contains('abd-pin') ? pinned : rows).push(r); });
    });
    keep -= pinned.length;
    var sign = dir === 'asc' ? 1 : -1;
    rows.forEach(function (r, i) { r._abdIdx = i; });
    rows.sort(function (a, b) {
      var x = cellVal(a, col, type), y = cellVal(b, col, type);
      if (x === null && y === null) return a._abdIdx - b._abdIdx;
      if (x === null) return 1;   // blanks last either way
      if (y === null) return -1;
      var c = type === 'num' ? x - y : x.localeCompare(y, undefined, { numeric: true });
      return c !== 0 ? sign * c : a._abdIdx - b._abdIdx;
    });
    rows.forEach(function (r, i) { (i < keep || !restBody ? mainBody : restBody).appendChild(r); });
    pinned.forEach(function (r) { mainBody.appendChild(r); });
    [main, rest].forEach(function (t) {
      if (!t) return;
      Array.prototype.forEach.call(t.tHead.rows[0].cells, function (h, i) {
        var ind = h.querySelector('.abd-sortind');
        if (i === col) { h.setAttribute('aria-sort', dir === 'asc' ? 'ascending' : 'descending'); if (ind) ind.textContent = dir === 'asc' ? '▲' : '▼'; }
        else { h.removeAttribute('aria-sort'); if (ind) ind.textContent = ''; }
      });
    });
    sortState = { col: col, dir: dir };
  }

  function sortClick(btn) {
    var th = btn.closest('th');
    var col = th.cellIndex;
    var cur = th.getAttribute('aria-sort');
    // First click: biggest / longest / A-Z first. Next click flips it.
    var dir = cur === 'descending' ? 'asc' : cur === 'ascending' ? 'desc'
      : (th.getAttribute('data-sort') === 'num' ? 'desc' : 'asc');
    applySort(col, dir);
  }

  // Delegated, so it keeps working after the body is replaced on refresh.
  root.addEventListener('click', function (e) {
    var sb = e.target.closest('.abd-sortbtn');
    if (sb && root.contains(sb)) { e.preventDefault(); sortClick(sb); return; }
    if (activate(e.target)) e.preventDefault();
  });
  root.addEventListener('keydown', function (e) {
    if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('[data-abd-jump]')) {
      e.preventDefault(); activate(e.target);
    }
  });

  function schedule(running) {
    if (timer) clearTimeout(timer);
    // Only while the tab is visible: a hidden tab never polls.
    timer = setTimeout(function () {
      if (document.hidden) { schedule(running); return; }
      load(false);
    }, running ? 60000 : 600000);
  }

  function load(force) {
    var btn = document.getElementById('abd-refresh');
    if (btn) { btn.disabled = true; btn.textContent = 'Refreshing…'; }
    fetch(base + 'data.php?view=page' + (force ? '&refresh=1' : ''), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) {
        var running = r.headers.get('X-ABD-Running') === '1';
        var stale = r.headers.get('X-ABD-Stale') === '1';
        return r.text().then(function (t) { return { ok: r.ok, text: t, running: running, stale: stale }; });
      })
      .then(function (res) {
        if (!res.ok) throw new Error(res.text || 'HTTP error');
        root.innerHTML = res.text;
        bind();
        if (sortState) applySort(sortState.col, sortState.dir);
        // A stale answer means a rebuild has just started: look again soon.
        if (res.stale && staleTries < 6) { staleTries++; if (timer) clearTimeout(timer); timer = setTimeout(function () { load(false); }, 15000); }
        else { staleTries = 0; schedule(res.running); }
      })
      .catch(function (e) {
        var b = document.getElementById('abd-refresh');
        if (b) { b.disabled = false; b.textContent = 'Refresh failed, retry'; b.title = String(e && e.message || e); }
        schedule(false);
      });
  }

  function verify(btn) {
    var fd = new FormData();
    fd.append('set', btn.getAttribute('data-set') || '');
    fd.append('csrf_token', root.getAttribute('data-csrf') || (window.csrf_token || ''));
    btn.disabled = true;
    btn.textContent = 'Starting checksum check…';
    fetch(base + 'verify.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function () { setTimeout(function () { load(true); }, 1500); })
      .catch(function () { btn.disabled = false; btn.textContent = 'Could not start, retry'; });
  }

  // Acknowledge / show again. The row moves at once; the server's answer is
  // checked properly (status AND {"ok":true}), and a hung request times out,
  // so a failure always shows on the button instead of leaving it greyed out.
  // POST to a plugin endpoint and resolve with its JSON reply, or reject
  // with a readable reason (timeouts, login redirects, error replies).
  function post(file, fields) {
    var token = root.getAttribute('data-csrf') || (window.csrf_token || '');
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
    body.append('csrf_token', token);
    var ctl = window.AbortController ? new AbortController() : null;
    var t = ctl ? setTimeout(function () { ctl.abort(); }, 15000) : null;
    return fetch(base + file, {
      method: 'POST', body: body, credentials: 'same-origin', redirect: 'error',
      headers: { 'X-CSRF-Token': token, 'Accept': 'application/json' },
      signal: ctl ? ctl.signal : undefined
    }).then(function (r) {
      return r.text().then(function (txt) {
        if (t) clearTimeout(t);
        var j = null;
        try { j = JSON.parse(txt); } catch (e) { /* not JSON: login page, proxy error… */ }
        if (!r.ok || !j || j.ok !== true) {
          throw new Error((j && j.error) || ('HTTP ' + r.status + (j ? '' : ', not a JSON reply')));
        }
        return j;
      });
    }, function (e) { if (t) clearTimeout(t); throw e; });
  }

  function setup(btn) {
    btn.disabled = true;
    btn.textContent = 'Setting up…';
    post('setup.php', {})
      .then(function (j) {
        btn.textContent = j.changed && j.changed.length ? 'Done' : 'Already set up';
        btn.title = j.changed && j.changed.length
          ? 'Set ' + j.changed.join(', ') + '. Copy of the old settings: ' + j.backup
          : 'Nothing needed changing.';
        load(true);
      })
      .catch(function (e) {
        btn.disabled = false;
        btn.textContent = 'Failed, retry';
        btn.title = 'Could not set up: ' + String(e && e.message || e);
        if (window.console) console.warn('[abd] setup failed:', e);
      });
  }

  function ack(btn) {
    var doWhat = btn.getAttribute('data-abd-ack-do') || 'ack';
    btn.disabled = true;
    btn.textContent = doWhat === 'ack' ? 'Saving…' : 'Restoring…';
    post('ack.php', { fp: btn.getAttribute('data-abd-ack'), 'do': doWhat, title: btn.getAttribute('data-title') || '' })
      .then(function () {
        moveRow(btn, doWhat);
        load(false);
      })
      .catch(function (e) {
        btn.disabled = false;
        btn.textContent = 'Failed, retry';
        btn.title = 'Could not save: ' + String(e && e.message || e);
        if (window.console) console.warn('[abd] ack failed:', e);
      });
  }

  // Move an issue row between the active list and the Acknowledged list
  // straight away; the reload that follows redraws it from the server.
  function moveRow(btn, doWhat) {
    var row = btn.closest('.abd-issue');
    var list = root.querySelector('#abd-sec-issues .abd-issues');
    if (!row || !list) return;
    var det = list.querySelector('details.abd-acked');
    if (doWhat === 'ack') {
      if (!det) {
        det = document.createElement('details');
        det.className = 'abd-acked';
        det.appendChild(document.createElement('summary'));
        list.appendChild(det);
      }
      row.classList.add('abd-issue-acked');
      btn.setAttribute('data-abd-ack-do', 'unack');
      btn.textContent = 'Show again';
      det.appendChild(row);
    } else {
      row.classList.remove('abd-issue-acked');
      btn.setAttribute('data-abd-ack-do', 'ack');
      btn.textContent = 'Acknowledge';
      list.insertBefore(row, det || null);
    }
    btn.disabled = false;
    var n = det ? det.querySelectorAll('.abd-issue').length : 0;
    if (det) {
      if (n) det.querySelector('summary').textContent = 'Acknowledged (' + n + ')';
      else det.parentNode.removeChild(det);
    }
  }

  function bind() {
    var r = document.getElementById('abd-refresh');
    if (r) r.addEventListener('click', function () { load(true); });
    var v = document.getElementById('abd-verify');
    if (v) v.addEventListener('click', function () { verify(v); });
  }

  bind();
  load(false);
})();
