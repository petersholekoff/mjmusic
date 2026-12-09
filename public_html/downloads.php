<?php
declare(strict_types=1);
require_once '/home/mjmusic/lib/track.php';
mj_track('/downloads.php');
$channelId = 'UCInamzHFs6RAjS1SJ88YGRA';
$channelUrl = 'https://www.youtube.com/channel/' . $channelId;
$downloads = function_exists('mj_manifest_items') ? mj_manifest_items() : [];
$downloadStats = function_exists('mj_all_download_counts') ? mj_all_download_counts() : [];
$playStats = function_exists('mj_all_play_counts') ? mj_all_play_counts() : [];
$videoStats = [];
foreach ((function_exists('mj_songs') ? mj_songs() : []) as $vv) { if (is_array($vv) && !empty($vv['id'])) $videoStats[(string)$vv['id']] = $vv; }
function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function fmtSize(int $bytes): string {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 0) . ' KB';
    return $bytes . ' B';
}
function downloadName(string $title): string {
    $name = preg_replace('/\s+/', ' ', trim($title));
    $name = preg_replace('/[^\p{L}\p{N}\s\-\_\.\(\)\&\']/u', '', $name ?? $title);
    $name = trim($name !== '' ? $name : 'track');
    return $name . '.mp3';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>All Downloads — M&amp;J Music</title>
<meta name="description" content="Download M&amp;J Music songs as MP3 files.">
<meta name="theme-color" content="#090909">
<link rel="canonical" href="https://mjmusic.top/downloads.php">
<link rel="icon" type="image/png" sizes="64x64" href="/favicon.png">
<link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<meta property="og:title" content="All Downloads — M&amp;J Music">
<meta property="og:description" content="Download M&amp;J Music songs as MP3 files. Listen online or download the latest tracks.">
<meta property="og:type" content="website">
<meta property="og:url" content="https://mjmusic.top/downloads.php">
<meta property="og:image" content="https://mjmusic.top/og-image.jpg">
<meta property="og:site_name" content="M&amp;J Music">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="All Downloads — M&amp;J Music">
<meta name="twitter:description" content="Download M&amp;J Music songs as MP3 files.">
<meta name="twitter:image" content="https://mjmusic.top/og-image.jpg">
<style>
:root{color-scheme:dark;--bg:#080809;--panel:#111113;--line:#29292d;--text:#f4f2f2;--muted:#a5a1a3;--red:#d51e2b}
*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 50% -12%,#351014 0,transparent 42%),var(--bg);color:var(--text);font:16px/1.65 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
a{color:inherit}main{max-width:1120px;margin:auto;padding:32px 26px 28px}
.top{padding:10px 0 28px;border-bottom:1px solid var(--line);margin-bottom:30px}
.back{display:inline-block;color:#d8cacc;text-decoration:none;border-bottom:1px solid #55343a;margin-bottom:18px;font-size:.92rem}.back:hover{color:#fff;border-color:var(--red)}
.kicker{font-size:.74rem;letter-spacing:.22em;text-transform:uppercase;color:#c4aeb0;margin-bottom:6px}
h1{font-size:clamp(2rem,6vw,3.4rem);line-height:1.05;letter-spacing:-.05em;margin:8px 0 10px}
.lead{color:var(--muted);margin:0;max-width:760px}
.dl-list{display:flex;flex-direction:column;gap:12px;margin-top:28px}
.dl-item{display:grid;grid-template-columns:auto minmax(0,1fr) minmax(220px,340px) auto;gap:16px;align-items:center;padding:16px 18px;border:1px solid var(--line);border-radius:12px;background:linear-gradient(145deg,#141315,#0d0d0e)}
.dl-thumb{width:128px;height:72px;object-fit:cover;border-radius:8px;border:1px solid #333;background:#1a1a1c;display:block}
.dl-meta{min-width:0}.dl-title{font-size:1rem;line-height:1.35;margin:0 0 4px;font-weight:650;overflow-wrap:anywhere}.dl-sub{font-size:.78rem;color:var(--muted);margin:0}
.dl-player{width:100%;height:36px;border-radius:999px}
.dl-btn{display:inline-flex;align-items:center;justify-content:center;text-decoration:none;white-space:nowrap;border:1px solid #5a2027;background:#1a1012;color:#f3eaea;border-radius:999px;padding:10px 16px;font-size:.86rem;transition:background .2s,border-color .2s,transform .2s}
.dl-btn:hover{background:#2a1216;border-color:var(--red);transform:translateY(-1px)}
.dl-empty{color:var(--muted);padding:18px;border:1px dashed #3a2a2d;border-radius:12px;background:#100d0e;margin-top:28px}
footer{border-top:1px solid var(--line);padding:24px 0 4px;margin-top:34px;text-align:center;color:#777;font-size:.83rem}
@media(max-width:900px){.dl-item{grid-template-columns:auto 1fr;gap:10px}.dl-thumb{grid-row:span 1}.dl-player{grid-column:1/-1}.dl-btn{grid-column:1/-1;width:100%}}
@media(max-width:540px){main{padding:22px 16px}}
</style>
</head>
<body>
<main>
  <div class="top">
    <a class="back" href="/">← Back to home</a>
    <div class="kicker">M&amp;J Music</div>
    <h1>All downloads</h1>
    <p class="lead">All available M&amp;J Music songs in MP3 format. New songs appear here automatically after they are released on YouTube.</p>
    <p class="lead" style="margin-top:10px;color:#e8d7d9"><strong>FREE DOWNLOAD</strong> – No registration required.</p>
  </div>

  <?php if ($downloads): ?>
  <div class="dl-list">
    <?php foreach ($downloads as $dl): $fileUrl = '/downloads/' . rawurlencode($dl['file']) . '?v=' . (int)($dl['size'] ?? 0); $niceName = downloadName($dl['title']); $dlId = (string)($dl['id'] ?? ''); $dlCount = (int)($downloadStats[$dlId] ?? 0); $plCount = (int)($playStats[$dlId] ?? 0); $vs = $videoStats[$dlId] ?? []; $yv = isset($vs['view_count']) && $vs['view_count'] !== null && $vs['view_count'] !== '' ? (int)$vs['view_count'] : null; $yl = isset($vs['like_count']) && $vs['like_count'] !== null && $vs['like_count'] !== '' ? (int)$vs['like_count'] : null; $tset = mj_thumbnail_set($dlId, (string)($vs['thumbnail'] ?? ('https://i.ytimg.com/vi/' . rawurlencode($dlId) . '/hqdefault.jpg'))); ?>
    <article class="dl-item">
      <a href="<?= e(mj_song_url(['title' => (string)$dl['title']])) ?>" aria-label="<?= e(function_exists('mj_song_title') ? mj_song_title((string)$dl['title']) : (string)$dl['title']) ?>">
        <img class="dl-thumb" src="<?= e($tset['src']) ?>" alt="" loading="lazy" decoding="async" width="128" height="72">
      </a>
      <div class="dl-meta">
        <h3 class="dl-title"><a href="<?= e(mj_song_url(['title' => (string)$dl['title']])) ?>" style="color:inherit;text-decoration:none"><?= e(function_exists('mj_song_title') ? mj_song_title((string)$dl['title']) : (string)$dl['title']) ?></a></h3>
        <p class="dl-sub"><?php $ts = $dl['published'] !== '' ? strtotime($dl['published']) : false; echo $ts ? e(date('M j, Y', $ts)) : 'M&amp;J Music'; ?> · MP3 · <?= e(fmtSize($dl['size'])) ?><?php if ($yv !== null || $yl !== null): ?> · <span class="dl-count">YT: <?php if ($yv !== null): ?><?= number_format($yv) ?> views<?php endif; ?><?php if ($yv !== null && $yl !== null): ?> · <?php endif; ?><?php if ($yl !== null): ?><?= number_format($yl) ?> likes<?php endif; ?></span><?php endif; ?> · <span class="dl-count">Plays: <?= $plCount ?></span> · <span class="dl-count">Downloads: <?= $dlCount ?></span></p>
      </div>
      <audio class="dl-player" data-track-id="<?= e($dlId) ?>" controls preload="none" src="<?= e($fileUrl) ?>"></audio>
      <a class="dl-btn" href="/download.php?id=<?= e(rawurlencode($dlId)) ?>" download="<?= e($niceName) ?>">Download MP3</a>
    </article>
    <?php endforeach; ?>
  </div>
  <?php else: ?>
  <p class="dl-empty">No downloads available yet. New MP3 files will appear here automatically after songs are published on YouTube. You can also listen on <a href="<?= e($channelUrl) ?>" target="_blank" rel="noopener noreferrer">YouTube</a>.</p>
  <?php endif; ?>

  <footer><p>M&amp;J MUSIC · TWO SOULS. ONE SOUND.</p><p><a href="/">Home</a> · <a href="/releases.php">Releases</a> · <a href="/privacy.php">Privacy</a></p></footer>
</main>
<script nonce="<?= e(mj_csp_nonce()) ?>">
(function(){
  var sent={};
  document.querySelectorAll('audio[data-track-id]').forEach(function(a){
    a.addEventListener('play', function(){
      var id=a.getAttribute('data-track-id');
      if(!id || sent[id]) return; sent[id]=true;
      try{ fetch('/play.php?id='+encodeURIComponent(id), {method:'POST',keepalive:true,headers:{'Content-Type':'application/x-www-form-urlencoded'}}); }catch(e){}
    });
  });
})();
</script>
</body>
</html>
