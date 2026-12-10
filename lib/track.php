<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

// Send the baseline security headers (incl. CSP report-only) on every request.
// Function declarations below are hoisted, so this is safe.
if (PHP_SAPI !== 'cli' && !defined('MJ_NO_HEADERS')) {
    mj_send_security_headers();
}

/* -------------------------------------------------------------------------
 * Security / privacy helpers
 * ---------------------------------------------------------------------- */

function mj_csp_nonce(): string {
    static $nonce = null;
    if ($nonce === null) $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    return $nonce;
}

function mj_ip_in_cidr(string $ip, string $cidr): bool {
    if (strpos($cidr, '/') === false) return $ip === $cidr;
    [$subnet, $bits] = explode('/', $cidr, 2);
    $bits = (int)$bits;
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton($subnet);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) return false;
    $bytes = intdiv($bits, 8);
    $rem = $bits % 8;
    if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) return false;
    if ($rem === 0) return true;
    $mask = chr((0xFF << (8 - $rem)) & 0xFF);
    return (ord($ipBin[$bytes]) & ord($mask)) === (ord($netBin[$bytes]) & ord($mask));
}

function mj_ip_in_cidrs(string $ip, array $cidrs): bool {
    foreach ($cidrs as $cidr) {
        if (mj_ip_in_cidr($ip, $cidr)) return true;
    }
    return false;
}

function mj_cloudflare_ranges(): array {
    static $ranges = null;
    if ($ranges !== null) return $ranges;

    $fallback = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];
    $cache = '/home/mjmusic/data/cf-ranges.txt';
    $ttl = 7 * 86400;
    if (is_file($cache) && (time() - (int)@filemtime($cache)) < $ttl) {
        $lines = @file($cache, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        if ($lines) { $ranges = $lines; return $ranges; }
    }
    $ctx = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
    $v4 = @file_get_contents('https://www.cloudflare.com/ips-v4', false, $ctx);
    $v6 = @file_get_contents('https://www.cloudflare.com/ips-v6', false, $ctx);
    $fresh = [];
    foreach ([$v4, $v6] as $chunk) {
        if (!is_string($chunk) || $chunk === '') continue;
        foreach (preg_split('/\s+/', trim($chunk)) as $line) {
            if ($line !== '' && strpos($line, '/') !== false) $fresh[] = $line;
        }
    }
    if ($fresh) {
        @file_put_contents($cache, implode("\n", $fresh) . "\n", LOCK_EX);
        $ranges = $fresh;
        return $ranges;
    }
    $ranges = $fallback;
    return $ranges;
}

function mj_is_cloudflare_ip(string $ip): bool {
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) return false;
    return mj_ip_in_cidrs($ip, mj_cloudflare_ranges());
}

function mj_is_private_ip(string $ip): bool {
    $ip = trim($ip);
    if ($ip === '') return true;
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return true;
    // CGNAT / Tailscale (100.64.0.0/10) and IPv6 ULA/link-local
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && mj_ip_in_cidr($ip, '100.64.0.0/10')) return true;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && (mj_ip_in_cidr($ip, 'fc00::/7') || mj_ip_in_cidr($ip, 'fe80::/10'))) return true;
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
}

function mj_is_trusted_admin_network(): bool {
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remote === '') return true; // CLI / local maintenance
    return mj_is_cloudflare_ip($remote) || mj_is_private_ip($remote);
}

function mj_is_bot(string $ua): bool {
    $ua = strtolower(trim($ua));
    if ($ua === '') return false;
    return (bool)preg_match('/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|headlesschrome|lighthouse|pingdom|uptime|monitor|curl\/|wget\//i', $ua);
}

function mj_anonymize_ip(string $ip): string {
    $ip = trim($ip);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $p = explode('.', $ip);
        if (count($p) === 4) { $p[3] = '0'; return implode('.', $p); }
        return $ip;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = @inet_pton($ip);
        if ($bin !== false) {
            $masked = substr($bin, 0, 6) . str_repeat("\0", 10); // /48
            $out = @inet_ntop($masked);
            if (is_string($out) && $out !== '') return $out;
        }
    }
    return $ip;
}

function mj_country_from_cf(): ?string {
    $c = strtoupper(trim((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
    if (preg_match('/^[A-Z]{2}$/', $c) && $c !== 'XX') return $c;
    // Fallback: Cloudflare trace (local fast) only when not on web request context? skip.
    return null;
}

function mj_geo_country_for_ip(string $ip): ?string {
    $ip = trim($ip);
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) return null;
    if (mj_is_private_ip($ip)) return null;

    // 1) local MaxMind mmdb if present
    $mmdbPaths = [
        '/usr/share/GeoIP/GeoLite2-Country.mmdb',
        '/usr/share/GeoIP/Country.mmdb',
        '/var/lib/GeoIP/GeoLite2-Country.mmdb',
        '/usr/local/share/GeoIP/GeoLite2-Country.mmdb',
    ];
    foreach ($mmdbPaths as $mmdb) {
        if (!is_file($mmdb)) continue;
        // geoiplookup (geoip-bin) - IPv4 only
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && is_executable('/usr/bin/geoiplookup')) {
            $out = @shell_exec('/usr/bin/geoiplookup ' . escapeshellarg($ip) . ' 2>/dev/null');
            if (is_string($out) && preg_match('/:\s*([A-Z]{2}),/', $out, $m)) return $m[1];
        }
        // mmdblookup
        if (is_executable('/usr/bin/mmdblookup')) {
            $out = @shell_exec('/usr/bin/mmdblookup -f ' . escapeshellarg($mmdb) . ' -i ' . escapeshellarg($ip) . ' country iso_code 2>/dev/null');
            if (is_string($out) && preg_match('/"([A-Z]{2})"/', $out, $m)) return $m[1];
        }
    }

    // 2) Optional local geoip PHP extension
    if (function_exists('geoip_country_code_by_name')) {
        $cc = @geoip_country_code_by_name($ip);
        if (is_string($cc) && preg_match('/^[A-Z]{2}$/', strtoupper($cc))) return strtoupper($cc);
    }

    return null;
}

/** Normalise a geo header value (Cloudflare managed transforms may URL-encode). */
function mj_geo_header(string $key, int $max = 120): ?string {
    $v = trim((string)($_SERVER[$key] ?? ''));
    if ($v === '') return null;
    if (strpos($v, '%') !== false) {
        $decoded = rawurldecode($v);
        if ($decoded !== '') $v = $decoded;
    }
    // Strip control chars and clamp length.
    $v = preg_replace('/[\x00-\x1F\x7F]/u', '', $v) ?? $v;
    $v = trim($v);
    return $v === '' ? null : (function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max));
}

