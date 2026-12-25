<?php
/* Parser for Appdata Backup's backup.log / ab.log.

   Line shape (plugin 2026.12.x):
     [14.12.2026 01:02:24][ℹ️][linkwarden][Linkwarden] Stopping Linkwarden...  done! (took 1 seconds)
     [14.12.2026 01:03:37][⚠️][Linkwarden] Skipping verification for this container because it's not wanted!
   i.e. [date time][severity emoji][context][optional sub-context] message.
   The context is "Main", a container, or a group with the container as the
   sub-context. Everything here is pure string work so it can be unit tested. */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

const ABD_LINE_RE = '/^\[(\d{2})\.(\d{2})\.(\d{4}) (\d{2}):(\d{2}):(\d{2})\]\[([^\]]*)\]\[([^\]]+)\](?:\[([^\]]+)\])?\s?(.*)$/u';

/** Warnings the plugin prints for every container on purpose; counted, not listed. */
function abd_benign_warning(string $msg): bool
{
    return str_contains($msg, 'Skipping verification for this container because it\'s not wanted')
        || str_contains($msg, 'does not have any volume to back up');
}

function abd_severity(string $emoji): string
{
    if (str_contains($emoji, '⚠')) return 'warning';
    foreach (['❌', '⛔', '🛑', '❗', '‼', '🔥'] as $e) if (str_contains($emoji, $e)) return 'error';
    return 'info';
}

/** Is this error about the best-effort image update that Appdata Backup does
 *  AFTER all archives are written, rather than about the backup data itself?
 *  Any data-shaped word in the message means it is not update-only. */
function abd_update_phase_error(string $msg): bool
{
    if (preg_match('/archiv|checksum|backup|writ|disk|space|stop|restart|restor/i', $msg)) return false;
    return (bool) preg_match('/updat/i', $msg);
}

