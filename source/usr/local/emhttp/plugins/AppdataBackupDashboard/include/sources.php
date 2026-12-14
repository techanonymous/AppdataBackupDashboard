<?php
/* Readers for everything the dashboard looks at. All of them are read-only:
   they stat, list and read files, and run `docker ps` / `docker inspect`.
   Nothing here writes, moves or deletes anything belonging to Appdata Backup. */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/logparse.php';

const ABD_SET_RE = '/^ab_(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})(-failed)?$/';

/** List backup sets in a destination, newest first. Cheap: stat only. */
function abd_scan_sets(string $dest): array
{
    $dest = rtrim($dest, '/');
    $sets = [];
    $dh = @opendir($dest);
    if ($dh === false) return [];
    while (($e = readdir($dh)) !== false) {
        if (!preg_match(ABD_SET_RE, $e, $m) || !is_dir("$dest/$e")) continue;
        $ts = mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
        $sets[] = ['name' => $e, 'path' => "$dest/$e", 'ts' => $ts, 'date' => substr($e, 3, 15),
                   'failed_dir' => !empty($m[7])];
    }
    closedir($dh);
    usort($sets, fn($a, $b) => $b['ts'] <=> $a['ts']);
    return $sets;
}

/** Files of one set with their sizes, classified. */
function abd_scan_set_files(string $path): array
{
    $r = ['total' => 0.0, 'files' => 0, 'archives' => [], 'flash' => null, 'flash_size' => 0.0,
          'xml' => 0, 'vm' => 0, 'extra' => [], 'has_log' => false, 'checksum_lines' => null, 'mtime' => null];
    $dh = @opendir($path);
    if ($dh === false) return $r;
    while (($e = readdir($dh)) !== false) {
        if ($e === '.' || $e === '..') continue;
        $f = "$path/$e";
        if (!is_file($f)) continue;
        $st = @stat($f);
        $size = $st ? (float) $st['size'] : 0.0;
        $r['total'] += $size;
        $r['files']++;
        if ($st) $r['mtime'] = max($r['mtime'] ?? 0, (int) $st['mtime']);
        if (preg_match('/^(.+)\.tar(\.gz|\.zst|\.bz2|\.xz)?$/', $e, $m)) {
            $r['archives'][$m[1]] = $size;
        } elseif (preg_match('/\.zip$/i', $e) && preg_match('/boot|flash/i', $e)) {
            $r['flash'] = $e; $r['flash_size'] = $size;
        } elseif (str_ends_with($e, '.xml') || str_contains($e, '.xml.')) {
            $r['xml']++;
        } elseif ($e === 'backup.log') {
            $r['has_log'] = true;
        } elseif ($e === 'checksums.sha256') {
            $r['checksum_lines'] = abd_count_lines($f);
        } elseif ($e !== 'config.json') {
            if (preg_match('/\.(img|qcow2|fd)$|vm_meta|libvirt/i', $e)) $r['vm']++;
            else $r['extra'][$e] = $size;
        }
    }
    closedir($dh);
    return $r;
}

function abd_count_lines(string $f): ?int
{
    $fh = @fopen($f, 'rb');
    if ($fh === false) return null;
    $n = 0;
    while (!feof($fh)) {
        $chunk = fread($fh, 65536);
        if ($chunk === false) break;
        $n += substr_count($chunk, "\n");
    }
    fclose($fh);
    return $n;
}

/** Files (not set folders) sitting loose in the destination root: flash copies and the like. */
function abd_scan_dest_root(string $dest): array
{
    $dest = rtrim($dest, '/');
    $r = ['files' => [], 'dirs' => [], 'total' => 0.0];
    $dh = @opendir($dest);
    if ($dh === false) return $r;
    while (($e = readdir($dh)) !== false) {
        if ($e === '.' || $e === '..' || preg_match(ABD_SET_RE, $e)) continue;
        $f = "$dest/$e";
        if (is_file($f)) {
            $s = (float) (@filesize($f) ?: 0);
            $r['files'][] = ['name' => $e, 'size' => $s, 'mtime' => (int) @filemtime($f)];
            $r['total'] += $s;
        } elseif (is_dir($f)) {
            $r['dirs'][] = $e;
        }
    }
    closedir($dh);
    usort($r['files'], fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $r;
}

/** Disk usage of the filesystem holding $path. */
function abd_disk(string $path): ?array
{
    if (!is_dir($path)) return null;
    $t = @disk_total_space($path);
    $f = @disk_free_space($path);
    if ($t === false || $f === false || $t <= 0) return null;
    $mount = preg_match('#^(/mnt/[^/]+)#', $path, $m) ? $m[1] : $path;
    return ['total' => (float) $t, 'free' => (float) $f, 'used' => (float) ($t - $f), 'mount' => $mount];
}

/* ---------------------------------------------------------------- cron */

/** Parse Appdata Backup's cron file into [minute, hour, dom, month, dow] specs. */
function abd_read_cron(string $file = ABD_AB_CRON): array
{
    $out = [];
    if (!is_file($file)) return $out;
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#') continue;
        $p = preg_split('/\s+/', $l, 6);
        if (count($p) < 6) continue;
        $out[] = ['spec' => array_slice($p, 0, 5), 'cmd' => $p[5],
                  'kind' => str_contains($p[5], 'scheduled') ? 'scheduled' : 'other'];
    }
    return $out;
}

