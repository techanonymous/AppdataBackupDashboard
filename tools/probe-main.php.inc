
/* ---------------------------------------------------------------- probe main */
$cfg = abd_read_json(ABD_AB_CFG);
$sizes = abd_read_sizes();
$ver = @parse_ini_file('/etc/unraid-version');
$t0 = microtime(true);
$td = microtime(true);
$docker = abd_docker_containers();
$tDocker = round(microtime(true) - $td, 2);
$env = [
    'now' => time(), 'config' => $cfg, 'status' => abd_read_json(ABD_AB_STAT), 'cron' => abd_read_cron(),
    'docker' => $docker, 'sizes' => $sizes, 'running' => abd_backup_running(),
    'live_log' => ABD_AB_TMP . '/ab.log', 'ab_version' => abd_plugin_version(), 'hostname' => gethostname() ?: '',
    'unraid' => is_array($ver) ? (string) ($ver['version'] ?? '') : '', 'verify_dir' => ABD_CACHE,
];
$m = abd_build_model($env);
$took = round(microtime(true) - $t0, 2);
if (in_array('html', $argv ?? [], true)) { echo abd_render_page($m); exit; }
$l = $m['latest'] ?? null;
$out = [
    'took_s' => $took, 'timings' => ['docker' => $tDocker] + ($m['timings'] ?? []), 'status' => $m['status'], 'tz' => $m['tz'], 'ab_version' => $m['ab_version'],
    'schedule' => ['desc' => $m['schedule']['desc'] ?? null, 'next' => isset($m['schedule']['next']) ? date('c', $m['schedule']['next']) : null],
    'issues' => array_map(fn($i) => strtoupper($i['sev']) . ' | ' . $i['title'] . ' | ' . $i['body'], $m['issues']),
    'sets' => array_map(fn($s) => implode(' | ', [$s['name'], $s['type'], $s['state'], abd_dur($s['duration']), abd_bytes($s['size']),
        'sel ' . $s['selected'], 'w ' . $s['warnings'], 'e ' . $s['errors'], 'upd ' . $s['updates'], 'del ' . $s['deleted'], 'cs ' . var_export($s['checksum_lines'], true)]), $m['sets'] ?? []),
    'dest' => isset($m['dest']['disk']) ? ['free' => abd_bytes($m['dest']['disk']['free']), 'total' => abd_bytes($m['dest']['disk']['total']),
        'sets_total' => abd_bytes($m['dest']['sets_total']), 'loose' => count($m['dest']['loose']['files']) . ' files ' . abd_bytes($m['dest']['loose']['total']),
        'dirs' => $m['dest']['loose']['dirs']] : null,
    'runway' => isset($m['runway']['known']) && $m['runway']['known'] ? array_map(fn($v) => is_float($v) ? round($v, 2) : $v, $m['runway']) : null,
    'days' => implode('', array_map(fn($d) => ['none' => '.', 'scheduled' => 'S', 'manual' => 'M', 'failed' => 'F', 'warn' => 'W', 'running' => 'R', 'pending' => 'p'][$d['kind']], $m['days'] ?? [])),
    'latest_top' => $l ? array_map(fn($r) => implode(' | ', [$r['name'], abd_bytes($r['archive']), abd_dur($r['secs']), abd_dur($r['downtime']),
        $r['prev'] !== null && $r['archive'] !== null ? abd_delta($r['archive'] - $r['prev']) : 'new', $r['group'] ?? '']), array_slice($l['rows'], 0, 15)) : null,
    'latest_rows' => $l ? count($l['rows']) : 0, 'downtime_total' => $l ? abd_dur($l['downtime_total']) : null,
    'warnings' => $l ? array_map(fn($w) => $w['who'] . ': ' . $w['msg'], $l['warnings']) : null,
    'errors' => $l ? array_map(fn($w) => $w['who'] . ': ' . $w['msg'], $l['errors']) : null,
    'coverage' => isset($m['coverage']) ? [
        'total' => $m['coverage']['total'], 'docker' => $m['coverage']['docker'],
        'counts' => array_map('count', $m['coverage']['cat']), 'missing' => $m['coverage']['cat']['missing'],
        'skipped' => $m['coverage']['cat']['skipped'], 'stoponly' => $m['coverage']['cat']['stoponly'],
        'novolume' => $m['coverage']['cat']['novolume'],
        'unbacked' => array_column($m['coverage']['unbacked'], 'name'),
        'stoponly_data' => array_map(fn($f) => $f['path'] . ' <- ' . implode(',', $f['containers']), $m['coverage']['stoponly_data']),
        'external' => array_keys($m['coverage']['external']), 'stale_config' => $m['coverage']['stale_config'],
        'folders' => $m['coverage']['folders'],
    ] : null,
    'verification' => $m['verification'] ?? null,
];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
