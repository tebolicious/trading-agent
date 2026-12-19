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

log "Risk ceiling in config.php (max_risk_per_trade_pct must allow the dynamic 5-10% range)"
CFG="$APP_DIR/config/config.php" php -r '
  $f = getenv("CFG"); $s = file_get_contents($f);
  if (preg_match("/(\x27max_risk_per_trade_pct\x27\s*=>\s*)([0-9.]+)/", $s, $m) && (float) $m[2] < 10) {
    file_put_contents($f, preg_replace("/(\x27max_risk_per_trade_pct\x27\s*=>\s*)[0-9.]+/", "\${1}10", $s, 1));
    echo "ceiling raised from $m[2] to 10\n";
  } else { echo "ceiling already 10 or more\n"; }'
systemctl restart trading-web

log "Dashboard password (only when the DASHBOARD_PASSWORD secret is set)"
if [ -n "${DASHBOARD_PASSWORD:-}" ]; then
  CFG="$APP_DIR/config/config.php" php -r '
    $f = getenv("CFG"); $pw = getenv("DASHBOARD_PASSWORD");
    $h = password_hash($pw, PASSWORD_DEFAULT);
    $s = preg_replace_callback("/(\x27web_password_hash\x27\s*=>\s*)\x27[^\x27]*\x27/", fn ($m) => $m[1] . var_export($h, true), file_get_contents($f), 1, $n);
    $c = null; file_put_contents($f, $s); $c = require $f;
    if (!$n || !password_verify($pw, $c["web_password_hash"] ?? "")) { fwrite(STDERR, "could not set the dashboard password\n"); exit(1); }
    echo "dashboard password set from the DASHBOARD_PASSWORD secret\n";'
else
  echo "no DASHBOARD_PASSWORD secret: keeping the password already in config.php"
fi

log "Exness credentials (only when the EXNESS_* secrets are set)"
if [ -n "${EXNESS_API_KEY:-}" ] && [ -n "${EXNESS_SECRET_KEY:-}" ] && [ -n "${EXNESS_ACCOUNT_ID:-}" ]; then
  CFG="$APP_DIR/config/config.php" bash "$APP_DIR/deploy/set-exness.sh" | sed -n '1p'
elif [ -n "${EXNESS_API_KEY:-}${EXNESS_SECRET_KEY:-}${EXNESS_ACCOUNT_ID:-}" ]; then
  echo "ERROR: set all three secrets EXNESS_API_KEY, EXNESS_SECRET_KEY and EXNESS_ACCOUNT_ID (or none)"; exit 1
else
  echo "no EXNESS_* secrets: keeping the credentials already in config.php"
fi

log "One-time setting: max_leverage 30 (lets the dynamic 5-10% risk reach USDJPY's 55-pip stops; change it later on the Settings page)"
if [ ! -f "$APP_DIR/storage/.leverage-30-applied" ]; then
  sudo -u "$APP_USER" php -r 'require $argv[1] . "/bin/_cli.php"; TA\Settings::set("max_leverage", "30"); echo "max_leverage = ", TA\Settings::get("max_leverage"), "\n";' "$APP_DIR"
  touch "$APP_DIR/storage/.leverage-30-applied"; chown "$APP_USER": "$APP_DIR/storage/.leverage-30-applied" 2>/dev/null || true
else
  echo "already applied once; the value on the Settings page is left alone"
fi

log "One-time database import (only if $APP_DIR/deploy/dump.sql was sent with deploy/send-db.sh)"
DUMP="$APP_DIR/deploy/dump.sql"
if [ -f "$DUMP" ] && [ ! -f "$APP_DIR/storage/.dump-loaded" ]; then
  BK=/root/db-backups; mkdir -p "$BK"; chmod 700 "$BK"; TS=$(date -u +%Y%m%d-%H%M%S)
  mysqldump --no-tablespaces trading_agent > "$BK/before-import-$TS.sql"
  echo "backed up the current server database to $BK/before-import-$TS.sql"
  # same lock the agent uses: cycles skip themselves while the import runs
  flock "$APP_DIR/storage/agent.lock" mysql trading_agent < "$DUMP"
  # Never inherit the laptop's heartbeat, and never start trading on the broker by itself: the server comes up in
  # paper mode and you switch it on after adding the Exness keys (see DEPLOY.md).
  mysql trading_agent -e "DELETE FROM settings WHERE name LIKE 'hb\\_%'; REPLACE INTO settings (name, value) VALUES ('mode', 'paper');"
  mv "$DUMP" "$BK/imported-dump-$TS.sql"
  touch "$APP_DIR/storage/.dump-loaded"
  echo "imported: $(mysql -N trading_agent -e 'SELECT COUNT(*) FROM strategies') strategies, $(mysql -N trading_agent -e 'SELECT COUNT(*) FROM trades') trades. Mode set to paper."