function abd_cron_field_match(string $f, int $v, int $min, int $max): bool
{
    foreach (explode(',', $f) as $part) {
        $step = 1;
        if (str_contains($part, '/')) { [$part, $s] = explode('/', $part, 2); $step = max(1, (int) $s); }
        if ($part === '*') { $lo = $min; $hi = $max; }
        elseif (str_contains($part, '-')) { [$lo, $hi] = array_map('intval', explode('-', $part, 2)); }
        else { $lo = $hi = (int) $part; if ($step > 1) $hi = $max; }
        if ($v >= $lo && $v <= $hi && (($v - $lo) % $step) === 0) return true;
    }
    return false;
}

/** Next time (after $from) a 5-field cron spec fires. Minute resolution, 400-day horizon. */
function abd_cron_next(array $spec, int $from): ?int
{
    [$mi, $ho, $dom, $mon, $dow] = $spec;
    $t = $from - ($from % 60) + 60;
    $end = $from + 400 * 86400;
    while ($t < $end) {
        $d = getdate($t);
        $domOk = abd_cron_field_match($dom, $d['mday'], 1, 31);
        $dowOk = abd_cron_field_match(str_replace('7', '0', $dow), $d['wday'], 0, 6);
        $dayOk = ($dom !== '*' && $dow !== '*') ? ($domOk || $dowOk) : ($domOk && $dowOk);
        if (!abd_cron_field_match($mon, $d['mon'], 1, 12) || !$dayOk) {
            $t = mktime(0, 0, 0, $d['mon'], $d['mday'] + 1, $d['year']); continue;
        }
        if (!abd_cron_field_match($ho, $d['hours'], 0, 23)) {
            $t = mktime($d['hours'] + 1, 0, 0, $d['mon'], $d['mday'], $d['year']); continue;
        }
        if (abd_cron_field_match($mi, $d['minutes'], 0, 59)) return $t;
        $t += 60;
    }
    return null;
}

/** Plain-English schedule: "Daily 01:00", "Weekly, Sun 03:30". */
function abd_cron_describe(array $spec): string
{
    [$mi, $ho, $dom, $mon, $dow] = $spec;
    $time = (ctype_digit($ho) && ctype_digit($mi)) ? sprintf('%02d:%02d', (int) $ho, (int) $mi) : "$ho:$mi";
    $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    if ($dom === '*' && $mon === '*' && $dow === '*') return "Daily $time";
    if ($dom === '*' && $mon === '*' && ctype_digit($dow)) return 'Weekly, ' . $days[(int) $dow] . " $time";
    if (ctype_digit($dom) && $mon === '*' && $dow === '*') return "Monthly, day $dom $time";
    return implode(' ', $spec);
}

/** Expected seconds between scheduled runs, from the cron spec. */
function abd_cron_interval(array $spec, int $now): ?int
{
    $a = abd_cron_next($spec, $now);
    if ($a === null) return null;
    $b = abd_cron_next($spec, $a);
    return $b === null ? null : $b - $a;
}

/* -------------------------------------------------------------- docker */

