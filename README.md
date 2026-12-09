# M&J Music

Open-source website and music-release platform for **M&J Music** (John Stalker & Milena Orchid).

This repository contains the current production PHP codebase (songs, releases, downloads, playlists, analytics, admin backend) and is the base for the upcoming full music-industry platform.

## Features (current)

- Public site: home, releases, song pages, MP3 downloads, playlists, privacy policy, sitemap/robots/manifest.
- Song catalog backed by MariaDB (`songs`, `playlists`, `song_meta`, counters/stats tables).
- Admin backend (`/badmin.php`): password login (bcrypt), CSRF, rate limiting, session hardening, song metadata/hide/pin, playlists, download/file overview, YouTube cookie upload + sync trigger, settings, security/password change.
- Privacy-minded analytics: bot filtering, anonymized IP storage, country via `CF-IPCountry` (no third-party IP geolocation API), aggregated counters.
- Security baseline: CSP (report-only rollout), security headers, hardened `.htaccess` rules, safe download redirect to static MP3 files (Range/edge-cache friendly).
- Media tooling: `bin/migrate.php` (idempotent DB migrations), `bin/generate-media.php` (16:9 WebP thumbnails/OG images).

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
- Create `data/admin-config.php` (see `data/admin-config.example.php`) with a bcrypt `password_hash`.
- For production, place admin behind Cloudflare Access / trusted network and use HTTPS.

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
