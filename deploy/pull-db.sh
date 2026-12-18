#!/usr/bin/env bash
# Copy the SERVER's live data (strategies, trades, journal, settings, reviews, paper account) to this laptop,
# so you can look at real results and develop against them.
#   bash deploy/pull-db.sh [user@host]          (default root@156.38.215.58; you type the SSH password)
#
# Safe by design:
#  - refuses to run unless this machine's agent is off (php bin/runner.php off)
#  - the big candle tables (candles, hist_candles, exness_candles) are NOT touched: your local history stays
#  - backs up the laptop database first, to ~/trading-agent-backups/
#  - afterwards the laptop is forced to paper mode and the server's heartbeat rows are dropped
set -euo pipefail
cd "$(dirname "$0")/.."
DEST=${1:-root@156.38.215.58}

if ! php bin/runner.php status | head -1 | grep -q DISABLED; then
  echo "This machine's agent is ON. Run: php bin/runner.php off   (two machines must never trade one account)"; exit 1
fi

export MYSQL_PWD=$(php -r '$c = require "config/config.php"; echo $c["db"]["pass"];')
MY=(-u trading_agent -h 127.0.0.1)
BK=$HOME/trading-agent-backups; mkdir -p "$BK"; chmod 700 "$BK"
TS=$(date -u +%Y%m%d-%H%M%S)
IGN=(--ignore-table=trading_agent.candles --ignore-table=trading_agent.hist_candles --ignore-table=trading_agent.exness_candles)

IN=$(mktemp /tmp/trading-agent-pull.XXXXXX); trap 'rm -f "$IN"' EXIT
if [ -n "${PULL_FROM_FILE:-}" ]; then   # testing without a server
  cp "$PULL_FROM_FILE" "$IN"
else
  echo "Dumping the server database (type the SSH password)..."
  ssh "$DEST" 'mysqldump --no-tablespaces --single-transaction --ignore-table=trading_agent.candles --ignore-table=trading_agent.hist_candles --ignore-table=trading_agent.exness_candles trading_agent' > "$IN"
fi
[ -s "$IN" ] && tail -n 3 "$IN" | grep -q "Dump completed" || { echo "The dump looks incomplete - nothing was changed."; exit 1; }

echo "Backing up the laptop database (without candles) to $BK/before-pull-$TS.sql"
mysqldump "${MY[@]}" --no-tablespaces --single-transaction "${IGN[@]}" trading_agent > "$BK/before-pull-$TS.sql"
chmod 600 "$BK/before-pull-$TS.sql"

mysql "${MY[@]}" trading_agent < "$IN"
mysql "${MY[@]}" trading_agent -e "DELETE FROM settings WHERE name LIKE 'hb\\_%'; REPLACE INTO settings (name, value) VALUES ('mode', 'paper');"
echo "Done. Server data is now local: $(mysql "${MY[@]}" -N trading_agent -e 'SELECT COUNT(*) FROM trades') trades, $(mysql "${MY[@]}" -N trading_agent -e 'SELECT COUNT(*) FROM strategies') strategies. Local mode set to paper."
echo "Undo: mysql -u trading_agent -h 127.0.0.1 trading_agent < $BK/before-pull-$TS.sql"
