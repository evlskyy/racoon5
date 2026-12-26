<?php
declare(strict_types=1);

/**
 * Legacy route: /monitor now lives in the racoonwanWAF console
 * (waf.php?tab=monitor, admin-only). Keep this file so existing bookmarks,
 * cron notes, and Apache rewrites keep working.
 */

require_once __DIR__ . '/lib/auth.php';

boot();
require_admin();

header('Location: /waf.php?tab=monitor', true, 302);
exit;
