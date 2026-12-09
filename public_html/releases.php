<?php
declare(strict_types=1);
require_once '/home/mjmusic/lib/track.php';
mj_track('/releases.php');

$channelId = 'UCInamzHFs6RAjS1SJ88YGRA';
$channelUrl = 'https://www.youtube.com/channel/' . $channelId;
$allSongs = function_exists('mj_songs') ? mj_songs() : [];
$upcoming = [];
$released = [];
foreach ($allSongs as $v) {
    if (!is_array($v)) continue;
    $id = trim((string)($v['id'] ?? ''));
    $title = trim((string)($v['title'] ?? ''));
    if ($id === '' || $title === '') continue;
    if (preg_match('/#shorts?\b/iu', $title)) continue;
    $row = [
        'id' => $id,
        'title' => $title,
        'url' => (string)($v['url'] ?? ('https://www.youtube.com/watch?v=' . rawurlencode($id))),
        'thumbnail' => (string)($v['thumbnail'] ?? ('https://i.ytimg.com/vi/' . rawurlencode($id) . '/hqdefault.jpg')),
        'published' => (string)($v['published'] ?? ''),
        'upcoming' => !empty($v['upcoming']),
        'scheduled_start' => isset($v['scheduled_start']) ? (int)$v['scheduled_start'] : 0,
        'view_count' => $v['view_count'] ?? null,
        'like_count' => $v['like_count'] ?? null,
    ];
    if ($row['upcoming']) $upcoming[] = $row; else $released[] = $row;
}
function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>All Releases — M&amp;J Music</title>
<meta name="description" content="All M&amp;J Music releases and videos. Watch on YouTube or open each song page.">
<meta name="theme-color" content="#090909">
<link rel="canonical" href="https://mjmusic.top/releases.php">
<link rel="icon" type="image/png" sizes="64x64" href="/favicon.png">
<link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<meta property="og:title" content="All Releases — M&amp;J Music">
<meta property="og:description" content="All M&amp;J Music releases and videos.">
<meta property="og:type" content="website">
<meta property="og:url" content="https://mjmusic.top/releases.php">
<meta property="og:image" content="https://mjmusic.top/og-image.jpg">
<meta name="twitter:card" content="summary_large_image">
<style>
:root{color-scheme:dark;--bg:#080809;--line:#29292d;--text:#f4f2f2;--muted:#a5a1a3;--red:#d51e2b}
*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 50% -12%,#351014 0,transparent 42%),var(--bg);color:var(--text);font:16px/1.65 system-ui,-apple-system,"Segoe UI",sans-serif}
a{color:inherit}main{max-width:1120px;margin:auto;padding:32px 26px 28px}
.top{padding:10px 0 28px;border-bottom:1px solid var(--line);margin-bottom:30px}
.back{display:inline-block;color:#d8cacc;text-decoration:none;border-bottom:1px solid #55343a;margin-bottom:18px;font-size:.92rem}.back:hover{color:#fff;border-color:var(--red)}
.kicker{font-size:.74rem;letter-spacing:.22em;text-transform:uppercase;color:#c4aeb0;margin-bottom:6px}
h1{font-size:clamp(2rem,6vw,3.4rem);line-height:1.05;letter-spacing:-.05em;margin:8px 0 10px}
.lead{color:var(--muted);margin:0;max-width:760px}
.section-label{font-size:.74rem;letter-spacing:.22em;text-transform:uppercase;color:#c4aeb0;margin:24px 0 12px}
.grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:14px}
.release{display:block;min-width:0;text-decoration:none;border:1px solid var(--line);border-radius:10px;overflow:hidden;background:#101012;transition:transform .2s,border-color .2s}.release:hover{transform:translateY(-3px);border-color:#7e3038}
.release img{display:block;width:100%;height:auto;aspect-ratio:16/9;object-fit:cover;background:#1b1718}
.release h3{font-size:.91rem;line-height:1.35;margin:10px 11px 4px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.release p{font-size:.76rem;color:var(--muted);margin:0 11px 12px}
.badge-soon{display:inline-block;margin-left:6px;padding:2px 8px;border:1px solid #7a3038;border-radius:999px;font-size:.66rem;letter-spacing:.08em;text-transform:uppercase;color:#f0d7da;background:#2a1216;vertical-align:middle}
footer{border-top:1px solid var(--line);padding:24px 0 4px;margin-top:34px;text-align:center;color:#777;font-size:.83rem}
@media(max-width:900px){.grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:540px){main{padding:22px 16px}.grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}}
</style>
</head>
<body>
<main>
  <div class="top">
    <a class="back" href="/">← Back to home</a>
    <div class="kicker">M&amp;J Music</div>
    <h1>All releases</h1>
    <p class="lead">All M&amp;J Music videos and releases. Open any song for the full page, YouTube link and MP3 download.</p>
  </div>

  <?php if ($upcoming): ?>
  <div class="section-label">Coming soon</div>
  <div class="grid">
    <?php foreach ($upcoming as $v): $tset = mj_thumbnail_set((string)$v['id'], (string)$v['thumbnail']); ?>
    <a class="release upcoming" href="<?= e(mj_song_url($v)) ?>">
      <img src="<?= e($tset['src']) ?>" alt="" loading="lazy" decoding="async">
      <h3><?= e(function_exists('mj_song_title') ? mj_song_title((string)$v['title']) : (string)$v['title']) ?></h3>
      <p><span class="badge-soon">Coming soon</span><?php $t = !empty($v['scheduled_start']) ? (int)$v['scheduled_start'] : ($v['published']?strtotime($v['published']):false); if ($t) echo ' · '.e(date('M j, Y',$t)); ?></p>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="section-label">All releases (<?= count($released) ?>)</div>
  <?php if ($released): ?>
  <div class="grid">
    <?php foreach ($released as $v): $tset = mj_thumbnail_set((string)$v['id'], (string)$v['thumbnail']); ?>
    <a class="release" href="<?= e(mj_song_url($v)) ?>">
      <img src="<?= e($tset['src']) ?>" alt="" loading="lazy" decoding="async">
      <h3><?= e(function_exists('mj_song_title') ? mj_song_title((string)$v['title']) : (string)$v['title']) ?></h3>
      <p><?php $ts = $v['published'] ? strtotime($v['published']) : false; echo $ts ? e(date('M j, Y', $ts)) : 'M&amp;J Music'; ?><?php $yv = isset($v['view_count']) && $v['view_count'] !== null && $v['view_count'] !== '' ? (int)$v['view_count'] : null; $yl = isset($v['like_count']) && $v['like_count'] !== null && $v['like_count'] !== '' ? (int)$v['like_count'] : null; if ($yv !== null || $yl !== null): ?> · <span style="color:#c9bfc0"><?php if ($yv !== null): ?>▶ <?= number_format($yv) ?><?php endif; ?><?php if ($yv !== null && $yl !== null): ?> · <?php endif; ?><?php if ($yl !== null): ?>❤ <?= number_format($yl) ?><?php endif; ?></span><?php endif; ?></p>
    </a>
    <?php endforeach; ?>
  </div>
  <?php else: ?>
    <p class="lead">No releases yet.</p>
  <?php endif; ?>

  <footer><p>M&amp;J MUSIC · TWO SOULS. ONE SOUND.</p><p><a href="/">Home</a> · <a href="/downloads.php">Downloads</a> · <a href="/privacy.php">Privacy</a></p></footer>
</main>
</body>
</html>