/**
 * Country / city / region for an IP.
 *
 * Primary source is Cloudflare's visitor-location headers (no external call,
 * no raw IP leaves the server). Country may additionally fall back to a local
 * GeoIP database when one is installed. City/region require the Cloudflare
 * "Add visitor location headers" managed transform.
 *
 * @return array{country:?string,city:?string,region:?string}
 */
function mj_geo_location(string $ip = ''): array {
    $country = mj_country_from_cf();
    $city = mj_geo_header('HTTP_CF_IPCITY');
    $region = mj_geo_header('HTTP_CF_IPREGION') ?? mj_geo_header('HTTP_CF_REGION');
    if ($country === null && $ip !== '') {
        $country = mj_geo_country_for_ip($ip);
    }
    return ['country' => $country, 'city' => $city, 'region' => $region];
}

/** Read a key/value site setting (cached per request). */
function mj_setting(string $key, string $default = ''): string {
    static $cache = [];
    if (array_key_exists($key, $cache)) return $cache[$key];
    $pdo = mj_db();
    if ($pdo) {
        try {
            $st = $pdo->prepare("SELECT `value` FROM settings WHERE `key` = ?");
            $st->execute([$key]);
            $v = $st->fetchColumn();
            if ($v !== false && $v !== null) return $cache[$key] = (string)$v;
        } catch (Throwable $e) { /* settings table may not exist yet */ }
    }
    return $cache[$key] = $default;
}

function mj_setting_set(string $key, string $value): void {
    $pdo = mj_db();
    if (!$pdo) return;
    try {
        $st = $pdo->prepare("INSERT INTO settings(`key`,`value`) VALUES(?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)");
        $st->execute([$key, $value]);
    } catch (Throwable $e) { /* ignore */ }
}


function mj_send_security_headers(): void {
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    $nonce = mj_csp_nonce();
    $scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $isAdmin = strpos($scriptName, 'badmin.php') !== false;
    $scriptSrc = $isAdmin ? "'self' 'unsafe-inline'" : "'self' 'nonce-" . $nonce . "'";

    // Baseline headers (also set globally by Apache on production; kept here so
    // the app is safe on any host, including the PHP built-in server).
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header('Cross-Origin-Opener-Policy: same-origin');

    $csp = "default-src 'self'; "
         . "script-src " . $scriptSrc . "; "
         . "style-src 'self' 'unsafe-inline'; "
         . "img-src 'self' https://i.ytimg.com data:; "
         . "media-src 'self'; "
         . "font-src 'self'; "
         . "connect-src 'self'; "
         . "frame-ancestors 'self'; "
         . "base-uri 'self'; "
         . "form-action 'self'; "
         . "object-src 'none'; "
         . "upgrade-insecure-requests";
    // Report-Only first: safe rollout, no broken pages. Switch to enforcement
    // after a few days without violations.
    header('Content-Security-Policy-Report-Only: ' . $csp);
}

function mj_thumbnail_url(string $id, string $remote = '', int $width = 480): string {
    $clean = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
    if ($clean !== '') {
        foreach ([$width, 960, 480] as $w) {
            $file = '/home/mjmusic/public_html/thumbs/' . $clean . '-' . $w . '.webp';
            if (is_file($file)) return '/thumbs/' . $clean . '-' . $w . '.webp';
        }
    }
    return $remote;
}

function mj_og_image_url(string $id, string $fallback = 'https://mjmusic.top/og-image.jpg'): string {
    $clean = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
    if ($clean !== '') {
        $file = '/home/mjmusic/public_html/og/' . $clean . '.webp';
        if (is_file($file)) return '/og/' . $clean . '.webp';
    }
    return $fallback;
}

/** Hero image metadata (configurable from admin). */
function mj_hero_image(): array {
    $w = (int)mj_setting('hero_w', '1254');
    $h = (int)mj_setting('hero_h', '1044');
    $w900 = (int)mj_setting('hero_w900', '900');
    $h900 = (int)mj_setting('hero_h900', '749');
    $alt = mj_setting('hero_alt', 'John Stalker and Milena Orchid — M&J Music');
    $v = mj_setting('hero_updated', '');
    $q = $v !== '' ? '?v=' . rawurlencode(substr($v, 0, 32)) : '';
    $jpg = '/mj-official-photo.jpg' . $q;
    $jpg900 = '/mj-official-photo-900.jpg' . $q;
    $webp = '/mj-official-photo.webp' . $q;
    $webp900 = '/mj-official-photo-900.webp' . $q;
    // Fallback sanity
    if ($w <= 0 || $h <= 0) { $w = 1254; $h = 1044; }
    if ($w900 <= 0 || $h900 <= 0) { $w900 = 900; $h900 = 749; }
    return [
        'src' => $jpg,
        'srcset_jpg' => $jpg900 . ' ' . $w900 . 'w, ' . $jpg . ' ' . $w . 'w',
        'srcset_webp' => $webp900 . ' ' . $w900 . 'w, ' . $webp . ' ' . $w . 'w',
        'width' => $w,
        'height' => $h,
        'alt' => $alt,
    ];
}

