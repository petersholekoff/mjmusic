<?php
declare(strict_types=1);
require_once '/home/mjmusic/lib/track.php';
mj_track('/privacy.php');

function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$contact = mj_setting('contact_email', '');
$updated = mj_setting('privacy_updated', gmdate('Y-m-d'));
$retention = (int)mj_setting('retention_days', '365');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Privacy Policy — M&amp;J Music</title>
<meta name="description" content="How M&amp;J Music handles privacy, analytics data, cookies and your rights.">
<meta name="theme-color" content="#090909">
<link rel="canonical" href="https://mjmusic.top/privacy.php">
<link rel="icon" type="image/png" sizes="64x64" href="/favicon.png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<meta name="robots" content="index,follow">
<style>
:root{color-scheme:dark;--bg:#080809;--line:#29292d;--text:#f4f2f2;--muted:#a5a1a3;--red:#d51e2b}
*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 50% -12%,#351014 0,transparent 42%),var(--bg);color:var(--text);font:16px/1.7 system-ui,-apple-system,"Segoe UI",sans-serif}
a{color:#e4cdd0}main{max-width:820px;margin:auto;padding:40px 24px 60px}
.back{display:inline-block;color:#d8cacc;text-decoration:none;border-bottom:1px solid #55343a;margin-bottom:22px;font-size:.92rem}
.kicker{font-size:.74rem;letter-spacing:.22em;text-transform:uppercase;color:#c4aeb0}
h1{font-size:clamp(2rem,5vw,3rem);line-height:1.1;letter-spacing:-.04em;margin:8px 0 6px}
.updated{color:var(--muted);margin:0 0 28px;font-size:.9rem}
h2{font-size:1.2rem;margin:32px 0 8px;letter-spacing:-.02em}
p,li{color:#d3cdcf}
.card{border:1px solid var(--line);border-radius:14px;background:#111113;padding:18px 20px;margin:18px 0}
footer{border-top:1px solid var(--line);padding:24px 0 4px;margin-top:40px;text-align:center;color:#777;font-size:.83rem}
footer a{color:#c7b9bb;text-decoration:none;border-bottom:1px solid #54343a}
</style>
</head>
<body>
<main>
  <a class="back" href="/">← Back to home</a>
  <div class="kicker">M&amp;J Music</div>
  <h1>Privacy Policy</h1>
  <p class="updated">Last updated: <?= e($updated) ?></p>

  <p>This policy explains what data M&amp;J Music ("we", "us") collects when you visit <a href="https://mjmusic.top/">mjmusic.top</a>, why we collect it, and the choices you have. We keep data collection to the minimum needed to run and improve the site.</p>

  <h2>1. Data we collect</h2>
  <ul>
    <li><strong>Page analytics.</strong> When you open a page, we record the page path, the date, an anonymised visitor identifier (a one-way daily hash derived from network and browser details), the referring domain, a shortened browser user-agent string, and a coarse location (country, plus city/region when Cloudflare provides it). For these page-view records we store an anonymised (truncated or zeroed) form of your IP address, not the full address.</li>
    <li><strong>Music interactions.</strong> When you play or download a track, we increment a counter and may store event details: the track, the date, country/city/region derived from Cloudflare, the IP address used for the request, a daily hash of that address, a shortened user-agent string and the referring domain. This helps us understand our reach and detect fake or automated counts. These event records are pruned automatically as described in section 5.</li>
    <li><strong>Security data.</strong> To block abuse and protect the admin area we record login attempts, rate-limit state and security events, including IP address and limited request metadata. This is kept only as long as needed to protect the site.</li>
    <li><strong>Admin access.</strong> The private admin area records login attempts, audit events and session metadata (including IP address) to prevent unauthorised access. It is not public and is restricted by network and password.</li>
  </ul>

  <h2>2. Cookies and local storage</h2>
  <p>We do not use advertising or cross-site tracking cookies. The public site does not require a login cookie. The admin area uses a single session cookie that is <code>HttpOnly</code>, <code>SameSite=Lax</code> and marked <code>Secure</code> over HTTPS. Embedded YouTube players are provided by YouTube/Google and may set their own cookies under their policies once you interact with a player.</p>

  <h2>3. How we use data</h2>
  <ul>
    <li>Operate, secure and troubleshoot the website.</li>
    <li>Understand aggregate interest in our music.</li>
    <li>Prevent spam, abuse and unauthorised admin access.</li>
  </ul>
  <p>We do not sell personal data and we do not use it for advertising profiles.</p>

  <h2>4. Legal basis</h2>
  <p>Where the GDPR applies, we rely on our legitimate interest in operating a secure website and understanding aggregate usage (Article 6(1)(f)), and on your consent where required for optional third-party embeds.</p>

  <h2>5. Retention</h2>
  <p>Aggregate page-view and play/download counters are kept for trend reporting. Detailed analytics records (visitor hashes, IP addresses, user-agent strings, referrer and location) are pruned automatically; detailed rows older than <?= max(30, $retention) ?> days are removed. Security rate-limit entries expire within about a day, and expired password-reset tokens are deleted after a short grace period.</p>

  <h2>6. Third parties</h2>
  <ul>
    <li><strong>Cloudflare</strong> — content delivery, TLS and DDoS protection. Requests pass through Cloudflare, which processes connection metadata under its own privacy policy.</li>
    <li><strong>YouTube / Google</strong> — hosts the official videos and thumbnails. Watching a video or loading an embed is subject to Google's policies.</li>
    <li><strong>Spotify / Apple Music</strong> — only if you choose to follow a streaming link.</li>
  </ul>

  <h2>7. Your rights</h2>
  <p>Depending on where you live, you may have the right to access, correct, delete or restrict processing of your personal data, to object to processing, and to lodge a complaint with your local data-protection authority. Because our analytics are aggregated and anonymised, we may not be able to identify a specific visitor; we will still help where we can.</p>

  <h2>8. Children</h2>
  <p>The site is not directed at children under 13 (or the minimum age in your country) and we do not knowingly collect personal data from them.</p>

  <h2>9. Changes</h2>
  <p>We may update this policy from time to time. The "Last updated" date above always reflects the current version.</p>

  <h2>10. Contact</h2>
  <div class="card">
    <?php if ($contact !== ''): ?>
      <p style="margin:0">Questions about privacy? Email <a href="mailto:<?= e($contact) ?>"><?= e($contact) ?></a>.</p>
    <?php else: ?>
      <p style="margin:0">Questions about privacy? Use the contact details published on our official channels.</p>
    <?php endif; ?>
  </div>

  <footer><p>M&amp;J MUSIC · TWO SOULS. ONE SOUND.</p><p><a href="/">Home</a> · <a href="/releases.php">Releases</a> · <a href="/downloads.php">Downloads</a></p></footer>
</main>
</body>
</html>
