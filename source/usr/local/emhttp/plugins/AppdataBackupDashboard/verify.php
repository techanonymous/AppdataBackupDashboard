<?php
/* Starts a background checksum check of one backup set (POST, CSRF-checked by
   Unraid's webGui). The check only READS the set: sha256sum -c against the
   set's own checksums.sha256, at idle priority. Result: /tmp/abdashboard/verify-<set>.json */

declare(strict_types=1);

require_once __DIR__ . '/include/lib.php';

header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo '{"error":"POST only"}'; exit; }
$set = (string) ($_POST['set'] ?? '');
$cfg = abd_read_json(ABD_AB_CFG);
$dest = rtrim((string) ($cfg['destination'] ?? ''), '/');
if (!preg_match('/^ab_\d{8}_\d{6}(-failed)?$/', $set) || $dest === '' || !is_file("$dest/$set/checksums.sha256")) {
    http_response_code(400);
    echo '{"error":"Unknown set or no checksums.sha256"}';
    exit;
}
$script = __DIR__ . '/scripts/verify_set.sh';
exec('nohup bash ' . escapeshellarg($script) . ' ' . escapeshellarg("$dest/$set") . ' >/dev/null 2>&1 &');
echo json_encode(['started' => $set]);
