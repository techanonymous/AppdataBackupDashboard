<?php
/* Builds the dashboard model: one array holding every figure the page and the
   tile show. abd_build_model() takes its inputs through $env so the tests can
   point it at fixtures; abd_live_env() fills $env from the real server. */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/sources.php';
require_once __DIR__ . '/issues.php';
require_once __DIR__ . '/versions.php';

/** Inputs taken from the running server. */
function abd_live_env(): array
{
    $cfg = abd_read_json(ABD_AB_CFG);
    $sources = $cfg ? abd_lines((string) ($cfg['allowedSources'] ?? '')) : [];
    abd_maybe_refresh_sizes($sources);
    $ver = @parse_ini_file('/etc/unraid-version');
    return [
        'now'        => time(),
        'config'     => $cfg,
        'status'     => abd_read_json(ABD_AB_STAT),
        'cron'       => abd_read_cron(),
        'docker'     => abd_docker_containers(),
        'sizes'      => abd_read_sizes(),
        'running'    => abd_backup_running(),
        'live_log'   => ABD_AB_TMP . '/ab.log',
        'ab_version' => abd_plugin_version(),
        'hostname'   => gethostname() ?: '',
        'unraid'     => is_array($ver) ? (string) ($ver['version'] ?? '') : '',
        'verify_dir' => ABD_CACHE,
        'versions'   => abd_read_versions(),
        'acks'       => abd_read_acks(),
        'seen'       => abd_read_seen(),
        'seen_file'  => ABD_SEEN,   // rebuilds persist the first-seen record
    ];
}

