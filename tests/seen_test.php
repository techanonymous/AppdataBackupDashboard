<?php
require __DIR__ . '/harness.php';
require __DIR__ . '/fixture.php';
require_once ABD_PLUGIN . '/include/view.php';

$dir = sys_get_temp_dir() . '/abd-seen-' . getmypid();
@mkdir($dir, 0777, true);
$file = "$dir/seen.json";
$now = mktime(12, 32, 0, 12, 14, 2026);

// ---- model build: everything is a fresh sighting and the store is written
[$env, $root] = fx_build();
$env['seen_file'] = $file;
$m = abd_build_model($env);
ok(count($m['issues']) > 2, 'fixture has issues');
foreach ($m['issues'] as $i) {
    if (($i['key'] ?? '') === 'running') continue;
    eq($i['seen_first'] ?? null, $now, $i['key'] . ' first seen at build time');
}
ok(is_file($file), 'first build writes seen.json');
$store = abd_read_seen($file);
$want = array_column($m['issues'], 'fp');
$want = array_values(array_filter($want, fn($f) => $f !== abd_issue_fp(['key' => 'running', 'sev' => 'warning'])));
sort($want); $got = array_keys($store); sort($got);
eq($got, $want, 'store holds one entry per current issue');
$html = abd_render_page($m);
ok(!str_contains($html, 'Seen since'), 'issues first seen today carry no date');

// ---- a rebuild a day later keeps first-seen and touches last-seen
$env2 = $env;
$env2['now'] = $now + 86400;
$env2['seen'] = $store;
$m2 = abd_build_model($env2);
foreach ($m2['issues'] as $i) {
    if (($i['key'] ?? '') === 'running') continue;
    if (!isset($store[$i['fp']])) continue;   // appeared only later: a new sighting by definition
    eq($i['seen_first'] ?? null, $now, $i['key'] . ' first seen survives a rebuild');
}
$html2 = abd_render_page($m2);
ok(str_contains($html2, 'Seen since ' . date('j M', $now)), 'ongoing issue shows its first-seen date');
$store2 = abd_read_seen($file);
$fp = array_values(array_filter($m['issues'], fn($i) => str_starts_with($i['key'], 'gap-')))[0]['fp'];
eq((int) $store2[$fp]['last'], $now + 86400, 'last-seen touched after the 12 h window');

// ---- direct calls for the edge rules
$ufp = abd_issue_fp(['key' => 'unbacked-folders', 'sev' => 'warning']);
$issue = ['key' => 'unbacked-folders', 'sev' => 'warning', 'title' => 'Appdata folders not in any backup', 'fp' => $ufp];

// an ongoing issue (last-seen 1 h ago) keeps first-seen and writes nothing
file_put_contents($file, json_encode(['seen' => [$ufp => ['first' => $now - 5 * 86400, 'last' => $now - 3600, 'title' => 'x']]]) . "\n");
$before = file_get_contents($file);
[$a, , $s] = abd_track_seen([$issue], [], abd_read_seen($file), $now, $file);
eq($a[0]['seen_first'], $now - 5 * 86400, 'ongoing issue keeps its first-seen date');
eq(file_get_contents($file), $before, 'no flash write inside the 12 h touch window');

// absent for two weeks, then back: a new sighting
$store3 = [$ufp => ['first' => $now - 40 * 86400, 'last' => $now - 20 * 86400, 'title' => 'x']];
[, , $s3] = abd_track_seen([$issue], [], $store3, $now, null);
eq($s3[$ufp]['first'], $now, 'back after 14+ days absent counts as new');

// entries untouched for 90 days are pruned
$store4 = [$ufp => ['first' => $now - 5 * 86400, 'last' => $now - 3600, 'title' => 'x'],
           'deadbeef0000' => ['first' => $now - 91 * 86400, 'last' => $now - 91 * 86400, 'title' => 'old']];
[, , $s4] = abd_track_seen([$issue], [], $store4, $now, null);
ok(!isset($s4['deadbeef0000']), 'stale entry pruned after 90 days');

// the transient "running" issue is never recorded
$r = ['key' => 'running', 'sev' => 'info', 'title' => 'Backup running', 'fp' => abd_issue_fp(['key' => 'running', 'sev' => 'info'])];
[$ra, , $s5] = abd_track_seen([$r], [], [], $now, null);
ok(!isset($ra[0]['seen_first']), 'running issue carries no seen_first');
eq($s5, [], 'running issue is not recorded');

// acknowledged issues are tracked too
$ackIssue = ['key' => 'verify-off', 'sev' => 'warning', 'title' => 'Archive verification is off',
             'fp' => $f2 = abd_issue_fp(['key' => 'verify-off', 'sev' => 'warning']), 'acked_at' => $now - 86400];
[, $ak, $s6] = abd_track_seen([], [$ackIssue], [], $now, null);
eq($ak[0]['seen_first'], $now, 'acknowledged issue is tracked');

fx_cleanup($root);
exec('rm -rf ' . escapeshellarg($dir));
done();
