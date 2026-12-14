/* Appdata Backup Dashboard: refresh the page body over AJAX and start the
   optional checksum check. No framework; runs inside Unraid's webGui. */
(function () {
  'use strict';
  var root = document.getElementById('abd-root');
  if (!root) return;
  var base = '/plugins/AppdataBackupDashboard/';
  var timer = null;
  var openPane = null; // stays open across auto-refreshes

  function showPane(id) {
    openPane = id;
    root.querySelectorAll('[data-abd-pane]').forEach(function (c) {
      c.setAttribute('aria-expanded', c.getAttribute('data-abd-pane') === id ? 'true' : 'false');
    });
    root.querySelectorAll('.abd-info').forEach(function (p) {
      p.hidden = p.id !== 'abd-info-' + id;
    });
  }

  function jump(id) {
    var el = document.getElementById(id);
    if (!el) return;
    el.scrollIntoView({ behavior: 'smooth', block: 'start' });
    el.classList.remove('abd-flash');
    void el.offsetWidth;
    el.classList.add('abd-flash');
  }

  function activate(t) {
    var card = t.closest('[data-abd-pane]');
    if (card) { var id = card.getAttribute('data-abd-pane'); showPane(openPane === id ? null : id); return true; }
    if (t.closest('[data-abd-close]')) { showPane(null); return true; }
    var j = t.closest('[data-abd-jump]');
    if (j) { jump(j.getAttribute('data-abd-jump')); return true; }
    return false;
  }

  // Delegated, so it keeps working after the body is replaced on refresh.
  root.addEventListener('click', function (e) { if (activate(e.target)) e.preventDefault(); });
  root.addEventListener('keydown', function (e) {
    if ((e.key === 'Enter' || e.key === ' ') && e.target.matches('[data-abd-pane],[data-abd-jump]')) {
      e.preventDefault(); activate(e.target);
    } else if (e.key === 'Escape' && openPane) { showPane(null); }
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
        return r.text().then(function (t) { return { ok: r.ok, text: t, running: running }; });
      })
      .then(function (res) {
        if (!res.ok) throw new Error(res.text || 'HTTP error');
        root.innerHTML = res.text;
        if (openPane) showPane(openPane);
        bind();
        schedule(res.running);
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

  function bind() {
    var r = document.getElementById('abd-refresh');
    if (r) r.addEventListener('click', function () { load(true); });
    var v = document.getElementById('abd-verify');
    if (v) v.addEventListener('click', function () { verify(v); });
  }

  bind();
  load(false);
})();
