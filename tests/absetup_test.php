<?php
require __DIR__ . '/harness.php';
require __DIR__ . '/fixture.php';
require_once ABD_PLUGIN . '/include/view.php';
require_once ABD_PLUGIN . '/include/absetup.php';

$tmp = sys_get_temp_dir() . '/abd-setup-' . getmypid();
@mkdir($tmp, 0755, true);
$dir = "$tmp/versions";
$file = "$tmp/config.json";
$S = ABD_RECORD_SH;

// fresh config: everything empty, an empty object that must stay an object
file_put_contents($file, json_encode(['destination' => '/mnt/user/b', 'preRunScript' => '', 'postRunScript' => '', 'includeFiles' => "/boot/extra\n", 'containerSettings' => new stdClass, 'list' => [1, 2]], JSON_PRETTY_PRINT));
$st = abd_ab_setup_status(json_decode(file_get_contents($file), true), $dir);
eq([$st['pre'], $st['post'], $st['include'], $st['done']], ['empty', 'empty', false, false], 'fresh config needs setup');
$r = abd_ab_setup_apply($file, 1765800000, false, $dir);
ok($r['ok'], 'setup applied');
eq($r['changed'], ['pre-run script', 'post-run script', 'Include extra files'], 'all three set');
ok(is_file($r['backup']) && str_contains($r['backup'], 'config.json.bak-abd-'), 'backup copy made');
eq(json_decode(file_get_contents($r['backup']), true)['preRunScript'], '', 'backup holds the old settings');
$raw = file_get_contents($file);
$c = json_decode($raw, true);
eq([$c['preRunScript'], $c['postRunScript']], [$S, $S], 'scripts set');
eq($c['includeFiles'], "/boot/extra\n$dir", 'versions folder added after existing entry');
ok(str_contains($raw, '"containerSettings": {}'), 'empty object kept as an object');
eq($c['list'], [1, 2], 'other keys kept');
eq($c['destination'], '/mnt/user/b', 'destination kept');
ok(is_dir($dir), 'versions folder created');
ok(abd_ab_setup_status($c, $dir)['complete'], 'status complete after setup');

// second press changes nothing and makes no new backup
$n = count(glob("$file.bak-abd-*"));
$r = abd_ab_setup_apply($file, 1765800100, false, $dir);
ok($r['ok'] && !$r['changed'] && $r['backup'] === null, 'second press is a no-op');
eq(count(glob("$file.bak-abd-*")), $n, 'no extra backup');

// the user's own script is never replaced
file_put_contents($file, json_encode(['preRunScript' => '/boot/my.sh', 'postRunScript' => '', 'includeFiles' => "$tmp"]));
$r = abd_ab_setup_apply($file, 1765800200, false, $dir);
$c = json_decode(file_get_contents($file), true);
eq($c['preRunScript'], '/boot/my.sh', 'own pre-run script kept');
eq($c['postRunScript'], $S, 'empty post-run set');
eq($r['changed'], ['post-run script'], 'parent folder already included counts');
ok(str_contains($r['kept'][0], '/boot/my.sh'), 'kept script reported');
ok(abd_ab_setup_status($c, $dir)['done'] && !abd_ab_setup_status($c, $dir)['complete'], 'done but not complete with own script');

// refusals
$r = abd_ab_setup_apply($file, 1765800300, true, $dir);
ok(!$r['ok'] && str_contains($r['error'], 'running'), 'refuses while a backup runs');
$r = abd_ab_setup_apply("$tmp/missing.json", 1765800300, false, $dir);
ok(!$r['ok'] && str_contains($r['error'], 'not found'), 'missing config');
file_put_contents("$tmp/bad.json", '{oops');
$r = abd_ab_setup_apply("$tmp/bad.json", 1765800300, false, $dir);
ok(!$r['ok'] && file_get_contents("$tmp/bad.json") === '{oops', 'invalid JSON left alone');

// model and page: fixture has no scripts set
[$env, $root] = fx_build();
$m = abd_build_model($env);
$keys = array_column($m['issues'], 'key');
ok(in_array('ab-setup', $keys, true), 'setup issue shown when not set up');
$html = abd_render_page($m);
eq(substr_count($html, 'data-abd-setup="1"'), 2, 'button in the issue and in the updates note');
eq(substr_count($html, 'abd-su abd-su-todo'), 3, 'three settings shown as not set');
$env['config']['preRunScript'] = $S; $env['config']['postRunScript'] = $S;
$env['config']['includeFiles'] = ABD_VERSIONS;
$m = abd_build_model($env);
ok(!in_array('ab-setup', array_column($m['issues'], 'key'), true), 'no setup issue once set up');
$html = abd_render_page($m);
ok(!str_contains($html, 'data-abd-setup'), 'no button once set up');
ok(str_contains($html, '✓ All set up</span>'), 'green "Set up" tick once set up');
eq(substr_count($html, 'abd-su abd-su-ok'), 3, 'all three settings ticked');
$env['config']['preRunScript'] = '/boot/mine.sh';
$html = abd_render_page(abd_build_model($env));
ok(str_contains($html, 'abd-su abd-su-other') && !str_contains($html, '✓ All set up</span>') && !str_contains($html, 'data-abd-setup'), 'own script: marked, no button, no tick');

array_map('unlink', glob("$tmp/*.json*") ?: []);
@rmdir($dir); @rmdir($tmp);
done();
