<?php
/* "Set up for me": point Appdata Backup's pre-run and post-run script at the
   version recorder and add the version record to "Include extra files".
   POST only, CSRF-checked by Unraid's webGui. Backs up config.json first and
   never replaces a script the user already set (see include/absetup.php). */

declare(strict_types=1);

require_once __DIR__ . '/include/absetup.php';
require_once __DIR__ . '/include/sources.php';

header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo '{"error":"POST only"}'; exit; }
$r = abd_ab_setup_apply(ABD_AB_CFG, time(), abd_backup_running());
if (!$r['ok']) {
    error_log('AppdataBackupDashboard: setup failed: ' . $r['error']);
    http_response_code(409);
}
if ($r['changed']) error_log('AppdataBackupDashboard: set ' . implode(', ', $r['changed']) . ' in ' . ABD_AB_CFG . ' (copy at ' . $r['backup'] . ')');
echo json_encode($r, JSON_UNESCAPED_SLASHES);
