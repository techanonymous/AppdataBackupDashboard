<?php
require __DIR__ . '/harness.php';
require __DIR__ . '/fixture.php';
require_once ABD_PLUGIN . '/include/view.php';

function keys(array $m): array { return array_column($m['issues'], 'sev', 'key'); }

// ---- the cube fixture as collected on 14 Dec 2026
[$env, $root] = fx_build();
$m = abd_build_model($env);
fx_cleanup($root);
eq($m['status']['level'], 'warning', 'overall warning');
eq($m['status']['headline'], 'Attention needed', 'headline');
eq(count($m['sets']), 5, 'five sets');
eq($m['sets'][0]['type'], 'Scheduled', 'newest is scheduled');
eq($m['sets'][2]['type'], 'Manual', '12 Dec 14:17 is manual');
eq($m['sets'][0]['state'], 'ok', 'newest ok');
eq($m['schedule']['desc'], 'Daily 01:00', 'schedule');
eq(date('Y-m-d H:i', $m['schedule']['next']), '2026-12-15 01:00', 'next run');
$k = keys($m);
eq($k['verify-off'] ?? null, 'warning', 'verify off warning');
eq($k['gap-20261205-20261212'] ?? null, 'warning', '5→12 Dec gap, keyed by its dates');
eq($k['unbacked-folders'] ?? null, 'warning', 'unbacked folders');
eq($k['flash-loose'] ?? null, 'info', 'loose flash zips');
eq($k['vm-meta'] ?? null, 'info', 'vm meta');
eq($k['downtime'] ?? null, 'info', 'Strata downtime');
eq($k['empty-archives'] ?? null, 'info', 'empty archives');
eq($k['not-backed-up'] ?? null, 'warning', 'newapp not backed up');
ok(!isset($k['stale']), 'not stale');
ok(!isset($k['last-failed']), 'not failed');
eq($m['coverage']['cat']['stoponly'], ['dawarich_sidekiq', 'photon'], 'stop-only');
eq($m['coverage']['cat']['novolume'], ['beszel-agent', 'immich_server', 'rreading-glasses'], 'no volumes');
eq($m['coverage']['cat']['missing'], ['newapp'], 'missing');
eq(array_column($m['coverage']['unbacked'], 'name'), ['claude-code', 'model-trials'], 'unbacked folder names');
eq(array_column($m['coverage']['stoponly_data'], 'name'), ['photon'], 'photon data uncovered');
ok(isset($m['coverage']['external']['/mnt/cache-warm/immich']), 'immich library listed as external');
ok(!isset($m['coverage']['external']['/var/run/docker.sock']), 'docker.sock filtered');
eq($m['latest']['rows'][0]['name'], 'Strata', 'largest first');
eq($m['latest']['rows'][0]['appdata'], 188.2e9, 'appdata size from du cache');
eq($m['verification']['checksum_lines'], 12, 'checksum lines');

// ---- container updates (Arkive was updated in the 14 Dec fixture run)
$ur = $m['updates']['latest_run'];
eq($ur['updated'], ['Arkive'], 'updated containers');
eq($ur['missed'], [], 'nothing missed');
eq($m['updates']['latest'][0]['name'], 'Arkive', 'latest update row');
ok($m['updates']['latest'][0]['at'] !== null, 'install time parsed');
ok(!isset(keys($m)['update-missed']), 'no missed-update issue');
$page = abd_render_page($m);
ok(str_contains($page, 'id="abd-sec-updates"'), 'updates section rendered');
ok(str_contains($page, 'data-abd-jump="abd-sec-updates"'), 'updates card links to section');
ok((bool) preg_match('/Largest containers · \d{1,2} Dec run/', $page), 'largest-containers heading names the run');
eq(substr_count($page, 'class="abd-sortbtn"') % 7, 0, 'all 7 headings sortable in each table');
ok(substr_count($page, 'class="abd-sortbtn"') >= 7, 'sort buttons present');
ok(str_contains($page, 'aria-sort="descending"'), 'archive column marked as current sort');
// planned but never confirmed -> warning
$m2 = $m;
$m2['updates']['latest_run']['missed'] = ['sonarr'];
$k2 = array_column(abd_issues($m2, [], time()), 'sev', 'key');
eq($k2['update-missed'] ?? null, 'warning', 'missed update warns');
eq($m['runway']['target'], 30, 'retention target 30 sets');
eq($m['runway']['fits'], true, 'fits with fixture sizes');
eq(count($m['days']), 30, '30 calendar days');
eq(end($m['days'])['kind'], 'scheduled', 'today scheduled');
eq($m['days'][19]['kind'], 'manual', '4 Dec manual');
eq($m['days'][20]['kind'], 'manual', '5 Dec manual');
eq($m['days'][21]['kind'], 'none', '6 Dec nothing');

