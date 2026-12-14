<?php
/* Builds a throwaway copy of the "cube" server layout from tests/fixtures/cube:
   appdata folders, a backup destination with five sets (sparse files, so a
   350 GB set costs no disk), loose flash zips, and the matching env array. */

declare(strict_types=1);

define('ABD_PLUGIN', dirname(__DIR__) . '/source/usr/local/emhttp/plugins/AppdataBackupDashboard');
require_once ABD_PLUGIN . '/include/model.php';

function fx_sparse(string $path, float $size): void
{
    $fh = fopen($path, 'wb');
    if ($size > 0) ftruncate($fh, (int) $size);
    fclose($fh);
}

function fx_shift_log(string $log, int $delta): string
{
    return preg_replace_callback('/^\[(\d{2})\.(\d{2})\.(\d{4}) (\d{2}):(\d{2}):(\d{2})\]/m', function ($m) use ($delta) {
        $t = mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[1], (int) $m[3]) + $delta;
        return '[' . date('d.m.Y H:i:s', $t) . ']';
    }, $log);
}

/** @return array{0: array, 1: string} env and temp root */
function fx_build(array $opt = []): array
{
    $fx = __DIR__ . '/fixtures/cube';
    $root = sys_get_temp_dir() . '/abd-test-' . getmypid() . '-' . mt_rand();
    $app = "$root/appdata";
    $dest = "$root/backups";
    mkdir($app, 0777, true);
    mkdir($dest, 0777, true);
    $sub = fn(string $s) => str_replace(['@APPDATA@', '@DEST@'], [$app, $dest], $s);

    $man = json_decode(file_get_contents("$fx/manifest.json"), true);
    $sizes = json_decode($sub(file_get_contents("$fx/sizes.json")), true);
    foreach (array_keys($sizes['folders']) as $p) @mkdir($p, 0777, true);

    $log = $sub(file_get_contents("$fx/backup.log"));
    $base = mktime(1, 0, 1, 12, 14, 2026);
    foreach ($man['sets'] as $name => $s) {
        if (in_array($name, $opt['drop_sets'] ?? [], true)) continue;
        $dir = "$dest/$name";
        mkdir($dir);
        preg_match('/ab_(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})/', $name, $m);
        $ts = mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
        foreach ($man['archives'] as $c => $sz) fx_sparse("$dir/$c.tar.zst", $sz * $s['scale']);
        fx_sparse("$dir/cube-v7.4.1-boot-backup-" . date('Ymd-Hi', $ts + 5400) . '.zip', $s['flash']);
        file_put_contents("$dir/my-Strata.xml", '<x/>');
        file_put_contents("$dir/config.json", '{}');
        $setLog = str_replace('ab_20261214_010001', $name, fx_shift_log($log, $ts - $base));
        if ($name === 'ab_20261214_010001' && isset($opt['latest_log'])) $setLog = $opt['latest_log']($setLog);
        file_put_contents("$dir/backup.log", $setLog);
        if (!($opt['no_checksums'] ?? false)) file_put_contents("$dir/checksums.sha256", str_repeat("abc  f\n", 12));
    }
    for ($i = 0; $i < $man['loose_zips']; $i++) {
        fx_sparse("$dest/cube-v7.4.1-boot-backup-2026120$i-0230.zip", 3.28e9);
    }
    $status = json_decode($sub(file_get_contents("$fx/status.json")), true);
    file_put_contents("$root/cron", file_get_contents("$fx/appdata_backup.cron"));
    $env = [
        'now'        => $opt['now'] ?? mktime(12, 32, 0, 12, 14, 2026),
        'config'     => json_decode($sub(file_get_contents("$fx/config.json")), true),
        'status'     => $status,
        'cron'       => abd_read_cron("$root/cron"),
        'docker'     => abd_parse_docker_inspect($sub(file_get_contents("$fx/docker_inspect.txt"))),
        'sizes'      => $sizes,
        'running'    => false,
        'live_log'   => null,
        'ab_version' => '2026.12.08',
        'hostname'   => 'cube',
        'unraid'     => '7.4.1',
        'verify_dir' => "$root/cache",
        'disk'       => ['total' => (float) $man['disk']['total'], 'free' => (float) $man['disk']['free'],
                         'used' => (float) ($man['disk']['total'] - $man['disk']['free']), 'mount' => '/mnt/user'],
    ];
    return [array_replace($env, $opt['env'] ?? []), $root];
}

function fx_cleanup(string $root): void
{
    if (!str_contains($root, '/abd-test-')) return;
    exec('rm -rf ' . escapeshellarg($root));
}
