<?php
/* Minimal assert harness: no Composer, core PHP only (matches HBAviewer's tests). */
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(function (int $no, string $str, string $file, int $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});
date_default_timezone_set('UTC');
$GLOBALS['abd_fail'] = 0;
$GLOBALS['abd_pass'] = 0;
function ok($cond, string $msg): void
{
    if ($cond) { $GLOBALS['abd_pass']++; return; }
    $GLOBALS['abd_fail']++;
    $bt = debug_backtrace()[0];
    fwrite(STDERR, "  FAIL: $msg (" . basename($bt['file']) . ':' . $bt['line'] . ")\n");
}
function eq($a, $b, string $msg): void
{
    ok($a === $b, $msg . ' — expected ' . var_export($b, true) . ', got ' . var_export($a, true));
}
function done(): void
{
    echo '  ' . $GLOBALS['abd_pass'] . ' passed, ' . $GLOBALS['abd_fail'] . " failed\n";
    exit($GLOBALS['abd_fail'] ? 1 : 0);
}