function abd_build_model(array $env): array
{
    $now = (int) $env['now'];
    $cfg = $env['config'];
    $m = [
        'generated' => $now, 'tz' => date('\U\T\CP', $now), 'hostname' => $env['hostname'] ?? '',
        'unraid' => $env['unraid'] ?? '', 'ab_version' => $env['ab_version'] ?? null,
        'installed' => $cfg !== null, 'running' => (bool) ($env['running'] ?? false),
        'sets' => [], 'issues' => [], 'issues_acked' => [],
    ];
    if ($cfg === null) {
        $m['status'] = ['level' => 'unknown', 'headline' => 'Appdata Backup not found',
            'summary' => 'No Appdata Backup configuration was found at ' . ABD_AB_CFG . '. Install and configure the Appdata Backup plugin first.'];
        return $m;
    }

    $dest = rtrim((string) ($cfg['destination'] ?? ''), '/');
    $sources = abd_lines((string) ($cfg['allowedSources'] ?? ''));
    $m['config'] = abd_config_summary($cfg);
    $m['dest_path'] = $dest;

    // ---------------------------------------------------------- schedule
    $sched = null;
    foreach ($env['cron'] ?? [] as $c) if ($c['kind'] === 'scheduled') { $sched = $c; break; }
    $interval = $sched ? abd_cron_interval($sched['spec'], $now) : null;
    $m['schedule'] = [
        'enabled'  => $sched !== null,
        'desc'     => $sched ? abd_cron_describe($sched['spec']) : 'Not scheduled',
        'next'     => $sched ? abd_cron_next($sched['spec'], $now) : null,
        'interval' => $interval,
        'extra'    => count(array_filter($env['cron'] ?? [], fn($c) => $c['kind'] !== 'scheduled')),
    ];

    // -------------------------------------------------------------- sets
    $statusSets = [];
    foreach (($env['status']['sets'] ?? []) as $s) if (isset($s['date'])) $statusSets[$s['date']] = $s;

    $t0 = microtime(true);
    $sets = $dest !== '' ? abd_scan_sets($dest) : [];
    $prevArchives = null;
    foreach (array_reverse(array_keys($sets)) as $i) {   // oldest first, so deltas can look back
        $s = &$sets[$i];
        $files = abd_scan_set_files($s['path']);
        $log = ($i < 40 && $files['has_log']) ? abd_parse_log_file($s['path'] . '/backup.log') : null;
        if ($i === 0 && $m['running'] && $log !== null && !$log['done'] && !empty($env['live_log'])) {
            $live = abd_parse_log_file((string) $env['live_log']);
            if ($live && $live['target'] && rtrim($live['target'], '/') === $s['path']) $log = $live;
        }
        $st = $statusSets[$s['date']] ?? null;
        // Run outcome mirrors Appdata Backup's own verdict, not every red line:
        // AB itself calls a run failed (renamed -failed dir, status.json, or its
        // "RETENTION WILL NOT BE CHECKED" marker), or errors something outside the
        // image update. An update-phase ❌ after all archives were written is a
        // warning about a best-effort convenience, not a failed backup.
        $hard = $log ? array_values(array_filter($log['errors'], fn($e) => ($e['kind'] ?? 'run') !== 'update')) : [];
        $state = 'ok';
        if ($s['failed_dir'] || ($st && ($st['state'] ?? '') !== 'ok' && ($st['state'] ?? '') !== '')) $state = 'failed';
        elseif ($log && ($log['ab_failed'] || $hard)) $state = 'failed';
        elseif ($log && !$log['done']) $state = ($i === 0 && $m['running']) ? 'running' : 'incomplete';
        elseif (!$log && !$files['has_log']) $state = ($i === 0 && $m['running']) ? 'running' : 'unknown';

        $start = $log['start'] ?? $s['ts'];
        $end = ($log && $log['done']) ? $log['end'] : ($state === 'running' ? null : ($log['end'] ?? $files['mtime']));
        $scheduled = false;
        if ($sched) {
            $n = abd_cron_next($sched['spec'], $s['ts'] - 240);
            $scheduled = $n !== null && $n <= $s['ts'] + 60;
        }
        $s += [
            'state' => $state, 'start' => $start, 'end' => $end,
            'duration' => $end !== null ? $end - $start : null,
            'size' => $files['total'], 'files' => $files['files'],
            'archives' => $files['archives'], 'flash' => $files['flash'], 'flash_size' => $files['flash_size'],
            'xml' => $files['xml'], 'checksum_lines' => $files['checksum_lines'],
            'type' => $scheduled ? 'Scheduled' : 'Manual',
            'log' => $log,
            'soft_errors' => ($state === 'ok' && $log && $log['errors']) ? $log['errors'] : [],
            'selected' => count($files['archives']),
            'warnings' => $log ? count($log['warnings']) : null,
            'errors' => $log ? count($log['errors']) : null,
            'updates' => $log ? count($log['updated']) : null,
            'deleted' => $log['deleted'] ?? null,
            'prev_archives' => $prevArchives,
        ];
        $prevArchives = $files['archives'];
        unset($s);
    }
    unset($s);

    $m['timings']['sets'] = round(microtime(true) - $t0, 2);

    // Light copy for the history table (no full logs or archive lists).
    foreach ($sets as $s) {
        $m['sets'][] = array_intersect_key($s, array_flip(['name', 'ts', 'state', 'start', 'end', 'duration',
            'size', 'files', 'type', 'selected', 'warnings', 'errors', 'updates', 'deleted', 'checksum_lines',
            'failed_dir'])) + ['archive_count' => count($s['archives'])];
    }
    $latest = $sets[0] ?? null;
    $lastGood = null;
    foreach ($sets as $s) if ($s['state'] === 'ok') { $lastGood = $s; break; }
    $completed = array_values(array_filter($sets, fn($s) => in_array($s['state'], ['ok', 'failed'], true)));

    $m['latest'] = $latest ? abd_latest_summary($latest, $cfg, $env['sizes'] ?? null) : null;
    if ($m['latest'] && isset($sets[1])) {
        $m['latest']['prev_size'] = $sets[1]['size'];
        $m['latest']['prev_ts'] = $sets[1]['ts'];
    }
    $m['last_good'] = $lastGood ? ['name' => $lastGood['name'], 'ts' => $lastGood['ts'], 'end' => $lastGood['end']] : null;

    $m['updates'] = abd_updates($sets, $env['docker'] ?? null, $env['versions'] ?? null);

    // ------------------------------------------------------- destination
    $disk = array_key_exists('disk', $env) ? $env['disk'] : ($dest !== '' ? abd_disk($dest) : null);
    $root = $dest !== '' ? abd_scan_dest_root($dest) : ['files' => [], 'dirs' => [], 'total' => 0.0];
    $setsTotal = array_sum(array_map(fn($s) => $s['size'], $sets));
    $m['dest'] = [
        'path' => $dest, 'exists' => $dest !== '' && is_dir($dest), 'disk' => $disk,
        'sets_total' => $setsTotal, 'set_count' => count($sets),
        'loose' => $root, 'oldest' => $sets ? end($sets)['ts'] : null,
        'avg_set' => $completed ? array_sum(array_map(fn($s) => $s['size'], $completed)) / count($completed) : null,
    ];
    $m['runway'] = abd_runway($cfg, $sets, $disk, $root, $interval, $now);

    // ----------------------------------------------------------- calendar
    $m['days'] = abd_calendar($sets, $sched, $now);

    // ------------------------------------------------------ coverage etc.
    $t0 = microtime(true);
    $m['coverage'] = abd_coverage($cfg, $latest, $env['docker'] ?? null, $sources, $env['sizes'] ?? null);
    $m['timings']['coverage'] = round(microtime(true) - $t0, 2);
    $m['verification'] = abd_verification($cfg, $latest, $sets, $env['verify_dir'] ?? null);

    // ------------------------------------------------------------- issues
    // Acknowledged issues are listed apart and don't count towards the status.
    [$m['issues'], $m['issues_acked']] = abd_apply_acks(abd_issues($m, $sets, $now), $env['acks'] ?? []);
    [$m['issues'], $m['issues_acked']] = abd_track_seen($m['issues'], $m['issues_acked'], $env['seen'] ?? [], $now, $env['seen_file'] ?? null);
    $m['status'] = abd_overall_status($m, $now);
    return $m;
}