function mj_artist_profile(): array {
    static $p = null;
    if ($p !== null) return $p;
    $defaults = [
        'name' => 'M&J Music',
        'tagline' => mj_setting('site_tagline', 'Two Souls. One Sound.'),
        'bio' => 'Independent music project by John Stalker and Milena Orchid.',
        'about_text' => "We explore sounds and stories without boundaries, moving freely across genres and following inspiration wherever it leads.\n\nWe create what we love and share it with the world.\n\nArtificial intelligence is part of our creative process, helping us transform ideas into music. The inspiration, imagination, emotions and stories behind our songs are human.\n\nTwo souls. One sound.",
        'email' => mj_setting('contact_email',''),
        'website' => 'https://mjmusic.top/',
        'youtube_url' => 'https://www.youtube.com/channel/UCInamzHFs6RAjS1SJ88YGRA',
        'spotify_url' => 'https://open.spotify.com/artist/3CnxovPBxA8yipfRwlPmLt',
        'apple_url' => 'https://music.apple.com/us/artist/mj-music/293278733',
        'facebook_url' => 'https://www.facebook.com/mjmusic.project',
        'x_url' => 'https://x.com/MJMusicproject',
    ];
    $pdo = mj_db();
    if ($pdo) {
        try {
            $row = $pdo->query("SELECT * FROM artist_profile WHERE id=1")->fetch();
            if (is_array($row)) $defaults = array_merge($defaults, $row);
        } catch (Throwable $e) {}
    }
    $p = $defaults;
    return $p;
}

/**
 * Returns ['src' => string, 'srcset' => string] for a song thumbnail.
 * Prefers self-hosted WebP sizes generated by bin/generate-media.php and
 * falls back to the remote YouTube image when they are not available.
 */
function mj_thumbnail_set(string $id, string $remote = ''): array {
    $clean = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
    $widths = [];
    if ($clean !== '') {
        foreach ([480, 960] as $w) {
            $file = '/home/mjmusic/public_html/thumbs/' . $clean . '-' . $w . '.webp';
            if (is_file($file)) $widths[$w] = '/thumbs/' . $clean . '-' . $w . '.webp';
        }
    }
    if (!$widths) return ['src' => $remote, 'srcset' => ''];
    ksort($widths);
    $src = reset($widths);
    $parts = [];
    foreach ($widths as $w => $url) $parts[] = $url . ' ' . $w . 'w';
    return ['src' => $src, 'srcset' => implode(', ', $parts)];
}

