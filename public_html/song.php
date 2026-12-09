<?php
declare(strict_types=1);
require_once '/home/mjmusic/lib/track.php';

$param = isset($_GET['id']) ? trim((string)$_GET['id']) : '';
$param = rawurldecode($param);
$videos = function_exists('mj_songs') ? mj_songs() : [];
$manifest = function_exists('mj_manifest_items') ? mj_manifest_items() : [];

$song = null;
$id = '';
// exact id match
foreach ($videos as $v) { if (is_array($v) && (string)($v['id'] ?? '') === $param) { $song = $v; $id = $param; break; } }
// short slug match
if (!$song) {
    foreach ($videos as $v) {
        if (!is_array($v)) continue;
        $vid = (string)($v['id'] ?? '');
        $slug = mj_song_slug((string)($v['title'] ?? 'song'));
        if ($param === $slug) { $song = $v; $id = $vid; break; }
    }
}
// long slug match (legacy)
if (!$song) {
    foreach ($videos as $v) {
        if (!is_array($v)) continue;
        $vid = (string)($v['id'] ?? '');
        $slug = mj_slug((string)($v['title'] ?? 'song'));
        if ($param === $slug) { $song = $v; $id = $vid; break; }
    }
}
// slug-id match (legacy)
if (!$song) {
    foreach ($videos as $v) {
        if (!is_array($v)) continue;
        $vid = (string)($v['id'] ?? '');
        $slugId = mj_song_slug((string)($v['title'] ?? 'song')) . '-' . $vid;
        $slugIdLong = mj_slug((string)($v['title'] ?? 'song')) . '-' . $vid;
        if ($param === $slugId || $param === $slugIdLong) { $song = $v; $id = $vid; break; }
    }
}
// extract id from end
if (!$song && preg_match('/-([A-Za-z0-9_-]{6,})$/', $param, $m)) {
    $maybe = $m[1];
    foreach ($videos as $v) { if (is_array($v) && (string)($v['id'] ?? '') === $maybe) { $song = $v; $id = $maybe; break; } }
}
if (!$song && $param !== '' && preg_match('/^[A-Za-z0-9_-]{6,}$/', $param)) {
    $id = $param; // fallback for manifest-only
}
$mp3 = null;
foreach ($manifest as $m) { if (is_array($m) && (string)($m['id'] ?? '') === $id) { $mp3 = $m; break; } }

// Fallback: allow manifest-only
if (!$song && $mp3) {
    $song = ['id'=>$id,'title'=>(string)($mp3['title']??''),'published'=>(string)($mp3['published']??''),'url'=>'https://www.youtube.com/watch?v='.rawurlencode($id),'thumbnail'=>'https://i.ytimg.com/vi/'.rawurlencode($id).'/hqdefault.jpg','upcoming'=>false];
}
if (!$song || $id === '') { http_response_code(404); $song = null; }

// Redirect old ID/slug-id URLs to short slug URL
if ($song) {
    $canonicalSlug = mj_song_slug((string)($song['title'] ?? 'song'));
    if ($param !== '' && $param !== $canonicalSlug) {
        header('Location: /song/' . rawurlencode($canonicalSlug), true, 301);
        exit;
    }
}

if ($song) { mj_track('/song/' . $id); }

function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function fmtSize(int $bytes): string { if ($bytes >= 1048576) return number_format($bytes / 1048576, 1) . ' MB'; if ($bytes >= 1024) return number_format($bytes / 1024, 0) . ' KB'; return $bytes . ' B'; }
function downloadName(string $title): string { $name = preg_replace('/\s+/', ' ', trim($title)); $name = preg_replace('/[^\p{L}\p{N}\s\-\_\.\(\)\&\']/u', '', $name ?? $title); $name = trim($name !== '' ? $name : 'track'); return $name . '.mp3'; }

function linkify(string $text): string {
    $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return preg_replace('~(https?://[^\s<]+)~u', '<a href="$1" target="_blank" rel="noopener noreferrer" style="color:#e4cdd0;text-decoration:underline;word-break:break-word">$1</a>', $escaped) ?? $escaped;
}

