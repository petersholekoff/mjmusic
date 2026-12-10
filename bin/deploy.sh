#!/usr/bin/env bash
# Safe deploy for M&J Music.
#
#   MJ_REMOTE=root@your-server MJ_CONFIRM=yes ./bin/deploy.sh
#
# What it does:
#   1. Backs up remote code + database (root-only dir on the server).
#   2. RSYNCs code only (never secrets, music, thumbnails or uploaded hero art).
#   3. Fixes ownership/permissions so PHP-FPM/FastCGI can read the code.
#   4. Runs the idempotent migrations.
#   5. Checks the public site responds.
#
# It deliberately does NOT use --delete: extra server-side files (generated
# media, sync scripts, uploads) must never be removed by a deploy.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REMOTE="${MJ_REMOTE:-}"
REMOTE_ROOT="${MJ_REMOTE_ROOT:-/home/mjmusic}"
OWNER="${MJ_OWNER:-mjmusic:mjmusic}"
SITE_URL="${MJ_SITE_URL:-https://mjmusic.top/}"
BACKUP_DIR="${MJ_BACKUP_DIR:-/root/mjmusic-backups}"

if [[ -z "$REMOTE" ]]; then
  echo "ERROR: set MJ_REMOTE, e.g. MJ_REMOTE=root@46.224.206.179" >&2
  exit 1
fi
if [[ "${MJ_CONFIRM:-}" != "yes" ]]; then
  echo "Refusing to deploy without MJ_CONFIRM=yes (target: $REMOTE:$REMOTE_ROOT)." >&2
  exit 1
fi

echo "== preflight =="
for f in lib/track.php lib/admin.php lib/db.php bin/migrate.php public_html/index.php public_html/badmin.php; do
  php -l "$ROOT_DIR/$f" >/dev/null
done
echo "php -l: ok"

echo "== remote backup =="
ssh "$REMOTE" "set -e
  ts=\$(date +%Y%m%d-%H%M%S)
  mkdir -p '$BACKUP_DIR'
  tar czf '$BACKUP_DIR/code-'\$ts'.tgz' -C '$REMOTE_ROOT' \
    --exclude='public_html/downloads' --exclude='public_html/thumbs' \
    --exclude='public_html/og' lib bin public_html 2>/dev/null
  echo \"code backup: $BACKUP_DIR/code-\$ts.tgz\"" 

# Find a CLI PHP that actually has PDO MySQL (the default `php` may be broken
# or built without the extension on some hosts).
REMOTE_PHP="${MJ_PHP_BIN:-}"
if [[ -z "$REMOTE_PHP" ]]; then
  REMOTE_PHP="$(ssh "$REMOTE" 'for p in php php8.4 php8.3 php8.2 php8.1 php8.0; do command -v "$p" >/dev/null 2>&1 || continue; "$p" -m 2>/dev/null | grep -qi pdo_mysql || continue; echo "$p"; break; done')"
fi
if [[ -z "$REMOTE_PHP" ]]; then
  echo "ERROR: no remote PHP CLI with pdo_mysql found; set MJ_PHP_BIN" >&2
  exit 1
fi
echo "remote php: $REMOTE_PHP"

# Database dump, credentials read on the server so nothing is exposed locally.
ssh "$REMOTE" "$REMOTE_PHP" <<'PHP'
<?php
$cfgFile = '/home/mjmusic/data/db-config.php';
if (!is_file($cfgFile)) { fwrite(STDERR, "no db config; skipping db backup\n"); exit(0); }
$c = require $cfgFile;
$dir = getenv('MJ_BACKUP_DIR') ?: '/root/mjmusic-backups';
@mkdir($dir, 0700, true);
$out = $dir . '/db-' . date('Ymd-His') . '.sql';
$cmd = 'mysqldump --no-tablespaces --single-transaction --quick'
     . ' -u ' . escapeshellarg((string)($c['user'] ?? ''))
     . ' -p' . escapeshellarg((string)($c['pass'] ?? ''))
     . ' ' . escapeshellarg((string)($c['name'] ?? ''))
     . ' > ' . escapeshellarg($out);
system($cmd, $rc);
echo $rc === 0 ? "db backup: $out\n" : "db backup FAILED (rc=$rc)\n";
PHP

echo "== rsync code =="
rsync -az --chmod=D755,F644 "$ROOT_DIR/lib/"       "$REMOTE:$REMOTE_ROOT/lib/"
rsync -az --chmod=D755,F644 "$ROOT_DIR/bin/"       "$REMOTE:$REMOTE_ROOT/bin/"
rsync -az --chmod=D755,F644 \
  --exclude='downloads/' --exclude='thumbs/' --exclude='og/' \
  --exclude='mj-official-photo*' --exclude='*.mp3' --exclude='*.webp' \
  "$ROOT_DIR/public_html/" "$REMOTE:$REMOTE_ROOT/public_html/"

echo "== permissions =="
ssh "$REMOTE" "set -e
  chown -R '$OWNER' '$REMOTE_ROOT/lib' '$REMOTE_ROOT/bin' '$REMOTE_ROOT/public_html'
  find '$REMOTE_ROOT/lib' '$REMOTE_ROOT/bin' -type d -exec chmod 755 {} +
  find '$REMOTE_ROOT/lib' '$REMOTE_ROOT/bin' -type f -exec chmod 644 {} +
  find '$REMOTE_ROOT/public_html' -maxdepth 1 -type f -name '*.php' -exec chmod 644 {} +
  chmod 750 '$REMOTE_ROOT/data' 2>/dev/null || true"

echo "== migrations =="
ssh "$REMOTE" "'$REMOTE_PHP' '$REMOTE_ROOT/bin/migrate.php'"

echo "== health check =="
code="$(curl -sS -o /dev/null -w '%{http_code}' "$SITE_URL" || true)"
echo "$SITE_URL -> $code"
if [[ "$code" != "200" && "$code" != "301" && "$code" != "302" ]]; then
  echo "WARNING: unexpected status $code" >&2
  exit 2
fi
echo "== deploy done =="
