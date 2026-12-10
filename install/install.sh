#!/usr/bin/env bash
set -euo pipefail

# M&J Music clean installer (no data). Creates DB/user, config files, runs migrations.
# Usage: sudo ./install/install.sh

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DB_NAME="${DB_NAME:-mjmusic}"
DB_USER="${DB_USER:-mjmusic}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
WEB_GROUP="${WEB_GROUP:-www-data}"

rand() { openssl rand -hex 18; }

echo "== M&J Music installer (clean, no data) =="
echo "Root: $ROOT_DIR"

# This codebase uses absolute /home/mjmusic paths (legacy layout).
if [[ "$ROOT_DIR" != "/home/mjmusic" ]]; then
  if [[ ! -e /home/mjmusic ]]; then
    echo "Creating symlink /home/mjmusic -> $ROOT_DIR"
    ln -s "$ROOT_DIR" /home/mjmusic
  elif [[ -L /home/mjmusic ]]; then
    echo "Symlink /home/mjmusic exists -> $(readlink -f /home/mjmusic)"
  else
    echo "WARNING: /home/mjmusic exists and is not a symlink; ensure it points to this project." >&2
  fi
fi

if [[ ! -f "$ROOT_DIR/data/db-config.php" ]]; then
  DB_PASS="${DB_PASS:-$(rand)}"
  cat > "$ROOT_DIR/data/db-config.php" <<PHP
<?php
return [
    'host' => '$DB_HOST',
    'port' => $DB_PORT,
    'name' => '$DB_NAME',
    'user' => '$DB_USER',
    'pass' => '$DB_PASS',
    'charset' => 'utf8mb4',
];
PHP
  chmod 640 "$ROOT_DIR/data/db-config.php"
  echo "Created data/db-config.php"
else
  DB_PASS="$(php -r '$c=require $argv[1]; echo $c["pass"] ?? "";' "$ROOT_DIR/data/db-config.php")"
  echo "Using existing data/db-config.php"
fi

echo "Creating database/user (MariaDB/MySQL)..."
mysql -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;"

echo "Importing schema..."
mysql "$DB_NAME" < "$ROOT_DIR/install/sql/schema.sql"

# Create the admin password config BEFORE migrations so bin/migrate.php can
# bootstrap the owner `users` row from it (otherwise a random password is
# generated and the one printed here would not work).
if [[ ! -f "$ROOT_DIR/data/admin-config.php" ]]; then
  ADMIN_PASS="${ADMIN_PASS:-$(rand)}"
  ADMIN_HASH="$(ADMIN_PASS="$ADMIN_PASS" php -r 'echo password_hash(getenv("ADMIN_PASS"), PASSWORD_DEFAULT);')"
  cat > "$ROOT_DIR/data/admin-config.php" <<PHP
<?php
return [
    'password_hash' => '$ADMIN_HASH',
    'updated_at' => gmdate('c'),
];
PHP
  chmod 640 "$ROOT_DIR/data/admin-config.php"
  echo "Created admin password config."
  echo "ADMIN_PASSWORD=$ADMIN_PASS"
else
  echo "Admin config exists (unchanged)."
fi

echo "Running migrations..."
php "$ROOT_DIR/bin/migrate.php"

mkdir -p "$ROOT_DIR/data" "$ROOT_DIR/public_html/downloads" "$ROOT_DIR/public_html/thumbs" "$ROOT_DIR/public_html/og"
touch "$ROOT_DIR/public_html/downloads/.gitkeep"

# Permissions (best effort)
chown -R "$(stat -c '%U:%G' "$ROOT_DIR")" "$ROOT_DIR" || true
chmod 750 "$ROOT_DIR/data" || true

echo "== Done =="
echo "Next: configure web server DocumentRoot to $ROOT_DIR/public_html"
echo "      or run: $ROOT_DIR/start-local.sh"
