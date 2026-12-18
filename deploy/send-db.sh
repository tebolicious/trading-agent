#!/usr/bin/env bash
# One-time, from the laptop: copy this machine's database (strategies, trades, journal, settings, candles) to the server.
#   bash deploy/send-db.sh [user@host]          (default root@trading.goonline.co.za)
# You type the server's SSH password yourself. The NEXT deploy (push to main, or re-run the workflow) imports it
# automatically, backs up the server's database first and leaves the server in paper mode. See DEPLOY.md.
set -euo pipefail
cd "$(dirname "$0")/.."
DEST=${1:-root@trading.goonline.co.za}
OUT=$(mktemp /tmp/trading-agent-dump.XXXXXX)
trap 'rm -f "$OUT"' EXIT
bash deploy/export-db.sh "$OUT"
ssh "$DEST" 'mkdir -p /opt/trading-agent/deploy && cat > /opt/trading-agent/deploy/dump.sql && chmod 600 /opt/trading-agent/deploy/dump.sql' < "$OUT"
echo "Sent to $DEST:/opt/trading-agent/deploy/dump.sql. Now run the deploy workflow; it imports the dump once."