/* ------------------------------------------------------------------ parts */

function abd_config_summary(array $c): array
{
    $yes = fn($v) => strtolower((string) $v) === 'yes';
    $d = $c['defaults'] ?? [];
    $cs = $c['containerSettings'] ?? [];
    $verifyOn = 0;
    foreach ($cs as $s) {
        $v = ($s['verifyBackup'] ?? '') !== '' ? $s['verifyBackup'] : ($d['verifyBackup'] ?? 'no');
        if ($yes($v)) $verifyOn++;
    }
    $method = ['oneAfterTheOther' => 'One after the other', 'stopAll' => 'Stop all, back up, start all'][$c['backupMethod'] ?? ''] ?? (string) ($c['backupMethod'] ?? '');
    $comp = ['yes' => 'Compressed', 'yesMulticore' => 'zstd, multicore', 'no' => 'Off'][$c['compression'] ?? ''] ?? (string) ($c['compression'] ?? '');
    if (($c['compression'] ?? '') === 'yesMulticore' && !empty($c['compressionCpuLimit'])) $comp .= ' (' . (int) $c['compressionCpuLimit'] . '% CPU cap)';
    if (($c['retentionMode'] ?? 'age') === 'age' || !isset($c['retentionMode'])) {
        $ret = ((int) ($c['deleteBackupsOlderThan'] ?? 0)) . ' days';
        if (!empty($c['keepMinBackups'])) $ret .= ', keep at least ' . (int) $c['keepMinBackups'];
        if ((int) ($c['deleteBackupsOlderThan'] ?? 0) === 0) $ret = 'Keep everything';
    } else {
        $ret = sprintf('%d daily, %d weekly, %d monthly, %d yearly', (int) ($c['keepDaily'] ?? 0),
            (int) ($c['keepWeekly'] ?? 0), (int) ($c['keepMonthly'] ?? 0), (int) ($c['keepYearly'] ?? 0));
    }
    $notify = ['error' => 'Errors only', 'warning' => 'Warnings and errors', 'all' => 'Everything',
               'disabled' => 'Off', 'no' => 'Off'][$c['notification'] ?? ''] ?? (string) ($c['notification'] ?? '');
    $excl = 0;
    foreach ($cs as $s) $excl += count(abd_lines((string) ($s['exclude'] ?? '')));
    return [
        'method' => $method, 'snapshot' => $yes($c['snapshotMode'] ?? 'no'),
        'sources' => abd_lines((string) ($c['allowedSources'] ?? '')),
        'destination' => (string) ($c['destination'] ?? ''),
        'compression' => $comp, 'retention' => $ret,
        'retention_mode' => (string) ($c['retentionMode'] ?? 'age'),
        'verify_default' => $yes($d['verifyBackup'] ?? 'no'), 'verify_on' => $verifyOn, 'containers' => count($cs),
        'update_default' => $yes($d['updateContainer'] ?? 'no'),
        'flash' => $yes($c['flashBackup'] ?? 'no'), 'flash_copy' => (string) ($c['flashBackupCopy'] ?? ''),
        'vm_meta' => $yes($c['backupVMMeta'] ?? 'no'), 'notify' => $notify,
        'include_files' => abd_lines((string) ($c['includeFiles'] ?? '')),
        'global_excl' => abd_lines((string) ($c['globalExclusions'] ?? '')),
        'exclusions' => $excl, 'extra_dest' => (string) ($c['extraDestination'] ?? ''),
        'pre_run' => (string) ($c['preRunScript'] ?? ''), 'post_run' => (string) ($c['postRunScript'] ?? ''),
        'scripts' => count(array_filter([$c['preRunScript'] ?? '', $c['preBackupScript'] ?? '',
            $c['postBackupScript'] ?? '', $c['postRunScript'] ?? ''], fn($v) => $v !== '')),
    ];
}

