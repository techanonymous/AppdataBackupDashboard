<?php
/* Appdata Backup Dashboard - container version record.

   Appdata Backup's log says a container was updated, never from what to
   what, and once an update is installed Docker no longer knows the old
   version. So the plugin keeps its own record on the flash drive:

     ABD_VERSIONS/current.json  every container: image, tag, image ID, version
     ABD_VERSIONS/history.json  every change of image ID, old -> new, dated

   scripts/record_versions.php refreshes both. It runs as Appdata Backup's
   pre-run script (the versions the backup is made from) and post-run script
   (the versions its updates installed), and once at plugin install as a
   baseline. There is no timer. Files are only rewritten
   when something changed, to spare the flash drive. Add the folder to Appdata
   Backup's "Include extra files" and each set records what it was made from.
   These two files are the only thing the plugin writes outside /tmp. */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

const ABD_VERSIONS = '/boot/config/plugins/AppdataBackupDashboard/versions';
const ABD_HISTORY_MAX = 1000;

/** docker inspect output for every container: name, image ref, image ID and labels. */
function abd_docker_versions_raw(): ?string
{
    if (!is_executable('/usr/bin/docker') && !is_executable('/usr/local/bin/docker')) return null;
    $ids = trim((string) @shell_exec('timeout 15 docker ps -aq 2>/dev/null'));
    if ($ids === '') return '';
    $fmt = '{{.Name}}' . "\t" . '{{.Config.Image}}' . "\t" . '{{.Image}}' . "\t" . '{{json .Config.Labels}}';
    $cmd = 'timeout 30 docker inspect --format ' . escapeshellarg($fmt) . ' '
         . implode(' ', array_map('escapeshellarg', preg_split('/\s+/', $ids) ?: [])) . ' 2>/dev/null';
    $out = @shell_exec($cmd);
    return is_string($out) ? $out : null;
}

/** Best version string from an image's labels, with the label it came from. */
function abd_version_from_labels(array $labels): array
{
    // linuxserver.io: "Linuxserver.io version:- 1.41.2-ls255 Build-date:- 2026-12-01..."
    $bv = (string) ($labels['build_version'] ?? '');
    if ($bv !== '' && preg_match('/version:-\s*(\S+)/i', $bv, $m)) return [$m[1], 'build_version'];
    foreach (['org.opencontainers.image.version', 'org.label-schema.version', 'version', 'VERSION', 'app.version'] as $k) {
        $v = trim((string) ($labels[$k] ?? ''));
        if ($v !== '' && strlen($v) <= 80 && !in_array(strtolower($v), ['latest', 'unknown', 'dev', 'n/a'], true)) return [$v, $k];
    }
    return [null, null];
}

/** Parse abd_docker_versions_raw() into name => record. */
function abd_parse_versions(string $raw): array
{
    $out = [];
    foreach (preg_split('/\r?\n/', trim($raw)) ?: [] as $l) {
        $p = explode("\t", $l, 4);
        if (count($p) < 3) continue;
        $name = ltrim($p[0], '/');
        $image = $p[1];
        $labels = json_decode($p[3] ?? 'null', true);
        [$ver, $src] = abd_version_from_labels(is_array($labels) ? $labels : []);
        // Tag: after the last ':' that comes after the last '/' (registry ports have ':' too).
        $tail = substr($image, (int) strrpos('/' . $image, '/'));
        $tag = str_contains($tail, '@') ? 'digest' : (str_contains($tail, ':') ? substr($tail, strrpos($tail, ':') + 1) : 'latest');
        $id = preg_replace('/^sha256:/', '', $p[2]);
        $out[$name] = ['image' => $image, 'tag' => $tag, 'id' => substr((string) $id, 0, 12), 'version' => $ver, 'version_label' => $src];
    }
    ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
}

/** What someone reading a set should see for a record: the version, or tag + image ID. */
function abd_version_text(?array $r): string
{
    if (!$r) return '—';
    if (!empty($r['version'])) return (string) $r['version'];
    return ($r['tag'] ?? '?') . ' @' . ($r['id'] ?? '?');
}

/**
 * Compare a fresh snapshot with the stored record and return what to write.
 * $old is current.json's 'containers' (or null on the first run). A change is
 * a different image ID for the same container name; new and removed
 * containers are recorded too, so the history explains every row.
 */
function abd_diff_versions(?array $old, array $new, int $now): array
{
    $events = [];
    if ($old === null) return $events; // first run: nothing to compare with
    foreach ($new as $n => $r) {
        $o = $old[$n] ?? null;
        if ($o === null) { $events[] = ['ts' => $now, 'name' => $n, 'change' => 'added', 'from' => null, 'to' => $r]; continue; }
        if (($o['id'] ?? '') !== $r['id'] || ($o['image'] ?? '') !== $r['image']) {
            $events[] = ['ts' => $now, 'name' => $n, 'change' => 'updated', 'from' => $o, 'to' => $r];
        }
    }
    foreach ($old as $n => $o) {
        if (!isset($new[$n])) $events[] = ['ts' => $now, 'name' => $n, 'change' => 'removed', 'from' => $o, 'to' => null];
    }
    return $events;
}

function abd_write_json_atomic(string $file, array $data): bool
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return false;
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n") === false) return false;
    return @rename($tmp, $file);
}

/**
 * Record a snapshot. Writes current.json only when the containers changed
 * and appends to history.json only when there are events. Returns the events.
 */
function abd_record_versions(array $snap, int $now, string $dir = ABD_VERSIONS): array
{
    $cur = abd_read_json("$dir/current.json");
    $old = is_array($cur['containers'] ?? null) ? $cur['containers'] : null;
    $events = abd_diff_versions($old, $snap, $now);
    if ($old !== $snap) {
        abd_write_json_atomic("$dir/current.json", [
            'about' => 'Container image versions, written by the Appdata Backup Dashboard plugin. Updated before and after each Appdata Backup run when something changed.',
            'recorded' => date('c', $now), 'containers' => $snap,
        ]);
    }
    if ($events) {
        $h = abd_read_json("$dir/history.json");
        $list = is_array($h['events'] ?? null) ? $h['events'] : [];
        foreach ($events as $e) $list[] = $e + ['when' => date('c', $e['ts'])];
        $list = array_slice($list, -ABD_HISTORY_MAX);
        abd_write_json_atomic("$dir/history.json", [
            'about' => 'Container image changes seen by the Appdata Backup Dashboard plugin (oldest first).',
            'events' => $list,
        ]);
    }
    return $events;
}

/** Stored record for the dashboard: current containers and update events. */
function abd_read_versions(string $dir = ABD_VERSIONS): ?array
{
    $cur = abd_read_json("$dir/current.json");
    if (!$cur) return null;
    $h = abd_read_json("$dir/history.json");
    return ['dir' => $dir, 'recorded' => $cur['recorded'] ?? null, 'containers' => $cur['containers'] ?? [],
            'events' => array_values(array_filter($h['events'] ?? [], fn($e) => ($e['change'] ?? '') === 'updated'))];
}

/**
 * The change recorded for $name closest after $ts (an update installed during
 * a run is seen by the post-run script), within $window seconds.
 */
function abd_version_change(?array $v, string $name, int $ts, int $window = 86400): ?array
{
    if (!$v) return null;
    $best = null;
    foreach ($v['events'] as $e) {
        if (($e['name'] ?? '') !== $name) continue;
        $t = (int) ($e['ts'] ?? 0);
        if ($t < $ts || $t > $ts + $window) continue;
        if ($best === null || $t < (int) $best['ts']) $best = $e;
    }
    return $best;
}
