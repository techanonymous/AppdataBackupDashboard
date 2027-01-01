<?php
/* Appdata Backup Dashboard - shared helpers.
   Formatting and small utilities only. Nothing here touches the filesystem
   except abd_read_json(). The plugin writes only its cache in /tmp/abdashboard
   its container version record (include/versions.php), acknowledged
   issues (acks.json, via ack.php) and the issue first-seen record
   (seen.json, written by model rebuilds). Appdata Backup's config.json is changed
   only by the "Set up for me" button (include/absetup.php, setup.php). */

declare(strict_types=1);

const ABD_NAME     = 'AppdataBackupDashboard';
const ABD_AB_CFG   = '/boot/config/plugins/appdata.backup/config.json';
const ABD_AB_STAT  = '/boot/config/plugins/appdata.backup/status.json';
const ABD_AB_CRON  = '/boot/config/plugins/appdata.backup/appdata_backup.cron';
const ABD_AB_TMP   = '/tmp/appdata.backup';
const ABD_AB_PLG   = '/var/log/plugins/appdata.backup.plg';
const ABD_CACHE    = '/tmp/abdashboard';

/** Decode a JSON file into an array, or null when missing or unreadable. */
function abd_read_json(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) return null;
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return null;
    $j = json_decode($raw, true);
    return is_array($j) ? $j : null;
}

function abd_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Bytes in decimal units, the way Unraid and the mock-up show them (347.9 GB). */
function abd_bytes(?float $b, int $dec = 1): string
{
    if ($b === null) return '—';
    $neg = $b < 0;
    $b = abs($b);
    $u = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = 0;
    while ($b >= 1000 && $i < count($u) - 1) { $b /= 1000; $i++; }
    $s = $i === 0 ? (string) (int) round($b) . ' B'
                  : number_format($b, $i >= 4 ? 2 : $dec, '.', ',') . ' ' . $u[$i];
    return ($neg ? '−' : '') . $s;
}

/** Signed size delta: +34 MB, −0.1 GB, 0. */
function abd_delta(?float $b): string
{
    if ($b === null) return '—';
    if (abs($b) < 500000) return '0';
    return ($b > 0 ? '+' : '') . abd_bytes($b);
}

/** Durations: "1 h 31 m", "32 m 08 s", "39 s". */
function abd_dur(?int $s): string
{
    if ($s === null || $s < 0) return '—';
    if ($s < 60) return $s . ' s';
    if ($s < 3600) return intdiv($s, 60) . ' m ' . sprintf('%02d', $s % 60) . ' s';
    $h = intdiv($s, 3600);
    $m = intdiv($s % 3600, 60);
    if ($h >= 48) return intdiv($h, 24) . ' days';
    return $h . ' h ' . $m . ' m';
}

/** Human "how long ago" for a timestamp relative to $now. */
function abd_ago(int $ts, int $now): string
{
    $d = $now - $ts;
    if ($d < 90) return 'just now';
    if ($d < 3600) return intdiv($d, 60) . ' min ago';
    if ($d < 172800) return intdiv($d, 3600) . ' h ago';
    return intdiv($d, 86400) . ' days ago';
}

function abd_date(int $ts, bool $withTime = true): string
{
    return date($withTime ? 'j M H:i' : 'j M', $ts);
}

function abd_pct(float $part, float $whole, int $dec = 1): string
{
    if ($whole <= 0) return '—';
    return number_format($part / $whole * 100, $dec) . '%';
}

/** Parse the size text Appdata Backup prints: "8.4 GB", "437 B", "748.6 KB". */
function abd_parse_size(string $s): ?float
{
    if (!preg_match('/([\d.,]+)\s*([KMGTP]?i?B)/i', $s, $m)) return null;
    $n = (float) str_replace(',', '', $m[1]);
    $unit = strtoupper($m[2]);
    $pow = ['B' => 0, 'KB' => 1, 'MB' => 2, 'GB' => 3, 'TB' => 4, 'PB' => 5,
            'KIB' => 1, 'MIB' => 2, 'GIB' => 3, 'TIB' => 4, 'PIB' => 5][$unit] ?? 0;
    $base = str_contains($unit, 'I') ? 1024 : 1000;
    return $n * ($base ** $pow);
}

/** Parse "took 1 min 13 s", "took 32 min 8 s", "took 0 s", "took 2 h 3 min". */
function abd_parse_took(string $s): ?int
{
    if (!preg_match('/took\s+([^)]*)/i', $s, $m)) return null;
    $t = $m[1];
    $sec = 0; $hit = false;
    if (preg_match('/(\d+)\s*h(?:our|ours|rs?)?\b/i', $t, $x)) { $sec += (int) $x[1] * 3600; $hit = true; }
    if (preg_match('/(\d+)\s*m(?:in|ins|inutes?)?\b/i', $t, $x)) { $sec += (int) $x[1] * 60; $hit = true; }
    if (preg_match('/(\d+)\s*s(?:ec|econds?)?\b/i', $t, $x)) { $sec += (int) $x[1]; $hit = true; }
    return $hit ? $sec : null;
}

/** Split a multi-line config value (\r\n separated) into trimmed, non-empty lines. */
function abd_lines(?string $v): array
{
    if ($v === null || $v === '') return [];
    return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $v) ?: [])));
}

/** True when $path equals $dir or sits inside it. Both are normalised. */
function abd_path_within(string $path, string $dir): bool
{
    $p = rtrim($path, '/');
    $d = rtrim($dir, '/');
    if ($d === '') return true;
    return $p === $d || str_starts_with($p . '/', $d . '/');
}

/** /mnt/user/appdata and /mnt/<pool>/appdata point at the same share. */
function abd_share_path(string $p): string
{
    if (preg_match('#^/mnt/(user0?|cache|[a-z0-9_-]+)/(.+)$#i', $p, $m) && !preg_match('#^(disks|remotes|addons|rootshare)$#', $m[1])) {
        return '/share/' . $m[2];
    }
    return $p;
}

/** "1 container", "3 containers". */
function abd_n(int $n, string $one, ?string $many = null): string
{
    return $n . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
}
