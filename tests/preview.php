<?php
/* Renders the dashboard from the fixture into a standalone HTML file, for
   looking at the layout without an Unraid server:
     php tests/preview.php > /tmp/abd-preview.html [light] */
declare(strict_types=1);
date_default_timezone_set('UTC');
require __DIR__ . '/fixture.php';
require_once ABD_PLUGIN . '/include/view.php';
[$env, $root] = fx_build();
if (getenv('ABD_SETUP')) {   // ABD_SETUP=1: preview as if "Set up for me" was pressed
    $env['config']['preRunScript'] = $env['config']['postRunScript'] = ABD_RECORD_SH;
    $env['config']['includeFiles'] = ABD_VERSIONS;
}
$m = abd_build_model($env);
fx_cleanup($root);
// Show ordinary Unraid paths instead of the temp fixture folder.
$m = json_decode(str_replace([$root . '/appdata', $root . '/backups'], ['/mnt/user/appdata', '/mnt/user/backups/appdata'], json_encode($m, JSON_UNESCAPED_SLASHES)), true);
// Stand-ins for the variables Unraid's themes define.
$light = ($argv[1] ?? '') === 'light';
$theme = '';
$bg = $light ? '#f2f2f2' : '#121212';
$vars = $light ? '--text-color:#1c1c1c;--border-color:#d8d8d8' : '--text-color:#f2f2f2;--border-color:#2f2f2f';
$css = file_get_contents(ABD_PLUGIN . '/css/abd.css');
echo "<!doctype html><html><head><meta charset=utf-8><title>Backup Dashboard preview</title><style>body{margin:0;background:$bg;$vars;color:var(--text-color);font-family:'Open Sans',Arial,sans-serif} table td,table th{white-space:nowrap}"
   . ".wrap{max-width:1360px;margin:0 auto;padding:20px 24px} $css</style></head><body><div class=wrap><div id=abd-root class=$theme>"
   . abd_render_page($m) . "</div><h3 style='color:#888'>Dashboard tile</h3><table style='width:420px;background:" . ($light ? '#fff' : '#1c1c1c') . "'><tbody class='abd-tile $theme'><tr><td style='padding:12px'>"
   . abd_render_tile_body($m) . "</td></tr></tbody></table></div></body></html>";
