<?php
require __DIR__ . '/harness.php';
$plg = dirname(__DIR__) . '/AppdataBackupDashboard.plg';
$raw = file_get_contents($plg);
$x = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NOENT);
ok($x !== false, 'plg is well-formed XML');
preg_match('/ENTITY version\s+"([^"]+)"/', $raw, $v);
ok(str_contains($raw, '###' . $v[1] . '###'), 'CHANGES block for the current version');
preg_match('/ENTITY pkgURL\s+"([^"]+)"/', $raw, $u);
ok(str_contains($u[1], '/download/' . $v[1] . '/abdashboard.txz'), 'pkgURL carries the version');
ok(!preg_match('/\s/', (string) $x['name']), 'plugin name has no spaces (Unraid builds element ids from it)');
foreach (['AppdataBackupDashboard.page', 'AppdataBackupDashboard_Tile.page', 'ABDBackups.page', 'abdashboard.png', 'README.md'] as $f) {
    ok(is_file(dirname(__DIR__) . "/source/usr/local/emhttp/plugins/AppdataBackupDashboard/$f"), "$f shipped");
}
// versions are recorded only around backups: no timer, and the old one is removed
ok(!preg_match('/^\s*echo\s+"[^"]*\*[^"]*record_versions/m', $raw), 'install writes no cron job for the version recorder');
ok(str_contains($raw, 'rm -f /boot/config/plugins/&name;/record_versions.cron'), 'install removes the old hourly cron job');
done();
