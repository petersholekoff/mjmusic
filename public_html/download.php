<?php
declare(strict_types=1);
require_once '/home/mjmusic/lib/track.php';

/**
 * Download counter + redirect to the static MP3.
 *
 * Serving the file statically (instead of streaming it through PHP) gives us:
 *   - HTTP Range support (resume / seek)
 *   - Cloudflare edge caching (HIT) and zero PHP transfer cost
 *   - correct Content-Length / Accept-Ranges headers from Apache
 * The <a download="..."> attribute on the calling page still controls the
 * saved filename for same-origin redirects.
 */

$id = isset($_GET['id']) ? preg_replace('/[^A-Za-z0-9_-]/', '', (string)$_GET['id']) : '';
if ($id === '') { http_response_code(400); exit('Bad request'); }

$found = null;
$items = function_exists('mj_manifest_items') ? mj_manifest_items() : [];
foreach ($items as $item) {
    if (is_array($item) && (string)($item['id'] ?? '') === $id) { $found = $item; break; }
}
// Only consult the legacy JSON manifest when the database has no visible items.
// This keeps hidden/unlisted songs out of the public download endpoint.
if (!$found && !$items) {
    $manifestFile = __DIR__ . '/downloads/manifest.json';
    $manifest = json_decode((string) @file_get_contents($manifestFile), true);
    if (is_array($manifest) && is_array($manifest['items'] ?? null)) {
        foreach ($manifest['items'] as $item) {
            if (is_array($item) && (string)($item['id'] ?? '') === $id) { $found = $item; break; }
        }
    }
}
if (!$found) { http_response_code(404); exit('Not found'); }

$file = basename((string)($found['file'] ?? ''));
$path = __DIR__ . '/downloads/' . $file;
if ($file === '' || !is_file($path)) { http_response_code(404); exit('Not found'); }

mj_download_increment($id);

$size = (int) @filesize($path);
$url = '/downloads/' . rawurlencode($file) . '?v=' . $size;

header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Location: ' . $url, true, 302);
exit;
