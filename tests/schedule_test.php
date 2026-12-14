<?php
require __DIR__ . '/harness.php';
require __DIR__ . '/fixture.php';

$daily = ['00', '1', '*', '*', '*'];
$now = mktime(12, 32, 0, 12, 14, 2026);
eq(date('Y-m-d H:i', abd_cron_next($daily, $now)), '2026-12-15 01:00', 'daily next');
eq(date('Y-m-d H:i', abd_cron_next($daily, mktime(0, 30, 0, 12, 14, 2026))), '2026-12-14 01:00', 'daily later today');
eq(abd_cron_interval($daily, $now), 86400, 'daily interval');
eq(abd_cron_describe($daily), 'Daily 01:00', 'describe daily');
$weekly = ['30', '3', '*', '*', '0'];
eq(abd_cron_describe($weekly), 'Weekly, Sun 03:30', 'describe weekly');
eq(date('D H:i', abd_cron_next($weekly, $now)), 'Sun 03:30', 'weekly next');
eq(abd_cron_interval($weekly, $now), 7 * 86400, 'weekly interval');
$monthly = ['0', '2', '1', '*', '*'];
eq(date('Y-m-d H:i', abd_cron_next($monthly, $now)), '2027-01-01 02:00', 'monthly next');
eq(date('H:i', abd_cron_next(['*/15', '*', '*', '*', '*'], $now)), '12:45', 'step minutes');
ok(abd_cron_field_match('1-5', 3, 0, 6) && !abd_cron_field_match('1-5', 6, 0, 6), 'ranges');

$tmp = tempnam(sys_get_temp_dir(), 'cron');
file_put_contents($tmp, "# Appdata.Backup cron settings\n00 1 * * * php /usr/local/emhttp/plugins/appdata.backup/scripts/backup.php scheduled > /dev/null 2>&1\n");
$c = abd_read_cron($tmp);
unlink($tmp);
eq(count($c), 1, 'one cron line');
eq($c[0]['kind'], 'scheduled', 'scheduled kind');
eq($c[0]['spec'], ['00', '1', '*', '*', '*'], 'spec parsed');
done();
