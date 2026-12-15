<?php
require __DIR__ . '/harness.php';
require __DIR__ . '/fixture.php';
require_once ABD_PLUGIN . '/include/view.php';

// ---- version labels
eq(abd_version_from_labels(['build_version' => 'Linuxserver.io version:- 1.41.2.9200-ls255 Build-date:- 2026-12-01T00:00:00+00:00']), ['1.41.2.9200-ls255', 'build_version'], 'linuxserver build_version');
eq(abd_version_from_labels(['org.opencontainers.image.version' => 'v2.3.0']), ['v2.3.0', 'org.opencontainers.image.version'], 'OCI version label');
eq(abd_version_from_labels(['org.opencontainers.image.version' => 'latest']), [null, null], '"latest" is not a version');
eq(abd_version_from_labels([]), [null, null], 'no labels');

// ---- docker inspect parsing
$raw = "/Arkive\tghcr.io/foo/arkive:1.2\tsha256:aaaaaaaaaaaa1111\t{\"org.opencontainers.image.version\":\"1.2.0\"}\n"
     . "/plex\tlscr.io/linuxserver/plex\tsha256:bbbbbbbbbbbb2222\t{\"build_version\":\"Linuxserver.io version:- 1.41-ls1 Build-date:- x\"}\n"
     . "/db\tregistry.local:5000/postgres@sha256:cc\tsha256:cccccccccccc3333\tnull\n";
$snap = abd_parse_versions($raw);
eq(array_keys($snap), ['Arkive', 'db', 'plex'], 'names sorted, leading slash dropped');
eq($snap['Arkive']['tag'], '1.2', 'tag');
eq($snap['plex']['tag'], 'latest', 'no tag means latest');
eq($snap['db']['tag'], 'digest', 'digest-pinned image');
eq($snap['Arkive']['id'], 'aaaaaaaaaaaa', 'short image id');
eq(abd_version_text($snap['plex']), '1.41-ls1', 'version text from label');
eq(abd_version_text($snap['db']), 'digest @cccccccccccc', 'fallback: tag + image id');

// ---- recording: first run, no change, update, add, remove
$dir = sys_get_temp_dir() . '/abd-ver-' . getmypid();
eq(abd_record_versions($snap, 1000, $dir), [], 'first run records without events');
ok(is_file("$dir/current.json") && !is_file("$dir/history.json"), 'current.json written, no history yet');
$mt = filemtime("$dir/current.json");
clearstatcache();
touch("$dir/current.json", $mt - 100);
clearstatcache();
eq(abd_record_versions($snap, 2000, $dir), [], 'no change, no events');
clearstatcache();
eq(filemtime("$dir/current.json"), $mt - 100, 'unchanged snapshot does not rewrite current.json');
$new = $snap;
$new['Arkive'] = ['image' => 'ghcr.io/foo/arkive:1.2', 'tag' => '1.2', 'id' => 'dddddddddddd', 'version' => '1.2.1', 'version_label' => 'x'];
unset($new['db']);
$new['newapp'] = ['image' => 'x/y', 'tag' => 'latest', 'id' => 'eeeeeeeeeeee', 'version' => null, 'version_label' => null];
$ev = abd_record_versions($new, 3000, $dir);
eq(array_map(fn($e) => $e['name'] . ':' . $e['change'], $ev), ['Arkive:updated', 'newapp:added', 'db:removed'], 'events');
$v = abd_read_versions($dir);
eq(count($v['events']), 1, 'read_versions keeps only updates');
$c = abd_version_change($v, 'Arkive', 2500);
eq([abd_version_text($c['from']), abd_version_text($c['to'])], ['1.2.0', '1.2.1'], 'old -> new');
eq(abd_version_change($v, 'Arkive', 3001), null, 'change before the run is not matched');
eq(abd_version_change($v, 'Arkive', 3000 - 86400 - 1), null, 'more than a day later is not matched');

// ---- model + view: the fixture's newest run updated Arkive
[$env, $root] = fx_build();
$runTs = mktime(1, 0, 1, 12, 14, 2026);
$env['versions'] = ['dir' => '/boot/config/plugins/AppdataBackupDashboard/versions', 'recorded' => 'x',
    'containers' => ['Arkive' => $new['Arkive'], 'Strata' => ['image' => 's', 'tag' => 'latest', 'id' => 'ffffffffffff', 'version' => '9.9', 'version_label' => 'x']],
    'events' => [['ts' => $runTs + 5400, 'name' => 'Arkive', 'change' => 'updated', 'from' => $snap['Arkive'], 'to' => $new['Arkive']]]];
$env['config']['includeFiles'] = '/boot/config/plugins/AppdataBackupDashboard/versions';
$m = abd_build_model($env);
fx_cleanup($root);
$row = array_values(array_filter($m['updates']['latest'], fn($r) => $r['name'] === 'Arkive'))[0] ?? null;
eq([$row['from'] ?? null, $row['to'] ?? null], ['1.2.0', '1.2.1'], 'updates row carries old -> new');
$html = abd_render_page($m);
ok(str_contains($html, '1.2.0 → <strong>1.2.1</strong>'), 'panel shows old -> new');
ok(str_contains($html, 'pre-run script'), 'asks for the pre-run script while it is not set');
ok(!str_contains($html, 'to &quot;Include extra files&quot;') && !str_contains($html, 'to "Include extra files"'), 'no include hint once the folder is included');
exec('rm -rf ' . escapeshellarg($dir));
done();
