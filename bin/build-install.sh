#!/usr/bin/env bash
# Build a clean install archive from the current git commit.
# Only tracked files are included, so data/, secrets and media never leak in.
set -euo pipefail
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$ROOT_DIR/dist/mjmusic-install-clean.tar.gz}"
mkdir -p "$(dirname "$OUT")"
git -C "$ROOT_DIR" archive --format=tar.gz --prefix=mjmusic/ -o "$OUT" HEAD
echo "built: $OUT"
