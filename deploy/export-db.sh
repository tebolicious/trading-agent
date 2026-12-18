#!/usr/bin/env bash
# One-time move of this machine's database (strategies, trades, journal, settings, candles) to the server.
#   bash deploy/export-db.sh            -> writes /tmp/trading-agent-dump.sql
# Then copy it to the server BEFORE the first deploy (see DEPLOY.md). The big hist_candles table is not included.
set -euo pipefail
cd "$(dirname "$0")/.."
OUT=${1:-/tmp/trading-agent-dump.sql}
export MYSQL_PWD=$(php -r '$c = require "config/config.php"; echo $c["db"]["pass"];')
mysqldump -u trading_agent -h 127.0.0.1 --no-tablespaces --single-transaction --ignore-table=trading_agent.hist_candles trading_agent > "$OUT"
mysqldump -u trading_agent -h 127.0.0.1 --no-tablespaces --no-data trading_agent hist_candles >> "$OUT"
chmod 600 "$OUT"
echo "Wrote $OUT ($(du -h "$OUT" | cut -f1)). It contains your trades and settings: do not commit or share it."