$fullTitle = $song ? (string)($song['title'] ?? 'Song') : 'Song not found';
$title = $song ? (function_exists('mj_song_title') ? mj_song_title($fullTitle) : $fullTitle) : 'Song not found';
$published = $song ? (string)($song['published'] ?? '') : '';
$thumbRemote = $song ? (string)($song['thumbnail'] ?? '') : 'https://mjmusic.top/og-image.jpg';
$tSet = $song ? mj_thumbnail_set($id, $thumbRemote) : ['src' => $thumbRemote, 'srcset' => ''];
$thumb = $tSet['src'];
$ogLocal = $song ? mj_og_image_url($id, '') : '';
if ($ogLocal !== '') {
    $ogImage = 'https://mjmusic.top' . $ogLocal;
    $ogW = 1280; $ogH = 720;
} else {
    $ogImage = $song ? ('https://i.ytimg.com/vi/' . rawurlencode($id) . '/maxresdefault.jpg') : 'https://mjmusic.top/og-image.jpg';
    $ogW = 1280; $ogH = 720;
}
$durationSec = $song ? mj_mp3_duration($id) : null;
$yt = $song ? (string)($song['url'] ?? '') : '';
$upcoming = $song ? !empty($song['upcoming']) : false;
$desc = $song ? ('Listen to "' . $title . '" by M&J Music. Official video and MP3 download.') : 'Song not found.';
$pageTitle = (stripos($title, 'M&J Music') !== false) ? $title : ($title . ' — M&J Music');
$canon = $song ? ('https://mjmusic.top' . mj_song_url($song)) : 'https://mjmusic.top/';
$meta = $song ? mj_get_song_meta($id) : [];
$story = trim((string)($meta['story'] ?? ''));
$lyrics = trim((string)($meta['lyrics'] ?? ''));
$spotify = trim((string)($meta['spotify'] ?? ''));
$apple = trim((string)($meta['apple'] ?? ''));
$ytDesc = trim((string)($meta['description'] ?? ''));
if ($ytDesc === '') {
    $ytDesc = $song ? trim((string)($song['description'] ?? '')) : '';
}
$ytDesc = str_replace("\r\n", "\n", $ytDesc);
$ytDesc = preg_replace("/\n{3,}/", "\n\n", $ytDesc);
$dlCount = function_exists('mj_download_count') ? mj_download_count($id) : 0;
$plCount = function_exists('mj_all_play_counts') ? (int)((mj_all_play_counts()[$id] ?? 0)) : 0;

$prevSong = null; $nextSong = null;
$relatedSongs = [];
if ($song) {
    $idx = -1;
    foreach ($videos as $i => $v) { if (is_array($v) && (string)($v['id'] ?? '') === $id) { $idx = $i; break; } }
    if ($idx > 0 && is_array($videos[$idx-1] ?? null)) $prevSong = $videos[$idx-1];
    if ($idx >= 0 && $idx < count($videos)-1 && is_array($videos[$idx+1] ?? null)) $nextSong = $videos[$idx+1];
    foreach ($videos as $v) {
        if (!is_array($v)) continue;
        $vid = (string)($v['id'] ?? '');
        if ($vid === '' || $vid === $id) continue;
        $relatedSongs[] = $v;
    }
    // stable shuffle by song id
    usort($relatedSongs, function($a,$b) use ($id) {
        return strcmp(md5($id . '|' . ($a['id'] ?? '')), md5($id . '|' . ($b['id'] ?? '')));
    });
    $relatedSongs = array_slice($relatedSongs, 0, 3);
}
$shareUrl = $canon;
$shareText = $title . ' — M&J Music';

