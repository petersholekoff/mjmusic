<?php
declare(strict_types=1);
require_once '/home/mjmusic/lib/track.php';
header('Content-Type: application/xml; charset=UTF-8');

$base = 'https://mjmusic.top';
$urls = [
    ['loc' => $base . '/', 'file' => __DIR__ . '/index.php', 'changefreq' => 'daily', 'priority' => '1.0'],
    ['loc' => $base . '/releases.php', 'file' => __DIR__ . '/releases.php', 'changefreq' => 'daily', 'priority' => '0.9'],
    ['loc' => $base . '/downloads.php', 'file' => __DIR__ . '/downloads.php', 'changefreq' => 'daily', 'priority' => '0.8'],
    ['loc' => $base . '/privacy.php', 'file' => __DIR__ . '/privacy.php', 'changefreq' => 'monthly', 'priority' => '0.3'],
];

// Use manifest update time as a freshness signal for main pages
$manifest = __DIR__ . '/downloads/manifest.json';
$manifestMtime = is_file($manifest) ? (int) filemtime($manifest) : 0;

echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
foreach ($urls as $u) {
    $mtime = is_file($u['file']) ? (int) filemtime($u['file']) : 0;
    $lastmod = max($mtime, $manifestMtime);
    echo "  <url>";
    echo "<loc>" . htmlspecialchars($u['loc'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</loc>";
    if ($lastmod > 0) echo "<lastmod>" . gmdate('Y-m-d', $lastmod) . "</lastmod>";
    echo "<changefreq>{$u['changefreq']}</changefreq>";
    echo "<priority>{$u['priority']}</priority>";
    echo "</url>\n";
}

// Song pages from DB (auto)
$songs = function_exists('mj_songs') ? mj_songs() : [];
foreach ($songs as $v) {
    if (!is_array($v)) continue;
    $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($v['id'] ?? ''));
    $title = (string)($v['title'] ?? '');
    if ($id === '' || $title === '') continue;
    if (preg_match('/#shorts?\b/iu', $title)) continue;
    $published = (string)($v['published'] ?? '');
    $ts = $published !== '' ? strtotime($published) : false;
    $lastmod = $ts ? gmdate('Y-m-d', $ts) : ($manifestMtime ? gmdate('Y-m-d', $manifestMtime) : '');
    $slug = mj_song_slug((string)($v['title'] ?? 'song'));
    echo "  <url>";
    echo "<loc>" . htmlspecialchars($base . '/song/' . rawurlencode($slug), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</loc>";
    if ($lastmod !== '') echo "<lastmod>{$lastmod}</lastmod>";
    echo "<changefreq>weekly</changefreq>";
    echo "<priority>0.7</priority>";
    echo "</url>\n";
}
echo "</urlset>\n";
