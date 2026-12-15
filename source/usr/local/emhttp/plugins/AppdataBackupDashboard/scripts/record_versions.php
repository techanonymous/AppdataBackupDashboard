<?php
/* Records container image versions to ABD_VERSIONS (see include/versions.php).
   Run hourly by cron, and optionally as Appdata Backup's pre-run and
   post-run script through record_versions.sh. Never fails loudly: a backup
   must not be held up by this. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/include/versions.php';
$raw = abd_docker_versions_raw();
if ($raw === null) exit(0);          // Docker not running
$snap = abd_parse_versions($raw);
if (!$snap && $raw !== '') exit(0);  // could not parse: keep the old record
$events = abd_record_versions($snap, time());
foreach ($events as $e) {
    echo $e['name'] . ' ' . $e['change'] . ': ' . abd_version_text($e['from']) . ' -> ' . abd_version_text($e['to']) . "\n";
}
