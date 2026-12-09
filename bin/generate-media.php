<?php
/**
 * Generate self-hosted thumbnails (WebP) and Open Graph images (JPEG) for every
 * song that has a YouTube thumbnail.
 *
 * Usage: php /home/mjmusic/bin/generate-media.php [--force]
 *
 * Output:
 *   public_html/thumbs/<video-id>-480.webp   (16:9)
 *   public_html/thumbs/<video-id>-960.webp   (16:9)
 *   public_html/og/<video-id>.webp           (1280x720, 16:9)
 *
 * Source images are cached in data/media-src/ so re-runs do not re-download.
 * Requires PHP GD with WebP + FreeType support.
 */
declare(strict_types=1);

require_once '/home/mjmusic/lib/track.php';

if (!extension_loaded('gd')) { fwrite(STDERR, "GD extension is required.\n"); exit(1); }

$force   = in_array('--force', $argv, true);
$root    = '/home/mjmusic/public_html';
$thumbDir = $root . '/thumbs';
$ogDir    = $root . '/og';
$srcDir   = '/home/mjmusic/data/media-src';
foreach ([$thumbDir, $ogDir, $srcDir] as $d) {
    if (!is_dir($d)) @mkdir($d, 0755, true);
}

$fontBold = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
$fontReg  = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';

/** Load an image (jpg/png/webp) into a truecolor GD resource. */
function mj_img_load(string $file) {
    $info = @getimagesize($file);
    if (!$info) return null;
    switch ($info[2] ?? 0) {
        case IMAGETYPE_JPEG: return @imagecreatefromjpeg($file) ?: null;
        case IMAGETYPE_PNG:  return @imagecreatefrompng($file) ?: null;
        case IMAGETYPE_WEBP: return @imagecreatefromwebp($file) ?: null;
    }
    return null;
}

/** Center-crop an image to exactly $w x $h. */
function mj_img_cover($src, int $w, int $h) {
    $sw = imagesx($src); $sh = imagesy($src);
    $srcRatio = $sw / max(1, $sh);
    $dstRatio = $w / max(1, $h);
    if ($srcRatio > $dstRatio) {
        $cropH = $sh;
        $cropW = (int)round($sh * $dstRatio);
        $cropX = (int)(($sw - $cropW) / 2);
        $cropY = 0;
    } else {
        $cropW = $sw;
        $cropH = (int)round($sw / $dstRatio);
        $cropX = 0;
        $cropY = (int)(($sh - $cropH) / 2);
    }
    $dst = imagecreatetruecolor($w, $h);
    imagecopyresampled($dst, $src, 0, 0, $cropX, $cropY, $w, $h, $cropW, $cropH);
    return $dst;
}

/** Wrap text into lines that fit $maxWidth at the given font size. */
function mj_wrap_text(string $text, $font, int $size, int $maxWidth): array {
    $words = preg_split('/\s+/', trim($text)) ?: [];
    $lines = []; $line = '';
    foreach ($words as $word) {
        $try = $line === '' ? $word : $line . ' ' . $word;
        $box = imagettfbbox($size, 0, $font, $try);
        $w = abs($box[2] - $box[0]);
        if ($w > $maxWidth && $line !== '') {
            $lines[] = $line;
            $line = $word;
        } else {
            $line = $try;
        }
    }
    if ($line !== '') $lines[] = $line;
    return $lines;
}

$songs = mj_songs(true);
$total = 0; $ok = 0; $skip = 0;

