<?php
require __DIR__ . '/harness.php';
require __DIR__ . '/fixture.php';

eq(abd_parse_size('8.4 GB, took 1 min 13 s'), 8.4e9, 'size GB');
eq(abd_parse_size('437 B, took 7 s'), 437.0, 'size B');
eq(abd_parse_size('748.6 KB'), 748600.0, 'size KB');
eq(abd_parse_took('8.4 GB, took 1 min 13 s'), 73, 'took min s');
eq(abd_parse_took('169.9 GB, took 32 min 8 s'), 1928, 'took long');
eq(abd_parse_took('6 MB, took 0 s'), 0, 'took zero');
eq(abd_parse_took('took 2 h 3 min 4 s'), 7384, 'took hours');

$log = file_get_contents(__DIR__ . '/fixtures/cube/backup.log');
$r = abd_parse_log($log);
ok($r['done'], 'DONE seen');
eq(date('Y-m-d H:i:s', $r['start']), '2026-12-14 01:00:01', 'start');
eq(date('Y-m-d H:i:s', $r['end']), '2026-12-14 02:31:24', 'end');
eq(count($r['selected']), 9, 'selected list');
eq($r['checksums'], 138, 'checksums count');
eq(count($r['warnings']), 1, 'one real warning (VM meta)');
ok($r['vm_meta_warning'], 'vm meta flagged');
eq($r['errors'], [], 'no errors');
ok($r['benign'] > 5, 'benign warnings counted, not listed');
eq($r['updated'], ['Arkive'], 'updated after backup');
eq($r['updates_planned'], ['Arkive'], 'planned updates');
eq($r['containers']['Strata']['archive'], 169.9e9, 'Strata archive');
eq($r['containers']['Strata']['secs'], 1928, 'Strata backup time');
eq($r['containers']['Strata']['downtime'], 1952, 'Strata downtime = start - stop');
eq($r['containers']['Linkwarden']['group'], 'linkwarden', 'group from sub-context');
ok($r['containers']['photon']['stoponly'], 'photon stop-only');
ok($r['containers']['immich_server']['novolume'], 'immich_server no volume');
eq($r['containers']['immich_server']['external'], ['/mnt/cache-warm/immich', '/mnt/cache-warm/immich-import'], 'external volumes');
eq($r['containers']['Arkive']['verify'], 'skipped', 'verification skipped');
eq($r['containers']['Arkive']['start_ok'], true, 'restart ok');
eq(count($r['steps']), 7, 'seven steps');

// Errors and failed restarts
$bad = $log . "[14.12.2026 02:31:25][❌][Main] Something broke badly\n"
     . "[14.12.2026 02:31:26][ℹ️][Glances] Starting Glances... (try #3)  failed!\n";
$r2 = abd_parse_log($bad);
eq(count($r2['errors']), 1, 'error captured');
eq($r2['errors'][0]['msg'], 'Something broke badly', 'error text');
eq($r2['containers']['Glances']['start_ok'], false, 'failed restart');

// Garbage and empty input do not throw
$r3 = abd_parse_log("not a log line\n\n[bad]");
eq($r3['lines'], 0, 'non-log lines ignored');
ok(!$r3['done'], 'empty log not done');

// Verification messages
$v = abd_parse_log("[14.12.2026 01:00:00][ℹ️][vaultwarden] Verifying backup...\n[14.12.2026 01:00:05][ℹ️][vaultwarden] Verification successful!\n");
eq($v['containers']['vaultwarden']['verify'], 'ok', 'verify ok');
$v = abd_parse_log("[14.12.2026 01:00:05][❌][vaultwarden] Verification failed: files differ\n");
eq($v['containers']['vaultwarden']['verify'], 'failed', 'verify failed');

// Update-phase errors are tagged 'update'; anything data-shaped stays 'run'
$upd = abd_parse_log("[14.12.2026 02:00:29][❌][prowlarr] Updating 'prowlarr' may have failed: it still runs the same image and Unraid still lists an update for it. Either the pull failed before it began (is the registry reachable?) or the registry published a newer image during the update.\n");
eq($upd['errors'][0]['kind'] ?? '', 'update', 'image-update error tagged update');
eq($upd['ab_failed'], false, 'no failure marker, ab_failed false');
eq(abd_parse_log("[14.12.2026 02:31:30][❌][Main] Archive for Strata could not be written\n")['errors'][0]['kind'] ?? '', 'run', 'archive error is a run error');
eq(abd_parse_log("[14.12.2026 02:31:30][❌][Main] Updating failed: no space left on device\n")['errors'][0]['kind'] ?? '', 'run', 'update error mentioning space is still a run error');

// Appdata Backup's own failure verdict line (a ⚠️, not a ❌) sets ab_failed
$mk = abd_parse_log("[23.12.2026 02:29:38][⚠️][Main] An error occurred during backup! RETENTION WILL NOT BE CHECKED! Please review the log. If you need further assistance, ask in the support forum.\n");
eq($mk['ab_failed'], true, 'retention-skipped marker sets ab_failed');

done();