/** Containers with their bind mounts. Null when docker isn't running. */
function abd_docker_containers(): ?array
{
    if (!is_executable('/usr/bin/docker') && !is_executable('/usr/local/bin/docker')) return null;
    $ids = trim((string) @shell_exec('timeout 15 docker ps -aq 2>/dev/null'));
    if ($ids === '') {
        $ok = trim((string) @shell_exec('timeout 15 docker info --format "{{.ID}}" 2>/dev/null'));
        return $ok === '' ? null : [];
    }
    $fmt = '{{.Name}}|{{.State.Status}}|{{.Config.Image}}|{{range .Mounts}}{{.Type}}>{{.Source}}>{{.Destination}};{{end}}';
    $cmd = 'timeout 30 docker inspect --format ' . escapeshellarg($fmt) . ' '
         . implode(' ', array_map('escapeshellarg', preg_split('/\s+/', $ids) ?: [])) . ' 2>/dev/null';
    $out = (string) @shell_exec($cmd);
    return abd_parse_docker_inspect($out);
}

function abd_parse_docker_inspect(string $out): array
{
    $list = [];
    foreach (preg_split('/\r?\n/', trim($out)) ?: [] as $l) {
        $p = explode('|', $l, 4);
        if (count($p) < 4) continue;
        $name = ltrim($p[0], '/');
        $mounts = [];
        foreach (array_filter(explode(';', $p[3])) as $mt) {
            $q = explode('>', $mt);
            if (count($q) === 3) $mounts[] = ['type' => $q[0], 'src' => $q[1], 'dst' => $q[2]];
        }
        $list[$name] = ['name' => $name, 'state' => $p[1], 'image' => $p[2], 'mounts' => $mounts];
    }
    ksort($list, SORT_NATURAL | SORT_FLAG_CASE);
    return $list;
}

/* ---------------------------------------------------- appdata folders */

/** Top-level folders of each source, with sizes from the background du cache when present. */
function abd_source_folders(array $sources, ?array $sizes): array
{
    $out = [];
    foreach ($sources as $src) {
        $src = rtrim($src, '/');
        $dh = @opendir($src);
        if ($dh === false) continue;
        while (($e = readdir($dh)) !== false) {
            if ($e === '.' || $e === '..' || !is_dir("$src/$e")) continue;
            $p = "$src/$e";
            $out[$p] = ['path' => $p, 'name' => $e, 'size' => $sizes['folders'][$p] ?? null];
        }
        closedir($dh);
    }
    ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
}

/** Background folder-size cache written by scripts/appdata_sizes.sh. */
function abd_read_sizes(): ?array
{
    return abd_read_json(ABD_CACHE . '/sizes.json');
}

/** Start the size scan in the background if the cache is missing or older than $maxAge. */
function abd_maybe_refresh_sizes(array $sources, int $maxAge = 21600): void
{
    $f = ABD_CACHE . '/sizes.json';
    $lock = ABD_CACHE . '/sizes.running';
    if (is_file($f) && time() - (int) filemtime($f) < $maxAge) return;
    if (is_file($lock) && time() - (int) filemtime($lock) < 7200) return;
    $script = dirname(__DIR__) . '/scripts/appdata_sizes.sh';
    if (!is_file($script) || !$sources) return;
    $args = implode(' ', array_map('escapeshellarg', $sources));
    @exec('nohup bash ' . escapeshellarg($script) . " $args >/dev/null 2>&1 &");
}

/* -------------------------------------------------------- run state */

/**
 * Whether Appdata Backup is running right now. Reads /proc directly.
 * The lock file is NOT a signal (it is left behind after runs), and
 * `pgrep -f` through shell_exec is not either: it matches the very shell
 * that runs it, which made every check say "running".
 */
function abd_backup_running(string $proc = '/proc'): bool
{
    $self = getmypid();
    foreach (glob($proc . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
        $pid = (int) basename($dir);
        if ($pid === $self) continue;
        $cmd = @file_get_contents($dir . '/cmdline');
        if ($cmd === false || $cmd === '') continue;
        $args = explode("\0", rtrim($cmd, "\0"));
        if (!preg_match('#(^|/)php[0-9.]*$#', $args[0] ?? '')) continue;
        foreach ($args as $a) {
            if (str_ends_with($a, 'appdata.backup/scripts/backup.php')) return true;
        }
    }
    return false;
}

function abd_plugin_version(): ?string
{
    if (is_file('/usr/local/emhttp/plugins/appdata.backup/version')) {
        $v = trim((string) @file_get_contents('/usr/local/emhttp/plugins/appdata.backup/version'));
        if ($v !== '') return $v;
    }
    if (is_file(ABD_AB_PLG) && preg_match('/ENTITY\s+version\s+"([^"]+)"/', (string) @file_get_contents(ABD_AB_PLG), $m)) {
        return $m[1];
    }
    return null;
}
