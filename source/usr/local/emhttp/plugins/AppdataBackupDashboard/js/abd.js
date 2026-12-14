/* Appdata Backup Dashboard: refresh the page body over AJAX and start the
   optional checksum check. No framework; runs inside Unraid's webGui. */
(function () {
  'use strict';
  var root = document.getElementById('abd-root');
  if (!root) return;
  var base = '/plugins/AppdataBackupDashboard/';
  var timer = null;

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