/** MusicRecording duration in seconds, cached in data/mp3-durations.json. */
function mj_mp3_duration(string $id): ?int {
    static $all = null;
    $cache = '/home/mjmusic/data/mp3-durations.json';
    if ($all === null) {
        $all = is_file($cache) ? (json_decode((string)@file_get_contents($cache), true) ?: []) : [];
        if (!is_array($all)) $all = [];
    }
    $clean = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
    if ($clean === '') return null;
    if (isset($all[$clean]) && (int)$all[$clean] > 0) return (int)$all[$clean];

    $song = mj_song_by_id($clean);
    $file = $song ? (string)($song['mp3_file'] ?? '') : '';
    if ($file === '') return null;
    $path = '/home/mjmusic/public_html/downloads/' . basename($file);
    if (!is_file($path)) return null;
    $out = @shell_exec('ffprobe -v error -show_entries format=duration -of default=nk=1:nw=1 ' . escapeshellarg($path) . ' 2>/dev/null');
    $sec = is_string($out) ? (int)round((float)trim($out)) : 0;
    if ($sec <= 0) return null;
    $all[$clean] = $sec;
    @file_put_contents($cache, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    return $sec;
}

/** ISO-8601 duration from seconds, e.g. 215 => PT3M35S */
function mj_iso_duration(int $seconds): string {
    if ($seconds <= 0) return 'PT0S';
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    $out = 'PT';
    if ($h > 0) $out .= $h . 'H';
    if ($m > 0) $out .= $m . 'M';
    if ($s > 0 || ($h === 0 && $m === 0)) $out .= $s . 'S';
    return $out;
}

function mj_track(string $page): void {
    mj_maybe_prune();
    $pdo = mj_db();
    if (mj_setting('analytics_enabled', '1') !== '1') return;
    $today = gmdate('Y-m-d');
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (mj_is_bot($ua)) return;
    $ip = mj_anonymize_ip(mj_client_ip());
    $visitorHash = substr(hash('sha256', $ip . '|' . $ua . '|' . $today), 0, 16);

    if ($pdo) {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO page_views_daily(day,page,views,unique_visitors) VALUES(?,?,1,0)
                ON DUPLICATE KEY UPDATE views = views + 1");
            $stmt->execute([$today, $page]);

            $uaShort = substr($ua, 0, 120);
            $ref = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
            $refDomain = '';
            if ($ref !== '') {
                $host = parse_url($ref, PHP_URL_HOST);
                $refDomain = is_string($host) ? strtolower($host) : '';
                if ($refDomain === 'mjmusic.top' || $refDomain === 'www.mjmusic.top') $refDomain = '';
            }
            // Country/city come from Cloudflare's visitor-location headers (no
            // third-party call, no raw IP sent anywhere). City/region need the
            // CF "Add visitor location headers" managed transform.
            $geo = mj_geo_location();
            $country = $geo['country'];
            $city = $geo['city'];
            $ipVal = $ip ?: '0.0.0.0';
            $stmt = $pdo->prepare("INSERT INTO ip_stats(day,ip,page,views,last_seen,user_agent,referrer,country,city) VALUES(?,?,?,?,NOW(),?,?,?,?)
                ON DUPLICATE KEY UPDATE views = views + 1, last_seen = NOW(), user_agent = VALUES(user_agent), referrer = IF(VALUES(referrer) <> '', VALUES(referrer), referrer), country = COALESCE(VALUES(country), country), city = COALESCE(VALUES(city), city)");
            $stmt->execute([$today, $ipVal, $page, 1, $uaShort, $refDomain !== '' ? substr($refDomain,0,500) : null, $country, $city]);

            if ($refDomain !== '') {
                $stmt = $pdo->prepare("INSERT INTO referrer_daily(day,referrer_domain,views) VALUES(?,?,1)
                    ON DUPLICATE KEY UPDATE views = views + 1");
                $stmt->execute([$today, substr($refDomain,0,191)]);
            }

            $stmt = $pdo->prepare("INSERT IGNORE INTO visitor_hashes(day, visitor_hash) VALUES(?,?)");
            $stmt->execute([$today, $visitorHash]);
            if ($stmt->rowCount() > 0) {
                $stmt = $pdo->prepare("UPDATE page_views_daily SET unique_visitors = unique_visitors + 1 WHERE day=? AND page=?");
                $stmt->execute([$today, $page]);
            }
            $pdo->commit();
            return;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // fall back to JSON
        }
    }

    // JSON fallback
    $file = '/home/mjmusic/data/site-stats.json';
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $fp = @fopen($file, 'c+');
    if (!$fp) return;
    @flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $stats = json_decode($raw ?: '{}', true);
    if (!is_array($stats)) $stats = [];
    $stats['total_views'] = (int)($stats['total_views'] ?? 0) + 1;
    if (!isset($stats['pages']) || !is_array($stats['pages'])) $stats['pages'] = [];
    $stats['pages'][$page] = (int)($stats['pages'][$page] ?? 0) + 1;
    if (!isset($stats['daily']) || !is_array($stats['daily'])) $stats['daily'] = [];
    if (!isset($stats['daily'][$today]) || !is_array($stats['daily'][$today])) $stats['daily'][$today] = ['views'=>0,'unique'=>0,'hashes'=>[],'pages'=>[]];
    $day =& $stats['daily'][$today];
    $day['views'] = (int)($day['views'] ?? 0) + 1;
    if (!isset($day['hashes']) || !is_array($day['hashes'])) $day['hashes'] = [];
    if (!in_array($visitorHash, $day['hashes'], true)) {
        $day['hashes'][] = $visitorHash;
        if (count($day['hashes']) > 2000) $day['hashes'] = array_slice($day['hashes'], -2000);
    }
    $day['unique'] = count($day['hashes']);
    if (!isset($day['pages']) || !is_array($day['pages'])) $day['pages'] = [];
    $day['pages'][$page] = (int)($day['pages'][$page] ?? 0) + 1;
    unset($day);
    ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); fflush($fp);
    @flock($fp, LOCK_UN); fclose($fp);
}

function mj_client_ip(): string {
    $ip = '';
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) $ip = trim((string)$_SERVER['HTTP_CF_CONNECTING_IP']);
    elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) { $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']); $ip = trim($parts[0]); }
    elseif (!empty($_SERVER['REMOTE_ADDR'])) $ip = trim((string)$_SERVER['REMOTE_ADDR']);
    return $ip;
}

function mj_hit_allowed(string $kind, string $item, int $minutes = 30): bool {
    $ip = mj_client_ip();
    if ($ip === '') return true;
    $pdo = mj_db();
    if (!$pdo) return true;
    try {
        // Compare in UTC inside the DB. NOW() uses the session timezone, which
        // can differ from PHP's clock and silently make every hit look recent.
        $stmt = $pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, last_hit, UTC_TIMESTAMP()) AS age FROM hit_guard WHERE kind=? AND item=? AND ip=?");
        $stmt->execute([$kind, $item, $ip]);
        $row = $stmt->fetch();
        if ($row && isset($row['age']) && $row['age'] !== null) {
            $age = (int)$row['age'];
            // Negative age = legacy row written with a local (future) clock;
            // treat it as stale so it gets refreshed instead of blocking.
            if ($age >= 0 && $age < ($minutes * 60)) {
                return false;
            }
        }
        $stmt = $pdo->prepare("INSERT INTO hit_guard(kind,item,ip,last_hit) VALUES(?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_hit=UTC_TIMESTAMP()");
        $stmt->execute([$kind, $item, $ip]);
        return true;
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * Delete detailed analytics rows older than the retention window.
 * Returns the number of deleted rows (best effort).
 */
function mj_prune_old_stats(int $days): int {
    $pdo = mj_db();
    if (!$pdo) return 0;
    $days = max(1, min(3650, $days));
    $cutoff = gmdate('Y-m-d', strtotime('-' . $days . ' days'));
    $n = 0;
    $jobs = [
        ["DELETE FROM ip_stats WHERE day < ?", [$cutoff]],
        ["DELETE FROM visitor_hashes WHERE day < ?", [$cutoff]],
        ["DELETE FROM download_log WHERE day < ?", [$cutoff]],
        ["DELETE FROM play_log WHERE day < ?", [$cutoff]],
        ["DELETE FROM hit_guard WHERE last_hit < UTC_TIMESTAMP() - INTERVAL 1 DAY OR last_hit > UTC_TIMESTAMP() + INTERVAL 1 HOUR", []],
        ["DELETE FROM password_resets WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 7 DAY", []],
    ];
    foreach ($jobs as [$sql, $params]) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $n += $st->rowCount();
        } catch (Throwable $e) { /* table may not exist yet */ }
    }
    return $n;
}

