#!/usr/bin/env bash
# Runs ON THE SERVER, as root, from the GitHub Actions deploy (.github/workflows/deploy.yml):
#
#   bash server-deploy.sh /tmp/trading-agent-release.tar.gz
#
# Idempotent. Unpacks the release over /opt/trading-agent WITHOUT touching config/config.php,
# storage/ or the database, runs install-server.sh (PHP, MySQL, cron, web service), puts nginx +
# HTTPS for the domain in front of the dashboard, then waits for the agent's first heartbeat.
set -euo pipefail

TARBALL=${1:?usage: server-deploy.sh <release.tar.gz>}
APP_DIR=${APP_DIR:-/opt/trading-agent}
APP_USER=${APP_USER:-trader}
DOMAIN=${DOMAIN:-trading.goonline.co.za}
PORT=8000
log() { printf '\n== %s\n' "$*"; }
[ "$(id -u)" = 0 ] || { echo "SSH_USER must be root (or a user with passwordless root)"; exit 1; }
export DEBIAN_FRONTEND=noninteractive

log "Unpack release into $APP_DIR (config.php, storage/ and deploy/dump.sql are kept)"
STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE" "$TARBALL"' EXIT
tar -xzf "$TARBALL" -C "$STAGE"
command -v rsync >/dev/null 2>&1 || { apt-get update -q; apt-get install -y -q rsync >/dev/null; }
mkdir -p "$APP_DIR"
rsync -a --delete --exclude /config/config.php --exclude /storage/ --exclude /deploy/dump.sql "$STAGE"/ "$APP_DIR"/
mkdir -p "$APP_DIR/storage/logs"

log "Port $PORT must be ours"
if ss -ltn "sport = :$PORT" 2>/dev/null | grep -q LISTEN && ! systemctl is-active --quiet trading-web; then
  echo "Something else is already listening on 127.0.0.1:$PORT - refusing to deploy over it."
  ss -ltnp "sport = :$PORT" || true
  exit 1
fi

log "Application (PHP, MySQL, cron, web service)"
APP_DIR="$APP_DIR" APP_USER="$APP_USER" QUIET_SECRETS=1 bash "$APP_DIR/deploy/install-server.sh"
systemctl restart trading-web

log "nginx for $DOMAIN"
for pkg in nginx certbot python3-certbot-nginx; do
  dpkg -s "$pkg" >/dev/null 2>&1 || { apt-get update -q; apt-get install -y -q nginx certbot python3-certbot-nginx >/dev/null; break; }
done
cat > /etc/nginx/sites-available/trading-agent <<'NGINX'
# Managed by the trading-agent deploy. HTTPS is added by certbot (it edits this file).
server {
    listen 80;
    server_name trading.goonline.co.za;
    client_max_body_size 5m;

    location / {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 330s;      # dashboard actions (sync / optimize) can run for minutes
    }
    location ~ /\. { deny all; }
}
NGINX
sed -i "s/server_name .*;/server_name $DOMAIN;/" /etc/nginx/sites-available/trading-agent
ln -sf /etc/nginx/sites-available/trading-agent /etc/nginx/sites-enabled/trading-agent
nginx -t
systemctl enable --now nginx >/dev/null 2>&1 || true
systemctl reload nginx

log "HTTPS certificate (needs $DOMAIN to already point at this server)"
if [ -d "/etc/letsencrypt/live/$DOMAIN" ]; then
  echo "certificate already present; certbot's timer renews it"
elif certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos --register-unsafely-without-email --redirect; then
  echo "HTTPS enabled for $DOMAIN"
else
  echo "WARNING: no certificate yet. Point the DNS A record of $DOMAIN at this server, then re-run the deploy."
  echo "         Until then the dashboard login is NOT encrypted - do not use it over the domain."
fi

log "Does HTTPS for $DOMAIN reach THIS app? (another site on this server may answer 443 instead)"
if curl -sk --max-time 10 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/health.php" | grep -q '"status"'; then
  echo "yes: https://$DOMAIN/health.php is served by the trading agent"
else
  echo "WARNING: https://$DOMAIN is NOT answered by the trading agent. With no certificate for $DOMAIN, nginx hands port 443"
  echo "         to another site's default server (that is how the browser ends up on the wrong app)."
  echo "         Fix: certbot --nginx -d $DOMAIN --non-interactive --agree-tos --register-unsafely-without-email --redirect"
fi

log "Wait for the agent's first heartbeat (cron runs every minute)"
status=""
for i in $(seq 1 30); do
  body=$(curl -s --max-time 5 "http://127.0.0.1:$PORT/health.php" || true)
  status=$(printf '%s' "$body" | php -r '$j = json_decode(stream_get_contents(STDIN), true); echo $j["status"] ?? "";')
  case "$status" in running|degraded) break ;; esac
  sleep 6
done
printf '%s\n' "$body"
case "$status" in
  running)  echo "Agent is running." ;;
  degraded) echo "Agent cycles are arriving but the last one failed. Check: tail -n 30 $APP_DIR/storage/logs/agent.log" ;;
  *)        echo "No heartbeat from the agent (status: ${status:-none})."
            tail -n 20 "$APP_DIR/storage/logs/agent.log" 2>/dev/null || true
            exit 1 ;;
esac
