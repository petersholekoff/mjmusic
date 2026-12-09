#!/usr/bin/env bash
set -e
cd "$(dirname "$0")"

if pgrep -f 'php .*0\.0\.0\.0:8080.*router\.php' >/dev/null; then
  echo "mjmusic is already running on port 8080"
  exit 0
fi

nohup php -d display_errors=1 -S 0.0.0.0:8080 -t public_html router.php > /tmp/mjmusic-server.log 2>&1 &
echo $! > /tmp/mjmusic-server.pid
LAN_IP=$(ip route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") print $(i+1); exit}')
echo "mjmusic started:"
echo "  LAN:       http://${LAN_IP:-<this-machine-ip>}:8080"
echo "  localhost: http://localhost:8080"
echo "  pid:       $(cat /tmp/mjmusic-server.pid)"