/**
 * Container updates Appdata Backup installed after each container's backup.
 * Read from the logs: "Auto-Update for 'X' is enabled and update is available"
 * plans one, "'X' updated." confirms it. The set a container was updated in
 * holds its appdata from before the update, so it is the roll-back point.
 */
function abd_updates(array $sets, ?array $docker, ?array $versions = null): array
{
    $runs = [];
    foreach ($sets as $i => $s) {
        $log = $s['log'] ?? null;
        if (!$log) continue;
        $planned = array_values(array_unique($log['updates_planned'] ?? []));
        $updated = array_values(array_unique($log['updated'] ?? []));
        $runs[] = [
            'name' => $s['name'], 'ts' => (int) ($s['start'] ?? $s['ts']), 'newest' => $i === 0, 'done' => (bool) $log['done'],
            'checked' => count(array_unique($log['updates_checked'] ?? [])),
            'planned' => $planned, 'updated' => $updated,
            // Planned but never confirmed. Only meaningful once the run has finished.
            'missed' => $log['done'] ? array_values(array_diff($planned, $updated)) : [],
        ];
    }
    $freq = [];
    foreach ($runs as $r) foreach ($r['updated'] as $n) $freq[$n] = ($freq[$n] ?? 0) + 1;
    arsort($freq);

    $latest = [];
    $first = $runs[0] ?? null;
    if ($first && $first['newest']) {
        $lc = $sets[0]['log']['containers'] ?? [];
        foreach (array_unique(array_merge($first['planned'], $first['updated'])) as $n) {
            $c = $lc[$n] ?? [];
            // Old -> new from the plugin's own version record, when it saw the change.
            $chg = abd_version_change($versions, $n, (int) $first['ts']);
            $now = $versions['containers'][$n] ?? null;
            $latest[] = [
                'name' => $n, 'image' => $docker[$n]['image'] ?? null,
                'from' => $chg ? abd_version_text($chg['from']) : null,
                'to' => $chg ? abd_version_text($chg['to']) : null,
                'now' => $now ? abd_version_text($now) : null,
                'updated' => in_array($n, $first['updated'], true), 'at' => $c['updated_at'] ?? null,
                'start_ok' => $c['start_ok'] ?? null, 'downtime' => $c['downtime'] ?? null,
            ];
        }
        usort($latest, fn($a, $b) => [$a['updated'], $a['at'] ?? PHP_INT_MAX] <=> [$b['updated'], $b['at'] ?? PHP_INT_MAX]);
    }
    return ['runs' => array_slice($runs, 0, 30), 'freq' => $freq, 'latest' => $latest, 'latest_run' => ($first && $first['newest']) ? $first : null,
            'versions' => $versions ? ['dir' => $versions['dir'], 'recorded' => $versions['recorded'], 'count' => count($versions['containers'])] : null];
}