elif [ -f "$APP_DIR/storage/.dump-loaded" ]; then
  echo "already imported earlier (delete $APP_DIR/storage/.dump-loaded to allow another import)"
else
  echo "no dump to import"
fi

if [ "${USE_EXNESS:-}" = "1" ]; then
  log "Switch the server's agent to Exness (manual run with use_exness ticked)"
  sudo -u "$APP_USER" php "$APP_DIR/bin/exness.php" | sed -n '1,3p'     # read-only check; stops the deploy if it fails
  sudo -u "$APP_USER" php "$APP_DIR/bin/exness.php" --use-exness | tail -1
  echo "REMINDER: the laptop agent must be off (php bin/runner.php off) or two machines trade one account."
fi

if [ -n "${TRIAL:-}" ]; then
  log "Start a forward trial: $TRIAL"
  # only 'CLASS SYMBOL TF' and a plain JSON object are accepted (this text comes from a workflow input)
  if ! printf '%s' "$TRIAL" | grep -Eq '^[A-Za-z]+ [A-Za-z]{6} (5m|15m|1h|1d)$'; then echo "ERROR: trial must look like 'TrendLondonBreakout USDJPY 1h'"; exit 1; fi
  if [ -n "${TRIAL_PARAMS:-}" ] && ! printf '%s' "$TRIAL_PARAMS" | grep -Eq '^\{[A-Za-z0-9_":., -]*\}$'; then echo "ERROR: trial_params must be a plain JSON object"; exit 1; fi
  read -r T_CLASS T_SYMBOL T_TF <<< "$TRIAL"
  if [ -n "${TRIAL_PARAMS:-}" ]; then
    sudo -u "$APP_USER" php "$APP_DIR/bin/trial.php" "$T_CLASS" "$T_SYMBOL" "$T_TF" "--params=$TRIAL_PARAMS" | sed -n '1,3p'
  else
    sudo -u "$APP_USER" php "$APP_DIR/bin/trial.php" "$T_CLASS" "$T_SYMBOL" "$T_TF" | sed -n '1,3p'
  fi
fi

log "nginx for $DOMAIN"
for pkg in nginx certbot python3-certbot-nginx; do
  dpkg -s "$pkg" >/dev/null 2>&1 || { apt-get update -q; apt-get install -y -q nginx certbot python3-certbot-nginx >/dev/null; break; }
done
SITE=/etc/nginx/sites-available/trading-agent
if [ -f "$SITE" ] && grep -q 'ssl_certificate' "$SITE"; then
  # certbot already added the HTTPS block: rewriting the file would wipe it (and the browser would land on another site)
  echo "keeping $SITE (HTTPS already configured by certbot)"
else
  cat > "$SITE" <<'NGINX'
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
  sed -i "s/server_name .*;/server_name $DOMAIN;/" "$SITE"
fi
ln -sf "$SITE" /etc/nginx/sites-enabled/trading-agent
nginx -t
systemctl enable --now nginx >/dev/null 2>&1 || true
systemctl reload nginx

log "HTTPS certificate (needs $DOMAIN to already point at this server)"
if [ -d "/etc/letsencrypt/live/$DOMAIN" ]; then
  echo "certificate already present; certbot's timer renews it"
  if ! grep -q 'ssl_certificate' "$SITE"; then
    # the site file was reset (e.g. by an older deploy): re-attach the existing certificate, no new issue
    certbot install --nginx --cert-name "$DOMAIN" --non-interactive --redirect && echo "HTTPS re-attached to the existing certificate"
  fi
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
