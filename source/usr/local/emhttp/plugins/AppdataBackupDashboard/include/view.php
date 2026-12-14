<?php
/* HTML for the dashboard page and the Dashboard tile. Pure functions of the
   model, every value escaped. Layout follows the approved mock-up. */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

const ABD_SEV_LABEL = ['critical' => 'Critical', 'warning' => 'Warning', 'info' => 'Info'];

/**
 * A stat card. $target makes it clickable: "pane:<id>" opens the info pane
 * abd-info-<id> under the cards, "#<id>" jumps to that section of the page.
 */
function abd_card(string $label, string $value, string $sub, string $tone = '', string $target = ''): string
{
    $attr = '';
    if (str_starts_with($target, 'pane:')) {
        $id = substr($target, 5);
        $attr = ' role="button" tabindex="0" aria-expanded="false" aria-controls="abd-info-' . abd_h($id) . '" data-abd-pane="' . abd_h($id) . '" title="Show details"';
    } elseif ($target !== '') {
        $attr = ' role="link" tabindex="0" data-abd-jump="' . abd_h(ltrim($target, '#')) . '" title="Go to the details below"';
    }
    $more = $target !== '' ? '<span class="abd-kpi-more" aria-hidden="true">' . (str_starts_with($target, 'pane:') ? '▾' : '↓') . '</span>' : '';
    return '<div class="abd-kpi' . ($tone ? " abd-tone-$tone" : '') . ($target !== '' ? ' abd-kpi-click' : '') . '"' . $attr . '><div class="abd-kpi-l">' . abd_h($label)
        . $more . '</div><div class="abd-kpi-v">' . $value . '</div><div class="abd-kpi-s">' . $sub . '</div></div>';
}

function abd_section(string $title, string $body, string $class = '', string $id = ''): string
{
    return '<section class="abd-panel ' . $class . '"' . ($id !== '' ? ' id="' . abd_h($id) . '"' : '') . '><h2>' . $title . '</h2>' . $body . '</section>';
}

