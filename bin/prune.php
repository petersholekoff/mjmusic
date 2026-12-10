<?php
/**
 * Prune detailed analytics rows outside the retention window.
 * Usage: php /home/mjmusic/bin/prune.php [days]
 *
 * Safe to run from cron. Uses the same logic as the admin "prune" action.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/track.php';

$days = isset($argv[1]) ? (int)$argv[1] : (int)mj_setting('retention_days', '365');
$days = max(1, min(3650, $days));
$n = mj_prune_old_stats($days);
echo "pruned {$n} rows older than {$days} days\n";
