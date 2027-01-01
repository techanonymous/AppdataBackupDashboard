<?php
/* Rules that turn the model into issues and recommendations.
   Each issue: ['sev' => critical|warning|info, 'key' => stable id, 'title', 'body']. */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/absetup.php';

function abd_issue(string $sev, string $key, string $title, string $body): array
{
    return ['sev' => $sev, 'key' => $key, 'title' => $title, 'body' => $body];
}

/* ---- acknowledgements
   An acknowledged issue moves to a collapsed list and stops counting towards
   the status. The fingerprint is key + severity, so an issue comes back when
   it gets worse; keys carry the specifics that make an issue "the same one"
   (e.g. the gap's dates), so a new gap shows again. Stored on flash by ack.php. */

const ABD_ACKS = '/boot/config/plugins/AppdataBackupDashboard/acks.json';

function abd_issue_fp(array $i): string
{
    return substr(md5($i['key'] . '|' . $i['sev']), 0, 12);
}

/** fp => ['at' => ts, 'title' => ...] */
function abd_read_acks(string $file = ABD_ACKS): array
{
    $j = abd_read_json($file);
    return is_array($j['acks'] ?? null) ? $j['acks'] : [];
}

/** Add or remove one acknowledgement. Keeps the newest 200. */
function abd_set_ack(string $fp, bool $on, string $title, int $now, string $file = ABD_ACKS): bool
{
    $acks = abd_read_acks($file);
    if ($on) $acks[$fp] = ['at' => $now, 'title' => $title];
    else unset($acks[$fp]);
    uasort($acks, fn($a, $b) => (int) ($b['at'] ?? 0) <=> (int) ($a['at'] ?? 0));
    $acks = array_slice($acks, 0, 200, true);
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, json_encode(['acks' => (object) $acks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n") === false) return false;
    return @rename($tmp, $file);
}

/** Split issues into [active, acknowledged]; each gets 'fp' (and 'acked_at'). */
function abd_apply_acks(array $issues, array $acks): array
{
    $active = []; $acked = [];
    foreach ($issues as $i) {
        $i['fp'] = abd_issue_fp($i);
        if (isset($acks[$i['fp']])) { $i['acked_at'] = (int) ($acks[$i['fp']]['at'] ?? 0); $acked[] = $i; }
        else $active[] = $i;
    }
    return [$active, $acked];
}

/* ---- first seen
   Issues are recomputed live on every model build, so they clear themselves
   the moment the situation does. To answer "how long has this been showing"
   each fingerprint's first sighting is kept on flash in seen.json. Entries
   untouched for ABD_SEEN_KEEP are pruned, and a fingerprint that comes back
   after being absent for ABD_SEEN_FRESH counts as a new sighting; an ongoing
   issue has its last-seen touched at most every ABD_SEEN_TOUCH, so a reboot
   that skips rebuilds never resets a first-seen date. Written only by model
   rebuilds (cache.php); the CLI probe builds env without 'seen_file' and
   therefore stays read-only. */

const ABD_SEEN        = '/boot/config/plugins/AppdataBackupDashboard/seen.json';
const ABD_SEEN_TOUCH  = 43200;     // rewrite last-seen at most every 12 h
const ABD_SEEN_FRESH  = 1209600;   // absent 14+ days => a new sighting
const ABD_SEEN_KEEP   = 7776000;   // drop entries untouched for 90 days

/** fp => ['first' => ts, 'last' => ts, 'title' => ...] */
function abd_read_seen(string $file = ABD_SEEN): array
{
    $j = abd_read_json($file);
    return is_array($j['seen'] ?? null) ? $j['seen'] : [];
}

/** Atomically store the first-seen record. */
function abd_write_seen(array $store, string $file = ABD_SEEN): bool
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, json_encode(['seen' => (object) $store], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n") === false) return false;
    return @rename($tmp, $file);
}

/**
 * Give every issue a 'seen_first' timestamp against the record in $store
 * and return [active, acknowledged, newStore]. Writes the store to $file
 * only when something actually changed (new sighting, due touch, or prune),
 * so a busy dashboard still writes flash at most a couple of times a day.
 */
function abd_track_seen(array $active, array $acked, array $store, int $now, ?string $file = null): array
{
    $dirty = false;
    $lists = [&$active, &$acked];
    foreach ($lists as &$list) {
        foreach ($list as &$i) {
            $fp = (string) ($i['fp'] ?? '');
            if ($fp === '' || ($i['key'] ?? '') === 'running') continue;
            $e = $store[$fp] ?? null;
            if ($e === null || $now - (int) ($e['last'] ?? 0) > ABD_SEEN_FRESH) {
                $store[$fp] = ['first' => $now, 'last' => $now, 'title' => (string) ($i['title'] ?? '')];
                $dirty = true;
            } elseif ($now - (int) ($e['last'] ?? 0) > ABD_SEEN_TOUCH) {
                $store[$fp]['last'] = $now;
                $dirty = true;
            }
            $i['seen_first'] = (int) $store[$fp]['first'];
        }
        unset($i);
    }
    unset($list, $lists);
    foreach ($store as $fp => $e) {
        if ($now - (int) ($e['last'] ?? 0) > ABD_SEEN_KEEP) { unset($store[$fp]); $dirty = true; }
    }
    if ($file !== null && $dirty) abd_write_seen($store, $file);
    return [$active, $acked, $store];
}

function abd_list_names(array $names, int $max = 6): string
{
    $names = array_values($names);
    if (count($names) <= $max) return implode(', ', $names);
    return implode(', ', array_slice($names, 0, $max)) . ' and ' . (count($names) - $max) . ' more';
}

function abd_issues(array $m, array $sets, int $now): array
{
    $out = [];
    $sched = $m['schedule'];
    $latest = $m['latest'];
    $rw = $m['runway'];
    $dest = $m['dest'];
    $cov = $m['coverage'];
    $ver = $m['verification'];
    $cfg = $m['config'];

    // ---- destination missing / no sets
    if (!$dest['exists']) {
        $out[] = abd_issue('critical', 'dest-missing', 'Backup destination not found',
            'The destination ' . ($dest['path'] ?: '(not set)') . ' does not exist or is not mounted, so no backups can be written.');
    } elseif (!$sets) {
        $out[] = abd_issue('critical', 'no-sets', 'No backup sets found',
            'There are no ab_ folders in ' . $dest['path'] . '. Run a backup from Appdata Backup to create the first one.');
    }

    // ---- latest run outcome
    if ($latest) {
        if ($latest['state'] === 'failed') {
            $first = $latest['errors'][0]['msg'] ?? 'The run was marked as failed.';
            $body = $latest['name'] . ' finished with ' . abd_n(count($latest['errors']), 'error') . '. First: ' . $first;
            if (!empty($latest['ab_failed'])) $body .= ' Appdata Backup flagged the run itself and skipped retention for this set.';
            $out[] = abd_issue('critical', 'last-failed', 'Last backup failed', $body);
        } elseif ($latest['state'] === 'incomplete') {
            $out[] = abd_issue('critical', 'last-incomplete', 'Last backup did not finish',
                $latest['name'] . ' has no "DONE" line in its log and no backup is running. It may have been interrupted, for example by a reboot.');
        } elseif ($latest['state'] === 'running') {
            $out[] = abd_issue('info', 'running', 'A backup is running now',
                'Started ' . abd_date((int) $latest['start']) . '. Containers are being stopped and started one by one. Figures update when it finishes.');
        } elseif (!empty($latest['soft_errors'])) {
            // Backup completed; only the best-effort image update after it failed.
            $seen = [];
            foreach ($latest['soft_errors'] as $e) {
                $who = (string) ($e['who'] ?? 'a container');
                if (isset($seen[$who])) continue;
                $seen[$who] = true;
                $out[] = abd_issue('warning', 'update-failed-' . $who, $who . ': image update did not apply',
                    $e['msg'] . ' The backup itself is fine: ' . $latest['name']
                    . ' finished and Appdata Backup counted the run as successful — image updates run after the archives are written and will be retried next run.');
            }
        }
        foreach ($latest['rows'] as $r) {
            if ($r['start_ok'] === false) {
                $out[] = abd_issue('critical', 'start-failed-' . $r['name'], $r['name'] . ' did not restart',
                    'The log shows the restart of ' . $r['name'] . ' after its backup did not report "done". Check it is running.');
            }
        }
    }

    // ---- stale: nothing recent
    $lastGood = $m['last_good'];
    if ($sets) {
        $limit = $sched['interval'] ? $sched['interval'] + 7200 : 7 * 86400;
        if ($sched['interval'] && $sched['interval'] <= 86400) $limit = max($limit, 26 * 3600);
        $age = $lastGood ? $now - (int) ($lastGood['end'] ?? $lastGood['ts']) : null;
        if ($age === null || $age > $limit) {
            $out[] = abd_issue('critical', 'stale', 'No successful backup in ' . ($age === null ? 'any kept set' : abd_dur($age)),
                ($lastGood ? 'The newest good set is ' . $lastGood['name'] . '. ' : '')
                . ($sched['enabled'] ? 'The schedule (' . $sched['desc'] . ') should have produced a newer one.' : 'Scheduled backups are off.'));
        }
    }
    if (!$sched['enabled']) {
        $out[] = abd_issue('warning', 'no-schedule', 'Scheduled backups are off',
            'Appdata Backup has no schedule, so backups only happen when started by hand. Set a frequency in its settings.');
    }

    // ---- retention runway
    if (!empty($rw['known'])) {
        if ($rw['fits'] === false) {
            $sev = ($rw['days_left'] !== null && $rw['days_left'] < 30) ? 'critical' : 'warning';
            $out[] = abd_issue($sev, 'retention-fit', 'Backup share will fill in about ' . abd_days_text($rw['days_left']),
                sprintf('%s has %s free. Each set is %s and retention keeps %s, which needs about %s. %s',
                    $dest['disk']['mount'] ?? $dest['path'], abd_bytes($rw['free']), abd_bytes($rw['set_size']),
                    $rw['target'] . ' sets', abd_bytes($rw['needed']),
                    'Lower retention, exclude large re-downloadable folders, or move the destination.'));
        }
    }
    if (!empty($dest['disk'])) {
        $usedPct = $dest['disk']['used'] / $dest['disk']['total'] * 100;
        if ($usedPct >= 90 && ($rw['fits'] ?? true) !== false) {
            $out[] = abd_issue('warning', 'dest-full-' . (int) floor($usedPct), sprintf('Destination is %.1f%% full', $usedPct),
                abd_bytes($dest['disk']['free']) . ' free on ' . $dest['disk']['mount'] . '. Retention currently fits, but other data on the share could still fill it.');
        }
    }

    // ---- gaps between kept sets
    $ok = array_values(array_filter($sets, fn($s) => in_array($s['state'], ['ok', 'failed', 'incomplete'], true)));
    if (count($ok) >= 2 && $sched['interval']) {
        $worst = null;
        for ($i = 0; $i < count($ok) - 1; $i++) {
            $gap = $ok[$i]['ts'] - $ok[$i + 1]['ts'];
            if ($gap > $sched['interval'] * 1.5 + 21600 && ($worst === null || $gap > $worst[0])) $worst = [$gap, $ok[$i + 1], $ok[$i]];
        }
        if ($worst) {
            $out[] = abd_issue('warning', 'gap-' . date('Ymd', (int) $worst[1]['ts']) . '-' . date('Ymd', (int) $worst[2]['ts']), 'Gap of ' . abd_days_text($worst[0] / 86400) . ' between backups',
                'No set was kept between ' . abd_date($worst[1]['ts'], false) . ' and ' . abd_date($worst[2]['ts'], false)
                . ' although the schedule is ' . strtolower($sched['desc']) . '. Check the server was up and the schedule was set at the time.');
        }
    }

    // ---- warnings and errors from the newest log
    if ($latest && $latest['state'] !== 'failed') {
        $other = array_values(array_filter($latest['warnings'], fn($w) => !str_contains($w['msg'], 'VM manager is disabled')));
        if ($other) {
            $lines = array_map(fn($w) => $w['who'] . ': ' . $w['msg'], array_slice($other, 0, 3));
            $out[] = abd_issue('warning', 'log-warnings', abd_n(count($other), 'warning') . ' in the last run',
                implode(' · ', $lines) . (count($other) > 3 ? ' · and ' . (count($other) - 3) . ' more in the log.' : ''));
        }
    }

    // ---- verification
    if ($cfg['containers'] > 0 && $ver['verify_on'] === 0) {
        $out[] = abd_issue('warning', 'verify-off', 'Archive verification is off',
            'verifyBackup is "no" for all ' . $cfg['containers'] . ' containers, so no archive has been test-read after writing. Turn it on at least for databases and Home Assistant.');
    }
    if ($ver['log']['failed'] > 0) {
        $out[] = abd_issue('critical', 'verify-failed', abd_n($ver['log']['failed'], 'archive') . ' failed verification',
            'Appdata Backup reported a verification failure in the last run. Check the log for the containers involved.');
    }
    if (!empty($ver['check']) && ($ver['check']['state'] ?? '') === 'done' && (int) ($ver['check']['bad'] ?? 0) > 0) {
        $out[] = abd_issue('critical', 'checksum-bad', abd_n((int) $ver['check']['bad'], 'file') . ' failed the checksum check',
            'Files in ' . ($ver['check']['set'] ?? 'the newest set') . ' no longer match checksums.sha256: ' . abd_list_names($ver['check']['bad_files'] ?? [], 5) . '.');
    }
    if ($latest && $latest['state'] === 'ok' && $latest['checksum_lines'] === null && $latest['has_log'] && $latest['checksums_logged'] !== null) {
        $out[] = abd_issue('warning', 'checksums-missing', 'Checksums file missing',
            'The log says checksums were written but ' . $latest['name'] . ' has no checksums.sha256.');
    }

    // ---- coverage
    if ($cov['cat']['missing']) {
        $out[] = abd_issue('warning', 'not-backed-up', abd_n(count($cov['cat']['missing']), 'container') . ' not in the last backup',
            abd_list_names($cov['cat']['missing']) . (count($cov['cat']['missing']) === 1 ? ' exists but has no archive in the newest set and is not' : ' exist but have no archive in the newest set and are not') . ' set to skip. New containers are picked up on the next run; otherwise check their settings.');
    }
    if ($cov['unbacked']) {
        $sz = array_sum(array_map(fn($f) => $f['size'] ?? 0, $cov['unbacked']));
        $out[] = abd_issue('warning', 'unbacked-folders', 'Appdata folders not in any backup',
            abd_list_names(array_map(fn($f) => $f['name'], $cov['unbacked']))
            . ($sz > 0 ? ' (' . abd_bytes($sz) . ')' : '')
            . ' are in appdata but no container mounts them, so Appdata Backup never archives them. Add them under "Include extra files" or delete them if unused.');
    }
    foreach ($cov['stoponly_data'] as $f) {
        $out[] = abd_issue('info', 'stoponly-' . $f['path'], abd_list_names($f['containers'], 2) . ' data is not backed up',
            abd_list_names($f['containers']) . ' ' . (count($f['containers']) > 1 ? 'are' : 'is') . ' stop-only or skipped, so '
            . $f['path'] . ($f['size'] ? ' (' . abd_bytes($f['size']) . ')' : '') . ' is not in any set. Fine if it can be re-created or re-downloaded.');
    }
    if ($cov['cat']['skipped']) {
        $out[] = abd_issue('info', 'skipped', abd_n(count($cov['cat']['skipped']), 'container') . ' skipped entirely',
            abd_list_names($cov['cat']['skipped']) . ' are set to "Skip?" and are neither stopped nor backed up.');
    }

    // ---- flash copies piling up in the destination root
    $flashLoose = array_values(array_filter($dest['loose']['files'], fn($f) => preg_match('/\.zip$/i', $f['name'])));
    if (count($flashLoose) >= 3) {
        $sz = array_sum(array_map(fn($f) => $f['size'], $flashLoose));
        $out[] = abd_issue('info', 'flash-loose', 'Old flash zips pile up in the destination root',
            'The flash backup copy lands outside the ab_ sets, so retention never deletes it. ' . count($flashLoose)
            . ' zips, ' . abd_bytes($sz) . ' so far. Delete old ones by hand or point the copy somewhere else.');
    }

    // ---- version record not linked to the backups (one click fixes it)
    $su = abd_ab_setup_status($cfg);
    if (!$su['done']) {
        $out[] = abd_issue('info', 'ab-setup', 'Record container versions with each backup',
            'Press "Set up for me" to make Appdata Backup run the dashboard\'s version recorder before and after each backup and keep the record in every set. '
            . 'Your Appdata Backup settings are copied first, and a script you already set is left alone.');
    }

    // ---- VM meta
    if ($latest && $latest['vm_meta_warning']) {
        $out[] = abd_issue('info', 'vm-meta', 'VM metadata warning every run',
            '"Back up VM meta" is on but the VM manager is disabled, which logs a warning on every run. Turn the option off.');
    }

    // ---- long downtime / empty archives
    if ($latest && $latest['rows']) {
        $byDown = $latest['rows'];
        usort($byDown, fn($a, $b) => ($b['downtime'] ?? 0) <=> ($a['downtime'] ?? 0));
        $top = $byDown[0];
        if (($top['downtime'] ?? 0) >= 900) {
            $next = array_filter(array_slice($byDown, 1, 2), fn($r) => ($r['downtime'] ?? 0) > 0);
            $out[] = abd_issue('info', 'downtime', $top['name'] . ' is offline about ' . round($top['downtime'] / 60) . ' minutes a night',
                'Its ' . abd_bytes($top['archive']) . ' archive takes ' . abd_dur($top['secs']) . '.'
                . ($next ? ' ' . implode(' and ', array_map(fn($r) => $r['name'] . ' (' . abd_dur($r['downtime']) . ')', $next)) . ' are next.' : '')
                . ' Consider excluding re-downloadable models or caches.');
        }
        $empty = array_filter($latest['rows'], fn($r) => $r['archive'] !== null && $r['archive'] < 1024);
        if ($empty) {
            $out[] = abd_issue('info', 'empty-archives', count($empty) === 1 ? reset($empty)['name'] . ' archive is empty' : count($empty) . ' archives are empty',
                abd_list_names(array_map(fn($r) => $r['name'] . ' (' . abd_bytes($r['archive']) . ')', $empty))
                . '. Their appdata holds almost nothing, so there is little worth backing up.');
        }
    }

    // ---- container updates that were planned but never confirmed
    $ur = $m['updates']['latest_run'] ?? null;
    if ($ur && $ur['missed']) {
        $n = count($ur['missed']);
        $out[] = abd_issue('warning', 'update-missed', $n === 1 ? 'Update for ' . $ur['missed'][0] . ' was not confirmed' : $n . ' container updates were not confirmed',
            abd_list_names($ur['missed']) . ' had an update scheduled after its backup, but the log never says it was installed. '
            . 'Check the backup log and the Docker tab for that container.');
    }

    $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];
    usort($out, fn($a, $b) => $rank[$a['sev']] <=> $rank[$b['sev']]);
    return $out;
}

function abd_days_text(?float $days): string
{
    if ($days === null) return 'an unknown time';
    if ($days < 1.5) return '1 day';
    if ($days < 14) return round($days) . ' days';
    if ($days < 60) return round($days / 7) . ' weeks';
    return round($days / 30) . ' months';
}

function abd_overall_status(array $m, int $now): array
{
    $n = ['critical' => 0, 'warning' => 0, 'info' => 0];
    foreach ($m['issues'] as $i) $n[$i['sev']]++;
    $level = $n['critical'] ? 'critical' : ($n['warning'] ? 'warning' : 'ok');
    $latest = $m['latest'];
    $parts = [];
    if ($latest) {
        $when = match (true) {
            date('Y-m-d', $latest['ts']) === date('Y-m-d', $now) => 'Last night\'s',
            default => 'The last (' . abd_date($latest['ts'], false) . ')',
        };
        if ($latest['ts'] > $now - 86400 && (int) date('H', $latest['ts']) >= 12) $when = 'Today\'s';
        $parts[] = match ($latest['state']) {
            'ok' => "$when backup completed with no errors",
            'failed' => "$when backup failed",
            'running' => 'A backup is running now',
            default => "$when backup did not finish",
        };
    }
    $crit = array_values(array_filter($m['issues'], fn($i) => $i['sev'] === 'critical' && !in_array($i['key'], ['last-failed', 'last-incomplete'], true)));
    if ($crit) $parts[] = ($latest && $latest['state'] === 'ok' ? 'but ' : '') . lcfirst($crit[0]['title']);
    $s = $parts ? implode(', ', $parts) . '.' : '';
    $counts = [];
    if ($n['critical']) $counts[] = $n['critical'] . ' critical';
    if ($n['warning']) $counts[] = $n['warning'] . ' warning' . ($n['warning'] > 1 ? 's' : '');
    if ($counts) $s .= ' ' . implode(', ', $counts) . '.';
    return [
        'level' => $level, 'counts' => $n,
        'headline' => ['critical' => 'Action needed', 'warning' => 'Attention needed', 'ok' => 'All good'][$level],
        'summary' => trim($s),
    ];
}