/** Per-container figures for the newest set, largest archive first. */
function abd_latest_summary(array $s, array $cfg, ?array $sizes): array
{
    $log = $s['log'];
    $cs = $cfg['containerSettings'] ?? [];
    $rows = [];
    $folderUse = [];
    $names = array_unique(array_merge(array_keys($s['archives']), array_keys($log['containers'] ?? [])));
    foreach ($names as $n) {
        $lc = $log['containers'][$n] ?? null;
        $tops = [];
        foreach ($lc['paths'] ?? [] as $p) {
            $t = abd_top_folder($p, abd_lines((string) ($cfg['allowedSources'] ?? '')));
            if ($t !== null) $tops[$t] = true;
        }
        foreach ($tops as $t => $_) $folderUse[$t][] = $n;
        $rows[$n] = [
            'name' => $n, 'archive' => $s['archives'][$n] ?? null,
            'prev' => $s['prev_archives'][$n] ?? null,
            'secs' => $lc['secs'] ?? null, 'downtime' => $lc['downtime'] ?? null,
            'group' => $lc['group'] ?? (($cs[$n]['group'] ?? '') ?: null),
            'updated' => $lc['updated'] ?? false, 'start_ok' => $lc['start_ok'] ?? null,
            'novolume' => $lc['novolume'] ?? false, 'stoponly' => $lc['stoponly'] ?? false,
            'external' => $lc['external'] ?? [], 'verify' => $lc['verify'] ?? null,
            'exclude' => abd_lines((string) ($cs[$n]['exclude'] ?? '')),
            'tops' => array_keys($tops), 'appdata' => null, 'shared' => false,
        ];
    }
    foreach ($rows as &$r) {
        if (!$r['tops'] || !$sizes) continue;
        $sum = 0.0; $known = false;
        foreach ($r['tops'] as $t) {
            if (isset($sizes['folders'][$t])) { $sum += (float) $sizes['folders'][$t]; $known = true; }
            if (count($folderUse[$t]) > 1) $r['shared'] = true;
        }
        $r['appdata'] = $known ? $sum : null;
    }
    unset($r);
    uasort($rows, fn($a, $b) => ($b['archive'] ?? -1) <=> ($a['archive'] ?? -1));
    $downtime = array_sum(array_map(fn($r) => $r['downtime'] ?? 0, $rows));
    $steps = [];
    $st = $log['steps'] ?? [];
    foreach ($st as $k => $x) {
        $next = $st[$k + 1]['ts'] ?? ($log['end'] ?? $x['ts']);
        $steps[] = ['name' => $x['name'], 'secs' => $next - $x['ts']];
    }
    return [
        'name' => $s['name'], 'ts' => $s['ts'], 'state' => $s['state'], 'start' => $s['start'], 'end' => $s['end'],
        'duration' => $s['duration'], 'size' => $s['size'], 'files' => $s['files'], 'type' => $s['type'],
        'flash' => $s['flash'], 'flash_size' => $s['flash_size'], 'xml' => $s['xml'],
        'rows' => array_values($rows), 'downtime_total' => $downtime,
        'warnings' => $log['warnings'] ?? [], 'errors' => $log['errors'] ?? [], 'benign' => $log['benign'] ?? 0,
        'soft_errors' => $s['soft_errors'] ?? [], 'ab_failed' => $log['ab_failed'] ?? false,
        'updated' => $log['updated'] ?? [], 'updates_planned' => $log['updates_planned'] ?? [],
        'checksums_logged' => $log['checksums'] ?? null, 'checksum_lines' => $s['checksum_lines'],
        'retention' => $log['retention'] ?? null, 'vm_meta_warning' => $log['vm_meta_warning'] ?? false,
        'steps' => $steps, 'has_log' => $log !== null, 'selected' => $log['selected'] ?? [],
        'prev_size' => null,
    ];
}