/** Info pane listing every container by coverage group (opened from the Coverage card). */
function abd_coverage_pane(array $m): string
{
    $c = $m['coverage'];
    $groups = [
        'archived' => ['Archived in the last set', 'ok'],
        'missing'  => ['Not in the last set', 'crit'],
        'stoponly' => ['Stopped but not archived (skipBackup)', 'warn'],
        'skipped'  => ['Skipped entirely', 'warn'],
        'novolume' => ['No volumes, nothing to back up', 'muted'],
    ];
    $rows = '';
    foreach ($groups as $k => [$label, $tone]) {
        $names = $c['cat'][$k] ?? [];
        if (!$names) continue;
        natcasesort($names);
        $rows .= '<tr><th scope="row" class="abd-w30"><span class="abd-v-' . $tone . '">' . abd_h($label) . '</span> (' . count($names) . ')</th><td>'
            . abd_h(implode(', ', $names)) . '</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="2">No containers found.</td></tr>';
    return '<div class="abd-info abd-panel" id="abd-info-coverage" hidden><h2>Coverage details<button type="button" class="abd-info-x" data-abd-close aria-label="Close">×</button></h2>'
        . '<table class="abd-t"><tbody>' . $rows . '</tbody></table>'
        . '<div class="abd-note abd-pad-x">Containers count as archived when the newest set holds their archive. '
        . 'Exclusions, groups and data outside appdata are in the <a href="#abd-sec-coverage" data-abd-jump="abd-sec-coverage">Coverage</a> section below.</div></div>';
}

function abd_icon(string $level): string
{
    $paths = [
        'critical' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5v.5"/>',
        'warning'  => '<path d="M12 3 2 21h20L12 3z"/><path d="M12 10v5M12 18v.5"/>',
        'ok'       => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
        'unknown'  => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6v.6M12 17v.5"/>',
    ];
    return '<svg class="abd-ico" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">'
        . ($paths[$level] ?? $paths['unknown']) . '</svg>';
}

function abd_state_badge(string $state): string
{
    $t = ['ok' => ['OK', 'ok'], 'failed' => ['Failed', 'crit'], 'incomplete' => ['Incomplete', 'warn'],
          'running' => ['Running', 'info'], 'unknown' => ['Unknown', 'warn']][$state] ?? [$state, 'warn'];
    return '<span class="abd-state abd-' . $t[1] . '">' . abd_h($t[0]) . '</span>';
}

/* ------------------------------------------------------------------ page */

function abd_render_page(array $m): string
{
    $h = '<div class="abd-head"><div><div class="abd-crumb">Tools › Backups</div><h1>Backup Dashboard</h1>'
       . '<div class="abd-meta">Data read ' . abd_h(date('j M Y, H:i', $m['generated'])) . ' (server time, ' . abd_h($m['tz']) . ')'
       . ($m['ab_version'] ? ' · Appdata Backup ' . abd_h($m['ab_version']) : '') . '</div></div>'
       . '<div class="abd-actions"><button type="button" class="abd-btn" id="abd-refresh">Refresh</button>'
       . '<a class="abd-btn" href="/Settings/AB.Main">Open Appdata Backup</a></div></div>';

    if (!$m['installed']) {
        return '<div class="abd">' . $h . abd_status_block($m) . '</div>';
    }
    return '<div class="abd">' . $h
        . abd_kpis($m)
        . '<div class="abd-row">' . abd_issues_panel($m) . abd_destination_panel($m) . '</div>'
        . abd_calendar_panel($m)
        . '<div class="abd-row">' . abd_sets_panel($m) . abd_bars_panel($m) . '</div>'
        . abd_containers_panel($m)
        . '<div class="abd-row">' . abd_coverage_panel($m) . abd_config_panel($m) . '</div>'
        . '<div class="abd-foot">Read-only view of Appdata Backup\'s config.json, status.json, cron file, the backup.log in each set, the destination folder and Docker. '
        . 'Nothing is changed. Folder sizes come from a background scan'
        . (!empty($m['coverage']['sizes_at']) ? ' taken ' . abd_h(abd_ago((int) $m['coverage']['sizes_at'], $m['generated'])) : ' that has not finished yet')
        . '.</div></div>';
}

function abd_status_block(array $m): string
{
    $st = $m['status'];
    $lvl = $st['level'];
    $next = $m['schedule']['next'] ?? null;
    $line = '';
    if ($next) {
        $day = date('Y-m-d', $next) === date('Y-m-d', $m['generated']) ? 'today' : (date('Y-m-d', $next) === date('Y-m-d', $m['generated'] + 86400) ? 'tonight' : date('D j M', $next));
        if ($day === 'tonight' && (int) date('H', $next) >= 6) $day = 'tomorrow';
        $line = '<div class="abd-status-next">Next scheduled run: ' . abd_h($day . ', ' . date('j M H:i', $next)) . '</div>';
    } elseif (isset($m['schedule'])) {
        $line = '<div class="abd-status-next">No scheduled run.</div>';
    }
    return '<div class="abd-status abd-lvl-' . abd_h($lvl) . '"><div class="abd-status-h">' . abd_icon($lvl)
        . '<div class="abd-status-t">' . abd_h($st['headline']) . '</div></div><div class="abd-status-b">' . abd_h($st['summary']) . '</div>' . $line . '</div>';
}

function abd_kpis(array $m): string
{
    $l = $m['latest'];
    $out = abd_status_block($m);
    // Last backup
    if ($l) {
        $tone = ['ok' => 'ok', 'failed' => 'crit', 'running' => 'info'][$l['state']] ?? 'warn';
        $val = ['ok' => 'OK', 'failed' => 'Failed', 'running' => 'Running', 'incomplete' => 'Incomplete'][$l['state']] ?? 'Unknown';
        $sub = abd_h(date('j M, H:i', (int) $l['start']) . ($l['end'] ? ' → ' . date('H:i', (int) $l['end']) : ''))
             . '<br>' . abd_h(($l['duration'] !== null ? abd_dur($l['duration']) . ' · ' : '') . abd_ago((int) ($l['end'] ?? $l['start']), $m['generated']));
        $out .= abd_card('Last backup', '<span class="abd-v-' . $tone . '">' . $val . '</span>', $sub, '', '#abd-sec-sets');
    } else {
        $out .= abd_card('Last backup', '<span class="abd-v-crit">None</span>', 'no sets in the destination');
    }
    // Coverage
    $cov = $m['coverage'];
    $arch = count($cov['cat']['archived']);
    $needs = $cov['total'] - count($cov['cat']['novolume']);
    $out .= abd_card('Coverage', abd_h("$arch / $needs"), 'containers with data archived<br>'
        . abd_h('+' . count($cov['cat']['novolume']) . ' with no volumes to back up'), $cov['cat']['missing'] ? 'warn' : '', 'pane:coverage');
    // Last set size
    if ($l) {
        $d = $l['prev_size'] !== null ? abd_delta($l['size'] - $l['prev_size']) . ' vs ' . date('j M', (int) $l['prev_ts']) : 'first set';
        $out .= abd_card('Last set size', abd_h(abd_bytes($l['size'])), abd_h(abd_n($l['files'], 'file')) . '<br>' . abd_h($d), '', '#abd-sec-largest');
    }
    // Sets kept
    $dest = $m['dest'];
    $out .= abd_card('Sets kept', abd_h((string) $dest['set_count']), abd_h(abd_bytes($dest['sets_total']) . ' on disk')
        . '<br>' . ($dest['oldest'] ? abd_h('oldest ' . date('j M', (int) $dest['oldest']) . ' (' . abd_ago((int) $dest['oldest'], $m['generated']) . ')') : ''), '', '#abd-sec-sets');
    // Destination free
    if ($dest['disk']) {
        $rw = $m['runway'];
        $tone = ($rw['fits'] ?? true) === false ? 'crit' : (($dest['disk']['free'] / $dest['disk']['total']) < 0.1 ? 'warn' : '');
        $sub = abd_h(abd_pct($dest['disk']['free'], $dest['disk']['total'], 0) . ' of ' . abd_bytes($dest['disk']['total'], 0));
        if (!empty($rw['known']) && $rw['sets_left'] !== null) $sub .= '<br>' . abd_h('≈ ' . $rw['sets_left'] . ' more ' . ($rw['per_day'] && abs($rw['per_day'] - 1) < 0.01 ? 'nightly ' : '') . 'sets');
        $out .= abd_card('Destination free', '<span class="' . ($tone === 'crit' ? 'abd-v-crit' : '') . '">' . abd_h(abd_bytes($dest['disk']['free'])) . '</span>', $sub, $tone, '#abd-sec-dest');
    }
    return '<section class="abd-kpis">' . $out . '</section>' . abd_coverage_pane($m);
}

function abd_issues_panel(array $m): string
{
    $rows = '';
    foreach ($m['issues'] as $i) {
        $rows .= '<div class="abd-issue"><div class="abd-issue-sev"><span class="abd-sev abd-sev-' . $i['sev'] . '">' . ABD_SEV_LABEL[$i['sev']] . '</span></div>'
               . '<div class="abd-issue-txt"><div class="abd-issue-t">' . abd_h($i['title']) . '</div><div class="abd-issue-b">' . abd_h($i['body']) . '</div></div></div>';
    }
    if ($rows === '') $rows = '<div class="abd-empty">No issues found. Backups are running on schedule, retention fits, and every container with data is covered.</div>';
    return abd_section('Issues &amp; recommendations', '<div class="abd-issues">' . $rows . '</div>', 'abd-grow', 'abd-sec-issues');
}

function abd_destination_panel(array $m): string
{
    $d = $m['dest'];
    $rw = $m['runway'];
    $b = '<div class="abd-pad"><div class="abd-path">' . abd_h($d['path'] . '/') . '</div>';
    if ($d['disk']) {
        $t = $d['disk']['total'];
        $backups = $d['sets_total'] + $d['loose']['total'];
        $other = max(0, $d['disk']['used'] - $backups);
        $usedPct = $d['disk']['used'] / $t * 100;
        $b .= '<div><div class="abd-bar-h"><span>Share ' . abd_h($d['disk']['mount']) . '</span><span class="' . ($usedPct >= 90 ? 'abd-v-crit' : '') . '"><b>'
            . abd_h(number_format($usedPct, 1)) . '% used</b></span></div>'
            . '<div class="abd-bar" role="img" aria-label="' . abd_h(sprintf('Other data %s, backups %s, free %s', abd_bytes($other), abd_bytes($backups), abd_bytes($d['disk']['free']))) . '">'
            . '<div class="abd-seg-other" style="width:' . round($other / $t * 100, 2) . '%"></div>'
            . '<div class="abd-seg-backup" style="width:' . max(0.4, round($backups / $t * 100, 2)) . '%"></div></div>'
            . '<div class="abd-legend"><span><i class="abd-sw abd-seg-other"></i> Other data ' . abd_h(abd_bytes($other)) . '</span>'
            . '<span><i class="abd-sw abd-seg-backup"></i> Backups ' . abd_h(abd_bytes($backups)) . '</span>'
            . '<span><i class="abd-sw abd-sw-free"></i> Free ' . abd_h(abd_bytes($d['disk']['free'])) . '</span></div></div>';
    }
    if (!empty($rw['known'])) {
        if ($rw['fits'] === false) {
            $b .= '<div class="abd-callout abd-callout-crit"><strong>Retention won\'t fit.</strong> Keeping ' . abd_h((string) $rw['target']) . ' sets of '
                . abd_h(abd_bytes($rw['set_size'])) . ' needs about ' . abd_h(abd_bytes($rw['needed'])) . '. At the current rate the free '
                . abd_h(abd_bytes($rw['free'])) . ' runs out' . ($rw['full_at'] ? ' around ' . abd_h(date('j M', $rw['full_at'])) : '') . '.</div>';
        } elseif ($rw['target'] !== null) {
            $b .= '<div class="abd-callout abd-callout-ok"><strong>Retention fits.</strong> ' . abd_h((string) $rw['target']) . ' sets need about '
                . abd_h(abd_bytes($rw['needed'])) . '; ' . abd_h((string) $rw['to_add']) . ' more to go before old sets start being deleted.</div>';
        }
        $rows = [
            ['Backup sets (' . $d['set_count'] . ')', abd_bytes($d['sets_total']), ''],
            ['Loose files in root', abd_bytes($d['loose']['total']) . ($d['loose']['files'] ? ' (' . count($d['loose']['files']) . ')' : ''), ''],
            ['Average set', abd_bytes($d['avg_set']), ''],
            ['Growth per day', $rw['daily_growth'] !== null ? '+' . abd_bytes($rw['daily_growth']) : '—', ''],
            ['Space for retention', $rw['needed'] !== null ? abd_bytes($rw['needed']) : '—', $rw['fits'] === false ? 'abd-v-crit' : ''],
        ];
        $b .= '<table class="abd-t"><tbody>';
        foreach ($rows as $r) $b .= '<tr><th scope="row">' . abd_h($r[0]) . '</th><td class="abd-num ' . $r[2] . '">' . abd_h($r[1]) . '</td></tr>';
        $b .= '</tbody></table>';
    }
    return abd_section('Destination', $b . '</div>', 'abd-side', 'abd-sec-dest');
}

function abd_calendar_panel(array $m): string
{
    $cells = '';
    foreach ($m['days'] as $d) {
        $cells .= '<div class="abd-day" title="' . abd_h($d['tip']) . '"><div class="abd-day-box abd-day-' . $d['kind'] . '">'
                . ($d['count'] > 1 ? '<span>' . $d['count'] . '</span>' : '') . '</div><div class="abd-day-l">' . abd_h($d['label']) . '</div></div>';
    }
    $leg = '<div class="abd-legend"><span><i class="abd-sw abd-day-scheduled"></i> Scheduled run OK</span><span><i class="abd-sw abd-day-manual"></i> Manual run OK</span>'
         . '<span><i class="abd-sw abd-day-failed"></i> Failed</span><span><i class="abd-sw abd-day-warn"></i> Incomplete</span>'
         . '<span><i class="abd-sw abd-day-none"></i> No set kept</span>'
         . '<span>Only sets still in the destination show; ones retention has deleted do not.</span></div>';
    return abd_section('Last 30 days', '<div class="abd-pad"><div class="abd-cal">' . $cells . '</div>' . $leg . '</div>');
}

function abd_sets_panel(array $m): string
{
    $rows = '';
    foreach ($m['sets'] as $s) {
        $res = abd_state_badge($s['state']);
        $bits = [];
        if ($s['errors']) $bits[] = abd_n($s['errors'], 'error');
        if ($s['warnings']) $bits[] = abd_n($s['warnings'], 'warning');
        if ($s['updates']) $bits[] = abd_n($s['updates'], 'update');
        if ($s['deleted']) $bits[] = 'deleted ' . abd_n($s['deleted'], 'old set');
        if ($s['checksum_lines'] === null && $s['state'] === 'ok') $bits[] = 'no checksums';
        $rows .= '<tr><td>' . abd_h($s['name']) . '</td><td>' . abd_h($s['type']) . '</td><td>' . abd_h(date('j M H:i', (int) $s['start'])) . '</td>'
            . '<td class="abd-num">' . abd_h(abd_dur($s['duration'])) . '</td><td class="abd-num">' . abd_h(abd_bytes($s['size'])) . '</td>'
            . '<td class="abd-num">' . abd_h((string) $s['archive_count']) . '</td>'
            . '<td>' . $res . ($bits ? ' · ' . abd_h(implode(', ', $bits)) : '') . '</td></tr>';
    }
    if ($rows === '') $rows = '<tr><td colspan="7">No sets yet.</td></tr>';
    return abd_section('Backup sets', '<div class="abd-scroll"><table class="abd-t abd-wide"><thead><tr><th scope="col">Set</th><th scope="col">Type</th><th scope="col">Started</th>'
        . '<th scope="col" class="abd-num">Duration</th><th scope="col" class="abd-num">Size</th><th scope="col" class="abd-num" title="Container archives in the set">Archives</th>'
        . '<th scope="col">Result</th></tr></thead><tbody>' . $rows . '</tbody></table></div>', 'abd-grow', 'abd-sec-sets');
}

function abd_bars_panel(array $m): string
{
    $sets = array_reverse(array_slice($m['sets'], 0, 10));
    if (!$sets) return '';
    $max = max(array_map(fn($s) => $s['size'], $sets)) ?: 1;
    $bars = ''; $labels = '';
    foreach ($sets as $s) {
        $cls = $s['state'] !== 'ok' ? 'abd-day-failed' : ($s['type'] === 'Scheduled' ? 'abd-day-scheduled' : 'abd-day-manual');
        $bars .= '<div class="abd-bcol"><div class="abd-bval">' . abd_h(abd_bytes($s['size'], 0)) . '</div><div class="abd-bbar ' . $cls . '" style="height:'
               . max(2, (int) round($s['size'] / $max * 150)) . 'px" title="' . abd_h($s['name']) . '"></div></div>';
        $labels .= '<div class="abd-blab">' . abd_h(date('j M', (int) $s['ts'])) . '<br>' . abd_h(abd_dur($s['duration'])) . '</div>';
    }
    $note = '';
    $first = $sets[0]; $last = end($sets);
    if (count($sets) >= 2 && $first['size'] > 0 && abs($last['size'] - $first['size']) / $first['size'] > 0.15) {
        $note = '<div class="abd-note">Set size changed by ' . abd_h(abd_delta($last['size'] - $first['size'])) . ' between ' . abd_h(date('j M', (int) $first['ts']))
              . ' and ' . abd_h(date('j M', (int) $last['ts'])) . ', usually because exclusions or containers changed.</div>';
    }
    return abd_section('Set size &amp; duration', '<div class="abd-pad"><div class="abd-bars">' . $bars . '</div><div class="abd-blabs">' . $labels . '</div>' . $note . '</div>', 'abd-side');
}

function abd_containers_panel(array $m): string
{
    $l = $m['latest'];
    if (!$l || !$l['rows']) return '';
    $rows = array_values(array_filter($l['rows'], fn($r) => $r['archive'] !== null));
    $prevDate = $l['prev_ts'] ?? null;
    $tr = function (array $r) use ($l): string {
        $notes = [];
        if ($r['group']) $notes[] = $r['group'] . ' group';
        if ($r['exclude']) $notes[] = abd_n(count($r['exclude']), 'exclusion');
        if ($r['external']) $notes[] = abd_n(count(array_filter($r['external'], fn($p) => !abd_noise_path($p))), 'external path') . ' left out';
        if ($r['updated']) $notes[] = 'updated after backup';
        if ($r['verify'] === 'ok') $notes[] = 'verified';
        if ($r['verify'] === 'failed') $notes[] = 'VERIFY FAILED';
        if ($r['start_ok'] === false) $notes[] = 'restart failed';
        $notes = array_filter($notes, fn($n) => !str_starts_with($n, '0 '));
        $down = $r['downtime'];
        return '<tr><td>' . abd_h($r['name']) . '</td><td class="abd-num">' . abd_h($r['appdata'] !== null ? abd_bytes($r['appdata']) . ($r['shared'] ? '*' : '') : '—') . '</td>'
            . '<td class="abd-num">' . abd_h(abd_bytes($r['archive'])) . '</td><td class="abd-num">' . abd_h(abd_dur($r['secs'])) . '</td>'
            . '<td class="abd-num' . ($down !== null && $down >= 300 ? ' abd-v-warn' : '') . '">' . abd_h(abd_dur($down)) . '</td>'
            . '<td class="abd-num">' . abd_h($r['prev'] !== null ? abd_delta($r['archive'] - $r['prev']) : 'new') . '</td>'
            . '<td>' . abd_h(implode(' · ', $notes)) . '</td></tr>';
    };
    $head = '<thead><tr><th scope="col">Container</th><th scope="col" class="abd-num">Appdata</th><th scope="col" class="abd-num">Archive</th><th scope="col" class="abd-num">Backup time</th>'
          . '<th scope="col" class="abd-num">Downtime</th><th scope="col" class="abd-num">' . ($prevDate ? 'vs ' . abd_h(date('j M', (int) $prevDate)) : 'Change') . '</th><th scope="col">Notes</th></tr></thead>';
    $top = array_slice($rows, 0, 15);
    $rest = array_slice($rows, 15);
    $body = '<div class="abd-scroll"><table class="abd-t abd-wide">' . $head . '<tbody>' . implode('', array_map($tr, $top));
    if ($l['flash']) {
        $body .= '<tr><td>Flash drive (zip)</td><td class="abd-num">—</td><td class="abd-num">' . abd_h(abd_bytes($l['flash_size'])) . '</td><td class="abd-num">'
            . abd_h(abd_dur(abd_step_secs($l, 'flash'))) . '</td><td class="abd-num">—</td><td class="abd-num"></td><td>'
            . abd_h($m['config']['flash_copy'] ? 'Also copied to ' . $m['config']['flash_copy'] : '') . '</td></tr>';
    }
    $body .= '</tbody></table></div>';
    if ($rest) {
        $body .= '<details class="abd-more"><summary>Show the other ' . count($rest) . ' archives</summary><div class="abd-scroll"><table class="abd-t abd-wide">'
               . $head . '<tbody>' . implode('', array_map($tr, $rest)) . '</tbody></table></div></details>';
    }
    $shared = array_filter($rows, fn($r) => $r['shared']);
    $top1 = $rows;
    usort($top1, fn($a, $b) => ($b['downtime'] ?? 0) <=> ($a['downtime'] ?? 0));
    $foot = [];
    if ($shared) $foot[] = '* folder shared with other containers in its group.';
    $foot[] = 'Showing ' . min(15, count($rows)) . ' of ' . abd_n(count($rows), 'container archive') . ($l['flash'] ? ', plus the flash zip' : '') . '.';
    if ($l['downtime_total'] > 0 && $top1) {
        $foot[] = 'Container downtime added up to ' . abd_dur($l['downtime_total']) . ', and ' . $top1[0]['name'] . ' was '
                . round(($top1[0]['downtime'] ?? 0) / $l['downtime_total'] * 100) . '% of it.';
    }
    $title = 'Largest containers · ' . ($l['state'] === 'running' ? 'running now' : 'last run');
    return abd_section(abd_h($title), $body . '<div class="abd-note abd-pad-x">' . abd_h(implode(' ', $foot)) . '</div>', '', 'abd-sec-largest');
}

function abd_step_secs(array $l, string $needle): ?int
{
    foreach ($l['steps'] as $s) if (stripos($s['name'], $needle) !== false) return $s['secs'];
    return null;
}

function abd_coverage_panel(array $m): string
{
    $c = $m['coverage'];
    $t = max(1, $c['total']);
    $segs = [['archived', 'Archived', 'abd-c-ok'], ['stoponly', 'Stop only, by choice', 'abd-c-warn'], ['skipped', 'Skipped', 'abd-c-skip'],
             ['novolume', 'No volumes', 'abd-c-none'], ['missing', 'Not in last run', 'abd-c-crit']];
    $bar = ''; $leg = '';
    foreach ($segs as [$k, $label, $cls]) {
        $n = count($c['cat'][$k]);
        if (!$n) continue;
        $bar .= '<div class="' . $cls . '" style="width:' . round($n / $t * 100, 2) . '%" title="' . abd_h("$label: $n") . '"></div>';
        $leg .= '<span><i class="abd-sw ' . $cls . '"></i> ' . abd_h("$label $n") . '</span>';
    }
    $rows = [];
    if ($c['cat']['missing']) $rows[] = ['Not in last run', implode(', ', $c['cat']['missing'])];
    if ($c['cat']['stoponly']) {
        $txt = [];
        foreach ($c['cat']['stoponly'] as $n) {
            $d = array_values(array_filter($c['stoponly_data'], fn($f) => in_array($n, $f['containers'], true)));
            $txt[] = $n . ($d ? ' (its ' . ($d[0]['size'] ? abd_bytes($d[0]['size']) . ' ' : '') . basename($d[0]['path']) . ' folder is not in any backup)' : '');
        }
        $rows[] = ['Stop only (skipBackup)', implode(', ', $txt)];
    }
    if ($c['cat']['skipped']) $rows[] = ['Skipped entirely', implode(', ', $c['cat']['skipped'])];
    if ($c['cat']['novolume']) $rows[] = ['No volumes', implode(', ', $c['cat']['novolume'])];
    if ($c['groups']) {
        $g = [];
        foreach ($c['groups'] as $name => $members) $g[] = $name . ' (' . count($members) . ')';
        $rows[] = ['Groups, stopped together', implode(', ', $g)];
    }
    if ($c['exclusions'] || $c['global_excl']) {
        $per = [];
        foreach ($c['exclusions'] as $e) $per[$e['container']][] = basename($e['path']);
        $txt = abd_n(count($c['exclusions']), 'path') . ' across ' . abd_n(count($per), 'container') . ' (';
        $bits = [];
        foreach ($per as $n => $ps) $bits[] = $n . ': ' . implode(', ', $ps);
        $txt .= implode('; ', $bits) . ')';
        if ($c['global_excl']) $txt .= '; global: ' . implode(', ', $c['global_excl']);
        $rows[] = ['Exclusions', $txt];
    }
    if ($c['unbacked']) {
        $sz = array_sum(array_map(fn($f) => $f['size'] ?? 0, $c['unbacked']));
        $rows[] = ['Appdata not in any backup', implode(', ', array_map(fn($f) => $f['name'] . ($f['size'] ? ' (' . abd_bytes($f['size']) . ')' : ''), $c['unbacked']))
            . ' (no container mounts them' . ($sz ? ', ' . abd_bytes($sz) . ' in total' : '') . ')'];
    }
    if ($c['external']) {
        $txt = [];
        foreach ($c['external'] as $p => $who) $txt[] = $p . ' (' . implode(', ', array_unique($who)) . ')';
        $rows[] = ['External data not covered', implode(', ', $txt)];
    }
    if ($c['stale_config']) $rows[] = ['Settings for removed containers', implode(', ', $c['stale_config'])];
    $tbl = '<table class="abd-t"><thead><tr><th scope="col" class="abd-w30">Group</th><th scope="col">Containers</th></tr></thead><tbody>';
    foreach ($rows as $r) $tbl .= '<tr><td>' . abd_h($r[0]) . '</td><td>' . abd_h($r[1]) . '</td></tr>';
    $tbl .= '</tbody></table>';
    $note = $c['docker'] ? '' : '<div class="abd-note">Docker is not running, so coverage is based on Appdata Backup\'s settings and the last log only.</div>';
    return abd_section('Coverage · ' . abd_h(abd_n($c['total'], 'container')), '<div class="abd-pad"><div class="abd-bar abd-bar-l">' . $bar . '</div><div class="abd-legend">' . $leg . '</div>' . $note . $tbl . '</div>', 'abd-grow', 'abd-sec-coverage');
}

function abd_config_panel(array $m): string
{
    $c = $m['config'];
    $v = $m['verification'];
    $l = $m['latest'];
    $warn = 'abd-v-warn';
    $rows = [
        ['Schedule', $m['schedule']['desc'] . ($m['schedule']['extra'] ? ' (+' . $m['schedule']['extra'] . ' extra)' : ''), $m['schedule']['enabled'] ? '' : $warn],
        ['Method', $c['method'] . ($c['snapshot'] ? ', snapshots' : ''), ''],
        ['Source', implode(', ', $c['sources']), ''],
        ['Compression', $c['compression'], ''],
        ['Retention', $c['retention'], ''],
        ['Update containers', $c['update_default'] ? 'Yes, after backup' : 'No', ''],
        ['Flash backup', $c['flash'] ? 'Yes' . ($c['flash_copy'] ? ', plus copy to ' . $c['flash_copy'] : '') : 'No', $c['flash'] ? '' : $warn],
        ['VM metadata', $c['vm_meta'] ? ($l && $l['vm_meta_warning'] ? 'Yes, but VM manager disabled' : 'Yes') : 'No', $l && $l['vm_meta_warning'] ? $warn : ''],
        ['Notifications', $c['notify'], ''],
    ];
    if ($c['include_files']) $rows[] = ['Extra files', implode(', ', $c['include_files']), ''];
    if ($c['extra_dest']) $rows[] = ['Extra destination', $c['extra_dest'], ''];
    $tbl = '<table class="abd-t"><tbody>';
    foreach ($rows as $r) $tbl .= '<tr><th scope="row" class="abd-w45">' . abd_h($r[0]) . '</th><td class="' . $r[2] . '">' . abd_h($r[1]) . '</td></tr>';
    $tbl .= '</tbody></table>';

    // Verification
    $vr = [];
    $vr[] = ['Verify archives', $v['verify_on'] === 0 ? 'Off for all' : ($v['verify_on'] . ' of ' . $v['containers'] . ' containers'), $v['verify_on'] === 0 ? $warn : ''];
    if ($v['log']['ok'] || $v['log']['failed']) {
        $vr[] = ['Verified last run', $v['log']['ok'] . ' OK' . ($v['log']['failed'] ? ', ' . $v['log']['failed'] . ' failed' : ''), $v['log']['failed'] ? 'abd-v-crit' : ''];
    }
    $cs = $v['checksum_lines'];
    $vr[] = ['Checksums', $cs === null ? 'Not written' : 'Written (' . $cs . ' files)' . ($v['checksums_logged'] !== null && $v['checksums_logged'] !== $cs ? ', log says ' . $v['checksums_logged'] : ''),
             $cs === null ? $warn : ''];
    if ($v['sets_without_checksums']) $vr[] = ['Sets without checksums', implode(', ', $v['sets_without_checksums']), $warn];
    $chk = $v['check'];
    $chkTxt = 'Not run';
    $chkCls = '';
    if ($chk) {
        if (($chk['state'] ?? '') === 'running') $chkTxt = 'Running since ' . date('H:i', (int) ($chk['started'] ?? 0));
        elseif ((int) ($chk['bad'] ?? 0) > 0) { $chkTxt = $chk['bad'] . ' of ' . ($chk['total'] ?? '?') . ' files failed'; $chkCls = 'abd-v-crit'; }
        else $chkTxt = 'All ' . ($chk['total'] ?? '?') . ' files match (' . date('j M H:i', (int) ($chk['finished'] ?? 0)) . ', ' . abd_dur((int) ($chk['took'] ?? 0)) . ')';
    }
    $vr[] = ['Checksum check of newest set', $chkTxt, $chkCls];
    $vt = '<table class="abd-t"><tbody>';
    foreach ($vr as $r) $vt .= '<tr><th scope="row" class="abd-w45">' . abd_h($r[0]) . '</th><td class="' . $r[2] . '">' . abd_h($r[1]) . '</td></tr>';
    $vt .= '</tbody></table>';
    $btn = ($l && $cs !== null && ($chk['state'] ?? '') !== 'running')
        ? '<div class="abd-pad"><button type="button" class="abd-btn" id="abd-verify" data-set="' . abd_h($l['name']) . '">Check checksums of ' . abd_h($l['name']) . '</button>'
          . '<div class="abd-note">Reads every file in the set once at idle priority and compares it with checksums.sha256. Nothing is written to the backup. Takes a while for large sets.</div></div>'
        : '';
    return '<div class="abd-side abd-col">' . abd_section('Configuration', $tbl) . abd_section('Verification', $vt . $btn) . '</div>';
}

/* ------------------------------------------------------------------ tile */

function abd_render_tile_body(array $m): string
{
    $st = $m['status'];
    $l = $m['latest'] ?? null;
    $rows = [];
    if ($l) {
        $rows[] = ['Last backup', ['ok' => 'OK', 'failed' => 'Failed', 'running' => 'Running'][$l['state']] ?? ucfirst($l['state']), $l['state'] === 'ok' ? 'ok' : ($l['state'] === 'running' ? '' : 'crit')];
        $rows[] = ['Finished', $l['end'] ? date('j M H:i', (int) $l['end']) . ' (' . abd_ago((int) $l['end'], $m['generated']) . ')' : '—', ''];
        $rows[] = ['Set size', abd_bytes($l['size']) . ' in ' . abd_dur($l['duration']), ''];
    }
    if (!empty($m['schedule']['next'])) $rows[] = ['Next run', date('D j M H:i', (int) $m['schedule']['next']), ''];
    if (!empty($m['dest']['disk'])) {
        $rw = $m['runway'];
        $rows[] = ['Destination free', abd_bytes($m['dest']['disk']['free']) . (!empty($rw['known']) && $rw['sets_left'] !== null ? ' (≈' . $rw['sets_left'] . ' sets)' : ''), ($rw['fits'] ?? true) === false ? 'crit' : ''];
    }
    if (!empty($m['coverage'])) {
        $c = $m['coverage'];
        $rows[] = ['Coverage', count($c['cat']['archived']) . ' / ' . ($c['total'] - count($c['cat']['novolume'])) . ' containers', $c['cat']['missing'] ? 'warn' : ''];
    }
    $h = '<div class="abd-tile-sum abd-lvl-' . abd_h($st['level']) . '">' . abd_h($st['summary']) . '</div>';
    foreach ($rows as $r) {
        $h .= '<p class="abd-tile-row">' . abd_h($r[0]) . ' <span class="' . ($r[2] ? 'abd-v-' . $r[2] : '') . '">' . abd_h($r[1]) . '</span></p>';
    }
    $top = array_slice(array_values(array_filter($m['issues'], fn($i) => $i['sev'] !== 'info')), 0, 3);
    if ($top) {
        $h .= '<ul class="abd-tile-issues">';
        foreach ($top as $i) $h .= '<li><span class="abd-sev abd-sev-' . $i['sev'] . '">' . ABD_SEV_LABEL[$i['sev']] . '</span> ' . abd_h($i['title']) . '</li>';
        $h .= '</ul>';
    }
    return $h;
}
