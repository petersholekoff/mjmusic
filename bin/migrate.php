<?php
/**
 * Idempotent schema migrations for the M&J Music backend.
 * Usage: php /home/mjmusic/bin/migrate.php
 */
declare(strict_types=1);

$cfgFile = '/home/mjmusic/data/db-config.php';
if (!is_file($cfgFile)) {
    fwrite(STDERR, "Missing $cfgFile\n");
    exit(1);
}
$cfg = require $cfgFile;

try {
    $pdo = new PDO(
        'mysql:host=' . ($cfg['host'] ?? '127.0.0.1') . ';port=' . (int)($cfg['port'] ?? 3306) . ';dbname=' . ($cfg['name'] ?? '') . ';charset=' . ($cfg['charset'] ?? 'utf8mb4'),
        (string)($cfg['user'] ?? ''),
        (string)($cfg['pass'] ?? ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    fwrite(STDERR, "DB connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$statements = [
    "CREATE TABLE IF NOT EXISTS `settings` (
        `key` varchar(100) NOT NULL,
        `value` text DEFAULT NULL,
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

    "CREATE TABLE IF NOT EXISTS `song_overrides` (
        `video_id` varchar(64) NOT NULL,
        `hidden` tinyint(1) NOT NULL DEFAULT 0,
        `pinned` tinyint(1) NOT NULL DEFAULT 0,
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`video_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
];

foreach ($statements as $sql) {
    $pdo->exec($sql);
    echo "ok: " . preg_replace('/\s+/', ' ', substr($sql, 0, 60)) . "...\n";
}

$defaults = [
    'analytics_enabled' => '1',
    'site_tagline' => 'Two Souls. One Sound.',
    'contact_email' => '',
    'privacy_updated' => gmdate('Y-m-d'),
    'retention_days' => '365',
];
$stmt = $pdo->prepare("INSERT IGNORE INTO settings(`key`,`value`) VALUES(?,?)");
foreach ($defaults as $k => $v) {
    $stmt->execute([$k, $v]);
    echo "setting: $k\n";
}

// Ensure analytics aggregates stay indexed for range queries.
try {
    $pdo->exec("CREATE INDEX `idx_pvd_day` ON page_views_daily(`day`)");
    echo "index: page_views_daily(day)\n";
} catch (Throwable $e) { /* already exists */ }

echo "migrations complete\n";
