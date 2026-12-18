#!/usr/bin/env bash
# From your laptop: copy the app + a database snapshot to the server.
#   bash deploy/push.sh you@your-server
# Then on the server:  cd ~/trading-agent && sudo bash deploy/install-server.sh
set -euo pipefail
DEST=${1:?usage: bash deploy/push.sh user@server}
cd "$(dirname "$0")/.."
echo "Database snapshot (strategies, trades, journal, candles; not the large hist_candles)"
DBPASS=$(php -r '$c = require "config/config.php"; echo $c["db"]["pass"];')
export MYSQL_PWD=$DBPASS
mysqldump -u trading_agent -h 127.0.0.1 --no-tablespaces --single-transaction --ignore-table=trading_agent.hist_candles trading_agent > deploy/dump.sql
mysqldump -u trading_agent -h 127.0.0.1 --no-tablespaces --no-data trading_agent hist_candles >> deploy/dump.sql
rsync -az --delete --exclude config/config.php --exclude 'storage/logs/*' --exclude 'storage/*.lock' ./ "$DEST:trading-agent/"
rm -f deploy/dump.sql
echo "Copied to $DEST:~/trading-agent  (config.php is NOT copied: the server gets its own passwords)"
