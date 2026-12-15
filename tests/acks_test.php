<?php
require __DIR__ . '/harness.php';
require __DIR__ . '/fixture.php';
require_once ABD_PLUGIN . '/include/view.php';

$file = sys_get_temp_dir() . '/abd-acks-' . getmypid() . '/acks.json';
[$env, $root] = fx_build();
$m = abd_build_model($env);
$all = $m['issues'];
ok(count($all) > 2, 'fixture has issues');
eq($m['issues_acked'], [], 'nothing acknowledged yet');
$gap = array_values(array_filter($all, fn($i) => str_starts_with($i['key'], 'gap-')))[0];
ok((bool) preg_match('/^[0-9a-f]{12}$/', $gap['fp']), 'issues carry a fingerprint');
$before = $m['status']['counts']['warning'];

// acknowledge the gap
ok(abd_set_ack($gap['fp'], true, $gap['title'], 1000, $file), 'ack written');
$env['acks'] = abd_read_acks($file);
$m2 = abd_build_model($env);
eq(array_column($m2['issues_acked'], 'key'), [$gap['key']], 'gap moved to acknowledged');
ok(!in_array($gap['key'], array_column($m2['issues'], 'key'), true), 'gap gone from active list');
eq($m2['status']['counts']['warning'], $before - 1, 'acknowledged issue no longer counts towards the status');
$html = abd_render_page($m2);
ok(str_contains($html, 'Acknowledged (1)</summary>'), 'collapsed acknowledged list');
ok(str_contains($html, 'data-abd-ack-do="unack"'), 'show-again button');
ok(str_contains($html, 'data-abd-ack-do="ack"'), 'acknowledge buttons on active issues');
ok(!str_contains(abd_render_tile_body($m2), 'Gap of'), 'tile leaves out acknowledged issues');

// a different gap or a worse severity is a new issue
eq(abd_issue_fp(['key' => 'gap-20261206-20261212', 'sev' => 'warning']) === $gap['fp'], false, 'different dates, different fingerprint');
eq(abd_issue_fp(['key' => $gap['key'], 'sev' => 'critical']) === $gap['fp'], false, 'escalation shows again');

// un-acknowledge
ok(abd_set_ack($gap['fp'], false, '', 2000, $file), 'unack written');
eq(abd_read_acks($file), [], 'ack removed');
$raw = file_get_contents($file);
ok(str_contains($raw, '"acks": {}'), 'empty list stays a JSON object');
fx_cleanup($root);
exec('rm -rf ' . escapeshellarg(dirname($file)));
done();
