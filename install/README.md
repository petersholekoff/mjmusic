# Install (clean, no data)

This installs a fresh M&J Music instance with **empty tables** (no songs, no stats, no secrets).

## Requirements

- Linux, PHP 8.1+ with PDO MySQL + GD
- MariaDB/MySQL
- Apache (recommended) or PHP built-in server

## Quick install

```bash
sudo ./install/install.sh
```

The installer will:
- create `data/db-config.php` (if missing)
- create MariaDB database/user (defaults: `mjmusic` / `mjmusic`)
- create `data/admin-config.php` with a generated admin password (printed once)
- import `install/sql/schema.sql`
- run `bin/migrate.php` (bootstraps the owner `users` row from the admin password config)

## Manual install

```bash
cp data/db-config.example.php data/db-config.php   # edit
mysql -e 'CREATE DATABASE mjmusic CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;'
mysql mjmusic < install/sql/schema.sql
php bin/migrate.php
```

Then point your web server DocumentRoot to `public_html/`.

## Notes

- No songs/media/stats are included.
- Put real MP3 files in `public_html/downloads/` and sync/import songs separately.
- Admin panel: `/badmin.php`.