foreach ($songs as $s) {
    $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($s['id'] ?? ''));
    $title = trim((string)($s['title'] ?? ''));
    if ($id === '' || $title === '') { continue; }
    if (preg_match('/#shorts?\b/iu', $title)) { continue; }
    $total++;

    $thumb480 = $thumbDir . '/' . $id . '-480.webp';
    $thumb960 = $thumbDir . '/' . $id . '-960.webp';
    $ogFile   = $ogDir . '/' . $id . '.webp';

    if (!$force && is_file($thumb480) && is_file($thumb960) && is_file($ogFile)) { $skip++; continue; }

    // Cache the remote source image.
    $srcFile = null;
    foreach (glob($srcDir . '/' . $id . '.*') ?: [] as $f) { $srcFile = $f; break; }
    if ($srcFile === null) {
        $remote = (string)($s['thumbnail'] ?? '');
        $candidates = [];
        if ($remote !== '') {
            $candidates[] = $remote;
            $candidates[] = preg_replace('~/hqdefault\.jpg$~', '/maxresdefault.jpg', $remote) ?? '';
            $candidates[] = 'https://i.ytimg.com/vi/' . rawurlencode($id) . '/maxresdefault.jpg';
            $candidates[] = 'https://i.ytimg.com/vi/' . rawurlencode($id) . '/hqdefault.jpg';
        } else {
            $candidates[] = 'https://i.ytimg.com/vi/' . rawurlencode($id) . '/maxresdefault.jpg';
            $candidates[] = 'https://i.ytimg.com/vi/' . rawurlencode($id) . '/hqdefault.jpg';
        }
        $candidates = array_values(array_filter(array_unique($candidates)));
        foreach ($candidates as $url) {
            $bin = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 12, 'user_agent' => 'mjmusic-media/1.0']]));
            if (is_string($bin) && strlen($bin) > 5000) {
                $tmp = $srcDir . '/' . $id . '.img';
                if (@file_put_contents($tmp, $bin) !== false) {
                    $info = @getimagesize($tmp);
                    if ($info) {
                        $ext = image_type_to_extension($info[2], false) ?: 'jpg';
                        $final = $srcDir . '/' . $id . '.' . $ext;
                        @rename($tmp, $final);
                        $srcFile = $final;
                        break;
                    }
                    @unlink($tmp);
                }
            }
        }
    }

    if ($srcFile === null || !is_file($srcFile)) {
        fwrite(STDERR, "skip (no image): $id\n");
        continue;
    }

    $src = mj_img_load($srcFile);
    if (!$src) { fwrite(STDERR, "skip (decode): $id\n"); continue; }
    $srcW = imagesx($src); $srcH = imagesy($src);

    // Thumbnails (16:9 like original YouTube cards)
    foreach ([480 => $thumb480, 960 => $thumb960] as $w => $out) {
        $img = mj_img_cover($src, $w, (int)round($w * 9 / 16));
        @imagewebp($img, $out, 82);
        imagedestroy($img);
    }

    // Open Graph 16:9
    $og = imagecreatetruecolor(1280, 720);
    $cover = mj_img_cover($src, 1280, 720);
    imagecopy($og, $cover, 0, 0, 0, 0, 1280, 720);
    imagedestroy($cover);

    // Dark gradient at the bottom for legible text.
    for ($y = 340; $y < 720; $y++) {
        $a = (int)round(115 * (($y - 340) / 380));
        $c = imagecolorallocatealpha($og, 6, 5, 7, 127 - $a);
        imagefilledrectangle($og, 0, $y, 1280, $y, $c);
    }
    // Brand line
    $white = imagecolorallocate($og, 244, 242, 242);
    $soft  = imagecolorallocate($og, 226, 180, 186);
    $red   = imagecolorallocate($og, 213, 30, 43);
    imagefilledrectangle($og, 60, 60, 66, 104, $red);
    imagettftext($og, 15, 0, 82, 88, $soft, $fontBold, 'M&J MUSIC');
    imagettftext($og, 11, 0, 82, 110, $white, $fontReg, 'TWO SOULS. ONE SOUND.');

    // Title (up to 3 lines)
    $cleanTitle = function_exists('mj_song_title') ? mj_song_title($title) : $title;
    $size = 44;
    $lines = mj_wrap_text($cleanTitle, $fontBold, $size, 1140);
    if (count($lines) > 3) {
        $lines = array_slice($lines, 0, 3);
        $lines[2] = rtrim($lines[2], ". ") . '…';
    }
    $y = 720 - 70 - (count($lines) - 1) * 56;
    foreach ($lines as $line) {
        imagettftext($og, $size, 0, 62, $y, $white, $fontBold, $line);
        $y += 56;
    }

    @imagewebp($og, $ogFile, 84);
    imagedestroy($og);
    imagedestroy($src);
    $ok++;
    echo "ok: $id\n";
}

echo "done: $ok generated, $skip up-to-date, $total total\n";