/** "/mnt/nvme/appdata/immich/postgres" -> "/mnt/nvme/appdata/immich" when that source is configured. */
function abd_top_folder(string $path, array $sources): ?string
{
    $np = abd_share_path(rtrim($path, '/'));
    foreach ($sources as $src) {
        $src = rtrim($src, '/');
        $ns = abd_share_path($src);
        if (!str_starts_with($np, $ns . '/')) continue;
        $first = explode('/', substr($np, strlen($ns) + 1), 2)[0];
        return $first === '' ? null : $src . '/' . $first;
    }
    return null;
}

/** Space projection: will retention fit, and when does the destination fill? */
function abd_runway(array $cfg, array $sets, ?array $disk, array $root, ?int $interval, int $now): array
{
    $r = ['known' => false];
    $done = array_values(array_filter($sets, fn($s) => $s['state'] === 'ok'));
    if (!$disk || !$done) return $r;
    $setSize = (float) $done[0]['size'];
    $perDay = $interval ? 86400 / $interval : null;
    if ($perDay === null && count($done) >= 2) {
        $span = max(1, $done[0]['ts'] - end($done)['ts']);
        $perDay = (count($done) - 1) / ($span / 86400);
    }
    $mode = (string) ($cfg['retentionMode'] ?? 'age');
    $target = null;
    if ($mode === 'age') {
        $days = (int) ($cfg['deleteBackupsOlderThan'] ?? 0);
        $min = (int) ($cfg['keepMinBackups'] ?? 0);
        if ($days > 0 && $perDay) $target = max($min, (int) ceil($days * $perDay));
    } else {
        $target = (int) ($cfg['keepDaily'] ?? 0) + (int) ($cfg['keepWeekly'] ?? 0)
                + (int) ($cfg['keepMonthly'] ?? 0) + (int) ($cfg['keepYearly'] ?? 0);
        if ($target === 0) $target = null;
    }
    $flashGrowth = 0.0;
    $copy = rtrim((string) ($cfg['flashBackupCopy'] ?? ''), '/');
    if ($copy !== '' && $copy === rtrim((string) ($cfg['destination'] ?? ''), '/') && strtolower((string) ($cfg['flashBackup'] ?? '')) === 'yes') {
        $flashGrowth = (float) ($done[0]['flash_size'] ?? 0);
    }
    $perRun = $setSize + $flashGrowth;
    $free = $disk['free'];
    $setsLeft = $perRun > 0 ? (int) floor($free / $perRun) : null;
    $have = count($sets);
    $toAdd = $target !== null ? max(0, $target - $have) : null;
    $needed = $target !== null ? $target * $setSize : null;
    $fits = $toAdd !== null ? ($toAdd * $perRun) <= $free : null;
    $daysLeft = ($setsLeft !== null && $perDay) ? $setsLeft / $perDay : null;
    return [
        'known' => true, 'set_size' => $setSize, 'per_day' => $perDay, 'target' => $target, 'have' => $have,
        'needed' => $needed, 'to_add' => $toAdd, 'fits' => $fits, 'sets_left' => $setsLeft,
        'days_left' => $daysLeft, 'full_at' => ($fits === false && $daysLeft !== null) ? $now + (int) ($daysLeft * 86400) : null,
        'flash_growth' => $flashGrowth, 'daily_growth' => $perDay ? $perRun * $perDay : null,
        'free' => $free, 'mode' => $mode,
    ];
}

