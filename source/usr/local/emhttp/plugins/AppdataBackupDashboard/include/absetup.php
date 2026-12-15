<?php
/* Appdata Backup Dashboard - one-click link between Appdata Backup and the
   container version record. This is the only code that writes Appdata
   Backup's config.json, and it runs only when the user presses
   "Set up for me" (setup.php). It:
     - copies config.json to config.json.bak-abd-YYYYMMDD-HHMMSS first,
     - sets the pre-run and post-run script to record_versions.sh, but only
       where the field is empty (a script the user already set is left alone),
     - adds the versions folder to "Include extra files",
     - changes nothing else (other keys and objects are kept as they are). */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/versions.php';

const ABD_RECORD_SH = '/usr/local/emhttp/plugins/AppdataBackupDashboard/scripts/record_versions.sh';

/**
 * What still needs doing, from config.json's raw keys (or the model's config
 * summary: pre_run, post_run, include_files). Returns
 * ['done' => bool, 'pre' => state, 'post' => state, 'include' => bool]
 * where state is 'ok' (ours), 'empty' (we can set it) or 'other' (the user's
 * own script, which we leave alone).
 */
function abd_ab_setup_status(array $c, string $dir = ABD_VERSIONS): array
{
    $pre  = (string) ($c['preRunScript'] ?? $c['pre_run'] ?? '');
    $post = (string) ($c['postRunScript'] ?? $c['post_run'] ?? '');
    $inc  = $c['include_files'] ?? abd_setup_lines((string) ($c['includeFiles'] ?? ''));
    $state = fn(string $s) => trim($s) === ABD_RECORD_SH ? 'ok' : (trim($s) === '' ? 'empty' : 'other');
    $has = false;
    foreach ($inc as $f) if (str_starts_with(rtrim($dir, '/') . '/', rtrim((string) $f, '/') . '/')) $has = true;
    $r = ['pre' => $state($pre), 'post' => $state($post), 'include' => $has];
    // "done" means nothing left that the button could do
    $r['done'] = $r['pre'] !== 'empty' && $r['post'] !== 'empty' && $has;
    $r['complete'] = $r['pre'] === 'ok' && $r['post'] === 'ok' && $has;
    return $r;
}

function abd_setup_lines(string $s): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $s)), fn($l) => $l !== ''));
}

/**
 * Apply the setup to $file. Returns ['ok' => bool, 'changed' => [...],
 * 'kept' => [...], 'backup' => path|null, 'error' => string|null].
 */
function abd_ab_setup_apply(string $file, int $now, bool $running, string $dir = ABD_VERSIONS): array
{
    $res = ['ok' => false, 'changed' => [], 'kept' => [], 'backup' => null, 'error' => null];
    if ($running) { $res['error'] = 'A backup is running. Try again when it has finished.'; return $res; }
    $raw = is_file($file) ? @file_get_contents($file) : false;
    if ($raw === false || trim($raw) === '') { $res['error'] = 'Appdata Backup\'s settings were not found at ' . $file . '. Install Appdata Backup and save its settings once first.'; return $res; }
    $cfg = json_decode($raw);   // objects, so empty {} stays {}
    if (!$cfg instanceof stdClass) { $res['error'] = $file . ' is not valid JSON, so it was left alone.'; return $res; }

    $st = abd_ab_setup_status(json_decode($raw, true), $dir);
    if ($st['pre'] === 'empty') { $cfg->preRunScript = ABD_RECORD_SH; $res['changed'][] = 'pre-run script'; }
    elseif ($st['pre'] === 'other') $res['kept'][] = 'pre-run script (already set to ' . $cfg->preRunScript . ')';
    if ($st['post'] === 'empty') { $cfg->postRunScript = ABD_RECORD_SH; $res['changed'][] = 'post-run script'; }
    elseif ($st['post'] === 'other') $res['kept'][] = 'post-run script (already set to ' . $cfg->postRunScript . ')';
    if (!$st['include']) {
        $lines = abd_setup_lines((string) ($cfg->includeFiles ?? ''));
        $lines[] = $dir;
        $cfg->includeFiles = implode("\n", $lines);
        $res['changed'][] = 'Include extra files';
    }
    if (!$res['changed']) { $res['ok'] = true; return $res; }

    $bak = $file . '.bak-abd-' . date('Ymd-His', $now);
    if (!@copy($file, $bak)) { $res['error'] = 'Could not back up ' . $file . ', so nothing was changed.'; return $res; }
    $res['backup'] = $bak;
    $tmp = $file . '.abd-tmp';
    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false || @file_put_contents($tmp, $json) === false || !@rename($tmp, $file)) {
        @unlink($tmp);
        $res['error'] = 'Could not write ' . $file . '. It was not changed; a copy is at ' . $bak . '.';
        return $res;
    }
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $res['ok'] = true;
    return $res;
}
