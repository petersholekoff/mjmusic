<?php
declare(strict_types=1);

function mj_db(): ?PDO {
    static $pdo = null;
    static $failed = false;
    if ($pdo instanceof PDO) return $pdo;
    if ($failed) return null;
    $cfgFile = '/home/mjmusic/data/db-config.php';
    if (!is_file($cfgFile)) { $failed = true; return null; }
    $cfg = require $cfgFile;
    try {
        $dsn = 'mysql:host=' . ($cfg['host'] ?? '127.0.0.1') . ';port=' . (int)($cfg['port'] ?? 3306) . ';dbname=' . ($cfg['name'] ?? '') . ';charset=' . ($cfg['charset'] ?? 'utf8mb4');
        $pdo = new PDO($dsn, (string)($cfg['user'] ?? ''), (string)($cfg['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        return $pdo;
    } catch (Throwable $e) {
        $failed = true;
        return null;
    }
}
