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

    "CREATE TABLE IF NOT EXISTS `users` (
        `id` int unsigned NOT NULL AUTO_INCREMENT,
        `username` varchar(64) NOT NULL,
        `display_name` varchar(120) NOT NULL DEFAULT '',
        `password_hash` varchar(255) NOT NULL,
        `role` varchar(32) NOT NULL DEFAULT 'editor',
        `is_active` tinyint(1) NOT NULL DEFAULT 1,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        `last_login_at` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_users_username` (`username`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

    "CREATE TABLE IF NOT EXISTS `audit_log` (
        `id` bigint unsigned NOT NULL AUTO_INCREMENT,
        `user_id` int unsigned DEFAULT NULL,
        `username` varchar(64) DEFAULT NULL,
        `action` varchar(64) NOT NULL,
        `entity_type` varchar(64) DEFAULT NULL,
        `entity_id` varchar(64) DEFAULT NULL,
        `details_json` text DEFAULT NULL,
        `ip` varchar(64) DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_audit_created` (`created_at`),
        KEY `idx_audit_action` (`action`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

    "CREATE TABLE IF NOT EXISTS `artist_profile` (
        `id` tinyint unsigned NOT NULL,
        `name` varchar(190) NOT NULL DEFAULT 'M&J Music',
        `tagline` varchar(255) NOT NULL DEFAULT 'Two Souls. One Sound.',
        `bio` mediumtext DEFAULT NULL,
        `about_text` mediumtext DEFAULT NULL,
        `email` varchar(190) DEFAULT NULL,
        `website` varchar(255) DEFAULT NULL,
        `youtube_url` varchar(255) DEFAULT NULL,
        `spotify_url` varchar(255) DEFAULT NULL,
        `apple_url` varchar(255) DEFAULT NULL,
        `facebook_url` varchar(255) DEFAULT NULL,
        `x_url` varchar(255) DEFAULT NULL,
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

    "CREATE TABLE IF NOT EXISTS `password_resets` (
        `id` bigint unsigned NOT NULL AUTO_INCREMENT,
        `user_id` int unsigned NOT NULL,
        `token_hash` char(64) NOT NULL,
        `expires_at` datetime NOT NULL,
        `used_at` datetime DEFAULT NULL,
        `ip` varchar(64) DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_pr_user` (`user_id`),
        KEY `idx_pr_token` (`token_hash`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

    "CREATE TABLE IF NOT EXISTS `download_log` (
        `id` bigint unsigned NOT NULL AUTO_INCREMENT,
        `video_id` varchar(64) NOT NULL,
        `day` date NOT NULL,
        `country` char(2) DEFAULT NULL,
        `ip_anon` varchar(64) DEFAULT NULL,
        `referrer` varchar(255) DEFAULT NULL,
        `ip_hash` char(64) DEFAULT NULL,
        `ua` varchar(255) DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_dl_day` (`day`),
        KEY `idx_dl_video` (`video_id`),
        KEY `idx_dl_country` (`country`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

    "CREATE TABLE IF NOT EXISTS `play_log` (
        `id` bigint unsigned NOT NULL AUTO_INCREMENT,
        `video_id` varchar(64) NOT NULL,
        `day` date NOT NULL,
        `country` char(2) DEFAULT NULL,
        `ip_anon` varchar(64) DEFAULT NULL,
        `referrer` varchar(255) DEFAULT NULL,
        `ip_hash` char(64) DEFAULT NULL,
        `ua` varchar(255) DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_pl_day` (`day`),
        KEY `idx_pl_video` (`video_id`),
        KEY `idx_pl_country` (`country`)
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
    'site_name' => 'M&J Music',
];
$stmt = $pdo->prepare("INSERT IGNORE INTO settings(`key`,`value`) VALUES(?,?)");
foreach ($defaults as $k => $v) {
    $stmt->execute([$k, $v]);
    echo "setting: $k\n";
}

// Default artist profile (single-artist setup)
$pdo->exec("INSERT IGNORE INTO artist_profile (id,name,tagline,bio,email,website,youtube_url,spotify_url,apple_url,facebook_url,x_url)
    VALUES (1,'M&J Music','Two Souls. One Sound.','Independent music project by John Stalker and Milena Orchid.','', 'https://mjmusic.top/','https://www.youtube.com/channel/UCInamzHFs6RAjS1SJ88YGRA','https://open.spotify.com/artist/3CnxovPBxA8yipfRwlPmLt','https://music.apple.com/us/artist/mj-music/293278733','https://www.facebook.com/mjmusic.project','https://x.com/MJMusicproject')");
echo "seed: artist_profile\n";

// Bootstrap owner user: migrate legacy single-password config if present.
$userCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
if ($userCount === 0) {
    $hash = '';
    $adminCfg = '/home/mjmusic/data/admin-config.php';
    if (is_file($adminCfg)) {
        $cfgA = @include $adminCfg;
        if (is_array($cfgA) && !empty($cfgA['password_hash'])) $hash = (string)$cfgA['password_hash'];
    }
    if ($hash === '') {
        // Clean install: generate random password, print once.
        $plain = bin2hex(random_bytes(8));
        $hash = password_hash($plain, PASSWORD_DEFAULT);
        echo "BOOTSTRAP_ADMIN_PASSWORD={$plain}\n";
    } else {
        echo "bootstrap: migrated legacy admin-config password\n";
    }
    $st = $pdo->prepare("INSERT INTO users (username,display_name,password_hash,role,is_active) VALUES (?,?,?,?,1)");
    $st->execute(['admin', 'Owner', $hash, 'owner']);
    echo "seed: owner user (admin)\n";
} else {
    echo "users: exists\n";
}

// artist_profile.about_text
try {
    $cols = $pdo->query("SHOW COLUMNS FROM artist_profile LIKE 'about_text'")->fetchAll();
    if (!$cols) { $pdo->exec("ALTER TABLE artist_profile ADD COLUMN `about_text` mediumtext DEFAULT NULL AFTER `bio`"); echo "alter: artist_profile.about_text\n"; }
} catch (Throwable $e) {}

// users.email (optional, for password reset)
try {
    $cols = $pdo->query("SHOW COLUMNS FROM users LIKE 'email'")->fetchAll();
    if (!$cols) { $pdo->exec("ALTER TABLE users ADD COLUMN `email` varchar(190) DEFAULT NULL AFTER `display_name`"); echo "alter: users.email\n"; }
} catch (Throwable $e) { /* ignore */ }

// download_log.ip_anon
try {
    $cols = $pdo->query("SHOW COLUMNS FROM download_log LIKE 'ip_anon'")->fetchAll();
    if (!$cols) { $pdo->exec("ALTER TABLE download_log ADD COLUMN `ip_anon` varchar(64) DEFAULT NULL AFTER `country`"); echo "alter: download_log.ip_anon\n"; }
} catch (Throwable $e) {}

// download_log.ip (raw, admin-visible)
try {
    $cols = $pdo->query("SHOW COLUMNS FROM download_log LIKE 'ip'")->fetchAll();
    if (!$cols) { $pdo->exec("ALTER TABLE download_log ADD COLUMN `ip` varchar(64) DEFAULT NULL AFTER `ip_anon`"); echo "alter: download_log.ip\n"; }
} catch (Throwable $e) {}
// play_log.ip
try {
    $cols = $pdo->query("SHOW COLUMNS FROM play_log LIKE 'ip'")->fetchAll();
    if (!$cols) { $pdo->exec("ALTER TABLE play_log ADD COLUMN `ip` varchar(64) DEFAULT NULL AFTER `ip_anon`"); echo "alter: play_log.ip\n"; }
} catch (Throwable $e) {}

// city/region/location on logs
foreach (['download_log','play_log'] as $tbl) {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `$tbl` LIKE 'city'")->fetchAll();
        if (!$cols) { $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN `city` varchar(120) DEFAULT NULL AFTER `country`"); echo "alter: $tbl.city\n"; }
    } catch (Throwable $e) {}
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `$tbl` LIKE 'region'")->fetchAll();
        if (!$cols) { $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN `region` varchar(120) DEFAULT NULL AFTER `city`"); echo "alter: $tbl.region\n"; }
    } catch (Throwable $e) {}
}


// Ensure analytics aggregates stay indexed for range queries.
try {
    $pdo->exec("CREATE INDEX `idx_pvd_day` ON page_views_daily(`day`)");
    echo "index: page_views_daily(day)\n";
} catch (Throwable $e) { /* already exists */ }

echo "migrations complete\n";
