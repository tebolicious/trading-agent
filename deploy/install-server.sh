#!/usr/bin/env bash
# Install the trading agent on a headless Ubuntu/Debian server (run as root from
# the project folder you copied with deploy/push.sh).
#
#   sudo bash deploy/install-server.sh
#
# Installs PHP + MySQL, creates the database (loads deploy/dump.sql if present,
# otherwise the empty schema), writes config/config.php, runs the app on
# 127.0.0.1:8000 (dashboard + MT5 bridge, NOT exposed to the internet) and
# installs the cron schedule. Safe to run again.
set -euo pipefail
APP_DIR=${APP_DIR:-/opt/trading-agent}
APP_USER=${APP_USER:-trader}
SRC=$(cd "$(dirname "$0")/.." && pwd)
log() { printf '\n== %s\n' "$*"; }
[ "$(id -u)" = 0 ] || { echo "run as root (sudo)"; exit 1; }
export DEBIAN_FRONTEND=noninteractive

log "Packages"
# Only touch apt when something is missing (keeps repeat deploys fast and quiet on a shared server).
NEED=""
for pkg in php-cli php-mysql php-curl php-zip php-mbstring mysql-server cron rsync sudo unzip curl ca-certificates tzdata; do
  dpkg -s "$pkg" >/dev/null 2>&1 || NEED="$NEED $pkg"
done
if [ -n "$NEED" ]; then
  apt-get update -q
  apt-get install -y -q $NEED >/dev/null
fi
# The server clock is left alone (other apps may depend on it): the crontab below pins its own UTC schedule with CRON_TZ.

log "User $APP_USER and files in $APP_DIR"
id "$APP_USER" >/dev/null 2>&1 || useradd -m -s /bin/bash "$APP_USER"
mkdir -p "$APP_DIR"
if [ "$SRC" != "$APP_DIR" ]; then
  cp -a "$SRC/." "$APP_DIR/"
fi
mkdir -p "$APP_DIR/storage/logs"