/** Run automatic pruning at most once per day. */
function mj_maybe_prune(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $today = gmdate('Y-m-d');
    if (mj_setting('last_prune_day', '') === $today) return;
    // Claim the slot first so concurrent requests don't all prune at once.
    mj_setting_set('last_prune_day', $today);
    mj_prune_old_stats((int)mj_setting('retention_days', '365'));
}

function mj_download_count(string $videoId): int {
    $pdo = mj_db();
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT downloads FROM download_counts WHERE video_id=?");
            $stmt->execute([$videoId]);
            $row = $stmt->fetch();
            return $row ? (int)$row['downloads'] : 0;
        } catch (Throwable $e) { /* fallback */ }
    }
    $file = '/home/mjmusic/data/download-stats.json';
    $stats = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    return (int)($stats[$videoId] ?? 0);
}

function mj_download_increment(string $videoId): void {
    if (!mj_hit_allowed('download', $videoId, 30)) return;
    $pdo = mj_db();
    $ipRaw = mj_client_ip();
    $geo = mj_geo_location($ipRaw);
    $country = $geo['country']; $city = $geo['city']; $region = $geo['region'];
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120);
    $ref = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
    $refHost = '';
    if ($ref !== '') { $h = parse_url($ref, PHP_URL_HOST); $refHost = is_string($h) ? strtolower($h) : ''; }
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("INSERT INTO download_counts(video_id,downloads) VALUES(?,1)
                ON DUPLICATE KEY UPDATE downloads = downloads + 1");
            $stmt->execute([$videoId]);
            try {
                $log = $pdo->prepare("INSERT INTO download_log (video_id,day,country,city,region,ip_anon,ip,referrer,ip_hash,ua) VALUES (?,?,?,?,?,?,?,?,?,?)");
                $log->execute([
                    $videoId,
                    gmdate('Y-m-d'),
                    $country,
                    $city,
                    $region,
                    mj_anonymize_ip($ipRaw),
                    substr($ipRaw,0,64),
                    $refHost !== '' ? substr($refHost,0,255) : null,
                    $ipRaw !== '' ? hash('sha256', $ipRaw . '|' . gmdate('Y-m-d')) : null,
                    $ua !== '' ? $ua : null,
                ]);
            } catch (Throwable $e) { /* log table may not exist yet */ }
            return;
        } catch (Throwable $e) { /* fallback */ }
    }
    $file = '/home/mjmusic/data/download-stats.json';
    $dir = dirname($file); if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $fp = @fopen($file, 'c+');
    if ($fp) {
        @flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $stats = json_decode($raw ?: '{}', true);
        if (!is_array($stats)) $stats = [];
        $stats[$videoId] = (int)($stats[$videoId] ?? 0) + 1;
        ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); fflush($fp);
        @flock($fp, LOCK_UN); fclose($fp);
    }
}

function mj_all_download_counts(): array {
    $pdo = mj_db();
    $out = [];
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT video_id, downloads FROM download_counts")->fetchAll();
            foreach ($rows as $r) $out[(string)$r['video_id']] = (int)$r['downloads'];
            return $out;
        } catch (Throwable $e) { /* fallback */ }
    }
    $file = '/home/mjmusic/data/download-stats.json';
    $stats = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    foreach ($stats as $k=>$v) $out[(string)$k] = (int)$v;
    return $out;
}