/** Last 30 days, one cell per day. */
function abd_calendar(array $sets, ?array $sched, int $now): array
{
    $byDay = [];
    foreach ($sets as $s) $byDay[date('Y-m-d', $s['ts'])][] = $s;
    $todayRunPending = false;
    if ($sched) {
        $n = abd_cron_next($sched['spec'], $now);
        $todayRunPending = $n !== null && date('Y-m-d', $n) === date('Y-m-d', $now);
    }
    $days = [];
    for ($i = 29; $i >= 0; $i--) {
        $t = strtotime(date('Y-m-d', $now) . " -$i days");
        $k = date('Y-m-d', $t);
        $list = $byDay[$k] ?? [];
        $kind = 'none';
        foreach ($list as $s) {
            $k2 = match ($s['state']) {
                'failed' => 'failed', 'incomplete', 'unknown' => 'warn', 'running' => 'running',
                default => $s['type'] === 'Scheduled' ? 'scheduled' : 'manual',
            };
            $rank = ['failed' => 5, 'warn' => 4, 'running' => 3, 'scheduled' => 2, 'manual' => 1, 'none' => 0];
            if ($rank[$k2] > $rank[$kind]) $kind = $k2;
        }
        if ($kind === 'none' && $i === 0 && $todayRunPending) $kind = 'pending';
        $tip = date('j M', $t) . ': ' . match ($kind) {
            'none' => 'No backup set kept', 'pending' => 'Scheduled run later today',
            default => implode('; ', array_map(fn($s) => $s['type'] . ' ' . $s['state'] . ' at ' . date('H:i', $s['ts']) . ' (' . abd_bytes($s['size']) . ')', $list)),
        };
        $days[] = ['date' => $k, 'ts' => $t, 'kind' => $kind, 'count' => count($list), 'tip' => $tip,
                   'label' => ($i === 29 || date('j', $t) === '1') ? date('j M', $t) : date('j', $t)];
    }
    return $days;
}

/** Who is backed up, who isn't, and what data sits outside every archive. */
function abd_coverage(array $cfg, ?array $latest, ?array $docker, array $sources, ?array $sizes): array
{
    $cs = $cfg['containerSettings'] ?? [];
    $yes = fn($v) => strtolower((string) $v) === 'yes';
    $log = $latest['log'] ?? null;
    $names = $docker !== null ? array_keys($docker)
           : array_values(array_unique(array_merge(array_keys($cs), array_keys($log['containers'] ?? []))));
    $cat = ['archived' => [], 'stoponly' => [], 'skipped' => [], 'novolume' => [], 'missing' => []];
    $byName = [];
    foreach ($names as $n) {
        $lc = $log['containers'][$n] ?? null;
        $c = $cs[$n] ?? [];
        if (isset($latest['archives'][$n])) $k = 'archived';
        elseif ($yes($c['skip'] ?? 'no')) $k = 'skipped';
        elseif ($yes($c['skipBackup'] ?? 'no') || ($lc['stoponly'] ?? false)) $k = 'stoponly';
        elseif ($lc['novolume'] ?? false) $k = 'novolume';
        else $k = 'missing';
        $cat[$k][] = $n;
        $byName[$n] = $k;
    }

    // Which top-level source folders does anything back up?
    $covered = [];
    foreach (($log['containers'] ?? []) as $n => $lc) {
        if (!isset($latest['archives'][$n])) continue;
        foreach ($lc['paths'] as $p) if (($t = abd_top_folder($p, $sources)) !== null) $covered[$t][] = $n;
    }
    $mountedBy = [];
    foreach ($docker ?? [] as $n => $d) {
        foreach ($d['mounts'] as $mt) if (($t = abd_top_folder($mt['src'], $sources)) !== null) $mountedBy[$t][$n] = true;
    }
    foreach (abd_lines((string) ($cfg['includeFiles'] ?? '')) as $p) {
        if (($t = abd_top_folder($p, $sources)) !== null) $covered[$t][] = 'extra files';
    }
    $folders = abd_source_folders($sources, $sizes);
    $unbacked = [];       // nobody backs it up and nobody even mounts it
    foreach ($folders as $p => $f) {
        if (isset($covered[$p]) || isset($mountedBy[$p])) continue;
        $unbacked[] = $f + ['containers' => []];
    }
    // Data mounted only by containers that are not archived (stop-only, skipped):
    // checked per mount, because a stop-only container often lives inside a
    // folder that another container of its group does back up.
    $archivedPaths = [];
    foreach (($log['containers'] ?? []) as $n => $lc) {
        if (isset($latest['archives'][$n])) foreach ($lc['paths'] as $p) $archivedPaths[] = abd_share_path(rtrim($p, '/'));
    }
    foreach (abd_lines((string) ($cfg['includeFiles'] ?? '')) as $p) $archivedPaths[] = abd_share_path(rtrim($p, '/'));
    $stopOnlyData = [];
    foreach ($docker ?? [] as $n => $d) {
        if (!in_array($byName[$n] ?? '', ['stoponly', 'skipped'], true)) continue;
        foreach ($d['mounts'] as $mt) {
            $top = abd_top_folder($mt['src'], $sources);
            if ($top === null) continue;
            $sp = abd_share_path(rtrim($mt['src'], '/'));
            $hit = false;
            foreach ($archivedPaths as $ap) if (abd_path_within($sp, $ap)) { $hit = true; break; }
            if ($hit) continue;
            $key = rtrim($mt['src'], '/');
            $stopOnlyData[$key] ??= ['path' => $key, 'name' => basename($key), 'containers' => [],
                'size' => $sizes['folders'][$key] ?? ($top === $key ? ($sizes['folders'][$top] ?? null) : null)];
            $stopOnlyData[$key]['containers'][] = $n;
        }
    }
    $stopOnlyData = array_values($stopOnlyData);
    // External data the backup leaves out on purpose ("Save external volumes? is No").
    $external = [];
    foreach (($log['containers'] ?? []) as $n => $lc) {
        foreach ($lc['external'] as $p) {
            if (abd_noise_path($p)) continue;
            $external[$p][] = $n;
        }
    }
    ksort($external);
    $excl = [];
    foreach ($cs as $n => $c) foreach (abd_lines((string) ($c['exclude'] ?? '')) as $e) $excl[] = ['container' => $n, 'path' => $e];
    $groups = [];
    foreach ($cfg['containerGroupOrder'] ?? [] as $g => $members) $groups[$g] = $members;
    $total = count($names);
    return [
        'total' => $total, 'cat' => $cat, 'by_name' => $byName, 'docker' => $docker !== null,
        'unbacked' => $unbacked, 'stoponly_data' => $stopOnlyData, 'external' => $external,
        'exclusions' => $excl, 'global_excl' => abd_lines((string) ($cfg['globalExclusions'] ?? '')),
        'groups' => $groups, 'folders' => count($folders), 'sizes_at' => $sizes['generated'] ?? null,
        'stale_config' => $docker !== null ? array_values(array_diff(array_keys($cs), array_keys($docker))) : [],
    ];
}