log "MySQL"
if [ -d /run/systemd/system ]; then systemctl enable --now mysql >/dev/null; else (service mysql start || mysqld_safe --daemonize) >/dev/null 2>&1 || true; fi
for i in $(seq 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
CFG="$APP_DIR/config/config.php"
if [ -f "$CFG" ] && grep -q "'pass' => 'CHANGE_ME'" "$CFG"; then rm -f "$CFG"; fi
if [ -f "$CFG" ]; then
  DB_PASS=$(php -r "\$c=require '$CFG'; echo \$c['db']['pass'];")
else
  DB_PASS=$(php -r 'echo bin2hex(random_bytes(16));')
fi
mysql <<SQL
CREATE DATABASE IF NOT EXISTS trading_agent CHARACTER SET utf8mb4;
CREATE USER IF NOT EXISTS 'trading_agent'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER 'trading_agent'@'localhost' IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS 'trading_agent'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
ALTER USER 'trading_agent'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
GRANT ALL ON trading_agent.* TO 'trading_agent'@'localhost';
GRANT ALL ON trading_agent.* TO 'trading_agent'@'127.0.0.1';
SQL
if [ "$(mysql -N trading_agent -e 'SHOW TABLES' | wc -l)" = 0 ]; then
  if [ -f "$APP_DIR/deploy/dump.sql" ]; then
    echo "loading deploy/dump.sql (your laptop's strategies, trades, journal)"
    mysql trading_agent < "$APP_DIR/deploy/dump.sql"
  else
    mysql trading_agent < "$APP_DIR/database/schema.sql"
  fi
else
  echo "database already has tables - left as is"
fi

log "config/config.php"
if [ ! -f "$CFG" ]; then
  WEB_PASS=$(php -r 'echo substr(str_replace(["+","/","="],"",base64_encode(random_bytes(12))),0,12);')
  TOKEN=$(php -r 'echo bin2hex(random_bytes(20));')
  php -r '
    [$_, $src, $dst, $db, $hash, $tok] = $argv;
    $s = file_get_contents($src);
    $s = str_replace("'"'"'pass'"'"' => '"'"'CHANGE_ME'"'"'", "'"'"'pass'"'"' => " . var_export($db, true), $s);
    $s = preg_replace_callback("/'"'"'web_password_hash'"'"' => '"'"''"'"'/", fn () => "'"'"'web_password_hash'"'"' => " . var_export($hash, true), $s, 1);
    $s = preg_replace_callback("/'"'"'mt5_bridge_token'"'"' => '"'"'[^'"'"']*'"'"'/", fn () => "'"'"'mt5_bridge_token'"'"' => " . var_export($tok, true), $s, 1);
    file_put_contents($dst, $s);
  ' "$APP_DIR/config/config.example.php" "$CFG" "$DB_PASS" "$(php -r "echo password_hash('$WEB_PASS', PASSWORD_DEFAULT);")" "$TOKEN"
  php -r '$c = require $argv[1]; exit(password_verify($argv[2], $c["web_password_hash"] ?? "") ? 0 : 1);' "$CFG" "$WEB_PASS" \
    || { echo "ERROR: the dashboard password hash in $CFG does not verify"; exit 1; }
  if [ -n "${QUIET_SECRETS:-}" ]; then
    # CI run: never print secrets into a build log
    umask 077; printf '%s\n' "$WEB_PASS" > "${PASSWORD_FILE:-/root/trading-agent-dashboard-password.txt}"
    echo "Dashboard password saved to ${PASSWORD_FILE:-/root/trading-agent-dashboard-password.txt} (on the server, root only)"
  else
    echo "Dashboard password: $WEB_PASS   (write it down; change it as the README explains)"
  fi
else
  echo "kept existing config.php"
fi
chown -R "$APP_USER:$APP_USER" "$APP_DIR"
chmod 600 "$CFG"
sudo -u "$APP_USER" php -r "require '$APP_DIR/src/bootstrap.php'; echo 'database OK: ', TA\\Db::value('SELECT COUNT(*) FROM strategies'), \" strategies\n\";"

log "App service on 127.0.0.1:8000 (dashboard + bridge)"
cat > /etc/systemd/system/trading-web.service <<UNIT
[Unit]
Description=Trading agent dashboard + MT5 bridge (localhost only)
After=network.target mysql.service

[Service]
User=$APP_USER
WorkingDirectory=$APP_DIR
ExecStart=/usr/bin/php -S 127.0.0.1:8000 -t $APP_DIR/public
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
UNIT
if [ -d /run/systemd/system ]; then
  systemctl daemon-reload && systemctl enable --now trading-web
else
  echo "(no systemd here: start it with: sudo -u $APP_USER php -S 127.0.0.1:8000 -t $APP_DIR/public)"
fi

log "Cron schedule for $APP_USER (UTC)"
{
  crontab -u "$APP_USER" -l 2>/dev/null | grep -v -e "$APP_DIR/bin/" -e '^CRON_TZ=' || true
  echo "CRON_TZ=UTC"
  echo "* * * * * /usr/bin/php $APP_DIR/bin/agent.php >> $APP_DIR/storage/logs/agent.log 2>&1"
  echo "30 22 * * 0-4 /usr/bin/php $APP_DIR/bin/optimize.php >> $APP_DIR/storage/logs/optimize.log 2>&1"
} | crontab -u "$APP_USER" -
[ -d /run/systemd/system ] && systemctl enable --now cron >/dev/null || (service cron start >/dev/null 2>&1 || true)
crontab -u "$APP_USER" -l

log "Done"
cat <<TXT
Open the dashboard from your laptop through an SSH tunnel (nothing is exposed publicly):
    ssh -L 8000:127.0.0.1:8000 <you>@<server>     then browse http://127.0.0.1:8000
Next: MetaTrader 5 for Exness ->  sudo bash $APP_DIR/deploy/install-mt5.sh
TXT
