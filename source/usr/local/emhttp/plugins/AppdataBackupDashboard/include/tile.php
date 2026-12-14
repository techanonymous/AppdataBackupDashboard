<?php
/* Dashboard tile (Unraid 7.2+). Uses the cached model; rebuilds when stale. */

require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/view.php';

try {
    $abdM = abd_get_model(false, true);
    if ($abdM === null) {
        $abdBody = '<div class="abd-tile-sum abd-lvl-unknown">Reading backup data for the first time. Reload in a moment.</div>';
        $abdLvl = 'unknown';
        $abdHead = 'Loading';
    } else {
        $abdBody = abd_render_tile_body($abdM);
        $abdLvl = $abdM['status']['level'] ?? 'unknown';
        $abdHead = $abdM['status']['headline'] ?? 'Unknown';
    }
} catch (Throwable $e) {
    $abdBody = '<div class="abd-tile-sum abd-lvl-critical">Could not read backup data: ' . abd_h($e->getMessage()) . '</div>';
    $abdLvl = 'critical';
    $abdHead = 'Unreadable';
}
$abdColor = ['ok' => '#3c9a3f', 'warning' => '#f0b323', 'critical' => '#e2483d'][$abdLvl] ?? '#8a8a8a';
$abdTheme = abd_theme_class();
$abdHeadE = abd_h($abdHead);
$abdVer = @filemtime(__DIR__ . '/../css/abd.css') ?: 0;

$mytiles[ABD_NAME]['column1'] = <<<EOT
<tbody id="tblAppdataBackupDashboard" class="abd-tile {$abdTheme}" title="Appdata Backup">
  <tr>
    <td>
      <link rel="stylesheet" href="/plugins/AppdataBackupDashboard/css/abd.css?v={$abdVer}">
      <span class="tile-header">
        <span class="tile-header-left">
          <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="{$abdColor}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Appdata Backup" style="vertical-align:middle;flex-shrink:0">
            <path d="M12 3 4 6v6c0 4.5 3.4 8.2 8 9 4.6-.8 8-4.5 8-9V6l-8-3z"/><path d="m8.5 12 2.5 2.5 4.5-5"/>
          </svg>
          <div class="section">
            <h3 class="tile-header-main">Appdata Backup</h3>
            <span>Backup status</span>
          </div>
        </span>
        <span class="tile-header-right">
          <span class="tile-header-right-controls">
            <span class="abd-pill" style="--c:{$abdColor}">{$abdHeadE}</span>
            <a href="/Tools/AppdataBackupDashboard" title="Open the Backup Dashboard"><i class="fa fa-fw fa-cog control"></i></a>
          </span>
        </span>
      </span>
    </td>
  </tr>
  <tr>
    <td>
      {$abdBody}
    </td>
  </tr>
</tbody>
EOT;
