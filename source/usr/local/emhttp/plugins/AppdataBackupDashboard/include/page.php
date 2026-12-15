<?php
/* Full dashboard page (Tools > User Utilities > Backup Dashboard).
   Paints the last cached model straight away, then refreshes over AJAX. */

require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/view.php';

$abdCached = abd_read_json(ABD_CACHE . '/model.json');
$abdVi = @parse_ini_file('/var/local/emhttp/var.ini');
$abdCsrf = is_array($abdVi) ? (string) ($abdVi['csrf_token'] ?? '') : '';
?>
<link rel="stylesheet" href="/plugins/AppdataBackupDashboard/css/abd.css?v=<?= abd_asset_ver('css/abd.css') ?>">
<div id="abd-root" class="<?= abd_theme_class() ?>" data-csrf="<?= abd_h($abdCsrf) ?>">
<?php if ($abdCached && isset($abdCached['model'])): ?>
<?= abd_render_page($abdCached['model']) ?>
<?php else: ?>
<div class="abd"><div class="abd-loading">Reading Appdata Backup's settings, logs and destination…</div></div>
<?php endif; ?>
</div>
<script src="/plugins/AppdataBackupDashboard/js/abd.js?v=<?= abd_asset_ver('js/abd.js') ?>"></script>
