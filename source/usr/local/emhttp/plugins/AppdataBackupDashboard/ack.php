<?php
/* Acknowledge or un-acknowledge an issue (POST, CSRF-checked by Unraid's
   webGui). Writes only /boot/config/plugins/AppdataBackupDashboard/acks.json. */

declare(strict_types=1);

require_once __DIR__ . '/include/issues.php';

header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo '{"error":"POST only"}'; exit; }
$fp = (string) ($_POST['fp'] ?? '');
$do = (string) ($_POST['do'] ?? 'ack');
$title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 200);
if (!preg_match('/^[0-9a-f]{12}$/', $fp) || !in_array($do, ['ack', 'unack'], true)) {
    http_response_code(400);
    echo '{"error":"bad request"}';
    exit;
}
if (!abd_set_ack($fp, $do === 'ack', $title, time())) {
    $err = error_get_last()['message'] ?? 'unknown error';
    error_log('AppdataBackupDashboard: could not write ' . ABD_ACKS . ': ' . $err);
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not write ' . ABD_ACKS . ': ' . $err]);
    exit;
}
echo json_encode(['ok' => true, 'fp' => $fp, 'do' => $do]);
