#!/usr/bin/env bash
# Headless MetaTrader 5 (Wine + virtual screen) running the TradingAgentBridge EA.
# Run as root AFTER install-server.sh:
#
#   sudo MT5_LOGIN=12345678 MT5_SERVER=Exness-MT5Trial8 bash deploy/install-mt5.sh
#
# The MT5 password is asked for (not stored in shell history). Use an Exness DEMO
# account in USD first. MT5_SYMBOL is the chart the EA sits on (Exness Standard
# accounts call it EURUSDm, Raw/Pro accounts EURUSD) - default EURUSDm.
set -euo pipefail
APP_DIR=${APP_DIR:-/opt/trading-agent}
APP_USER=${APP_USER:-trader}
MT5_SYMBOL=${MT5_SYMBOL:-EURUSDm}
MT5_INSTALLER=${MT5_INSTALLER:-https://download.mql5.com/cdn/web/metaquotes.software.corp/mt5/mt5setup.exe}
HOME_DIR=$(getent passwd "$APP_USER" | cut -d: -f6)
export WINEPREFIX=$HOME_DIR/.mt5
MT5_DIR="$WINEPREFIX/drive_c/Program Files/MetaTrader 5"
log() { printf '\n== %s\n' "$*"; }
[ "$(id -u)" = 0 ] || { echo "run as root (sudo)"; exit 1; }
[ -f "$APP_DIR/config/config.php" ] || { echo "run deploy/install-server.sh first"; exit 1; }
: "${MT5_LOGIN:?set MT5_LOGIN=<your Exness MT5 account number>}"
: "${MT5_SERVER:?set MT5_SERVER=<server name shown by Exness, e.g. Exness-MT5Trial8>}"
if [ -z "${MT5_PASSWORD:-}" ]; then read -rsp "MT5 password for $MT5_LOGIN: " MT5_PASSWORD; echo; fi
export DEBIAN_FRONTEND=noninteractive
# mscoree/mshtml disabled: no Wine Mono/Gecko install pop-ups (nobody can click them on a server)
as_user() { sudo -u "$APP_USER" env WINEPREFIX="$WINEPREFIX" WINEDEBUG=-all WINEDLLOVERRIDES="mscoree,mshtml=" HOME="$HOME_DIR" "$@"; }
cd /tmp

log "Wine 10.0 (WineHQ) + virtual screen"
# Wine 11 (and 10.3+ dev builds) trip MT5's anti-debugger check ("A debugger has been
# found running in your system"), so Wine is pinned to the 10.0 stable release.
WINE_VER=${WINE_VER:-10.0.0.0}
if ! wine --version 2>/dev/null | grep -q '^wine-10\.0'; then
  dpkg --add-architecture i386
  apt-get update -q
  apt-get install -y -q wget gnupg lsb-release xvfb xauth cabextract winbind >/dev/null
  mkdir -pm755 /etc/apt/keyrings
  wget -qO /etc/apt/keyrings/winehq-archive.key https://dl.winehq.org/wine-builds/winehq.key
  . /etc/os-release
  wget -qNP /etc/apt/sources.list.d/ "https://dl.winehq.org/wine-builds/$ID/dists/$VERSION_CODENAME/winehq-$VERSION_CODENAME.sources"
  apt-get update -q
  PIN="$WINE_VER~$VERSION_CODENAME-1"
  apt-get install -y -q --allow-downgrades --install-recommends \
    "winehq-stable=$PIN" "wine-stable=$PIN" "wine-stable-amd64=$PIN" "wine-stable-i386:i386=$PIN" >/dev/null
  apt-mark hold winehq-stable wine-stable wine-stable-amd64 wine-stable-i386:i386 >/dev/null
fi
apt-get install -y -q xvfb xauth >/dev/null
wine --version

log "Wine prefix for $APP_USER"
if [ ! -d "$WINEPREFIX/drive_c" ]; then
  as_user xvfb-run -a sh -c 'wineboot --init && wineserver -w' 2>&1 | grep -v vulkan || true
  as_user xvfb-run -a sh -c "wine reg add 'HKEY_CURRENT_USER\\Software\\Wine' /v Version /t REG_SZ /d win10 /f >/dev/null; wineserver -w"
fi

log "MetaTrader 5"
if [ ! -f "$MT5_DIR/terminal64.exe" ]; then
  as_user wget -qO "$WINEPREFIX/drive_c/mt5setup.exe" "$MT5_INSTALLER"
  # The installer downloads the terminal, then starts it: wait for the files, then stop everything.
  as_user xvfb-run -a sh -c '
    wine "C:\\mt5setup.exe" /auto &
    for i in $(seq 180); do [ -f "$0/terminal64.exe" ] && [ -f "$0/MetaEditor64.exe" ] && break; sleep 5; done
    sleep 30; wineserver -k' "$MT5_DIR" 2>&1 | grep -v vulkan || true
fi
[ -f "$MT5_DIR/terminal64.exe" ] || { echo "MT5 install failed"; exit 1; }
echo "installed: $MT5_DIR"

log "Compile the bridge EA"
mkdir -p "$MT5_DIR/MQL5/Experts" "$MT5_DIR/MQL5/Presets" "$WINEPREFIX/drive_c/mt5"
cp "$APP_DIR/mql5/TradingAgentBridge.mq5" "$MT5_DIR/MQL5/Experts/"
chown -R "$APP_USER:$APP_USER" "$WINEPREFIX"
rm -f "$WINEPREFIX/drive_c/mt5/compile.log"
as_user xvfb-run -a sh -c 'wine "C:\\Program Files\\MetaTrader 5\\MetaEditor64.exe" /portable "/compile:C:\\Program Files\\MetaTrader 5\\MQL5\\Experts\\TradingAgentBridge.mq5" "/log:C:\\mt5\\compile.log"; wineserver -w' 2>&1 | grep -v vulkan || true
RESULT=$(iconv -f UTF-16LE -t UTF-8 "$WINEPREFIX/drive_c/mt5/compile.log" 2>/dev/null | tr -d '\r' || true)
echo "$RESULT" | tail -5
if [ ! -f "$MT5_DIR/MQL5/Experts/TradingAgentBridge.ex5" ] || ! echo "$RESULT" | grep -qE "Result: 0 errors|0 errors"; then
  echo "EA did not compile - see the log above"; exit 1
fi

log "Startup config (login, EA, WebRequest permission)"
TOKEN=$(sudo -u "$APP_USER" php -r "\$c=require '$APP_DIR/config/config.php'; echo \$c['mt5_bridge_token'];")
# EA inputs (.set presets are UTF-16 with BOM)
printf 'BridgeUrl=http://127.0.0.1:8000/bridge.php\r\nToken=%s\r\nPollSeconds=2\r\nMagic=770077\r\nSlippagePoints=30\r\nAllowRealAccount=false\r\n' "$TOKEN" \
  | iconv -f UTF-8 -t UTF-16LE | { printf '\xff\xfe'; cat; } > "$MT5_DIR/MQL5/Presets/TradingAgentBridge.set"
umask 077
cat > "$WINEPREFIX/drive_c/mt5/start.ini" <<INI
[Common]
Login=$MT5_LOGIN
Password=$MT5_PASSWORD
Server=$MT5_SERVER
KeepPrivate=1
NewsEnable=0
CertInstall=0
[Experts]
AllowLiveTrading=1
AllowDllImport=0
Enabled=1
Account=0
Profile=0
WebRequest=1
WebRequestUrl=http://127.0.0.1:8000
[StartUp]
Expert=TradingAgentBridge
ExpertParameters=TradingAgentBridge.set
Symbol=$MT5_SYMBOL
Period=H1
INI
sed -i 's/$/\r/' "$WINEPREFIX/drive_c/mt5/start.ini"
chown -R "$APP_USER:$APP_USER" "$WINEPREFIX"
chmod 600 "$WINEPREFIX/drive_c/mt5/start.ini"

log "Service mt5 (starts at boot, restarts if it stops)"
cat > /etc/systemd/system/mt5.service <<UNIT
[Unit]
Description=MetaTrader 5 (headless) with TradingAgentBridge EA
After=network-online.target trading-web.service
Wants=network-online.target

[Service]
User=$APP_USER
Environment=WINEPREFIX=$WINEPREFIX
Environment=WINEDEBUG=-all
Environment=WINEDLLOVERRIDES=mscoree,mshtml=
Environment=HOME=$HOME_DIR
ExecStart=/usr/bin/xvfb-run -a -s "-screen 0 1280x1024x24" /usr/bin/wine "C:\\\\Program Files\\\\MetaTrader 5\\\\terminal64.exe" /portable /config:C:\\\\mt5\\\\start.ini
ExecStop=/usr/bin/env WINEPREFIX=$WINEPREFIX /usr/bin/wineserver -k
Restart=always
RestartSec=20

[Install]
WantedBy=multi-user.target
UNIT
if [ -d /run/systemd/system ]; then
  systemctl daemon-reload && systemctl enable mt5 && systemctl restart mt5
  echo "Waiting up to 90 s for the EA's first report..."
  for i in $(seq 45); do
    ON=$(sudo -u "$APP_USER" php -r "require '$APP_DIR/src/bootstrap.php'; echo TA\\Broker\\Mt5Bridge::online() ? 1 : 0;")
    [ "$ON" = 1 ] && break; sleep 2
  done
  sudo -u "$APP_USER" php "$APP_DIR/bin/mt5status.php" || true
  if [ "$ON" != 1 ]; then
    echo "The EA has not reported. To see what MT5 shows on its virtual screen:"
    echo "  sudo apt-get install -y x11-apps imagemagick"
    echo "  sudo -u $APP_USER sh -c 'XAUTHORITY=\$(ls -td /tmp/xvfb-run.*/ | head -1)Xauthority xwd -root -display :\$(ls -t /tmp/.X11-unix | head -1 | tr -d X)' | convert xwd:- /tmp/mt5-screen.png"
    echo "If it says 'A debugger has been found running in your system', this MT5 build refuses to run under Wine."
  fi
else
  echo "(no systemd here: start MT5 with the ExecStart line above)"
fi
cat <<TXT

When the status says ONLINE and DEMO, switch the agent to MT5:
    sudo -u $APP_USER php $APP_DIR/bin/mt5status.php --use-mt5
Logs: journalctl -u mt5 -f   |   MT5's own log: $MT5_DIR/MQL5/Logs/
TXT