// Page and tile render without notices; values are escaped.
$html = abd_render_page($m);
ok(str_contains($html, 'Backup Dashboard') && str_contains($html, 'Issues &amp; recommendations'), 'page renders');
ok(str_contains($html, 'ab_20261214_010001'), 'set listed');
ok(!str_contains($html, '<script'), 'no script in page body');
$tile = abd_render_tile_body($m);
ok(str_contains($tile, 'Last backup'), 'tile renders');

// ---- the real cube numbers: 348 GB sets with 4.83 TB free -> retention does not fit
[$env, $root] = fx_build();
$env['disk']['free'] = 4713399520 * 1024;
$scale = 347.9e9 / 184.3e9;
foreach (glob("$root/backups/ab_*/*.tar.zst") as $f) { $s = filesize($f); $h = fopen($f, 'r+'); ftruncate($h, (int) ($s * $scale)); fclose($h); }
$m = abd_build_model($env);
fx_cleanup($root);
$k = keys($m);
eq($k['retention-fit'] ?? null, 'critical', 'retention will not fit → critical');
eq($m['status']['level'], 'critical', 'overall critical');
ok($m['runway']['sets_left'] >= 13 && $m['runway']['sets_left'] <= 14, 'about 13-14 more sets: ' . $m['runway']['sets_left']);
ok(str_contains($m['status']['summary'], 'but backup share will fill'), 'summary explains: ' . $m['status']['summary']);
ok(!array_filter(array_keys($k), fn($x) => str_starts_with($x, 'dest-full')), 'no duplicate dest-full warning when runway fails');

// ---- a failed newest run
[$env, $root] = fx_build(['latest_log' => fn($l) => $l . "[14.12.2026 02:31:30][❌][Main] Archive for Strata could not be written\n"]);
$m = abd_build_model($env);
fx_cleanup($root);
eq($m['latest']['state'], 'failed', 'failed state from error line');
eq(keys($m)['last-failed'] ?? null, 'critical', 'last failed critical');
ok(str_starts_with($m['status']['summary'], "Last night's backup failed"), 'failed summary');

// ---- only the image update failed: run is ok, containers get a warning each
[$env, $root] = fx_build(['latest_log' => fn($l) => $l . "[14.12.2026 02:40:00][❌][prowlarr] Updating 'prowlarr' may have failed: it still runs the same image and Unraid still lists an update for it. Either the pull failed before it began (is the registry reachable?) or the registry published a newer image during the update.\n"]);
$m = abd_build_model($env);
fx_cleanup($root);
eq($m['latest']['state'], 'ok', 'update-only error keeps the set ok');
eq(keys($m)['update-failed-prowlarr'] ?? null, 'warning', 'update failure warns');
ok(!isset(keys($m)['last-failed']), 'update-only error is not last-failed');
ok(!str_starts_with($m['status']['summary'], "Last night's backup failed"), 'summary does not call it failed');

// ---- Appdata Backup's own marker fails the run even with no ❌ lines
[$env, $root] = fx_build(['latest_log' => fn($l) => $l . "[14.12.2026 02:35:00][⚠️][Main] An error occurred during backup! RETENTION WILL NOT BE CHECKED! Please review the log. If you need further assistance, ask in the support forum.\n"]);
$m = abd_build_model($env);
fx_cleanup($root);
eq($m['latest']['state'], 'failed', 'AB marker fails the run');
eq(keys($m)['last-failed'] ?? null, 'critical', 'marker run is critical');
$byk = array_column($m['issues'], null, 'key');
ok(str_contains($byk['last-failed']['body'] ?? '', 'skipped retention'), 'critical mentions skipped retention');

// ---- interrupted run (no DONE, nothing running)
[$env, $root] = fx_build(['latest_log' => fn($l) => preg_replace('/^.*(DONE!|❤️).*$\n?/mu', '', $l)]);
$m = abd_build_model($env);
fx_cleanup($root);
eq($m['latest']['state'], 'incomplete', 'incomplete');
eq(keys($m)['last-incomplete'] ?? null, 'critical', 'incomplete critical');

