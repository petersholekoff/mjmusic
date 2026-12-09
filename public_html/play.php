<?php
declare(strict_types=1);
require_once '/home/mjmusic/lib/track.php';

$id = isset($_REQUEST['id']) ? preg_replace('/[^A-Za-z0-9_-]/', '', (string)$_REQUEST['id']) : '';
if ($id === '') { http_response_code(400); exit; }

// Validate id exists in videos/manifest
$ok = false;
$videosFile = __DIR__ . '/downloads/videos.json';
if (is_file($videosFile)) {
    $vj = json_decode((string)@file_get_contents($videosFile), true);
    foreach (($vj['items'] ?? []) as $it) { if (is_array($it) && (string)($it['id'] ?? '') === $id) { $ok = true; break; } }
}
if (!$ok) {
    $mf = __DIR__ . '/downloads/manifest.json';
    if (is_file($mf)) {
        $mj = json_decode((string)@file_get_contents($mf), true);
        foreach (($mj['items'] ?? []) as $it) { if (is_array($it) && (string)($it['id'] ?? '') === $id) { $ok = true; break; } }
    }
}
if (!$ok) { http_response_code(404); exit; }

mj_play_increment($id);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo '{"ok":true}';