/** Parse log text. $limit caps how many issue lines are kept. */
function abd_parse_log(string $text, int $limit = 200): array
{
    $r = [
        'lines' => 0, 'start' => null, 'end' => null, 'done' => false, 'ab_failed' => false,
        'source' => null, 'target' => null, 'method' => null,
        'selected' => [], 'containers' => [], 'steps' => [],
        'warnings' => [], 'errors' => [], 'benign' => 0,
        'updates_planned' => [], 'updated' => [], 'updates_checked' => [],
        'flash' => false, 'flash_copy' => null, 'checksums' => null,
        'retention' => null, 'deleted' => 0, 'vm_meta_warning' => false,
        'groups' => [],
    ];
    $step = '';
    foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
        if ($line === '' || !preg_match(ABD_LINE_RE, $line, $m)) continue;
        $r['lines']++;
        $ts = mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[1], (int) $m[3]);
        if ($ts === false) continue;
        $r['start'] ??= $ts;
        $r['end'] = $ts;
        $sev  = abd_severity($m[7]);
        $ctx  = $m[8];
        $sub  = $m[9] !== '' ? $m[9] : null;
        $msg  = trim($m[10]);
        $name = $sub ?? ($ctx === 'Main' ? null : $ctx);
        if ($sub !== null) $r['groups'][$ctx][$sub] = true;

        if ($sev !== 'info') {
            if (abd_benign_warning($msg)) $r['benign']++;
            else {
                $key = $sev === 'error' ? 'errors' : 'warnings';
                if (count($r[$key]) < $limit) {
                    $entry = ['ts' => $ts, 'who' => $name ?? 'Main', 'msg' => $msg];
                    if ($sev === 'error') $entry['kind'] = abd_update_phase_error($msg) ? 'update' : 'run';
                    $r[$key][] = $entry;
                }
                if ($ctx === 'Main' && str_contains($msg, 'VM manager is disabled')) $r['vm_meta_warning'] = true;
            }
        }

        if ($name === null) {           // ---- Main context
            if (preg_match('/^Step (\d+)\/(\d+): (.+)$/', $msg, $x)) {
                $step = $x[3];
                $r['steps'][] = ['n' => (int) $x[1], 'of' => (int) $x[2], 'name' => $step, 'ts' => $ts];
            } elseif (str_starts_with($msg, 'DONE!')) {
                $r['done'] = true;
            } elseif (str_contains($msg, 'RETENTION WILL NOT BE CHECKED')) {
                $r['ab_failed'] = true;    // Appdata Backup's own failure verdict
            } elseif (preg_match('/^Backing up from: (.+)$/', $msg, $x)) {
                $r['source'] = $x[1];
            } elseif (preg_match('/^Backing up to: (.+)$/', $msg, $x)) {
                $r['target'] = $x[1];
            } elseif (preg_match('/^Selected containers: (.*)$/', $msg, $x)) {
                $r['selected'] = array_values(array_filter(array_map('trim', explode(',', $x[1]))));
            } elseif (preg_match('/^Method: (.+)$/', $msg, $x)) {
                $r['method'] = $x[1];
            } elseif (preg_match("/^Auto-Update for '(.+)' is enabled and update is available/", $msg, $x)) {
                $r['updates_planned'][] = $x[1];
                $r['updates_checked'][] = $x[1];
            } elseif (preg_match("/^Auto-Update for '(.+)' is enabled but no update is available/", $msg, $x)) {
                $r['updates_checked'][] = $x[1];
            } elseif (str_starts_with($msg, 'Flash backup created')) {
                $r['flash'] = true;
            } elseif (preg_match("/^Copying the flash backup to '(.+)'/", $msg, $x)) {
                $r['flash_copy'] = $x[1];
            } elseif (preg_match('/^Checksums written for (\d+) files/', $msg, $x)) {
                $r['checksums'] = (int) $x[1];
            } elseif (str_starts_with($msg, 'Retention:')) {
                $r['retention'] = trim(substr($msg, 10));
            } elseif ($step === 'Retention' && preg_match('/\b(delet|remov)/i', $msg)) {
                $r['deleted']++;
            }
            continue;
        }

        // ---- Container context
        $c = &$r['containers'][$name];
        $c ??= ['name' => $name, 'group' => null, 'stop' => null, 'start' => null, 'start_ok' => null,
                'archive' => null, 'secs' => null, 'paths' => [], 'external' => [], 'novolume' => false,
                'stoponly' => false, 'updated' => false, 'updated_at' => null, 'verify' => null, 'issues' => 0];
        if ($sub !== null) $c['group'] = $ctx;
        if ($sev !== 'info' && !abd_benign_warning($msg)) $c['issues']++;

        if (preg_match('/^Stopping .+\.\.\.\s+(.*)$/', $msg, $x)) {
            $c['stop'] = $ts;
        } elseif (preg_match('/^Starting .+\.\.\.(.*)$/', $msg, $x)) {
            $c['start'] = $ts;
            $c['start_ok'] = str_contains($x[1], 'done');
        } elseif (preg_match('/^Backing up [^:]+: (.+?)(\.\.\.)?$/', $msg, $x)) {
            $c['paths'] = array_map('trim', explode(', ', $x[1]));
        } elseif (preg_match('/^Archive created \((.+)\)/', $msg, $x)) {
            $c['archive'] = abd_parse_size($x[1]);
            $c['secs'] = abd_parse_took($x[1]);
        } elseif (str_contains($msg, 'does not have any volume to back up')) {
            $c['novolume'] = true;
        } elseif (str_contains($msg, 'Should NOT backup this container')) {
            $c['stoponly'] = true;
        } elseif (preg_match('/^Leaving out external volumes[^:]*: (.+)$/', $msg, $x)) {
            $c['external'] = array_map('trim', explode(', ', $x[1]));
        } elseif (preg_match("/^'(.+)' updated\.?$/", $msg, $x)) {
            $c['updated'] = true;
            $c['updated_at'] = $ts;
            $r['updated'][] = $name;
        } elseif (str_contains($msg, 'Skipping verification')) {
            $c['verify'] = 'skipped';
        } elseif (preg_match('/verif/i', $msg)) {
            if ($sev === 'error' || preg_match('/fail|mismatch|error|differ/i', $msg)) $c['verify'] = 'failed';
            elseif (preg_match('/success|passed|\bok\b|done|verified/i', $msg)) $c['verify'] = 'ok';
            else $c['verify'] ??= 'running';
        }
        unset($c);
    }
    foreach ($r['containers'] as &$c) {
        $c['downtime'] = ($c['stop'] !== null && $c['start'] !== null && $c['start'] >= $c['stop'])
            ? $c['start'] - $c['stop'] : null;
    }
    unset($c);
    $r['groups'] = array_map('array_keys', $r['groups']);
    return $r;
}

/** Read and parse a log file, capped at $maxBytes from the start (logs are ~60 KB). */
function abd_parse_log_file(string $path, int $maxBytes = 4194304): ?array
{
    if (!is_file($path) || !is_readable($path)) return null;
    $fh = @fopen($path, 'rb');
    if ($fh === false) return null;
    $text = (string) fread($fh, $maxBytes);
    fclose($fh);
    return abd_parse_log($text);
}
