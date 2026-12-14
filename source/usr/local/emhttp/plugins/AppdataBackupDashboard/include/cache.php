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
    foreach ([ABD_AB_CFG, ABD_AB_STAT, ABD_AB_CRON, ABD_AB_TMP . '/ab.log', $dest, ABD_CACHE . '/sizes.json'] as $f) {
        $parts[] = $f . ':' . ($f !== '' && file_exists($f) ? (int) @filemtime($f) : 0);
    }
    foreach (glob(ABD_CACHE . '/verify-*.json') ?: [] as $f) $parts[] = $f . ':' . (int) @filemtime($f);
    return md5(implode('|', $parts));
}

function abd_get_model(bool $force = false): array
{
    $file = ABD_CACHE . '/model.json';
    $sig = abd_signature();
    if (!$force && is_file($file)) {
        $c = abd_read_json($file);
        $maxAge = !empty($c['model']['running']) ? 20 : 300;
        if ($c && ($c['sig'] ?? '') === $sig && time() - (int) ($c['model']['generated'] ?? 0) < $maxAge) return $c['model'];
    }
    $m = abd_build_model(abd_live_env());
    if (!is_dir(ABD_CACHE)) @mkdir(ABD_CACHE, 0755, true);
    $tmp = $file . '.' . getmypid();
    if (@file_put_contents($tmp, json_encode(['sig' => $sig, 'model' => $m], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) !== false) {
        @rename($tmp, $file);
    }
    return $m;
}

/** Light or dark palette, from Unraid's display settings. */
function abd_theme_class(): string
{
    $d = @parse_ini_file('/boot/config/plugins/dynamix/dynamix.cfg', true);
    $theme = is_array($d) ? (string) ($d['display']['theme'] ?? '') : '';
    return in_array($theme, ['white', 'azure'], true) ? 'abd-light' : 'abd-dark';
}