// ---- running now
[$env, $root] = fx_build(['latest_log' => fn($l) => preg_replace('/^.*(DONE!|❤️).*$\n?/mu', '', $l), 'env' => ['running' => true]]);
$m = abd_build_model($env);
fx_cleanup($root);
eq($m['latest']['state'], 'running', 'running');
eq(keys($m)['running'] ?? null, 'info', 'running info');

// ---- stale: three days without a run
[$env, $root] = fx_build(['now' => mktime(12, 0, 0, 12, 17, 2026)]);
$m = abd_build_model($env);
fx_cleanup($root);
eq(keys($m)['stale'] ?? null, 'critical', 'stale after 3 days');

// ---- no checksums written
[$env, $root] = fx_build(['no_checksums' => true]);
$m = abd_build_model($env);
fx_cleanup($root);
eq(count($m['verification']['sets_without_checksums']), 5, 'all sets lack checksums');
eq(keys($m)['checksums-missing'] ?? null, 'warning', 'missing checksums warning');

// ---- Docker stopped: coverage falls back to config + log
[$env, $root] = fx_build(['env' => ['docker' => null]]);
$m = abd_build_model($env);
fx_cleanup($root);
ok(!$m['coverage']['docker'], 'docker flag false');
ok(in_array('Strata', $m['coverage']['cat']['archived'], true), 'archived from log');

// ---- system paths never count as uncovered data
foreach (['/var/log', '/var/lib/docker/containers', '/var/run/docker.sock', '/etc/localtime', '/mnt', '/dev/dri'] as $p) ok(abd_noise_path($p), "noise: $p");
foreach (['/mnt/user/media', '/mnt/cache-warm/immich', '/var/lib/data'] as $p) ok(!abd_noise_path($p), "data: $p");

// ---- clickable stat cards
[$pe, $pr] = fx_build();
$html = abd_render_page(abd_build_model($pe));
fx_cleanup($pr);
foreach (['abd-sec-sets', 'abd-sec-largest', 'abd-sec-dest', 'abd-sec-coverage'] as $id) {
    ok(str_contains($html, 'id="' . $id . '"') && str_contains($html, 'data-abd-jump="' . $id . '"'), "card or link jumps to $id");
}
ok((bool) preg_match('#Archived in the last set \(\d+\)</strong></td><td>[^<]*Strata#', $html), 'coverage table lists archived containers');
ok(str_contains($html, 'Stopped but not archived (2)'), 'stop-only label with count');
ok((bool) preg_match('#No volumes – nothing to back up \(\d+\)#u', $html), 'no-volume label with count');
ok(!str_contains($html, 'abd-info-'), 'no pop-up pane');

// ---- asset cache-busting follows content, not mtime
require_once ABD_PLUGIN . '/include/cache.php';
ok((bool) preg_match('/^[0-9a-f]{10}$/', abd_asset_ver('css/abd.css')), 'css version is a content hash');
ok(abd_asset_ver('css/abd.css') !== abd_asset_ver('js/abd.js'), 'css and js versions differ');
foreach (['page.php', 'tile.php'] as $f) ok(!str_contains(file_get_contents(ABD_PLUGIN . "/include/$f"), 'filemtime'), "$f doesn't version assets by mtime");

// ---- running check: a fake /proc, and a shell mentioning the path must not count
$proc = sys_get_temp_dir() . '/abd-proc-' . getmypid();
$mk = function (int $pid, array $args) use ($proc) { @mkdir("$proc/$pid", 0777, true); file_put_contents("$proc/$pid/cmdline", implode("\0", $args) . "\0"); };
$mk(101, ['sh', '-c', "pgrep -f 'appdata.backup/scripts/backup.php'"]);
$mk(102, ['grep', 'appdata.backup/scripts/backup.php']);
ok(!abd_backup_running($proc), 'not running: only shells/grep mention the script');
$mk(103, ['/usr/bin/php', '/usr/local/emhttp/plugins/appdata.backup/scripts/backup.php', 'scheduled']);
ok(abd_backup_running($proc), 'running: php backup.php');
exec('rm -rf ' . escapeshellarg($proc));

// ---- Appdata Backup not installed
$m = abd_build_model(['now' => time(), 'config' => null]);
eq($m['status']['level'], 'unknown', 'not installed');
ok(str_contains(abd_render_page($m), 'Appdata Backup not found'), 'not-installed page');
done();
