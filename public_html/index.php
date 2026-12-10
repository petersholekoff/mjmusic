<?php
declare(strict_types=1);
require_once '/home/mjmusic/lib/track.php';
mj_track('/');

// Load DB songs once, up front: DB is source of truth; do not let a slow
// YouTube RSS response block a page that already has releases.
$allSongs = function_exists('mj_songs') ? mj_songs() : [];
$haveDbReleases = false;
foreach ($allSongs as $pv) {
    if (!is_array($pv)) continue;
    $pid = trim((string)($pv['id'] ?? ''));
    $ptitle = trim((string)($pv['title'] ?? ''));
    if ($pid !== '' && $ptitle !== '' && !preg_match('/#shorts?\b/iu', $ptitle)) { $haveDbReleases = true; break; }
}

$channelId = 'UCInamzHFs6RAjS1SJ88YGRA';
$channelUrl = 'https://www.youtube.com/channel/' . $channelId;
$feedUrl = 'https://www.youtube.com/feeds/videos.xml?channel_id=' . rawurlencode($channelId);
$cacheFile = '/home/mjmusic/data/youtube-feed-' . md5($channelId) . '.xml';
$cacheTtl = 900; // 15 minutes
$feedData = false;

if (is_file($cacheFile) && (time() - filemtime($cacheFile) < $cacheTtl)) {
    $feedData = @file_get_contents($cacheFile);
}
if ($feedData === false && !$haveDbReleases) {
    $context = stream_context_create([
        'http' => ['timeout' => 6, 'header' => "User-Agent: MJMusicWebsite/1.0\r\n"],
        'https' => ['timeout' => 6, 'header' => "User-Agent: MJMusicWebsite/1.0\r\n"],
    ]);
    if (function_exists('curl_init')) {
        $ch = curl_init($feedUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_USERAGENT => 'MJMusicWebsite/1.0',
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($response !== false && $status >= 200 && $status < 300) $feedData = $response;
        curl_close($ch);
    } else {
        $response = @file_get_contents($feedUrl, false, $context);
        if ($response !== false) $feedData = $response;
    }
    if ($feedData !== false && $feedData !== '') @file_put_contents($cacheFile, $feedData, LOCK_EX);
}

function isShortTitle(string $title): bool {
    return (bool) preg_match('/#shorts?\b/iu', $title);
}

$videos = [];
if ($feedData !== false && function_exists('simplexml_load_string')) {
    libxml_use_internal_errors(true);
    $feed = simplexml_load_string($feedData);
    if ($feed !== false) {
        $ytNs = 'http://www.youtube.com/xml/schemas/2015';
        $mediaNs = 'http://search.yahoo.com/mrss/';
        foreach ($feed->entry as $entry) {
            $videoId = trim((string) $entry->children($ytNs)->videoId);
            $title = trim((string) $entry->title);
            $published = trim((string) $entry->published);
            $thumb = '';
            $media = $entry->children($mediaNs);
            if (isset($media->group->thumbnail)) {
                $attrs = $media->group->thumbnail->attributes();
                $thumb = isset($attrs['url']) ? (string) $attrs['url'] : '';
            }
            if ($videoId !== '' && $title !== '' && !isShortTitle($title)) {
                $videos[] = [
                    'id' => $videoId,
                    'title' => $title,
                    'url' => 'https://www.youtube.com/watch?v=' . rawurlencode($videoId),
                    'thumbnail' => $thumb !== '' ? $thumb : 'https://i.ytimg.com/vi/' . rawurlencode($videoId) . '/hqdefault.jpg',
                    'published' => $published,
                ];
            }
            if (count($videos) >= 5) break;
        }
    }
    libxml_clear_errors();
}

// Downloads from DB (fallback to manifest.json)
$downloads = function_exists('mj_manifest_items') ? mj_manifest_items() : [];
$latestDownloads = array_slice($downloads, 0, 5);

// Download stats (counted by /download.php)
$downloadStats = function_exists('mj_all_download_counts') ? mj_all_download_counts() : [];

// Videos from DB (fallback to videos.json / RSS)
$allSongs = function_exists('mj_songs') ? mj_songs() : [];
$upcomingVideos = [];
$releasedVideos = [];
$videosFromDb = [];
foreach ($allSongs as $v) {
    if (!is_array($v)) continue;
    $id = trim((string) ($v['id'] ?? ''));
    $title = trim((string) ($v['title'] ?? ''));
    if ($id === '' || $title === '') continue;
    if (preg_match('/#shorts?\b/iu', $title)) continue;
    $row = [
        'id' => $id,
        'title' => $title,
        'url' => (string) ($v['url'] ?? ('https://www.youtube.com/watch?v=' . rawurlencode($id))),
        'thumbnail' => (string) ($v['thumbnail'] ?? ('https://i.ytimg.com/vi/' . rawurlencode($id) . '/hqdefault.jpg')),
        'published' => (string) ($v['published'] ?? ''),
        'upcoming' => !empty($v['upcoming']),
        'scheduled_start' => isset($v['scheduled_start']) ? (int) $v['scheduled_start'] : 0,
        'view_count' => $v['view_count'] ?? null,
        'like_count' => $v['like_count'] ?? null,
    ];
    $videosFromDb[] = $row;
    if ($row['upcoming']) $upcomingVideos[] = $row;
    else $releasedVideos[] = $row;
}
$upcomingVideos = array_slice($upcomingVideos, 0, 5);
$releasedVideos = array_slice($releasedVideos, 0, 5);
// If DB/json empty, fall back to RSS feed videos.
if (!$releasedVideos && $videos) $releasedVideos = array_slice($videos, 0, 5);

$playlists = function_exists('mj_playlists') ? mj_playlists() : [];

$byId = [];
foreach (array_merge($releasedVideos, $upcomingVideos, $videosFromDb) as $v) { $byId[(string)$v['id']] = $v + ($byId[(string)$v['id']] ?? []); }

$topPlayed = [];
if (function_exists('mj_top_played')) {
    foreach (mj_top_played(5) as $row) {
        $vid = (string)($row['video_id'] ?? '');
        if ($vid !== '' && isset($byId[$vid])) $topPlayed[] = ['video'=>$byId[$vid], 'plays'=>(int)$row['plays']];
    }
}
$topDownloaded = [];
if (function_exists('mj_top_downloaded')) {
    foreach (mj_top_downloaded(5) as $row) {
        $vid = (string)($row['video_id'] ?? '');
        if ($vid !== '' && isset($byId[$vid])) $topDownloaded[] = ['video'=>$byId[$vid], 'downloads'=>(int)$row['downloads']];
    }
}


function e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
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
<title>M&amp;J Music — Official Music Project | Two Souls. One Sound.</title>
<meta name="description" content="M&amp;J Music is the independent music project of John Stalker and Milena Orchid. Two creative minds, one sound. Discover original music and official videos.">
<meta name="theme-color" content="#090909">
<link rel="canonical" href="https://mjmusic.top/">
<link rel="icon" type="image/png" sizes="64x64" href="/favicon.png">
<link rel="icon" type="image/png" sizes="192x192" href="/favicon-192.png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="manifest" href="/site.webmanifest">
<meta property="og:title" content="M&amp;J Music — Two Souls. One Sound.">
<meta property="og:description" content="Independent music project by John Stalker and Milena Orchid.">
<meta property="og:type" content="website">
<meta property="og:url" content="https://mjmusic.top/">
<meta property="og:image" content="https://mjmusic.top/og-image.jpg">
<meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">
<meta property="og:locale" content="en_US"><meta property="og:site_name" content="M&amp;J Music">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="M&amp;J Music — Two Souls. One Sound.">
<meta name="twitter:description" content="Independent music project by John Stalker and Milena Orchid.">
<meta name="twitter:image" content="https://mjmusic.top/og-image.jpg">
<style>
:root{color-scheme:dark;--bg:#080809;--panel:#111113;--line:#29292d;--text:#f4f2f2;--muted:#a5a1a3;--red:#d51e2b;--red2:#8d101b}
*{box-sizing:border-box}html{scroll-behavior:smooth;scroll-padding-top:24px}body{margin:0;background:radial-gradient(ellipse at 50% -12%,#351014 0,transparent 42%),var(--bg);color:var(--text);font:16px/1.65 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
a{color:inherit}main{max-width:1120px;margin:auto;padding:36px 26px 28px}.hero{text-align:center;padding:12px 0 54px}.hero-photo{display:block;width:min(100%,760px);height:auto;max-height:620px;object-fit:contain;margin:0 auto 34px;border:1px solid #3a2023;border-radius:18px;box-shadow:0 22px 75px #000b,0 0 38px #8d101b22}.kicker,.section-label{font-size:.74rem;letter-spacing:.22em;text-transform:uppercase;color:#c4aeb0}h1{font-size:clamp(3.6rem,10vw,6.8rem);line-height:.88;letter-spacing:-.075em;margin:12px 0 18px;font-weight:850}.tagline{font-size:clamp(1rem,2.6vw,1.28rem);letter-spacing:.17em;text-transform:uppercase;color:#e2d9da;margin:0 0 9px}.byline{color:var(--muted);margin:0 0 25px}.links{display:flex;justify-content:center;flex-wrap:wrap;gap:9px}.links a{display:inline-block;text-decoration:none;border:1px solid #393033;border-radius:999px;padding:8px 15px;font-size:.88rem;transition:border-color .2s,background .2s,transform .2s}.links a:hover{border-color:var(--red);background:#1a1012;transform:translateY(-1px)}.links a:focus-visible,.release:focus-visible,footer a:focus-visible,.dl-btn:focus-visible{outline:2px solid #fff;outline-offset:4px}
section{border-top:1px solid var(--line);padding:38px 0 42px;scroll-margin-top:20px}.section-label{margin-bottom:5px}h2{font-size:clamp(1.8rem,5vw,2.5rem);line-height:1.1;letter-spacing:-.04em;margin:8px 0 22px}.about p{max-width:850px;color:#c8c2c4}.artists{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;max-width:760px}.artist{border:1px solid var(--line);border-radius:12px;padding:18px;background:linear-gradient(145deg,#151214,#0c0c0d)}.artist strong{display:block;font-size:1.1rem}.artist span{color:var(--muted);font-size:.9rem}.release-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:14px}.release{display:block;min-width:0;text-decoration:none;border:1px solid var(--line);border-radius:10px;overflow:hidden;background:#101012;transition:transform .2s,border-color .2s,box-shadow .2s}.release:hover{transform:translateY(-3px);border-color:#7e3038;box-shadow:0 12px 28px #0008}.release img{display:block;width:100%;aspect-ratio:16/9;object-fit:cover;background:#1b1718}.release h3{font-size:.91rem;line-height:1.35;margin:10px 11px 4px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}.release p{font-size:.76rem;color:var(--muted);margin:0 11px 12px}.platform-note{color:var(--muted);margin:-9px 0 22px}
.badge-soon{display:inline-block;margin-left:6px;padding:2px 8px;border:1px solid #7a3038;border-radius:999px;font-size:.66rem;letter-spacing:.08em;text-transform:uppercase;color:#f0d7da;background:#2a1216;vertical-align:middle}
.release.upcoming{border-color:#5a2a30;box-shadow:0 0 0 1px #5a2a3022}.video-note{color:var(--muted);font-size:.9rem;margin:18px 0 0}.video-note a{color:#d8cacc;text-decoration:none;border-bottom:1px solid #55343a}.video-note a:hover{color:#fff;border-color:var(--red)}.about-grid{display:grid;grid-template-columns:1.2fr 1fr;gap:32px}.artist-links{display:flex;flex-wrap:wrap;gap:10px;margin-top:18px}.artist-links a{color:#e4cdd0;text-decoration:none;border-bottom:1px solid #69343b;padding-bottom:2px}
/* Downloads */
.dl-list{display:flex;flex-direction:column;gap:12px}
.dl-item{display:grid;grid-template-columns:minmax(0,1fr) minmax(220px,340px) auto;gap:16px;align-items:center;padding:16px 18px;border:1px solid var(--line);border-radius:12px;background:linear-gradient(145deg,#141315,#0d0d0e)}
.dl-meta{min-width:0}
.dl-title{font-size:1rem;line-height:1.35;margin:0 0 4px;font-weight:650;overflow-wrap:anywhere}
.dl-sub{font-size:.78rem;color:var(--muted);margin:0}
.dl-player{width:100%;height:36px;border-radius:999px}
.dl-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;text-decoration:none;white-space:nowrap;border:1px solid #5a2027;background:#1a1012;color:#f3eaea;border-radius:999px;padding:10px 16px;font-size:.86rem;transition:background .2s,border-color .2s,transform .2s}
.dl-btn:hover{background:#2a1216;border-color:var(--red);transform:translateY(-1px)}
.dl-actions{display:flex;justify-content:flex-start;margin-top:22px}
.dl-all{display:inline-block;text-decoration:none;border:1px solid #393033;border-radius:999px;padding:10px 18px;font-size:.9rem;color:#efe8e9;transition:border-color .2s,background .2s,transform .2s}
.dl-all:hover{border-color:var(--red);background:#1a1012;transform:translateY(-1px)}
.dl-empty{color:var(--muted);padding:18px;border:1px dashed #3a2a2d;border-radius:12px;background:#100d0e}
footer{border-top:1px solid var(--line);padding:24px 0 4px;text-align:center;color:#777;font-size:.83rem}footer p{margin:5px}footer a{color:#c7b9bb;text-decoration:none;border-bottom:1px solid #54343a}footer a:hover{color:#fff;border-color:var(--red)}
@media(max-width:900px){.dl-item{grid-template-columns:1fr;gap:10px}.dl-btn{width:100%}}
@media(max-width:800px){.release-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.about-grid{grid-template-columns:1fr;gap:10px}}
@media(max-width:540px){main{padding:22px 16px}.hero{padding-bottom:36px}.hero-photo{border-radius:10px;margin-bottom:25px}.release-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.artists{grid-template-columns:1fr}.release h3{font-size:.86rem}}
@media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition:none!important;animation:none!important}}

.about-lead{font-size:1.1rem;color:#ece7e8;max-width:820px;margin:0 0 26px;line-height:1.85}
.about-card{border:1px solid var(--line);border-radius:16px;padding:24px;background:linear-gradient(180deg,#151314,#0d0d0e);box-shadow:0 10px 30px #00000025}
.about-card p{margin:0 0 14px;color:#c8c2c4;line-height:1.8}.about-card p:last-child{margin-bottom:0}
.about-accent{width:44px;height:3px;background:linear-gradient(90deg,var(--red),#7a2a33);border-radius:3px;margin:0 0 16px}
.artist{display:flex;align-items:center;gap:14px;border:1px solid var(--line);border-radius:14px;padding:16px 18px;background:linear-gradient(145deg,#151214,#0c0c0d)}
.artist-mark{width:46px;height:46px;border-radius:50%;display:grid;place-items:center;background:radial-gradient(circle at 30% 30%,#4a1a20,#1a1214);border:1px solid #5a2a30;color:#f0d7da;font-weight:700;font-size:.9rem;letter-spacing:.04em;flex:0 0 46px}
.artist strong{display:block;font-size:1.05rem;margin-bottom:2px}
.artist span{color:var(--muted);font-size:.88rem}
@media(max-width:800px){.about-grid{grid-template-columns:1fr}}
@media(max-width:540px){.artists{grid-template-columns:1fr}}
</style>
<script type="application/ld+json" nonce="<?= e(mj_csp_nonce()) ?>">
{"@context":"https://schema.org","@type":"MusicGroup","name":"M&J Music","url":"https://mjmusic.top/","image":"https://mjmusic.top/og-image.jpg","description":"Independent music project by John Stalker and Milena Orchid. Two Souls. One Sound.","genre":["Pop Rock","Rock","Metal","Country","Electronic","Cinematic"],"sameAs":["https://www.youtube.com/channel/UCInamzHFs6RAjS1SJ88YGRA","https://open.spotify.com/artist/3CnxovPBxA8yipfRwlPmLt","https://www.facebook.com/mjmusic.project","https://x.com/MJMusicproject","https://music.apple.com/us/artist/mj-music/293278733"]}
</script>
</head>
<body>
<main>
<header class="hero">
<?php $hero = function_exists('mj_hero_image') ? mj_hero_image() : ['src'=>'/mj-official-photo.jpg','srcset_jpg'=>'/mj-official-photo-900.jpg 900w, /mj-official-photo.jpg 1254w','srcset_webp'=>'/mj-official-photo-900.webp 900w, /mj-official-photo.webp 1254w','width'=>1254,'height'=>1044,'alt'=>'John Stalker and Milena Orchid — M&J Music']; ?>
<picture>
<source type="image/webp" srcset="<?= e($hero['srcset_webp']) ?>" sizes="(max-width: 800px) 100vw, 760px">
<img class="hero-photo" src="<?= e($hero['src']) ?>" srcset="<?= e($hero['srcset_jpg']) ?>" sizes="(max-width: 800px) 100vw, 760px" alt="<?= e($hero['alt']) ?>" width="<?= (int)$hero['width'] ?>" height="<?= (int)$hero['height'] ?>" fetchpriority="high" decoding="async">
</picture>
<div class="kicker">Independent Music Project</div>
<h1>M&amp;J Music</h1>
<p class="tagline">Two Souls. One Sound.</p>
<p class="byline">John Stalker &amp; Milena Orchid</p>
<nav class="links" aria-label="Official platforms">
<a href="https://www.youtube.com/channel/UCInamzHFs6RAjS1SJ88YGRA" target="_blank" rel="noopener noreferrer">YouTube</a>
<a href="https://open.spotify.com/artist/3CnxovPBxA8yipfRwlPmLt" target="_blank" rel="noopener noreferrer">Spotify</a>
<a href="https://www.facebook.com/mjmusic.project" target="_blank" rel="noopener noreferrer">Facebook</a>
<a href="https://x.com/MJMusicproject" target="_blank" rel="noopener noreferrer">X</a>
<a href="https://music.apple.com/us/artist/mj-music/293278733" target="_blank" rel="noopener noreferrer">Apple Music</a>
</nav>
</header>

<?php $profile = function_exists('mj_artist_profile') ? mj_artist_profile() : []; $aboutText = trim((string)($profile['about_text'] ?? '')); $aboutParas = $aboutText !== '' ? preg_split("/\n\s*\n/", $aboutText) : []; ?>
<section class="about" id="about">
  <div class="section-label">About us</div>
  <h2>Two creative minds.<br>One musical journey.</h2>
  <p class="about-lead"><?= e(trim((string)($profile['bio'] ?? 'M&J Music is an independent music project created by John Stalker and Milena Orchid — partners in life and creative collaborators, united by their love of music.'))) ?></p>
  <div class="about-grid" style="grid-template-columns:1fr">
    <div class="about-card">
      <div class="about-accent"></div>
      <?php if ($aboutParas): ?>
        <?php foreach ($aboutParas as $i => $para): $para = trim((string)$para); if ($para === '') continue; $last = ($i === count($aboutParas)-1); ?>
          <p style="<?= $last ? 'color:#ece7e8;font-weight:500;margin-top:6px' : '' ?>"><?= nl2br(e($para), false) ?></p>
        <?php endforeach; ?>
      <?php else: ?>
      <p>We explore sounds and stories without boundaries, moving freely across genres and following inspiration wherever it leads.</p>
      <p>We create what we love and share it with the world.</p>
      <p>Artificial intelligence is part of our creative process, helping us transform ideas into music. The inspiration, imagination, emotions and stories behind our songs are human.</p>
      <p style="color:#ece7e8;font-weight:500;margin-top:6px">Two souls. One sound.</p>
      <?php endif; ?>
    </div>
  </div>
  <div class="artists" style="margin-top:28px">
    <div class="artist">
      <div class="artist-mark">JS</div>
      <div><strong>John Stalker</strong><span>Artist &amp; creative partner</span></div>
    </div>
    <div class="artist">
      <div class="artist-mark">MO</div>
      <div><strong>Milena Orchid</strong><span>Artist &amp; lyricist</span></div>
    </div>
  </div>
</section>

<?php if ($upcomingVideos): ?>
<section id="coming-soon">
<div class="section-label">Coming soon</div><h2>Coming soon.</h2>
<p class="platform-note">New M&amp;J Music videos are on the way. Premieres and upcoming releases will appear here automatically.</p>
<div class="release-grid">
<?php foreach ($upcomingVideos as $video): ?>
<a class="release upcoming" href="/song/<?= e(rawurlencode(mj_song_slug($video['title']))) ?>">
<?php $tset = mj_thumbnail_set((string)$video['id'], (string)$video['thumbnail']); ?>
<img src="<?= e($tset['src']) ?>" alt="" loading="lazy" decoding="async">
<h3><?= e(function_exists('mj_song_title') ? mj_song_title((string)$video['title']) : (string)$video['title']) ?></h3>
<p><?php
  $when = !empty($video['scheduled_start']) ? (int)$video['scheduled_start'] : ($video['published'] !== '' ? strtotime($video['published']) : false);
  echo '<span class="badge-soon">Coming soon</span>';
  if ($when) echo ' · ' . e(date('M j, Y', $when));
?></p>
</a>
<?php endforeach; ?>
</div>
</section>
<?php endif; ?>

<section id="music">
<div class="section-label">Fresh from YouTube</div><h2>Latest releases</h2>
<p class="platform-note">The five newest public songs from the official M&amp;J Music YouTube channel. Updated automatically.</p>
<?php if ($releasedVideos): ?>
<div class="release-grid">
<?php foreach ($releasedVideos as $video): ?>
<a class="release" href="/song/<?= e(rawurlencode(mj_song_slug($video['title']))) ?>">
<?php $tset = mj_thumbnail_set((string)$video['id'], (string)$video['thumbnail']); ?>
<img src="<?= e($tset['src']) ?>" alt="" loading="lazy" decoding="async">
<h3><?= e(function_exists('mj_song_title') ? mj_song_title((string)$video['title']) : (string)$video['title']) ?></h3>
<p><?php $ts = $video['published'] !== '' ? strtotime($video['published']) : false; echo $ts ? e(date('M j, Y', $ts)) : 'Official video'; ?><?php $yv = isset($video['view_count']) && $video['view_count'] !== null && $video['view_count'] !== '' ? (int)$video['view_count'] : null; $yl = isset($video['like_count']) && $video['like_count'] !== null && $video['like_count'] !== '' ? (int)$video['like_count'] : null; if ($yv !== null || $yl !== null): ?> · <span style="color:#c9bfc0"><?php if ($yv !== null): ?>▶ <?= number_format($yv) ?><?php endif; ?><?php if ($yv !== null && $yl !== null): ?> · <?php endif; ?><?php if ($yl !== null): ?>❤ <?= number_format($yl) ?><?php endif; ?></span><?php endif; ?></p>
</a>
<?php endforeach; ?>
</div>
<?php else: ?>
<p class="platform-note">The latest uploads could not be loaded right now. Please visit the official YouTube channel for the newest videos.</p>
<?php endif; ?>
<p class="video-note"><a href="/releases.php">See all releases →</a> &nbsp;·&nbsp; <a href="<?= e($channelUrl) ?>" target="_blank" rel="noopener noreferrer">YouTube channel ↗</a></p>
</section>

<?php if (!empty($topPlayed) || !empty($topDownloaded)): ?>
<section id="stats">
<div class="section-label">Fan favorites</div><h2>Most loved on M&amp;J Music</h2>
<p class="platform-note">Top songs by listens and free MP3 downloads.</p>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:24px;margin-top:10px">
  <?php if (!empty($topPlayed)): ?>
  <div>
    <h3 style="margin:0 0 12px;font-size:1rem;letter-spacing:.08em;text-transform:uppercase;color:#e8d7d9">Most played</h3>
    <div style="display:flex;flex-direction:column;gap:10px">
      <?php $n=1; foreach ($topPlayed as $tp): $video=$tp['video']; $plays=(int)$tp['plays']; $thumb=(string)($video['thumbnail'] ?? ''); $vtitle=(string)($video['title'] ?? 'Song'); ?>
      <a href="/song/<?= e(rawurlencode(mj_song_slug($vtitle))) ?>" style="display:flex;gap:12px;align-items:center;text-decoration:none;color:inherit;border-bottom:1px solid #232326;padding-bottom:10px">
        <span style="min-width:18px;color:#c4aeb0;font-size:.82rem"><?= $n++ ?>.</span>
        <?php if ($thumb): $tset = mj_thumbnail_set((string)($video['id'] ?? ''), $thumb); ?><img src="<?= e($tset['src']) ?>" alt="" loading="lazy" decoding="async" style="width:96px;height:54px;object-fit:cover;border-radius:8px;border:1px solid #333;flex:0 0 auto"><?php endif; ?>
        <span style="flex:1;min-width:0">
          <span style="display:block;font-size:.98rem;line-height:1.35;color:#f0eded;overflow-wrap:anywhere"><?= e(function_exists('mj_song_title') ? mj_song_title($vtitle) : $vtitle) ?></span>
          <span style="display:block;font-size:.76rem;color:#a8a2a4;margin-top:3px">Plays: <?= $plays ?></span>
        </span>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php if (!empty($topDownloaded)): ?>
  <div>
    <h3 style="margin:0 0 12px;font-size:1rem;letter-spacing:.08em;text-transform:uppercase;color:#e8d7d9">Most downloaded MP3</h3>
    <div style="display:flex;flex-direction:column;gap:10px">
      <?php $n=1; foreach ($topDownloaded as $tp): $video=$tp['video']; $dls=(int)$tp['downloads']; $thumb=(string)($video['thumbnail'] ?? ''); $vtitle=(string)($video['title'] ?? 'Song'); ?>
      <a href="/song/<?= e(rawurlencode(mj_song_slug($vtitle))) ?>" style="display:flex;gap:12px;align-items:center;text-decoration:none;color:inherit;border-bottom:1px solid #232326;padding-bottom:10px">
        <span style="min-width:18px;color:#c4aeb0;font-size:.82rem"><?= $n++ ?>.</span>
        <?php if ($thumb): $tset = mj_thumbnail_set((string)($video['id'] ?? ''), $thumb); ?><img src="<?= e($tset['src']) ?>" alt="" loading="lazy" decoding="async" style="width:96px;height:54px;object-fit:cover;border-radius:8px;border:1px solid #333;flex:0 0 auto"><?php endif; ?>
        <span style="flex:1;min-width:0">
          <span style="display:block;font-size:.98rem;line-height:1.35;color:#f0eded;overflow-wrap:anywhere"><?= e(function_exists('mj_song_title') ? mj_song_title($vtitle) : $vtitle) ?></span>
          <span style="display:block;font-size:.76rem;color:#a8a2a4;margin-top:3px">Downloads: <?= $dls ?></span>
        </span>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
</section>
<?php endif; ?>

<?php if (!empty($playlists)): ?>
<section id="playlists">
<div class="section-label">YouTube playlists</div><h2>Playlists</h2>
<p class="platform-note">Browse M&amp;J Music by mood and style.</p>
<div class="release-grid">
<?php foreach ($playlists as $pl): if (!is_array($pl)) continue; $pt = (string)($pl['title'] ?? 'Playlist'); $pu = (string)($pl['url'] ?? '#'); $pth = (string)($pl['thumbnail'] ?? ''); $pfv = (string)($pl['first_video'] ?? ''); $ptSet = $pfv !== '' ? mj_thumbnail_set($pfv, $pth) : ['src'=>$pth]; ?>
<a class="release" href="<?= e($pu) ?>" target="_blank" rel="noopener noreferrer">
<?php if (!empty($ptSet['src'])): ?><img src="<?= e($ptSet['src']) ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
<h3><?= e($pt) ?></h3>
<p>YouTube playlist</p>
</a>
<?php endforeach; ?>
</div>
</section>
<?php endif; ?>

<section id="links"><div class="section-label">Listen &amp; follow</div><h2>Find our music.</h2>
<p class="platform-note">Follow M&amp;J Music and discover our releases on the official platforms.</p>
<nav class="links" aria-label="Official music links">
<a href="https://www.youtube.com/channel/UCInamzHFs6RAjS1SJ88YGRA" target="_blank" rel="noopener noreferrer">YouTube</a>
<a href="https://open.spotify.com/artist/3CnxovPBxA8yipfRwlPmLt" target="_blank" rel="noopener noreferrer">Spotify</a>
<a href="https://www.facebook.com/mjmusic.project" target="_blank" rel="noopener noreferrer">Facebook</a>
<a href="https://x.com/MJMusicproject" target="_blank" rel="noopener noreferrer">X</a>
<a href="https://music.apple.com/us/artist/mj-music/293278733" target="_blank" rel="noopener noreferrer">Apple Music</a>
</nav></section>
<footer><p>M&amp;J MUSIC · TWO SOULS. ONE SOUND.</p><p>© 2026 M&amp;J Music. All rights reserved.</p><p><a href="/releases.php">Releases</a> · <a href="/downloads.php">Downloads</a> · <a href="/privacy.php">Privacy</a></p></footer>
</main>
</body></html>
