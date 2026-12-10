# M&J Music

Open-source website and music-release platform for **M&J Music** (John Stalker & Milena Orchid).

This repository contains the current production PHP codebase (songs, releases, downloads, playlists, analytics, admin backend) and is the base for the upcoming full music-industry platform.

## Features (current)

- Public site: home, releases, song pages, MP3 downloads, playlists, privacy policy, sitemap/robots/manifest.
- Song catalog backed by MariaDB (`songs`, `playlists`, `song_meta`, counters/stats tables).
- Admin backend (`/badmin.php`): single-owner password login (bcrypt), CSRF, rate limiting, session hardening, song metadata/hide/pin, playlists, download/file overview, YouTube cookie upload + sync trigger, hero image upload, editable artist profile/about text, settings, security/password change, forgot-password recovery, analytics dashboard.
- Privacy-minded analytics: bot filtering, anonymised page-view IPs, country/city/region from Cloudflare visitor-location headers (no third-party IP geolocation API), aggregated counters, automatic retention pruning.
- Security baseline: CSP (report-only rollout), security headers, hardened `.htaccess` rules, safe download redirect to static MP3 files (Range/edge-cache friendly).
- Media tooling: `bin/migrate.php` (idempotent DB migrations), `bin/generate-media.php` (16:9 WebP thumbnails/OG images), `bin/prune.php` (retention), `bin/deploy.sh` (safe code deploy).

## Stack

- PHP 8.x (no framework)
- MariaDB/MySQL
- Apache (`.htaccess`) or PHP built-in server for local dev

## Local development

```bash
# 1) Create DB config
cp data/db-config.example.php data/db-config.php
# edit credentials

# 2) Run migrations
php bin/migrate.php

# 3) Generate thumbnails/OG images (optional, needs GD + source thumbnails)
php bin/generate-media.php

# 4) Start local server (binds to LAN)
./start-local.sh
# open http://localhost:8080
```

## Admin

- URL: `/badmin.php`
- Run `php bin/migrate.php` once: it creates the `users` table and bootstraps the owner account (prints a generated password once on a clean install).
- Add an optional recovery email in the admin profile to enable reset links by mail. Reset links are also written to `data/last-reset-link.txt` (mode `0600`) so the owner can recover without a mail transport.
- For production, place admin behind Cloudflare Access / trusted network and use HTTPS.

## Analytics and retention

- Country comes from Cloudflare's `CF-IPCountry` header. For city/region, enable the Cloudflare **Managed Transform → Add visitor location headers** (`CF-IPCity`, `CF-IPRegion`) on the zone.
- Page views store anonymised IPs; play/download events store the request IP, a daily hash and a shortened user-agent for abuse detection. Configure `retention_days` in the admin settings; rows are pruned automatically once a day and can be pruned manually with `php bin/prune.php`.

## Deploy

```bash
# Backs up code + DB on the server, rsyncs code only, fixes ownership/perms,
# runs migrations and checks the public site.
MJ_REMOTE=root@your-server MJ_CONFIRM=yes ./bin/deploy.sh
```

The deploy script never touches music files, thumbnails, uploaded hero art or `data/`, and never uses `--delete`.

## Project layout

```text
public_html/   Web root (PHP pages, assets, downloads)
lib/           Shared PHP libraries (db, tracking, admin)
bin/           Maintenance/migration/media scripts
data/          Local secrets/runtime data (not committed)
router.php     PHP built-in server router (emulates .htaccess)
```

## Security notes

- Never commit `data/db-config.php`, `data/admin-config.php`, cookies, or backups.
- The included CSP is `Content-Security-Policy-Report-Only` until inline handlers are fully removed; then switch to enforcing.
- Review/rotate any credentials that may have been exposed in old backups.

## Roadmap

- Full music-industry platform: artist/label profiles, releases/catalog, rights/royalties workflow, distribution metadata, team roles/permissions, analytics, and public API.
- CI, Docker deployment, tests, and stricter CSP enforcement.

## License

MIT (see `LICENSE`).
