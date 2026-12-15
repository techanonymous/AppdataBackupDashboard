<?php
/* Model cache in /tmp/abdashboard (RAM). The page, the tile and the JSON
   endpoint all go through abd_get_model(), so Docker is asked at most once
   per refresh window however many browsers have the dashboard open. */

declare(strict_types=1);

require_once __DIR__ . '/model.php';

function abd_signature(): string
{
    $cfg = abd_read_json(ABD_AB_CFG);
    $dest = rtrim((string) ($cfg['destination'] ?? ''), '/');
    $parts = [];
    foreach ([ABD_AB_CFG, ABD_AB_STAT, ABD_AB_CRON, ABD_AB_TMP . '/ab.log', $dest, ABD_CACHE . '/sizes.json', ABD_VERSIONS . '/history.json', ABD_ACKS] as $f) {
        $parts[] = $f . ':' . ($f !== '' && file_exists($f) ? (int) @filemtime($f) : 0);
    }
    foreach (glob(ABD_CACHE . '/verify-*.json') ?: [] as $f) $parts[] = $f . ':' . (int) @filemtime($f);
    return md5(implode('|', $parts));
}

/**
 * $force:      rebuild now (the Refresh button).
 * $allowStale: return the cached model even if it is out of date and rebuild
 *              it in the background instead. A full build takes several
 *              seconds on a big server (docker inspect, stat over shfs), so
 *              the Dashboard tile and the page's auto-refresh never wait on it.
 */
function abd_get_model(bool $force = false, bool $allowStale = false): ?array
{
    $file = ABD_CACHE . '/model.json';
    $c = (!$force && is_file($file)) ? abd_read_json($file) : null;
    if ($c && isset($c['model'])) {
        $maxAge = !empty($c['model']['running']) ? 60 : 3600;
        $fresh = ($c['sig'] ?? '') === abd_signature() && time() - (int) ($c['model']['generated'] ?? 0) < $maxAge;
        if ($fresh) return $c['model'];
        if ($allowStale) { abd_refresh_in_background(); $GLOBALS['abd_stale'] = true; return $c['model']; }
    } elseif ($allowStale && !$force) {
        abd_refresh_in_background();
        return null;
    }
    return abd_rebuild_model();
}

function abd_rebuild_model(): array
{
    $file = ABD_CACHE . '/model.json';
    $sig = abd_signature();
    $m = abd_build_model(abd_live_env());
    if (!is_dir(ABD_CACHE)) @mkdir(ABD_CACHE, 0755, true);
    $tmp = $file . '.' . getmypid();
    if (@file_put_contents($tmp, json_encode(['sig' => $sig, 'model' => $m], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false) {
        @rename($tmp, $file);
    }
    return $m;
}

function abd_refresh_in_background(): void
{
    $lock = ABD_CACHE . '/model.building';
    if (is_file($lock) && time() - (int) @filemtime($lock) < 120) return;
    if (!is_dir(ABD_CACHE)) @mkdir(ABD_CACHE, 0755, true);
    @touch($lock);
    $script = dirname(__DIR__) . '/scripts/refresh_model.php';
    // Idle priority: a build stats every file in every set (slow over shfs)
    // and asks Docker about every container.
    @exec('nohup nice -n 19 ionice -c 3 php ' . escapeshellarg($script) . ' >/dev/null 2>&1 &');
}

/** Light or dark palette, from Unraid's display settings. */
function abd_theme_class(): string
{
    $d = @parse_ini_file('/boot/config/plugins/dynamix/dynamix.cfg', true);
    $theme = is_array($d) ? (string) ($d['display']['theme'] ?? '') : '';
    return in_array($theme, ['white', 'azure'], true) ? 'abd-light' : 'abd-dark';
}

/**
 * Cache-busting token for a plugin asset (path relative to the plugin dir).
 * A content hash, not filemtime: the package is built with fixed mtimes, so
 * mtimes never change and browsers kept serving old CSS/JS after an update.
 */
function abd_asset_ver(string $rel): string
{
    $h = @md5_file(dirname(__DIR__) . '/' . $rel);
    return $h ? substr($h, 0, 10) : '0';
}