function mj_stats_summary(): array {
    $pdo = mj_db();
    $today = gmdate('Y-m-d');
    $pages = []; $totalViews = 0; $todayViews = 0; $todayUnique = 0; $views7 = 0; $unique7 = 0; $views30 = 0; $unique30 = 0; $todayPages = [];
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT page, SUM(views) v, SUM(unique_visitors) u FROM page_views_daily GROUP BY page")->fetchAll();
            foreach ($rows as $r) { $pages[(string)$r['page']] = (int)$r['v']; $totalViews += (int)$r['v']; }

            $stmt = $pdo->prepare("SELECT page, views, unique_visitors FROM page_views_daily WHERE day=?");
            $stmt->execute([$today]);
            foreach ($stmt->fetchAll() as $r) { $todayViews += (int)$r['views']; $todayUnique += (int)$r['unique_visitors']; $todayPages[(string)$r['page']] = (int)$r['views']; }

            $stmt = $pdo->prepare("SELECT SUM(views) v, SUM(unique_visitors) u FROM page_views_daily WHERE day >= ?");
            $stmt->execute([gmdate('Y-m-d', strtotime('-6 days'))]);
            $r = $stmt->fetch(); $views7 = (int)($r['v'] ?? 0); $unique7 = (int)($r['u'] ?? 0);

            $stmt = $pdo->prepare("SELECT SUM(views) v, SUM(unique_visitors) u FROM page_views_daily WHERE day >= ?");
            $stmt->execute([gmdate('Y-m-d', strtotime('-29 days'))]);
            $r = $stmt->fetch(); $views30 = (int)($r['v'] ?? 0); $unique30 = (int)($r['u'] ?? 0);

            return compact('totalViews','pages','todayViews','todayUnique','views7','unique7','views30','unique30','todayPages') + [
                'total_views'=>$totalViews,'today_views'=>$todayViews,'today_unique'=>$todayUnique,'today_pages'=>$todayPages
            ];
        } catch (Throwable $e) { /* fallback below */ }
    }

    $file = '/home/mjmusic/data/site-stats.json';
    $stats = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    $day = $stats['daily'][$today] ?? ['views'=>0,'unique'=>0,'pages'=>[]];
    for ($i=0; $i<7; $i++) { $d = gmdate('Y-m-d', strtotime("-$i days")); $dd = $stats['daily'][$d] ?? null; if (is_array($dd)) { $views7 += (int)($dd['views'] ?? 0); $unique7 += (int)($dd['unique'] ?? 0); } }
    for ($i=0; $i<30; $i++) { $d = gmdate('Y-m-d', strtotime("-$i days")); $dd = $stats['daily'][$d] ?? null; if (is_array($dd)) { $views30 += (int)($dd['views'] ?? 0); $unique30 += (int)($dd['unique'] ?? 0); } }
    $pages = is_array($stats['pages'] ?? null) ? $stats['pages'] : [];
    return [
        'total_views' => (int)($stats['total_views'] ?? 0),
        'pages' => $pages,
        'today_views' => (int)($day['views'] ?? 0),
        'today_unique' => (int)($day['unique'] ?? 0),
        'views7' => $views7, 'unique7' => $unique7, 'views30' => $views30, 'unique30' => $unique30,
        'today_pages' => is_array($day['pages'] ?? null) ? $day['pages'] : [],
    ];
}