/** System paths that are never "data" in the coverage sense. */
function abd_noise_path(string $p): bool
{
    return (bool) preg_match('#^(/var/(run|lib/docker|log|cache|tmp)|/run|/dev|/proc|/sys|/etc|/tmp|/usr|/lib|/boot/config$|/mnt$|/mnt/user$|/$)#', $p)
        || str_ends_with($p, 'docker.sock');
}

function abd_verification(array $cfg, ?array $latest, array $sets, ?string $verifyDir): array
{
    $sum = abd_config_summary($cfg);
    $logV = ['ok' => 0, 'failed' => 0, 'skipped' => 0];
    foreach (($latest['log']['containers'] ?? []) as $c) {
        if (isset($logV[$c['verify'] ?? ''])) $logV[$c['verify']]++;
    }
    $noChecksums = [];
    foreach ($sets as $s) if ($s['checksum_lines'] === null && $s['state'] !== 'running') $noChecksums[] = $s['name'];
    $check = null;
    if ($latest && $verifyDir) {
        $check = abd_read_json($verifyDir . '/verify-' . $latest['name'] . '.json');
    }
    return [
        'verify_on' => $sum['verify_on'], 'containers' => $sum['containers'], 'default' => $sum['verify_default'],
        'log' => $logV, 'checksum_lines' => $latest['checksum_lines'] ?? null,
        'checksums_logged' => $latest['log']['checksums'] ?? null,
        'sets_without_checksums' => $noChecksums, 'check' => $check,
    ];
}
