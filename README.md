# EDGE Trading Agent

An automated, rule-based forex trading agent with a PHP/MySQL dashboard.

It follows the **IPDE** process on every closed candle, and **EDGE** principles everywhere:

| | Where it lives |
|---|---|
| **Identify** (bias: trend / range) | `Strategy::bias()` |
| **Predict** (setup, stop, target) | `Strategy::signal()` |
| **Decide** (risk rules, position size) | `src/RiskManager.php` |
| **Execute** (order with SL + TP) | `src/Broker/*` |
| **Expectancy** | `src/Stats.php` (all results in R multiples) |
| **Discipline / Game plan** | settings: risk %, max trades, min R:R, leverage cap |
| **Emotional control** | losing-streak pause, daily loss limit, kill switch |
| **Track & journal** | `journal` table: every decision, including trades *not* taken |
| **Improve** | `bin/optimize.php` nightly + live auto-retire + weekly Claude review |

> No software can guarantee winning trades. This agent is built to only trade
> strategies that *prove* an edge on data they were not tuned on, to keep losses
> small when they don't work, and to stop trading what stops working.

## How the learning works

1. Candles (15m, 1h) are downloaded for the watchlist (`bin/sync.php`).
2. `bin/optimize.php` tries every strategy x parameter set on the first **70%** of
   history (in-sample), keeps the best 3, then tests them on the last **30%**
   (out-of-sample). A strategy becomes **active** only if it holds an edge in both:
   enough trades, expectancy >= 0.10R, profit factor >= 1.2 (all configurable).
3. Active strategies trade on the **paper account** every 5 minutes (`bin/agent.php`).
4. If a strategy's last 15 real trades show negative expectancy, it is **retired**
   automatically. Each night it is re-validated on fresh data.
5. Weekly, `bin/review.php` sends the record to Claude Code (`claude -p`), which writes
   a coaching review with testable ideas (Reviews page). Claude advises; it doesn't trade.

Strategies included (`src/Strategy/`): EMA trend pullback, Donchian breakout,
Bollinger range reversion. To add one, create a class extending `Strategy` and
register it in `src/Strategy/Registry.php`; the optimizer picks it up automatically.

## Local setup (already done on this machine)

```bash
mysql -u root -e "CREATE DATABASE trading_agent"          # + a user with access
mysql -u root trading_agent < database/schema.sql
cp config/config.example.php config/config.php             # fill DB + password hash
php bin/sync.php                                           # download history
php bin/optimize.php                                       # find strategies with an edge
php bin/agent.php                                          # one IPDE cycle
php -S 127.0.0.1:8000 -t public                            # dashboard at http://127.0.0.1:8000
```

Set the dashboard password:
`php -r 'echo password_hash("YOUR_PASSWORD", PASSWORD_DEFAULT), PHP_EOL;'` and paste the result into `web_password_hash`.

Other tools:
`php bin/backtest.php DonchianBreakout GBPUSD 15m '{"n":20,"rr":2}'`

## Deploy to your Linux server

```bash
rsync -av --exclude storage/logs ./ user@server:/var/www/trading-agent/
# on the server:
sudo apt install php8.1-fpm php8.1-mysql php8.1-curl mysql-server
mysql < database/schema.sql      # after creating the DB + user; edit config/config.php
sudo chown -R www-data:www-data /var/www/trading-agent/storage
php bin/sync.php && php bin/optimize.php
crontab -e                        # paste cron/crontab.txt
```

Web server examples: `deploy/nginx.conf` or `deploy/apache.conf` (document root =
`public/` only). **Use HTTPS** (`certbot`). Make sure cron jobs and the web server
can both write to `storage/` (lock files).

For the weekly review on the server: install Claude Code and log in as the user
that runs cron (`claude` once interactively), and set `claude_bin` in the config.

## Path to real money (do not skip steps)

1. **Paper**: at least 1–3 months and 50+ closed trades. Check the live expectancy on
   the Strategies page against the backtest numbers.
2. **OANDA practice**: create a free practice account at oanda.com, generate an API
   token, put `token` and `account_id` in `config/config.php` (`env => practice`),
   and switch Mode to `oanda` in Settings. Real broker fills and spreads, fake money.
   (Optionally set `data_provider => 'oanda'` for broker-grade candles.)
3. **Live (small)**: only if step 2 still shows an edge. Set `env => live` and
   `allow_live_money => true`. Keep risk per trade at 0.5–1%.

Check that your broker is authorised for your country (in South Africa: FSCA).

The OANDA integration (`src/Broker/OandaBroker.php`, `src/Data/OandaProvider.php`)
follows the v20 REST API but has not been run against a real account yet: test it
on practice first.

## Notes and limits

- Yahoo data is free mid-price data: fine for research and paper, not tick-perfect.
  15m history is only ~60 days, so 15m out-of-sample tests are short.
- Backtests add a configurable spread and assume the stop is hit first when stop
  and target fall in the same candle (pessimistic). Slippage and swap are not modelled.
- Account currency is USD; P&L of non-USD-quote pairs is converted with stored rates.
- Times are UTC everywhere.

## Exness / MetaTrader 5 (free bridge, no paid API)

The agent trades any MT5 account through `mql5/TradingAgentBridge.mq5`, a small EA
that runs inside MetaTrader 5. Every 2 seconds it sends the account, quotes, its
positions and deals to `public/bridge.php`, and executes the open/close commands
the agent queues. The EA never decides trades itself.

**Always start with an Exness MT5 DEMO account, in USD.** Real-money accounts are
refused twice: by `allow_live_money` in `config/config.php` and by the EA's
`AllowRealAccount` input (both false).

1. Install MT5 (Linux: MetaQuotes' installer
   `wget https://download.mql5.com/cdn/web/metaquotes.software.corp/mt5/mt5linux.sh && bash mt5linux.sh`,
   which uses Wine; or MT5 on a Windows PC). Log in to your Exness MT5 demo account.
2. Keep the app's web server running where MT5 can reach it, e.g. on the same machine:
   `php -S 127.0.0.1:8000 -t public`
   (MT5 on another computer: deploy the app with HTTPS and use that address.)
3. In MT5: File → Open Data Folder → `MQL5/Experts`, copy `TradingAgentBridge.mq5`
   there, open it in MetaEditor (F4) and Compile (F7).
4. Tools → Options → Expert Advisors: tick **Allow algorithmic trading** and
   **Allow WebRequest for listed URL**, and add `http://127.0.0.1:8000`.
5. Drag *TradingAgentBridge* onto any chart. Inputs: `BridgeUrl`
   (`http://127.0.0.1:8000/bridge.php`) and `Token` = `mt5_bridge_token` from
   `config/config.php`. Turn **AutoTrading** on (toolbar button).
6. The dashboard shows "MetaTrader 5 bridge: online" with the real spreads. When
   it does, set **Settings → Mode = mt5**. Paper trades already open keep running
   on the paper account until they close.

Notes
- Symbols are matched automatically (EURUSD → EURUSDm on Exness Standard accounts).
- Units become lots (100,000 units = 1 lot, gold 100 oz = 1 lot). Orders smaller
  than the broker's minimum (usually 0.01 lot) are refused.
- If the bridge is offline the agent places no trades; stops and targets stay on
  the broker's server, so open trades are protected either way.
- `php bin/spreads.php` re-tests the trial strategies at the real spreads (Raw
  Spread / Zero accounts also charge commission, which this does not include).
