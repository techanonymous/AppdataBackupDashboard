<?php
/* JSON / HTML endpoint for the dashboard page. GET only, read-only.
     ?view=page     rendered page HTML (default)
     ?view=json     the raw model
     &refresh=1     rebuild instead of using the cache */

declare(strict_types=1);

require_once __DIR__ . '/include/cache.php';
require_once __DIR__ . '/include/view.php';

$force = ($_GET['refresh'] ?? '') === '1';
$view = (string) ($_GET['view'] ?? 'page');
try {
    // The page's timed auto-refresh takes the cache and lets a background job
    // rebuild it; the Refresh button (refresh=1) waits for a fresh build.
    $m = $force ? abd_get_model(true) : (abd_get_model(false, true) ?? abd_get_model(true));
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Could not read backup data: ' . $e->getMessage();
    exit;
}
header('Cache-Control: no-store');
// Out-of-date cache returned while a rebuild runs: abd.js asks again shortly
// instead of showing yesterday's set until the next 10-minute refresh.
if (!empty($GLOBALS['abd_stale'])) header('X-ABD-Stale: 1');
if ($view === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($m, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
} else {
    header('Content-Type: text/html; charset=utf-8');
    header('X-ABD-Running: ' . (!empty($m['running']) || (($m['verification']['check']['state'] ?? '') === 'running') ? '1' : '0'));
    echo abd_render_page($m);
}