$ts = $published !== '' ? strtotime($published) : false;
$dateStr = $ts ? date('M j, Y', $ts) : '';
$isoDate = $ts ? gmdate('Y-m-d', $ts) : '';
$mp3File = $mp3 ? basename((string)($mp3['file'] ?? '')) : '';
$mp3Size = $mp3 ? (int)($mp3['size'] ?? 0) : 0;
$ytViews = $song && isset($song['view_count']) && $song['view_count'] !== null && $song['view_count'] !== '' ? (int)$song['view_count'] : null;
$ytLikes = $song && isset($song['like_count']) && $song['like_count'] !== null && $song['like_count'] !== '' ? (int)$song['like_count'] : null;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<meta name="theme-color" content="#090909">
<link rel="canonical" href="<?= e($canon) ?>">
<link rel="icon" type="image/png" sizes="64x64" href="/favicon.png">
<link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<meta property="og:title" content="<?= e($pageTitle) ?>">
<meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:type" content="music.song">
<meta property="og:url" content="<?= e($canon) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta property="og:image:secure_url" content="<?= e($ogImage) ?>">
<meta property="og:image:width" content="<?= (int)$ogW ?>">
<meta property="og:image:height" content="<?= (int)$ogH ?>">
<meta property="og:site_name" content="M&amp;J Music">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= e($pageTitle) ?>">
<meta name="twitter:description" content="<?= e($desc) ?>">
<meta name="twitter:image" content="<?= e($ogImage) ?>">
<style>
:root{color-scheme:dark;--bg:#080809;--line:#29292d;--text:#f4f2f2;--muted:#a5a1a3;--red:#d51e2b}
*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 50% -12%,#351014 0,transparent 42%),var(--bg);color:var(--text);font:16px/1.65 system-ui,-apple-system,"Segoe UI",sans-serif}
a{color:inherit}main{max-width:980px;margin:auto;padding:32px 24px 28px}
.back{display:inline-block;color:#d8cacc;text-decoration:none;border-bottom:1px solid #55343a;margin-bottom:18px;font-size:.92rem}.back:hover{color:#fff;border-color:var(--red)}
.kicker{font-size:.74rem;letter-spacing:.22em;text-transform:uppercase;color:#c4aeb0;margin-bottom:6px}
h1{font-size:clamp(1.8rem,5vw,3rem);line-height:1.1;letter-spacing:-.04em;margin:8px 0 12px}
.meta{color:var(--muted);margin:0 0 20px}
.hero{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:24px;align-items:start;margin:18px 0 28px}
.cover{width:100%;aspect-ratio:16/9;object-fit:cover;border-radius:14px;border:1px solid #3a2023;background:#151214}
.card{border:1px solid var(--line);border-radius:14px;background:#111113;padding:18px}
.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:16px}
.btn{display:inline-flex;align-items:center;justify-content:center;text-decoration:none;border:1px solid #5a2027;background:#1a1012;color:#f3eaea;border-radius:999px;padding:10px 16px;font-size:.9rem}
.btn:hover{background:#2a1216;border-color:var(--red)}
.btn.primary{background:#2a1216}
.player{width:100%;height:40px;margin-top:14px}
.section{border-top:1px solid var(--line);padding:28px 0 0;margin-top:28px}
.section h2{margin:0 0 10px;font-size:1.3rem}.section p{color:#c8c2c4;white-space:pre-wrap}
.badge{display:inline-block;padding:2px 8px;border:1px solid #7a3038;border-radius:999px;font-size:.7rem;letter-spacing:.08em;text-transform:uppercase;color:#f0d7da;background:#2a1216;vertical-align:middle;margin-left:8px}
footer{border-top:1px solid var(--line);padding:24px 0 4px;margin-top:34px;text-align:center;color:#777;font-size:.83rem}
@media(max-width:800px){.hero{grid-template-columns:1fr}}
</style>
<?php if ($song): ?>
<?php
$rec = [
  "@context" => "https://schema.org",
  "@type" => "MusicRecording",
  "name" => $title,
  "url" => $canon,
  "image" => $thumb,
  "thumbnailUrl" => [$thumb],
  "datePublished" => $isoDate ?: $published,
  "inLanguage" => "en",
  "genre" => "Music",
  "byArtist" => [
    ["@type"=>"MusicGroup","name"=>"M&J Music","url"=>"https://mjmusic.top/"],
  ],
  "sameAs" => array_values(array_filter([$yt, $spotify, $apple])),
  "isAccessibleForFree" => true,
];
if ($mp3File !== '') $rec['contentUrl'] = 'https://mjmusic.top/downloads/' . rawurlencode($mp3File);
if ($durationSec !== null && $durationSec > 0) $rec['duration'] = mj_iso_duration((int)$durationSec);
?>
<script type="application/ld+json" nonce="<?= e(mj_csp_nonce()) ?>">
<?= json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?>
</script>
<script type="application/ld+json" nonce="<?= e(mj_csp_nonce()) ?>">
<?= json_encode([
  "@context" => "https://schema.org",
  "@type" => "BreadcrumbList",
  "itemListElement" => [
    ["@type"=>"ListItem","position"=>1,"name"=>"Home","item"=>"https://mjmusic.top/"],
    ["@type"=>"ListItem","position"=>2,"name"=>"Releases","item"=>"https://mjmusic.top/releases.php"],
    ["@type"=>"ListItem","position"=>3,"name"=>$title,"item"=>$canon],
  ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?>
</script>
<script type="application/ld+json" nonce="<?= e(mj_csp_nonce()) ?>">
<?= json_encode([
  "@context" => "https://schema.org",
  "@type" => "VideoObject",
  "name" => $title,
  "description" => $desc,
  "thumbnailUrl" => [$thumb],
  "uploadDate" => $isoDate ?: $published,
  "embedUrl" => 'https://www.youtube.com/embed/' . $id,
  "contentUrl" => $yt,
  "url" => $canon,
  "publisher" => ["@type" => "Organization", "name" => "M&J Music", "url" => "https://mjmusic.top/"],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?>
</script>
<?php endif; ?>
</head>
<body>
<main>
  <a class="back" href="/">← Back to home</a>
  <?php if (!$song): ?>
    <h1>Song not found</h1>
    <p class="meta">This song page does not exist. <a href="/downloads.php">See all downloads</a>.</p>
  <?php else: ?>
    <div class="kicker">M&amp;J Music</div>
    <h1><?= e($title) ?><?php if ($upcoming): ?><span class="badge">Coming soon</span><?php endif; ?></h1>
    <p class="meta"><?= $dateStr ? e($dateStr) : 'M&amp;J Music' ?><?php if ($ytViews !== null): ?> · YouTube views: <?= number_format($ytViews) ?><?php endif; ?><?php if ($ytLikes !== null): ?> · YouTube likes: <?= number_format($ytLikes) ?><?php endif; ?><?php if ($mp3File): ?> · MP3 · <?= e(fmtSize($mp3Size)) ?> · Plays: <?= $plCount ?> · Downloads: <?= $dlCount ?><?php endif; ?></p>

    <div class="hero">
      <a href="<?= e($yt) ?>" target="_blank" rel="noopener noreferrer"><img class="cover" src="<?= e($thumb) ?>" alt="<?= e($title) ?>" loading="eager" decoding="async"></a>
      <div class="card">
        <div class="kicker">Listen &amp; download</div>
        <p style="margin:8px 0 0;color:#c8c2c4">Official M&amp;J Music release. Watch on YouTube or download the MP3.</p>
        <?php if ($mp3File): ?>
          <audio class="player" id="songPlayer" data-track-id="<?= e($id) ?>" controls preload="none" src="/downloads/<?= e(rawurlencode($mp3File)) ?>?v=<?= (int)$mp3Size ?>"></audio>
        <?php endif; ?>
        <div class="actions">
          <a class="btn primary" href="<?= e($yt) ?>" target="_blank" rel="noopener noreferrer">Watch on YouTube</a>
          <?php if ($mp3File): ?>
            <a class="btn" href="/download.php?id=<?= e(rawurlencode($id)) ?>" download="<?= e(downloadName($title)) ?>">Download MP3</a>
          <?php endif; ?>
          <?php if ($spotify): ?><a class="btn" href="<?= e($spotify) ?>" target="_blank" rel="noopener noreferrer">Spotify</a><?php endif; ?>
          <?php if ($apple): ?><a class="btn" href="<?= e($apple) ?>" target="_blank" rel="noopener noreferrer">Apple Music</a><?php endif; ?>
          <a class="btn" href="/downloads.php">All downloads</a>
        </div>
        <?php if ($mp3File): ?><p style="margin:14px 0 0;color:#d8cacc;font-size:.88rem"><strong>FREE DOWNLOAD</strong> – No registration required.</p><?php endif; ?>
        <div style="margin-top:16px;padding-top:14px;border-top:1px solid #2a2a2d">
          <div style="font-size:.74rem;letter-spacing:.16em;text-transform:uppercase;color:#c4aeb0;margin-bottom:10px">Share</div>
          <div class="actions" style="margin-top:0">
            <a class="btn" href="https://www.facebook.com/sharer/sharer.php?u=<?= e(rawurlencode($shareUrl)) ?>" target="_blank" rel="noopener noreferrer">Facebook</a>
            <a class="btn" href="https://twitter.com/intent/tweet?url=<?= e(rawurlencode($shareUrl)) ?>&text=<?= e(rawurlencode($shareText)) ?>" target="_blank" rel="noopener noreferrer">X</a>
            <a class="btn" href="https://wa.me/?text=<?= e(rawurlencode($shareText . ' ' . $shareUrl)) ?>" target="_blank" rel="noopener noreferrer">WhatsApp</a>
            <a class="btn" href="https://t.me/share/url?url=<?= e(rawurlencode($shareUrl)) ?>&text=<?= e(rawurlencode($shareText)) ?>" target="_blank" rel="noopener noreferrer">Telegram</a>
            <button class="btn" type="button" id="nativeShareBtn" style="display:none" data-share-title="<?= e($shareText) ?>" data-share-url="<?= e($shareUrl) ?>">Share…</button>
            <button class="btn" type="button" id="copyLinkBtn" data-copy-url="<?= e($shareUrl) ?>">Copy link</button>
          </div>
        </div>
      </div>
    </div>

    <?php if ($story): ?>
    <div class="section"><h2>About this song</h2><p><?= e($story) ?></p></div>
    <?php endif; ?>
    <?php if ($ytDesc): ?>
    <div class="section"><h2><?= $story ? 'Description' : 'About this song' ?></h2><p><?= linkify($ytDesc) ?></p></div>
    <?php endif; ?>
    <?php if ($lyrics): ?>
    <div class="section"><h2>Lyrics</h2><p><?= e($lyrics) ?></p></div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($song && ($prevSong || $nextSong)): ?>
  <div class="section" style="padding-top:22px">
    <div style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap">
      <div>
        <?php if ($prevSong): ?>
          <div style="font-size:.72rem;letter-spacing:.14em;text-transform:uppercase;color:#c4aeb0;margin-bottom:6px">Newer</div>
          <a class="btn" href="<?= e(mj_song_url($prevSong)) ?>">← <?= e(mj_song_title((string)$prevSong['title'])) ?></a>
        <?php endif; ?>
      </div>
      <div style="text-align:right">
        <?php if ($nextSong): ?>
          <div style="font-size:.72rem;letter-spacing:.14em;text-transform:uppercase;color:#c4aeb0;margin-bottom:6px">Older</div>
          <a class="btn" href="<?= e(mj_song_url($nextSong)) ?>"><?= e(mj_song_title((string)$nextSong['title'])) ?> →</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!empty($relatedSongs)): ?>
  <div class="section" style="padding-top:24px">
    <h2 style="margin:0 0 14px;font-size:1.3rem">More songs</h2>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px">
      <?php foreach ($relatedSongs as $rv): $rvTitle=(string)($rv['title']??'Song'); $rvThumb=(string)($rv['thumbnail'] ?? ''); $rvId=(string)($rv['id']??''); $rvTset = mj_thumbnail_set($rvId, $rvThumb); $rvViews = isset($rv['view_count']) && $rv['view_count']!==null && $rv['view_count']!=='' ? (int)$rv['view_count'] : null; $rvLikes = isset($rv['like_count']) && $rv['like_count']!==null && $rv['like_count']!=='' ? (int)$rv['like_count'] : null; ?>
      <a href="<?= e(mj_song_url($rv)) ?>" style="text-decoration:none;color:inherit;border:1px solid #29292d;border-radius:12px;overflow:hidden;background:#111113;display:block">
        <?php if ($rvTset['src']): ?><img src="<?= e($rvTset['src']) ?>" alt="" loading="lazy" decoding="async" style="width:100%;aspect-ratio:16/9;object-fit:cover;display:block;border-bottom:1px solid #29292d"><?php endif; ?>
        <div style="padding:12px">
          <div style="font-size:.96rem;line-height:1.35;color:#f0eded"><?= e(mj_song_title($rvTitle)) ?></div>
          <?php if ($rvViews !== null || $rvLikes !== null): ?><div style="font-size:.76rem;color:#a8a2a4;margin-top:6px"><?php if ($rvViews !== null): ?>▶ <?= number_format($rvViews) ?><?php endif; ?><?php if ($rvViews !== null && $rvLikes !== null): ?> · <?php endif; ?><?php if ($rvLikes !== null): ?>❤ <?= number_format($rvLikes) ?><?php endif; ?></div><?php endif; ?>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <footer><p>M&amp;J MUSIC · TWO SOULS. ONE SOUND.</p><p><a href="/privacy.php">Privacy</a> · <a href="/downloads.php">Downloads</a> · <a href="/releases.php">Releases</a></p></footer>
</main>
<script nonce="<?= e(mj_csp_nonce()) ?>">
(function(){
  var a=document.getElementById('songPlayer'); if(!a) return;
  var sent=false;
  a.addEventListener('play', function(){
    if(sent) return; sent=true;
    var id=a.getAttribute('data-track-id'); if(!id) return;
    try{ fetch('/play.php?id='+encodeURIComponent(id), {method:'POST',keepalive:true,headers:{'Content-Type':'application/x-www-form-urlencoded'}}); }catch(e){}
  });
})();
(function(){
  var b=document.getElementById('nativeShareBtn');
  if(b && navigator.share){
    b.style.display='inline-flex';
    b.addEventListener('click', function(){
      navigator.share({title:b.getAttribute('data-share-title')||document.title, url:b.getAttribute('data-share-url')||location.href}).catch(function(){});
    });
  }
  var c=document.getElementById('copyLinkBtn');
  if(c){
    c.addEventListener('click', function(){
      var url=c.getAttribute('data-copy-url')||location.href;
      if(navigator.clipboard){ navigator.clipboard.writeText(url).then(function(){ c.textContent='Copied!'; setTimeout(function(){ c.textContent='Copy link'; },1500); }).catch(function(){}); }
    });
  }
})();
</script>
</body>
</html>
