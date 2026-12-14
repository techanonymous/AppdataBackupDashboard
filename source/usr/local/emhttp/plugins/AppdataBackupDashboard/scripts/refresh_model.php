<?php
/* Rebuilds the dashboard model cache in the background (started by
   abd_refresh_in_background). Reads only; writes /tmp/abdashboard/model.json. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/include/cache.php';
try {
    abd_rebuild_model();
} finally {
    @unlink(ABD_CACHE . '/model.building');
}
