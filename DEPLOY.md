# Deploying the trading agent to the Linux server

Every push to `main` runs `.github/workflows/deploy.yml`: it checks the code, copies a release to the
server over SSH and runs `deploy/server-deploy.sh` there. The server keeps its own `config/config.php`
(broker keys), `storage/` and database, so a deploy never overwrites them.

## One-time setup

1. **GitHub secrets** (repo > Settings > Secrets and variables > Actions): `SSH_HOST`, `SSH_USER`
   (must be `root`), `SSH_PASSWORD`.
2. **DNS**: point the A record of `trading.goonline.co.za` at the server. Until it does, the deploy
   still works but HTTPS cannot be issued (re-run the workflow once DNS resolves).
3. **Move the current data** (strategies, trades, journal, settings) so the server starts where the laptop is:
   ```
   bash deploy/export-db.sh                                  # on the laptop -> /tmp/trading-agent-dump.sql
   ssh root@SERVER 'mkdir -p /opt/trading-agent/deploy'
   scp /tmp/trading-agent-dump.sql root@SERVER:/opt/trading-agent/deploy/dump.sql
   ```
   It is only loaded into an empty database, i.e. before the first deploy finishes.
4. **Deploy**: push to `main`, or run the workflow by hand (Actions > Deploy Trading Agent > Run workflow).
   The dashboard password is generated on the server and saved to `/root/trading-agent-dashboard-password.txt`
   (it is not printed in the build log).

## Cut over from the laptop to the server (order matters)

Two machines must never trade one broker account. Do it in this order:

1. Server is deployed and `https://trading.goonline.co.za/health.php` says `"status": "running"`.
2. **Laptop off**: `php bin/runner.php off` (cron keeps firing but exits at once; open positions stay on the
   broker and the server manages them).
3. **Server on**, from your own terminal (the values are typed hidden and never pass through GitHub):
   ```
   ssh -t root@SERVER 'bash /opt/trading-agent/deploy/set-exness.sh'
   ssh root@SERVER 'sudo -u trader php /opt/trading-agent/bin/exness.php'              # read-only check
   ssh root@SERVER 'sudo -u trader php /opt/trading-agent/bin/exness.php --use-exness'
   ```
Back to the laptop: `php bin/runner.php on` there, and switch the server off the same way (`runner.php off`).

## Is the agent running?

- **Dashboard**: the coloured bar under the header on every page: green = cycles arriving, amber = the last
  cycle failed, red = no cycle for 3 minutes (cron or server down), grey = switched off on this machine.
  It also shows the last cycle time, open trades and time of the last trade.
- **`/health.php`**: public JSON with no balances. HTTP 200 when running/degraded, 503 when stale or off. Point an
  uptime monitor (UptimeRobot, Better Stack, ...) at it to be alerted when the agent stops.
- **Terminal**: `php bin/runner.php status` on either machine.

## Things to know

- Trades are rare by design: the strategies act on hourly/daily bars, so "running" with no trades is normal.
- The deploy leaves the server clock alone; the cron schedule pins its own UTC time (`CRON_TZ=UTC`).
- Port 8000 on the server must be free; the deploy refuses to start over another service.
- If HTTPS failed, the login page is plain HTTP: do not use the domain until a re-run issues the certificate.

## Fully automatic: secrets, database and "start trading"

Optional repository secrets the deploy applies to the server (nothing here is stored in git):

| Secret | Effect |
|---|---|
| `DASHBOARD_PASSWORD` | the dashboard login, re-applied on every deploy |
| `EXNESS_API_KEY`, `EXNESS_SECRET_KEY`, `EXNESS_ACCOUNT_ID` | written to the server's `config/config.php` (all three or none) |

Database: run `bash deploy/send-db.sh` once on the laptop (you type the server's SSH password). The next deploy
backs up the server's database to `/root/db-backups/`, imports the laptop's data once, and sets the server to **paper**
mode so it never starts trading by itself.

Start trading: switch the laptop off (`php bin/runner.php off`), then run the workflow by hand
(Actions > Deploy Trading Agent > Run workflow) with **use_exness** ticked. It checks the Exness account read-only first
and only then switches the server's agent to `exness`.

## Looking at the server's data on the laptop

`bash deploy/pull-db.sh` copies the server's trades, strategies, journal and settings here (needs `php bin/runner.php off`
first; it backs up your local database, keeps your local candle history and forces the laptop to paper mode).

## Adding a strategy (research first, then live)

1. Write `src/Strategy/YourStrategy.php` (see `FibTrendPullback.php` for the shape) and register it in `Registry::CLASSES`.
   Add its name to `Registry::RESEARCH_ONLY` so the server's nightly optimizer cannot switch it on yet.
2. Import the candles you need (`php bin/import_exness.php SYMBOL 1h,1d`) and test on Exness prices:
   `php bin/backtest.php --source=exness YourStrategy USDJPY 1h` then
   `php bin/walkforward.php --source=exness --symbols=USDJPY,XAUUSD --classes=YourStrategy 1h,1d`.
   Count every symbol/timeframe you tried: the more you try, the more likely one looks good by luck.
3. Only if it holds (positive after costs, t >= 2, 50+ trades) remove it from `RESEARCH_ONLY`, push to `main`, and the
   pipeline puts it on the server. The optimizer there re-tests it and activates it only if it passes its own gates.
   To watch one before trusting it, pin a forward trial on the demo account: `php bin/trial.php YourStrategy SYMBOL TF`.
4. Anything that stays in `RESEARCH_ONLY` is still deployed (the code is harmless) but never trades.
