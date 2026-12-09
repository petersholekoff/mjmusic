#!/usr/bin/env bash
cd "$(dirname "$0")" || exit 1

if [ -f /tmp/mjmusic-server.pid ] && kill -0 "$(cat /tmp/mjmusic-server.pid)" 2>/dev/null; then
  kill "$(cat /tmp/mjmusic-server.pid)"
  rm -f /tmp/mjmusic-server.pid
  echo "mjmusic stopped"
else
  pkill -f 'php .*0\.0\.0\.0:8080.*router\.php' && echo "mjmusic stopped" || echo "mjmusic is not running"
fi