function mj_ip_stats(int $days = 7, int $limit = 200): array {
    $pdo = mj_db();
    if (!$pdo) return [];
    try {
        $since = gmdate('Y-m-d', strtotime('-' . max(0,$days-1) . ' days'));
        $stmt = $pdo->prepare("SELECT day, ip, page, views, last_seen, user_agent
            FROM ip_stats WHERE day >= ? ORDER BY last_seen DESC LIMIT ?");
        $stmt->bindValue(1, $since);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function mj_ip_stats_summary(int $days = 30): array {
    $pdo = mj_db();
    if (!$pdo) return [];
    try {
        $since = gmdate('Y-m-d', strtotime('-' . max(0,$days-1) . ' days'));
        $stmt = $pdo->prepare("SELECT ip, MAX(country) as country, MAX(city) as city, SUM(views) as views, MAX(last_seen) as last_seen, COUNT(DISTINCT day) as days_active, COUNT(DISTINCT page) as pages
            FROM ip_stats WHERE day >= ? GROUP BY ip ORDER BY last_seen DESC LIMIT 200");
        $stmt->execute([$since]);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function mj_play_increment(string $videoId): void {
    if (!mj_hit_allowed('play', $videoId, 30)) return;
    $pdo = mj_db();
    if (!$pdo) return;
    $ipRaw = mj_client_ip();
    $geo = mj_geo_location($ipRaw);
    $country = $geo['country'];
    $city = $geo['city'];
    $region = $geo['region'];
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120);
    $ref = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
    $refHost = '';
    if ($ref !== '') { $h = parse_url($ref, PHP_URL_HOST); $refHost = is_string($h) ? strtolower($h) : ''; }
    try {
        $stmt = $pdo->prepare("INSERT INTO play_counts(video_id,plays) VALUES(?,1)
            ON DUPLICATE KEY UPDATE plays = plays + 1");
        $stmt->execute([$videoId]);
        try {
            $log = $pdo->prepare("INSERT INTO play_log (video_id,day,country,city,region,ip_anon,ip,referrer,ip_hash,ua) VALUES (?,?,?,?,?,?,?,?,?,?)");
            $log->execute([
                $videoId,
                gmdate('Y-m-d'),
                $country,
                $city,
                $region,
                mj_anonymize_ip($ipRaw),
                substr($ipRaw,0,64),
                $refHost !== '' ? substr($refHost,0,255) : null,
                $ipRaw !== '' ? hash('sha256', $ipRaw . '|' . gmdate('Y-m-d')) : null,
                $ua !== '' ? $ua : null,
            ]);
        } catch (Throwable $e) { /* log table may not exist yet */ }
    } catch (Throwable $e) { /* ignore */ }
}

function mj_all_play_counts(): array {
    $pdo = mj_db();
    $out = [];
    if (!$pdo) return $out;
    try {
        $rows = $pdo->query("SELECT video_id, plays FROM play_counts")->fetchAll();
        foreach ($rows as $r) $out[(string)$r['video_id']] = (int)$r['plays'];
    } catch (Throwable $e) { }
    return $out;
}

function mj_referrer_stats(int $days = 30, int $limit = 20): array {
    $pdo = mj_db();
    if (!$pdo) return [];
    try {
        $since = gmdate('Y-m-d', strtotime('-' . max(0,$days-1) . ' days'));
        $stmt = $pdo->prepare("SELECT referrer_domain, SUM(views) as views FROM referrer_daily
            WHERE day >= ? GROUP BY referrer_domain ORDER BY views DESC LIMIT ?");
        $stmt->bindValue(1, $since);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) { return []; }
}

function mj_top_pages(int $days = 30, int $limit = 20): array {
    $pdo = mj_db();
    if (!$pdo) return [];
    try {
        $since = gmdate('Y-m-d', strtotime('-' . max(0,$days-1) . ' days'));
        $stmt = $pdo->prepare("SELECT page, SUM(views) as views, SUM(unique_visitors) as unique_visitors FROM page_views_daily
            WHERE day >= ? GROUP BY page ORDER BY views DESC LIMIT ?");
        $stmt->bindValue(1, $since);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) { return []; }
}


function mj_slug(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s);
    $s = trim((string)$s, '-');
    // transliterate common ascii is fine as-is; keep unicode letters
    if ($s === '') $s = 'song';
    return $s;
}

function mj_song_title(string $title): string {
    $t = trim($title);
    // remove leading/trailing M&J Music
    $t = preg_replace('/^\s*M&J Music\s*[\|\-–—:]\s*/iu', '', $t);
    $t = preg_replace('/\s*[\|\-–—:]\s*M&J Music\s*$/iu', '', $t);
    // remove common video suffixes
    $t = preg_replace('/\s*[\|\-–—:]\s*Official\s+Music\s+Video\s*$/iu', '', $t);
    $t = preg_replace('/\s*\((Official\s+)?(Music\s+)?Video\)\s*$/iu', '', $t);
    $t = preg_replace('/\s*\(Original\s+Song\)\s*$/iu', '', $t);
    $t = preg_replace('/\s*#shorts?\b\s*/iu', '', $t);
    // keep only the song name (before style/genre separator)
    $parts = preg_split('/\s+[–—]\s+/u', $t, 2);
    if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
        $t = trim($parts[0]);
    }
    // also strip trailing "| genre/style" segments
    $parts = preg_split('/\s*\|\s*/u', $t, 2);
    if (count($parts) === 2 && trim($parts[0]) !== '') {
        $t = trim($parts[0]);
    }
    $t = trim($t, " \t\n\r\0\x0B-|–—:");
    return $t !== '' ? $t : trim($title);
}

function mj_song_slug(string $title): string {
    $t = trim($title);
    $t = preg_replace('/^\s*M&J Music\s*[\|\-–—:]\s*/iu', '', $t);
    $t = preg_replace('/\s*[\|\-–—:]\s*M&J Music\s*$/iu', '', $t);
    $t = preg_replace('/\s*[\|\-–—:]\s*Official\s+Music\s+Video\s*$/iu', '', $t);
    $t = preg_replace('/\s*\((Official\s+)?(Music\s+)?Video\)\s*$/iu', '', $t);
    $t = preg_replace('/\s*\(Original\s+Song\)\s*$/iu', '', $t);
    $t = preg_replace('/\s*#shorts?\b\s*/iu', '', $t);
    $t = trim($t, " \t\n\r\0\x0B-|–—:");
    return mj_slug($t !== '' ? $t : $title);
}

function mj_song_url(array $song): string {
    $title = (string)($song['title'] ?? '');
    $slug = mj_song_slug($title);
    return '/song/' . rawurlencode($slug);
}

function mj_get_song_meta(string $videoId): array {
    $pdo = mj_db();
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT story, lyrics, spotify, apple, description FROM song_meta WHERE video_id=?");
            $stmt->execute([$videoId]);
            $row = $stmt->fetch();
            if (is_array($row)) return $row;
        } catch (Throwable $e) { }
    }
    $file = '/home/mjmusic/data/song-meta.json';
    $all = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    $m = $all[$videoId] ?? [];
    return is_array($m) ? $m : [];
}

function mj_save_song_meta(string $videoId, array $meta): void {
    $pdo = mj_db();
    $story = trim((string)($meta['story'] ?? '')) ?: null;
    $lyrics = trim((string)($meta['lyrics'] ?? '')) ?: null;
    $spotify = trim((string)($meta['spotify'] ?? '')) ?: null;
    $apple = trim((string)($meta['apple'] ?? '')) ?: null;
    $description = trim((string)($meta['description'] ?? '')) ?: null;
    if ($pdo) {
        try {
            if ($story === null && $lyrics === null && $spotify === null && $apple === null && $description === null) {
                $stmt = $pdo->prepare("DELETE FROM song_meta WHERE video_id=?");
                $stmt->execute([$videoId]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO song_meta(video_id,story,lyrics,spotify,apple,description) VALUES(?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE story=VALUES(story), lyrics=VALUES(lyrics), spotify=VALUES(spotify), apple=VALUES(apple), description=VALUES(description)");
                $stmt->execute([$videoId, $story, $lyrics, $spotify, $apple, $description]);
            }
            return;
        } catch (Throwable $e) { }
    }
    $file = '/home/mjmusic/data/song-meta.json';
    $all = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
    if (!is_array($all)) $all = [];
    $clean = array_filter(['story'=>$story,'lyrics'=>$lyrics,'spotify'=>$spotify,'apple'=>$apple,'description'=>$description], function($v){ return $v !== null && $v !== ''; });
    if (empty($clean)) unset($all[$videoId]); else $all[$videoId] = $clean;
    @file_put_contents($file, json_encode($all, JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT));
}

function mj_top_played(int $limit = 5): array {
    $pdo = mj_db();
    if (!$pdo) return [];
    try {
        $stmt = $pdo->prepare("SELECT video_id, plays FROM play_counts WHERE plays > 0 ORDER BY plays DESC, updated_at DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) { return []; }
}

function mj_top_downloaded(int $limit = 5): array {
    $pdo = mj_db();
    if (!$pdo) return [];
    try {
        $stmt = $pdo->prepare("SELECT video_id, downloads FROM download_counts WHERE downloads > 0 ORDER BY downloads DESC, updated_at DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) { return []; }
}

function mj_songs(bool $includeUnlisted = false): array {
    $pdo = mj_db();
    $out = [];
    if ($pdo) {
        try {
            try {
                $rows = $pdo->query("SELECT s.video_id as id, s.title, s.published, s.url, s.thumbnail, s.description, s.upcoming, s.scheduled_start, s.view_count, s.like_count, s.mp3_file, s.mp3_size, s.mp3_mtime, COALESCE(o.hidden,0) AS o_hidden, COALESCE(o.pinned,0) AS o_pinned
                    FROM songs s LEFT JOIN song_overrides o ON o.video_id = s.video_id
                    ORDER BY o.pinned DESC, (s.published IS NULL OR s.published='') ASC, s.published DESC, s.updated_at DESC")->fetchAll() ?: [];
            } catch (Throwable $joinErr) {
                // song_overrides may not exist yet (pre-migration)
                $rows = $pdo->query("SELECT video_id as id, title, published, url, thumbnail, description, upcoming, scheduled_start, view_count, like_count, mp3_file, mp3_size, mp3_mtime, 0 AS o_hidden, 0 AS o_pinned FROM songs ORDER BY (published IS NULL OR published='') ASC, published DESC, updated_at DESC")->fetchAll() ?: [];
            }
            foreach ($rows as $r) {
                $hidden = (int)($r['o_hidden'] ?? 0) === 1;
                if ($hidden && !$includeUnlisted) continue;
                $out[] = [
                    'id' => (string)$r['id'],
                    'title' => (string)$r['title'],
                    'published' => (string)($r['published'] ?? ''),
                    'url' => (string)($r['url'] ?? ('https://www.youtube.com/watch?v=' . rawurlencode((string)$r['id']))),
                    'thumbnail' => (string)($r['thumbnail'] ?? ('https://i.ytimg.com/vi/' . rawurlencode((string)$r['id']) . '/hqdefault.jpg')),
                    'description' => (string)($r['description'] ?? ''),
                    'upcoming' => (int)$r['upcoming'] === 1,
                    'scheduled_start' => $r['scheduled_start'] !== null ? (int)$r['scheduled_start'] : null,
                    'view_count' => $r['view_count'] !== null ? (int)$r['view_count'] : null,
                    'like_count' => $r['like_count'] !== null ? (int)$r['like_count'] : null,
                    'mp3_file' => $r['mp3_file'] !== null ? (string)$r['mp3_file'] : null,
                    'mp3_size' => $r['mp3_size'] !== null ? (int)$r['mp3_size'] : null,
                    'mp3_mtime' => $r['mp3_mtime'] !== null ? (int)$r['mp3_mtime'] : null,
                    'hidden' => $hidden,
                    'pinned' => (int)($r['o_pinned'] ?? 0) === 1,
                ];
            }
            if ($out) return $out;
        } catch (Throwable $e) { }
    }
    $videosFile = '/home/mjmusic/public_html/downloads/videos.json';
    $vj = is_file($videosFile) ? json_decode((string)@file_get_contents($videosFile), true) : null;
    $items = is_array($vj['items'] ?? null) ? $vj['items'] : [];
    foreach ($items as $v) { if (is_array($v)) $out[] = $v; }
    return $out;
}

function mj_song_by_id(string $id): ?array {
    foreach (mj_songs() as $s) { if ((string)($s['id'] ?? '') === $id) return $s; }
    return null;
}

function mj_manifest_items(): array {
    $out = [];
    foreach (mj_songs() as $s) {
        $file = (string)($s['mp3_file'] ?? '');
        if ($file === '') continue;
        $path = '/home/mjmusic/public_html/downloads/' . basename($file);
        if (!is_file($path)) continue;
        $out[] = [
            'id' => (string)$s['id'],
            'title' => (string)$s['title'],
            'published' => (string)($s['published'] ?? ''),
            'file' => basename($file),
            'size' => (int)($s['mp3_size'] ?? @filesize($path)),
            'mtime' => (int)($s['mp3_mtime'] ?? @filemtime($path)),
        ];
    }
    // fallback to manifest.json
    if (!$out) {
        $manifestFile = '/home/mjmusic/public_html/downloads/manifest.json';
        $mj = is_file($manifestFile) ? json_decode((string)@file_get_contents($manifestFile), true) : null;
        $items = is_array($mj['items'] ?? null) ? $mj['items'] : [];
        foreach ($items as $it) { if (is_array($it)) $out[] = $it; }
    }
    return $out;
}

function mj_playlists(): array {
    $pdo = mj_db();
    $out = [];
    if ($pdo) {
        try {
            $rows = $pdo->query("SELECT playlist_id as id, title, url, thumbnail, first_video FROM playlists ORDER BY sort_order ASC, title ASC")->fetchAll() ?: [];
            foreach ($rows as $r) {
                $out[] = [
                    'id' => (string)$r['id'],
                    'title' => (string)$r['title'],
                    'url' => (string)($r['url'] ?? ''),
                    'thumbnail' => (string)($r['thumbnail'] ?? ''),
                    'first_video' => (string)($r['first_video'] ?? ''),
                ];
            }
            if ($out) return $out;
        } catch (Throwable $e) { }
    }
    $file = '/home/mjmusic/public_html/downloads/playlists.json';
    $pj = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $items = is_array($pj['items'] ?? null) ? $pj['items'] : [];
    foreach ($items as $it) { if (is_array($it)) $out[] = $it; }
    return $out;
}
